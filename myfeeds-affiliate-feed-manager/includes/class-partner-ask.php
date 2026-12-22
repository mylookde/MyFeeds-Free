<?php
/**
 * Partner ask: one notice that invites a site owner MyFeeds has been
 * working for to the partner programme (Marlon, 2026-12-22).
 *
 * Shown only on MyFeeds admin screens, only to admins, and only when all
 * of this holds:
 *   - MyFeeds has been on the site for 30 days (decide()),
 *   - at least one feed has synced products, the same test as the review ask,
 *   - no other MyFeeds question is on this screen and the last one was
 *     answered at least 14 days ago,
 *   - the owner has no partner link yet and, where the plugin can tell,
 *     has not applied.
 * "See the partner program" leads to the page with the programme; having
 * opened that page ends the notice, as do the X and "No thanks". "Maybe
 * later" waits 30 days. The other asks fire myfeeds_ask_shown when they
 * print and myfeeds_ask_answered when they are answered.
 *
 * Both plugins share this file but for its text domain; where it leads
 * and whether the owner has already applied are the
 * myfeeds_partner_ask_target and myfeeds_partner_ask_is_partner filters.
 * WordPress.org guideline 11: it can be dismissed and stays on the
 * plugin's own screens.
 */

if (!defined('ABSPATH')) {
    exit;
}

class MyFeeds_Partner_Ask {

    const OPTION      = 'myfeeds_partner_ask';
    const AJAX        = 'myfeeds_partner_ask';
    const MIN_DAYS    = 30;
    const GAP_DAYS    = 14;
    const SNOOZE_DAYS = 30;
    /** A screen whose id holds this is one of the plugin's own. */
    const SCREEN_MARK = 'myfeeds';
    /** The review ask's option; its start date counts as the plugin's. */
    const REVIEW_OPTION = 'myfeeds_review_ask';

    public static function init() {
        add_action('admin_init', array(__CLASS__, 'ensure_since'));
        add_action('current_screen', array(__CLASS__, 'note_target_seen'));
        add_action('admin_enqueue_scripts', array(__CLASS__, 'enqueue'));
        // After the other MyFeeds questions (10), so it knows whether one
        // of them is already on the screen.
        add_action('admin_notices', array(__CLASS__, 'maybe_render'), 20);
        add_action('wp_ajax_' . self::AJAX, array(__CLASS__, 'handle_action'));
        add_action('myfeeds_ask_answered', array(__CLASS__, 'note_other_answer'));
    }

    /**
     * Whether to ask, from facts only.
     *
     * @param array $state     the stored option: since, state ('', 'snoozed', 'done'), until, other_at
     * @param int   $now       current unix time
     * @param bool  $worked    a feed has synced products
     * @param bool  $partner   the owner has a partner link or has applied
     * @param bool  $other_now another MyFeeds ask is on this screen
     */
    public static function decide(array $state, $now, $worked, $partner, $other_now) {
        $since = (int) ($state['since'] ?? 0);
        if ($since <= 0 || !$worked || $partner || $other_now) {
            return false;
        }
        $kind = (string) ($state['state'] ?? '');
        if ($kind === 'done') {
            return false;
        }
        if ($kind === 'snoozed' && $now < (int) ($state['until'] ?? 0)) {
            return false;
        }
        if ($now - $since < self::MIN_DAYS * DAY_IN_SECONDS) {
            return false;
        }
        $other_at = (int) ($state['other_at'] ?? 0);
        if ($other_at > 0 && $now - $other_at < self::GAP_DAYS * DAY_IN_SECONDS) {
            return false;
        }
        return true;
    }

    /** @return array the stored state, never anything but an array */
    public static function state() {
        $data = get_option(self::OPTION, array());
        return is_array($data) ? $data : array();
    }

    private static function save(array $data) {
        update_option(self::OPTION, $data, false);
    }

    /**
     * The clock starts the first time an admin screen loads with this
     * version, or earlier where the review ask already knows the plugin
     * has been here longer.
     */
    public static function ensure_since() {
        $data = self::state();
        if (!empty($data['since'])) {
            return;
        }
        $since  = time();
        $review = get_option(self::REVIEW_OPTION, array());
        if (is_array($review) && !empty($review['since']) && (int) $review['since'] < $since) {
            $since = (int) $review['since'];
        }
        $data['since'] = $since;
        $data['state'] = isset($data['state']) ? (string) $data['state'] : '';
        self::save($data);
    }

    /** Another ask was answered: the next one waits GAP_DAYS. */
    public static function note_other_answer() {
        $data = self::state();
        $data['other_at'] = time();
        self::save($data);
    }

    /**
     * Where the button leads: the page with the programme, by default the
     * one under Settings; the filter can name another.
     *
     * @return array{url:string,page:string}
     */
    public static function target() {
        $target = array('url' => '', 'page' => '');
        if (class_exists('MyFeeds_Credit')) {
            $target = array('url' => MyFeeds_Credit::page_url(), 'page' => MyFeeds_Credit::PAGE);
        }
        $target = apply_filters('myfeeds_partner_ask_target', $target);
        return array(
            'url'  => is_array($target) && isset($target['url']) ? (string) $target['url'] : '',
            'page' => is_array($target) && isset($target['page']) ? (string) $target['page'] : '',
        );
    }

