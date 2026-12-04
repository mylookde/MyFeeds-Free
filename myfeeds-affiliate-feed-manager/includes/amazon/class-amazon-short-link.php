<?php
/**
 * An Amazon short link (amzn.to/..., link.amazon/..., a.co/...), read back
 * to the product page it stands for.
 *
 * SiteStripe hands out short links by default, so most Amazon associates
 * have nothing else in their posts. A short link names no product: only
 * the short-link service knows where it leads. So when the author adds
 * one in the block editor, the site asks that service, with redirects
 * off, and reads where it points. The Amazon page itself is never opened,
 * and only the hosts below are ever asked, at most MAX_HOPS times per
 * link. The answer is the plain product link
 * (https://<Amazon site>/<words>/dp/<ASIN>), which the editor reads like a
 * pasted one: the post keeps the ASIN, never the short link.
 *
 * Asked only from the editor (MyFeeds_Amazon_REST, edit_posts), never
 * while a page is shown.
 *
 * Shared by both plugins but for the text domain.
 */

if (!defined('ABSPATH')) {
    exit;
}

class MyFeeds_Amazon_Short_Link {

    const MAX_HOPS = 5;

    /** Enough for the head of a page that names its product there. */
    const MAX_BODY = 65536;

    /** @var callable|null fn(string $url): array{status:int,location:string,body:string}|WP_Error */
    private static $transport = null;

    /** The hosts of Amazon's short links: what the editor takes. */
    private static function hosts() {
        return array('amzn.to', 'amzn.eu', 'amzn.asia', 'a.co', 'link.amazon');
    }

    /**
     * The hosts a short link may pass through on its way to Amazon. Measured
     * 04.12.2026 on a real link.amazon link from a WordPress server:
     * link.amazon answers 302 to amzlinks.in (Button, Inc., an app-linking
     * service), which answers 302 to the Amazon product page.
     */
    private static function hop_hosts() {
        return array_merge(self::hosts(), array('amzlinks.in'));
    }

    /** Lets the suite answer as the short-link service. */
    public static function set_transport($transport) {
        self::$transport = is_callable($transport) ? $transport : null;
    }

    public static function is_short_link($url) {
        return self::on_hosts($url, self::hosts());
    }

    private static function on_hosts($url, $hosts) {
        $parts = wp_parse_url(self::with_scheme($url));
        if (!is_array($parts) || empty($parts['host']) || empty($parts['path']) || $parts['path'] === '/') {
            return false;
        }
        if (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) {
            return false;
        }
        $host = preg_replace('/^www\./', '', strtolower($parts['host']));
        return in_array($host, $hosts, true);
    }

    /**
     * Where a short link leads, as the plain product link.
     *
     * @param string $url
     * @return string|WP_Error
     */
    public static function resolve($url) {
        $url = self::with_scheme($url);
        if (!self::is_short_link($url)) {
            return new WP_Error('myfeeds_amazon_short_link', __('That is not an Amazon short link.', 'myfeeds-affiliate-feed-manager'), array('status' => 400));
        }

        for ($hop = 0; $hop < self::MAX_HOPS; $hop++) {
            $answer = self::fetch($url);
            if (is_wp_error($answer)) {
                return self::failed(self::outbound_blocked($url) ? 'blocked' : 'unreachable', 502);
            }

            $status = (int) $answer['status'];
            if ($status >= 300 && $status < 400 && $answer['location'] !== '') {
                $next = self::absolute($answer['location'], $url);
                $link = self::product_link($next);
                if ($link !== '') {
                    return $link;
                }
                if (self::on_hosts($next, self::hop_hosts())) {
                    $url = $next;
                    continue;
                }
                $link = self::find_product_link(rawurldecode($next));
                if ($link !== '') {
                    return $link;
                }
                return self::failed(self::is_amazon_host($next) ? 'not_one_product' : 'not_amazon', 422);
            }

            if ($status === 404 || $status === 410) {
                return self::failed('gone', 422);
            }

            // A service that answers with a page instead of a redirect
            // still names the product in it (canonical, og:url, refresh).
            if ($status >= 200 && $status < 300) {
                $link = self::find_product_link((string) $answer['body']);
                if ($link !== '') {
                    return $link;
                }
            }

            return self::failed('unread', 422);
        }

        return self::failed('unread', 422);
    }

    /**
     * An Amazon product page's address, reduced to what the editor reads:
     * https://<Amazon site>/<the link's own words>/dp/<ASIN>. Nothing of
     * the query (a partner tag, tracking) comes along. '' when the address
     * is not one Amazon product.
     *
     * @param string $url
     * @return string
     */
    public static function product_link($url) {
        $parts = wp_parse_url((string) $url);
        if (!is_array($parts) || empty($parts['host']) || empty($parts['path'])) {
            return '';
        }
        if (!self::is_amazon_host($url)) {
            return '';
        }
        if (!preg_match('#/(?:dp|gp/product|gp/aw/d|exec/obidos/ASIN|o/ASIN)/([A-Za-z0-9]{10})(?:[/?\#;]|$)#', $parts['path'], $m)) {
            return '';
        }

        $host  = preg_replace('/^(?:www|smile|m)\./', '', strtolower($parts['host']));
        $words = '';
        if (preg_match('#^/(?:-/[a-z]{2}/)?([^/]+)/(?:dp|gp/product)/#', $parts['path'], $w) && strpos($w[1], '=') === false) {
            $words = rawurlencode(rawurldecode($w[1]));
        }

        return 'https://www.' . $host . '/' . ($words !== '' ? $words . '/' : '') . 'dp/' . strtoupper($m[1]);
    }

