<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Automatización por lotes (complemento separado de VideoCore_Gesture).
 */
final class VideoCore_Gesture_Automate
{
    private const NONCE_ACTION = 'videocore_automate_batch';

    private const ADMIN_NONCE = 'videocore_automate_admin';

    /** El recálculo manual sigue en el código; esta bandera lo oculta y no lo ejecuta. */
    private const MANUAL_VALLEYS_ENABLED = false;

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
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('admin_init', [$this, 'maybe_serve_download']);
        add_action('wp_ajax_videocore_automate_batch', [$this, 'handle_batch']);
        add_action('wp_ajax_videocore_automate_result_detail', [$this, 'ajax_result_detail']);
        add_action('wp_ajax_videocore_automate_manual_valleys', [$this, 'ajax_manual_valleys']);
    }

    public function register_admin_menu(): void
    {
        add_submenu_page(
            'options-general.php',
            __('Automatizar gestos', 'videocore'),
            __('Automatizar gestos', 'videocore'),
            'manage_options',
            'videocore-automate',
            [$this, 'render_admin_page'],
        );
    }

    public function enqueue_admin_assets(string $hook): void
    {
        if ($hook !== 'settings_page_videocore-automate') {
            return;
        }

        wp_enqueue_style(
            'videocore-gesture-admin',
            VIDEOCORE_PLUGIN_URL . 'assets/css/videocore-gesture-admin.css',
            [],
            VIDEOCORE_VERSION,
        );

        wp_enqueue_style(
            'videocore-automate-admin',
            VIDEOCORE_PLUGIN_URL . 'assets/css/videocore-automate-admin.css',
            ['videocore-gesture-admin'],
            VIDEOCORE_VERSION,
        );

        wp_enqueue_script(
            'chartjs',
            'https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js',
            [],
            '4.4.6',
            true,
        );

        wp_enqueue_script(
            'videocore-automate-admin',
            VIDEOCORE_PLUGIN_URL . 'assets/js/videocore-automate-admin.js',
            ['chartjs'],
            VIDEOCORE_VERSION,
            true,
        );

        $results = $this->scan_automate_results();

        wp_localize_script('videocore-automate-admin', 'videoCoreAutomateAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'batchNonce' => wp_create_nonce(self::NONCE_ACTION),
            'adminNonce' => wp_create_nonce(self::ADMIN_NONCE),
            'results' => $results,
            'manualEnabled' => self::MANUAL_VALLEYS_ENABLED,
            'i18n' => [
                'batchRunning' => __('Ejecutando… puede tardar mucho.', 'videocore'),
                'batchEmpty' => __('Sin respuesta (timeout PHP/Apache). Revisa segmentos/ en uploads o usa el CLI.', 'videocore'),
                'loading' => __('Cargando gráfica y segmentos…', 'videocore'),
                'chartTitle' => __('Detección de gestos basada en valles de E', 'videocore'),
                'segmentsTitle' => __('Segmentos de video', 'videocore'),
                'noSegments' => __('No hay archivos MP4 en segmentos/ para este resultado.', 'videocore'),
                'trimmedVideo' => __('Descargar video recortado', 'videocore'),
                'nowPlaying' => __('Reproduciendo:', 'videocore'),
                'downloadSegment' => __('Descargar', 'videocore'),
                'videoError' => __('No se pudo reproducir el segmento. Prueba Descargar o recarga la página.', 'videocore'),
                'manualRun' => __('Calcular con el método manual', 'videocore'),
                'manualAgain' => __('Volver a calcular el método manual', 'videocore'),
                'manualBusy' => __('Calculando los valles manuales…', 'videocore'),
                'manualHint' => __('Usa la energía ya guardada de este video. No sustituye el análisis ni los segmentos.', 'videocore'),
                'cropLine' => __('Inicio de la pausa', 'videocore'),
            ],
        ]);
    }

    public function render_admin_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $input = VideoCore_Config::automate_input_dir();
        $segmentos = VideoCore_Config::automate_segmentos_dir();
        $outputs = VideoCore_Config::automate_outputs_dir();
        $ready = VideoCore_Config::is_automate_ready();
        $results = $this->scan_automate_results();
        ?>
        <div class="wrap videocore-automate-tabs">
            <h1><?php esc_html_e('Automatizar gestos', 'videocore'); ?></h1>

            <nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e('Secciones', 'videocore'); ?>">
                <a href="#batch" class="nav-tab nav-tab-active" data-videocore-automate-tab="batch" aria-selected="true">
                    <?php esc_html_e('Lote manual', 'videocore'); ?>
                </a>
                <a href="#results" class="nav-tab" data-videocore-automate-tab="results" aria-selected="false">
                    <?php esc_html_e('Resultados', 'videocore'); ?>
                    <?php if ($results !== []) : ?>
                        <span class="count">(<?php echo (int) count($results); ?>)</span>
                    <?php endif; ?>
                </a>
            </nav>

            <div class="videocore-automate-panel" data-videocore-automate-panel="batch">
                <p><?php esc_html_e('Equivalente al script automatizar_gestos: procesa todos los videos de una carpeta, detecta gestos por optical flow y exporta MP4 en segmentos/.', 'videocore'); ?></p>

                <?php if (!$ready) : ?>
                    <div class="notice notice-error"><p><?php esc_html_e('gesture_automate no está listo. Ejecuta install.sh en el plugin.', 'videocore'); ?></p></div>
                <?php endif; ?>

                <table class="widefat striped" style="max-width:960px">
                    <tbody>
                    <tr><th><?php esc_html_e('Entrada (videos_entrada)', 'videocore'); ?></th><td><code><?php echo esc_html($input); ?></code></td></tr>
                    <tr><th><?php esc_html_e('Segmentos', 'videocore'); ?></th><td><code><?php echo esc_html($segmentos); ?></code></td></tr>
                    <tr><th><?php esc_html_e('Salidas unificadas', 'videocore'); ?></th><td><code><?php echo esc_html($outputs); ?></code></td></tr>
                    </tbody>
                </table>

                <p><?php esc_html_e('Coloca videos (y subcarpetas) en la carpeta de entrada. La estructura se replica en segmentos y outputs_unificados.', 'videocore'); ?></p>

                <p>
                    <label><?php esc_html_e('Workers (paralelo)', 'videocore'); ?>
                        <input type="number" id="videocore-automate-workers" value="3" min="1" max="8" />
                    </label>
                </p>
                <p>
                    <button type="button" class="button button-primary" id="videocore-automate-run" <?php disabled(!$ready); ?>>
                        <?php esc_html_e('Ejecutar batch', 'videocore'); ?>
                    </button>
                </p>
                <pre id="videocore-automate-log" class="videocore-automate-log"></pre>
            </div>

            <div class="videocore-automate-panel" data-videocore-automate-panel="results" hidden>
                <p class="description">
                    <?php esc_html_e('Gráfica importada del JSON de señales (misma vista que Pruebas de gestos) y lista de MP4 generados por la automatización (lote o shortcode).', 'videocore'); ?>
                </p>

                <?php if ($results === []) : ?>
                    <p><?php esc_html_e('Aún no hay resultados. Ejecuta un batch o usa «Recortar y segmentar gestos (automático)» en el shortcode.', 'videocore'); ?></p>
                <?php else : ?>
                    <div class="videocore-automate-results-layout">
                        <div class="videocore-automate-results-list" role="listbox" aria-label="<?php esc_attr_e('Resultados', 'videocore'); ?>">
                            <?php foreach ($results as $row) : ?>
                                <div class="videocore-automate-result">
                                    <button type="button" role="option" data-result-key="<?php echo esc_attr($row['key']); ?>">
                                        <?php echo esc_html($row['label']); ?>
                                        <span class="meta">
                                            <?php
                                            echo esc_html(
                                                ($row['source'] === 'job'
                                                    ? __('Shortcode', 'videocore')
                                                    : __('Lote', 'videocore'))
                                                . ' · '
                                                . wp_date(get_option('date_format') . ' ' . get_option('time_format'), (int) $row['mtime'])
                                            );
                                            ?>
                                        </span>
                                    </button>
                                    <?php if (($row['job_id'] ?? '') !== '') : ?>
                                        <a class="videocore-automate-compare" href="<?php echo esc_url(VideoCore_Practice::instance()->comparison_url((string) $row['job_id'])); ?>">
                                            <?php esc_html_e('Ver comparación con experto', 'videocore'); ?>
                                        </a>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div id="videocore-automate-detail" class="videocore-automate-detail">
                            <p class="description"><?php esc_html_e('Selecciona un resultado de la lista.', 'videocore'); ?></p>
                        </div>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    public function handle_batch(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Sin permiso.', 'videocore')], 403);
        }

        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        if (!VideoCore_Config::is_automate_ready()) {
            wp_send_json_error(['message' => __('gesture_automate no instalado.', 'videocore')], 503);
        }

        @ini_set('max_execution_time', '0');
        @set_time_limit(0);

        wp_mkdir_p(VideoCore_Config::automate_input_dir());
        wp_mkdir_p(VideoCore_Config::automate_segmentos_dir());
        wp_mkdir_p(VideoCore_Config::automate_outputs_dir());

        $workers = max(1, min(8, (int) ($_POST['workers'] ?? 3)));

        $bridge = VideoCore_Bridge::create();
        $result = $bridge->automate_cli([
            'batch',
            '--input-dir', VideoCore_Config::automate_input_dir(),
            '--segmentos-dir', VideoCore_Config::automate_segmentos_dir(),
            '--output-dir', VideoCore_Config::automate_outputs_dir(),
            '--workers', (string) $workers,
        ]);

        if ($result['exit_code'] !== 0 || !is_array($result['data'])) {
            wp_send_json_error([
                'message' => is_array($result['data']) ? ($result['data']['message'] ?? 'Error') : 'Error batch',
                'stdout' => $result['stdout'],
            ], 422);
        }

        wp_send_json_success($result['data']);
    }

    public function ajax_result_detail(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Sin permiso.', 'videocore')], 403);
        }

        check_ajax_referer(self::ADMIN_NONCE, 'nonce');

        $key = sanitize_text_field((string) ($_POST['result_key'] ?? ''));
        $resolved = $this->resolve_result_key($key);
        if ($resolved === null) {
            wp_send_json_error(['message' => __('Resultado no encontrado.', 'videocore')], 404);
        }

        $chart = $this->chart_for_result($resolved);
        if ($chart === null) {
            wp_send_json_error(['message' => __('No se pudo leer el JSON de señales.', 'videocore')], 422);
        }

        $segments = [];
        foreach ($resolved['segment_paths'] as $seg_abs) {
            $rel = $this->relative_from_videocore_root($seg_abs);
            if ($rel === null) {
                continue;
            }
            $segments[] = [
                'name' => basename($seg_abs),
                'url' => $this->download_url($rel, false),
                'play_url' => $this->download_url($rel, true),
            ];
        }

        $trimmed_url = null;
        if ($resolved['trimmed_path'] !== null && is_readable($resolved['trimmed_path'])) {
            $trim_rel = $this->relative_from_videocore_root($resolved['trimmed_path']);
            if ($trim_rel !== null) {
                $trimmed_url = $this->download_url($trim_rel);
            }
        }

        wp_send_json_success([
            'label' => $resolved['label'],
            'smooth_tag' => $chart['smooth_tag'],
            'chart' => $chart['chart'],
            'notes' => $chart['notes'],
            'has_manual' => $chart['has_manual'],
            'segments' => $segments,
            'trimmed_url' => $trimmed_url,
        ]);
    }

    public function ajax_manual_valleys(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Sin permiso.', 'videocore')], 403);
        }

        check_ajax_referer(self::ADMIN_NONCE, 'nonce');

        if (!self::MANUAL_VALLEYS_ENABLED) {
            wp_send_json_error(['message' => __('El cálculo manual está desactivado.', 'videocore')], 403);
        }

        $key = sanitize_text_field((string) ($_POST['result_key'] ?? ''));
        $resolved = $this->resolve_result_key($key);
        if ($resolved === null) {
            wp_send_json_error(['message' => __('Resultado no encontrado.', 'videocore')], 404);
        }

        $signals = $resolved['signals_path'];
        $manual = $this->manual_signals_path($signals);
        $force = ((string) ($_POST['force'] ?? '')) === '1';
        $fresh = is_readable($manual) && filemtime($manual) >= filemtime($signals);
        if ($force || !$fresh) {
            if (!VideoCore_Config::is_gesture_ready()) {
                wp_send_json_error([
                    'message' => __('El cálculo manual no está disponible. Ejecuta install.sh.', 'videocore'),
                ], 503);
            }

            $result = VideoCore_Bridge::create()->gesture_cli([
                'manual-valleys',
                '--signals',
                $signals,
                '--output',
                $manual,
            ], 60);
            $data = is_array($result['data']) ? $result['data'] : [];
            if ($result['exit_code'] !== 0 || ($data['status'] ?? '') !== 'ok' || !is_readable($manual)) {
                $message = trim((string) ($data['message'] ?? ''));
                wp_send_json_error([
                    'message' => $message !== '' ? $message : __('No se pudo calcular el método manual.', 'videocore'),
                ], 422);
            }
        }

        $chart = $this->chart_for_result($resolved);
        if ($chart === null || !$chart['has_manual']) {
            wp_send_json_error(['message' => __('No se pudo leer la comparación.', 'videocore')], 422);
        }

        wp_send_json_success([
            'smooth_tag' => $chart['smooth_tag'],
            'chart' => $chart['chart'],
            'notes' => $chart['notes'],
            'has_manual' => true,
        ]);
    }

    /**
     * @param array{label: string, signals_path: string} $resolved
     * @return array{
     *   smooth_tag: string,
     *   chart: array<string, mixed>,
     *   notes: list<string>,
     *   has_manual: bool
     * }|null
     */
    private function chart_for_result(array $resolved): ?array
    {
        $signals = $resolved['signals_path'];
        $store = VideoCore_Gesture_Store::instance();
        $manual = $this->manual_signals_path($signals);
        $has_manual = self::MANUAL_VALLEYS_ENABLED && is_readable($manual);
        if (!$has_manual) {
            $payload = $store->chart_payload_from_json_file(
                $signals,
                $resolved['label'],
                $this->recorte_final_for_signals($signals),
            );
            if ($payload === null) {
                return null;
            }

            return [
                'smooth_tag' => (string) ($payload['smooth_tag'] ?? ''),
                'chart' => [
                    'runs' => [$payload],
                    'threshold_e' => $payload['threshold_e'] ?? null,
                ],
                'notes' => [],
                'has_manual' => false,
            ];
        }

        $automatic = $store->chart_payload_from_json_file($signals, __('Automático', 'videocore'));
        $manual_payload = $store->chart_payload_from_json_file($manual, __('Manual', 'videocore'));
        if ($automatic === null || $manual_payload === null) {
            return null;
        }

        $frames = is_array($automatic['frames'] ?? null) ? $automatic['frames'] : [];
        $last = $frames === [] ? 0 : (int) $frames[array_key_last($frames)];
        $crop = $this->recorte_final_for_signals($signals);
        $crop_frame = ($crop !== null && $crop < $last) ? $crop : null;
        $notes = [
            $this->valley_note($signals, __('Automático', 'videocore')),
            $this->valley_note($manual, __('Manual', 'videocore')),
        ];
        if ($crop !== null && $crop_frame === null) {
            $notes[] = __('Esta serie ya está guardada solo hasta el inicio de la pausa de 5 s.', 'videocore');
        } elseif ($crop_frame !== null) {
            $notes[] = __('La línea vertical es el inicio de la pausa de 5 s. La serie sigue después de ese punto.', 'videocore');
        }

        return [
            'smooth_tag' => '',
            'chart' => [
                'runs' => [$automatic, $manual_payload],
                'threshold_e' => null,
                'crop_frame' => $crop_frame,
            ],
            'notes' => $notes,
            'has_manual' => true,
        ];
    }

    private function manual_signals_path(string $signals_path): string
    {
        if (str_ends_with($signals_path, '_signals.json')) {
            return substr($signals_path, 0, -strlen('_signals.json')) . '_manual.json';
        }

        return $signals_path . '.manual.json';
    }

    private function valley_note(string $path, string $name): string
    {
        $raw = is_readable($path) ? file_get_contents($path) : false;
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $meta = is_array($decoded) && is_array($decoded['valleys'] ?? null) ? $decoded['valleys'] : [];
        $frames = $meta['gesture_frames'] ?? [];
        $count = is_array($frames) ? count($frames) : 0;

        return sprintf(
            /* translators: 1: method name, 2: smoothing, 3: prominence, 4: distance, 5: threshold, 6: valley count */
            __('%1$s: %2$s · prominencia %3$s · distancia %4$s fotogramas · umbral %5$s · %6$d valles', 'videocore'),
            $name,
            (string) ($meta['smoothing_detail'] ?? ''),
            $this->format_valley_number($meta['minProm'] ?? null),
            $this->format_valley_number($meta['minDist'] ?? null),
            $this->format_valley_number($meta['threshold_E'] ?? null),
            $count,
        );
    }

    private function format_valley_number(mixed $value): string
    {
        if (!is_numeric($value)) {
            return '—';
        }

        $text = rtrim(rtrim(sprintf('%.4f', (float) $value), '0'), '.');

        return $text === '' ? '0' : $text;
    }

    public function maybe_serve_download(): void
    {
        if (!isset($_GET['action']) || $_GET['action'] !== 'videocore_automate_download') {
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Sin permiso.', 'videocore'), '', ['response' => 403]);
        }

        $nonce = isset($_REQUEST['nonce'])
            ? sanitize_text_field(wp_unslash((string) $_REQUEST['nonce']))
            : '';
        if (!wp_verify_nonce($nonce, self::ADMIN_NONCE)) {
            wp_die(esc_html__('Enlace caducado. Recarga la página.', 'videocore'), '', ['response' => 403]);
        }

        $rel = isset($_GET['file']) ? wp_unslash((string) $_GET['file']) : '';
        $rel = str_replace("\0", '', str_replace('\\', '/', $rel));
        // sanitize_text_field() colapsa espacios dobles y rompe nombres como "Experto 1  - …".
        if ($rel === '' || str_contains($rel, '..') || preg_match('/[[:cntrl:]]/', $rel) === 1) {
            wp_die(esc_html__('Archivo no válido.', 'videocore'), '', ['response' => 400]);
        }

        $abs = $this->absolute_from_videocore_relative($rel);
        if ($abs === null || !is_file($abs)) {
            wp_die(esc_html__('Archivo no encontrado.', 'videocore'), '', ['response' => 404]);
        }
        if (!is_readable($abs)) {
            wp_die(esc_html__('No se puede leer el archivo.', 'videocore'), '', ['response' => 403]);
        }

        $mime = wp_check_filetype($abs)['type'] ?: 'application/octet-stream';
        if ($mime === 'application/octet-stream' && str_ends_with(strtolower($abs), '.mp4')) {
            $mime = 'video/mp4';
        }
        $inline = isset($_GET['inline']) && (string) $_GET['inline'] === '1';
        if ($inline && str_ends_with(strtolower($abs), '.mp4')) {
            $playable = $this->browser_playable_mp4($abs);
            if ($playable === null) {
                wp_die(
                    esc_html__('No se pudo preparar el video para el navegador.', 'videocore'),
                    '',
                    ['response' => 500],
                );
            }
            $abs = $playable;
            $mime = 'video/mp4';
        }

        $this->stream_media_file($abs, $mime, $inline);
    }

    /**
     * Entrega un MP4 que el navegador puede reproducir (H.264, moov al inicio, rangos).
     */
    public function stream_playable_mp4(string $abs): void
    {
        $playable = $this->browser_playable_mp4($abs);
        if ($playable === null) {
            status_header(500);
            exit;
        }

        $this->stream_media_file($playable, 'video/mp4', true);
    }

    /**
     * H.264 con moov al inicio. Los segmentos salen de OpenCV como mp4v, que el navegador no reproduce.
     */
    private function browser_playable_mp4(string $abs): ?string
    {
        $dir = VideoCore_Config::automate_base_dir() . '/.browser-preview';
        if (!wp_mkdir_p($dir)) {
            return null;
        }
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            file_put_contents($htaccess, "Require all denied\n");
        }

        $key = hash('sha256', $abs . '|' . (string) filemtime($abs) . '|' . (string) filesize($abs));
        $dst = $dir . '/' . $key . '.mp4';
        if ($this->cached_mp4_is_playable($dst)) {
            return $dst;
        }
        if (is_file($dst)) {
            @unlink($dst);
        }

        $lock = fopen($dst . '.lock', 'c');
        if ($lock === false) {
            return null;
        }
        flock($lock, LOCK_EX);
        try {
            if ($this->cached_mp4_is_playable($dst)) {
                return $dst;
            }
            $partial = $dst . '.partial';
            if (!$this->transcode_browser_mp4($abs, $partial) || !$this->mp4_is_browser_playable($partial)) {
                @unlink($partial);

                return null;
            }
            @chmod($partial, 0644);
            if (!@rename($partial, $dst)) {
                return $this->mp4_is_browser_playable($partial) ? $partial : null;
            }

            return $dst;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            @unlink($dst . '.lock');
        }
    }

    private function transcode_browser_mp4(string $src, string $dst): bool
    {
        $python = VideoCore_Config::python_binary();
        if ($python === '' || !is_readable($python)) {
            return false;
        }

        $command = sprintf(
            'cd %s && %s -m gesture_automate.browser_mp4 %s %s',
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
            return false;
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $start = time();
        $exit_code = 1;
        while (true) {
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

                return false;
            }
            usleep(100000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closed = proc_close($process);
        if ($exit_code === -1) {
            $exit_code = $closed;
        }

        return $exit_code === 0 && is_file($dst) && (int) filesize($dst) > 32;
    }

    private function cached_mp4_is_playable(string $path): bool
    {
        return is_file($path) && is_readable($path) && (int) filesize($path) > 32 && $this->mp4_is_browser_playable($path);
    }

    /**
     * H.264 o HEVC con el átomo moov antes de mdat. Chrome y Firefox no reproducen mp4v.
     */
    private function mp4_is_browser_playable(string $path): bool
    {
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return false;
        }

        $size = filesize($path);
        if ($size === false || $size < 32) {
            fclose($fh);

            return false;
        }

        $moov_at = null;
        $moov_size = 0;
        $mdat_at = null;
        $pos = 0;
        $size = (int) $size;
        while ($pos + 8 <= $size) {
            if (fseek($fh, $pos) !== 0) {
                break;
            }
            $header = fread($fh, 8);
            if (!is_string($header) || strlen($header) < 8) {
                break;
            }
            $box = unpack('Nsize', substr($header, 0, 4));
            $box_size = (int) ($box['size'] ?? 0);
            $type = substr($header, 4, 4);
            $header_len = 8;
            if ($box_size === 1) {
                $extended = fread($fh, 8);
                if (!is_string($extended) || strlen($extended) < 8) {
                    break;
                }
                $wide = unpack('Nhi/Nlo', $extended);
                $box_size = ((int) $wide['hi'] << 32) + (int) $wide['lo'];
                $header_len = 16;
            }
            if ($box_size < $header_len || $pos + $box_size > $size) {
                break;
            }
            if ($type === 'moov') {
                $moov_at = $pos;
                $moov_size = $box_size;
            } elseif ($type === 'mdat' && $mdat_at === null) {
                $mdat_at = $pos;
            }
            $pos += $box_size;
        }

        $moov = '';
        if ($moov_at !== null && $moov_size > 0 && fseek($fh, $moov_at) === 0) {
            $read = fread($fh, $moov_size);
            $moov = is_string($read) ? $read : '';
        }
        fclose($fh);

        if ($moov_at === null || $mdat_at === null || $moov_at > $mdat_at || $moov === '') {
            return false;
        }

        $idx = strpos($moov, 'stsd');
        if ($idx === false || $idx + 20 > strlen($moov)) {
            return false;
        }

        return in_array(substr($moov, $idx + 16, 4), ['avc1', 'avc3', 'hvc1', 'hev1'], true);
    }

    private function stream_media_file(string $abs, string $mime, bool $inline): void
    {
        $size = filesize($abs);
        if ($size === false || $size < 1 || !is_readable($abs)) {
            wp_die(esc_html__('No se puede leer el archivo.', 'videocore'), '', ['response' => 403]);
        }

        @ini_set('zlib.output_compression', '0');
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }

        $size = (int) $size;
        $range = $this->requested_byte_range($size);
        $start = $range['start'] ?? 0;
        $end = $range['end'] ?? ($size - 1);
        $length = $end - $start + 1;

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        if ($range !== null) {
            status_header(206);
            header(sprintf('Content-Range: bytes %d-%d/%d', $start, $end, $size));
        }
        header('Content-Type: ' . $mime);
        header('Accept-Ranges: bytes');
        header('Content-Length: ' . (string) $length);
        $filename = str_replace(['"', '\\'], '', basename($abs));
        header(
            'Content-Disposition: '
            . ($inline ? 'inline' : 'attachment')
            . '; filename="' . $filename . '"',
        );

        $fp = fopen($abs, 'rb');
        if ($fp === false) {
            status_header(500);
            exit;
        }
        if ($start > 0) {
            fseek($fp, $start);
        }
        $left = $length;
        while ($left > 0 && !feof($fp)) {
            $chunk = fread($fp, (int) min(1024 * 1024, $left));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $left -= strlen($chunk);
            flush();
        }
        fclose($fp);
        exit;
    }

    /**
     * @return array{start: int, end: int}|null
     */
    private function requested_byte_range(int $size): ?array
    {
        $header = isset($_SERVER['HTTP_RANGE']) ? (string) $_SERVER['HTTP_RANGE'] : '';
        if ($header === '' || $size < 1 || !preg_match('/bytes=(\d*)-(\d*)/', $header, $matches)) {
            return null;
        }

        $start_spec = $matches[1];
        $end_spec = $matches[2];
        if ($start_spec === '' && $end_spec === '') {
            return null;
        }

        if ($start_spec === '') {
            $suffix = (int) $end_spec;
            if ($suffix < 1) {
                $this->reject_byte_range($size);
            }
            $start = max(0, $size - $suffix);
            $end = $size - 1;
        } else {
            $start = (int) $start_spec;
            $end = $end_spec === '' ? $size - 1 : (int) $end_spec;
        }

        if ($start > $end || $start >= $size) {
            $this->reject_byte_range($size);
        }

        return ['start' => $start, 'end' => min($end, $size - 1)];
    }

    private function reject_byte_range(int $size): void
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        status_header(416);
        header('Content-Range: bytes */' . $size);
        exit;
    }

    /**
     * @return list<array{key: string, label: string, source: string, mtime: int, job_id?: string}>
     */
    private function scan_automate_results(): array
    {
        $items = [];
        $seen = [];

        $outputs = VideoCore_Config::automate_outputs_dir();
        if (is_dir($outputs)) {
            foreach ($this->find_signals_json_files($outputs) as $abs) {
                $rel = $this->relative_from_videocore_root($abs);
                if ($rel === null) {
                    continue;
                }
                $key = 'batch:' . $rel;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $items[] = [
                    'key' => $key,
                    'label' => $this->label_from_signals_path($abs, 'batch'),
                    'source' => 'batch',
                    'mtime' => (int) filemtime($abs),
                ];
            }
        }

        $jobs_root = VideoCore_Config::gesture_jobs_dir();
        if (is_dir($jobs_root)) {
            $dirs = glob($jobs_root . '/*', GLOB_ONLYDIR) ?: [];
            foreach ($dirs as $job_dir) {
                $job_id = basename($job_dir);
                if (!preg_match('/^[a-f0-9\-]{36}$/i', $job_id)) {
                    continue;
                }
                $automate_out = $job_dir . '/automate/outputs';
                if (!is_dir($automate_out)) {
                    continue;
                }
                $found = $this->find_signals_json_files($automate_out);
                if ($found === []) {
                    continue;
                }
                $abs = $found[0];
                foreach ($found as $candidate) {
                    if (filemtime($candidate) > filemtime($abs)) {
                        $abs = $candidate;
                    }
                }
                $rel = $this->relative_from_videocore_root($abs);
                if ($rel === null) {
                    continue;
                }
                $key = 'job:' . $job_id;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $items[] = [
                    'key' => $key,
                    'label' => $this->label_from_signals_path($abs, 'job', $job_id),
                    'source' => 'job',
                    'job_id' => $job_id,
                    'mtime' => (int) filemtime($abs),
                ];
            }
        }

        usort(
            $items,
            static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime'],
        );

        return $items;
    }

    /**
     * @return list<string>
     */
    private function find_signals_json_files(string $root): array
    {
        $root = realpath($root);
        if ($root === false) {
            return [];
        }

        $matches = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = $file->getFilename();
            if (
                !str_contains($name, '_manual')
                && (
                    $name === 'flow_signals.json'
                    || str_ends_with($name, '_signals.json')
                )
            ) {
                $parent = basename($file->getPath());
                if ($parent === 'flow_outputs' || str_contains($file->getPathname(), 'flow_outputs')) {
                    $matches[] = $file->getPathname();
                }
            }
        }

        return $matches;
    }

    /**
     * @return array{
     *   label: string,
     *   signals_path: string,
     *   segment_paths: list<string>,
     *   trimmed_path: string|null
     * }|null
     */
    private function resolve_result_key(string $key): ?array
    {
        if (str_starts_with($key, 'batch:')) {
            $rel = substr($key, 6);
            $abs = $this->absolute_from_videocore_relative($rel);
            if ($abs === null || !is_readable($abs)) {
                return null;
            }

            return [
                'label' => $this->label_from_signals_path($abs, 'batch'),
                'signals_path' => $abs,
                'segment_paths' => $this->segment_paths_for_batch_signals($abs),
                'trimmed_path' => $this->trimmed_path_for_batch_signals($abs),
            ];
        }

        if (str_starts_with($key, 'job:')) {
            $job_id = substr($key, 4);
            if (!preg_match('/^[a-f0-9\-]{36}$/i', $job_id)) {
                return null;
            }
            $job_dir = VideoCore_Config::gesture_jobs_dir() . '/' . $job_id;
            $real_job = realpath($job_dir);
            if ($real_job === false) {
                return null;
            }

            $automate_out = $real_job . '/automate/outputs';
            $found = is_dir($automate_out) ? $this->find_signals_json_files($automate_out) : [];
            if ($found === []) {
                return null;
            }
            $abs = $found[0];
            foreach ($found as $candidate) {
                if (filemtime($candidate) > filemtime($abs)) {
                    $abs = $candidate;
                }
            }

            $seg_dir = $real_job . '/automate/segmentos';
            $segments = is_dir($seg_dir)
                ? (glob($seg_dir . '/*.mp4') ?: [])
                : [];

            $trimmed = $real_job . '/automate/pipeline/video_recortado.mp4';
            if (!is_readable($trimmed)) {
                $trimmed = null;
            }

            return [
                'label' => $this->label_from_signals_path($abs, 'job', $job_id),
                'signals_path' => $abs,
                'segment_paths' => array_values(array_filter($segments, 'is_readable')),
                'trimmed_path' => $trimmed,
            ];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function segment_paths_for_batch_signals(string $signals_abs): array
    {
        $signals_abs = realpath($signals_abs);
        if ($signals_abs === false) {
            return [];
        }

        $outputs_root = realpath(VideoCore_Config::automate_outputs_dir());
        $segmentos_root = realpath(VideoCore_Config::automate_segmentos_dir());
        if ($outputs_root === false || $segmentos_root === false) {
            return [];
        }

        if (!str_starts_with($signals_abs, $outputs_root . DIRECTORY_SEPARATOR)) {
            return [];
        }

        $relative = ltrim(substr($signals_abs, strlen($outputs_root)), DIRECTORY_SEPARATOR);
        $parts = explode('/', str_replace('\\', '/', $relative));
        if (count($parts) < 4) {
            return [];
        }

        array_pop($parts);
        array_pop($parts);
        $video_stem = array_pop($parts);
        $sub = implode(DIRECTORY_SEPARATOR, $parts);

        $seg_glob = $segmentos_root;
        if ($sub !== '') {
            $seg_glob .= DIRECTORY_SEPARATOR . $sub;
        }
        $seg_glob .= DIRECTORY_SEPARATOR . $video_stem . '_seg_*.mp4';

        return array_values(array_filter(glob($seg_glob) ?: [], 'is_readable'));
    }

    private function trimmed_path_for_batch_signals(string $signals_abs): ?string
    {
        $signals_abs = realpath($signals_abs);
        if ($signals_abs === false) {
            return null;
        }

        $video_dir = dirname(dirname($signals_abs));
        $marks = $video_dir . '/marks_outputs';
        if (!is_dir($marks)) {
            return null;
        }

        $mp4s = glob($marks . '/*trim*.mp4') ?: [];
        if ($mp4s === []) {
            return null;
        }

        usort($mp4s, static fn(string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return is_readable($mp4s[0]) ? $mp4s[0] : null;
    }

    private function label_from_signals_path(string $abs, string $kind, string $job_id = ''): string
    {
        $abs = str_replace('\\', '/', $abs);
        if ($kind === 'job' && $job_id !== '') {
            $stem = basename(dirname(dirname($abs)));

            return sprintf(
                /* translators: 1: video folder name, 2: job uuid short */
                __('Job %2$s — %1$s', 'videocore'),
                $stem,
                substr($job_id, 0, 8),
            );
        }

        $outputs = str_replace('\\', '/', VideoCore_Config::automate_outputs_dir());
        if (str_starts_with($abs, $outputs)) {
            $tail = ltrim(substr($abs, strlen($outputs)), '/');
            $parts = explode('/', $tail);
            if (count($parts) >= 2) {
                array_pop($parts);
                array_pop($parts);

                return implode(' / ', $parts);
            }
        }

        return basename(dirname(dirname($abs)));
    }

    private function recorte_final_for_signals(string $signals_path): ?int
    {
        $gestures = preg_replace('/_signals\.json$/', '_gestures.json', $signals_path);
        if (!is_string($gestures) || !is_readable($gestures)) {
            return null;
        }

        $raw = file_get_contents($gestures);
        if ($raw === false) {
            return null;
        }

        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['recorte_final']) || $data['recorte_final'] === null || $data['recorte_final'] === '') {
            return null;
        }

        return (int) $data['recorte_final'];
    }

    private function videocore_upload_root(): string
    {
        return WP_CONTENT_DIR . '/uploads/videocore';
    }

    private function allowed_file_roots(): array
    {
        return array_values(array_filter([
            realpath($this->videocore_upload_root()),
            realpath(VideoCore_Config::automate_base_dir()),
            realpath(VideoCore_Config::gesture_jobs_dir()),
        ]));
    }

    private function path_is_under_allowed(string $absolute): bool
    {
        $real = realpath($absolute);
        if ($real === false) {
            return false;
        }

        foreach ($this->allowed_file_roots() as $root) {
            if ($root !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
                return true;
            }
        }

        return false;
    }

    private function relative_from_videocore_root(string $absolute): ?string
    {
        $real = realpath($absolute);
        $root = realpath($this->videocore_upload_root());
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return ltrim(str_replace('\\', '/', substr($real, strlen($root))), '/');
    }

    private function absolute_from_videocore_relative(string $relative): ?string
    {
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if ($relative === '' || str_contains($relative, '..')) {
            return null;
        }

        $abs = $this->videocore_upload_root() . '/' . $relative;
        if (!$this->path_is_under_allowed($abs)) {
            return null;
        }

        $real = realpath($abs);

        return ($real !== false && is_file($real)) ? $real : null;
    }

    private function download_url(string $relative_from_videocore, bool $inline = false): string
    {
        $args = [
            'action' => 'videocore_automate_download',
            'file' => $relative_from_videocore,
        ];
        if ($inline) {
            $args['inline'] = '1';
        }

        // Sin wp_nonce_url(): esc_html convierte & en &amp; y rompe video.src / fetch.
        $args['nonce'] = wp_create_nonce(self::ADMIN_NONCE);

        return add_query_arg($args, admin_url('admin-ajax.php'));
    }
}
