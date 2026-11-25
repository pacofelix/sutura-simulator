from datetime import datetime, timezone
from enum import IntEnum
from typing import Literal

from pydantic import BaseModel, Field


class ExitCode(IntEnum):
    SUCCESS = 0
    FILE_NOT_FOUND = 1
    INVALID_FORMAT = 2
    INTERNAL_ERROR = 3


class VideoMetadata(BaseModel):
    """Modelo de salida JSON para metadatos de video."""

    status: Literal["success"] = "success"
    video_name: str
    duration_seconds: float = Field(ge=0)
    fps: float = Field(ge=0)
    frame_count: int = Field(ge=0)
    width: int = Field(gt=0)
    height: int = Field(gt=0)
    processed_at: datetime = Field(
        default_factory=lambda: datetime.now(timezone.utc)
    )


class ErrorResult(BaseModel):
    """Modelo de salida JSON para errores."""

    status: Literal["error"] = "error"
    message: str
    processed_at: datetime = Field(
        default_factory=lambda: datetime.now(timezone.utc)
    )
