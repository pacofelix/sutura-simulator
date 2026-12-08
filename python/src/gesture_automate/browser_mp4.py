"""Convierte un MP4 a H.264 con el índice al inicio, para <video> del navegador.

OpenCV escribe los segmentos como MPEG-4 Part 2 (mp4v) y deja el átomo ``moov``
al final. Chrome y Safari no decodifican mp4v, y sin ``moov`` al inicio tampoco
pueden arrancar la reproducción.
"""

from __future__ import annotations

import argparse
import shutil
import struct
import sys
import tempfile
from pathlib import Path

import cv2

_BROWSER_CODECS = {b"avc1", b"avc3", b"hvc1", b"hev1"}
_CONTAINERS = {b"moov", b"trak", b"mdia", b"minf", b"stbl", b"edts", b"dinf", b"udta"}


def ensure_browser_mp4(src: Path, dst: Path) -> None:
    src = src.resolve()
    if not src.is_file():
        raise FileNotFoundError(src)
    dst.parent.mkdir(parents=True, exist_ok=True)
    if _is_browser_ready(src):
        if src != dst.resolve():
            shutil.copyfile(src, dst)
        return

    fd, tmp_name = tempfile.mkstemp(suffix=".mp4", dir=dst.parent)
    tmp = Path(tmp_name)
    try:
        import os

        os.close(fd)
        _transcode_h264(src, tmp)
        _faststart_inplace(tmp)
        tmp.replace(dst)
    except Exception:
        tmp.unlink(missing_ok=True)
        raise


def _is_browser_ready(path: Path) -> bool:
    try:
        data = path.read_bytes()
        boxes = _top_boxes(data)
    except (OSError, ValueError):
        return False
    moov = next((b for b in boxes if b[0] == b"moov"), None)
    mdat = next((b for b in boxes if b[0] == b"mdat"), None)
    if moov is None or mdat is None or moov[1] > mdat[1]:
        return False
    moov_bytes = data[moov[1] : moov[1] + moov[2]]
    return _sample_codec(moov_bytes) in _BROWSER_CODECS


def _sample_codec(moov: bytes) -> bytes | None:
    """FourCC del primer sample entry dentro de stsd."""
    idx = moov.find(b"stsd")
    if idx < 0 or idx + 20 > len(moov):
        return None
    # 'stsd' es el tipo del átomo: +4 version/flags, +4 count, +4 entry size, +4 fourcc.
    return moov[idx + 16 : idx + 20]


def _transcode_h264(src: Path, dst: Path) -> None:
    ffmpeg = shutil.which("ffmpeg")
    if ffmpeg and _ffmpeg_transcode(ffmpeg, src, dst):
        return

    errors: list[str] = []
    for fourcc in ("avc1", "H264", "X264", "mp4v"):
        try:
            _opencv_transcode(src, dst, fourcc)
            return
        except RuntimeError as exc:
            errors.append(str(exc))
            dst.unlink(missing_ok=True)
            if str(exc).startswith("No se pudo abrir") or str(exc).startswith("Tamaño"):
                break
    raise RuntimeError("; ".join(errors))


def _ffmpeg_transcode(ffmpeg: str, src: Path, dst: Path) -> bool:
    import subprocess

    try:
        result = subprocess.run(
            [
                ffmpeg,
                "-y",
                "-i",
                str(src),
                "-an",
                "-c:v",
                "libx264",
                "-pix_fmt",
                "yuv420p",
                "-movflags",
                "+faststart",
                str(dst),
            ],
            capture_output=True,
            text=True,
            timeout=170,
            check=False,
        )
    except (OSError, subprocess.TimeoutExpired):
        dst.unlink(missing_ok=True)
        return False
    if result.returncode != 0 or not dst.is_file() or dst.stat().st_size < 32:
        dst.unlink(missing_ok=True)
        return False
    return True


def _opencv_transcode(src: Path, dst: Path, fourcc: str) -> None:
    cap = cv2.VideoCapture(str(src))
    if not cap.isOpened():
        raise RuntimeError(f"No se pudo abrir {src.name}")

    fps = float(cap.get(cv2.CAP_PROP_FPS) or 0.0) or 30.0
    width = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH))
    height = int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT))
    width -= width % 2
    height -= height % 2
    if width < 2 or height < 2:
        cap.release()
        raise RuntimeError(f"Tamaño de video no válido: {width}x{height}")

    writer = cv2.VideoWriter(str(dst), cv2.VideoWriter_fourcc(*fourcc), fps, (width, height))
    if not writer.isOpened():
        cap.release()
        raise RuntimeError(f"OpenCV no pudo crear MP4 ({fourcc})")

    written = 0
    try:
        while True:
            ok, frame = cap.read()
            if not ok:
                break
            if frame.shape[1] != width or frame.shape[0] != height:
                frame = frame[:height, :width]
            writer.write(frame)
            written += 1
    finally:
        writer.release()
        cap.release()

    if written < 1 or not dst.is_file() or dst.stat().st_size < 32:
        raise RuntimeError(f"La transcodificación no produjo frames: {src}")


