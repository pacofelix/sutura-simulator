<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Invoca el CLI Python embebido en {plugin}/python/.
 */
final class VideoCore_Bridge
{
    public const EXIT_SUCCESS = 0;
    public const EXIT_FILE_NOT_FOUND = 1;
    public const EXIT_INVALID_FORMAT = 2;
    public const EXIT_INTERNAL_ERROR = 3;

    public function __construct(
        private readonly string $python_binary,
        private readonly string $project_root,
        private readonly string $log_dir,
        private readonly string $output_dir,
        private readonly int $timeout_seconds = 120,
    ) {}

    public static function create(): self
    {
        return new self(
            python_binary: VideoCore_Config::python_binary(),
            project_root: VideoCore_Config::project_root(),
            log_dir: VideoCore_Config::log_dir(),
            output_dir: VideoCore_Config::output_dir(),
            timeout_seconds: VideoCore_Config::timeout_seconds(),
        );
    }

    /**
     * @param list<string> $args Argumentos tras `gesture_automate.cli`.
     * @return array{exit_code: int, data: array<string, mixed>|null, stdout: list<string>}
     */
    public function automate_cli(array $args, ?int $timeout_seconds = null): array
    {
        if (!VideoCore_Config::is_automate_ready()) {
            return [
                'exit_code' => self::EXIT_INTERNAL_ERROR,
                'data' => [
                    'status' => 'error',
                    'message' => 'gesture_automate no disponible. Ejecuta python/install.sh e instala el paquete.',
                ],
                'stdout' => [],
            ];
        }

        $timeout = $timeout_seconds ?? VideoCore_Config::automate_timeout_seconds();
        $parts = [
            escapeshellarg($this->python_binary),
            '-m',
            'gesture_automate.cli',
        ];
        foreach ($args as $arg) {
            $parts[] = escapeshellarg($arg);
        }

        [$stdout, $exit_code] = $this->run_command(implode(' ', $parts), $timeout);

        return [
            'exit_code' => $exit_code,
            'data' => $this->parse_json_stdout($stdout),
            'stdout' => $stdout,
        ];
    }

    /**
     * Lanza gesture_automate.cli despegado de php-fpm.
     *
     * Un `nohup … &` hereda el socket de FastCGI. Apache no cierra la respuesta
     * hasta que el análisis termina y, al minuto, el navegador recibe un cuerpo
     * que no es JSON.
     *
     * @param list<string> $args Tras `gesture_automate.cli`.
     */
    public function spawn_automate_cli(array $args, string $log_file): bool
    {
        if (!VideoCore_Config::is_automate_ready() || !function_exists('exec')) {
            return false;
        }

        $log_file = preg_replace('/[^\w\.\-\/]/', '_', $log_file) ?: '/tmp/videocore-automate.log';
        $log_dir = dirname($log_file);
        if (!is_dir($log_dir) && !mkdir($log_dir, 0775, true) && !is_dir($log_dir)) {
            return false;
        }

        $argv = array_merge(
            [$this->python_binary, '-m', 'gesture_automate.cli'],
            $args,
        );

        $launcher = <<<'PERL'
use POSIX qw(setsid);
fork() and exit 0;
setsid() or exit 1;
my $log = shift @ARGV;
open STDIN, '<', '/dev/null' or exit 1;
open STDOUT, '>>', $log or exit 1;
open STDERR, '>&STDOUT' or exit 1;
{
    local $SIG{__WARN__} = sub {};
    for my $fd (3 .. 255) { POSIX::close($fd); }
}
exec @ARGV or exit 1;
PERL;

        $cmd = sprintf(
            'cd %s && /usr/bin/perl -e %s %s %s',
            escapeshellarg($this->project_root),
            escapeshellarg($launcher),
            escapeshellarg($log_file),
            implode(' ', array_map('escapeshellarg', $argv)),
        );

        exec($cmd, $output, $exit_code);

        return $exit_code === 0;
    }

    /**
     * @param list<string> $args Argumentos tras `gesture_segment.cli` (subcomando y flags).
     * @return array{exit_code: int, data: array<string, mixed>|null, stdout: list<string>}
     */
    public function gesture_cli(array $args, ?int $timeout_seconds = null): array
    {
        if (!VideoCore_Config::is_gesture_ready()) {
            return [
                'exit_code' => self::EXIT_INTERNAL_ERROR,
                'data' => [
                    'status' => 'error',
                    'message' => 'Segmentación de gestos no disponible. Ejecuta python/install.sh (MediaPipe, scipy, etc.).',
                ],
                'stdout' => ['gesture_segment no instalado'],
            ];
        }

        $timeout = $timeout_seconds ?? VideoCore_Config::gesture_timeout_seconds();

        $parts = [
            escapeshellarg($this->python_binary),
            '-m',
            'gesture_segment.cli',
        ];

        foreach ($args as $arg) {
            $parts[] = escapeshellarg($arg);
        }

        [$stdout, $exit_code] = $this->run_command(implode(' ', $parts), $timeout);

        return [
            'exit_code' => $exit_code,
            'data' => $this->parse_last_json_line($stdout),
            'stdout' => $stdout,
        ];
    }