    private static function on_target_page() {
        $page = self::target()['page'];
        return $page !== '' && isset($GLOBALS['plugin_page']) && (string) $GLOBALS['plugin_page'] === $page;
    }

    /** Whoever has opened the programme's page knows it: no need to ask. */
    public static function note_target_seen() {
        if (!current_user_can('manage_options') || !self::on_target_page()) {
            return;
        }
        $data = self::state();
        if ((string) ($data['state'] ?? '') === 'done') {
            return;
        }
        $data['state'] = 'done';
        self::save($data);
    }

    /**
     * A feed with a completed sync and products, as the review ask asks.
     * The sample products are not MyFeeds working for the site (rule 21).
     */
    public static function has_worked() {
        $feeds = get_option('myfeeds_feeds', array());
        if (!is_array($feeds)) {
            return false;
        }
        foreach ($feeds as $feed) {
            if (class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_demo_feed($feed)) {
                continue;
            }
            if (is_array($feed) && !empty($feed['last_sync']) && (int) ($feed['product_count'] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    public static function is_partner() {
        $partner = class_exists('MyFeeds_Credit') && MyFeeds_Credit::settings()['partner_url'] !== '';
        return (bool) apply_filters('myfeeds_partner_ask_is_partner', $partner);
    }

    /** Everything but the other asks, which are only known once they print. */
    private static function may_show() {
        if (!current_user_can('manage_options') || self::target()['url'] === '' || self::on_target_page()) {
            return false;
        }
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || strpos((string) $screen->id, self::SCREEN_MARK) === false) {
            return false;
        }
        return self::decide(self::state(), time(), self::has_worked(), self::is_partner(), false);
    }

    public static function enqueue() {
        if (!self::may_show()) {
            return;
        }
        wp_enqueue_style('myfeeds-partner-ask', MYFEEDS_PLUGIN_URL . 'assets/partner-ask.css', array(), myfeeds_asset_ver('assets/partner-ask.css'));
        wp_enqueue_script('myfeeds-partner-ask', MYFEEDS_PLUGIN_URL . 'assets/partner-ask.js', array(), myfeeds_asset_ver('assets/partner-ask.js'), true);
    }

    public static function maybe_render() {
        if (did_action('myfeeds_ask_shown') || !self::may_show()) {
            return;
        }
        do_action('myfeeds_ask_shown', 'partner');
        echo '<div class="notice myfeeds-partner-ask" id="myfeeds-partner-ask"'
            . ' data-ajax="' . esc_url(admin_url('admin-ajax.php')) . '"'
            . ' data-nonce="' . esc_attr(wp_create_nonce(self::AJAX)) . '">';
        echo '<button type="button" class="myfeeds-pa-close" data-pa-action="done" aria-label="' . esc_attr__('Dismiss', 'myfeeds-affiliate-feed-manager') . '">&times;</button>';
        echo '<div class="myfeeds-pa-badge" aria-hidden="true">30%</div>';
        echo '<div class="myfeeds-pa-text">';
        echo '<p class="myfeeds-pa-title">' . esc_html__('Enjoying MyFeeds? Earn when other bloggers use it too.', 'myfeeds-affiliate-feed-manager') . '</p>';
        /* translators: %s: the partner's share of each payment, "30%" */
        echo '<p class="myfeeds-pa-body">' . esc_html(sprintf(__('Recommend MyFeeds to blogger friends or your readers and earn %s of every payment they make, renewals included.', 'myfeeds-affiliate-feed-manager'), '30%')) . '</p>';
        echo '<p class="myfeeds-pa-actions">';
        echo '<a class="myfeeds-pa-btn myfeeds-pa-primary" href="' . esc_url(self::target()['url']) . '">' . esc_html__('See the partner program', 'myfeeds-affiliate-feed-manager') . '</a>';
        echo '<button type="button" class="myfeeds-pa-btn myfeeds-pa-ghost" data-pa-action="snooze">' . esc_html__('Maybe later', 'myfeeds-affiliate-feed-manager') . '</button>';
        echo '<button type="button" class="myfeeds-pa-link" data-pa-action="done">' . esc_html__('No thanks', 'myfeeds-affiliate-feed-manager') . '</button>';
        echo '</p></div></div>';
    }

    public static function handle_action() {
        check_ajax_referer(self::AJAX);
        if (!current_user_can('manage_options')) {
            wp_send_json_error();
        }
        $what = isset($_POST['what']) ? sanitize_key(wp_unslash($_POST['what'])) : '';
        $data = self::state();
        if ($what === 'snooze') {
            $data['state'] = 'snoozed';
            $data['until'] = time() + self::SNOOZE_DAYS * DAY_IN_SECONDS;
        } else {
            $data['state'] = 'done';
        }
        self::save($data);
        wp_send_json_success();
    }
}
