<?php
/**
 * Plugin Name: Clickably – AI Featured Image & Cover Optimizer
 * Description: Rank and optimize featured images, post thumbnails & cover photos inside the Block Editor to pick your strongest visual before publishing.
 * Version: 2.2.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Author: Clickably
 * Author URI: https://clickably.org/
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: clickably-ai-featured-image-optimizer
 */

if (!defined('ABSPATH')) {
    exit;
}

define('CLICKABLY_VERSION', '2.2.0');
define('CLICKABLY_API_BASE', 'https://api.clickably.org');
define('CLICKABLY_OPT_SITE_ID', 'clickably_site_id');
define('CLICKABLY_OPT_TOKEN', 'clickably_api_token');
define('CLICKABLY_OPT_CARDS_ONLY', 'clickably_cards_only');
define('CLICKABLY_TRANSIENT_SLOTS', 'clickably_slots_cache_v1');

class Clickably_Plugin {
    /** @var array|null */
    private $active_slots_by_post = null;

    /** @var array|null */
    private $active_slots_by_att = null;

    /** @var array<int, bool> */
    private $ambiguous_att_ids = [];

    /** @var bool */
    private $frontend_config_printed = false;

    /** @var int */
    private $post_template_depth = 0;

    /** @var bool */
    private $in_singular_content = false;

    /** @var array<string, int> */
    private $slot_post_cache = [];

    /** @var string|null */
    private $cached_api_token = null;

    /** @var bool */
    private $resolving_v2_media = false;

    /** @var array<string, array|null> */
    private $v2_media_cache = [];

    public function __construct() {
        // Core, Meta & Background Sync Cron registration
        add_action('init', [$this, 'register_meta_fields']);
        add_action('init', [$this, 'ensure_sync_cron']);
        add_filter('cron_schedules', [$this, 'register_cron_schedules']);
        add_action('clickably_sync_active_slots', [$this, 'sync_active_slots_cron']);
        add_action('rest_api_init', [$this, 'register_rest_routes']);

        // Admin UI & Gutenberg editor.PostFeaturedImage integration
        add_action('admin_init', [$this, 'add_privacy_policy_content']);
        add_action('admin_menu', [$this, 'add_admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_block_editor_assets']);

        // Admin AJAX endpoints
        add_action('wp_ajax_clickably_connect', [$this, 'ajax_connect']);
        add_action('wp_ajax_clickably_disconnect', [$this, 'ajax_disconnect']);
        add_action('wp_ajax_clickably_billing_checkout', [$this, 'ajax_billing_checkout']);
        add_action('wp_ajax_clickably_billing_checkout_status', [$this, 'ajax_billing_checkout_status']);
        add_action('wp_ajax_clickably_billing_portal', [$this, 'ajax_billing_portal']);
        add_action('wp_ajax_clickably_rank_media', [$this, 'ajax_rank_media']);
        add_action('wp_ajax_clickably_start_mab', [$this, 'ajax_start_mab']);
        add_action('wp_ajax_clickably_stop_mab', [$this, 'ajax_stop_mab']);
        add_action('wp_ajax_clickably_list_media', [$this, 'ajax_list_media']);
        add_action('wp_ajax_clickably_upload_media', [$this, 'ajax_upload_media']);

        // Frontend MAB tagging & script (also covers AJAX Load More; never touches in-post body images)
        if (!is_admin() || wp_doing_ajax()) {
            add_action('wp_enqueue_scripts', [$this, 'enqueue_frontend_assets']);
            add_filter('render_block_data', [$this, 'track_post_template_enter'], 10, 1);
            add_filter('render_block_core/post-template', [$this, 'track_post_template_exit'], 10, 1);
            add_filter('the_content', [$this, 'mark_content_start'], 1);
            add_filter('the_content', [$this, 'mark_content_end'], 999);
            add_filter('wp_get_attachment_image_attributes', [$this, 'tag_attachment_image_attributes'], 20, 3);
            add_filter('post_thumbnail_html', [$this, 'tag_post_thumbnail_html'], 20, 5);
            add_filter('render_block_core/post-featured-image', [$this, 'tag_featured_image_block'], 20, 2);
        }

        // Legacy shortcode compatibility
        add_shortcode('clickably_ab', [$this, 'render_mab_shortcode']);
    }

    public static function on_deactivate() {
        wp_clear_scheduled_hook('clickably_sync_active_slots');
    }

    public function register_cron_schedules($schedules) {
        if (!isset($schedules['clickably_15min'])) {
            $schedules['clickably_15min'] = [
                'interval' => 900,
                'display'  => esc_html__('Every 15 Minutes (Clickably)', 'clickably-ai-featured-image-optimizer'),
            ];
        }
        return $schedules;
    }

    public function ensure_sync_cron() {
        if (!$this->is_connected()) {
            return;
        }
        if (!wp_next_scheduled('clickably_sync_active_slots')) {
            wp_schedule_event(time() + 900, 'clickably_15min', 'clickably_sync_active_slots');
        }
    }

    public function sync_active_slots_cron() {
        if (!$this->is_connected()) {
            wp_clear_scheduled_hook('clickably_sync_active_slots');
            return;
        }
        delete_transient(CLICKABLY_TRANSIENT_SLOTS);
        $this->active_slots_by_post = null;
        $this->active_slots_by_att  = null;
        $this->ambiguous_att_ids    = [];
        $this->load_active_slots();
    }

    public function register_meta_fields() {
        $auth_cb = function ($allowed, $meta_key, $object_id) {
            return $object_id ? current_user_can('edit_post', $object_id) : current_user_can('edit_posts');
        };
        register_post_meta('', '_clickably_mab_slot', [
            'show_in_rest'      => true,
            'single'            => true,
            'type'              => 'string',
            'sanitize_callback' => [$this, 'sanitize_slot_meta'],
            'auth_callback'     => $auth_cb,
        ]);
        register_post_meta('', '_clickably_v1_id', [
            'show_in_rest'      => true,
            'single'            => true,
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'auth_callback'     => $auth_cb,
        ]);
        register_post_meta('', '_clickably_v2_id', [
            'show_in_rest'      => true,
            'single'            => true,
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'auth_callback'     => $auth_cb,
        ]);
        register_post_meta('', '_clickably_locked_winner', [
            'show_in_rest'      => true,
            'single'            => true,
            'type'              => 'string',
            'sanitize_callback' => [$this, 'sanitize_winner_meta'],
            'auth_callback'     => $auth_cb,
        ]);
    }

    public function sanitize_slot_meta($value) {
        $clean = sanitize_text_field((string) $value);
        return $this->is_valid_slot_id($clean) ? $clean : '';
    }

    public function sanitize_winner_meta($value) {
        $clean = sanitize_key((string) $value);
        return in_array($clean, ['v1', 'v2'], true) ? $clean : '';
    }

    public function add_privacy_policy_content() {
        if (!function_exists('wp_add_privacy_policy_content')) {
            return;
        }
        $content = '<p>' . esc_html__(
            'When explicitly connected by a site administrator, the Clickably – AI Featured Image & Cover Optimizer plugin communicates with the Clickably service (https://clickably.org/) and its API (https://api.clickably.org) to rank candidate cover images and measure anonymous card performance.',
            'clickably-ai-featured-image-optimizer'
        ) . '</p>'
            . '<p>' . esc_html__(
                'Clickably does not collect, log, or store visitor IP addresses, cookies, or personal identifiers. A temporary non-personal browser localStorage entry (clb_slot_*, 7-day expiry) keeps the displayed cover consistent during a visit. Privacy Policy: https://clickably.org/privacy',
                'clickably-ai-featured-image-optimizer'
            ) . '</p>';
        wp_add_privacy_policy_content('Clickably – AI Featured Image & Cover Optimizer', wp_kses_post($content));
    }

    public function add_admin_menu() {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none">'
            . '<path d="M12 2.2V5.3M6.9 4.3L9.1 6.5M4.6 9.4H7.7M17.1 4.3L14.9 6.5" stroke="#ffffff" stroke-width="1.9" stroke-linecap="round"/>'
            . '<circle cx="17.8" cy="3.6" r="1.7" fill="#ffffff"/>'
            . '<path d="M10.2 8.2L19.6 15.1L15.1 16.3L17.4 20.8L15.1 22L12.8 17.5L9.8 20.5V8.2Z" fill="#ffffff"/>'
            . '</svg>';
        $icon_url = 'data:image/svg+xml;base64,' . base64_encode($svg);

        add_menu_page(
            'Clickably',
            'Clickably',
            'manage_options',
            'clickably',
            [$this, 'render_settings_page'],
            $icon_url,
            26
        );
    }