def _faststart_inplace(path: Path) -> None:
    data = path.read_bytes()
    rebuilt = _faststart_bytes(data)
    if rebuilt is not None:
        path.write_bytes(rebuilt)


def _faststart_bytes(data: bytes) -> bytes | None:
    boxes = _top_boxes(data)
    moov_i = next((i for i, b in enumerate(boxes) if b[0] == b"moov"), None)
    mdat_i = next((i for i, b in enumerate(boxes) if b[0] == b"mdat"), None)
    if moov_i is None or mdat_i is None or moov_i < mdat_i:
        return None

    moov = boxes[moov_i]
    mdat = boxes[mdat_i]
    moov_bytes = bytearray(data[moov[1] : moov[1] + moov[2]])
    if b"cmov" in moov_bytes:
        raise RuntimeError("moov comprimido (cmov); no se puede reordenar")

    before = [b for b in boxes if b[0] != b"moov" and b[1] < mdat[1]]
    after = [b for b in boxes if b[0] != b"moov" and b[1] >= mdat[1]]
    new_mdat_at = sum(b[2] for b in before) + moov[2]
    old_payload = mdat[1] + _box_header_size(data, mdat[1])
    new_payload = new_mdat_at + _box_header_size(data, mdat[1])
    _shift_chunk_offsets(moov_bytes, new_payload - old_payload)

    parts = [data[b[1] : b[1] + b[2]] for b in before]
    parts.append(bytes(moov_bytes))
    parts.extend(data[b[1] : b[1] + b[2]] for b in after)
    return b"".join(parts)


def _box_header_size(data: bytes, offset: int) -> int:
    size = struct.unpack_from(">I", data, offset)[0]
    return 16 if size == 1 else 8


def _top_boxes(data: bytes) -> list[tuple[bytes, int, int]]:
    boxes: list[tuple[bytes, int, int]] = []
    pos = 0
    end = len(data)
    while pos + 8 <= end:
        size = struct.unpack_from(">I", data, pos)[0]
        typ = data[pos + 4 : pos + 8]
        header = 8
        if size == 1:
            if pos + 16 > end:
                break
            size = struct.unpack_from(">Q", data, pos + 8)[0]
            header = 16
        if size < header or pos + size > end:
            break
        boxes.append((typ, pos, size))
        pos += size
    if not boxes:
        raise ValueError("MP4 sin átomos")
    return boxes


def _shift_chunk_offsets(moov: bytearray, delta: int) -> None:
    if delta == 0:
        return
    header = 16 if struct.unpack_from(">I", moov, 0)[0] == 1 else 8

    def walk(start: int, end: int) -> None:
        pos = start
        while pos + 8 <= end:
            size = struct.unpack_from(">I", moov, pos)[0]
            typ = bytes(moov[pos + 4 : pos + 8])
            header = 8
            if size == 1:
                size = struct.unpack_from(">Q", moov, pos + 8)[0]
                header = 16
            if size < header or pos + size > end:
                break
            if typ in (b"stco", b"co64"):
                count = struct.unpack_from(">I", moov, pos + header + 4)[0]
                off = pos + header + 8
                if typ == b"stco":
                    for i in range(count):
                        at = off + i * 4
                        value = struct.unpack_from(">I", moov, at)[0] + delta
                        struct.pack_into(">I", moov, at, value & 0xFFFFFFFF)
                else:
                    for i in range(count):
                        at = off + i * 8
                        value = struct.unpack_from(">Q", moov, at)[0] + delta
                        struct.pack_into(">Q", moov, at, value)
            elif typ in _CONTAINERS:
                walk(pos + header, pos + size)
            pos += size

    walk(header, len(moov))


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="MP4 reproducible en el navegador")
    parser.add_argument("src")
    parser.add_argument("dst")
    args = parser.parse_args(argv)
    try:
        ensure_browser_mp4(Path(args.src), Path(args.dst))
    except Exception as exc:
        print(str(exc), file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
