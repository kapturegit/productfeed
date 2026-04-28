<?php
defined('ABSPATH') || exit;

class PF_Feed_Cache {

    /**
     * Henter og cacher et Partner-ads feed i databasen.
     * Bruges af cron/baggrundsjobs. For manuel refresh, brug chunked AJAX.
     */
    public static function refresh_partnerads_feed(string $feed_url): int {
        $response = wp_remote_get($feed_url, [
            'timeout' => 300,
            'sslverify' => false,
        ]);

        if (is_wp_error($response)) {
            error_log('ProductFeed: Fejl ved hentning af feed: ' . $response->get_error_message());
            return 0;
        }

        $body = wp_remote_retrieve_body($response);
        if (empty($body)) {
            error_log('ProductFeed: Tomt feed-svar fra ' . $feed_url);
            return 0;
        }

        $products = PF_Feed_Parser::parse_partnerads($body);
        if (empty($products)) {
            return 0;
        }

        return self::store_products($products, $feed_url);
    }

    /**
     * Gemmer produkter i cache-tabellen (upsert) med batch-insert for performance.
     */
    public static function store_products(array $products, string $feed_url, bool $update_timestamp = true): int {
        global $wpdb;
        $table = $wpdb->prefix . 'pf_products';
        $count = 0;
        $batch_size = 50;
        $batches = array_chunk($products, $batch_size);

        foreach ($batches as $batch) {
            $values = [];
            $placeholders = [];

            foreach ($batch as $p) {
                $placeholders[] = '(%s, %s, %s, %s, %s, %s, %s, %s, %f, %f, %f, %s, %s, %s, %s, %s, %s, %s, NOW())';
                $values = array_merge($values, [
                    $p['source'],
                    $p['external_id'],
                    $p['merchant'],
                    $p['category'],
                    $p['brand'],
                    $p['name'],
                    $p['description'] ?? '',
                    $p['ean'],
                    $p['price'],
                    $p['old_price'] ?? 0,
                    $p['shipping'],
                    $p['stock_status'],
                    $p['delivery_time'],
                    $p['size'],
                    $p['color'],
                    $p['image_url'],
                    $p['affiliate_url'],
                    $feed_url,
                ]);
            }

            $sql = "INSERT INTO $table
                (source, external_id, merchant, category, brand, name, description, ean, price, old_price, shipping, stock_status, delivery_time, size, color, image_url, affiliate_url, feed_url, updated_at)
                VALUES " . implode(', ', $placeholders) . "
                ON DUPLICATE KEY UPDATE
                    merchant = VALUES(merchant),
                    category = VALUES(category),
                    brand = VALUES(brand),
                    name = VALUES(name),
                    description = VALUES(description),
                    ean = VALUES(ean),
                    price = VALUES(price),
                    old_price = VALUES(old_price),
                    shipping = VALUES(shipping),
                    stock_status = VALUES(stock_status),
                    delivery_time = VALUES(delivery_time),
                    size = VALUES(size),
                    color = VALUES(color),
                    image_url = VALUES(image_url),
                    affiliate_url = VALUES(affiliate_url),
                    feed_url = VALUES(feed_url),
                    updated_at = NOW()";

            $result = $wpdb->query($wpdb->prepare($sql, ...$values));
            if ($result !== false) {
                $count += count($batch);
            }
        }

        if ($update_timestamp) {
            update_option('pf_last_refresh_' . md5($feed_url), current_time('mysql'));
        }

        return $count;
    }

    /**
     * Returnerer sti til temp-fil for et feed.
     */
    private static function get_temp_path(string $feed_url): string {
        $upload_dir = wp_upload_dir();
        return $upload_dir['basedir'] . '/pf-feed-' . md5($feed_url) . '.xml';
    }

    /**
     * Returnerer transient-nøgle til feed-progress.
     */
    private static function get_progress_key(string $feed_url): string {
        return 'pf_sync_' . md5($feed_url);
    }

    /**
     * AJAX: Start feed-sync — download feed og gem til temp-fil.
     */
    public static function ajax_refresh_start(): void {
        check_ajax_referer('pf_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Ingen adgang');
        }

        $feed_url = sanitize_url($_POST['feed_url'] ?? '');
        if (empty($feed_url)) {
            wp_send_json_error('Feed URL mangler');
        }

        $progress_key = self::get_progress_key($feed_url);

        // Marker at vi er i gang med at downloade
        set_transient($progress_key, [
            'status' => 'downloading',
            'total' => 0,
            'processed' => 0,
            'started_at' => time(),
        ], HOUR_IN_SECONDS);

        // Download feed med lang timeout
        @set_time_limit(600);
        $temp_path = self::get_temp_path($feed_url);

        $response = wp_remote_get($feed_url, [
            'timeout' => 300,
            'sslverify' => false,
            'stream' => true,
            'filename' => $temp_path,
        ]);

