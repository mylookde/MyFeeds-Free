<?php
/**
 * Plugin Name: MyFeeds — Affiliate Product Feed Importer & Shoppable Product Cards
 * Plugin URI: https://myfeeds.site
 * Description: Make your blog shoppable. Import an affiliate product feed and place searchable product tiles in any post. Prices and links stay current.
 * Version: 1.1.6
 * Author: MyFeeds
 * Author URI: https://myfeeds.site
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: myfeeds-affiliate-feed-manager
 * Domain Path: /languages
 * Requires at least: 5.8
 * Tested up to: 7.2
 * Requires PHP: 7.4
 */

/*
MyFeeds — Affiliate Product Feed Manager is free software: you can redistribute
it and/or modify it under the terms of the GNU General Public License as
published by the Free Software Foundation, either version 2 of the License, or
any later version.

MyFeeds — Affiliate Product Feed Manager is distributed in the hope that it
will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty
of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General
Public License for more details.

You should have received a copy of the GNU General Public License along with
this program. If not, see https://www.gnu.org/licenses/gpl-2.0.html.
*/

if (!defined('ABSPATH')) {
    exit;
}

// =============================================================================
// PLUGIN INITIALIZATION
// =============================================================================

// Define plugin constants
define('MYFEEDS_VERSION', '1.1.6');
define('MYFEEDS_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('MYFEEDS_PLUGIN_URL', plugin_dir_url(__FILE__));
define('MYFEEDS_PLUGIN_FILE', __FILE__);

// =============================================================================
// PLUGIN UPLOADS DIRECTORY
// All plugin-managed files (index, cache, etc.) live in a plugin-specific
// subdirectory under wp-content/uploads/, never directly in the uploads root.
// =============================================================================
function myfeeds_uploads_dir() {
    static $dir = null;
    if ($dir === null) {
        $upload_dir = wp_upload_dir();
        $dir = trailingslashit($upload_dir['basedir']) . 'myfeeds';
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }
        $index_file = $dir . '/index.html';
        if (!file_exists($index_file)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Plain empty file, no WP_Filesystem dependency needed during early boot
            @file_put_contents($index_file, '');
        }
    }
    return $dir;
}

// =============================================================================
// CENTRAL LOG-LEVEL SYSTEM
// Levels: 'error' (only errors), 'info' (+ summaries), 'debug' (everything)
// Set via MyFeeds → Settings → Log Level. Default for new installs: 'info'
// =============================================================================
function myfeeds_log($message, $level = 'debug') {
    static $current_level = null;
    
    if ($current_level === null) {
        $current_level = get_option('myfeeds_log_level', 'info');
    }
    
    $levels = array('error' => 0, 'info' => 1, 'debug' => 2);
    $msg_priority = $levels[$level] ?? 2;
    $threshold = $levels[$current_level] ?? 1;
    
    if ($msg_priority <= $threshold) {
        error_log('MYFEEDS [' . strtoupper($level) . ']: ' . $message);
    }
}

/**
 * Infer feed format (csv|tsv|ssv|psv|xml|json|json_lines) from a URL
 * before we ever touch the file. AWIN datafeeds carry the format in
 * the path ("format/csv"), Tradedoubler / Webgains / others put it
 * in a query parameter ("format=csv"); file extensions are the last
 * resort. Lives at the global level because every import path
 * (save, reimport, scheduled sync) needs it, and we can't rely on
 * the persisted feed entry — older saves predate the hint and the
 * URL is always the authoritative source.
 *
 * Returns '' when nothing matches.
 */
function myfeeds_infer_format_from_url($url) {
    if (!is_string($url) || $url === '') return '';
    $lower = strtolower($url);

    $patterns = array(
        '#/format/json_lines/#'     => 'json_lines',
        '#/format/json/#'           => 'json',
        '#/format/xml/#'            => 'xml',
        '#/format/tsv/#'            => 'tsv',
        '#/format/ssv/#'            => 'ssv',
        '#/format/psv/#'            => 'psv',
        '#/format/csv/#'            => 'csv',
        '#[?&]format=json_lines\b#' => 'json_lines',
        '#[?&]format=json\b#'       => 'json',
        '#[?&]format=xml\b#'        => 'xml',
        '#[?&]format=tsv\b#'        => 'tsv',
        '#[?&]format=ssv\b#'        => 'ssv',
        '#[?&]format=psv\b#'        => 'psv',
        '#[?&]format=csv\b#'        => 'csv',
    );
    foreach ($patterns as $regex => $format) {
        if (preg_match($regex, $lower)) {
            return $format;
        }
    }

    $path = wp_parse_url($lower, PHP_URL_PATH);
    if (is_string($path)) {
        $ext_map = array(
            '.csv.gz'    => 'csv',
            '.tsv.gz'    => 'tsv',
            '.xml.gz'    => 'xml',
            '.json.gz'   => 'json',
            '.jsonl.gz'  => 'json_lines',
            '.ndjson.gz' => 'json_lines',
            '.csv'       => 'csv',
            '.tsv'       => 'tsv',
            '.txt'       => 'csv',
            '.xml'       => 'xml',
            '.json'      => 'json',
            '.jsonl'     => 'json_lines',
            '.ndjson'    => 'json_lines',
        );
        foreach ($ext_map as $suffix => $format) {
            $len = strlen($suffix);
            if (substr($path, -$len) === $suffix) {
                return $format;
            }
        }
    }
    return '';
}

/**
 * Single source of truth for "what column names hold a product id"
 * across every affiliate network we know about. Used by the importer
 * and any future network-detection surface. Extensible via the
 * `myfeeds_id_field_candidates` filter so plugins / themes can teach
 * the system about new networks without touching core code.
 *
 * Order matters: first match wins, so the most specific / canonical
 * names come first.
 */
function myfeeds_id_field_candidates() {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $list = array(
        // Universal / generic
        'id', 'ID', 'Id', 'product_id', 'productId', 'ProductId', 'ProductID', 'productid',
        'sku', 'SKU', 'Sku', 'productSku', 'product_sku', 'productSKU',
        // AWIN
        'aw_product_id', 'merchant_product_id', 'merchant_product_third_party_id',
        // Commission Junction / CJ
        'advertiser_sku', 'advertiser-sku', 'ad_id', 'cj_ad_id',
        // ShareASale
        'merchantsku', 'merchantSKU', 'MerchantSKU',
        // Belboon
        'MerchantProductIdentifier', 'merchant_product_identifier',
        // Impact Radius / Impact.com
        'CatalogItemId', 'catalog_item_id', 'Catalog Item Id', 'CatalogId',
        // Webgains
        'productNo', 'product_no', 'merchantProductCode',
        // Tradedoubler
        'TDProductId', 'TDProductID',
        // Adcell, Daisycon, Skimlinks, Yieldkit and friends
        'item_id', 'ItemID', 'item-id', 'offer_id', 'OfferId', 'OfferID',
        'merchantId_productId', 'MerchantProductId', 'merchantProductId',
        // Product-code identifiers some feeds key on
        'ean', 'EAN', 'gtin', 'GTIN', 'upc', 'UPC', 'mpn', 'MPN',
        // Generic xml / google-shopping style
        'g:id', 'g_id', 'ProductCode', 'productCode',
    );
    if (function_exists('apply_filters')) {
        $list = apply_filters('myfeeds_id_field_candidates', $list);
    }
    $seen = array();
    $out  = array();
    foreach ($list as $name) {
        if (!is_string($name) || $name === '') continue;
        if (isset($seen[$name])) continue;
        $seen[$name] = true;
        $out[] = $name;
    }
    $cached = $out;
    return $cached;
}

