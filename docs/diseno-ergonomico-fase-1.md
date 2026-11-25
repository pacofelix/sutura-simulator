# Fase 1. Cabecera, pie y captura

Este documento describe la interfaz que había, lo que cambió en esta fase y cómo se comprobó. No afirma que la carga cognitiva haya bajado ni que el desempeño mejore: eso requiere un estudio con usuarios. Aquí solo consta la verificación técnica.

## Interfaz anterior

La práctica vivía en el shortcode, sin cabecera propia. Hello Elementor seguía mostrando su cabecera y su pie. El panel lateral era una columna de controles con un párrafo de ayuda, el selector de cámara y los botones de grabación. La guía era un rectángulo sobre el video, sin máscara alrededor ni rótulo. Los colores eran azul marino `#123b55` y verde azulado `#287b8d`. La página de inicio y la de resultados preliminares no compartían esa estructura.

La grabación, la cuenta regresiva, el pitido, el recorte de cinco segundos y el procesamiento no formaban parte del cambio visual y se dejaron como estaban.

## Archivos tocados

- `videocore.php`: versión `1.2.12`.
- `includes/class-videocore-practice.php`: cabecera y pie reutilizables, marcado de la práctica, textos de estado.
- `assets/css/videocore-practice.css`: tokens, máscara, grupos, estados y ocultar el cromo de Hello Elementor en las tres páginas.
- `assets/js/videocore-practice.js`: estado visible, “Prepárate”, confirmación al salir durante la cuenta o la grabación.
- `.htaccess`: impide servir el directorio `.git` del plugin.
- Este archivo.

No se modificaron los pipelines de Python, el bitrate, la resolución, el formato de MediaRecorder, la duración de la cuenta, el pitido, la pausa de cinco segundos ni los algoritmos de gesto. El gráfico de resultados, sus colores y la galería quedan como estaban; la página solo recibe la cabecera y el pie.

## Decisiones

La paleta de esta fase es la de Villa V1, V4 y V5, usada para la interfaz y no para calificar al estudiante:

| Uso | Color |
| --- | --- |
| Acción principal | `#245DA0` |
| Confirmación operativa (cámara lista, fin de toma) | `#27805B` |
| Espera / cuenta | `#D99B25` |
| Grabación, detener y error | `#B83232` |
| Superficie | `#E8EDF2` |
| Texto | `#243746` |

El verde y el ámbar no puntúan el desempeño. Cada estado combina texto e indicador. El ítem activo del menú usa peso tipográfico, una barra y `aria-current="page"`, además del color.

La navegación solo apunta a páginas que ya existen: Inicio (`/?page_id=7`) y Nueva práctica (`/?page_id=32`). No se inventaron “Mis prácticas” ni “Ayuda”. El nombre del sistema es el que ya usa el sitio, “Simulación de sutura”. La marca “S” es una inicial de texto, no un logotipo institucional. El pie repite la frase de investigación que ya estaba en el inicio y la versión del plugin. El aviso de privacidad se enlaza solo si `get_privacy_policy_url()` devuelve una URL; la página 3 está en borrador, así que hoy el enlace no aparece.

En las páginas 7, 32 y 33 se ocultan `.site-header`, `.site-footer` y el título de entrada de Hello Elementor, para que no haya dos navegaciones. El contenido de Elementor del inicio no se reestiló.

La guía conserva el ROI (centro `x=0.52`, `y=0.50`, ancho `0.14`, alto `0.10`). Fuera de ese rectángulo hay una máscara CSS (`box-shadow` recortado por el escenario), con opacidad `--vc-mask-opacity` de `0.45` y de `0.16` mientras se graba. El rótulo “Zona de práctica” se contrarresta cuando la vista frontal va en espejo, para que el texto se lea. La máscara es DOM: `MediaRecorder` recibe el track de la cámara, no un canvas compuesto.

Los controles se agrupan en Cámara, Instrucciones, Guía visual y Grabación. Las instrucciones numeradas sustituyen al párrafo anterior. Durante la cuenta y la grabación se ocultan las instrucciones, se bloquean la cámara y la guía, y el control principal pasa a “Detener grabación”. Salir por un enlace de la cabecera pide confirmación; `beforeunload` cubre el cierre de la pestaña. Cancelar la cuenta sigue disponible.

