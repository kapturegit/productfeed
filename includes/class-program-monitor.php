<?php
defined('ABSPATH') || exit;

/**
 * Detekterer Partner-ads programmer der er forsvundet fra den godkendte
 * programliste (fordi partneren har lukket sit affiliate-program).
 *
 * To-trins flow:
 *   1. Når approved-listen hentes frisk: marker manglende programmer med
 *      missing_since timestamp + ryd cache straks (skjuler produkter fra søgning).
 *   2. Efter GRACE_DAYS: fuld oprydning inkl. trash af WC-produkter.
 */
class PF_Program_Monitor {

    const GRACE_DAYS = 7;

    /**
     * Sammenligner pf_feeds (Partner-ads kilder) med den friske approved-liste.
     * Markerer manglende programmer, fjerner markering fra programmer der er
     * kommet tilbage. Kald KUN denne fra et sted hvor $approved er bekræftet
     * non-tom — ellers kan en API-fejl flagge alt.
     */
    public static function mark_missing_programs(array $approved): void {
        if (empty($approved)) {
            return;
        }

        $approved_ids = array_filter(array_column($approved, 'id'));
        if (empty($approved_ids)) {
            return;
        }
        $approved_ids = array_flip($approved_ids); // O(1) lookup

        $feeds = get_option('pf_feeds', []);
        if (empty($feeds)) {
            return;
        }

        $changed = false;
        foreach ($feeds as $i => $feed) {
            // Kun feeds fra Partner-ads med kendt program_id
            if (($feed['source'] ?? '') !== 'partnerads') {
                continue;
            }
            $program_id = $feed['program_id'] ?? '';
            if (empty($program_id)) {
                continue;
            }

            $is_approved = isset($approved_ids[$program_id]);
            $has_flag = !empty($feed['missing_since']);

            if (!$is_approved && !$has_flag) {
                // Nyt missing program — flag og ryd cache
                $feeds[$i]['missing_since'] = current_time('mysql');
                $changed = true;

                if (!empty($feed['url'])) {
                    PF_Feed_Cleanup::cleanup_cache_only($feed['url']);
                }

                error_log("ProductFeed Monitor: program $program_id ({$feed['name']}) markeret som missing");
            } elseif ($is_approved && $has_flag) {
                // Programmet er kommet tilbage — fjern flag
                unset($feeds[$i]['missing_since']);
                $changed = true;

                error_log("ProductFeed Monitor: program $program_id ({$feed['name']}) er recovered — flag fjernet");
            }
        }

        if ($changed) {
            update_option('pf_feeds', array_values($feeds));
        }
    }

    /**
     * Fuld oprydning af programmer der har været missing længere end grace.
     * Hookes til pf_weekly_feed_sync med priority 5 (kører før selve sync'en).
     */
    public static function cleanup_long_missing(): array {
        $feeds = get_option('pf_feeds', []);
        if (empty($feeds)) {
            return ['cleaned' => 0];
        }

        $cutoff = strtotime('-' . self::GRACE_DAYS . ' days', current_time('timestamp'));
        if (!$cutoff) {
            return ['cleaned' => 0];
        }

        $cleaned = 0;
        $total_cache = 0;
        $total_trashed = 0;

        // Tag en kopi — cleanup_full muterer pf_feeds undervejs
        $to_clean = [];
        foreach ($feeds as $feed) {
            if (empty($feed['missing_since']) || empty($feed['url'])) {
                continue;
            }
            $missing_ts = strtotime($feed['missing_since']);
            if ($missing_ts && $missing_ts <= $cutoff) {
                $to_clean[] = $feed;
            }
        }

        foreach ($to_clean as $feed) {
            $result = PF_Feed_Cleanup::cleanup_full($feed['url']);
            $cleaned++;
            $total_cache += $result['cache_deleted'];
            $total_trashed += $result['wc_trashed'];
        }

        if ($cleaned > 0) {
            error_log("ProductFeed Monitor: grace-cleanup kørt — $cleaned feeds renset, $total_cache cache-rækker, $total_trashed WC-produkter trashet");
        }

        return [
            'cleaned'       => $cleaned,
            'cache_deleted' => $total_cache,
            'wc_trashed'    => $total_trashed,
        ];
    }

    /**
     * Hjælper: hvor mange dage er der tilbage af grace-perioden for et feed?
     * Bruges af UI til at vise nedtælling. Returnerer null hvis feed ikke er flagget.
     */
    public static function days_until_cleanup(array $feed): ?int {
        if (empty($feed['missing_since'])) {
            return null;
        }
        $missing_ts = strtotime($feed['missing_since']);
        if (!$missing_ts) {
            return null;
        }
        $cleanup_ts = $missing_ts + (self::GRACE_DAYS * DAY_IN_SECONDS);
        $remaining = $cleanup_ts - current_time('timestamp');
        return max(0, (int) ceil($remaining / DAY_IN_SECONDS));
    }
}
