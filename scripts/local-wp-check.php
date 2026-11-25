<?php

define('WP_USE_THEMES', false);
require '/Applications/MAMP/htdocs/wordpress/wp-load.php';

echo 'site: ' . get_site_url() . PHP_EOL;
echo 'plugin active: ' . (is_plugin_active('videocore/videocore.php') ? 'yes' : 'no') . PHP_EOL;
echo 'python: ' . VideoCore_Config::python_binary() . PHP_EOL;
$gesture = VideoCore_Config::run_gesture_import_check();
echo 'gesture ready: ' . ($gesture['ok'] ? 'yes' : 'no') . PHP_EOL;
if (!$gesture['ok']) {
    echo 'gesture check: ' . $gesture['output'] . PHP_EOL;
}
echo 'upload max: ' . size_format(wp_max_upload_size()) . PHP_EOL;

foreach (get_posts(['post_type' => 'page', 'posts_per_page' => 50]) as $post) {
    if (has_shortcode($post->post_content, 'videocore_gesture_segment')) {
        echo 'gesture page: ' . get_permalink($post) . ' (id=' . $post->ID . ')' . PHP_EOL;
    }
}
