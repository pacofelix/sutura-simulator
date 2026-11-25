<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Panel de administración: estado del entorno Python y configuración.
 */
final class VideoCore_Admin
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
        add_action('admin_menu', [$this, 'register_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_notices', [$this, 'maybe_show_setup_notice']);
    }

    public function register_menu(): void
    {
        add_options_page(
            __('VideoCore', 'videocore'),
            __('VideoCore', 'videocore'),
            'manage_options',
            'videocore',
            [$this, 'render_settings_page'],
        );
    }

    public function register_settings(): void
    {
        register_setting('videocore', 'videocore_python_binary', [
            'type' => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default' => '',
        ]);

        register_setting('videocore', 'videocore_timeout_seconds', [
            'type' => 'integer',
            'sanitize_callback' => static fn ($value): int => max(30, (int) $value),
            'default' => 120,
        ]);
    }

    public function maybe_show_setup_notice(): void
    {
        if (!current_user_can('manage_options') || VideoCore_Config::is_python_ready()) {
            return;
        }

        $url = admin_url('options-general.php?page=videocore');
        echo '<div class="notice notice-warning"><p>';
        echo esc_html__('VideoCore: el entorno Python no está listo.', 'videocore');
        echo ' <a href="' . esc_url($url) . '">' . esc_html__('Ver instrucciones de instalación', 'videocore') . '</a>';
        echo '</p></div>';
    }

    public function render_settings_page(): void
    {
        if (!current_user_can('manage_options')) {
            return;
        }

        $status = VideoCore_Config::status();
        $install_cmd = 'cd ' . escapeshellarg(VideoCore_Config::python_dir()) . ' && bash install.sh';
        ?>
        <div class="wrap">
            <h1><?php echo esc_html(get_admin_page_title()); ?></h1>

            <h2><?php esc_html_e('Estado del sistema', 'videocore'); ?></h2>
            <table class="widefat striped" style="max-width:800px">
                <tbody>
                <?php foreach ($status as $key => $value) : ?>
                    <tr>
                        <th><?php echo esc_html((string) $key); ?></th>
                        <td><code><?php echo esc_html(is_bool($value) ? ($value ? 'true' : 'false') : (string) $value); ?></code></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>

            <?php if (!empty($status['using_wrong_python']) || ($status['python_binary'] ?? '') === '/usr/bin/python3') : ?>
                <div class="notice notice-warning inline" style="max-width:800px;margin:1em 0;padding:12px">
                    <p><strong><?php esc_html_e('Python incorrecto', 'videocore'); ?></strong></p>
                    <p><?php esc_html_e('WordPress está usando el Python del sistema (/usr/bin/python3), que no tiene VideoCore instalado. Debes usar el venv del plugin:', 'videocore'); ?></p>
                    <pre style="background:#f6f7f7;padding:12px;overflow:auto"><?php echo esc_html(VideoCore_Config::venv_python()); ?></pre>
                    <p><?php esc_html_e('Pégala en el campo «Python binary» abajo, guarda, y recarga esta página.', 'videocore'); ?></p>
                </div>
            <?php endif; ?>

            <?php if (!$status['python_ready']) : ?>
                <div class="notice notice-error inline" style="max-width:800px;margin:1em 0;padding:12px">
                    <p><strong><?php esc_html_e('Diagnóstico', 'videocore'); ?></strong></p>
                    <ul style="list-style:disc;margin-left:1.5em">
                        <?php if (!$status['exec_available'] && !$status['proc_open_available']) : ?>
                            <li><?php esc_html_e('PHP tiene deshabilitados exec() y proc_open(). El hosting debe permitirlos para procesar video.', 'videocore'); ?></li>
                        <?php endif; ?>
                        <?php if (!$status['venv_ready']) : ?>
                            <li><?php esc_html_e('El venv no es accesible desde PHP. Vuelve a ejecutar install.sh y revisa permisos del directorio .venv.', 'videocore'); ?></li>
                        <?php endif; ?>
                        <?php if (!empty($status['python_check_output'])) : ?>
                            <li><?php esc_html_e('Salida de la prueba Python:', 'videocore'); ?>
                                <pre style="white-space:pre-wrap;margin-top:8px"><?php echo esc_html((string) $status['python_check_output']); ?></pre>
                            </li>
                        <?php endif; ?>
                    </ul>
                    <p><?php esc_html_e('En SSH, ejecuta también:', 'videocore'); ?></p>
                    <pre style="background:#1e1e1e;color:#d4d4d4;padding:12px;overflow:auto"><?php
                        echo esc_html('cd ' . VideoCore_Config::python_dir() . ' && bash verify.sh');
                    ?></pre>
                    <p><?php esc_html_e('Si verify.sh OK pero WordPress sigue en error, suele ser permisos: el usuario de PHP (ej. nobody) no puede leer .venv. Prueba chown/chmod según indique install.sh.', 'videocore'); ?></p>
                </div>
            <?php endif; ?>

            <h2><?php esc_html_e('Instalación del núcleo Python (una sola vez)', 'videocore'); ?></h2>
            <p><?php esc_html_e('El núcleo Python está embebido en el plugin. Ejecuta este comando en el servidor:', 'videocore'); ?></p>
            <pre style="background:#1e1e1e;color:#d4d4d4;padding:12px;max-width:800px;overflow:auto"><?php echo esc_html($install_cmd); ?></pre>

            <p><?php esc_html_e('Requisitos en el servidor: Python 3.11+, acceso SSH, proc_open habilitado en PHP.', 'videocore'); ?></p>

            <h2><?php esc_html_e('Configuración', 'videocore'); ?></h2>

            <h3><?php esc_html_e('Opción A — Campo abajo (recomendado)', 'videocore'); ?></h3>
            <ol style="max-width:800px">
                <li><?php esc_html_e('Pega la ruta completa al Python del venv.', 'videocore'); ?></li>
                <li><?php esc_html_e('Pulsa «Guardar cambios».', 'videocore'); ?></li>
                <li><?php esc_html_e('Recarga la página y comprueba que saved_python_binary y python_binary coinciden.', 'videocore'); ?></li>
            </ol>

            <h3><?php esc_html_e('Opción B — wp-config.php (si el campo no surte efecto)', 'videocore'); ?></h3>
            <p><?php esc_html_e('Añade esta línea en wp-config.php (antes de «That\'s all, stop editing»):', 'videocore'); ?></p>
            <pre style="background:#1e1e1e;color:#d4d4d4;padding:12px;overflow:auto">define('VIDEOCORE_PYTHON_BINARY', '<?php echo esc_html(VideoCore_Config::venv_python()); ?>');</pre>

            <h3><?php esc_html_e('Opción C — Base de datos', 'videocore'); ?></h3>
            <p><?php esc_html_e('En phpMyAdmin, tabla wp_options, busca videocore_python_binary y pon la ruta en option_value.', 'videocore'); ?></p>

            <form method="post" action="options.php">
                <?php settings_fields('videocore'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row">
                            <label for="videocore_python_binary"><?php esc_html_e('Python binary (opcional)', 'videocore'); ?></label>
                        </th>
                        <td>
                            <input type="text" id="videocore_python_binary" name="videocore_python_binary"
                                   value="<?php echo esc_attr((string) get_option('videocore_python_binary', '')); ?>"
                                   class="regular-text"
                                   placeholder="<?php echo esc_attr(VideoCore_Config::venv_python()); ?>">
                            <p class="description">
                                <?php esc_html_e('Ruta recomendada (venv del plugin):', 'videocore'); ?>
                                <code><?php echo esc_html(VideoCore_Config::venv_python()); ?></code>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">
                            <label for="videocore_timeout_seconds"><?php esc_html_e('Timeout (segundos)', 'videocore'); ?></label>
                        </th>
                        <td>
                            <input type="number" id="videocore_timeout_seconds" name="videocore_timeout_seconds"
                                   value="<?php echo esc_attr((string) get_option('videocore_timeout_seconds', 120)); ?>"
                                   min="30" step="1" class="small-text">
                        </td>
                    </tr>
                </table>
                <?php submit_button(); ?>
            </form>

            <h2><?php esc_html_e('Interfaz de subida', 'videocore'); ?></h2>
            <p><?php esc_html_e('Crea una página y añade este shortcode para mostrar el formulario de subida:', 'videocore'); ?></p>
            <pre style="background:#f6f7f7;padding:12px;max-width:800px">[videocore_upload]</pre>
            <p><?php esc_html_e('Opciones disponibles:', 'videocore'); ?></p>
            <pre style="background:#f6f7f7;padding:12px;max-width:800px">[videocore_upload title="Sube tu video" require_login="true"]</pre>
            <p class="description">
                <?php esc_html_e('Cualquier usuario logueado puede subir videos. Usa el filtro videocore_can_upload para restringir permisos.', 'videocore'); ?>
            </p>

            <h2><?php esc_html_e('Estructura del plugin', 'videocore'); ?></h2>
            <pre style="background:#f6f7f7;padding:12px;max-width:800px"><?php echo esc_html(<<<'TREE'
wp-content/plugins/videocore/
├── videocore.php
├── includes/          # PHP: puente y servicio
├── admin/             # Panel de ajustes
└── python/            # Núcleo Python embebido
    ├── install.sh
    ├── pyproject.toml
    └── src/videocore/
TREE
            ); ?></pre>
        </div>
        <?php
    }
}
