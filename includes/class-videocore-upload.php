<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Interfaz pública de subida de videos vía shortcode [videocore_upload].
 */
final class VideoCore_Upload
{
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
        add_shortcode('videocore_upload', [$this, 'render_shortcode']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('wp_enqueue_scripts', [$this, 'maybe_enqueue_assets']);
        add_action('wp_ajax_videocore_upload_video', [$this, 'handle_upload']);
        add_filter('upload_mimes', [$this, 'allow_mp4_mime']);
        add_filter('wp_check_filetype_and_ext', [$this, 'fix_mp4_filetype'], 10, 4);
    }

    public function maybe_enqueue_assets(): void
    {
        if (!is_singular()) {
            return;
        }

        $post = get_post();
        if (!$post instanceof WP_Post || !has_shortcode($post->post_content, 'videocore_upload')) {
            return;
        }

        $this->enqueue_assets();
    }

    /**
     * Cualquier usuario logueado puede subir por defecto (filtro personalizable).
     */
    private function current_user_can_upload(): bool
    {
        return (bool) apply_filters(
            'videocore_can_upload',
            is_user_logged_in(),
            get_current_user_id(),
        );
    }

    /**
     * @param array<string, string|false> $data
     * @param array<string, mixed> $mimes
     * @return array<string, string|false>
     */
    public function fix_mp4_filetype(array $data, string $file, string $filename, array $mimes): array
    {
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'mp4') {
            $data['ext'] = 'mp4';
            $data['type'] = 'video/mp4';
        }

