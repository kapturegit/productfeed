<?php
defined('ABSPATH') || exit;

/**
 * Central oprydning når et feed/shop fjernes — manuelt eller automatisk.
 *
 * Rydder de tre lag i én operation:
 *   1. pf_feeds option (feed-listen)
 *   2. {prefix}pf_products cache-tabel
 *   3. WC_Product_External produkter med matching _pf_feed_url meta
 */
class PF_Feed_Cleanup {

    /**
     * Rydder kun cache + feed-entry. Bruges når et program markeres som "missing"
     * — vi vil have produkterne væk fra søgning straks, men WC-produkterne får
     * lov at blive indtil grace-perioden udløber.
     */
    public static function cleanup_cache_only(string $feed_url): int {
        global $wpdb;

        $cache_deleted = (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->prefix}pf_products WHERE feed_url = %s",
            $feed_url
        ));

        delete_transient('pf_sync_' . md5($feed_url));
        delete_option('pf_last_refresh_' . md5($feed_url));

        // Slet temp-fil hvis den ligger og roder
        $upload_dir = wp_upload_dir();
        $temp_path = $upload_dir['basedir'] . '/pf-feed-' . md5($feed_url) . '.xml';
        if (file_exists($temp_path)) {
            @unlink($temp_path);
        }

        error_log("ProductFeed Cleanup: cache cleared for $feed_url ($cache_deleted rows)");

        return $cache_deleted;
    }

    /**
     * Fuld oprydning: cache + feed-entry + WC-produkter (trash).
     * Bruges af manuel "Fjern shop"-knap og af grace-cleanup.
     */
    public static function cleanup_full(string $feed_url): array {
        $cache_deleted = self::cleanup_cache_only($feed_url);

        // Fjern feed fra pf_feeds option
        $feed_removed = false;
        $feeds = get_option('pf_feeds', []);
        $remaining = array_values(array_filter(
            $feeds,
            fn($f) => ($f['url'] ?? '') !== $feed_url
        ));
        if (count($remaining) !== count($feeds)) {
            update_option('pf_feeds', $remaining);
            $feed_removed = true;
        }

        // Trash WC-produkter med matching _pf_feed_url
        $wc_trashed = 0;
        $product_ids = get_posts([
            'post_type'      => 'product',
            'post_status'    => ['publish', 'draft', 'pending', 'private'],
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [
                ['key' => '_pf_feed_url', 'value' => $feed_url],
            ],
        ]);

        foreach ($product_ids as $pid) {
            if (wp_trash_post($pid)) {
                $wc_trashed++;
            }
        }

        error_log("ProductFeed Cleanup: full cleanup for $feed_url — cache=$cache_deleted, wc_trashed=$wc_trashed, feed_removed=" . ($feed_removed ? 'yes' : 'no'));

        return [
            'cache_deleted' => $cache_deleted,
            'wc_trashed'    => $wc_trashed,
            'feed_removed'  => $feed_removed,
        ];
    }

    /**
     * AJAX: Manuel "Fjern shop"-knap fra Søg produkter siden.
     */
    public static function ajax_remove_feed(): void {
        check_ajax_referer('pf_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Ingen adgang');
        }

        $feed_url = sanitize_url($_POST['feed_url'] ?? '');
        if (empty($feed_url)) {
            wp_send_json_error('Feed URL mangler');
        }

        @set_time_limit(120);

        $result = self::cleanup_full($feed_url);

        wp_send_json_success($result);
    }
}
