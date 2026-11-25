<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Práctica con cámara [videocore_practice] y llegada a resultados preliminares.
 */
final class VideoCore_Practice
{
    private const NONCE_ACTION = 'videocore_gesture';

    private const EXPERT_JOB_PREFIX = '20a7974e';

    private const STUDENT_COLOR = '#2563eb';

    private const STUDENT_VALLEY_COLOR = '#60a5fa';

    private const EXPERT_COLOR = '#166534';

    private const EXPERT_VALLEY_COLOR = '#4ade80';

    private static ?self $instance = null;

    /** @var array<string, mixed>|null */
    private ?array $results_view = null;

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function register_hooks(): void
    {
        add_shortcode('videocore_practice', [$this, 'render_practice']);
        add_shortcode('videocore_practice_results', [$this, 'render_results']);
        add_action('wp_enqueue_scripts', [$this, 'register_assets']);
        add_action('wp_enqueue_scripts', [$this, 'maybe_enqueue_assets']);
        add_filter('body_class', [$this, 'shell_body_class']);
        add_filter('the_content', [$this, 'wrap_shell'], 12);
    }

    public function register_assets(): void
    {
        wp_register_style(
            'videocore-practice',
            VIDEOCORE_PLUGIN_URL . 'assets/css/videocore-practice.css',
            [],
            VIDEOCORE_VERSION,
        );

        wp_register_script(
            'videocore-practice',
            VIDEOCORE_PLUGIN_URL . 'assets/js/videocore-practice.js',
            [],
            VIDEOCORE_VERSION,
            true,
        );

        wp_register_script(
            'chartjs',
            'https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js',
            [],
            '4.4.6',
            true,
        );

        wp_register_script(
            'videocore-practice-results',
            VIDEOCORE_PLUGIN_URL . 'assets/js/videocore-practice-results.js',
            ['chartjs'],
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
        if (!$post instanceof WP_Post) {
            return;
        }

        if ($this->is_shell_page($post)) {
            wp_enqueue_style('videocore-practice');
        }

        if (has_shortcode($post->post_content, 'videocore_practice')) {
            wp_enqueue_style('videocore-practice');
            wp_enqueue_script('videocore-practice');
            wp_localize_script('videocore-practice', 'videoCorePractice', $this->frontend_config());
        }

        if (has_shortcode($post->post_content, 'videocore_practice_results')) {
            wp_enqueue_style('videocore-practice');
            $view = $this->results_view();
            if ($view['chart'] !== null) {
                wp_enqueue_script('videocore-practice-results');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function frontend_config(): array
    {
        return [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce(self::NONCE_ACTION),
            'maxBytes' => wp_max_upload_size(),
            'resultsUrl' => $this->results_url(),
            'guide' => [
                'x' => 0.52,
                'y' => 0.50,
                'w' => 0.14,
                'h' => 0.10,
            ],
            'i18n' => [
                'needLogin' => __('Debes iniciar sesión para practicar.', 'videocore'),
                'activate' => __('Activar cámara', 'videocore'),
                'start' => __('Iniciar grabación', 'videocore'),
                'stop' => __('Detener grabación', 'videocore'),
                'use' => __('Usar esta toma', 'videocore'),
                'again' => __('Repetir', 'videocore'),
                'cancel' => __('Cancelar', 'videocore'),
                'back' => __('Volver a la práctica', 'videocore'),
                'camera' => __('Cámara', 'videocore'),
                'guide' => __('Mostrar guía de posicionamiento', 'videocore'),
                'prepare' => __('Prepárate', 'videocore'),
                'countdown' => __('Prepárate. En el sonido, inserta la aguja.', 'videocore'),
                'recording' => __('Grabando. En el último nudo permanece inmóvil cinco segundos y después detén.', 'videocore'),
                'review' => __('La grabación terminó. Úsala para el análisis o repite la toma.', 'videocore'),
                'leave' => __('Si sales ahora, la grabación en curso se perderá. ¿Quieres salir?', 'videocore'),
                'processing' => __('Procesando la práctica', 'videocore'),
                'denied' => __('El navegador bloqueó la cámara. Permite el acceso y vuelve a intentar.', 'videocore'),
                'insecure' => __('La cámara solo está disponible en HTTPS o en localhost.', 'videocore'),
                'unsupported' => __('Este navegador no puede grabar video.', 'videocore'),
                'noDevice' => __('No se encontró una cámara.', 'videocore'),
                'empty' => __('La toma está vacía. Graba de nuevo.', 'videocore'),
                'logCamera' => __('Cámara lista.', 'videocore'),
                'logUpload' => __('Subiendo la toma…', 'videocore'),
                'logPrepare' => __('Toma recibida. Iniciando el análisis en segundo plano…', 'videocore'),
                'logTrim' => __('Recortando el video…', 'videocore'),
                'logAnalyze' => __('Detectando manos, flujo óptico y gestos…', 'videocore'),
                'logQueue' => __('Análisis en cola…', 'videocore'),
                'logRetry' => __('El servidor tardó en responder. Sigo esperando el análisis…', 'videocore'),
                'logDone' => __('Segmentos de video generados. Abriendo resultados preliminares…', 'videocore'),
                'logError' => __('El análisis se detuvo.', 'videocore'),
            ],
        ];
    }

    /**
     * @param list<string> $classes
     * @return list<string>
     */
    public function shell_body_class(array $classes): array
    {
        if ($this->is_shell_page()) {
            $classes[] = 'videocore-shell-page';
        }

        return $classes;
    }

    public function wrap_shell(string $content): string
    {
        if (!is_singular() || !in_the_loop() || !is_main_query()) {
            return $content;
        }

        $post = get_post();
        if (!$post instanceof WP_Post || !$this->is_shell_page($post)) {
            return $content;
        }

        return $this->render_header($post) . $content . $this->render_footer();
    }

    private function is_shell_page(?WP_Post $post = null): bool
    {
        $post = $post ?? get_post();
        if (!$post instanceof WP_Post || $post->post_type !== 'page') {
            return false;
        }

        if (in_array((int) $post->ID, $this->shell_ids(), true)) {
            return true;
        }

        return has_shortcode($post->post_content, 'videocore_practice')
            || has_shortcode($post->post_content, 'videocore_practice_results');
    }

    /**
     * @return list<int>
     */
    private function shell_ids(): array
    {
        $ids = [];
        $home = get_page_by_path('home');
        if ($home instanceof WP_Post) {
            $ids[] = (int) $home->ID;
        }

        foreach (['videocore_practice_page_id', 'videocore_practice_results_page_id'] as $option) {
            $id = (int) get_option($option);
            if ($id > 0) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function active_section(WP_Post $post): string
    {
        $practice = (int) get_option('videocore_practice_page_id');
        if (
            ($practice > 0 && (int) $post->ID === $practice)
            || has_shortcode($post->post_content, 'videocore_practice')
        ) {
            return 'practice';
        }

        $home = get_page_by_path('home');
        if ($home instanceof WP_Post && (int) $post->ID === (int) $home->ID) {
            return 'home';
        }

        return '';
    }

    private function page_url(string $option, string $slug): string
    {
        $id = (int) get_option($option);
        if ($id > 0) {
            $url = get_permalink($id);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        $page = get_page_by_path($slug);
        if ($page instanceof WP_Post) {
            $url = get_permalink($page);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return home_url('/');
    }

    private function render_header(WP_Post $post): string
    {
        $active = $this->active_section($post);
        $items = [
            'home' => [__('Inicio', 'videocore'), $this->page_url('', 'home')],
            'practice' => [__('Nueva práctica', 'videocore'), $this->page_url('videocore_practice_page_id', 'practica')],
        ];
        $home = get_page_by_path('home');
        if ($home instanceof WP_Post) {
            $url = get_permalink($home);
            if (is_string($url) && $url !== '') {
                $items['home'][1] = $url;
            }
        }

        ob_start();
        ?>
        <header class="videocore-shell">
            <a class="videocore-shell__brand" href="<?php echo esc_url($items['home'][1]); ?>">
                <span class="videocore-shell__mark" aria-hidden="true">S</span>
                <span>
                    <strong><?php esc_html_e('Simulación de sutura', 'videocore'); ?></strong>
                    <small><?php esc_html_e('Práctica guiada', 'videocore'); ?></small>
                </span>
            </a>
            <div class="videocore-shell__tools">
                <nav class="videocore-shell__nav" aria-label="<?php esc_attr_e('Secciones del simulador', 'videocore'); ?>">
                    <?php foreach ($items as $key => $item) : ?>
                        <a href="<?php echo esc_url($item[1]); ?>"<?php echo $active === $key ? ' aria-current="page" class="is-active"' : ''; ?>>
                            <?php echo esc_html($item[0]); ?>
                        </a>
                    <?php endforeach; ?>
                </nav>
                <?php if (is_user_logged_in()) : ?>
                    <p class="videocore-shell__account">
                        <span><?php echo esc_html(wp_get_current_user()->display_name); ?></span>
                        <a href="<?php echo esc_url(get_edit_profile_url()); ?>"><?php esc_html_e('Perfil', 'videocore'); ?></a>
                        <a href="<?php echo esc_url(wp_logout_url(get_permalink($post) ?: home_url('/'))); ?>"><?php esc_html_e('Cerrar sesión', 'videocore'); ?></a>
                    </p>
                <?php endif; ?>
            </div>
        </header>
        <?php

        return (string) ob_get_clean();
    }

    private function render_footer(): string
    {
        $privacy = get_privacy_policy_url();

        ob_start();
        ?>
        <footer class="videocore-shell__footer">
            <p><strong><?php esc_html_e('Simulación de sutura', 'videocore'); ?></strong></p>
            <p><?php esc_html_e('Proyecto de investigación y desarrollo para el análisis del desempeño en simulación de sutura.', 'videocore'); ?></p>
            <p class="videocore-shell__footer-links">
                <?php if (is_string($privacy) && $privacy !== '') : ?>
                    <a href="<?php echo esc_url($privacy); ?>"><?php esc_html_e('Aviso de privacidad', 'videocore'); ?></a>
                <?php endif; ?>
                <span><?php echo esc_html(sprintf(__('Versión %s', 'videocore'), VIDEOCORE_VERSION)); ?></span>
            </p>
        </footer>
        <?php

        return (string) ob_get_clean();
    }

    public function comparison_url(string $job_id): string
    {
        return add_query_arg('job', $job_id, $this->results_url());
    }

    private function results_url(): string
    {
        $id = (int) get_option('videocore_practice_results_page_id');
        if ($id > 0) {
            $url = get_permalink($id);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        $page = get_page_by_path('resultados-preliminares');
        if ($page instanceof WP_Post) {
            $url = get_permalink($page);
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return home_url('/');
    }

    /**
     * @param array<string, string>|string $atts
     */
    public function render_practice(array|string $atts = []): string
    {
        ob_start();
        ?>
        <div class="videocore-practice" id="videocore-practice" data-state="idle">
            <h1 class="videocore-practice__title"><?php esc_html_e('Práctica de sutura', 'videocore'); ?></h1>
            <div class="videocore-practice__layout" id="videocore-practice-layout">
                <div class="videocore-practice__stage">
                    <div class="videocore-practice__view" id="videocore-practice-view">
                        <video id="videocore-practice-video" class="videocore-practice__video" autoplay playsinline muted></video>
                        <div class="videocore-practice__guide" id="videocore-practice-guide" hidden>
                            <div class="videocore-practice__guide-box" id="videocore-practice-guide-box">
                                <span class="videocore-practice__guide-name"><?php esc_html_e('Zona de práctica', 'videocore'); ?></span>
                            </div>
                        </div>
                    </div>
                    <p class="videocore-practice__rec" id="videocore-practice-rec" hidden>
                        <span aria-hidden="true"></span>
                        <?php esc_html_e('Grabando', 'videocore'); ?>
                    </p>
                    <p class="videocore-practice__time" id="videocore-practice-time">00:00</p>
                    <p class="videocore-practice__count" id="videocore-practice-count" hidden aria-live="assertive"></p>
                    <p class="videocore-practice__prepare" id="videocore-practice-prepare" hidden><?php esc_html_e('Prepárate', 'videocore'); ?></p>
                </div>
                <div class="videocore-practice__controls">
                    <section class="videocore-practice__group">
                        <h2><?php esc_html_e('Cámara', 'videocore'); ?></h2>
                        <label class="videocore-practice__field" for="videocore-practice-camera">
                            <?php esc_html_e('Cámara disponible', 'videocore'); ?>
                            <select id="videocore-practice-camera"></select>
                        </label>
                        <p class="videocore-practice__status" id="videocore-practice-status" aria-live="polite">
                            <span class="videocore-practice__status-mark" aria-hidden="true"></span>
                            <span id="videocore-practice-status-text"></span>
                        </p>
                    </section>
                    <section class="videocore-practice__group" id="videocore-practice-steps">
                        <h2><?php esc_html_e('Instrucciones', 'videocore'); ?></h2>
                        <ol class="videocore-practice__steps">
                            <li><?php esc_html_e('Alinea el corte con la guía de posicionamiento.', 'videocore'); ?></li>
                            <li><?php esc_html_e('Inicia la grabación y espera la señal sonora para insertar la aguja.', 'videocore'); ?></li>
                            <li><?php esc_html_e('Al finalizar el último nudo, permanece inmóvil durante cinco segundos.', 'videocore'); ?></li>
                            <li><?php esc_html_e('Detén la grabación.', 'videocore'); ?></li>
                        </ol>
                    </section>
                    <section class="videocore-practice__group" id="videocore-practice-guide-toggle">
                        <h2><?php esc_html_e('Guía visual', 'videocore'); ?></h2>
                        <label class="videocore-practice__check" for="videocore-practice-guide-check">
                            <input type="checkbox" id="videocore-practice-guide-check" checked />
                            <span id="videocore-practice-guide-label"><?php esc_html_e('Mostrar guía de posicionamiento', 'videocore'); ?></span>
                        </label>
                    </section>
                    <section class="videocore-practice__group">
                        <h2><?php esc_html_e('Grabación', 'videocore'); ?></h2>
                        <p class="videocore-practice__done" id="videocore-practice-done" hidden></p>
                        <div class="videocore-practice__actions">
                            <button type="button" class="videocore-practice__btn videocore-practice__btn--primary" id="videocore-practice-main"></button>
                            <button type="button" class="videocore-practice__btn" id="videocore-practice-secondary" hidden></button>
                            <button type="button" class="videocore-practice__btn videocore-practice__btn--primary" id="videocore-practice-use" hidden></button>
                            <button type="button" class="videocore-practice__btn" id="videocore-practice-again" hidden></button>
                        </div>
                    </section>
                </div>
            </div>
            <div class="videocore-practice__processing" id="videocore-practice-processing" hidden>
                <div class="videocore-practice__wait">
                    <div class="videocore-practice__spinner" aria-hidden="true"></div>
                    <p id="videocore-practice-wait-label"></p>
                </div>
                <button type="button" class="videocore-practice__btn" id="videocore-practice-back" hidden></button>
                <ol class="videocore-practice__console" id="videocore-practice-console" aria-live="polite"></ol>
            </div>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * @param array<string, string>|string $atts
     */
    public function render_results(array|string $atts = []): string
    {
        if (!is_user_logged_in()) {
            $login_url = wp_login_url(get_permalink() ?: home_url('/'));

            return sprintf(
                '<div class="videocore-practice videocore-practice--login"><p>%s</p><p><a href="%s">%s</a></p></div>',
                esc_html__('Debes iniciar sesión.', 'videocore'),
                esc_url($login_url),
                esc_html__('Iniciar sesión', 'videocore'),
            );
        }

        $view = $this->results_view();

        ob_start();
        ?>
        <div class="videocore-practice videocore-practice--results">
            <!-- se oculta el título del gráfico de gestos -->
            <h1 class="videocore-practice__title"><?php esc_html_e('-', 'videocore'); ?></h1>
            <?php if ($view['message'] !== '') : ?>
                <p class="videocore-practice__lead"><?php echo esc_html($view['message']); ?></p>
            <?php endif; ?>
            <?php if ($view['student'] !== null || $view['expert'] !== null) : ?>
                <div class="videocore-results__compare">
                    <div class="videocore-results__chart">
                        <canvas id="videocore-results-chart" aria-label="<?php esc_attr_e('Gráfico de gestos del estudiante y del experto', 'videocore'); ?>"></canvas>
                    </div>
                    <aside class="videocore-results__aside">
                        <?php foreach (['student', 'expert'] as $who) :
                            $person = $view[$who];
                            if (!is_array($person)) {
                                continue;
                            }
                            ?>
                            <article class="videocore-results__card videocore-results__card--<?php echo esc_attr($who); ?>">
                                <h2 class="videocore-results__who"><?php echo esc_html($person['label']); ?></h2>
                                <p class="videocore-results__time"><?php echo esc_html($person['clock']); ?></p>
                                <p class="videocore-results__moves"><?php echo esc_html($person['moves_label']); ?></p>
                            </article>
                        <?php endforeach; ?>
                    </aside>
                </div>
                <?php if ($view['chart'] !== null) : ?>
                    <script type="application/json" id="videocore-results-data"><?php echo wp_json_encode($view['chart']); ?></script>
                <?php endif; ?>
            <?php endif; ?>
            <?php if ($view['segments'] !== []) : ?>
                <div class="videocore-results__gallery">
                    <?php foreach ($view['segments'] as $segment) : ?>
                        <figure class="videocore-results__tile">
                            <video controls playsinline preload="none" src="<?php echo esc_url($segment['url']); ?>"></video>
                            <figcaption><?php echo esc_html($segment['label']); ?></figcaption>
                        </figure>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * @return array{
     *   message: string,
     *   student: array<string, mixed>|null,
     *   expert: array<string, mixed>|null,
     *   chart: array<string, mixed>|null,
     *   segments: list<array{label: string, url: string}>
     * }
     */
    private function results_view(): array
    {
        if ($this->results_view !== null) {
            return $this->results_view;
        }

        $empty = [
            'message' => '',
            'student' => null,
            'expert' => null,
            'chart' => null,
            'segments' => [],
        ];

        $job = isset($_GET['job']) ? sanitize_text_field((string) wp_unslash($_GET['job'])) : '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $job)) {
            $empty['message'] = __('No hay una práctica para mostrar.', 'videocore');
            $this->results_view = $empty;

            return $this->results_view;
        }

        $student = $this->person_summary($job, __('Estudiante', 'videocore'), true);
        if ($student === null) {
            $empty['message'] = __('Esta práctica todavía no tiene el gráfico de gestos.', 'videocore');
            $this->results_view = $empty;

            return $this->results_view;
        }

        $expert_id = $this->expert_job_id();
        $expert = $expert_id !== null
            ? $this->person_summary($expert_id, __('Experto', 'videocore'), false)
            : null;

        $chart = [
            'student' => [
                'label' => $student['label'],
                'color' => self::STUDENT_COLOR,
                'valleyColor' => self::STUDENT_VALLEY_COLOR,
                'points' => $student['points'],
                'valleys' => $student['valleys'],
            ],
        ];
        if ($expert !== null) {
            $chart['expert'] = [
                'label' => $expert['label'],
                'color' => self::EXPERT_COLOR,
                'valleyColor' => self::EXPERT_VALLEY_COLOR,
                'points' => $expert['points'],
                'valleys' => $expert['valleys'],
            ];
        }

        unset($student['points'], $student['valleys']);
        if (is_array($expert)) {
            unset($expert['points'], $expert['valleys']);
        }

        $this->results_view = [
            'message' => '',
            'student' => $student,
            'expert' => $expert,
            'chart' => $chart,
            'segments' => $student['segments'],
        ];

        return $this->results_view;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function person_summary(string $job_id, string $label, bool $with_segments): ?array
    {
        $job_dir = VideoCore_Config::gesture_jobs_dir() . '/' . $job_id;
        if (!is_dir($job_dir)) {
            return null;
        }

        $signals = $this->signals_file($job_dir);
        if ($signals === null) {
            return null;
        }

        $until = $this->recorte_final($signals);
        $store = VideoCore_Gesture_Store::instance();
        $payload = $store->chart_payload_from_json_file($signals, $label, $until);
        if ($payload === null) {
            return null;
        }

        $fps = $this->video_fps($this->timing_video($job_dir));
        $frames = $payload['frames'] ?? [];
        $smooth = $payload['e_smooth'] ?? [];
        $raw = $payload['e'] ?? [];
        if (!is_array($frames) || $frames === []) {
            return null;
        }

        $points = [];
        $last_frame = 0;
        foreach ($frames as $index => $frame) {
            $frame = (int) $frame;
            $last_frame = $frame;
            $value = $smooth[$index] ?? null;
            if ($value === null || $value === '') {
                $value = $raw[$index] ?? null;
            }
            if ($value === null || $value === '') {
                continue;
            }
            $points[] = [round($frame / $fps, 3), round((float) $value, 5)];
        }

        if ($points === []) {
            return null;
        }

        $valleys = [];
        foreach ($payload['valleys'] ?? [] as $valley) {
            if (!is_array($valley) || !isset($valley['x'], $valley['y']) || $valley['y'] === '' || $valley['y'] === null) {
                continue;
            }
            $valleys[] = [round(((int) $valley['x']) / $fps, 3), round((float) $valley['y'], 5)];
        }

        $segments = $with_segments ? $this->segment_tiles($job_id, $job_dir) : [];
        $moves = $with_segments ? count($segments) : $this->segment_count($job_dir);
        $seconds = ($last_frame + 1) / $fps;

        return [
            'label' => $label,
            'clock' => $this->format_clock($seconds),
            'moves_label' => sprintf(
                _n('%d movimiento', '%d movimientos', $moves, 'videocore'),
                $moves,
            ),
            'points' => $points,
            'valleys' => $valleys,
            'segments' => $segments,
        ];
    }

    private function expert_job_id(): ?string
    {
        $dirs = glob(VideoCore_Config::gesture_jobs_dir() . '/' . self::EXPERT_JOB_PREFIX . '-*', GLOB_ONLYDIR) ?: [];
        foreach ($dirs as $dir) {
            if ($this->signals_file($dir) !== null) {
                return basename($dir);
            }
        }

        return null;
    }

    private function signals_file(string $job_dir): ?string
    {
        $matches = glob($job_dir . '/automate/outputs/*/flow_outputs/*_flow_signals.json') ?: [];
        if ($matches === []) {
            return null;
        }

        usort($matches, static fn (string $a, string $b): int => filemtime($b) <=> filemtime($a));

        return $matches[0];
    }

    private function recorte_final(string $signals_path): ?int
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
        if (!is_array($data) || !isset($data['recorte_final']) || $data['recorte_final'] === '' || $data['recorte_final'] === null) {
            return null;
        }

        return (int) $data['recorte_final'];
    }

    private function timing_video(string $job_dir): string
    {
        $trimmed = $job_dir . '/automate/pipeline/video_recortado.mp4';
        if (is_readable($trimmed)) {
            return $trimmed;
        }

        return $job_dir . '/input.mp4';
    }

    private function video_fps(string $path): float
    {
        if (!is_readable($path)) {
            return 30.0;
        }

        $key = 'videocore_fps_' . md5($path . '|' . (string) filemtime($path) . '|' . (string) filesize($path));
        $cached = get_transient($key);
        if (is_numeric($cached) && (float) $cached >= 1) {
            return (float) $cached;
        }

        $python = VideoCore_Config::python_binary();
        if ($python === '' || !is_readable($python)) {
            return 30.0;
        }

        $command = sprintf(
            '%s -c %s %s',
            escapeshellarg($python),
            escapeshellarg('import cv2,sys; c=cv2.VideoCapture(sys.argv[1]); v=c.get(cv2.CAP_PROP_FPS) or 0; c.release(); print(v)'),
            escapeshellarg($path),
        );
        $output = [];
        $exit = 1;
        exec($command, $output, $exit);
        $fps = ($exit === 0 && isset($output[0])) ? (float) $output[0] : 0.0;
        if ($fps < 1) {
            return 30.0;
        }

        set_transient($key, $fps, DAY_IN_SECONDS);

        return $fps;
    }

    /**
     * @return list<array{label: string, url: string}>
     */
    private function segment_tiles(string $job_id, string $job_dir): array
    {
        $status = $this->read_status($job_dir);
        $entries = is_array($status) ? ($status['segment_files'] ?? []) : [];
        $tiles = [];
        if (!is_array($entries)) {
            return [];
        }

        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $relative = (string) ($entry['relative'] ?? '');
            $name = (string) ($entry['name'] ?? basename($relative));
            if ($relative === '' || !is_readable($job_dir . '/' . $relative)) {
                continue;
            }
            $number = count($tiles) + 1;
            if (preg_match('/seg_(\d+)/', $name, $matches) === 1) {
                $number = (int) $matches[1];
            }
            $tiles[] = [
                'label' => sprintf(__('Gesto %d', 'videocore'), $number),
                'url' => add_query_arg(
                    [
                        'action' => 'videocore_gesture_download',
                        'job_id' => $job_id,
                        'path' => $relative,
                        'inline' => '1',
                        'nonce' => wp_create_nonce(self::NONCE_ACTION),
                    ],
                    admin_url('admin-ajax.php'),
                ),
            ];
        }

        return $tiles;
    }

    private function segment_count(string $job_dir): int
    {
        $status = $this->read_status($job_dir);
        if (!is_array($status)) {
            return 0;
        }

        $count = (int) ($status['segments_count'] ?? 0);
        if ($count > 0) {
            return $count;
        }

        $files = $status['segment_files'] ?? [];

        return is_array($files) ? count($files) : 0;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read_status(string $job_dir): ?array
    {
        $path = $job_dir . '/automate/status.json';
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

    private function format_clock(float $seconds): string
    {
        $total = max(0, (int) round($seconds));

        return sprintf('%d:%02d', intdiv($total, 60), $total % 60);
    }
}
