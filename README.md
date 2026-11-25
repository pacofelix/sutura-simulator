# Plugin WordPress VideoCore

Plugin **autocontenido**: PHP + núcleo Python embebido. No requiere carpeta externa fuera de `wp-content/plugins/`.

## Instalación

```bash
# 1. Copiar el plugin a WordPress
cp -r wordpress/videocore /ruta/a/wordpress/wp-content/plugins/videocore

# 2. Instalar el entorno Python embebido (una sola vez, vía SSH)
cd /ruta/a/wordpress/wp-content/plugins/videocore/python
bash install.sh

# 3. Activar en WordPress → Plugins → VideoCore
# 4. Verificar en Ajustes → VideoCore
```

## Estructura

```
wp-content/plugins/videocore/
├── videocore.php              # Bootstrap del plugin
├── includes/
│   ├── class-videocore-config.php   # Rutas (todo relativo al plugin)
│   ├── class-videocore-bridge.php   # Invoca el CLI Python
│   └── class-videocore-service.php  # Hook add_attachment
├── admin/
│   └── class-videocore-admin.php    # Ajustes + diagnóstico
└── python/                          # Núcleo embebido
    ├── install.sh
    ├── pyproject.toml
    ├── .venv/                       # Generado por install.sh (no en git)
    └── src/videocore/
        ├── main.py
        ├── processor.py
        ├── models.py
        └── logger.py
```

## Datos persistentes (fuera del plugin)

Para que logs y JSON sobrevivan actualizaciones del plugin:

```
wp-content/uploads/videocore/
├── logs/
├── output/
└── gesture-jobs/
```

## Interfaz de subida (front-end)

Crea una página en WordPress y añade el shortcode:

```
[videocore_upload]
```

Opciones:

```
[videocore_upload title="Upload your video" require_login="true"]
```

| Atributo | Default | Descripción |
|----------|---------|-------------|
| `title` | Upload your video | Título del formulario |
| `description` | (texto por defecto) | Descripción bajo el título |
| `require_login` | `true` | Requiere usuario logueado |
| `button_label` | Process video | Texto del botón |

El usuario arrastra o selecciona un MP4, el plugin procesa el video y muestra duración, resolución, FPS y frames en pantalla.

**Requisito:** el usuario debe tener permiso `upload_files` (rol Author o superior).

## Segmentación de gestos (MediaPipe + optical flow)

Interfaz web equivalente al script de escritorio `Programa_para_segmentar_gestos.py` (sin tkinter; corre en el servidor).

Shortcode:

```
[videocore_gesture_segment]
```

Flujo: subir MP4 → slider de frames y rango inicio/fin → parámetros de optical flow (`method`, `grid`, `scale`, `alpha`, `tik`) → ejecutar pipeline → descargar MP4, JSON, PNG y Excel (si pandas está instalado).

Salidas en `wp-content/uploads/videocore/gesture-jobs/{uuid}/output/`.

Tras actualizar el plugin, **vuelve a ejecutar** `python/install.sh` (añade MediaPipe, scipy, matplotlib).

Timeout por defecto del pipeline: 3600 s (`videocore_gesture_timeout_seconds` en opciones, si lo registras en admin).

Opcional: límite de frames por ejecución (`0` = sin límite):

```php
add_filter('videocore_gesture_max_frames', fn () => 600);
```

CLI directo:

```bash
cd wp-content/plugins/videocore/python
.venv/bin/python -m gesture_segment.cli info --input /path/video.mp4
.venv/bin/python -m gesture_segment.cli run --input /path/video.mp4 --output-dir /tmp/out \
  --start 0 --end 120 --method lk_dense --grid 16 --scale 2 --alpha 0.5 --tik 3
```

## Automatizar gestos (lote, módulo separado)

Equivalente al script **automatizar_gestos**: recorre una carpeta de entrada, procesa **cada video completo** (MediaPipe + optical flow + valles en E) y escribe MP4 por gesto en `segmentos/`. No sustituye al shortcode manual con rango inicio/fin.

Carpetas (creadas al activar el plugin):

```
wp-content/uploads/videocore/automate/
├── videos_entrada/      # coloca aquí MP4 (subcarpetas permitidas)
├── segmentos/           # un MP4 por gesto detectado
└── outputs_unificados/  # intermedios (flow, marks, etc.)
```

