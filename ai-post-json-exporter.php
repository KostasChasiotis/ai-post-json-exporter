<?php

/**
 * Plugin Name: AI Post JSON Exporter
 * Description: Adds a lightweight meta box to posts, pages, and custom post types for exporting post data as an AI-friendly JSON file.
 * Version: 1.0.0
 * Author: Kostas Chasiotis
 * Author URI: https://kostaschasiotis.com
 * Requires at least: 6.0
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Registers the export meta box on all public post types.
 */
add_action('add_meta_boxes', function (): void {
    $postTypes = get_post_types([
        'public' => true,
    ], 'names');

    foreach ($postTypes as $postType) {
        add_meta_box(
            'ai_post_json_exporter',
            __('AI JSON Export', 'ai-post-json-exporter'),
            'ai_post_json_exporter_render_meta_box',
            $postType,
            'side',
            'default'
        );
    }
});

/**
 * Renders the JSON export meta box.
 *
 * @param WP_Post $post The current post object.
 */
function ai_post_json_exporter_render_meta_box(WP_Post $post): void
{
    if (!current_user_can('edit_post', $post->ID)) {
        return;
    }

    $exportUrl = wp_nonce_url(
        admin_url('admin-post.php?action=ai_post_json_exporter_download&post_id=' . $post->ID),
        'ai_post_json_exporter_download_' . $post->ID
    );

?>
    <p>
        <?php esc_html_e('Export this post as a clean JSON file for AI tools.', 'ai-post-json-exporter'); ?>
    </p>

    <p>
        <a href="<?php echo esc_url($exportUrl); ?>" class="button button-primary button-large" style="width: 100%; text-align: center;">
            <?php esc_html_e('Download AI JSON', 'ai-post-json-exporter'); ?>
        </a>
    </p>

    <p style="color: #646970; font-size: 12px;">
        <?php esc_html_e('Includes normal public data and ACF fields. Internal WordPress meta fields are excluded.', 'ai-post-json-exporter'); ?>
    </p>
<?php
}

/**
 * Handles the JSON download request.
 */
add_action('admin_post_ai_post_json_exporter_download', function (): void {
    $postId = isset($_GET['post_id']) ? absint($_GET['post_id']) : 0;

    if (!$postId) {
        wp_die(__('Missing post ID.', 'ai-post-json-exporter'));
    }

    if (!current_user_can('edit_post', $postId)) {
        wp_die(__('You do not have permission to export this post.', 'ai-post-json-exporter'));
    }

    check_admin_referer('ai_post_json_exporter_download_' . $postId);

    $post = get_post($postId);

    if (!$post instanceof WP_Post) {
        wp_die(__('Post not found.', 'ai-post-json-exporter'));
    }

    $data = ai_post_json_exporter_build_payload($post);

    $filename = sanitize_file_name(sprintf(
        '%s-%d-ai-export.json',
        $post->post_name ?: $post->post_type,
        $post->ID
    ));

    nocache_headers();

    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    echo wp_json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
});

/**
 * Builds the AI-friendly JSON payload for a post.
 *
 * Nothing is saved to the database. The payload is generated on demand.
 *
 * @param WP_Post $post The post being exported.
 * @return array<string, mixed>
 */
function ai_post_json_exporter_build_payload(WP_Post $post): array
{
    return [
        'id' => $post->ID,
        'type' => $post->post_type,
        'status' => $post->post_status,
        'slug' => $post->post_name,
        'title' => get_the_title($post),
        'permalink' => get_permalink($post),
        'dates' => [
            'created' => get_post_time(DATE_ATOM, false, $post),
            'created_gmt' => get_post_time(DATE_ATOM, true, $post),
            'modified' => get_post_modified_time(DATE_ATOM, false, $post),
            'modified_gmt' => get_post_modified_time(DATE_ATOM, true, $post),
        ],
        'author' => ai_post_json_exporter_get_author($post),
        'content' => [
            'raw' => $post->post_content,
            'rendered' => apply_filters('the_content', $post->post_content),
            'plain_text' => ai_post_json_exporter_to_plain_text(apply_filters('the_content', $post->post_content)),
            'excerpt' => get_the_excerpt($post),
        ],
        'featured_image' => ai_post_json_exporter_get_featured_image($post->ID),
        'taxonomies' => ai_post_json_exporter_get_taxonomies($post),
        'meta' => ai_post_json_exporter_get_public_meta($post->ID),
        'acf' => ai_post_json_exporter_get_acf_fields($post->ID),
    ];
}

