<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Feed Manager Class
 * Manages product feeds from affiliate networks with enhanced gender-aware search
 * 
 * Version: 3.0 - Clean rebuild with PHP 5.6+ compatibility
 * Date: June 2025
 */
class MyFeeds_Feed_Manager {
    
    const OPTION_KEY = 'myfeeds_feeds';
    const INDEX_FILE = 'myfeeds-feed-index.json';
    /** Feed entries kept unchanged, out of the list, when a site holds more than one source. */
    const SET_ASIDE_OPTION = 'myfeeds_feeds_set_aside';
    /**
     * Set once the live rows of every entry set aside are archived. Read on
     * every request that may import, so it is autoloaded and costs nothing.
     */
    const ROWS_ARCHIVED_FLAG = 'myfeeds_set_aside_rows_archived';
    /**
     * Set once this plugin has ended the Rakuten fetches it found on a
     * site (keep_one_source()). Autoloaded: read on every request that
     * may import.
     */
    const LEFT_FETCHES_FLAG = 'myfeeds_left_fetches_ended';

    private $smart_mapper;

    public function __construct($smart_mapper) {
        $this->smart_mapper = $smart_mapper;
    }

    /**
     * Persist the feed entry as the list.
     *
     * Never over entries a network's API wrote: the list would keep the
     * one entry and lose every advertiser of that source. The save paths
     * turn such a request down before it gets here (save_refusal()); this
     * holds for any other caller.
     *
     * @return bool Whether the entry was stored.
     */
    public function save_feed(array $entry) {
        $list = get_option(self::OPTION_KEY, array());
        foreach (is_array($list) ? $list : array() as $have) {
            if (self::is_snapshot_entry($have)) {
                myfeeds_log('Feeds: "' . (string) ($entry['name'] ?? '') . '" was not saved; the list holds the entries of a network\'s API, which a feed must not replace.', 'error');
                return false;
            }
        }
        update_option(self::OPTION_KEY, array($entry));
        return true;
    }

    /**
     * Return feeds that should be visible in editor/list UIs.
     * Drops stale entries (empty name or url) and self-heals the option
     * so the next read is consistent. A list with more than one product
     * source keeps one and sets the others aside (keep_one_source()).
     */
    public static function get_displayable_feeds() {
        self::keep_one_source();
        $raw = get_option(self::OPTION_KEY, array());
        if (!is_array($raw)) {
            return array();
        }
        $valid = array();
        foreach ($raw as $entry) {
            if (!self::is_listed_entry($entry)) continue;
            $valid[] = $entry;
        }
        $valid = array_values($valid);
        if (count($valid) !== count($raw)) {
            update_option(self::OPTION_KEY, $valid);
        }
        return $valid;
    }

    /** An entry the feed list can show: it has a name and a URL. */
    private static function is_listed_entry($entry) {
        if (!is_array($entry)) {
            return false;
        }
        $name = isset($entry['name']) ? trim((string) $entry['name']) : '';
        $url  = isset($entry['url'])  ? trim((string) $entry['url'])  : '';
        return $name !== '' && $url !== '';
    }

    /**
     * This plugin keeps one product source up to date. A list that holds
     * more - the feeds of an earlier setup with the other MyFeeds plugin -
     * keeps one source and sets every other entry aside, unchanged, in
     * myfeeds_feeds_set_aside: nothing about them is lost, and the plugin
     * that wrote them takes them back.
     *
     * A feed this plugin imports from a link or a file comes first; the
     * entries of a network's API stay together, and only where no such
     * feed is. Of several, the one with the most products placed in posts
     * stays (the first on a tie, which is the one an older version kept).
     * A list of one is never touched, except when the site comes back from
     * the other MyFeeds plugin and Amazon's API holds more placed products.
     *
     * Amazon's API leaves no entry in the list. It contends only when the
     * plugin is activated - the way back from the other MyFeeds plugin -
     * while the site's choice of it is open (MyFeeds_Source_Rules), with
     * its partner tag and credentials stored and at least one Amazon
     * product placed. It wins with more placed products than the source
     * the list keeps, never on a tie; then every entry goes aside and it is
     * chosen. Where the list cannot go aside on that request (below), it is
     * set aside itself, and the note on the Feeds screen offers it. Losing,
     * or not contending, takes Amazon's data off the site
     * (MyFeeds_Source_Rules::release()); the credentials stay. An update is
     * no activation: there it never contends, and a list of one stays
     * exactly as it was. Chosen beside a source of the list, it is set
     * aside by the next request that runs this: one that may import (the
     * admin, cron, WP-CLI) or shows the list.
     *
     * Until 1.1.0 the list was cut to its first entry instead, and every
     * other feed was gone for good.
     *
     * Their products stay in the table, ids and all, so the feeds come
     * back whole: the live ones are archived (out of the search; what a
     * post shows renders as it was, rule 12), and the orphan sweep leaves
     * a feed set aside alone (MyFeeds_DB_Manager::set_aside_feed_ids()).
     *
     * Nothing is set aside while an import runs - the importer addresses
     * the list by key - nor before the reset of archived rows has run,
     * which would turn the rows archived here into unavailable ones. Both
     * are tried again on the next request.
     *
     * A Rakuten fetch the other plugin left running - a new advertiser
     * still pending, a refresh - is stopped on activation, whenever
     * something was set aside, and on the first request that runs this
     * code on a site (an update is no activation, and earlier releases let
     * such a fetch be), unless Rakuten is the source that stayed: the
     * nightly pass would otherwise finish it with the stored connection
     * and make Rakuten the source without a click. That first request is
     * once per site, not once per update: a later update would end the
     * site's own first fetch, which runs while the site has no source yet.
     *
     * @param bool $at_activation The plugin is being activated: the moment
     *                            a site comes back from the other MyFeeds
     *                            plugin, which may have changed the list and
     *                            the rows since this one last looked.
     * @return int How many entries were set aside.
     */
    public static function keep_one_source($at_activation = false) {
        $moved = self::keep_one_source_now($at_activation);
        $first = !get_option(self::LEFT_FETCHES_FLAG);
        if (($at_activation || $moved > 0 || $first) && !MyFeeds_Source_Rules::runs('api', 'rakuten')
            && class_exists('MyFeeds_Source_Fetcher')) {
            MyFeeds_Source_Fetcher::stop_all();
        }
        if ($first) {
            update_option(self::LEFT_FETCHES_FLAG, 1, true);
        }
        return $moved;
    }

    /**
     * keep_one_source() without what it does about Rakuten's fetches.
     *
     * @param bool $at_activation See keep_one_source().
     * @return int How many entries were set aside.
     */
    private static function keep_one_source_now($at_activation) {
        $healed = self::heal_set_aside_rows($at_activation);

        // Before the returns below for an empty list and a list of one: a
        // site of the other plugin that used nothing but Amazon's API has
        // an empty list, and stays with Amazon. Also where the rows could
        // not be archived yet: Amazon's API archives none then, and the
        // next request is no activation.
        $choice = get_option(MyFeeds_Source_Rules::AMAZON_CHOICE);
        $placed = null;
        if ($at_activation && self::amazon_choice_open($choice)) {
            $decided = self::let_amazon_contend($placed, $healed);
            if ($decided !== null) {
                return $decided;
            }
        }
        if (!$healed) {
            return 0;
        }
        if (!$at_activation && $choice === 'chosen' && self::amazon_choice_open($choice)) {
            self::set_amazon_aside_beside_the_list();
        }

        $moved = self::keep_one_list_source($placed);

        // The first request of this release that is no activation - an
        // update. Amazon's API does not contend there: it would take the
        // source of a site that runs a feed, without a click. What the
        // other plugin stored of it stays, unused. Asked as stored: the
        // door may have chosen it from another tab since.
        if (!$at_activation && $choice === false) {
            MyFeeds_Source_Rules::read_as_stored();
            if (get_option(MyFeeds_Source_Rules::AMAZON_CHOICE) === false) {
                MyFeeds_Source_Rules::release('amazon_api', 'not_chosen');
            }
        }
        return $moved;
    }

    /**
     * The entries of the list by the source they belong to, and the
     * sample products apart (no source; they stay only while nothing else
     * is there).
     *
     * @param array $raw The list.
     * @return array{0:array<string,int[]>,1:array<int,array>} [source => keys, key => sample entry]
     */
    private static function sources_in(array $raw) {
        $sources = array();
        $samples = array();
        foreach ($raw as $i => $entry) {
            if (!self::is_listed_entry($entry)) {
                continue;
            }
            if (class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_demo_feed($entry)) {
                $samples[$i] = $entry;
            } else {
                $sources[self::source_of($entry, $i)][] = $i;
            }
        }
        return array($sources, $samples);
    }

    /**
     * The source of the list that stays, and its placed products: a feed
     * this plugin imports first, a network's API only where there is none;
     * of several, the one with the most placed products, the first on a
     * tie.
     *
     * @param array      $raw     The list.
     * @param array      $sources sources_in()[0], not empty.
     * @param array|null $placed  placed_count_by_feed(), counted on demand
     *                            when there is more than one candidate.
     * @return array{0:string,1:int} [source, placed products]
     */
    private static function list_winner(array $raw, array $sources, &$placed) {
        $importable = array();
        foreach ($sources as $source => $keys) {
            if (strpos($source, 'feed:') === 0) {
                $importable[$source] = $keys;
            }
        }
        $candidates = !empty($importable) ? $importable : $sources;
        $keep = key($candidates);
        $best = 0;
        if (count($candidates) > 1 || $placed !== null) {
            if ($placed === null) {
                $placed = self::placed_count_by_feed();
            }
            $best = -1;
            foreach ($candidates as $source => $keys) {
                $count = 0;
                foreach ($keys as $i) {
                    $count += (int) ($placed[(int) ($raw[$i]['stable_id'] ?? 0)] ?? 0);
                }
                if ($count > $best) {
                    $best = $count;
                    $keep = $source;
                }
            }
        }
        return array($keep, max(0, $best));
    }

    /**
     * Step two: the list keeps one of its sources.
     *
     * @param array|null $placed placed_count_by_feed(), where it was counted already.
     * @return int How many entries were set aside.
     */
    private static function keep_one_list_source($placed = null) {
        $raw = get_option(self::OPTION_KEY, array());
        if (!is_array($raw) || empty($raw)) {
            return 0;
        }

        list($sources, $aside) = self::sources_in($raw);
        // One source, or nothing but the samples: nothing to choose.
        if (count($sources) === 0 || (count($sources) === 1 && count($aside) === 0)) {
            return 0;
        }
        if (self::import_running() || !self::archived_reset_done()) {
            return 0;
        }

        list($keep) = self::list_winner($raw, $sources, $placed);
        $kept = array();
        foreach ($sources as $source => $keys) {
            foreach ($keys as $i) {
                if ($source === $keep) {
                    $kept[] = $raw[$i];
                } else {
                    $aside[$i] = $raw[$i];
                }
            }
        }
        ksort($aside);

        $archived = self::put_aside($kept, $aside);
        $names = function ($entries) {
            return implode(', ', array_map(function ($e) {
                return '"' . (string) $e['name'] . '"';
            }, $entries));
        };
        myfeeds_log('Feeds: one product source per site - kept ' . $names($kept)
            . ', set aside ' . count($aside) . ' (' . $names($aside) . '); '
            . (int) $archived . ' of their live products archived, none deleted', 'info');
        return count($aside);
    }

    /**
     * The entries go aside and the list keeps the rest, in that order: if
     * the request ends in between, an entry is in both lists for a moment,
     * never in neither. Their live rows are archived.
     *
     * @param array $kept  What the list keeps.
     * @param array $aside What goes aside.
     * @return int|false Rows archived, false when the statement failed.
     */
    private static function put_aside(array $kept, array $aside) {
        $kept_aside = get_option(self::SET_ASIDE_OPTION, array());
        $kept_aside = is_array($kept_aside) ? array_values($kept_aside) : array();
        foreach ($aside as $entry) {
            if (!self::holds_entry($kept_aside, $entry)) {
                $kept_aside[] = $entry;
            }
        }
        update_option(self::SET_ASIDE_OPTION, $kept_aside, false);
        update_option(self::OPTION_KEY, array_values($kept));
        $archived = self::archive_rows_of($aside);
        if ($archived === false) {
            // The flag says every entry set aside is archived; without it
            // the next request archives them.
            delete_option(self::ROWS_ARCHIVED_FLAG);
        } else {
            update_option(self::ROWS_ARCHIVED_FLAG, 1, true);
        }
        return $archived;
    }

    /**
     * Is the site's choice of Amazon's API open: never made by this plugin
     * (the other MyFeeds plugin drops it when it takes the site back), or
     * made while a list source has come in beside it since - the other
     * plugin's releases before it dropped the choice.
     *
     * @param mixed $choice The stored choice, false when there is none.
     * @return bool
     */
    private static function amazon_choice_open($choice) {
        if ($choice === false) {
            return true;
        }
        if ($choice !== 'chosen') {
            return false;
        }
        $raw = get_option(self::OPTION_KEY, array());
        return is_array($raw) && !empty(self::sources_in($raw)[0]);
    }

    /**
     * Amazon's API chosen while a source of the list stands beside it: a
     * feed saved in another tab while Amazon's door chose it. The list is
     * the source; left so, Amazon's API would become it the moment the list
     * is empty, without a click. The next request that runs this and is no
     * activation sets it aside, decided as stored, and the note on the
     * Feeds screen offers it again. A visitor's page view does not run it;
     * Amazon's API is no source there either way.
     */
    private static function set_amazon_aside_beside_the_list() {
        MyFeeds_Source_Rules::read_as_stored();
        $choice = get_option(MyFeeds_Source_Rules::AMAZON_CHOICE);
        if ($choice === 'chosen' && self::amazon_choice_open($choice)) {
            MyFeeds_Source_Rules::release('amazon_api', 'set_aside');
            myfeeds_log('Feeds: one product source per site - Amazon\'s API stood chosen beside the list\'s source and is set aside', 'info');
        }
    }

    /**
     * Amazon's API against the list, on activation (steps three and four).
     * Counted once, from the same read of the site's content the feeds are
     * counted from (MyFeeds_Batch_Importer::placements()).
     *
     * Winning while the list cannot go aside - an import runs, or the rows
     * cannot be archived yet - it is set aside, as when it loses: the next
     * request is no activation and would not let it contend again. The
     * note on the Feeds screen offers it.
     *
     * @param array|null $placed     Set to placed_count_by_feed() where it was counted.
     * @param bool       $may_archive The rows set aside earlier are archived (heal_set_aside_rows()).
     * @return int|null Entries set aside when Amazon's API won; null when
     *                  the list stays the source.
     */
    private static function let_amazon_contend(&$placed, $may_archive) {
        $amazon = 0;
        if (class_exists('MyFeeds_Amazon_Credentials') && MyFeeds_Amazon_Credentials::is_configured()) {
            $amazon = self::placed_amazon_count();
            // The count walked every post. Decided on the list and the
            // choice as they are stored now: another request may have
            // connected a source meanwhile.
            MyFeeds_Source_Rules::read_as_stored();
            if (!self::amazon_choice_open(get_option(MyFeeds_Source_Rules::AMAZON_CHOICE))) {
                return null;
            }
        }
        if ($amazon === 0) {
            MyFeeds_Source_Rules::release('amazon_api', 'not_chosen');
            return null;
        }

        $raw = get_option(self::OPTION_KEY, array());
        $raw = is_array($raw) ? $raw : array();
        list($sources, $samples) = self::sources_in($raw);
        if (!empty($sources)) {
            $placed = self::placed_count_by_feed();
            list(, $best) = self::list_winner($raw, $sources, $placed);
            if ($amazon <= $best) {
                MyFeeds_Source_Rules::release('amazon_api', 'set_aside');
                return null;
            }
            if (!$may_archive || self::import_running() || !self::archived_reset_done()) {
                MyFeeds_Source_Rules::release('amazon_api', 'set_aside');
                myfeeds_log('Feeds: one product source per site - Amazon\'s API had more placed products (' . $amazon
                    . '), but the list cannot be set aside now; Amazon\'s API is set aside and offered on the Feeds screen', 'info');
                return null;
            }
        }

        $aside = array();
        foreach ($sources as $keys) {
            foreach ($keys as $i) {
                $aside[$i] = $raw[$i];
            }
        }
        ksort($aside);
        $archived = !empty($aside) ? self::put_aside($samples, $aside) : 0;
        // The samples go here, with the first real source (rule 21).
        MyFeeds_Source_Rules::choose('amazon_api');
        if (class_exists('MyFeeds_Dead_Products')) {
            MyFeeds_Dead_Products::bust_cache();
        }
        myfeeds_log('Feeds: one product source per site - kept Amazon\'s API (' . $amazon . ' placed products), set aside '
            . count($aside) . '; ' . (int) $archived . ' of their live products archived, none deleted', 'info');
        return count($aside);
    }

    /**
     * Amazon products placed on the site: every id a place holds in a
     * picker's Amazon list or as a Look's Amazon point, once.
     *
     * @return int
     */
    private static function placed_amazon_count() {
        if (!class_exists('MyFeeds_Batch_Importer')) {
            return 0;
        }
        try {
            $read = MyFeeds_Batch_Importer::placements();
        } catch (\Throwable $e) {
            myfeeds_log('Feeds: could not read the placed Amazon products: ' . $e->getMessage(), 'error');
            return 0;
        }
        $ids = array();
        foreach ((array) ($read['places'] ?? array()) as $place) {
            foreach (array_keys((array) ($place['amazon'] ?? array())) as $id) {
                $ids[(string) $id] = true;
            }
        }
        return count($ids);
    }

    /**
     * Archives the live rows of entries that are set aside already. A test
     * build of this release set feeds aside before it archived anything, so
     * their rows stayed live: in the product search, in the count on the
     * Feeds screen, and the note there said they were out. No published
     * release set feeds aside without archiving. Before any early return of
     * keep_one_source(), so a list that is empty by now heals too.
     *
     * Once per site, under an autoloaded flag that keep_one_source()
     * keeps standing; on activation once more, since the other MyFeeds
     * plugin may have run in between.
     *
     * @param bool $again Look even though the flag is set.
     * @return bool False while the rows cannot be archived yet (the reset
     *              of archived rows has not run): nothing may be archived
     *              on this request.
     */
    private static function heal_set_aside_rows($again = false) {
        if (!$again && get_option(self::ROWS_ARCHIVED_FLAG)) {
            return true;
        }
        if (!class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::table_exists()) {
            return true;
        }
        $aside = get_option(self::SET_ASIDE_OPTION, array());
        if (is_array($aside) && !empty($aside)) {
            if (!self::archived_reset_done()) {
                return false;
            }
            $healed = self::archive_rows_of($aside);
            if ($healed === false) {
                return false;
            }
            if ($healed > 0) {
                myfeeds_log('Feeds: ' . $healed . ' live products of feeds set aside earlier archived; they had stayed in the product search', 'info');
            }
        }
        update_option(self::ROWS_ARCHIVED_FLAG, 1, true);
        return true;
    }

    /**
     * Has the reset of archived rows run (MyFeeds_Maintenance)? It runs
     * once, on init 5 - after keep_one_source_early() - and turns every
     * archived row into an unavailable one, which a post no longer shows.
     * Rows archived here before it would go with them, and the other
     * MyFeeds plugin brings back only archived rows. So it runs here
     * first; where it cannot run yet, nothing is archived.
     *
     * @return bool
     */
    private static function archived_reset_done() {
        if (!class_exists('MyFeeds_Maintenance') || get_option(MyFeeds_Maintenance::ARCHIVED_RESET_FLAG)) {
            return true;
        }
        if (!class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::table_exists()) {
            return true;
        }
        MyFeeds_Maintenance::reset_archived_from_deletions();
        return (bool) get_option(MyFeeds_Maintenance::ARCHIVED_RESET_FLAG);
    }

    /** An entry a network's API wrote: a snapshot this plugin cannot refresh. */
    private static function is_snapshot_entry($entry) {
        return is_array($entry) && !empty($entry['api']) && is_array($entry['api']);
    }

    /**
     * The source an entry belongs to, named as MyFeeds_Source_Rules names
     * it: a feed is a source of its own, the entries of a network's API
     * are one ('api:rakuten').
     *
     * @param array      $entry
     * @param int|string $key   Its key in the list.
     * @return string
     */
    private static function source_of($entry, $key) {
        if (!self::is_snapshot_entry($entry)) {
            return 'feed:' . $key;
        }
        $network = isset($entry['api']['network']) ? sanitize_key((string) $entry['api']['network']) : '';
        return 'api:' . ($network !== '' ? $network : 'other');
    }