// =============================================================================
// ONE-TIME NAMING MIGRATION: mylook_* → myfeeds_*
// Migrates options and scheduled hooks for existing installations.
// Also updates block names in post_content so existing pages keep working.
// =============================================================================
function myfeeds_run_naming_migration_v1() {
    global $wpdb;

    $migrations = array(
        'mylook_app_feeds'          => 'myfeeds_feeds',
        'mylook_app_version'        => 'myfeeds_version',
        'mylook_app_settings'       => 'myfeeds_settings',
        'mylook_active_product_ids' => 'myfeeds_active_product_ids',
        'mylook_import_status'      => 'myfeeds_import_status',
        'mylook_import_queue'       => 'myfeeds_import_queue',
        'mylook_batch_state'        => 'myfeeds_batch_state',
        'mylook_affiliate_feeds'    => 'myfeeds_affiliate_feeds',
        'mylook_api_keys'           => 'myfeeds_api_keys',
        'mylook_mapping_templates'  => 'myfeeds_mapping_templates',
        'mylook_general_settings'   => 'myfeeds_general_settings',
        'mylook_index_version'      => 'myfeeds_index_version',
        'mylook_build_status'       => 'myfeeds_build_status',
        'mylook_atomic_build_status'=> 'myfeeds_atomic_build_status',
        'mylook_last_auto_sync'     => 'myfeeds_last_auto_sync',
        'mylook_next_feed_id'       => 'myfeeds_next_feed_id',
        'mylook_db_import_status'   => 'myfeeds_db_import_status',
    );

    foreach ($migrations as $old_key => $new_key) {
        $old_value = get_option($old_key);
        if ($old_value !== false) {
            update_option($new_key, $old_value);
            delete_option($old_key);
            myfeeds_log("Migrated option: {$old_key} -> {$new_key}", 'info');
        }
    }

    // Migrate scheduled hooks
    $old_hooks = array(
        'mylook_daily_feed_index'   => 'myfeeds_daily_feed_index',
        'mylook_check_import_queue' => 'myfeeds_check_import_queue',
        'mylook_process_batch'      => 'myfeeds_process_batch',
    );
    foreach ($old_hooks as $old_hook => $new_hook) {
        $timestamp = wp_next_scheduled($old_hook);
        if ($timestamp) {
            wp_unschedule_event($timestamp, $old_hook);
            myfeeds_log("Unscheduled old hook: {$old_hook}", 'info');
        }
    }

    // Migrate block names in post_content: wp:mylook/product-picker → wp:myfeeds/product-picker
    $updated_posts = $wpdb->query(
        "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, 'wp:mylook/product-picker', 'wp:myfeeds/product-picker') WHERE post_content LIKE '%wp:mylook/product-picker%'"
    );
    if ($updated_posts > 0) {
        myfeeds_log("Migrated block names in {$updated_posts} posts (mylook → myfeeds)", 'info');
    }

    // Also migrate shortcode patterns [mylook → [myfeeds
    $updated_shortcodes = $wpdb->query(
        "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, '[mylook', '[myfeeds') WHERE post_content LIKE '%[mylook%'"
    );
    if ($updated_shortcodes > 0) {
        myfeeds_log("Migrated shortcodes in {$updated_shortcodes} posts (mylook → myfeeds)", 'info');
    }

    update_option('myfeeds_naming_migrated', true);
    myfeeds_log("Naming migration completed (mylook -> myfeeds)", 'info');
}
if (!get_option('myfeeds_naming_migrated')) {
    myfeeds_run_naming_migration_v1();
}

// =============================================================================
// ONE-TIME NAMING MIGRATION v2: Catch ALL remaining mylook_* options
// =============================================================================
function myfeeds_run_naming_migration_v2() {
    global $wpdb;

    $remaining = $wpdb->get_results(
        "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'mylook_%'",
        ARRAY_A
    );
    foreach ($remaining as $row) {
        $old_name = $row['option_name'];
        $new_name = str_replace('mylook_', 'myfeeds_', $old_name);
        $old_value = get_option($old_name);
        if ($old_value !== false) {
            update_option($new_name, $old_value);
            delete_option($old_name);
            myfeeds_log("Migrated option v2: {$old_name} -> {$new_name}", 'info');
        }
    }
    update_option('myfeeds_naming_migrated_v2', true);
    myfeeds_log("Naming migration v2 completed", 'info');
}
if (!get_option('myfeeds_naming_migrated_v2')) {
    myfeeds_run_naming_migration_v2();
}

// =============================================================================
// ONE-TIME UPLOADS-DIR MIGRATION
// Earlier development builds wrote index/cache files directly into the
// uploads root. Move those into the plugin-specific subdirectory so the
// uploads root stays clean and the plugin no longer leaves orphan files
// behind on uninstall.
// =============================================================================
function myfeeds_run_uploads_dir_migration_v1() {
    $new_dir = myfeeds_uploads_dir();
    $upload  = wp_upload_dir();
    $base    = trailingslashit($upload['basedir']);

    $files = array(
        'myfeeds-feed-index.json',
        'myfeeds-feed-index-building.jsonl',
        'myfeeds-feed-index-building.json',
        'myfeeds-feed-index-backup.json',
    );

    foreach ($files as $name) {
        $old = $base . $name;
        $new = trailingslashit($new_dir) . $name;
        if (file_exists($old) && !file_exists($new)) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- rename() is the correct atomic move on local filesystems
            @rename($old, $new);
        }
    }

    $old_cache = $base . 'myfeeds-cache';
    $new_cache = trailingslashit($new_dir) . 'cache';
    if (is_dir($old_cache) && !is_dir($new_cache)) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Directory move
        @rename($old_cache, $new_cache);
    }

    update_option('myfeeds_uploads_migrated_v1', true);
    myfeeds_log('Uploads dir migration complete: files moved to ' . $new_dir, 'info');
}
add_action('plugins_loaded', function () {
    if (!get_option('myfeeds_uploads_migrated_v1')) {
        myfeeds_run_uploads_dir_migration_v1();
    }
}, 25);

