#!/usr/bin/env bash
# Instala el entorno Python embebido del plugin VideoCore.
# Compatible con cPanel / CloudLinux (alt-python).
set -euo pipefail

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$DIR"

find_python311() {
  local candidates=(
    "${PYTHON:-}"
    "python3.11"
    "/opt/alt/python311/bin/python3.11"
    "/opt/alt/python-internal/bin/python3.11"
    "/usr/bin/python3.11"
    "/usr/local/bin/python3.11"
    "/opt/alt/python312/bin/python3.12"
    "/usr/bin/python3.12"
  )

  for bin in "${candidates[@]}"; do
    [ -z "$bin" ] && continue
    if [ -x "$bin" ] || command -v "$bin" &>/dev/null; then
      if "$bin" -c 'import sys; raise SystemExit(0 if sys.version_info >= (3, 11) else 1)' 2>/dev/null; then
        echo "$bin"
        return 0
      fi
    fi
  done

  return 1
}

echo "=== VideoCore install.sh ==="

if ! PYTHON_BIN="$(find_python311)"; then
  echo "ERROR: No se encontró Python 3.11+ en este servidor." >&2
  echo "" >&2
  echo "Detectado por defecto: $(python3 --version 2>&1 || echo 'python3 no disponible')" >&2
  echo "" >&2
  echo "En cPanel / CloudLinux, prueba en Terminal:" >&2
  echo "  ls /opt/alt/python311/bin/python3.11" >&2
  echo "  ls /opt/alt/python*/bin/python3*" >&2
  echo "" >&2
  echo "Si existe 3.11:" >&2
  echo "  cd $DIR" >&2
  echo "  rm -rf .venv" >&2
  echo "  PYTHON=/opt/alt/python311/bin/python3.11 bash install.sh" >&2
  echo "" >&2
  echo "Si no existe: cPanel → Setup Python App → instala Python 3.11" >&2
  echo "  o pide a soporte que habilite Python 3.11 (VideoCore no funciona con 3.9)." >&2
  exit 1
fi

echo "→ Usando: $($PYTHON_BIN --version 2>&1)"
echo "→ Directorio: $DIR"

if [ -d ".venv" ]; then
  echo "→ Eliminando .venv anterior (puede estar corrupto)..."
  rm -rf .venv
fi

echo "→ Creando venv..."
if ! "$PYTHON_BIN" -m venv .venv; then
  echo "ERROR: falló python -m venv. Prueba:" >&2
  echo "  $PYTHON_BIN -m pip install --user virtualenv" >&2
  echo "  $PYTHON_BIN -m virtualenv .venv" >&2
  exit 1
fi

if [ ! -x ".venv/bin/python" ] && [ ! -f ".venv/bin/python" ]; then
  echo "ERROR: .venv incompleto (falta .venv/bin/python)." >&2
  exit 1
fi

PY=".venv/bin/python"
"$PY" -m pip install --upgrade pip
"$PY" -m pip install opencv-python-headless pydantic numpy "mediapipe>=0.10.14,<=0.10.21" scipy matplotlib Pillow imageio-ffmpeg
"$PY" -m pip install 'numpy>=1.26,<2.0' 'pandas>=2.2,<2.3' 'openpyxl>=3.1' \
  || echo "→ (opcional) pandas/openpyxl no instalados — sin Excel; JSON + MySQL siguen disponibles"
"$PY" -m pip install -e .

chmod -R a+rX .venv 2>/dev/null || true
chmod +x .venv/bin/python .venv/bin/python3 2>/dev/null || true

echo ""
echo "✓ VideoCore Python listo."
echo "  Binario: $DIR/.venv/bin/python"
echo ""
echo "Verificar:"
echo "  $DIR/.venv/bin/python -c 'import cv2, videocore, gesture_segment, gesture_automate; print(\"OK\")'"
echo ""
echo "WordPress (wp-config.php o Ajustes → VideoCore):"
echo "  $DIR/.venv/bin/python"
