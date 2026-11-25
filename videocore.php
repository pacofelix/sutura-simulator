<?php

/**
 * Plugin Name: VideoCore
 * Plugin URI: https://github.com/pacofelix/sutura-simulator
 * Description: Procesamiento de video MP4 headless. Incluye el núcleo Python embebido; extrae metadatos al subir videos.
 * Version: 1.2.11
 * Author: Francisco Félix Galván
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Text Domain: videocore
 */

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

define('VIDEOCORE_VERSION', '1.2.11');
define('VIDEOCORE_PLUGIN_FILE', __FILE__);
define('VIDEOCORE_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('VIDEOCORE_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-config.php';
require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-bridge.php';
require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-service.php';
require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-upload.php';
require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-gesture.php';
require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-practice.php';
require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-gesture-automate.php';
require_once VIDEOCORE_PLUGIN_DIR . 'includes/class-videocore-gesture-store.php';

if (is_admin()) {
    require_once VIDEOCORE_PLUGIN_DIR . 'admin/class-videocore-admin.php';
}

/**
 * Activa directorios de trabajo en uploads (persisten entre actualizaciones del plugin).
 */
function videocore_activate(): void
{
    wp_mkdir_p(VideoCore_Config::log_dir());
    wp_mkdir_p(VideoCore_Config::output_dir());
    wp_mkdir_p(VideoCore_Config::gesture_jobs_dir());
    wp_mkdir_p(VideoCore_Config::automate_input_dir());
    wp_mkdir_p(VideoCore_Config::automate_segmentos_dir());
    wp_mkdir_p(VideoCore_Config::automate_outputs_dir());
    VideoCore_Gesture_Store::install_schema();
    update_option('videocore_gesture_db_version', '2');
}

register_activation_hook(__FILE__, 'videocore_activate');

/**
 * Inicializa el plugin.
 */
function videocore_init(): void
{
    VideoCore_Service::instance()->register_hooks();
    VideoCore_Upload::instance()->register_hooks();
    VideoCore_Gesture::instance()->register_hooks();
    VideoCore_Practice::instance()->register_hooks();
    VideoCore_Gesture_Automate::instance()->register_hooks();
    VideoCore_Gesture_Store::instance()->register_hooks();

    if (is_admin()) {
        VideoCore_Admin::instance()->register_hooks();
    }
}

add_action('plugins_loaded', 'videocore_init');