// Ensure DB mode option is set on load (for fresh installs or upgrades)
add_action('admin_init', function() {
    if (get_option('myfeeds_use_db') === false) {
        update_option('myfeeds_use_db', true);
    }
    if (get_option('myfeeds_log_level') === false) {
        add_option('myfeeds_log_level', 'info');
    }
    // v2.1 schema upgrade: add colour column + backfill from raw_data
    if (class_exists('MyFeeds_DB_Manager')) {
        $db_version = get_option('myfeeds_db_schema_version', '1.0');
        if (version_compare($db_version, '2.1', '<')) {
            MyFeeds_DB_Manager::create_table(); // dbDelta adds new column
            MyFeeds_DB_Manager::backfill_colour_column();
            update_option('myfeeds_db_schema_version', '2.1');
        }
        
        // v2.2 schema upgrade: add search_text column + FULLTEXT index + backfill
        if (version_compare($db_version, '2.2', '<')) {
            MyFeeds_DB_Manager::create_table(); // dbDelta adds search_text column + FULLTEXT index
            if (!get_option('myfeeds_search_text_v1')) {
                MyFeeds_DB_Manager::backfill_search_text();
                update_option('myfeeds_search_text_v1', true);
            }
            update_option('myfeeds_db_schema_version', '2.2');
        }

        // v2.3 schema upgrade: compound indexes (feed_id, status) and
        // (feed_name, status) — speeds up per-feed product counts and
        // calculate_mapping_quality from full table scans to index lookups.
        if (version_compare($db_version, '2.3', '<')) {
            MyFeeds_DB_Manager::create_table(); // dbDelta adds the new compound keys
            update_option('myfeeds_db_schema_version', '2.3');
        }

        // Two indexes the table never needed: idx_external_id repeats the
        // leading column of the unique key, idx_status has three values.
        // Not a schema-version step on purpose - the option is shared with
        // the other MyFeeds plugin, which has steps of its own above 2.3
        // that this one must not skip past.
        if (!get_option('myfeeds_products_index_prune_v1')) {
            MyFeeds_DB_Manager::prune_redundant_indexes();
            update_option('myfeeds_products_index_prune_v1', 1, false);
        }

        // The column every "unavailable" writes, which tables this plugin
        // created up to 1.0.52 lack. Same reason as above for a flag of its
        // own; admin_init runs before any delete (admin-ajax.php too).
        if (method_exists('MyFeeds_DB_Manager', 'ensure_unavailable_since_column')) {
            MyFeeds_DB_Manager::ensure_unavailable_since_column();
        }

        // One product, many sizes: the variant_key column and its
        // backfill. Only scheduled here - the ALTER and the row pass run
        // in the background, never inside an admin page load.
        if (!get_option(MyFeeds_DB_Manager::VARIANT_KEY_DONE_FLAG)) {
            MyFeeds_DB_Manager::schedule_variant_key_backfill();
        }
        
        // Stable feed_id migration: Run once to assign stable_ids and clean orphans
        if (!get_option('myfeeds_stable_id_migrated')) {
            MyFeeds_DB_Manager::migrate_to_stable_feed_ids();
        }
    }
}, 1);

