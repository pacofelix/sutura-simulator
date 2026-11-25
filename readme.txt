=== VideoCore ===
Contributors: videocore
Tags: video, mp4, metadata, processing
Requires at least: 6.0
Tested up to: 6.5
Requires PHP: 8.1
Stable tag: 1.0.0
License: MIT

Plugin WordPress autocontenido para extraer metadatos de videos MP4. Incluye el núcleo Python embebido.

== Description ==

VideoCore procesa videos MP4 al subirlos a la biblioteca de medios y guarda metadatos en post_meta:

* Duración, FPS, frames, resolución
* Núcleo Python incluido en el plugin (no requiere instalación externa)
* Logs y salida JSON en wp-content/uploads/videocore/

== Installation ==

1. Copia la carpeta `videocore` a `wp-content/plugins/videocore/`
2. Activa el plugin en WordPress
3. Ejecuta en el servidor (SSH):

`cd wp-content/plugins/videocore/python && bash install.sh`

4. Verifica en Ajustes → VideoCore que el estado sea OK

== Frequently Asked Questions ==

= ¿Necesito instalar Python por separado? =

El código Python va embebido en el plugin. Solo necesitas Python 3.11+ en el servidor para crear el venv con install.sh.

= ¿Dónde se guardan los logs? =

En wp-content/uploads/videocore/logs/ (persisten al actualizar el plugin).

== Changelog ==

= 1.0.0 =
* Versión inicial con núcleo Python embebido