/**
 * Gets basic author data.
 *
 * @param WP_Post $post The post object.
 * @return array<string, mixed>|null
 */
function ai_post_json_exporter_get_author(WP_Post $post): ?array
{
    $author = get_userdata((int) $post->post_author);

    if (!$author) {
        return null;
    }

    return [
        'id' => $author->ID,
        'name' => $author->display_name,
        'slug' => $author->user_nicename,
    ];
}

/**
 * Gets featured image data.
 *
 * @param int $postId The post ID.
 * @return array<string, mixed>|null
 */
function ai_post_json_exporter_get_featured_image(int $postId): ?array
{
    $imageId = get_post_thumbnail_id($postId);

    if (!$imageId) {
        return null;
    }

    return [
        'id' => $imageId,
        'url' => wp_get_attachment_image_url($imageId, 'full'),
        'alt' => get_post_meta($imageId, '_wp_attachment_image_alt', true),
        'caption' => wp_get_attachment_caption($imageId),
    ];
}

/**
 * Gets all taxonomy terms assigned to the post.
 *
 * @param WP_Post $post The post object.
 * @return array<string, mixed>
 */
function ai_post_json_exporter_get_taxonomies(WP_Post $post): array
{
    $result = [];
    $taxonomies = get_object_taxonomies($post->post_type, 'objects');

    foreach ($taxonomies as $taxonomyName => $taxonomy) {
        $terms = get_the_terms($post, $taxonomyName);

        if (empty($terms) || is_wp_error($terms)) {
            $result[$taxonomyName] = [];
            continue;
        }

        $result[$taxonomyName] = array_map(static function (WP_Term $term): array {
            return [
                'id' => $term->term_id,
                'name' => $term->name,
                'slug' => $term->slug,
            ];
        }, $terms);
    }

    return $result;
}

/**
 * Gets non-internal post meta.
 *
 * Excludes:
 * - meta keys starting with "_"
 * - ACF reference keys
 * - empty keys
 *
 * @param int $postId The post ID.
 * @return array<string, mixed>
 */
function ai_post_json_exporter_get_public_meta(int $postId): array
{
    $allMeta = get_post_meta($postId);
    $result = [];

    foreach ($allMeta as $key => $values) {
        if ($key === '' || str_starts_with($key, '_')) {
            continue;
        }

        $result[$key] = ai_post_json_exporter_maybe_unserialize_single($values);
    }

    return $result;
}

/**
 * Gets ACF fields if ACF is active.
 *
 * Uses get_fields() so field values are formatted by ACF.
 *
 * @param int $postId The post ID.
 * @return array<string, mixed>
 */
function ai_post_json_exporter_get_acf_fields(int $postId): array
{
    if (!function_exists('get_fields')) {
        return [];
    }

    $fields = get_fields($postId);

    if (!is_array($fields)) {
        return [];
    }

    return $fields;
}

/**
 * Converts HTML content into cleaner plain text for AI usage.
 *
 * @param string $html The rendered HTML content.
 * @return string
 */
function ai_post_json_exporter_to_plain_text(string $html): string
{
    $text = wp_strip_all_tags($html);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, get_bloginfo('charset'));
    $text = preg_replace('/[ \t]+/', ' ', $text);
    $text = preg_replace('/\R{3,}/', "\n\n", $text);

    return trim((string) $text);
}

/**
 * Normalizes post meta values.
 *
 * WordPress stores meta values as arrays, even when there is only one value.
 *
 * @param array<int, mixed> $values Raw meta values.
 * @return mixed
 */
function ai_post_json_exporter_maybe_unserialize_single(array $values): mixed
{
    $normalized = array_map(static function (mixed $value): mixed {
        return maybe_unserialize($value);
    }, $values);

    if (count($normalized) === 1) {
        return $normalized[0];
    }

    return $normalized;
}
