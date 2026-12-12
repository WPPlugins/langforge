<?php
/**
 * Hreflang XML Sitemap — generates multilingual sitemap with xhtml:link entries
 */
if (!defined('ABSPATH')) exit;

class LANGFORGE_Sitemap {
    private static $instance = null;
    public static function instance() { if (!self::$instance) self::$instance = new self(); return self::$instance; }

    // #15: paginate the hreflang sitemap. The old single file was hard-capped
    // at LIMIT 5000 — sites with more translated posts silently lost pages.
    // Now `/sitemap-hreflang.xml` is an index of `/sitemap-hreflang-N.xml`
    // pages of PAGE_SIZE entries each.
    const PAGE_SIZE = 1000;

    private function __construct() {
        // No wp_sitemaps_posts_entry filter: core's renderer draws loc, lastmod,
        // changefreq and priority only, never a `languages` key, and flags the
        // entry with _doing_it_wrong (a notice in the XML under WP_DEBUG_DISPLAY).
        // The alternates are in our own sitemap below.

        // Register our own sitemap endpoint
        add_action('init', [$this, 'register_rewrite_rules']);
        add_action('template_redirect', [$this, 'render_sitemap']);

        // `.xml` URLs must not be trailing-slashed. redirect_canonical runs on
        // template_redirect at the same priority but is registered first, so
        // without this it 301s `/sitemap-hreflang-1.xml` to `…​.xml/` and
        // render_sitemap below never runs at all.
        add_filter('redirect_canonical', [$this, 'prevent_sitemap_redirect'], 10, 2);
    }

    /**
 * Suppress the trailing-slash canonical redirect on our sitemap URLs.
 *
 * @param string|false $redirect_url
 * @param string $requested_url
 * @return string|false
 */
    public function prevent_sitemap_redirect($redirect_url, $requested_url = '') {
        if (get_query_var('lf_hreflang_sitemap')) {
            return false;
        }
        return $redirect_url;
    }

    /**
 * Register rewrite rule for /sitemap-hreflang.xml
 */
    public function register_rewrite_rules() {
        // Index: /sitemap-hreflang.xml
        add_rewrite_rule('^sitemap-hreflang\.xml$', 'index.php?lf_hreflang_sitemap=1', 'top');
        // Page: /sitemap-hreflang-N.xml
        add_rewrite_rule('^sitemap-hreflang-([0-9]+)\.xml$', 'index.php?lf_hreflang_sitemap=1&lf_sitemap_page=$matches[1]', 'top');
        add_rewrite_tag('%lf_hreflang_sitemap%', '1');
        add_rewrite_tag('%lf_sitemap_page%', '([0-9]+)');

        // #15: the paged sitemap rule was added in a plugin update. WP doesn't
        // re-run activation hooks on update, so flush ONCE (gated by version) so
        // the new pretty URLs register without a manual Settings→Permalinks save.
        if (function_exists('get_option') && defined('LANGFORGE_VERSION')
            && get_option('langforge_rewrite_version') !== LANGFORGE_VERSION) {
            flush_rewrite_rules(false);
            update_option('langforge_rewrite_version', LANGFORGE_VERSION, false);
        }
    }

    /** Pages needed for `$total` source posts at PAGE_SIZE each (min 1). */
    public static function total_pages(int $total, int $page_size): int {
        if ($page_size < 1) $page_size = self::PAGE_SIZE;
        return max(1, (int) ceil($total / $page_size));
    }

    /**
 * Render custom hreflang sitemap — index (no page) or a single page.
 */
    public function render_sitemap() {
        if (!get_query_var('lf_hreflang_sitemap')) return;

        header('Content-Type: application/xml; charset=UTF-8');
        header('X-Robots-Tag: noindex');

        $page = (int) get_query_var('lf_sitemap_page');
        if ($page > 0) {
            $pages = self::total_pages($this->count_source_posts(LANGFORGE_Core::instance()->get_default_language()), self::PAGE_SIZE);
            if (!self::page_exists($page, $pages)) {
                // A page the index does not list: no empty map with a 200 for a guest to ask for any number.
                status_header(404);
                nocache_headers();
                exit;
            }
            echo $this->cached_page_xml($page); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the XML rendered by render_sitemap_page, every value escaped there.
        } else {
            $this->render_sitemap_index();
        }
        exit;
    }

    /** Whether a page number is one of the pages of the index. */
    public static function page_exists(int $page, int $pages): bool {
        return $page >= 1 && $page <= $pages;
    }

    /** How long the rendered map and the count are kept (seconds): the page is a query over posts and meta for any guest. */
    const CACHE_SECONDS = 900;

    /** The XML of one page, from the transient while it is fresh. */
    private function cached_page_xml($page) {
        $key = 'langforge_hreflang_sitemap_' . md5(LANGFORGE_Core::instance()->get_default_language() . '|' . (int) $page);
        $xml = get_transient($key);
        if (is_string($xml) && $xml !== '') {
            return $xml;
        }
        ob_start(); // wporg-advisory-ok: the page XML is returned as a string; ob_get_clean in the finally block closes the buffer on every path, exceptions included
        try {
            $this->render_sitemap_page($page);
        } finally {
            $xml = (string) ob_get_clean();
        }
        set_transient($key, $xml, self::CACHE_SECONDS);
        return $xml;
    }