        if (is_wp_error($response)) {
            delete_transient($progress_key);
            wp_send_json_error('Kunne ikke hente feed: ' . $response->get_error_message());
        }

        $status_code = wp_remote_retrieve_response_code($response);
        if ($status_code !== 200) {
            @unlink($temp_path);
            delete_transient($progress_key);
            wp_send_json_error('Feed returnerede HTTP ' . $status_code);
        }

        // Tæl produkter uden at parse hele filen i hukommelsen
        $content = file_get_contents($temp_path);
        if (empty($content)) {
            @unlink($temp_path);
            delete_transient($progress_key);
            wp_send_json_error('Tomt feed-svar');
        }

        $total = substr_count($content, '<produkt>');
        unset($content);

        if ($total === 0) {
            @unlink($temp_path);
            delete_transient($progress_key);
            wp_send_json_error('Ingen produkter fundet i feed');
        }

        // Opdater progress
        set_transient($progress_key, [
            'status' => 'processing',
            'total' => $total,
            'processed' => 0,
            'started_at' => time(),
        ], HOUR_IN_SECONDS);

        wp_send_json_success([
            'total' => $total,
            'message' => "Feed hentet — $total produkter fundet. Importerer...",
        ]);
    }

    /**
     * AJAX: Processer næste chunk af produkter fra temp-fil.
     */
    public static function ajax_refresh_chunk(): void {
        check_ajax_referer('pf_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Ingen adgang');
        }

        $feed_url = sanitize_url($_POST['feed_url'] ?? '');
        $offset = intval($_POST['offset'] ?? 0);
        $chunk_size = 500;

        if (empty($feed_url)) {
            wp_send_json_error('Feed URL mangler');
        }

        @set_time_limit(120);

        $temp_path = self::get_temp_path($feed_url);
        if (!file_exists($temp_path)) {
            wp_send_json_error('Feed-fil ikke fundet. Start sync igen.');
        }

        $content = file_get_contents($temp_path);
        $all_products = PF_Feed_Parser::parse_partnerads($content);
        unset($content);

        $total = count($all_products);
        $chunk = array_slice($all_products, $offset, $chunk_size);
        unset($all_products);

        if (empty($chunk)) {
            // Vi er færdige — ryd op
            @unlink($temp_path);
            update_option('pf_last_refresh_' . md5($feed_url), current_time('mysql'));

            $progress_key = self::get_progress_key($feed_url);
            delete_transient($progress_key);

            wp_send_json_success([
                'done' => true,
                'processed' => $offset,
                'total' => $total,
            ]);
        }

        $stored = self::store_products($chunk, $feed_url, false);
        $new_offset = $offset + count($chunk);

        // Opdater progress
        $progress_key = self::get_progress_key($feed_url);
        set_transient($progress_key, [
            'status' => 'processing',
            'total' => $total,
            'processed' => $new_offset,
            'started_at' => get_transient($progress_key)['started_at'] ?? time(),
        ], HOUR_IN_SECONDS);

        wp_send_json_success([
            'done' => false,
            'processed' => $new_offset,
            'total' => $total,
            'chunk_stored' => $stored,
        ]);
    }

    /**
     * AJAX: Tjek sync-status (til polling fra frontend).
     */
    public static function ajax_refresh_status(): void {
        check_ajax_referer('pf_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Ingen adgang');
        }

        $feed_url = sanitize_url($_POST['feed_url'] ?? '');
        if (empty($feed_url)) {
            wp_send_json_error('Feed URL mangler');
        }

        $progress = get_transient(self::get_progress_key($feed_url));
        if (!$progress) {
            wp_send_json_success(['status' => 'idle']);
        }

        wp_send_json_success($progress);
    }

    /**
     * AJAX: Legacy sync (bruges stadig af auto-sync ved gem indstillinger).
     */
    public static function ajax_refresh(): void {
        check_ajax_referer('pf_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Ingen adgang');
        }

        $feed_url = sanitize_url($_POST['feed_url'] ?? '');
        $source = sanitize_text_field($_POST['source'] ?? 'partnerads');

        if (empty($feed_url)) {
            wp_send_json_error('Feed URL mangler');
        }

        @set_time_limit(600);

        $count = 0;
        if ($source === 'partnerads') {
            $count = self::refresh_partnerads_feed($feed_url);
        }

        wp_send_json_success([
            'count' => $count,
            'message' => "$count produkter opdateret",
        ]);
    }

    /**
     * Returnerer antal produkter i cache pr. feed_url (pr. shop).
     */
    public static function get_stats(): array {
        global $wpdb;
        $table = $wpdb->prefix . 'pf_products';

        $results = $wpdb->get_results(
            "SELECT feed_url, COUNT(*) as count, MAX(updated_at) as last_updated
             FROM $table GROUP BY feed_url"
        );

        $stats = [];
        foreach ($results as $row) {
            $stats[$row->feed_url] = [
                'count' => (int) $row->count,
                'last_updated' => $row->last_updated,
            ];
        }

        return $stats;
    }
}
