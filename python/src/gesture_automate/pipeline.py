"""Batch: videos_entrada → outputs_unificados + segmentos (MP4 por gesto)."""

from __future__ import annotations

import json
import os
from pathlib import Path

os.environ.setdefault("MPLBACKEND", "Agg")

import cv2
import matplotlib

matplotlib.use("Agg")

import matplotlib.pyplot as plt
import numpy as np
from scipy.signal import find_peaks, savgol_filter

from gesture_segment.pipeline import (
    LKDenseEstimator,
    annotate_frame_number,
    as_gray,
    draw_flow_vectors,
    build_flow_signals_export,
    export_flow_signals_excel,
    export_flow_signals_json,
    extract_flow_features,
    flow_to_hsv,
    process_with_mediapipe,
    trim_video_to_file,
)

VIDEO_EXTENSIONS = (".mp4", ".avi", ".mov", ".mkv", ".m4v", ".wmv")


def export_segment_video(
    src_path: str,
    f_start: int,
    f_end: int,
    dst_path: str,
    segment_index: int,
) -> None:
    """MP4 de un gesto con segmento + fotograma absoluto y relativo al clip."""
    total_in_seg = max(1, f_end - f_start + 1)

    def label(abs_frame: int, local_index: int) -> str:
        return (
            f"Seg {segment_index:03d} | "
            f"Frame: {abs_frame} | "
            f"En segmento: {local_index + 1}/{total_in_seg}"
        )

    trim_video_to_file(
        src_path,
        f_start,
        f_end,
        dst_path,
        label_builder=label,
    )


def _build_writers(out_dir: Path, base: str, fps: float, size: tuple[int, int]):
    fourcc = cv2.VideoWriter_fourcc(*"mp4v")
    w, h = size
    out_dir.mkdir(parents=True, exist_ok=True)
    paths = {
        "overlay_hsv": out_dir / f"{base}_overlay_hsv.mp4",
        "overlay_vectors": out_dir / f"{base}_overlay_vectors.mp4",
        "hsv_only": out_dir / f"{base}_hsv_only.mp4",
        "vectors_only": out_dir / f"{base}_vectors_only.mp4",
    }
    writers = {k: cv2.VideoWriter(str(p), fourcc, fps, (w, h)) for k, p in paths.items()}
    return writers, paths


def _close_quiet_gaps(mask: np.ndarray, max_gap: int) -> np.ndarray:
    """Une cortes breves para que un pico de ruido no parta el valle."""
    out = np.array(mask, dtype=bool, copy=True)
    n = len(out)
    i = 0
    while i < n:
        if out[i]:
            i += 1
            continue
        j = i + 1
        while j < n and not out[j]:
            j += 1
        if i > 0 and j < n and (j - i) <= max_gap:
            out[i:j] = True
        i = j
    return out


def first_sustained_valley(
    e_smooth: np.ndarray,
    threshold: float,
    fps: float,
    seconds: float = 5.0,
) -> int | None:
    """Primer frame de un valle de al menos ``seconds``, buscado de inicio a fin.

    Un valle es un tramo bajo el umbral de E, después de que ya hubo movimiento.
    El suavizado del gráfico acorta el flanco unos 0,3 s, y eso se descuenta
    para que una pausa real de 5 s siga contando.
    """
    if fps < 1.0:
        fps = 30.0
    measured = max(0.5, float(seconds) - 0.3)
    need = max(1, int(round(fps * measured)))
    quiet = _close_quiet_gaps(
        np.asarray(e_smooth, dtype=float) <= float(threshold),
        max(1, int(round(fps * 0.3))),
    )
    above = False
    run = 0
    start = 0
    for i, is_quiet in enumerate(quiet.tolist()):
        if not is_quiet:
            above = True
            run = 0
            continue
        if not above:
            continue
        if run == 0:
            start = i
        run += 1
        if run >= need:
            return int(start)
    return None


