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

    /**
     * Nombres del gesto experto, por número de segmento.
     * El 6 no tiene nombre en la referencia.
     *
     * @var array<int, string>
     */
    private const EXPERT_SEGMENT_NAMES = [
        1 => 'Inserción borde distal',
        2 => 'Extracción aguja/sutura bp',
        3 => 'Inserción proximal',
        4 => 'Extracción aguja/sutura bd',
        5 => 'Extracción sutura bd',
        6 => 'Lazada doble',
        7 => 'Tracción primer nudo',
        8 => 'Lazada simple proximal',
        9 => 'Tracción segundo nudo',
        10 => 'Lazada simple distal',
        11 => 'Tracción tercer nudo',
    ];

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
        add_shortcode('videocore_practice_history', [$this, 'render_history']);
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

        wp_register_script(
            'videocore-practice-history',
            VIDEOCORE_PLUGIN_URL . 'assets/js/videocore-practice-history.js',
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
            if (is_user_logged_in()) {
                wp_enqueue_script('videocore-practice');
                wp_localize_script('videocore-practice', 'videoCorePractice', $this->frontend_config());
            }
        }

        if (has_shortcode($post->post_content, 'videocore_practice_results')) {
            wp_enqueue_style('videocore-practice');
            $view = $this->results_view();
            if (!empty($view['detail']) && $view['student'] !== null) {
                wp_enqueue_script('videocore-practice-results');
            }
        }

        if (has_shortcode($post->post_content, 'videocore_practice_history')) {
            wp_enqueue_style('videocore-practice');
            if (is_user_logged_in()) {
                wp_enqueue_script('videocore-practice-history');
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
            || has_shortcode($post->post_content, 'videocore_practice_results')
            || has_shortcode($post->post_content, 'videocore_practice_history');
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

        foreach (['videocore_practice_page_id', 'videocore_practice_results_page_id', 'videocore_profile_page_id'] as $option) {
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
                <p class="videocore-shell__account">
                    <?php if (is_user_logged_in()) : ?>
                        <span><?php echo esc_html(wp_get_current_user()->display_name); ?></span>
                        <a href="<?php echo esc_url($this->page_url('videocore_profile_page_id', 'perfil')); ?>"><?php esc_html_e('Perfil', 'videocore'); ?></a>
                        <a href="<?php echo esc_url(wp_logout_url(get_permalink($post) ?: home_url('/'))); ?>"><?php esc_html_e('Cerrar sesión', 'videocore'); ?></a>
                    <?php else : ?>
                        <a href="<?php echo esc_url(wp_login_url(get_permalink($post) ?: home_url('/'))); ?>"><?php esc_html_e('Iniciar sesión', 'videocore'); ?></a>
                    <?php endif; ?>
                </p>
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
        if (!is_user_logged_in()) {
            $login_url = wp_login_url(get_permalink() ?: home_url('/'));

            return sprintf(
                '<div class="videocore-practice videocore-practice--login"><p>%s</p><p><a href="%s">%s</a></p></div>',
                esc_html__('Debes iniciar sesión para practicar.', 'videocore'),
                esc_url($login_url),
                esc_html__('Iniciar sesión', 'videocore'),
            );
        }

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
    public function render_history(array|string $atts = []): string
    {
        if (!is_user_logged_in()) {
            $login_url = wp_login_url(get_permalink() ?: home_url('/'));

            return sprintf(
                '<div class="videocore-practice videocore-practice--login"><p>%s</p><p><a href="%s">%s</a></p></div>',
                esc_html__('Debes iniciar sesión para ver tu historial.', 'videocore'),
                esc_url($login_url),
                esc_html__('Iniciar sesión', 'videocore'),
            );
        }

        $rows = VideoCore_Gesture_Store::instance()->practices_for_user(get_current_user_id());
        $chrono = array_reverse($rows);
        $chart = [];
        $date_format = get_option('date_format') . ' ' . get_option('time_format');
        foreach ($chrono as $row) {
            $moment = date_create_immutable($row['created_at'], wp_timezone());
            $chart[] = [
                'label' => wp_date($date_format, $moment instanceof DateTimeImmutable ? $moment->getTimestamp() : time()),
                'seconds' => $row['duration_seconds'],
                'moves' => $row['movement_count'],
            ];
        }
        $selected = $chart === [] ? 0 : count($chart) - 1;

        ob_start();
        ?>
        <div class="videocore-practice videocore-history" id="videocore-history">
            <h1 class="videocore-practice__title"><?php esc_html_e('Tu historial', 'videocore'); ?></h1>
            <p class="videocore-practice__lead"><?php esc_html_e('Cada punto es una práctica terminada. El tiempo y los movimientos van en escalas distintas y no indican si la ejecución fue mejor o peor.', 'videocore'); ?></p>
            <div class="videocore-history__layout">
                <aside class="videocore-history__list" aria-label="<?php esc_attr_e('Prácticas', 'videocore'); ?>">
                    <h2><?php esc_html_e('Prácticas', 'videocore'); ?></h2>
                    <?php if ($rows === []) : ?>
                        <p><?php esc_html_e('Todavía no hay prácticas terminadas.', 'videocore'); ?></p>
                    <?php else : ?>
                        <ol>
                            <?php foreach ($rows as $index => $row) : ?>
                                <?php $point = count($rows) - 1 - $index; ?>
                                <li>
                                    <button type="button" class="videocore-history__item" data-index="<?php echo esc_attr((string) $point); ?>" aria-pressed="<?php echo $point === $selected ? 'true' : 'false'; ?>">
                                        <strong><?php echo esc_html($chart[$point]['label']); ?></strong>
                                        <span class="videocore-history__metric"><?php echo esc_html($this->format_clock((float) $row['duration_seconds'])); ?></span>
                                        <span class="videocore-history__metric"><?php echo esc_html(sprintf(_n('%d movimiento', '%d movimientos', $row['movement_count'], 'videocore'), $row['movement_count'])); ?></span>
                                    </button>
                                    <a class="videocore-history__open" href="<?php echo esc_url($this->comparison_url($row['job_id'])); ?>"><?php esc_html_e('Ver resultados', 'videocore'); ?></a>
                                </li>
                            <?php endforeach; ?>
                        </ol>
                    <?php endif; ?>
                </aside>
                <section class="videocore-history__progress" aria-label="<?php esc_attr_e('Progreso', 'videocore'); ?>">
                    <h2><?php esc_html_e('Progreso', 'videocore'); ?></h2>
                    <?php if ($chart === []) : ?>
                        <p><?php esc_html_e('El gráfico aparecerá cuando termines una práctica.', 'videocore'); ?></p>
                    <?php else : ?>
                        <div class="videocore-history__chart">
                            <canvas id="videocore-history-chart" aria-label="<?php esc_attr_e('Curvas de tiempo y movimientos de tus prácticas', 'videocore'); ?>"></canvas>
                        </div>
                        <script type="application/json" id="videocore-history-data"><?php echo wp_json_encode(['points' => $chart, 'selected' => $selected]); ?></script>
                    <?php endif; ?>
                </section>
            </div>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * @return array{duration_seconds: int, movement_count: int}|null
     */
    public function metrics_for_job(string $job_id): ?array
    {
        $summary = $this->person_summary($job_id, __('Estudiante', 'videocore'));
        if ($summary === null) {
            return null;
        }

        return [
            'duration_seconds' => (int) $summary['seconds'],
            'movement_count' => (int) $summary['moves'],
        ];
    }

    public function user_can_read_job(string $job_id): bool
    {
        if (!is_user_logged_in()) {
            return false;
        }
        if (current_user_can('manage_options')) {
            return true;
        }
        if (str_starts_with($job_id, self::EXPERT_JOB_PREFIX)) {
            return true;
        }

        $owner = VideoCore_Gesture_Store::instance()->practice_owner($job_id);
        if ($owner === null) {
            return true;
        }

        return $owner === get_current_user_id();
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
        if (!empty($view['detail']) && is_array($view['student'])) {
            return $this->render_detail($view);
        }

        return $this->render_general($view);
    }

    /**
     * @param array<string, mixed> $view
     */
    private function render_general(array $view): string
    {
        ob_start();
        ?>
        <div class="videocore-practice videocore-practice--results">
            <?php if (($view['message'] ?? '') !== '') : ?>
                <p class="videocore-practice__lead"><?php echo esc_html((string) $view['message']); ?></p>
            <?php endif; ?>
            <?php if (is_array($view['student'])) : ?>
                <h1 class="videocore-results__title"><?php esc_html_e('Resultados de tu práctica', 'videocore'); ?></h1>
                <p class="videocore-results__subtitle"><?php esc_html_e('Sutura simple · Análisis del desempeño', 'videocore'); ?></p>
                <div class="videocore-results__metrics">
                    <?php echo $this->render_metric_card(
                        __('Tiempo de ejecución', 'videocore'),
                        __('s', 'videocore'),
                        $view['student'],
                        is_array($view['expert']) ? $view['expert'] : null,
                        'seconds',
                        'clock',
                    ); ?>
                    <?php echo $this->render_metric_card(
                        __('Movimientos detectados', 'videocore'),
                        __('movimientos', 'videocore'),
                        $view['student'],
                        is_array($view['expert']) ? $view['expert'] : null,
                        'moves',
                        'moves_label',
                    ); ?>
                </div>
                <?php if (($view['narrative'] ?? '') !== '') : ?>
                    <p class="videocore-results__narrative"><?php echo esc_html((string) $view['narrative']); ?></p>
                <?php endif; ?>
                <p class="videocore-results__go-wrap">
                    <a class="videocore-results__go" href="<?php echo esc_url((string) $view['detail_url']); ?>">
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M4 6h2v12H4V6zm14 0h2v12h-2V6zM8 7h8v10H8V7z"/></svg>
                        <span><?php esc_html_e('Ver análisis detallado de la práctica', 'videocore'); ?></span>
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M9 6l6 6-6 6V6z"/></svg>
                    </a>
                </p>
                <p class="videocore-results__hint"><?php esc_html_e('Explora tus movimientos y revisa los segmentos de video.', 'videocore'); ?></p>
            <?php endif; ?>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed>|null $expert
     */
    private function render_metric_card(string $title, string $unit, array $student, ?array $expert, string $numberKey, string $labelKey): string
    {
        $studentValue = (int) ($student[$numberKey] ?? 0);
        $expertValue = $expert !== null ? (int) ($expert[$numberKey] ?? 0) : null;
        $max = max($studentValue, $expertValue ?? 0, 1);
        $delta = $expertValue === null ? null : $studentValue - $expertValue;

        ob_start();
        ?>
        <article class="videocore-metric">
            <h2><?php echo esc_html($title); ?></h2>
            <?php echo $this->render_metric_row(__('Estudiante', 'videocore'), (string) $student[$labelKey], $studentValue / $max, 'student'); ?>
            <?php if ($expertValue === null) : ?>
                <p class="videocore-metric__missing"><?php esc_html_e('Sin referencia experta.', 'videocore'); ?></p>
            <?php else : ?>
                <?php echo $this->render_metric_row(__('Referencia experta', 'videocore'), (string) $expert[$labelKey], $expertValue / $max, 'expert'); ?>
                <p class="videocore-metric__delta">
                    <?php echo esc_html($this->delta_label($delta, $unit === 's' ? 's' : 'movimiento', $unit === 's' ? 's' : 'movimientos')); ?>
                </p>
            <?php endif; ?>
        </article>
        <?php

        return (string) ob_get_clean();
    }

    private function render_metric_row(string $name, string $value, float $ratio, string $who): string
    {
        $width = max(0, min(100, round($ratio * 100, 2)));

        return '<div class="videocore-metric__row">'
            . '<div class="videocore-metric__labels"><span>' . esc_html($name) . '</span><strong>' . esc_html($value) . '</strong></div>'
            . '<div class="videocore-metric__track" role="img" aria-label="' . esc_attr($name . ' ' . $value) . '">'
            . '<span class="videocore-metric__fill videocore-metric__fill--' . esc_attr($who) . '" style="width:' . esc_attr((string) $width) . '%"></span>'
            . '</div></div>';
    }

    private function delta_label(int $delta, string $one, string $many): string
    {
        $unit = abs($delta) === 1 ? $one : $many;
        if ($delta === 0) {
            return sprintf(__('0 %s · igual que la referencia', 'videocore'), $many);
        }
        $sign = $delta > 0 ? '+' : '−';
        $relation = $delta > 0
            ? __('más que la referencia', 'videocore')
            : __('menos que la referencia', 'videocore');

        return sprintf('%s%d %s · %s', $sign, abs($delta), $unit, $relation);
    }

    /**
     * @param array<string, mixed> $view
     */
    private function render_detail(array $view): string
    {
        $student = $view['student'];
        $expert = is_array($view['expert']) ? $view['expert'] : null;
        $timeline = is_array($view['timeline']) ? $view['timeline'] : [];
        $expertTimeline = is_array($view['expert_timeline']) ? $view['expert_timeline'] : null;
        $duration = (float) ($timeline['duration'] ?? 0);

        ob_start();
        ?>
        <div class="videocore-practice videocore-practice--results videocore-results--detail" id="videocore-detail" data-duration="<?php echo esc_attr((string) $duration); ?>" data-full-url="<?php echo esc_url((string) ($timeline['full_url'] ?? '')); ?>">
            <p class="videocore-results__back-wrap">
                <a class="videocore-results__back" href="<?php echo esc_url((string) $view['general_url']); ?>"><?php esc_html_e('Volver a resultados generales', 'videocore'); ?></a>
            </p>
            <h1 class="videocore-results__title"><?php esc_html_e('Análisis detallado de la práctica', 'videocore'); ?></h1>
            <div class="videocore-results__summary">
                <div class="videocore-results__compact">
                    <p class="videocore-results__who videocore-results__who--student">
                        <span class="videocore-results__who-name"><?php esc_html_e('Estudiante', 'videocore'); ?></span>
                        <span><?php echo esc_html((string) $student['clock']); ?></span>
                        <span><?php echo esc_html((string) $student['moves_label']); ?></span>
                    </p>
                    <?php if ($expert !== null) : ?>
                        <p class="videocore-results__who videocore-results__who--expert">
                            <span class="videocore-results__who-name"><?php esc_html_e('Referencia', 'videocore'); ?></span>
                            <span><?php echo esc_html((string) $expert['clock']); ?></span>
                            <span><?php echo esc_html((string) $expert['moves_label']); ?></span>
                        </p>
                    <?php endif; ?>
                </div>
                <p class="videocore-results__guide"><?php esc_html_e('Puedes comparar tu ejecución con la referencia experta mirando los dos videos al mismo tiempo. Elige un segmento en la tira o reproduce toda la secuencia. El ícono de cadena entre los videos enlaza o separa la reproducción. El video de la derecha se consulta aparte: un mismo número no corresponde al mismo movimiento.', 'videocore'); ?></p>
            </div>
            <?php echo $this->render_filmstrip($timeline); ?>
            <div class="videocore-stage<?php echo $expertTimeline !== null ? ' is-compare' : ''; ?>" id="videocore-stage">
                <section class="videocore-stage__student" aria-label="<?php esc_attr_e('Reproductor del estudiante', 'videocore'); ?>">
                    <video id="videocore-student-player" class="videocore-stage__video" controls playsinline preload="none"></video>
                    <h2><?php esc_html_e('Tu práctica', 'videocore'); ?></h2>
                    <p class="videocore-stage__meta" id="videocore-segment-meta" aria-live="polite"><?php esc_html_e('Selecciona un segmento de la tira o reproduce toda la secuencia.', 'videocore'); ?></p>
                    <div class="videocore-stage__nav">
                        <button type="button" class="videocore-results__btn" id="videocore-segment-prev" disabled><?php esc_html_e('Anterior', 'videocore'); ?></button>
                        <button type="button" class="videocore-results__btn" id="videocore-segment-next" disabled><?php esc_html_e('Siguiente', 'videocore'); ?></button>
                        <?php if (($timeline['full_url'] ?? '') !== '') : ?>
                            <button type="button" class="videocore-results__btn videocore-results__btn--primary" id="videocore-play-all"><?php esc_html_e('Ver toda la secuencia', 'videocore'); ?></button>
                        <?php endif; ?>
                    </div>
                </section>
                <?php if ($expertTimeline !== null) : ?>
                    <button type="button" class="videocore-sync" id="videocore-sync" aria-pressed="false" aria-label="<?php esc_attr_e('Sincronizar los dos videos', 'videocore'); ?>">
                        <svg class="videocore-sync__icon videocore-sync__icon--off" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M8.7 15.3 7.2 16.8a4 4 0 0 1-5.7-5.7l1.5-1.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                            <path d="M15.3 8.7 16.8 7.2a4 4 0 0 1 5.7 5.7l-1.5 1.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                            <path d="M8 17.5 6.5 19" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                            <path d="M16 6.5 17.5 5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                        <svg class="videocore-sync__icon videocore-sync__icon--on" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M10 13a5 5 0 0 0 7.54.54l1.92-1.92a5 5 0 0 0-7.07-7.07l-1.1 1.09" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                            <path d="M14 11a5 5 0 0 0-7.54-.54l-1.92 1.92a5 5 0 0 0 7.07 7.07l1.1-1.09" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                        </svg>
                    </button>
                    <section class="videocore-stage__expert" id="videocore-expert" aria-label="<?php esc_attr_e('Referencia experta', 'videocore'); ?>">
                        <video id="videocore-expert-player" class="videocore-stage__video" controls playsinline preload="none"></video>
                        <h2><?php esc_html_e('Referencia experta', 'videocore'); ?></h2>
                        <p class="videocore-stage__note"><?php esc_html_e('Los segmentos del experto se consultan aparte. Un número igual no indica que sea el mismo movimiento.', 'videocore'); ?></p>
                        <label class="videocore-stage__pick" for="videocore-expert-pick"><?php esc_html_e('Video de la referencia', 'videocore'); ?>
                            <select id="videocore-expert-pick">
                                <?php if (($expertTimeline['full_url'] ?? '') !== '') : ?>
                                    <option value="<?php echo esc_url((string) $expertTimeline['full_url']); ?>"><?php esc_html_e('Secuencia completa', 'videocore'); ?></option>
                                <?php endif; ?>
                                <?php foreach ($expertTimeline['segments'] as $segment) : ?>
                                    <option value="<?php echo esc_url((string) $segment['url']); ?>"><?php echo esc_html($this->expert_segment_label($segment)); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    </section>
                <?php endif; ?>
            </div>
            <details class="videocore-energy is-offset" id="videocore-energy">
                <summary><?php esc_html_e('Análisis detallado del movimiento', 'videocore'); ?></summary>
                <p><?php esc_html_e('La curva muestra la energía del movimiento estimada con flujo óptico y suavizada. Los puntos marcan las detecciones de gesto. Un pico no indica un error.', 'videocore'); ?></p>
                <?php if ($view['chart'] !== null) : ?>
                    <div class="videocore-energy__layout" role="group" aria-label="<?php esc_attr_e('Disposición de las curvas', 'videocore'); ?>">
                        <button type="button" class="videocore-results__btn" id="videocore-chart-overlay" aria-pressed="false"><?php esc_html_e('Sobrepuestos', 'videocore'); ?></button>
                        <button type="button" class="videocore-results__btn" id="videocore-chart-offset" aria-pressed="true"><?php esc_html_e('Separados', 'videocore'); ?></button>
                    </div>
                    <div class="videocore-results__chart">
                        <canvas id="videocore-results-chart" aria-label="<?php esc_attr_e('Gráfico de energía del movimiento del estudiante y del experto', 'videocore'); ?>"></canvas>
                    </div>
                    <script type="application/json" id="videocore-results-data"><?php echo wp_json_encode($view['chart']); ?></script>
                <?php else : ?>
                    <p><?php esc_html_e('Esta práctica no tiene curva de energía.', 'videocore'); ?></p>
                <?php endif; ?>
            </details>
        </div>
        <?php

        return (string) ob_get_clean();
    }

    /**
     * @param array<string, mixed> $timeline
     */
    private function render_filmstrip(array $timeline): string
    {
        $segments = is_array($timeline['segments'] ?? null) ? $timeline['segments'] : [];
        $duration = (float) ($timeline['duration'] ?? 0);
        if ($segments === [] || $duration <= 0) {
            return '<p>' . esc_html__('Esta práctica no tiene segmentos para mostrar.', 'videocore') . '</p>';
        }

        $pieces = [];
        $cursor = 0.0;
        $count = count($segments);
        foreach ($segments as $index => $segment) {
            $start = (float) $segment['start'];
            $slot = (float) $segment['slot'];
            if ($start > $cursor + 0.02) {
                $pieces[] = $this->film_gap($cursor, $start, $duration);
            }
            $width = max(0, ($slot - $start) / $duration * 100);
            $pieces[] = '<button type="button" class="videocore-film__seg" style="width:' . esc_attr((string) round($width, 4)) . '%"'
                . ' data-index="' . esc_attr((string) $index) . '"'
                . ' data-id="' . esc_attr((string) $segment['id']) . '"'
                . ' data-start="' . esc_attr((string) $start) . '"'
                . ' data-end="' . esc_attr((string) $segment['end']) . '"'
                . ' data-layout-end="' . esc_attr((string) $slot) . '"'
                . ' data-duration="' . esc_attr((string) $segment['duration']) . '"'
                . ' data-url="' . esc_url((string) $segment['url']) . '"'
                . ' data-total="' . esc_attr((string) $count) . '"'
                . ' aria-pressed="false">'
                . '<span class="videocore-film__id">' . esc_html((string) $segment['id']) . '</span>'
                . '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M9 7v10l8-5-8-5z"/></svg>'
                . '</button>';
            $cursor = $slot;
        }
        if ($duration > $cursor + 0.02) {
            $pieces[] = $this->film_gap($cursor, $duration, $duration);
        }

        $scale = '';
        $ticks = 5;
        for ($i = 0; $i < $ticks; $i++) {
            $at = $duration * ($i / ($ticks - 1));
            $label = $i === 0
                ? sprintf(__('Inicio %s', 'videocore'), $this->format_clock($at))
                : ($i === $ticks - 1
                    ? sprintf(__('Fin %s', 'videocore'), $this->format_clock($at))
                    : $this->format_clock($at));
            $scale .= '<span style="left:' . esc_attr((string) round($i / ($ticks - 1) * 100, 4)) . '%">' . esc_html($label) . '</span>';
        }

        return '<div class="videocore-film" style="--vc-seconds:' . esc_attr((string) round($duration, 3)) . '">'
            . '<div class="videocore-film__toolbar"><button type="button" class="videocore-results__btn" id="videocore-film-zoom" aria-pressed="false">' . esc_html__('Ampliar escala', 'videocore') . '</button></div>'
            . '<div class="videocore-film__scroll" id="videocore-film" tabindex="0" aria-label="' . esc_attr__('Secuencia de la práctica', 'videocore') . '">'
            . '<div class="videocore-film__track" role="list">' . implode('', $pieces) . '</div>'
            . '<div class="videocore-film__scale" aria-hidden="true">' . $scale . '</div>'
            . '</div></div>';
    }

    private function film_gap(float $from, float $to, float $duration): string
    {
        $width = max(0, ($to - $from) / $duration * 100);

        return '<span class="videocore-film__gap" style="width:' . esc_attr((string) round($width, 4)) . '%" title="' . esc_attr__('Intervalo sin movimiento detectado', 'videocore') . '"></span>';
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
            'detail' => false,
            'student' => null,
            'expert' => null,
            'chart' => null,
            'narrative' => '',
            'detail_url' => '',
            'general_url' => '',
            'timeline' => null,
            'expert_timeline' => null,
        ];

        $job = isset($_GET['job']) ? sanitize_text_field((string) wp_unslash($_GET['job'])) : '';
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $job)) {
            $empty['message'] = __('No hay una práctica para mostrar.', 'videocore');
            $this->results_view = $empty;

            return $this->results_view;
        }

        if (!$this->user_can_read_job($job)) {
            $empty['message'] = __('No puedes ver esta práctica.', 'videocore');
            $this->results_view = $empty;

            return $this->results_view;
        }

        $detail = isset($_GET['vista']) && sanitize_key((string) wp_unslash($_GET['vista'])) === 'detalle';
        $student = $this->person_summary($job, __('Estudiante', 'videocore'));
        if ($student === null) {
            $empty['message'] = __('Esta práctica todavía no tiene el gráfico de gestos.', 'videocore');
            $this->results_view = $empty;

            return $this->results_view;
        }

        $expert_id = $this->expert_job_id();
        $expert = $expert_id !== null
            ? $this->person_summary($expert_id, __('Experto', 'videocore'))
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
            'detail' => $detail,
            'student' => $student,
            'expert' => $expert,
            'chart' => $chart,
            'narrative' => $this->narrative($student, $expert),
            'detail_url' => $this->results_link($job, true),
            'general_url' => $this->results_link($job, false),
            'timeline' => $detail ? $this->timeline($job) : null,
            'expert_timeline' => $this->usable_timeline($detail ? $expert_id : null),
        ];

        return $this->results_view;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function person_summary(string $job_id, string $label): ?array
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

        $moves = $this->segment_count($job_dir);
        $seconds = ($last_frame + 1) / $fps;

        return [
            'label' => $label,
            'clock' => $this->format_clock($seconds),
            'seconds' => (int) round($seconds),
            'moves' => $moves,
            'moves_label' => sprintf(
                _n('%d movimiento', '%d movimientos', $moves, 'videocore'),
                $moves,
            ),
            'points' => $points,
            'valleys' => $valleys,
        ];
    }

    /**
     * @param array<string, mixed> $student
     * @param array<string, mixed>|null $expert
     */
    private function narrative(array $student, ?array $expert): string
    {
        $text = sprintf(
            __('Tu práctica presenta una duración de %1$d segundos y %2$d movimientos detectados.', 'videocore'),
            (int) $student['seconds'],
            (int) $student['moves'],
        );
        if ($expert === null) {
            return $text . ' ' . __('No hay una referencia experta disponible para comparar.', 'videocore');
        }

        $timeDelta = (int) $student['seconds'] - (int) $expert['seconds'];
        $moveDelta = (int) $student['moves'] - (int) $expert['moves'];
        if ($timeDelta === 0 && $moveDelta === 0) {
            return $text . ' ' . __('La duración y el número de movimientos coinciden con la referencia experta. Puedes explorar la secuencia para revisar la ejecución.', 'videocore');
        }

        $parts = [];
        if ($timeDelta === 0) {
            $parts[] = __('la duración coincide con la referencia', 'videocore');
        } else {
            $parts[] = sprintf(
                $timeDelta > 0
                    ? _n('se registró %d segundo adicional', 'se registraron %d segundos adicionales', abs($timeDelta), 'videocore')
                    : _n('la duración es %d segundo menor', 'la duración es %d segundos menor', abs($timeDelta), 'videocore'),
                abs($timeDelta),
            );
        }
        if ($moveDelta === 0) {
            $parts[] = __('el número de movimientos coincide', 'videocore');
        } else {
            $parts[] = sprintf(
                $moveDelta > 0
                    ? _n('se registró %d movimiento adicional', 'se registraron %d movimientos adicionales', abs($moveDelta), 'videocore')
                    : _n('hay %d movimiento menos', 'hay %d movimientos menos', abs($moveDelta), 'videocore'),
                abs($moveDelta),
            );
        }

        return $text . ' ' . sprintf(
            __('Respecto a la referencia experta, %1$s y %2$s. Explora la secuencia para identificar las diferencias entre las ejecuciones.', 'videocore'),
            $parts[0],
            $parts[1],
        );
    }

    private function results_link(string $job, bool $detail): string
    {
        $args = ['job' => $job];
        if ($detail) {
            $args['vista'] = 'detalle';
        }

        return add_query_arg($args, $this->results_url());
    }

    /**
     * @param array<string, mixed> $segment
     */
    private function expert_segment_label(array $segment): string
    {
        $id = (string) ($segment['id'] ?? '');
        $index = (int) ($segment['index'] ?? 0);
        $name = self::EXPERT_SEGMENT_NAMES[$index] ?? '';
        if ($name === '') {
            return $id;
        }

        return $id . ' - ' . $name;
    }

    /**
     * @return array{duration: float, full_url: string, segments: list<array<string, mixed>>}|null
     */
    private function timeline(string $job_id): ?array
    {
        $job_dir = VideoCore_Config::gesture_jobs_dir() . '/' . $job_id;
        if (!is_dir($job_dir)) {
            return null;
        }

        $signals = $this->signals_file($job_dir);
        $until = $signals !== null ? $this->recorte_final($signals) : null;
        $fps = $this->video_fps($this->timing_video($job_dir));
        $status = $this->read_status($job_dir);
        $entries = is_array($status) ? ($status['segment_files'] ?? []) : [];
        $clips = [];
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $relative = (string) ($entry['relative'] ?? '');
                $name = (string) ($entry['name'] ?? basename($relative));
                if ($relative === '' || str_contains($relative, '..') || !is_readable($job_dir . '/' . $relative)) {
                    continue;
                }
                if (preg_match('/f(\d+)-(\d+)/', $name, $matches) !== 1) {
                    continue;
                }
                $start = (int) $matches[1];
                $end = (int) $matches[2];
                if ($until !== null && $start > $until) {
                    continue;
                }
                if ($until !== null && $end > $until) {
                    $end = $until;
                }
                if ($end < $start) {
                    continue;
                }
                $clips[] = ['start' => $start, 'end' => $end, 'relative' => $relative];
            }
        }
        usort($clips, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);

        $segments = [];
        foreach ($clips as $position => $clip) {
            $next = $clips[$position + 1]['start'] ?? null;
            $startSeconds = $clip['start'] / $fps;
            $fileEnd = $startSeconds + (($clip['end'] - $clip['start'] + 1) / $fps);
            $slot = $next !== null ? min($fileEnd, $next / $fps) : $fileEnd;
            $index = $position + 1;
            $segments[] = [
                'id' => 'S' . $index,
                'index' => $index,
                'start' => round($clip['start'] / $fps, 3),
                'end' => round($clip['end'] / $fps, 3),
                'slot' => round($slot, 3),
                'duration' => round(($clip['end'] - $clip['start'] + 1) / $fps, 3),
                'url' => $this->media_url($job_id, $clip['relative']),
            ];
        }

        $lastFrame = $until;
        if ($lastFrame === null && $clips !== []) {
            $lastFrame = $clips[array_key_last($clips)]['end'];
        }
        $duration = $lastFrame === null ? 0.0 : ($lastFrame + 1) / $fps;

        return [
            'duration' => round($duration, 3),
            'full_url' => $this->full_video_url($job_id, $job_dir, $status),
            'segments' => $segments,
        ];
    }

    /**
     * @param array<string, mixed>|null $status
     */
    private function full_video_url(string $job_id, string $job_dir, ?array $status): string
    {
        $relative = is_array($status) ? (string) ($status['trimmed_relative'] ?? '') : '';
        if ($relative === '' || str_contains($relative, '..') || !is_readable($job_dir . '/' . $relative)) {
            return '';
        }

        return $this->media_url($job_id, $relative);
    }

    private function media_url(string $job_id, string $relative): string
    {
        return add_query_arg(
            [
                'action' => 'videocore_gesture_download',
                'job_id' => $job_id,
                'path' => $relative,
                'inline' => '1',
                'nonce' => wp_create_nonce(self::NONCE_ACTION),
            ],
            admin_url('admin-ajax.php'),
        );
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

    private function usable_timeline(?string $job_id): ?array
    {
        if ($job_id === null) {
            return null;
        }
        $timeline = $this->timeline($job_id);
        if ($timeline === null) {
            return null;
        }
        if ($timeline['segments'] === [] && $timeline['full_url'] === '') {
            return null;
        }

        return $timeline;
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