    // Posts with a password stay out of the map (the queries below say `p.post_password = ''`): their address is public, their text is not.

    /** Count of default-language source posts (the sitemap's base set). */
    private function count_source_posts($default_lang) {
        global $wpdb;
        $cache_key = 'langforge_hreflang_sitemap_count_' . md5((string) $default_lang);
        $cached    = get_transient($cache_key);
        if ($cached !== false && is_numeric($cached)) {
            return (int) $cached;
        }
        $count = (int) $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            WHERE p.post_status = 'publish' AND p.post_password = '' AND p.post_type NOT IN ('attachment','revision','nav_menu_item')
            AND pm.meta_key = '_langforge_language' AND pm.meta_value = %s",
            $default_lang
        ));
        set_transient($cache_key, $count, self::CACHE_SECONDS);
        return $count;
    }

    /** Sitemap INDEX listing the paginated hreflang sub-sitemaps. */
    private function render_sitemap_index() {
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        $total = $this->count_source_posts($default_lang);
        $pages = self::total_pages($total, self::PAGE_SIZE);

        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        for ($i = 1; $i <= $pages; $i++) {
            echo "  <sitemap>\n";
            echo '    <loc>' . esc_url(home_url('/sitemap-hreflang-' . $i . '.xml')) . "</loc>\n";
            echo "  </sitemap>\n";
        }
        echo "</sitemapindex>\n";
    }

    /** Render one page of hreflang <url> entries. */
    private function render_sitemap_page($page) {
        $seo          = LANGFORGE_SEO::instance();
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        $offset       = ($page - 1) * self::PAGE_SIZE;

        global $wpdb;
        $posts = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
            "SELECT DISTINCT p.ID FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            WHERE p.post_status = 'publish' AND p.post_password = '' AND p.post_type NOT IN ('attachment','revision','nav_menu_item')
            AND pm.meta_key = '_langforge_language' AND pm.meta_value = %s
            ORDER BY p.post_date DESC
            LIMIT %d OFFSET %d",
            $default_lang, self::PAGE_SIZE, $offset
        ));

        $post_ids = array_map(static function ($r) { return (int) $r->ID; }, $posts ?: []);

        // #15 N+1 fix: one batched query loads ALL translation groups for this
        // page, then we prime the post + meta caches for every source post AND
        // its translations so the get_post/get_permalink calls below are
        // cache hits instead of a query per translation.
        $pt = LANGFORGE_Post_Translation::instance();
        $pt->preload_translations($post_ids);

        $maps    = [];
        $all_ids = $post_ids;
        foreach ($post_ids as $pid) {
            $t = $pt->get_translations($pid); // cache hit after preload
            $maps[$pid] = is_array($t) ? $t : [];
            foreach ($maps[$pid] as $tid) { $all_ids[] = (int) $tid; }
        }
        if (function_exists('_prime_post_caches') && !empty($all_ids)) {
            _prime_post_caches(array_values(array_unique($all_ids)), false, true);
        }

        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"' . "\n";
        echo '        xmlns:xhtml="http://www.w3.org/1999/xhtml">' . "\n";

        foreach ($post_ids as $post_id) {
            $translations = $maps[$post_id];

            // Only include posts that have at least one translation
            if (count($translations) < 2) continue;

            echo "  <url>\n";
            echo "    <loc>" . esc_url($pt->get_own_language_permalink($post_id)) . "</loc>\n";
            echo "    <lastmod>" . esc_html(get_post_modified_time('c', true, $post_id)) . "</lastmod>\n";

            foreach ($translations as $lang_code => $trans_id) {
                // Skip non-published translations (drafts return query-based URLs).
                // get_post_status, not ->post_status: an attachment is "inherit".
                if (get_post_status((int) $trans_id) !== 'publish') continue;

                // The code the <head> block announces for this language, not one worked out
                // here: two answers for one page is what hreflang exists to avoid.
                $hreflang = $seo->get_hreflang_code($lang_code);
                $trans_url = $pt->get_own_language_permalink($trans_id);
                echo '    <xhtml:link rel="alternate" hreflang="' . esc_attr($hreflang) . '" href="' . esc_url($trans_url) . '" />' . "\n";
            }

            // x-default: the default-language member, and only while it is published
            if (isset($translations[$default_lang]) && get_post_status((int) $translations[$default_lang]) === 'publish') {
                $default_url = $pt->get_own_language_permalink($translations[$default_lang]);
                echo '    <xhtml:link rel="alternate" hreflang="x-default" href="' . esc_url($default_url) . '" />' . "\n";
            }

            echo "  </url>\n";
        }

        echo "</urlset>\n";
    }
}
