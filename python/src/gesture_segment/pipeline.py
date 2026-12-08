"""Pipeline headless: recorte, MediaPipe, optical flow (servidor / CLI)."""
from __future__ import annotations

import os
from collections.abc import Callable
os.environ["TF_CPP_MIN_LOG_LEVEL"] = "2"
os.environ.setdefault("MPLBACKEND", "Agg")

import matplotlib
matplotlib.use("Agg")


import time
import json
from pathlib import Path

import cv2
import numpy as np
import mediapipe as mp
from scipy.signal import find_peaks, savgol_filter
import matplotlib.pyplot as plt


# ============================================================
# ------------------ UTILIDADES BÁSICAS -----------------------
# ============================================================

def as_gray(frame):
    if frame.ndim == 3:
        return cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY)
    return frame


def annotate_frame_number(frame_bgr, frame_number: int, margin: int = 12):
    """Superpone el índice de fotograma (esquina superior derecha)."""
    return put_frame_text_top_right(frame_bgr, f"Frame: {int(frame_number)}", margin=margin)


def put_frame_text_top_right(frame_bgr, text, margin=12):
    """Texto con fondo negro esquina superior derecha."""
    h, w = frame_bgr.shape[:2]
    font = cv2.FONT_HERSHEY_SIMPLEX
    font_scale = 0.8
    thickness = 2

    (tw, th), baseline = cv2.getTextSize(text, font, font_scale, thickness)
    x = w - tw - margin
    y = margin + th

    cv2.rectangle(
        frame_bgr,
        (x - 6, y - th - 6),
        (x + tw + 6, y + baseline + 6),
        (0, 0, 0),
        -1
    )
    cv2.putText(frame_bgr, text, (x, y), font, font_scale, (255, 255, 255), thickness, cv2.LINE_AA)
    return frame_bgr


# ============================================================
# ------------------ RECORTE A ARCHIVO ------------------------
# ============================================================

def trim_video_to_file(
    src_path: str,
    start_f: int,
    end_f: int,
    dst_path: str,
    *,
    label_builder: Callable[[int, int], str] | None = None,
):
    """
    Recorta [start_f, end_f] inclusive. Superpone texto por frame.

    label_builder(abs_frame, local_index) → texto; si es None → "Frame: {local_index}" (0 = primer frame del recorte).
    """
    cap = cv2.VideoCapture(src_path)
    if not cap.isOpened():
        raise RuntimeError(f"No se pudo abrir el video: {src_path}")

    total_frames = int(cap.get(cv2.CAP_PROP_FRAME_COUNT)) or 0
    fps = cap.get(cv2.CAP_PROP_FPS) or 30.0
    w = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH))
    h = int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT))

    if total_frames > 0:
        start_f = max(0, min(start_f, total_frames - 1))
        end_f = max(0, min(end_f, total_frames - 1))

    if end_f < start_f:
        cap.release()
        raise ValueError("El frame final no puede ser menor que el frame inicial.")

    fourcc = cv2.VideoWriter_fourcc(*"mp4v")
    out = cv2.VideoWriter(dst_path, fourcc, fps, (w, h))
    if not out.isOpened():
        cap.release()
        raise RuntimeError(f"No se pudo crear el archivo de salida: {dst_path}")

    cap.set(cv2.CAP_PROP_POS_FRAMES, start_f)

    to_write = end_f - start_f + 1
    written = 0
    while written < to_write:
        ok, frame = cap.read()
        if not ok:
            break

        abs_frame = start_f + written
        if label_builder is not None:
            frame = put_frame_text_top_right(frame, label_builder(abs_frame, written))
        else:
            frame = annotate_frame_number(frame, written)
        out.write(frame)

        written += 1

    cap.release()
    out.release()


# ============================================================
# ------------------ MEDIAPIPE + MÁSCARAS ---------------------
# ============================================================

def smooth_point(key, new_point, alpha, smooth_dict):
    new_point = np.array(new_point, dtype=float)
    if key not in smooth_dict:
        smooth_dict[key] = new_point
    else:
        smooth_dict[key] = alpha * new_point + (1 - alpha) * smooth_dict[key]
    return smooth_dict[key]


def assign_hands_by_position(multi_hand_landmarks):
    if len(multi_hand_landmarks) < 2:
        return multi_hand_landmarks
    centers = []
    for hand in multi_hand_landmarks:
        xs = [lm.x for lm in hand.landmark]
        centers.append(np.mean(xs))
    ordered = sorted(zip(centers, multi_hand_landmarks), key=lambda x: x[0])
    return [ordered[0][1], ordered[1][1]]


