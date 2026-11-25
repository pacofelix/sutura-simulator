# VideoCore en cPanel (Terminal)

## Requisito

**Python 3.11 o superior.** El `python3` por defecto (3.9) **no sirve** y puede dejar un `.venv` corrupto.

## Paso 1 — Buscar Python 3.11

En **cPanel → Terminal**:

```bash
ls /opt/alt/python311/bin/python3.11
ls /opt/alt/python-internal/bin/python3.11
ls /opt/alt/python*/bin/python3* 2>/dev/null
python3.11 --version
```

Si alguno responde **3.11.x** o **3.12.x**, úsalo en el paso 2.

Si **no existe**, en cPanel abre **Setup Python App** (o **Python Selector**) e instala **Python 3.11**, luego repite el `ls` anterior.

## Paso 2 — Instalar VideoCore

```bash
cd ~/public_html/wp-content/plugins/videocore/python
rm -rf .venv
PYTHON=/opt/alt/python311/bin/python3.11 bash install.sh
# CloudLinux "python-internal" (ej. gestureappedu):
# PYTHON=/opt/alt/python-internal/bin/python3.11 bash install.sh
```

(Ajusta la ruta de `PYTHON=` si tu `python3.11` está en otro sitio.)

## Paso 3 — Verificar

```bash
.venv/bin/python -c 'import cv2, videocore; print("OK")'
bash verify.sh
```

Debe imprimir `OK`.

## Paso 4 — WordPress

**Ajustes → VideoCore → Python binary**, o en `wp-config.php`:

```php
define('VIDEOCORE_PYTHON_BINARY', '/home/TU_USUARIO/public_html/wp-content/plugins/videocore/python/.venv/bin/python');
```

Sustituye `TU_USUARIO` por tu usuario de cPanel (ej. `gestureappedu`).

## Error que viste (Python 3.9 + venv roto)

```
Python 3.9.25
Error: ... .venv/bin/python3: No such file or directory
```

Solución:

```bash
cd ~/public_html/wp-content/plugins/videocore/python
rm -rf .venv
# usar SOLO Python 3.11+ (ver paso 1)
PYTHON=/opt/alt/python311/bin/python3.11 bash install.sh
# CloudLinux "python-internal" (ej. gestureappedu):
# PYTHON=/opt/alt/python-internal/bin/python3.11 bash install.sh
```

## Subir archivos nuevos del plugin

Si `verify.sh` no existe en el servidor, sube de nuevo la carpeta `python/` desde tu proyecto (File Manager o FTP), incluyendo `install.sh` y `verify.sh` actualizados.