    /**
     * @param list<string> $lines
     * @return array<string, mixed>|null
     */
    private function parse_last_json_line(array $lines): ?array
    {
        for ($i = count($lines) - 1; $i >= 0; $i--) {
            $line = trim($lines[$i]);
            if ($line === '' || $line[0] !== '{') {
                continue;
            }

            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return null;
    }

    /**
     * @param list<string> $lines
     * @return array<string, mixed>|null
     */
    private function parse_json_stdout(array $lines): ?array
    {
        $joined = trim(implode("\n", $lines));
        if ($joined === '') {
            return null;
        }

        $decoded = json_decode($joined, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        return $this->parse_last_json_line($lines);
    }

    /**
     * @return array{0: list<string>, 1: int}
     */
    private function run_command(string $command, ?int $timeout_seconds = null): array
    {
        $timeout = $timeout_seconds ?? $this->timeout_seconds;

        $descriptor_spec = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptor_spec, $pipes, $this->project_root);

        if (!is_resource($process)) {
            return [[], self::EXIT_INTERNAL_ERROR];
        }

        fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $start = time();
        $exit_code = self::EXIT_INTERNAL_ERROR;

        while (true) {
            $stdout .= stream_get_contents($pipes[1]) ?: '';
            $stderr .= stream_get_contents($pipes[2]) ?: '';

            $status = proc_get_status($process);
            if (!$status['running']) {
                $exit_code = (int) $status['exitcode'];
                break;
            }

            if ((time() - $start) >= $timeout) {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                return [['Timeout alcanzado'], self::EXIT_INTERNAL_ERROR];
            }

            usleep(100_000);
        }

        $stdout .= stream_get_contents($pipes[1]) ?: '';
        $stderr .= stream_get_contents($pipes[2]) ?: '';

        fclose($pipes[1]);
        fclose($pipes[2]);

        $closed_exit_code = proc_close($process);
        if ($exit_code === -1) {
            $exit_code = $closed_exit_code;
        }

        $lines = array_values(array_filter(
            preg_split('/\R/', trim($stdout . "\n" . $stderr)) ?: [],
            static fn (string $line): bool => $line !== '',
        ));

        return [$lines, $exit_code];
    }

    public function process(string $input_path, ?string $output_path = null): array
    {
        if (!VideoCore_Config::is_python_ready()) {
            return [
                'exit_code' => self::EXIT_INTERNAL_ERROR,
                'data' => [
                    'status' => 'error',
                    'message' => 'VideoCore Python no está instalado. Ejecuta python/install.sh en el plugin.',
                ],
                'json_path' => '',
                'stdout' => ['Python/OpenCV no disponible'],
            ];
        }

        $input_path = $this->normalize_path($input_path);

        if ($output_path === null) {
            $output_path = $this->output_dir . '/result_' . wp_generate_uuid4() . '.json';
        } else {
            $output_path = $this->normalize_path($output_path);
        }

        wp_mkdir_p($this->log_dir);
        wp_mkdir_p(dirname($output_path));

        $command = implode(' ', [
            escapeshellarg($this->python_binary),
            '-m',
            'videocore.main',
            '--input',
            escapeshellarg($input_path),
            '--output',
            escapeshellarg($output_path),
            '--log-dir',
            escapeshellarg($this->log_dir),
        ]);

        [$stdout, $exit_code] = $this->run_command($command);

        return [
            'exit_code' => $exit_code,
            'data' => $this->read_json($output_path),
            'json_path' => $output_path,
            'stdout' => $stdout,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read_json(string $path): ?array
    {
        if ($path === '' || !is_readable($path)) {
            return null;
        }

        $raw = file_get_contents($path);
        if ($raw === false) {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function normalize_path(string $path): string
    {
        if ($path === '') {
            throw new InvalidArgumentException('La ruta no puede estar vacía.');
        }

        if ($path[0] === '/') {
            return $path;
        }

        return $this->project_root . ltrim($path, '/');
    }
}