def get_mp_styles(label: str):
    mp_drawing = mp.solutions.drawing_utils
    if label == "Left":
        lm = mp_drawing.DrawingSpec(color=(80, 220, 80), thickness=2, circle_radius=3)
        conn = mp_drawing.DrawingSpec(color=(60, 180, 60), thickness=2)
    else:
        lm = mp_drawing.DrawingSpec(color=(60, 80, 220), thickness=2, circle_radius=3)
        conn = mp_drawing.DrawingSpec(color=(50, 60, 180), thickness=2)
    return lm, conn


def build_hand_mask(hand_landmarks, image_w, image_h, connections, radius=25, thickness=25):
    mask = np.zeros((image_h, image_w), dtype=np.uint8)

    for lm in hand_landmarks.landmark:
        cx = int(lm.x * image_w)
        cy = int(lm.y * image_h)
        cv2.circle(mask, (cx, cy), radius, 255, -1)

    for a, b in connections:
        lm1 = hand_landmarks.landmark[a]
        lm2 = hand_landmarks.landmark[b]
        p1 = (int(lm1.x * image_w), int(lm1.y * image_h))
        p2 = (int(lm2.x * image_w), int(lm2.y * image_h))
        cv2.line(mask, p1, p2, 255, thickness)

    return mask


def _require_mediapipe_solutions() -> None:
    if not hasattr(mp, "solutions"):
        raise RuntimeError(
            "MediaPipe sin mp.solutions (wheel >=0.10.30). "
            "Reinstala con: cd python && bash install.sh "
            "(usa mediapipe 0.10.14–0.10.21)."
        )


def process_with_mediapipe(
    input_video_path: str,
    output_dir: Path,
    alpha=0.3,         # fijo (no expuesto)
    det_conf=0.5,      # fijo (no expuesto)
    trk_conf=0.5,      # fijo (no expuesto)
    frame_offset: int = 0,
):
    output_dir.mkdir(parents=True, exist_ok=True)
    _require_mediapipe_solutions()

    mp_hands = mp.solutions.hands
    mp_drawing = mp.solutions.drawing_utils

    hands = mp_hands.Hands(
        static_image_mode=False,
        max_num_hands=2,
        min_detection_confidence=det_conf,
        min_tracking_confidence=trk_conf
    )

    cap = cv2.VideoCapture(input_video_path)
    if not cap.isOpened():
        hands.close()
        raise RuntimeError(f"No se pudo abrir el video: {input_video_path}")

    w = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH))
    h = int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT))
    fps = cap.get(cv2.CAP_PROP_FPS) or 25.0

    fourcc = cv2.VideoWriter_fourcc(*"mp4v")

    out_both = cv2.VideoWriter(str(output_dir / "salida_marks_suave.mp4"), fourcc, fps, (w, h))
    out_left = cv2.VideoWriter(str(output_dir / "left_hand_marks.mp4"), fourcc, fps, (w, h))
    out_right = cv2.VideoWriter(str(output_dir / "right_hand_marks.mp4"), fourcc, fps, (w, h))

    seg_left = cv2.VideoWriter(str(output_dir / "left_hand_segmented.mp4"), fourcc, fps, (w, h))
    seg_right = cv2.VideoWriter(str(output_dir / "right_hand_segmented.mp4"), fourcc, fps, (w, h))
    seg_both = cv2.VideoWriter(str(output_dir / "both_hands_segmented.mp4"), fourcc, fps, (w, h))

    smooth_landmarks = {}
    frame_index = 0

    while True:
        ok, frame = cap.read()
        if not ok:
            break

        # preprocesado (igual que tu script)
        frame_blur = cv2.GaussianBlur(frame, (5, 5), 0)
        lab = cv2.cvtColor(frame_blur, cv2.COLOR_BGR2LAB)
        l, a, b = cv2.split(lab)
        clahe = cv2.createCLAHE(clipLimit=3.0, tileGridSize=(8, 8))
        l2 = clahe.apply(l)
        lab2 = cv2.merge((l2, a, b))
        frame_eq = cv2.cvtColor(lab2, cv2.COLOR_LAB2BGR)
        frame_rgb = cv2.cvtColor(frame_eq, cv2.COLOR_BGR2RGB)

        result = hands.process(frame_rgb)

        black_both = np.zeros_like(frame)
        black_left = np.zeros_like(frame)
        black_right = np.zeros_like(frame)

        mask_left = np.zeros((h, w), dtype=np.uint8)
        mask_right = np.zeros((h, w), dtype=np.uint8)

        if result.multi_hand_landmarks:
            assigned_hands = assign_hands_by_position(result.multi_hand_landmarks)

            for idx, hand_landmarks in enumerate(assigned_hands):
                label = "Left" if idx == 0 else "Right"

                # suavizado landmarks
                for i, lm in enumerate(hand_landmarks.landmark):
                    key = f"{label}_{i}"
                    sm = smooth_point(key, (lm.x, lm.y, lm.z), alpha, smooth_landmarks)
                    lm.x, lm.y, lm.z = sm

                lm_spec, conn_spec = get_mp_styles(label)
                mp_drawing.draw_landmarks(
                    black_both, hand_landmarks, mp_hands.HAND_CONNECTIONS,
                    lm_spec, conn_spec
                )

                if label == "Left":
                    mp_drawing.draw_landmarks(black_left, hand_landmarks, mp_hands.HAND_CONNECTIONS, lm_spec, conn_spec)
                else:
                    mp_drawing.draw_landmarks(black_right, hand_landmarks, mp_hands.HAND_CONNECTIONS, lm_spec, conn_spec)

                mask = build_hand_mask(hand_landmarks, w, h, mp_hands.HAND_CONNECTIONS)
                if label == "Left":
                    mask_left = cv2.bitwise_or(mask_left, mask)
                else:
                    mask_right = cv2.bitwise_or(mask_right, mask)

        seg_left_frame = cv2.bitwise_and(frame, frame, mask=mask_left)
        seg_right_frame = cv2.bitwise_and(frame, frame, mask=mask_right)
        seg_both_frame = cv2.bitwise_or(seg_left_frame, seg_right_frame)

        abs_frame = frame_offset + frame_index
        for img in (black_both, black_left, black_right):
            annotate_frame_number(img, abs_frame)

        out_both.write(black_both)
        out_left.write(black_left)
        out_right.write(black_right)

        seg_left.write(seg_left_frame)
        seg_right.write(seg_right_frame)
        seg_both.write(seg_both_frame)

        frame_index += 1

    cap.release()
    out_both.release()
    out_left.release()
    out_right.release()
    seg_left.release()
    seg_right.release()
    seg_both.release()
    hands.close()


