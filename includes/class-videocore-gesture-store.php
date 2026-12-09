<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Persistencia MySQL de runs de segmentación (señales + valles) para pruebas y análisis.
 */
final class VideoCore_Gesture_Store
{
    private const DB_VERSION = '3';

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
        add_action('init', [$this, 'maybe_install_schema']);
        add_action('admin_init', [$this, 'maybe_install_schema']);
        add_action('admin_menu', [$this, 'register_menu'], 20);
        add_action('admin_init', [$this, 'maybe_export_csv']);
        add_action('admin_init', [$this, 'maybe_resync_run']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('wp_ajax_videocore_gesture_chart_data', [$this, 'ajax_chart_data']);
    }

    public function enqueue_admin_assets(string $hook): void
    {
        if ($hook !== 'settings_page_videocore-gesture-runs') {
            return;
        }

        wp_enqueue_style(
            'videocore-gesture-admin',
            VIDEOCORE_PLUGIN_URL . 'assets/css/videocore-gesture-admin.css',
            [],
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
            'videocore-gesture-runs-chart',
            VIDEOCORE_PLUGIN_URL . 'assets/js/videocore-gesture-runs-chart.js',
            ['chartjs'],
            VIDEOCORE_VERSION,
            true,
        );

        wp_localize_script('videocore-gesture-runs-chart', 'videoCoreGestureRuns', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('videocore_gesture_runs_admin'),
            'i18n' => [
                'loading' => __('Cargando gráfica…', 'videocore'),
                'singleTitle' => __('Detección de gestos basada en valles de E', 'videocore'),
                'compareTitle' => __('Comparación de E suavizada entre runs', 'videocore'),
                'frameAxis' => __('Frame', 'videocore'),
                'energyAxis' => __('Energía del movimiento', 'videocore'),
                'pickRuns' => __('Selecciona al menos un run.', 'videocore'),
                'maxRuns' => __('Máximo 4 runs a la vez.', 'videocore'),
            ],
        ]);
    }

    public function ajax_chart_data(): void
    {
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Sin permiso.', 'videocore')], 403);
        }

        check_ajax_referer('videocore_gesture_runs_admin', 'nonce');

        $raw = sanitize_text_field((string) ($_POST['run_ids'] ?? ''));
        $ids = array_values(array_filter(array_map('intval', preg_split('/[\s,\-]+/', $raw))));
        $ids = array_slice(array_unique($ids), 0, 4);

        if ($ids === []) {
            wp_send_json_error(['message' => __('Sin runs.', 'videocore')], 400);
        }

        $runs = [];
        $threshold = null;

        foreach ($ids as $run_id) {
            $payload = $this->chart_payload_for_run($run_id);
            if ($payload === null) {
                continue;
            }
            $runs[] = $payload;
            if ($threshold === null && isset($payload['threshold_e'])) {
                $threshold = $payload['threshold_e'];
            }
        }

        if ($runs === []) {
            wp_send_json_error([
                'message' => __('No hay señales en MySQL. Importa desde JSON/Excel.', 'videocore'),
            ], 404);
        }

        wp_send_json_success([
            'runs' => $runs,
            'threshold_e' => count($runs) === 1 ? $threshold : null,
        ]);
    }

    /**
     * Gráfica desde flow_signals.json (misma forma que MySQL / Excel).
     *
     * @param array<string, mixed> $decoded
     * @return array<string, mixed>|null
     */
    public function chart_payload_from_signals_export(array $decoded, string $label = '', ?int $until_frame = null): ?array
    {
        $signals = $decoded['signals'] ?? [];
        if (!is_array($signals) || $signals === []) {
            return null;
        }

        $frames = [];
        $e = [];
        $e_smooth = [];
        $valleys = [];

        foreach ($signals as $row) {
            if (!is_array($row)) {
                continue;
            }
            $frame = (int) ($row['frame'] ?? 0);
            if ($until_frame !== null && $frame > $until_frame) {
                continue;
            }
            $es = $row['E_smooth'] ?? null;
            $frames[] = $frame;
            $e[] = (float) ($row['E'] ?? 0);
            $e_smooth[] = $es !== null && $es !== '' ? (float) $es : null;
            if (!empty($row['valley_valid'])) {
                $y = $es !== null && $es !== '' ? (float) $es : (float) ($row['E'] ?? 0);
                $valleys[] = ['x' => $frame, 'y' => $y];
            }
        }

        if ($frames === []) {
            return null;
        }

        [$frames, $e, $e_smooth] = $this->downsample_aligned($frames, $e, $e_smooth, 20000);

        $valleys_meta = $decoded['valleys'] ?? [];
        $threshold = is_array($valleys_meta) ? ($valleys_meta['threshold_E'] ?? null) : null;
        $smooth_tag = is_array($valleys_meta) ? (string) ($valleys_meta['smoothing_detail'] ?? '') : '';

        return [
            'id' => 0,
            'label' => $label !== '' ? $label : __('Señales', 'videocore'),
            'frames' => $frames,
            'e' => $e,
            'e_smooth' => $e_smooth,
            'valleys' => $valleys,
            'threshold_e' => is_numeric($threshold) ? (float) $threshold : null,
            'smooth_tag' => $smooth_tag,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function chart_payload_from_json_file(string $absolute_path, string $label = '', ?int $until_frame = null): ?array
    {
        if (!is_readable($absolute_path)) {
            return null;
        }

        $raw = file_get_contents($absolute_path);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $this->chart_payload_from_signals_export($decoded, $label, $until_frame) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function chart_payload_for_run(int $run_id): ?array
    {
        $run = $this->get_run($run_id);
        if ($run === null) {
            return null;
        }

        $rows = $this->list_signals_for_run($run_id, 500000, 0);
        if ($rows === []) {
            return null;
        }

        $frames = [];
        $e = [];
        $e_smooth = [];
        $valleys = [];

        foreach ($rows as $row) {
            $frame = (int) ($row['frame'] ?? 0);
            $es = $row['e_smooth'] ?? null;
            $frames[] = $frame;
            $e[] = (float) ($row['e'] ?? 0);
            $e_smooth[] = $es !== null && $es !== '' ? (float) $es : null;
            if (!empty($row['valley_valid'])) {
                $y = $es !== null && $es !== '' ? (float) $es : (float) ($row['e'] ?? 0);
                $valleys[] = ['x' => $frame, 'y' => $y];
            }
        }

        // Sin recorte para comparar frame a frame (clips largos: decimar solo por encima de 20k puntos).
        [$frames, $e, $e_smooth] = $this->downsample_aligned($frames, $e, $e_smooth, 20000);

        $valleys_meta = json_decode((string) $run['valleys_json'], true);
        $threshold = is_array($valleys_meta) ? ($valleys_meta['threshold_E'] ?? null) : null;
        $smooth_tag = is_array($valleys_meta) ? (string) ($valleys_meta['smoothing_detail'] ?? '') : '';

        $label = sprintf(
            '#%d (%d–%d)',
            $run_id,
            (int) $run['start_frame'],
            (int) $run['end_frame'],
        );

        return [
            'id' => $run_id,
            'label' => $label,
            'frames' => $frames,
            'e' => $e,
            'e_smooth' => $e_smooth,
            'valleys' => $valleys,
            'threshold_e' => is_numeric($threshold) ? (float) $threshold : null,
            'smooth_tag' => $smooth_tag,
        ];
    }

    /**
     * @param list<int> $frames
     * @param list<float|null> $e
     * @param list<float|null> $e_smooth
     * @return array{0: list<int>, 1: list<float|null>, 2: list<float|null>}
     */
    private function downsample_aligned(array $frames, array $e, array $e_smooth, int $max): array
    {
        $n = count($frames);
        if ($n <= $max) {
            return [$frames, $e, $e_smooth];
        }

        $step = (int) ceil($n / $max);
        $f_out = [];
        $e_out = [];
        $s_out = [];
        for ($i = 0; $i < $n; $i += $step) {
            $f_out[] = $frames[$i];
            $e_out[] = $e[$i] ?? null;
            $s_out[] = $e_smooth[$i] ?? null;
        }

        return [$f_out, $e_out, $s_out];
    }

    public function maybe_resync_run(): void
    {
        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        $page = isset($_GET['page']) ? sanitize_text_field((string) $_GET['page']) : '';
        $run_id = isset($_GET['videocore_resync_run']) ? (int) $_GET['videocore_resync_run'] : 0;
        if ($page !== 'videocore-gesture-runs' || $run_id <= 0) {
            return;
        }

        check_admin_referer('videocore_resync_run_' . $run_id);
        $ok = $this->sync_run_from_job_files($run_id);
        $redirect = add_query_arg(
            [
                'page' => 'videocore-gesture-runs',
                'run_id' => $run_id,
                'videocore_resynced' => $ok ? '1' : '0',
            ],
            admin_url('options-general.php'),
        );
        wp_safe_redirect($redirect);
        exit;
    }

    public function maybe_install_schema(): void
    {
        if (get_option('videocore_gesture_db_version') === self::DB_VERSION) {
            return;
        }

        $prev = (string) get_option('videocore_gesture_db_version', '');
        self::install_schema();
        if ($prev !== '' && $prev !== self::DB_VERSION) {
            self::backfill_signals_from_runs_json();
        }
        update_option('videocore_gesture_db_version', self::DB_VERSION);
    }

    /** Migra filas desde signals_json (runs ya guardados antes de la tabla signals). */
    public static function backfill_signals_from_runs_json(): void
    {
        global $wpdb;

        $ids = $wpdb->get_col('SELECT id FROM ' . self::runs_table());
        if (!is_array($ids)) {
            return;
        }

        $store = self::instance();
        foreach ($ids as $run_id) {
            $run = $store->get_run((int) $run_id);
            if ($run === null) {
                continue;
            }
            $signals = json_decode((string) $run['signals_json'], true);
            if (!is_array($signals) || $signals === []) {
                continue;
            }
            $store->replace_signal_rows((int) $run_id, $signals);
        }
    }

    public static function install_schema(): void
    {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $runs = self::runs_table();

        $sql = "CREATE TABLE {$runs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_id char(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            video_name varchar(255) NOT NULL DEFAULT '',
            start_frame int(11) NOT NULL,
            end_frame int(11) NOT NULL,
            method varchar(32) NOT NULL DEFAULT 'lk_dense',
            grid smallint(5) unsigned NOT NULL DEFAULT 16,
            scale decimal(8,3) NOT NULL DEFAULT 2.000,
            alpha decimal(8,3) NOT NULL DEFAULT 0.500,
            tik decimal(8,3) NOT NULL DEFAULT 3.000,
            valleys_json longtext NOT NULL,
            signals_json longtext NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY job_id (job_id),
            KEY created_at (created_at),
            KEY user_id (user_id)
        ) {$charset};";

        dbDelta($sql);

        $signals = self::signals_table();
        $sql_signals = "CREATE TABLE {$signals} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            run_id bigint(20) unsigned NOT NULL,
            frame int(11) NOT NULL,
            e double NOT NULL,
            e_smooth double DEFAULT NULL,
            dphi double NOT NULL,
            kappa double NOT NULL,
            a double NOT NULL,
            valley_peak tinyint(1) NOT NULL DEFAULT 0,
            valley_valid tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY run_frame (run_id, frame),
            KEY run_id (run_id)
        ) {$charset};";

        dbDelta($sql_signals);

        $practices = self::practices_table();
        $sql_practices = "CREATE TABLE {$practices} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            job_id char(36) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            created_at datetime NOT NULL,
            completed_at datetime DEFAULT NULL,
            duration_seconds int(10) unsigned DEFAULT NULL,
            movement_count int(10) unsigned DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY job_id (job_id),
            KEY user_created (user_id, created_at)
        ) {$charset};";

        dbDelta($sql_practices);
    }

    public static function practices_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'videocore_practices';
    }

    public function begin_practice(string $job_id, int $user_id): void
    {
        global $wpdb;

        if ($user_id <= 0 || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $job_id)) {
            return;
        }

        $this->maybe_install_schema();
        $wpdb->query(
            $wpdb->prepare(
                'INSERT INTO ' . self::practices_table() . ' (job_id, user_id, created_at) VALUES (%s, %d, %s)
                ON DUPLICATE KEY UPDATE job_id = job_id',
                $job_id,
                $user_id,
                current_time('mysql'),
            ),
        );
    }

    public function complete_practice(string $job_id, int $duration_seconds, int $movement_count): void
    {
        global $wpdb;

        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $job_id)) {
            return;
        }

        $this->maybe_install_schema();
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE ' . self::practices_table() . '
                SET duration_seconds = %d, movement_count = %d, completed_at = IFNULL(completed_at, %s)
                WHERE job_id = %s',
                max(0, $duration_seconds),
                max(0, $movement_count),
                current_time('mysql'),
                $job_id,
            ),
        );
    }

    /**
     * @return list<array{job_id: string, created_at: string, duration_seconds: int, movement_count: int}>
     */
    public function practices_for_user(int $user_id): array
    {
        global $wpdb;

        if ($user_id <= 0) {
            return [];
        }

        $this->maybe_install_schema();
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT job_id, created_at, duration_seconds, movement_count
                FROM ' . self::practices_table() . '
                WHERE user_id = %d AND duration_seconds IS NOT NULL AND movement_count IS NOT NULL
                ORDER BY created_at DESC',
                $user_id,
            ),
            ARRAY_A,
        );
        if (!is_array($rows)) {
            return [];
        }

        $practices = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $practices[] = [
                'job_id' => (string) $row['job_id'],
                'created_at' => (string) $row['created_at'],
                'duration_seconds' => (int) $row['duration_seconds'],
                'movement_count' => (int) $row['movement_count'],
            ];
        }

        return $practices;
    }

    public function practice_owner(string $job_id): ?int
    {
        global $wpdb;

        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $job_id)) {
            return null;
        }

        $this->maybe_install_schema();
        $owner = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT user_id FROM ' . self::practices_table() . ' WHERE job_id = %s',
                $job_id,
            ),
        );

        return $owner === null ? null : (int) $owner;
    }

    public static function runs_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'videocore_gesture_runs';
    }

    public static function signals_table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'videocore_gesture_signals';
    }

    /**
     * @param array<string, mixed> $params
     */
    public function save_from_job(string $job_dir, string $job_id, array $params): ?int
    {
        global $wpdb;

        $decoded = $this->load_export_from_job_dir($job_dir);
        if ($decoded === null) {
            return null;
        }

        $valleys = $decoded['valleys'] ?? [];
        $signals = $decoded['signals'] ?? [];
        if (!is_array($valleys)) {
            $valleys = [];
        }
        if (!is_array($signals)) {
            $signals = [];
        }

        $video_name = '';
        $input = $job_dir . '/input.mp4';
        if (is_readable($input)) {
            $video_name = basename($input);
        }

        $user_id = get_current_user_id();
        $now = current_time('mysql');

        $existing = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM ' . self::runs_table() . ' WHERE job_id = %s ORDER BY id DESC LIMIT 1',
                $job_id,
            ),
        );

        $row = [
            'job_id' => $job_id,
            'user_id' => $user_id,
            'video_name' => $video_name,
            'start_frame' => (int) ($params['start'] ?? 0),
            'end_frame' => (int) ($params['end'] ?? 0),
            'method' => sanitize_text_field((string) ($params['method'] ?? 'lk_dense')),
            'grid' => (int) ($params['grid'] ?? 16),
            'scale' => (float) ($params['scale'] ?? 2.0),
            'alpha' => (float) ($params['alpha'] ?? 0.5),
            'tik' => (float) ($params['tik'] ?? 3.0),
            'valleys_json' => wp_json_encode($valleys, JSON_UNESCAPED_UNICODE),
            'signals_json' => wp_json_encode($signals, JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
        ];

        if ($existing !== null) {
            $run_id = (int) $existing;
            $wpdb->update(self::runs_table(), $row, ['id' => $run_id]);
        } else {
            $wpdb->insert(self::runs_table(), $row);
            $run_id = $wpdb->insert_id ? (int) $wpdb->insert_id : 0;
        }

        if ($run_id <= 0) {
            return null;
        }

        $this->replace_signal_rows($run_id, $signals);

        return $run_id;
    }

    /**
     * Misma estructura que la hoja «signals» del Excel (flow_signals.xlsx).
     *
     * @return array{valleys: array<string, mixed>, signals: list<array<string, mixed>>}|null
     */
    private function load_export_from_job_dir(string $job_dir): ?array
    {
        $json_path = $job_dir . '/output/flow_outputs/flow_signals.json';
        if (is_readable($json_path)) {
            $raw = file_get_contents($json_path);
            if ($raw !== false) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded) && isset($decoded['signals'])) {
                    return $decoded;
                }
            }
        }

        return $this->load_signals_from_xlsx_via_python($job_dir);
    }

    /**
     * @return array{valleys: array<string, mixed>, signals: list<array<string, mixed>>}|null
     */
    private function load_signals_from_xlsx_via_python(string $job_dir): ?array
    {
        $xlsx = $job_dir . '/output/flow_outputs/flow_signals.xlsx';
        if (!is_readable($xlsx)) {
            return null;
        }

        $python = VideoCore_Config::python_binary();
        if ($python === '') {
            return null;
        }

        $script = <<<'PY'
import json, sys
from pathlib import Path
try:
    from openpyxl import load_workbook
except ImportError:
    sys.exit(2)
path = Path(sys.argv[1])
valleys_path = path.parent / "flow_valleys.json"
valleys = {}
if valleys_path.is_file():
    valleys = json.loads(valleys_path.read_text(encoding="utf-8"))
peaks = set(int(x) for x in (valleys.get("peaks_idx") or []))
peaks_f = set(int(x) for x in (valleys.get("peaks_filt_idx") or []))
wb = load_workbook(path, read_only=True, data_only=True)
ws = wb["signals"] if "signals" in wb.sheetnames else wb.active
rows = ws.iter_rows(values_only=True)
headers = [str(h).strip() if h is not None else "" for h in next(rows)]
def col(name, alt=()):
    for n in (name,) + alt:
        if n in headers:
            return headers.index(n)
    return -1
ix_frame = col("frame")
ix_e = col("E", ("e",))
ix_es = col("E_smooth", ("e_smooth",))
ix_dphi = col("dphi")
ix_k = col("kappa")
ix_a = col("A", ("a",))
ix_vp = col("valley_peak")
ix_vv = col("valley_valid")
signals = []
for row in rows:
    if row is None or ix_frame < 0 or row[ix_frame] is None:
        continue
    frame = int(row[ix_frame])
    def num(i, default=0.0):
        if i < 0 or i >= len(row) or row[i] is None:
            return default
        return float(row[i])
    es = None
    if ix_es >= 0 and ix_es < len(row) and row[ix_es] is not None:
        es = float(row[ix_es])
    vp = bool(row[ix_vp]) if ix_vp >= 0 and ix_vp < len(row) and row[ix_vp] is not None else (frame in peaks)
    vv = bool(row[ix_vv]) if ix_vv >= 0 and ix_vv < len(row) and row[ix_vv] is not None else (frame in peaks_f)
    signals.append({
        "frame": frame,
        "E": num(ix_e),
        "E_smooth": es,
        "dphi": num(ix_dphi),
        "kappa": num(ix_k),
        "A": num(ix_a),
        "valley_peak": vp,
        "valley_valid": vv,
    })
print(json.dumps({"valleys": valleys, "signals": signals}, ensure_ascii=False))
PY;

        $cmd = escapeshellarg($python) . ' -c ' . escapeshellarg($script) . ' ' . escapeshellarg($xlsx);
        $output = shell_exec($cmd . ' 2>/dev/null');
        if (!is_string($output) || trim($output) === '') {
            return null;
        }

        $decoded = json_decode(trim($output), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param list<array<string, mixed>> $signals
     */
    public function replace_signal_rows(int $run_id, array $signals): void
    {
        global $wpdb;

        $wpdb->delete(self::signals_table(), ['run_id' => $run_id], ['%d']);

        if ($signals === []) {
            return;
        }

        $table = self::signals_table();
        $chunk = 200;
        $batch = [];

        foreach ($signals as $row) {
            if (!is_array($row)) {
                continue;
            }
            $frame = (int) ($row['frame'] ?? 0);
            $e = (float) ($row['E'] ?? 0);
            $dphi = (float) ($row['dphi'] ?? 0);
            $kappa = (float) ($row['kappa'] ?? 0);
            $a = (float) ($row['A'] ?? 0);
            $vPeak = !empty($row['valley_peak']) ? 1 : 0;
            $vValid = !empty($row['valley_valid']) ? 1 : 0;
            $has_smooth = isset($row['E_smooth']) && $row['E_smooth'] !== null && $row['E_smooth'] !== '';
            if ($has_smooth) {
                $batch[] = $wpdb->prepare(
                    '(%d, %d, %f, %f, %f, %f, %f, %d, %d)',
                    $run_id,
                    $frame,
                    $e,
                    (float) $row['E_smooth'],
                    $dphi,
                    $kappa,
                    $a,
                    $vPeak,
                    $vValid,
                );
            } else {
                $batch[] = $wpdb->prepare(
                    '(%d, %d, %f, NULL, %f, %f, %f, %d, %d)',
                    $run_id,
                    $frame,
                    $e,
                    $dphi,
                    $kappa,
                    $a,
                    $vPeak,
                    $vValid,
                );
            }

            if (count($batch) >= $chunk) {
                $wpdb->query(
                    'INSERT INTO ' . $table
                    . ' (run_id, frame, e, e_smooth, dphi, kappa, a, valley_peak, valley_valid) VALUES '
                    . implode(', ', $batch),
                );
                $batch = [];
            }
        }

        if ($batch !== []) {
            $wpdb->query(
                'INSERT INTO ' . $table
                . ' (run_id, frame, e, e_smooth, dphi, kappa, a, valley_peak, valley_valid) VALUES '
                . implode(', ', $batch),
            );
        }
    }

    public function count_signals_for_run(int $run_id): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM ' . self::signals_table() . ' WHERE run_id = %d',
                $run_id,
            ),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list_signals_for_run(int $run_id, int $limit = 100, int $offset = 0): array
    {
        global $wpdb;

        $limit = max(1, min(500000, $limit));
        $offset = max(0, $offset);
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT frame, e, e_smooth, dphi, kappa, a, valley_peak, valley_valid FROM '
                . self::signals_table()
                . ' WHERE run_id = %d ORDER BY frame ASC LIMIT %d OFFSET %d',
                $run_id,
                $limit,
                $offset,
            ),
            ARRAY_A,
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Relee flow_signals.json / .xlsx del job y vuelca a MySQL.
     */
    public function sync_run_from_job_files(int $run_id): bool
    {
        $run = $this->get_run($run_id);
        if ($run === null) {
            return false;
        }

        $job_id = (string) $run['job_id'];
        if (!preg_match('/^[0-9a-f-]{36}$/i', $job_id)) {
            return false;
        }

        $job_dir = VideoCore_Config::gesture_jobs_dir() . '/' . $job_id;
        if (!is_dir($job_dir)) {
            return false;
        }

        return $this->save_from_job(
            $job_dir,
            $job_id,
            [
                'start' => (int) $run['start_frame'],
                'end' => (int) $run['end_frame'],
                'method' => (string) $run['method'],
                'grid' => (int) $run['grid'],
                'scale' => (float) $run['scale'],
                'alpha' => (float) $run['alpha'],
                'tik' => (float) $run['tik'],
            ],
        ) !== null;
    }

    public function register_menu(): void
    {
        add_submenu_page(
            'options-general.php',
            __('Pruebas de gestos', 'videocore'),
            __('Pruebas de gestos', 'videocore'),
            'manage_options',
            'videocore-gesture-runs',
            [$this, 'render_runs_page'],
        );
    }

    public function maybe_export_csv(): void
    {
        if (!is_admin() || !current_user_can('manage_options')) {
            return;
        }

        $page = isset($_GET['page']) ? sanitize_text_field((string) $_GET['page']) : '';
        $export_id = isset($_GET['videocore_export_run']) ? (int) $_GET['videocore_export_run'] : 0;
        if ($page !== 'videocore-gesture-runs' || $export_id <= 0) {
            return;
        }

        check_admin_referer('videocore_export_run_' . $export_id);

        $run = $this->get_run($export_id);
        if ($run === null) {
            wp_die(esc_html__('Registro no encontrado.', 'videocore'));
        }

        $rows = $this->list_signals_for_run($export_id, 500000, 0);
        if ($rows === []) {
            $signals = json_decode((string) $run['signals_json'], true);
            if (!is_array($signals)) {
                $signals = [];
            }
            header('Content-Type: text/csv; charset=utf-8');
            header(
                'Content-Disposition: attachment; filename="videocore_run_' . $export_id . '_signals.csv"',
            );
            $out = fopen('php://output', 'w');
            if ($out !== false) {
                fputcsv($out, ['frame', 'E', 'E_smooth', 'dphi', 'kappa', 'A', 'valley_peak', 'valley_valid']);
                foreach ($signals as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    fputcsv($out, [
                        $row['frame'] ?? '',
                        $row['E'] ?? '',
                        $row['E_smooth'] ?? '',
                        $row['dphi'] ?? '',
                        $row['kappa'] ?? '',
                        $row['A'] ?? '',
                        !empty($row['valley_peak']) ? 1 : 0,
                        !empty($row['valley_valid']) ? 1 : 0,
                    ]);
                }
                fclose($out);
            }
            exit;
        }

        header('Content-Type: text/csv; charset=utf-8');
        header(
            'Content-Disposition: attachment; filename="videocore_run_' . $export_id . '_signals.csv"',
        );

        $out = fopen('php://output', 'w');
        if ($out === false) {
            exit;
        }

        fputcsv($out, ['frame', 'E', 'E_smooth', 'dphi', 'kappa', 'A', 'valley_peak', 'valley_valid']);
        foreach ($rows as $row) {
            fputcsv($out, [
                $row['frame'] ?? '',
                $row['e'] ?? '',
                $row['e_smooth'] ?? '',
                $row['dphi'] ?? '',
                $row['kappa'] ?? '',
                $row['a'] ?? '',
                !empty($row['valley_peak']) ? 1 : 0,
                !empty($row['valley_valid']) ? 1 : 0,
            ]);
        }

        fclose($out);
        exit;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get_run(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM ' . self::runs_table() . ' WHERE id = %d', $id),
            ARRAY_A,
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list_runs(int $limit = 50): array
    {
        global $wpdb;

        $limit = max(1, min(200, $limit));
        $rows = $wpdb->get_results(
            'SELECT id, job_id, user_id, video_name, start_frame, end_frame, method, created_at FROM '
            . self::runs_table()
            . ' ORDER BY id DESC LIMIT ' . $limit,
            ARRAY_A,
        );

        return is_array($rows) ? $rows : [];
    }

    public function render_runs_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $view_id = isset($_GET['run_id']) ? (int) $_GET['run_id'] : 0;
        $compare_raw = isset($_GET['compare']) ? sanitize_text_field((string) $_GET['compare']) : '';
        $compare_ids = array_values(array_filter(array_map('intval', preg_split('/[\s,\-]+/', $compare_raw))));
        $compare_ids = array_slice(array_unique($compare_ids), 0, 4);
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Pruebas de gestos (MySQL)', 'videocore'); ?></h1>
            <p class="description">
                <?php esc_html_e(
                    'Cada ejecución guarda la hoja «signals» del Excel en wp_videocore_gesture_signals (una fila por frame).',
                    'videocore',
                ); ?>
            </p>

            <?php if ($view_id > 0) :
                $run = $this->get_run($view_id);
                if ($run === null) : ?>
                    <p><?php esc_html_e('Registro no encontrado.', 'videocore'); ?></p>
                <?php else :
                    $valleys = json_decode((string) $run['valleys_json'], true);
                    $signal_count = $this->count_signals_for_run($view_id);
                    $signal_preview = $this->list_signals_for_run($view_id, 50, 0);
                    $resync_url = wp_nonce_url(
                        add_query_arg(
                            [
                                'page' => 'videocore-gesture-runs',
                                'run_id' => $view_id,
                                'videocore_resync_run' => $view_id,
                            ],
                            admin_url('options-general.php'),
                        ),
                        'videocore_resync_run_' . $view_id,
                    );
                    if (isset($_GET['videocore_resynced'])) {
                        $ok = $_GET['videocore_resynced'] === '1';
                        echo '<div class="notice ' . ($ok ? 'notice-success' : 'notice-error') . ' is-dismissible"><p>';
                        echo $ok
                            ? esc_html__('Señales importadas desde JSON/Excel del job.', 'videocore')
                            : esc_html__('No se pudo importar (falta flow_signals.json o .xlsx en el job).', 'videocore');
                        echo '</p></div>';
                    }
                    $export_url = wp_nonce_url(
                        add_query_arg(
                            [
                                'page' => 'videocore-gesture-runs',
                                'videocore_export_run' => $view_id,
                            ],
                            admin_url('options-general.php'),
                        ),
                        'videocore_export_run_' . $view_id,
                    );
                    ?>
                    <p><a href="<?php echo esc_url(admin_url('options-general.php?page=videocore-gesture-runs')); ?>">
                        ← <?php esc_html_e('Volver al listado', 'videocore'); ?>
                    </a></p>
                    <h2><?php echo esc_html(sprintf(__('Run #%d', 'videocore'), $view_id)); ?></h2>
                    <p>
                        <strong><?php esc_html_e('Job', 'videocore'); ?>:</strong>
                        <code><?php echo esc_html((string) $run['job_id']); ?></code><br>
                        <strong><?php esc_html_e('Rango', 'videocore'); ?>:</strong>
                        <?php echo esc_html((string) $run['start_frame'] . ' – ' . (string) $run['end_frame']); ?><br>
                        <strong><?php esc_html_e('Fecha', 'videocore'); ?>:</strong>
                        <?php echo esc_html((string) $run['created_at']); ?>
                    </p>
                    <p>
                        <a class="button button-primary" href="<?php echo esc_url($export_url); ?>">
                            <?php esc_html_e('Descargar señales (CSV)', 'videocore'); ?>
                        </a>
                        <a class="button" href="<?php echo esc_url($resync_url); ?>">
                            <?php esc_html_e('Importar desde job (JSON/Excel)', 'videocore'); ?>
                        </a>
                    </p>
                    <div
                        id="videocore-valleys-chart"
                        class="videocore-gesture-chart-panel"
                        data-videocore-chart
                        data-run-ids="<?php echo esc_attr((string) $view_id); ?>"
                    >
                        <p class="description">
                            <?php esc_html_e(
                                'Gráfica interactiva (como flow_valleys_plot): E original, E suavizada y valles. Pasa el cursor para ver frame y valor.',
                                'videocore',
                            ); ?>
                            <?php
                            if (is_array($valleys) && !empty($valleys['smoothing_detail'])) {
                                echo ' <code>' . esc_html((string) $valleys['smoothing_detail']) . '</code>';
                            }
                            ?>
                        </p>
                    </div>
                    <h3><?php esc_html_e('Tabla MySQL (signals)', 'videocore'); ?>
                        <code><?php echo esc_html(self::signals_table()); ?></code>
                    </h3>
                    <p>
                        <?php
                        echo esc_html(
                            sprintf(
                                /* translators: %d: row count */
                                __('%d filas (misma hoja «signals» que flow_signals.xlsx).', 'videocore'),
                                $signal_count,
                            ),
                        );
                        ?>
                    </p>
                    <?php if ($signal_preview !== []) : ?>
                        <table class="widefat striped" style="max-width:1000px;font-size:12px">
                            <thead>
                            <tr>
                                <th>frame</th><th>e</th><th>e_smooth</th><th>dphi</th><th>kappa</th><th>a</th>
                                <th>valley_peak</th><th>valley_valid</th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($signal_preview as $sig) : ?>
                                <tr>
                                    <?php foreach (['frame', 'e', 'e_smooth', 'dphi', 'kappa', 'a', 'valley_peak', 'valley_valid'] as $col) : ?>
                                        <td><?php echo esc_html((string) ($sig[$col] ?? '')); ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        <?php if ($signal_count > count($signal_preview)) : ?>
                            <p class="description"><?php esc_html_e('Vista previa: primeros 50 frames. Usa phpMyAdmin o CSV para el resto.', 'videocore'); ?></p>
                        <?php endif; ?>
                    <?php else : ?>
                        <p><?php esc_html_e('Sin filas en la tabla signals. Pulsa «Importar desde job».', 'videocore'); ?></p>
                    <?php endif; ?>
                    <h3><?php esc_html_e('Valles (JSON)', 'videocore'); ?></h3>
                    <pre style="background:#f6f7f7;padding:12px;max-width:900px;overflow:auto"><?php
                        echo esc_html(wp_json_encode($valleys, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
                    ?></pre>
                <?php endif;
            else :
                $runs = $this->list_runs();
                if ($compare_ids !== []) :
                    ?>
                    <div
                        class="videocore-gesture-chart-panel"
                        data-videocore-chart
                        data-run-ids="<?php echo esc_attr(implode(',', $compare_ids)); ?>"
                    >
                        <p class="description">
                            <?php esc_html_e(
                                'Comparación interactiva: varias curvas E suavizada en el mismo eje (hasta 4 runs).',
                                'videocore',
                            ); ?>
                            <a href="<?php echo esc_url(admin_url('options-general.php?page=videocore-gesture-runs')); ?>">
                                <?php esc_html_e('Cerrar comparación', 'videocore'); ?>
                            </a>
                        </p>
                    </div>
                <?php endif; ?>
                <form id="videocore-gesture-compare-form" class="videocore-gesture-compare-bar" method="get" action="">
                    <input type="hidden" name="page" value="videocore-gesture-runs">
                    <strong><?php esc_html_e('Comparar runs:', 'videocore'); ?></strong>
                    <?php esc_html_e('marca hasta 4 y pulsa Comparar gráficas.', 'videocore'); ?>
                    <button type="submit" class="button button-secondary"><?php esc_html_e('Comparar gráficas', 'videocore'); ?></button>
                </form>
                <table class="widefat striped" style="max-width:1100px">
                    <thead>
                    <tr>
                        <th style="width:2em"></th>
                        <th><?php esc_html_e('ID', 'videocore'); ?></th>
                        <th><?php esc_html_e('Fecha', 'videocore'); ?></th>
                        <th><?php esc_html_e('Job', 'videocore'); ?></th>
                        <th><?php esc_html_e('Rango frames', 'videocore'); ?></th>
                        <th><?php esc_html_e('Método', 'videocore'); ?></th>
                        <th><?php esc_html_e('Acciones', 'videocore'); ?></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php if ($runs === []) : ?>
                        <tr><td colspan="7"><?php esc_html_e('Aún no hay ejecuciones guardadas.', 'videocore'); ?></td></tr>
                    <?php else :
                        foreach ($runs as $run) :
                            $rid = (int) $run['id'];
                            $detail = add_query_arg(
                                ['page' => 'videocore-gesture-runs', 'run_id' => $rid],
                                admin_url('options-general.php'),
                            );
                            $export = wp_nonce_url(
                                add_query_arg(
                                    ['page' => 'videocore-gesture-runs', 'videocore_export_run' => $rid],
                                    admin_url('options-general.php'),
                                ),
                                'videocore_export_run_' . $rid,
                            );
                            $checked = in_array($rid, $compare_ids, true);
                            ?>
                            <tr>
                                <td>
                                    <input
                                        type="checkbox"
                                        name="compare_run[]"
                                        value="<?php echo esc_attr((string) $rid); ?>"
                                        form="videocore-gesture-compare-form"
                                        <?php checked($checked); ?>
                                    >
                                </td>
                                <td><?php echo esc_html((string) $rid); ?></td>
                                <td><?php echo esc_html((string) $run['created_at']); ?></td>
                                <td><code><?php echo esc_html(substr((string) $run['job_id'], 0, 8)); ?>…</code></td>
                                <td><?php echo esc_html($run['start_frame'] . '–' . $run['end_frame']); ?></td>
                                <td><?php echo esc_html((string) $run['method']); ?></td>
                                <td>
                                    <a href="<?php echo esc_url($detail); ?>"><?php esc_html_e('Ver', 'videocore'); ?></a>
                                    ·
                                    <a href="<?php echo esc_url($export); ?>"><?php esc_html_e('CSV', 'videocore'); ?></a>
                                    ·
                                    <a href="<?php echo esc_url($detail . '#videocore-valleys-chart'); ?>"><?php esc_html_e('Gráfica', 'videocore'); ?></a>
                                </td>
                            </tr>
                        <?php endforeach;
                    endif; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }
}
