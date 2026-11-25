<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Rutas y configuración del plugin VideoCore.
 * Todo el núcleo Python vive en {plugin}/python/ — no requiere carpeta externa.
 */
final class VideoCore_Config
{
    public static function plugin_dir(): string
    {
        return VIDEOCORE_PLUGIN_DIR;
    }

    public static function python_dir(): string
    {
        return self::plugin_dir() . 'python/';
    }

    public static function venv_python(): string
    {
        return self::python_dir() . '.venv/bin/python';
    }

    public static function python_binary(): string
    {
        if (defined('VIDEOCORE_PYTHON_BINARY') && VIDEOCORE_PYTHON_BINARY !== '') {
            return (string) VIDEOCORE_PYTHON_BINARY;
        }

        $override = trim((string) get_option('videocore_python_binary', ''));
        // Ruta manual: usar siempre aunque file_exists falle (open_basedir, permisos).
        if ($override !== '') {
            return $override;
        }

        $venv_python = self::venv_python();
        if (file_exists($venv_python)) {
            return $venv_python;
        }

        foreach (['/usr/bin/python3.11', '/usr/local/bin/python3.11', '/usr/bin/python3'] as $candidate) {
            if (self::can_run_binary($candidate)) {
                return $candidate;
            }
        }

        return 'python3';
    }

    public static function is_using_system_python(): bool
    {
        $binary = self::python_binary();
        $venv = self::venv_python();

        return file_exists($venv) && $binary !== $venv;
    }

    /**
     * Comprueba si PHP puede usar el binario (permisos + open_basedir).
     */
    public static function can_run_binary(string $path): bool
    {
        if ($path === '' || !file_exists($path)) {
            return false;
        }

        if (!is_readable($path)) {
            return false;
        }

        if (function_exists('is_executable') && is_executable($path)) {
            return true;
        }

        // En algunos hostings is_executable falla aunque el binario funcione.
        return is_file($path) && is_readable($path);
    }

    public static function project_root(): string
    {
        return self::python_dir();
    }

    public static function log_dir(): string
    {
        return WP_CONTENT_DIR . '/uploads/videocore/logs';
    }

    public static function output_dir(): string
    {
        return WP_CONTENT_DIR . '/uploads/videocore/output';
    }

    public static function timeout_seconds(): int
    {
        return max(30, (int) get_option('videocore_timeout_seconds', 120));
    }

    public static function gesture_jobs_dir(): string
    {
        return WP_CONTENT_DIR . '/uploads/videocore/gesture-jobs';
    }

    public static function gesture_timeout_seconds(): int
    {
        return max(120, (int) get_option('videocore_gesture_timeout_seconds', 3600));
    }

    public static function automate_base_dir(): string
    {
        return WP_CONTENT_DIR . '/uploads/videocore/automate';
    }

    public static function automate_input_dir(): string
    {
        return self::automate_base_dir() . '/videos_entrada';
    }

    public static function automate_segmentos_dir(): string
    {
        return self::automate_base_dir() . '/segmentos';
    }

    public static function automate_outputs_dir(): string
    {
        return self::automate_base_dir() . '/outputs_unificados';
    }

    public static function automate_timeout_seconds(): int
    {
        return max(300, (int) get_option('videocore_automate_timeout_seconds', 86400));
    }

