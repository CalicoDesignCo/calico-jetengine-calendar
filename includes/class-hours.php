<?php
namespace Calico\Calendar;

defined('ABSPATH') || exit;

/** Overrides are scoped to a single feed and to the local opening date. */
final class Hours {
    private const META = '_ccc_hours_override';

    public static function register(): void {
        add_action('add_meta_boxes_regular-hours', static function () {
            add_meta_box('ccc-hours', __('Special hours', 'calico-elementor-calendar'), [self::class, 'box'], 'regular-hours', 'side', 'high');
        });
        add_action('wp_after_insert_post', [self::class, 'save'], 100, 2);
    }

    public static function box(\WP_Post $post): void {
        wp_nonce_field('ccc_hours_' . $post->ID, 'ccc_hours_nonce');
        echo '<label><input type="checkbox" name="ccc_hours_override" value="1" ';
        checked(get_post_meta($post->ID, self::META, true), '1');
        echo '> ' . esc_html__('Override regular hours for this date', 'calico-elementor-calendar') . '</label>';
        echo '<p>' . esc_html__('Enter special hours or Closed. Use one date with Is recurring off. Recurring schedules cannot override other entries.', 'calico-elementor-calendar') . '</p>';
    }

    public static function save(int $id, \WP_Post $post): void {
        if ('regular-hours' !== $post->post_type || wp_is_post_autosave($id) || wp_is_post_revision($id)
            || !current_user_can('edit_post', $id) || !isset($_POST['ccc_hours_nonce'])
            || !is_string($_POST['ccc_hours_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['ccc_hours_nonce'])), 'ccc_hours_' . $id)) return;
        if ('1' === ($_POST['ccc_hours_override'] ?? '') && self::single($id, 'date') && self::has_hours($id)) {
            update_post_meta($id, self::META, '1');
        } else {
            delete_post_meta($id, self::META);
        }
    }

    private static function has_hours(int $id): bool {
        $text = get_post_meta($id, 'hours', true);
        return is_string($text) && '' !== trim(wp_strip_all_tags($text));
    }

    private static function single(int $id, string $key): bool {
        $rows = Dates::rows(get_post_meta($id, $key, false));
        if (1 !== count($rows) || null === $rows[0] || '' === $rows[0]) return false;
        $config = get_post_meta($id, $key . '__config', true);
        if (is_string($config)) $config = json_decode($config, true);
        return empty($config['is_recurring']);
    }

    public static function exceptions($id, string $key): array {
        $map = get_post_meta($id, '_calico_jetengine_exclusions', true);
        return is_array($map) && is_array($map[$key] ?? null) ? $map[$key] : [];
    }

    public static function overrides(array $posts, array $feed, \DateTimeImmutable $from, \DateTimeImmutable $until): array {
        if ('regular-hours' !== $feed['post_type'] || 'date' !== $feed['start_key']) return [];
        $days = [];
        foreach ($posts as $post) {
            $id = $post->ID;
            if ('publish' !== $post->post_status || '1' !== get_post_meta($id, self::META, true)
                || !self::single($id, 'date') || !self::has_hours($id)) continue;
            foreach (Dates::occurrences(get_post_meta($id, 'date', false), [], $feed, $from, $until, self::exceptions($id, 'date')) as $occurrence) {
                $days[$occurrence['start']->format('Y-m-d')] = true;
            }
        }
        return array_keys($days);
    }

    public static function exclusions(int $id, string $key, array $overrides): array {
        $excluded = self::exceptions($id, $key);
        return $overrides && !self::single($id, $key) ? array_merge($excluded, $overrides) : $excluded;
    }
}
