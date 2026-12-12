<?php
/**
 * Core class - manages languages, settings, database
 * 
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

// IDE hints for autoloaded classes
if (false) {
    class LANGFORGE_Post_Translation {}
}

class LANGFORGE_Core {
    
    /** Option: the page endpoints (name => query variable) seen on any request since the plugins last changed. */
    const PAGE_ENDPOINTS_SEEN_OPTION = 'langforge_page_endpoints_seen';

    private static $instance = null;
    private $current_language = null;
    /** @var string|null The language detect_language_early set on plugins_loaded; null where the address names none. */
    private $early_language = null;
    private $default_language = null;
    private $active_languages = [];
    private $all_languages = [];
    // Reentrancy guard: set while LangForge is itself building a localized URL
    // (get_language_url / localize_url). It stops our own home_url / term_link
    // filters from re-entering — which would recurse or corrupt the switcher's
    // default-language link with the current language.
    private $in_url_filter = false;
    // Languages to go back to, one per switch_language not yet undone by restore_language.
    private $language_stack = [];
    /** @var bool Set while filter_staff_user_locale reads the locale the person chose, so that the read does not ask it again. */
    private $in_staff_locale_lookup = false;
    
    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
            // The language the address names is known from the moment the core exists, so everything
            // that loads a text domain after this (the add-on at plugins_loaded 6, the 'forge' domain in
            // langforge_init, WooCommerce on after_setup_theme) loads it for the language of the page.
            // Not in the constructor: the home_url filter below may ask for the instance.
            self::$instance->detect_language_early();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->load_settings();
        $this->init_hooks();
    }
    
    private function init_hooks() {
        // The early language is set by instance, right after this object exists, not on a hook: the
        // add-on loads its texts at plugins_loaded 6 and, loaded first, would run before our own hook of
        // that priority. Init 1 below stays the full detection.
        add_action('init', [$this, 'detect_language'], 1);
        add_filter('locale', [$this, 'filter_locale']);
        add_filter('get_user_metadata', [$this, 'filter_staff_user_locale'], 10, 4);

        // LF-RTL: when the current language is right-to-left (Arabic / Hebrew /
        // Persian / Urdu / Kurdish), make WordPress + every theme automatically
        // render in RTL mode — without the site owner needing to install an
        // RTL stylesheet or patch theme templates. Mirrors WPML's behaviour.
        add_filter('is_rtl', [$this, 'filter_is_rtl']);
        add_filter('language_attributes', [$this, 'filter_language_attributes'], 10, 2);
        add_filter('body_class', [$this, 'filter_body_class']);
        add_filter('admin_body_class', [$this, 'filter_admin_body_class']);
        add_action('template_redirect', [$this, 'setup_language_cookie']);
        add_action('wp', [$this, 'preload_visible_translations']);
        add_action('wp', [$this, 'normalize_translated_singular_query'], 8);
        // normalize $wp_query for translated front pages so
        // is_front_page returns true on both /{lang}/ and
        // /{lang}/{translated-slug}/ — before template_include runs, so
        // code paths like SEO canonical URL generation and theme hooks
        // firing on 'wp' itself see a consistent answer.
        add_action('wp', [$this, 'normalize_translated_front_page_query'], 9);
        add_filter('wp_get_nav_menu_items', [$this, 'preload_menu_translations'], 1, 3);
        add_action('admin_bar_menu', [$this, 'add_admin_bar_switcher'], 100);
        
        // Filter posts by language
        add_action('pre_get_posts', [$this, 'resolve_translated_front_page'], 5);
        add_action('pre_get_posts', [$this, 'filter_posts_by_language']);

        // Resolve translated page/post in pre_get_posts so WP finds the right ID
        add_action('pre_get_posts', [$this, 'resolve_translated_singular'], 1);

        // Filter single post query to get correct language version
        add_filter('posts_where', [$this, 'filter_single_post_by_language'], 10, 2);
        
        // Rewrite rules for language prefix (directory format).
        // priority 20 — after themes/plugins register their CPTs
        // (default init=10). Without this, add_rewrite_rules can't see
        // CPTs like `work` and builds no language-prefixed rules for them,
        // so /en/works/slug/ falls through to the catch-all pagename branch,
        // 404s, and gets bounced to /en/.
        add_action('init', [$this, 'add_rewrite_rules'], 20);
        add_action('init', [$this, 'maybe_refresh_rewrite_rules'], 99);
        // Feeds under a language folder (/es/feed/, /es/<post>/feed/, /es/category/<x>/feed/): core's own feed rules, with the folder in front.
        add_filter('rewrite_rules_array', [$this, 'add_language_post_rules'], 98);
        add_filter('rewrite_rules_array', [$this, 'add_language_feed_rules'], 99);
        // The page endpoints seen on earlier requests are kept only while the plugins and the permalink structure stay as they are.
        add_action('update_option_active_plugins', [$this, 'reset_page_endpoints_seen']);
        add_action('update_site_option_active_sitewide_plugins', [$this, 'reset_page_endpoints_seen']);
        add_action('permalink_structure_changed', [$this, 'reset_page_endpoints_seen']);
        add_action('permalink_structure_changed', [$this, 'forget_rewrite_signature']);
        add_filter('query_vars', [$this, 'add_query_vars']);
        
        // Fix template selection when language parameter is present
        add_filter('template_include', [$this, 'fix_front_page_template'], 99); // wporg-advisory-ok: the callback returns the template unchanged except on the site root in a non-default language with a static front page, where it serves that page's translation

        // Prevent WP canonical redirect from stripping language prefix 
        add_filter('redirect_canonical', [$this, 'prevent_language_root_redirect'], 10, 2);

        // Make bare home_url and taxonomy-archive links language-aware on the
        // frontend. Themes that build navigation from core functions instead of
        // WP nav menus (e.g. a hard-coded "Home" link / category dropdown) would
        // otherwise always point at the default-language URL and silently drop
        // the visitor's selected language. Post & page permalinks are already
        // handled by LANGFORGE_Post_Translation::filter_permalink.
        add_filter('home_url', [$this, 'filter_home_url'], 10, 4);
        // wp_safe_redirect lets only the host of the site through. In the subdomain and domain URL formats the home of a
        // language is on a host of its own (es.example.com, a mapped domain): the 404 fallback and every other redirect to
        // a language address would end on wp-admin without this. Only the hosts of the active languages are added.
        add_filter('allowed_redirect_hosts', [$this, 'filter_allowed_redirect_hosts']);
        add_filter('term_link', [$this, 'filter_term_link'], 10, 3);
        // The feed links of the page head (<link rel="alternate" type="application/rss+xml">) and of the feed icons:
        // core builds them with home_url('feed/') and friends, which the filter above leaves alone (a sub-path).
        add_filter('feed_link', [$this, 'filter_feed_link']);
        add_filter('post_comments_feed_link', [$this, 'filter_feed_link']);
        add_filter('search_feed_link', [$this, 'filter_feed_link']);
        add_filter('author_feed_link', [$this, 'filter_feed_link']);
        add_filter('post_type_archive_feed_link', [$this, 'filter_feed_link']);
        // The links "Pages: 1 2 3" of a post with <!--nextpage--> (wp_link_pages): built from the permalink of the post, which a post without a stored language keeps plain.
        add_filter('wp_link_pages_link', [$this, 'filter_page_link'], 10, 2);
        // The site-wide comments feed of a language folder (/es/comments/feed/): the comments of the posts of that language.
        add_filter('comment_feed_join', [$this, 'filter_comment_feed_join'], 10, 2);
        add_filter('comment_feed_where', [$this, 'filter_comment_feed_where'], 10, 2);

        // The language of the page survives the forms of wp-login.php (registration, lost password, login)
        // and the addresses WordPress builds after them: their action, the redirect to "check your email",
        // the link to set a password in the email.
        add_filter('site_url', [$this, 'filter_login_site_url'], 10, 4);
        add_filter('network_site_url', [$this, 'filter_login_network_site_url'], 10, 3);
        add_filter('wp_redirect', [$this, 'filter_login_redirect'], 10, 2);

        // Switch to translated page if available
        add_action('template_redirect', [$this, 'switch_to_translated_page'], 1);

        // If a page/post 404s with a language param, redirect to homepage in that language
        add_action('template_redirect', [$this, 'redirect_404_to_home'], 2);

        // Map page_on_front and page_for_posts to translated ID for current language
        // Fixes: menu active state, breadcrumbs, is_front_page, blog archive page
        add_filter('option_page_on_front', [$this, 'translate_front_page_id']);
        add_filter('option_page_for_posts', [$this, 'translate_front_page_id']);

        // Invalidate the cached "empty languages" set when content moves.
        add_action('save_post',         [$this, 'clear_empty_languages_cache']);
        add_action('deleted_post',      [$this, 'clear_empty_languages_cache']);
        add_action('trashed_post',      [$this, 'clear_empty_languages_cache']);
        add_action('untrashed_post',    [$this, 'clear_empty_languages_cache']);
    }
    
    /**
 * Resolve translated page/post before WP query runs.
 * WordPress resolves pagename→ID before posts_where filters apply,
 * so our language filter can't change which page is loaded.
 * Instead, we detect the original page by slug, find its translation,
 * and swap the query to use page_id directly.
 */
    public function resolve_translated_singular($query) {
        if (is_admin() || !$query->is_main_query()) {
            return;
        }
        if ($this->should_defer_frontend_to_wpml()) {
            return;
        }
        if (!$this->current_language) {
            return;
        }
        // the resolver used to bail out for the default language
        // under the assumption that WordPress's own slug matching would pick
        // the right post. That only held when each language had a unique
        // slug. On sites where all translations share a single slug (common
        // when imported from WPML / Polylang) WordPress grabs whatever row
        // comes first in wp_posts — often the wrong language. So we now run
        // the resolver for every language, including the default, and let
        // it swap the query to the correct post ID for the active tongue.

        global $wpdb;
        $pagename = $query->get('pagename');
        $name = $query->get('name');
        $slug = $pagename ?: $name;

        if (empty($slug)) {
            return;
        }

        // Find the original post by slug (any language)
        $post_type = $pagename ? 'page' : ($query->get('post_type') ?: 'post');
        if ($pagename && strpos($pagename, '/') !== false) {
            // Hierarchical page path (e.g. "compare/acf-alternative"). post_name
            // only holds the final segment, so a nested pagename never matched
            // here — the request fell through to a 404 and redirect_404_to_home
            // bounced it to the language home. Resolve by full path instead so
            // nested pages switch to the correct translation.
            $orig_page = get_page_by_path($pagename, OBJECT, 'page');
            $original = $orig_page ? (object) ['ID' => $orig_page->ID] : null;
        } else {
            $original = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- core table; resolve translation by slug
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND post_status = 'publish' LIMIT 1",
                $slug, $post_type
            ));
        }

        if (!$original) {
            return;
        }

        // Find translation in the requested language
        $translation_id = $this->get_translation($original->ID, $post_type, $this->current_language);

        if ($translation_id && $translation_id != $original->ID) {
            // Check if this is the translated page_for_posts (Blog page).
            // If so, convert to a posts archive query instead of a regular page query,
            // so WordPress renders the blog index (is_home) with the posts loop.
            $raw_page_for_posts = $this->get_raw_option('page_for_posts');
            if ($raw_page_for_posts && (int) $raw_page_for_posts === (int) $original->ID) {
                // Convert to the blog archive (posts page) for the translated language.
                // Clear singular vars so WP_Query::get_posts runs the posts loop,
                // then point queried_object at the translated blog page.
                $query->set('pagename', '');
                $query->set('page_id', '');
                $query->set('name', '');
                $query->set('p', '');
                $query->set('post_type', '');
                $query->is_page = false;
                $query->is_singular = false;
                $query->is_archive = false;
                $query->is_front_page = false;
                $query->is_home = true;
                $query->is_posts_page = true;
                $translated_page = get_post($translation_id);
                if ($translated_page) {
                    $query->queried_object = $translated_page;
                    $query->queried_object_id = (int) $translation_id;
                }
                return;
            }

            // Swap query to use the translated post ID directly
            if ($pagename) {
                $query->set('pagename', '');
                $query->set('page_id', $translation_id);
            } else {
                $query->set('name', '');
                $query->set('p', $translation_id);
            }
        } elseif ($translation_id && $translation_id == $original->ID) {
            // Same post is the translation — let WP find it normally
            return;
        }
        // If no translation exists, WP will 404 and redirect_404_to_home handles it
    }

    /**
 * Switch to translated content version if available
 */
    public function switch_to_translated_page() {
        global $post, $wp_query;
        
        if (is_admin()) {
            return;
        }
        if ($this->should_defer_frontend_to_wpml()) {
            return;
        }
        
        // Handle pages and posts - switch to translation in requested language
        if ((is_page() || is_singular()) && $this->current_language && $post) {
            $post_type = get_post_type($post);
            $post_lang = get_post_meta($post->ID, '_langforge_language', true);
            
            // If current post is not in requested language, find translation
            if ($post_lang !== $this->current_language) {
                $translation_id = $this->get_translation($post->ID, $post_type, $this->current_language);
                
                // If translation exists, switch to it
                if ($translation_id && $translation_id != $post->ID) {
                    $translated_post = get_post($translation_id);
                    if ($translated_post) {
                        $post = $translated_post;
                        setup_postdata($post);
                        $wp_query->queried_object = $post;
                        $wp_query->queried_object_id = $translation_id;
                        $wp_query->post = $post;
                        $wp_query->posts = [$post];
                        $wp_query->found_posts = 1;
                        $wp_query->max_num_pages = 1;
                    }
                }
            }
            // If no translation, keep the original post (default language fallback)
        }
    }

    /**
 * Redirect 404 pages to the homepage in the current language.
 * When a visitor clicks a language switcher link but the translation
 * doesn't exist, WordPress shows a 404. WPML redirects to the homepage
 * in that language instead — we replicate this behaviour.
 *
 * Fires ONLY when the request explicitly carries a language (URL prefix,
 * ?lang= query, language host, or the lf_language switch cookie): a dead
 * bare URL with no language signal must stay a real 404 for visitors and
 * crawlers alike.
 */
    public function redirect_404_to_home() {
        if (!is_404() || is_admin()) {
            return;
        }
        if ($this->should_defer_frontend_to_wpml()) {
            return;
        }
        // Only redirect when the REQUEST explicitly carries a language.
        // detect_language falls back to the site default for signal-less
        // frontend URLs, so current_language alone can't distinguish
        // "visitor asked for a language" from "visitor asked for nothing":
        // gating on it turned every plain 404 into a 302→home soft-404 that
        // buried the theme's 404 page and polluted crawl results.
        // The language the request signals (address, else cookie) is both the gate and the target:
        // current_language is the site default for a request that only has the cookie.
        $target = $this->request_signalled_language();
        if (empty($this->current_language) || $target === '') {
            return;
        }
        // honour the master `Use fallback languages` switch (same
        // option get_language_fallbacks checks). When the user disabled
        // fallbacks they want a real 404 on missing translations — not a
        // silent redirect to the language's homepage. Without this check
        // the toggle only affected content-fallback, not URL-fallback,
        // which made "strict multi-language mode" impossible.
        if (!get_option('langforge_fallbacks_enabled', true)) {
            return;
        }
        // LF audit 2026-04-28 (cross-plugin flag from RankForge F2):
        // exclude virtual system paths like robots.txt, sitemap*.xml,
        // feed/, wp-json/, favicon.ico from the 404→homepage redirect.
        // Subdir installs (WordPress in a subdirectory) make WP 404
        // these requests because core only registers the robots-rewrite
        // for root installs (see wp-includes/class-wp-rewrite.php). When
        // a language was explicitly set on the request we used to bounce
        // them to the homepage — bots got 302→/ instead of robots.txt,
        // RankForge's 404 log accumulated 18 false hits. Filter out the
        // canonical system paths so SEO/feed crawlers see the real
        // resource (or a 404 from WP, which is correct for missing).
        $request_uri = self::request_uri();
        if ($request_uri) {
            // Strip query string for path matching.
            $path = strtok($request_uri, '?');
            // Normalize: remove trailing slash for comparison; keep raw
            // for prefix checks where the trailing slash matters.
            $path_no_trailing = rtrim($path, '/');
            $basename = strtolower(basename($path_no_trailing));

            $skip_basenames = [
                'robots.txt',
                'sitemap.xml',
                'sitemap_index.xml',
                'wp-sitemap.xml',
                'favicon.ico',
                'ads.txt',
                'security.txt',
                'humans.txt',
            ];
            if (in_array($basename, $skip_basenames, true)) {
                return;
            }

            // Generic .xml / .txt at any depth (covers per-type sitemaps
            // like /post-sitemap.xml, /sitemap-news.xml, /.well-known/*,
            // and any third-party SEO XML). These should never bounce.
            if (preg_match('#\.(xml|txt)$#i', $path_no_trailing)) {
                return;
            }

            // Feed paths (/feed/, /comments/feed/, /<post>/feed/, ?feed=rss).
            if (preg_match('#/feed/?$#i', $path_no_trailing)
                || preg_match('#/comments/feed/?$#i', $path_no_trailing)
                || sanitize_text_field(wp_unslash($_GET['feed'] ?? '')) !== '') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only feed-path detection for redirect routing, no data mutation.
                return;
            }

            // REST API root: any request that hits /wp-json/* should
            // never be hijacked by the language redirect.
            if (preg_match('#/wp-json($|/)#i', $path_no_trailing)) {
                return;
            }

            // .well-known paths (security.txt, change-password, etc.)
            if (strpos($path_no_trailing, '/.well-known/') !== false) {
                return;
            }
        }
        $default_lang = $this->get_default_language();
        $home = home_url('/');
        $url_format = get_option('langforge_url_format', 'directory');
        $hide_default = get_option('langforge_hide_default_language', false);

        if ($target === $default_lang && $hide_default) {
            $redirect_url = $home;
        } elseif ($url_format === 'subdomain' || $url_format === 'domain') {
            // For host-based modes, redirect to root of current host
            $redirect_url = $this->get_language_url($target);
            // Ensure we go to the root, not the current path
            $parsed = wp_parse_url($redirect_url);
            $redirect_url = $parsed['scheme'] . '://' . $parsed['host'];
            if (isset($parsed['port'])) $redirect_url .= ':' . $parsed['port'];
            $redirect_url .= '/';
        } elseif ($url_format === 'directory') {
            $redirect_url = home_url('/' . $target . '/');
        } else {
            $redirect_url = add_query_arg('lang', $target, $home);
        }

        wp_safe_redirect($redirect_url, 302);
        exit;
    }

    /**
 * The language the current request explicitly signals — a URL prefix, a ?lang= query, a language
 * subdomain / mapped domain, else the lf_language switch cookie — or '' for none. Gate and target of the
 * 404→language-home fallback; the pure reading lives in LANGFORGE_Url_Helper so it stays unit-testable.
 *
 * @return string Code of an active language, '' for none.
 */
    private function request_signalled_language() {
        $request_uri = self::request_uri();
        $host        = isset($_SERVER['HTTP_HOST']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'])) : '';
        $lang_param  = isset($_GET['lang']) ? sanitize_key(wp_unslash($_GET['lang'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language routing from URL param, no data mutation.
        $cookie_lang = isset($_COOKIE['lf_language']) ? sanitize_key(wp_unslash($_COOKIE['lf_language'])) : '';
        $domain_map  = get_option('langforge_domain_map', []);

        // Raw `home` option, NOT home_url: our own filter_home_url
        // localizes home_url once a language is detected, so on /es/…
        // requests it returns …/es/ and the prefix strip below would eat the
        // very language segment this gate is looking for.
        $raw_home = (string) get_option('home');

        return LANGFORGE_Url_Helper::language_signalled_by_request(
            $this->get_active_languages(),
            get_option('langforge_url_format', 'directory'),
            is_array($domain_map) ? $domain_map : [],
            $host,
            (string) wp_parse_url($raw_home, PHP_URL_HOST),
            (string) wp_parse_url($request_uri, PHP_URL_PATH),
            trim((string) wp_parse_url($raw_home, PHP_URL_PATH), '/'),
            $lang_param,
            $cookie_lang
        );
    }

    /**
 * Get translation ID for any post type, with fallback chain support.
 * Delegates to LANGFORGE_Post_Translation cached methods to avoid N+1 queries.
 *
 * Frontend lookup (the singular resolver and switch_to_translated_page):
 * only a published translation counts. A draft is "no translation", so the
 * chain moves on to the fallback languages and, at the end, the original.
 */
    public function get_translation($post_id, $post_type, $language) {
        // Use the cached LANGFORGE_Post_Translation lookup (no raw SQL)
        $translation_id = LANGFORGE_Post_Translation::instance()->get_published_translation((int) $post_id, $language);

        if ($translation_id) {
            return (int) $translation_id;
        }

        // Try fallback chain
        $fallbacks = self::get_language_fallbacks($language);
        foreach ($fallbacks as $fallback_lang) {
            $fallback_id = LANGFORGE_Post_Translation::instance()->get_published_translation((int) $post_id, $fallback_lang);
            if ($fallback_id) {
                return (int) $fallback_id;
            }
        }

        return null;
    }

    /**
 * Get fallback chain for a language.
 *
 * respect the `lf_fallbacks_enabled` master switch. When the
 * user has disabled fallbacks explicitly we return an empty chain so
 * callers surface "no translation" instead of silently substituting
 * another language's content (strict multi-language mode).
 */
    public static function get_language_fallbacks($language) {
        if (!get_option('langforge_fallbacks_enabled', true)) {
            return [];
        }
        $all_fallbacks = get_option('langforge_language_fallbacks', []);
        if (isset($all_fallbacks[$language]) && is_array($all_fallbacks[$language])) {
            return $all_fallbacks[$language];
        }
        // Default: fall back to default language
        $default = get_option('langforge_default_language', self::site_language_code());
        return ($language !== $default) ? [$default] : [];
    }
    
    /**
 * Ensure front page template is used even with language parameter
 */
    public function fix_front_page_template($template) {
        global $post, $wp_query;

        $current_lang = $this->get_current_language();
        $default_lang = $this->get_default_language();

        // Only apply when viewing a non-default language at the site root
        // Works for both directory (/en/) and parameter (?lang=en) formats
        if ($current_lang === $default_lang) {
            return $template;
        }

        // Check if this is the site root (home/front_page) and not already a singular page.
        // Exclude the translated posts page — /en/blog/ is a home query but must render
        // as a posts archive, not the translated front page.
        if ($wp_query && !empty($wp_query->is_posts_page)) {
            return $template;
        }
        if ((is_home() || is_front_page()) && !is_singular()) {
            $front_page_id = (int) get_option('page_on_front');
            if (!$front_page_id || get_option('show_on_front') !== 'page') {
                return $template;
            }

            // Find the translated front page for the current language
            // (published only: a draft translation would render a page the visitor cannot open;
            // an editor previewing the draft is the one exception)
            $translation_id = LANGFORGE_Post_Translation::instance()->get_previewable_translation($front_page_id, $current_lang);
            $target_id = $translation_id ?: $front_page_id;
            $target_post = get_post($target_id);

            if (!$target_post) {
                return $template;
            }

            // Set up global post data so the page renders correctly
            $post = $target_post;
            setup_postdata($post);
            $wp_query->queried_object = $post;
            $wp_query->queried_object_id = $target_id;
            $wp_query->is_page = true;
            $wp_query->is_singular = true;
            $wp_query->is_home = false;

            // Get the template for this page
            $page_template = get_page_template_slug($target_id) ?: get_page_template_slug($front_page_id);
            if ($page_template) {
                $located = locate_template($page_template);
                if ($located) {
                    return $located;
                }
            }
            // Fallback to page-home.php or page.php
            $templates = ['page-home.php', 'page.php'];
            $located = locate_template($templates);
            if ($located) {
                return $located;
            }
        }
        return $template;
    }
    
    /**
 * Add language switcher to WordPress admin bar
 */
    public function add_admin_bar_switcher($wp_admin_bar) {
        $languages = $this->get_active_languages();
        if (count($languages) < 2) return;

        // In admin, determine the "current" language for the switcher display.
        // When an explicit ?lang= param is in the URL (placed there by a previous
        // switcher click), honour it. When no param is present we must NOT fall
        // back to the site default language, because that would cause the default
        // language to be excluded from the dropdown on every admin page — making
        // it impossible to switch back to (e.g. English is always absent when it
        // is the default). Use a sentinel value so no language is excluded.
        if (is_admin()) {
            // Use lf_lang param in admin to avoid conflict with WPML's ?lang= handling
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only admin UI language routing, no data mutation.
            $lf_lang = isset($_GET['lf_lang']) ? sanitize_key(wp_unslash($_GET['lf_lang'])) : '';
            $lang    = isset($_GET['lang']) ? sanitize_key(wp_unslash($_GET['lang'])) : '';
            if (!empty($lf_lang) && isset($languages[$lf_lang])) {
                $current = $lf_lang;
            } elseif (!empty($lang) && isset($languages[$lang])) {
                $current = $lang;
            } else {
                $current = '';
            }
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
        } else {
            $current = $this->get_current_language();
        }
        $flag_map = (class_exists('LANGFORGE_Admin') && method_exists('LANGFORGE_Admin', 'get_flag_map')) ? LANGFORGE_Admin::get_flag_map() : [];

        if ($current !== '') {
            $current_info = $languages[$current] ?? [];
            $flag         = $flag_map[$current_info['flag'] ?? $current] ?? '';
            $label        = strtoupper($current);
        } else {
            // No specific language active in admin — show a neutral label
            $flag  = '';
            $label = __('Lang', 'langforge');
        }

        // Parent item — current language (or neutral switcher label in admin)
        $wp_admin_bar->add_node([
            'id'    => 'lf-language-switcher',
            'title' => '<span style="display:inline-flex;align-items:center;gap:5px;">'
                     . ($flag ? '<span style="font-size:16px;line-height:1;">' . $flag . '</span>' : '')
                     . '<span style="font-size:14px;">' . esc_html($label) . '</span>'
                     . '</span>',
            'meta'  => ['class' => 'lf-adminbar-lang'],
        ]);

        // Child items — other languages
        foreach ($languages as $code => $lang) {
            if ($code === $current) continue;

            $lang_flag = $flag_map[$lang['flag'] ?? $code] ?? '';

            // Build switch URL
            if (is_admin()) {
                // Use lf_lang in admin to avoid WPML conflict with ?lang=
                $base = set_url_scheme('http://' . sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? '')) . self::request_uri());
                $url = add_query_arg('lf_lang', $code, remove_query_arg(['lf_lang', 'lang'], $base));
            } else {
                // On frontend: the translation of the page that is open, else the home page of the language.
                $url = $this->get_switcher_target_url($code);
            }

            $wp_admin_bar->add_node([
                'parent' => 'lf-language-switcher',
                'id'     => 'lf-lang-' . $code,
                'title'  => ($lang_flag ? '<span style="margin-right:4px;">' . $lang_flag . '</span>' : '')
                          . esc_html($lang['native_name'] ?? strtoupper($code)),
                'href'   => $url,
            ]);
        }
    }

    private function load_settings() {
        $this->default_language = get_option('langforge_default_language', self::site_language_code());
        $this->active_languages = get_option('langforge_active_languages', self::site_language());

        $this->all_languages = $this->get_available_languages();
    }

    /**
 * Public reload hook for callers that just mutated the language
 * options in the same request (Settings save handler). Without this,
 * subsequent render helpers (bulk duplicate dropdown, switcher previews)
 * see the stale snapshot captured at plugin init and the tester has to
 * reload the browser to see the new language.
 */
    public function reload_settings() {
        $this->load_settings();
    }
    
    /**
 * The language the address of this request names: a language subdomain, a mapped domain, a language
 * folder, or ?lang= (frontend only). '' when the address names none.
 *
 * Reads only $_SERVER, $_GET, the options and home_url: no $wp_rewrite, no WP_Query, no cookie. It
 * is what both detect_language (init 1) and detect_language_early (plugins_loaded) rely on, so
 * the two cannot come to different languages for the same address.
 *
 * @return string Code of an active language, or ''.
 */
    private function language_named_by_address() {
        $url_format = get_option('langforge_url_format', 'directory');
        // Only the domain format has a map to read.
        $domain_map = $url_format === 'domain' ? get_option('langforge_domain_map', []) : [];

        // wp_parse_url returns null when the URL has no path component (site
        // installed at root without a trailing slash, or malformed REQUEST_URI).
        // PHP 8.1+ emits a deprecation on trim(null) — 12k+ events on prod
        // traced to this path (LF telemetry 2026-04-24). Cast to string so
        // the default "" flows through harmlessly.
        $request_uri = self::request_uri();
        $home_url = home_url();

        // ?lang= — frontend only
        $lang_param = isset($_GET['lang']) ? sanitize_key(wp_unslash($_GET['lang'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language routing from URL param, no data mutation.
        if (is_admin()) {
            $lang_param = '';
        }

        // A damaged option is not an array: this runs when the core is made, a TypeError here is a white screen.
        return LANGFORGE_Url_Helper::language_named_by_request(
            (array) $this->get_active_languages(),
            $url_format,
            is_array($domain_map) ? $domain_map : [],
            sanitize_text_field(wp_unslash($_SERVER['HTTP_HOST'] ?? '')),
            wp_parse_url($home_url, PHP_URL_HOST),
            trim((string) wp_parse_url($request_uri, PHP_URL_PATH), '/'),
            trim((string) wp_parse_url($home_url, PHP_URL_PATH), '/'),
            $lang_param
        );
    }

    /**
 * Set the language when the core is made (LANGFORGE_Core::instance) if the address names it, and only then.
 *
 * WooCommerce loads its text domain on after_setup_theme, and WordPress keeps a failed load for good.
 * The language learned on init 1 came too late for the PHP texts of WooCommerce and of the core on
 * /es/ and /de/ pages: they stayed in the language of the site. From here on get_locale answers
 * the locale of the page (filter_locale) before any text domain is loaded.
 *
 * An address that names no language (the root, wp-admin without ?lang=, cron, REST, wp-cli) is left
 * to detect_language on init 1 with everything it does there: default language, browser language
 * redirect. Nothing here reads the cookie or touches $wp_rewrite and the request of WordPress, which
 * do not exist yet.
 */
    public function detect_language_early() {
        $language = $this->language_named_by_address();
        if ($language === '') {
            return;
        }
        $this->current_language = $language;
        $this->early_language = $language;
    }

    /**
 * Was the language of this request known before WordPress started to load text domains and made its
 * locale switcher? Then the locale the switcher goes back to is the locale of the page.
 */
    public function language_known_from_start() {
        return $this->early_language !== null && $this->early_language === $this->current_language;
    }

    public function detect_language() {
        $named = $this->language_named_by_address();
        if ($named !== '') {
            $this->current_language = $named;
            return;
        }

        // No URL-based signal present on the frontend: the URL resolves to the
        // default language. Do NOT consult the cookie — a stale lf_language=en
        // cookie must not override a clean default-language URL (/).
        // Skip directly to auto-detect (first-visit browser preference) and then
        // fall back to the site default. The cookie is only a valid signal when
        // a language prefix or ?lang= param was present in the URL.
        if (!is_admin()) {
            // Auto-detect from browser Accept-Language header (first visit, no cookie
            // fallback). When we detect a non-default language, REDIRECT to the
            // language-prefixed URL — not mutate current_language mid-render. Serving
            // RU content at the canonical EN URL breaks SEO, breaks hreflang, and
            // confuses users who explicitly typed "/" in their URL bar.

            // Guard: is_admin does NOT cover wp-login.php, REST, XML-RPC, or cron.
            // On those URLs the redirect breaks login / AJAX / API. Reported after
            // All-in-One-Migration imports invalidated auth cookies: wp-login.php
            // visits were 302-ing to /ru/ instead of rendering the form.
            $pagenow = $GLOBALS['pagenow'] ?? '';
            $req_uri = self::request_uri();
            $is_system_request = $pagenow === 'wp-login.php'
                || $pagenow === 'wp-cron.php'
                || (defined('DOING_AJAX') && DOING_AJAX)
                || (defined('DOING_CRON') && DOING_CRON)
                || (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST)
                || strpos($req_uri, '/wp-json/') !== false
                || strpos($req_uri, '/wp-login.php') !== false
                || strpos($req_uri, '/xmlrpc.php') !== false;

            if (!$is_system_request
                && get_option('langforge_auto_detect_language', false)
                && empty($_COOKIE['lf_language'])
                && empty($_COOKIE['lf_autodetect_done'])
                && (empty($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] === 'GET')
                && empty($_SERVER['HTTP_X_REQUESTED_WITH'])
                && !$this->request_is_crawler()) {

                $detected = $this->detect_browser_language();
                // Only the home address is sent to the home of a language: a deep link keeps its address (a link typed in or
                // shared is not the visitor's home page). The answer depends on the header, so a cache is told.
                $on_home = trim((string) wp_parse_url($req_uri, PHP_URL_PATH), '/') === trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
                if ($detected && $detected !== $this->default_language && $on_home) {
                    if (!headers_sent()) {
                        header('Vary: Accept-Language, Cookie', false);
                        header('Cache-Control: private, no-store');
                    }
                    // Mark this browser as "auto-detect already ran" so a second
                    // visit to / (after the user manually navigates back) does
                    // NOT keep redirecting.
                    setcookie('lf_autodetect_done', '1', time() + YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl());

                    $target_url = home_url('/' . $detected . '/');
                    wp_safe_redirect($target_url, 302);
                    exit;
                }
                // Detected default-lang or nothing — stay on canonical URL, mark done.
                setcookie('lf_autodetect_done', '1', time() + YEAR_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl());
            }

            $this->current_language = $this->default_language;
            return;
        }

        // Default language (admin fallthrough)
        $this->current_language = $this->default_language;
    }
    
    /**
 * Preload translation groups for main query posts.
 * Runs on 'wp' hook — only preloads main query + front page.
 * Nav menu items are preloaded separately via wp_get_nav_menu_items filter
 * to avoid double-loading menu items (26+ extra queries).
 *
 * @since 1.0.0 
 */
    public function preload_visible_translations() {
        if (is_admin()) return;

        $post_ids = [];

        // Main query posts
        global $wp_query;
        if (!empty($wp_query->posts)) {
            foreach ($wp_query->posts as $p) {
                $post_ids[] = is_object($p) ? $p->ID : (int) $p;
            }
        }

        // Front page + posts page (preload both to avoid individual queries)
        // Read raw options to bypass our own translate_front_page_id filter
        $front_page = (int) get_option('page_on_front', false);
        $posts_page = (int) get_option('page_for_posts', false);
        if ($front_page) $post_ids[] = $front_page;
        if ($posts_page) $post_ids[] = $posts_page;

        $post_ids = array_unique(array_filter($post_ids));
        if (!empty($post_ids)) {
            LANGFORGE_Post_Translation::instance()->preload_translations($post_ids);
        }
    }

    /**
 * Keep WordPress's singular query object aligned with the actual post row.
 *
 * For directory URLs where translations share the same slug, the
 * posts_where language filter can make the SQL return the translated row
 * while core's queried_object_id still points at the first page matched by
 * slug. The template loop then renders the right content, but SEO/canonical
 * code that calls get_queried_object_id reads the source post. Normalize
 * the query object after the main query and before wp_head consumers run.
 */
    public function normalize_translated_singular_query() {
        if (is_admin() || $this->should_defer_frontend_to_wpml()) {
            return;
        }

        global $post, $wp_query;
        if (!$wp_query || !$wp_query->is_singular() || !$post instanceof WP_Post) {
            return;
        }

        $post_lang = get_post_meta($post->ID, '_langforge_language', true);
        if ($this->current_language && $post_lang && $post_lang !== $this->current_language) {
            return;
        }

        if ((int) $wp_query->queried_object_id === (int) $post->ID
            && isset($wp_query->queried_object->ID)
            && (int) $wp_query->queried_object->ID === (int) $post->ID) {
            return;
        }

        $wp_query->queried_object    = $post;
        $wp_query->queried_object_id = (int) $post->ID;
        $wp_query->post              = $post;
        if (!empty($wp_query->posts) && isset($wp_query->posts[0])) {
            $wp_query->posts[0] = $post;
        }
    }

    /**
 * Preload translations for nav menu items when WordPress loads them.
 * Hooks into wp_get_nav_menu_items filter — fires naturally when template
 * renders wp_nav_menu, so no extra query overhead for loading menu items.
 *
 * @since 1.0.0 
 */
    public function preload_menu_translations($items, $menu, $args) {
        if (is_admin() || empty($items)) return $items;

        $post_ids = [];
        foreach ($items as $item) {
            if ($item->type === 'post_type' && $item->object_id) {
                $post_ids[] = (int) $item->object_id;
            }
        }
        if (!empty($post_ids)) {
            LANGFORGE_Post_Translation::instance()->preload_translations($post_ids);
        }
        return $items;
    }

    public function setup_language_cookie() {
        if ($this->should_defer_frontend_to_wpml()) {
            return;
        }
        if (headers_sent()) {
            return;
        }

        // If the current page resolves to the default language via a clean URL
        // (no language prefix in path, no ?lang= param), clear any stale cookie
        // so it cannot override future URL-based detection.
        $active_languages = $this->get_active_languages();
        $lang_param     = isset($_GET['lang']) ? sanitize_key(wp_unslash($_GET['lang'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only language routing from URL param, no data mutation.
        $has_url_signal = ($lang_param !== '' && isset($active_languages[$lang_param]));
        $request_uri    = self::request_uri();
        $path           = trim((string) wp_parse_url($request_uri, PHP_URL_PATH), '/');
        $home_path      = trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
        if ($home_path && strpos($path, $home_path) === 0) {
            $path = trim(substr($path, strlen($home_path)), '/');
        }
        $path_parts   = explode('/', $path);
        $has_url_signal = $has_url_signal || (!empty($path_parts[0]) && isset($active_languages[$path_parts[0]]));

        $incoming = isset($_COOKIE['lf_language']) ? sanitize_key(wp_unslash($_COOKIE['lf_language'])) : '';
        $action   = self::language_cookie_action($incoming, $has_url_signal, (string) $this->current_language, (string) $this->default_language);
        if ($action === 'clear') {
            // Expire it in the past.
            $this->send_language_cookie('', time() - YEAR_IN_SECONDS);
        } elseif ($action === 'set') {
            $this->send_language_cookie($this->current_language, time() + YEAR_IN_SECONDS);
        }
    }

    /**
 * The cleaned request URI of the current request (path and query), or '' when there is none.
 * The one place that reads the raw server value; every caller goes through it.
 */
    public static function request_uri() {
        if (!isset($_SERVER['REQUEST_URI'])) {
            return '';
        }
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by clean_request_uri.
        return self::clean_request_uri(wp_unslash($_SERVER['REQUEST_URI']));
    }

    /**
 * A request address for routing: path and query only, UTF-8 and %xx sequences kept as they came. sanitize_text_field
 * strips `%d0`-style octets and so broke every Cyrillic or encoded address; here only control characters are removed
 * and angle brackets are encoded.
 *
 * @param mixed $raw Usually $_SERVER['REQUEST_URI'] (may still carry slashes added by WordPress).
 * @return string
 */
    public static function clean_request_uri($raw) {
        if (!is_string($raw) || $raw === '') {
            return '';
        }
        $raw   = wp_unslash($raw);
        $raw   = preg_replace('/[\x00-\x1F\x7F]/', '', $raw);
        // A request line is a path: `//de/page` is not "host de". And parse_url is not trusted with raw bytes of 0x80 and up
        // (its answer for them has changed between PHP versions): each such byte becomes %XX plus a mark, the address is read
        // as plain ASCII, and the marked bytes are put back in what came out. The mark is random for each call, and only
        // bytes of 0x80 and up are ever restored, so an address that carries something like it cannot make a `/` or a control byte.
        $raw   = preg_replace('#^[/\\\\]+#', '/', $raw);
        $mark  = '__lf' . bin2hex(random_bytes(8));
        $raw   = str_replace($mark, '', $raw);
        $raw   = preg_replace_callback('/[\x80-\xFF]/', static function ($m) use ($mark) {
            return rawurlencode($m[0]) . $mark;
        }, $raw);
        $parts = wp_parse_url($raw);
        if (!is_array($parts)) {
            return '';
        }
        foreach (['path', 'query'] as $name) {
            if (isset($parts[$name])) {
                $parts[$name] = preg_replace_callback('/%([89A-F][0-9A-F])' . preg_quote($mark, '/') . '/', static function ($m) {
                    return hex2bin($m[1]);
                }, (string) $parts[$name]);
            }
        }
        $out = isset($parts['path']) ? (string) $parts['path'] : '';
        if (isset($parts['query']) && $parts['query'] !== '') {
            $out .= '?' . $parts['query'];
        }
        // Again after the restoring: no control byte, never a leading `//` or `/\` (a path for the browser to take as another
        // host), and a leading backslash is no path of this site.
        $out = preg_replace('/[\x00-\x1F\x7F]/', '', $out);
        $out = preg_replace('#^[/\\\\]+#', '/', $out);
        return str_replace(['<', '>'], ['%3C', '%3E'], $out);
    }

    /**
 * What to do with the language cookie on this response: 'clear', 'set' or 'none'. A cookie is sent only when it changes:
 * a visitor with none gets no `Set-Cookie` on a page of the default language (a cache in front of the site would
 * otherwise refuse to keep every such page), and one whose cookie already holds the language gets no second one.
 *
 * @param string $incoming The cookie the request came with ('' for none).
 * @param bool $has_url_signal The address names a language.
 * @param string $current The language of this request.
 * @param string $default The default language of the site.
 * @return string
 */
    public static function language_cookie_action($incoming, $has_url_signal, $current, $default) {
        if (!$has_url_signal && $current === $default) {
            return $incoming !== '' ? 'clear' : 'none';
        }
        if ($current === '' || $incoming === $current) {
            return 'none';
        }
        return 'set';
    }

    /** One place that sends the cookie: Secure on https, not readable by scripts, not sent along with a request from another site. */
    private function send_language_cookie($value, $expires) {
        setcookie('lf_language', $value, [
            'expires'  => $expires,
            'path'     => COOKIEPATH,
            'domain'   => COOKIE_DOMAIN,
            'secure'   => is_ssl(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
 * Whether the request comes from a known search or preview crawler (by its User-Agent).
 *
 * A crawler is served the address it asked for: the first-visit redirect by the language of the browser is
 * for people. The list is LANGFORGE_Url_Helper::CRAWLER_AGENTS; the site owner adds or removes parts of a
 * User-Agent (lower case) with the filter `langforge_crawler_user_agents`.
 *
 * @return bool
 */
    private function request_is_crawler() {
        $user_agent = sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($user_agent === '') {
            return false;
        }
        $agents = apply_filters('langforge_crawler_user_agents', LANGFORGE_Url_Helper::CRAWLER_AGENTS);
        return LANGFORGE_Url_Helper::is_crawler_user_agent($user_agent, is_array($agents) ? $agents : []);
    }

    /**
 * Detect language from browser Accept-Language header
 * Parses "en-US,en;q=0.9,ru;q=0.8" and matches against active languages
 */
    private function detect_browser_language() {
        $header = sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''));
        if (empty($header)) return null;

        // Parse: "en-US,en;q=0.9,ru;q=0.8,uz;q=0.7"
        $langs = [];
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if (preg_match('/^([a-z]{2,3})(?:-[A-Za-z]{2,4})?(?:;q=([0-9.]+))?$/', $part, $m)) {
                $code = strtolower($m[1]);
                $quality = isset($m[2]) ? (float) $m[2] : 1.0;
                $langs[$code] = $quality;
            }
        }

        // Sort by quality descending
        arsort($langs);

        // Match against active languages
        $active_languages = $this->get_active_languages();
        foreach ($langs as $code => $q) {
            if (isset($active_languages[$code]) && $code !== $this->default_language) {
                return $code;
            }
        }

        return null;
    }
    
    /**
 * Filter single post queries to return correct language version
 */
    public function filter_single_post_by_language($where, $query) {
        global $wpdb;

        if (is_admin() || $query->get('lf_lang_filtered')) {
            return $where;
        }
        if ($this->should_defer_frontend_to_wpml()) {
            return $where;
        }

        // prefer $this->current_language over $_GET['lang']. In the
        // directory URL format (`/ru/works/slug/`) the rewrite rule puts
        // `lang` into query_vars — not into $_GET — so the old branch made
        // every non-parameter-format request fall back to default_language.
        // A /ru/works/{slug-ru}/ request then got WHERE _lf_language='en',
        // found zero posts, 404'd, and redirect_404_to_home bounced the
        // visitor to /ru/. current_language was already correctly resolved
        // by detect_language for every URL format we support.
        $target_lang = $this->current_language ?: $this->default_language;

        // Check if this is a single post/page query by slug
        $post_type = $query->get('post_type');
        $name = $query->get('name');
        $pagename = $query->get('pagename');

        // For pages (pagename query var): what is in the language of the address, or in none.
        if (!empty($pagename)) {
            $where .= $this->single_language_condition([$target_lang]);
            $query->set('lf_lang_filtered', true);
            return $where;
        }

        // For translatable post types (respect user settings, don't force post/page). A post reached
        // by its slug has only `name` in the query (the post type is the default one, `post`): it follows the
        // same rule as a page, and with the languages of the fallback chain added. The chain is empty when
        // the "Use fallback languages" switch is off or the chain of the language is empty, and then a post
        // with no translation is not served under the address of the language, as a page is not (a 404,
        // which the 404 fallback turns into the redirect to the language home).
        $all_types = self::get_translatable_post_types();
        // The default type is assumed only for the main query, the one that serves the address: a query a theme
        // or a plugin makes by name for its own purposes keeps what it asked for.
        $type = !empty($post_type) ? $post_type : ((!empty($name) && $query->is_main_query()) ? 'post' : '');

        if ($type !== '' && in_array($type, $all_types)) {
            if (!empty($name) || !empty($query->get($type))) {
                $languages = array_merge([$target_lang], array_filter(self::get_language_fallbacks($target_lang), 'is_string'));
                $where .= $this->single_language_condition(array_values(array_unique($languages)));
                $query->set('lf_lang_filtered', true);
            }
        }

        return $where;
    }

    /**
 * The condition of the language rule for a single post or page: it is in one of $languages, or it has no
 * language (older content, post types the plugin does not track). One place, for posts and pages.
 *
 * @param string $languages Language codes the address may serve.
 * @return string SQL starting with " AND".
 */
    private function single_language_condition(array $languages) {
        global $wpdb;
        $placeholders = implode(', ', array_fill(0, count($languages), '%s'));
        // The only thing interpolated is a list of %s placeholders, one per language code; the codes are prepared.
        // Language filter using EXISTS (faster than IN subquery).
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders built from the count of the language codes passed as the arguments
        return $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- placeholders built from the count of the language codes passed as the arguments
            " AND (
                EXISTS (SELECT 1 FROM {$wpdb->postmeta} lf_pm WHERE lf_pm.post_id = {$wpdb->posts}.ID AND lf_pm.meta_key = '_langforge_language' AND lf_pm.meta_value IN ({$placeholders}))
                OR NOT EXISTS (SELECT 1 FROM {$wpdb->postmeta} lf_pm2 WHERE lf_pm2.post_id = {$wpdb->posts}.ID AND lf_pm2.meta_key = '_langforge_language')
            )",
            $languages
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    }

    public function filter_locale($locale) {
        if ($this->should_defer_frontend_to_wpml()) {
            return $locale;
        }
        if ($this->current_language
            && isset($this->get_active_languages()[$this->current_language]['locale'])
            && is_string($this->get_active_languages()[$this->current_language]['locale'])
            && $this->get_active_languages()[$this->current_language]['locale'] !== ''
        ) {
            $site_locale = $this->site_locale_for_an_email_to_an_address_with_no_user();
            return $site_locale !== '' ? $site_locale : $this->get_active_languages()[$this->current_language]['locale'];
        }
        return $locale;
    }

    /**
 * The functions of WordPress that write to the staff and, when the address they write to belongs to no
 * user, ask get_locale for the language to switch to: switch_to_locale( get_locale ).
 *
 * @var string
 */
    private const STAFF_EMAIL_FUNCTIONS = [
        'wp_new_user_notification',
        'wp_password_change_notification',
        'wp_notify_moderator',
        'wp_notify_postauthor',
        'wpmu_new_site_admin_notification',
    ];

    /**
 * The language of the site, when it is get_locale of an email to the staff that asks for the locale of the page.
 *
 * filter_staff_user_locale keeps the emails of WordPress to the staff in the language of the site when
 * the address is a user's. When admin_email belongs to no user the core does not look up a user's
 * locale but writes switch_to_locale( get_locale ), and get_locale is the language of the page:
 * the administrator read "new user" or "password changed" in the language of the visitor again. The
 * seam is that one call of get_locale; the name of the function that makes it says it is one of the
 * emails to the staff (STAFF_EMAIL_FUNCTIONS), every other get_locale gets the language of the page.
 * The same conditions as in filter_staff_user_locale: a page in a language other than the site's,
 * known from the start (the switcher of WordPress goes back to it), not WPML. The call stack is looked
 * at last, only on such a page and only as far as 24 frames (get_locale is four frames deep under the hook runner of WordPress).
 *
 * @return string Locale of the default language, or '' when the page's own locale is the answer.
 */
    private function site_locale_for_an_email_to_an_address_with_no_user() {
        if ($this->current_language === $this->default_language || !$this->language_known_from_start()) {
            return '';
        }
        $languages = $this->get_active_languages();
        $site_locale = isset($languages[$this->default_language]['locale']) ? $languages[$this->default_language]['locale'] : '';
        if (!is_string($site_locale) || $site_locale === '') {
            return '';
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- only the name of the function that called get_locale is read; nothing is logged or printed, and get_locale has no argument that says who asks
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 24);
        foreach ($frames as $index => $frame) {
            if (isset($frame['class']) || !isset($frame['function']) || $frame['function'] !== 'get_locale') {
                continue;
            }
            $caller = isset($frames[$index + 1]) ? $frames[$index + 1] : [];
            return !isset($caller['class']) && isset($caller['function']) && in_array($caller['function'], self::STAFF_EMAIL_FUNCTIONS, true)
                ? $site_locale
                : '';
        }
        return '';
    }

    /**
 * The language WordPress writes its notifications to the staff in: the language of the site, not of the page.
 *
 * WordPress switches to the language of the person it writes to (switch_to_user_locale), and for a
 * person who has chosen none that is get_locale: since filter_locale makes it the language of the
 * page, the administrator of the site read "new user", "comment awaiting moderation" and "password
 * changed" in the language of the visitor who caused them. A person who may edit_posts and has no
 * language of their own gets the locale of the default language of Lang Forge for the length of that
 * switch. A customer or subscriber gets what the core gives (the language of the page: a password
 * reset from /es/ is written in Spanish), a person with a language of their own keeps it.
 *
 * The seam is the read of the 'locale' meta in get_user_locale: it has no hook of its own and no
 * hook runs before it. So the meta is answered only when that read happens inside
 * switch_to_user_locale (the call stack says so; it is looked at only on a page in another language
 * than the site's, after every cheaper check): the profile screen, the interface language of wp-admin
 * (determine_locale reads the same meta outside a switch), REST and everything else read the meta
 * as it is stored. Where the language of the page became known after WordPress made its locale switcher
 * (init 1, from a cookie) nothing is changed: the switcher would go back to the language of the site
 * after the email, not to the one of the page. Emails of other plugins that switch no language are
 * not touched either.
 *
 * @param mixed $value null unless another filter has answered.
 * @param int $object_id User ID.
 * @param string $meta_key Meta key.
 * @param bool $single Whether one value is asked for.
 * @return mixed The locale of the default language, or $value.
 */
    public function filter_staff_user_locale($value, $object_id = 0, $meta_key = '', $single = false) {
        if ($value !== null || $meta_key !== 'locale' || !$single || $this->in_staff_locale_lookup) {
            return $value;
        }
        $user_id = (int) $object_id;
        if ($user_id <= 0 || !$this->language_known_from_start() || $this->current_language === $this->default_language
            || $this->should_defer_frontend_to_wpml()) {
            return $value;
        }
        $languages = $this->get_active_languages();
        $site_locale = isset($languages[$this->default_language]['locale']) ? $languages[$this->default_language]['locale'] : '';
        if (!is_string($site_locale) || $site_locale === '' || !$this->is_locale_switched_for_a_user()) {
            return $value;
        }
        $this->in_staff_locale_lookup = true;
        try {
            $chosen = get_user_meta($user_id, 'locale', true);
            $is_staff = ($chosen === '' || $chosen === false || $chosen === null) && user_can($user_id, 'edit_posts');
        } finally {
            $this->in_staff_locale_lookup = false;
        }
        return $is_staff ? $site_locale : $value;
    }

    /** Is the code running inside WordPress's switch_to_user_locale? */
    private function is_locale_switched_for_a_user() {
        if (!function_exists('wp_debug_backtrace_summary')) {
            return false;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- only the names of the callers are read to see whether switch_to_user_locale is running; nothing is logged or printed, and get_user_locale has no filter to use instead
        foreach ((array) wp_debug_backtrace_summary(null, 0, false) as $caller) {
            if ($caller === 'switch_to_user_locale' || substr((string) $caller, -strlen('->switch_to_user_locale')) === '->switch_to_user_locale') {
                return true;
            }
        }
        return false;
    }

    public function add_rewrite_rules() {
        $languages = array_keys($this->get_active_languages());
        $lang_regex = implode('|', $languages);

        $verbose_pages = $this->uses_verbose_page_rules();

        // Add rewrite tag
        add_rewrite_tag('%lang%', '(' . $lang_regex . ')');

        // Language prefix — homepage
        add_rewrite_rule(
            '^(' . $lang_regex . ')/?$',
            'index.php?lang=$matches[1]',
            'top'
        );

        // Language prefix — date-based post permalink: /lang/YYYY/MM/DD/postname/
        add_rewrite_rule(
            '^(' . $lang_regex . ')/([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/([^/]+)/?$',
            'index.php?lang=$matches[1]&year=$matches[2]&monthnum=$matches[3]&day=$matches[4]&name=$matches[5]',
            'top'
        );

        // The next pages of that post (<!--nextpage-->) and its comment pages: /lang/YYYY/MM/DD/postname/2/,
        // /lang/YYYY/MM/DD/postname/comment-page-2/. The pages of a day archive, /lang/YYYY/MM/DD/page/2/, have
        // their own rule in front of these (the language copies of core's date rules).
        add_rewrite_rule(
            '^(' . $lang_regex . ')/([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/([^/]+)/([0-9]+)/?$',
            'index.php?lang=$matches[1]&year=$matches[2]&monthnum=$matches[3]&day=$matches[4]&name=$matches[5]&page=$matches[6]',
            'top'
        );
        add_rewrite_rule(
            '^(' . $lang_regex . ')/([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/([^/]+)/comment-page-([0-9]{1,})/?$',
            'index.php?lang=$matches[1]&year=$matches[2]&monthnum=$matches[3]&day=$matches[4]&name=$matches[5]&cpage=$matches[6]',
            'top'
        );

        // Language prefix — date-based archive: /lang/YYYY/MM/
        add_rewrite_rule(
            '^(' . $lang_regex . ')/([0-9]{4})/([0-9]{1,2})/?$',
            'index.php?lang=$matches[1]&year=$matches[2]&monthnum=$matches[3]',
            'top'
        );

        // Language prefix — category/tag: /lang/category/slug/
        add_rewrite_rule(
            '^(' . $lang_regex . ')/category/(.+?)/?$',
            'index.php?lang=$matches[1]&category_name=$matches[2]',
            'top'
        );

        add_rewrite_rule(
            '^(' . $lang_regex . ')/tag/(.+?)/?$',
            'index.php?lang=$matches[1]&tag=$matches[2]',
            'top'
        );

        // Language prefix — pagination: /lang/page/N/
        add_rewrite_rule(
            '^(' . $lang_regex . ')/page/?([0-9]{1,})/?$',
            'index.php?lang=$matches[1]&paged=$matches[2]',
            'top'
        );

        // Language prefix — pagename with pagination: /lang/pagename/page/N/
        add_rewrite_rule(
            '^(' . $lang_regex . ')/(.+?)/page/?([0-9]{1,})/?$',
            'index.php?lang=$matches[1]&pagename=$matches[2]&paged=$matches[3]',
            'top'
        );

        // explicit CPT rules for /lang/{cpt_slug}/{post_name}/.
        // Must be inserted BEFORE the catch-all below — otherwise the
        // catch-all captures the path as `pagename=cpt_slug/post_name`,
        // the slug lookup fails (CPT rows aren't pages), resolver bails,
        // WP 404s, and redirect_404_to_home bounces to /lang/. Without
        // this loop, /en/works/mt-work-8-en/ was unreachable after
        // disabling "Hide default language in URL". We also cover CPT
        // archives (/lang/works/) and paginated archives (/lang/works/page/2/).
        $public_cpts = get_post_types(['public' => true, '_builtin' => false], 'objects');
        foreach ($public_cpts as $cpt_name => $cpt) {
            if (empty($cpt->publicly_queryable)) continue;
            $cpt_slug = null;
            if (is_array($cpt->rewrite) && !empty($cpt->rewrite['slug'])) {
                $cpt_slug = $cpt->rewrite['slug'];
            }
            if (!$cpt_slug) continue;
            // The slugs the post type answers to, whether each is an alias of the primary one, and the one that
            // carries the front of the permalink structure (/blog/works/item/): see get_cpt_front_slug.
            $rule_slugs = [];
            foreach ($this->get_cpt_rewrite_slugs($cpt_name, $cpt_slug) as $cpt_slug_variant) {
                $rule_slugs[$cpt_slug_variant] = ($cpt_slug_variant !== $cpt_slug);
            }
            $front_slug = $this->get_cpt_front_slug($cpt, $cpt_slug);
            if ($front_slug !== '') {
                $rule_slugs[$front_slug] = false;
            }
            foreach ($rule_slugs as $cpt_slug_variant => $is_alias) {
                $cpt_slug_variant = (string) $cpt_slug_variant;
                $slug_re = preg_quote($cpt_slug_variant, '#');

                // Single: /lang/cpt_slug/post-name/
                add_rewrite_rule(
                    '^(' . $lang_regex . ')/' . $slug_re . '/([^/]+)/?$',
                    'index.php?lang=$matches[1]&post_type=' . $cpt_name . '&name=$matches[2]',
                    'top'
                );

                // Non-prefixed alias: /product/post-name/ when the active
                // product CPT rewrite slug is /products/. WooCommerce's
                // default public examples use /product/, and stale QA links
                // should resolve to product content instead of the language
                // homepage fallback.
                if ($is_alias) {
                    add_rewrite_rule(
                        '^' . $slug_re . '/([^/]+)/?$',
                        'index.php?post_type=' . $cpt_name . '&name=$matches[1]',
                        'top'
                    );
                }

                // Archive + pagination (only if CPT declares has_archive)
                if (!empty($cpt->has_archive)) {
                    add_rewrite_rule(
                        '^(' . $lang_regex . ')/' . $slug_re . '/page/?([0-9]{1,})/?$',
                        'index.php?lang=$matches[1]&post_type=' . $cpt_name . '&paged=$matches[2]',
                        'top'
                    );
                    add_rewrite_rule(
                        '^(' . $lang_regex . ')/' . $slug_re . '/?$',
                        'index.php?lang=$matches[1]&post_type=' . $cpt_name,
                        'top'
                    );
                    if ($is_alias) {
                        add_rewrite_rule(
                            '^' . $slug_re . '/page/?([0-9]{1,})/?$',
                            'index.php?post_type=' . $cpt_name . '&paged=$matches[1]',
                            'top'
                        );
                        add_rewrite_rule(
                            '^' . $slug_re . '/?$',
                            'index.php?post_type=' . $cpt_name,
                            'top'
                        );
                    }
                }

                // The next pages of an entry (<!--nextpage-->) and its comment pages (the reviews of a product):
                // /lang/cpt_slug/post-name/2/, /lang/cpt_slug/post-name/comment-page-2/. After the archive's
                // /page/2/ above: "page" would be read as the name of an entry.
                add_rewrite_rule(
                    '^(' . $lang_regex . ')/' . $slug_re . '/([^/]+)/([0-9]+)/?$',
                    'index.php?lang=$matches[1]&post_type=' . $cpt_name . '&name=$matches[2]&page=$matches[3]',
                    'top'
                );
                add_rewrite_rule(
                    '^(' . $lang_regex . ')/' . $slug_re . '/([^/]+)/comment-page-([0-9]{1,})/?$',
                    'index.php?lang=$matches[1]&post_type=' . $cpt_name . '&name=$matches[2]&cpage=$matches[3]',
                    'top'
                );
            }
        }

        // Without verbose page rules the generic rule below takes every address, so the endpoint
        // rules (add_page_endpoint_rules) have to be in front of it.
        if (!$verbose_pages) {
            $this->add_page_endpoint_rules($lang_regex);
            $this->add_page_number_rules($lang_regex, false);
        }

        // Language prefix — generic pagename (catch-all). WP's verbose
        // page rules silently skip this rule if $matches[2] isn't a page
        // slug (get_page_by_path returns null), so the next rule below
        // takes over for built-in posts.
        add_rewrite_rule(
            '^(' . $lang_regex . ')/(.+?)/?$',
            'index.php?lang=$matches[1]&pagename=$matches[2]',
            'top'
        );

        // follow-up (2026-04-23, Sergei's retest): built-in post
        // rescue. The pagename catch-all above uses `pagename=$matches[N]`
        // which WP rewrite treats as a verbose page rule — when the slug
        // isn't a page, WP silently skips the rule and keeps trying the
        // NEXT rule down the list. Without this fallback /en/mt-post-9-en/
        // fell through to WP's default `[^/]+/([^/]+)/?$` attachment rule
        // (2-segment → attachment=slug), which can't find an attachment
        // by that slug, 404s, and redirect_404_to_home bounces to /en/.
        // This rule uses `name=$matches[2]` (not `pagename=`), so it
        // isn't subject to the verbose skip — it fires exactly when
        // pagename already failed. Single-segment slugs only (`[^/]+`);
        // hierarchical /parent/child/ stays with the pagename rule.
        add_rewrite_rule(
            '^(' . $lang_regex . ')/([^/]+)/?$',
            'index.php?lang=$matches[1]&name=$matches[2]',
            'top'
        );

        // The endpoint rules, see add_page_endpoint_rules: after the generic page rule where
        // WordPress skips a "pagename=" rule for a page that does not exist (verbose page rules,
        // see above), before it everywhere else.
        if ($verbose_pages) {
            $this->add_page_number_rules($lang_regex, true);
            $this->add_page_endpoint_rules($lang_regex);
        }
    }

    /**
 * The next pages of a page or a post under a language folder (<!--nextpage-->) and their comment pages:
 * /es/<page>/2/, /es/<parent>/<child>/2/, /es/<post>/2/, /es/<page or post>/comment-page-2/.
 *
 * Core builds them without the folder, `(.?.+?)(?:/([0-9]+))?/?$` => `pagename=$matches[1]&page=$matches[2]` and
 * `([^/]+)(?:/([0-9]+))?/?$` => `name=$matches[1]&page=$matches[2]`; under a folder "es" is the first segment
 * of the path ("es/hello-world" is no page, with /%category%/%postname%/ "es" is a category), so the address
 * was read as pagename "hello-world/2" or fell through to a 404, and redirect_404_to_home sent the visitor
 * to /es/. The same rules with the folder in front, the page before the post as in core.
 *
 * Where the rules go, as for the endpoints (add_page_endpoint_rules): after the generic page rule and the
 * post rule where WordPress skips a "pagename=" rule for a page that does not exist (verbose page rules): a
 * real page whose path ends in a number (/es/year/2024/) keeps winning, and the endpoint rules stay the last
 * ones (/es/my-account/orders/2/ is no page "my-account/orders", WordPress drops the rule and the endpoint
 * rule takes it). With any other structure the generic rule takes every address, so the page rules stand in
 * front of it (core's own page rules do the same without the folder), behind the endpoint rules, which have
 * to win there; a post has no address under such a structure but its dated one (add_rewrite_rules), so no
 * post rules.
 *
 * @param string $lang_regex Active language codes joined by |.
 * @param bool $with_posts Add the rules for a post under /es/<post>/ too (the post rule of add_rewrite_rules is there).
 */
    private function add_page_number_rules($lang_regex, $with_posts) {
        $folder = '^(' . $lang_regex . ')/';
        add_rewrite_rule(
            $folder . '(.+?)/([0-9]+)/?$',
            'index.php?lang=$matches[1]&pagename=$matches[2]&page=$matches[3]',
            'top'
        );
        add_rewrite_rule(
            $folder . '(.+?)/comment-page-([0-9]{1,})/?$',
            'index.php?lang=$matches[1]&pagename=$matches[2]&cpage=$matches[3]',
            'top'
        );
        if (!$with_posts) {
            return;
        }
        add_rewrite_rule(
            $folder . '([^/]+)/([0-9]+)/?$',
            'index.php?lang=$matches[1]&name=$matches[2]&page=$matches[3]',
            'top'
        );
        add_rewrite_rule(
            $folder . '([^/]+)/comment-page-([0-9]{1,})/?$',
            'index.php?lang=$matches[1]&name=$matches[2]&cpage=$matches[3]',
            'top'
        );
    }

    /**
 * Page endpoints under a translated page (WooCommerce "Order received", "Orders", "Edit address",
 * ...; any add_rewrite_endpoint(..., EP_PAGES)).
 *
 * Core builds the rule for them from the page structure,
 * `(.?.+?)/orders(/(.*))?/?$` => `pagename=$matches[1]&orders=$matches[3]`,
 * and there the language folder is the first segment of the page path
 * ("es/my-account"): that is no page, WordPress drops the match, nothing
 * else matches, the request is a 404 and redirect_404_to_home sent the
 * visitor to /es/ (the thank-you page after a classic checkout on /es/).
 * The same rule with the language folder in front of it. The endpoint's value is group 4.
 *
 * Where the rule goes: WP::parse_request skips a "pagename=" rule whose page does not exist
 * only when the structure starts with %postname%, %category%, %tag% or %author%
 * (WP_Rewrite::$use_verbose_page_rules). Then the rules come after the generic page rule on
 * purpose: a real page whose path ends in the endpoint's name keeps winning, only addresses
 * that had no match before get one. With any other structure (/%year%/%monthnum%/%postname%/,
 * numeric ones) the generic page rule takes every address, page or not, so the endpoint
 * rules have to stand before it (core's own page rules do the same without the folder).
 *
 * @param string $lang_regex Active language codes joined by |.
 */
    private function add_page_endpoint_rules($lang_regex) {
        foreach ($this->get_page_endpoints() as $name => $query_var) {
            add_rewrite_rule(
                '^(' . $lang_regex . ')/(.+?)/' . $name . '(/(.*))?/?$',
                'index.php?lang=$matches[1]&pagename=$matches[2]&' . $query_var . '=$matches[4]',
                'top'
            );
        }
    }

    /**
 * Feeds under a language folder: /es/feed/, /es/<post>/feed/, /es/<page>/feed/, /es/category/<x>/feed/, ...
 *
 * Core (and plugins, for their own post types and taxonomies) build the feed rules without a language
 * folder: feed/(feed|rdf|rss|rss2|atom)/?$, category/(.+?)/feed/(...)/?$, ([^/]+)/feed/(...)/?$. Under a
 * folder the request met no rule of ours (only pages, posts and archives have one), fell to the last
 * attachment rule of core, [^/]+/([^/]+)/(feed|...)/?$ ("es" is the first segment, the post slug the
 * attachment), and WordPress sent it (301) to a feed without the folder: /es/hello-world/feed/ to the
 * wrong feed, /es/feed/ was a 404, /es/category/x/feed/ an HTML archive. Every rule of the final rules
 * array whose query names a feed type now gets a copy with the language folder in front
 * (^(en|es|de)/ and lang=$matches[1]; the groups of the rule move one place up), in core's own order, ahead
 * of everything else: the generic page rule below would take them as pages otherwise. The feed then
 * is the one of the folder's language, the post query filter of this plugin reads the language from the
 * request. Feeds without a folder, and everything that is not a feed, are not touched.
 *
 * @param mixed $rules WP_Rewrite rules (regex => query).
 * @return mixed
 */
    public function add_language_feed_rules($rules) {
        if (!is_array($rules) || !$rules || get_option('langforge_url_format', 'directory') !== 'directory') {
            return $rules;
        }
        $languages = array_keys($this->get_active_languages());
        if (!$languages) {
            return $rules;
        }
        $group   = '(' . implode('|', $languages) . ')';
        $allowed = null;
        $copies  = [];
        foreach ($rules as $regex => $query) {
            if (!is_string($regex) || !is_string($query) || strpos($query, 'index.php?') !== 0) {
                continue;
            }
            if (!preg_match('/[?&]feed=\$matches\[[0-9]+\]/', $query)) {
                if ($allowed === null) {
                    $allowed = $this->language_archive_query_vars();
                }
                if (!$this->is_archive_rule_query($query, $allowed)) {
                    continue;
                }
            }
            $copy = $this->language_rule_copy($regex, $query, $group);
            if ($copy === null || isset($rules[$copy[0]])) {
                continue; // the plugin has this rule already (the category, the tag, the month): keep it where it is
            }
            $copies[$copy[0]] = $copy[1];
        }
        return $copies ? $copies + $rules : $rules;
    }

    /**
 * The same rule with the language folder in front: ^(en|es|de)/<the regex>, lang=$matches[1] first in the
 * query, every group of the rule one place up.
 *
 * @param string $regex The key of a rule.
 * @param string $query Its query, "index.php?name=$matches[1]".
 * @param string $group The folder group, "(en|es|de)".
 * @return array{0:string,1:string}|null Key and query of the copy; null for a rule that has the folder already.
 */
    private function language_rule_copy($regex, $query, $group) {
        $body = ltrim($regex, '^');
        if ($body === '' || strpos($body, $group) === 0 || strpos($regex, '^' . $group) === 0) {
            return null;
        }
        if ($this->regex_has_top_level_alternative($body)) {
            $body = '(?:' . $body . ')';
        }
        $query = preg_replace_callback('/\$matches\[([0-9]+)\]/', static function ($m) {
            return '$matches[' . ((int) $m[1] + 1) . ']';
        }, ltrim(substr($query, strlen('index.php?')), '&'));
        return ['^' . $group . '/' . $body, 'index.php?lang=$matches[1]&' . $query];
    }

    /**
 * Posts under a language folder with any permalink structure: /es/<post>/, /es/2026/10/<post>/, /es/archives/133,
 * /es/blog/<post>/, /es/<author>/<post>/, /es/<post>.html, with their next pages, comment pages, attachments,
 * embed and trackback.
 *
 * Until now there were rules for a post under /%postname%/ and under the date structure of /%year%/%monthnum%/%day%/
 * only; with "Month and name", "Numeric" (two of the five presets of WordPress), /blog/%postname%/ and the like the
 * address met the generic page rule of the folder (pagename=2026/10/hello, taken as it is, since with these
 * structures WordPress does not skip a page that does not exist), no page was found, and redirect_404_to_home
 * sent the visitor to /es/ before core could guess a post. Core's own rules do not know the folder: "es" is the
 * first segment of what they read. Every rule of the final rules array that names a post (name, p, attachment,
 * alone or with the date, the category or the author of the structure; not the feeds, those are copied by
 * add_language_feed_rules on its own) now gets a copy with the folder in front, in core's order. A rule that
 * has the same regex already (the dated post rules of add_rewrite_rules) is left where it is, no copy is added.
 *
 * Where the copies go, as in core: with a structure that starts with a date or a number the post rules stand in
 * front of the page rules (the generic page rule takes every address, and so would the rule for the number after
 * a post: /es/2026/10/hello/2/), in front of the number and endpoint rules of pages, which stand there for the same
 * reason (add_page_number_rules); with %postname%, %category%, %tag% and %author% (verbose page rules, WordPress
 * skips a "pagename=" rule whose page does not exist) behind the pages and their endpoints (a page that exists is
 * no post: /es/my-account/orders/ with /%category%/%postname%/ is the page and its endpoint). The lenient rules of
 * add_rewrite_rules for a single segment (the name, its next pages and comment pages) go behind the copies
 * then: they would take /es/hello.html as the name "hello.html", and /es/blog/12345/ as the next page of "blog".
 *
 * Filter on rewrite_rules_array, in front of add_language_feed_rules (priority 98): the feed and archive
 * copies of that one go to the top of the array and must not be in the way of what is put here.
 *
 * @param mixed $rules WP_Rewrite rules (regex => query).
 * @return mixed
 */
    public function add_language_post_rules($rules) {
        if (!is_array($rules) || !$rules || get_option('langforge_url_format', 'directory') !== 'directory') {
            return $rules;
        }
        $languages = array_keys($this->get_active_languages());
        if (!$languages) {
            return $rules;
        }
        $group    = '(' . implode('|', $languages) . ')';
        $prefix   = '^' . $group . '/';
        $original = $rules;
        $allowed  = $this->language_post_query_vars();
        $wanted   = [];
        foreach ($rules as $regex => $query) {
            if (!is_string($regex) || !is_string($query) || strpos($query, 'index.php?') !== 0 || !$this->is_post_rule_query($query, $allowed)) {
                continue;
            }
            $copy = $this->language_rule_copy($regex, $query, $group);
            if ($copy !== null) {
                $wanted[$copy[0]] = $copy[1];
            }
        }
        if (!array_diff_key($wanted, $rules)) {
            return $original; // all of them are there: a second run (or a rules array that went through here already)
        }
        $lenient = [];
        if ($this->uses_verbose_page_rules()) {
            foreach ([$prefix . '([^/]+)/?$', $prefix . '([^/]+)/([0-9]+)/?$', $prefix . '([^/]+)/comment-page-([0-9]{1,})/?$'] as $key) {
                if (isset($rules[$key])) {
                    $lenient[$key] = $rules[$key];
                    unset($rules[$key]);
                }
            }
        }
        $at = $this->post_rules_position(array_keys($rules), $prefix);
        if ($at === null) {
            return $original;
        }
        // A rule that has the same regex stays where it is: the ones of the plugin (the dated post of add_rewrite_rules)
        // stand in front of the copies, behind them there was never one (measured on every structure of the tests).
        $copies = array_diff_key($wanted, $rules);
        return array_slice($rules, 0, $at, true) + $copies + array_diff_key($lenient, $copies) + array_slice($rules, $at, null, true);
    }

    /**
 * Where the language copies of the rules for a post go: the index in the rules array they are put in front of.
 * See add_language_post_rules.
 *
 * @param array<int,string|int> $keys The keys of the rules array (without the lenient rules of the plugin).
 * @param string $prefix The start of the plugin's rules, "^(en|es|de)/".
 * @return int|null Null when the rules of the plugin are not there (something took them away): nothing is added then.
 */
    private function post_rules_position(array $keys, $prefix) {
        if ($this->uses_verbose_page_rules()) {
            // Behind the last rule of the plugin: the pages and their endpoints come before.
            $last = false;
            foreach ($keys as $i => $key) {
                if (is_string($key) && strpos($key, $prefix) === 0) {
                    $last = $i;
                }
            }
            return $last === false ? null : (int) $last + 1;
        }
        $before = [$prefix . '(.+?)/?$', $prefix . '(.+?)/([0-9]+)/?$', $prefix . '(.+?)/comment-page-([0-9]{1,})/?$'];
        foreach ($this->get_page_endpoints() as $name => $query_var) {
            $before[] = $prefix . '(.+?)/' . $name . '(/(.*))?/?$';
        }
        foreach ($keys as $i => $key) {
            if (in_array($key, $before, true)) {
                return (int) $i;
            }
        }
        return null;
    }

    /**
 * The query variables a rule for a post may carry: those of the post itself, of the date, category, tag and author
 * of a permalink structure, and the ones the paging, embed and trackback of a post add. No "feed" (a feed rule is
 * copied by add_language_feed_rules), no "pagename", no "post_type" (the post types have their own rules).
 *
 * @return string
 */
    private function language_post_query_vars() {
        $vars = array_diff($this->language_archive_query_vars(), ['s']);
        return array_merge($vars, ['name', 'p', 'page', 'cpage', 'paged', 'attachment', 'attachment_id', 'hour', 'minute', 'second', 'tb', 'embed']);
    }

    /**
 * Is the query of a rewrite rule one for a post or an attachment: only the variables of a post and its structure
 * (language_post_query_vars), and the name or the ID of the post, or the name of the attachment, among them.
 *
 * @param string $query The rule's query, "index.php?year=$matches[1]&name=$matches[2]".
 * @param string $allowed Names of the variables a post rule may carry.
 * @return bool
 */
    private function is_post_rule_query($query, array $allowed) {
        $names = [];
        foreach (explode('&', ltrim(substr($query, strlen('index.php?')), '&')) as $pair) {
            $name = strstr($pair, '=', true);
            if ($name === false || $name === '') {
                return false;
            }
            $names[] = $name;
        }
        return array_intersect($names, ['name', 'p', 'attachment', 'attachment_id']) && !array_diff($names, $allowed);
    }

    /**
 * The query variables an archive rule may carry: those of core's archives and the ones of the taxonomies
 * the site registers (a shop's product categories and tags, a portfolio's genres).
 *
 * @return string
 */
    private function language_archive_query_vars() {
        $vars = ['category_name', 'tag', 'author_name', 's', 'year', 'monthnum', 'day'];
        if (function_exists('get_taxonomies')) {
            foreach ((array) get_taxonomies(['_builtin' => false], 'objects') as $taxonomy) {
                if (is_object($taxonomy) && !empty($taxonomy->query_var) && is_string($taxonomy->query_var)) {
                    $vars[] = $taxonomy->query_var;
                }
            }
        }
        return $vars;
    }

    /**
 * Is the query of a rewrite rule an archive: only the variables of archives (and "paged"), at least one
 * of them besides "paged"? Pages, posts, attachments, embeds, post type rules, comment pages and rules
 * with a variable nobody here knows are not.
 *
 * @param string $query The rule's query, "index.php?category_name=$matches[1]&paged=$matches[2]".
 * @param string $allowed Names of the variables of archives.
 * @return bool
 */
    private function is_archive_rule_query($query, array $allowed) {
        $names = [];
        foreach (explode('&', ltrim(substr($query, strlen('index.php?')), '&')) as $pair) {
            $name = strstr($pair, '=', true);
            if ($name === false || $name === '') {
                return false;
            }
            $names[] = $name;
        }
        $content = array_diff($names, ['paged']);
        return $content && !array_diff($content, $allowed);
    }

    /** Whether a rewrite regex has a "|" outside every group and character class ("a|b" without brackets). */
    private function regex_has_top_level_alternative($regex) {
        $depth = 0;
        $class = false;
        $len   = strlen($regex);
        for ($i = 0; $i < $len; $i++) {
            $c = $regex[$i];
            if ($c === '\\') {
                $i++;
            } elseif ($class) {
                $class = $c !== ']';
            } elseif ($c === '[') {
                $class = true;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === '|' && $depth === 0) {
                return true;
            }
        }
        return false;
    }

    /**
 * Whether WordPress skips "pagename=" rules for pages that do not exist (WP_Rewrite::$use_verbose_page_rules,
 * true unless the permalink structure starts with something other than %postname%, %category%, %tag%, %author%).
 */
    private function uses_verbose_page_rules() {
        global $wp_rewrite;
        return !is_object($wp_rewrite) || !isset($wp_rewrite->use_verbose_page_rules) || (bool) $wp_rewrite->use_verbose_page_rules;
    }

    /**
 * Forget the page endpoints seen so far (the next request collects them again). Called when the list of
 * active plugins or the permalink structure changes: a point of a plugin that is gone keeps its rule only
 * until then (its query variable is not registered any more, WordPress ignores it and opens the page).
 * The set is emptied, not deleted: an option that is not there is read from the database on every request
 * (it is in neither alloptions nor, without a persistent object cache, anywhere else), an empty autoloaded
 * one is not. update_option of an option that is gone adds it; of one that is empty already writes nothing.
 */
    public function reset_page_endpoints_seen() {
        update_option(self::PAGE_ENDPOINTS_SEEN_OPTION, [], true);
    }

    /**
 * Forget the stored rewrite signature, so that the next request builds the rules again. Called when the
 * permalink structure changes: the rules for the next page of a post or page (/es/<post>/2/) stand before
 * or after the generic page rule depending on it (use_verbose_page_rules), and the signature of a site
 * without page endpoints does not tell the structure. The request that saves the structure has run init
 * already, its rules were added for the old one.
 */
    public function forget_rewrite_signature() {
        delete_option('langforge_rewrite_signature');
    }

    /**
 * The endpoints that can follow a page address (add_rewrite_endpoint with EP_PAGES), as
 * name => query variable, sorted by name: the ones this request registered together with the ones
 * earlier requests saw (get_seen_page_endpoints). The rules and the signature are built from this
 * set, so a point that another plugin registers on some requests only (the storefront, the admin,
 * a logged-in user) neither costs a flush on every other request nor loses its rule, and the order
 * the points were registered in does not change anything.
 *
 * @return array<string,string>
 */
    private function get_page_endpoints() {
        $known = $this->get_current_page_endpoints() + $this->get_seen_page_endpoints();
        ksort($known, SORT_STRING);
        return $known;
    }

    /**
 * Whether a name or a query variable can be put into a rule as it is. Only plain words: a name with a
 * slash, an ampersand or a dollar sign would change the shape of the rule it is put into (core's own
 * `wc/file/transient` is such a name and is not meant for pages).
 *
 * @param mixed $word
 */
    private function is_plain_endpoint_word($word) {
        return is_string($word) && preg_match('/^[A-Za-z0-9_-]+$/', $word);
    }

    /**
 * The endpoints registered in this request that can follow a page address, as name => query
 * variable. An endpoint without a query variable (core's `embed`) has nothing to hand over.
 *
 * @return array<string,string>
 */
    private function get_current_page_endpoints() {
        global $wp_rewrite;
        $found = [];
        if (!is_object($wp_rewrite) || empty($wp_rewrite->endpoints) || !is_array($wp_rewrite->endpoints)) {
            return $found;
        }
        $pages = defined('EP_PAGES') ? EP_PAGES : 4096;
        foreach ($wp_rewrite->endpoints as $endpoint) {
            if (!is_array($endpoint) || !isset($endpoint[0], $endpoint[1], $endpoint[2])) {
                continue;
            }
            if (!((int) $endpoint[0] & $pages) || !$this->is_plain_endpoint_word($endpoint[1]) || !$this->is_plain_endpoint_word($endpoint[2])) {
                continue;
            }
            $found[$endpoint[1]] = $endpoint[2];
        }
        return $found;
    }

    /**
 * The endpoints earlier requests registered (option, autoloaded: it is read on every request),
 * name => query variable. What is stored is checked again like the live registrations: it ends up
 * in rewrite rules.
 *
 * @return array<string,string>
 */
    private function get_seen_page_endpoints() {
        $stored = get_option(self::PAGE_ENDPOINTS_SEEN_OPTION, []);
        $seen   = [];
        if (!is_array($stored)) {
            return $seen;
        }
        foreach ($stored as $name => $query_var) {
            $name = (string) $name;
            if ($this->is_plain_endpoint_word($name) && $this->is_plain_endpoint_word($query_var)) {
                $seen[$name] = $query_var;
            }
        }
        return $seen;
    }

    /**
 * Put the endpoints of this request that no earlier request had (or whose query variable is another one)
 * into the seen set. Only growth is written: a request without a point removes nothing, so the rules and
 * the signature stay the same for it.
 *
 * The option always exists once this has run: a site without page endpoints (most of them: no WooCommerce)
 * gets the empty set stored once, autoloaded. A missing option is not in alloptions and, without a persistent
 * object cache, is read from the database on every request (the "notoptions" cache lives one request).
 * add_option writes nothing when the option is there, so later requests only read it from alloptions.
 */
    private function remember_page_endpoints() {
        $stored = get_option(self::PAGE_ENDPOINTS_SEEN_OPTION, false);
        $seen   = $this->get_seen_page_endpoints();
        foreach ($this->get_current_page_endpoints() as $name => $query_var) {
            if (!isset($seen[$name]) || $seen[$name] !== $query_var) {
                update_option(self::PAGE_ENDPOINTS_SEEN_OPTION, $this->get_page_endpoints(), true);
                return;
            }
        }
        if (false === $stored) {
            add_option(self::PAGE_ENDPOINTS_SEEN_OPTION, [], '', true);
        }
    }

    /**
 * The slug of a post type with the front of the permalink structure before it ("blog/works"), '' when it has
 * none. WordPress puts the front (what stands in the structure before its first tag: /blog/, /archives/) before
 * the slug of a post type registered with "with_front", which is the default: with /blog/%postname%/ the entry
 * is at /blog/works/item/, and the rules of this plugin knew "works" only.
 *
 * @param object $cpt The post type object.
 * @param string $slug Its rewrite slug.
 * @return string
 */
    private function get_cpt_front_slug($cpt, $slug) {
        global $wp_rewrite;
        if (!is_object($wp_rewrite) || empty($wp_rewrite->front) || !is_string($wp_rewrite->front)) {
            return '';
        }
        $rewrite = is_object($cpt) && isset($cpt->rewrite) && is_array($cpt->rewrite) ? $cpt->rewrite : [];
        if (array_key_exists('with_front', $rewrite) && !$rewrite['with_front']) {
            return '';
        }
        $front = trim($wp_rewrite->front, '/');
        if (strpos($front, 'index.php') === 0) {
            $front = trim(substr($front, strlen('index.php')), '/'); // the index of a site without rewrite support is no part of a rule
        }
        $slug = trim((string) $slug, '/');
        if ($front === '' || $slug === '' || strpos($slug, $front . '/') === 0) {
            return '';
        }
        return $front . '/' . $slug;
    }

    /**
 * CPT rewrite slugs LangForge should understand for language-prefixed
 * routes. The product post type gets a narrow WooCommerce-compatible
 * alias because many sites and docs use /product/{slug}/ while some QA
 * fixtures register the product CPT at /products/{slug}/.
 */
    private function get_cpt_rewrite_slugs($cpt_name, $primary_slug) {
        $slugs = [trim((string) $primary_slug, '/')];

        if ($cpt_name === 'product') {
            $woocommerce_permalinks = get_option('woocommerce_permalinks', []);
            if (is_array($woocommerce_permalinks) && !empty($woocommerce_permalinks['product_base'])) {
                $slugs[] = trim((string) $woocommerce_permalinks['product_base'], '/');
            }
            $slugs[] = 'product';
        }

        return array_values(array_filter(array_unique($slugs)));
    }

    /**
 * Refresh rewrite rules when the registered language/CPT shape changes.
 *
 * QA sites frequently gain new public CPTs after LangForge was already
 * activated (WooCommerce products, LearnDash courses, etc.). Without a
 * follow-up flush, WordPress keeps an old rewrite_rules snapshot that
 * doesn't know about the new routes, so translated CPT URLs fall
 * through as pagename requests and bounce to the language home page.
 */
    public function maybe_refresh_rewrite_rules() {
        if (get_option('langforge_url_format', 'directory') !== 'directory') {
            return;
        }

        $this->remember_page_endpoints();
        $signature = $this->build_rewrite_signature();
        $stored    = get_option('langforge_rewrite_signature', '');
        if ($stored === $signature && !$this->rewrite_rules_missing_expected_entries()) {
            return;
        }

        update_option('langforge_rewrite_signature', $signature, false);
        flush_rewrite_rules(false);
    }

    private function build_rewrite_signature() {
        $slugs = [];
        $public_types = get_post_types(['public' => true], 'objects');
        foreach ($public_types as $type => $obj) {
            if (empty($obj->publicly_queryable) || empty($obj->rewrite) || !is_array($obj->rewrite)) {
                continue;
            }
            $slug = $obj->rewrite['slug'] ?? '';
            if ($slug === '') {
                continue;
            }
            $slugs[$type] = $this->get_cpt_rewrite_slugs($type, $slug);
        }

        $shape = [
            'version'      => defined('LANGFORGE_VERSION') ? LANGFORGE_VERSION : 'dev',
            'url_format'   => get_option('langforge_url_format', 'directory'),
            'hide_default' => (bool) get_option('langforge_hide_default_language', false),
            'languages'    => array_keys($this->get_active_languages()),
            'post_types'   => $slugs,
        ];
        // The endpoints that get a language-prefixed rule (the ones seen on any request, see
        // get_page_endpoints): a site that updates the plugin (or gains an endpoint) flushes its
        // stored rules once, a site without any does not. Whether the rules stand before or after the
        // generic page rule depends on the permalink structure, so a change of it flushes them too.
        $endpoints = $this->get_page_endpoints();
        if ($endpoints) {
            $shape['page_endpoints'] = $endpoints;
            $shape['verbose_pages']  = $this->uses_verbose_page_rules();
        }

        return md5(wp_json_encode($shape));
    }

    private function rewrite_rules_missing_expected_entries() {
        $rules = get_option('rewrite_rules', []);
        if (!is_array($rules) || empty($rules)) {
            return true;
        }

        $languages = array_keys($this->get_active_languages());
        if (empty($languages)) {
            return false;
        }

        $lang_regex = implode('|', $languages);
        $expected = [
            '^(' . $lang_regex . ')/?$',
            '^(' . $lang_regex . ')/([^/]+)/?$',
            '^(' . $lang_regex . ')/(.+?)/?$',
        ];

        $public_cpts = get_post_types(['public' => true, '_builtin' => false], 'objects');
        foreach ($public_cpts as $cpt_name => $cpt) {
            if (empty($cpt->publicly_queryable) || empty($cpt->rewrite) || !is_array($cpt->rewrite)) {
                continue;
            }
            $slug = $cpt->rewrite['slug'] ?? '';
            if ($slug === '') {
                continue;
            }
            foreach ($this->get_cpt_rewrite_slugs($cpt_name, $slug) as $slug_variant) {
                $slug_re = preg_quote($slug_variant, '#');
                $expected[] = '^(' . $lang_regex . ')/' . $slug_re . '/([^/]+)/?$';
                if ($slug_variant !== $slug) {
                    $expected[] = '^' . $slug_re . '/([^/]+)/?$';
                }
                if (!empty($cpt->has_archive)) {
                    $expected[] = '^(' . $lang_regex . ')/' . $slug_re . '/?$';
                    if ($slug_variant !== $slug) {
                        $expected[] = '^' . $slug_re . '/?$';
                    }
                }
            }
        }

        foreach ($expected as $regex) {
            if (!isset($rules[$regex])) {
                return true;
            }
        }

        return false;
    }
    
    public function add_query_vars($vars) {
        $vars[] = 'lang';
        return $vars;
    }
    
    /**
 * Resolve /en/ (language-prefixed root) to the translated front page.
 *
 * WordPress rewrite for /en/ sets only ?lang=en — no page_id or pagename.
 * WP then falls back to the blog listing. This hook detects that case and
 * converts the query into a front page query for the translated page.
 */
    public function resolve_translated_front_page($query) {
        if (is_admin() || !$query->is_main_query()) {
            return;
        }
        if ($this->should_defer_frontend_to_wpml()) {
            return;
        }

        // If resolve_translated_singular already converted this query
        // into the posts archive, don't overwrite it with the front page.
        if (!empty($query->is_posts_page) || !empty($query->is_home)) {
            return;
        }

        // Only the root of the language is its front page. A feed (/es/feed/, /es/category/news/feed/), an
        // archive (category, tag, author, date, post type, taxonomy), a search, an attachment or a request WordPress
        // found nothing for carries more than the language: it goes its own way (a feed was one item, the front
        // page; an archive and a search were a "page" without a post: empty for the visitor and the search engine).
        if (!$this->is_language_root_query($query)) {
            return;
        }

        $front_page_id = (int) get_option('page_on_front');
        if (!$front_page_id || get_option('show_on_front') !== 'page') {
            return;
        }

        $current_lang = $this->get_current_language();
        if ($current_lang === $this->default_language) {
            return;
        }

        // Detect: only 'lang' is set, nothing else (homepage for that language)
        $pagename = $query->get('pagename');
        $name = $query->get('name');
        $p = $query->get('p');
        $page_id = $query->get('page_id');

        if ($pagename || $name || $p || $page_id) {
            return; // Not a bare language root
        }

        // Find translation of front page (published only: a draft would 404 for visitors;
        // an editor previewing the draft is the one exception, "/de/?preview=true")
        $translation_id = LANGFORGE_Post_Translation::instance()->get_previewable_translation($front_page_id, $current_lang);
        $target_id = $translation_id ?: $front_page_id;

        // Convert to a page query
        $query->set('page_id', $target_id);
        $query->set('post_type', 'page');
        $query->is_page = true;
        $query->is_singular = true;
        $query->is_home = false;
        $query->is_archive = false;
    }

    /**
 * Is the main query the root of a language folder (/es/) or one of its pages (/es/page/2/, ?preview=true)?
 *
 * The query WordPress builds for the root carries the language and nothing else ("lang", plus "paged" /
 * "page" / "cpage" / "preview" the way core's own front page test allows them). Everything that names
 * something more is not the root: a feed, a search, a category / tag / author / date / post type / taxonomy
 * archive, an attachment, an embed, a request that matched no rule ("error" = 404). The flags WP_Query sets
 * from the request say the same and are the fallback where the query has no request array.
 *
 * @param object $query The main WP_Query (at pre_get_posts).
 * @return bool
 */
    private function is_language_root_query($query) {
        foreach (['is_feed', 'is_comment_feed', 'is_search', 'is_archive', 'is_category', 'is_tag', 'is_tax', 'is_author',
                  'is_date', 'is_post_type_archive', 'is_attachment', 'is_embed', 'is_404', 'is_robots', 'is_favicon',
                  'is_sitemap', 'is_sitemap_stylesheet', 'is_trackback'] as $flag) {
            if (!empty($query->$flag)) {
                return false;
            }
        }
        if ($query->get('feed')) {
            return false;
        }

        $request = isset($query->query) && is_array($query->query) ? $query->query : [];
        foreach ($request as $name => $value) {
            if (in_array($name, ['lang', 'paged', 'page', 'cpage', 'preview'], true)) {
                continue;
            }
            // A rule can leave a variable empty (core ignores an empty "pagename" for the same reason).
            if ($value === '' || $value === null || $value === []) {
                continue;
            }
            return false;
        }
        return true;
    }

    /**
 * Prevent WP canonical redirect from stripping language prefix on front page .
 *
 * When /en/ resolves to translated front page, WP redirect_canonical tries to
 * redirect to the "canonical" URL (site root without /en/). We must block this.
 */
    public function prevent_language_root_redirect($redirect_url, $requested_url) {
        if ($this->should_defer_frontend_to_wpml()) {
            return $redirect_url;
        }
        $current_lang = $this->get_current_language();
        if ($current_lang && $current_lang !== $this->default_language) {
            $url_format = get_option('langforge_url_format', 'directory');

            // For host-based modes, never redirect away from the language host
            if ($url_format === 'subdomain' || $url_format === 'domain') {
                // If we detected a non-default language from the host, trust it — don't redirect
                return false;
            }

            if ($url_format === 'directory') {
                // Check if request is a language root (e.g. /en/, /uz/)
                $path = trim((string) wp_parse_url(self::request_uri(), PHP_URL_PATH), '/');
                $home_path = trim((string) wp_parse_url(home_url(), PHP_URL_PATH), '/');
                if ($home_path) {
                    $path = preg_replace('#^' . preg_quote($home_path, '#') . '/?#', '', $path);
                }
                $path = trim($path, '/');

                // If path is just the language code — this is the language front page, don't redirect
                if ($path === $current_lang) {
                    return false;
                }

                // follow-up #2 (Sergei 2026-04-23): when the request is
                // on /lang/some-path/ and WP's canonical redirect would strip
                // the language prefix, cancel the redirect. This fixes the
                // "EN product 301 → /products/slug/" bug: WC and other CPTs
                // with duplicate slugs across languages all hit this — WP
                // computes canonical from a permalink that lost the lang
                // prefix (either because the queried post got mis-resolved
                // or because a per-plugin permalink filter like
                // woocommerce_product_get_permalink is bypassing ours), so
                // redirect_canonical then tries to "fix" the URL by stripping
                // /lang/. Detect that case and refuse. The trade-off: we
                // lose WP's automatic slug-change redirects under /lang/
                // paths, but keeping the reader on the right language beats
                // auto-forwarding to a stale URL.
                if (strpos($path, $current_lang . '/') === 0) {
                    if (!$redirect_url) {
                        return $redirect_url;
                    }
                    $redirect_path = (string) wp_parse_url($redirect_url, PHP_URL_PATH);
                    $redirect_path_stripped = $redirect_path;
                    if ($home_path) {
                        $redirect_path_stripped = preg_replace('#^' . preg_quote($home_path, '#') . '/?#', '', $redirect_path);
                    }
                    $redirect_path_stripped = trim($redirect_path_stripped, '/');

                    // If the canonical still carries the language prefix,
                    // it's a legitimate slug-change / trailing-slash redirect —
                    // let it through.
                    if (strpos($redirect_path_stripped, $current_lang . '/') === 0
                        || $redirect_path_stripped === $current_lang) {
                        return $redirect_url;
                    }
                    // Canonical stripped the language prefix → refuse.
                    return false;
                }
            }
        }
        return $redirect_url;
    }

    /**
 * Filter page_on_front option to return translated page ID.
 * This fixes: is_front_page, menu active state, breadcrumbs.
 *
 * @param mixed $page_id Original front page ID.
 * @return int Translated front page ID or original.
 */
    public function translate_front_page_id($page_id) {
        if (is_admin() || !$page_id) {
            return $page_id;
        }
        if ($this->should_defer_frontend_to_wpml()) {
            return $page_id;
        }

        $current_lang = $this->get_current_language();
        if ($current_lang === $this->default_language) {
            return $page_id;
        }

        // Prevent infinite recursion (get_translation may trigger option reads)
        // Use per-page_id flag since this filter is used for both page_on_front and page_for_posts
        static $resolving = [];
        if (!empty($resolving[$page_id])) return $page_id;
        $resolving[$page_id] = true;

        // Published only: while the translation is a draft the visitor gets the original.
        // An editor previewing that draft gets the draft.
        $translation_id = LANGFORGE_Post_Translation::instance()->get_previewable_translation((int) $page_id, $current_lang);
        unset($resolving[$page_id]);

        return $translation_id ?: $page_id;
    }

    /**
 * normalize $wp_query on translated front pages.
 *
 * WordPress's is_front_page checks `$this->is_page(page_on_front)`
 * — which needs BOTH the is_page flag AND queried_object_id matching
 * the (filtered) page_on_front option. Three real-world URLs land the
 * user on the logical "front page" for a non-default language, but
 * only the canonical one produced consistent query flags:
 *
 * A) /{lang}/ — is_home=true, qo_id=0
 * B) /{lang}/{translated-slug}/ — qo_id set, but is_page sometimes
 * false when the slug resolution
 * path went through the * blog-page branch or similar
 * custom routing
 * C) / — default language, already fine
 *
 * fix_front_page_template partially patches case (A), but it runs on
 * template_include (priority 99). Anything that calls is_front_page
 * BEFORE template selection — SEO canonical, hreflang, theme hooks
 * on 'wp', analytics plugins — saw the un-normalized state.
 *
 * This method runs on 'wp' priority 9 (just before
 * preload_visible_translations at 10) and forces the query into the
 * shape WP expects for a static-front-page home:
 * is_page=true, is_singular=true, is_home=false, is_404=false
 * queried_object=<translated post>, queried_object_id=<translated ID>
 *
 * is_front_page is derived from is_page(page_on_front), so we don't
 * set it directly — WP computes it from the above.
 */
    public function normalize_translated_front_page_query() {
        if (is_admin()) return;
        if ($this->should_defer_frontend_to_wpml()) return;

        $current = $this->get_current_language();
        // Default language takes WP's normal path — nothing to normalize.
        if ($current === $this->default_language) return;

        // Only applies when the site actually has a static front page.
        if (get_option('show_on_front') !== 'page') return;

        // Our translate_front_page_id filter makes this return the ID for
        // the current language (or the default-language ID as fallback).
        $translated_front = (int) get_option('page_on_front');
        if (!$translated_front) return;

        global $wp_query, $post;
        if (!$wp_query) return;

        // Don't touch the blog index — 's resolve_translated_singular
        // explicitly converts the translated `page_for_posts` into a
        // posts-archive query, which must stay as is_home + is_posts_page.
        if (!empty($wp_query->is_posts_page)) return;

        $qo_id = (int) ($wp_query->queried_object_id ?? 0);

        // Two cases we normalize:
        // A) Explicit match — the resolved ID already equals the
        // translated front page. Just tighten the is_page flags so
        // is_front_page stops returning false.
        // B) Home-query shape — is_home=true (root URL resolved to
        // show_on_front=page index), queried_object not set yet.
        // Populate it from the translated front ID.
        $explicit_match = ($qo_id === $translated_front);
        $home_shape     = (empty($qo_id) && !empty($wp_query->is_home));
        if (!$explicit_match && !$home_shape) return;

        $target = get_post($translated_front);
        if (!$target || $target->post_status !== 'publish') return;

        // Swap query globals to match a clean `/?page_id={translated}` state.
        $post = $target;
        setup_postdata($post);

        $wp_query->queried_object    = $target;
        $wp_query->queried_object_id = $translated_front;
        $wp_query->post              = $target;
        $wp_query->posts             = [$target];
        $wp_query->post_count        = 1;
        $wp_query->found_posts       = 1;
        $wp_query->max_num_pages     = 1;
        $wp_query->is_page           = true;
        $wp_query->is_singular       = true;
        $wp_query->is_single         = false;
        $wp_query->is_home           = false;
        $wp_query->is_archive        = false;
        $wp_query->is_404            = false;
    }

    /**
 * Read a WP option bypassing our own filters (to get original value).
 */
    private function get_raw_option($option_name) {
        remove_filter("option_{$option_name}", [$this, 'translate_front_page_id']);
        $value = get_option($option_name);
        add_filter("option_{$option_name}", [$this, 'translate_front_page_id']);
        return $value;
    }

    public function filter_posts_by_language($query) {
        // Skip admin
        if (is_admin()) {
            return;
        }
        if ($this->should_defer_frontend_to_wpml()) {
            return;
        }
        
        // Skip if already filtered
        if ($query->get('lf_filtered') || $query->get('suppress_filters')) {
            return;
        }
        
        // Skip pages and singular post queries
        if ($query->is_page() || $query->get('page_id') || $query->get('pagename')) {
            return;
        }
        
        // Skip single post by name or ID
        if ($query->get('p') || $query->get('name')) {
            return;
        }
        
        // Get post types being queried
        $post_type = $query->get('post_type');

        // Default post type is 'post' when empty (blog index, archives)
        if (empty($post_type)) {
            $post_type = 'post';
        }

        // Only filter translatable post types (skip pages and 'any')
        $translatable_types = self::get_translatable_post_types();

        if ($post_type === 'page' || $post_type === 'any') {
            return;
        }
        
        // Check if this post type is translatable
        if (is_array($post_type)) {
            $should_filter = !empty(array_intersect($post_type, $translatable_types));
        } else {
            $should_filter = in_array($post_type, $translatable_types);
        }
        
        if (!$should_filter) {
            return;
        }
        
        // Add language filter
        $meta_query = $query->get('meta_query') ?: [];
        $meta_query[] = [
            'relation' => 'OR',
            [
                'key' => '_langforge_language',
                'value' => $this->current_language,
            ],
            [
                'key' => '_langforge_language',
                'compare' => 'NOT EXISTS',
            ],
        ];
        
        $query->set('meta_query', $meta_query);
        $query->set('lf_filtered', true);
    }
    
    // Getters
    public function get_current_language() {
        return $this->current_language ?: $this->default_language;
    }

    public function get_default_language() {
        return $this->default_language;
    }

    public function get_active_languages() {
        // Free supports an unlimited number of languages (same as Polylang on
        // wp.org). No license-based trimming — every saved active language is
        // returned to the frontend, hreflang, and switcher.
        return $this->active_languages;
    }

    /**
 * Make $code the current language until restore_language is called.
 *
 * For work done for somebody whose language is not the language of the request: an order
 * email sent from wp-admin is written in the language of the order. Calls nest, and every
 * successful one needs its restore_language. Refuses, and changes nothing, when $code is
 * not an active language or the frontend is left to WPML.
 *
 * @param string $code Language code.
 * @return bool Whether the language was switched.
 */
    public function switch_language($code) {
        if (!is_string($code) || !isset($this->active_languages[$code]) || $this->should_defer_frontend_to_wpml()) {
            return false;
        }
        $this->language_stack[] = $this->current_language;
        $this->current_language = $code;
        return true;
    }

    /** Whether a switch_language is open: the language in use is one somebody asked for, not the one of the request. */
    public function is_language_switched() {
        return !empty($this->language_stack);
    }

    /**
 * Undo the latest switch_language.
 *
 * @return bool False when there was nothing to undo.
 */
    public function restore_language() {
        if (empty($this->language_stack)) {
            return false;
        }
        $this->current_language = array_pop($this->language_stack);
        return true;
    }

    /**
 * LF-WPML: Is WPML's core (SitePress) active and configured on this site?
 *
 * Used by:
 * - admin notices that warn the site owner about the LangForge × WPML
 * coexistence conflict (both rewriting language URLs / language meta
 * in parallel produces unpredictable frontend output);
 * - defer_to_wpml_for_rtl, which hands off RTL HTML attributes to
 * WPML when WPML is the active translator (private wrapper around
 * the same check).
 *
 * Returns true only when WPML's setup is `setup_complete` — a freshly
 * installed-but-unconfigured SitePress doesn't trigger the warning
 * (no language routing yet, so no conflict yet).
 */
    public function is_wpml_active() {
        if (!class_exists('SitePress')) return false;
        $settings = get_option('icl_sitepress_settings', []);
        return !empty($settings['setup_complete']);
    }

    private function should_defer_frontend_to_wpml() {
        return !is_admin() && $this->is_wpml_active();
    }

    /**
 * LF-RTL: Is the given language code right-to-left?
 *
 * Decided from the `rtl` flag on the master language list
 * (get_available_languages), so adding a new RTL language is a single
 * data change — no filter wiring required. ar / he / fa / ur / ku
 * are the RTL languages we currently ship.
 */
    public function is_rtl_language($code) {
        $code = $code ?: $this->get_current_language();
        $list = $this->all_languages ?: $this->get_available_languages();
        return !empty($list[$code]['rtl']);
    }

    /**
 * LF-RTL: Hands the HTML-level output back to WPML when it's the active
 * translation plugin — LangForge's current_language is derived from
 * its own URL format / cookie, so on a WPML-routed site (where /ar/
 * is matched by WPML's rewrite rules, not ours) LangForge thinks the
 * visitor is still on the cookie language and would wrongly overwrite
 * WPML's correct dir/lang attributes.
 *
 * Thin wrapper around `is_wpml_active` — kept as a private alias so
 * call-site grep history stays meaningful.
 */
    private function defer_to_wpml_for_rtl() {
        return $this->is_wpml_active();
    }

    /**
 * LF-RTL: Override is_rtl when the current visitor is on an RTL
 * language. WordPress's default comes from the admin Settings → Site
 * Language locale, which ignores our per-request language switch.
 */
    public function filter_is_rtl($is_rtl) {
        // Respect explicit true upstream (another plugin / theme forcing RTL).
        if ($is_rtl) return $is_rtl;
        if ($this->defer_to_wpml_for_rtl()) return $is_rtl;
        return $this->is_rtl_language($this->get_current_language());
    }

    /**
 * LF-RTL: Ensure the <html> tag carries dir="rtl" + the right lang=""
 * when rendering a RTL translation. Without this, themes that embed
 * `<html <?php language_attributes; ?>>` output dir="ltr" even though
 * our is_rtl filter has flipped is_rtl true.
 */
    public function filter_language_attributes($output, $doctype = 'html') {
        if ($this->defer_to_wpml_for_rtl()) return $output;
        $code = $this->get_current_language();
        $info = $this->get_language_info($code);
        $rtl  = $this->is_rtl_language($code);

        // Replace dir= if present (themes often put it in), otherwise append.
        if (preg_match('/\bdir\s*=\s*"[^"]*"/', $output)) {
            $output = preg_replace('/\bdir\s*=\s*"[^"]*"/', 'dir="' . ($rtl ? 'rtl' : 'ltr') . '"', $output);
        } else {
            $output .= ' dir="' . ($rtl ? 'rtl' : 'ltr') . '"';
        }

        // Same for lang= so the browser sees the right language hint.
        $bcp47 = isset($info['locale']) ? str_replace('_', '-', $info['locale']) : $code;
        if (preg_match('/\blang\s*=\s*"[^"]*"/', $output)) {
            $output = preg_replace('/\blang\s*=\s*"[^"]*"/', 'lang="' . esc_attr($bcp47) . '"', $output);
        } else {
            $output .= ' lang="' . esc_attr($bcp47) . '"';
        }
        return $output;
    }

    /**
 * LF-RTL: add `rtl` + `lf-lang-{code}` classes to <body> so themes can
 * style RTL state with a CSS class — useful for sites without a
 * proper rtl.css.
 */
    public function filter_body_class($classes) {
        $code = $this->get_current_language();
        $classes[] = 'lf-lang-' . sanitize_html_class($code);
        if (!$this->defer_to_wpml_for_rtl()
            && $this->is_rtl_language($code)
            && !in_array('rtl', $classes, true)) {
            $classes[] = 'rtl';
        }
        return $classes;
    }

    public function filter_admin_body_class($class) {
        // Admin side stays LTR for the editing UI — but the Visual Editor
        // target column flips per-row based on the target language. So we
        // ONLY add a lang hint here, not the rtl class.
        $code = $this->get_current_language();
        return $class . ' lf-admin-lang-' . sanitize_html_class($code);
    }
    
    public function get_language_info($code) {
        $languages = $this->get_active_languages();
        return $languages[$code] ?? null;
    }
    
    public function get_languages_for_switcher($args = '') {
        $defaults = [
            'skip_missing' => 0,
            'orderby' => 'custom',
        ];
        $args = wp_parse_args($args, $defaults);

        // LF tester feedback 2026-04-18: hide languages that have zero
        // translated published content. Default off for back-compat — existing
        // sites keep rendering empty languages. Turn on via Settings →
        // Switcher → "Hide languages with no translations".
        $hide_empty = (bool) get_option('langforge_switcher_hide_empty', false);
        $empty_codes = $hide_empty ? $this->get_empty_language_codes() : [];

        $languages = [];
        foreach ($this->get_active_languages() as $code => $lang) {
            // Respect show_in_switcher setting
            if (isset($lang['show_in_switcher']) && !$lang['show_in_switcher']) {
                continue;
            }
            // Skip languages with no translated content when the option is on.
            // The default language is always kept — otherwise sites with only
            // untranslated original content would render an empty switcher.
            if ($hide_empty && $code !== $this->default_language && in_array($code, $empty_codes, true)) {
                continue;
            }
            $languages[$code] = [
                'id' => $code,
                'code' => $code,
                'active' => ($code === $this->current_language) ? 1 : 0,
                'native_name' => $lang['native_name'],
                'translated_name' => $lang['name'],
                'display_name' => $lang['display_name'] ?? '',
                'language_code' => $code,
                // expose the raw country code so consumers (admin bar,
                // post-list columns) can decide between <img src=flags/X.svg>
                // and the regional-indicator emoji fallback via flag_html_inline.
                'flag' => $lang['flag'] ?? $code,
                'country_flag_url' => $this->get_flag_url($lang['flag'] ?? ''),
                'url' => $this->get_language_url($code),
            ];
        }

        return $languages;
    }
    
    public function get_flag_url($flag) {
        return LANGFORGE_PLUGIN_URL . 'assets/flags/' . $flag . '.svg';
    }

    /**
 * unified flag markup for places where we embed a flag INLINE
 * (admin bar title, admin post-list columns, etc.). Uses an SVG from
 * `assets/flags/` when one exists, otherwise falls back to the Unicode
 * regional-indicator emoji pair matching the 2-letter country code.
 * Returns a ready-to-echo HTML snippet with matching width/height so
 * the two fallback paths line up visually in the same row.
 *
 * @param string $flag 2-letter country code (e.g. 'fr', 'sa', 'kz').
 * @param string $alt Alt / aria-label.
 * @param int $w Rendered width in px (default 16 for admin bar).
 * @param int $h Rendered height in px (default 11).
 */
    public function flag_html_inline($flag, $alt = '', $w = 16, $h = 11) {
        $flag = strtolower((string) $flag);
        $svg  = LANGFORGE_PLUGIN_DIR . 'assets/flags/' . $flag . '.svg';
        $style_common = 'width:' . (int) $w . 'px;height:' . (int) $h
                      . 'px;vertical-align:middle;margin-right:5px;';
        if ($flag !== '' && file_exists($svg)) {
            return '<img src="' . esc_url(LANGFORGE_PLUGIN_URL . 'assets/flags/' . $flag . '.svg')
                 . '" alt="' . esc_attr($alt) . '" style="' . esc_attr($style_common) . '">';
        }
        if (preg_match('/^[a-z]{2}$/', $flag)) {
            $ri = function ($ch) {
                $cp = 0x1F1E6 + (ord($ch) - ord('a'));
                return mb_convert_encoding('&#' . $cp . ';', 'UTF-8', 'HTML-ENTITIES');
            };
            $emoji = $ri($flag[0]) . $ri($flag[1]);
            // line-height tied to height so the emoji sits on the same
            // baseline as the img fallback in adjacent rows of the menu.
            $fs = max(10, (int) ($h * 1.1));
            $style = $style_common . 'display:inline-block;line-height:' . (int) $h
                   . 'px;font-size:' . $fs . 'px;text-align:center;overflow:hidden;';
            return '<span aria-label="' . esc_attr($alt) . '" style="'
                 . esc_attr($style) . '">' . $emoji . '</span>';
        }
        // Non-standard / unknown code — small muted badge so layout stays stable.
        $badge = $style_common . 'display:inline-block;line-height:' . (int) $h
               . 'px;font-size:9px;font-weight:700;color:#64748b;'
               . 'background:#e2e8f0;border-radius:2px;text-align:center;';
        return '<span style="' . esc_attr($badge) . '">'
             . esc_html(strtoupper($flag)) . '</span>';
    }

    /**
 * Return language codes that currently have zero published translated
 * posts in any of the translatable post types. Cached for one hour —
 * a tester reported that dropping content from a language didn't
 * disappear it from the switcher; the cache gets invalidated on any
 * translation save via clear_empty_languages_cache.
 */
    private $empty_languages_cache = null;
    public function get_empty_language_codes(): array {
        if ($this->empty_languages_cache !== null) return $this->empty_languages_cache;

        $cached = get_transient('langforge_empty_languages');
        if (is_array($cached)) {
            $this->empty_languages_cache = $cached;
            return $cached;
        }

        global $wpdb;
        $types   = self::get_translatable_post_types();
        if (empty($types)) { $this->empty_languages_cache = []; return []; }
        $placeholders = implode(',', array_fill(0, count($types), '%s'));

        // Count published posts per language (postmeta-driven, matches how
        // the frontend filters). Default-language posts without the meta
        // flag are treated as default language elsewhere, so we count them
        // under the default explicitly.
        $active_codes  = array_keys($this->get_active_languages());
        $default_lang  = $this->default_language;
        $counts = [];
        foreach ($active_codes as $code) { $counts[$code] = 0; }

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core tables; IN built from %s placeholders, values are %-prepared.
        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Per-language post counts; not cacheable, computed on demand.
            "SELECT COALESCE(pm.meta_value, %s) AS lang, COUNT(*) AS c
               FROM {$wpdb->posts} p
               LEFT JOIN {$wpdb->postmeta} pm
                      ON pm.post_id = p.ID AND pm.meta_key = '_langforge_language'
              WHERE p.post_status = 'publish'
                AND p.post_type IN ($placeholders)
              GROUP BY lang",
            array_merge([$default_lang], $types)
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        foreach ($rows as $row) {
            if (isset($counts[$row->lang])) $counts[$row->lang] = (int) $row->c;
        }
        $empty = [];
        foreach ($counts as $code => $c) {
            if ($c === 0) $empty[] = $code;
        }

        set_transient('langforge_empty_languages', $empty, HOUR_IN_SECONDS);
        $this->empty_languages_cache = $empty;
        return $empty;
    }

    /**
 * Drop the cached "empty language" list so the switcher re-evaluates
 * on the next page render. Hooked on save_post / delete_post and
 * from the settings save flow.
 */
    public function clear_empty_languages_cache() {
        delete_transient('langforge_empty_languages');
        $this->empty_languages_cache = null;
    }
    
    public function get_language_url($code) {
        // Guard so the home_url / get_permalink calls made *inside* the
        // switcher-URL builder are not re-localized by our own home_url filter
        // (which would otherwise corrupt the default-language link with the
        // currently-active language).
        $prev = $this->in_url_filter;
        $this->in_url_filter = true;
        try {
            return $this->compute_language_url($code);
        } finally {
            $this->in_url_filter = $prev;
        }
    }

    /**
 * The address of the archive of a term in ITS OWN language: the link WordPress gives the term, written for
 * the language $code in the address format of the site (folder, ?lang=, language host).
 *
 * For hreflang (and whatever else enumerates the translations of a term for machines): get_term_link
 * alone is answered with the language of the page being viewed (filter_term_link), so every translation
 * would get the address of the same language. The term is looked up under the guard of the URL filter and
 * localized to $code afterwards, the one rule of localize_url: the default language is the clean address.
 *
 * @param int $term_id Term ID (the translation's own ID).
 * @param string $taxonomy Taxonomy of the term.
 * @param string $code Language the term belongs to.
 * @return string The address, or '' when the term has none.
 */
    public function get_term_link_in_language($term_id, $taxonomy, $code) {
        $prev = $this->in_url_filter;
        $this->in_url_filter = true;
        try {
            $link = get_term_link((int) $term_id, (string) $taxonomy);
            if (is_wp_error($link) || !is_string($link) || $link === '') {
                return '';
            }
            return $this->do_localize_url($link, $code);
        } finally {
            $this->in_url_filter = $prev;
        }
    }

    /**
 * The address of the translation of the page that is open, in language $code; null when the request is not a
 * single page or the page has no published translation in that language.
 *
 * One source for the shortcode switcher (via compute_language_url) and the admin-bar switcher. Call it inside
 * the url-filter guard (get_language_url and get_switcher_target_url do).
 *
 * @param string $code Target language code.
 * @return string|null
 */
    private function translated_page_url($code) {
        if (!is_singular()) {
            return null;
        }
        $url_format = get_option('langforge_url_format', 'directory');
        $post_id = get_queried_object_id();
        // Published only: a switcher link to a draft is a 404 for the visitor.
        $translation_id = LANGFORGE_Post_Translation::instance()->get_published_translation($post_id, $code);
        if (!$translation_id || $translation_id === $post_id) {
            return null;
        }
        $permalink = get_permalink($translation_id);
        // host-based formats: the permalink on the host of the target language (the one rule,
        // host_url_for_language; the permalink filter already put a post of that language there).
        if ($url_format === 'subdomain' || $url_format === 'domain') {
            return $this->host_url_for_language($permalink, $code);
        }
        if ($url_format === 'parameter') {
            return $code === $this->default_language ? $permalink : add_query_arg('lang', $code, $permalink);
        }
        return $permalink;
    }

    /**
 * The home page of a language in the address format of the site (folder, ?lang=, language host).
 *
 * @param string $code Target language code.
 * @return string
 */
    private function language_home_url($code) {
        $url_format = get_option('langforge_url_format', 'directory');
        if ($url_format === 'subdomain' || $url_format === 'domain') {
            return $this->host_url_for_language(home_url('/'), $code);
        }
        if ($url_format === 'directory') {
            if (get_option('langforge_hide_default_language', false) && $code === $this->default_language) {
                return home_url('/');
            }
            return home_url('/' . $code . '/');
        }
        return add_query_arg('lang', $code, home_url('/'));
    }

    /**
 * Where an entry of the admin-bar language switcher on the storefront goes: the translation of the page that
 * is open, else the home page of the language (BUG-LANG-SWITCH-01).
 *
 * @param string $code Target language code.
 * @return string
 */
    public function get_switcher_target_url($code) {
        $prev = $this->in_url_filter;
        $this->in_url_filter = true;
        try {
            $translated = $this->translated_page_url($code);
            return $translated !== null ? $translated : $this->language_home_url($code);
        } finally {
            $this->in_url_filter = $prev;
        }
    }

    private function compute_language_url($code) {
        global $wp;

        $url_format = get_option('langforge_url_format', 'directory');
        // For default language, never include the language segment/param in the URL.
        // This matches WPML behaviour — the default language URL is always "clean".
        $is_default = ($code === $this->default_language);

        $home_parsed = wp_parse_url(home_url());
        $home_path_prefix = trim($home_parsed['path'] ?? '', '/');

        // Check if we're on a translated post
        $translated = $this->translated_page_url($code);
        if ($translated !== null) {
            return $translated;
        }

        // Get current clean path without ANY language segments
        $request_uri = self::request_uri();
        $raw_path = wp_parse_url($request_uri, PHP_URL_PATH);
        $raw_path = trim($raw_path, '/');

        // Remove home subdirectory prefix (when WordPress is installed in a subdirectory)
        if ($home_path_prefix && strpos($raw_path, $home_path_prefix) === 0) {
            $raw_path = substr($raw_path, strlen($home_path_prefix));
            $raw_path = trim($raw_path, '/');
        }

        // Split path and remove ALL language code segments from ANY position
        $path_parts = $raw_path ? explode('/', $raw_path) : [];
        $clean_parts = [];
        foreach ($path_parts as $part) {
            if (!isset($this->get_active_languages()[$part])) {
                $clean_parts[] = $part;
            }
        }

        $path = implode('/', $clean_parts);

        // Host-based URL modes (subdomain / domain): the same path on the host of the target language.
        if ($url_format === 'subdomain' || $url_format === 'domain') {
            return $this->host_url_for_language(home_url('/' . $path), $code);
        }

        // Default language always gets a clean URL (no lang segment/param)
        if ($is_default) {
            return home_url('/' . $path);
        }

        if ($url_format === 'parameter') {
            return add_query_arg('lang', $code, home_url('/' . $path));
        }

        return home_url('/' . $code . '/' . $path);
    }
    
    /**
 * Localize an arbitrary internal URL to a target language, honouring the
 * configured URL format (parameter / directory / subdomain / domain).
 *
 * Unlike get_language_url — which rewrites the *current* request for the
 * language switcher — this rewrites any given URL. It is used to make
 * nav-menu items that LangForge does not otherwise touch (custom "Home"
 * links and taxonomy archives) carry the active language; post & page
 * permalinks are already handled by LANGFORGE_Post_Translation::filter_permalink.
 *
 * Idempotent: an existing language segment / ?lang= param is normalized
 * before the target is applied, and external links, anchors and
 * non-navigational schemes (mailto:, tel:) are returned unchanged.
 *
 * @param string $url Absolute or root-relative URL.
 * @param string $code Target language code.
 * @return string
 */
    public function localize_url($url, $code) {
        if ($this->in_url_filter) {
            // Reentrancy: a core home_url/term_link call issued *by* this
            // method (e.g. the internal home_url host lookup) must return the
            // raw value, never re-localize.
            return $url;
        }
        $this->in_url_filter = true;
        try {
            return $this->do_localize_url($url, $code);
        } finally {
            $this->in_url_filter = false;
        }
    }

    /**
 * The address on the host of a language, in the subdomain and the domain URL formats; any other format,
 * and a language that has no host of its own (no domain mapped), leave it as it is.
 *
 * THE rule for where an address of a language lives, so that no place has a rule of its own: the
 * permalink filter (and with it get_permalink, the links, hreflang, the canonical and the sitemap),
 * the language switcher and the URL localizer all end here. The host comes from
 * LANGFORGE_Url_Helper::language_host. Only the host is changed: scheme, path, query and fragment
 * stay, a relative address becomes an absolute one. Not behind the reentrancy guard: it reads the raw
 * home URL and the options, so it is safe while an address is being built.
 *
 * @param string $url Absolute address, or root-relative path.
 * @param string $code Language code the address is written for.
 * @return string
 */
    public function host_url_for_language($url, $code) {
        $url_format = get_option('langforge_url_format', 'directory');
        if (!is_string($url) || $url === '' || ($url_format !== 'subdomain' && $url_format !== 'domain')) {
            return $url;
        }
        $parts = wp_parse_url($url);
        if ($parts === false) {
            return $url;
        }
        $home = wp_parse_url($this->get_raw_home_url());
        // The port of the address itself; a relative address takes the one of the site.
        if (!empty($parts['host'])) {
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        } else {
            $port = is_array($home) && isset($home['port']) ? ':' . $home['port'] : '';
        }
        $host = $this->language_host_for((string) $code, $port);
        if ($host === '') {
            return $url;
        }
        if (!empty($parts['host'])) {
            return preg_replace('#://[^/]+#', '://' . $host, $url, 1);
        }
        $scheme = is_array($home) && !empty($home['scheme']) ? $home['scheme'] : (is_ssl() ? 'https' : 'http');
        return $scheme . '://' . $host . '/' . ltrim($url, '/');
    }

    /**
 * The host a language is served on (LANGFORGE_Url_Helper::language_host, the one rule), read from the
 * options and the raw home URL. '' when the language has no host of its own: directory and parameter
 * formats, or a language of the domain format with no domain mapped.
 *
 * @param string $code Language code.
 * @param string $port ":8080" or "" (the port of the address being written).
 * @return string Host with the port, or ''.
 */
    private function language_host_for($code, $port) {
        $home       = wp_parse_url($this->get_raw_home_url());
        $site_host  = is_array($home) ? (string) ($home['host'] ?? '') : '';
        $domain_map = get_option('langforge_domain_map', []);
        return LANGFORGE_Url_Helper::language_host(
            get_option('langforge_url_format', 'directory'),
            (string) $code,
            ((string) $code === $this->default_language),
            is_array($domain_map) ? $domain_map : [],
            $site_host,
            $port
        );
    }

    /**
 * `allowed_redirect_hosts`: the hosts of the active languages that have a host of their own, added to the
 * host of the site that wp_safe_redirect lets through. Only those: no other host, no host of a language
 * that is not active, none in the directory and parameter formats. The list holds bare hosts (WordPress
 * compares the host of the address without its port), each as the address is written (a mapped domain
 * in capitals is compared as it stands) and in lower case.
 *
 * @param mixed $hosts Hosts WordPress allows.
 * @return array
 */
    public function filter_allowed_redirect_hosts($hosts) {
        $hosts = is_array($hosts) ? $hosts : [];
        $format = get_option('langforge_url_format', 'directory');
        if ($format !== 'subdomain' && $format !== 'domain') {
            return $hosts;
        }
        foreach (array_keys($this->active_languages) as $code) {
            $with_port = $this->language_host_for((string) $code, '');
            if ($with_port === '') {
                continue;
            }
            $host = wp_parse_url('//' . $with_port, PHP_URL_HOST);
            if (!is_string($host) || $host === '') {
                continue;
            }
            $hosts[] = $host;
            $hosts[] = strtolower($host);
        }
        return array_values(array_unique($hosts));
    }

    private function do_localize_url($url, $code) {
        if (!is_string($url) || $url === '' || $url[0] === '#') {
            return $url;
        }
        if (preg_match('#^(mailto:|tel:|javascript:)#i', $url)) {
            return $url;
        }

        // Drop any stale ?lang= up-front so it can never survive: the language
        // is re-expressed per URL format below (path segment, host, or — for
        // parameter mode only — a fresh lang param).
        if (stripos($url, 'lang=') !== false) {
            $url = remove_query_arg('lang', $url);
        }

        $url_format = get_option('langforge_url_format', 'directory');
        $is_default = ($code === $this->default_language);

        $home_parsed = wp_parse_url(home_url());
        $site_host   = $home_parsed['host'] ?? '';
        $home_prefix = trim($home_parsed['path'] ?? '', '/');

        $parts = wp_parse_url($url);
        if ($parts === false) {
            return $url;
        }

        // Internal links only. In host-based modes a link may already sit on a
        // language host/domain — treat those as internal so they normalize.
        if (!empty($parts['host']) && $parts['host'] !== $site_host) {
            $internal_hosts = [];
            foreach (array_keys($this->get_active_languages()) as $lc) {
                $internal_hosts[] = $lc . '.' . $site_host;
            }
            foreach ((array) get_option('langforge_domain_map', []) as $dh) {
                if ($dh) { $internal_hosts[] = $dh; }
            }
            if (!in_array($parts['host'], $internal_hosts, true)) {
                return $url;
            }
        }

        // --- Host-based modes: swap the host, keep path/query untouched. ---
        if ($url_format === 'subdomain' || $url_format === 'domain') {
            return $this->host_url_for_language($url, $code);
        }

        // --- Parameter mode: add / replace the lang query arg only. ---
        if ($url_format === 'parameter') {
            return $is_default
                ? remove_query_arg('lang', $url)
                : add_query_arg('lang', $code, $url);
        }

        // --- Directory mode: ensure one /<code>/ segment after the home path. ---
        // The pure path math lives in LANGFORGE_Url_Helper so it is unit-testable in
        // isolation (this directory rewrite has historically been bug-prone).
        $new_path = LANGFORGE_Url_Helper::localize_dir_path(
            $parts['path'] ?? '/',
            $home_prefix,
            $this->get_active_languages(),
            $code,
            $is_default
        );

        $rebuilt = '';
        if (!empty($parts['host'])) {
            $scheme = $parts['scheme'] ?? (is_ssl() ? 'https' : 'http');
            $rebuilt = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        }
        $rebuilt .= $new_path;
        if (isset($parts['query']))    { $rebuilt .= '?' . $parts['query']; }
        if (isset($parts['fragment'])) { $rebuilt .= '#' . $parts['fragment']; }
        return $rebuilt;
    }

    /**
 * Make the bare site home URL language-aware on the frontend.
 *
 * The Home link and logo in most themes are plain home_url('/') calls that
 * LangForge never otherwise sees, so they always resolve to the
 * default-language root and silently drop a visitor out of their selected
 * language. Inject the active language using the switcher's per-mode rules.
 *
 * Tightly scoped to avoid collateral damage: never in admin / REST / AJAX /
 * cron, never for the REST scheme, only after the main query is parsed
 * (did_action('wp') — when nav is actually rendered), and only for the site
 * root. home_url calls targeting a sub-path (wp-json, feeds, assets) are
 * returned untouched.
 *
 * @param string $url
 * @param string $path
 * @param string|null $orig_scheme
 * @param int|null $blog_id
 * @return string
 */
    public function filter_home_url($url, $path, $orig_scheme = null, $blog_id = null) {
        if ($this->in_url_filter) {
            return $url;
        }
        if ($blog_id !== null && (int) $blog_id !== get_current_blog_id()) {
            return $url;
        }
        if ($orig_scheme === 'rest'
            || is_admin()
            || wp_doing_ajax()
            || (defined('REST_REQUEST') && REST_REQUEST)
            || (defined('DOING_CRON') && DOING_CRON)
            || !did_action('wp')) {
            return $url;
        }
        // Only the site root — leave any specific sub-path alone.
        if (trim((string) $path, '/') !== '') {
            return $url;
        }
        $current = $this->get_current_language();
        if (!$current || $current === $this->default_language) {
            return $url;
        }
        return $this->localize_url($url, $current);
    }

    /**
 * Make taxonomy archive links (category / tag / custom) language-aware.
 *
 * Themes that build navigation from get_category_link / get_term_link
 * — e.g. the bundled recipe theme's category dropdown — otherwise always
 * link to the default-language archive, dropping the visitor's language.
 *
 * @param string $url
 * @param object $term
 * @param string $taxonomy
 * @return string
 */
    public function filter_term_link($url, $term = null, $taxonomy = null) {
        if ($this->in_url_filter || is_admin() || !did_action('wp')) {
            return $url;
        }
        $current = $this->get_current_language();
        if (!$current || $current === $this->default_language) {
            return $url;
        }
        return $this->localize_url($url, $current);
    }

    /**
 * Feed links of a page of another language point at the feeds of that language.
 *
 * get_feed_link (the site feed and the comments feed of the page head), the comments feed of a page,
 * the feed of a search, of an author and of a post type are built without the language: /feed/,
 * /comments/feed/, /author/x/feed/. On /es/... they now carry the folder (or the host, or the language
 * parameter, as the URL format says) like permalinks and term links do; the rules of
 * add_language_feed_rules answer them with the feed of that language. Idempotent: a link that has the
 * language already stays as it is (the feed of a category is built from the term link, which is localized).
 *
 * @param string $link The feed link.
 * @return string
 */
    public function filter_feed_link($link) {
        if (!is_string($link) || $link === '' || $this->in_url_filter || is_admin() || !did_action('wp')) {
            return $link;
        }
        $current = $this->get_current_language();
        if (!$current || $current === $this->default_language) {
            return $link;
        }
        return $this->localize_url($link, $current);
    }

    /**
 * The links "Pages: 1 2 3" of a post with <!--nextpage--> (wp_link_pages) carry the language of the page being viewed.
 *
 * wp_link_pages makes each address from get_permalink of the post plus the page number. The permalink
 * filter gives the folder to a post that has a language; a post with none stored (written before the plugin
 * was there) is shown under every language folder and keeps its plain permalink, so on /es/<post>/ the links
 * led to /<post>/2/, the language of the site. The href of the link now goes through localize_url like the
 * feed links do (idempotent: a link that has the language stays as it is). The page the visitor is on is no
 * link and comes back untouched.
 *
 * @param string $link The HTML of the link, <a href="..." class="post-page-numbers">2</a>.
 * @param int $page The page the link leads to.
 * @return string
 */
    public function filter_page_link($link, $page = 0) {
        if (!is_string($link) || strpos($link, '<a ') === false || $this->in_url_filter || is_admin() || !did_action('wp')) {
            return $link;
        }
        $current = $this->get_current_language();
        if (!$current || $current === $this->default_language) {
            return $link;
        }
        $changed = preg_replace_callback('/(<a\s[^>]*?\bhref=)(["\'])(.*?)\2/i', function ($m) use ($current) {
            // The address was escaped for HTML by esc_url (&#038;): put it back to read it, escape it again.
            $url       = html_entity_decode($m[3], ENT_QUOTES, 'UTF-8');
            $localized = $this->localize_url($url, $current);
            return $localized === $url ? $m[0] : $m[1] . $m[2] . esc_url($localized) . $m[2];
        }, $link, 1);
        return is_string($changed) ? $changed : $link;
    }

    /**
 * The language the site-wide comments feed has to be limited to, '' when it is not limited.
 *
 * Only the comments feed WP_Query builds with a fixed JOIN and WHERE (the one that is neither a post's, an
 * archive's nor a search's: those carry the language through the post and the post query filter) and only on
 * a page of another language than the main one: the feed of the main language stays as it was.
 *
 * @param object $query The query the filter got.
 * @return string
 */
    private function comment_feed_language($query) {
        if (is_admin() || $this->should_defer_frontend_to_wpml() || !is_object($query) || !method_exists($query, 'is_main_query') || !$query->is_main_query()) {
            return '';
        }
        if (empty($query->is_comment_feed) || !empty($query->is_singular) || !empty($query->is_archive) || !empty($query->is_search)) {
            return '';
        }
        $current = $this->get_current_language();
        return ($current && $current !== $this->default_language) ? $current : '';
    }

    /**
 * JOIN of the language of the post to the comments feed query (see comment_feed_language).
 *
 * @param string $join The JOIN clause of the comments feed query.
 * @param object $query The WP_Query.
 * @return string
 */
    public function filter_comment_feed_join($join, $query = null) {
        global $wpdb;
        if ($this->comment_feed_language($query) === '' || !is_string($join)) {
            return $join;
        }
        return $join . ' ' . $wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table names
            "LEFT JOIN {$wpdb->postmeta} AS lf_comment_lang ON ( lf_comment_lang.post_id = {$wpdb->posts}.ID AND lf_comment_lang.meta_key = %s )", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- core table names
            '_langforge_language'
        );
    }

    /**
 * WHERE of the comments feed query: the comments of the posts of the language, or of posts without one
 * (the same rule as the posts of that language, see filter_posts_by_language).
 *
 * @param string $where The WHERE clause of the comments feed query.
 * @param object $query The WP_Query.
 * @return string
 */
    public function filter_comment_feed_where($where, $query = null) {
        global $wpdb;
        $language = $this->comment_feed_language($query);
        if ($language === '' || !is_string($where)) {
            return $where;
        }
        return $where . ' ' . $wpdb->prepare('AND ( lf_comment_lang.meta_value = %s OR lf_comment_lang.meta_value IS NULL )', $language);
    }

    /**
 * Keep the language of the page in the addresses built for wp-login.php.
 *
 * wp-login.php?lang=es shows its form in Spanish, but the action of the form, the link to the login
 * screen, the link to reset a password in the email and the like are built by WordPress with
 * site_url / network_site_url and know nothing of ?lang=: the POST, the screen "check your email"
 * and the email itself came in the language of the site. The directory format cannot help here
 * (wp-login.php is a file, there is no /es/wp-login.php), so ?lang= is the way for every URL format; the
 * early language of the core reads it on the next request.
 *
 * Only for an address whose path is wp-login.php, only on a page in a language other than the
 * default, never in wp-admin or under WPML, and never for an address that already names a language.
 * The rest of the address is not touched.
 *
 * @param string $url Address built by WordPress.
 * @param string $path Path given to site_url.
 * @param string $scheme Scheme given to site_url.
 * @param int|null $blog_id Site of the address; null for the current one.
 * @return string
 */
    public function filter_login_site_url($url, $path = '', $scheme = null, $blog_id = null) {
        if ($blog_id !== null && (int) $blog_id !== get_current_blog_id()) {
            return $url;
        }
        return $this->login_address_in_page_language($url, $path);
    }

    /**
 * The same on multisite, where network_site_url builds the address of wp-login.php itself.
 *
 * @param string $url Address built by WordPress.
 * @param string $path Path given to network_site_url.
 * @param string|null $scheme Scheme given to network_site_url.
 * @return string
 */
    public function filter_login_network_site_url($url, $path = '', $scheme = null) {
        return $this->login_address_in_page_language($url, $path);
    }

    /**
 * Keep the language of the page in the redirects wp-login.php makes to itself.
 *
 * After a registration and after a request for a new password WordPress redirects to the relative
 * address "wp-login.php?checkemail=registered" (confirm): no site_url, no ?lang=, and the screen
 * "check your email" came in the language of the site. Only on wp-login.php and only to the login
 * screen of this site: the redirect after a login (wp-admin, a page of the site given as redirect_to)
 * and every redirect to another host are left as they are.
 *
 * @param string $location Address of the redirect.
 * @param int $status HTTP status.
 * @return string
 */
    public function filter_login_redirect($location, $status = 302) {
        if (!is_string($location) || ($GLOBALS['pagenow'] ?? '') !== 'wp-login.php') {
            return $location;
        }
        $site_host = (string) wp_parse_url(site_url(), PHP_URL_HOST);
        if (!LANGFORGE_Url_Helper::is_login_address($location, $site_host)) {
            return $location;
        }
        return LANGFORGE_Url_Helper::with_language_arg($location, $this->login_language());
    }

    private function login_address_in_page_language($url, $path) {
        if (!is_string($url) || !is_string($path) || strpos($path, 'wp-login.php') === false
            || !LANGFORGE_Url_Helper::is_login_address($path)) {
            return $url;
        }
        return LANGFORGE_Url_Helper::with_language_arg($url, $this->login_language());
    }

    /**
 * The language to write into the addresses of wp-login.php: that of the page when it is not the
 * language of the site, '' (leave the addresses alone) in every other case.
 *
 * @return string
 */
    private function login_language() {
        if (is_admin() || $this->should_defer_frontend_to_wpml()) {
            return '';
        }
        $code = $this->get_current_language();
        if ($code === $this->default_language || !isset($this->get_active_languages()[$code])) {
            return '';
        }
        return (string) $code;
    }

    public function get_url_format() {
        return get_option('langforge_url_format', 'directory');
    }

    /**
 * Whether LangForge is currently building a localized URL internally
 * (get_language_url / localize_url). Other URL-rewriting filters check this
 * to avoid interfering with — or recursing into — that work (e.g. the
 * permalink-to-current-language remap must not touch the switcher's own
 * per-language links).
 */
    public function is_building_url() {
        return $this->in_url_filter;
    }

    /**
 * home_url with our own language localization suppressed.
 *
 * filter_home_url rewrites the bare site root to the language being
 * viewed, so on an /es/ page `home_url('/')` returns `.../es/`. That is
 * right for theme "Home" links, but wrong as the *base* for permalink
 * rewriting: code that does `strpos($permalink, home_url('/')) === 0` to
 * find a post's path stops matching on every non-default-language page,
 * and the language prefix is then silently never applied.
 *
 * @param string $path Path appended to the site root.
 * @return string Unlocalized home URL.
 */
    public function get_raw_home_url($path = '/') {
        $prev = $this->in_url_filter;
        $this->in_url_filter = true;
        try {
            return home_url($path);
        } finally {
            $this->in_url_filter = $prev;
        }
    }

    /**
 * Get translatable post types from settings
 */
    public static function get_translatable_post_types() {
        $saved = get_option('langforge_translatable_post_types', []);

        // (2026-05-02): LearnDash CPTs (sfwd-courses / -lessons / -topic /
        // -quiz) are STRUCTURAL on a LearnDash site — translating posts and pages
        // without them leaves the course hierarchy un-translatable, which is
        // never what a LearnDash site owner wants. Even when the user has an
        // explicit saved list (typically because they configured Settings →
        // Translatable post types when first setting LangForge up, before
        // LearnDash was installed or noticed), force-include these so the
        // language metabox + AI Translate actions appear on Course/Lesson/Topic/
        // Quiz edit screens. Tester's complaint: "no LangForge translation block
        // in the sidebar" was caused by sfwd-courses missing from the saved list.
        $is_learndash_active = defined('LEARNDASH_VERSION')
            || class_exists('SFWD_LMS')
            || class_exists('LearnDash_Settings_Section');
        $is_woocommerce_active = defined('WC_VERSION')
            || class_exists('WooCommerce')
            || function_exists('WC');
        // v8 (2026-05-03): adding sfwd-question. Without it, quiz questions
        // are stuck in the source language and the EN quiz translation has no way
        // to surface its question pool. quiz_id is the parent-pointer remap on
        // sfwd-question — see copy_learndash.
        $ld_cpts = ['sfwd-courses', 'sfwd-lessons', 'sfwd-topic', 'sfwd-quiz', 'sfwd-question'];
        $forced_cpts = $ld_cpts;
        if ($is_woocommerce_active) {
            $forced_cpts[] = 'product';
        }

        if (!empty($saved)) {
            if ($is_learndash_active || $is_woocommerce_active) {
                foreach ($forced_cpts as $cpt) {
                    if (($cpt === 'product' || $is_learndash_active) && !in_array($cpt, $saved, true)) {
                        $saved[] = $cpt;
                    }
                }
            }
            /** This filter is the documented extension point; see KB_LANG_FORGE.md. */
            return apply_filters('langforge_translatable_post_types', $saved);
        }
        // Fallback: post + page + all public custom post types (excluding 'attachment')
        $types = get_post_types(['public' => true, '_builtin' => false], 'names');
        $merged = array_unique(array_merge(['post', 'page'], array_values($types)));
        // Defensive — if LearnDash registers its CPTs late, the public-types
        // sweep above might miss them on this request. Add explicitly.
        if ($is_learndash_active) {
            foreach ($ld_cpts as $cpt) {
                if (!in_array($cpt, $merged, true)) {
                    $merged[] = $cpt;
                }
            }
        }
        if ($is_woocommerce_active && !in_array('product', $merged, true)) {
            $merged[] = 'product';
        }
        return apply_filters('langforge_translatable_post_types', $merged);
    }
    
    /**
 * The site's own language as a one-entry set, code => catalogue entry carrying
 * the site's exact locale. A fresh install starts from it instead of a fixed
 * ru + en pair, which turned every English site Russian on first activation;
 * keeping the exact locale keeps an en_GB or pt_BR site's <html lang> as it was.
 */
    public static function site_language() {
        static $cache = [];
        $locale = function_exists('get_locale') ? (string) get_locale() : '';
        if (isset($cache[$locale])) {
            return $cache[$locale];
        }
        $catalog = self::get_available_languages();
        $code    = '';
        foreach ($catalog as $candidate => $language) {
            if (($language['locale'] ?? '') === $locale) {
                $code = $candidate;
                break;
            }
        }
        if ($code === '') {
            $part = strtolower((string) strtok($locale, '_'));
            $code = isset($catalog[$part]) ? $part : 'en';
        }
        return $cache[$locale] = [$code => array_merge($catalog[$code], ['locale' => $locale !== '' ? $locale : $catalog[$code]['locale']])];
    }

    public static function site_language_code() {
        return (string) key(self::site_language());
    }

    public static function get_available_languages() {
        return [
            // European — West
            'en'    => ['name' => 'English',              'native_name' => 'English',              'flag' => 'gb', 'locale' => 'en_US'],
            'de'    => ['name' => 'German',               'native_name' => 'Deutsch',              'flag' => 'de', 'locale' => 'de_DE'],
            'fr'    => ['name' => 'French',               'native_name' => 'Français',             'flag' => 'fr', 'locale' => 'fr_FR'],
            'es'    => ['name' => 'Spanish',              'native_name' => 'Español',              'flag' => 'es', 'locale' => 'es_ES'],
            'it'    => ['name' => 'Italian',              'native_name' => 'Italiano',             'flag' => 'it', 'locale' => 'it_IT'],
            'pt'    => ['name' => 'Portuguese',           'native_name' => 'Português',            'flag' => 'pt', 'locale' => 'pt_PT'],
            'pt_BR' => ['name' => 'Portuguese (Brazil)',  'native_name' => 'Português (Brasil)',   'flag' => 'br', 'locale' => 'pt_BR'],
            'nl'    => ['name' => 'Dutch',                'native_name' => 'Nederlands',           'flag' => 'nl', 'locale' => 'nl_NL'],
            'ca'    => ['name' => 'Catalan',              'native_name' => 'Català',               'flag' => 'es', 'locale' => 'ca'],
            'eu'    => ['name' => 'Basque',               'native_name' => 'Euskara',              'flag' => 'es', 'locale' => 'eu'],
            'gl'    => ['name' => 'Galician',             'native_name' => 'Galego',               'flag' => 'es', 'locale' => 'gl_ES'],
            'cy'    => ['name' => 'Welsh',                'native_name' => 'Cymraeg',              'flag' => 'gb', 'locale' => 'cy'],
            'ga'    => ['name' => 'Irish',                'native_name' => 'Gaeilge',              'flag' => 'ie', 'locale' => 'ga'],
            // European — Nordic
            'sv'    => ['name' => 'Swedish',              'native_name' => 'Svenska',              'flag' => 'se', 'locale' => 'sv_SE'],
            'da'    => ['name' => 'Danish',               'native_name' => 'Dansk',                'flag' => 'dk', 'locale' => 'da_DK'],
            'no'    => ['name' => 'Norwegian',            'native_name' => 'Norsk',                'flag' => 'no', 'locale' => 'nb_NO'],
            'fi'    => ['name' => 'Finnish',              'native_name' => 'Suomi',                'flag' => 'fi', 'locale' => 'fi'],
            'is'    => ['name' => 'Icelandic',            'native_name' => 'Íslenska',             'flag' => 'is', 'locale' => 'is_IS'],
            // European — East / Slavic
            'ru'    => ['name' => 'Russian',              'native_name' => 'Русский',              'flag' => 'ru', 'locale' => 'ru_RU'],
            'uk'    => ['name' => 'Ukrainian',            'native_name' => 'Українська',           'flag' => 'ua', 'locale' => 'uk'],
            'pl'    => ['name' => 'Polish',               'native_name' => 'Polski',               'flag' => 'pl', 'locale' => 'pl_PL'],
            'cs'    => ['name' => 'Czech',                'native_name' => 'Čeština',              'flag' => 'cz', 'locale' => 'cs_CZ'],
            'sk'    => ['name' => 'Slovak',               'native_name' => 'Slovenčina',           'flag' => 'sk', 'locale' => 'sk_SK'],
            'sl'    => ['name' => 'Slovenian',            'native_name' => 'Slovenščina',          'flag' => 'si', 'locale' => 'sl_SI'],
            'hr'    => ['name' => 'Croatian',             'native_name' => 'Hrvatski',             'flag' => 'hr', 'locale' => 'hr_HR'],
            'bs'    => ['name' => 'Bosnian',              'native_name' => 'Bosanski',             'flag' => 'ba', 'locale' => 'bs_BA'],
            'sr'    => ['name' => 'Serbian',              'native_name' => 'Српски',               'flag' => 'rs', 'locale' => 'sr_RS'],
            'mk'    => ['name' => 'Macedonian',           'native_name' => 'Македонски',           'flag' => 'mk', 'locale' => 'mk_MK'],
            'bg'    => ['name' => 'Bulgarian',            'native_name' => 'Български',            'flag' => 'bg', 'locale' => 'bg_BG'],
            'ro'    => ['name' => 'Romanian',             'native_name' => 'Română',               'flag' => 'ro', 'locale' => 'ro_RO'],
            // European — Other
            'el'    => ['name' => 'Greek',                'native_name' => 'Ελληνικά',             'flag' => 'gr', 'locale' => 'el'],
            'hu'    => ['name' => 'Hungarian',            'native_name' => 'Magyar',               'flag' => 'hu', 'locale' => 'hu_HU'],
            'et'    => ['name' => 'Estonian',             'native_name' => 'Eesti',                'flag' => 'ee', 'locale' => 'et_EE'],
            'lv'    => ['name' => 'Latvian',              'native_name' => 'Latviešu',             'flag' => 'lv', 'locale' => 'lv_LV'],
            'lt'    => ['name' => 'Lithuanian',           'native_name' => 'Lietuvių',             'flag' => 'lt', 'locale' => 'lt_LT'],
            'sq'    => ['name' => 'Albanian',             'native_name' => 'Shqip',                'flag' => 'al', 'locale' => 'sq_AL'],
            'mt'    => ['name' => 'Maltese',              'native_name' => 'Malti',                'flag' => 'mt', 'locale' => 'mt_MT'],
            // Middle East / West Asia
            'ar'    => ['name' => 'Arabic',               'native_name' => 'العربية',              'flag' => 'sa', 'locale' => 'ar',    'rtl' => 1],
            'he'    => ['name' => 'Hebrew',               'native_name' => 'עברית',                'flag' => 'il', 'locale' => 'he_IL', 'rtl' => 1],
            'tr'    => ['name' => 'Turkish',              'native_name' => 'Türkçe',               'flag' => 'tr', 'locale' => 'tr_TR'],
            'fa'    => ['name' => 'Persian',              'native_name' => 'فارسی',                'flag' => 'ir', 'locale' => 'fa_IR', 'rtl' => 1],
            'ku'    => ['name' => 'Kurdish',              'native_name' => 'Kurdî',                'flag' => 'iq', 'locale' => 'ku',    'rtl' => 1],
            'az'    => ['name' => 'Azerbaijani',          'native_name' => 'Azərbaycan',           'flag' => 'az', 'locale' => 'az'],
            'hy'    => ['name' => 'Armenian',             'native_name' => 'Հայերեն',              'flag' => 'am', 'locale' => 'hy_AM'],
            'ka'    => ['name' => 'Georgian',             'native_name' => 'ქართული',              'flag' => 'ge', 'locale' => 'ka_GE'],
            // Central Asia
            'kk'    => ['name' => 'Kazakh',               'native_name' => 'Қазақ',               'flag' => 'kz', 'locale' => 'kk'],
            'uz'    => ['name' => 'Uzbek',                'native_name' => "O'zbek",              'flag' => 'uz', 'locale' => 'uz_UZ'],
            // South Asia
            'hi'    => ['name' => 'Hindi',                'native_name' => 'हिन्दी',               'flag' => 'in', 'locale' => 'hi_IN'],
            'bn'    => ['name' => 'Bengali',              'native_name' => 'বাংলা',                'flag' => 'bd', 'locale' => 'bn_BD'],
            'ur'    => ['name' => 'Urdu',                 'native_name' => 'اردو',                 'flag' => 'pk', 'locale' => 'ur_PK', 'rtl' => 1],
            'pa'    => ['name' => 'Punjabi',              'native_name' => 'ਪੰਜਾਬੀ',               'flag' => 'in', 'locale' => 'pa_IN'],
            'ne'    => ['name' => 'Nepali',               'native_name' => 'नेपाली',               'flag' => 'np', 'locale' => 'ne_NP'],
            'ta'    => ['name' => 'Tamil',                'native_name' => 'தமிழ்',                'flag' => 'lk', 'locale' => 'ta_LK'],
            // East / Southeast Asia
            'zh'    => ['name' => 'Chinese (Simplified)', 'native_name' => '简体中文',              'flag' => 'cn', 'locale' => 'zh_CN'],
            'zh_TW' => ['name' => 'Chinese (Traditional)','native_name' => '繁體中文',             'flag' => 'tw', 'locale' => 'zh_TW'],
            'ja'    => ['name' => 'Japanese',             'native_name' => '日本語',               'flag' => 'jp', 'locale' => 'ja'],
            'ko'    => ['name' => 'Korean',               'native_name' => '한국어',               'flag' => 'kr', 'locale' => 'ko_KR'],
            'vi'    => ['name' => 'Vietnamese',           'native_name' => 'Tiếng Việt',          'flag' => 'vn', 'locale' => 'vi'],
            'th'    => ['name' => 'Thai',                 'native_name' => 'ไทย',                  'flag' => 'th', 'locale' => 'th'],
            'id'    => ['name' => 'Indonesian',           'native_name' => 'Bahasa Indonesia',    'flag' => 'id', 'locale' => 'id_ID'],
            'ms'    => ['name' => 'Malay',                'native_name' => 'Bahasa Melayu',       'flag' => 'my', 'locale' => 'ms_MY'],
            'mn'    => ['name' => 'Mongolian',            'native_name' => 'Монгол',              'flag' => 'mn', 'locale' => 'mn_MN'],
            // Africa
            'sw'    => ['name' => 'Swahili',              'native_name' => 'Kiswahili',           'flag' => 'ke', 'locale' => 'sw_KE'],
            'so'    => ['name' => 'Somali',               'native_name' => 'Soomaali',            'flag' => 'so', 'locale' => 'so_SO'],
            'zu'    => ['name' => 'Zulu',                 'native_name' => 'isiZulu',             'flag' => 'za', 'locale' => 'zu_ZA'],
        ];
    }
    
    // Activation
    public static function activate() {
        global $wpdb;
        
        $charset_collate = $wpdb->get_charset_collate();
        
        // Translations table
        $table_translations = $wpdb->prefix . 'langforge_translations';
        $sql_translations = "CREATE TABLE $table_translations (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            element_id bigint(20) unsigned NOT NULL,
            element_type varchar(60) NOT NULL DEFAULT 'post',
            translation_group bigint(20) unsigned NOT NULL,
            language_code varchar(10) NOT NULL,
            source_language_code varchar(10) DEFAULT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY element_language (element_id, element_type, language_code),
            KEY translation_group (translation_group),
            KEY language_code (language_code)
        ) $charset_collate;";
        
        // Strings table. The domain and the name of a string are compared byte for byte (<charset>_bin): gettext and
        // WooCommerce tell "Size" from "size" and "Résumé" from "Resume", and under the collation of an ordinary site
        // (utf8mb4_unicode_ci) the unique key does not, so the second string was never listed and a lookup answered
        // with the translation of the other one. An existing table gets the same through
        // LANGFORGE_Schema::migrate_strings_key, because dbDelta does not compare collations.
        if (!class_exists('LANGFORGE_Schema')) { require_once LANGFORGE_PLUGIN_DIR . 'includes/class-schema.php'; }
        $strings_key_charset = LANGFORGE_Schema::strings_key_charset_clause();
        $table_strings = $wpdb->prefix . 'langforge_strings';
        $sql_strings = "CREATE TABLE $table_strings (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            string_domain varchar(160){$strings_key_charset} NOT NULL DEFAULT 'default',
            string_name varchar(160){$strings_key_charset} NOT NULL,
            string_value text NOT NULL,
            string_language varchar(10) NOT NULL,
            status tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY string_key (string_domain, string_name, string_language),
            KEY string_domain (string_domain),
            KEY string_language (string_language)
        ) $charset_collate;";
        
        require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
        dbDelta($sql_translations);
        dbDelta($sql_strings);

        $detected_languages = self::detect_existing_multilingual_languages();
        $site_language = self::site_language();
        $default_language = !empty($detected_languages['default'])
            ? $detected_languages['default']
            : (string) key($site_language);
        $active_languages = !empty($detected_languages['languages'])
            ? $detected_languages['languages']
            : $site_language;

        $has_detected_languages = !empty($detected_languages['languages']);
        $current_active_languages = get_option('langforge_active_languages', []);
        $current_default_language = get_option('langforge_default_language');
        // Bootstrap defaults: the ru + en pair versions up to 1.0.37 seeded, or the site language seeded since.
        $current_is_bootstrap_default = is_array($current_active_languages)
            && ((count($current_active_languages) === 2 && isset($current_active_languages['ru'], $current_active_languages['en']))
                || $current_active_languages === $site_language)
            && in_array($current_default_language, ['ru', 'en', (string) key($site_language), '', false, null], true);

        // Set default options. If a source multilingual plugin is present,
        // prefer its per-site language set over LangForge's bootstrap ru/en
        // defaults; otherwise re-activating on an existing WPML/Polylang site
        // can keep a stale English language that the site never used.
        if (!get_option('langforge_default_language') || ($has_detected_languages && $current_is_bootstrap_default)) {
            update_option('langforge_default_language', $default_language);
        }

        if (!get_option('langforge_active_languages') || ($has_detected_languages && $current_is_bootstrap_default)) {
            update_option('langforge_active_languages', $active_languages, false);
        }

        // "Hide default language in URL" is the expected UX — default
        // language serves from `site.com/page`, other languages from
        // `site.com/{lang}/page`. add_option only writes when the key is
        // missing, so users who already tuned this setting keep whatever
        // value they saved; only brand-new installs get the on-by-default.
        add_option('langforge_hide_default_language', '1');

        // initialize plain single-language installs only. Existing
        // WPML/Polylang sites already know the language of each post; assigning
        // every missing post to LangForge's default language here creates
        // phantom default-language translations before migration runs.
        if (!$has_detected_languages) {
            self::initialize_existing_content_language();
        }

        // Flush rewrite rules
        flush_rewrite_rules();
    }

    /**
 * Seed LangForge language options from a pre-existing WPML or Polylang site.
 *
 * Activation runs before the admin has a chance to open Migration. If we
 * fall back to the generic ru/en pair here, the dashboard and initial
 * _lf_language bootstrap start from the wrong language set on imported
 * client sites.
 */
    private static function detect_existing_multilingual_languages() {
        $wpml = self::detect_wpml_languages_for_activation();
        if (!empty($wpml['languages'])) {
            return $wpml;
        }

        $pll = self::detect_polylang_languages_for_activation();
        if (!empty($pll['languages'])) {
            return $pll;
        }

        return ['default' => '', 'languages' => []];
    }

    private static function language_option_from_meta($code, $meta = []) {
        $available = self::available_languages_catalog();
        $code = sanitize_key((string) $code);
        $catalog = $available[$code] ?? [];

        $name = '';
        $native = '';
        $locale = '';
        $flag = '';

        if (is_array($meta)) {
            $name = $meta['name'] ?? $meta['english_name'] ?? $meta['translated_name'] ?? '';
            $native = $meta['native_name'] ?? $meta['native'] ?? $meta['display_name'] ?? '';
            $locale = $meta['locale'] ?? $meta['default_locale'] ?? '';
            $flag = $meta['flag'] ?? '';
        } elseif (is_object($meta)) {
            $name = $meta->name ?? $meta->english_name ?? $meta->translated_name ?? '';
            $native = $meta->native_name ?? $meta->native ?? $meta->display_name ?? '';
            $locale = $meta->locale ?? $meta->default_locale ?? '';
            $flag = $meta->flag ?? '';
        }

        $name = $name ?: ($catalog['name'] ?? strtoupper($code));
        $native = $native ?: ($catalog['native_name'] ?? $name);
        $locale = $locale ?: ($catalog['locale'] ?? $code);
        $flag = $flag ?: ($catalog['flag'] ?? substr($code, 0, 2));

        return [
            'name'             => sanitize_text_field($name),
            'native_name'      => sanitize_text_field($native),
            'flag'             => sanitize_key($flag),
            'locale'           => sanitize_text_field($locale),
            'show_in_switcher' => true,
        ];
    }

    private static function detect_wpml_languages_for_activation() {
        global $wpdb;

        $default = '';
        $real_wpml_active = self::is_wpml_active_for_activation();
        if ($real_wpml_active && has_filter('wpml_default_language')) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            $filtered_default = apply_filters('wpml_default_language', null); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            if (is_string($filtered_default) && $filtered_default !== '') {
                $default = sanitize_key($filtered_default);
            }
        }

        $active = [];
        if ($real_wpml_active && has_filter('wpml_active_languages')) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            $filtered = apply_filters('wpml_active_languages', null); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            if (is_array($filtered)) {
                foreach ($filtered as $key => $lang) {
                    $code = is_array($lang)
                        ? ($lang['language_code'] ?? $lang['code'] ?? $key)
                        : (is_object($lang) ? ($lang->language_code ?? $lang->code ?? $key) : $key);
                    $code = sanitize_key((string) $code);
                    if ($code) $active[$code] = $lang;
                }
            }
        }

        $settings = get_option('icl_sitepress_settings', []);
        if (is_string($settings)) $settings = forge_safe_unserialize($settings);
        if (!$default && is_array($settings) && !empty($settings['default_language'])) {
            $default = sanitize_key($settings['default_language']);
        }

        if (empty($active) && is_array($settings) && !empty($settings['active_languages']) && is_array($settings['active_languages'])) {
            foreach ($settings['active_languages'] as $code) {
                $code = sanitize_key((string) $code);
                if ($code) $active[$code] = [];
            }
        }

        $table = $wpdb->prefix . 'icl_languages';
        $wpml_meta = [];
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WPML table existence check
            $rows = $wpdb->get_results("SELECT code, english_name, default_locale FROM {$table}"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- WPML legacy table from $wpdb->prefix; one-time activation read
            foreach ($rows as $row) {
                $wpml_meta[sanitize_key($row->code)] = [
                    'name' => $row->english_name,
                    'native_name' => $row->english_name,
                    'locale' => $row->default_locale,
                ];
            }
            if (empty($active)) {
                $codes = $wpdb->get_col("SELECT code FROM {$table} WHERE active = 1"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- WPML legacy table from $wpdb->prefix; one-time activation read
                foreach ($codes as $code) {
                    $code = sanitize_key((string) $code);
                    if ($code) $active[$code] = [];
                }
            }
        }

        $languages = [];
        foreach ($active as $code => $meta) {
            $merged = is_array($meta) ? array_merge($wpml_meta[$code] ?? [], $meta) : ($wpml_meta[$code] ?? $meta);
            $languages[$code] = self::language_option_from_meta($code, $merged);
        }

        return ['default' => $default, 'languages' => $languages];
    }

    private static function is_wpml_active_for_activation() {
        $active_plugins = get_option('active_plugins', []);
        if (!is_array($active_plugins)) $active_plugins = [];
        if (in_array('sitepress-multilingual-cms/sitepress.php', $active_plugins, true)) {
            return true;
        }

        if (is_multisite()) {
            $network_plugins = get_site_option('active_sitewide_plugins', []);
            return is_array($network_plugins)
                && isset($network_plugins['sitepress-multilingual-cms/sitepress.php']);
        }

        return false;
    }

    private static function detect_polylang_languages_for_activation() {
        global $wpdb;

        $options = get_option('polylang', []);
        if (is_string($options)) $options = forge_safe_unserialize($options);
        $default = is_array($options) && !empty($options['default_lang'])
            ? sanitize_key($options['default_lang'])
            : '';

        $terms = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- core table; one-time activation read
            "SELECT t.term_id, t.slug, t.name, tt.description
             FROM {$wpdb->terms} t
             JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
             WHERE tt.taxonomy = 'language'"
        );

        $languages = [];
        foreach ($terms as $term) {
            $meta = forge_safe_unserialize($term->description);
            if (!is_array($meta)) {
                $meta = get_term_meta($term->term_id, '_pll_language', true);
                if (is_string($meta)) $meta = forge_safe_unserialize($meta);
            }
            $code = sanitize_key($term->slug);
            $languages[$code] = self::language_option_from_meta($code, [
                'name' => $term->name,
                'native_name' => $term->name,
                'locale' => is_array($meta) ? ($meta['locale'] ?? $code) : $code,
                'flag' => is_array($meta) ? ($meta['flag_code'] ?? ($meta['flag'] ?? $code)) : $code,
            ]);
        }

        if (!$default && !empty($languages)) {
            $default = (string) array_key_first($languages);
        }

        return ['default' => $default, 'languages' => $languages];
    }

    private static function available_languages_catalog() {
        return self::get_available_languages();
    }

    /**
 * Assign default language to all existing posts/pages missing _lf_language.
 * Runs on activation and can be called manually for repair.
 */
    public static function initialize_existing_content_language() {
        global $wpdb;

        $default_lang = get_option('langforge_default_language', self::site_language_code());
        $translatable = self::get_translatable_post_types();
        if (empty($translatable)) return;

        $type_in = implode(',', array_fill(0, count($translatable), '%s'));

        // Find all published/draft posts of translatable types that have NO _lf_language
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Core tables; IN built from %s placeholders, values are %-prepared.
        $posts_without_lang = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time backfill scan; not cacheable.
            "SELECT p.ID, p.post_type FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_langforge_language'
            WHERE p.post_type IN ($type_in) AND p.post_status IN ('publish', 'draft')
            AND pm.meta_value IS NULL
            ORDER BY p.ID ASC",
            ...$translatable
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

        if (empty($posts_without_lang)) return;

        $table = $wpdb->prefix . 'langforge_translations';
        $max_group = (int) $wpdb->get_var("SELECT MAX(translation_group) FROM $table"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.

        foreach ($posts_without_lang as $post) {
            update_post_meta($post->ID, '_langforge_language', $default_lang);

            // Check if already in translations table
            $exists = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                "SELECT id FROM $table WHERE element_id = %d AND element_type = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
                $post->ID, $post->post_type
            ));

            if (!$exists) {
                $max_group++;
                $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                    'element_id' => $post->ID,
                    'element_type' => $post->post_type,
                    'translation_group' => $max_group,
                    'language_code' => $default_lang,
                    'source_language_code' => null,
                ]);
            }
        }
    }
}
