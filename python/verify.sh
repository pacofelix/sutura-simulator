#!/usr/bin/env bash
# Diagnóstico rápido del entorno VideoCore en el servidor.
set -uo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
VENV_PY="$DIR/.venv/bin/python"

echo "=== VideoCore verify ==="
echo "Directorio: $DIR"
echo ""

if [ ! -x "$VENV_PY" ] && [ ! -f "$VENV_PY" ]; then
  echo "FAIL: No existe $VENV_PY"
  echo "Ejecuta primero: bash install.sh"
  exit 1
fi

echo "Binario: $VENV_PY"
echo "Versión: $($VENV_PY --version 2>&1)"
echo ""

echo "→ import cv2, videocore, gesture_segment"
if "$VENV_PY" -c 'import cv2, videocore, gesture_segment, gesture_automate; import mediapipe as mp; assert hasattr(mp, "solutions"); print("OK")' 2>&1; then
  echo ""
  echo "✓ Entorno Python OK (metadatos + segment + automate)"
  exit 0
fi

echo ""
echo "FAIL: No se pudieron importar los módulos."
echo "OpenCV en Linux a veces requiere librerías del sistema, por ejemplo:"
echo "  sudo yum install -y mesa-libGL libXext libSM libXrender"
echo "  # o en Debian/Ubuntu:"
echo "  sudo apt install -y libgl1-mesa-glx libglib2.0-0"
exit 1
