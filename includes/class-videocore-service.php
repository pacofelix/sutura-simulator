<?php

declare(strict_types=1);

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Orquesta el procesamiento de videos subidos a WordPress.
 */
final class VideoCore_Service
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
        add_action('add_attachment', [$this, 'on_attachment_uploaded']);
        add_action('videocore_process_file', [$this, 'process_file'], 10, 2);
    }

    public function on_attachment_uploaded(int $attachment_id): void
    {
        if (get_post_mime_type($attachment_id) !== 'video/mp4') {
            return;
        }

        $file_path = get_attached_file($attachment_id);
        if (!is_string($file_path) || $file_path === '') {
            return;
        }

        $this->process_file($file_path, $attachment_id);
    }

    public function process_file(string $file_path, int $post_id = 0): bool
    {
        $bridge = VideoCore_Bridge::create();
        $result = $bridge->process($file_path);

        update_post_meta($post_id, '_videocore_exit_code', $result['exit_code']);
        update_post_meta($post_id, '_videocore_json_path', $result['json_path']);

        if ($result['exit_code'] !== VideoCore_Bridge::EXIT_SUCCESS || !is_array($result['data'])) {
            update_post_meta($post_id, '_videocore_status', 'error');
            update_post_meta(
                $post_id,
                '_videocore_error',
                $result['data']['message'] ?? 'Error desconocido'
            );

            return false;
        }

        $meta = $result['data'];

        update_post_meta($post_id, '_videocore_status', 'success');
        update_post_meta($post_id, '_video_duration', $meta['duration_seconds'] ?? 0);
        update_post_meta($post_id, '_video_fps', $meta['fps'] ?? 0);
        update_post_meta($post_id, '_video_frame_count', $meta['frame_count'] ?? 0);
        update_post_meta($post_id, '_video_width', $meta['width'] ?? 0);
        update_post_meta($post_id, '_video_height', $meta['height'] ?? 0);
        update_post_meta($post_id, '_videocore_processed_at', $meta['processed_at'] ?? '');

        /** @param array<string, mixed> $meta */
        do_action('videocore_processed', $meta, $post_id);

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get_metadata(int $post_id): ?array
    {
        if (get_post_meta($post_id, '_videocore_status', true) !== 'success') {
            return null;
        }

        $file = get_attached_file($post_id);

        return [
            'video_name' => is_string($file) ? basename($file) : '',
            'duration_seconds' => (float) get_post_meta($post_id, '_video_duration', true),
            'fps' => (float) get_post_meta($post_id, '_video_fps', true),
            'frame_count' => (int) get_post_meta($post_id, '_video_frame_count', true),
            'width' => (int) get_post_meta($post_id, '_video_width', true),
            'height' => (int) get_post_meta($post_id, '_video_height', true),
            'processed_at' => (string) get_post_meta($post_id, '_videocore_processed_at', true),
        ];
    }
}