// =============================================================================
// ACTION SCHEDULER - Robust Background Job Processing
// Bundled dependency for reliable, resumable batch imports
// =============================================================================
function myfeeds_load_includes() {
    $action_scheduler_path = MYFEEDS_PLUGIN_DIR . 'vendor/woocommerce/action-scheduler/action-scheduler.php';
    if (file_exists($action_scheduler_path)) {
        require_once $action_scheduler_path;
    }

    // Load all include files
    $includes_dir = MYFEEDS_PLUGIN_DIR . 'includes/';
    $include_files = array(
        'myfeeds-asset-ver.php' => 'Asset version (stamp a file with the file: MYFEEDS_VERSION does not move between releases, so anything stamped with it is frozen in the browser of whoever opened it once)',
        'myfeeds-text.php' => 'Text repair (one definition of valid UTF-8: a regex without the u modifier ate the first byte of every em dash and a "force UTF-8" step turned the rest into question marks)',
        'myfeeds-price-format.php' => 'Price format (one rule for every price on the page and in the editor, in the site\'s locale: the cards wrote "150,00 £" on English sites)',
        'myfeeds-content-sources.php' => 'Content sources (where a product can be placed: every public post type, synced patterns, block widgets and block-theme templates - not only posts and pages, which is all the nightly Quick Sync used to read)',
        'myfeeds-http.php' => 'Feed fetch guard (the one door every feed download goes through)',
        'class-secret-store.php' => 'Secret store (seals a credential the network shows only once)',
        'myfeeds-market-currency.php' => 'Market currency (the currency a feed does not say: read from deliverytime_gb and /en-gb/ when no column names it)',
        'myfeeds-saved-link.php' => 'Saved-link repair (a picker block whose JSON lost its backslashes stores links that name no merchant)',
        'class-maintenance.php' => 'Housekeeping (removes options and transients older versions left behind)',
        'class-variants.php' => 'Size variants (one garment, many rows - so a card does not link to a sold-out size)',
        'class-feed-reader.php' => 'Universal Feed Reader (CSV/TSV/XML/JSON)',
        'class-settings-manager.php' => 'Settings Manager Class',
        'class-db-manager.php' => 'Database Manager Class',
        'class-image-cdn-probe.php' => 'Image CDN probe (learns how an unknown image host asks for a smaller copy)',
        'class-page-cache-purge.php' => 'Page cache purge (after an import, clears the cached copies of the posts that show products - those posts only; no-op without a cache plugin)',
        'class-search-engine.php' => 'Search Engine (FULLTEXT + Synonyms)',
        'class-batch-importer.php' => 'Batch Importer Class',
        'class-universal-mapper-ui.php' => 'Universal Mapper UI Class',
        'class-smart-mapper.php' => 'Smart Mapper Class',
        'class-feed-upload.php' => 'Feed File Upload (fallback for networks that hand out a file, not a link)',
        'class-source-rules.php' => 'Product source (where the site\'s products come from; every way to add a source asks it first)',
        'class-feed-manager.php' => 'Feed Manager Class',
        'class-source-switch.php' => 'Change source (the way from one product source to another, with what it takes out of the posts said first)',
        'class-demo-content.php' => 'Sample products for a fresh install (loaded on request only)',
        'class-upsell.php'       => 'Informational Upsell Banner',
        'class-review-ask.php'   => 'One-time wp.org review request',
        'class-notice-scope.php' => 'Notice scope (on a MyFeeds screen only MyFeeds speaks: other plugins\' notices come off the notice hooks there and nowhere else)',
        'class-feature-previews.php' => 'Feature Preview Pages',
        'class-schema-generator.php' => 'Schema.org JSON-LD Generator',
        'myfeeds-picker-attributes.php' => 'Picker attributes (the one list of the block\'s attributes, for the render and the editor)',
        'class-picker-carousel.php' => 'Picker Carousel (the carousel frame, its Splide options and assets)',
        'class-picker-displays.php' => 'Picker Displays (recommendation card and comparison table)',
        // Amazon by link or ASIN: the site's partner tag and Amazon site, the
        // text card and the Look's Amazon point, linked straight to Amazon.
        // Only the ASIN is kept. Amazon's API, where it is the site's
        // product source, adds Amazon's picture, price and catalogue search
        // on the links' hooks, with a cache Amazon's licence keeps short.
        // Each door is loaded after the classes it names.
        'amazon/class-amazon-locales.php' => 'Amazon Locales (the Amazon stores a link can go to)',
        'amazon/class-amazon-link-settings.php' => 'Amazon Link Settings (partner tag, Amazon site, visitors abroad, badge)',
        'amazon/class-amazon-compliance.php' => 'Amazon Compliance (the id of an Amazon product and its tagged /dp/ link)',
        'amazon/class-amazon-short-link.php' => 'Amazon Short Link (where an amzn.to or link.amazon link leads, read in the editor)',
        'amazon/class-amazon-api-locales.php' => 'Amazon API Locales (region, token endpoint and search categories per store)',
        'amazon/class-amazon-credentials.php' => 'Amazon Credentials (connection store, sealed secret)',
        'amazon/class-amazon-client.php' => 'Amazon Client (Creators API OAuth2 transport and rate control)',
        'amazon/class-amazon-cache.php' => 'Amazon Cache (short-lived product table, emptied as Amazon\'s licence asks)',
        'amazon/class-amazon-products.php' => 'Amazon Products (search, browse and id resolution)',
        'amazon/class-amazon-rest.php' => 'Amazon REST (the route that saves the partner tag)',
        'amazon/class-amazon-api-rest.php' => 'Amazon API REST (connection, editor routes and the public live-price route)',
        'amazon/class-amazon-card.php' => 'Amazon Card (the text card by link or ASIN, kept out of the structured data)',
        'amazon/class-amazon-stamp.php' => 'Amazon Stamp (the price stamp, the disclaimer and the live refresh)',
        'amazon/class-amazon-admin.php' => 'Amazon Admin (the Amazon window on the Feeds screen)',
        'amazon/class-amazon-api-admin.php' => 'Amazon API Admin (credentials, test, state and request budget in the Amazon window)',
        'amazon/class-amazon-look.php' => 'Amazon Look (what the Look block is told about Amazon, and Amazon\'s data for its points)',
        'amazon/class-amazon-modules.php' => 'Amazon Modules (Amazon by link or ASIN)',
        'amazon/class-amazon-api.php' => 'Amazon API (asks MyFeeds_Source_Rules whether Amazon\'s API runs, and hangs it on the links\' hooks)',
        // Rakuten Advertising as the product source: a network that hands
        // out no feed link is fetched page by page into a snapshot file
        // in the upload folder, and from there on it is an ordinary feed.
        // Nothing here hooks into WordPress by itself; the door is last
        // because it names the others, and it asks MyFeeds_Source_Rules
        // what runs.
        'sources/class-rakuten-credentials.php' => 'Rakuten Credentials (client id, sealed secret, SID, connection state)',
        'sources/class-rakuten-rows.php' => 'Rakuten Rows (Product Search XML into snapshot rows with a fixed column order)',
        'sources/class-rakuten-client.php' => 'Rakuten Client (OAuth2 token, per-minute gate, Product Search and Partnerships transport)',
        'sources/class-rakuten-source.php' => 'Rakuten Source (scope to query, the query plan that gets past the 5,000 cap)',
        'sources/class-source-snapshot.php' => 'Source Snapshot (the JSON Lines file behind an API feed: part, atomic commit, carry-over)',
        'sources/class-source-feeds.php' => 'Source Feeds (the feed entry of an API source and its row in the feeds table)',
        'sources/class-source-fetcher.php' => 'Source Fetcher (budgeted Action Scheduler steps, nightly refresh, import trigger)',
        'sources/class-source-rest.php' => 'Source REST (connection, advertiser list, live count, feed creation)',
        'sources/class-source-admin.php' => 'Source Admin (the API source button and dialog on the feeds screen)',
        'sources/class-source-look.php' => 'Source Look (a shop address the Look finds in no feed: is it a Rakuten feed\'s shop, and fetch it)',
        'sources/class-source-modules.php' => 'Source Modules (the door, asked of MyFeeds_Source_Rules, and the sub-module loader)',
        'class-look-block.php' => 'Look Block (own photo with numbered points linking to the products in it)',
        'class-product-picker.php' => 'Product Picker Class',
        'class-product-resolver.php' => 'Product Resolver (Multi-Source Fallback)',
        'class-atomic-index-manager.php' => 'Atomic Index Manager',
        'class-abilities.php' => 'Abilities (product search and preview for an AI assistant, through the WordPress Abilities API from 6.9)',
        'class-dead-products.php' => 'Dead-Product Detector (read-only report)',
        'class-robots.php' => 'robots.txt (the plugin\'s REST addresses are data for scripts, not pages)',
        'class-credit.php' => 'Credit line ("Made with MyFeeds" under the first product block of a post, when the owner switches it on; settings under Settings, MyFeeds Affiliation)',
        'class-partner-ask.php' => 'Partner ask (one dismissible notice on the MyFeeds screens, after 30 days of products, inviting the owner to the partner programme)',
    );

    // Load standalone helper functions FIRST (no class dependencies)
    $helpers_file = $includes_dir . 'myfeeds-feed-cache.php';
    if (file_exists($helpers_file)) {
        require_once $helpers_file;
    }
    $image_helpers_file = $includes_dir . 'myfeeds-image-helpers.php';
    if (file_exists($image_helpers_file)) {
        require_once $image_helpers_file;
    }

    foreach ($include_files as $file => $description) {
        $file_path = $includes_dir . $file;
        if (file_exists($file_path)) {
            require_once $file_path;
        }
    }
}
myfeeds_load_includes();

// Initialize the plugin
class MyFeeds_Affiliate_Product_Picker {
    
    private static $instance = null;
    private $smart_mapper;
    private $feed_manager;
    private $product_picker;
    private $batch_importer;
    private $mapper_ui;
    
