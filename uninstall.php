<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

function clickably_uninstall_single_site() {
    global $wpdb;

    $clickably_site_id   = get_option('clickably_site_id');
    $clickably_raw_token = (string) get_option('clickably_api_token', '');
    $clickably_token     = $clickably_raw_token;

    if (strpos($clickably_raw_token, 'clb_enc_v1:') === 0) {
        $clickably_token = '';
        if (function_exists('openssl_decrypt')) {
            $clickably_decoded = base64_decode(substr($clickably_raw_token, 11), true);
            if ($clickably_decoded !== false && strlen($clickably_decoded) >= 64) {
                $clickably_salt    = function_exists('wp_salt') ? (string) wp_salt('auth') : (defined('AUTH_KEY') ? (string) AUTH_KEY : 'clickably-fallback');
                $clickably_enc_key = hash_hmac('sha256', 'clickably_enc_v1', $clickably_salt, true);
                $clickably_mac_key = hash_hmac('sha256', 'clickably_mac_v1', $clickably_salt, true);
                $clickably_iv      = substr($clickably_decoded, 0, 16);
                $clickably_mac     = substr($clickably_decoded, -32);
                $clickably_ct      = substr($clickably_decoded, 16, -32);
                if (hash_equals(hash_hmac('sha256', $clickably_iv . $clickably_ct, $clickably_mac_key, true), $clickably_mac)) {
                    $clickably_plain = openssl_decrypt($clickably_ct, 'AES-256-CBC', $clickably_enc_key, OPENSSL_RAW_DATA, $clickably_iv);
                    if ($clickably_plain !== false) {
                        $clickably_token = (string) $clickably_plain;
                    }
                }
            }
        }
    }

    if ($clickably_site_id && $clickably_token !== '') {
        wp_remote_request('https://api.clickably.org/v1/sites/me', [
            'method'      => 'DELETE',
            'timeout'     => 10,
            'redirection' => 0,
            'sslverify'   => true,
            'headers'     => [
                'x-site-id'     => $clickably_site_id,
                'authorization' => 'Bearer ' . $clickably_token,
            ],
        ]);
    }

    delete_option('clickably_site_id');
    delete_option('clickably_api_token');
    delete_option('clickably_cards_only');
    delete_option('clickably_connect_lock');
    delete_option('clickably_checkout_lock');
    delete_transient('clickably_slots_cache_v1');

    if (function_exists('wp_unschedule_hook')) {
        wp_unschedule_hook('clickably_sync_active_slots');
    } else {
        wp_clear_scheduled_hook('clickably_sync_active_slots');
    }

    delete_post_meta_by_key('_clickably_mab_slot');
    delete_post_meta_by_key('_clickably_v1_id');
    delete_post_meta_by_key('_clickably_v2_id');
    delete_post_meta_by_key('_clickably_locked_winner');

    if (isset($wpdb) && is_object($wpdb) && !empty($wpdb->options)) {
        $clickably_patterns = [
            '_transient_clickably_dom_chl_%',
            '_transient_timeout_clickably_dom_chl_%',
            '_transient_clickably_rl_%',
            '_transient_timeout_clickably_rl_%',
        ];
        foreach ($clickably_patterns as $clickably_pattern) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off transient cleanup on plugin uninstall.
            $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $clickably_pattern));
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }
}

if (is_multisite() && function_exists('get_sites')) {
    $clickably_blog_ids = get_sites(['fields' => 'ids', 'number' => 0]);
    foreach ($clickably_blog_ids as $clickably_blog_id) {
        switch_to_blog((int) $clickably_blog_id);
        clickably_uninstall_single_site();
        restore_current_blog();
    }
} else {
    clickably_uninstall_single_site();
}