# ============================================================
# ------------------ OPTICAL FLOW (LK/FARN) -------------------
# ============================================================

def circular_mean(angles):
    if len(angles) == 0:
        return 0.0, 0.0
    s = np.sin(angles).mean()
    c = np.cos(angles).mean()
    ang = np.arctan2(s, c)
    kappa = np.sqrt(s * s + c * c)
    return ang, kappa


def angular_dist(a, b):
    d = (a - b + np.pi) % (2 * np.pi) - np.pi
    return abs(d)


def extract_flow_features(flow, mag_thresh=None):
    u = flow[..., 0]
    v = flow[..., 1]
    mag, ang = cv2.cartToPolar(u, v, angleInDegrees=False)
    if mag_thresh is None:
        mag_thresh = np.percentile(mag, 80)

    moving = mag > mag_thresh
    if moving.sum() == 0:
        return 0.0, 0.0, 0.0, 0.0

    E = float(np.median(mag[moving]))
    A = float(moving.mean())
    phi, kappa = circular_mean(ang[moving])
    return E, phi, kappa, A


def flow_to_hsv(flow, clip_mag=None):
    u, v = flow[..., 0], flow[..., 1]
    mag, ang = cv2.cartToPolar(u, v, angleInDegrees=True)
    if clip_mag is not None and clip_mag > 0:
        mag = np.clip(mag, 0, clip_mag)
    h = (ang / 2)
    s = np.ones_like(h) * 255
    m_norm = cv2.normalize(mag, None, 0, 255, cv2.NORM_MINMAX)
    hsv = np.stack([h, s, m_norm], axis=-1).astype(np.uint8)
    return cv2.cvtColor(hsv, cv2.COLOR_HSV2BGR)


