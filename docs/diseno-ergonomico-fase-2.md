# Fase 2. Resultados y análisis detallado

Este documento describe la interfaz anterior, la arquitectura de las dos pantallas y lo que se comprobó. No afirma que haya bajado la carga cognitiva ni que mejore el aprendizaje o la calidad técnica: eso requiere un estudio con usuarios.

## Interfaz anterior

La página de resultados mostraba en una sola vista el gráfico de energía, dos tarjetas laterales (tiempo y movimientos del estudiante y del experto) y una galería con un reproductor por cada segmento. Todos los videos se ofrecían a la vez, con `preload="none"`. No había una pantalla de resumen ni una secuencia temporal continua.

## Arquitectura

Las dos pantallas usan la página que ya existía, `/?page_id=33`, y el mismo `job`.

- Resultados generales: `/?page_id=33&job=<uuid>`
- Análisis detallado: `/?page_id=33&job=<uuid>&vista=detalle`

Volver quita `vista`. No se crea otra página, no se vuelve a procesar el video y no se duplican registros. El acceso sigue exigiendo sesión. La cabecera y el pie de la fase 1 envuelven ambas pantallas.

La pantalla general muestra el título «Resultados de tu práctica», el subtítulo «Sutura simple · Análisis del desempeño», dos tarjetas (tiempo y movimientos), el texto descriptivo, el botón «Ver análisis detallado de la práctica» y la frase «Explora tus movimientos y revisa los segmentos de video.». No incluye tira, reproductores ni gráfico.

La pantalla detallada muestra el regreso, el título «Análisis detallado de la práctica», el resumen compacto, la tira, la escala, un reproductor del estudiante, la navegación, el gráfico dentro de «Análisis detallado del movimiento» y, si hay referencia, «Consultar referencia experta».

## Archivos

- `includes/class-videocore-practice.php`: las dos vistas, las tarjetas, el texto, la tira y el modelo temporal.
- `assets/js/videocore-practice-results.js`: selección, reproductor, seguimiento y gráfico.
- `assets/css/videocore-practice.css`: tarjetas, tira, reproductores y gráfico desplegable.
- `videocore.php`: versión `1.2.15`.

No se modificaron los pipelines de Python, los archivos de video, la captura de la fase 1 ni los colores de las curvas.

## Modelo temporal

La duración de la práctica es `(recorte_final + 1) / fps` cuando existe recorte, la misma base que el reloj y el gráfico. Cada segmento exportado trae el inicio y el fin en el nombre (`f264-412`). El archivo incluye ambos fotogramas. El segmento siguiente empieza en el fotograma final del anterior, así que comparten un frame. La tira coloca cada segmento desde su inicio hasta el inicio del siguiente, sin ensanchar ese frame. La duración que se muestra en el texto es la del archivo: `(fin − inicio + 1) / fps`.

Los intervalos que el procesamiento descarta por ser cortos o de poca energía quedan como huecos, con su duración y sin identificador de segmento. En la práctica de prueba los segmentos eran contiguos y la suma de anchos fue 100 %. El JSON de gestos puede guardar un intervalo posterior al recorte; ese intervalo no se dibuja ni se reproduce.

«Ver toda la secuencia» carga `video_recortado.mp4`, el intervalo analizado, no la grabación original. Durante esa reproducción, el segmento activo es el que contiene el tiempo actual. Un hueco no recibe un segmento falso.

El gráfico conserva Chart.js, la señal, las leyendas y los colores ya usados: estudiante `#2563eb` y detecciones `#60a5fa`; experto `#166534` y detecciones `#4ade80`. Al elegir un segmento se marca su intervalo. Durante la reproducción se dibuja una línea de tiempo. Pulsar la curva selecciona el segmento correspondiente, o la secuencia completa si el instante cae en un hueco. Las tarjetas nuevas usan `#245DA0` para el estudiante y `#27805B` para la referencia. Esas barras parten de cero y comparten la escala del indicador; no son porcentajes de calidad.

## Referencia experta

El segundo reproductor aparece solo al pulsar «Consultar referencia experta». En escritorio queda al lado; por debajo de 800 px, debajo. Ofrece la secuencia completa del experto y sus segmentos. El texto advierte que un mismo número no significa el mismo movimiento. No hay etiquetas semánticas que emparejen S4 del estudiante con S4 del experto, así que no se establece esa equivalencia.