def _matlab_like_valley_detection(
    out_dir: Path,
    base_name: str,
    frames: np.ndarray,
    e_signal: np.ndarray,
    *,
    sg_poly: int = 3,
    sg_window: int = 21,
    min_prom: float = 0.09,
    min_dist: int = 30,
    threshold_e: float = 0.05,
) -> dict:
    out_dir.mkdir(parents=True, exist_ok=True)
    frames = np.asarray(frames).ravel()
    e_signal = np.asarray(e_signal, dtype=float).ravel()

    w = int(sg_window)
    if w % 2 == 0:
        w += 1
    if w < int(sg_poly) + 2:
        w = int(sg_poly) + 2
        if w % 2 == 0:
            w += 1
    e_smooth = savgol_filter(e_signal, window_length=w, polyorder=int(sg_poly))

    peaks, _ = find_peaks(-e_smooth, prominence=float(min_prom), distance=int(min_dist))
    peaks_filt = peaks[e_smooth[peaks] < float(threshold_e)]

    payload = {
        "smoothing": "sgolay",
        "smoothing_detail": f"sgolay(p={sg_poly}, w={w})",
        "minProm": float(min_prom),
        "minDist": int(min_dist),
        "threshold_E": float(threshold_e),
        "gesture_frames_raw": frames[peaks].astype(int).tolist(),
        "gesture_frames": frames[peaks_filt].astype(int).tolist(),
        "peaks_idx": peaks.astype(int).tolist(),
        "peaks_filt_idx": peaks_filt.astype(int).tolist(),
    }
    _write_valley_graph(
        out_dir,
        base_name,
        frames,
        e_signal,
        e_smooth,
        peaks_filt,
        payload,
    )
    return payload, e_smooth


def _write_valley_graph(
    out_dir: Path,
    base_name: str,
    frames: np.ndarray,
    e_signal: np.ndarray,
    e_smooth: np.ndarray,
    peaks_filt: np.ndarray,
    payload: dict,
) -> None:
    out_dir.mkdir(parents=True, exist_ok=True)
    with open(out_dir / f"{base_name}_valleys.json", "w", encoding="utf-8") as f:
        json.dump(payload, f, indent=4)

    fig = plt.figure()
    plt.plot(frames, e_signal, linewidth=1, color=(0.7, 0.7, 0.7))
    plt.plot(frames, e_smooth, linewidth=2)
    if len(peaks_filt):
        plt.scatter(np.asarray(frames)[peaks_filt], np.asarray(e_smooth)[peaks_filt], s=80)
    plt.xlabel("Frame")
    plt.ylabel("Energía del movimiento")
    plt.title("Detección de gestos basada en valles de E")
    plt.grid(True)
    fig.savefig(out_dir / f"{base_name}_valleys_plot.png", dpi=160, bbox_inches="tight")
    plt.close(fig)


def publish_graph_until(
    out_dir: Path,
    base_name: str,
    e_full: list[float],
    e_smooth: np.ndarray,
    kappa_full: list[float],
    a_full: list[float],
    payload: dict,
    crop_end: int,
) -> None:
    """Deja en el gráfico solo hasta el frame donde empieza el valle largo."""
    end = max(0, min(int(crop_end), len(e_full) - 1))
    frames = np.arange(end + 1, dtype=int)
    e_view = np.asarray(e_full[: end + 1], dtype=float)
    smooth_view = np.asarray(e_smooth[: end + 1], dtype=float)
    peaks_filt = np.array([i for i in payload.get("peaks_filt_idx") or [] if int(i) <= end], dtype=int)
    peaks_raw = [int(i) for i in payload.get("peaks_idx") or [] if int(i) <= end]
    visible = {
        **payload,
        "gesture_frames_raw": peaks_raw,
        "gesture_frames": peaks_filt.astype(int).tolist(),
        "peaks_idx": peaks_raw,
        "peaks_filt_idx": peaks_filt.astype(int).tolist(),
        "graph_end": end,
    }
    _write_valley_graph(out_dir, base_name, frames, e_view, smooth_view, peaks_filt, visible)
    export_payload = build_flow_signals_export(
        e_full=e_view.tolist(),
        dphi_full=None,
        kappa_full=kappa_full[: end + 1],
        a_full=a_full[: end + 1],
        valley_payload=visible,
        e_smooth=smooth_view,
    )
    export_flow_signals_json(out_dir, base_name, export_payload)
    export_flow_signals_excel(out_dir, base_name, export_payload)


