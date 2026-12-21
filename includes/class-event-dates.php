<?php
namespace Calico\Calendar;

defined('ABSPATH') || exit;

/** Opt-in date fields and archive ordering for the Events post type. */
final class Event_Dates {
    private const POST_TYPE = 'events';
    private const START_KEYS = ['calico_calendar_event_start', 'lark_event_display_start'];
    private const END_KEYS = ['calico_calendar_event_end', 'lark_event_display_end'];
    private const ARCHIVE_KEYS = ['calico_calendar_archive_end', 'lark_archive_end_date'];

    public static function register(): void {
        add_filter('get_post_metadata', [self::class, 'display_meta'], 10, 3);
        add_action('pre_get_posts', [self::class, 'prepare_archive']);
        add_filter('posts_clauses', [self::class, 'archive_clauses'], 10, 2);
    }

    public static function display_meta($value, int $post_id, string $key) {
        $is_end = in_array($key, self::END_KEYS, true);
        if ($value !== null || (!$is_end && !in_array($key, self::START_KEYS, true))) {
            return $value;
        }
        if (get_post_type($post_id) !== self::POST_TYPE) {
            return $value;
        }

        $starts = self::timestamps(get_post_meta($post_id, 'advanced_date', false));
        $ends = self::timestamps(get_post_meta($post_id, 'advanced_date__end_date', false));
        $first = $starts ? min($starts) : 0;
        $last = $first ? max(array_merge($starts, $ends)) : 0;
        // The saved timestamps encode local wall-clock components as UTC.
        $local_now = (int) Dates::boundary(current_datetime(), 'jetengine');
        if (!$first || $last < $local_now) {
            $legacy_start = (int) get_post_meta($post_id, 'event-date-start', true);
            if ($legacy_start > 0) {
                $first = $legacy_start;
                $last = max($first, (int) get_post_meta($post_id, 'event-date-end', true));
            }
        }

        if (!$first || ($is_end && gmdate('Y-m-d', $last) === gmdate('Y-m-d', $first))) {
            return [''];
        }
        return [$is_end ? $last : $first];
    }

    private static function timestamps(array $rows): array {
        $timestamps = [];
        foreach (Dates::rows($rows) as $row) {
            if ((is_int($row) || is_string($row)) && preg_match('/^\d{1,11}$/D', (string) $row) && (int) $row > 0) {
                $timestamps[] = (int) $row;
            }
        }
        return $timestamps;
    }

    public static function prepare_archive(\WP_Query $query): void {
        if (!in_array($query->get('meta_key'), self::ARCHIVE_KEYS, true)
            || array_values((array) $query->get('post_type')) !== [self::POST_TYPE]) {
            return;
        }
        $query->set('meta_key', '');
        $query->set('calico_calendar_archive_by_end', true);
        $query->set('suppress_filters', false);
    }

    public static function archive_clauses(array $clauses, \WP_Query $query): array {
        if (!$query->get('calico_calendar_archive_by_end')) {
            return $clauses;
        }
        global $wpdb;
        $end = 'COALESCE(calico_calendar_end.legacy_end, calico_calendar_end.advanced_end)';
        $clauses['join'] .= " INNER JOIN (
            SELECT post_id,
                MAX(CASE WHEN meta_key = 'event-date-end' THEN CAST(meta_value AS UNSIGNED) END) AS legacy_end,
                MAX(CASE WHEN meta_key = 'advanced_date__end_date' THEN CAST(meta_value AS UNSIGNED) END) AS advanced_end
            FROM {$wpdb->postmeta}
            WHERE meta_key IN ('event-date-end', 'advanced_date__end_date')
                AND meta_value REGEXP '^[0-9]{1,11}$' AND CAST(meta_value AS UNSIGNED) > 0
            GROUP BY post_id
        ) AS calico_calendar_end ON calico_calendar_end.post_id = {$wpdb->posts}.ID";
        // Match the UTC date-only cutoff used by the existing archive.
        $clauses['where'] .= $wpdb->prepare(" AND {$end} < %d", strtotime('today UTC'));
        $clauses['orderby'] = "{$end} DESC, {$wpdb->posts}.ID ASC";
        return $clauses;
    }
}