**WordPress:** Ajustes → **Automatizar gestos** → «Ejecutar batch» (requiere `manage_options`; puede tardar horas en lotes grandes; sube el timeout FastCGI/PHP como en segmentación manual).

**CLI:**

```bash
cd wp-content/plugins/videocore/python
.venv/bin/python -m gesture_automate.cli batch \
  --input-dir /path/videos_entrada \
  --segmentos-dir /path/segmentos \
  --output-dir /path/outputs_unificados \
  --workers 3
```

## Metadatos en post_meta

| Meta key | Descripción |
|----------|-------------|
| `_videocore_status` | `success` o `error` |
| `_video_duration` | Segundos |
| `_video_fps` | FPS |
| `_video_frame_count` | Total frames |
| `_video_width` / `_video_height` | Resolución |

## Hook para extensiones

```php
add_action('videocore_processed', function (array $meta, int $post_id): void {
    // Tu lógica tras procesar
}, 10, 2);
```

## Procesar manualmente

```php
do_action('videocore_process_file', '/path/to/video.mp4', $attachment_id);
```

## Requisitos del servidor

- WordPress 6.0+, PHP 8.1+
- Python **3.11+** (para `install.sh`)
- `proc_open` o `exec` habilitados en PHP (no en `disable_functions`)
- Ubuntu 22.04 / CentOS con librerías OpenCV: `libgl1-mesa-glx`, `libglib2.0-0`

### Instalación en servidor remoto (SSH / cPanel Terminal)

Ver **[python/CPANEL.md](python/CPANEL.md)** si usas cPanel (Python 3.11 vía `/opt/alt/python311/...`).

```bash
cd wp-content/plugins/videocore/python
rm -rf .venv
PYTHON=/opt/alt/python311/bin/python3.11 bash install.sh   # cPanel / CloudLinux
bash verify.sh
```

Si `verify.sh` muestra OK pero WordPress dice "Python no está listo":

1. Ve a **Ajustes → VideoCore** y revisa `python_check_output`.
2. **Permisos:** PHP suele correr como `nobody` o el usuario de la cuenta. El `.venv` debe ser legible/ejecutable por ese usuario:
   ```bash
   cd wp-content/plugins/videocore/python
   chmod -R a+rX .venv
   # o, si conoces el usuario de PHP:
   chown -R nobody:nobody .venv
   ```
3. **Ruta manual:** pega en Ajustes la ruta completa:
   `/home/.../wp-content/plugins/videocore/python/.venv/bin/python`
4. **Python 3.11:** si `install.sh` usó 3.9, fuerza:
   ```bash
   PYTHON=/usr/bin/python3.11 bash install.sh
   ```
5. **exec/proc_open deshabilitados:** contacta al hosting; VideoCore no puede invocar Python sin ello.

## Desarrollo local (MAMP)

```bash
cd wordpress/videocore/python
bash install.sh
bash verify.sh
```

### Error «Error interno del servidor» al segmentar (FastCGI 30 s)

MAMP usa **mod_fastcgi** con **idle timeout de 30 s** por defecto. El pipeline Python suele tardar más; Apache corta PHP y el navegador recibe HTML vacío en lugar de JSON.

1. Edita **`/Applications/MAMP/conf/apache/httpd.conf`**, bloque `mod_fastcgi`, línea `FastCgiServer`:

   ```apache
   FastCgiServer /Applications/MAMP/fcgi-bin/php.fcgi -socket httpdFastCGI.sock -idle-timeout 3600
   ```

2. En el **php.ini** que usa MAMP (MAMP → File → Edit Template → PHP → php.ini):

   - `max_execution_time = 3600`
   - `memory_limit = 512M` (o más si hace falta)

3. Reinicia servidores en MAMP.

4. Prueba con un rango corto (p. ej. frames **0–120**) antes de un clip largo.

Log típico: `/Applications/MAMP/logs/apache_error.log` → `FastCGI: ... idle timeout (30 sec)`.

```bash
# Probar CLI sin WordPress
.venv/bin/python -m gesture_segment.cli run \
  --input /path/to/sample.mp4 --output-dir /tmp/out \
  --start 0 --end 120 --method lk_dense --grid 16 --scale 2 --alpha 0.5 --tik 3
```