def run_opticalflow_pipeline(
    video_path: str,
    out_dir: Path,
    base_name: str,
    *,
    method: str = "lk_dense",
    grid: int = 16,
    scale: float = 2.0,
    alpha: float = 0.5,
    tik: float = 3.0,
    frame_offset: int = 0,
) -> tuple[list[list[int]], int | None]:
    cap = cv2.VideoCapture(video_path)
    if not cap.isOpened():
        raise RuntimeError(f"No se pudo abrir para optical flow: {video_path}")

    ok, frame0 = cap.read()
    if not ok:
        cap.release()
        raise RuntimeError("No se pudo leer el primer frame.")

    h, w = frame0.shape[:2]
    prev_gray = as_gray(frame0)
    fps = cap.get(cv2.CAP_PROP_FPS) or 30.0

    writers, _ = _build_writers(out_dir, base_name, fps, (w, h))
    lk = LKDenseEstimator(alpha_m=alpha, tikhonov=tik)

    frame_index = 0
    e_full: list[float] = []
    kappa_full: list[float] = []
    a_full: list[float] = []

    while True:
        ok, frame = cap.read()
        if not ok:
            break

        gray = as_gray(frame)
        flow = lk.estimate(prev_gray, gray) if method == "lk_dense" else cv2.calcOpticalFlowFarneback(
            prev_gray, gray, None, 0.5, 3, 15, 3, 5, 1.2, 0
        )
        prev_gray = gray

        e_val, _, kappa, a_val = extract_flow_features(flow)
        e_full.append(e_val)
        kappa_full.append(kappa)
        a_full.append(a_val)

        hsv_bgr = flow_to_hsv(flow)
        overlay_hsv = cv2.addWeighted(frame, 0.4, hsv_bgr, 0.6, 0)
        vec_overlay = draw_flow_vectors(frame, flow, step=grid, scale=scale)
        black_bg = np.zeros_like(frame)

        abs_frame = frame_offset + frame_index
        for img in (overlay_hsv, vec_overlay, hsv_bgr):
            annotate_frame_number(img, abs_frame)
        vec_only = draw_flow_vectors(black_bg, flow, step=grid, scale=scale)
        annotate_frame_number(vec_only, abs_frame)

        writers["overlay_hsv"].write(overlay_hsv)
        writers["overlay_vectors"].write(vec_overlay)
        writers["hsv_only"].write(hsv_bgr)
        writers["vectors_only"].write(vec_only)
        frame_index += 1

    cap.release()
    for wr in writers.values():
        wr.release()

    e_array = np.array(e_full, dtype=float)
    if len(e_array) > 0:
        e_max = float(np.max(e_array))
        e_std = float(np.std(e_array))
        e_rest = float(np.percentile(e_array, 30))
    else:
        e_max, e_std, e_rest = 1.0, 0.1, 0.05

    ventana_base = int(fps * 0.3)
    ventana_pausa = ventana_base if ventana_base % 2 != 0 else ventana_base + 1
    ventana_pausa = max(5, ventana_pausa)
    duracion_minima = int(fps * 0.8)
    tolerancia_mov = max(0.02, e_rest)
    min_prominencia = max(0.01, e_std * 0.25)

    frames = np.arange(len(e_full), dtype=int)
    payload_valles, e_smooth = _matlab_like_valley_detection(
        out_dir=out_dir,
        base_name=base_name,
        frames=frames,
        e_signal=e_array,
        sg_poly=4,
        sg_window=ventana_pausa,
        min_prom=min_prominencia,
        min_dist=duracion_minima,
        threshold_e=tolerancia_mov,
    )
    export_payload = build_flow_signals_export(
        e_full=e_full,
        dphi_full=None,
        kappa_full=kappa_full,
        a_full=a_full,
        valley_payload=payload_valles,
        e_smooth=e_smooth,
    )
    export_flow_signals_json(out_dir, base_name, export_payload)
    export_flow_signals_excel(out_dir, base_name, export_payload)
    valley_frames = list(payload_valles["gesture_frames"])
    crop_end = first_sustained_valley(e_smooth, tolerancia_mov, float(fps), 5.0)
    if crop_end is not None and crop_end < len(e_full) - 1:
        publish_graph_until(
            out_dir,
            base_name,
            e_full,
            e_smooth,
            kappa_full,
            a_full,
            payload_valles,
            crop_end,
        )

    intervalos_crudos: list[list[int]] = []
    if len(valley_frames) == 0:
        intervalos_crudos.append([0, frame_index])
    else:
        if valley_frames[0] > 0:
            intervalos_crudos.append([0, valley_frames[0]])
        for i in range(len(valley_frames) - 1):
            intervalos_crudos.append([valley_frames[i], valley_frames[i + 1]])
        intervalos_crudos.append([valley_frames[-1], frame_index])

    frames_minimos_clip = int(fps * 0.25)
    movimiento_minimo = float(e_max * 0.10)

    gesture_intervals: list[list[int]] = []
    for start, end in intervalos_crudos:
        duracion = end - start
        if duracion < frames_minimos_clip:
            continue
        energia_max = max(e_full[start:end]) if duracion > 0 else 0.0
        if energia_max < movimiento_minimo:
            continue
        gesture_intervals.append([start, end])

    with open(out_dir / f"{base_name}_gestures.json", "w", encoding="utf-8") as f:
        json.dump(
            {
                "video": str(video_path),
                "stats_persona": {
                    "E_max": e_max,
                    "E_std": e_std,
                    "E_descanso": e_rest,
                },
                "valles_usados": valley_frames,
                "recorte_final": crop_end,
                "intervals": gesture_intervals,
            },
            f,
            indent=4,
        )

    return gesture_intervals, crop_end


