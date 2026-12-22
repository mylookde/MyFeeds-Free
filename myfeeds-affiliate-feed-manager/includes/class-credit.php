<?php
/**
 * "Made with MyFeeds": one small line under the first product block of a
 * post. The site owner switches it on; until then nothing is added.
 * WordPress.org guideline 10: a plugin puts no link or credit on the
 * public site unless its user asks for it.
 *
 * The line links to myfeeds.site, or to the owner's partner link once they
 * have one, so the readers it brings earn them a share.
 *
 * SEO (hard rule 20): no new address on the owner's site, one link per
 * post, nofollow, and sponsored when it is a partner link. A partner link
 * is only counted when the click carries the referring site, so it gets
 * no noreferrer and asks for the site's origin even where the site's own
 * policy would send none; nothing else of the page is sent.
 */

if (!defined('ABSPATH')) {
    exit;
}

class MyFeeds_Credit {

    const OPTION       = 'myfeeds_credit';
    const SAVE_ACTION  = 'myfeeds_save_credit';
    const HOME         = 'https://myfeeds.site/';
    const PARTNER_PAGE = 'https://myfeeds.site/affiliates/';
    const PARTNER_HOST = 'r.freemius.com';
    const BLOCKS       = array('myfeeds/product-picker', 'myfeeds/look');

    /** @var array<string,bool> where the line has been printed in this request */
    private static $shown = array();

    public static function init() {
        add_filter('render_block', array(__CLASS__, 'after_block'), 10, 2);
        add_action('admin_post_' . self::SAVE_ACTION, array(__CLASS__, 'handle_save'));
    }

    /** @return array{on:bool,partner_url:string} */
    public static function settings() {
        $stored = get_option(self::OPTION, array());
        if (!is_array($stored)) {
            $stored = array();
        }
        return array(
            'on'          => !empty($stored['on']),
            'partner_url' => isset($stored['partner_url']) ? self::partner_url((string) $stored['partner_url']) : '',
        );
    }