    public static function get_instance() {
        myfeeds_log("get_instance() called");
        if (null === self::$instance) {
            myfeeds_log("Creating new plugin instance");
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        myfeeds_log("Plugin constructor started");
        
        // Initialize components directly — plugins_loaded priority 10 may
        // already have finished by the time this constructor runs.
        $this->init_components();
        
        add_action('plugins_loaded', array($this, 'init'), 20);

        myfeeds_log("Plugin constructor completed");
    }
    
    public function init_components() {
        myfeeds_log("Initializing components");
        
        try {
            if (class_exists('MyFeeds_Smart_Mapper')) {
                myfeeds_log("Creating MyFeeds_Smart_Mapper instance");
                $this->smart_mapper = new MyFeeds_Smart_Mapper();
                myfeeds_log("Smart Mapper created successfully");
            } else {
                myfeeds_log("ERROR: MyFeeds_Smart_Mapper class not found");
            }
            
            if (class_exists('MyFeeds_Feed_Manager')) {
                myfeeds_log("Creating MyFeeds_Feed_Manager instance");
                if ($this->smart_mapper) {
                    myfeeds_log("Smart Mapper available - creating Feed Manager with dependency");
                    $this->feed_manager = new MyFeeds_Feed_Manager($this->smart_mapper);  
                } else {
                    myfeeds_log("Smart Mapper not available - creating Feed Manager without dependency");
                    $this->feed_manager = new MyFeeds_Feed_Manager(null);
                }
                myfeeds_log("Feed Manager created successfully");
            } else {
                myfeeds_log("ERROR: MyFeeds_Feed_Manager class not found");
            }
            
            if (class_exists('MyFeeds_Product_Picker')) {
                myfeeds_log("Creating MyFeeds_Product_Picker instance");
                $this->product_picker = new MyFeeds_Product_Picker();
                myfeeds_log("Product Picker created successfully");
            } else {
                myfeeds_log("ERROR: MyFeeds_Product_Picker class not found");
            }
            
            // Initialize Batch Importer
            if (class_exists('MyFeeds_Batch_Importer')) {
                myfeeds_log("Creating MyFeeds_Batch_Importer instance");
                $this->batch_importer = new MyFeeds_Batch_Importer($this->smart_mapper);
                // Connect to Feed Manager for using its process_critical_fields method
                if ($this->feed_manager) {
                    $this->batch_importer->set_feed_manager($this->feed_manager);
                }
                myfeeds_log("Batch Importer created successfully");
            } else {
                myfeeds_log("ERROR: MyFeeds_Batch_Importer class not found");
            }
            
            if (class_exists('MyFeeds_Upsell')) {
                $upsell = new MyFeeds_Upsell();
                $upsell->init();
                myfeeds_log("Upsell surfaces initialized");
            }

            // Sample products. Registers the two admin actions only; it
            // writes nothing unless the user asks for it.
            if (class_exists('MyFeeds_Demo_Content')) {
                MyFeeds_Demo_Content::init();
            }

            // Also here, not only in activate(): an install that upgraded
            // into this version never runs the activation hook again, and
            // would never get the housekeeping job scheduled.
            if (class_exists('MyFeeds_Maintenance')) {
                MyFeeds_Maintenance::init();
                if (method_exists('MyFeeds_DB_Manager', 'backfill_variant_keys')) {
                    add_action(MyFeeds_DB_Manager::VARIANT_KEY_HOOK, array('MyFeeds_DB_Manager', 'backfill_variant_keys'));
                }
            }

            // Same reason: the image cap is worth nothing until a host
            // has been asked how it hands out a smaller copy.
            if (class_exists('MyFeeds_Image_CDN_Probe')) {
                MyFeeds_Image_CDN_Probe::init();
            }

            // Initialize the one-time review request
            if (class_exists('MyFeeds_Review_Ask')) {
                $review_ask = new MyFeeds_Review_Ask();
                $review_ask->init();
            }

            if (class_exists('MyFeeds_Feature_Previews')) {
                $previews = new MyFeeds_Feature_Previews();
                $previews->init();
                myfeeds_log("Feature preview pages initialized");
            }

            // Initialize Universal Mapper UI
            if (class_exists('MyFeeds_Universal_Mapper_UI')) {
                myfeeds_log("Creating MyFeeds_Universal_Mapper_UI instance");
                $this->mapper_ui = new MyFeeds_Universal_Mapper_UI();
                myfeeds_log("Universal Mapper UI created successfully");
            } else {
                myfeeds_log("ERROR: MyFeeds_Universal_Mapper_UI class not found");
            }
            
            myfeeds_log("All components initialized successfully");
        } catch (Exception $e) {
            myfeeds_log("EXCEPTION in init_components: " . $e->getMessage());
        }
    }
    
    public function init() {
        myfeeds_log("Plugin init() started");
        
        try {
            // Fallback Menü-Registrierung - läuft NACH Feed Manager (Priorität 99)
            // Nur aktiv wenn Feed Manager sein Menü nicht registriert hat
            add_action('admin_menu', array($this, 'register_admin_menu_fallback'), 99);
            
            // Initialize components
            if ($this->feed_manager && method_exists($this->feed_manager, 'init')) {
                myfeeds_log("Initializing feed_manager");
                $this->feed_manager->init();
            }
            if (class_exists('MyFeeds_Source_Switch')) {
                MyFeeds_Source_Switch::init();
            }
            
            if ($this->product_picker && method_exists($this->product_picker, 'init')) {
                myfeeds_log("Initializing product_picker");
                $this->product_picker->init();
            }

            // The recommendation card and the comparison table hang their
            // texts on the card and their REST routes here. The Look block
            // starts itself when its file loads.
            if (class_exists('MyFeeds_Picker_Displays')) {
                MyFeeds_Picker_Displays::init();
            }

            // Read-only abilities for an AI assistant (WordPress 6.9 and
            // up); silent where the Abilities API is missing.
            if (class_exists('MyFeeds_Abilities')) {
                MyFeeds_Abilities::init();
            }

            // robots.txt keeps crawlers off the plugin's REST addresses,
            // which a card's page script names (Amazon's live prices).
            if (class_exists('MyFeeds_Robots')) {
                MyFeeds_Robots::init();
            }

            // "Made with MyFeeds": nothing on the public site until the
            // owner switches it on (WordPress.org guideline 10).
            if (class_exists('MyFeeds_Credit')) {
                MyFeeds_Credit::init();
            }
            if (class_exists('MyFeeds_Partner_Ask')) {
                MyFeeds_Partner_Ask::init();
            }

            // Amazon by link or ASIN: the window on the Feeds screen, the
            // route that saves the partner tag, the card's styles and the
            // Look's answer. Then Amazon's API on their hooks: it decides
            // inside what it adds, by whether it is the product source,
            // and always lets its cache expire.
            if (class_exists('MyFeeds_Amazon_Modules')) {
                MyFeeds_Amazon_Modules::init();
                if (class_exists('MyFeeds_Amazon_Api')) {
                    MyFeeds_Amazon_Api::init();
                }
            }

            // Rakuten Advertising: its feeds' rows in the table and the
            // Look's question always; the connection window, its routes
            // and the fetcher where Rakuten is the source or may become it.
            if (class_exists('MyFeeds_Source_Modules')) {
                MyFeeds_Source_Modules::init();
            }
            
            // Initialize Batch Importer
            if ($this->batch_importer && method_exists($this->batch_importer, 'init')) {
                myfeeds_log("Initializing batch_importer");
                $this->batch_importer->init();
            }
            
            // Ensure weekly cron is scheduled (for existing installations that
            // were activated before the weekly job was added)
            if (!wp_next_scheduled('myfeeds_weekly_full_import')) {
                $timezone = wp_timezone();
                $now = new DateTime('now', $timezone);
                $weekly_target = new DateTime('sunday 03:00', $timezone);
                if ($now > $weekly_target) {
                    $weekly_target->modify('+7 days');
                }
                wp_schedule_event($weekly_target->getTimestamp(), 'weekly', 'myfeeds_weekly_full_import');
            }
            
            // Ensure daily cron points to 02:00 (may still be 03:00 from old version)
            // Only re-register if not scheduled at all
            if (!wp_next_scheduled('myfeeds_daily_feed_index')) {
                $timezone = wp_timezone();
                $now = new DateTime('now', $timezone);
                $daily_target = new DateTime('today 02:00', $timezone);
                if ($now > $daily_target) {
                    $daily_target->modify('+1 day');
                }
                wp_schedule_event($daily_target->getTimestamp(), 'daily', 'myfeeds_daily_feed_index');
            }
            
            // Initialize Universal Mapper UI
            if ($this->mapper_ui && method_exists($this->mapper_ui, 'init')) {
                myfeeds_log("Initializing mapper_ui");
                $this->mapper_ui->init();
            }
            
            // One-time DB cleanup: Remove orphaned products from legacy feed_id=0 bug
            if (class_exists('MyFeeds_DB_Manager') && MyFeeds_DB_Manager::is_db_mode() && !get_option('myfeeds_cleanup_v1')) {
                $cleanup_count = MyFeeds_DB_Manager::cleanup_orphaned_products();
                update_option('myfeeds_cleanup_v1', true);
                if ($cleanup_count > 0) {
                    myfeeds_log("One-time migration cleanup: Removed {$cleanup_count} orphaned products", 'info');
                }
            }
            
            myfeeds_log("Plugin init() completed successfully");
        } catch (Exception $e) {
            myfeeds_log("EXCEPTION in init(): " . $e->getMessage());
        }
    }
    
    /**
     * Fallback menu registration - runs with priority 99 (late) to check if menu exists
     * Only creates menu if Feed Manager failed to register it
     */
    public function register_admin_menu_fallback() {
        global $menu;
        
        // Prüfe ob das Menü bereits existiert (von Feed Manager registriert)
        $menu_exists = false;
        if (is_array($menu)) {
            foreach ($menu as $item) {
                if (isset($item[2]) && $item[2] === 'myfeeds-feeds') {
                    $menu_exists = true;
                    break;
                }
            }
        }
        
        // Nur registrieren wenn Feed Manager es NICHT registriert hat
        if (!$menu_exists) {
            myfeeds_log("FALLBACK: Feed Manager hat kein Menü registriert - erstelle Fallback");
            add_menu_page(
                'MyFeeds',
                'MyFeeds',
                'manage_options',
                'myfeeds-feeds',
                array($this, 'render_fallback_page'),
                'dashicons-rss',
                60
            );
        }
    }
    
    /**
     * Fallback page render - only used if Feed Manager failed
     */
    public function render_fallback_page() {
        if ($this->feed_manager && method_exists($this->feed_manager, 'render_feeds_page')) {
            $this->feed_manager->render_feeds_page();
        } else {
            echo '<div class="wrap"><h1>MyFeeds</h1>';
            echo '<div class="notice notice-warning"><p>Feed Manager wird geladen... Bitte Seite neu laden.</p></div>';
            echo '</div>';
        }
    }
    
    /**
     * Runs on every activation, a re-activation included, so each step is
     * safe to repeat. Each is also redone lazily (the schema steps on
     * admin_init, the cron checks in init()), which is why a step that fails
     * is logged instead of keeping the plugin from activating.
     */
    public static function activate() {
        myfeeds_log("Plugin activation started");

        try {
            // Eagerly create the plugin uploads subdirectory so cron jobs and
            // imports never race against directory creation on first run.
            myfeeds_uploads_dir();

            self::create_database_tables();
            self::set_default_options();

            // Coming from the other MyFeeds plugin, a site may hold more
            // than one product source; the extra ones are set aside before
            // a first import could touch them.
            if (class_exists('MyFeeds_Feed_Manager')) {
                MyFeeds_Feed_Manager::keep_one_source(true);
            }
            
            // Schedule daily feed update at 03:00 AM
            self::schedule_daily_cron();

            // No myfeeds_check_import_queue here: the importer decides on
            // every request (only without Action Scheduler) and clears it
            // otherwise.
            
            if (class_exists('MyFeeds_Maintenance')) {
                MyFeeds_Maintenance::init();
            }

            // Rebuilt on the next request rather than flushed now. A plugin
            // adds its rules on init, and init ran before this file was
            // loaded (activation) or while it still was (deactivation): a
            // flush here would save the wrong set of rules.
            delete_option('rewrite_rules');
            myfeeds_log("Plugin activation completed successfully");
        } catch (\Throwable $e) {
            myfeeds_log("EXCEPTION in activate(): " . $e->getMessage(), 'error');
        }
    }
    
    /**
     * Schedule daily cron job for 02:00 AM local time (Quick Sync)
     * and weekly cron job for Sunday 03:00 AM (Full Import)
     */
    private static function schedule_daily_cron() {
        $timezone = wp_timezone();
        $now = new DateTime('now', $timezone);
        
        // ── Daily Quick Sync at 02:00 AM ──
        wp_clear_scheduled_hook('myfeeds_daily_feed_index');
        
        $daily_target = new DateTime('today 02:00', $timezone);
        if ($now > $daily_target) {
            $daily_target->modify('+1 day');
        }
        
        wp_schedule_event($daily_target->getTimestamp(), 'daily', 'myfeeds_daily_feed_index');
        myfeeds_log("Daily Quick Sync scheduled for: " . $daily_target->format('Y-m-d H:i:s T'));
        
        // ── Weekly Full Import on Sunday at 03:00 AM ──
        wp_clear_scheduled_hook('myfeeds_weekly_full_import');
        
        $weekly_target = new DateTime('sunday 03:00', $timezone);
        // If it's already past Sunday 03:00 this week, schedule for next Sunday
        if ($now > $weekly_target) {
            $weekly_target->modify('+7 days');
        }
        
        wp_schedule_event($weekly_target->getTimestamp(), 'weekly', 'myfeeds_weekly_full_import');
        myfeeds_log("Weekly Full Import scheduled for: " . $weekly_target->format('Y-m-d H:i:s T'));
    }
    
    public static function deactivate() {
        myfeeds_log("Plugin deactivation started");
        
        // Clear all scheduled hooks
        wp_clear_scheduled_hook('myfeeds_daily_feed_index');
        wp_clear_scheduled_hook('myfeeds_weekly_full_import');
        wp_clear_scheduled_hook('myfeeds_check_import_queue');
        wp_clear_scheduled_hook('myfeeds_process_batch');
        
        // Clear any ongoing import status
        delete_option('myfeeds_import_status');
        delete_option('myfeeds_import_queue');
        
        if (class_exists('MyFeeds_Maintenance')) {
            MyFeeds_Maintenance::deactivate();
        }

        // Rakuten's nightly refresh and any fetch under way stop with the
        // plugin.
        if (class_exists('MyFeeds_Source_Modules')) {
            MyFeeds_Source_Modules::deactivate();
        }

        // A plugin that is off cannot refresh Amazon's data, and Amazon's
        // licence does not allow keeping it unrefreshed. The credentials,
        // the partner tags and the choice of source stay.
        if (class_exists('MyFeeds_Amazon_Api')) {
            MyFeeds_Amazon_Api::deactivate();
        }

        // See activate().
        delete_option('rewrite_rules');
        myfeeds_log("Plugin deactivation completed - all cron jobs cleared");
    }
    
    private static function create_database_tables() {
        myfeeds_log("Creating database tables");
        
        if (class_exists('MyFeeds_DB_Manager')) {
            MyFeeds_DB_Manager::create_table();
            myfeeds_log("MyFeeds products table created/updated via dbDelta");
            
            // Ensure DB mode is always on (JSON mode removed)
            update_option('myfeeds_use_db', true);
            
            // Set default log level for fresh installs
            if (get_option('myfeeds_log_level') === false) {
                add_option('myfeeds_log_level', 'info');
            }
            
            // No import from the old JSON index: an index file a past import
            // left behind would bring products back into an emptied catalogue
            // on every re-activation.
            
            // One-time cleanup: Remove "(Priorität)" suffix from feed_name in DB
            MyFeeds_DB_Manager::cleanup_priority_suffix();
            
            // v2.1: Backfill colour column from raw_data for existing products
            $db_version = get_option('myfeeds_db_schema_version', '1.0');
            if (version_compare($db_version, '2.1', '<')) {
                MyFeeds_DB_Manager::backfill_colour_column();
                update_option('myfeeds_db_schema_version', '2.1');
                myfeeds_log("DB schema updated to v2.1 (colour column backfilled)");
            }
            
            // v2.2: Add search_text column + FULLTEXT index + backfill
            $db_version = get_option('myfeeds_db_schema_version', '1.0');
            if (version_compare($db_version, '2.2', '<')) {
                if (!get_option('myfeeds_search_text_v1')) {
                    MyFeeds_DB_Manager::backfill_search_text();
                    update_option('myfeeds_search_text_v1', true);
                }
                update_option('myfeeds_db_schema_version', '2.2');
                myfeeds_log("DB schema updated to v2.2 (search_text column + FULLTEXT index)");
            }
        }
    }
    
    private static function set_default_options() {
        myfeeds_log("Setting default options");
        
        $default_options = array(
            'myfeeds_feeds' => array(),
            'myfeeds_version' => MYFEEDS_VERSION,
            'myfeeds_settings' => array(
                'cache_duration' => 3600,
                'max_products_per_feed' => 10000,
                'enable_logging' => true,  // Enable logging by default
                'auto_rebuild_index' => true,
                'modal_top_offset' => 96,
                'modal_side_offset' => 40,
                'modal_bottom_offset' => 48,
                'modal_grid_columns' => 5,
                'frontend_columns' => 4
            )
        );
        
        foreach ($default_options as $option_name => $default_value) {
            if (false === get_option($option_name)) {
                add_option($option_name, $default_value);
                myfeeds_log("Added option: " . $option_name);
            }
        }
    }
    
    public static function log($message, $level = 'info') {
        myfeeds_log($message, $level);
    }
    
    /**
     * Get Feed Manager instance
     */
    public function get_feed_manager() {
        return $this->feed_manager;
    }
}

// Registered while this file loads, not in the constructor: the constructor
// runs on plugins_loaded, and when WordPress activates a plugin that hook
// has already fired in the same request, so a hook added there is never
// called.
register_activation_hook(__FILE__, array('MyFeeds_Affiliate_Product_Picker', 'activate'));
register_deactivation_hook(__FILE__, array('MyFeeds_Affiliate_Product_Picker', 'deactivate'));

// myfeeds_log merged into myfeeds_log — see line ~214

// Initialize safely with debug logging
function myfeeds_app_init() {
    myfeeds_log("myfeeds_app_init() called");
    
    if (class_exists('MyFeeds_Affiliate_Product_Picker')) {
        myfeeds_log("Initializing plugin instance");
        return MyFeeds_Affiliate_Product_Picker::get_instance();
    }
    
    myfeeds_log("ERROR: MyFeeds_Affiliate_Product_Picker class not found");
    return false;
}

function myfeeds_app() {
    return myfeeds_app_init();
}

if (defined('ABSPATH')) {
    add_action('plugins_loaded', 'myfeeds_app_init', 10);
    myfeeds_log("Plugin initialization scheduled");
    
    // =========================================================================
    // ACTION SCHEDULER CONFIGURATION
    // AS has an internal time limit of 30s per queue run — independent of PHP's
    // time_limit. Our feeds can take minutes to process. Increase to 5 min (300s).
    // Batch size 1 = run one AS job per queue tick, preventing parallel execution.
    // =========================================================================
    add_filter('action_scheduler_queue_runner_time_limit', function() {
        return 300; // 5 minutes instead of 30 seconds
    });
    add_filter('action_scheduler_queue_runner_batch_size', function() {
        return 1; // One AS job per queue run — prevents parallel execution
    });

    // Allow font file uploads in WordPress Media Library
    add_filter('upload_mimes', function($mimes) {
        $mimes['woff']  = 'font/woff';
        $mimes['woff2'] = 'font/woff2';
        $mimes['ttf']   = 'font/ttf';
        return $mimes;
    });

    // Fix MIME type detection for font files (WP 5.3+)
    add_filter('wp_check_filetype_and_ext', function($data, $file, $filename, $mimes) {
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        if (in_array($ext, array('woff', 'woff2', 'ttf'))) {
            $data['ext'] = $ext;
            $data['type'] = 'font/' . $ext;
        }
        return $data;
    }, 10, 4);
}

// =============================================================================
// FALLBACK MENÜ-REGISTRIERUNG (Deaktiviert - Feed Manager übernimmt)
// Diese läuft nur, wenn Feed Manager nicht geladen wurde
// =============================================================================
// HINWEIS: Die Menü-Registrierung erfolgt jetzt ausschließlich über 
// MyFeeds_Feed_Manager::register_admin_pages() um Duplikate zu vermeiden.
// Der Fallback in register_admin_menu_fallback() der Hauptklasse greift nur,
// wenn Feed Manager nicht verfügbar ist.

myfeeds_log("=== PLUGIN FILE PROCESSING COMPLETED ===");

// =============================================================================
// ONE-TIME RESOLVER INTEGRITY TEST (Runs once per day for admins)
// Tests whether get_product() can find the active block product IDs in the DB.
// =============================================================================
add_action('admin_init', 'myfeeds_resolver_integrity_test');

function myfeeds_resolver_integrity_test() {
    // Only for admins, only once per day
    if (!current_user_can('manage_options')) return;
    if (get_transient('myfeeds_resolver_test_done')) return;
    set_transient('myfeeds_resolver_test_done', true, DAY_IN_SECONDS);
    
    // Only in DB mode
    if (!class_exists('MyFeeds_DB_Manager') || !MyFeeds_DB_Manager::is_db_mode()) return;
    
    global $wpdb;
    $table = MyFeeds_DB_Manager::table_name();
    
    myfeeds_log('RESOLVER_TEST: === Starting Integrity Test ===', 'info');
    myfeeds_log('RESOLVER_TEST: table_name=' . $table, 'debug');
    myfeeds_log('RESOLVER_TEST: wpdb_prefix=' . $wpdb->prefix, 'debug');
    
    // Collect product IDs from Gutenberg blocks (Discovery)
    $test_ids = myfeeds_discover_block_product_ids();
    
    if (empty($test_ids)) {
        myfeeds_log('RESOLVER_TEST: No product IDs found in Gutenberg blocks. Skipping test.', 'debug');
        return;
    }
    
    myfeeds_log('RESOLVER_TEST: Found ' . count($test_ids) . ' product IDs in blocks: ' . implode(', ', $test_ids), 'debug');
    
    foreach ($test_ids as $ext_id) {
        $ext_id = (string) $ext_id;
        
        // Test 1: Direct get_product() call
        $product = MyFeeds_DB_Manager::get_product($ext_id);
        $found = ($product !== null);
        
        if ($found) {
            myfeeds_log('RESOLVER_TEST: external_id=' . $ext_id
                . ', found=true'
                . ', has_price=' . (!empty($product['price']) && floatval($product['price']) > 0 ? 'true' : 'false')
                . ', has_image=' . (!empty($product['image_url']) ? 'true' : 'false')
                . ', has_brand=' . (!empty($product['brand']) ? 'true' : 'false')
                . ', has_affiliate_link=' . (!empty($product['affiliate_link']) ? 'true' : 'false')
                . ', price=' . ($product['price'] ?? 0)
                . ', brand=' . ($product['brand'] ?? '(empty)')
            , 'debug');
        } else {
            myfeeds_log('RESOLVER_TEST: external_id=' . $ext_id . ', found=false', 'debug');
            
            // Diagnostic: exact count
            $exact_count = $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE external_id = %s",
                $ext_id
            ));
            myfeeds_log('RESOLVER_TEST_DIAG: SELECT COUNT(*) WHERE external_id = \'' . $ext_id . '\' => ' . $exact_count, 'debug');
            
            // Diagnostic: LIKE search
            $like_results = $wpdb->get_results($wpdb->prepare(
                "SELECT external_id, feed_name, status FROM {$table} WHERE external_id LIKE %s LIMIT 5",
                '%' . $wpdb->esc_like($ext_id) . '%'
            ), ARRAY_A);
            
            if (!empty($like_results)) {
                foreach ($like_results as $lr) {
                    myfeeds_log('RESOLVER_TEST_DIAG: LIKE match => external_id=' . $lr['external_id']
                        . ', feed_name=' . $lr['feed_name']
                        . ', status=' . $lr['status']
                    , 'debug');
                }
            } else {
                myfeeds_log('RESOLVER_TEST_DIAG: No LIKE matches for ' . $ext_id, 'debug');
                
                // Extra: show sample IDs from DB for format comparison
                $sample_ids = $wpdb->get_col("SELECT external_id FROM {$table} LIMIT 5");
                myfeeds_log('RESOLVER_TEST_DIAG: Sample DB external_ids=[' . implode(', ', $sample_ids) . ']', 'debug');
                myfeeds_log('RESOLVER_TEST_DIAG: block_id_format=\'' . $ext_id . '\' (len=' . strlen($ext_id) . ', hex=' . bin2hex(substr($ext_id, 0, 20)) . ')', 'debug');
                if (!empty($sample_ids[0])) {
                    myfeeds_log('RESOLVER_TEST_DIAG: db_id_format=\'' . $sample_ids[0] . '\' (len=' . strlen($sample_ids[0]) . ', hex=' . bin2hex(substr($sample_ids[0], 0, 20)) . ')', 'debug');
                }
            }
        }
    }
    
    myfeeds_log('RESOLVER_TEST: === Integrity Test Complete ===', 'debug');
}