def procesar_un_video(
    src_video: Path,
    out_root: Path,
    segmentos_dir: Path,
    subcarpeta: Path,
) -> dict:
    nombre_visual = f"{subcarpeta}/{src_video.name}" if str(subcarpeta) != "." else src_video.name
    try:
        cap = cv2.VideoCapture(str(src_video))
        if not cap.isOpened():
            return {"ok": False, "name": nombre_visual, "message": "No se pudo abrir"}
        total_frames = int(cap.get(cv2.CAP_PROP_FRAME_COUNT)) or 0
        cap.release()

        if total_frames <= 1:
            return {"ok": False, "name": nombre_visual, "message": "Pocos frames"}

        start_f = 0
        end_f = total_frames - 1

        video_out_dir = out_root / subcarpeta / src_video.stem
        marks_dir = video_out_dir / "marks_outputs"
        flow_dir = video_out_dir / "flow_outputs"
        marks_dir.mkdir(parents=True, exist_ok=True)
        flow_dir.mkdir(parents=True, exist_ok=True)

        video_segmentos_dir = segmentos_dir / subcarpeta
        video_segmentos_dir.mkdir(parents=True, exist_ok=True)

        trimmed_name = f"{src_video.stem}_trim_{start_f}_{end_f}.mp4"
        trimmed_path = str(marks_dir / trimmed_name)
        both_seg_path = str(marks_dir / "both_hands_segmented.mp4")
        flow_base = f"{src_video.stem}_trim_{start_f}_{end_f}_flow"

        trim_video_to_file(str(src_video), start_f, end_f, trimmed_path)
        process_with_mediapipe(trimmed_path, marks_dir, frame_offset=0)

        intervals, crop_end = run_opticalflow_pipeline(
            video_path=both_seg_path,
            out_dir=flow_dir,
            base_name=flow_base,
            method="lk_dense",
            grid=16,
            scale=2.0,
            alpha=0.5,
            tik=3.0,
            frame_offset=0,
        )
        if crop_end is not None:
            intervals = [[start, min(end, crop_end)] for start, end in intervals if start < crop_end]

        segment_files: list[str] = []
        for seg_idx, (f_start, f_end) in enumerate(intervals, 1):
            seg_filename = video_segmentos_dir / f"{src_video.stem}_seg_{seg_idx:03d}_f{f_start}-{f_end}.mp4"
            export_segment_video(
                str(src_video),
                f_start,
                f_end,
                str(seg_filename),
                segment_index=seg_idx,
            )
            segment_files.append(str(seg_filename.relative_to(segmentos_dir)))

        return {
            "ok": True,
            "name": nombre_visual,
            "segments": len(segment_files),
            "segment_files": segment_files,
            "output_dir": str(video_out_dir),
            "crop_end": crop_end,
        }
    except Exception as exc:
        return {"ok": False, "name": nombre_visual, "message": str(exc)}


def _write_automate_status(status_path: Path | None, payload: dict) -> None:
    if status_path is None:
        return
    status_path.parent.mkdir(parents=True, exist_ok=True)
    from datetime import datetime, timezone

    payload = {**payload, "updated_at": datetime.now(timezone.utc).isoformat()}
    status_path.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")