Hello Elementor pinta `button` con mayor especificidad que una sola clase. Los botones de la práctica usan el selector `button.videocore-practice__btn` para conservar azul y rojo.

## Relación con V1, V4 y V5

- V1: una sola cabecera y un pie en inicio, práctica y resultados, con el mismo nombre y la misma versión.
- V4: jerarquía de la captura (video a la izquierda, controles agrupados a la derecha, apilados por debajo de 800 px) y estados distinguibles por texto e indicador.
- V5: tokens de color, foco visible, objetivos de 44 px y la guía como referencia espacial, no como calificación.

## Criterios de aceptación

| ID | Qué se pidió | Qué quedó |
| --- | --- | --- |
| CAP-01 | El ROI se distingue del fondo | Máscara, borde blanco y rótulo “Zona de práctica” |
| CAP-02 | Instrucciones numeradas | Lista de cuatro pasos |
| CAP-03 | Control primario distinto del secundario | “Iniciar grabación” en azul; “Detener grabación” en rojo |
| CAP-04 | Estados con texto y gráfico | Lista, cuenta, grabando, terminada y error |
| CAP-05 | Sistema gráfico consistente | Tokens compartidos en las tres páginas |
| CAP-06 | Navegación activa no solo por color | Peso, barra y `aria-current` |
| CAP-07 | La cuenta y el pitido siguen marcando el inicio | Cuenta 3-2-1, “Prepárate” y el pitido existente; la grabación sigue empezando en el sonido |
| CAP-08 | Los controles coinciden con el estado | Cámara y guía bloqueadas al contar o grabar; instrucciones ocultas |
| CAP-09 | El fin y el proceso se comunican | “La grabación terminó…” y luego “Usar esta toma” o “Repetir”; el panel de proceso no cambió |
| TEC-01 | La máscara no entra en el archivo | El stream grabado es el de `getUserMedia` |
| TEC-02 | Grabación y proceso se conservan | No se tocaron bitrate, formato, cuenta, pitido ni el pipeline |
| TEC-03 | Adaptable | Por debajo de 800 px el video queda arriba y los controles abajo |

## Verificación técnica

Hecha el 24 de noviembre de 2026 en `http://localhost`.

- `php -l` sin errores en `videocore.php` y `includes/class-videocore-practice.php`.
- Las páginas 7, 32 y 33 devuelven una sola cabecera `videocore-shell` y el pie con la versión 1.2.12.
- En la práctica, con la cámara del equipo: estado “Cámara lista.”, guía visible, botón primario calculado en `rgb(36, 93, 160)`, rótulo legible pese al espejo.
- Cuenta regresiva: número, “Prepárate”, cámara y guía deshabilitadas. Al grabar, la opacidad de la máscara pasó a `0.16`, las instrucciones quedaron en `display: none` y el botón visible era “Detener grabación”.
- Al detener, el mensaje fue “La grabación terminó. Úsala para el análisis o repite la toma.”, con “Usar esta toma” y “Repetir”. No se envió la toma al análisis.
- Durante la cuenta, pulsar “Inicio” mostró “Si sales ahora, la grabación en curso se perderá. ¿Quieres salir?” y, al rechazar, la página no cambió.
- A 390 px de ancho el video y los controles se apilan. La cabecera pasa a varias líneas.
- El inicio conserva el contenido de Elementor y marca “Inicio” como página actual.
- Resultados preliminares, sin sesión, muestra la cabecera, el pie y “Debes iniciar sesión.”. El gráfico no se abrió en el navegador porque la página sigue exigiendo sesión.

## Límites

- No hay estudio con usuarios. Cumplir CAP-01 a CAP-09 en la interfaz no demuestra menor carga cognitiva ni mejor ejecución.
- “Mis prácticas” y “Ayuda” no existen y no se enlazan.
- La política de privacidad está en borrador; el pie no muestra el enlace hasta que esté publicada.
- La interfaz de resultados (curvas, colores, galería) no se rediseñó.
- El directorio `.git` quedó dentro del plugin. `.htaccess` responde 404 a esas rutas en Apache; el rollback sigue siendo git, no el navegador.