        return $data;
    }

    /**
     * @param array<string, string>|string $atts
     */
    public function render_shortcode(array|string $atts = []): string
    {
        $atts = shortcode_atts([
            'title' => __('Sube tu video', 'videocore'),
            'description' => __('Sube un archivo MP4 para obtener duración, resolución, FPS y cantidad de cuadros.', 'videocore'),
            'require_login' => 'true',
            'button_label' => __('Procesar video', 'videocore'),
        ], $atts, 'videocore_upload');

        $require_login = filter_var($atts['require_login'], FILTER_VALIDATE_BOOLEAN);

        if ($require_login && !is_user_logged_in()) {
            return $this->render_login_message();
        }

        $this->enqueue_assets();
        $config = $this->get_frontend_config();

        ob_start();
        ?>
        <div class="videocore-upload" id="videocore-upload"
             data-ajax-url="<?php echo esc_url($config['ajaxUrl']); ?>"
             data-nonce="<?php echo esc_attr($config['nonce']); ?>"
             data-max-bytes="<?php echo esc_attr((string) $config['maxBytes']); ?>"
             data-i18n="<?php echo esc_attr(wp_json_encode($config['i18n'])); ?>">
            <div class="videocore-upload__header">
                <h2 class="videocore-upload__title"><?php echo esc_html($atts['title']); ?></h2>
                <p class="videocore-upload__description"><?php echo esc_html($atts['description']); ?></p>
            </div>

            <form class="videocore-upload__form" id="videocore-upload-form" novalidate>
                <div class="videocore-upload__dropzone" id="videocore-dropzone" tabindex="0" role="button"
                     aria-label="<?php esc_attr_e('Selecciona o arrastra un archivo MP4', 'videocore'); ?>">
                    <input type="file" id="videocore-file" name="videocore_file"
                           accept="video/mp4,.mp4" class="videocore-upload__input" />
                    <div class="videocore-upload__dropzone-inner">
                        <span class="videocore-upload__icon" aria-hidden="true">&#9654;</span>
                        <p class="videocore-upload__dropzone-text">
                            <?php esc_html_e('Arrastra tu MP4 aquí', 'videocore'); ?>
                        </p>
                        <p class="videocore-upload__dropzone-sub">
                            <?php esc_html_e('o haz clic para seleccionar', 'videocore'); ?>
                        </p>
                        <p class="videocore-upload__file-name" id="videocore-file-name"></p>
                    </div>
                </div>

                <div class="videocore-upload__progress videocore-upload__progress--hidden" id="videocore-progress">
                    <div class="videocore-upload__progress-bar" id="videocore-progress-bar"></div>
                    <p class="videocore-upload__progress-text" id="videocore-progress-text">
                        <?php esc_html_e('Subiendo…', 'videocore'); ?>
                    </p>
                </div>

                <button type="submit" class="videocore-upload__submit" id="videocore-submit" disabled>
                    <?php echo esc_html($atts['button_label']); ?>
                </button>
            </form>

            <div class="videocore-upload__result videocore-upload__result--hidden" id="videocore-result" role="status"></div>
            <div class="videocore-upload__error videocore-upload__error--hidden" id="videocore-error" role="alert"></div>
        </div>
        <?php
        return (string) ob_get_clean();
    }

    public function register_assets(): void
    {
        wp_register_style(
            'videocore-upload',
            VIDEOCORE_PLUGIN_URL . 'assets/css/videocore-upload.css',
            [],
            VIDEOCORE_VERSION,
        );

        wp_register_script(
            'videocore-upload',
            VIDEOCORE_PLUGIN_URL . 'assets/js/videocore-upload.js',
            [],
            VIDEOCORE_VERSION,
            true,
        );
    }

    private function enqueue_assets(): void
    {
        wp_enqueue_style('videocore-upload');
        wp_enqueue_script('videocore-upload');

        wp_localize_script('videocore-upload', 'videoCoreUpload', $this->get_frontend_config());
    }

    /**
     * @return array{ajaxUrl: string, nonce: string, maxBytes: int, maxLabel: string, i18n: array<string, string>}
     */
    private function get_frontend_config(): array
    {
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('videocore_upload_video'),
            'maxBytes' => wp_max_upload_size(),
            'maxLabel' => size_format(wp_max_upload_size()),
            'i18n' => [
                'invalidType' => __('Solo se permiten archivos MP4.', 'videocore'),
                'tooLarge' => sprintf(
                    __('El archivo supera el tamaño máximo de subida (%s).', 'videocore'),
                    size_format(wp_max_upload_size()),
                ),
                'selectFile' => __('Selecciona un archivo MP4 primero.', 'videocore'),
                'uploading' => __('Subiendo…', 'videocore'),
                'processing' => __('Procesando video…', 'videocore'),
                'success' => __('¡Video procesado correctamente!', 'videocore'),
                'error' => __('Ocurrió un error. Inténtalo de nuevo.', 'videocore'),
                'sessionExpired' => __('La sesión expiró. Recarga la página e inténtalo de nuevo.', 'videocore'),
                'duration' => __('Duración', 'videocore'),
                'resolution' => __('Resolución', 'videocore'),
                'fps' => __('FPS', 'videocore'),
                'frames' => __('Cuadros', 'videocore'),
                'file' => __('Archivo', 'videocore'),
                'seconds' => __('segundos', 'videocore'),
            ],
        ];
    }

    public function allow_mp4_mime(array $mimes): array
    {
        $mimes['mp4'] = 'video/mp4';

        return $mimes;
    }

    public function handle_upload(): void
    {
        check_ajax_referer('videocore_upload_video', 'nonce');

        if (!is_user_logged_in()) {
            wp_send_json_error(['message' => __('Debes iniciar sesión para subir videos.', 'videocore')], 403);
        }

        if (!$this->current_user_can_upload()) {
            wp_send_json_error(['message' => __('No tienes permiso para subir videos.', 'videocore')], 403);
        }

        @set_time_limit(300);

        if (!VideoCore_Config::is_python_ready()) {
            wp_send_json_error([
                'message' => __('El procesamiento de video no está disponible. Contacta al administrador.', 'videocore'),
            ], 503);
        }

        if (empty($_FILES['videocore_file']) || !is_array($_FILES['videocore_file'])) {
            wp_send_json_error(['message' => __('No se subió ningún archivo.', 'videocore')], 400);
        }

        $file = $_FILES['videocore_file'];

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            wp_send_json_error(['message' => $this->upload_error_message((int) $file['error'])], 400);
        }

        $file_type = wp_check_filetype($file['name'], ['mp4' => 'video/mp4']);
        if ($file_type['ext'] !== 'mp4' || $file_type['type'] !== 'video/mp4') {
            wp_send_json_error(['message' => __('Solo se permiten archivos MP4.', 'videocore')], 400);
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $upload = wp_handle_upload($file, ['test_form' => false, 'mimes' => ['mp4' => 'video/mp4']]);

        if (isset($upload['error'])) {
            wp_send_json_error(['message' => $upload['error']], 400);
        }

        $attachment_id = $this->create_attachment($upload['file'], $file['name']);

        if (is_wp_error($attachment_id)) {
            wp_send_json_error(['message' => $attachment_id->get_error_message()], 500);
        }

        $service = VideoCore_Service::instance();
        $processed = $service->process_file($upload['file'], $attachment_id);

        if (!$processed) {
            $error = get_post_meta($attachment_id, '_videocore_error', true);

            wp_send_json_error([
                'message' => is_string($error) && $error !== '' ? $error : __('Error al procesar el video.', 'videocore'),
                'attachment_id' => $attachment_id,
            ], 422);
        }

        wp_send_json_success([
            'attachment_id' => $attachment_id,
            'metadata' => $service->get_metadata($attachment_id),
        ]);
    }

    /**
     * @param array{file: string, url?: string, type?: string} $upload
     */
    private function create_attachment(string $file_path, string $original_name): int|WP_Error
    {
        $attachment = [
            'post_mime_type' => 'video/mp4',
            'post_title' => sanitize_text_field(pathinfo($original_name, PATHINFO_FILENAME)),
            'post_content' => '',
            'post_status' => 'inherit',
        ];

        $service = VideoCore_Service::instance();
        remove_action('add_attachment', [$service, 'on_attachment_uploaded']);

        $attachment_id = wp_insert_attachment($attachment, $file_path);

        add_action('add_attachment', [$service, 'on_attachment_uploaded']);

        if (is_wp_error($attachment_id)) {
            return $attachment_id;
        }

        $metadata = wp_generate_attachment_metadata($attachment_id, $file_path);
        wp_update_attachment_metadata($attachment_id, $metadata);

        return $attachment_id;
    }

    private function upload_error_message(int $code): string
    {
        return match ($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf(
                __('El archivo supera el tamaño máximo de subida (%s).', 'videocore'),
                size_format(wp_max_upload_size()),
            ),
            UPLOAD_ERR_PARTIAL => __('El archivo se subió solo parcialmente.', 'videocore'),
            UPLOAD_ERR_NO_FILE => __('No se subió ningún archivo.', 'videocore'),
            default => __('Error al subir. Inténtalo de nuevo.', 'videocore'),
        };
    }

    private function render_login_message(): string
    {
        $login_url = wp_login_url(get_permalink() ?: home_url('/'));

        return sprintf(
            '<div class="videocore-upload videocore-upload--login"><p>%s</p><p><a class="videocore-upload__login-link" href="%s">%s</a></p></div>',
            esc_html__('Debes iniciar sesión para subir videos.', 'videocore'),
            esc_url($login_url),
            esc_html__('Iniciar sesión', 'videocore'),
        );
    }
}