    /**
     * The live rows of feeds set aside leave the product search - nothing
     * refreshes them here any more - without leaving the table: archived,
     * a card a post shows keeps rendering with its last values, and every
     * row keeps its id for the feed's way back. The samples are left to
     * the sweep, which takes them as before.
     *
     * @return int|false rows archived, false when the statement failed
     */
    private static function archive_rows_of(array $entries) {
        $ids = array();
        foreach ($entries as $entry) {
            if (!is_array($entry) || (class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_demo_feed($entry))) {
                continue;
            }
            $sid = (int) ($entry['stable_id'] ?? 0);
            if ($sid > 0 && !in_array($sid, $ids, true)) {
                $ids[] = $sid;
            }
        }
        if (empty($ids) || !class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::table_exists()) {
            return 0;
        }
        global $wpdb;
        $table = MyFeeds_DB_Manager::table_name();
        $ph    = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders + table name are safe
        $archived = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'archived' WHERE feed_id IN ({$ph}) AND status = 'active'",
            $ids
        ));
        if ($archived === false) {
            myfeeds_log('Feeds: the live products of the feeds set aside could not be archived, tried again on the next request: ' . (string) ($wpdb->last_error ?? ''), 'error');
            return false;
        }
        $archived = (int) $archived;
        delete_transient('myfeeds_active_count_cache');
        delete_transient('myfeeds_feed_counts_cache');
        if ($archived > 0) {
            if (class_exists('MyFeeds_Search_Engine')) {
                MyFeeds_Search_Engine::flush_query_caches();
            }
            // The content health card keeps its report for an hour.
            if (class_exists('MyFeeds_Dead_Products')) {
                MyFeeds_Dead_Products::bust_cache();
            }
        }
        return $archived;
    }

    /**
     * The rows archived when these entries were set aside are theirs
     * again: live, so search and picker see them before the import that
     * refreshes them. That import marks what the feed no longer has
     * (last_updated is left as it was for exactly that). The same
     * statement the other MyFeeds plugin runs when it brings entries back.
     *
     * @return int rows made live
     */
    public static function bring_rows_back(array $entries) {
        $ids = array();
        foreach ($entries as $entry) {
            $sid = is_array($entry) ? (int) ($entry['stable_id'] ?? 0) : 0;
            if ($sid > 0) {
                $ids[] = $sid;
            }
        }
        if (empty($ids) || !class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::table_exists()) {
            return 0;
        }
        global $wpdb;
        $table = MyFeeds_DB_Manager::table_name();
        $ph    = implode(',', array_fill(0, count($ids), '%d'));
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders + table name are safe
        $live = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET status = 'active' WHERE feed_id IN ({$ph}) AND status = 'archived'",
            $ids
        ));
        delete_transient('myfeeds_active_count_cache');
        delete_transient('myfeeds_feed_counts_cache');
        if ($live > 0 && class_exists('MyFeeds_Search_Engine')) {
            MyFeeds_Search_Engine::flush_query_caches();
        }
        return $live;
    }

    /** The same entry by its stable_id, or by its URL where it has none. */
    private static function holds_entry(array $list, array $entry) {
        $sid = (int) ($entry['stable_id'] ?? 0);
        $url = trim((string) ($entry['url'] ?? ''));
        foreach ($list as $have) {
            if (!is_array($have)) {
                continue;
            }
            if ($sid > 0 && (int) ($have['stable_id'] ?? 0) === $sid) {
                return true;
            }
            if ($sid === 0 && $url !== '' && trim((string) ($have['url'] ?? '')) === $url) {
                return true;
            }
        }
        return false;
    }

    /**
     * Placed products per feed (stable_id => count): every product a place
     * shows, from the one read of the site's content a request makes
     * (MyFeeds_Batch_Importer::placements(), as the delete path reads it).
     *
     * @return array<int,int>
     */
    private static function placed_count_by_feed() {
        if (!class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::table_exists()) {
            return array();
        }
        $ids = MyFeeds_DB_Manager::placed_product_ids();
        if (empty($ids)) {
            return array();
        }
        global $wpdb;
        $table  = MyFeeds_DB_Manager::table_name();
        $counts = array();
        foreach (array_chunk($ids, 500) as $chunk) {
            $ph   = implode(',', array_fill(0, count($chunk), '%s'));
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders + table name are safe
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT feed_id, COUNT(DISTINCT external_id) AS placed FROM {$table} WHERE external_id IN ({$ph}) GROUP BY feed_id",
                $chunk
            ), ARRAY_A);
            foreach ((array) $rows as $row) {
                $feed = (int) $row['feed_id'];
                $counts[$feed] = ($counts[$feed] ?? 0) + (int) $row['placed'];
            }
        }
        return $counts;
    }

    /**
     * On a request that may import - the admin, cron, WP-CLI - before
     * anything reads the list. A visitor's page view never pays for it.
     */
    public static function keep_one_source_early() {
        $may_import = is_admin()
            || (function_exists('wp_doing_cron') && wp_doing_cron())
            || (defined('WP_CLI') && WP_CLI);
        if ($may_import) {
            self::keep_one_source(false);
        }
    }
    
    public function init() {
        // Before the importer's hooks and Action Scheduler (init 1 and 10).
        add_action('init', array(__CLASS__, 'keep_one_source_early'), 0);

        // Admin hooks
        add_action('admin_menu', array($this, 'register_admin_pages'));
        add_action('admin_post_myfeeds_save_feed', array($this, 'handle_save_feed'));
        add_action('admin_post_myfeeds_test_feed', array($this, 'handle_test_feed'));
        add_action('admin_post_myfeeds_rebuild_index', array($this, 'handle_rebuild_index'));
        add_action('admin_post_myfeeds_regenerate_mappings', array($this, 'handle_regenerate_mappings'));
        add_action('wp_ajax_myfeeds_rebuild_index', array($this, 'ajax_rebuild_index'));
        add_action('wp_ajax_myfeeds_get_mapping_quality', array($this, 'ajax_get_mapping_quality'));
        add_action('wp_ajax_myfeeds_save_feed_ajax', array($this, 'handle_save_feed_ajax'));
        add_action('wp_ajax_myfeeds_get_feed_status', array($this, 'ajax_get_feed_status'));
        add_action('wp_ajax_myfeeds_reimport_feed', array($this, 'ajax_reimport_feed'));
        add_action('wp_ajax_myfeeds_delete_feed', array($this, 'ajax_delete_feed'));
        add_action('wp_ajax_myfeeds_get_header_stats', array($this, 'ajax_get_header_stats'));
        
        // REST API
        add_action('rest_api_init', array($this, 'register_rest_routes'));
        
        // REMOVED: Daily cron was overwriting correct product counts with partial-download values.
        // Quick Sync (active products) and Weekly Full Import (all products) handle updates correctly
        // via Action Scheduler with full streaming downloads.
        // add_action('myfeeds_daily_feed_index', array($this, 'rebuild_feed_index'));
        
        // Admin styles
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
    }
    
    /**
     * Per-file cache-buster for admin assets. Returns the file's
     * mtime so a single CSS/JS tweak invalidates the browser cache
     * without having to bump MYFEEDS_VERSION (which is reserved for
     * wp.org releases). Falls back to MYFEEDS_VERSION when the file
     * is missing — defensive guard, shouldn't trigger in practice.
     */
    private static function asset_version($relative_path) {
        $abs = MYFEEDS_PLUGIN_DIR . ltrim($relative_path, '/');
        if (file_exists($abs)) {
            return (string) filemtime($abs);
        }
        return defined('MYFEEDS_VERSION') ? MYFEEDS_VERSION : false;
    }

    public function enqueue_admin_scripts($hook) {
        if (strpos($hook, 'myfeeds') === false) {
            return;
        }

        // Cache-bust admin assets per-file via filemtime so polish
        // changes to a single .css / .js land in the browser between
        // wp.org releases — without bumping MYFEEDS_VERSION on every
        // tweak. Falls back to the constant if the file is missing
        // (defensive — should never happen in practice).
        $admin_css_ver = self::asset_version('assets/admin.css');
        $admin_js_ver  = self::asset_version('assets/admin.js');
        $feeds_css_ver = self::asset_version('assets/feed-manager.css');
        $feeds_js_ver  = self::asset_version('assets/feed-manager.js');

        // Shared admin bootstrap on every myfeeds screen
        wp_enqueue_style('myfeeds-admin', MYFEEDS_PLUGIN_URL . 'assets/admin.css', array(), $admin_css_ver);
        wp_enqueue_script('myfeeds-admin', MYFEEDS_PLUGIN_URL . 'assets/admin.js', array('jquery'), $admin_js_ver, true);
        wp_localize_script('myfeeds-admin', 'myfeedsAdmin', array(
            'nonce'   => wp_create_nonce('myfeeds_nonce'),
            'ajaxUrl' => admin_url('admin-ajax.php'),
        ));

        // Screen-specific assets for the main feeds page (formerly inline)
        if ($hook === 'toplevel_page_myfeeds-feeds') {
            wp_enqueue_style(
                'myfeeds-feed-manager',
                MYFEEDS_PLUGIN_URL . 'assets/feed-manager.css',
                array('myfeeds-admin'),
                $feeds_css_ver
            );
            wp_enqueue_script(
                'myfeeds-feed-manager',
                MYFEEDS_PLUGIN_URL . 'assets/feed-manager.js',
                array('jquery', 'myfeeds-admin'),
                $feeds_js_ver,
                true
            );

            global $wp_locale;
            $thousands_sep = $wp_locale ? $wp_locale->number_format['thousands_sep'] : ',';

            wp_localize_script('myfeeds-feed-manager', 'myfeedsFeeds', array(
                'feedsPageUrl' => admin_url('admin.php?page=myfeeds-feeds'),
                'thousandsSep' => $thousands_sep,
                'i18n'         => array(
                    'addNewFeed'          => __('Add New Feed', 'myfeeds-affiliate-feed-manager'),
                    'createFeed'          => __('Create Feed', 'myfeeds-affiliate-feed-manager'),
                    'editFeed'            => __('Edit Feed:', 'myfeeds-affiliate-feed-manager'),
                    'saveChanges'         => __('Save Changes', 'myfeeds-affiliate-feed-manager'),
                    'feedNameUrlRequired' => __('Feed name and URL are required.', 'myfeeds-affiliate-feed-manager'),
                    'feedFileRequired' => __('Choose a file to upload, or switch back to a feed URL.', 'myfeeds-affiliate-feed-manager'),
                    'savingChanges'       => __('Saving changes...', 'myfeeds-affiliate-feed-manager'),
                    'addingFeed'          => __('Adding feed...', 'myfeeds-affiliate-feed-manager'),
                    'unknownError'        => __('An unknown error occurred.', 'myfeeds-affiliate-feed-manager'),
                    'serverError'         => __('Server error. Please try again.', 'myfeeds-affiliate-feed-manager'),
                    'sourceChanged'       => __('This feed now comes from a new address or file. Your posts keep showing the products from the old one until it is imported again.', 'myfeeds-affiliate-feed-manager'),
                    'importNow'           => __('Import now', 'myfeeds-affiliate-feed-manager'),
                    'importLater'         => __('Later', 'myfeeds-affiliate-feed-manager'),
                ),
            ));
        }
    }
    
    public function register_admin_pages() {
        // Add error logging to debug
        myfeeds_log('MyFeeds Plugin: Registering admin pages...', 'debug');
        
        add_menu_page(
            'MyFeeds',              // Page title
            'MyFeeds',              // Menu title
            'manage_options',
            'myfeeds-feeds',
            array($this, 'render_feeds_page'),
            'dashicons-rss',
            60
        );
        
        myfeeds_log('MyFeeds Plugin: Admin pages registered successfully.', 'info');
    }
    
    /**
     * Render main feeds page with universal approach
     */
    public function render_feeds_page() {
        $feeds = self::get_displayable_feeds();

        // Handle messages
        $this->display_admin_messages();
        echo $this->set_aside_note_html($feeds); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped where it is built

        ?>
        <div class="wrap">
            <h1><?php esc_html_e('MyFeeds – Affiliate Feed Manager', 'myfeeds-affiliate-feed-manager'); ?></h1>
            
            <div class="myfeeds-intro-banner">
                <h2><?php esc_html_e('Affiliate Feed Manager', 'myfeeds-affiliate-feed-manager'); ?></h2>
                <p><?php esc_html_e('Import and manage affiliate product feeds from any network. Our smart mapping system automatically detects and maps all product fields.', 'myfeeds-affiliate-feed-manager'); ?></p>
                
                <div class="myfeeds-stats-row">
                    <div class="myfeeds-stat-item">
                        <span class="myfeeds-stat-number" id="myfeeds-active-feeds" data-testid="product-source"><?php echo esc_html(MyFeeds_Source_Rules::label()); ?></span>
                        <span class="myfeeds-stat-label"><?php esc_html_e('Product source', 'myfeeds-affiliate-feed-manager'); ?></span>
                    </div>
                    <div class="myfeeds-stat-item">
                        <span class="myfeeds-stat-number" data-testid="total-products" id="myfeeds-total-products"><?php
                            $total_products = 0;
                            if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::table_exists()) {
                                $total_products = MyFeeds_DB_Manager::get_active_product_count();
                            }
                            echo esc_html(number_format_i18n($total_products));
                        ?></span>
                        <span class="myfeeds-stat-label">Active Products</span>
                    </div>
                    <div class="myfeeds-stat-item">
                        <span class="myfeeds-stat-number" data-testid="avg-mapping-quality" id="myfeeds-avg-quality"><?php 
                            $avg_confidence = count($feeds) > 0 ? array_sum(array_column($feeds, 'mapping_confidence')) / count($feeds) : 0;
                            echo esc_html(round($avg_confidence));
                        ?>%</span>
                        <span class="myfeeds-stat-label">Avg. Mapping Quality</span>
                    </div>
                </div>
            </div>

            <?php $this->render_dead_products_health(); ?>

            <?php $this->render_demo_next_steps(); ?>
            <?php $this->render_feeds_table($feeds); ?>
            <?php $this->render_feeds_modals(); ?>
            
            <div class="myfeeds-actions-section">
                <h3><?php esc_html_e('Feed Management', 'myfeeds-affiliate-feed-manager'); ?></h3>
                
                <!-- Import Status Panel - Enhanced -->
                <div id="myfeeds-import-status" style="display: none; margin-bottom: 20px;">
                    <div class="myfeeds-import-panel" id="myfeeds-import-panel">
                        <h4 id="myfeeds-status-title"><?php esc_html_e('Processing...', 'myfeeds-affiliate-feed-manager'); ?></h4>
                        <div class="myfeeds-progress-bar">
                            <div class="myfeeds-progress-fill" id="myfeeds-progress-fill" style="width: 0%"></div>
                        </div>
                        <p class="myfeeds-import-info">
                            <span id="myfeeds-import-phase"></span>
                            <span id="myfeeds-import-feed"></span>
                        </p>
                        <p class="myfeeds-import-stats">
                            <span id="myfeeds-import-percent">0%</span> • 
                            <span id="myfeeds-import-products">0</span> <?php esc_html_e('products', 'myfeeds-affiliate-feed-manager'); ?> • 
                            <span id="myfeeds-import-feeds">0/0</span> <?php esc_html_e('feeds', 'myfeeds-affiliate-feed-manager'); ?>
                        </p>
                        <div id="myfeeds-buttons-row">
                            <button type="button" id="myfeeds-cancel-import" class="button">
                                <?php esc_html_e('Cancel', 'myfeeds-affiliate-feed-manager'); ?>
                            </button>
                        </div>
                        <!-- Success message (hidden) -->
                        <div id="myfeeds-success-message" class="myfeeds-success-message" style="display: none;">
                            <span>✅ <?php esc_html_e('Update completed successfully!', 'myfeeds-affiliate-feed-manager'); ?></span>
                            <button type="button" class="close-btn" id="myfeeds-close-success"><?php esc_html_e('Close', 'myfeeds-affiliate-feed-manager'); ?></button>
                        </div>
                    </div>
                </div>
                
                <?php
                // Sample data has no source to re-read, so both buttons
                // would fetch demo:// and report a failure the user can do
                // nothing about. Saying why is better than letting them
                // find out.
                $demo_only = class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_active();
                $demo_hint = __('Sample products have no feed to update. Add your own feed to enable this.', 'myfeeds-affiliate-feed-manager');
                ?>
                <!-- BUTTONS ROW - Harmonized Layout -->
                <div class="myfeeds-buttons-row">
                    <!-- UNIFIED REBUILD BUTTON - Primary Action -->
                    <div class="myfeeds-action-card myfeeds-primary-action">
                        <button type="button" id="myfeeds-unified-rebuild" class="button button-primary myfeeds-action-btn"
                            <?php if ($demo_only): ?>disabled title="<?php echo esc_attr($demo_hint); ?>"<?php endif; ?>>
                            🔄 <?php esc_html_e('Update All Feeds', 'myfeeds-affiliate-feed-manager'); ?>
                        </button>
                        <p class="description">
                            <?php echo esc_html($demo_only ? $demo_hint : __('Loads all products (active first)', 'myfeeds-affiliate-feed-manager')); ?>
                        </p>
                    </div>
                    
                    <!-- QUICK SYNC BUTTON - Active Products Only -->
                    <div class="myfeeds-action-card myfeeds-secondary-action">
                        <button type="button" id="myfeeds-quick-sync" class="button button-secondary myfeeds-action-btn"
                            <?php if ($demo_only): ?>disabled title="<?php echo esc_attr($demo_hint); ?>"<?php endif; ?>>
                            ⚡ <?php esc_html_e('Quick Sync (Active Only)', 'myfeeds-affiliate-feed-manager'); ?>
                        </button>
                        <p class="description">
                            <?php echo esc_html($demo_only ? $demo_hint : __('Only products in posts/pages', 'myfeeds-affiliate-feed-manager')); ?>
                        </p>
                    </div>
                </div>
                
                <p class="myfeeds-info-note" style="margin-top: 15px; color: #666; font-size: 12px;">
                    <?php esc_html_e('Updates run in the background. You can navigate away and return later.', 'myfeeds-affiliate-feed-manager'); ?>
                </p>
                
                <!-- Auto-Sync Schedule Info -->
                <?php $this->render_auto_sync_info_compact(); ?>
            </div>

            <?php if (class_exists('MyFeeds_Credit')) { MyFeeds_Credit::render_card(array('url' => MyFeeds_Credit::PARTNER_PAGE, 'new_tab' => true, 'status' => '')); } ?>
        </div>
        <?php
    }

    /**
     * Read-only "content health" card listing posts that reference
     * products that are gone (MyFeeds_Dead_Products). Hidden when
     * everything is fine. No edit links: the card says that something
     * needs the user's attention and in which posts.
     */
    private function render_dead_products_health() {
        if (!class_exists('MyFeeds_Dead_Products')) {
            return;
        }
        $report = MyFeeds_Dead_Products::get_report();
        $dead_count = isset($report['dead_count']) ? (int) $report['dead_count'] : 0;
        if ($dead_count <= 0) {
            return;
        }

        $posts = isset($report['posts']) && is_array($report['posts']) ? $report['posts'] : array();
        $post_total = count($posts);
        $shown = array_slice($posts, 0, 10);
        $hidden_count = max(0, $post_total - count($shown));

        // What the card can say depends on the source the site has now: a
        // feed is updated with the button below, Rakuten on its own
        // schedule, Amazon is asked about each product, and after "Change
        // source" or a deleted last feed nothing updates these products.
        $source = MyFeeds_Source_Rules::current();
        if ($source === 'feed') {
            $headline = sprintf(
                /* translators: 1: number of dead products, 2: number of affected posts */
                _n(
                    '%1$s product in %2$s of your posts is no longer in your feed.',
                    '%1$s products across %2$s of your posts are no longer in your feed.',
                    $dead_count,
                    'myfeeds-affiliate-feed-manager'
                ),
                number_format_i18n($dead_count),
                number_format_i18n($post_total)
            );
            $hint = __('Run "Update All Feeds" below to refresh this list. Products that come back to your feed are removed from this report automatically.', 'myfeeds-affiliate-feed-manager');
        } else {
            $headline = sprintf(
                /* translators: 1: number of products that are gone, 2: number of affected posts */
                _n(
                    '%1$s product in %2$s of your posts is no longer available.',
                    '%1$s products across %2$s of your posts are no longer available.',
                    $dead_count,
                    'myfeeds-affiliate-feed-manager'
                ),
                number_format_i18n($dead_count),
                number_format_i18n($post_total)
            );
            if ($source === 'api:rakuten') {
                $hint = __('Rakuten Advertising is asked again every night and when you choose "Refresh now" on a Rakuten feed. Products that come back are removed from this report automatically.', 'myfeeds-affiliate-feed-manager');
            } elseif ($source === 'amazon_api') {
                $hint = __('Replace them in the posts listed. Products Amazon offers again are removed from this report automatically.', 'myfeeds-affiliate-feed-manager');
            } else {
                $hint = __('This site has no product source at the moment. Replace these products in the posts listed, or choose a product source on this screen.', 'myfeeds-affiliate-feed-manager');
            }
        }
        ?>
        <div class="myfeeds-dead-health" role="region" aria-label="<?php esc_attr_e('Content health report', 'myfeeds-affiliate-feed-manager'); ?>">
            <div class="myfeeds-dead-health__header">
                <span class="myfeeds-dead-health__icon" aria-hidden="true">!</span>
                <div class="myfeeds-dead-health__title-wrap">
                    <h3 class="myfeeds-dead-health__title"><?php esc_html_e('Content health', 'myfeeds-affiliate-feed-manager'); ?></h3>
                    <p class="myfeeds-dead-health__lead"><?php echo esc_html($headline); ?></p>
                </div>
            </div>
            <ul class="myfeeds-dead-health__list">
                <?php foreach ($shown as $row) : ?>
                    <li class="myfeeds-dead-health__row">
                        <span class="myfeeds-dead-health__post-title"><?php echo esc_html($row['title']); ?></span>
                        <span class="myfeeds-dead-health__counts">
                            <?php
                            echo esc_html(sprintf(
                                /* translators: 1: dead products in this post, 2: total products in this post */
                                _n(
                                    '%1$s of %2$s product missing',
                                    '%1$s of %2$s products missing',
                                    (int) $row['total_count'],
                                    'myfeeds-affiliate-feed-manager'
                                ),
                                number_format_i18n((int) $row['dead_count']),
                                number_format_i18n((int) $row['total_count'])
                            ));
                            ?>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php if ($hidden_count > 0) : ?>
                <p class="myfeeds-dead-health__overflow">
                    <?php
                    echo esc_html(sprintf(
                        /* translators: %s: number of additional posts not shown */
                        _n(
                            'and %s more post.',
                            'and %s more posts.',
                            $hidden_count,
                            'myfeeds-affiliate-feed-manager'
                        ),
                        number_format_i18n($hidden_count)
                    ));
                    ?>
                </p>
            <?php endif; ?>
            <p class="myfeeds-dead-health__hint">
                <?php echo esc_html($hint); ?>
            </p>
        </div>
        <?php
    }

    /**
     * Render feed form as a modal (used for both Add and Edit)
     */
    private function render_feed_modal() {
        ?>
        <!-- Feed Add/Edit Modal -->
        <div id="myfeeds-feed-modal" class="myfeeds-modal-overlay" style="display:none;" data-testid="feed-modal">
            <div class="myfeeds-modal-content myfeeds-feed-modal-content">
                <div class="myfeeds-modal-header">
                    <h3 id="myfeeds-feed-modal-title" data-testid="feed-modal-title"><?php esc_html_e('Add New Feed', 'myfeeds-affiliate-feed-manager'); ?></h3>
                    <button type="button" class="myfeeds-modal-close" id="myfeeds-feed-modal-close" data-testid="feed-modal-close">&times;</button>
                </div>
                <div class="myfeeds-modal-body">
                    <div class="myfeeds-help-text">
                        <p><?php esc_html_e('This plugin supports product feeds from all major affiliate networks. Simply provide your feed name and URL – the smart mapping system will automatically detect and map all product fields!', 'myfeeds-affiliate-feed-manager'); ?></p>
                        <p><strong><?php esc_html_e('Supported formats:', 'myfeeds-affiliate-feed-manager'); ?></strong> CSV, TSV, CSV (semicolon), CSV (pipe), XML, JSON, JSON-Lines &mdash; plain, gzip or zip</p>
                        <?php if (class_exists('MyFeeds_Feed_Upload')) : ?>
                            <p><strong><?php esc_html_e('If you upload a file:', 'myfeeds-affiliate-feed-manager'); ?></strong>
                                <?php echo esc_html(MyFeeds_Feed_Upload::allowed_extensions_label()); ?>
                                &mdash;
                                <?php
                                printf(
                                    /* translators: %s: maximum upload size for this server */
                                    esc_html__('archives are unpacked for you, up to %s.', 'myfeeds-affiliate-feed-manager'),
                                    esc_html(size_format(wp_max_upload_size()))
                                );
                                ?>
                            </p>
                        <?php endif; ?>
                    </div>
                    
                    <form id="myfeeds-feed-form" method="post" enctype="multipart/form-data">
                        <?php wp_nonce_field('myfeeds_save_feed'); ?>
                        <input type="hidden" name="feed_key" id="myfeeds-feed-key" value="">
                        <input type="hidden" name="feed_sid" id="myfeeds-feed-sid" value="">

                        <table class="form-table">
                            <tr>
                                <th scope="row">
                                    <label for="feed_name"><?php esc_html_e('Feed Name', 'myfeeds-affiliate-feed-manager'); ?> *</label>
                                </th>
                                <td>
                                    <input name="feed_name" type="text" id="feed_name" class="regular-text" 
                                           value="" required data-testid="feed-name-input">
                                    <p class="description"><?php esc_html_e('The shop\'s name, like "JD Sports". Readers see it: it is the shop name on your product cards.', 'myfeeds-affiliate-feed-manager'); ?></p>
                                </td>
                            </tr>
                            
                            <tr>
                                <th scope="row"><?php esc_html_e('Where is the feed?', 'myfeeds-affiliate-feed-manager'); ?></th>
                                <td>
                                    <fieldset class="myfeeds-source-choice">
                                        <label>
                                            <input type="radio" name="feed_source" value="url" checked
                                                   data-testid="feed-source-url">
                                            <?php esc_html_e('At a URL', 'myfeeds-affiliate-feed-manager'); ?>
                                            <span class="myfeeds-source-recommended"><?php esc_html_e('recommended', 'myfeeds-affiliate-feed-manager'); ?></span>
                                        </label>
                                        <label>
                                            <input type="radio" name="feed_source" value="upload"
                                                   data-testid="feed-source-upload">
                                            <?php esc_html_e('Upload a file', 'myfeeds-affiliate-feed-manager'); ?>
                                        </label>
                                    </fieldset>
                                    <p class="description">
                                        <?php esc_html_e('A URL keeps itself current: MyFeeds refetches it every night, so prices and stock stay right. An uploaded file cannot do that - it stays exactly as it was the moment you uploaded it. Upload only when your network hands you a file and no link.', 'myfeeds-affiliate-feed-manager'); ?>
                                    </p>
                                </td>
                            </tr>

                            <tr class="myfeeds-source-row myfeeds-source-row-url">
                                <th scope="row">
                                    <label for="feed_url"><?php esc_html_e('Feed URL', 'myfeeds-affiliate-feed-manager'); ?> *</label>
                                </th>
                                <td>
                                    <input name="feed_url" type="url" id="feed_url" class="large-text" 
                                           value="" required data-testid="feed-url-input">
                                    <p class="description">
                                        <?php esc_html_e('The direct URL to your affiliate product feed.', 'myfeeds-affiliate-feed-manager'); ?>
                                        <?php
                                        // Every network buries this in a different screen, and not
                                        // finding it is where a first-time setup actually stops.
                                        printf(
                                            /* translators: %s: link to the per-network guides */
                                            ' ' . esc_html__('Not sure where to get it? %s.', 'myfeeds-affiliate-feed-manager'),
                                            '<a href="https://myfeeds.site/networks/" target="_blank" rel="noopener">'
                                            . esc_html__('Step-by-step for AWIN, CJ, TradeDoubler, Impact, Rakuten and more', 'myfeeds-affiliate-feed-manager')
                                            . '</a>'
                                        );
                                        ?>
                                    </p>
                                </td>
                            </tr>

                            <tr class="myfeeds-source-row myfeeds-source-row-upload" style="display:none;">
                                <th scope="row">
                                    <label for="feed_file"><?php esc_html_e('Feed file', 'myfeeds-affiliate-feed-manager'); ?> *</label>
                                </th>
                                <td>
                                    <input name="feed_file" type="file" id="feed_file"
                                           accept="<?php echo esc_attr(class_exists('MyFeeds_Feed_Upload') ? MyFeeds_Feed_Upload::allowed_extensions_label() : ''); ?>"
                                           data-testid="feed-file-input">
                                    <p class="description myfeeds-upload-warning">
                                        <?php esc_html_e('This file will not update by itself. When your network publishes a new version, come back and upload it again.', 'myfeeds-affiliate-feed-manager'); ?>
                                    </p>
                                </td>
                            </tr>
                        </table>
                        
                        <div class="myfeeds-advanced-options" style="margin-top: 20px;">
                            <h3><?php esc_html_e('Advanced Options', 'myfeeds-affiliate-feed-manager'); ?></h3>
                            <table class="form-table">
                                <tr>
                                    <th scope="row">
                                        <label for="feed_format_hint"><?php esc_html_e('Feed Format Hint', 'myfeeds-affiliate-feed-manager'); ?></label>
                                    </th>
                                    <td>
                                        <select name="feed_format_hint" id="feed_format_hint" data-testid="feed-format-hint">
                                            <option value=""><?php esc_html_e('Auto-detect', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="csv"><?php esc_html_e('CSV (Comma-separated)', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="tsv"><?php esc_html_e('TSV (Tab-separated)', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="ssv"><?php esc_html_e('CSV (Semicolon-separated)', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="psv"><?php esc_html_e('CSV (Pipe-separated)', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="xml"><?php esc_html_e('XML', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="json"><?php esc_html_e('JSON', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="json_lines"><?php esc_html_e('JSON-Lines', 'myfeeds-affiliate-feed-manager'); ?></option>
                                        </select>
                                        <p class="description"><?php esc_html_e('Leave as auto-detect unless you experience issues. This describes what is inside the file - gzip and zip are unpacked before it is read, so there is no separate option for them.', 'myfeeds-affiliate-feed-manager'); ?></p>
                                    </td>
                                </tr>
                                
                                <tr>
                                    <th scope="row">
                                        <label for="feed_network_hint"><?php esc_html_e('Network Hint', 'myfeeds-affiliate-feed-manager'); ?></label>
                                    </th>
                                    <td>
                                        <select name="feed_network_hint" id="feed_network_hint" data-testid="feed-network-hint">
                                            <option value=""><?php esc_html_e('Auto-detect', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="awin"><?php esc_html_e('AWIN', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="webgains"><?php esc_html_e('Webgains', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="admitad"><?php esc_html_e('Admitad', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="tradedoubler"><?php esc_html_e('TradeDoubler', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="commissionjunction"><?php esc_html_e('Commission Junction', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="shareasale"><?php esc_html_e('ShareASale', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="impact"><?php esc_html_e('Impact.com', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="partnerize"><?php esc_html_e('Partnerize', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="pepperjam"><?php esc_html_e('Pepperjam (Ascend)', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="rakuten"><?php esc_html_e('Rakuten Advertising', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="flexoffers"><?php esc_html_e('FlexOffers', 'myfeeds-affiliate-feed-manager'); ?></option>
                                            <option value="other"><?php esc_html_e('Other', 'myfeeds-affiliate-feed-manager'); ?></option>
                                        </select>
                                    </td>
                                </tr>
                            </table>
                        </div>
                        
                        <p class="submit">
                            <input type="submit" id="myfeeds-feed-submit" class="button button-primary" 
                                   value="<?php esc_attr_e('Create Feed', 'myfeeds-affiliate-feed-manager'); ?>" data-testid="feed-submit-btn">
                        </p>
                    </form>
                </div>
            </div>
        </div>
        <?php
    }

    /**
     * Render compact auto-sync info (displayed next to buttons - Fix 7)
     */
    private function render_auto_sync_info_compact() {
        $timezone = wp_timezone();
        $last_sync = get_option('myfeeds_last_auto_sync', null);
        $next_daily = wp_next_scheduled('myfeeds_daily_feed_index');
        $next_weekly = wp_next_scheduled('myfeeds_weekly_full_import');
        
        ?>
        <div class="myfeeds-auto-sync-compact" id="myfeeds-auto-sync-info" style="font-size: 12px; color: #666; line-height: 1.8; white-space: nowrap;">
            <div><strong><?php esc_html_e('Last sync:', 'myfeeds-affiliate-feed-manager'); ?></strong> 
                <span id="myfeeds-last-sync-text"><?php
                if ($last_sync && !empty($last_sync['time'])) {
                    echo esc_html($last_sync['time'] . ' (' . self::get_sync_type_label($last_sync) . ')');
                } else {
                    echo '<span style="color: #999;">' . esc_html__('None yet', 'myfeeds-affiliate-feed-manager') . '</span>';
                }
                ?></span>
            </div>
            <div><strong><?php esc_html_e('Next Quick Sync:', 'myfeeds-affiliate-feed-manager'); ?></strong> 
                <?php
                if ($next_daily) {
                    $dt = new \DateTime('@' . $next_daily);
                    $dt->setTimezone($timezone);
                    echo esc_html($dt->format('d.m.Y H:i'));
                } else {
                    echo '<span style="color: #cc0000;">' . esc_html__('Not scheduled', 'myfeeds-affiliate-feed-manager') . '</span>';
                }
                ?>
            </div>
            <div><strong><?php esc_html_e('Next Full Import:', 'myfeeds-affiliate-feed-manager'); ?></strong> 
                <?php
                if ($next_weekly) {
                    $dt = new \DateTime('@' . $next_weekly);
                    $dt->setTimezone($timezone);
                    echo esc_html($dt->format('d.m.Y H:i'));
                } else {
                    echo '<span style="color: #cc0000;">' . esc_html__('Not scheduled', 'myfeeds-affiliate-feed-manager') . '</span>';
                }
                ?>
            </div>
        </div>
        <?php
    }
    
    /**
     * Map a mapping-quality percentage to a bucket class for CSS styling.
     *
     *   >= 90  high  green   identical palette to feed-status-active
     *   >= 70  mid   orange  identical palette to feed-status-importing
     *   <  70  low   red     identical palette to feed-status-failed
     *
     * Mirrored in the inline JS bucket helper so dynamic updates from
     * polling / reimport flows land in the same bucket as the initial render.
     */
    public static function quality_bucket_class($percent) {
        $p = (float) $percent;
        if ($p >= 90) return 'high';
        if ($p >= 70) return 'mid';
        return 'low';
    }

    /**
     * Get human-readable label for sync type (Fix 8)
     */
    private static function get_sync_type_label($last_sync) {
        $type = $last_sync['type'] ?? '';
        $feed_name = $last_sync['feed_name'] ?? '';
        
        switch ($type) {
            case 'daily_quick_sync':
                return __('Quick Sync', 'myfeeds-affiliate-feed-manager');
            case 'weekly_full_import':
                return __('Full Import', 'myfeeds-affiliate-feed-manager');
            case 'reimport':
                return $feed_name 
                    /* translators: %s: feed name */
                    ? sprintf(__('Reimport: %s', 'myfeeds-affiliate-feed-manager'), $feed_name) 
                    : __('Reimport', 'myfeeds-affiliate-feed-manager');
            case 'new_feed':
                return $feed_name 
                    /* translators: %s: feed name */
                    ? sprintf(__('New Feed: %s', 'myfeeds-affiliate-feed-manager'), $feed_name) 
                    : __('New Feed', 'myfeeds-affiliate-feed-manager');
            default:
                return __('Sync', 'myfeeds-affiliate-feed-manager');
        }
    }
    
    /**
     * Render auto-sync schedule information box (kept for backwards compatibility)
     */
    private function render_auto_sync_info() {
        $timezone = wp_timezone();
        $now = new DateTime('now', $timezone);
        
        // Last auto-sync
        $last_sync = get_option('myfeeds_last_auto_sync', null);
        
        // Next scheduled events
        $next_daily = wp_next_scheduled('myfeeds_daily_feed_index');
        $next_weekly = wp_next_scheduled('myfeeds_weekly_full_import');
        
        ?>
        <div class="myfeeds-auto-sync-info" style="margin-top: 20px; padding: 12px 16px; background: #f8f9fa; border: 1px solid #e2e4e7; border-radius: 4px; font-size: 13px;">
            <strong style="display: block; margin-bottom: 8px;"><?php esc_html_e('Automatic Sync Schedule', 'myfeeds-affiliate-feed-manager'); ?></strong>
            <table style="border-collapse: collapse; width: 100%;">
                <tr>
                    <td style="padding: 3px 12px 3px 0; color: #666; white-space: nowrap;"><?php esc_html_e('Last auto-sync:', 'myfeeds-affiliate-feed-manager'); ?></td>
                    <td style="padding: 3px 0;">
                        <?php
                        if ($last_sync && !empty($last_sync['time'])) {
                            $type_label = self::get_sync_type_label($last_sync);
                            echo esc_html($last_sync['time'] . ' (' . $type_label . ')');
                        } else {
                            echo '<span style="color: #999;">' . esc_html__('No auto-sync yet', 'myfeeds-affiliate-feed-manager') . '</span>';
                        }
                        ?>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 3px 12px 3px 0; color: #666; white-space: nowrap;"><?php esc_html_e('Next Quick Sync:', 'myfeeds-affiliate-feed-manager'); ?></td>
                    <td style="padding: 3px 0;">
                        <?php
                        if ($next_daily) {
                            $dt = new DateTime('@' . $next_daily);
                            $dt->setTimezone($timezone);
                            echo esc_html($dt->format('d.m.Y H:i') . ' (' . __('daily at 02:00', 'myfeeds-affiliate-feed-manager') . ')');
                        } else {
                            echo '<span style="color: #cc0000;">' . esc_html__('Not scheduled', 'myfeeds-affiliate-feed-manager') . '</span>';
                        }
                        ?>
                    </td>
                </tr>
                <tr>
                    <td style="padding: 3px 12px 3px 0; color: #666; white-space: nowrap;"><?php esc_html_e('Next Full Import:', 'myfeeds-affiliate-feed-manager'); ?></td>
                    <td style="padding: 3px 0;">
                        <?php
                        if ($next_weekly) {
                            $dt = new DateTime('@' . $next_weekly);
                            $dt->setTimezone($timezone);
                            echo esc_html($dt->format('d.m.Y H:i') . ' (' . __('weekly, Sunday 03:00', 'myfeeds-affiliate-feed-manager') . ')');
                        } else {
                            echo '<span style="color: #cc0000;">' . esc_html__('Not scheduled', 'myfeeds-affiliate-feed-manager') . '</span>';
                        }
                        ?>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }
    
    /**
     * The ways in, on a site without a product source: the feed door here,
     * the doors of other sources through myfeeds_source_doors (each looks
     * at the kinds MyFeeds_Source_Rules::doors() names), and below them the
     * sample offer. Above the table while the samples are loaded. Deleting
     * the last source and "Change source" reload the page to reach it.
     */
    private function render_doors() {
        ?>
        <div class="myfeeds-empty-state myfeeds-source-doors-wrap" data-testid="source-doors">
            <p class="myfeeds-source-doors-intro"><?php esc_html_e('Choose where this site\'s products come from. You can change it later.', 'myfeeds-affiliate-feed-manager'); ?></p>
            <div class="myfeeds-source-doors">
                <div class="myfeeds-source-door">
                    <h3><?php esc_html_e('Add a feed', 'myfeeds-affiliate-feed-manager'); ?></h3>
                    <p><?php esc_html_e('Paste the product feed link from your affiliate network, or upload the file it gives you. MyFeeds detects the format and maps every field.', 'myfeeds-affiliate-feed-manager'); ?></p>
                    <button type="button" id="myfeeds-add-feed-btn" class="button button-primary" data-testid="add-feed-btn">
                        + <?php esc_html_e('Add a feed', 'myfeeds-affiliate-feed-manager'); ?>
                    </button>
                </div>
                <?php do_action('myfeeds_source_doors', MyFeeds_Source_Rules::doors()); ?>
            </div>
            <?php $this->render_demo_offer(); ?>
        </div>
        <?php
    }

    /**
     * The feeds table as it would render right now.
     *
     * Saving the first feed has the same shape of problem deleting the last
     * one had, from the other side: the empty state is a div where a table
     * belongs, so the browser has no tbody to append a row to and nothing
     * visibly happens until the page is reloaded. The server renders the
     * table, the browser puts it where the empty state was.
     */
    public function feeds_table_html() {
        ob_start();
        $this->render_feeds_table(self::get_displayable_feeds());
        return ob_get_clean();
    }

    /**
     * The second door out of the empty state, for the visitor who has no
     * feed URL to hand. Deliberately quiet next to the primary button:
     * the real feed is still the goal, this is the way to see what that
     * would look like first.
     *
     * Shown only while no feed exists. Loading the demo creates one, so
     * the offer removes itself and needs no "already seen" flag to
     * remember anything across updates.
     *
     * can_offer() is shared and reads the feed list only; whether the site
     * has a product source is MyFeeds_Source_Rules' answer, asked here.
     */
    private function render_demo_offer() {
        if (!class_exists('MyFeeds_Demo_Content') || !MyFeeds_Demo_Content::can_offer()
            || MyFeeds_Source_Rules::current() !== '') {
            return;
        }
        ?>
        <div class="myfeeds-demo-offer">
            <?php esc_html_e('No feed URL to hand?', 'myfeeds-affiliate-feed-manager'); ?>
            <?php $this->render_demo_action('myfeeds_load_demo', __('Load 7 sample products', 'myfeeds-affiliate-feed-manager'), 'button-link'); ?>
            <span class="description"><?php esc_html_e('so you can see the picker and the cards before you sign up anywhere.', 'myfeeds-affiliate-feed-manager'); ?></span>
        </div>
        <?php
    }

    /**
     * What to do once the samples are loaded.
     *
     * The products land in the database and then nothing visible happens,
     * because the place they show up is the block editor. Without this the
     * user is left to work out on their own that they need a post, that
     * they need a block, and that the block is found by typing MyFeeds
     * into the inserter. The button skips all three.
     */
    private function render_demo_next_steps() {
        if (!class_exists('MyFeeds_Demo_Content') || !MyFeeds_Demo_Content::is_active()) {
            return;
        }
        $hints = implode(', ', MyFeeds_Demo_Content::SEARCH_HINTS);
        ?>
        <div class="myfeeds-demo-next">
            <h3><?php esc_html_e('Your sample products are ready. Here is where to see them.', 'myfeeds-affiliate-feed-manager'); ?></h3>
            <p>
                <?php
                printf(
                    /* translators: %s: comma-separated example search terms */
                    esc_html__('They live in the block editor, not on this screen. Open a post, add the MyFeeds Product Picker block, and search for something like %s.', 'myfeeds-affiliate-feed-manager'),
                    '<strong>' . esc_html($hints) . '</strong>'
                );
                ?>
            </p>
            <?php $this->render_demo_action('myfeeds_demo_draft', __('Open a draft with the block ready', 'myfeeds-affiliate-feed-manager'), 'button button-primary'); ?>
            <p class="description">
                <?php esc_html_e('Creates a draft post with the block already in it, so you do not have to find it in the inserter. Delete the draft whenever you like.', 'myfeeds-affiliate-feed-manager'); ?>
            </p>
            <p class="description">
                <?php esc_html_e('Publish it if you want to see the cards the way a reader does. The samples behave like real products, so they will be live on your site until you unpublish the post — clicking one leads to a page explaining that it is demo data.', 'myfeeds-affiliate-feed-manager'); ?>
            </p>
        </div>
        <?php
    }

    private function render_demo_remove_button() {
        $this->render_demo_action(
            'myfeeds_remove_demo',
            __('Remove demo products', 'myfeeds-affiliate-feed-manager'),
            'button button-small button-link-delete'
        );
    }

    /**
     * A form rather than a link: both actions write to the database, so
     * they must not sit behind something a prefetcher or a crawler can
     * trigger by following it.
     */
    private function render_demo_action($action, $label, $class) {
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="myfeeds-demo-form">
            <?php wp_nonce_field($action); ?>
            <input type="hidden" name="action" value="<?php echo esc_attr($action); ?>">
            <button type="submit" class="<?php echo esc_attr($class); ?>" data-testid="<?php echo esc_attr(str_replace('_', '-', $action)); ?>">
                <?php echo esc_html($label); ?>
            </button>
        </form>
        <?php
    }

    private function render_feeds_table($feeds) {
        $has_feed = !empty($feeds);
        $source = MyFeeds_Source_Rules::current();
        if ($source === 'feed') {
            $kind = __('A product feed', 'myfeeds-affiliate-feed-manager');
        } elseif ($source === 'api:rakuten') {
            $kind = __('Rakuten Advertising', 'myfeeds-affiliate-feed-manager');
        } elseif ($source === 'amazon_api') {
            $kind = __('Amazon\'s API', 'myfeeds-affiliate-feed-manager');
        } elseif ($source !== '') {
            $kind = __('An affiliate network\'s API', 'myfeeds-affiliate-feed-manager');
        } else {
            $kind = '';
        }
        ?>
        <div class="myfeeds-feeds-table">
            <div class="myfeeds-feeds-table-header">
                <h2><?php esc_html_e('Product source', 'myfeeds-affiliate-feed-manager'); ?>
                    <?php if ($kind !== ''): ?>
                        <span class="myfeeds-source-kind" data-testid="source-kind"><?php echo esc_html($kind); ?></span>
                    <?php endif; ?>
                </h2>
                <?php
                // Sources that are not feed URLs add their own button here
                // (Amazon by link or ASIN, class-amazon-admin.php).
                do_action('myfeeds_feeds_table_actions');
                ?>
                <?php if ($source !== ''): ?>
                    <button type="button" id="myfeeds-change-source-btn" class="button" data-testid="change-source-btn">
                        <?php esc_html_e('Change source', 'myfeeds-affiliate-feed-manager'); ?>
                    </button>
                <?php endif; ?>
            </div>
            <?php MyFeeds_Source_Switch::render_unused_connections(); ?>
            <?php if ($source === ''): ?>
                <?php $this->render_doors(); ?>
            <?php else: ?>
                <?php
                // A source with no entry in the list stands here, where its
                // table would be (Amazon's API, class-amazon-api-admin.php).
                do_action('myfeeds_source_card', $source);
                ?>
            <?php endif; ?>
            <?php if ($has_feed): ?>
            <table class="wp-list-table widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Feed Name', 'myfeeds-affiliate-feed-manager'); ?></th>
                        <th><?php esc_html_e('Feed URL', 'myfeeds-affiliate-feed-manager'); ?></th>
                        <th><?php esc_html_e('Detected Network', 'myfeeds-affiliate-feed-manager'); ?></th>
                        <th><?php esc_html_e('Status', 'myfeeds-affiliate-feed-manager'); ?></th>
                        <th><?php esc_html_e('Products', 'myfeeds-affiliate-feed-manager'); ?></th>
                        <th><?php esc_html_e('Mapping Quality', 'myfeeds-affiliate-feed-manager'); ?></th>
                        <th><?php esc_html_e('Actions', 'myfeeds-affiliate-feed-manager'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($feeds as $key => $feed): ?>
                        <?php
                        $detected_network = isset($feed['detected_network']) ? $feed['detected_network'] : __('Auto-detected', 'myfeeds-affiliate-feed-manager');
                        $mapping_confidence = isset($feed['mapping_confidence']) ? $feed['mapping_confidence'] : 0;
                        $is_demo = class_exists('MyFeeds_Demo_Content')
                            && MyFeeds_Demo_Content::is_demo_feed($feed);
                        ?>
                        <tr data-feed-name="<?php echo esc_attr($feed['name']); ?>"
                            data-feed-key="<?php echo esc_attr($key); ?>">
                            <td>
                                <strong><?php echo esc_html($feed['name']); ?></strong>
                                <?php if ($is_demo): ?>
                                    <span class="myfeeds-demo-badge"><?php esc_html_e('Demo', 'myfeeds-affiliate-feed-manager'); ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                // A source that is not a URL (an API source
                                // writes a file here) describes itself.
                                $source_html = $is_demo ? '' : apply_filters('myfeeds_feed_row_source_html', '', $feed, $key);
                                ?>
                                <?php if ($is_demo): ?>
                                    <span class="myfeeds-feed-url"><?php esc_html_e('Bundled sample data', 'myfeeds-affiliate-feed-manager'); ?></span>
                                <?php elseif ($source_html !== '') : ?>
                                    <?php echo wp_kses_post($source_html); ?>
                                <?php elseif (class_exists('MyFeeds_Feed_Upload') && MyFeeds_Feed_Upload::is_uploaded_url($feed['url'])): ?>
                                    <span class="myfeeds-feed-url myfeeds-feed-url-uploaded"
                                          title="<?php echo esc_attr(MyFeeds_Feed_Upload::describe_staleness($feed)); ?>">
                                        <?php
                                        $uploaded_label = isset($feed['uploaded_name']) ? $feed['uploaded_name'] : '';
                                        echo esc_html($uploaded_label !== ''
                                            ? $uploaded_label
                                            : __('uploaded file', 'myfeeds-affiliate-feed-manager'));
                                        ?>
                                    </span>
                                    <span class="myfeeds-feed-frozen"
                                          title="<?php echo esc_attr(MyFeeds_Feed_Upload::describe_staleness($feed)); ?>">
                                        <?php esc_html_e('does not refresh', 'myfeeds-affiliate-feed-manager'); ?>
                                    </span>
                                <?php else: ?>
                                    <span class="myfeeds-feed-url" title="<?php echo esc_attr($feed['url']); ?>">
                                        <?php echo esc_html(wp_parse_url($feed['url'], PHP_URL_HOST)); ?>
                                    </span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="myfeeds-network-badge <?php echo esc_attr(strtolower($detected_network)); ?>">
                                    <?php echo esc_html(ucfirst($detected_network)); ?>
                                </span>
                            </td>
                            <td>
                                <?php 
                                $feed_status = $feed['status'] ?? '';
                                $last_error = $feed['last_error'] ?? '';
                                
                                // Legacy fallback: Feeds without explicit status field
                                if (empty($feed_status)) {
                                    $feed_count = intval($feed['product_count'] ?? 0);
                                    if ($feed_count > 0 || !empty($feed['last_sync'])) {
                                        $feed_status = 'active';
                                    } else {
                                        $feed_status = 'untested';
                                    }
                                }
                                
                                // Check if an import is currently running for this feed
                                $is_importing = false;
                                $import_status = get_option('myfeeds_import_status', array());
                                if (!empty($import_status['status']) && $import_status['status'] === 'running') {
                                    $current_feed_key = $import_status['current_feed'] ?? null;
                                    if ($current_feed_key !== null && intval($current_feed_key) === intval($key)) {
                                        $is_importing = true;
                                    }
                                    // Also check: single-feed import has total_feeds=1
                                    // and this feed is in the queue as pending/running
                                    if (!$is_importing) {
                                        $import_queue = get_option('myfeeds_import_queue', array());
                                        foreach ($import_queue as $q_item) {
                                            if (intval($q_item['feed_key'] ?? -1) === intval($key) 
                                                && in_array($q_item['status'] ?? '', array('pending', 'processing'))) {
                                                $is_importing = true;
                                                break;
                                            }
                                        }
                                    }
                                }
                                
                                // Also treat feeds with config status 'importing' as importing
                                // (covers the time between AS job scheduling and first processing)
                                if (!$is_importing && $feed_status === 'importing') {
                                    $is_importing = true;
                                }
                                
                                if ($is_importing): ?>
                                    <span class="feed-status-badge feed-status-importing" data-testid="feed-status-<?php echo esc_attr($key); ?>">IMPORTING...</span>
                                <?php elseif ($feed_status === 'active'): ?>
                                    <span class="feed-status-badge feed-status-active" data-testid="feed-status-<?php echo esc_attr($key); ?>">Active</span>
                                    <?php if (!empty($feed['last_updated'])): ?>
                                        <br><small><?php echo esc_html($feed['last_updated']); ?></small>
                                    <?php endif; ?>
                                <?php elseif ($feed_status === 'failed'): ?>
                                    <span class="feed-status-badge feed-status-failed" data-testid="feed-status-<?php echo esc_attr($key); ?>" 
                                          title="<?php echo esc_attr($last_error); ?>"
                                          style="cursor: help;">Failed</span>
                                    <?php if (!empty($last_error)): ?>
                                        <br><small class="feed-error-detail" style="color: #d63638; max-width: 200px; display: inline-block;"><?php echo esc_html(mb_strimwidth($last_error, 0, 80, '...')); ?></small>
                                    <?php endif; ?>
                                <?php elseif ($feed_status === 'untested'): ?>
                                    <span class="feed-status-badge feed-status-untested" data-testid="feed-status-<?php echo esc_attr($key); ?>">Untested</span>
                                <?php else: ?>
                                    <span class="feed-status-badge feed-status-unknown" data-testid="feed-status-<?php echo esc_attr($key); ?>">Unknown</span>
                                <?php endif; ?>
                            </td>
                            <td class="myfeeds-feed-product-count">
                                <?php 
                                    $feed_count = intval($feed['product_count'] ?? 0);
                                    $has_imported = !empty($feed['last_sync']);
                                ?>
                                <strong data-testid="feed-product-count-<?php echo esc_attr($key); ?>"><?php 
                                    echo $feed_count > 0 ? esc_html(number_format_i18n($feed_count)) : ($has_imported ? '0' : 'No data yet');
                                ?></strong>
                                <?php if ($has_imported): ?>
                                    <br><small>Last sync: <?php echo esc_html($feed['last_sync']); ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($mapping_confidence > 0): ?>
                                    <?php $bucket_class = self::quality_bucket_class($mapping_confidence); ?>
                                    <div class="myfeeds-confidence-bar myfeeds-quality-clickable myfeeds-confidence-bar--<?php echo esc_attr($bucket_class); ?>"
                                         data-feed-name="<?php echo esc_attr($feed['name']); ?>"
                                         data-testid="mapping-quality-<?php echo esc_attr($key); ?>"
                                         title="Click for details"
                                         style="cursor: pointer;">
                                        <div class="myfeeds-confidence-fill" style="width: <?php echo esc_attr($mapping_confidence); ?>%"></div>
                                        <span class="myfeeds-confidence-text"><?php echo esc_html(round($mapping_confidence)); ?>%</span>
                                    </div>
                                <?php else: ?>
                                    <span class="myfeeds-confidence-unknown">Not tested</span>
                                <?php endif; ?>
                            </td>
                            <td class="myfeeds-action-buttons">
                                <?php if ($is_demo): ?>
                                    <?php
                                    // Nothing to edit and nothing to fetch, so the row offers
                                    // the only thing that applies to sample data.
                                    $this->render_demo_remove_button();
                                    ?>
                                <?php else: ?>
                                <button type="button" class="button button-small myfeeds-edit-feed-btn"
                                    data-feed-key="<?php echo esc_attr($key); ?>"
                                    data-feed-sid="<?php echo esc_attr((int) ($feed['stable_id'] ?? 0)); ?>"
                                    data-feed-name="<?php echo esc_attr($feed['name']); ?>"
                                    data-feed-url="<?php echo esc_attr($feed['url']); ?>"
                                    data-feed-uploaded="<?php echo (class_exists('MyFeeds_Feed_Upload') && MyFeeds_Feed_Upload::is_uploaded_url($feed['url'])) ? '1' : '0'; ?>"
                                    data-feed-source="<?php echo esc_attr(apply_filters('myfeeds_feed_source_kind', (class_exists('MyFeeds_Feed_Upload') && MyFeeds_Feed_Upload::is_uploaded_url($feed['url'])) ? 'upload' : 'url', $feed)); ?>"
                                    data-feed-format="<?php echo esc_attr($feed['format_hint'] ?? ''); ?>"
                                    data-feed-network="<?php echo esc_attr(self::network_hint_for_dialog($feed)); ?>"
                                    data-testid="edit-feed-<?php echo esc_attr($key); ?>">
                                    <?php esc_html_e('Edit', 'myfeeds-affiliate-feed-manager'); ?>
                                </button>

                                <button type="button" class="button button-small myfeeds-reimport-btn"
                                    data-feed-key="<?php echo esc_attr($key); ?>"
                                    data-feed-sid="<?php echo esc_attr((int) ($feed['stable_id'] ?? 0)); ?>"
                                    data-feed-name="<?php echo esc_attr($feed['name']); ?>"
                                    data-testid="reimport-feed-<?php echo esc_attr($key); ?>"
                                    <?php if ($is_importing): ?>disabled title="<?php esc_attr_e('Import already running', 'myfeeds-affiliate-feed-manager'); ?>"<?php endif; ?>>
                                    <?php esc_html_e('Reimport', 'myfeeds-affiliate-feed-manager'); ?>
                                </button>
                                
                                <button type="button" class="button button-small button-link-delete myfeeds-delete-feed-btn"
                                    data-feed-key="<?php echo esc_attr($key); ?>"
                                    data-feed-sid="<?php echo esc_attr((int) ($feed['stable_id'] ?? 0)); ?>"
                                    data-feed-name="<?php echo esc_attr($feed['name']); ?>"
                                    data-product-count="<?php echo esc_attr($feed['product_count'] ?? 0); ?>"
                                    data-testid="delete-feed-<?php echo esc_attr($key); ?>"
                                    <?php if ($is_importing): ?>disabled<?php endif; ?>>
                                    <?php esc_html_e('Delete', 'myfeeds-affiliate-feed-manager'); ?>
                                </button>
                                <?php
                                // Sources that are not feed URLs add their
                                // own row actions.
                                do_action('myfeeds_feed_row_actions', $feed, $key);
                                ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * The dialogs of the feeds screen, rendered once per page load.
     *
     * They used to come out of render_feeds_table(), so every in-place
     * refresh (first feed added) put a second copy of each dialog into
     * the page under the same ids. Scripts kept talking to the first
     * copy; the second sat there hidden.
     */
    private function render_feeds_modals() {
        ?>
        <!-- Mapping Quality Detail Modal -->
        <div id="myfeeds-quality-modal" class="myfeeds-modal-overlay" style="display:none;">
            <div class="myfeeds-modal-content">
                <div class="myfeeds-modal-header">
                    <h3 id="myfeeds-quality-modal-title">Mapping Quality Details</h3>
                    <button type="button" class="myfeeds-modal-close" id="myfeeds-quality-close">&times;</button>
                </div>
                <div class="myfeeds-modal-body" id="myfeeds-quality-modal-body">
                    <p>Loading...</p>
                </div>
            </div>
        </div>

        <?php $this->render_feed_modal(); ?>
        <?php MyFeeds_Source_Switch::render_modal(); ?>
        <?php
        // Other sources hang their own window off the feeds page here.
        do_action('myfeeds_feeds_page_footer');
        ?>
        <?php
    }
    
    /**
     * What keep_one_source() did, said where the list is: which source
     * stays and which ones wait, unchanged. Without it the other feeds
     * vanish from the list and their products from the search, and
     * nothing says why. Shown as long as feeds are set aside.
     *
     * One line per source, as keep_one_source() grouped them - a feed on
     * its own, the advertisers of a network's API together - each with
     * the button that opens "Change source" on it (data-target, the value
     * that window takes back).
     *
     * "Out of the product search" only once their rows are archived
     * (heal_set_aside_rows()); until then the note does not say it.
     *
     * Amazon's API is a group of its own while it is set aside and its
     * credentials are still stored: it lost when the site came back from
     * the other MyFeeds plugin. Its data left the site then, so its line
     * says what that means for the posts instead.
     *
     * @param array $feeds The list as the screen shows it.
     * @return string
     */
    public function set_aside_note_html($feeds) {
        $aside = get_option(self::SET_ASIDE_OPTION, array());
        $aside = is_array($aside) ? $aside : array();
        $sources = array();
        $count   = 0;
        foreach ($aside as $i => $entry) {
            if (!self::is_listed_entry($entry)
                || (class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_demo_feed($entry))) {
                continue;
            }
            $sources[self::source_of($entry, $i)][] = $entry;
            $count++;
        }
        $amazon = class_exists('MyFeeds_Source_Rules') && class_exists('MyFeeds_Amazon_Credentials')
            && get_option(MyFeeds_Source_Rules::AMAZON_CHOICE) === 'set_aside'
            && MyFeeds_Amazon_Credentials::is_stored();
        if (empty($sources) && !$amazon) {
            return '';
        }
        $groups = count($sources) + ($amazon ? 1 : 0);

        $kept = '';
        foreach ((array) $feeds as $feed) {
            if (!self::is_listed_entry($feed)
                || (class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_demo_feed($feed))) {
                continue;
            }
            if (!self::is_snapshot_entry($feed)) {
                $kept = '"' . trim((string) $feed['name']) . '"';
            } elseif (self::source_of($feed, 0) === 'api:rakuten') {
                $kept = __('the Rakuten feeds', 'myfeeds-affiliate-feed-manager');
            } else {
                $kept = __('the feeds of a network\'s API', 'myfeeds-affiliate-feed-manager');
            }
            break;
        }
        if ($kept === '' && class_exists('MyFeeds_Source_Rules') && MyFeeds_Source_Rules::current() === 'amazon_api') {
            $kept = __('Amazon\'s API', 'myfeeds-affiliate-feed-manager');
        }
        if ($kept !== '') {
            $first = sprintf(
                /* translators: %s: the source that stays - a feed's name in quotes, "the Rakuten feeds" or "Amazon's API" */
                _n(
                    'MyFeeds keeps one product source up to date. This site had more, so it kept %s and set this one aside:',
                    'MyFeeds keeps one product source up to date. This site had more, so it kept %s and set these aside:',
                    $groups,
                    'myfeeds-affiliate-feed-manager'
                ),
                $kept
            );
        } else {
            $first = _n(
                'MyFeeds keeps one product source up to date. This source of the site is set aside:',
                'MyFeeds keeps one product source up to date. These sources of the site are set aside:',
                $groups,
                'myfeeds-affiliate-feed-manager'
            );
        }

        $items = '';
        foreach ($sources as $source => $entries) {
            $names = implode(', ', array_map(function ($entry) {
                return '"' . trim((string) $entry['name']) . '"';
            }, $entries));
            $target = '';
            $button = '';
            if (strpos($source, 'feed:') === 0) {
                $text = $names;
                $sid  = (int) ($entries[0]['stable_id'] ?? 0);
                if ($sid > 0) {
                    $target = 'feed:' . $sid;
                    $button = __('Use this source instead', 'myfeeds-affiliate-feed-manager');
                }
            } elseif ($source === 'api:rakuten') {
                $n = count($entries);
                /* translators: %s: the names of the Rakuten feeds, in quotes */
                $text   = sprintf(_n('Rakuten feed: %s', 'Rakuten feeds: %s', $n, 'myfeeds-affiliate-feed-manager'), $names);
                $target = $source;
                $button = _n('Use this Rakuten feed instead', 'Use these Rakuten feeds instead', $n, 'myfeeds-affiliate-feed-manager');
            } else {
                /* translators: %s: the names of the feeds, in quotes */
                $text = sprintf(__('Feeds of a network\'s API: %s', 'myfeeds-affiliate-feed-manager'), $names);
            }
            $items .= '<li>' . esc_html($text);
            if ($button !== '') {
                $items .= ' <button type="button" class="button button-small myfeeds-use-source" data-target="' . esc_attr($target) . '">'
                    . esc_html($button) . '</button>';
            }
            $items .= '</li>';
        }
        if ($amazon) {
            $items .= '<li>' . esc_html__('Amazon\'s API', 'myfeeds-affiliate-feed-manager')
                . ' <button type="button" class="button button-small myfeeds-use-source" data-target="amazon_api">'
                . esc_html__('Use Amazon\'s API instead', 'myfeeds-affiliate-feed-manager') . '</button></li>';
        }

        $after = '';
        if ($count > 0) {
            if (get_option(self::ROWS_ARCHIVED_FLAG)) {
                $second = _n(
                    'Nothing about it was deleted. Its products are out of the product search, and the ones your posts show keep showing as they were.',
                    'Nothing about them was deleted. Their products are out of the product search, and the ones your posts show keep showing as they were.',
                    $count,
                    'myfeeds-affiliate-feed-manager'
                );
            } else {
                $second = _n(
                    'Nothing about it was deleted, and the products your posts show keep showing as they were.',
                    'Nothing about them was deleted, and the products your posts show keep showing as they were.',
                    $count,
                    'myfeeds-affiliate-feed-manager'
                );
            }
            $after .= '<p>' . esc_html($second) . '</p>';
        }
        if ($amazon) {
            // No count: it would read every post each time this screen
            // opens. The window behind the button counts, when asked.
            $after .= '<p>' . esc_html__('While it is set aside, your cards show no picture or price from Amazon, and the Amazon products you did not give a name are left out of your posts.', 'myfeeds-affiliate-feed-manager') . '</p>';
        }
        return '<div class="notice notice-info myfeeds-set-aside-note"><p>' . esc_html($first) . '</p>'
            . '<ul class="myfeeds-set-aside-sources">' . $items . '</ul>'
            . $after . '</div>';
    }

    private function display_admin_messages() {
        // Notice payloads are written by our own redirect_with_success/error
        // helpers, but $_GET is still untrusted, so sanitize on read.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if (isset($_GET['myfeeds_success'])) {
            $message = sanitize_text_field(wp_unslash($_GET['myfeeds_success']));
            echo '<div class="notice notice-success"><p>' . esc_html($message) . '</p></div>';
        }
        if (isset($_GET['myfeeds_error'])) {
            $message = sanitize_text_field(wp_unslash($_GET['myfeeds_error']));
            echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }
    
    /**
     * Why the feed dialog's save is turned down, or '' when it may go on.
     * Asked before anything is stored, so an upload does not reach the disk
     * for a feed that will not be saved, and once more right before the
     * write; a file stored in between goes again (drop_unsaved_upload()).
     *
     * An entry a network's API wrote is edited in its own window: this
     * dialog would replace it with a feed, and the list with that one
     * entry. A new feed beside the site's product source waits for
     * "Change source". Editing the feed the site has is always allowed.
     *
     * @param array $existing The entry the dialog was opened on (entry_to_edit()), or array().
     * @param bool  $editing  The dialog was opened on an existing entry.
     * @return string
     */
    private static function save_refusal(array $existing, $editing) {
        if ($editing && self::is_snapshot_entry($existing)) {
            return __('This feed comes from an API. Edit it in its own window.', 'myfeeds-affiliate-feed-manager');
        }
        $is_feed = !empty($existing) && !self::is_snapshot_entry($existing)
            && !(class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_demo_feed($existing));
        if (!$is_feed && !MyFeeds_Source_Rules::can_connect('feed')) {
            return MyFeeds_Source_Rules::refusal();
        }
        return '';
    }

    /**
     * A file this request stored for a feed it does not save after all is
     * deleted again: no entry would ever name it, and nothing else clears
     * the upload folder. A file the entry had already is not this
     * request's, and stays.
     *
     * @param array|null $uploaded resolve_feed_source()'s upload, when there was one.
     */
    private static function drop_unsaved_upload($uploaded) {
        if (is_array($uploaded) && !empty($uploaded['url']) && class_exists('MyFeeds_Feed_Upload')) {
            MyFeeds_Feed_Upload::delete_by_url($uploaded['url']);
        }
    }

    /**
     * The entry the dialog was opened on: none for Add, which sends no
     * key; for Edit the entry its row stands for, found by the stable_id
     * the row carries (key_of_row()). A screen that was not loaded again
     * since another tab changed the list would otherwise save over
     * whatever stands first in it now - a feed added in its place after
     * "Change source", say.
     *
     * @param string $posted_key feed_key as sent; '' for Add.
     * @param string $sid        feed_sid as sent; '' from a caller that sends none.
     * @return array|null The entry, array() for Add, null when it is gone.
     */
    private static function entry_to_edit($posted_key, $sid) {
        if ($posted_key === '') {
            return array();
        }
        $feeds = get_option(self::OPTION_KEY, array());
        $feeds = is_array($feeds) ? $feeds : array();
        $key = self::key_of_row($feeds, (int) $posted_key, $sid);
        return $key !== null && is_array($feeds[$key]) ? $feeds[$key] : null;
    }

    /**
     * What the dialog's entry is merged into once the samples are gone:
     * the entry it was opened on, never the samples - their stable id
     * would make seven invented products part of a real catalogue.
     *
     * @param array $existing entry_to_edit()'s answer.
     * @return array
     */
    private static function merge_target(array $existing) {
        if (class_exists('MyFeeds_Demo_Content') && MyFeeds_Demo_Content::is_demo_feed($existing)) {
            return array();
        }
        return $existing;
    }

    /**
     * Handle simplified feed save (legacy form submit fallback)
     */
    public function handle_save_feed() {
        try {
            if (!current_user_can('manage_options') || !check_admin_referer('myfeeds_save_feed')) {
                wp_die(esc_html__('Security check failed', 'myfeeds-affiliate-feed-manager'));
            }
            
            $name = isset($_POST['feed_name']) ? sanitize_text_field(wp_unslash($_POST['feed_name'])) : '';
            $url = isset($_POST['feed_url']) ? esc_url_raw(wp_unslash($_POST['feed_url'])) : '';
            $format_hint = isset($_POST['feed_format_hint']) ? sanitize_text_field(wp_unslash($_POST['feed_format_hint'])) : '';
            $network_hint = isset($_POST['feed_network_hint']) ? sanitize_text_field(wp_unslash($_POST['feed_network_hint'])) : '';
            $posted_key = isset($_POST['feed_key']) ? sanitize_text_field(wp_unslash($_POST['feed_key'])) : '';
            $editing = $posted_key !== '';

            $existing = self::entry_to_edit($posted_key, isset($_POST['feed_sid']) ? sanitize_text_field(wp_unslash($_POST['feed_sid'])) : '');
            if ($existing === null) {
                $this->redirect_with_error(__('Feed not found. Load the page again to see the current list.', 'myfeeds-affiliate-feed-manager'));
                return;
            }
            $refused = self::save_refusal($existing, $editing);
            if ($refused !== '') {
                $this->redirect_with_error($refused);
                return;
            }
            $source = $this->resolve_feed_source($url, $name, $existing);
            if (is_wp_error($source)) {
                $this->redirect_with_error($source->get_error_message());
                return;
            }
            $url = $source['url'];
            $uploaded = $source['upload'];

            if (empty($name) || empty($url)) {
                $this->redirect_with_error(__('Feed name and URL are required.', 'myfeeds-affiliate-feed-manager'));
                return;
            }

            if ($format_hint === '' && function_exists('myfeeds_infer_format_from_url')) {
                $format_hint = myfeeds_infer_format_from_url($url);
            }

            $detected_network = $this->detect_network_from_url($url);
            if (!$detected_network) {
                $detected_network = $network_hint ? $network_hint : 'auto-detected';
            }

            // A real feed replaces the samples rather than inheriting
            // them. Without this the merge below would hand the new feed
            // the demo's stable id, and seven invented products would
            // quietly become part of a real catalogue.
            if (class_exists('MyFeeds_Demo_Content')) {
                MyFeeds_Demo_Content::remove_if_active();
            }

            $existing = self::merge_target($existing);

            $entry = array(
                'name' => $name,
                'url' => $url,
                'format_hint' => $format_hint,
                'network_hint' => $network_hint,
                'network_hint_chosen' => $network_hint !== '' ? 1 : 0,
                'detected_network' => $detected_network,
                'last_updated' => current_time('mysql'),
            );

            $entry = $this->stamp_upload_fields($entry, $url, $uploaded, $existing);

            if ($existing) {
                $entry = array_merge($existing, $entry);
                $entry['created_at'] = $existing['created_at'] ?? current_time('mysql');
            } else {
                $entry['created_at'] = current_time('mysql');
                $entry['detected_format'] = '';
                $entry['mapping'] = array();
                $entry['mapping_confidence'] = 0;
                $entry['status'] = 'untested';
                MyFeeds_DB_Manager::assign_stable_id($entry);
            }

            // Asked again as stored, right before the write: Amazon's door
            // in another tab may have chosen its API since this request
            // loaded the options, and it leaves no entry the write would see.
            MyFeeds_Source_Rules::read_as_stored();
            $refused = self::save_refusal($existing, $editing);
            if ($refused !== '') {
                self::drop_unsaved_upload($uploaded);
                $this->redirect_with_error($refused);
                return;
            }
            // The site's first source: a Rakuten fetch that began while it
            // had none would otherwise finish and bring in a second one.
            $first_source = MyFeeds_Source_Rules::current() === '';
            if (!$this->save_feed($entry)) {
                self::drop_unsaved_upload($uploaded);
                $this->redirect_with_error(MyFeeds_Source_Rules::refusal());
                return;
            }
            if ($first_source && class_exists('MyFeeds_Source_Fetcher')) {
                MyFeeds_Source_Fetcher::stop_all();
            }
            // The list as this request wrote it; the write after the test
            // finds the entry in the stored list again first.
            $feeds = array($entry);
            $key = 0;

            $test_result = $this->quick_test_feed_url($url, $format_hint);
            $key = self::read_again($feeds, $key);
            if ($key === null) {
                $this->redirect_with_error(__('Feed not found. Load the page again to see the current list.', 'myfeeds-affiliate-feed-manager'));
                return;
            }

            $status_msg = '';
            if (!is_wp_error($test_result)) {
                $entry['detected_format'] = $test_result['format'];
                $entry['last_test'] = current_time('mysql');
                $entry['status'] = 'active';

                if (!empty($test_result['sample_data'])) {
                    $mapping = $this->smart_mapper->auto_map_fields($test_result['sample_data'], $url);
                    if ($mapping) {
                        $entry['mapping'] = $mapping;
                        $entry['mapping_confidence'] = $this->smart_mapper->get_mapping_confidence($mapping);
                    }
                }

                $this->save_feed($entry);
                $this->rebuild_feed_index();

                $confidence = $entry['mapping_confidence'] ?? 0;
                $status_msg = sprintf(
                    /* translators: %1$s: feed name, %2$s: detected network, %3$d: mapping confidence percentage */
                    __('Feed "%1$s" saved! Network: %2$s, Confidence: %3$d%%.', 'myfeeds-affiliate-feed-manager'),
                    $name, ucfirst($detected_network), round($confidence)
                );
            } else {
                $status_msg = sprintf(
                    /* translators: %1$s: feed name, %2$s: error message */
                    __('Feed "%1$s" saved, but test failed: %2$s. Will be tested during import.', 'myfeeds-affiliate-feed-manager'),
                    $name, $test_result->get_error_message()
                );
            }

            $this->redirect_with_success($status_msg . $this->upload_exposure_note($url, $uploaded));

        } catch (\Throwable $e) {
            MyFeeds_Affiliate_Product_Picker::log("FATAL ERROR in handle_save_feed: " . $e->getMessage());
            MyFeeds_Affiliate_Product_Picker::log("Stack trace: " . $e->getTraceAsString());
            $this->redirect_with_error(__('A system error occurred: ', 'myfeeds-affiliate-feed-manager') . $e->getMessage());
        }
    }
    
    /**
     * What the freshly inserted table row should show in the source column.
     *
     * For a URL the row shows the host, which the browser can work out on
     * its own. For an upload there is no meaningful host - it is our own
     * site - so the server has to say what to print instead.
     *
     * @param string     $url      Resolved feed URL.
     * @param array|null $uploaded Upload result, when there was one.
     * @return string Empty when the browser should fall back to the host.
     */
    private function source_label_for($url, $uploaded) {
        if (!class_exists('MyFeeds_Feed_Upload') || !MyFeeds_Feed_Upload::is_uploaded_url($url)) {
            return '';
        }

        if (is_array($uploaded) && $uploaded['original'] !== '') {
            return $uploaded['original'];
        }

        return __('uploaded file', 'myfeeds-affiliate-feed-manager');
    }

    /**
     * Did an edit change where the feed comes from?
     *
     * Saving an edit stores the new address or file and imports
     * nothing: the catalogue keeps the old feed's products until
     * someone presses Reimport, and nothing on the screen said so. The
     * browser is told, and offers the import (feed-manager.js). It is
     * offered, not started: a reimport downloads the whole feed and
     * works the field mapping out again, which is not what everyone who
     * fixes a typo in an address wants in that moment.
     *
     * @param array      $existing The entry before the save; empty for a new feed.
     * @param string     $url      The address being saved.
     * @param array|null $uploaded Result of a fresh upload, if there was one.
     * @return bool
     */
    public static function source_changed($existing, $url, $uploaded) {
        if (!is_array($existing) || empty($existing['url'])) {
            return false;
        }
        return is_array($uploaded) || (string) $existing['url'] !== (string) $url;
    }

    /**
     * What to tell the owner about a file that was just stored.
     *
     * Asked once, at the moment of the upload: the only time the owner
     * is looking, and the only time the answer can have changed.
     *
     * @param string     $url      Resolved feed URL.
     * @param array|null $uploaded Result of a fresh upload, if there was one.
     * @return string Empty, or a sentence starting with a space.
     */
    private function upload_exposure_note($url, $uploaded) {
        if (!is_array($uploaded) || !class_exists('MyFeeds_Feed_Upload')) {
            return '';
        }
        return MyFeeds_Feed_Upload::reachability($url) === 'open'
            ? MyFeeds_Feed_Upload::open_folder_notice()
            : '';
    }

    /**
     * The network hint the edit dialog opens on.
     *
     * The dialog used to open on AWIN for every feed without a hint and
     * save it. Where the feed itself names another network, such a
     * stored `awin` is shown as "Auto-detect", so the next save clears
     * it. The rule is the click tracker's and lives with the detector;
     * without one (Free) the stored value is shown as it is.
     *
     * @param array $feed
     * @return string
     */
    private static function network_hint_for_dialog($feed) {
        if (class_exists('MyFeeds_Network_Detector')) {
            return MyFeeds_Network_Detector::believed_hint($feed);
        }
        return (is_array($feed) && isset($feed['network_hint'])) ? (string) $feed['network_hint'] : '';
    }

    /**
     * Record how a feed's file arrived, so the UI can stop promising a
     * sync that cannot happen.
     *
     * Kept separate from the two save handlers because they build the
     * same entry twice; a rule written once is a rule that cannot drift.
     *
     * @param array       $entry    Entry under construction.
     * @param string      $url      Resolved feed URL.
     * @param array|null  $uploaded Result of a fresh upload, if there was one.
     * @param array       $existing The entry being edited, if any.
     * @return array
     */
    private function stamp_upload_fields($entry, $url, $uploaded, $existing = array()) {
        $is_upload = class_exists('MyFeeds_Feed_Upload') && MyFeeds_Feed_Upload::is_uploaded_url($url);

        // An API source stores a file under the upload folder too, but it
        // refreshes itself; its own class says so through the filter.
        $entry['source'] = apply_filters('myfeeds_feed_source_kind', $is_upload ? 'upload' : 'url', array_merge(is_array($existing) ? $existing : array(), $entry));

        if (!$is_upload) {
            $entry['uploaded_at'] = '';
            $entry['uploaded_name'] = '';
            return $entry;
        }

        if (is_array($uploaded)) {
            $entry['uploaded_at'] = current_time('mysql');
            $entry['uploaded_name'] = $uploaded['original'];
        } else {
            // Same file as before: keep the original timestamp, or the
            // age shown in the table resets every time the feed is edited.
            $entry['uploaded_at'] = isset($existing['uploaded_at']) && $existing['uploaded_at'] !== ''
                ? $existing['uploaded_at']
                : current_time('mysql');
            $entry['uploaded_name'] = isset($existing['uploaded_name']) ? $existing['uploaded_name'] : '';
        }

        return $entry;
    }

    /**
     * Resolve the feed source of a save request into a URL.
     *
     * Both save paths - the classic admin-post one and the AJAX one -
     * need exactly this, and the whole point of storing an upload as a
     * URL is that everything downstream stays unaware of the difference.
     *
     * @param string $posted_url URL as submitted, already sanitised.
     * @param string $name       Feed name, used to build the filename.
     * @param array  $existing   The feed entry being edited, if any.
     * @return array{url:string,upload:array|null}|WP_Error
     */
    private function resolve_feed_source($posted_url, $name, $existing = array()) {
        $wants_upload = isset($_POST['feed_source'])
            && sanitize_text_field(wp_unslash($_POST['feed_source'])) === 'upload';

        $has_file = isset($_FILES['feed_file'])
            && isset($_FILES['feed_file']['error'])
            && $_FILES['feed_file']['error'] !== UPLOAD_ERR_NO_FILE;

        if (!$wants_upload && !$has_file) {
            return array('url' => $posted_url, 'upload' => null);
        }

        // Editing an uploaded feed without picking a new file keeps the
        // one already stored, so "save" on an unchanged dialog is not a
        // way to lose your catalogue.
        if ($wants_upload && !$has_file) {
            $current = isset($existing['url']) ? $existing['url'] : '';
            if (class_exists('MyFeeds_Feed_Upload') && MyFeeds_Feed_Upload::is_uploaded_url($current)) {
                return array('url' => $current, 'upload' => null);
            }
            return new WP_Error('no_file', __('Choose a file to upload, or switch back to a feed URL.', 'myfeeds-affiliate-feed-manager'));
        }

        if (!class_exists('MyFeeds_Feed_Upload')) {
            return new WP_Error('no_upload_support', __('Feed uploads are unavailable on this installation.', 'myfeeds-affiliate-feed-manager'));
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- MyFeeds_Feed_Upload::handle() validates every field of this entry.
        $stored = MyFeeds_Feed_Upload::handle($_FILES['feed_file'], $name);
        if (is_wp_error($stored)) {
            return $stored;
        }

        // Replacing a file leaves the old one behind otherwise.
        $previous = isset($existing['url']) ? $existing['url'] : '';
        if ($previous !== '' && $previous !== $stored['url']) {
            MyFeeds_Feed_Upload::delete_by_url($previous);
        }

        return array('url' => $stored['url'], 'upload' => $stored);
    }

    /**
     * AJAX handler for saving feeds (called from modal)
     * Save-first approach: Feed is always saved, test runs after.
     */
    public function handle_save_feed_ajax() {
        try {
            check_ajax_referer('myfeeds_nonce', 'nonce');
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => __('Permission denied', 'myfeeds-affiliate-feed-manager')));
                return;
            }
            
            $name = sanitize_text_field(wp_unslash($_POST['feed_name'] ?? ''));
            $url = esc_url_raw(wp_unslash($_POST['feed_url'] ?? ''));
            $format_hint = sanitize_text_field(wp_unslash($_POST['feed_format_hint'] ?? ''));
            $network_hint = sanitize_text_field(wp_unslash($_POST['feed_network_hint'] ?? ''));
            $posted_key = sanitize_text_field(wp_unslash($_POST['feed_key'] ?? ''));
            $editing = $posted_key !== '';

            $existing = self::entry_to_edit($posted_key, sanitize_text_field(wp_unslash($_POST['feed_sid'] ?? '')));
            if ($existing === null) {
                wp_send_json_error(array('message' => __('Feed not found. Load the page again to see the current list.', 'myfeeds-affiliate-feed-manager')));
                return;
            }
            $refused = self::save_refusal($existing, $editing);
            if ($refused !== '') {
                wp_send_json_error(array('message' => $refused));
                return;
            }
            $source = $this->resolve_feed_source($url, $name, $existing);
            if (is_wp_error($source)) {
                wp_send_json_error(array('message' => $source->get_error_message()));
                return;
            }
            $url = $source['url'];
            $uploaded = $source['upload'];
            $source_changed = self::source_changed($existing, $url, $uploaded);

            if (empty($name) || empty($url)) {
                wp_send_json_error(array('message' => __('Feed name and URL are required.', 'myfeeds-affiliate-feed-manager')));
                return;
            }

            // If the user didn't pick a format, infer it from the URL.
            // AWIN datafeeds carry "format/csv" in the path, Tradedoubler
            // and others use "?format=csv". Sniffing the URL is far more
            // reliable than counting separators in the first 4 KB of a
            // large feed.
            if ($format_hint === '' && function_exists('myfeeds_infer_format_from_url')) {
                $format_hint = myfeeds_infer_format_from_url($url);
            }

            // Detect network from URL or use hint
            $detected_network = $this->detect_network_from_url($url);
            if (!$detected_network) {
                $detected_network = $network_hint ? $network_hint : 'auto-detected';
            }

            // A real feed replaces the samples rather than inheriting
            // them. Without this the merge below would hand the new feed
            // the demo's stable id, and seven invented products would
            // quietly become part of a real catalogue.
            if (class_exists('MyFeeds_Demo_Content')) {
                MyFeeds_Demo_Content::remove_if_active();
            }

            $existing = self::merge_target($existing);
            $action_label = $existing ? 'updated' : 'created';

            $entry = array(
                'name' => $name,
                'url' => $url,
                'format_hint' => $format_hint,
                'network_hint' => $network_hint,
                'network_hint_chosen' => $network_hint !== '' ? 1 : 0,
                'detected_network' => $detected_network,
                'last_updated' => current_time('mysql'),
            );

            $entry = $this->stamp_upload_fields($entry, $url, $uploaded, $existing);

            if ($existing) {
                $entry = array_merge($existing, $entry);
                $entry['created_at'] = $existing['created_at'] ?? current_time('mysql');
            } else {
                $entry['created_at'] = current_time('mysql');
                $entry['detected_format'] = '';
                $entry['mapping'] = array();
                $entry['mapping_confidence'] = 0;
                $entry['status'] = 'untested';
                MyFeeds_DB_Manager::assign_stable_id($entry);
            }

            // Asked again as stored, right before the write: Amazon's door
            // in another tab may have chosen its API since this request
            // loaded the options, and it leaves no entry the write would see.
            MyFeeds_Source_Rules::read_as_stored();
            $refused = self::save_refusal($existing, $editing);
            if ($refused !== '') {
                self::drop_unsaved_upload($uploaded);
                wp_send_json_error(array('message' => $refused));
                return;
            }
            // The site's first source: a Rakuten fetch that began while it
            // had none would otherwise finish and bring in a second one.
            $first_source = MyFeeds_Source_Rules::current() === '';
            if (!$this->save_feed($entry)) {
                self::drop_unsaved_upload($uploaded);
                wp_send_json_error(array('message' => MyFeeds_Source_Rules::refusal()));
                return;
            }
            if ($first_source && class_exists('MyFeeds_Source_Fetcher')) {
                MyFeeds_Source_Fetcher::stop_all();
            }
            // The list as this request wrote it. Each write after a slow
            // step below finds the entry in the stored list again first.
            $feeds = array($entry);
            $key = 0;

            // Now attempt quick test (partial download, fast)
            $test_result = $this->quick_test_feed_url($url, $format_hint);
            $key = self::read_again($feeds, $key);
            if ($key === null) {
                wp_send_json_error(array('message' => __('Feed not found. Load the page again to see the current list.', 'myfeeds-affiliate-feed-manager')));
                return;
            }

            $warning = '';
            if (is_wp_error($test_result)) {
                // Test failed — feed is saved but untested. Start background import anyway.
                $entry['status'] = 'untested';
                $this->save_feed($entry);

                // Trigger background import for newly created feeds
                $import_scheduled = false;
                if ($action_label === 'created') {
                    $importer = new \MyFeeds_Batch_Importer();
                    $import_scheduled = $importer->schedule_new_feed_import($key);
                    if ($import_scheduled) {
                        // Into the stored entry: the import's first look
                        // at the feed may have mapped it there.
                        $key = self::read_again($feeds, $key);
                        if ($key === null) {
                            wp_send_json_error(array('message' => __('Feed not found. Load the page again to see the current list.', 'myfeeds-affiliate-feed-manager')));
                            return;
                        }
                        $feeds[$key]['status'] = 'importing';
                        update_option(self::OPTION_KEY, $feeds);
                    }
                }

                $import_hint = $import_scheduled
                    ? __(' Importing products in the background...', 'myfeeds-affiliate-feed-manager')
                    : __(' The feed will be imported during the next "Update All Feeds".', 'myfeeds-affiliate-feed-manager');
                $import_hint .= $this->upload_exposure_note($url, $uploaded);

                wp_send_json_success(array(
                    'message' => sprintf(
                        /* translators: %1$s: feed name, %2$s: action label, %3$s: error message, %4$s: import hint */
                        __('Feed "%1$s" %2$s, but the connectivity test failed: %3$s.%4$s', 'myfeeds-affiliate-feed-manager'),
                        $name, $action_label, $test_result->get_error_message(), $import_hint
                    ),
                    'action' => $action_label,
                    'status' => 'untested',
                    'import_scheduled' => $import_scheduled,
                    'feed_key' => $key,
                    'feed_sid' => (int) ($entry['stable_id'] ?? 0),
                    'source_changed' => $source_changed,
                    'detected_network' => $detected_network,
                    'source_label' => $this->source_label_for($url, $uploaded),
                    'product_source' => MyFeeds_Source_Rules::label(),
                    'table_html' => $this->feeds_table_html(),
                ));
                return;
            }

            // Update feed with test results
            $entry['detected_format'] = $test_result['format'];
            $entry['last_test'] = current_time('mysql');
            $entry['status'] = 'active';

            // Try mapping if sample data was parsed
            if (!empty($test_result['sample_data'])) {
                $mapping = $this->smart_mapper->auto_map_fields($test_result['sample_data'], $url);
                if ($mapping) {
                    $entry['mapping'] = $mapping;
                    $entry['mapping_confidence'] = $this->smart_mapper->get_mapping_confidence($mapping);
                }

                // Update detected_network from Smart Mapper if it detected a different network
                // (e.g. URL says "admitad" but fields say "google_shopping")
                $mapper_network = $this->smart_mapper->get_last_detected_network();
                if (!empty($mapper_network) && $mapper_network !== $detected_network) {
                    myfeeds_log("Network override: Smart Mapper detected '{$mapper_network}' (URL suggested '{$detected_network}')", 'info');
                    $detected_network = $mapper_network;
                    $entry['detected_network'] = $detected_network;
                }
                $warning .= self::untracked_awin_notice($test_result['sample_data']);
            } else {
                $warning = __(' Sample parsing incomplete (large feed) — full mapping will run during import.', 'myfeeds-affiliate-feed-manager');
            }

            $this->save_feed($entry);

            // Rebuild index — wrapped in try/catch so feed creation always succeeds
            try {
                $this->rebuild_feed_index();
            } catch (\Throwable $e) {
                myfeeds_log("Warning: rebuild_feed_index failed after save: " . $e->getMessage(), 'error');
                $warning .= __(' Index rebuild failed, products will sync during background import.', 'myfeeds-affiliate-feed-manager');
            }

            // Trigger background import for newly created feeds
            $import_scheduled = false;
            if ($action_label === 'created') {
                $importer = new \MyFeeds_Batch_Importer();
                $import_scheduled = $importer->schedule_new_feed_import($key);
                if ($import_scheduled) {
                    $key = self::read_again($feeds, $key);
                    if ($key === null) {
                        wp_send_json_error(array('message' => __('Feed not found. Load the page again to see the current list.', 'myfeeds-affiliate-feed-manager')));
                        return;
                    }
                    $feeds[$key]['status'] = 'importing';
                    update_option(self::OPTION_KEY, $feeds);
                }
            }

            $confidence = $entry['mapping_confidence'] ?? 0;
            $confidence_message = '';
            if ($confidence >= 80) {
                $confidence_message = __(' Excellent field mapping detected!', 'myfeeds-affiliate-feed-manager');
            } elseif ($confidence >= 60) {
                $confidence_message = __(' Good field mapping detected.', 'myfeeds-affiliate-feed-manager');
            } elseif ($confidence > 0) {
                $confidence_message = __(' Basic field mapping detected.', 'myfeeds-affiliate-feed-manager');
            }
            
            $import_hint = $import_scheduled 
                ? __(' Importing products in the background...', 'myfeeds-affiliate-feed-manager')
                : '';
            $import_hint .= $this->upload_exposure_note($url, $uploaded);
            
            wp_send_json_success(array(
                'message' => sprintf(
                    /* translators: %1$s: feed name, %2$s: action label, %3$s: detected network, %4$s: format, %5$s: confidence message, %6$s: warning, %7$s: import hint */
                    __('Feed "%1$s" %2$s successfully! Network: %3$s, Format: %4$s.%5$s%6$s%7$s', 'myfeeds-affiliate-feed-manager'),
                    $name, $action_label, ucfirst($detected_network),
                    strtoupper($test_result['format']),
                    $confidence_message, $warning, $import_hint
                ),
                'action' => $action_label,
                'status' => 'active',
                'import_scheduled' => $import_scheduled,
                'feed_key' => $key,
                'feed_sid' => (int) ($entry['stable_id'] ?? 0),
                'source_changed' => $source_changed,
                'detected_network' => $detected_network,
                'source_label' => $this->source_label_for($url, $uploaded),
                'product_source' => MyFeeds_Source_Rules::label(),
                'table_html' => $this->feeds_table_html(),
            ));

        } catch (\Throwable $e) {
            MyFeeds_Affiliate_Product_Picker::log("FATAL ERROR in handle_save_feed_ajax: " . $e->getMessage());
            wp_send_json_error(array('message' => __('A system error occurred: ', 'myfeeds-affiliate-feed-manager') . $e->getMessage()));
        }
    }
    
    /**
     * AJAX: Get current status of a specific feed (for polling after creation).
     * Returns feed status, product count, mapping confidence, and last_sync.
     */
    public function ajax_get_feed_status() {
        check_ajax_referer('myfeeds_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Permission denied'));
            return;
        }
        
        $feed_key = isset($_GET['feed_key']) ? intval($_GET['feed_key']) : -1;
        $feeds = get_option(self::OPTION_KEY, array());
        
        if (!isset($feeds[$feed_key])) {
            wp_send_json_error(array('message' => __('This feed is no longer in the list.', 'myfeeds-affiliate-feed-manager')));
            return;
        }
        
        $feed = $feeds[$feed_key];
        $feed_status = $feed['status'] ?? '';
        
        // Legacy fallback
        if (empty($feed_status)) {
            $feed_count = intval($feed['product_count'] ?? 0);
            $feed_status = ($feed_count > 0 || !empty($feed['last_sync'])) ? 'active' : 'untested';
        }
        
        // Check if import is currently running for this feed
        $is_importing = false;
        $import_status = get_option('myfeeds_import_status', array());
        if (!empty($import_status['status']) && $import_status['status'] === 'running') {
            $current_feed = $import_status['current_feed'] ?? null;
            if ($current_feed !== null && intval($current_feed) === $feed_key) {
                $is_importing = true;
            }
            if (!$is_importing) {
                $import_queue = get_option('myfeeds_import_queue', array());
                foreach ($import_queue as $q_item) {
                    if (intval($q_item['feed_key'] ?? -1) === $feed_key 
                        && in_array($q_item['status'] ?? '', array('pending', 'processing'))) {
                        $is_importing = true;
                        break;
                    }
                }
            }
        }
        
        // Also treat config status 'importing' as importing (AS job not yet started)
        if (!$is_importing && $feed_status === 'importing') {
            $is_importing = true;
        }
        
        // Get product count from DB for accuracy
        $product_count = intval($feed['product_count'] ?? 0);
        $mapping_quality = intval($feed['mapping_confidence'] ?? 0);
        if (MyFeeds_DB_Manager::is_db_mode()) {
            $feed_stable_id = (int) ($feed['stable_id'] ?? 0);
            $feed_counts = MyFeeds_DB_Manager::get_feed_counts();
            $db_count = $feed_counts[$feed['name']] ?? MyFeeds_DB_Manager::get_feed_product_count($feed_stable_id);
            if ($db_count > 0) {
                $product_count = $db_count;
            }
            // Always get fresh mapping quality from DB if products exist
            if ($product_count > 0 && !empty($feed['name'])) {
                $quality_data = MyFeeds_DB_Manager::calculate_mapping_quality($feed['name']);
                $mapping_quality = $quality_data['quality'] ?? $mapping_quality;
            }
        }
        
        wp_send_json_success(array(
            'feed_key' => $feed_key,
            'status' => $is_importing ? 'importing' : $feed_status,
            'product_count' => $product_count,
            'product_count_formatted' => number_format_i18n($product_count),
            'mapping_confidence' => $mapping_quality,
            'last_sync' => $feed['last_sync'] ?? '',
            'last_error' => $feed['last_error'] ?? '',
            'name' => $feed['name'] ?? '',
            'detected_network' => $feed['detected_network'] ?? 'auto-detected',
            'url' => $feed['url'] ?? '',
        ));
    }

    /**
     * The answer to Delete or Reimport for an entry that is no longer in
     * the list - another tab deleted it meanwhile. The table goes back as
     * the list is now: left as it was, its rows go on naming entries that
     * moved, and the screen goes on showing a feed that is gone. Without a
     * source the screen is another one (the ways in), and loads again.
     */
    private function send_entry_gone() {
        $reload = MyFeeds_Source_Rules::current() === '';
        wp_send_json_error(array(
            'message'    => __('This feed is no longer in the list. The screen now shows the current list.', 'myfeeds-affiliate-feed-manager'),
            'reload'     => $reload,
            'table_html' => $reload ? '' : $this->feeds_table_html(),
        ));
    }

    /**
     * AJAX handler: Reimport a single feed
     * Uses the same pipeline as auto-import after feed creation.
     */
    public function ajax_reimport_feed() {
        check_ajax_referer('myfeeds_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Permission denied'));
            return;
        }
        
        $feeds = get_option(self::OPTION_KEY, array());
        $feeds = is_array($feeds) ? $feeds : array();
        $feed_key = self::key_of_row(
            $feeds,
            isset($_POST['feed_key']) ? intval($_POST['feed_key']) : -1,
            isset($_POST['feed_sid']) ? sanitize_text_field(wp_unslash($_POST['feed_sid'])) : ''
        );

        if ($feed_key === null) {
            $this->send_entry_gone();
            return;
        }

        // DIAG LOG 6: Log reimport request
        myfeeds_log("DIAG reimport: feed_key={$feed_key}, feed_name=" . ($feeds[$feed_key]['name'] ?? 'N/A') . ", stable_id=" . ($feeds[$feed_key]['stable_id'] ?? 'N/A'), 'info');
        
        // Check if any import is already running
        $import_status = get_option('myfeeds_import_status', array());
        if (!empty($import_status['status']) && $import_status['status'] === 'running') {
            // Fix 5: If a full import is running, block reimport. If single-feed, also block.
            wp_send_json_error(array('message' => 'An import is already running. Please wait until it finishes.'));
            return;
        }
        
        // Set feed status to 'importing'
        $feeds[$feed_key]['status'] = 'importing';
        update_option(self::OPTION_KEY, $feeds);
        
        // Schedule single-feed import (same pipeline as auto-import)
        $importer = new \MyFeeds_Batch_Importer();
        $result = $importer->schedule_new_feed_import($feed_key, true);
        
        if ($result) {
            wp_send_json_success(array(
                'message' => 'Reimport started for "' . esc_html($feeds[$feed_key]['name'] ?? 'feed') . '"',
                'feed_key' => $feed_key,
                'feed_name' => $feeds[$feed_key]['name'] ?? '',
            ));
        } else {
            // Revert status if scheduling failed
            $feeds[$feed_key]['status'] = 'active';
            update_option(self::OPTION_KEY, $feeds);
            wp_send_json_error(array('message' => 'Failed to start reimport. Another import may be running.'));
        }
    }

    /**
     * Is an import running? The importer addresses feeds by their key in
     * the list and writes the list back at feed boundaries; a feed taken
     * out of the list meanwhile shifts every key after it.
     *
     * @return bool
     */
    public static function import_running() {
        $status = get_option('myfeeds_import_status', array());
        return is_array($status) && ($status['status'] ?? '') === 'running';
    }

    /**
     * The key of the entry a row's button stands for. A key is a position
     * in the list: deleting an entry moves every one after it up, and a
     * screen that was not loaded again since still carries the old keys,
     * so a key alone can name the neighbour of the row that was clicked.
     * The row carries the entry's stable_id too, and that decides.
     *
     * @param array  $feeds The list.
     * @param int    $key   The key the row was rendered with.
     * @param string $sid   The stable_id it was rendered with; '' from a caller that sends none.
     * @return int|null Null when that entry is not in the list.
     */
    private static function key_of_row(array $feeds, $key, $sid) {
        if ($sid === '') {
            return isset($feeds[$key]) ? (int) $key : null;
        }
        $sid = (int) $sid;
        foreach ($feeds as $k => $entry) {
            // An entry without a stable_id is known by its key alone, and
            // only while the entry there has none either.
            if (is_array($entry) && (int) ($entry['stable_id'] ?? 0) === $sid && ($sid > 0 || (int) $k === (int) $key)) {
                return (int) $k;
            }
        }
        return null;
    }

    /**
     * The list as it is stored now. get_option() answers from the copy
     * this request read when it started; what another request wrote since
     * - a second delete clicked while this one still deleted products, a
     * delete in another tab while a save tested its feed - is not in it,
     * and writing that copy back undoes it. An autoloaded option is read
     * through 'alloptions', any other under its own name: both copies go.
     *
     * @return array
     */
    private static function stored_list() {
        wp_cache_delete(self::OPTION_KEY, 'options');
        wp_cache_delete('alloptions', 'options');
        $feeds = get_option(self::OPTION_KEY, array());
        return is_array($feeds) ? $feeds : array();
    }

    /**
     * Before writing the list after a step that takes seconds (deleting a
     * feed's products, testing its URL, the import's first look at it):
     * the list as it is stored now, and where the entry this request
     * works on is in it.
     *
     * @param array $feeds The list as this request read it; replaced by the stored one.
     * @param int   $key   The entry's key in the list this request read.
     * @return int|null Its key now; null when another request deleted it.
     */
    private static function read_again(array &$feeds, $key) {
        $sid = (string) (int) ($feeds[$key]['stable_id'] ?? 0);
        $feeds = self::stored_list();
        return self::key_of_row($feeds, $key, $sid);
    }

    /**
     * Delete the entry at $feed_key with its products. The one way an
     * entry leaves the list for good: the AJAX delete calls it, and so
     * does any other path that removes a source - none copies it.
     *
     * What a published post holds stays as an unavailable row (rule 13),
     * everything else of the feed goes. The list of placed products is
     * read once and handed on, because reading it walks every post:
     * whoever deletes several entries in one request reads it once,
     * passes it each time with $finish false, and calls after_deletion()
     * after the last one.
     *
     * @param int        $feed_key Key in myfeeds_feeds.
     * @param array|null $placed   placed_product_ids(), when already read.
     * @param bool       $finish   Sweep, clear the page caches and the content health report now.
     * @return array{entry:array,deleted:int}|null Null when there is no such entry.
     */
    public static function delete_entry_at($feed_key, ?array $placed = null, $finish = true) {
        $feeds = get_option(self::OPTION_KEY, array());
        if (!is_array($feeds) || !isset($feeds[$feed_key]) || !is_array($feeds[$feed_key])) {
            return null;
        }
        $entry = $feeds[$feed_key];
        $deleted = 0;

        $db = class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode();
        if ($db) {
            if ($placed === null) {
                $placed = MyFeeds_DB_Manager::placed_product_ids();
            }
            // By name too, to catch rows written before the feed had its id.
            $deleted = MyFeeds_DB_Manager::delete_products_by_feed_id((int) ($entry['stable_id'] ?? 0), (string) ($entry['name'] ?? ''), $placed);
        }

        // An uploaded feed owns a file on disk; the entry going away must
        // take it with it.
        //
        // There used to be a second path, on admin_post, that dropped the
        // entry without deleting the feed's products. It was unreachable -
        // the Delete button is a plain <button> driven by AJAX, and no
        // nonce for that action was ever rendered - so it never fired; a
        // comment warned about it instead of it being removed. Removed on
        // 2026-09-04.
        if (class_exists('MyFeeds_Feed_Upload')) {
            MyFeeds_Feed_Upload::delete_by_url($entry['url'] ?? '');
        }

        // A source with state of its own (a running fetch, a part file)
        // takes it with it.
        do_action('myfeeds_feed_deleted', $entry, $feed_key);

        // Deleting the products took seconds; a delete another request
        // finished meanwhile is in the stored list, not in this copy.
        // Gone already: nothing to write.
        $feed_key = self::read_again($feeds, $feed_key);
        if ($feed_key !== null) {
            array_splice($feeds, $feed_key, 1);
            update_option(self::OPTION_KEY, $feeds);
        }

        if ($finish) {
            $deleted += self::after_deletion($placed);
        }
        return array('entry' => $entry, 'deleted' => $deleted);
    }

    /**
     * After the last entry of a request is deleted: the sweep of what no
     * entry claims any more (feed_id 0 leftovers and the like), then the
     * cached copies of the posts that showed the products, then the
     * content health report, which would otherwise keep its last answer
     * for an hour and not name the posts the deleted products left.
     *
     * @param array|null $placed placed_product_ids(), when already read.
     * @return int Rows the sweep deleted.
     */
    public static function after_deletion(?array $placed = null) {
        $swept = 0;
        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            $swept = max(0, (int) MyFeeds_DB_Manager::cleanup_orphaned_products($placed));
        }
        if (class_exists('MyFeeds_Page_Cache_Purge')) {
            MyFeeds_Page_Cache_Purge::purge_product_posts();
        }
        if (class_exists('MyFeeds_Dead_Products')) {
            MyFeeds_Dead_Products::bust_cache();
        }
        return $swept;
    }

    /**
     * What deleting these entries takes out of published content: the
     * placed products that leave (they become unavailable, as when a feed
     * is deleted) and the places they leave - posts, pages, patterns,
     * templates, block widgets. Read from the same list the delete path
     * reads, so the number said beforehand is the number that leaves.
     *
     * @param array[] $entries Feed entries.
     * @return array{products:int,posts:int,ids:string[]}
     */
    public static function leaving(array $entries) {
        if (!class_exists('MyFeeds_Batch_Importer') || !class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::table_exists()) {
            return array('products' => 0, 'posts' => 0, 'ids' => array());
        }
        $read = MyFeeds_Batch_Importer::placements();
        $ids = MyFeeds_DB_Manager::placed_in_scope($entries, MyFeeds_Batch_Importer::placed_ids());
        $leaving = array_fill_keys($ids, true);
        $posts = 0;
        foreach ($read['places'] as $place) {
            foreach ($place['feed'] as $id) {
                if (isset($leaving[$id])) {
                    $posts++;
                    break;
                }
            }
        }
        return array('products' => count($ids), 'posts' => $posts, 'ids' => $ids);
    }

    /**
     * AJAX handler: Delete feed and all its products
     */
    public function ajax_delete_feed() {
        check_ajax_referer('myfeeds_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Permission denied'));
            return;
        }
        
        $feeds = get_option(self::OPTION_KEY, array());
        $feed_key = self::key_of_row(
            is_array($feeds) ? $feeds : array(),
            isset($_POST['feed_key']) ? intval($_POST['feed_key']) : -1,
            isset($_POST['feed_sid']) ? sanitize_text_field(wp_unslash($_POST['feed_sid'])) : ''
        );

        if ($feed_key === null) {
            $this->send_entry_gone();
            return;
        }

        if (self::import_running()) {
            wp_send_json_error(array('message' => __('An import is running. Delete the feed when it has finished.', 'myfeeds-affiliate-feed-manager')));
            return;
        }

        $done = self::delete_entry_at($feed_key);
        $feed_name = (string) ($done['entry']['name'] ?? '') !== '' ? (string) $done['entry']['name'] : 'Unknown';
        $deleted_products = (int) ($done['deleted'] ?? 0);
        $feeds = get_option(self::OPTION_KEY, array());
        $feeds = is_array($feeds) ? $feeds : array();
        
        // Get updated stats
        $total_products = 0;
        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::table_exists()) {
            $total_products = MyFeeds_DB_Manager::get_active_product_count();
        }
        $avg_quality = count($feeds) > 0 ? round(array_sum(array_column($feeds, 'mapping_confidence')) / count($feeds)) : 0;

        MyFeeds_Logger::info("Feed '{$feed_name}' deleted. Removed {$deleted_products} products from DB.");

        // Without a source the screen is a different one - the ways in,
        // the sample offer - and what it offers is wired when the page
        // loads, so the browser loads it again. With one, every row after
        // the deleted one has moved up a key: the table comes back as it
        // renders now.
        $reload = MyFeeds_Source_Rules::current() === '';

        wp_send_json_success(array(
            'message' => sprintf('Feed "%s" deleted. %s products removed.', $feed_name, number_format_i18n($deleted_products)),
            'deleted_products' => $deleted_products,
            'total_products' => $total_products,
            'total_products_formatted' => number_format_i18n($total_products),
            'product_source' => MyFeeds_Source_Rules::label(),
            'avg_quality' => $avg_quality,
            'reload' => $reload,
            'table_html' => $reload ? '' : $this->feeds_table_html(),
        ));
    }
    
    /**
     * AJAX handler: Get current header stats (Fix 4)
     */
    public function ajax_get_header_stats() {
        check_ajax_referer('myfeeds_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => 'Permission denied'));
            return;
        }
        $feeds = get_option(self::OPTION_KEY, array());
        $total_products = 0;
        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::table_exists()) {
            $total_products = MyFeeds_DB_Manager::get_active_product_count();
        }
        $feeds = is_array($feeds) ? $feeds : array();
        $avg_quality = count($feeds) > 0 ? round(array_sum(array_column($feeds, 'mapping_confidence')) / count($feeds)) : 0;

        // Also return last sync info for Fix 3
        $last_sync = get_option('myfeeds_last_auto_sync', null);
        $last_sync_text = '';
        if ($last_sync && !empty($last_sync['time'])) {
            $last_sync_text = $last_sync['time'] . ' (' . self::get_sync_type_label($last_sync) . ')';
        }

        wp_send_json_success(array(
            'total_products' => $total_products,
            'total_products_formatted' => number_format_i18n($total_products),
            'product_source' => MyFeeds_Source_Rules::label(),
            'avg_quality' => $avg_quality,
            'last_sync_text' => $last_sync_text,
        ));
    }
    
    /**
     * Detect network from URL patterns
     */
    private function detect_network_from_url($url) {
        $url_patterns = array(
            'awin' => array('awin.com', 'awin1.com', 'zenaps.com', 'datafeed.api.productserve.com', 'affiliate-window'),
            'webgains' => array('webgains.com', 'platform-api.webgains.com', 'ikhnaie.link'),
            'admitad' => array('admitad.com', 'export.admitad.com', 'bywiola.com'),
            'tradedoubler' => array('tradedoubler.com', 'clkuk.tradedoubler'),
            'amazon' => array('amazon.', 'amzn.'),
            'ebay' => array('ebay.', 'rover.ebay'),
            'commissionjunction' => array('cj.com', 'commission-junction', 'dpbolvw.net', 'anrdoezrs.net', 'jdoqocy.com', 'kqzyfj.com', 'tkqlhce.com'),
            'shareasale' => array('shareasale.com'),
            'impact' => array('impact.com', 'impactradius.com', 'sjv.io'),
            'partnerize' => array('partnerize.com', 'performancehorizon.com', 'prf.hn'),
            'rakuten' => array('rakutenadvertising.com', 'linksynergy.com', 'click.linksynergy.com'),
        );
        
        foreach ($url_patterns as $network => $patterns) {
            foreach ($patterns as $pattern) {
                if (stripos($url, $pattern) !== false) {
                    return $network;
                }
            }
        }
        
        return null;
    }
    
    /**
     * Test feed URL for connectivity and format detection
     * Used by "Test Feed" button — downloads more data, higher timeout
     */
    public function test_feed_url($url, $format_hint = '') {
        $response = myfeeds_remote_get($url, array('timeout' => 60));
        
        if (is_wp_error($response)) {
            return new WP_Error('connection_failed', 'Could not connect to feed URL: ' . $response->get_error_message());
        }
        
        $body = wp_remote_retrieve_body($response);
        $http_code = wp_remote_retrieve_response_code($response);
        
        if ($http_code !== 200) {
            $explained = myfeeds_feed_http_explained($http_code, $url);
            return $explained ? $explained : new WP_Error('http_error', "HTTP Error $http_code when accessing feed");
        }
        
        if (empty($body)) {
            return new WP_Error('empty_response', 'Empty response from feed URL');
        }
        
        // Handle gzipped content (URL-based + magic bytes detection)
        $is_gzip = (function_exists('myfeeds_is_gzip_url') && myfeeds_is_gzip_url($url))
                   || substr($body, 0, 2) === "\x1f\x8b";
        if ($is_gzip) {
            $decoded = function_exists('gzdecode') ? @gzdecode($body) : false;
            if ($decoded !== false) {
                $body = $decoded;
            }
        }
        
        // Auto-detect format
        $detected_format = $this->detect_feed_format($body, $format_hint);
        
        if (!$detected_format) {
            return new WP_Error('format_detection_failed', 'Could not detect feed format');
        }
        
        // Parse first item as sample
        $sample_data = $this->parse_feed_sample($body, $detected_format);
        
        if (!$sample_data) {
            return new WP_Error('parsing_failed', 'Could not parse feed data');
        }
        
        return array(
            'format' => $detected_format,
            'sample_data' => $sample_data,
            'total_size' => strlen($body)
        );
    }
    
    /**
     * Quick feed test — partial download for fast validation during Create/Edit.
     * Downloads max 32KB with 10s timeout. Enough for format detection + sample parsing.
     * Returns test result array on success, WP_Error on failure.
     */
    private function quick_test_feed_url($url, $format_hint = '') {
        $is_likely_gzip = function_exists('myfeeds_is_gzip_url') && myfeeds_is_gzip_url($url);
        $response = myfeeds_remote_get($url, array(
            'timeout' => $is_likely_gzip ? 30 : 10,
            'limit_response_size' => $is_likely_gzip ? 2097152 : 32768, // 2MB for gzip, 32KB otherwise
        ));
        
        if (is_wp_error($response)) {
            return new \WP_Error('connection_failed', $response->get_error_message());
        }
        
        $http_code = wp_remote_retrieve_response_code($response);
        if ($http_code !== 200 && $http_code !== 206) {
            $explained = myfeeds_feed_http_explained($http_code, $url);
            return $explained ? $explained : new \WP_Error('http_error', "HTTP Error $http_code when accessing feed");
        }
        
        $body = wp_remote_retrieve_body($response);
        if (empty($body)) {
            return new \WP_Error('empty_response', 'Empty response from feed URL');
        }
        
        // Handle gzipped content (URL-based + magic bytes detection)
        $is_gzip = (function_exists('myfeeds_is_gzip_url') && myfeeds_is_gzip_url($url))
                   || substr($body, 0, 2) === "\x1f\x8b";
        if ($is_gzip) {
            $decoded = function_exists('gzdecode') ? @gzdecode($body) : false;
            if ($decoded !== false) {
                $body = $decoded;
            }
        }
        
        // Format detection works fine with partial data
        $detected_format = $this->detect_feed_format($body, $format_hint);
        if (!$detected_format) {
            return new \WP_Error('format_detection_failed', 'Could not detect feed format');
        }
        
        // Sample parsing — may fail with truncated XML/JSON, that's OK
        $sample_data = $this->parse_feed_sample($body, $detected_format);
        
        return array(
            'format' => $detected_format,
            'sample_data' => $sample_data,  // May be null/false for truncated data
            'partial' => true,
        );
    }
    
    /**
     * Detect feed format from content
     */
    private function detect_feed_format($content, $hint = '') {
        // Use hint if provided (csv_gz maps to csv — decompression handled by feed cache)
        if ($hint === 'csv_gz') {
            return 'csv';
        }
        $valid = array('csv', 'tsv', 'ssv', 'psv', 'xml', 'json', 'json_lines');
        if ($hint && in_array($hint, $valid, true)) {
            return $hint;
        }
        
        // Auto-detect based on content
        $content = trim($content);
        
        if (substr($content, 0, 5) === '<?xml' || substr($content, 0, 1) === '<') {
            return 'xml';
        }
        
        if (substr($content, 0, 1) === '{' || substr($content, 0, 1) === '[') {
            return 'json';
        }
        
        // Check for JSON Lines (each line is a JSON object)
        $lines = explode("\n", $content);
        if (count($lines) > 1 && substr(trim($lines[0]), 0, 1) === '{') {
            return 'json_lines';
        }
        
        // Auto-detect delimiter in first line
        $first_line = $lines[0] ?? '';
        $tab_count   = substr_count($first_line, "\t");
        $semi_count  = substr_count($first_line, ';');
        $pipe_count  = substr_count($first_line, '|');
        $comma_count = substr_count($first_line, ',');
        
        if ($tab_count > $comma_count && $tab_count > $semi_count && $tab_count > $pipe_count) return 'tsv';
        if ($semi_count > $comma_count && $semi_count > $tab_count && $semi_count > $pipe_count) return 'ssv';
        if ($pipe_count > $comma_count && $pipe_count > $tab_count && $pipe_count > $semi_count) return 'psv';
        
        // Default to CSV
        return 'csv';
    }
    
    /**
     * Parse feed sample data using Feed Reader
     */
    private function parse_feed_sample($content, $format) {
        $tmp_path = wp_tempnam('myfeeds_fmsample_');
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file for Feed Reader
        file_put_contents($tmp_path, $content);
        
        $reader = new MyFeeds_Feed_Reader();
        if (!$reader->open($tmp_path, $format)) {
            wp_delete_file($tmp_path);
            return false;
        }
        
        $first_item = $reader->read_next();
        $reader->close();
        wp_delete_file($tmp_path);
        
        return $first_item !== false ? $first_item : false;
    }
    
    /**
     * Convert XML element to array
     */
    private function xml_to_array($xml_element) {
        $array = array();
        
        foreach ($xml_element->children() as $child) {
            $name = $child->getName();
            
            if ($child->count() > 0) {
                $array[$name] = $this->xml_to_array($child);
            } else {
                $array[$name] = (string) $child;
            }
        }
        
        return $array;
    }
    
    /**
     * Register REST API routes with enhanced gender-aware search
     */
    public function register_rest_routes() {
        register_rest_route('myfeeds/v1', '/feeds', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_list_feeds'),
            'permission_callback' => function() { return current_user_can('manage_options'); },
        ));
        
        register_rest_route('myfeeds/v1', '/products', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_search_products'),
            'permission_callback' => function() { return current_user_can('edit_posts'); },
        ));
        
        register_rest_route('myfeeds/v1', '/product', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_get_single_product'),
            'permission_callback' => function() { return current_user_can('edit_posts'); },
        ));
        
        register_rest_route('myfeeds/v1', '/products-by-ids', array(
            'methods' => 'POST',
            'callback' => array($this, 'rest_get_products_by_ids'),
            'permission_callback' => function() { return current_user_can('edit_posts'); },
        ));
        
        register_rest_route('myfeeds/v1', '/product-sizes', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_get_product_sizes'),
            'permission_callback' => function() { return current_user_can('edit_posts'); },
        ));

        register_rest_route('myfeeds/v1', '/product-size-variants', array(
            'methods'  => 'GET',
            'callback' => array($this, 'rest_get_product_size_variants'),
            'permission_callback' => function() { return current_user_can('edit_posts'); },
        ));

        register_rest_route('myfeeds/v1', '/product-color-siblings', array(
            'methods' => 'GET',
            'callback' => array($this, 'rest_get_product_color_siblings'),
            'permission_callback' => function() { return current_user_can('edit_posts'); },
        ));
    }
    
    public function rest_list_feeds(WP_REST_Request $request) {
        return rest_ensure_response(get_option(self::OPTION_KEY, array()));
    }
    
    /**
     * REST API: Get multiple products by their IDs.
     * Used when showing selected products in the search modal (empty search).
     */
    public function rest_get_products_by_ids(WP_REST_Request $req) {
        $body = $req->get_json_params();

        // References: the id, the feed it came from and, for an item saved
        // before items carried their feed, the merchant and the link it
        // saved. Two feeds can hold one id for two products
        // (MyFeeds_DB_Manager::get_product()), so each answer carries
        // 'ref', its reference's place in the request: the id alone cannot
        // say which of two references it answers. 'ids' alone is what an
        // editor bundle from before this sends.
        if (isset($body['refs']) && is_array($body['refs'])) {
            $refs = array();
            foreach (array_slice(array_values($body['refs']), 0, 100) as $i => $ref) {
                if (!is_array($ref) || !isset($ref['id']) || !is_scalar($ref['id']) || (string) $ref['id'] === '') {
                    continue;
                }
                $refs[$i] = array(
                    'id'       => sanitize_text_field((string) $ref['id']),
                    'feed_id'  => isset($ref['feed_id']) && is_numeric($ref['feed_id']) ? (int) $ref['feed_id'] : 0,
                    'merchant' => isset($ref['merchant']) && is_scalar($ref['merchant']) ? sanitize_text_field((string) $ref['merchant']) : '',
                    // Only compared with the stored links, never output;
                    // sanitize_text_field() would strip its %-escapes.
                    'link'     => isset($ref['link']) && is_scalar($ref['link']) ? substr(trim((string) $ref['link']), 0, 2048) : '',
                );
            }
            if (empty($refs) || !class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::is_db_mode()) {
                return rest_ensure_response(array());
            }
            $products = array();
            foreach (MyFeeds_DB_Manager::get_products_for_refs($refs) as $i => $product) {
                if (is_array($product)) {
                    $product['ref'] = (int) $i;
                    $products[] = $product;
                }
            }
            if (function_exists('myfeeds_upgrade_product_image_urls')) {
                $products = myfeeds_upgrade_product_image_urls($products);
            }
            return rest_ensure_response($products);
        }

        $ids = isset($body['ids']) ? $body['ids'] : array();
        if (empty($ids) || !is_array($ids)) {
            return rest_ensure_response(array());
        }
        
        // Sanitize and limit
        $ids = array_map('sanitize_text_field', array_slice($ids, 0, 100));
        
        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            $products = array_values(MyFeeds_DB_Manager::get_products($ids));
            // Editor preview tiles consume this directly, so route through
            // the CDN-aware URL upgrader before serializing. Frontend
            // render_product_card() does the same — having the editor
            // mirror its output keeps the two surfaces visually consistent.
            if (function_exists('myfeeds_upgrade_product_image_urls')) {
                $products = myfeeds_upgrade_product_image_urls($products);
            }
            return rest_ensure_response($products);
        }

        return rest_ensure_response(array());
    }

    /**
     * REST API: Get available sizes for a product_name + colour combination.
     * Used in the detail view to show all size variants of a deduplicated product.
     */
    public function rest_get_product_sizes(WP_REST_Request $req) {
        $name = sanitize_text_field($req->get_param('name'));
        $colour = sanitize_text_field($req->get_param('colour'));

        if (empty($name)) {
            return rest_ensure_response(array());
        }

        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            $sizes = MyFeeds_DB_Manager::get_available_sizes($name, $colour);
            return rest_ensure_response($sizes);
        }

        return rest_ensure_response(array());
    }

    /**
     * REST API: Return colour-sibling variants for a product so the
     * detail modal in the picker can render clickable swatches.
     *
     * Read-only — does not touch the search result set, the deduplicator,
     * or any cached counts. Strictly additive on top of the existing
     * pipeline.
     */
    /**
     * Every size of the open product, each with its own row.
     *
     * The sizes endpoint returns labels; choosing a size has to change
     * the link, and the link belongs to the row for that size.
     */
    public function rest_get_product_size_variants(WP_REST_Request $req) {
        $id = (string) $req->get_param('id');
        if ($id === '') {
            return rest_ensure_response(array());
        }

        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            return rest_ensure_response(MyFeeds_DB_Manager::get_size_variants($id, (int) $req->get_param('feed_id')));
        }

        return rest_ensure_response(array());
    }

    public function rest_get_product_color_siblings(WP_REST_Request $req) {
        $id = sanitize_text_field($req->get_param('id'));
        if ($id === '') {
            return rest_ensure_response(array());
        }

        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            $siblings = MyFeeds_DB_Manager::get_color_siblings($id, (int) $req->get_param('feed_id'));
            // Detail-modal swatches render image_url straight from this
            // response, so route it through the same CDN upgrader the
            // selected-tiles and frontend cards use.
            if (function_exists('myfeeds_upgrade_product_image_urls')) {
                $siblings = myfeeds_upgrade_product_image_urls($siblings);
            }
            return rest_ensure_response($siblings);
        }

        return rest_ensure_response(array());
    }

    /**
     * Enhanced REST API search with gender-aware logic (fixed substring bug)
     * In DB mode: Uses SQL LIKE on product_name and brand (FULLTEXT-upgradeable)
     * In JSON mode: Original in-memory search with synonyms and scoring
     */
    public function rest_search_products(WP_REST_Request $req) {
        $query = sanitize_text_field($req->get_param('q'));
        if (!$query || strlen($query) < 2) {
            return $req->get_param('with_meta')
                ? rest_ensure_response(array('products' => array(), 'total' => 0, 'suggestion' => null, 'parsed' => null))
                : array();
        }

        $offset = intval($req->get_param('offset'));
        if ($offset < 0) $offset = 0;
        $limit = 50;
        $with_meta = (bool) $req->get_param('with_meta');

        // =====================================================================
        // DB MODE: SQL-based search — fast, no RAM spike
        // =====================================================================
        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            if ($with_meta && class_exists('MyFeeds_Search_Engine')) {
                $brand_param    = $req->get_param('brand');
                $merchant_param = $req->get_param('merchant');
                $colour_param   = $req->get_param('colour');
                $category_param = $req->get_param('category');
                $args = array(
                    'limit'          => $limit,
                    'offset'         => $offset,
                    'return_meta'    => true,
                    'brand'          => is_array($brand_param) ? array_map('sanitize_text_field', $brand_param) : array(),
                    'merchant'       => is_array($merchant_param) ? array_map('sanitize_text_field', $merchant_param) : array(),
                    'colour'         => is_array($colour_param) ? array_map('sanitize_text_field', $colour_param) : array(),
                    'category'       => is_array($category_param) ? array_map('sanitize_text_field', $category_param) : array(),
                    'min_price'      => $req->get_param('min_price') !== null ? (float) $req->get_param('min_price') : null,
                    'max_price'      => $req->get_param('max_price') !== null ? (float) $req->get_param('max_price') : null,
                    'on_sale'        => (bool) $req->get_param('on_sale'),
                    'in_stock'       => (bool) $req->get_param('in_stock'),
                    'sort'           => sanitize_key((string) $req->get_param('sort')) ?: 'relevance',
                    'include_facets' => (bool) $req->get_param('include_facets'),
                    // "Show partial matches" - the picker sends it only
                    // when the reader asked for it. Anything other than
                    // the literal 1 means word starts only.
                    'loose'          => $req->get_param('loose') === '1',
                );
                $wrapper = MyFeeds_Search_Engine::search($query, $args);
                return rest_ensure_response($wrapper);
            }
            $results = MyFeeds_DB_Manager::search_products($query, $limit, $offset);
            return rest_ensure_response(array_values($results));
        }
        
        // =====================================================================
        // JSON MODE: Original in-memory search (unchanged below)
        // =====================================================================
        myfeeds_log("REST Search called with query: " . $query, 'debug');

        $index_path = myfeeds_uploads_dir() . '/' . self::INDEX_FILE;
        if (!file_exists($index_path) || filemtime($index_path) < time() - DAY_IN_SECONDS) {
            $this->rebuild_feed_index();
        }
        
        $query = sanitize_text_field($req->get_param('q'));
        if (!$query || strlen($query) < 2) return array();

        $json = json_decode(file_get_contents($index_path), true);
        if (!is_array($json) || !isset($json['items'], $json['__search_fields'])) return array();

        $search_fields = $json['__search_fields'];
        $data = $json['items'];

        // Extract original keywords (without synonyms for main logic)
        $original_tokens = array_filter(array_map('trim', preg_split('/\s+/', strtolower($query))));
        myfeeds_log("Original tokens: " . implode(', ', $original_tokens), 'debug');
        
        // Extended token list with comprehensive German/English synonyms for smart search
        $all_tokens = $original_tokens;
        $synonyms = array(
            // Gender terms - CRITICAL for mixed language search + ENHANCED with children terms
            'women'    => array('damen', 'frau', 'frauen', 'woman', 'dame', 'female', 'lady', 'ladies'),
            'woman'    => array('damen', 'frau', 'frauen', 'women', 'dame', 'female', 'lady', 'ladies'),
            'damen'    => array('women', 'woman', 'frau', 'frauen', 'dame', 'female', 'lady', 'ladies'),
            'frau'     => array('women', 'woman', 'damen', 'frauen', 'dame', 'female', 'lady', 'ladies'),
            'frauen'   => array('women', 'woman', 'damen', 'frau', 'dame', 'female', 'lady', 'ladies'),
            'dame'     => array('women', 'woman', 'damen', 'frau', 'frauen', 'female', 'lady', 'ladies'),
            'female'   => array('women', 'woman', 'damen', 'frau', 'frauen', 'dame', 'lady', 'ladies'),
            'lady'     => array('women', 'woman', 'damen', 'frau', 'frauen', 'dame', 'female', 'ladies'),
            'ladies'   => array('women', 'woman', 'damen', 'frau', 'frauen', 'dame', 'female', 'lady'),
            
            'men'      => array('herren', 'mann', 'männer', 'herr', 'male', 'gentleman', 'gentlemen'),
            'herren'   => array('men', 'mann', 'männer', 'herr', 'male', 'gentleman', 'gentlemen'),
            'mann'     => array('men', 'herren', 'männer', 'herr', 'male', 'gentleman', 'gentlemen'),
            'männer'   => array('men', 'herren', 'mann', 'herr', 'male', 'gentleman', 'gentlemen'),
            'herr'     => array('men', 'herren', 'mann', 'männer', 'male', 'gentleman', 'gentlemen'),
            'male'     => array('men', 'herren', 'mann', 'männer', 'herr', 'gentleman', 'gentlemen'),
            'gentleman' => array('men', 'herren', 'mann', 'männer', 'herr', 'male', 'gentlemen'),
            'gentlemen' => array('men', 'herren', 'mann', 'männer', 'herr', 'male', 'gentleman'),
            
            // Children/Kids terms - SYSTEMATIC German/English + Singular/Plural
            'girls'    => array('mädchen', 'girl'),
            'girl'     => array('mädchen', 'girls'),
            'mädchen'  => array('girls', 'girl'),
            'boys'     => array('jungen', 'boy', 'junge'),
            'boy'      => array('jungen', 'boys', 'junge'),
            'junge'    => array('boys', 'boy', 'jungen'),
            'jungen'   => array('boys', 'boy', 'junge'),
            'kids'     => array('kinder', 'children', 'kid', 'kind'),
            'kid'      => array('kinder', 'children', 'kids', 'kind'),
            'kind'     => array('kinder', 'children', 'kids', 'kid'),
            'kinder'   => array('kids', 'children', 'kid', 'kind'),
            'children' => array('kinder', 'kids', 'kid', 'kind'),
            
            // SYSTEMATIC Clothing Terms - German/English + Singular/Plural
            'shirt'    => array('hemd', 'shirts', 'hemden'),
            'shirts'   => array('hemd', 'shirt', 'hemden'),
            'hemd'     => array('shirt', 'shirts', 'hemden'),
            'hemden'   => array('shirt', 'shirts', 'hemd'),
            'jacket'   => array('jacke', 'jackets', 'jacken'),
            'jackets'  => array('jacke', 'jacket', 'jacken'),
            'jacke'    => array('jacket', 'jackets', 'jacken'),
            'jacken'   => array('jacket', 'jackets', 'jacke'),
            'shoe'     => array('schuh', 'shoes', 'schuhe'),
            'shoes'    => array('schuh', 'shoe', 'schuhe'),
            'schuh'    => array('shoe', 'shoes', 'schuhe'),
            'schuhe'   => array('shoe', 'shoes', 'schuh'),
            // CRITICAL: Sneaker synonyms - was missing!
            'sneaker'  => array('sneakers', 'turnschuh', 'turnschuhe', 'sportschuh', 'sportschuhe'),
            'sneakers' => array('sneaker', 'turnschuh', 'turnschuhe', 'sportschuh', 'sportschuhe'),
            'turnschuh' => array('sneaker', 'sneakers', 'turnschuhe', 'sportschuh', 'sportschuhe'),
            'turnschuhe' => array('sneaker', 'sneakers', 'turnschuh', 'sportschuh', 'sportschuhe'),
            'sportschuh' => array('sneaker', 'sneakers', 'turnschuh', 'turnschuhe', 'sportschuhe'),
            'sportschuhe' => array('sneaker', 'sneakers', 'turnschuh', 'turnschuhe', 'sportschuh'),
            'pant'     => array('hose', 'pants', 'hosen'),
            'pants'    => array('hose', 'pant', 'hosen'),
            'hose'     => array('pant', 'pants', 'hosen'),
            'hosen'    => array('pant', 'pants', 'hose'),
            'dress'    => array('kleid', 'dresses', 'kleider'),
            'dresses'  => array('kleid', 'dress', 'kleider'),
            'kleid'    => array('dress', 'dresses', 'kleider'),
            'kleider'  => array('dress', 'dresses', 'kleid'),
            'hat'      => array('hut', 'hats', 'hüte'),
            'hats'     => array('hut', 'hat', 'hüte'),
            'hut'      => array('hat', 'hats', 'hüte'),
            'hüte'     => array('hat', 'hats', 'hut'),
            'cap'      => array('mütze', 'caps', 'mützen'),
            'caps'     => array('mütze', 'cap', 'mützen'),
            'mütze'    => array('cap', 'caps', 'mützen'),
            'mützen'   => array('cap', 'caps', 'mütze'),
            
            // SYSTEMATIC Colors - German/English
            'black'    => array('schwarz'),
            'schwarz'  => array('black'),
            'white'    => array('weiß', 'weiss'),
            'weiß'     => array('white', 'weiss'),
            'weiss'    => array('white', 'weiß'),
            'red'      => array('rot'),
            'rot'      => array('red'),
            'blue'     => array('blau'),
            'blau'     => array('blue'),
            'green'    => array('grün'),
            'grün'     => array('green'),
            'yellow'   => array('gelb'),
            'gelb'     => array('yellow'),
            'brown'    => array('braun'),
            'braun'    => array('brown'),
            'gray'     => array('grau', 'grey'),
            'grey'     => array('grau', 'gray'),
            'grau'     => array('gray', 'grey'),
            
            // SYSTEMATIC Accessories - German/English + Singular/Plural
            'bag'      => array('tasche', 'bags', 'taschen'),
            'bags'     => array('tasche', 'bag', 'taschen'),
            'tasche'   => array('bag', 'bags', 'taschen'),
            'taschen'  => array('bag', 'bags', 'tasche'),
            'watch'    => array('uhr', 'watches', 'uhren'),
            'watches'  => array('uhr', 'watch', 'uhren'),
            'uhr'      => array('watch', 'watches', 'uhren'),
            'uhren'    => array('watch', 'watches', 'uhr'),
            'belt'     => array('gürtel', 'belts'),
            'belts'    => array('gürtel', 'belt'),
            'gürtel'   => array('belt', 'belts'),
            
            // Numbers - German/English/Digits as requested
            'eins'     => array('one', '1'),
            'one'      => array('eins', '1'),
            '1'        => array('eins', 'one'),
            'zwei'     => array('two', '2'),
            'two'      => array('zwei', '2'),
            '2'        => array('zwei', 'two'),
            'drei'     => array('three', '3'),
            'three'    => array('drei', '3'),
            '3'        => array('drei', 'three'),
            'vier'     => array('four', '4'),
            'four'     => array('vier', '4'),
            '4'        => array('vier', 'four'),
            'fünf'     => array('five', '5'),
            'five'     => array('fünf', '5'),
            '5'        => array('fünf', 'five'),
            'sechs'    => array('six', '6'),
            'six'      => array('sechs', '6'),
            '6'        => array('sechs', 'six'),
            'sieben'   => array('seven', '7'),
            'seven'    => array('sieben', '7'),
            '7'        => array('sieben', 'seven'),
            'acht'     => array('eight', '8'),
            'eight'    => array('acht', '8'),
            '8'        => array('acht', 'eight'),
            'neun'     => array('nine', '9'),
            'nine'     => array('neun', '9'),
            '9'        => array('neun', 'nine'),
            'zehn'     => array('ten', '10'),
            'ten'      => array('zehn', '10'),
            '10'       => array('zehn', 'ten'),

        );
        
        foreach ($original_tokens as $token) {
            if (isset($synonyms[$token])) {
                $all_tokens = array_merge($all_tokens, $synonyms[$token]);
            }
        }

        // Gender exclusion logic - Complete German and English variations + Children terms
        $male_terms = array('men', 'herren', 'mann', 'männer', 'herr', 'male', 'gentleman', 'gentlemen', 'boys', 'boy', 'junge', 'jungen');
        $female_terms = array('women', 'damen', 'frau', 'frauen', 'woman', 'dame', 'female', 'lady', 'ladies', 'girls', 'girl', 'mädchen');
        
        $search_for_male = false;
        $search_for_female = false;
        
        foreach ($original_tokens as $token) {
            if (in_array($token, $male_terms)) {
                $search_for_male = true;
                myfeeds_log("Male search detected: $token", 'debug');
            }
            if (in_array($token, $female_terms)) {
                $search_for_female = true;
                myfeeds_log("Female search detected: $token", 'debug');
            }
        }

        $results = array();
        $excluded_count = 0;
        $processed_count = 0;
        
        foreach ($data as $entry) {
            $processed_count++;
            
            // Collect all searchable content of the product
            $all_product_text = '';
            $title_text = '';
            $description_text = '';
            
            foreach ($search_fields as $field => $weight) {
                if (!empty($entry[$field])) {
                    $field_value = $this->extract_field_value($entry, $field);
                    if (is_array($field_value)) {
                        $field_value = implode(' ', $field_value);
                    }
                    $field_value_lower = strtolower($field_value);
                    $all_product_text .= ' ' . $field_value_lower;
                    
                    // Separate title and description for priority scoring
                    if ($field === 'title') {
                        $title_text = $field_value_lower;
                    } elseif (in_array($field, array('description', 'product_description', 'long_description'))) {
                        $description_text .= ' ' . $field_value_lower;
                    }
                }
            }
            
            // Apply gender exclusion - Only when searching for a specific gender
            $gender_conflict = false;
            
            if ($search_for_male && !$search_for_female) {
                // Search for male products - exclude pure female products
                $contains_female_terms = false;
                $contains_male_terms = false;
                
                // Check for female terms with WORD BOUNDARIES (not substring)
                foreach ($female_terms as $female_term) {
                    if (preg_match('/\b' . preg_quote($female_term, '/') . '\b/i', $all_product_text)) {
                        $contains_female_terms = true;
                        myfeeds_log("Found female term (word boundary): $female_term", 'debug');
                        break;
                    }
                }
                
                // Check for male terms with WORD BOUNDARIES (not substring)
                foreach ($male_terms as $male_term) {
                    if (preg_match('/\b' . preg_quote($male_term, '/') . '\b/i', $all_product_text)) {
                        $contains_male_terms = true;
                        myfeeds_log("Found male term (word boundary): $male_term", 'debug');
                        break;
                    }
                }
                
                // If only female terms found, exclude
                if ($contains_female_terms && !$contains_male_terms) {
                    $gender_conflict = true;
                    myfeeds_log("Excluded female product: " . substr($entry['title'], 0, 50), 'error');
                }
            } elseif ($search_for_female && !$search_for_male) {
                // Search for female products - exclude pure male products
                $contains_male_terms = false;
                $contains_female_terms = false;
                
                // Check for male terms with WORD BOUNDARIES (not substring)
                foreach ($male_terms as $male_term) {
                    if (preg_match('/\b' . preg_quote($male_term, '/') . '\b/i', $all_product_text)) {
                        $contains_male_terms = true;
                        myfeeds_log("Found male term (word boundary): $male_term", 'debug');
                        break;
                    }
                }
                
                // Check for female terms with WORD BOUNDARIES (not substring)
                foreach ($female_terms as $female_term) {
                    if (preg_match('/\b' . preg_quote($female_term, '/') . '\b/i', $all_product_text)) {
                        $contains_female_terms = true;
                        myfeeds_log("Found female term (word boundary): $female_term", 'debug');
                        break;
                    }
                }
                
                // If only male terms found, exclude
                if ($contains_male_terms && !$contains_female_terms) {
                    $gender_conflict = true;
                    myfeeds_log("Excluded male product: " . substr($entry['title'], 0, 50), 'error');
                }
            }
            
            // Skip products with gender conflict
            if ($gender_conflict) {
                $excluded_count++;
                continue;
            }
            
            // ENHANCED SMART SEARCH: Flexible keyword matching without restrictive first keyword rule
            // All keywords must be found somewhere (title, description, brand, etc.) for maximum flexibility
            if (count($original_tokens) > 0) {
                $all_keywords_found = true;
                $missing_keywords = array();
                
                myfeeds_log("FLEXIBLE SEARCH: Checking all keywords: " . implode(', ', $original_tokens), 'debug');
                
                foreach ($original_tokens as $keyword) {
                    $keyword_found_somewhere = false;
                    
                    // Check in all searchable fields (title, description, brand, etc.)
                    foreach ($search_fields as $field => $weight) {
                        if (!empty($entry[$field])) {
                            $field_value = strtolower($this->extract_field_value($entry, $field));
                            if (is_array($field_value)) {
                                $field_value = implode(' ', $field_value);
                            }
                            
                            // Check exact keyword match
                            if (preg_match('/\b' . preg_quote($keyword, '/') . '\b/i', $field_value)) {
                                $keyword_found_somewhere = true;
                                myfeeds_log("KEYWORD '$keyword' found in $field: " . substr($field_value, 0, 30), 'info');
                                break;
                            }
                            
                            // Check synonyms
                            if (isset($synonyms[$keyword])) {
                                foreach ($synonyms[$keyword] as $synonym) {
                                    if (preg_match('/\b' . preg_quote($synonym, '/') . '\b/i', $field_value)) {
                                        $keyword_found_somewhere = true;
                                        myfeeds_log("SYNONYM '$synonym' (for '$keyword') found in $field: " . substr($field_value, 0, 30), 'info');
                                        break 2;
                                    }
                                }
                            }
                        }
                    }
                    
                    if (!$keyword_found_somewhere) {
                        $all_keywords_found = false;
                        $missing_keywords[] = $keyword;
                        myfeeds_log("MISSING KEYWORD: '$keyword' not found anywhere in product", 'error');
                    }
                }
                
                if (!$all_keywords_found) {
                    myfeeds_log("PRODUCT REJECTED: Missing keywords: " . implode(', ', $missing_keywords) . " in product: " . substr($entry['title'], 0, 50), 'error');
                    continue; // Skip this product - not all keywords found
                }
                
                myfeeds_log("ALL KEYWORDS FOUND: Product accepted for scoring: " . substr($entry['title'], 0, 50), 'info');
            }
            
            // Rule: At least 50% of keywords must be found, with high preference for title matches
            $min_required_matches = ceil(count($original_tokens) * 0.5); // At least 50% of keywords
            
            // For single keyword searches, it must be found somewhere (title, brand, or description)
            // ENHANCED: Support both word boundary AND substring "contains" matching
            if (count($original_tokens) === 1) {
                $single_keyword = $original_tokens[0];
                $found_somewhere = false;
                
                myfeeds_log("ENHANCED SINGLE WORD SEARCH: '$single_keyword' - checking word boundary AND substring contains", 'debug');
                
                // Check in title, brand, and all searchable fields
                foreach ($search_fields as $field => $weight) {
                    if (!empty($entry[$field])) {
                        $field_value = strtolower($this->extract_field_value($entry, $field));
                        if (is_array($field_value)) {
                            $field_value = implode(' ', $field_value);
                        }
                        
                        // METHOD 1: Check exact keyword with word boundaries (highest priority)
                        if (preg_match('/\b' . preg_quote($single_keyword, '/') . '\b/i', $field_value)) {
                            $found_somewhere = true;
                            myfeeds_log("WORD BOUNDARY match for '$single_keyword' in $field: " . substr($field_value, 0, 50), 'info');
                            break;
                        }
                        
                        // METHOD 2: NEW - Check "contains" substring match (e.g., "suit" in "Bodysuit")
                        if (strpos($field_value, $single_keyword) !== false) {
                            $found_somewhere = true;
                            myfeeds_log("SUBSTRING CONTAINS match for '$single_keyword' in $field: " . substr($field_value, 0, 50), 'info');
                            break;
                        }
                        
                        // METHOD 3: Check synonyms with word boundaries
                        if (isset($synonyms[$single_keyword])) {
                            foreach ($synonyms[$single_keyword] as $synonym) {
                                if (preg_match('/\b' . preg_quote($synonym, '/') . '\b/i', $field_value)) {
                                    $found_somewhere = true;
                                    myfeeds_log("SYNONYM WORD BOUNDARY match for '$synonym' (from '$single_keyword') in $field: " . substr($field_value, 0, 50), 'info');
                                    break 2;
                                }
                                
                                // METHOD 4: NEW - Check synonym "contains" substring match  
                                if (strpos($field_value, strtolower($synonym)) !== false) {
                                    $found_somewhere = true;
                                    myfeeds_log("SYNONYM SUBSTRING match for '$synonym' (from '$single_keyword') in $field: " . substr($field_value, 0, 50), 'info');
                                    break 2;
                                }
                            }
                        }
                    }
                }
                
                if (!$found_somewhere) {
                    myfeeds_log("SINGLE WORD '$single_keyword' not found anywhere in product: " . substr($entry['title'], 0, 50), 'error');
                    continue; // Skip this product
                }
            }
            
            // Check if we have enough keyword matches (for multi-keyword searches)
            $keywords_found = 0;
            $title_keyword_matches = 0;
            $title_synonym_matches = 0;
            $brand_matches = 0;
            $description_matches = 0;
            
            foreach ($original_tokens as $original_token) {
                $token_found = false;
                
                // Check the original token in title first (highest priority)
                if (preg_match('/\b' . preg_quote($original_token, '/') . '\b/i', $title_text)) {
                    $token_found = true;
                    $title_keyword_matches++;
                }
                
                // Check in brand field (high priority for brand names like "nike")
                if (!$token_found && !empty($entry['brand'])) {
                    $brand_text = strtolower($entry['brand']);
                    if (preg_match('/\b' . preg_quote($original_token, '/') . '\b/i', $brand_text)) {
                        $token_found = true;
                        $brand_matches++;
                    }
                }
                
                // If not found, check synonyms in title
                if (!$token_found && isset($synonyms[$original_token])) {
                    foreach ($synonyms[$original_token] as $synonym) {
                        if (preg_match('/\b' . preg_quote($synonym, '/') . '\b/i', $title_text)) {
                            $token_found = true;
                            $title_synonym_matches++;
                            break;
                        }
                    }
                }
                
                // Check in other searchable fields
                if (!$token_found) {
                    foreach ($search_fields as $field => $weight) {
                        if ($field === 'title' || empty($entry[$field])) continue;
                        
                        $field_value = strtolower($this->extract_field_value($entry, $field));
                        if (is_array($field_value)) {
                            $field_value = implode(' ', $field_value);
                        }
                        
                        if (preg_match('/\b' . preg_quote($original_token, '/') . '\b/i', $field_value)) {
                            $token_found = true;
                            if (in_array($field, array('description', 'product_description', 'long_description'))) {
                                $description_matches++;
                            }
                            break;
                        }
                        
                        // Check synonyms in other fields
                        if (!$token_found && isset($synonyms[$original_token])) {
                            foreach ($synonyms[$original_token] as $synonym) {
                                if (preg_match('/\b' . preg_quote($synonym, '/') . '\b/i', $field_value)) {
                                    $token_found = true;
                                    if (in_array($field, array('description', 'product_description', 'long_description'))) {
                                        $description_matches++;
                                    }
                                    break 2;
                                }
                            }
                        }
                    }
                }
                
                if ($token_found) {
                    $keywords_found++;
                }
            }
            
            // Only include products with enough keyword matches
            if ($keywords_found >= $min_required_matches) {
                // Calculate sophisticated priority score (Google-style)
                $score = 0;
                
                // PRIORITY 1: All keywords in title = 1000 points
                if ($title_keyword_matches === count($original_tokens)) {
                    $score += 1000;
                    myfeeds_log("PRIORITY 1: All keywords in title - " . substr($entry['title'], 0, 50), 'debug');
                }
                // PRIORITY 2: Mix of title keywords and title synonyms = 800 points
                elseif (($title_keyword_matches + $title_synonym_matches) === count($original_tokens)) {
                    $score += 800;
                    myfeeds_log("PRIORITY 2: Keywords + synonyms in title - " . substr($entry['title'], 0, 50), 'debug');
                }
                // PRIORITY 3: Some keywords in title + brand matches = 600 points
                elseif ($title_keyword_matches > 0 && $brand_matches > 0) {
                    $score += 600;
                    myfeeds_log("PRIORITY 3: Title + brand matches - " . substr($entry['title'], 0, 50), 'debug');
                }
                // PRIORITY 4: Title + description mix = 400 points
                elseif ($title_keyword_matches > 0 || $title_synonym_matches > 0) {
                    $score += 400;
                    myfeeds_log("PRIORITY 4: Title + other matches - " . substr($entry['title'], 0, 50), 'debug');
                }
                // PRIORITY 5: Other combinations = 200 points
                else {
                    $score += 200;
                    myfeeds_log("PRIORITY 5: Other combinations - " . substr($entry['title'], 0, 50), 'debug');
                }
                
                // Bonus points for specific match types
                $score += $title_keyword_matches * 100;  // Big bonus for title keywords
                $score += $title_synonym_matches * 50;   // Medium bonus for title synonyms
                $score += $brand_matches * 75;           // Good bonus for brand matches
                $score += $description_matches * 10;     // Small bonus for description
                
                // Bonus for high keyword match percentage
                $match_percentage = (count($original_tokens) > 0) ? ($keywords_found / count($original_tokens)) * 100 : 0;
                $score += $match_percentage;
                
                if ($score > 0) {
                    $results[] = array('product' => $entry, 'score' => $score);
                    myfeeds_log("Added product with score $score: " . substr($entry['title'], 0, 50), 'info');
                }
            } else {
                myfeeds_log("Rejected product - not enough keywords ($keywords_found/" . count($original_tokens) . "): " . substr($entry['title'], 0, 50), 'error');
            }
        }

        myfeeds_log("Search stats - Processed: $processed_count, Gender-excluded: $excluded_count, Results: " . count($results), 'info');

        usort($results, function($a, $b){ return $b['score'] - $a['score']; });
        $top = array_slice($results, 0, 50);
        $final = array_map(function($e){ return $e['product']; }, $top);
        return rest_ensure_response($final);
    }
    
    public function rest_get_single_product(WP_REST_Request $request) {
        $id = sanitize_text_field($request->get_param('id'));
        $color = sanitize_text_field($request->get_param('color'));
        $image_url = sanitize_text_field($request->get_param('image_url'));
        
        if (!$id) {
            return new WP_Error('missing_id', 'Missing product ID', array('status' => 400));
        }
        
        // =====================================================================
        // DB MODE: Direct query by external_id
        // =====================================================================
        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            // The feed, or the merchant a block saved: another feed may
            // hold the same id for another product.
            $product = MyFeeds_DB_Manager::get_product(
                (string) $id,
                (int) $request->get_param('feed_id'),
                sanitize_text_field((string) $request->get_param('merchant'))
            );
            if ($product) {
                return rest_ensure_response($product);
            }
            return new WP_Error('not_found', 'Product not found', array('status' => 404));
        }
        
        // =====================================================================
        // JSON MODE: Original file-based lookup (unchanged below)
        // =====================================================================
        $this->log_api_debug('single_product_request', array(
            'requested_id' => $id,
            'color' => $color,
            'image_url' => $image_url ? substr($image_url, 0, 50) : '',
        ));

        $index_path = myfeeds_uploads_dir() . '/' . self::INDEX_FILE;
        
        if (!file_exists($index_path)) {
            $this->log_api_debug('single_product_error', array(
                'requested_id' => $id,
                'error' => 'index_not_found',
            ));
            return new WP_Error('missing_index', 'Product index not found', array('status' => 404));
        }
        
        $json = json_decode(file_get_contents($index_path), true);
        $items = isset($json['items']) ? $json['items'] : array();
        
        $this->log_api_debug('single_product_index_loaded', array(
            'requested_id' => $id,
            'index_items_count' => count($items),
        ));
        
        // SIMPLE FIX: Direct key access with string casting
        $search_id = (string)$id;
        
        // First try: Direct key access (fastest)
        if (isset($items[$search_id])) {
            $found = $items[$search_id];
            $this->log_api_debug('single_product_found', array(
                'requested_id' => $id,
                'found_via' => 'direct_key',
                'found_id' => $found['id'] ?? 'MISSING',
                'found_title' => isset($found['title']) ? substr($found['title'], 0, 30) : '',
            ));
            return $found;
        }
        
        // Second try: Search through values (in case key structure is different)
        foreach ($items as $key => $product) {
            if (isset($product['id']) && (string)$product['id'] === $search_id) {
                $this->log_api_debug('single_product_found', array(
                    'requested_id' => $id,
                    'found_via' => 'loop_search',
                    'found_key' => $key,
                    'found_id' => $product['id'],
                    'found_title' => isset($product['title']) ? substr($product['title'], 0, 30) : '',
                ));
                return $product;
            }
        }
        
        $this->log_api_debug('single_product_NOT_FOUND', array(
            'requested_id' => $id,
            'search_id' => $search_id,
            'first_5_keys' => array_slice(array_keys($items), 0, 5),
        ));
        
        return new WP_Error('not_found', 'Product not found', array('status' => 404));
    }
    
    /**
     * Safe debug logging for API
     */
    private function log_api_debug($event, $data) {
        $message = 'MYFEEDS_API_' . $event . ': ' . wp_json_encode($data, JSON_UNESCAPED_SLASHES);
        myfeeds_log($message, 'debug');
    }
    
    /**
     * Rebuild product index with all feeds
     */
    public function rebuild_feed_index() {
        myfeeds_log('Rebuilding feed index...', 'info');

        $feeds = get_option(self::OPTION_KEY, array());
        $items = array();
        $seen = array();

        $search_fields = array(
            'title'               => 3,
            'brand'               => 2,
            'shopname'            => 1,
            'attributes.color'    => 2,
            'attributes.material' => 1,
            'attributes.style'    => 1,
            'attributes.occasion' => 1,
        );

        foreach ($feeds as $feed_key => $feed) {
            myfeeds_log("Processing feed: " . $feed['name'], 'debug');

            // Kept per feed so the rows can be written with the feed they
            // actually came from. The shared $items below still collects
            // everything for the JSON index path.
            $feed_items = array();

            $resp = myfeeds_remote_get($feed['url'], array('timeout' => 30));
            if (is_wp_error($resp)) {
                myfeeds_log('Feed error: ' . $feed['url'] . ' - ' . $resp->get_error_message(), 'error');
                continue;
            }

            $body = wp_remote_retrieve_body($resp);
            if (substr($body, 0, 2) === "\x1f\x8b") {
                $decoded = @gzdecode($body);
                if ($decoded !== false) $body = $decoded;
            }

            // Write to temp file and use Feed Reader for multi-format support
            $tmp_path = wp_tempnam('myfeeds_rebuild_');
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Temp file for Feed Reader
            file_put_contents($tmp_path, $body);
            unset($body);
            
            $reader = new MyFeeds_Feed_Reader();
            if (!$reader->open($tmp_path, $feed['detected_format'] ?? '')) {
                wp_delete_file($tmp_path);
                myfeeds_log('Feed Reader cannot open feed: ' . $feed['name'], 'error');
                continue;
            }
            
            $product_count = 0;
            
            while (($raw = $reader->read_next()) !== false) {
                // Apply stored mapping to raw data
                $mapped = $this->map_product($raw, $feed['mapping']);

                // SINGLE SOURCE OF TRUTH: Process all critical fields from raw data
                $mapped = $this->process_critical_fields($mapped, $raw);

                // Add additional fields for exact matching
                if (isset($mapped['attributes']['color'][0])) {
                    $mapped['color'] = $mapped['attributes']['color'][0];
                }

                $dedup_key = strtolower(trim(is_array($mapped['image_url'] ?? '') ? ($mapped['image_url'][0] ?? '') : (string)($mapped['image_url'] ?? '')));

                if (!$dedup_key && !empty($mapped['id'])) {
                    $color = strtolower(trim(is_array($mapped['attributes']['color'][0] ?? '') ? '' : (string)($mapped['attributes']['color'][0] ?? '')));
                    $image_hash = md5(isset($mapped['image_url']) ? $mapped['image_url'] : '');
                    $dedup_key = $mapped['id'] . '|' . $color . '|' . $image_hash;
                }

                if (!$dedup_key || isset($seen[$dedup_key])) continue;
                $seen[$dedup_key] = true;

                if (!empty($mapped['id'])) {
                    $mapped['feed_name'] = $feed['name'];
                    $items[(string)$mapped['id']] = $mapped;
                    $feed_items[(string)$mapped['id']] = $mapped;
                    $product_count++;
                }
            }
            
            $reader->close();
            wp_delete_file($tmp_path);
            
            // Update feed product count
            $feeds[$feed_key]['product_count'] = $product_count;
            $feeds[$feed_key]['last_sync'] = current_time('mysql');

            // Write this feed's rows now, tagged with this feed.
            //
            // They used to be collected across every feed and written once
            // at the end as upsert_batch($items, 0, ''), which left every
            // row with feed_id = 0 and no feed name - and product_to_row()
            // then filled feed_name from the merchant field. Deleting the
            // feed later matched neither the id nor the name, so the
            // products stayed in the database and kept showing up in the
            // picker and in the header count. Measured on the test site:
            // 5,792 products belonging to feeds that no longer existed.
            if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode() && !empty($feed_items)) {
                $stable_id = (int) ($feeds[$feed_key]['stable_id'] ?? 0);
                if ($stable_id === 0) {
                    $stable_id = (int) MyFeeds_DB_Manager::assign_stable_id($feeds[$feed_key]);
                }

                if ($stable_id > 0) {
                    MyFeeds_DB_Manager::upsert_batch($feed_items, $stable_id, $feed['name']);
                } else {
                    myfeeds_log("Rebuild: refusing to write '{$feed['name']}' without a stable_id - "
                        . 'rows that carry no feed cannot be removed with it.', 'error');
                }
            }

            myfeeds_log("Processed $product_count products from feed: " . $feed['name'], 'info');
        }

        // Save updated feeds with product counts
        update_option(self::OPTION_KEY, $feeds);

        // DB mode: rows were already written per feed inside the loop above.
        if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode()) {
            myfeeds_log('Feed index written to DB (' . count($items) . ' total items)', 'info');
        } else {
            $path = myfeeds_uploads_dir() . '/' . self::INDEX_FILE;

            $output = array(
                '__search_fields' => $search_fields,
                'items' => $items,
            );

            file_put_contents($path, json_encode($output));
            myfeeds_log('Feed index written: ' . $path . ' (' . count($items) . ' total items)', 'info');
        }
        
        // CRITICAL: Clear all product transient caches after rebuild
        // This ensures fresh data is loaded on next page view
        $this->clear_product_cache();
    }
    
    /**
     * Clear all myfeeds product transient caches
     * Called after feed index rebuild to ensure fresh data
     */
    private function clear_product_cache() {
        global $wpdb;
        
        // Delete all transients starting with 'myfeeds_product_'
        $wpdb->query(
            "DELETE FROM {$wpdb->options} 
             WHERE option_name LIKE '_transient_myfeeds_product_%' 
             OR option_name LIKE '_transient_timeout_myfeeds_product_%'"
        );
        
        myfeeds_log('Cleared all myfeeds product caches', 'info');
    }
    
    /**
     * SINGLE SOURCE OF TRUTH: Process all critical fields from raw CSV data
     * This method handles: ID, Title, Images, Brand, Merchant, Prices, Discounts, Shipping
     * 
     * Architecture: Instead of scattered logic, all field processing happens here
     * This ensures consistency and makes future network additions simple
     */
    /**
     * Parse a price value that may contain currency text.
     * Handles: "2.00", "2.00 EUR", "EUR 2.00", "2,00", "$19.99"
     */
    private static function parse_price_value($value) {
        return myfeeds_parse_price($value);
    }
    
    /**
     * Safely get a string value from a raw field that may be an array.
     * Arrays (from XML repeated elements) return first element.
     * Strings return trimmed string.
     */
    private static function safe_string_value($value) {
        if (is_array($value)) {
            return isset($value[0]) ? trim((string) $value[0]) : '';
        }
        return trim((string) $value);
    }
    
    /**
     * Say so when an AWIN feed carries no tracked link.
     *
     * Create-a-Feed lets the publisher choose the columns. Leave out
     * aw_deep_link and every row still has merchant_deep_link, the
     * shop's own address: the import runs, the cards look right, each
     * click reaches the shop - and none of them is a click AWIN ever
     * sees. Nothing fails, so nothing is noticed until a month's
     * commission is missing. The link is not ours to invent; this is
     * the one moment the owner is looking at the feed.
     *
     * @param mixed $row The sample row a new feed was tested with.
     * @return string Empty when there is nothing to say.
     */
    public static function untracked_awin_notice($row) {
        if (!is_array($row) || !empty($row['aw_deep_link']) || empty($row['merchant_deep_link'])) {
            return '';
        }
        return __(' Warning: this AWIN feed has no "aw_deep_link" column, so its links go straight to the shop and earn no commission. Add the deep link column in AWIN\'s Create-a-Feed and add the feed again.', 'myfeeds-affiliate-feed-manager');
    }

    public function process_critical_fields(array $mapped, array $raw) {

        // ============================================================
        // 0. AWIN FIELD PRIORITY (runs FIRST so it wins over saved mapping)
        // ============================================================
        //
        // AWIN feeds ship two competing image URLs and two competing
        // affiliate URLs in the same row:
        //
        //   merchant_image_url  — merchant's high-resolution original
        //   aw_image_url        — AWIN's resized thumbnail (~200x200)
        //
        //   aw_deep_link        — AWIN's tracked redirector (commission
        //                         gets attributed)
        //   merchant_deep_link  — merchant's direct URL (silently BYPASSES
        //                         AWIN tracking — commission is LOST)
        //
        // Whatever the user-saved mapping points to (set when the feed was
        // first added, often pointing at aw_image_url because the smart
        // mapper used to prefer it), this override forces the correct
        // priority for every row of every Full Import. Without it, AWIN
        // feeds keep shipping the soft thumbnail and the untracked link
        // forever, even after smart-mapper itself has been corrected.
        //
        // Quick Sync has the same logic via batch-importer's force-overwrite
        // pass; this is its full-import + AS-batch counterpart so both
        // sync paths converge on the same image and tracked URL.
        if (isset($raw['merchant_image_url']) && $raw['merchant_image_url'] !== '') {
            $mapped['image_url'] = $raw['merchant_image_url'];
        } elseif (isset($raw['aw_image_url']) && $raw['aw_image_url'] !== '') {
            $mapped['image_url'] = $raw['aw_image_url'];
        }
        // merchant_deep_link is the shop's own address and earns
        // nothing. It stands in only where there is no other link at
        // all; it used to overwrite whatever the mapping had chosen,
        // tracked or not, whenever aw_deep_link was missing.
        if (isset($raw['aw_deep_link']) && $raw['aw_deep_link'] !== '') {
            $mapped['affiliate_link'] = $raw['aw_deep_link'];
        } elseif (empty($mapped['affiliate_link']) && isset($raw['merchant_deep_link']) && $raw['merchant_deep_link'] !== '') {
            $mapped['affiliate_link'] = $raw['merchant_deep_link'];
        }

        // Generic hi-res image priority — for non-AWIN feeds that ship
        // BOTH a small `image_url` and an explicit hi-res mirror
        // (large_image, original_image, hires_image, full_image — with
        // or without _url suffix). Runs AFTER the AWIN block so that
        // on a feed which mixes AWIN fields with a custom hi-res slot,
        // the customer's explicit hi-res name wins. Noop when no such
        // field is present, so feeds with only a single image column
        // behave exactly as before.
        $hires_fields = array(
            'large_image_url', 'large_image',
            'original_image_url', 'original_image',
            'hires_image_url', 'hires_image',
            'full_image_url', 'full_image',
        );
        foreach ($hires_fields as $f) {
            if (isset($raw[$f]) && is_string($raw[$f]) && $raw[$f] !== '') {
                $mapped['image_url'] = $raw[$f];
                break;
            }
        }

        // ============================================================
        // 1. PRODUCT IDENTITY (ID, Title, Link, Images)
        // ============================================================

        // ID
        if (empty($mapped['id'])) {
            $id_fields = array('aw_product_id', 'product_id', 'id', 'sku');
            foreach ($id_fields as $f) {
                if (!empty($raw[$f])) { $mapped['id'] = is_array($raw[$f]) ? (string)$raw[$f][0] : (string)$raw[$f]; break; }
            }
        }
        
        // Title
        if (empty($mapped['title'])) {
            $title_fields = array('product_name', 'title', 'name', 'n');
            foreach ($title_fields as $f) {
                if (!empty($raw[$f])) { $mapped['title'] = self::safe_string_value($raw[$f]); break; }
            }
        }
        
        // Affiliate Link
        if (empty($mapped['affiliate_link'])) {
            $link_fields = array('aw_deep_link', 'merchant_deep_link', 'deep_link', 'product_url', 'link', 'url');
            foreach ($link_fields as $f) {
                if (!empty($raw[$f])) { $mapped['affiliate_link'] = is_array($raw[$f]) ? $raw[$f][0] : $raw[$f]; break; }
            }
        }
        
        // Main Image
        if (empty($mapped['image_url'])) {
            $img_fields = array(
                'merchant_image_url', 'aw_image_url',
                'large_image_url', 'large_image',
                'original_image_url', 'original_image',
                'hires_image_url', 'hires_image',
                'full_image_url', 'full_image',
                'image_url', 'image', 'image_link', 'picture',
            );
            foreach ($img_fields as $f) {
                if (!empty($raw[$f])) { $mapped['image_url'] = is_array($raw[$f]) ? $raw[$f][0] : $raw[$f]; break; }
            }
        }
        
        // Additional Images
        if (empty($mapped['additional_images'])) {
            $imgs = array();
            $add_img_fields = array('alternate_image', 'alternate_image_two', 'alternate_image_three', 'alternate_image_four', 'additional_image_link');
            foreach ($add_img_fields as $f) {
                if (!empty($raw[$f])) $imgs[] = $raw[$f];
            }
            // Handle repeated <picture> elements (array from XML Feed Reader)
            if (!empty($raw['picture']) && is_array($raw['picture'])) {
                foreach ($raw['picture'] as $pic) {
                    if (!empty($pic)) $imgs[] = $pic;
                }
            }
            if (!empty($imgs)) $mapped['additional_images'] = array_values(array_unique($imgs));
        }
        
        // ============================================================
        // 2. BRAND & MERCHANT (Shop Name)
        // ============================================================
        
        // Brand
        if (empty($mapped['brand'])) {
            $brand_fields = array('brand_name', 'brand', 'manufacturer', 'vendor');
            foreach ($brand_fields as $f) {
                if (!empty($raw[$f])) { $mapped['brand'] = self::safe_string_value($raw[$f]); break; }
            }
        }
        
        // Merchant/Shop Name - ALWAYS get from raw data, ignore bad mappings
        $merchant_fields = array('merchant_name', 'advertiser_name', 'shop_name', 'shopname', 'store_name', 'retailer_name', 'seller_name', 'program_name');
        foreach ($merchant_fields as $f) {
            if (!empty($raw[$f])) {
                $val = self::safe_string_value($raw[$f]);
                // Only use if NOT an ID (reject pure numbers or number+letter codes)
                if (!preg_match('/^\d+$/', $val) && !preg_match('/^\d+[A-Z]+$/i', $val)) {
                    $mapped['merchant'] = $val;
                    $mapped['shopname'] = $val;
                    break;
                }
            }
        }
        
        // ============================================================
        // 3. PRICES (Current Price, Old Price/RRP)
        // ============================================================
        
        // Current Price - ALWAYS get from raw data first
        $price = 0;
        $price_fields = array('search_price', 'store_price', 'price', 'display_price', 'current_price', 'sale_price');
        foreach ($price_fields as $f) {
            if (!empty($raw[$f])) {
                $val = self::parse_price_value($raw[$f]);
                if ($val > 0) { 
                    $price = $val;
                    $mapped['price'] = $price; 
                    break; 
                }
            }
        }
        // Fallback to mapped price if raw didn't have it
        if ($price <= 0 && isset($mapped['price'])) {
            $price = self::parse_price_value($mapped['price']);
        }
        
        // Old Price (RRP) - ALWAYS get from raw data
        $old_price = 0;
        $old_price_fields = array('rrp_price', 'product_price_old', 'rrp', 'msrp', 'list_price', 'original_price', 'was_price', 'oldprice');
        foreach ($old_price_fields as $f) {
            if (!empty($raw[$f])) {
                $val = self::parse_price_value($raw[$f]);
                if ($val > 0 && $val > $price) {
                    $old_price = $val;
                    $mapped['old_price'] = round($val, 2);
                    break;
                }
            }
        }
        
        // SECTION 3b: Google Shopping price logic
        // In Google Shopping feeds: price = RRP, sale_price = current price
        // Detect: If sale_price exists AND is LOWER than price, swap them.
        // Ascend/Pepperjam spells the same column price_sale; read under
        // one name only, a discounted product kept its undiscounted price.
        $sale_field = !empty($raw['sale_price']) ? 'sale_price' : (!empty($raw['price_sale']) ? 'price_sale' : '');
        if ($sale_field !== '' && !empty($raw['price'])) {
            $raw_sale = self::parse_price_value($raw[$sale_field]);
            $raw_price = self::parse_price_value($raw['price']);
            
            if ($raw_sale > 0 && $raw_price > 0 && $raw_sale < $raw_price) {
                $mapped['price'] = $raw_sale;
                $mapped['old_price'] = $raw_price;
                $price = $raw_sale;
                $old_price = $raw_price;
            }
        }
        
        // ============================================================
        // 4. DISCOUNT CALCULATION
        // ============================================================
        
        // Step A: Try to get discount percentage directly from feed
        $discount_pct = 0;
        $discount_fields = array('savings_percent', 'saving', 'discount', 'discount_percent', 'discount_percentage');
        foreach ($discount_fields as $f) {
            if (!empty($raw[$f])) {
                $val = floatval($raw[$f]);
                if ($val > 0 && $val < 100) {
                    $discount_pct = round($val);
                    break;
                }
            }
        }
        
        // Step B: If we have discount but no old_price, calculate old_price
        if ($discount_pct > 0 && $discount_pct < 100 && $old_price <= 0 && $price > 0) {
            $old_price = $price / (1 - $discount_pct / 100);
            $mapped['old_price'] = round($old_price, 2);
        }
        
        // Step C: If we have old_price but no discount, calculate discount
        if ($discount_pct <= 0 && $old_price > $price && $price > 0) {
            $discount_pct = round((($old_price - $price) / $old_price) * 100);
        }
        
        // Step D: Store discount percentage
        if ($discount_pct > 0 && $discount_pct < 100) {
            $mapped['discount_percentage'] = $discount_pct;
        }
        
        // ============================================================
        // 5. OTHER FIELDS (Currency, Shipping, Category, Color)
        // ============================================================
        
        // Currency — first try dedicated fields, then extract from price
        // string. Probe list extended to match the importer's fallback
        // (currency_code / currencyCode were added in 1.0.1 but never
        // reached this Single-Source-of-Truth path).
        //
        // Critical: NO hardcoded 'EUR' fallback here. Stamping a
        // hard-coded default silently mislabels feeds that omit a
        // currency column (visitors see "€" on cards linking to a USD
        // checkout). The 1.0.1 fix removed the hardcoded default from
        // class-batch-importer.php but missed this primary path. The
        // per-feed default_currency override (set in the mapping
        // editor in 1.0.16) is applied later in the pipeline, after
        // this method returns.
        if (empty($mapped['currency'])) {
            $curr_fields = array('currency', 'currencyId', 'currency_code', 'currencyCode');
            foreach ($curr_fields as $f) {
                if (!empty($raw[$f])) { $mapped['currency'] = self::safe_string_value($raw[$f]); break; }
            }
            // If still empty, try to extract currency code from price or sale_price string
            if (empty($mapped['currency'])) {
                $price_string_fields = array('price', 'sale_price', 'search_price');
                foreach ($price_string_fields as $psf) {
                    if (!empty($raw[$psf]) && is_string($raw[$psf])) {
                        if (preg_match('/\b(EUR|USD|GBP|CHF|AED|SAR|EGP|JPY|CNY|INR|AUD|CAD|SEK|NOK|DKK|PLN|CZK|HUF|RON|BGN|HRK|TRY|BRL|MXN|KRW)\b/i', $raw[$psf], $curr_match)) {
                            $mapped['currency'] = strtoupper($curr_match[1]);
                            break;
                        }
                    }
                }
            }
            // Intentionally NO hardcoded fallback — leave empty for the
            // per-feed override / front-end no-symbol render.
        }
        
        // Shipping — includes shipping_price for flattened XML nested elements (e.g. <g:shipping><g:price>)
        if (empty($mapped['shipping'])) {
            $ship_fields = array('delivery_cost', 'shipping_cost', 'shipping_price', 'shipping');
            foreach ($ship_fields as $f) {
                if (!empty($raw[$f])) {
                    $val = is_array($raw[$f]) ? $raw[$f][0] : $raw[$f];
                    // Skip empty strings (parent XML elements with only children have empty string value)
                    if (trim((string) $val) !== '') {
                        $mapped['shipping'] = $val;
                        break;
                    }
                }
            }
        }
        
        // Shipping Text - the rule the card renders with (only a real 0 is
        // free shipping); the card no longer reads what is stored here.
        if (!isset($mapped['shipping_text'])) {
            $ship_val = $mapped['shipping'] ?? null;
            $ship_amount = myfeeds_shipping_amount($ship_val);
            if ($ship_amount !== null && $ship_amount > 0) {
                /* translators: %s: formatted shipping cost with currency */
                $mapped['shipping_text'] = sprintf(__('Shipping: %s', 'myfeeds-affiliate-feed-manager'),
                    myfeeds_format_price($ship_amount, (string) ($mapped['currency'] ?? 'EUR')));
            } elseif ($ship_amount !== null || (is_string($ship_val) && stripos($ship_val, 'free') !== false)) {
                $mapped['shipping_text'] = __('Free Shipping', 'myfeeds-affiliate-feed-manager');
            } else {
                $mapped['shipping_text'] = __('Shipping costs may apply', 'myfeeds-affiliate-feed-manager');
            }
        }
        
        // Category
        if (empty($mapped['category'])) {
            $cat_fields = array('category_name', 'category', 'product_type', 'categoryId', 'google_product_category_text');
            foreach ($cat_fields as $f) {
                if (!empty($raw[$f])) { $mapped['category'] = is_array($raw[$f]) ? $raw[$f][0] : $raw[$f]; break; }
            }
        }
        
        // Color attribute
        if (empty($mapped['attributes']['color'])) {
            $color_fields = array('colour', 'color', 'Fashion:swatch', 'Fashion:colour');
            foreach ($color_fields as $f) {
                if (!empty($raw[$f])) {
                    $mapped['attributes']['color'] = is_array($raw[$f]) ? $raw[$f] : array($raw[$f]);
                    break;
                }
            }
        }
        
        // Description
        if (empty($mapped['description'])) {
            $desc_fields = array('product_short_description', 'description', 'long_description');
            foreach ($desc_fields as $f) {
                if (!empty($raw[$f])) { $mapped['description'] = is_array($raw[$f]) ? implode(' ', $raw[$f]) : $raw[$f]; break; }
            }
        }
        
        // Parse combined param field (Admitad CSV format: "size:28|gender:male")
        if (!empty($raw['param']) && is_string($raw['param'])) {
            $param_pairs = explode('|', $raw['param']);
            foreach ($param_pairs as $pair) {
                $parts = explode(':', $pair, 2);
                if (count($parts) === 2) {
                    $param_key = trim($parts[0]);
                    $param_val = trim($parts[1]);
                    
                    if ($param_key === 'size' && empty($mapped['attributes']['size'])) {
                        $mapped['attributes']['size'] = array($param_val);
                    }
                    if ($param_key === 'gender' && empty($mapped['attributes']['gender'])) {
                        $mapped['attributes']['gender'] = array($param_val);
                    }
                    if (in_array($param_key, array('color', 'colour'), true) && empty($mapped['attributes']['color'])) {
                        $mapped['attributes']['color'] = array($param_val);
                    }
                    if ($param_key === 'material' && empty($mapped['attributes']['material'])) {
                        $mapped['attributes']['material'] = array($param_val);
                    }
                }
            }
        }
        
        // Check param_* fields from XML Feed Reader (Phase 1 YML flattening)
        $param_attr_map = array(
            'param_size' => 'size',
            'param_gender' => 'gender',
            'param_color' => 'color',
            'param_colour' => 'color',
            'param_material' => 'material',
        );
        foreach ($param_attr_map as $raw_key => $attr_key) {
            if (!empty($raw[$raw_key]) && empty($mapped['attributes'][$attr_key])) {
                $mapped['attributes'][$attr_key] = array($raw[$raw_key]);
            }
        }
        
        return $mapped;
    }
    
    /**
     * Enrich mapped product with fallbacks
     * @deprecated Use process_critical_fields instead - kept for backwards compatibility
     */
    private function enrich_mapped_product(array $mapped, array $raw) {
        // ID fallback
        if (empty($mapped['id']) && !empty($raw['aw_product_id'])) {
            $mapped['id'] = (string) $raw['aw_product_id'];
        }

        // Title fallback
        if (empty($mapped['title']) && !empty($raw['product_name'])) {
            $mapped['title'] = self::safe_string_value($raw['product_name']);
        }

        // Affiliate link fallback
        if (empty($mapped['affiliate_link'])) {
            if (!empty($raw['aw_deep_link'])) {
                $mapped['affiliate_link'] = $raw['aw_deep_link'];
            } elseif (!empty($raw['merchant_deep_link'])) {
                $mapped['affiliate_link'] = $raw['merchant_deep_link'];
            }
        }

        // Image fallbacks
        if (empty($mapped['image_url'])) {
            $image_fields = array('merchant_image_url','aw_image_url','large_image','aw_thumb_url','merchant_thumb_url');
            foreach ($image_fields as $ik) {
                if (!empty($raw[$ik])) { 
                    $mapped['image_url'] = $raw[$ik]; 
                    break; 
                }
            }
        }
        
        // Additional images
        if (empty($mapped['additional_images'])) {
            $imgs = array();
            $additional_image_fields = array('alternate_image','alternate_image_two','alternate_image_three','alternate_image_four','aw_image_url','large_image','merchant_thumb_url','additional_image_link');
            foreach ($additional_image_fields as $ak) {
                if (!empty($raw[$ak])) $imgs[] = $raw[$ak];
            }
            if (!empty($imgs)) { 
                $mapped['additional_images'] = array_values(array_unique($imgs)); 
            }
        }

        // Brand fallback
        if (empty($mapped['brand'])) {
            $brand_fields = array('brand_name','brand');
            foreach ($brand_fields as $bk) {
                if (!empty($raw[$bk])) { 
                    $mapped['brand'] = $raw[$bk]; 
                    break; 
                }
            }
        }

        // Merchant/Shop Name - ALWAYS use the correct field, ignore bad mappings
        // This runs for ALL products, regardless of what the stored mapping says
        // Priority: merchant_name > advertiser_name > shop_name > existing value (if valid)
        $merchant_name_fields = array(
            'merchant_name',      // AWIN standard - most common
            'advertiser_name',    // Alternative AWIN field
            'shop_name',          // Generic
            'shopname',           // Alternative
            'store_name',         // TradeDoubler, generic
            'retailer_name',      // Generic
            'vendor_name',        // Amazon, generic
            'seller_name',        // eBay, generic
        );
        
        $found_merchant_name = '';
        foreach ($merchant_name_fields as $field) {
            if (!empty($raw[$field])) {
                $value = self::safe_string_value($raw[$field]);
                // Make sure it's not an ID (pure numbers or number+letters code)
                if (!preg_match('/^\d+$/', $value) && !preg_match('/^\d+[A-Z]+$/i', $value)) {
                    $found_merchant_name = $value;
                    break;
                }
            }
        }
        
        // Always use the found merchant name if we have one
        if (!empty($found_merchant_name)) {
            $mapped['merchant'] = $found_merchant_name;
        }
        
        // Sync shopname with merchant
        if (!empty($mapped['merchant'])) {
            $mapped['shopname'] = $mapped['merchant'];
        }

        // Currency fallback
        if (empty($mapped['currency']) && !empty($raw['currency'])) {
            $mapped['currency'] = $raw['currency'];
        }

        // Shipping fallback
        if (empty($mapped['shipping'])) {
            $shipping_fields = array('delivery_cost','shipping_cost');
            foreach ($shipping_fields as $sk) {
                if (isset($raw[$sk])) { 
                    $mapped['shipping'] = $raw[$sk]; 
                    break; 
                }
            }
        }

        // Color attribute fallback
        if (empty($mapped['attributes']['color'])) {
            $color = '';
            $color_fields = array('colour','color','Fashion:swatch','Fashion:colour');
            foreach ($color_fields as $ck) {
                if (!empty($raw[$ck])) { 
                    $color = $raw[$ck]; 
                    break; 
                }
            }
            if (!empty($color)) {
                $mapped['attributes']['color'] = is_array($color) ? $color : array($color);
            }
        }

        // Price normalization
        $price_now = isset($mapped['price']) ? floatval($mapped['price']) : 0;
        if ($price_now <= 0) {
            $price_fields = array('search_price','store_price','price');
            foreach ($price_fields as $pk) {
                if (!empty($raw[$pk])) { 
                    $price_now = floatval($raw[$pk]); 
                    break; 
                }
            }
            if ($price_now > 0) $mapped['price'] = $price_now;
        }
        
        $price_old = isset($mapped['old_price']) ? floatval($mapped['old_price']) : 0;
        if ($price_old <= 0) {
            $old_price_fields = array('product_price_old','rrp_price','rrp','msrp','list_price');
            foreach ($old_price_fields as $opk) {
                if (!empty($raw[$opk])) { 
                    $price_old = floatval($raw[$opk]); 
                    break; 
                }
            }
        }
        
        // DISCOUNT CALCULATION - Universal logic for ALL affiliate networks
        // Step 1: Try to get discount percentage directly from feed
        $pct = 0;
        $discount_fields = array('savings_percent', 'saving', 'discount', 'discount_percent', 'discount_percentage');
        foreach ($discount_fields as $dk) {
            if (!empty($raw[$dk])) { 
                $pct = floatval($raw[$dk]); 
                break; 
            }
        }
        
        // Step 2: Calculate old_price from discount if we have discount but no old_price
        if ($price_old <= 0 && $pct > 0 && $price_now > 0 && $pct < 100) {
            $price_old = $price_now / (1 - $pct / 100);
        }
        
        // Step 3: If we have both prices, calculate discount if not already set
        if ($pct <= 0 && $price_old > $price_now && $price_now > 0) {
            $pct = (($price_old - $price_now) / $price_old) * 100;
        }
        
        // Step 4: Store all discount-related data
        if ($price_old > $price_now && $price_now > 0) {
            $mapped['old_price'] = round($price_old, 2);
            $mapped['sale_price'] = $price_now;
        }
        
        // CRITICAL: Always store discount_percentage when we have a valid discount
        if ($pct > 0 && $pct < 100) {
            $mapped['discount_percentage'] = round($pct);
        }

        return $mapped;
    }
    
    /**
     * Map product using mapping configuration
     */
    public function map_product(array $item, array $mapping) {
        $m = array();
        foreach ($mapping as $k => $p) {
            if ($k === 'attributes' && is_array($p)) {
                foreach ($p as $attr => $path) {
                    $m['attributes'][$attr] = (array) $this->extract_field_value($item, $path);
                }
            } else {
                $m[$k] = $this->extract_field_value($item, $p);
            }
        }
        return $m;
    }
    
    /**
     * Extract field value by path
     */
    public function extract_field_value(array $item, $path) {
        $segs = preg_split('/\.(?![^\[]*\])/', $path);
        $v = $item;
        foreach ($segs as $seg) {
            if (preg_match('/(.+)\[(\d+)\]$/', $seg, $m)) {
                $key = $m[1]; 
                $idx = intval($m[2]);
                if (isset($v[$key][$idx])) {
                    $v = $v[$key][$idx];
                } else {
                    return null;
                }
            } elseif (isset($v[$seg])) {
                $v = $v[$seg];
            } else {
                return null;
            }
        }
        return $v;
    }

    private function redirect_with_success($message) {
        wp_safe_redirect(add_query_arg('myfeeds_success', urlencode($message), wp_get_referer()));
        exit;
    }
    
    private function redirect_with_error($message) {
        wp_safe_redirect(add_query_arg('myfeeds_error', urlencode($message), wp_get_referer()));
        exit;
    }
    
    
    /**
     * Handle index rebuild
     */
    public function handle_rebuild_index() {
        if (!current_user_can('manage_options') || !check_admin_referer('myfeeds_rebuild_index')) {
            wp_die(esc_html__('Security check failed', 'myfeeds-affiliate-feed-manager'));
        }
        $this->rebuild_feed_index();
        $this->redirect_with_success(esc_html__('Product index rebuilt successfully!', 'myfeeds-affiliate-feed-manager'));
    }
    
    /**
     * Handle mapping regeneration for all feeds
     * This re-analyzes all feeds with the Smart Mapper and updates stored mappings
     */
    public function handle_regenerate_mappings() {
        if (!current_user_can('manage_options') || !check_admin_referer('myfeeds_regenerate_mappings')) {
            wp_die(esc_html__('Security check failed', 'myfeeds-affiliate-feed-manager'));
        }
        
        $feeds = get_option(self::OPTION_KEY, array());
        $updated_count = 0;
        $error_count = 0;
        
        foreach ($feeds as $key => $feed) {
            myfeeds_log("Regenerating mapping for feed: " . $feed['name'], 'info');
            
            // Test the feed URL to get sample data
            $test_result = $this->test_feed_url($feed['url'], $feed['format_hint'] ?? '');
            
            if (is_wp_error($test_result)) {
                myfeeds_log("Feed test failed: " . $test_result->get_error_message(), 'error');
                $error_count++;
                continue;
            }
            
            // Generate new mapping with Smart Mapper
            $new_mapping = $this->smart_mapper->auto_map_fields($test_result['sample_data'], $feed['url']);
            
            if ($new_mapping) {
                $feeds[$key]['mapping'] = $new_mapping;
                $feeds[$key]['mapping_confidence'] = $this->smart_mapper->get_mapping_confidence($new_mapping);
                $feeds[$key]['last_mapping_update'] = current_time('mysql');
                $updated_count++;
                myfeeds_log("Mapping regenerated for: " . $feed['name'], 'info');
            } else {
                myfeeds_log("Mapping generation failed for: " . $feed['name'], 'error');
                $error_count++;
            }
        }
        
        // Save updated feeds
        update_option(self::OPTION_KEY, $feeds);
        
        // Rebuild index with new mappings
        $this->rebuild_feed_index();
        
        if ($error_count > 0) {
            $this->redirect_with_success(
                /* translators: %1$d: number of feeds updated, %2$d: number of errors */
                sprintf(__('Mappings regenerated: %1$d feeds updated, %2$d errors. Product index rebuilt.', 'myfeeds-affiliate-feed-manager'), 
                    $updated_count, $error_count)
            );
        } else {
            $this->redirect_with_success(
                /* translators: %d: number of feeds updated */
                sprintf(__('All %d feed mappings regenerated successfully! Product index rebuilt.', 'myfeeds-affiliate-feed-manager'), 
                    $updated_count)
            );
        }
    }

    /**
     * Handle AJAX index rebuild
     */
    public function ajax_rebuild_index() {
        check_ajax_referer('myfeeds_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(array('message' => __('Unauthorized', 'myfeeds-affiliate-feed-manager')), 403);
        }
        try {
            $this->rebuild_feed_index();
            wp_send_json_success(array('message' => __('Product index rebuilt successfully!', 'myfeeds-affiliate-feed-manager')));
        } catch (\Throwable $e) {
            myfeeds_log('ajax_rebuild_index error: ' . $e->getMessage(), 'error');
            wp_send_json_error(array('message' => 'Rebuild failed: ' . $e->getMessage()), 500);
        }
    }
    
    /**
     * AJAX: Get mapping quality details for a feed
     * Defensive: try/catch(\Throwable), handles missing table and 0 products
     */
    public function ajax_get_mapping_quality() {
        check_ajax_referer('myfeeds_nonce', 'nonce');
        try {
            if (!current_user_can('manage_options')) {
                wp_send_json_error(array('message' => 'Unauthorized'), 403);
            }
            
            $feed_name = sanitize_text_field(wp_unslash($_POST['feed_name'] ?? ''));
            if (empty($feed_name)) {
                wp_send_json_error(array('message' => 'Feed name required'), 400);
            }
            
            if (!class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::table_exists()) {
                wp_send_json_error(array('message' => 'No product data available. Please run a Full Import first.'), 400);
            }
            
            $quality = MyFeeds_DB_Manager::calculate_mapping_quality($feed_name);
            
            if ($quality['total'] === 0) {
                wp_send_json_success(array(
                    'quality' => 0,
                    'total' => 0,
                    'complete' => 0,
                    'fields' => array(),
                    'worst_products' => array(),
                    'message' => 'No products imported yet for this feed.',
                ));
                return;
            }
            
            $worst = MyFeeds_DB_Manager::get_worst_mapped_products($feed_name, 3);
            
            wp_send_json_success(array(
                'quality' => $quality['quality'],
                'total' => $quality['total'],
                'complete' => $quality['complete'],
                'fields' => $quality['fields'],
                'worst_products' => $worst,
            ));
        } catch (\Throwable $e) {
            myfeeds_log('ajax_get_mapping_quality error: ' . $e->getMessage(), 'error');
            wp_send_json_error(array('message' => 'An error occurred while calculating quality. Check error log for details.'), 500);
        }
    }
    
    /**
     * Handle feed testing
     */
    public function handle_test_feed() {
        if (!current_user_can('manage_options') || !check_admin_referer('myfeeds_test_feed')) {
            wp_die(esc_html__('Security check failed', 'myfeeds-affiliate-feed-manager'));
        }

        $key = isset($_POST['feed_key']) ? intval(wp_unslash($_POST['feed_key'])) : 0;
        $feeds = get_option(self::OPTION_KEY, array());
        
        if (!isset($feeds[$key])) {
            $this->redirect_with_error(esc_html__('Feed not found', 'myfeeds-affiliate-feed-manager'));
            return;
        }
        
        $feed = $feeds[$key];
        $format_hint = isset($feed['format_hint']) ? $feed['format_hint'] : '';
        $test_result = $this->test_feed_url($feed['url'], $format_hint);
        
        if (is_wp_error($test_result)) {
            wp_die(esc_html__('Feed Test Error: ', 'myfeeds-affiliate-feed-manager') . esc_html($test_result->get_error_message()));
        }
        
        $mapped = $this->smart_mapper->map_product($test_result['sample_data'], $feed['mapping']);
        // Use the SINGLE SOURCE OF TRUTH method for all field processing
        $mapped = $this->process_critical_fields($mapped, $test_result['sample_data']);
        
        // Get mapping confidence
        $confidence = $this->smart_mapper->get_mapping_confidence($feed['mapping']);
        
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Feed Test Results', 'myfeeds-affiliate-feed-manager'); ?>: <?php echo esc_html($feed['name']); ?></h1>
            
            <div style="background: #f5f3ff; border-left: 4px solid #667eea; padding: 20px; margin: 20px 0;">
                <h3><?php esc_html_e('Test Summary', 'myfeeds-affiliate-feed-manager'); ?></h3>
                <ul>
                    <li><strong><?php esc_html_e('Feed URL:', 'myfeeds-affiliate-feed-manager'); ?></strong> <?php echo esc_html($feed['url']); ?></li>
                    <li><strong><?php esc_html_e('Detected Format:', 'myfeeds-affiliate-feed-manager'); ?></strong> <?php echo esc_html($test_result['format']); ?></li>
                    <li><strong><?php esc_html_e('Mapping Confidence:', 'myfeeds-affiliate-feed-manager'); ?></strong> <?php echo esc_html(round($confidence)); ?>%</li>
                </ul>
            </div>
            
            <div style="background: #fff; border: 1px solid #ddd; padding: 20px; margin: 20px 0;">
                <h3><?php esc_html_e('Raw Feed Sample (First Product)', 'myfeeds-affiliate-feed-manager'); ?></h3>
                <div style="background: #f8f9fa; padding: 15px; font-family: monospace; font-size: 12px; max-height: 300px; overflow-y: auto;">
                    <?php echo '<pre>' . esc_html(print_r($test_result['sample_data'], true)) . '</pre>'; ?>
                </div>
            </div>
            
            <div style="background: #fff; border: 1px solid #ddd; padding: 20px; margin: 20px 0;">
                <h3><?php esc_html_e('Mapped + Enriched Product Data', 'myfeeds-affiliate-feed-manager'); ?></h3>
                <div style="background: #e8f5e8; padding: 15px; font-family: monospace; font-size: 12px; max-height: 300px; overflow-y: auto;">
                    <?php echo '<pre>' . esc_html(print_r($mapped, true)) . '</pre>'; ?>
                </div>
            </div>
            
            <p><a href="<?php echo esc_url(admin_url('admin.php?page=myfeeds-feeds')); ?>" class="button button-primary"><?php esc_html_e('Back to Feeds', 'myfeeds-affiliate-feed-manager'); ?></a></p>
        </div>
        <?php
    }
    
}