/**
 * Discover product IDs used in Gutenberg blocks across published posts/pages.
 * Scans post_content for myfeeds/product-picker blocks and extracts selectedProducts IDs.
 */
function myfeeds_discover_block_product_ids() {
    global $wpdb;
    
    // Find posts containing our block
    $posts = $wpdb->get_col(
        "SELECT ID FROM {$wpdb->posts} 
         WHERE post_status = 'publish' 
         AND post_content LIKE '%myfeeds/product-picker%' 
         LIMIT 20"
    );
    
    if (empty($posts)) {
        return array();
    }
    
    $all_ids = array();
    
    foreach ($posts as $post_id) {
        $content = get_post_field('post_content', $post_id);
        $blocks = parse_blocks($content);
        
        foreach ($blocks as $block) {
            myfeeds_extract_block_ids($block, $all_ids);
        }
    }
    
    return array_unique($all_ids);
}

/**
 * Recursively extract product IDs from a block and its inner blocks.
 */
function myfeeds_extract_block_ids($block, &$all_ids) {
    if (isset($block['blockName']) && $block['blockName'] === 'myfeeds/product-picker') {
        $selected = $block['attrs']['selectedProducts'] ?? array();
        foreach ($selected as $p) {
            if (is_array($p) && !empty($p['id'])) {
                $all_ids[] = (string) $p['id'];
            }
        }
    }
    
    // Recurse into inner blocks
    if (!empty($block['innerBlocks'])) {
        foreach ($block['innerBlocks'] as $inner) {
            myfeeds_extract_block_ids($inner, $all_ids);
        }
    }
}
