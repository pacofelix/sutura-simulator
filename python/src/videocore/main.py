"""
VideoCore CLI — embebido en el plugin WordPress.

WordPress (PHP) invoca este módulo vía proc_open:
  {plugin}/python/.venv/bin/python -m videocore.main --input ... --output ...

Los logs y JSON de salida se escriben en wp-content/uploads/videocore/
para persistir entre actualizaciones del plugin.
"""

import argparse
import json
import sys
from pathlib import Path

from videocore.logger import setup_logger
from videocore.models import ErrorResult, ExitCode
from videocore.processor import VideoProcessor


def parse_args() -> argparse.Namespace:
    parser = argparse.ArgumentParser(
        description="Extrae metadatos de video MP4 (headless, Linux)"
    )
    parser.add_argument(
        "--input", "-i", required=True, type=Path, help="Ruta al archivo MP4"
    )
    parser.add_argument(
        "--output", "-o", required=True, type=Path, help="Ruta al JSON de salida"
    )
    parser.add_argument(
        "--log-dir",
        type=Path,
        default=Path("logs"),
        help="Directorio de logs (default: logs/)",
    )
    return parser.parse_args()


def write_json(path: Path, data: dict[str, object]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    path.write_text(json.dumps(data, indent=2, default=str), encoding="utf-8")


def main() -> int:
    args = parse_args()
    logger = setup_logger(args.log_dir)
    processor = VideoProcessor()

    logger.info("Inicio procesamiento: %s", args.input)

    validation_error = processor.validate_input(args.input)
    if validation_error is not None:
        logger.error(
            "Validación fallida: %s (code=%s)", args.input, validation_error.value
        )
        write_json(
            args.output,
            ErrorResult(message=f"Error de validación: {args.input}").model_dump(
                mode="json"
            ),
        )
        return validation_error.value

    try:
        metadata = processor.extract_metadata(args.input)
        write_json(args.output, metadata.model_dump(mode="json"))
        logger.info("Procesamiento exitoso → %s", args.output)
        return ExitCode.SUCCESS.value

    except ValueError as exc:
        logger.error("Formato inválido: %s", exc)
        write_json(
            args.output, ErrorResult(message=str(exc)).model_dump(mode="json")
        )
        return ExitCode.INVALID_FORMAT.value

    except Exception as exc:
        logger.exception("Error interno: %s", exc)
        write_json(
            args.output,
            ErrorResult(message="Error interno del procesador").model_dump(mode="json"),
        )
        return ExitCode.INTERNAL_ERROR.value


if __name__ == "__main__":
    sys.exit(main())
