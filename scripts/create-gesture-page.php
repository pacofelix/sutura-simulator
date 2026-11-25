<?php

define('WP_USE_THEMES', false);
require '/Applications/MAMP/htdocs/wordpress/wp-load.php';

$slug = 'segmentar-gestos';
$existing = get_page_by_path($slug);
if ($existing instanceof WP_Post) {
    echo 'Ya existe: ' . get_permalink($existing) . PHP_EOL;
    exit(0);
}

$id = wp_insert_post([
    'post_title' => 'Segmentar gestos',
    'post_name' => $slug,
    'post_content' => '[videocore_gesture_segment]',
    'post_status' => 'publish',
    'post_type' => 'page',
]);

if (is_wp_error($id)) {
    fwrite(STDERR, $id->get_error_message() . PHP_EOL);
    exit(1);
}

echo 'Creada: ' . get_permalink($id) . PHP_EOL;