    /**
     * @return array{ok: bool, exit_code: int, output: string, binary: string}
     */
    public static function run_automate_import_check(?string $binary = null): array
    {
        $binary = $binary ?? self::python_binary();

        if (!file_exists($binary) || !is_readable($binary)) {
            return [
                'ok' => false,
                'exit_code' => 127,
                'output' => 'Binario no disponible: ' . $binary,
                'binary' => $binary,
            ];
        }

        $command = sprintf(
            '%s -c %s 2>&1',
            escapeshellarg($binary),
            escapeshellarg('import gesture_automate; import gesture_segment; print("OK")')
        );

        $output_lines = [];
        $exit_code = 1;

        if (self::is_proc_open_available()) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open($command, $descriptors, $pipes, self::python_dir());
            if (is_resource($process)) {
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]) ?: '';
                $stderr = stream_get_contents($pipes[2]) ?: '';
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit_code = proc_close($process);
                $output_lines = array_filter(explode("\n", trim($stdout . "\n" . $stderr)));
            }
        } elseif (self::is_exec_available()) {
            exec($command, $output_lines, $exit_code);
        }

        return [
            'ok' => $exit_code === 0,
            'exit_code' => $exit_code,
            'output' => implode("\n", $output_lines),
            'binary' => $binary,
        ];
    }

    public static function is_automate_ready(): bool
    {
        return self::run_automate_import_check()['ok'];
    }

    /**
     * @return array{ok: bool, exit_code: int, output: string, binary: string}
     */
    public static function run_gesture_import_check(?string $binary = null): array
    {
        $binary = $binary ?? self::python_binary();

        if (!file_exists($binary) || !is_readable($binary)) {
            return [
                'ok' => false,
                'exit_code' => 127,
                'output' => 'Binario no disponible: ' . $binary,
                'binary' => $binary,
            ];
        }

        $command = sprintf(
            '%s -c %s 2>&1',
            escapeshellarg($binary),
            escapeshellarg(
                'import cv2, mediapipe as mp, gesture_segment; '
                . 'assert hasattr(mp, "solutions"), "mediapipe>=0.10.30 sin mp.solutions — usa install.sh"; '
                . 'print("OK")'
            )
        );

        $output_lines = [];
        $exit_code = 1;

        if (self::is_proc_open_available()) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open($command, $descriptors, $pipes, self::python_dir());
            if (is_resource($process)) {
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]) ?: '';
                $stderr = stream_get_contents($pipes[2]) ?: '';
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit_code = proc_close($process);
                $output_lines = array_filter(explode("\n", trim($stdout . "\n" . $stderr)));
            }
        } elseif (self::is_exec_available()) {
            exec($command, $output_lines, $exit_code);
        }

        return [
            'ok' => $exit_code === 0,
            'exit_code' => $exit_code,
            'output' => implode("\n", $output_lines),
            'binary' => $binary,
        ];
    }

    public static function is_gesture_ready(): bool
    {
        return self::run_gesture_import_check()['ok'];
    }

    public static function is_exec_available(): bool
    {
        if (!function_exists('exec')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('exec', $disabled, true);
    }

    public static function is_proc_open_available(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return !in_array('proc_open', $disabled, true);
    }

    public static function is_venv_ready(): bool
    {
        return file_exists(self::venv_python());
    }

    /**
     * @return array{ok: bool, exit_code: int, output: string, binary: string}
     */
    public static function run_import_check(?string $binary = null): array
    {
        $binary = $binary ?? self::python_binary();

        if (!file_exists($binary)) {
            return [
                'ok' => false,
                'exit_code' => 127,
                'output' => 'Binario no encontrado: ' . $binary,
                'binary' => $binary,
            ];
        }

        if (!is_readable($binary)) {
            return [
                'ok' => false,
                'exit_code' => 127,
                'output' => 'PHP no puede leer el binario (permisos): ' . $binary,
                'binary' => $binary,
            ];
        }

        if (!self::is_exec_available() && !self::is_proc_open_available()) {
            return [
                'ok' => false,
                'exit_code' => 127,
                'output' => 'PHP tiene deshabilitados exec() y proc_open(). Contacta al hosting.',
                'binary' => $binary,
            ];
        }

        $command = sprintf(
            '%s -c %s 2>&1',
            escapeshellarg($binary),
            escapeshellarg('import cv2, videocore; print("OK")')
        );

        $output_lines = [];
        $exit_code = 1;

        if (self::is_proc_open_available()) {
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open($command, $descriptors, $pipes, self::python_dir());
            if (is_resource($process)) {
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]) ?: '';
                $stderr = stream_get_contents($pipes[2]) ?: '';
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exit_code = proc_close($process);
                $output_lines = array_filter(explode("\n", trim($stdout . "\n" . $stderr)));
            }
        } else {
            exec($command, $output_lines, $exit_code);
        }

        return [
            'ok' => $exit_code === 0,
            'exit_code' => $exit_code,
            'output' => implode("\n", $output_lines),
            'binary' => $binary,
        ];
    }

    public static function is_python_ready(): bool
    {
        return self::run_import_check()['ok'];
    }

    /**
     * @return array<string, string|bool|int>
     */
    public static function status(): array
    {
        $check = self::run_import_check();

        $saved = trim((string) get_option('videocore_python_binary', ''));

        return [
            'plugin_dir' => self::plugin_dir(),
            'python_dir' => self::python_dir(),
            'venv_python' => self::venv_python(),
            'venv_exists' => file_exists(self::venv_python()),
            'saved_python_binary' => $saved !== '' ? $saved : '(vacío — auto)',
            'wp_config_constant' => defined('VIDEOCORE_PYTHON_BINARY') ? (string) VIDEOCORE_PYTHON_BINARY : '(no definida)',
            'python_binary' => self::python_binary(),
            'php_sees_binary' => file_exists(self::python_binary()) ? 'true' : 'false',
            'open_basedir' => (string) ini_get('open_basedir'),
            'using_wrong_python' => self::is_using_system_python(),
            'venv_ready' => self::is_venv_ready(),
            'python_ready' => $check['ok'],
            'python_check_exit_code' => $check['exit_code'],
            'python_check_output' => $check['output'],
            'exec_available' => self::is_exec_available(),
            'proc_open_available' => self::is_proc_open_available(),
            'log_dir' => self::log_dir(),
            'output_dir' => self::output_dir(),
            'log_writable' => is_writable(self::log_dir()) || wp_mkdir_p(self::log_dir()),
            'output_writable' => is_writable(self::output_dir()) || wp_mkdir_p(self::output_dir()),
        ];
    }
}