def procesar_video_recortado(
    src_video: Path,
    start_f: int,
    end_f: int,
    out_root: Path,
    segmentos_dir: Path,
    *,
    status_path: Path | None = None,
) -> dict:
    """
    Recorta [start_f, end_f] del video fuente y ejecuta el pipeline gesture_automate
    (MediaPipe → optical flow → valles → MP4 por gesto).
    """
    src_video = Path(src_video)
    out_root = Path(out_root)
    segmentos_dir = Path(segmentos_dir)
    out_root.mkdir(parents=True, exist_ok=True)
    segmentos_dir.mkdir(parents=True, exist_ok=True)

    try:
        _write_automate_status(
            status_path,
            {"state": "running", "phase": "trim", "message": "Recortando video…"},
        )
        automate_root = out_root.parent
        pipeline_dir = automate_root / "pipeline"
        pipeline_dir.mkdir(parents=True, exist_ok=True)
        trimmed = pipeline_dir / "video_recortado.mp4"
        trim_video_to_file(str(src_video), int(start_f), int(end_f), str(trimmed))

        _write_automate_status(
            status_path,
            {
                "state": "running",
                "phase": "automate",
                "message": "MediaPipe, optical flow y segmentación de gestos…",
                "trimmed_relative": "automate/pipeline/video_recortado.mp4",
            },
        )

        result = procesar_un_video(trimmed, out_root, segmentos_dir, Path("."))
        if not result.get("ok"):
            _write_automate_status(
                status_path,
                {
                    "state": "error",
                    "phase": "error",
                    "message": str(result.get("message") or "Error en automate"),
                },
            )
            return result

        crop_end = result.get("crop_end")
        final_end = None
        if crop_end is not None:
            final_end = int(start_f) + int(crop_end)
            replaced = trimmed.with_name(trimmed.stem + ".crop.mp4")
            trim_video_to_file(str(src_video), int(start_f), final_end, str(replaced))
            replaced.replace(trimmed)

        segment_entries: list[dict] = []
        for rel in result.get("segment_files") or []:
            rel_str = str(rel).replace("\\", "/")
            segment_entries.append(
                {
                    "relative": "automate/segmentos/" + rel_str.lstrip("/"),
                    "name": Path(rel_str).name,
                }
            )

        if final_end is None:
            done_message = "Segmentos generados. No hubo un valle de 5 segundos; el recorte queda en el frame que marcaste."
        else:
            done_message = f"Recorte final en el frame {final_end}, al empezar el valle de 5 segundos."

        done_status = {
            "state": "done",
            "phase": "done",
            "message": done_message,
            "segments_count": len(segment_entries),
            "segment_files": segment_entries,
            "trimmed_relative": "automate/pipeline/video_recortado.mp4",
        }
        if final_end is not None:
            done_status["final_end"] = final_end

        _write_automate_status(status_path, done_status)
        result["status"] = "ok"
        result["segment_entries"] = segment_entries
        return result
    except Exception as exc:
        _write_automate_status(
            status_path,
            {"state": "error", "phase": "error", "message": str(exc)},
        )
        return {"ok": False, "message": str(exc)}


def run_batch(
    input_dir: Path,
    segmentos_dir: Path,
    out_root: Path,
    *,
    max_workers: int = 3,
) -> dict:
    import concurrent.futures

    input_dir = Path(input_dir)
    segmentos_dir = Path(segmentos_dir)
    out_root = Path(out_root)

    input_dir.mkdir(parents=True, exist_ok=True)
    segmentos_dir.mkdir(parents=True, exist_ok=True)
    out_root.mkdir(parents=True, exist_ok=True)

    video_files = [
        f for f in input_dir.rglob("*") if f.is_file() and f.suffix.lower() in VIDEO_EXTENSIONS
    ]

    if not video_files:
        return {
            "status": "ok",
            "videos_found": 0,
            "results": [],
            "message": f"No hay videos en {input_dir}",
        }

    workers = max(1, min(int(max_workers), 8))
    results: list[dict] = []

    with concurrent.futures.ProcessPoolExecutor(max_workers=workers) as executor:
        futures = {}
        for video in video_files:
            subcarpeta = video.parent.relative_to(input_dir)
            futures[
                executor.submit(procesar_un_video, video, out_root, segmentos_dir, subcarpeta)
            ] = video

        for futuro in concurrent.futures.as_completed(futures):
            results.append(futuro.result())

    ok_count = sum(1 for r in results if r.get("ok"))
    seg_total = sum(int(r.get("segments") or 0) for r in results if r.get("ok"))

    return {
        "status": "ok",
        "videos_found": len(video_files),
        "videos_ok": ok_count,
        "segments_total": seg_total,
        "results": results,
        "input_dir": str(input_dir.resolve()),
        "segmentos_dir": str(segmentos_dir.resolve()),
        "output_dir": str(out_root.resolve()),
    }
