#!/usr/bin/env python3
"""CLI batch: equivalente a automatizar_gestos (carpetas videos_entrada → segmentos)."""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

from gesture_automate.pipeline import procesar_video_recortado, run_batch


def _print_json(payload: dict) -> None:
    sys.stdout.write(json.dumps(payload, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="gesture_automate")
    sub = parser.add_subparsers(dest="command", required=True)

    batch = sub.add_parser("batch", help="Procesar carpeta videos_entrada (recursivo)")
    batch.add_argument(
        "--input-dir",
        default="videos_entrada",
        help="Carpeta raíz con videos (mantiene subcarpetas)",
    )
    batch.add_argument(
        "--segmentos-dir",
        default="segmentos",
        help="Salida de MP4 por gesto",
    )
    batch.add_argument(
        "--output-dir",
        default="outputs_unificados",
        help="Salida marks + flow",
    )
    batch.add_argument(
        "--workers",
        type=int,
        default=3,
        help="Videos en paralelo (1–8)",
    )

    proc = sub.add_parser("process", help="Un video: recorte opcional + pipeline automate")
    proc.add_argument("--input", required=True, help="MP4 de entrada")
    proc.add_argument("--start", type=int, default=0, help="Frame inicial (inclusive)")
    proc.add_argument("--end", type=int, required=True, help="Frame final (inclusive)")
    proc.add_argument("--output-dir", required=True, help="Salida marks/flow (outputs)")
    proc.add_argument("--segmentos-dir", required=True, help="MP4 por gesto")
    proc.add_argument(
        "--status-file",
        default="",
        help="JSON de progreso (para polling desde WordPress)",
    )
    return parser


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    try:
        if args.command == "batch":
            result = run_batch(
                Path(args.input_dir),
                Path(args.segmentos_dir),
                Path(args.output_dir),
                max_workers=args.workers,
            )
            _print_json(result)
            return 0
        if args.command == "process":
            status = Path(args.status_file) if args.status_file else None
            result = procesar_video_recortado(
                Path(args.input),
                int(args.start),
                int(args.end),
                Path(args.output_dir),
                Path(args.segmentos_dir),
                status_path=status,
            )
            _print_json({"status": "ok" if result.get("ok") else "error", **result})
            return 0 if result.get("ok") else 3
    except Exception as exc:
        _print_json({"status": "error", "message": str(exc)})
        return 3
    _print_json({"status": "error", "message": "Comando desconocido"})
    return 3


if __name__ == "__main__":
    raise SystemExit(main())
