from pathlib import Path

import cv2

from videocore.models import ExitCode, VideoMetadata


class VideoProcessor:
    """Extrae metadatos de video usando OpenCV (sin GUI)."""

    SUPPORTED_EXTENSIONS = {".mp4", ".MP4"}

    def validate_input(self, input_path: Path) -> ExitCode | None:
        """Valida existencia y formato del archivo. Retorna ExitCode si hay error."""
        if not input_path.exists():
            return ExitCode.FILE_NOT_FOUND
        if not input_path.is_file():
            return ExitCode.INVALID_FORMAT
        if input_path.suffix not in self.SUPPORTED_EXTENSIONS:
            return ExitCode.INVALID_FORMAT
        return None

    def extract_metadata(self, input_path: Path) -> VideoMetadata:
        """Extrae duración, FPS, frames y resolución del video."""
        cap = cv2.VideoCapture(str(input_path))

        if not cap.isOpened():
            raise ValueError(f"No se pudo abrir el video: {input_path.name}")

        try:
            fps = cap.get(cv2.CAP_PROP_FPS)
            frame_count = int(cap.get(cv2.CAP_PROP_FRAME_COUNT))
            width = int(cap.get(cv2.CAP_PROP_FRAME_WIDTH))
            height = int(cap.get(cv2.CAP_PROP_FRAME_HEIGHT))

            if fps <= 0 or width <= 0 or height <= 0:
                raise ValueError("Metadatos inválidos o incompletos")

            duration_seconds = round(frame_count / fps, 2) if fps > 0 else 0.0

            return VideoMetadata(
                video_name=input_path.name,
                duration_seconds=duration_seconds,
                fps=round(fps, 2),
                frame_count=frame_count,
                width=width,
                height=height,
            )
        finally:
            cap.release()