    /**
     * A partner link as the owner pastes it, cleaned, or '' when it is
     * not one. Only the redirect host the partner dashboard hands out:
     * the line says MyFeeds, so it may lead nowhere else.
     */
    public static function partner_url($raw) {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return '';
        }
        if (strpos($raw, '//') === 0) {
            $raw = 'https:' . $raw;
        } elseif (!preg_match('#^https?://#i', $raw)) {
            $raw = 'https://' . $raw;
        }
        $parts = wp_parse_url($raw);
        if (!is_array($parts) || empty($parts['host']) || strtolower($parts['host']) !== self::PARTNER_HOST) {
            return '';
        }
        $path = isset($parts['path']) ? $parts['path'] : '';
        if (!preg_match('#^/\d+/\d+(?:/[A-Za-z0-9._~-]+)*/?$#', $path)) {
            return '';
        }
        return 'https://' . self::PARTNER_HOST . $path;
    }

    /** render_block: the line after the first MyFeeds block of a post. */
    public static function after_block($html, $block) {
        if (!is_string($html) || trim($html) === '' || !is_array($block) || empty($block['blockName'])) {
            return $html;
        }
        if (!in_array($block['blockName'], self::BLOCKS, true)) {
            return $html;
        }
        return $html . self::line();
    }

    /** The line, once per post; '' when it is off or already there. */
    public static function line() {
        $settings = self::settings();
        if (!$settings['on'] || self::off_the_page()) {
            return '';
        }
        $key = (function_exists('in_the_loop') && in_the_loop()) ? 'post-' . (int) get_the_ID() : 'page';
        if (isset(self::$shown[$key])) {
            return '';
        }
        self::$shown[$key] = true;

        $partner = $settings['partner_url'];
        $url     = $partner !== '' ? $partner : self::HOME;
        $rel     = $partner !== '' ? 'sponsored nofollow noopener' : 'nofollow noopener';
        $policy  = $partner !== '' ? ' referrerpolicy="strict-origin-when-cross-origin"' : '';

        return '<p class="myfeeds-credit" style="margin:6px 0 0;font-size:12px;line-height:1.4;text-align:right;opacity:.65">'
            . '<a href="' . esc_url($url) . '" target="_blank" rel="' . esc_attr($rel) . '"' . $policy
            . ' style="color:inherit;text-decoration:none">'
            . esc_html__('Made with MyFeeds', 'myfeeds-affiliate-feed-manager')
            . '</a></p>';
    }

    /** The editor, feeds and admin requests show the blocks without it. */
    private static function off_the_page() {
        if (is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return true;
        }
        return function_exists('is_feed') && is_feed();
    }

    /**
     * The settings on the feeds screen.
     *
     * @param array $door where an owner becomes a partner: url, new_tab,
     *                    and status ('', 'pending' or 'active') when it is known
     */
    public static function render_card($door) {
        if (!current_user_can('manage_options')) {
            return;
        }
        $door     = wp_parse_args(is_array($door) ? $door : array(), array('url' => self::PARTNER_PAGE, 'new_tab' => true, 'status' => ''));
        $settings = self::settings();
        $notice   = isset($_GET['myfeeds_credit']) ? sanitize_key(wp_unslash($_GET['myfeeds_credit'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the notice to show after a save, changes nothing
        $partner  = $settings['partner_url'];

        echo '<div class="card myfeeds-credit-card" id="myfeeds-credit" style="max-width:720px;margin-top:24px">';
        echo '<h3>' . esc_html__('Made with MyFeeds', 'myfeeds-affiliate-feed-manager') . '</h3>';

        if ($notice === 'saved') {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('Saved.', 'myfeeds-affiliate-feed-manager') . '</p></div>';
        } elseif ($notice === 'bad_link') {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('That is not a partner link. A partner link starts with https://r.freemius.com/.', 'myfeeds-affiliate-feed-manager') . '</p></div>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SAVE_ACTION) . '">';
        wp_nonce_field(self::SAVE_ACTION);

        echo '<p><label><input type="checkbox" name="myfeeds_credit_on" value="1"' . ($settings['on'] ? ' checked' : '') . '> ';
        echo esc_html__('Show “Made with MyFeeds” under your product cards', 'myfeeds-affiliate-feed-manager') . '</label></p>';
        echo '<p class="description">' . esc_html__('A small line under the first product block of a post. Readers who click it find MyFeeds, the plugin you use.', 'myfeeds-affiliate-feed-manager') . '</p>';

        /* translators: %s: the partner's share of each payment, "30%" */
        echo '<h4 style="margin:18px 0 6px">' . esc_html(sprintf(__('Earn %s of every payment when readers sign up through your line.', 'myfeeds-affiliate-feed-manager'), '30%')) . '</h4>';
        if ($door['status'] === 'pending') {
            echo '<p>' . esc_html__('Your application is with us. You\'ll get an email once it\'s approved.', 'myfeeds-affiliate-feed-manager') . '</p>';
        } elseif ($door['status'] === 'active') {
            echo '<p>' . esc_html($partner !== ''
                ? __('You\'re a partner. Your line now uses your partner link.', 'myfeeds-affiliate-feed-manager')
                : __('You\'re a partner. Paste your partner link below and your line uses it.', 'myfeeds-affiliate-feed-manager')) . '</p>';
        }
        if ($door['status'] !== 'active' && $door['status'] !== 'pending') {
            echo '<p><a class="button" href="' . esc_url($door['url']) . '"' . (!empty($door['new_tab']) ? ' target="_blank" rel="noopener"' : '') . '>'
                . esc_html__('Become a partner', 'myfeeds-affiliate-feed-manager') . '</a></p>';
        }

        echo '<p><label for="myfeeds-credit-partner"><strong>' . esc_html__('Your partner link', 'myfeeds-affiliate-feed-manager') . '</strong></label><br>';
        echo '<input type="url" class="regular-text" id="myfeeds-credit-partner" name="myfeeds_credit_partner" value="' . esc_attr($partner) . '" placeholder="https://r.freemius.com/…"></p>';
        echo '<p class="description">' . esc_html__('You\'ll find it in your partner dashboard once you\'re approved. Like any affiliate link, mention it in your disclosure.', 'myfeeds-affiliate-feed-manager') . '</p>';

        echo '<p><button type="submit" class="button button-primary">' . esc_html__('Save', 'myfeeds-affiliate-feed-manager') . '</button></p>';
        echo '</form></div>';
    }

    public static function handle_save() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You are not allowed to change this.', 'myfeeds-affiliate-feed-manager'));
        }
        check_admin_referer(self::SAVE_ACTION);

        $before = self::settings();
        $raw    = isset($_POST['myfeeds_credit_partner']) ? sanitize_text_field(wp_unslash($_POST['myfeeds_credit_partner'])) : '';
        $url    = self::partner_url($raw);
        $bad    = $raw !== '' && $url === '';

        update_option(self::OPTION, array(
            'on'          => !empty($_POST['myfeeds_credit_on']),
            'partner_url' => $bad ? $before['partner_url'] : $url,
        ), true);

        $back = wp_get_referer();
        if (!$back) {
            $back = admin_url('admin.php?page=myfeeds-feeds');
        }
        wp_safe_redirect(add_query_arg('myfeeds_credit', $bad ? 'bad_link' : 'saved', remove_query_arg('myfeeds_credit', $back)) . '#myfeeds-credit');
        exit;
    }
}