    private static function is_amazon_host($url) {
        $host = wp_parse_url((string) $url, PHP_URL_HOST);
        return is_string($host) && (bool) preg_match('/^(?:(?:www|smile|m)\.)?amazon\.(?:[a-z]{2,3}|com?\.[a-z]{2})$/', strtolower($host));
    }

    /** The first Amazon product address in a text (a page, a redirect's own address). */
    private static function find_product_link($text) {
        $text = str_replace(array('\\/', '&amp;', '&#038;', '&#x2F;', '&#47;'), array('/', '&', '&', '/', '/'), (string) $text);
        if (!preg_match_all('#https?://(?:(?:www|smile|m)\.)?amazon\.[a-z.]{2,7}/[^\s"\'<>\\\\]+#i', $text, $m)) {
            return '';
        }
        foreach ($m[0] as $candidate) {
            $link = self::product_link($candidate);
            if ($link !== '') {
                return $link;
            }
        }
        return '';
    }

    /** @return array{status:int,location:string,body:string}|WP_Error */
    private static function fetch($url) {
        if (self::$transport !== null) {
            $answer = call_user_func(self::$transport, $url);
        } else {
            $response = wp_safe_remote_get($url, array(
                'timeout'             => 10,
                'redirection'         => 0,
                'limit_response_size' => self::MAX_BODY,
            ));
            if (is_wp_error($response)) {
                return $response;
            }
            $answer = array(
                'status'   => wp_remote_retrieve_response_code($response),
                'location' => wp_remote_retrieve_header($response, 'location'),
                'body'     => wp_remote_retrieve_body($response),
            );
        }
        if (is_wp_error($answer) || !is_array($answer)) {
            return is_wp_error($answer) ? $answer : new WP_Error('myfeeds_amazon_short_link', 'no answer');
        }
        $location = isset($answer['location']) ? $answer['location'] : '';
        if (is_array($location)) {
            $location = (string) end($location);
        }
        return array(
            'status'   => isset($answer['status']) ? (int) $answer['status'] : 0,
            'location' => trim((string) $location),
            'body'     => isset($answer['body']) ? substr((string) $answer['body'], 0, self::MAX_BODY) : '',
        );
    }

    private static function with_scheme($url) {
        $url = trim((string) $url);
        return ($url === '' || preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)) ? $url : 'https://' . $url;
    }

    /** A Location header can be relative (/d/abc); it is relative to the link that sent it. */
    private static function absolute($location, $base) {
        if (preg_match('#^https?://#i', $location)) {
            return $location;
        }
        $parts = wp_parse_url($base);
        $root  = (isset($parts['scheme']) ? $parts['scheme'] : 'https') . '://' . (isset($parts['host']) ? $parts['host'] : '');
        if (strpos($location, '//') === 0) {
            return (isset($parts['scheme']) ? $parts['scheme'] : 'https') . ':' . $location;
        }
        if (strpos($location, '/') === 0) {
            return $root . $location;
        }
        $path = isset($parts['path']) ? $parts['path'] : '/';
        return $root . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    /**
     * WP_HTTP_BLOCK_EXTERNAL fails the request with a message that says
     * nothing about what to change; the author is told the constant.
     */
    private static function outbound_blocked($url) {
        if (!defined('WP_HTTP_BLOCK_EXTERNAL') || !WP_HTTP_BLOCK_EXTERNAL) {
            return false;
        }
        $host       = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        $accessible = defined('WP_ACCESSIBLE_HOSTS') ? strtolower((string) WP_ACCESSIBLE_HOSTS) : '';
        return $host === '' || strpos($accessible, $host) === false;
    }

    /** What the author is told, and what to do instead. */
    private static function failed($why, $status) {
        $messages = array(
            'blocked'         => sprintf(
                /* translators: %s: PHP constant name */
                __('This site blocks outgoing requests (%s), so it cannot read short links. Open the link and copy the address from the browser bar.', 'myfeeds-affiliate-feed-manager'),
                'WP_HTTP_BLOCK_EXTERNAL'
            ),
            'unreachable'     => __('Amazon\'s short-link service did not answer. Try again, or open the link and copy the address from the browser bar.', 'myfeeds-affiliate-feed-manager'),
            'gone'            => __('This short link leads nowhere. Check that it is complete, or open the product on Amazon and copy its address.', 'myfeeds-affiliate-feed-manager'),
            'not_one_product' => __('This short link leads to an Amazon page that is not one product, such as a list or a shop. Open the product there and copy its address.', 'myfeeds-affiliate-feed-manager'),
            'not_amazon'      => __('This short link does not lead to an Amazon product.', 'myfeeds-affiliate-feed-manager'),
            'unread'          => __('The short link did not say which product it leads to. Open it and copy the address from the browser bar instead.', 'myfeeds-affiliate-feed-manager'),
        );
        return new WP_Error('myfeeds_amazon_short_link', $messages[$why], array('status' => $status));
    }
}
