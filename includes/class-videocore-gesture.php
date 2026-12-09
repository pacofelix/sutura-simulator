<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Interfaz web para segmentación de gestos [videocore_gesture_segment].
 */
final class VideoCore_Gesture
{
    private const NONCE_ACTION = 'videocore_gesture';

    private static ?self $instance = null;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function register_hooks(): void
    {
        add_shortcode('videocore_gesture_segment', [$this, 'render_shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('wp_enqueue_scripts', [$this, 'maybe_enqueue_assets']);

        add_action('wp_ajax_videocore_gesture_upload', [$this, 'handle_upload']);
        add_action('wp_ajax_nopriv_videocore_gesture_upload', [$this, 'handle_upload']);
        add_action('wp_ajax_videocore_gesture_preview', [$this, 'handle_preview']);
        add_action('wp_ajax_videocore_gesture_run', [$this, 'handle_run']);
        add_action('wp_ajax_videocore_gesture_check_output', [$this, 'handle_check_output']);
        add_action('wp_ajax_videocore_gesture_automate_start', [$this, 'handle_automate_start']);
        add_action('wp_ajax_nopriv_videocore_gesture_automate_start', [$this, 'handle_automate_start']);
        add_action('wp_ajax_videocore_gesture_automate_poll', [$this, 'handle_automate_poll']);
        add_action('wp_ajax_nopriv_videocore_gesture_automate_poll', [$this, 'handle_automate_poll']);
        add_action('wp_ajax_videocore_gesture_download', [$this, 'handle_download']);
    }

    public function register_assets(): void
    {
        wp_register_style(
            'videocore-gesture',
            VIDEOCORE_PLUGIN_URL . 'assets/css/videocore-gesture.css',
            ['videocore-upload'],
            VIDEOCORE_VERSION,
        );

        wp_register_script(
            'videocore-gesture',
            VIDEOCORE_PLUGIN_URL . 'assets/js/videocore-gesture.js',
            [],
            VIDEOCORE_VERSION,
            true,
        );
    }

    public function maybe_enqueue_assets(): void
    {
        if (!is_singular()) {
            return;
        }

        $post = get_post();
        if (!$post instanceof WP_Post || !has_shortcode($post->post_content, 'videocore_gesture_segment')) {
            return;
        }

        $this->enqueue_assets();
    }

    private function enqueue_assets(): void
    {
        wp_enqueue_style('videocore-upload');
        wp_enqueue_style('videocore-gesture');
        wp_enqueue_script('videocore-gesture');
        wp_localize_script('videocore-gesture', 'videoCoreGesture', $this->get_frontend_config());
    }

    /**
     * @return array<string, mixed>
     */
    private function get_frontend_config(): array
    {
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
            'maxBytes' => wp_max_upload_size(),
            'maxLabel' => size_format(wp_max_upload_size()),
            // Corte del pad en los videos de referencia, como fracción del cuadro.
            'guide' => [
                'x' => 0.52,
                'y' => 0.50,
                'w' => 0.14,
                'h' => 0.10,
            ],
            'i18n' => [
                'invalidType' => __('Solo se permiten archivos MP4.', 'videocore'),
                'tooLarge' => sprintf(
                    __('El archivo supera el tamaño máximo (%s).', 'videocore'),
                    size_format(wp_max_upload_size()),
                ),
                'selectFile' => __('Selecciona un video MP4 primero.', 'videocore'),
                'uploading' => __('Subiendo video…', 'videocore'),
                'preparingRecording' => __('Subiendo y preparando la toma…', 'videocore'),
                'camLead' => __('Al continuar, el navegador solicitará acceso a la cámara. El micrófono permanece apagado y la cámara se apaga al cerrar la toma.', 'videocore'),
                'camContinue' => __('Continuar', 'videocore'),
                'camCancel' => __('Cancelar', 'videocore'),
                'camDenied' => __('El navegador bloqueó la cámara. Permite el acceso en el sitio o selecciona un MP4.', 'videocore'),
                'camInsecure' => __('La cámara solo está disponible en HTTPS o en localhost.', 'videocore'),
                'camUnsupported' => __('Este navegador no puede grabar video.', 'videocore'),
                'camNoDevice' => __('No se encontró una cámara.', 'videocore'),
                'camRetry' => __('Reintentar', 'videocore'),
                'camReady' => __('Cámara lista. Coloca el corte dentro del recuadro. Al grabar, una cuenta de 3 y un sonido marcan el inicio: inserta la aguja. En el último nudo quédate quieto 5 segundos.', 'videocore'),
                'camGuide' => __('Usa un brazo para ajustar la distancia y la inclinación hasta que el corte quede dentro del recuadro.', 'videocore'),
                'camGuideShow' => __('Ver guía del corte', 'videocore'),
                'camStart' => __('Iniciar grabación', 'videocore'),
                'camStop' => __('Detener', 'videocore'),
                'camClose' => __('Cerrar cámara', 'videocore'),
                'camUse' => __('Usar esta toma', 'videocore'),
                'camAgain' => __('Grabar otra', 'videocore'),
                'camCountdown' => __('Cuenta regresiva. En el sonido, inserta la aguja.', 'videocore'),
                'camRecording' => __('Grabando. En la tensión del último nudo quédate quieto 5 segundos y después detén.', 'videocore'),
                'camReview' => __('Toma lista. El inicio queda en el sonido. Al segmentar, el final queda en el primer valle de 5 segundos.', 'videocore'),
                'cuePending' => __('Inicio en el sonido. El video completo se analiza y, al segmentar, el final queda en el primer valle de 5 segundos.', 'videocore'),
                'camLimit' => __('La toma se detuvo al llegar al tamaño máximo de subida.', 'videocore'),
                'camEmpty' => __('La toma está vacía. Graba de nuevo.', 'videocore'),
                'camLabel' => __('Cámara', 'videocore'),
                'camFront' => __('Frontal', 'videocore'),
                'camBack' => __('Trasera', 'videocore'),
                'processing' => __('Procesando (puede tardar varios minutos)…', 'videocore'),
                'success' => __('Pipeline completado.', 'videocore'),
                'error' => __('Ocurrió un error. Inténtalo de nuevo.', 'videocore'),
                'sessionExpired' => __('La sesión expiró. Recarga la página.', 'videocore'),
                'frame' => __('Frame', 'videocore'),
                'start' => __('Inicio', 'videocore'),
                'end' => __('Final', 'videocore'),
                'run' => __('Ejecutar pipeline', 'videocore'),
                'downloads' => __('Archivos generados', 'videocore'),
                'segmentHint' => __('Prueba primero con pocos frames (p. ej. 0–120). Un rango largo puede tardar muchos minutos.', 'videocore'),
                'emptyResponse' => __('Sin respuesta del servidor (timeout). Acorta el rango de frames o aumenta max_execution_time en PHP.', 'videocore'),
                'htmlResponse' => __(
                    'El servidor cortó la petición (timeout PHP/FastCGI). Si el procesamiento siguió en segundo plano, se mostrarán los archivos en unos segundos.',
                    'videocore',
                ),
                'waitingOutput' => __('Comprobando archivos en el servidor…', 'videocore'),
                'successRecovered' => __('Pipeline completado (respuesta web cortada; archivos listos).', 'videocore'),
                'badJson' => __('Respuesta inválida. Acorta inicio/fin del video e inténtalo de nuevo.', 'videocore'),
                'automateProcessing' => __('Recorte + segmentación automática en curso…', 'videocore'),
                'automateDone' => __('Segmentos listos.', 'videocore'),
                'automatePhaseTrim' => __('Recortando video…', 'videocore'),
                'automatePhaseAutomate' => __('MediaPipe, optical flow y gestos…', 'videocore'),
                'automateNotReady' => __('gesture_automate no está instalado (install.sh).', 'videocore'),
                'automateAlreadyRunning' => __('Ya hay un proceso en curso para este job.', 'videocore'),
            ],
        ];
    }

    /**
     * @param array<string, string>|string $atts
     */
    public function render_shortcode(array|string $atts = []): string
    {
        $atts = shortcode_atts([
            'title' => __('Segmentar gestos', 'videocore'),
            'description' => __(
                'Sube un video o graba con la cámara, elige rango de frames y ejecuta recorte, MediaPipe y optical flow.',
                'videocore',
            ),
            'require_login' => 'true',
        ], $atts, 'videocore_gesture_segment');

        if (filter_var($atts['require_login'], FILTER_VALIDATE_BOOLEAN) && !is_user_logged_in()) {
            $login_url = wp_login_url(get_permalink() ?: home_url('/'));

            return sprintf(
                '<div class="videocore-gesture videocore-gesture--login"><p>%s</p><p><a href="%s">%s</a></p></div>',
                esc_html__('Debes iniciar sesión.', 'videocore'),
                esc_url($login_url),
                esc_html__('Iniciar sesión', 'videocore'),
            );
        }

        $this->enqueue_assets();
        $cfg = $this->get_frontend_config();

        ob_start();
        ?>
        <div class="videocore-gesture" id="videocore-gesture"
             data-ajax-url="<?php echo esc_url($cfg['ajaxUrl']); ?>"
             data-nonce="<?php echo esc_attr($cfg['nonce']); ?>"
             data-max-bytes="<?php echo esc_attr((string) $cfg['maxBytes']); ?>">
            <div class="videocore-gesture__header">
                <h2 class="videocore-gesture__title"><?php echo esc_html($atts['title']); ?></h2>
                <p class="videocore-gesture__description"><?php echo esc_html($atts['description']); ?></p>
            </div>

            <div class="videocore-gesture__step videocore-gesture__step--upload">
                <div id="videocore-gesture-sources">
                    <div class="videocore-gesture__sources">
                        <label class="videocore-gesture__file-label">
                            <input type="file" id="videocore-gesture-file" accept="video/mp4,.mp4" />
                            <?php esc_html_e('Seleccionar MP4', 'videocore'); ?>
                        </label>
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--camera" id="videocore-gesture-open-cam">
                            <?php esc_html_e('Grabar con la cámara', 'videocore'); ?>
                        </button>
                    </div>
                    <p class="videocore-gesture__file-name" id="videocore-gesture-file-name"></p>
                    <button type="button" class="videocore-gesture__btn" id="videocore-gesture-upload" disabled>
                        <?php esc_html_e('Subir y analizar', 'videocore'); ?>
                    </button>
                </div>

                <div id="videocore-gesture-cam-ask" class="videocore-gesture__cam-panel" hidden>
                    <p class="videocore-gesture__hint" id="videocore-gesture-cam-lead"></p>
                    <div class="videocore-gesture__sources">
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--camera" id="videocore-gesture-cam-allow"></button>
                        <button type="button" class="videocore-gesture__btn" id="videocore-gesture-cam-cancel"></button>
                    </div>
                </div>

                <div id="videocore-gesture-cam-denied" class="videocore-gesture__cam-panel" hidden>
                    <p class="videocore-gesture__hint" id="videocore-gesture-cam-denied-text" role="alert"></p>
                    <div class="videocore-gesture__sources">
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--camera" id="videocore-gesture-cam-retry"></button>
                        <button type="button" class="videocore-gesture__btn" id="videocore-gesture-cam-back"></button>
                    </div>
                </div>

                <div id="videocore-gesture-cam" class="videocore-gesture__cam-panel" hidden>
                    <div class="videocore-gesture__cam-stage">
                        <div class="videocore-gesture__cam-view" id="videocore-gesture-cam-view">
                            <video id="videocore-gesture-cam-preview" class="videocore-gesture__cam-preview" autoplay playsinline muted></video>
                            <div class="videocore-gesture__cam-guide" id="videocore-gesture-cam-guide">
                                <div class="videocore-gesture__cam-guide-box" id="videocore-gesture-cam-guide-box"></div>
                            </div>
                        </div>
                        <p class="videocore-gesture__cam-rec" id="videocore-gesture-cam-rec" hidden>
                            <span aria-hidden="true"></span>
                            <?php esc_html_e('Grabando', 'videocore'); ?>
                        </p>
                        <p class="videocore-gesture__cam-time" id="videocore-gesture-cam-time">00:00</p>
                        <p class="videocore-gesture__cam-count" id="videocore-gesture-cam-count" hidden aria-live="assertive"></p>
                    </div>
                    <p class="videocore-gesture__hint" id="videocore-gesture-cam-guide-hint"></p>
                    <label class="videocore-gesture__cam-guide-toggle" id="videocore-gesture-cam-guide-toggle" for="videocore-gesture-cam-guide-check">
                        <input type="checkbox" id="videocore-gesture-cam-guide-check" checked />
                        <span id="videocore-gesture-cam-guide-label"></span>
                    </label>
                    <p class="videocore-gesture__status" id="videocore-gesture-cam-status" aria-live="polite"></p>
                    <label class="videocore-gesture__cam-field" id="videocore-gesture-cam-device-label" for="videocore-gesture-cam-device">
                        <?php esc_html_e('Cámara', 'videocore'); ?>
                        <select id="videocore-gesture-cam-device"></select>
                    </label>
                    <div class="videocore-gesture__sources">
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--camera" id="videocore-gesture-cam-main"></button>
                        <button type="button" class="videocore-gesture__btn" id="videocore-gesture-cam-secondary"></button>
                    </div>
                </div>
            </div>

            <?php /* UX de selección de frames: mejoras posteriores al script original (tkinter); el pipeline Python no cambia. */ ?>
            <div class="videocore-gesture__workspace videocore-gesture__workspace--hidden" id="videocore-gesture-workspace">
                <div class="videocore-gesture__preview" id="videocore-gesture-preview-wrap">
                    <canvas id="videocore-gesture-preview-canvas" class="videocore-gesture__preview-canvas" width="640" height="360" aria-hidden="true"></canvas>
                    <img id="videocore-gesture-preview" class="videocore-gesture__preview-fallback" alt="<?php esc_attr_e('Vista previa', 'videocore'); ?>" hidden />
                    <p id="videocore-gesture-frame-label"></p>
                </div>

                <div class="videocore-gesture__scrubber">
                    <label class="videocore-gesture__scrubber-label" for="videocore-gesture-slider">
                        <?php esc_html_e('Posición (frame)', 'videocore'); ?>
                    </label>
                    <div class="videocore-gesture__scrubber-track-wrap" id="videocore-gesture-scrubber-track">
                        <div class="videocore-gesture__scrubber-track" aria-hidden="true">
                            <div class="videocore-gesture__scrubber-progress" id="videocore-gesture-scrubber-progress"></div>
                        </div>
                        <input type="range" id="videocore-gesture-slider" class="videocore-gesture__slider" min="0" max="0" value="0" step="1" aria-label="<?php esc_attr_e('Posición del frame', 'videocore'); ?>" />
                    </div>
                    <div class="videocore-gesture__frame-nudge">
                        <label class="videocore-gesture__frame-input-wrap">
                            <?php esc_html_e('Ir al frame', 'videocore'); ?>
                            <input type="number" id="videocore-gesture-frame" min="0" value="0" step="1" />
                        </label>
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--small" id="videocore-gesture-frame-dec10" title="<?php esc_attr_e('−10 frames', 'videocore'); ?>">−10</button>
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--small" id="videocore-gesture-frame-dec1" title="<?php esc_attr_e('−1 frame', 'videocore'); ?>">−1</button>
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--small" id="videocore-gesture-frame-inc1" title="<?php esc_attr_e('+1 frame', 'videocore'); ?>">+1</button>
                        <button type="button" class="videocore-gesture__btn videocore-gesture__btn--small" id="videocore-gesture-frame-inc10" title="<?php esc_attr_e('+10 frames', 'videocore'); ?>">+10</button>
                    </div>
                </div>

                <p class="videocore-gesture__hint"><?php esc_html_e('Usa la barra, el número exacto o ±1/±10 para marcar inicio y final. Vista previa en el navegador (más rápida que el script original). Rangos largos en el pipeline requieren más tiempo en PHP.', 'videocore'); ?></p>
                <div class="videocore-gesture__range">
                    <label><?php esc_html_e('Frame inicio', 'videocore'); ?>
                        <input type="number" id="videocore-gesture-start" min="0" value="0" />
                    </label>
                    <button type="button" class="videocore-gesture__btn videocore-gesture__btn--small" id="videocore-gesture-set-start">
                        <?php esc_html_e('Inicio = frame actual', 'videocore'); ?>
                    </button>
                    <label><?php esc_html_e('Frame final', 'videocore'); ?>
                        <input type="number" id="videocore-gesture-end" min="0" value="0" />
                    </label>
                    <button type="button" class="videocore-gesture__btn videocore-gesture__btn--small" id="videocore-gesture-set-end">
                        <?php esc_html_e('Final = frame actual', 'videocore'); ?>
                    </button>
                </div>

                <fieldset class="videocore-gesture__params">
                    <legend><?php esc_html_e('Optical flow', 'videocore'); ?></legend>
                    <label><?php esc_html_e('Método', 'videocore'); ?>
                        <select id="videocore-gesture-method">
                            <option value="lk_dense">lk_dense</option>
                            <option value="farneback">farneback</option>
                        </select>
                    </label>
                    <label>grid <input type="number" id="videocore-gesture-grid" value="16" min="4" max="64" /></label>
                    <label>scale <input type="number" id="videocore-gesture-scale" value="2" step="0.1" /></label>
                    <label>alpha <input type="number" id="videocore-gesture-alpha" value="0.5" step="0.1" /></label>
                    <label>tik <input type="number" id="videocore-gesture-tik" value="3" step="0.1" /></label>
                </fieldset>

                <button type="button" class="videocore-gesture__btn videocore-gesture__btn--primary" id="videocore-gesture-run">
                    <?php esc_html_e('Ejecutar (Recorte → MediaPipe → Optical Flow)', 'videocore'); ?>
                </button>

                <div class="videocore-gesture__automate-block">
                    <p class="videocore-gesture__hint">
                        <?php esc_html_e(
                            'O usa el rango inicio/final solo para recortar y ejecutar el pipeline completo de gesture_automate (un MP4 por gesto detectado).',
                            'videocore',
                        ); ?>
                    </p>
                    <button type="button" class="videocore-gesture__btn videocore-gesture__btn--secondary" id="videocore-gesture-automate">
                        <?php esc_html_e('Recortar y segmentar gestos (automático)', 'videocore'); ?>
                    </button>
                </div>
            </div>

            <p class="videocore-gesture__status" id="videocore-gesture-status" aria-live="polite"></p>
            <div class="videocore-gesture__error videocore-gesture__error--hidden" id="videocore-gesture-error" role="alert"></div>
            <ul class="videocore-gesture__downloads videocore-gesture__downloads--hidden" id="videocore-gesture-downloads"></ul>
            <ul class="videocore-gesture__downloads videocore-gesture__downloads--hidden" id="videocore-gesture-segments"></ul>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    private function extend_php_runtime(int $seconds = 7200): void
    {
        if ($seconds <= 0) {
            @ini_set('max_execution_time', '0');
            @set_time_limit(0);
        } else {
            @ini_set('max_execution_time', (string) $seconds);
            @set_time_limit($seconds);
        }

        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
    }

    public function handle_upload(): void
    {
        $this->assert_ajax_auth();
        $this->extend_php_runtime(600);

        if (empty($_FILES['videocore_gesture_file']) || !is_array($_FILES['videocore_gesture_file'])) {
            wp_send_json_error(['message' => __('No se subió ningún archivo.', 'videocore')], 400);
        }

        $file = $_FILES['videocore_gesture_file'];
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            wp_send_json_error(['message' => __('Error al subir.', 'videocore')], 400);
        }

        $ext = strtolower(pathinfo((string) ($file['name'] ?? ''), PATHINFO_EXTENSION));
        $allowed = ['mp4' => true, 'm4v' => true, 'webm' => true];
        if (!isset($allowed[$ext])) {
            wp_send_json_error(['message' => __('Solo MP4 o una grabación WebM.', 'videocore')], 400);
        }
        if ((int) ($file['size'] ?? 0) > wp_max_upload_size()) {
            wp_send_json_error([
                'message' => sprintf(
                    __('El archivo supera el tamaño máximo (%s).', 'videocore'),
                    size_format(wp_max_upload_size()),
                ),
            ], 400);
        }

        $job_id = wp_generate_uuid4();
        $job_dir = $this->job_dir($job_id);
        wp_mkdir_p($job_dir);

        $dest = $job_dir . '/input.mp4';
        $stored = $ext === 'mp4' ? $dest : $job_dir . '/source.' . $ext;
        if (!move_uploaded_file($file['tmp_name'], $stored)) {
            $this->delete_job_tree($job_dir);
            wp_send_json_error(['message' => __('No se pudo guardar el archivo.', 'videocore')], 500);
        }

        if ($ext !== 'mp4') {
            $detail = '';
            if (!$this->transcode_upload_to_mp4($stored, $dest, $detail)) {
                $this->delete_job_tree($job_dir);
                $message = __('No se pudo preparar la grabación para el análisis.', 'videocore');
                if ($detail !== '') {
                    $message .= ' ' . $detail;
                }
                wp_send_json_error(['message' => $message], 500);
            }
            @unlink($stored);
        }

        $bridge = VideoCore_Bridge::create();
        $result = $bridge->gesture_cli(['info', '--input', $dest], 120);

        if ($result['exit_code'] !== 0 || !is_array($result['data']) || ($result['data']['status'] ?? '') !== 'ok') {
            wp_send_json_error([
                'message' => is_array($result['data']) ? (string) ($result['data']['message'] ?? __('Error al leer el video.', 'videocore')) : __('Error al leer el video.', 'videocore'),
            ], 422);
        }

        $payload = [
            'job_id' => $job_id,
            'total_frames' => (int) ($result['data']['total_frames'] ?? 0),
            'fps' => (float) ($result['data']['fps'] ?? 0),
            'width' => (int) ($result['data']['width'] ?? 0),
            'height' => (int) ($result['data']['height'] ?? 0),
        ];

        wp_send_json_success($payload);
    }

    public function handle_preview(): void
    {
        $this->assert_ajax_auth();
        $this->extend_php_runtime(120);

        $job_id = sanitize_text_field((string) ($_POST['job_id'] ?? ''));
        $frame = (int) ($_POST['frame'] ?? 0);

        try {
            $job_dir = $this->job_dir($job_id);
        } catch (InvalidArgumentException) {
            wp_send_json_error(['message' => __('Trabajo no válido.', 'videocore')], 400);
        }

        $input = $job_dir . '/input.mp4';
        if (!is_readable($input)) {
            wp_send_json_error(['message' => __('Video no encontrado.', 'videocore')], 404);
        }

        wp_mkdir_p($job_dir . '/previews');
        $preview_path = $job_dir . '/previews/frame_' . $frame . '.jpg';

        $bridge = VideoCore_Bridge::create();
        $result = $bridge->gesture_cli([
            'preview',
            '--input', $input,
            '--frame', (string) $frame,
            '--output', $preview_path,
        ], 60);

        if ($result['exit_code'] !== 0 || !is_readable($preview_path)) {
            wp_send_json_error(['message' => __('No se pudo generar la vista previa.', 'videocore')], 422);
        }

        wp_send_json_success([
            'frame' => $frame,
            'preview_url' => $this->download_url($job_id, 'previews/frame_' . $frame . '.jpg'),
        ]);
    }

    public function handle_run(): void
    {
        $this->assert_ajax_auth();
        $this->extend_php_runtime(0);

        $job_id = sanitize_text_field((string) ($_POST['job_id'] ?? ''));
        $start = (int) ($_POST['start'] ?? 0);
        $end = (int) ($_POST['end'] ?? 0);
        $method = sanitize_text_field((string) ($_POST['method'] ?? 'lk_dense'));
        if (!in_array($method, ['lk_dense', 'farneback'], true)) {
            $method = 'lk_dense';
        }

        $grid = max(4, min(64, (int) ($_POST['grid'] ?? 16)));
        $scale = (float) ($_POST['scale'] ?? 2.0);
        $alpha = (float) ($_POST['alpha'] ?? 0.5);
        $tik = (float) ($_POST['tik'] ?? 3.0);

        if ($end < $start) {
            wp_send_json_error(['message' => __('El frame final debe ser mayor o igual al inicial.', 'videocore')], 400);
        }

        $frame_span = $end - $start + 1;
        $max_frames = (int) apply_filters('videocore_gesture_max_frames', 0);
        if ($max_frames > 0 && $frame_span > $max_frames) {
            wp_send_json_error([
                'message' => sprintf(
                    /* translators: 1: requested frames, 2: max frames per request */
                    __('El segmento es demasiado largo (%1$d frames). Máximo permitido: %2$d.', 'videocore'),
                    $frame_span,
                    $max_frames,
                ),
            ], 400);
        }

        try {
            $job_dir = $this->job_dir($job_id);
        } catch (InvalidArgumentException) {
            wp_send_json_error(['message' => __('Trabajo no válido.', 'videocore')], 400);
        }

        $input = $job_dir . '/input.mp4';
        if (!is_readable($input)) {
            wp_send_json_error(['message' => __('Video no encontrado.', 'videocore')], 404);
        }

        $output_dir = $job_dir . '/output';
        wp_mkdir_p($output_dir);

        $bridge = VideoCore_Bridge::create();
        $result = $bridge->gesture_cli([
            'run',
            '--input', $input,
            '--output-dir', $output_dir,
            '--start', (string) $start,
            '--end', (string) $end,
            '--method', $method,
            '--grid', (string) $grid,
            '--scale', (string) $scale,
            '--alpha', (string) $alpha,
            '--tik', (string) $tik,
        ]);

        $run_params = [
            'start' => $start,
            'end' => $end,
            'method' => $method,
            'grid' => $grid,
            'scale' => $scale,
            'alpha' => $alpha,
            'tik' => $tik,
        ];

        if ($result['exit_code'] !== 0 || !is_array($result['data']) || ($result['data']['status'] ?? '') !== 'ok') {
            $recovered = $this->collect_output_files($job_id);
            if ($recovered !== []) {
                $this->persist_run_to_db($job_id, $run_params);
                wp_send_json_success([
                    'job_id' => $job_id,
                    'files' => $recovered,
                    'recovered' => true,
                ]);
            }

            $msg = is_array($result['data']) ? (string) ($result['data']['message'] ?? '') : '';
            if ($msg === '' && $result['stdout'] !== []) {
                $msg = implode("\n", array_slice($result['stdout'], -5));
            }

            wp_send_json_error([
                'message' => $msg !== '' ? $msg : __('Error en el pipeline.', 'videocore'),
            ], 422);
        }

        $this->persist_run_to_db($job_id, $run_params);

        wp_send_json_success([
            'job_id' => $job_id,
            'files' => $this->files_payload_from_manifest_list($job_id, $result['data']['files'] ?? []),
        ]);
    }

    public function handle_automate_start(): void
    {
        $this->assert_ajax_auth();

        if (!VideoCore_Config::is_automate_ready()) {
            wp_send_json_error(['message' => __('gesture_automate no instalado.', 'videocore')], 503);
        }

        $job_id = sanitize_text_field((string) ($_POST['job_id'] ?? ''));
        $start = (int) ($_POST['start'] ?? 0);
        $end = (int) ($_POST['end'] ?? 0);

        if ($end < $start) {
            wp_send_json_error(['message' => __('El frame final debe ser >= inicio.', 'videocore')], 400);
        }

        try {
            $job_dir = $this->job_dir($job_id);
        } catch (InvalidArgumentException) {
            wp_send_json_error(['message' => __('Trabajo no válido.', 'videocore')], 400);
        }

        $input = $job_dir . '/input.mp4';
        if (!is_readable($input)) {
            wp_send_json_error(['message' => __('Video no encontrado.', 'videocore')], 404);
        }

        $automate_root = $job_dir . '/automate';
        $status_file = $automate_root . '/status.json';
        $existing = $this->read_automate_status($status_file);
        if (
            is_array($existing)
            && ($existing['state'] ?? '') === 'running'
            && is_readable($status_file)
            && (time() - filemtime($status_file)) < 7200
        ) {
            wp_send_json_error(['message' => __('Ya hay un proceso en curso.', 'videocore')], 409);
        }

        wp_mkdir_p($automate_root . '/outputs');
        wp_mkdir_p($automate_root . '/segmentos');
        VideoCore_Gesture_Store::instance()->begin_practice($job_id, get_current_user_id());

        $this->write_automate_status($status_file, [
            'state' => 'running',
            'phase' => 'queued',
            'message' => __('Iniciando…', 'videocore'),
        ]);

        $bridge = VideoCore_Bridge::create();
        $spawned = $bridge->spawn_automate_cli([
            'process',
            '--input', $input,
            '--start', (string) $start,
            '--end', (string) $end,
            '--output-dir', $automate_root . '/outputs',
            '--segmentos-dir', $automate_root . '/segmentos',
            '--status-file', $status_file,
        ], $automate_root . '/run.log');

        if (!$spawned) {
            wp_send_json_error(['message' => __('No se pudo iniciar el proceso en segundo plano.', 'videocore')], 500);
        }

        wp_send_json_success(['job_id' => $job_id, 'started' => true]);
    }

    public function handle_automate_poll(): void
    {
        $this->assert_ajax_auth();

        $job_id = sanitize_text_field((string) ($_POST['job_id'] ?? ''));
        try {
            $job_dir = $this->job_dir($job_id);
        } catch (InvalidArgumentException) {
            wp_send_json_error(['message' => __('Trabajo no válido.', 'videocore')], 400);
        }

        $status = $this->read_automate_status($job_dir . '/automate/status.json');
        if ($status === null) {
            wp_send_json_success([
                'state' => 'idle',
                'phase' => 'idle',
                'message' => '',
                'segment_files' => [],
            ]);
        }

        $files = [];
        foreach ($status['segment_files'] ?? [] as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $rel = (string) ($entry['relative'] ?? '');
            if ($rel === '') {
                continue;
            }
            $files[] = [
                'path' => $rel,
                'url' => $this->download_url($job_id, $rel),
                'name' => (string) ($entry['name'] ?? basename($rel)),
            ];
        }

        $trimmed = (string) ($status['trimmed_relative'] ?? '');
        if ($trimmed !== '' && is_readable($job_dir . '/' . $trimmed)) {
            array_unshift($files, [
                'path' => $trimmed,
                'url' => $this->download_url($job_id, $trimmed),
                'name' => basename($trimmed),
            ]);
        }

        if (($status['state'] ?? '') === 'done') {
            $metrics = VideoCore_Practice::instance()->metrics_for_job($job_id);
            if ($metrics !== null) {
                VideoCore_Gesture_Store::instance()->complete_practice(
                    $job_id,
                    $metrics['duration_seconds'],
                    $metrics['movement_count'],
                );
            }
        }

        wp_send_json_success([
            'state' => (string) ($status['state'] ?? 'idle'),
            'phase' => (string) ($status['phase'] ?? ''),
            'message' => (string) ($status['message'] ?? ''),
            'segments_count' => (int) ($status['segments_count'] ?? count($files)),
            'segment_files' => $files,
            'final_end' => isset($status['final_end']) ? (int) $status['final_end'] : null,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read_automate_status(string $path): ?array
    {
        if (!is_readable($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);

        return is_array($data) ? $data : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function write_automate_status(string $path, array $payload): void
    {
        wp_mkdir_p(dirname($path));
        $payload['updated_at'] = gmdate('c');
        file_put_contents($path, wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    }

    public function handle_check_output(): void
    {
        $this->assert_ajax_auth();

        $job_id = sanitize_text_field((string) ($_POST['job_id'] ?? ''));
        try {
            $this->job_dir($job_id);
        } catch (InvalidArgumentException) {
            wp_send_json_error(['message' => __('Trabajo no válido.', 'videocore')], 400);
        }

        $files = $this->collect_output_files($job_id);
        if ($files !== []) {
            $this->persist_run_to_db($job_id, [
                'start' => (int) ($_POST['start'] ?? 0),
                'end' => (int) ($_POST['end'] ?? 0),
                'method' => sanitize_text_field((string) ($_POST['method'] ?? 'lk_dense')),
                'grid' => (int) ($_POST['grid'] ?? 16),
                'scale' => (float) ($_POST['scale'] ?? 2.0),
                'alpha' => (float) ($_POST['alpha'] ?? 0.5),
                'tik' => (float) ($_POST['tik'] ?? 3.0),
            ]);
        }

        wp_send_json_success([
            'ready' => $files !== [],
            'files' => $files,
        ]);
    }

    public function handle_download(): void
    {
        if (!is_user_logged_in()) {
            status_header(403);
            exit;
        }

        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        $job_id = sanitize_text_field((string) ($_GET['job_id'] ?? ''));
        if (!VideoCore_Practice::instance()->user_can_read_job($job_id)) {
            status_header(403);
            exit;
        }
        $rel = sanitize_text_field((string) ($_GET['path'] ?? ''));

        try {
            $path = $this->resolve_job_path($job_id, $rel);
        } catch (InvalidArgumentException) {
            status_header(400);
            exit;
        }

        if (!is_readable($path)) {
            status_header(404);
            exit;
        }

        $inline = isset($_GET['inline']) && (string) wp_unslash($_GET['inline']) === '1';
        if ($inline && str_ends_with(strtolower($path), '.mp4')) {
            VideoCore_Gesture_Automate::instance()->stream_playable_mp4($path);
        }

        $mime = wp_check_filetype(basename($path));
        $type = $mime['type'] ?: 'application/octet-stream';
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $inline = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        header('Content-Type: ' . $type);
        header(
            'Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . basename($path) . '"'
        );
        header('Content-Length: ' . (string) filesize($path));
        readfile($path);
        exit;
    }

    private function delete_job_tree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_file($path)) {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function transcode_upload_to_mp4(string $src, string $dst, string &$detail = ''): bool
    {
        $detail = '';
        $python = VideoCore_Config::python_binary();
        if ($python === '' || !is_readable($python)) {
            $detail = __('Python del análisis no está disponible.', 'videocore');

            return false;
        }

        $command = sprintf(
            'cd %s && %s -m gesture_automate.browser_mp4 --for-analysis %s %s',
            escapeshellarg(untrailingslashit(VideoCore_Config::python_dir())),
            escapeshellarg($python),
            escapeshellarg($src),
            escapeshellarg($dst),
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, untrailingslashit(VideoCore_Config::python_dir()));
        if (!is_resource($process)) {
            $detail = __('No se pudo iniciar la conversión.', 'videocore');

            return false;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stderr = '';
        $start = time();
        $exit_code = 1;
        while (true) {
            $stderr .= stream_get_contents($pipes[2]) ?: '';
            stream_get_contents($pipes[1]);
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit_code = (int) $status['exitcode'];
                break;
            }
            if ((time() - $start) >= 180) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                $detail = __('La conversión tardó demasiado.', 'videocore');

                return false;
            }
            usleep(100000);
        }
        $stderr .= stream_get_contents($pipes[2]) ?: '';
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($process);
        if ($exit_code === -1) {
            $exit_code = $closed;
        }

        $ok = $exit_code === 0 && is_file($dst) && (int) filesize($dst) > 32;
        if (!$ok) {
            $detail = $this->transcode_failure_detail($stderr);
        }

        return $ok;
    }

    private function transcode_failure_detail(string $stderr): string
    {
        $lines = preg_split('/\R/', trim($stderr)) ?: [];
        $lines = array_values(array_filter(array_map('trim', $lines), static fn (string $line): bool => $line !== ''));
        $last = $lines === [] ? '' : (string) end($lines);
        if ($last === '') {
            return '';
        }

        return mb_substr($last, 0, 240);
    }

    private function assert_ajax_auth(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        if (!is_user_logged_in()) {
            wp_send_json_error([
                'message' => __('Debes iniciar sesión para practicar.', 'videocore'),
            ], 403);
        }

        if (!VideoCore_Config::is_gesture_ready()) {
            wp_send_json_error([
                'message' => __('Segmentación no disponible. Ejecuta install.sh en el plugin (MediaPipe).', 'videocore'),
            ], 503);
        }
    }

    private function job_dir(string $job_id): string
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $job_id)) {
            throw new InvalidArgumentException('job_id inválido');
        }

        return VideoCore_Config::gesture_jobs_dir() . '/' . $job_id;
    }

    private function resolve_job_path(string $job_id, string $relative): string
    {
        $relative = str_replace('\\', '/', $relative);
        if ($relative === '' || str_contains($relative, '..')) {
            throw new InvalidArgumentException('ruta inválida');
        }

        $job_dir = realpath($this->job_dir($job_id));
        if ($job_dir === false) {
            throw new InvalidArgumentException('job no encontrado');
        }

        $full = realpath($job_dir . '/' . ltrim($relative, '/'));
        $prefix = $job_dir . '/';
        if ($full === false || ($full !== $job_dir && !str_starts_with($full, $prefix))) {
            throw new InvalidArgumentException('fuera del job');
        }

        return $full;
    }

    private function download_url(string $job_id, string $relative): string
    {
        return add_query_arg([
            'action' => 'videocore_gesture_download',
            'job_id' => $job_id,
            'path' => $relative,
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
        ], admin_url('admin-ajax.php'));
    }

    /**
     * @param list<mixed> $relative_paths
     * @return list<array{path: string, url: string, name: string}>
     */
    private function files_payload_from_manifest_list(string $job_id, array $relative_paths): array
    {
        $files = [];
        foreach ($relative_paths as $relative) {
            if (!is_string($relative)) {
                continue;
            }
            $files[] = [
                'path' => $relative,
                'url' => $this->download_url($job_id, 'output/' . ltrim($relative, '/')),
                'name' => basename($relative),
            ];
        }

        return $files;
    }

    /**
     * Salida ya escrita en disco (p. ej. PHP cortado tras terminar Python).
     *
     * @return list<array{path: string, url: string, name: string}>
     */
    private function collect_output_files(string $job_id): array
    {
        $manifest_path = $this->job_dir($job_id) . '/output/manifest.json';
        if (!is_readable($manifest_path)) {
            return [];
        }

        $raw = file_get_contents($manifest_path);
        if ($raw === false) {
            return [];
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['files']) || !is_array($data['files'])) {
            return [];
        }

        $valleys = $this->job_dir($job_id) . '/output/flow_outputs/flow_valleys.json';
        if (!is_readable($valleys)) {
            return [];
        }

        return $this->files_payload_from_manifest_list($job_id, $data['files']);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function persist_run_to_db(string $job_id, array $params): void
    {
        try {
            $job_dir = $this->job_dir($job_id);
        } catch (InvalidArgumentException) {
            return;
        }

        VideoCore_Gesture_Store::instance()->save_from_job($job_dir, $job_id, $params);
    }
}