## Texto descriptivo

La frase sale de los segundos y los movimientos ya calculados. Dice cuánto dura la práctica, cuántos movimientos se detectaron y la diferencia con la referencia, con signo. Si no hay experto, lo dice y no inventa cifras. No trata la rapidez ni un menor número de movimientos como mejor calidad, y no usa un modelo generativo.

## Relación con los principios

- V1: el resumen aparece antes que la tira, el reproductor y el gráfico.
- V4: etiquetas, unidades y la misma paleta de interfaz en las dos pantallas. El segmento activo combina color, borde blanco y `aria-pressed`.
- V5: el orden, la longitud y el reloj de la tira siguen el tiempo de la práctica, igual que el gráfico y el video.
- V6: tiempo y movimientos van en tarjetas distintas. No hay una calificación global.
- V7: el detalle, el gráfico y el experto se consultan bajo demanda. Se puede ver un segmento o la secuencia completa.

La proximidad agrupa cada indicador con su barra. La semejanza usa el mismo azul para el estudiante en la tarjeta, la tira y el botón principal. La figura-fondo separa el segmento activo del resto y los huecos.

## Criterios

| ID | Resultado de la verificación técnica |
| --- | --- |
| RES-01, RES-16 | La pantalla inicial no incluye tira, reproductor ni gráfico. |
| RES-02 | S4 quedó en azul, con borde blanco interior y `aria-pressed`. |
| RES-03, RES-21 | Mismas etiquetas de estudiante y referencia, y los mismos botones de navegación. |
| RES-04 | Tiempo en reloj y segundos; movimientos con la unidad en la tarjeta y en el texto. |
| RES-05, RES-06 | Doce segmentos en orden. La suma de anchos fue 100 % de la duración. |
| RES-07 | Elegir S4 cargó `video_recortado_seg_004_f264-412.mp4` y mostró «S4 — 4 de 12; inicio 0:09; fin 0:14; duración 5 s». |
| RES-08 | «Ver toda la secuencia» carga `video_recortado.mp4` y el código actualiza el segmento con `timeupdate`. El avance del playhead no se vio en el navegador de prueba porque el video exige sesión y la vista previa no la tenía. |
| RES-09 | Con S4 elegido, el gráfico marcó el intervalo alrededor de 0:09–0:14 y la línea de posición. |
| RES-10, RES-11 | En la práctica de prueba: estudiante 0:39 y 12 movimientos; referencia 0:23 y 11; diferencias +16 s y +1 movimiento. |
| RES-12 | El texto no atribuye calidad. |
| RES-13, RES-14 | Segmento, secuencia completa y referencia opcional. El experto permaneció oculto hasta pulsarlo y no se reprodujo solo. |
| RES-15 | El gráfico está dentro de un bloque cerrado al entrar. |
| RES-17 | El botón principal es azul, con icono y flecha. |
| RES-18, RES-19, RES-20 | Ambas direcciones conservan el `job`. No hay un segundo procesamiento. |
| TEC-01 | No se tocaron algoritmos ni archivos de resultado. |
| TEC-02 | La página de práctica sigue mostrando la captura y la cabecera. |
| TEC-03 | El modelo admite cantidades distintas: 12 segmentos del estudiante y 11 del experto, con duraciones desiguales. |
| TEC-04 | No se emparejan segmentos por número. |
| TEC-05 | Al elegir S4 solo ese clip recibió `src`. El experto se cargó al abrir el panel. |
| TEC-06 | Por debajo de 800 px las tarjetas y los dos reproductores pasan a una columna. |

## Límites

- Los MP4 ya llevan un contador de fotograma escrito en la imagen. Se reproducen tal como están.
- El solape de un fotograma entre segmentos contiguos se documenta aquí y no se corrige en los archivos.
- La sincronía del segmento activo mientras corre la secuencia completa está implementada, pero no se observó con un video en reproducción en esta prueba.
- La página real de resultados sigue pidiendo sesión. La revisión visual se hizo con el HTML generado para una práctica existente (`f17d8dfe-7ee1-409b-8615-b6b962b6b7db`) y los archivos CSS y JS del plugin.
- No hay estudio con usuarios.
