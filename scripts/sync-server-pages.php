<?php

/**
 * Copia en este WordPress las páginas que en local no van dentro del plugin:
 * el inicio (Elementor), Práctica y Resultados preliminares.
 *
 * Uso, desde la terminal del servidor:
 *   php wp-content/plugins/videocore/scripts/sync-server-pages.php
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Ejecuta este script desde la terminal.\n");
    exit(1);
}

$wp_load = dirname(__DIR__, 4) . '/wp-load.php';
if (!is_readable($wp_load)) {
    fwrite(STDERR, "No encuentro wp-load.php en {$wp_load}\n");
    exit(1);
}

require $wp_load;

$html_path = __DIR__ . '/home-landing.html';
$html = is_readable($html_path) ? file_get_contents($html_path) : false;
if (!is_string($html) || !str_contains($html, 'sutura-landing') || !str_contains($html, '__PRACTICE_URL__')) {
    fwrite(STDERR, "El HTML del inicio no es válido.\n");
    exit(1);
}

$practice_id = ensure_page(
    'practica',
    'Práctica',
    '[videocore_practice]',
);
$results_id = ensure_page(
    'resultados-preliminares',
    'Resultados preliminares',
    '[videocore_practice_results]',
);

$profile_id = ensure_page(
    'perfil',
    'Perfil',
    '[videocore_practice_history]',
);

update_option('videocore_practice_page_id', $practice_id);
update_option('videocore_practice_results_page_id', $results_id);
update_option('videocore_profile_page_id', $profile_id);

$practice_url = (string) get_permalink($practice_id);
$html = str_replace('__PRACTICE_URL__', esc_url($practice_url), $html);

$front_id = (int) get_option('page_on_front');
if ($front_id <= 0) {
    $front = get_page_by_path('home');
    $front_id = $front instanceof WP_Post ? (int) $front->ID : 0;
}
if ($front_id <= 0) {
    fwrite(STDERR, "No hay una página de inicio configurada.\n");
    exit(1);
}

$front = get_post($front_id);
if (!$front instanceof WP_Post) {
    fwrite(STDERR, "La página de inicio no existe.\n");
    exit(1);
}

if ($front->post_name !== 'home' && get_page_by_path('home') === null) {
    wp_update_post([
        'ID' => $front_id,
        'post_name' => 'home',
    ]);
}

$raw = get_post_meta($front_id, '_elementor_data', true);
$data = is_string($raw) ? json_decode($raw, true) : null;
if (!is_array($data)) {
    fwrite(STDERR, "La página de inicio no tiene datos de Elementor.\n");
    exit(1);
}

$updated = replace_landing_html($data, $html);
if ($updated !== 1) {
    fwrite(STDERR, "No encontré el bloque del inicio para sustituirlo.\n");
    exit(1);
}

update_post_meta($front_id, '_elementor_data', wp_slash(wp_json_encode($data)));
update_post_meta($front_id, '_elementor_edit_mode', 'builder');
delete_post_meta($front_id, '_elementor_element_cache');
delete_post_meta($front_id, '_elementor_css');

if (class_exists('\Elementor\Plugin')) {
    \Elementor\Plugin::$instance->files_manager->clear_cache();
}

flush_rewrite_rules(false);

echo "Inicio actualizado (página {$front_id}).\n";
echo "Práctica: {$practice_id} {$practice_url}\n";
echo "Resultados: {$results_id} " . get_permalink($results_id) . "\n";
echo "Perfil: {$profile_id} " . get_permalink($profile_id) . "\n";

/**
 * @param array<mixed> $nodes
 */
function replace_landing_html(array &$nodes, string $html): int
{
    $count = 0;
    foreach ($nodes as &$node) {
        if (!is_array($node)) {
            continue;
        }
        if (isset($node['settings']['html']) && is_string($node['settings']['html']) && str_contains($node['settings']['html'], 'sutura-landing')) {
            $node['settings']['html'] = $html;
            $count++;
        }
        if (isset($node['elements']) && is_array($node['elements'])) {
            $count += replace_landing_html($node['elements'], $html);
        }
    }

    return $count;
}

function ensure_page(string $slug, string $title, string $content): int
{
    $page = get_page_by_path($slug);
    if ($page instanceof WP_Post) {
        if (trim((string) $page->post_content) !== $content || $page->post_status !== 'publish') {
            wp_update_post([
                'ID' => (int) $page->ID,
                'post_title' => $title,
                'post_status' => 'publish',
                'post_content' => $content,
            ]);
        }

        return (int) $page->ID;
    }

    $id = wp_insert_post([
        'post_type' => 'page',
        'post_status' => 'publish',
        'post_title' => $title,
        'post_name' => $slug,
        'post_content' => $content,
    ], true);

    if (is_wp_error($id) || !is_int($id)) {
        fwrite(STDERR, "No pude crear la página {$slug}.\n");
        exit(1);
    }

    return $id;
}