def draw_flow_vectors(bg_img, flow, step=16, scale=1.0, color=(0, 255, 0)):
    h, w = bg_img.shape[:2]
    vis = bg_img.copy()
    for y in range(step // 2, h, step):
        for x in range(step // 2, w, step):
            fx, fy = flow[y, x]
            if fx == 0 and fy == 0:
                continue
            end = (int(x + scale * fx), int(y + scale * fy))
            cv2.arrowedLine(vis, (x, y), end, color, 1, tipLength=0.3)
            cv2.circle(vis, (x, y), 1, (0, 0, 255), -1)
    return vis


def compute_gradients(prev_gray, gray):
    Ix = cv2.Sobel(gray, cv2.CV_32F, 1, 0, ksize=3, scale=1/8.0)
    Iy = cv2.Sobel(gray, cv2.CV_32F, 0, 1, ksize=3, scale=1/8.0)
    It = (gray.astype(np.float32) - prev_gray.astype(np.float32))
    return Ix, Iy, It


class LKDenseEstimator:
    def __init__(self, alpha_m=0.5, tikhonov=3.0, gauss_ksize=9, gauss_sigma=2.0, grad_temporal=True):
        self.alpha_m = float(alpha_m)
        self.tikhonov = float(tikhonov)
        self.gauss_ksize = int(gauss_ksize) if int(gauss_ksize) % 2 == 1 else int(gauss_ksize) + 1
        self.gauss_sigma = float(gauss_sigma)
        self.grad_temporal = bool(grad_temporal)

        self._m200 = None
        self._m020 = None
        self._m110 = None
        self._m101 = None
        self._m011 = None

        self._Ix_prev = None
        self._Iy_prev = None
        self._It_prev = None

    def _gauss_blur(self, x):
        return cv2.GaussianBlur(x, (self.gauss_ksize, self.gauss_ksize), self.gauss_sigma, borderType=cv2.BORDER_REFLECT)

    def estimate(self, prev_gray, gray):
        Ix, Iy, It = compute_gradients(prev_gray, gray)

        if self.grad_temporal and self._Ix_prev is not None:
            ag = np.sqrt(self.alpha_m)
            Ix = ag * self._Ix_prev + (1.0 - ag) * Ix
            Iy = ag * self._Iy_prev + (1.0 - ag) * Iy
            It = ag * self._It_prev + (1.0 - ag) * It

        Ixx = Ix * Ix
        Iyy = Iy * Iy
        Ixy = Ix * Iy
        Ixt = Ix * It
        Iyt = Iy * It

        m200_new = self._gauss_blur(Ixx) + self.tikhonov
        m020_new = self._gauss_blur(Iyy) + self.tikhonov
        m110_new = self._gauss_blur(Ixy)
        m101_new = self._gauss_blur(Ixt)
        m011_new = self._gauss_blur(Iyt)

        if self._m200 is None:
            self._m200 = m200_new
            self._m020 = m020_new
            self._m110 = m110_new
            self._m101 = m101_new
            self._m011 = m011_new
        else:
            a = self.alpha_m
            self._m200 = a * self._m200 + (1 - a) * m200_new
            self._m020 = a * self._m020 + (1 - a) * m020_new
            self._m110 = a * self._m110 + (1 - a) * m110_new
            self._m101 = a * self._m101 + (1 - a) * m101_new
            self._m011 = a * self._m011 + (1 - a) * m011_new

        S_det = (self._m020 * self._m200 - self._m110 * self._m110) + 1e-12
        u = (self._m011 * self._m110 - self._m020 * self._m101) / S_det
        v = (self._m101 * self._m110 - self._m200 * self._m011) / S_det

        flow = np.dstack([u, v]).astype(np.float32)
        self._Ix_prev, self._Iy_prev, self._It_prev = Ix, Iy, It
        return flow


def farneback_flow(prev_gray, gray):
    return cv2.calcOpticalFlowFarneback(
        prev_gray, gray, None,
        pyr_scale=0.5, levels=3, winsize=15,
        iterations=3, poly_n=5, poly_sigma=1.2, flags=0
    )


def build_writers(out_dir, base, fps, size):
    fourcc = cv2.VideoWriter_fourcc(*'mp4v')
    w, h = size
    out_dir = Path(out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)

    paths = {
        "overlay_hsv": out_dir / f"{base}_overlay_hsv.mp4",
        "overlay_vectors": out_dir / f"{base}_overlay_vectors.mp4",
        "hsv_only": out_dir / f"{base}_hsv_only.mp4",
        "vectors_only": out_dir / f"{base}_vectors_only.mp4",
    }
    writers = {k: cv2.VideoWriter(str(p), fourcc, fps, (w, h)) for k, p in paths.items()}
    return writers, paths


def matlab_like_valley_detection(out_dir, base_name, frames, E,
                                sg_poly=3, sg_window=21,
                                minProm=0.09, minDist=30, threshold_E=0.05):
    out_dir = Path(out_dir)
    out_dir.mkdir(parents=True, exist_ok=True)

    frames = np.asarray(frames).ravel()
    E = np.asarray(E, dtype=float).ravel()

    # suavizado SG (como en tu MATLAB)
    w = int(sg_window)
    if w % 2 == 0:
        w += 1
    if w < int(sg_poly) + 2:
        w = int(sg_poly) + 2
        if w % 2 == 0:
            w += 1
    E_s = savgol_filter(E, window_length=w, polyorder=int(sg_poly))
    smooth_tag = f"sgolay(p={sg_poly}, w={w})"

    peaks, _ = find_peaks(-E_s, prominence=float(minProm), distance=int(minDist))
    valid = E_s[peaks] < float(threshold_E)
    peaks_filt = peaks[valid]

    payload = {
        "smoothing": "sgolay",
        "smoothing_detail": smooth_tag,
        "minProm": float(minProm),
        "minDist": int(minDist),
        "threshold_E": float(threshold_E),
        "gesture_frames_raw": frames[peaks].astype(int).tolist(),
        "gesture_frames": frames[peaks_filt].astype(int).tolist(),
        "peaks_idx": peaks.astype(int).tolist(),
        "peaks_filt_idx": peaks_filt.astype(int).tolist(),
    }

    valleys_json = out_dir / f"{base_name}_valleys.json"
    with open(valleys_json, "w", encoding="utf-8") as f:
        json.dump(payload, f, indent=4)

    fig = plt.figure()
    plt.plot(frames, E, linewidth=1, color=(0.7, 0.7, 0.7))
    plt.plot(frames, E_s, linewidth=2)
    plt.scatter(frames[peaks_filt], E_s[peaks_filt], s=80)
    plt.legend(["E original", "E suavizada", f"Valles válidos (E<{threshold_E})"], loc="best")
    plt.xlabel("Frame")
    plt.ylabel("Energía del movimiento")
    plt.title(f"Detección de gestos basada en valles de E | {smooth_tag}")
    plt.grid(True)
    plot_path = out_dir / f"{base_name}_valleys_plot.png"
    fig.savefig(plot_path, dpi=160, bbox_inches="tight")
    plt.close(fig)

    return payload, E_s


# Constantes con las que el pipeline manual parte la curva. No son los
# argumentos por defecto de matlab_like_valley_detection.
MANUAL_VALLEY_SG_POLY = 4
MANUAL_VALLEY_SG_WINDOW = 7
MANUAL_VALLEY_MIN_PROM = 0.05
MANUAL_VALLEY_MIN_DIST = 20
MANUAL_VALLEY_THRESHOLD = 0.05


def export_manual_valley_signals(signals_path: str, output_path: str) -> dict:
    """Valles del método manual sobre la energía ya guardada.

    No vuelve a leer el video ni sustituye el JSON automático.
    """
    src = Path(signals_path)
    raw = json.loads(src.read_text(encoding="utf-8"))
    rows = raw.get("signals") or []
    if not isinstance(rows, list) or not rows:
        raise RuntimeError("El JSON no tiene la serie de energía.")

    frames = np.asarray([int(row.get("frame", i)) for i, row in enumerate(rows)], dtype=int)
    energy = np.asarray([float(row.get("E") or 0.0) for row in rows], dtype=float)
    if len(energy) < MANUAL_VALLEY_SG_WINDOW:
        raise RuntimeError("La serie es demasiado corta para el suavizado manual.")

    out = Path(output_path)
    out.parent.mkdir(parents=True, exist_ok=True)
    payload, smooth = matlab_like_valley_detection(
        out_dir=out.parent,
        base_name=out.stem,
        frames=frames,
        E=energy,
        sg_poly=MANUAL_VALLEY_SG_POLY,
        sg_window=MANUAL_VALLEY_SG_WINDOW,
        minProm=MANUAL_VALLEY_MIN_PROM,
        minDist=MANUAL_VALLEY_MIN_DIST,
        threshold_E=MANUAL_VALLEY_THRESHOLD,
    )
    export_payload = build_flow_signals_export(
        e_full=energy.tolist(),
        dphi_full=[float(row.get("dphi") or 0.0) for row in rows],
        kappa_full=[float(row.get("kappa") or 0.0) for row in rows],
        a_full=[float(row.get("A") or 0.0) for row in rows],
        valley_payload=payload,
        e_smooth=smooth,
    )
    export_payload["method"] = "manual"
    export_payload["source_signals"] = src.name
    out.write_text(json.dumps(export_payload, indent=2, ensure_ascii=False), encoding="utf-8")
    try:
        out.chmod(0o644)
    except OSError:
        pass

    return {
        "status": "ok",
        "output": str(out),
        "frames": int(len(energy)),
        "valleys": len(payload.get("gesture_frames") or []),
        "smoothing": payload.get("smoothing_detail"),
    }


def build_flow_signals_export(
    *,
    e_full: list,
    dphi_full: list | None,
    kappa_full: list,
    a_full: list,
    valley_payload: dict,
    e_smooth: np.ndarray,
) -> dict:
    """Payload único para JSON, MySQL (vía PHP) y Excel."""
    n = len(e_full)
    peaks_idx = {int(x) for x in (valley_payload.get("peaks_idx") or [])}
    peaks_filt_idx = {int(x) for x in (valley_payload.get("peaks_filt_idx") or [])}
    dphi = dphi_full if dphi_full is not None and len(dphi_full) == n else [0.0] * n
    smooth = list(e_smooth) if len(e_smooth) == n else [float("nan")] * n

    signals = []
    for i in range(n):
        signals.append(
            {
                "frame": i,
                "E": float(e_full[i]),
                "E_smooth": float(smooth[i]) if smooth[i] == smooth[i] else None,
                "dphi": float(dphi[i]),
                "kappa": float(kappa_full[i]),
                "A": float(a_full[i]),
                "valley_peak": i in peaks_idx,
                "valley_valid": i in peaks_filt_idx,
            }
        )

    return {"valleys": valley_payload, "signals": signals}


def export_flow_signals_json(out_dir: Path, base_name: str, export_payload: dict) -> Path:
    """Siempre disponible (sin pandas). Fuente para MySQL y respaldo del Excel."""
    out_dir = Path(out_dir)
    path = out_dir / f"{base_name}_signals.json"
    with open(path, "w", encoding="utf-8") as f:
        json.dump(export_payload, f, indent=2, ensure_ascii=False)
    return path


def export_flow_signals_excel(out_dir: Path, base_name: str, export_payload: dict) -> None:
    """Excel opcional (pandas + openpyxl)."""
    try:
        import pandas as pd
    except ImportError:
        return

    signals = export_payload.get("signals") or []
    valley_payload = export_payload.get("valleys") or {}
    if not signals:
        return

    out_dir = Path(out_dir)
    df_sig = pd.DataFrame(signals)

    meta_keys = (
        "smoothing",
        "smoothing_detail",
        "minProm",
        "minDist",
        "threshold_E",
    )
    df_meta = pd.DataFrame(
        [(k, valley_payload.get(k)) for k in meta_keys if k in valley_payload],
        columns=["campo", "valor"],
    )

    gf_valid = valley_payload.get("gesture_frames") or []
    gf_raw = valley_payload.get("gesture_frames_raw") or []
    n_lists = max(len(gf_valid), len(gf_raw))
    if n_lists:
        df_lists = pd.DataFrame(
            {
                "gesture_frames": gf_valid + [None] * (n_lists - len(gf_valid)),
                "gesture_frames_raw": gf_raw + [None] * (n_lists - len(gf_raw)),
            }
        )
    else:
        df_lists = pd.DataFrame(columns=["gesture_frames", "gesture_frames_raw"])

    excel_path = out_dir / f"{base_name}_signals.xlsx"
    try:
        with pd.ExcelWriter(excel_path, engine="openpyxl") as writer:
            df_sig.to_excel(writer, sheet_name="signals", index=False)
            df_meta.to_excel(writer, sheet_name="valleys", index=False, startrow=0)
            list_start = len(df_meta) + 2
            if n_lists:
                df_lists.to_excel(writer, sheet_name="valleys", index=False, startrow=list_start)
    except Exception:
        pass


def run_opticalflow_pipeline(
    video_path: str,
    out_dir: Path,
    base_name: str,
    method: str,
    grid: int,
    scale: float,
    alpha: float,
    tik: float,
    frame_offset: int = 0,
):
    """
    Optical flow sobre video_path. Exporta:
    - base_name_overlay_hsv.mp4, overlay_vectors.mp4, hsv_only.mp4, vectors_only.mp4
    - base_name_signals.json (señales + valles, siempre)
    - base_name_signals.xlsx (opcional, si pandas)
    - base_name_gestures.json
    - base_name_valleys.json + base_name_valleys_plot.png
    """

    # Defaults internos (NO expuestos)
    MAX_HISTORY = 300
    low_energy_thr = 0.4
    dphi_thr = 0.2
    kappa_thr = 0.4
    min_gap = 5

    # Valles estilo MATLAB
    sg_poly = 4
    sg_window = 7
    minProm = 0.05
    minDist = 20
    threshold_E = 0.05

    cap = cv2.VideoCapture(video_path)
    if not cap.isOpened():
        raise RuntimeError(f"No se pudo abrir para optical flow: {video_path}")

    ok, frame0 = cap.read()
    if not ok:
        cap.release()
        raise RuntimeError("No se pudo leer el primer frame para optical flow.")

    h, w = frame0.shape[:2]
    prev_gray = as_gray(frame0)

    fps = cap.get(cv2.CAP_PROP_FPS)
    if not fps or fps < 1:
        fps = 30.0

    out_dir.mkdir(parents=True, exist_ok=True)
    writers, _ = build_writers(out_dir, base_name, fps, (w, h))

    lk = LKDenseEstimator(alpha_m=alpha, tikhonov=tik)

    frame_index = 0
    E_hist, phi_hist, kappa_hist, A_hist = [[] for _ in range(4)]
    dphi_hist = []
    segments = []
    last_cut = -10_000

    E_full, phi_full, kappa_full, A_full, dphi_full = [], [], [], [], []

    # Para que existan antes del while
    overlay_hsv = frame0.copy()
    vec_overlay = frame0.copy()

    while True:
        ok, frame = cap.read()
        if not ok:
            break

        gray = as_gray(frame)

        if method == "lk_dense":
            flow = lk.estimate(prev_gray, gray)
        else:
            flow = farneback_flow(prev_gray, gray)

        prev_gray = gray

        # features
        E, phi, kappa, A = extract_flow_features(flow)
        E_hist.append(E); phi_hist.append(phi); kappa_hist.append(kappa); A_hist.append(A)

        if len(phi_hist) > 1:
            dphi = angular_dist(phi_hist[-1], phi_hist[-2])
        else:
            dphi = 0.0
        dphi_hist.append(dphi)

        E_full.append(E); phi_full.append(phi); kappa_full.append(kappa); A_full.append(A); dphi_full.append(dphi)

        if len(E_hist) > MAX_HISTORY:
            E_hist.pop(0); phi_hist.pop(0); kappa_hist.pop(0); A_hist.pop(0); dphi_hist.pop(0)

        # cortes (tu lógica original)
        new_cut = False
        if frame_index > 3:
            cond_low_energy = E < low_energy_thr
            cond_angle_jump = dphi < dphi_thr
            cond_low_kappa = kappa > kappa_thr
            if (cond_low_energy and cond_angle_jump and cond_low_kappa):
                if frame_index - last_cut > min_gap:
                    segments.append(frame_index)
                    last_cut = frame_index
                    new_cut = True

        hsv_bgr = flow_to_hsv(flow)
        overlay_hsv = cv2.addWeighted(frame, 0.4, hsv_bgr, 0.6, 0)
        vec_overlay = draw_flow_vectors(frame, flow, step=grid, scale=scale)

        black_bg = np.zeros_like(frame)
        hsv_only = hsv_bgr
        vec_only = draw_flow_vectors(black_bg, flow, step=grid, scale=scale)

        if new_cut:
            cv2.rectangle(overlay_hsv, (0, 0), (w, h), (0, 0, 255), 6)
            cv2.rectangle(vec_overlay, (0, 0), (w, h), (0, 0, 255), 6)

        abs_frame = frame_offset + frame_index
        for img in (overlay_hsv, vec_overlay, hsv_only, vec_only):
            annotate_frame_number(img, abs_frame)

        writers["overlay_hsv"].write(overlay_hsv)
        writers["overlay_vectors"].write(vec_overlay)
        writers["hsv_only"].write(hsv_only)
        writers["vectors_only"].write(vec_only)

        frame_index += 1

    cap.release()
    for wr in writers.values():
        wr.release()

    # JSON segmentos
    gesture_intervals = []
    if len(segments) == 0:
        gesture_intervals.append([0, frame_index])
    else:
        if segments[0] > 0:
            gesture_intervals.append([0, segments[0]])
        for i in range(len(segments) - 1):
            gesture_intervals.append([segments[i], segments[i + 1]])
        gesture_intervals.append([segments[-1], frame_index])

    json_path = out_dir / f"{base_name}_gestures.json"
    with open(json_path, "w", encoding="utf-8") as f:
        json.dump({"video": video_path, "segments": segments, "intervals": gesture_intervals}, f, indent=4)

    # Valles estilo MATLAB (SG) + Excel alineado con *_valleys.json
    frames = np.arange(len(E_full), dtype=int)
    valley_payload, e_smooth = matlab_like_valley_detection(
        out_dir=out_dir,
        base_name=base_name,
        frames=frames,
        E=np.array(E_full, dtype=float),
        sg_poly=sg_poly,
        sg_window=sg_window,
        minProm=minProm,
        minDist=minDist,
        threshold_E=threshold_E,
    )
    export_payload = build_flow_signals_export(
        e_full=E_full,
        dphi_full=dphi_full,
        kappa_full=kappa_full,
        a_full=A_full,
        valley_payload=valley_payload,
        e_smooth=e_smooth,
    )
    export_flow_signals_json(out_dir, base_name, export_payload)
    export_flow_signals_excel(out_dir, base_name, export_payload)

def _smooth_motion(energies: np.ndarray, fps: float) -> np.ndarray:
    win = int(round(fps * 0.25))
    if win % 2 == 0:
        win += 1
    win = max(3, win)
    if win >= len(energies):
        return energies
    kernel = np.ones(win, dtype=float) / float(win)
    return np.convolve(energies, kernel, mode="same")


def _close_short_gaps(mask: np.ndarray, max_gap: int) -> np.ndarray:
    """Une huecos breves para que un temblor no parta la pausa."""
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


def _first_true_run(mask: np.ndarray, need: int, not_before: int) -> int | None:
    run = 0
    start = 0
    for i, flag in enumerate(mask.tolist()):
        if flag:
            if run == 0:
                start = i
            run += 1
            if run >= need and start >= not_before:
                return start
        else:
            run = 0
    return None


def find_hold_pause(video_path: str, pause_seconds: float = 5.0) -> dict:
    """Inicio en el frame 0 y final cuando empieza la pausa larga.

    La grabación ya empieza en el sonido, así que el inicio es 0. El final es
    el primer frame de la primera quietud de ``pause_seconds`` que ocurre
    después de haber habido movimiento: la espera previa no cuenta, y una
    pausa más corta entre nudos tampoco.
    """
    if pause_seconds <= 0:
        pause_seconds = 5.0

    cap = cv2.VideoCapture(video_path)
    if not cap.isOpened():
        raise RuntimeError(f"No se pudo abrir: {video_path}")

    fps = float(cap.get(cv2.CAP_PROP_FPS) or 0.0)
    if fps < 1.0:
        fps = 30.0

    energies: list[float] = []
    prev = None
    while True:
        ok, frame = cap.read()
        if not ok:
            break
        gray = cv2.cvtColor(frame, cv2.COLOR_BGR2GRAY)
        small = cv2.resize(gray, (96, 54), interpolation=cv2.INTER_AREA)
        if prev is None:
            energies.append(0.0)
        else:
            energies.append(float(np.mean(cv2.absdiff(small, prev))))
        prev = small
    cap.release()

    total = len(energies)
    last = max(0, total - 1)
    missed = {
        "found": False,
        "start": 0,
        "end": last,
        "total_frames": total,
        "fps": fps,
    }
    # El suavizado retrasa el flanco de la pausa unos 0,25 s. Se descuentan
    # para que la quietud pedida al final de la toma siga contando, y una
    # pausa más corta entre nudos no llegue al umbral.
    blur = max(1, int(round(fps * 0.25)))
    need = max(1, int(round(fps * pause_seconds)) - blur)
    active_need = max(1, int(round(fps * 0.4)))
    if total < need + active_need:
        return missed

    smooth = _smooth_motion(np.asarray(energies, dtype=float), fps)
    low = float(np.percentile(smooth, 20))
    high = float(np.percentile(smooth, 85))
    if high <= low * 1.5 and (high - low) < 1.5:
        return missed

    quiet = _close_short_gaps(smooth <= (low + 0.35 * (high - low)), max(1, int(round(fps * 0.2))))
    activity_at = _first_true_run(~quiet, active_need, 0)
    if activity_at is None:
        return missed

    pause_at = _first_true_run(quiet, need, activity_at + active_need)
    if pause_at is None:
        return missed

    return {
        "found": True,
        "start": 0,
        "end": int(pause_at),
        "total_frames": total,
        "fps": fps,
    }


def video_info(video_path: str) -> dict:
    cap = cv2.VideoCapture(video_path)
    if not cap.isOpened():
        raise RuntimeError(f"No se pudo abrir: {video_path}")
    total = int(cap.get(cv2.CAP_PROP_FRAME_COUNT)) or 0
    fps = float(cap.get(cv2.CAP_PROP_FPS) or 30.0)
    w = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH))
    h = int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT))
    cap.release()
    return {"total_frames": total, "fps": fps, "width": w, "height": h}


