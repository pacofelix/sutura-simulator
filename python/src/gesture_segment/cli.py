#!/usr/bin/env python3
"""CLI: info | preview | run | pause (JSON en stdout)."""

from __future__ import annotations

import argparse
import json
import sys
from pathlib import Path

from gesture_segment import pipeline


def _print_json(payload: dict) -> None:
    sys.stdout.write(json.dumps(payload, ensure_ascii=False) + "\n")
    sys.stdout.flush()


def cmd_info(args: argparse.Namespace) -> int:
    info = pipeline.video_info(args.input)
    _print_json({"status": "ok", **info})
    return 0


def cmd_preview(args: argparse.Namespace) -> int:
    pipeline.export_preview_frame(args.input, int(args.frame), args.output)
    _print_json({"status": "ok", "frame": int(args.frame), "output": args.output})
    return 0


def cmd_pause(args: argparse.Namespace) -> int:
    mark = pipeline.find_hold_pause(args.input, float(args.seconds))
    _print_json({"status": "ok", **mark})
    return 0


def cmd_manual_valleys(args: argparse.Namespace) -> int:
    info = pipeline.export_manual_valley_signals(args.signals, args.output)
    _print_json(info)
    return 0


def cmd_run(args: argparse.Namespace) -> int:
    out_dir = Path(args.output_dir)
    result = pipeline.run_full_pipeline(
        video_path=args.input,
        output_root=out_dir,
        start_f=int(args.start),
        end_f=int(args.end),
        method=args.method,
        grid=int(args.grid),
        scale=float(args.scale),
        alpha=float(args.alpha),
        tik=float(args.tik),
    )
    manifest = out_dir / "manifest.json"
    manifest.write_text(json.dumps(result, ensure_ascii=False, indent=2), encoding="utf-8")
    _print_json({"status": "ok", **result})
    return 0


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(prog="gesture_segment")
    sub = parser.add_subparsers(dest="command", required=True)

    p_info = sub.add_parser("info", help="Metadatos del video")
    p_info.add_argument("--input", required=True)

    p_prev = sub.add_parser("preview", help="Exporta un frame a JPG")
    p_prev.add_argument("--input", required=True)
    p_prev.add_argument("--frame", type=int, required=True)
    p_prev.add_argument("--output", required=True)

    p_pause = sub.add_parser("pause", help="Inicio en el sonido y final en la pausa larga")
    p_pause.add_argument("--input", required=True)
    p_pause.add_argument("--seconds", type=float, default=5.0)

    p_manual = sub.add_parser(
        "manual-valleys",
        help="Valles del método manual sobre un JSON de señales, sin reprocesar el video",
    )
    p_manual.add_argument("--signals", required=True)
    p_manual.add_argument("--output", required=True)

    p_run = sub.add_parser("run", help="Pipeline completo")
    p_run.add_argument("--input", required=True)
    p_run.add_argument("--output-dir", required=True)
    p_run.add_argument("--start", type=int, required=True)
    p_run.add_argument("--end", type=int, required=True)
    p_run.add_argument("--method", default="lk_dense", choices=("lk_dense", "farneback"))
    p_run.add_argument("--grid", type=int, default=16)
    p_run.add_argument("--scale", type=float, default=2.0)
    p_run.add_argument("--alpha", type=float, default=0.5)
    p_run.add_argument("--tik", type=float, default=3.0)

    return parser


def main(argv: list[str] | None = None) -> int:
    parser = build_parser()
    args = parser.parse_args(argv)
    try:
        if args.command == "info":
            return cmd_info(args)
        if args.command == "preview":
            return cmd_preview(args)
        if args.command == "pause":
            return cmd_pause(args)
        if args.command == "manual-valleys":
            return cmd_manual_valleys(args)
        if args.command == "run":
            return cmd_run(args)
    except Exception as exc:  # noqa: BLE001 — CLI must report errors as JSON
        _print_json({"status": "error", "message": str(exc)})
        return 3
    _print_json({"status": "error", "message": "Comando desconocido"})
    return 3


if __name__ == "__main__":
    raise SystemExit(main())