    public function enqueue_admin_assets($hook) {
        if ($hook !== 'toplevel_page_clickably' || !current_user_can('manage_options')) {
            return;
        }
        $admin_css = '
            .clb-wrap { margin: 0 0 -40px -20px; background: #E5E5E2; min-height: calc(100vh - 32px); padding: 18px 24px 48px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; color: #111111; }
            .clb-wrap * { box-sizing: border-box; border-radius: 0 !important; }
            .clb-shell { width: 100%; max-width: none; margin: 0; }
            .clb-auth-row { display: flex; align-items: center; justify-content: space-between; margin-bottom: 10px; gap: 12px; padding: 0 2px; }
            .clb-crumb { font-family: monospace; font-size: 11px; color: #52525B; text-transform: uppercase; letter-spacing: 0.05em; }
            .clb-sysstat { display: inline-flex; align-items: center; gap: 7px; font-family: monospace; font-size: 11px; color: #111111; font-weight: 600; letter-spacing: 0.03em; }
            .clb-dot { width: 7px; height: 7px; border-radius: 50% !important; display: inline-block; }
            .clb-dot.on { background: #16A34A; }
            .clb-dot.off { background: #D97706; }
            .clb-device { background: #FCFCFB; border: 2px solid #111111; }
            .clb-pipe { display: flex; align-items: stretch; background: #F2F1ED; }
            .clb-step { flex: 1; display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 24px; border: none; border-right: 1px solid #111111; border-bottom: 1px solid #111111; background: #F2F1ED; cursor: pointer; text-align: left; color: #52525B; }
            .clb-step.clb-step-compact { flex: 0 0 auto; gap: 12px; padding: 12px 18px; }
            .clb-step:last-child { border-right: none; }
            .clb-step.active { background: #FCFCFB; color: #111111; border-bottom: none; font-weight: 600; }
            .clb-step:hover:not(.active) { background: #E8E7E2; color: #111111; }
            .clb-badge { font-family: monospace; font-size: 11px; font-weight: 600; padding: 2px 8px; background: #E4E4E7; color: #111111; border: none; white-space: nowrap; }
            .clb-panel { display: none; background: #FCFCFB; }
            .clb-panel.active { display: block; }
            .clb-panel-top { padding: 20px 24px 0; }
            .clb-panel-body { padding: 20px 24px 24px; }
            .clb-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 10px; }
            .clb-title { font-size: 18px; font-weight: 700; color: #111111; letter-spacing: -0.02em; }
            .clb-head-metrics { display: inline-flex; align-items: center; gap: 10px; font-family: monospace; font-size: 12px; color: #111111; }
            .clb-tabs-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 12px; padding: 0 24px; border-bottom: 1px solid #111111; }
            .clb-tabs { display: flex; gap: 20px; }
            .clb-tab { font-size: 13px; font-weight: 500; padding: 8px 0; border: none; border-bottom: 2px solid transparent; margin-bottom: -1px; background: transparent; color: #52525B; cursor: pointer; }
            .clb-tab.active { color: #111111; font-weight: 700; border-bottom: 2px solid #111111; }
            .clb-sync { font-family: monospace; font-size: 10.5px; color: #71717A; letter-spacing: 0.04em; }
            .clb-table-wrap { border: none; background: #FCFCFB; overflow-x: auto; }
            .clb-table { width: 100%; border-collapse: collapse; }
            .clb-table th { text-align: left; font-size: 11px; font-weight: 600; color: #52525B; padding: 10px 16px; border-bottom: 1px solid #111111; border-right: 1px solid #E4E4E7; background: #F2F1ED; white-space: nowrap; text-transform: uppercase; letter-spacing: 0.04em; font-family: monospace; }
            .clb-table th:first-child, .clb-table td:first-child { padding-left: 24px; }
            .clb-table th:last-child, .clb-table td:last-child { padding-right: 24px; border-right: none; }
            .clb-table th.clb-right { text-align: right; }
            .clb-table td { padding: 12px 16px; border-bottom: none; border-right: 1px solid #E4E4E7; vertical-align: middle; color: #111111; }
            .clb-detail + .clb-row td, .clb-detail.open td { border-top: 1px solid #E4E4E7; }
            .clb-row { transition: background-color 0.12s ease; }
            .clb-row:hover { background-color: #F4F4F5; }
            .clb-row.locked td:first-child { box-shadow: inset 3px 0 0 #16A34A; }
            .clb-row.running td:first-child { box-shadow: inset 3px 0 0 #D97706; }
            .clb-post-title { font-size: 14px; font-weight: 700; color: #111111; display: block; margin-bottom: 3px; }
            .clb-post-meta { font-family: monospace; font-size: 11px; color: #52525B; letter-spacing: 0.02em; }
            .clb-cover-cell { display: inline-flex; align-items: center; gap: 12px; }
            .clb-thumb { position: relative; width: 64px; height: 36px; border: 1px solid #D4D4D8; background: #F2F1ED; overflow: hidden; display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; }
            .clb-thumb img { width: 100%; height: 100%; object-fit: contain; display: block; }
            .clb-thumb.winner { border: 2px solid #16A34A; }
            .clb-duel-td { padding: 0 !important; }
            .clb-duel-row { display: flex; align-items: stretch; width: 100%; min-width: 380px; }
            .clb-duel-half { display: flex; align-items: center; padding: 12px 16px; min-width: 156px; transition: flex-grow 0.25s ease; }
            .clb-duel-half.c1 { border-right: 2px solid #D4D4D8; }
            .clb-share-tag { font-family: monospace; font-size: 10px; font-weight: 600; color: #71717A; margin-left: 6px; }
            .clb-slot-ratio { font-family: monospace; font-size: 9px; color: #A1A1AA; }
            .clb-slot-tag { position: absolute; bottom: 0; right: 0; background: #111111; color: #FFFFFF; font-family: monospace; font-size: 8.5px; line-height: 1.2; padding: 0 3px; }
            .clb-metrics-stack { display: flex; flex-direction: column; line-height: 1.3; }
            .clb-ctr { font-family: monospace; font-size: 12.5px; font-weight: 700; color: #111111; }
            .clb-imp { font-family: monospace; font-size: 11px; color: #52525B; }
            .clb-actions-cell { display: inline-flex; align-items: center; justify-content: flex-end; gap: 8px; }
            .clb-pill { font-family: monospace; font-size: 11px; font-weight: 600; padding: 3px 8px; border: none; display: inline-block; white-space: nowrap; }
            .clb-pill.locked { color: #166534; background: #F0FDF4; }
            .clb-pill.running { color: #B45309; background: #FFFBEB; }
            .clb-act-btn { font-family: monospace; font-size: 11px; font-weight: 600; padding: 4px 9px; border: 1px solid #D4D4D8; background: #FCFCFB; color: #111111; cursor: pointer; text-decoration: none; }
            .clb-act-btn:hover { border-color: #111111; background: #F2F1ED; }
            .clb-act-btn.lock { background: #111111; color: #FFFFFF; border-color: #111111; }
            .clb-act-btn.lock:hover { background: #27272A; }
            .clb-detail { display: none; background: #F2F1ED; }
            .clb-detail.open { display: table-row; }
            .clb-detail-box { padding: 10px 14px; box-shadow: inset 3px 0 0 #111111; display: flex; justify-content: space-between; align-items: center; gap: 12px; font-size: 12.5px; }
            .clb-btn { padding: 9px 16px; font-size: 13px; font-weight: 600; cursor: pointer; border: 1px solid #111111; background: #09090B; color: #FFFFFF; text-decoration: none; display: inline-block; }
            .clb-btn:hover { background: #27272A; color: #FFFFFF; }
            .clb-btn-sec { padding: 7px 13px; font-size: 12.5px; font-weight: 500; cursor: pointer; border: 1px solid #111111; background: #FCFCFB; color: #111111; text-decoration: none; display: inline-block; }
            .clb-btn-sec:hover { background: #E8E7E2; color: #111111; }
        ';
        wp_register_style('clickably-admin', false, [], CLICKABLY_VERSION);
        wp_enqueue_style('clickably-admin');
        wp_add_inline_style('clickably-admin', $admin_css);

        wp_enqueue_script('jquery');
        wp_register_script('clickably-admin', false, ['jquery'], CLICKABLY_VERSION, true);
        wp_enqueue_script('clickably-admin');
        $admin_cfg = wp_json_encode([
            'ajaxUrl'           => admin_url('admin-ajax.php'),
            'nonce'             => wp_create_nonce('clickably_admin_nonce'),
            'consentRequired'   => esc_html__('Please check the consent box first.', 'clickably-ai-featured-image-optimizer'),
            'connecting'        => esc_html__('Connecting...', 'clickably-ai-featured-image-optimizer'),
            'connectError'      => esc_html__('Connection error', 'clickably-ai-featured-image-optimizer'),
            'connectLabel'      => esc_html__('One-Click Connect & Start', 'clickably-ai-featured-image-optimizer'),
            'disconnectConfirm' => esc_html__('Disconnect this site from Clickably and stop sending external requests?', 'clickably-ai-featured-image-optimizer'),
            'disconnectProConfirm' => esc_html__('You have an active Pro subscription. To stop recurring billing, cancel via Manage Subscription first. Disconnect this site anyway?', 'clickably-ai-featured-image-optimizer'),
            'disconnecting'     => esc_html__('Disconnecting...', 'clickably-ai-featured-image-optimizer'),
            'disconnectError'   => esc_html__('Could not disconnect site.', 'clickably-ai-featured-image-optimizer'),
            'disconnectLabel'   => esc_html__('Disconnect Site', 'clickably-ai-featured-image-optimizer'),
            'upgradeLoading'    => esc_html__('Opening checkout...', 'clickably-ai-featured-image-optimizer'),
            'upgradeLabel'      => esc_html__('Upgrade to Pro', 'clickably-ai-featured-image-optimizer'),
            'upgradeError'      => esc_html__('Could not start checkout. Please try again.', 'clickably-ai-featured-image-optimizer'),
            'portalLoading'     => esc_html__('Opening billing portal...', 'clickably-ai-featured-image-optimizer'),
            'portalLabel'       => esc_html__('Manage Subscription', 'clickably-ai-featured-image-optimizer'),
            'portalError'       => esc_html__('Could not open billing portal. Please try again.', 'clickably-ai-featured-image-optimizer'),
            'checkoutVerifyTimeout' => esc_html__('Subscription sync is still pending. Please click Refresh Status in a few seconds.', 'clickably-ai-featured-image-optimizer'),
            'siteId'            => (string) get_option(CLICKABLY_OPT_SITE_ID, ''),
        ]) ?: '{}';
        $admin_js = 'jQuery(function($){'
            . 'var clbCfg=' . $admin_cfg . ';'
            . '$(".clb-step").on("click",function(){'
            . 'var tab=$(this).data("tab");'
            . '$(".clb-step").removeClass("active");'
            . '$(this).addClass("active");'
            . '$(".clb-panel").removeClass("active");'
            . '$("#clb-tab-"+tab).addClass("active");'
            . '});'
            . '$(".clb-tab").on("click",function(){'
            . 'var f=$(this).data("filter");'
            . '$(".clb-tab").removeClass("active");'
            . '$(this).addClass("active");'
            . '$(".clb-row").each(function(){'
            . 'var st=$(this).data("status");'
            . 'var detId=$(this).data("target");'
            . 'var show=(f==="all"||st===f);'
            . '$(this).toggle(show);'
            . 'if(!show)$("#"+detId).removeClass("open");'
            . '});'
            . '});'
            . '$(".clb-inspect-btn").on("click",function(e){'
            . 'e.stopPropagation();'
            . '$("#"+$(this).data("target")).toggleClass("open");'
            . '});'
            . '$("#clickably-connect-btn").on("click",function(){'
            . 'if(!$("#clickably-consent").is(":checked")){'
            . '$("#clickably-connect-msg").text(clbCfg.consentRequired);'
            . 'return;'
            . '}'
            . 'var $btn=$(this).prop("disabled",true).text(clbCfg.connecting);'
            . '$.post(clbCfg.ajaxUrl,{action:"clickably_connect",nonce:clbCfg.nonce,consent:"1"},function(res){'
            . 'if(res&&res.success){location.reload();}'
            . 'else{$("#clickably-connect-msg").text((res&&res.data)||clbCfg.connectError);$btn.prop("disabled",false).text(clbCfg.connectLabel);}'
            . '}).fail(function(){'
            . '$("#clickably-connect-msg").text(clbCfg.connectError);$btn.prop("disabled",false).text(clbCfg.connectLabel);'
            . '});'
            . '});'
            . '$("#clickably-disconnect-btn").on("click",function(){'
            . 'var isProActive=$(this).attr("data-pro-active")==="1";'
            . 'if(!window.confirm(isProActive?clbCfg.disconnectProConfirm:clbCfg.disconnectConfirm)){return;}'
            . 'var $btn=$(this).prop("disabled",true).text(clbCfg.disconnecting);'
            . '$("#clickably-disconnect-msg").text("");'
            . '$.post(clbCfg.ajaxUrl,{action:"clickably_disconnect",nonce:clbCfg.nonce},function(res){'
            . 'if(res&&res.success){location.reload();}'
            . 'else{$("#clickably-disconnect-msg").text((res&&res.data)||clbCfg.disconnectError);$btn.prop("disabled",false).text(clbCfg.disconnectLabel);}'
            . '}).fail(function(){'
            . '$("#clickably-disconnect-msg").text(clbCfg.disconnectError);$btn.prop("disabled",false).text(clbCfg.disconnectLabel);'
            . '});'
            . '});'
            . 'function isPolarUrl(u){if(typeof u!=="string"||u.length>2048||/[\\x00-\\x20\\x7f\\\\]/.test(u))return false;try{var x=new URL(u);return x.protocol==="https:"&&!x.username&&!x.password&&(!x.port||x.port==="443")&&(x.hostname==="polar.sh"||x.hostname.slice(-9)===".polar.sh");}catch(e){return false;}}'
            . 'function getBillingReqId(plan,clear){var k="clb_billing_req_"+(clbCfg.siteId||"site")+"_"+plan;if(clear){try{window.sessionStorage.removeItem(k);}catch(e){}return "";}var id="";try{id=window.sessionStorage.getItem(k)||"";}catch(e){}if(!id){if(window.crypto&&typeof window.crypto.randomUUID==="function"){id=window.crypto.randomUUID();}else if(window.crypto&&typeof window.crypto.getRandomValues==="function"){var b=new Uint8Array(16);window.crypto.getRandomValues(b);id=Array.prototype.map.call(b,function(n){return ("0"+n.toString(16)).slice(-2);}).join("");}else{id="clb_"+Date.now()+"_"+Math.random().toString(36).slice(2,12);}try{window.sessionStorage.setItem(k,id);}catch(e){}}return id;}'
            . 'var clbCheckoutBusy=false;'
            . '$("#clickably-upgrade-btn").on("click",function(){'
            . 'if(clbCheckoutBusy){return;}'
            . 'clbCheckoutBusy=true;'
            . 'var $btn=$(this).prop("disabled",true).text(clbCfg.upgradeLoading);'
            . '$("#clickably-billing-msg").text("");'
            . 'var reqId=getBillingReqId("pro",false);'
            . '$.post(clbCfg.ajaxUrl,{action:"clickably_billing_checkout",nonce:clbCfg.nonce,plan:"pro",request_id:reqId},function(res){'
            . 'clbCheckoutBusy=false;'
            . 'if(res&&res.success&&res.data&&isPolarUrl(res.data.checkout_url)){'
            . 'getBillingReqId("pro",true);'
            . 'window.open(res.data.checkout_url,"_blank","noopener,noreferrer");'
            . '$btn.prop("disabled",false).text(clbCfg.upgradeLabel);'
            . '}else{if(res&&!res.success){getBillingReqId("pro",true);}$("#clickably-billing-msg").text((res&&res.data)||clbCfg.upgradeError);$btn.prop("disabled",false).text(clbCfg.upgradeLabel);}'
            . '}).fail(function(){'
            . 'clbCheckoutBusy=false;'
            . '$("#clickably-billing-msg").text(clbCfg.upgradeError);$btn.prop("disabled",false).text(clbCfg.upgradeLabel);'
            . '});'
            . '});'
            . '$("#clickably-portal-btn").on("click",function(){'
            . 'var $btn=$(this).prop("disabled",true).text(clbCfg.portalLoading);'
            . '$("#clickably-billing-msg").text("");'
            . '$.post(clbCfg.ajaxUrl,{action:"clickably_billing_portal",nonce:clbCfg.nonce},function(res){'
            . 'if(res&&res.success&&res.data&&isPolarUrl(res.data.portal_url)){'
            . 'window.open(res.data.portal_url,"_blank","noopener,noreferrer");'
            . '$btn.prop("disabled",false).text(clbCfg.portalLabel);'
            . '}else{$("#clickably-billing-msg").text((res&&res.data)||clbCfg.portalError);$btn.prop("disabled",false).text(clbCfg.portalLabel);}'
            . '}).fail(function(){'
            . '$("#clickably-billing-msg").text(clbCfg.portalError);$btn.prop("disabled",false).text(clbCfg.portalLabel);'
            . '});'
            . '});'
            . '(function(){'
            . 'try{var cur=new URL(window.location.href);var chg=false;if(cur.searchParams.has("checkout_id")){cur.searchParams.delete("checkout_id");chg=true;}if(cur.searchParams.has("clb_billing")){cur.searchParams.delete("clb_billing");chg=true;}if(chg){window.history.replaceState(window.history.state,"",cur.toString());}}catch(e){}'
            . 'var $sync=$("#clickably-checkout-sync");'
            . 'var cid=$sync.attr("data-checkout-id");'
            . 'if(!cid){return;}'
            . 'var tries=0;'
            . 'var poll=function(){'
            . 'tries++;'
            . '$.post(clbCfg.ajaxUrl,{action:"clickably_billing_checkout_status",nonce:clbCfg.nonce,checkout_id:cid},function(res){'
            . 'if(res&&res.success&&res.data&&res.data.confirmed){window.location.reload();return;}'
            . 'var st=(res&&res.success&&res.data&&res.data.status)||"";'
            . 'if(st==="expired"||st==="failed"){return;}'
            . 'if(res&&!res.success){$("#clickably-billing-msg").text(res.data||clbCfg.checkoutVerifyTimeout);return;}'
            . 'if(tries<10){window.setTimeout(poll,2000);}else{$("#clickably-billing-msg").text(clbCfg.checkoutVerifyTimeout);}'
            . '}).fail(function(){'
            . 'if(tries<10){window.setTimeout(poll,2000);}else{$("#clickably-billing-msg").text(clbCfg.checkoutVerifyTimeout);}'
            . '});'
            . '};'
            . 'poll();'
            . '})();'
            . '});';
        wp_add_inline_script('clickably-admin', $admin_js);
    }

    public function enqueue_block_editor_assets() {
        if (!current_user_can('edit_posts')) {
            return;
        }
        wp_enqueue_media();
        wp_enqueue_style(
            'clickably-editor',
            plugin_dir_url(__FILE__) . 'assets/editor.css',
            [],
            CLICKABLY_VERSION
        );
        wp_enqueue_script(
            'clickably-editor',
            plugin_dir_url(__FILE__) . 'assets/editor.js',
            ['wp-hooks', 'wp-element', 'wp-components', 'wp-data'],
            CLICKABLY_VERSION,
            true
        );
        $editor_cfg = [
            'connected'   => $this->is_connected(),
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'nonce'       => wp_create_nonce('clickably_nonce'),
            'settingsUrl' => admin_url('admin.php?page=clickably'),
            'logoUrl'     => plugin_dir_url(__FILE__) . 'assets/logo.png?v=' . rawurlencode(CLICKABLY_VERSION),
        ];
        wp_add_inline_script(
            'clickably-editor',
            'window.ClickablyEditor = ' . (wp_json_encode($editor_cfg) ?: '{}') . ';',
            'before'
        );
    }

    private function derive_token_keys() {
        $salt = function_exists('wp_salt') ? (string) wp_salt('auth') : (defined('AUTH_KEY') ? (string) AUTH_KEY : 'clickably-fallback');
        return [
            hash_hmac('sha256', 'clickably_enc_v1', $salt, true),
            hash_hmac('sha256', 'clickably_mac_v1', $salt, true),
        ];
    }

    private function encrypt_api_token($plaintext) {
        $plain = (string) $plaintext;
        if ($plain === '' || !function_exists('openssl_encrypt') || !function_exists('random_bytes')) {
            return $plain;
        }
        try {
            $iv = random_bytes(16);
        } catch (\Exception $e) {
            return $plain;
        }
        list($enc_key, $mac_key) = $this->derive_token_keys();
        $ciphertext = openssl_encrypt($plain, 'AES-256-CBC', $enc_key, OPENSSL_RAW_DATA, $iv);
        if ($ciphertext === false) {
            return $plain;
        }
        $mac = hash_hmac('sha256', $iv . $ciphertext, $mac_key, true);
        return 'clb_enc_v1:' . base64_encode($iv . $ciphertext . $mac);
    }

    private function decrypt_api_token($stored) {
        if (!is_string($stored) || $stored === '') {
            return '';
        }
        if (strpos($stored, 'clb_enc_v1:') !== 0) {
            return $stored;
        }
        if (!function_exists('openssl_decrypt')) {
            return '';
        }
        $raw = base64_decode(substr($stored, 11), true);
        if ($raw === false || strlen($raw) < 64) {
            return '';
        }
        $iv         = substr($raw, 0, 16);
        $mac        = substr($raw, -32);
        $ciphertext = substr($raw, 16, -32);
        list($enc_key, $mac_key) = $this->derive_token_keys();
        $expected = hash_hmac('sha256', $iv . $ciphertext, $mac_key, true);
        if (!hash_equals($expected, $mac)) {
            return '';
        }
        $plain = openssl_decrypt($ciphertext, 'AES-256-CBC', $enc_key, OPENSSL_RAW_DATA, $iv);
        return $plain === false ? '' : (string) $plain;
    }

    private function get_api_token() {
        if ($this->cached_api_token !== null) {
            return $this->cached_api_token;
        }
        $stored = (string) get_option(CLICKABLY_OPT_TOKEN, '');
        if ($stored === '') {
            $this->cached_api_token = '';
            return '';
        }
        if (strpos($stored, 'clb_enc_v1:') !== 0) {
            // Upgrade legacy plaintext token to Encrypt-then-MAC at rest seamlessly.
            $encrypted = $this->encrypt_api_token($stored);
            if ($encrypted !== $stored) {
                update_option(CLICKABLY_OPT_TOKEN, $encrypted, false);
            }
            $this->cached_api_token = $stored;
            return $stored;
        }
        $this->cached_api_token = $this->decrypt_api_token($stored);
        return $this->cached_api_token;
    }

    private function save_api_token($plaintext) {
        $clean = (string) $plaintext;
        $this->cached_api_token = $clean;
        update_option(CLICKABLY_OPT_TOKEN, $this->encrypt_api_token($clean), false);
    }

    private function is_connected() {
        return !empty(get_option(CLICKABLY_OPT_SITE_ID)) && $this->get_api_token() !== '';
    }

    private function is_cards_only_mode() {
        return get_option(CLICKABLY_OPT_CARDS_ONLY, '1') === '1';
    }

    private function api_request($method, $path, $args = []) {
        $url = CLICKABLY_API_BASE . $path;
        $defaults = [
            'method'              => strtoupper((string) $method),
            'timeout'             => 10,
            'redirection'         => 0,
            'sslverify'           => true,
            'limit_response_size' => 1048576,
        ];
        $merged = array_merge($defaults, $args);
        $merged['redirection'] = 0;
        $merged['sslverify']   = true;
        return wp_remote_request($url, $merged);
    }

    private function send_no_cache_headers() {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant.
        }
        nocache_headers();
        if (!headers_sent()) {
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
            header('Pragma: no-cache');
            header('X-Content-Type-Options: nosniff');
        }
    }

    private function get_dashboard_data() {
        $quota = [
            'plan'                            => 'free',
            'quota_pct'                       => 0.0,
            'quota_exceeded'                  => false,
            'subscription_status'             => '',
            'subscription_current_period_end' => 0,
            'has_billing_portal'              => false,
            'loaded'                          => false,
        ];
        $remote_by_slot = [];

        // Fetch live quota and all slot stats in a single HTTP request to avoid N+1 latency.
        if ($this->is_connected()) {
            $resp = $this->api_request('GET', '/v1/sites/me/slots', [
                'timeout' => 5,
                'headers' => [
                    'x-site-id'     => get_option(CLICKABLY_OPT_SITE_ID),
                    'authorization' => 'Bearer ' . $this->get_api_token(),
                ],
            ]);
            if (!is_wp_error($resp) && wp_remote_retrieve_response_code($resp) === 200) {
                $body = json_decode(wp_remote_retrieve_body($resp), true);
                if (is_array($body)) {
                    $quota['plan']                            = sanitize_key((string) ($body['plan'] ?? 'free'));
                    $quota['quota_pct']                       = min(100.0, max(0.0, floatval($body['quota_pct'] ?? 0)));
                    $quota['quota_exceeded']                  = !empty($body['quota_exceeded']);
                    $quota['subscription_status']             = sanitize_key((string) ($body['subscription_status'] ?? ''));
                    $quota['subscription_current_period_end'] = intval($body['subscription_current_period_end'] ?? 0);
                    $quota['has_billing_portal']              = !empty($body['has_billing_portal']);
                    $quota['loaded']                          = true;
                    if (!empty($body['slots']) && is_array($body['slots'])) {
                        foreach ($body['slots'] as $s) {
                            if (!empty($s['slot_id'])) {
                                $remote_by_slot[sanitize_text_field((string) $s['slot_id'])] = $s;
                            }
                        }
                    }
                }
            }
        }

        $post_ids = get_posts([
            'post_type'      => 'any',
            'post_status'    => ['publish', 'draft', 'pending', 'future', 'private'],
            'posts_per_page' => 50,
            'orderby'        => 'modified',
            'order'          => 'DESC',
            'meta_key'       => '_clickably_mab_slot', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded to 50 IDs for plugin dashboard.
            'meta_compare'   => '!=',
            'meta_value'     => '', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded to 50 IDs for plugin dashboard.
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        if (empty($post_ids)) {
            return ['tests' => [], 'quota' => $quota];
        }

        $items = [];
        foreach ($post_ids as $pid) {
            $pid     = intval($pid);
            $slot_id = sanitize_text_field((string) get_post_meta($pid, '_clickably_mab_slot', true));
            if ($slot_id === '') {
                continue;
            }
            $v1_id   = intval(get_post_meta($pid, '_clickably_v1_id', true));
            $v2_id   = intval(get_post_meta($pid, '_clickably_v2_id', true));
            $v1_url  = $v1_id ? (wp_get_attachment_image_url($v1_id, 'medium') ?: wp_get_attachment_url($v1_id)) : '';
            $v2_url  = $v2_id ? (wp_get_attachment_image_url($v2_id, 'medium') ?: wp_get_attachment_url($v2_id)) : '';

            $status   = 'running';
            $winner   = sanitize_text_field((string) get_post_meta($pid, '_clickably_locked_winner', true));
            $finished = ($winner === 'v1' || $winner === 'v2');
            if ($finished) {
                $status = 'locked';
            }

            $views_1  = 0;
            $clicks_1 = 0;
            $ctr_1    = 0.0;
            $views_2  = 0;
            $clicks_2 = 0;
            $ctr_2    = 0.0;
            $p1       = $finished ? ($winner === 'v1' ? 1.0 : 0.0) : 0.5;

            if (isset($remote_by_slot[$slot_id])) {
                $rs       = $remote_by_slot[$slot_id];
                $views_1  = intval($rs['views_1'] ?? 0);
                $clicks_1 = intval($rs['clicks_1'] ?? 0);
                $views_2  = intval($rs['views_2'] ?? 0);
                $clicks_2 = intval($rs['clicks_2'] ?? 0);
                $ctr_1    = $views_1 > 0 ? round(($clicks_1 / $views_1) * 100, 2) : 0.0;
                $ctr_2    = $views_2 > 0 ? round(($clicks_2 / $views_2) * 100, 2) : 0.0;
                if (isset($rs['p1'])) {
                    $p1 = max(0.0, min(1.0, floatval($rs['p1'])));
                }
                if (!empty($rs['finished'])) {
                    $finished = true;
                    $status   = 'locked';
                    $winner   = sanitize_text_field($rs['winner'] ?? 'v1');
                    $p1       = ($winner === 'v1') ? 1.0 : (($winner === 'v2') ? 0.0 : 0.5);
                }
            }

            $raw_title = trim((string) get_the_title($pid));
            $items[]   = [
                'post_id'   => $pid,
                'title'     => $raw_title !== '' ? $raw_title : ('Post #' . $pid),
                'edit_url'  => get_edit_post_link($pid, 'raw'),
                'slot_id'   => $slot_id,
                'v1_id'     => $v1_id,
                'v2_id'     => $v2_id,
                'v1_url'    => $v1_url,
                'v2_url'    => $v2_url,
                'views_1'   => $views_1,
                'clicks_1'  => $clicks_1,
                'ctr_1'     => $ctr_1,
                'views_2'   => $views_2,
                'clicks_2'  => $clicks_2,
                'ctr_2'     => $ctr_2,
                'p1'        => $p1,
                'status'    => $status,
                'finished'  => $finished,
                'winner'    => $winner,
            ];
        }
        return ['tests' => $items, 'quota' => $quota];
    }

    public function render_settings_page() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $billing_return    = isset($_GET['clb_billing']) && sanitize_key(wp_unslash($_GET['clb_billing'])) === 'return'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect return flag; verification happens via nonce-protected POST.
        $connected         = $this->is_connected();
        $valid_checkout_id = '';
        if ($billing_return) {
            if ($connected && isset($_GET['checkout_id'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Polar checkout return identifier passed to nonce-protected POST verifier.
                $ret_checkout_id = sanitize_text_field(wp_unslash($_GET['checkout_id'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Polar checkout return identifier passed to nonce-protected POST verifier.
                if (preg_match('/^[A-Za-z0-9_-]{8,128}$/', $ret_checkout_id) === 1) {
                    $valid_checkout_id = $ret_checkout_id;
                }
            }
        }
        $site_id    = get_option(CLICKABLY_OPT_SITE_ID, '');
        $dash_data  = $connected ? $this->get_dashboard_data() : [
            'tests' => [],
            'quota' => [
                'plan'                            => 'free',
                'quota_pct'                       => 0.0,
                'quota_exceeded'                  => false,
                'subscription_status'             => '',
                'subscription_current_period_end' => 0,
                'has_billing_portal'              => false,
                'loaded'                          => false,
            ],
        ];
        $tests      = $dash_data['tests'];
        $quota      = $dash_data['quota'];
        $q_plan     = !empty($quota['plan']) ? $quota['plan'] : 'free';
        $q_is_pro   = ($q_plan === 'pro');
        $q_pct      = min(100.0, max(0.0, round(floatval($quota['quota_pct'] ?? 0), 1)));
        $q_rem_pct  = max(0.0, round(100.0 - $q_pct, 1));
        $q_exceeded = !empty($quota['quota_exceeded']) || ($q_pct >= 100.0);
        $q_sub_stat = (string) ($quota['subscription_status'] ?? '');
        $q_sub_end  = intval($quota['subscription_current_period_end'] ?? 0);
        $q_portal   = !empty($quota['has_billing_portal']);
        $open_settings_tab = !$connected || $billing_return;
        $running_n  = 0;
        $locked_n   = 0;
        foreach ($tests as $t) {
            if ($t['status'] === 'locked') {
                $locked_n++;
            } else {
                $running_n++;
            }
        }
        ?>

        <div class="clb-wrap">
            <div class="clb-shell">
                <div class="clb-auth-row">
                    <span class="clb-crumb">WP Admin &rsaquo; Clickably</span>
                    <span class="clb-sysstat">
                        <span class="clb-dot <?php echo esc_attr($connected ? 'on' : 'off'); ?>"></span>
                        <?php if ($connected): ?>
                            <?php echo (int) $running_n; ?> ACTIVE &bull; <?php echo (int) $locked_n; ?> PICKED
                        <?php else: ?>
                            SYSTEM STANDBY &bull; NOT CONNECTED
                        <?php endif; ?>
                    </span>
                </div>

                <div class="clb-device">
                    <nav class="clb-pipe">
                        <?php if ($connected): ?>
                            <button type="button" class="clb-step <?php echo esc_attr(!$open_settings_tab ? 'active' : ''); ?>" data-tab="dash">
                                <div>
                                    <div style="font-size:13.5px;">Dashboard &amp; History</div>
                                    <div style="font-size:11px;opacity:.75;">Active post covers &amp; picked winners</div>
                                </div>
                                <span class="clb-badge"><?php echo (int) count($tests); ?></span>
                            </button>
                            <button type="button" class="clb-step clb-step-compact <?php echo esc_attr($open_settings_tab ? 'active' : ''); ?>" data-tab="settings">
                                <div style="font-size:13.5px;white-space:nowrap;">Connection &amp; Quota</div>
                                <span class="clb-badge"><?php echo esc_html($q_is_pro ? 'PRO' : 'FREE'); ?></span>
                            </button>
                        <?php else: ?>
                            <button type="button" class="clb-step active" data-tab="settings">
                                <div>
                                    <div style="font-size:13.5px;">Connect Clickably</div>
                                    <div style="font-size:11px;opacity:.75;">One-click zero-API-key activation</div>
                                </div>
                                <span class="clb-badge">OFFLINE</span>
                            </button>
                        <?php endif; ?>
                    </nav>

                    <?php if ($connected): ?>
                    <section class="clb-panel <?php echo esc_attr(!$open_settings_tab ? 'active' : ''); ?>" id="clb-tab-dash">
                        <div class="clb-panel-top">
                            <div class="clb-head">
                                <span class="clb-title">Cover Overview</span>
                            </div>
                        </div>

                        <div class="clb-tabs-row">
                            <div class="clb-tabs">
                                <button type="button" class="clb-tab active" data-filter="all">All (<?php echo (int) count($tests); ?>)</button>
                                <button type="button" class="clb-tab" data-filter="running">Active (<?php echo (int) $running_n; ?>)</button>
                                <button type="button" class="clb-tab" data-filter="locked">Picked (<?php echo (int) $locked_n; ?>)</button>
                            </div>
                            <span class="clb-sync">LAST SYNC: JUST NOW</span>
                        </div>

                        <?php if (empty($tests)): ?>
                            <div class="clb-panel-body">
                                <div style="padding:28px;text-align:center;background:#F2F1ED;border:1px solid #111111;">
                                    <p style="margin:0 0 8px;font-size:14px;"><strong>No active covers yet.</strong></p>
                                    <p style="margin:0 0 14px;color:#52525B;font-size:12.5px;">Open any Post in the Gutenberg editor and use <strong>Clickably • Cover Engine</strong> under <em>Set featured image</em>.</p>
                                    <a href="<?php echo esc_url(admin_url('edit.php')); ?>" class="clb-btn">Go to Posts</a>
                                </div>
                            </div>
                        <?php else: ?>
                            <div class="clb-table-wrap">
                                <table class="clb-table">
                                    <thead>
                                        <tr>
                                            <th>Post / Listing</th>
                                            <th><span style="display:flex;justify-content:space-between;align-items:center;"><span>Cover 01</span><span>Cover 02</span></span></th>
                                            <th class="clb-right">Status &amp; Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        <?php foreach ($tests as $t): ?>
                                            <tr class="clb-row <?php echo esc_attr($t['status']); ?>" data-status="<?php echo esc_attr($t['status']); ?>" data-target="clb-det-<?php echo (int) $t['post_id']; ?>">
                                                <td>
                                                    <span class="clb-post-title"><?php echo esc_html($t['title']); ?></span>
                                                    <span class="clb-post-meta">ID: <?php echo esc_html(str_pad((string) $t['post_id'], 4, '0', STR_PAD_LEFT)); ?> &nbsp;&bull;&nbsp; 2 COVERS</span>
                                                </td>
                                                <td class="clb-duel-td">
                                                    <?php
                                                    $p1_val = max(0.0, min(1.0, floatval($t['p1'])));
                                                    $p1_pct = (int) round($p1_val * 100);
                                                    $p2_pct = 100 - $p1_pct;
                                                    $w1     = (int) round(28 + ($p1_val * 44));
                                                    $w2     = 100 - $w1;
                                                    ?>
                                                    <div class="clb-duel-row">
                                                        <div class="clb-duel-half c1" style="flex: <?php echo esc_attr((string) $w1); ?> 1 0%;">
                                                            <span class="clb-cover-cell">
                                                                <span class="clb-thumb <?php echo esc_attr(($t['finished'] && $t['winner'] === 'v1') ? 'winner' : ''); ?>">
                                                                    <?php if ($t['v1_url']): ?>
                                                                        <img src="<?php echo esc_url($t['v1_url']); ?>" alt="Cover 01" />
                                                                    <?php else: ?>
                                                                        <span class="clb-slot-ratio">16:9</span>
                                                                    <?php endif; ?>
                                                                </span>
                                                                <span class="clb-metrics-stack">
                                                                    <span class="clb-ctr"><?php echo esc_html(number_format($t['ctr_1'], 2)); ?>% CTR<span class="clb-share-tag"><?php echo esc_html((string) $p1_pct); ?>%</span></span>
                                                                    <span class="clb-imp"><?php echo esc_html(number_format($t['views_1'])); ?> IMP</span>
                                                                </span>
                                                            </span>
                                                        </div>
                                                        <div class="clb-duel-half c2" style="flex: <?php echo esc_attr((string) $w2); ?> 1 0%;">
                                                            <span class="clb-cover-cell">
                                                                <span class="clb-thumb <?php echo esc_attr(($t['finished'] && $t['winner'] === 'v2') ? 'winner' : ''); ?>">
                                                                    <?php if ($t['v2_url']): ?>
                                                                        <img src="<?php echo esc_url($t['v2_url']); ?>" alt="Cover 02" />
                                                                    <?php else: ?>
                                                                        <span class="clb-slot-ratio">16:9</span>
                                                                    <?php endif; ?>
                                                                </span>
                                                                <span class="clb-metrics-stack">
                                                                    <span class="clb-ctr"><?php echo esc_html(number_format($t['ctr_2'], 2)); ?>% CTR<span class="clb-share-tag"><?php echo esc_html((string) $p2_pct); ?>%</span></span>
                                                                    <span class="clb-imp"><?php echo esc_html(number_format($t['views_2'])); ?> IMP</span>
                                                                </span>
                                                            </span>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td style="text-align:right;">
                                                    <span class="clb-actions-cell">
                                                        <?php if ($t['finished']): ?>
                                                            <span class="clb-pill locked">Picked</span>
                                                        <?php else: ?>
                                                            <span class="clb-pill running">Active</span>
                                                        <?php endif; ?>
                                                        <button type="button" class="clb-act-btn clb-inspect-btn" data-target="clb-det-<?php echo (int) $t['post_id']; ?>">Inspect</button>
                                                    </span>
                                                </td>
                                            </tr>
                                            <tr class="clb-detail" id="clb-det-<?php echo (int) $t['post_id']; ?>">
                                                <td colspan="3">
                                                    <div class="clb-detail-box">
                                                        <span>Slot: <code><?php echo esc_html($t['slot_id']); ?></code> &bull; Cover 01: <strong><?php echo (int) $t['clicks_1']; ?></strong>/<?php echo (int) $t['views_1']; ?> &bull; Cover 02: <strong><?php echo (int) $t['clicks_2']; ?></strong>/<?php echo (int) $t['views_2']; ?></span>
                                                        <a href="<?php echo esc_url($t['edit_url']); ?>" class="clb-btn-sec">Edit Post</a>
                                                    </div>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        <?php endif; ?>
                    </section>
                    <?php endif; ?>

                    <section class="clb-panel <?php echo esc_attr($open_settings_tab ? 'active' : ''); ?>" id="clb-tab-settings">
                        <div class="clb-panel-body">
                            <div class="clb-head" style="padding-bottom:10px;border-bottom:1px solid #D4D4D8;margin-bottom:16px;">
                                <span class="clb-title"><?php echo esc_html($connected ? 'Connection & Quota' : 'One-Click Activation'); ?></span>
                            </div>

                <?php if (!$connected): ?>
                    <p style="margin:0 0 14px;color:#52525B;">No email, password, or manual API key required. Connect your site and start ranking covers directly inside the Gutenberg Post sidebar.</p>
                    <label style="display:block;margin-bottom:16px;padding:12px;background:#F1F2F4;border-left:4px solid #18181B;">
                        <input type="checkbox" id="clickably-consent" />
                        I agree to the <a href="https://clickably.org/terms" target="_blank" rel="noopener noreferrer">Terms of Service</a> and <a href="https://clickably.org/privacy" target="_blank" rel="noopener noreferrer">Privacy Policy</a>, and consent to sending selected candidate covers to the Clickably API for ranking and anonymous CTR calibration.
                    </label>
                    <button type="button" class="clb-btn" id="clickably-connect-btn">One-Click Connect &amp; Start</button>
                    <p id="clickably-connect-msg" style="margin-top:10px;color:#8B1E1E;font-weight:600;"></p>
                <?php else: ?>
                    <p style="margin:0 0 16px;">
                        <strong style="color:#166534;">Connected</strong> &bull;
                        Plan: <strong><?php echo esc_html(strtoupper($q_plan)); ?></strong> &bull;
                        Site ID: <code><?php echo esc_html($site_id); ?></code>
                    </p>

                    <?php if ($billing_return): ?>
                        <div id="clickably-checkout-sync"<?php if (!$q_is_pro && $valid_checkout_id !== ''): ?> data-checkout-id="<?php echo esc_attr($valid_checkout_id); ?>"<?php endif; ?> style="margin:0 0 16px;padding:12px 14px;background:<?php echo esc_attr($q_is_pro ? '#F0FDF4' : '#FFFBEB'); ?>;border:1px solid <?php echo esc_attr($q_is_pro ? '#16A34A' : '#D97706'); ?>;max-width:560px;font-size:12.5px;">
                            <?php if ($q_is_pro): ?>
                                <strong style="color:#166534;"><?php esc_html_e('Pro plan is active.', 'clickably-ai-featured-image-optimizer'); ?></strong>
                                <?php esc_html_e('Your monthly capacity has been upgraded automatically.', 'clickably-ai-featured-image-optimizer'); ?>
                            <?php else: ?>
                                <strong style="color:#B45309;"><?php esc_html_e('Subscription sync in progress.', 'clickably-ai-featured-image-optimizer'); ?></strong>
                                <?php esc_html_e('If you just completed checkout, refresh this page in a few seconds.', 'clickably-ai-featured-image-optimizer'); ?>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div style="padding:16px;background:#F2F1ED;border:1px solid #111111;max-width:560px;">
                        <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:8px;gap:12px;">
                            <span style="font-family:monospace;font-size:11px;font-weight:700;text-transform:uppercase;color:#52525B;">
                                <?php esc_html_e('Monthly Usage', 'clickably-ai-featured-image-optimizer'); ?> &bull; <?php echo esc_html(strtoupper($q_plan)); ?>
                            </span>
                            <span style="font-family:monospace;font-size:13px;font-weight:700;color:#111111;">
                                <?php echo esc_html($q_pct . '%'); ?>
                            </span>
                        </div>
                        <div style="width:100%;height:8px;background:#E4E4E7;overflow:hidden;margin-bottom:10px;">
                            <div style="width:<?php echo esc_attr((string) $q_pct); ?>%;height:100%;background:<?php echo esc_attr($q_exceeded ? '#8B1E1E' : ($q_pct >= 80 ? '#D97706' : '#111111')); ?>;"></div>
                        </div>
                        <div style="display:flex;justify-content:space-between;font-family:monospace;font-size:11px;color:#52525B;">
                            <span><?php echo esc_html($q_rem_pct . '% REMAINING'); ?></span>
                            <span><?php if ($q_exceeded): ?><strong style="color:#8B1E1E;">QUOTA REACHED</strong><?php else: ?><?php echo esc_html($q_pct . '% USED'); ?><?php endif; ?></span>
                        </div>
                        <?php if ($q_is_pro && $q_sub_stat === 'canceled' && $q_sub_end > 0): ?>
                            <p style="margin:10px 0 0;font-size:12px;color:#B45309;">
                                <?php
                                echo esc_html(
                                    sprintf(
                                        /* translators: %s: formatted subscription end date */
                                        __('Subscription canceled. Pro access remains active until %s.', 'clickably-ai-featured-image-optimizer'),
                                        gmdate('Y-m-d', $q_sub_end)
                                    )
                                );
                                ?>
                            </p>
                        <?php elseif ($q_sub_stat === 'past_due'): ?>
                            <p style="margin:10px 0 0;font-size:12px;color:#8B1E1E;">
                                <?php esc_html_e('Payment renewal failed. Please update your payment method via Manage Subscription to keep Pro active.', 'clickably-ai-featured-image-optimizer'); ?>
                            </p>
                        <?php endif; ?>
                        <?php if ($q_exceeded): ?>
                            <p style="margin:10px 0 0;font-size:12px;color:#8B1E1E;">
                                <?php esc_html_e('Monthly quota reached. Active cover tests will finish normally; upgrade to Pro for higher monthly capacity or wait for next month.', 'clickably-ai-featured-image-optimizer'); ?>
                            </p>
                        <?php endif; ?>
                        <div style="margin-top:14px;display:flex;flex-wrap:wrap;align-items:center;gap:10px;">
                            <?php if (!$q_is_pro): ?>
                                <button type="button" class="clb-btn" id="clickably-upgrade-btn"><?php esc_html_e('Upgrade to Pro', 'clickably-ai-featured-image-optimizer'); ?></button>
                            <?php endif; ?>
                            <?php if ($q_is_pro || $q_portal): ?>
                                <button type="button" class="clb-btn-sec" id="clickably-portal-btn"><?php esc_html_e('Manage Subscription', 'clickably-ai-featured-image-optimizer'); ?></button>
                            <?php endif; ?>
                            <a href="<?php echo esc_url(admin_url('admin.php?page=clickably&clb_billing=return')); ?>" class="clb-act-btn"><?php esc_html_e('Refresh Status', 'clickably-ai-featured-image-optimizer'); ?></a>
                        </div>
                        <p id="clickably-billing-msg" style="margin:8px 0 0;color:#8B1E1E;font-weight:600;font-size:12px;"></p>
                    </div>

                    <div style="margin-top:16px;">
                        <button type="button" class="clb-btn-sec" id="clickably-disconnect-btn" data-pro-active="<?php echo esc_attr(($q_is_pro && in_array($q_sub_stat, ['active', 'past_due'], true)) ? '1' : '0'); ?>"><?php esc_html_e('Disconnect Site', 'clickably-ai-featured-image-optimizer'); ?></button>
                        <p id="clickably-disconnect-msg" style="margin-top:8px;color:#8B1E1E;font-weight:600;"></p>
                    </div>
                <?php endif; ?>
                </div>
                    </section>
                </div>
            </div>
        </div>
        <?php
    }

    private function is_trusted_billing_url($url) {
        if (!is_string($url) || $url === '' || strlen($url) > 2048) {
            return false;
        }
        if (preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return false;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = rtrim(strtolower((string) ($parts['host'] ?? '')), '.');
        if ($scheme !== 'https' || $host === '' || strlen($host) > 253) {
            return false;
        }
        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1 || strpos($host, '..') !== false) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['port']) && intval($parts['port']) !== 443) {
            return false;
        }
        return $host === 'polar.sh' || substr($host, -9) === '.polar.sh';
    }

    public function ajax_connect() {
        check_ajax_referer('clickably_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized.');
        }
        $this->send_no_cache_headers();
        if ($this->is_connected()) {
            wp_send_json_error('Site is already connected.');
        }
        $consent = sanitize_text_field(wp_unslash($_POST['consent'] ?? ''));
        if ($consent !== '1') {
            wp_send_json_error('Consent is required.');
        }
        // Prevent parallel connect clicks from racing and rotating each other's token.
        $lock_now = time();
        if (!add_option('clickably_connect_lock', $lock_now, '', false)) {
            $lock_ts = intval(get_option('clickably_connect_lock', 0));
            if (($lock_now - $lock_ts) < 30) {
                wp_send_json_error('Connection already in progress. Please wait a moment.');
            }
            update_option('clickably_connect_lock', $lock_now, false);
        }

        $t_key = '';
        try {
            $domain      = wp_parse_url(home_url(), PHP_URL_HOST) ?: 'localhost';
            $verify_path = (string) (wp_parse_url(home_url(), PHP_URL_PATH) ?: '');
            $reg_payload = [
                'domain'           => $domain,
                'consent_accepted' => true,
                'terms_version'    => '1.0',
                'verify_path'      => $verify_path,
            ];
            $resp = $this->api_request('POST', '/v1/sites/register', [
                'timeout' => 15,
                'headers' => ['Content-Type' => 'application/json'],
                'body'    => (string) (wp_json_encode($reg_payload) ?: '{}'),
            ]);
            if (is_wp_error($resp)) {
                wp_send_json_error('Could not reach Clickably service. Please try again.');
            }
            $code = wp_remote_retrieve_response_code($resp);
            $body = json_decode(wp_remote_retrieve_body($resp), true);

            // Automatic domain ownership verification when reconnecting an already-registered public domain.
            if (
                $code === 409
                && is_array($body)
                && !empty($body['detail'])
                && is_array($body['detail'])
                && ($body['detail']['code'] ?? '') === 'domain_verification_required'
                && !empty($body['detail']['challenge_id'])
                && !empty($body['detail']['challenge_token'])
            ) {
                $challenge_id    = sanitize_text_field((string) $body['detail']['challenge_id']);
                $challenge_token = sanitize_text_field((string) $body['detail']['challenge_token']);
                if (preg_match('/^[A-Za-z0-9_-]{8,64}$/', $challenge_id) === 1 && $challenge_token !== '') {
                    $t_key = 'clickably_dom_chl_' . md5($challenge_id);
                    set_transient($t_key, $challenge_token, 120);
                    $reg_payload['challenge_id'] = $challenge_id;
                    $resp2 = $this->api_request('POST', '/v1/sites/register', [
                        'timeout' => 20,
                        'headers' => ['Content-Type' => 'application/json'],
                        'body'    => (string) (wp_json_encode($reg_payload) ?: '{}'),
                    ]);
                    delete_transient($t_key);
                    $t_key = '';
                    if (is_wp_error($resp2)) {
                        wp_send_json_error('Could not complete domain verification. Please try again.');
                    }
                    $code = wp_remote_retrieve_response_code($resp2);
                    $body = json_decode(wp_remote_retrieve_body($resp2), true);
                }
            }

            if ($code === 429) {
                wp_send_json_error('Too many connection attempts. Please wait a few minutes and try again.');
            }
            if ($code !== 200 || !is_array($body) || empty($body['site_id']) || empty($body['api_token'])) {
                wp_send_json_error('API registration error (' . intval($code) . ')');
            }
            $clean_site_id = sanitize_text_field((string) $body['site_id']);
            $clean_token   = sanitize_text_field((string) $body['api_token']);
            if (
                preg_match('/^[A-Za-z0-9_-]{4,128}$/', $clean_site_id) !== 1
                || strlen($clean_token) < 16
                || strlen($clean_token) > 512
                || preg_match('/[\x00-\x20\x7F]/', $clean_token) === 1
            ) {
                wp_send_json_error('Invalid credentials returned by API.');
            }
            update_option(CLICKABLY_OPT_SITE_ID, $clean_site_id, false);
            $this->save_api_token($clean_token);
            wp_send_json_success(['site_id' => $clean_site_id]);
        } finally {
            if ($t_key !== '') {
                delete_transient($t_key);
            }
            delete_option('clickably_connect_lock');
        }
    }

    public function ajax_disconnect() {
        check_ajax_referer('clickably_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized.');
        }
        $this->send_no_cache_headers();
        $site_id = get_option(CLICKABLY_OPT_SITE_ID);
        $token   = $this->get_api_token();
        if ($site_id && $token) {
            $this->api_request('DELETE', '/v1/sites/me', [
                'timeout' => 10,
                'headers' => [
                    'x-site-id'     => $site_id,
                    'authorization' => 'Bearer ' . $token,
                ],
            ]);
        }
        delete_option(CLICKABLY_OPT_SITE_ID);
        delete_option(CLICKABLY_OPT_TOKEN);
        delete_option('clickably_connect_lock');
        delete_option('clickably_checkout_lock');
        $this->cached_api_token = null;
        delete_transient(CLICKABLY_TRANSIENT_SLOTS);
        if (function_exists('wp_unschedule_hook')) {
            wp_unschedule_hook('clickably_sync_active_slots');
        } else {
            wp_clear_scheduled_hook('clickably_sync_active_slots');
        }
        wp_send_json_success();
    }

    public function ajax_billing_checkout() {
        check_ajax_referer('clickably_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized.');
        }
        $this->send_no_cache_headers();
        if (!$this->is_connected()) {
            wp_send_json_error('Please connect your site first.');
        }
        $plan = sanitize_key(wp_unslash($_POST['plan'] ?? 'pro'));
        if ($plan !== 'pro') {
            wp_send_json_error('Invalid plan.');
        }
        $raw_req_id = sanitize_text_field(wp_unslash($_POST['request_id'] ?? ''));
        $request_id = preg_match('/^[A-Za-z0-9_-]{8,64}$/', $raw_req_id) === 1
            ? $raw_req_id
            : (function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : wp_generate_password(24, false));

        // Guard against concurrent double-clicks spawning duplicate Polar checkout sessions.
        $lock_now = time();
        if (!add_option('clickably_checkout_lock', $lock_now, '', false)) {
            $lock_ts = intval(get_option('clickably_checkout_lock', 0));
            if (($lock_now - $lock_ts) < 15) {
                wp_send_json_error('Checkout request already in progress. Please wait a moment.');
            }
            update_option('clickably_checkout_lock', $lock_now, false);
        }

        try {
            $return_url = admin_url('admin.php?page=clickably&clb_billing=return&checkout_id={CHECKOUT_ID}');
            $resp = $this->api_request('POST', '/v1/billing/checkout', [
                'timeout' => 15,
                'headers' => [
                    'Content-Type'  => 'application/json',
                    'x-site-id'     => get_option(CLICKABLY_OPT_SITE_ID),
                    'authorization' => 'Bearer ' . $this->get_api_token(),
                ],
                'body' => (string) (wp_json_encode([
                    'plan'       => $plan,
                    'return_url' => $return_url,
                    'request_id' => $request_id,
                ]) ?: '{}'),
            ]);
            if (is_wp_error($resp)) {
                wp_send_json_error('Could not reach billing service. Please try again.');
            }
            $code = wp_remote_retrieve_response_code($resp);
            $body = json_decode(wp_remote_retrieve_body($resp), true);
            if ($code === 409) {
                delete_transient(CLICKABLY_TRANSIENT_SLOTS);
                wp_send_json_error('Your site already has an active Pro subscription. Refresh this page or use Manage Subscription.');
            }
            if ($code === 429) {
                wp_send_json_error('Too many billing requests. Please wait a moment and try again.');
            }
            if ($code !== 200 || !is_array($body) || empty($body['checkout_url']) || !is_string($body['checkout_url'])) {
                wp_send_json_error('Checkout is temporarily unavailable. Please try again shortly.');
            }
            $raw_checkout_url = trim($body['checkout_url']);
            $checkout_url     = esc_url_raw($raw_checkout_url, ['https']);
            if (!$this->is_trusted_billing_url($raw_checkout_url) || $checkout_url === '' || !$this->is_trusted_billing_url($checkout_url)) {
                wp_send_json_error('Invalid checkout redirect URL.');
            }
            delete_transient(CLICKABLY_TRANSIENT_SLOTS);
            wp_send_json_success(['checkout_url' => $checkout_url]);
        } finally {
            delete_option('clickably_checkout_lock');
        }
    }

    public function ajax_billing_portal() {
        check_ajax_referer('clickably_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized.');
        }
        $this->send_no_cache_headers();
        if (!$this->is_connected()) {
            wp_send_json_error('Please connect your site first.');
        }
        $return_url = admin_url('admin.php?page=clickably&clb_billing=return');
        $resp = $this->api_request('POST', '/v1/billing/portal', [
            'timeout' => 15,
            'headers' => [
                'Content-Type'  => 'application/json',
                'x-site-id'     => get_option(CLICKABLY_OPT_SITE_ID),
                'authorization' => 'Bearer ' . $this->get_api_token(),
            ],
            'body' => (string) (wp_json_encode([
                'return_url' => $return_url,
            ]) ?: '{}'),
        ]);
        if (is_wp_error($resp)) {
            wp_send_json_error('Could not reach billing service. Please try again.');
        }
        $code = wp_remote_retrieve_response_code($resp);
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code === 404) {
            wp_send_json_error('No active or past subscription found for this site.');
        }
        if ($code === 429) {
            wp_send_json_error('Too many billing requests. Please wait a moment and try again.');
        }
        if ($code !== 200 || !is_array($body) || empty($body['portal_url']) || !is_string($body['portal_url'])) {
            wp_send_json_error('Billing portal is temporarily unavailable. Please try again shortly.');
        }
        $raw_portal_url = trim($body['portal_url']);
        $portal_url     = esc_url_raw($raw_portal_url, ['https']);
        if (!$this->is_trusted_billing_url($raw_portal_url) || $portal_url === '' || !$this->is_trusted_billing_url($portal_url)) {
            wp_send_json_error('Invalid billing portal URL.');
        }
        delete_transient(CLICKABLY_TRANSIENT_SLOTS);
        wp_send_json_success(['portal_url' => $portal_url]);
    }

    public function ajax_billing_checkout_status() {
        check_ajax_referer('clickably_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Unauthorized.');
        }
        $this->send_no_cache_headers();
        if (!$this->is_connected()) {
            wp_send_json_error('Please connect your site first.');
        }
        $checkout_id = sanitize_text_field(wp_unslash($_POST['checkout_id'] ?? ''));
        if (preg_match('/^[A-Za-z0-9_-]{8,128}$/', $checkout_id) !== 1) {
            wp_send_json_error('Invalid checkout ID.');
        }
        $resp = $this->api_request('POST', '/v1/billing/checkout-status', [
            'timeout' => 8,
            'headers' => [
                'Content-Type'  => 'application/json',
                'x-site-id'     => get_option(CLICKABLY_OPT_SITE_ID),
                'authorization' => 'Bearer ' . $this->get_api_token(),
            ],
            'body' => (string) (wp_json_encode(['checkout_id' => $checkout_id]) ?: '{}'),
        ]);
        if (is_wp_error($resp)) {
            wp_send_json_error('Could not check billing status.');
        }
        $code = wp_remote_retrieve_response_code($resp);
        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code === 403) {
            wp_send_json_error('This checkout session does not belong to this site.');
        }
        if ($code === 429) {
            wp_send_json_error('Too many status checks. Please refresh in a moment.');
        }
        if ($code !== 200 || !is_array($body)) {
            wp_send_json_error('Could not verify checkout status.');
        }
        $confirmed = !empty($body['confirmed']);
        if ($confirmed) {
            delete_transient(CLICKABLY_TRANSIENT_SLOTS);
        }
        wp_send_json_success([
            'confirmed' => $confirmed,
            'status'    => sanitize_key((string) ($body['status'] ?? '')),
            'plan'      => sanitize_key((string) ($body['plan'] ?? 'free')),
        ]);
    }

    public function ajax_rank_media() {
        check_ajax_referer('clickably_nonce', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Unauthorized.');
        }
        if (!$this->is_connected()) {
            wp_send_json_error('Not connected.');
        }
        $raw_ids = isset($_POST['attachment_ids'])
            ? array_map('absint', (array) wp_unslash($_POST['attachment_ids'])) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized immediately via array_map('absint').
            : [];
        $ids = array_values(array_unique(array_filter($raw_ids)));
        if (count($ids) < 2 || count($ids) > 10) {
            wp_send_json_error('Please select 2–10 unique images.');
        }
        $site_id = get_option(CLICKABLY_OPT_SITE_ID);
        $token   = $this->get_api_token();

        require_once ABSPATH . 'wp-admin/includes/file.php';
        WP_Filesystem();
        global $wp_filesystem;

        $uploads   = wp_upload_dir();
        $real_base = !empty($uploads['basedir']) ? realpath($uploads['basedir']) : false;
        $norm_base = $real_base ? trailingslashit(wp_normalize_path($real_base)) : '';
        if ($norm_base !== '' && DIRECTORY_SEPARATOR === '\\') {
            $norm_base = strtolower($norm_base);
        }
        $max_bytes       = 15 * 1024 * 1024;
        $max_total_bytes = 50 * 1024 * 1024;
        $max_pixels      = 25000000;
        $allowed_mimes   = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
        $total_bytes     = 0;

        try {
            $boundary = 'clb-' . bin2hex(random_bytes(16));
        } catch (\Exception $e) {
            $boundary = 'clb-' . wp_generate_password(24, false);
        }
        $payload = '';
        foreach ($ids as $att_id) {
            if (get_post_type($att_id) !== 'attachment' || !wp_attachment_is_image($att_id) || !current_user_can('read_post', $att_id)) {
                wp_send_json_error('Invalid image attachment: #' . $att_id);
            }
            $path      = get_attached_file($att_id);
            $real_path = ($path && file_exists($path)) ? realpath($path) : false;
            if (!$real_path || $norm_base === '') {
                wp_send_json_error('File not found: #' . $att_id);
            }
            $norm_path = wp_normalize_path($real_path);
            if (DIRECTORY_SEPARATOR === '\\') {
                $norm_path = strtolower($norm_path);
            }
            if (strpos($norm_path, $norm_base) !== 0) {
                wp_send_json_error('Invalid attachment file path: #' . $att_id);
            }
            $file_size = @filesize($real_path);
            if ($file_size === false || $file_size <= 0) {
                $file_size = (is_object($wp_filesystem) && method_exists($wp_filesystem, 'size')) ? intval($wp_filesystem->size($real_path)) : 0;
            }
            if ($file_size <= 0 || $file_size > $max_bytes) {
                wp_send_json_error('Image file too large (max 15 MB): #' . $att_id);
            }
            $total_bytes += intval($file_size);
            if ($total_bytes > $max_total_bytes) {
                wp_send_json_error('Total selected image size exceeds 50 MB limit.');
            }
            $fname = sanitize_file_name(basename($real_path));
            $fname = str_replace(['"', '\\', "\r", "\n"], '', $fname);
            if ($fname === '') {
                $fname = 'image-' . $att_id . '.jpg';
            }
            $ft   = wp_check_filetype_and_ext($real_path, $fname);
            $mime = !empty($ft['type']) ? sanitize_mime_type((string) $ft['type']) : '';
            if (class_exists('finfo')) {
                $finfo_mime = (new \finfo(FILEINFO_MIME_TYPE))->file($real_path);
                if (is_string($finfo_mime) && $finfo_mime !== '') {
                    $mime = sanitize_mime_type($finfo_mime);
                }
            }
            if (!in_array($mime, $allowed_mimes, true)) {
                wp_send_json_error('Unsupported image format (JPEG, PNG, WebP, GIF only): #' . $att_id);
            }
            $dims = @getimagesize($real_path);
            if (!is_array($dims) || empty($dims[0]) || empty($dims[1]) || ((int) $dims[0] * (int) $dims[1]) > $max_pixels) {
                wp_send_json_error('Image dimensions are invalid or exceed 25 megapixels: #' . $att_id);
            }
            $bytes = (is_object($wp_filesystem) && method_exists($wp_filesystem, 'get_contents')) ? $wp_filesystem->get_contents($real_path) : false;
            if ($bytes === false || strlen($bytes) > $max_bytes) {
                wp_send_json_error('Could not read file: #' . $att_id);
            }
            $payload .= "--{$boundary}\r\n";
            $payload .= "Content-Disposition: form-data; name=\"files\"; filename=\"{$fname}\"\r\n";
            $payload .= "Content-Type: {$mime}\r\n\r\n";
            $payload .= $bytes . "\r\n";
        }
        $payload .= "--{$boundary}--\r\n";

        $resp = $this->api_request('POST', '/v1/rank', [
            'timeout' => 45,
            'headers' => [
                'x-site-id'     => $site_id,
                'authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
            ],
            'body' => $payload,
        ]);
        if (is_wp_error($resp)) {
            wp_send_json_error('Could not reach ranking service. Please try again.');
        }
        $code = wp_remote_retrieve_response_code($resp);
        $data = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code === 401 || $code === 403) {
            wp_send_json_error('API session expired (403).');
        }
        if ($code === 402 && !empty($data['detail'])) {
            wp_send_json_error(sanitize_text_field((string) $data['detail']));
        }
        if ($code !== 200 || !is_array($data) || empty($data['ranked']) || !is_array($data['ranked'])) {
            wp_send_json_error(!empty($data['detail']) ? sanitize_text_field((string) $data['detail']) : ('API error (' . $code . ')'));
        }

        $max_idx       = count($ids) - 1;
        $sanitize_item = function ($item) use ($max_idx) {
            if (!is_array($item) || !isset($item['original_index'])) {
                return null;
            }
            $orig_idx = intval($item['original_index']);
            if ($orig_idx < 0 || $orig_idx > $max_idx) {
                return null;
            }
            $clean = [
                'original_index' => $orig_idx,
                'rank'           => isset($item['rank']) ? absint($item['rank']) : 0,
                'is_finalist'    => !empty($item['is_finalist']),
            ];
            if (isset($item['label']) && is_scalar($item['label'])) {
                $clean['label'] = sanitize_text_field((string) $item['label']);
            }
            if (isset($item['score']) && is_numeric($item['score'])) {
                $clean['score'] = floatval($item['score']);
            }
            return $clean;
        };

        $clean_ranked = [];
        foreach ($data['ranked'] as $item) {
            $parsed = $sanitize_item($item);
            if ($parsed !== null) {
                $clean_ranked[] = $parsed;
            }
        }
        $clean_finalists = [];
        if (!empty($data['finalists']) && is_array($data['finalists'])) {
            foreach ($data['finalists'] as $item) {
                $parsed = $sanitize_item($item);
                if ($parsed !== null) {
                    $clean_finalists[] = $parsed;
                }
            }
        }
        if (count($clean_ranked) < 2 || count($clean_finalists) < 2) {
            wp_send_json_error('Invalid ranking response from API.');
        }

        wp_send_json_success([
            'total'     => isset($data['total']) ? absint($data['total']) : count($clean_ranked),
            'finalists' => $clean_finalists,
            'ranked'    => $clean_ranked,
        ]);
    }

    public function ajax_start_mab() {
        check_ajax_referer('clickably_nonce', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Unauthorized.');
        }
        if (!$this->is_connected()) {
            wp_send_json_error('Not connected.');
        }
        $post_id = absint(wp_unslash($_POST['post_id'] ?? 0));
        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error('Unauthorized for this post.');
        }
        $v1_id = absint(wp_unslash($_POST['v1_id'] ?? 0));
        $v2_id = absint(wp_unslash($_POST['v2_id'] ?? 0));

        if (
            $v1_id <= 0
            || $v2_id <= 0
            || !wp_attachment_is_image($v1_id)
            || !wp_attachment_is_image($v2_id)
            || !current_user_can('read_post', $v1_id)
            || !current_user_can('read_post', $v2_id)
        ) {
            wp_send_json_error('Invalid finalist image ID.');
        }

        $v1_url = wp_get_attachment_url($v1_id) ?: '';
        $v2_url = wp_get_attachment_url($v2_id) ?: '';
        if ($v1_url === '' || $v2_url === '') {
            wp_send_json_error('Finalist image URL not found.');
        }

        // A2: Detect existing-post retest (novelty / familiarity bias isolation for Kova 2 -> Kova 3)
        $old_thumb_id   = intval(get_post_thumbnail_id($post_id));
        $post_obj       = get_post($post_id);
        $post_age_hours = 0;
        if ($post_obj && $post_obj->post_status === 'publish') {
            $pub_ts = function_exists('get_post_timestamp') ? get_post_timestamp($post_id, 'date') : strtotime((string) $post_obj->post_date_gmt . ' UTC');
            if (is_int($pub_ts) && $pub_ts > 0 && time() > $pub_ts) {
                $post_age_hours = (int) floor((time() - $pub_ts) / 3600);
            }
        }
        $is_retest = ($post_age_hours >= 24 && $old_thumb_id > 0 && ($old_thumb_id === $v1_id || $old_thumb_id === $v2_id));

        $site_id = get_option(CLICKABLY_OPT_SITE_ID);
        $token   = $this->get_api_token();

        $resp = $this->api_request('POST', '/v1/mab/start', [
            'timeout' => 15,
            'headers' => [
                'x-site-id'     => $site_id,
                'authorization' => 'Bearer ' . $token,
                'Content-Type'  => 'application/json',
            ],
            'body' => (string) (wp_json_encode([
                'v1_id'          => (string) $v1_id,
                'v2_id'          => (string) $v2_id,
                'v1_url'         => $v1_url,
                'v2_url'         => $v2_url,
                'is_retest'      => $is_retest,
                'post_age_hours' => $post_age_hours,
            ]) ?: '{}'),
        ]);
        if (is_wp_error($resp)) {
            wp_send_json_error('Could not reach Clickably service. Please try again.');
        }
        $code = wp_remote_retrieve_response_code($resp);
        $data = json_decode(wp_remote_retrieve_body($resp), true);
        if ($code === 402 && !empty($data['detail'])) {
            wp_send_json_error(sanitize_text_field((string) $data['detail']));
        }
        if (empty($data['slot_id'])) {
            wp_send_json_error(!empty($data['detail']) ? sanitize_text_field((string) $data['detail']) : 'Could not start cover test.');
        }

        $slot_id = sanitize_text_field((string) $data['slot_id']);
        if (!$this->is_valid_slot_id($slot_id)) {
            wp_send_json_error('Invalid slot ID returned by API.');
        }
        delete_post_meta($post_id, '_clickably_locked_winner');
        update_post_meta($post_id, '_clickably_mab_slot', $slot_id);
        update_post_meta($post_id, '_clickably_v1_id', $v1_id);
        update_post_meta($post_id, '_clickably_v2_id', $v2_id);
        // Set #1 finalist as the default WordPress featured image for SEO/RSS/fallback
        set_post_thumbnail($post_id, $v1_id);
        delete_transient(CLICKABLY_TRANSIENT_SLOTS);

        $resp_payload = ['slot_id' => $slot_id, 'v1_id' => $v1_id, 'v2_id' => $v2_id, 'is_retest' => $is_retest];
        $warnings     = [];

        // A1/Phase 3: File-size asymmetry check
        $v1_path = get_attached_file($v1_id);
        $v2_path = get_attached_file($v2_id);
        $sz1     = ($v1_path && is_readable($v1_path)) ? @filesize($v1_path) : false;
        $sz2     = ($v2_path && is_readable($v2_path)) ? @filesize($v2_path) : false;
        if (is_int($sz1) && is_int($sz2) && $sz1 > 0 && $sz2 > 0) {
            $max_sz = max($sz1, $sz2);
            $min_sz = min($sz1, $sz2);
            if (($max_sz / $min_sz) >= 3.0 && ($max_sz - $min_sz) >= 1048576) {
                $fmt1       = $sz1 >= 1048576 ? (round($sz1 / 1048576, 1) . ' MB') : (max(1, (int) round($sz1 / 1024)) . ' KB');
                $fmt2       = $sz2 >= 1048576 ? (round($sz2 / 1048576, 1) . ' MB') : (max(1, (int) round($sz2 / 1024)) . ' KB');
                $warnings[] = 'File size differs significantly (' . $fmt1 . ' vs ' . $fmt2 . '); compressing the larger cover keeps load times fair.';
            }
        }

        // A3: Aspect-ratio & resolution parity check (prevents CLS and blur bias)
        $meta1 = wp_get_attachment_metadata($v1_id);
        $meta2 = wp_get_attachment_metadata($v2_id);
        $w1    = (is_array($meta1) && !empty($meta1['width'])) ? intval($meta1['width']) : 0;
        $h1    = (is_array($meta1) && !empty($meta1['height'])) ? intval($meta1['height']) : 0;
        $w2    = (is_array($meta2) && !empty($meta2['width'])) ? intval($meta2['width']) : 0;
        $h2    = (is_array($meta2) && !empty($meta2['height'])) ? intval($meta2['height']) : 0;
        if (($w1 <= 0 || $h1 <= 0) && $v1_path && is_readable($v1_path)) {
            $d1 = @getimagesize($v1_path);
            if (is_array($d1) && !empty($d1[0]) && !empty($d1[1])) {
                $w1 = intval($d1[0]);
                $h1 = intval($d1[1]);
            }
        }
        if (($w2 <= 0 || $h2 <= 0) && $v2_path && is_readable($v2_path)) {
            $d2 = @getimagesize($v2_path);
            if (is_array($d2) && !empty($d2[0]) && !empty($d2[1])) {
                $w2 = intval($d2[0]);
                $h2 = intval($d2[1]);
            }
        }
        if ($w1 > 0 && $h1 > 0 && $w2 > 0 && $h2 > 0) {
            $ar1 = $w1 / $h1;
            $ar2 = $w2 / $h2;
            if ((max($ar1, $ar2) / min($ar1, $ar2)) >= 1.15) {
                $warnings[] = 'Aspect ratio differs (' . $w1 . 'x' . $h1 . ' vs ' . $w2 . 'x' . $h2 . '); matching proportions avoids cropping bias.';
            }
            $min_w = min($w1, $w2);
            $max_w = max($w1, $w2);
            if ($min_w < 400 || ($min_w < 800 && ($max_w / max(1, $min_w)) >= 2.0)) {
                $warnings[] = 'Resolution gap detected (' . $w1 . 'px vs ' . $w2 . 'px wide); similar sharpness keeps the test fair.';
            }
        }

        // A2: Existing post retest notice
        if ($is_retest) {
            $warnings[] = 'Existing post retest: returning visitors may recognize the previous cover and click the new one more.';
        }

        if (!empty($warnings)) {
            $resp_payload['warning'] = 'Note: ' . implode(' ', $warnings);
        }

        wp_send_json_success($resp_payload);
    }

    public function ajax_stop_mab() {
        check_ajax_referer('clickably_nonce', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Unauthorized.');
        }
        $post_id = absint(wp_unslash($_POST['post_id'] ?? 0));
        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error('Unauthorized for this post.');
        }
        $slot_id = sanitize_text_field((string) get_post_meta($post_id, '_clickably_mab_slot', true));
        if ($slot_id !== '' && $this->is_valid_slot_id($slot_id) && $this->is_connected()) {
            $this->api_request('POST', '/v1/mab/stop/' . rawurlencode($slot_id), [
                'timeout' => 5,
                'headers' => [
                    'x-site-id'     => get_option(CLICKABLY_OPT_SITE_ID),
                    'authorization' => 'Bearer ' . $this->get_api_token(),
                ],
            ]);
        }
        delete_post_meta($post_id, '_clickably_mab_slot');
        delete_post_meta($post_id, '_clickably_v1_id');
        delete_post_meta($post_id, '_clickably_v2_id');
        delete_post_meta($post_id, '_clickably_locked_winner');
        delete_transient(CLICKABLY_TRANSIENT_SLOTS);
        $this->purge_post_cache($post_id);
        wp_send_json_success();
    }

    public function ajax_list_media() {
        check_ajax_referer('clickably_nonce', 'nonce');
        if (!current_user_can('edit_posts')) {
            wp_send_json_error('Unauthorized.');
        }
        $search = sanitize_text_field(wp_unslash($_POST['search'] ?? ''));
        $search = function_exists('mb_substr') ? mb_substr($search, 0, 120) : substr($search, 0, 120);
        $args   = [
            'post_type'      => 'attachment',
            'post_mime_type' => 'image',
            'post_status'    => 'inherit',
            'posts_per_page' => 60,
            'orderby'        => 'date',
            'order'          => 'DESC',
            'no_found_rows'  => true,
        ];
        if ($search !== '') {
            $args['s'] = $search;
        }
        $q     = new WP_Query($args);
        $items = [];
        if (is_array($q->posts)) {
            foreach ($q->posts as $att) {
                if (!($att instanceof WP_Post)) {
                    continue;
                }
                $id = intval($att->ID);
                if (!current_user_can('read_post', $id)) {
                    continue;
                }
                $url     = wp_get_attachment_url($id);
                $thumb   = wp_get_attachment_image_url($id, 'medium_large') ?: (wp_get_attachment_image_url($id, 'medium') ?: $url);
                $preview = wp_get_attachment_image_url($id, 'large') ?: $thumb;
                if (!$url) {
                    continue;
                }
                $file = get_attached_file($id);
                $name = $file ? basename($file) : ($att->post_title ?: ('#' . $id));
                $items[] = [
                    'id'      => $id,
                    'url'     => $url,
                    'thumb'   => $thumb,
                    'preview' => $preview,
                    'title'   => $name,
                ];
            }
        }
        wp_send_json_success(['items' => $items]);
    }

    public function ajax_upload_media() {
        check_ajax_referer('clickably_nonce', 'nonce');
        if (!current_user_can('upload_files') || !current_user_can('edit_posts')) {
            wp_send_json_error('Upload permission required.');
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Uploaded file metadata validated explicitly below before media_handle_upload().
        $upload = isset($_FILES['file']) && is_array($_FILES['file']) ? $_FILES['file'] : null;
        if (
            !$upload
            || !isset($upload['error'], $upload['tmp_name'], $upload['name'])
            || (int) $upload['error'] !== UPLOAD_ERR_OK
            || !is_string($upload['tmp_name'])
            || !is_uploaded_file($upload['tmp_name'])
        ) {
            wp_send_json_error('No valid image file provided.');
        }
        $max_bytes  = 15 * 1024 * 1024;
        $max_pixels = 25000000;
        $file_size  = @filesize($upload['tmp_name']);
        if ($file_size === false || $file_size <= 0 || $file_size > $max_bytes) {
            wp_send_json_error('Image file must be between 1 byte and 15 MB.');
        }
        $allowed_mimes = [
            'jpg|jpeg|jpe' => 'image/jpeg',
            'png'          => 'image/png',
            'webp'         => 'image/webp',
            'gif'          => 'image/gif',
        ];
        $allowed_types = array_values($allowed_mimes);
        if (class_exists('finfo')) {
            $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($upload['tmp_name']);
            if (!is_string($detected) || !in_array($detected, $allowed_types, true)) {
                wp_send_json_error('Unsupported image format. Only JPEG, PNG, WebP, and GIF are allowed.');
            }
        }
        $dims = @getimagesize($upload['tmp_name']);
        if (!is_array($dims) || empty($dims[0]) || empty($dims[1]) || ((int) $dims[0] * (int) $dims[1]) > $max_pixels) {
            wp_send_json_error('Image is undecodable or exceeds the 25 megapixel limit.');
        }

        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        $post_id = absint(wp_unslash($_POST['post_id'] ?? 0));
        if ($post_id > 0 && !current_user_can('edit_post', $post_id)) {
            wp_send_json_error('Unauthorized for this post.');
        }
        $att_id = media_handle_upload('file', $post_id, [], [
            'test_form' => false,
            'mimes'     => $allowed_mimes,
        ]);
        if (is_wp_error($att_id)) {
            wp_send_json_error($att_id->get_error_message());
        }
        $url     = wp_get_attachment_url($att_id);
        $thumb   = wp_get_attachment_image_url($att_id, 'medium_large') ?: (wp_get_attachment_image_url($att_id, 'medium') ?: $url);
        $preview = wp_get_attachment_image_url($att_id, 'large') ?: $thumb;
        $file    = get_attached_file($att_id);
        $name    = $file ? basename($file) : ('#' . $att_id);
        wp_send_json_success([
            'id'      => intval($att_id),
            'url'     => $url,
            'thumb'   => $thumb,
            'preview' => $preview,
            'title'   => $name,
        ]);
    }

    /* =========================================================================
     * REST API Proxy (Same-Origin, Zero CORS, Cache-Safe MAB Choose & Event)
     * ========================================================================= */

    public function register_rest_routes() {
        register_rest_route('clickably/v1', '/choose', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_mab_choose'],
            'permission_callback' => [$this, 'rest_mab_choose_permissions_check'],
            'args'                => [
                'slot_id' => [
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function ($value) {
                        return is_string($value) && $this->is_valid_slot_id($value);
                    },
                ],
            ],
        ]);
        register_rest_route('clickably/v1', '/slots', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_mab_slots'],
            'permission_callback' => [$this, 'rest_mab_public_permissions_check'],
        ]);
        register_rest_route('clickably/v1', '/event', [
            'methods'             => 'POST',
            'callback'            => [$this, 'rest_mab_event'],
            'permission_callback' => [$this, 'rest_mab_public_permissions_check'],
        ]);
        register_rest_route('clickably/v1', '/verify-domain', [
            'methods'             => 'GET',
            'callback'            => [$this, 'rest_verify_domain'],
            'permission_callback' => '__return_true',
            'args'                => [
                'challenge_id' => [
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function ($value) {
                        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $value) === 1;
                    },
                ],
                'nonce' => [
                    'required'          => true,
                    'sanitize_callback' => 'sanitize_text_field',
                    'validate_callback' => function ($value) {
                        return is_string($value) && preg_match('/^[A-Za-z0-9_-]{8,128}$/', $value) === 1;
                    },
                ],
            ],
        ]);
    }

    public function rest_verify_domain(\WP_REST_Request $request) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant.
        }
        $headers = [
            'Cache-Control'          => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (!$this->check_public_rate_limit('verify_domain', 30, 60)) {
            return new \WP_REST_Response(['verified' => false, 'error' => 'rate_limited'], 429, array_merge($headers, ['Retry-After' => '60']));
        }
        $challenge_id = sanitize_text_field((string) $request->get_param('challenge_id'));
        $nonce        = sanitize_text_field((string) ($request->get_param('nonce') ?? ''));
        if ($nonce === '' || preg_match('/^[A-Za-z0-9_-]{8,128}$/', $nonce) !== 1) {
            return new \WP_REST_Response(['verified' => false], 400, $headers);
        }
        $t_key = 'clickably_dom_chl_' . md5($challenge_id);
        $token = get_transient($t_key);
        if (!is_string($token) || $token === '') {
            return new \WP_REST_Response(['verified' => false], 404, $headers);
        }
        $token_hash = hash('sha256', $token);
        $proof      = hash_hmac('sha256', $challenge_id . '|' . $nonce, $token_hash);
        return new \WP_REST_Response(
            [
                'challenge_id' => $challenge_id,
                'proof'        => $proof,
            ],
            200,
            $headers
        );
    }

    private function is_valid_slot_id($slot_id) {
        return is_string($slot_id) && preg_match('/^[A-Za-z0-9_-]{4,64}$/', $slot_id) === 1;
    }

    private function is_post_publicly_accessible($post_id) {
        $pid = intval($post_id);
        if ($pid <= 0) {
            return false;
        }
        $post = get_post($pid);
        if (!$post) {
            return false;
        }
        return get_post_status($pid) === 'publish'
            && is_post_publicly_viewable($pid)
            && !post_password_required($post);
    }

    private function can_current_user_access_slot_post($post_id) {
        $pid = intval($post_id);
        if ($pid <= 0) {
            return false;
        }
        if ($this->is_post_publicly_accessible($pid)) {
            return true;
        }
        return is_user_logged_in() && current_user_can('read_post', $pid);
    }

    private function find_post_id_by_slot($slot_id) {
        if (!$this->is_valid_slot_id($slot_id)) {
            return 0;
        }
        if (array_key_exists($slot_id, $this->slot_post_cache)) {
            return $this->slot_post_cache[$slot_id];
        }
        $matched_posts = get_posts([
            'post_type'      => 'any',
            'post_status'    => ['publish', 'draft', 'pending', 'future', 'private'],
            'posts_per_page' => 1,
            'meta_key'       => '_clickably_mab_slot', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded single-row lookup to verify local slot ownership.
            'meta_value'     => $slot_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded single-row lookup to verify local slot ownership.
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        $found                           = !empty($matched_posts) ? intval($matched_posts[0]) : 0;
        $this->slot_post_cache[$slot_id] = $found;
        return $found;
    }

    private function filter_accessible_local_slots($slot_ids) {
        $clean_ids = array_values(array_unique(array_filter($slot_ids, [$this, 'is_valid_slot_id'])));
        if (empty($clean_ids)) {
            return [];
        }
        $statuses = is_user_logged_in()
            ? ['publish', 'draft', 'pending', 'future', 'private']
            : ['publish'];
        $post_ids = get_posts([
            'post_type'      => 'any',
            'post_status'    => $statuses,
            'posts_per_page' => count($clean_ids),
            'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded IN lookup matching only active remote slot IDs.
                [
                    'key'     => '_clickably_mab_slot',
                    'value'   => $clean_ids,
                    'compare' => 'IN',
                ],
            ],
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        $allowed = [];
        foreach ($post_ids as $pid) {
            $pid = intval($pid);
            if (!$this->can_current_user_access_slot_post($pid)) {
                continue;
            }
            $sid = sanitize_text_field((string) get_post_meta($pid, '_clickably_mab_slot', true));
            if ($this->is_valid_slot_id($sid)) {
                $allowed[$sid] = $pid;
            }
        }
        return $allowed;
    }

    public function rest_mab_public_permissions_check(WP_REST_Request $request) {
        if (!$this->is_connected()) {
            return new WP_Error(
                'clickably_not_connected',
                esc_html__('Clickably is not connected.', 'clickably-ai-featured-image-optimizer'),
                ['status' => 403]
            );
        }
        if (!$this->is_same_origin_request($request)) {
            return new WP_Error(
                'clickably_forbidden',
                esc_html__('Forbidden.', 'clickably-ai-featured-image-optimizer'),
                ['status' => 403]
            );
        }
        return true;
    }

    public function rest_mab_choose_permissions_check(WP_REST_Request $request) {
        $base_check = $this->rest_mab_public_permissions_check($request);
        if (is_wp_error($base_check)) {
            return $base_check;
        }
        $slot_id = sanitize_text_field((string) $request->get_param('slot_id'));
        if (!$this->is_valid_slot_id($slot_id)) {
            return new WP_Error(
                'clickably_invalid_slot',
                esc_html__('Invalid slot ID.', 'clickably-ai-featured-image-optimizer'),
                ['status' => 400]
            );
        }
        $slot_post_id = $this->find_post_id_by_slot($slot_id);
        if ($slot_post_id <= 0 || !$this->can_current_user_access_slot_post($slot_post_id)) {
            return new WP_Error(
                'clickably_forbidden',
                esc_html__('You do not have permission to access this slot.', 'clickably-ai-featured-image-optimizer'),
                ['status' => 403]
            );
        }
        return true;
    }

    private function parse_origin_tuple($raw) {
        if (!is_string($raw)) {
            return null;
        }
        $text = trim($raw);
        if ($text === '' || strtolower($text) === 'null' || preg_match('/[\x00-\x20\x7F\\\\]/', $text) === 1) {
            return null;
        }
        $parts = wp_parse_url($text);
        if (!is_array($parts)) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = $this->normalize_host((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }
        $default_port = ($scheme === 'https') ? 443 : 80;
        $port         = isset($parts['port']) ? intval($parts['port']) : $default_port;
        return [$scheme, $host, $port];
    }

    private function get_site_origin() {
        $parts = wp_parse_url(home_url());
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return home_url();
        }
        $scheme       = strtolower((string) $parts['scheme']);
        $host         = strtolower(rtrim((string) $parts['host'], '.'));
        $default_port = ($scheme === 'https') ? 443 : 80;
        $port         = isset($parts['port']) ? intval($parts['port']) : $default_port;
        $origin       = $scheme . '://' . $host;
        if ($port !== $default_port && $port > 0) {
            $origin .= ':' . $port;
        }
        return $origin;
    }

    private function is_same_origin_request(WP_REST_Request $request) {
        $sec_fetch_site = strtolower(trim((string) $request->get_header('sec_fetch_site')));
        if ($sec_fetch_site !== '' && $sec_fetch_site !== 'same-origin') {
            return false;
        }
        $expected = $this->parse_origin_tuple(home_url());
        if ($expected === null) {
            return false;
        }
        $matches_expected = function ($incoming) use ($expected) {
            if ($incoming === null || !hash_equals($expected[1], $incoming[1])) {
                return false;
            }
            if (hash_equals($expected[0], $incoming[0]) && $expected[2] === $incoming[2]) {
                return true;
            }
            // Allow HTTPS upgrade when WP home_url() is http:// behind Flexible SSL / reverse proxy, never HTTP downgrade.
            return $expected[0] === 'http' && $incoming[0] === 'https' && $incoming[2] === 443;
        };
        $raw_origin = trim((string) $request->get_header('origin'));
        if ($raw_origin !== '') {
            return $matches_expected($this->parse_origin_tuple($raw_origin));
        }
        $raw_referer = trim((string) $request->get_header('referer'));
        if ($raw_referer !== '') {
            return $matches_expected($this->parse_origin_tuple($raw_referer));
        }
        return $sec_fetch_site === 'same-origin';
    }

    private function is_private_or_loopback_ip($ip) {
        if (!is_string($ip) || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    private function ip_in_cidr_ranges($ip, $ranges) {
        $packed = @inet_pton((string) $ip);
        if (!is_string($packed)) {
            return false;
        }
        foreach ($ranges as $range) {
            $parts = explode('/', $range, 2);
            $net   = @inet_pton(trim($parts[0]));
            if (!is_string($net) || strlen($net) !== strlen($packed)) {
                continue;
            }
            $max  = strlen($net) * 8;
            $bits = isset($parts[1]) ? intval($parts[1]) : $max;
            if ($bits < 0 || $bits > $max) {
                continue;
            }
            $bytes = (int) floor($bits / 8);
            if ($bytes > 0 && substr($packed, 0, $bytes) !== substr($net, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($packed[$bytes]) & $mask) === (ord($net[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }

    private function is_cloudflare_ip($ip) {
        $cf_ranges = [
            '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
            '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
            '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
            '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
            '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
            '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
        ];
        return $this->ip_in_cidr_ranges($ip, $cf_ranges);
    }

    private function resolve_rate_limit_bucket() {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? trim(sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR']))) : '';
        if (!filter_var($remote, FILTER_VALIDATE_IP)) {
            return ['unknown', false];
        }
        $is_cf    = $this->is_cloudflare_ip($remote);
        $is_proxy = $is_cf || $this->is_private_or_loopback_ip($remote);
        $client   = $remote;
        if ($is_proxy) {
            $cf_ip = isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? trim(sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_CF_CONNECTING_IP']))) : '';
            if ($cf_ip !== '' && filter_var($cf_ip, FILTER_VALIDATE_IP) && !$this->is_private_or_loopback_ip($cf_ip) && !$this->is_cloudflare_ip($cf_ip)) {
                $client   = $cf_ip;
                $is_proxy = false;
            } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $xff  = sanitize_text_field(wp_unslash((string) $_SERVER['HTTP_X_FORWARDED_FOR']));
                $hops = array_reverse(explode(',', $xff));
                foreach ($hops as $hop) {
                    $hop = trim($hop);
                    if (!filter_var($hop, FILTER_VALIDATE_IP)) {
                        break;
                    }
                    if (!$this->is_private_or_loopback_ip($hop) && !$this->is_cloudflare_ip($hop)) {
                        $client   = $hop;
                        $is_proxy = false;
                        break;
                    }
                }
            }
        }
        // Normalize IPv6 to /64 prefix so one subscriber cannot rotate interface IDs to bypass limits.
        if (filter_var($client, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($client);
            if (is_string($packed) && strlen($packed) === 16) {
                $client = (string) inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
            }
        }
        return [$client, $is_proxy];
    }

    /**
     * 0-PII fixed-window rate limiter for public REST endpoints.
     * Visitor IPs are never stored or logged: only an ephemeral 65s HMAC-SHA256 bucket key is used.
     */
    private function check_public_rate_limit($scope, $limit, $window = 60) {
        list($bucket, $is_shared_proxy) = $this->resolve_rate_limit_bucket();
        $effective_limit = $is_shared_proxy ? ($limit * 10) : $limit;
        $salt            = function_exists('wp_salt') ? (string) wp_salt('nonce') : 'clickably-rl';
        $t_key           = 'clickably_rl_' . substr(hash_hmac('sha256', $scope . '|' . $bucket, $salt), 0, 28);
        $now             = time();
        $data            = get_transient($t_key);
        if (!is_array($data) || ($now - intval($data['start'] ?? 0)) >= $window) {
            $data = ['count' => 0, 'start' => $now];
        }
        if (intval($data['count']) >= $effective_limit) {
            return false;
        }
        $data['count'] = intval($data['count']) + 1;
        set_transient($t_key, $data, $window + 5);
        return true;
    }

    public function rest_mab_slots(WP_REST_Request $request) {
        if (!$this->is_connected()) {
            return new WP_REST_Response(['error' => 'not_connected'], 403, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        if (!$this->is_same_origin_request($request)) {
            return new WP_REST_Response(['error' => 'forbidden'], 403, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        if (!$this->check_public_rate_limit('mab_slots', 60, 60)) {
            return new WP_REST_Response(['error' => 'rate_limited'], 429, ['Cache-Control' => 'private, no-store', 'Retry-After' => '60', 'X-Content-Type-Options' => 'nosniff']);
        }

        $remote        = $this->get_remote_slots_cache();
        $remote_map    = $remote['slots_by_id'] ?? [];
        $allowed_slots = $this->filter_accessible_local_slots(array_keys($remote_map));
        $out           = [];
        foreach ($remote_map as $sid => $info) {
            if (!$this->is_valid_slot_id($sid) || !isset($allowed_slots[$sid])) {
                continue;
            }
            $out[$sid] = [
                'status'   => sanitize_text_field((string) ($info['status'] ?? 'active')),
                'finished' => !empty($info['finished']),
                'winner'   => in_array(($info['winner'] ?? ''), ['v1', 'v2'], true) ? $info['winner'] : '',
                'p1'       => round(max(0.05, min(0.95, floatval($info['p1'] ?? 0.50))), 2),
            ];
        }

        $response = new WP_REST_Response([
            'slots'     => $out,
            'synced_at' => time(),
        ], 200);
        $response->header('Cache-Control', is_user_logged_in() ? 'private, no-store' : 'public, max-age=60');
        $response->header('Vary', 'Origin');
        $response->header('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    public function rest_mab_choose(WP_REST_Request $request) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant.
        }
        $sec_headers = [
            'Cache-Control'          => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (!$this->check_public_rate_limit('mab_choose', 60, 60)) {
            return new WP_REST_Response(['error' => 'rate_limited'], 429, array_merge($sec_headers, ['Retry-After' => '60']));
        }
        $slot_id      = sanitize_text_field((string) $request->get_param('slot_id'));
        $slot_post_id = $this->find_post_id_by_slot($slot_id);
        if ($slot_post_id <= 0 || !$this->can_current_user_access_slot_post($slot_post_id)) {
            return new WP_REST_Response(['error' => 'forbidden'], 403, $sec_headers);
        }

        $resp = $this->api_request('GET', '/v1/mab/choose/' . rawurlencode($slot_id), [
            'timeout' => 6,
        ]);

        $variant    = '';
        $variant_id = 0;
        $finished   = false;
        $propensity = 0.50;
        $p1_val     = 0.50;

        if (!is_wp_error($resp) && wp_remote_retrieve_response_code($resp) === 200) {
            $data = json_decode(wp_remote_retrieve_body($resp), true);
            if (!empty($data['variant']) && !empty($data['variant_id'])) {
                $variant    = sanitize_text_field($data['variant']);
                $variant_id = intval($data['variant_id']);
                $finished   = !empty($data['finished']);
                if (isset($data['propensity']) && is_numeric($data['propensity'])) {
                    $raw_prop = floatval($data['propensity']);
                    if (is_finite($raw_prop) && $raw_prop > 0.0 && $raw_prop <= 1.0) {
                        $propensity = $raw_prop;
                    }
                }
                if (isset($data['p1']) && is_numeric($data['p1'])) {
                    $raw_p1 = floatval($data['p1']);
                    if (is_finite($raw_p1) && $raw_p1 >= 0.0 && $raw_p1 <= 1.0) {
                        $p1_val = $raw_p1;
                    }
                }
            }
        }

        if ($variant_id <= 0 || !in_array($variant, ['v1', 'v2'], true) || !wp_attachment_is_image($variant_id)) {
            return new WP_REST_Response(['error' => 'choose_failed'], 502, $sec_headers);
        }

        $allowed_v1 = intval(get_post_meta($slot_post_id, '_clickably_v1_id', true));
        $allowed_v2 = intval(get_post_meta($slot_post_id, '_clickably_v2_id', true));
        if ($variant_id !== $allowed_v1 && $variant_id !== $allowed_v2) {
            return new WP_REST_Response(['error' => 'invalid_variant'], 403, $sec_headers);
        }

        $url    = wp_get_attachment_image_url($variant_id, 'large') ?: wp_get_attachment_url($variant_id);
        $srcset = wp_get_attachment_image_srcset($variant_id, 'large') ?: '';
        $sizes  = wp_get_attachment_image_sizes($variant_id, 'large') ?: '';

        if (!$url) {
            return new WP_REST_Response(['error' => 'attachment_not_found'], 404, $sec_headers);
        }

        return new WP_REST_Response([
            'slot_id'    => $slot_id,
            'variant'    => $variant,
            'variant_id' => $variant_id,
            'url'        => $url,
            'srcset'     => $srcset,
            'sizes'      => $sizes,
            'p1'         => round($p1_val, 2),
            'propensity' => round($propensity, 2),
            'finished'   => $finished,
        ], 200, $sec_headers);
    }

    private function normalize_host($raw) {
        if (!is_string($raw)) {
            return '';
        }
        $text = strtolower(trim($raw));
        if ($text === '' || $text === 'null') {
            return '';
        }
        if (strpos($text, '://') === false) {
            $text = 'http://' . $text;
        }
        $host = wp_parse_url($text, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return '';
        }
        $host = rtrim(strtolower(trim($host)), '.');
        if (strpos($host, 'www.') === 0 && strlen($host) > 4) {
            $host = substr($host, 4);
        }
        return $host;
    }

    private function sanitize_proxy_header_value($raw, $max_len = 256) {
        $clean = str_replace(["\r", "\n", "\0"], '', sanitize_text_field((string) $raw));
        return strlen($clean) > $max_len ? substr($clean, 0, $max_len) : $clean;
    }

    public function rest_mab_event(WP_REST_Request $request) {
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard page-cache bypass constant.
        }
        $sec_headers = [
            'Cache-Control'          => 'private, no-store, no-cache, must-revalidate, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if (!$this->is_connected() || $this->should_skip_tracking()) {
            return new WP_REST_Response(['ok' => false], 200, $sec_headers);
        }
        if (!$this->is_same_origin_request($request)) {
            return new WP_REST_Response(['ok' => false], 403, $sec_headers);
        }
        if (!$this->check_public_rate_limit('mab_event', 120, 60)) {
            return new WP_REST_Response(['ok' => false, 'error' => 'rate_limited'], 429, array_merge($sec_headers, ['Retry-After' => '60']));
        }

        $raw_body = (string) $request->get_body();
        if (strlen($raw_body) > 32768) {
            return new WP_REST_Response(['ok' => false, 'error' => 'payload_too_large'], 413, $sec_headers);
        }
        $params = json_decode($raw_body, true, 8);
        if (!is_array($params)) {
            return new WP_REST_Response(['ok' => false], 400, $sec_headers);
        }

        // Forward real visitor User-Agent so Cloud Run bot_filter does not reject WP's default "WordPress/..." UA
        $client_ua = $this->sanitize_proxy_header_value($request->get_header('user_agent'), 512);
        if ($client_ua === '') {
            return new WP_REST_Response(['ok' => false], 200, $sec_headers);
        }

        // Enforce 0-PII prefetch/prerender/navigate and headless Client-Hint guards locally before proxying
        $sec_purpose    = strtolower(trim($this->sanitize_proxy_header_value($request->get_header('sec_purpose'), 128)));
        $purpose        = strtolower(trim($this->sanitize_proxy_header_value($request->get_header('purpose'), 128)));
        $sec_fetch_mode = strtolower(trim($this->sanitize_proxy_header_value($request->get_header('sec_fetch_mode'), 64)));
        $sec_fetch_site = strtolower(trim($this->sanitize_proxy_header_value($request->get_header('sec_fetch_site'), 64)));
        $sec_ch_ua      = $this->sanitize_proxy_header_value($request->get_header('sec_ch_ua'), 256);
        $sec_ch_ua_full = $this->sanitize_proxy_header_value($request->get_header('sec_ch_ua_full_version_list'), 256);
        $accept_lang    = $this->sanitize_proxy_header_value($request->get_header('accept_language'), 128);
        if (
            strpos($sec_purpose, 'prefetch') !== false
            || strpos($sec_purpose, 'prerender') !== false
            || strpos($purpose, 'prefetch') !== false
            || $sec_fetch_mode === 'navigate'
            || stripos($sec_ch_ua, 'headless') !== false
            || stripos($sec_ch_ua_full, 'headless') !== false
        ) {
            return new WP_REST_Response(['ok' => false], 200, $sec_headers);
        }

        $proxy_headers = [
            'Content-Type' => 'application/json',
            'Origin'       => $this->get_site_origin(),
        ];
        if ($sec_purpose !== '') {
            $proxy_headers['Sec-Purpose'] = $sec_purpose;
        }
        if ($purpose !== '') {
            $proxy_headers['Purpose'] = $purpose;
        }
        if ($sec_fetch_mode !== '') {
            $proxy_headers['Sec-Fetch-Mode'] = $sec_fetch_mode;
        }
        if ($sec_fetch_site !== '') {
            $proxy_headers['Sec-Fetch-Site'] = $sec_fetch_site;
        }
        if ($sec_ch_ua !== '') {
            $proxy_headers['Sec-CH-UA'] = $sec_ch_ua;
        }
        if ($sec_ch_ua_full !== '') {
            $proxy_headers['Sec-CH-UA-Full-Version-List'] = $sec_ch_ua_full;
        }
        if ($accept_lang !== '') {
            $proxy_headers['Accept-Language'] = $accept_lang;
        }

        // Support batch payload { events: [...] } for same-origin CSP/ad-blocker fallback
        if (!empty($params['events']) && is_array($params['events'])) {
            $clean_events = [];
            foreach (array_slice($params['events'], 0, 50) as $ev) {
                if (!is_array($ev)) {
                    continue;
                }
                $sid = sanitize_text_field((string) ($ev['slot_id'] ?? ''));
                $var = sanitize_text_field((string) ($ev['variant'] ?? ''));
                $evt = sanitize_text_field((string) ($ev['event'] ?? ''));
                if (!$this->is_valid_slot_id($sid) || !in_array($var, ['v1', 'v2'], true) || !in_array($evt, ['view', 'click'], true)) {
                    continue;
                }
                $ev_post_id = $this->find_post_id_by_slot($sid);
                if ($ev_post_id <= 0 || !$this->is_post_publicly_accessible($ev_post_id)) {
                    continue;
                }
                $clean_item = [
                    'slot_id' => $sid,
                    'variant' => $var,
                    'event'   => $evt,
                ];
                if (isset($ev['p']) && is_numeric($ev['p'])) {
                    $raw_prp = floatval($ev['p']);
                    if (is_finite($raw_prp) && $raw_prp > 0.0 && $raw_prp < 1.0) {
                        $clean_item['p'] = $raw_prp;
                    }
                }
                $raw_eid = isset($ev['eid']) ? trim((string) $ev['eid']) : '';
                if ($raw_eid !== '' && preg_match('/^[A-Za-z0-9_-]{6,32}$/', $raw_eid)) {
                    $clean_item['eid'] = $raw_eid;
                }
                $clean_events[] = $clean_item;
            }
            if (empty($clean_events)) {
                return new WP_REST_Response(['ok' => false], 400, $sec_headers);
            }
            $upstream = $this->api_request('POST', '/v1/mab/events/batch', [
                'timeout'    => 8,
                'blocking'   => true,
                'user-agent' => $client_ua,
                'headers'    => $proxy_headers,
                'body'       => (string) (wp_json_encode(['events' => $clean_events]) ?: '{}'),
            ]);

            $accepted = null;
            $up_ok    = !is_wp_error($upstream) && wp_remote_retrieve_response_code($upstream) === 200;
            if ($up_ok) {
                $up_body = json_decode(wp_remote_retrieve_body($upstream), true);
                if (is_array($up_body) && isset($up_body['accepted'])) {
                    $accepted = intval($up_body['accepted']);
                }
            }

            $payload_out = ['ok' => $up_ok];
            if ($accepted !== null) {
                $payload_out['accepted'] = $accepted;
            }
            return new WP_REST_Response($payload_out, $up_ok ? 200 : 502, $sec_headers);
        }

        // Legacy single-event payload
        $slot_id = sanitize_text_field((string) ($params['slot_id'] ?? ''));
        $variant = sanitize_text_field((string) ($params['variant'] ?? ''));
        $event   = sanitize_text_field((string) ($params['event'] ?? ''));

        if (!$this->is_valid_slot_id($slot_id) || !in_array($variant, ['v1', 'v2'], true) || !in_array($event, ['view', 'click'], true)) {
            return new WP_REST_Response(['ok' => false], 400, $sec_headers);
        }
        $slot_post_id = $this->find_post_id_by_slot($slot_id);
        if ($slot_post_id <= 0 || !$this->is_post_publicly_accessible($slot_post_id)) {
            return new WP_REST_Response(['ok' => false], 400, $sec_headers);
        }

        $single_payload = [
            'slot_id' => $slot_id,
            'variant' => $variant,
            'event'   => $event,
        ];
        if (isset($params['p']) && is_numeric($params['p'])) {
            $raw_prop = floatval($params['p']);
            if (is_finite($raw_prop) && $raw_prop > 0.0 && $raw_prop < 1.0) {
                $single_payload['p'] = $raw_prop;
            }
        }
        $single_eid = isset($params['eid']) ? trim((string) $params['eid']) : '';
        if ($single_eid !== '' && preg_match('/^[A-Za-z0-9_-]{6,32}$/', $single_eid)) {
            $single_payload['eid'] = $single_eid;
        }
        $upstream = $this->api_request('POST', '/v1/mab/event', [
            'timeout'    => 8,
            'blocking'   => true,
            'user-agent' => $client_ua,
            'headers'    => $proxy_headers,
            'body'       => (string) (wp_json_encode($single_payload) ?: '{}'),
        ]);

        $up_ok = !is_wp_error($upstream) && wp_remote_retrieve_response_code($upstream) === 200;
        return new WP_REST_Response(['ok' => $up_ok], $up_ok ? 200 : 502, $sec_headers);
    }

    /* =========================================================================
     * Frontend Card / Featured Image Tagging (Zero Impact on In-Post Images)
     * ========================================================================= */

    private function purge_post_cache($post_id) {
        $pid = intval($post_id);
        if ($pid <= 0) {
            return;
        }
        clean_post_cache($pid);

        // Collect related archive/listing URLs (homepage, blog page, categories, WooCommerce shop) capped at 10 URLs.
        $archive_urls = [home_url('/')];
        $posts_page   = intval(get_option('page_for_posts'));
        if ($posts_page > 0) {
            $posts_page_url = get_permalink($posts_page);
            if ($posts_page_url) {
                $archive_urls[] = $posts_page_url;
            }
        }
        $cat_ids = wp_get_post_categories($pid, ['number' => 5]);
        if (is_array($cat_ids)) {
            foreach ($cat_ids as $cat_id) {
                $cat_link = get_category_link(intval($cat_id));
                if ($cat_link !== '') {
                    $archive_urls[] = $cat_link;
                }
            }
        }
        if (get_post_type($pid) === 'product' && function_exists('wc_get_page_id')) {
            $shop_id = intval(wc_get_page_id('shop'));
            if ($shop_id > 0) {
                $shop_url = get_permalink($shop_id);
                if ($shop_url) {
                    $archive_urls[] = $shop_url;
                }
            }
        }
        $archive_urls = array_slice(array_values(array_unique(array_filter($archive_urls))), 0, 10);

        // WP Rocket
        if (function_exists('rocket_clean_post')) {
            rocket_clean_post($pid);
        }
        if (function_exists('rocket_clean_home')) {
            rocket_clean_home();
        }
        if (function_exists('rocket_clean_files') && !empty($archive_urls)) {
            rocket_clean_files($archive_urls);
        }
        // LiteSpeed Cache (post + homepage & archive cards)
        do_action('litespeed_purge_post', $pid); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party LiteSpeed Cache purge hook.
        foreach ($archive_urls as $a_url) {
            do_action('litespeed_purge_url', $a_url); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Third-party LiteSpeed Cache purge hook.
        }
        // WP Super Cache
        if (function_exists('wp_cache_post_change')) {
            wp_cache_post_change($pid);
        }
        // W3 Total Cache
        if (function_exists('w3tc_flush_post')) {
            w3tc_flush_post($pid);
        }
        if (function_exists('w3tc_flush_url')) {
            foreach ($archive_urls as $a_url) {
                w3tc_flush_url($a_url);
            }
        }
        // WP Fastest Cache
        if (function_exists('wpfc_clear_post_cache_by_id')) {
            wpfc_clear_post_cache_by_id($pid);
        }
        // SiteGround Optimizer
        if (function_exists('sg_cachepress_purge_cache')) {
            $url = get_permalink($pid);
            if ($url) {
                sg_cachepress_purge_cache($url);
            }
            foreach ($archive_urls as $a_url) {
                sg_cachepress_purge_cache($a_url);
            }
        }
        do_action('clickably_post_cache_purged', $pid);
    }

    private function should_skip_tracking() {
        if (is_preview() || is_customize_preview() || is_feed() || is_embed()) {
            return true;
        }
        if (is_user_logged_in() && current_user_can('edit_posts')) {
            return true;
        }
        return false;
    }

    private function get_remote_slots_cache() {
        $cached = get_transient(CLICKABLY_TRANSIENT_SLOTS);
        if (is_array($cached) && isset($cached['slots_by_id'])) {
            return $cached;
        }

        $fallback = [
            'quota_exceeded' => false,
            'slots_by_id'    => [],
        ];
        if (!$this->is_connected()) {
            return $fallback;
        }

        $resp = $this->api_request('GET', '/v1/sites/me/slots', [
            'timeout' => 4,
            'headers' => [
                'x-site-id'     => get_option(CLICKABLY_OPT_SITE_ID),
                'authorization' => 'Bearer ' . $this->get_api_token(),
            ],
        ]);

        if (is_wp_error($resp) || wp_remote_retrieve_response_code($resp) !== 200) {
            set_transient(CLICKABLY_TRANSIENT_SLOTS, $fallback, 15);
            return $fallback;
        }

        $body = json_decode(wp_remote_retrieve_body($resp), true);
        if (!is_array($body)) {
            set_transient(CLICKABLY_TRANSIENT_SLOTS, $fallback, 15);
            return $fallback;
        }

        $slots_by_id = [];
        if (!empty($body['slots']) && is_array($body['slots'])) {
            foreach ($body['slots'] as $s) {
                if (empty($s['slot_id'])) {
                    continue;
                }
                $sid = sanitize_text_field((string) $s['slot_id']);
                $slots_by_id[$sid] = [
                    'status'         => sanitize_text_field((string) ($s['status'] ?? 'active')),
                    'finished'       => !empty($s['finished']),
                    'winner'         => !empty($s['winner']) ? sanitize_text_field((string) $s['winner']) : '',
                    'p1'             => isset($s['p1']) ? floatval($s['p1']) : 0.50,
                    'quota_exceeded' => !empty($s['quota_exceeded']),
                ];
            }
        }

        $result = [
            'quota_exceeded' => !empty($body['quota_exceeded']),
            'slots_by_id'    => $slots_by_id,
        ];
        set_transient(CLICKABLY_TRANSIENT_SLOTS, $result, 60);
        return $result;
    }

    private function load_active_slots() {
        if ($this->active_slots_by_post !== null) {
            return;
        }
        if (!$this->is_connected()) {
            $this->active_slots_by_post = [];
            $this->active_slots_by_att  = [];
            $this->ambiguous_att_ids    = [];
            return;
        }
        $this->active_slots_by_post = [];
        $this->active_slots_by_att  = [];
        $this->ambiguous_att_ids    = [];

        $is_cron  = function_exists('wp_doing_cron') && wp_doing_cron();
        $post_ids = get_posts([
            'post_type'      => 'any',
            'post_status'    => $is_cron ? ['publish', 'draft', 'pending', 'future', 'private'] : ['publish'],
            'posts_per_page' => 200,
            'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded active-slot lookup excluding already-locked winners.
                'relation' => 'AND',
                [
                    'key'     => '_clickably_mab_slot',
                    'value'   => '',
                    'compare' => '!=',
                ],
                [
                    'relation' => 'OR',
                    [
                        'key'     => '_clickably_locked_winner',
                        'compare' => 'NOT EXISTS',
                    ],
                    [
                        'key'     => '_clickably_locked_winner',
                        'value'   => '',
                        'compare' => '=',
                    ],
                ],
            ],
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        if (empty($post_ids)) {
            return;
        }

        $remote     = $this->get_remote_slots_cache();
        $remote_map = $remote['slots_by_id'] ?? [];

        // Graceful quota: active slots continue running to completion even if the monthly quota is reached.
        foreach ($post_ids as $pid) {
            $pid = intval($pid);
            if (!$is_cron && !$this->is_post_publicly_accessible($pid)) {
                continue;
            }
            $slot_id = sanitize_text_field((string) get_post_meta($pid, '_clickably_mab_slot', true));
            if ($slot_id === '') {
                continue;
            }

            // Already locked on WordPress: zero pings, serve the winning cover directly.
            $locked_winner = get_post_meta($pid, '_clickably_locked_winner', true);
            if ($locked_winner === 'v1' || $locked_winner === 'v2') {
                continue;
            }

            $v1_id = intval(get_post_meta($pid, '_clickably_v1_id', true));
            $v2_id = intval(get_post_meta($pid, '_clickably_v2_id', true));

            $p1 = 0.50;
            if (isset($remote_map[$slot_id])) {
                $rs = $remote_map[$slot_id];
                if ($rs['status'] === 'stopped') {
                    continue;
                }
                if (!empty($rs['finished'])) {
                    // Auto-lock finished remote tests in WordPress so no further pings are sent.
                    if ($rs['winner'] === 'v1' || $rs['winner'] === 'v2') {
                        update_post_meta($pid, '_clickably_locked_winner', $rs['winner']);
                        $win_att = ($rs['winner'] === 'v2') ? $v2_id : $v1_id;
                        if ($win_att > 0) {
                            set_post_thumbnail($pid, $win_att);
                        }
                        $this->purge_post_cache($pid);
                    }
                    continue;
                }
                $p1 = max(0.05, min(0.95, floatval($rs['p1'])));
            }

            $thumb   = intval(get_post_thumbnail_id($pid));
            $att_id  = $thumb > 0 ? $thumb : $v1_id;

            $v1_base = '';
            if ($att_id > 0) {
                $v1_file = get_attached_file($att_id);
                if ($v1_file) {
                    $v1_base = (string) preg_replace('/-scaled$/', '', pathinfo($v1_file, PATHINFO_FILENAME));
                }
            }

            $post_url  = get_permalink($pid) ?: '';
            $post_path = $post_url ? (string) wp_parse_url($post_url, PHP_URL_PATH) : '';

            $v1_url    = $v1_id > 0 ? (wp_get_attachment_image_url($v1_id, 'medium_large') ?: wp_get_attachment_url($v1_id)) : '';
            $v1_srcset = $v1_id > 0 ? (wp_get_attachment_image_srcset($v1_id, 'medium_large') ?: '') : '';
            $v1_sizes  = $v1_id > 0 ? (wp_get_attachment_image_sizes($v1_id, 'medium_large') ?: '') : '';

            $v2_med    = $this->get_v2_media_for_size($v2_id, 'medium_large');
            $v2_url    = is_array($v2_med) && !empty($v2_med['url']) ? $v2_med['url'] : ($v2_id > 0 ? (wp_get_attachment_image_url($v2_id, 'medium_large') ?: wp_get_attachment_url($v2_id)) : '');
            $v2_srcset = is_array($v2_med) ? (string) ($v2_med['srcset'] ?? '') : ($v2_id > 0 ? (wp_get_attachment_image_srcset($v2_id, 'medium_large') ?: '') : '');
            $v2_sizes  = is_array($v2_med) ? (string) ($v2_med['sizes'] ?? '') : ($v2_id > 0 ? (wp_get_attachment_image_sizes($v2_id, 'medium_large') ?: '') : '');
            $v2_srcs   = is_array($v2_med) && !empty($v2_med['sources']) ? $v2_med['sources'] : [];

            // Skip broken slots where either finalist image was deleted from Media Library
            if (!$v1_url || !$v2_url) {
                continue;
            }

            $entry = [
                'post_id'   => $pid,
                'post_url'  => $post_url,
                'post_path' => $post_path,
                'slot_id'   => $slot_id,
                'v1_id'     => $v1_id,
                'v2_id'     => $v2_id,
                'att_id'    => $att_id,
                'v1_base'   => $v1_base,
                'p1'        => round($p1, 2),
                'v1_url'    => $v1_url,
                'v1_srcset' => $v1_srcset,
                'v1_sizes'  => $v1_sizes,
                'v2_url'     => $v2_url,
                'v2_srcset'  => $v2_srcset,
                'v2_sizes'   => $v2_sizes,
                'v2_sources' => $v2_srcs,
            ];
            $this->active_slots_by_post[$pid] = $entry;
            if ($att_id > 0) {
                if (isset($this->ambiguous_att_ids[$att_id])) {
                    // Shared across multiple active posts: let post-aware hooks tag accurately.
                } elseif (isset($this->active_slots_by_att[$att_id])) {
                    unset($this->active_slots_by_att[$att_id]);
                    $this->ambiguous_att_ids[$att_id] = true;
                } else {
                    $this->active_slots_by_att[$att_id] = $entry;
                }
            }
        }
    }

    public function track_post_template_enter($parsed_block) {
        if (isset($parsed_block['blockName']) && $parsed_block['blockName'] === 'core/post-template') {
            $this->post_template_depth++;
        }
        return $parsed_block;
    }

    public function track_post_template_exit($block_content) {
        if ($this->post_template_depth > 0) {
            $this->post_template_depth--;
        }
        return $block_content;
    }

    public function mark_content_start($content) {
        if (is_singular() && is_main_query() && in_the_loop()) {
            $this->in_singular_content = true;
        }
        return $content;
    }

    public function mark_content_end($content) {
        $this->in_singular_content = false;
        return $content;
    }

    private function should_skip_slot_for_post($post_id) {
        if ((is_admin() && !wp_doing_ajax()) || is_feed() || is_embed() || is_preview() || is_customize_preview()) {
            return true;
        }
        // Never touch inline body images of the singular article itself
        if ($this->in_singular_content && $this->post_template_depth === 0 && (int) $post_id === (int) get_queried_object_id()) {
            return true;
        }
        // Cards-only mode: skip the main singular post's own top featured image,
        // while still allowing Query Loop / Related Posts cards rendered on that page.
        if ($this->is_cards_only_mode() && is_singular() && $this->post_template_depth === 0 && (int) $post_id === (int) get_queried_object_id()) {
            return true;
        }
        return false;
    }

    private function get_v2_media_for_size($v2_id, $size) {
        $vid = intval($v2_id);
        if ($vid <= 0) {
            return null;
        }
        $effective_size = (!empty($size) || is_array($size)) ? $size : 'post-thumbnail';
        $cache_key      = $vid . '|' . (is_array($effective_size) ? implode('x', array_map('intval', $effective_size)) : (string) $effective_size);
        if (array_key_exists($cache_key, $this->v2_media_cache)) {
            return $this->v2_media_cache[$cache_key];
        }

        $url = wp_get_attachment_image_url($vid, $effective_size);
        if (!$url) {
            $url = wp_get_attachment_url($vid);
        }
        if (!$url) {
            $this->v2_media_cache[$cache_key] = null;
            return null;
        }
        $srcset  = wp_get_attachment_image_srcset($vid, $effective_size) ?: '';
        $sizes   = wp_get_attachment_image_sizes($vid, $effective_size) ?: '';
        $sources = [];

        // A1: Pass v2 through wp_get_attachment_image() so WebP/AVIF/CDN plugins (ShortPixel, Imagify, LiteSpeed, Cloudflare)
        // rewrite v2 identically to v1 instead of serving raw JPEG to v2 visitors.
        if (!$this->resolving_v2_media && function_exists('wp_get_attachment_image')) {
            $this->resolving_v2_media = true;
            try {
                $rendered = wp_get_attachment_image($vid, $effective_size);
            } finally {
                $this->resolving_v2_media = false;
            }
            if (is_string($rendered) && $rendered !== '') {
                if (stripos($rendered, '<source') !== false && preg_match_all('/<source\b[^>]*>/i', $rendered, $src_matches)) {
                    foreach (array_slice($src_matches[0], 0, 4) as $tag) {
                        $s_type   = preg_match('/\btype=["\']([^"\']+)["\']/i', $tag, $tm) ? trim($tm[1]) : '';
                        $s_srcset = preg_match('/\bsrcset=["\']([^"\']+)["\']/i', $tag, $sm) ? html_entity_decode(trim($sm[1]), ENT_QUOTES, 'UTF-8') : '';
                        if ($s_srcset === '' && preg_match('/\bdata-(?:lazy-)?srcset=["\']([^"\']+)["\']/i', $tag, $dsm)) {
                            $s_srcset = html_entity_decode(trim($dsm[1]), ENT_QUOTES, 'UTF-8');
                        }
                        $s_sizes = preg_match('/\bsizes=["\']([^"\']+)["\']/i', $tag, $zm) ? html_entity_decode(trim($zm[1]), ENT_QUOTES, 'UTF-8') : '';
                        $s_media = preg_match('/\bmedia=["\']([^"\']+)["\']/i', $tag, $mm) ? html_entity_decode(trim($mm[1]), ENT_QUOTES, 'UTF-8') : '';
                        if ($s_srcset !== '' && strlen($s_srcset) <= 4096) {
                            $item = ['s' => $s_srcset];
                            if ($s_type !== '' && preg_match('/^image\/[a-z0-9.+-]{1,32}$/i', $s_type)) {
                                $item['t'] = strtolower($s_type);
                            }
                            if ($s_sizes !== '' && strlen($s_sizes) <= 512) {
                                $item['z'] = $s_sizes;
                            }
                            if ($s_media !== '' && strlen($s_media) <= 256) {
                                $item['m'] = $s_media;
                            }
                            $sources[] = $item;
                        }
                    }
                }
                if (preg_match('/<img\b[^>]*>/i', $rendered, $img_m)) {
                    $img_tag = $img_m[0];
                    if (preg_match('/\bsrc=["\']([^"\']+)["\']/i', $img_tag, $im_src)) {
                        $cand_src = html_entity_decode(trim($im_src[1]), ENT_QUOTES, 'UTF-8');
                        if ($cand_src !== '' && stripos($cand_src, 'data:image/') !== 0 && $cand_src[0] !== '#') {
                            $url = $cand_src;
                        }
                    }
                    if (preg_match('/\bsrcset=["\']([^"\']+)["\']/i', $img_tag, $im_ss)) {
                        $cand_ss = html_entity_decode(trim($im_ss[1]), ENT_QUOTES, 'UTF-8');
                        if ($cand_ss !== '') {
                            $srcset = $cand_ss;
                        }
                    }
                    if (preg_match('/\bsizes=["\']([^"\']+)["\']/i', $img_tag, $im_sz)) {
                        $cand_sz = html_entity_decode(trim($im_sz[1]), ENT_QUOTES, 'UTF-8');
                        if ($cand_sz !== '') {
                            $sizes = $cand_sz;
                        }
                    }
                }
            }
        }

        $res = [
            'url'     => $url,
            'srcset'  => $srcset,
            'sizes'   => $sizes,
            'sources' => $sources,
        ];
        $this->v2_media_cache[$cache_key] = $res;
        return $res;
    }

    public function tag_attachment_image_attributes($attr, $attachment, $size) {
        if ($this->resolving_v2_media) {
            return $attr;
        }
        // Never swap any inline attachment rendered inside a singular article's body content
        if ($this->in_singular_content && $this->post_template_depth === 0) {
            return $attr;
        }
        $this->load_active_slots();
        if (empty($this->active_slots_by_att) || !($attachment instanceof WP_Post)) {
            return $attr;
        }

        $att_id = intval($attachment->ID);
        if (!isset($this->active_slots_by_att[$att_id])) {
            return $attr;
        }

        $slot = $this->active_slots_by_att[$att_id];
        if (in_the_loop()) {
            $loop_pid = intval(get_the_ID());
            if ($loop_pid > 0 && $loop_pid !== intval($slot['post_id'])) {
                return $attr;
            }
        }
        if ($this->should_skip_slot_for_post($slot['post_id'])) {
            return $attr;
        }

        $attr['data-clickably-slot'] = $slot['slot_id'];
        $attr['data-clickably-post'] = (string) $slot['post_id'];
        $v2_media                    = $this->get_v2_media_for_size($slot['v2_id'], $size);
        if ($v2_media) {
            $attr['data-clickably-v2-src'] = $v2_media['url'];
            if ($v2_media['srcset'] !== '') {
                $attr['data-clickably-v2-srcset'] = $v2_media['srcset'];
            }
            if ($v2_media['sizes'] !== '') {
                $attr['data-clickably-v2-sizes'] = $v2_media['sizes'];
            }
            if (!empty($v2_media['sources'])) {
                $enc_src = wp_json_encode($v2_media['sources']);
                if (is_string($enc_src) && $enc_src !== '') {
                    $attr['data-clickably-v2-sources'] = $enc_src;
                }
            }
        }
        return $attr;
    }

    private function strip_data_attrs_from_img($html) {
        if (!$html || strpos($html, 'data-clickably-slot=') === false) {
            return $html;
        }
        if (class_exists('WP_HTML_Tag_Processor')) {
            $p = new WP_HTML_Tag_Processor($html);
            if ($p->next_tag('IMG')) {
                $p->remove_attribute('data-clickably-slot');
                $p->remove_attribute('data-clickably-post');
                $p->remove_attribute('data-clickably-v2-src');
                $p->remove_attribute('data-clickably-v2-srcset');
                $p->remove_attribute('data-clickably-v2-sizes');
                $p->remove_attribute('data-clickably-v2-sources');
                return $p->get_updated_html();
            }
        }
        $html = preg_replace('/\sdata-clickably-slot="[^"]*"/i', '', $html, 1) ?? $html;
        $html = preg_replace('/\sdata-clickably-post="[^"]*"/i', '', $html, 1) ?? $html;
        $html = preg_replace('/\sdata-clickably-v2-src="[^"]*"/i', '', $html, 1) ?? $html;
        $html = preg_replace('/\sdata-clickably-v2-srcset="[^"]*"/i', '', $html, 1) ?? $html;
        $html = preg_replace('/\sdata-clickably-v2-sizes="[^"]*"/i', '', $html, 1) ?? $html;
        $html = preg_replace('/\sdata-clickably-v2-sources="[^"]*"/i', '', $html, 1) ?? $html;
        return $html;
    }

    private function inject_data_attrs_into_img($html, $slot_id, $post_id, $overwrite = false, $v2_media = null) {
        if (!$html) {
            return $html;
        }
        if (!$overwrite && strpos($html, 'data-clickably-slot=') !== false) {
            return $html;
        }
        if (class_exists('WP_HTML_Tag_Processor')) {
            $p = new WP_HTML_Tag_Processor($html);
            if ($p->next_tag('IMG')) {
                $p->set_attribute('data-clickably-slot', $slot_id);
                $p->set_attribute('data-clickably-post', (string) $post_id);
                if (is_array($v2_media) && !empty($v2_media['url'])) {
                    $p->set_attribute('data-clickably-v2-src', $v2_media['url']);
                    if (!empty($v2_media['srcset'])) {
                        $p->set_attribute('data-clickably-v2-srcset', $v2_media['srcset']);
                    } else {
                        $p->remove_attribute('data-clickably-v2-srcset');
                    }
                    if (!empty($v2_media['sizes'])) {
                        $p->set_attribute('data-clickably-v2-sizes', $v2_media['sizes']);
                    } else {
                        $p->remove_attribute('data-clickably-v2-sizes');
                    }
                    if (!empty($v2_media['sources'])) {
                        $enc_src = wp_json_encode($v2_media['sources']);
                        if (is_string($enc_src) && $enc_src !== '') {
                            $p->set_attribute('data-clickably-v2-sources', $enc_src);
                        }
                    } else {
                        $p->remove_attribute('data-clickably-v2-sources');
                    }
                }
                return $p->get_updated_html();
            }
        }
        if ($overwrite && strpos($html, 'data-clickably-slot=') !== false) {
            $html = $this->strip_data_attrs_from_img($html);
        }
        $extra = ' data-clickably-slot="' . esc_attr($slot_id) . '" data-clickably-post="' . esc_attr((string) $post_id) . '"';
        if (is_array($v2_media) && !empty($v2_media['url'])) {
            $extra .= ' data-clickably-v2-src="' . esc_url($v2_media['url']) . '"';
            if (!empty($v2_media['srcset'])) {
                $extra .= ' data-clickably-v2-srcset="' . esc_attr($v2_media['srcset']) . '"';
            }
            if (!empty($v2_media['sizes'])) {
                $extra .= ' data-clickably-v2-sizes="' . esc_attr($v2_media['sizes']) . '"';
            }
            if (!empty($v2_media['sources'])) {
                $enc_src = wp_json_encode($v2_media['sources']);
                if (is_string($enc_src) && $enc_src !== '') {
                    $extra .= ' data-clickably-v2-sources="' . esc_attr($enc_src) . '"';
                }
            }
        }
        return preg_replace('/<img\b/i', '<img' . $extra, $html, 1);
    }

    public function tag_post_thumbnail_html($html, $post_id, $post_thumbnail_id, $size, $attr) {
        $this->load_active_slots();
        $pid = intval($post_id);
        if (!isset($this->active_slots_by_post[$pid]) || $this->should_skip_slot_for_post($pid)) {
            return $this->strip_data_attrs_from_img($html);
        }
        $slot     = $this->active_slots_by_post[$pid];
        $v2_media = $this->get_v2_media_for_size($slot['v2_id'], $size);
        return $this->inject_data_attrs_into_img($html, $slot['slot_id'], $pid, true, $v2_media);
    }

    public function tag_featured_image_block($block_content, $block) {
        $this->load_active_slots();
        if (empty($this->active_slots_by_post)) {
            return $block_content;
        }
        $pid = isset($block['attrs']['postId']) ? intval($block['attrs']['postId']) : intval(get_the_ID());
        if ($pid <= 0 || !isset($this->active_slots_by_post[$pid]) || $this->should_skip_slot_for_post($pid)) {
            return $this->strip_data_attrs_from_img($block_content);
        }
        $slot = $this->active_slots_by_post[$pid];
        // If tag_post_thumbnail_html already injected exact-size v2 attributes for this slot, keep them intact
        if (strpos($block_content, 'data-clickably-slot="' . $slot['slot_id'] . '"') !== false && strpos($block_content, 'data-clickably-v2-src=') !== false) {
            return $block_content;
        }
        $size     = !empty($block['attrs']['sizeSlug']) ? sanitize_key((string) $block['attrs']['sizeSlug']) : 'post-thumbnail';
        $v2_media = $this->get_v2_media_for_size($slot['v2_id'], $size);
        return $this->inject_data_attrs_into_img($block_content, $slot['slot_id'], $pid, true, $v2_media);
    }

    private function enqueue_frontend_script_with_config($slot_map = [], $fallback_slots = []) {
        // Load with defer in <head> (WP 6.3+) so v2 swap starts as early as possible without blocking render
        $script_args = version_compare(get_bloginfo('version'), '6.3', '>=')
            ? ['in_footer' => false, 'strategy' => 'defer']
            : true;
        wp_enqueue_script(
            'clickably-frontend',
            plugin_dir_url(__FILE__) . 'assets/frontend.js',
            [],
            CLICKABLY_VERSION,
            $script_args
        );

        if ($this->frontend_config_printed) {
            return;
        }
        $this->frontend_config_printed = true;

        $config = [
            'batchUrl'      => CLICKABLY_API_BASE . '/v1/mab/events/batch',
            'chooseUrl'     => rest_url('clickably/v1/choose'),
            'slotsUrl'      => rest_url('clickably/v1/slots'),
            'eventUrl'      => rest_url('clickably/v1/event'),
            'generatedAt'   => time(),
            'isSingular'    => is_singular(),
            'queriedPostId' => intval(get_queried_object_id()),
            'skipTracking'  => $this->should_skip_tracking(),
            'viewThreshold' => 0.8,
            'viewDwellMs'   => 350,
            'minCardWidth'  => 120,
            'minCardHeight' => 80,
            'ttlDays'       => 7,
            'slotMap'       => $slot_map,
            'slots'         => $fallback_slots,
        ];
        // Use wp_add_inline_script + wp_json_encode instead of wp_localize_script so booleans & numbers keep native JS types.
        // Also pre-assign and <link rel="preload"> v2 at t=0ms in <head> for visible main-query slots to eliminate v1 vs v2 download asymmetry.
        $early_preload_js = '(function(){'
            . 'var c=window.ClickablyFront;'
            . 'if(!c||!c.slotMap||!document.head)return;'
            . 'if(c.skipTracking===true||c.skipTracking===1||c.skipTracking==="1"||c.skipTracking==="true")return;'
            . 'if(typeof navigator==="object"&&navigator&&navigator.webdriver===true)return;'
            . 'var now=Date.now(),ttl=(Number(c.ttlDays)>0?Number(c.ttlDays):7)*86400000,synced=null;'
            . 'var isStale=(Number(c.generatedAt)>0)&&(((now/1000)-Number(c.generatedAt))>=300);'
            . 'try{var rs=window.sessionStorage.getItem("clb_slots_sync");if(rs){var ps=JSON.parse(rs);if(ps&&ps.exp>now&&ps.slots)synced=ps.slots;}}catch(e0){}'
            . 'window.__clbEarlyState=window.__clbEarlyState||{};'
            . 'var ids=Object.keys(c.slotMap),preloaded=0;'
            . 'for(var i=0;i<ids.length&&preloaded<8;i++){'
            . 'var sid=ids[i],s=c.slotMap[sid];'
            . 'if(!s||!s.preload||!s.v2||!s.v2.url)continue;'
            . 'if(c.isSingular&&c.queriedPostId&&s.post_id===c.queriedPostId)continue;'
            . 'var rem=synced&&synced[sid]?synced[sid]:null;'
            . 'var chosen="";'
            . 'if(rem&&(rem.finished||rem.status==="stopped")){'
            . 'if(rem.winner==="v2")chosen="v2";else continue;'
            . '}else{'
            . 'var key="clb_slot_"+sid,st=null;'
            . 'try{var r1=window.localStorage.getItem(key);if(r1){var p1o=JSON.parse(r1);if(p1o&&p1o.exp>now&&(p1o.v==="v1"||p1o.v==="v2"))st=p1o;}}catch(e1){}'
            . 'if(!st){try{var r2=window.sessionStorage.getItem(key);if(r2){var p2o=JSON.parse(r2);if(p2o&&p2o.exp>now&&(p2o.v==="v1"||p2o.v==="v2"))st=p2o;}}catch(e2){}}'
            . 'if(!st){'
            . 'if(!synced&&isStale)continue;'
            . 'var p1=(rem&&typeof rem.p1==="number")?rem.p1:(typeof s.p1==="number"?s.p1:0.5);'
            . 'p1=Math.max(0.05,Math.min(0.95,p1));'
            . 'var v=Math.random()<p1?"v1":"v2";'
            . 'st={v:v,p:v==="v1"?Number(p1.toFixed(2)):Number((1-p1).toFixed(2)),seen:0,clicked:0,exp:now+ttl};'
            . 'var ser=JSON.stringify(st);'
            . 'try{window.localStorage.setItem(key,ser);}catch(e3){try{window.sessionStorage.setItem(key,ser);}catch(e4){}}'
            . '}'
            . 'window.__clbEarlyState[sid]=st;'
            . 'chosen=st.v;'
            . '}'
            . 'if(chosen==="v2"){'
            . 'var lk=document.createElement("link");'
            . 'lk.rel="preload";lk.as="image";'
            . 'var prefSrc=null,wpSrc=null;if(s.v2.sources&&s.v2.sources.length){for(var qi=0;qi<s.v2.sources.length;qi++){var sq=s.v2.sources[qi];if(!sq||!sq.s)continue;if(!prefSrc&&sq.t==="image/avif"){prefSrc=sq;}if(!wpSrc&&sq.t==="image/webp"){wpSrc=sq;}}}'
            . 'var bestSrc=prefSrc||wpSrc;'
            . 'if(bestSrc){lk.setAttribute("imagesrcset",bestSrc.s);if(bestSrc.z||s.v2.sizes){lk.setAttribute("imagesizes",bestSrc.z||s.v2.sizes);}lk.type=bestSrc.t;}else{lk.href=s.v2.url;if(s.v2.srcset){lk.setAttribute("imagesrcset",s.v2.srcset);}if(s.v2.sizes){lk.setAttribute("imagesizes",s.v2.sizes);}}'
            . 'lk.setAttribute("fetchpriority","high");'
            . 'document.head.appendChild(lk);'
            . 'preloaded++;'
            . '}'
            . '}'
            . '})();';
        wp_add_inline_script(
            'clickably-frontend',
            'window.ClickablyFront = ' . (wp_json_encode($config) ?: '{}') . ';' . $early_preload_js,
            'before'
        );
    }

    public function enqueue_frontend_assets() {
        if (is_admin() || is_feed() || is_embed()) {
            return;
        }
        $this->load_active_slots();
        if (empty($this->active_slots_by_post)) {
            return;
        }

        // Two-stage FOUC guard: 0.45s pure-CSS reveal if JS never runs; once JS assigns v2, keep hidden until v2 preloads cleanly (never flash v1 to v2 visitors)
        $fouc_css = '@keyframes clbRevealFailsafe{to{opacity:1}}img[data-clickably-slot]:not([data-clickably-applied]):not([data-clickably-variant]){opacity:0;animation:clbRevealFailsafe 0s linear .45s forwards}img[data-clickably-applied="v2"]:not([data-clickably-variant]){opacity:0}img[data-clickably-variant]{opacity:1!important}';
        wp_register_style('clickably-fouc-guard', false, [], CLICKABLY_VERSION);
        wp_enqueue_style('clickably-fouc-guard');
        wp_add_inline_style('clickably-fouc-guard', $fouc_css);

        // Identify posts present in the current main query so <head> only preloads v2 for cards on this page.
        $main_query_pid_set = [];
        global $wp_query;
        if (isset($wp_query) && !empty($wp_query->posts) && is_array($wp_query->posts)) {
            $queried_id = is_singular() ? intval(get_queried_object_id()) : 0;
            foreach ($wp_query->posts as $qp) {
                $qpid = ($qp instanceof WP_Post) ? intval($qp->ID) : intval($qp);
                if ($qpid > 0 && !($queried_id > 0 && $this->is_cards_only_mode() && $qpid === $queried_id)) {
                    $main_query_pid_set[$qpid] = true;
                }
            }
        }

        $fallback_slots = [];
        $slot_map       = [];
        $preload_count  = 0;
        foreach ($this->active_slots_by_post as $s) {
            $should_preload = ($preload_count < 8) && !empty($main_query_pid_set[$s['post_id']]);
            if ($should_preload) {
                $preload_count++;
            }
            $fallback_slots[] = [
                'post_id' => $s['post_id'],
                'slot_id' => $s['slot_id'],
                'att_id'  => $s['att_id'],
                'v1_base' => $s['v1_base'],
            ];
            $slot_map[$s['slot_id']] = [
                'post_id'   => $s['post_id'],
                'post_url'  => $s['post_url'],
                'post_path' => $s['post_path'],
                'p1'        => $s['p1'],
                'preload'   => $should_preload,
                'v1'        => [
                    'url'    => $s['v1_url'],
                    'srcset' => $s['v1_srcset'],
                    'sizes'  => $s['v1_sizes'],
                ],
                'v2' => [
                    'url'     => $s['v2_url'],
                    'srcset'  => $s['v2_srcset'],
                    'sizes'   => $s['v2_sizes'],
                    'sources' => !empty($s['v2_sources']) ? $s['v2_sources'] : [],
                ],
            ];
        }

        $this->enqueue_frontend_script_with_config($slot_map, $fallback_slots);
    }

    /* =========================================================================
     * Legacy [clickably_ab] Shortcode Compatibility
     * ========================================================================= */

    public function render_mab_shortcode($atts) {
        $atts    = shortcode_atts(['slot' => '', 'href' => ''], $atts, 'clickably_ab');
        $slot_id = sanitize_text_field($atts['slot']);
        if (!$this->is_valid_slot_id($slot_id) || !$this->is_connected()) {
            return '';
        }
        $slot_post_id = $this->find_post_id_by_slot($slot_id);
        if ($slot_post_id <= 0 || !$this->can_current_user_access_slot_post($slot_post_id)) {
            return '';
        }
        $href = esc_url(trim((string) $atts['href']));
        // Ensure frontend script is loaded without overwriting active card slotMap if already printed
        $this->enqueue_frontend_script_with_config([], []);
        $img = '<img src="" data-clickably-slot="' . esc_attr($slot_id) . '" style="max-width:100%;height:auto;" alt="" />';
        if ($href !== '') {
            return '<a href="' . $href . '" class="clickably-ab-wrap">' . $img . '</a>';
        }
        return '<span class="clickably-ab-wrap" role="button" tabindex="0" style="display:inline-block;cursor:pointer;">' . $img . '</span>';
    }
}

register_deactivation_hook(__FILE__, ['Clickably_Plugin', 'on_deactivate']);
new Clickably_Plugin();