def export_preview_frame(video_path: str, frame_index: int, out_jpg: str) -> None:
    cap = cv2.VideoCapture(video_path)
    if not cap.isOpened():
        raise RuntimeError(f"No se pudo abrir: {video_path}")
    total = int(cap.get(cv2.CAP_PROP_FRAME_COUNT)) or 0
    if total > 0:
        frame_index = max(0, min(frame_index, total - 1))
    cap.set(cv2.CAP_PROP_POS_FRAMES, frame_index)
    ok, frame = cap.read()
    cap.release()
    if not ok:
        raise RuntimeError(f"No se pudo leer frame {frame_index}")
    cv2.imwrite(out_jpg, frame)


def run_full_pipeline(
    video_path: str,
    output_root: Path,
    start_f: int,
    end_f: int,
    method: str = "lk_dense",
    grid: int = 16,
    scale: float = 2.0,
    alpha: float = 0.5,
    tik: float = 3.0,
) -> dict:
    output_root = Path(output_root)
    output_root.mkdir(parents=True, exist_ok=True)
    trimmed = output_root / "video_recortado.mp4"
    trim_video_to_file(video_path, start_f, end_f, str(trimmed))
    marks_dir = output_root / "marks_outputs"
    flow_dir = output_root / "flow_outputs"
    # Etiquetas 0…N-1 (misma numeración que Excel / flow sobre el clip recortado).
    process_with_mediapipe(str(trimmed), marks_dir, frame_offset=0)
    both_seg = marks_dir / "both_hands_segmented.mp4"
    if not both_seg.is_file():
        raise RuntimeError("No se generó both_hands_segmented.mp4")
    run_opticalflow_pipeline(
        str(both_seg), flow_dir, "flow", method, grid, scale, alpha, tik, frame_offset=0
    )
    files = []
    for d in (marks_dir, flow_dir):
        for p in sorted(d.rglob("*")):
            if p.is_file():
                files.append(str(p.relative_to(output_root)))
    return {
        "output_root": str(output_root),
        "marks_dir": str(marks_dir),
        "flow_dir": str(flow_dir),
        "files": files,
    }
