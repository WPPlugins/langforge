<?php
/**
 * Post Translation class - manages post/page translations
 * 
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

// The failure log of the background machine translation: used by the box, the column and the link below.
require_once __DIR__ . '/class-translation-failures.php';
require_once __DIR__ . '/class-part-cache.php';
// A translation the credits stopped in the middle of: the paid parts are kept, the translation stays a draft.
require_once __DIR__ . '/class-partial-translation.php';
require_once __DIR__ . '/class-ai-budget-gate.php';
// The copy of an Elementor tree gets its element IDs there (LANGFORGE_Elementor_Integration::with_fresh_element_ids).
require_once __DIR__ . '/class-elementor-integration.php';

// IDE hints for autoloaded classes
if (false) {
    class LANGFORGE_Core {}
    class LANGFORGE_ACF_Integration {}
}

class LANGFORGE_Post_Translation {

    /**
 * Seconds to wait before the first queued machine translation fires, and
 * the gap between consecutive ones in the same run. Ten languages must not
 * all hit the translation API in the same second.
 */
    const MT_QUEUE_DELAY   = 30;
    const MT_QUEUE_STAGGER = 15;

    /**
 * Post meta that holds the canonical URL typed in for a page, in the five SEO plugins
 * that keep it there: Yoast SEO, Rank Math, SEOPress, The SEO Framework and Rank Forge
 * (of this suite: it prints that canonical itself and takes this plugin's own canonical
 * off the page, so a copy would name the source page as the canonical one).
 *
 * It is the answer given for the source page. On a translation made from it the same
 * value says "this page is a copy of the source", and the translation drops out of
 * the results. Every routine that copies the meta of a source page to a translation
 * leaves these keys out (see source_only_meta_keys).
 */
    const CANONICAL_META_KEYS = [
        '_yoast_wpseo_canonical',
        'rank_math_canonical_url',
        '_seopress_robots_canonical',
        '_genesis_canonical_uri',
        '_rankforge_canonical_url',
    ];

    /**
 * Post meta in which SEOPress keeps the redirect of a page (the "Redirections" tab of its page
 * box: on/off, the HTTP code, the target, logged-in users only, the regex and query-string
 * switches; wp-seopress inc/admin/metaboxes/admin-metaboxes.php). A translation that took them
 * over from its source would send its visitors to the target of the source. They are SEOPress's
 * own and narrow, so they stay with the source page on every site, not only where SEOPress is
 * active (the redirect of The SEO Framework is another case: see source_only_meta_keys).
 */
    const SEOPRESS_REDIRECT_META_KEYS = [
        '_seopress_redirections_enabled',
        '_seopress_redirections_enabled_regex',
        '_seopress_redirections_logged_status',
        '_seopress_redirections_type',
        '_seopress_redirections_value',
        '_seopress_redirections_param',
    ];

    private static $instance = null;
    // Reentrancy guard for the permalink-to-current-language remap: set while we
    // call get_permalink on a sibling translation, so that nested call falls
    // through to the normal own-language permalink logic instead of remapping
    // again (which could recurse on inconsistent data).
    private $localizing_permalink = false;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->init_hooks();
    }
    
    private function init_hooks() {
        // Add language meta box to posts
        add_action('add_meta_boxes', [$this, 'add_meta_boxes']);
        add_action('save_post', [$this, 'save_post_language'], 10, 2);
        add_action('post_updated', [$this, 'sync_password_to_translations'], 10, 3);
        // BUG-LANG-GLOSS-02: the classic editor shows the glossary check at the top right after a save.
        add_action('admin_notices', [$this, 'maybe_show_glossary_notice']);

        // Auto-assign default language to posts missing _lf_language
        // Catches Elementor saves, REST API creates, and any other non-metabox saves
        add_action('save_post', [$this, 'ensure_post_language'], 99, 2);
        add_action('wp_insert_post', [$this, 'ensure_post_language'], 99, 2);

        // Gutenberg sidebar
        add_action('enqueue_block_editor_assets', [$this, 'enqueue_gutenberg_sidebar']);
        
        // Register language columns, filters and views for translatable post types only 
        add_action('current_screen', [$this, 'register_post_list_hooks']);
        
        // Permalink filters for ?lang= parameter format
        add_filter('post_link', [$this, 'filter_permalink'], 10, 2);
        add_filter('page_link', [$this, 'filter_permalink'], 10, 2);
        add_filter('post_type_link', [$this, 'filter_permalink'], 10, 2);
        
        // Allow same slugs for different language posts (parameter format)
        add_filter('wp_unique_post_slug', [$this, 'allow_same_slug'], 10, 6);
        
        // AJAX handlers
        add_action('wp_ajax_langforge_create_translation', [$this, 'ajax_create_translation']);
        add_action('wp_ajax_langforge_link_translation', [$this, 'ajax_link_translation']);
        add_action('wp_ajax_langforge_unlink_translation', [$this, 'ajax_unlink_translation']);
        add_action('wp_ajax_langforge_ai_translate_post', [$this, 'ajax_ai_translate_post']);
        
        // Clean up translation records when post is deleted
        add_action('before_delete_post', [$this, 'delete_translation_record']);



        // Entry point sibling Forge plugins call to hand a post over for
        // translation: do_action('langforge/translate_post', (int) $post_id,
        // array $context). ContentForge fires it after it publishes a draft.
        add_action('langforge/translate_post', [$this, 'handle_translate_post'], 10, 2);

        // Emitter for langforge/translation_published. One hook covers the
        // manual editor, the AI path, the bulk path and the frontend editor,
        // because every one of them ends in a post moving into 'publish'.
        add_action('transition_post_status', [$this, 'maybe_emit_translation_published'], 10, 3);

        // A background machine translation that failed: the notice on the Lang screens and on the
        // source post, and its "Dismiss" button.
        LANGFORGE_Translation_Failures::init();
        LANGFORGE_Partial_Translation::init();
    }
    
    /**
 * Delete translation record when post is permanently deleted
 */
    public function delete_translation_record($post_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        // An original that is deleted takes "Finish translation" away from its translations: their marks of a partial translation go
        // (the paid parts stay kept). Read before its rows go.
        $orphans = [];
        $members = $this->get_translations($post_id);
        if (is_array($members)) {
            foreach ($members as $member) {
                if ((int) $member !== (int) $post_id && $this->get_source_post_id((int) $member) === (int) $post_id) {
                    $orphans[] = (int) $member;
                }
            }
        }

        // A post is the pair (type, ID): a term with the same number keeps its translations (BUG-LANG-SEO-03).
        $wpdb->query($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; the condition is a literal from post_row_sql; direct query intended.
            "DELETE FROM $table WHERE element_id = %d AND " . self::post_row_sql(), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from $wpdb->prefix, value is %-prepared; post_row_sql is a fixed fragment with no input.
            (int) $post_id
        ));

        // sibling posts' cached translation arrays listed this
        // deleted post — flush them so stale IDs don't leak into the next
        // get_translations call.
        $this->invalidate_all_cache();

        foreach ($orphans as $orphan) {
            LANGFORGE_Partial_Translation::unmark($orphan);
        }
    }

    /**
 * Enqueue Gutenberg sidebar script
 */
    public function enqueue_gutenberg_sidebar() {
        $languages = LANGFORGE_Core::instance()->get_active_languages();

        wp_enqueue_script(
            'avl-gutenberg-sidebar',
            LANGFORGE_PLUGIN_URL . 'assets/js/gutenberg-sidebar.js',
            ['wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-notices', 'wp-i18n', 'wp-api-fetch'],
            LANGFORGE_VERSION,
            true
        );

        wp_localize_script('avl-gutenberg-sidebar', 'langforgeGutenberg', [
            'languages' => $languages,
            'defaultLanguage' => LANGFORGE_Core::instance()->get_default_language(),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('langforge_admin_nonce'),
            // BUG-LANG-GLOSS-02: the heading of the notice shown after a save (the same string as the heading of the
            // Language box, so it has one translation). Lang does not load script translations, so the text goes
            // over from here, in the language of the admin.
            'glossaryHeading' => __('Glossary: this translation does not follow the glossary.', 'langforge'),
        ]);
    }

    /**
 * Filter permalink to add ?lang= parameter for non-default language posts
 */
    /**
 * Frontend: resolve a post/page link to the version in the language the
 * visitor is currently viewing, so header / menu navigation never silently
 * falls back to the default language. Returns the rewritten URL, or null to
 * fall through to the normal own-language permalink logic below.
 *
 * Scope is deliberately narrow:
 * - real front-end page views only — never admin / REST / AJAX / cron, and
 * never the bulk per-post enumerations that legitimately need each post's
 * own URL: feeds and sitemaps (WordPress core's `sitemap` query var and
 * Rank Forge's `rankforge_sitemap`),
 * - never while LangForge is itself building a URL (the switcher), so its
 * per-language links keep pointing at their own language.
 * Applies in every language, including the default one: a link to a page in
 * another language (e.g. a theme that resolves "About" by a fixed slug that
 * happens to belong to a non-default-language page) is remapped to the
 * sibling in the language being viewed. When no *published* translation
 * exists there, the original link is kept but the language is preserved so
 * the visitor never silently switches language.
 */
    private function localize_permalink_to_current($permalink, $post_id) {
        if ($this->localizing_permalink) {
            return null;
        }
        if (is_admin() || wp_doing_ajax()
            || (defined('REST_REQUEST') && REST_REQUEST)
            || (defined('DOING_CRON') && DOING_CRON)
            || !did_action('wp') || is_feed()
            || get_query_var('sitemap') || get_query_var('rankforge_sitemap')
            || get_query_var('lf_hreflang_sitemap')) {
            return null;
        }
        $core = LANGFORGE_Core::instance();
        if ($core->is_building_url()) {
            return null;
        }
        $current = $core->get_current_language();
        if (!$current) {
            return null;
        }
        $post_lang = get_post_meta($post_id, '_langforge_language', true);
        if (!$post_lang || $post_lang === $current) {
            return null; // untracked, or already the language being viewed
        }
        if ($this->request_is_short_address_of($post_id)) {
            return null; // /?p=<id>: the address names no language, the post names its own
        }

        $translation = $this->get_translation($post_id, $current);
        $tid = is_object($translation) ? (int) $translation->ID : (int) $translation;

        $this->localizing_permalink = true;
        try {
            if ($tid && $tid !== (int) $post_id && get_post_status($tid) === 'publish') {
                return get_permalink($tid);
            }
            // No usable translation — keep this page, stay in the visitor's language.
            return $core->localize_url($permalink, $current);
        } finally {
            $this->localizing_permalink = false;
        }
    }

    /**
 * Is the request being served the numeric address of this very post (/?p=<id>, /?page_id=<id>,
 * /?attachment_id=<id>) with no language in it?
 *
 * The short address of a translation is what WordPress itself publishes for it (wp_get_shortlink,
 * <link rel="shortlink">). It names no language, so the language of the request is the default one, and
 * core's redirect_canonical asks get_permalink of the post for the address to send the visitor to:
 * the remap of localize_permalink_to_current answered the twin in the default language, and a shared
 * short link of a Spanish page opened the English one (BUG-LANG-SUITE-02). With no language in the
 * address the language is the post's own, so the post is not remapped. An address that does name a
 * language (/en/?p=<es id>) is the visitor's choice and is served as it was.
 *
 * Only the post the address names is spared: a link to any other post of another language, the
 * menu of the same page included, is still remapped to the language being viewed.
 *
 * @param int $post_id
 * @return bool
 */
    private function request_is_short_address_of($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return false;
        }
        $named = false;
        foreach (['p', 'page_id', 'attachment_id'] as $var) {
            if ((int) get_query_var($var) === $post_id) {
                $named = true;
                break;
            }
        }
        return $named && !LANGFORGE_Core::instance()->language_known_from_start();
    }

    /**
 * Permalink of a post in ITS OWN language, never remapped to the language
 * the visitor happens to be viewing.
 *
 * Everything that enumerates a translation group for machines rather than
 * for the visitor — hreflang alternates, the hreflang sitemap, the
 * self-referential canonical — needs this. Plain get_permalink there
 * would run through localize_permalink_to_current and return the current
 * page's own URL for every language, which is exactly the contradiction
 * hreflang exists to avoid (each alternate must resolve to the page in
 * that language).
 *
 * @param int $post_id
 * @return string|false
 */
    public function get_own_language_permalink($post_id) {
        $prev = $this->localizing_permalink;
        $this->localizing_permalink = true;
        try {
            return get_permalink($post_id);
        } finally {
            $this->localizing_permalink = $prev;
        }
    }

    public function filter_permalink($permalink, $post) {
        $url_format = get_option('langforge_url_format', 'directory');

        $post_id = is_object($post) ? $post->ID : $post;

        // Follow the visitor's current language first (header/menu links must not
        // drop back to the default language). Falls through when not applicable.
        $localized = $this->localize_permalink_to_current($permalink, $post_id);
        if ($localized !== null) {
            return $localized;
        }

        $post_lang = get_post_meta($post_id, '_langforge_language', true);

        if (!$post_lang) {
            return $permalink;
        }

        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        $hide_default = get_option('langforge_hide_default_language', false);

        // Check if this post is a translation of the Front Page (fix)
        $front_page_id = (int) get_option('page_on_front');
        $is_front_page_translation = false;
        if ($front_page_id && get_option('show_on_front') === 'page') {
            $translations = $this->get_translations($front_page_id);
            if (isset($translations[$post_lang]) && (int) $translations[$post_lang] === $post_id) {
                $is_front_page_translation = true;
            }
        }

        // Don't modify URL for default language if hide option is enabled. The one page this does not hold for
        // is the front page: WordPress gives it the address of the site root only while page_on_front is that
        // very page, and on a page of another language page_on_front is its translation here (the option filter
        // translate_front_page_id), so the core permalink of the default-language front page is its slug
        // (/home/), a second address of the home page. Its address is the home of its language: the site root
        // (BUG-LANG-SEO-01). The same address for hreflang, canonical and the language switcher.
        if ($hide_default && $post_lang === $default_lang) {
            return $is_front_page_translation ? LANGFORGE_Core::instance()->get_raw_home_url('/') : $permalink;
        }

        // Always the *unlocalized* site root: on an /es/ page home_url('/')
        // returns `.../es/`, which no default-language permalink starts with —
        // the strpos test below would then fail and the language prefix would
        // never be applied to any link rendered on a non-default page.
        $home_url = LANGFORGE_Core::instance()->get_raw_home_url('/');

        // Subdomain and domain formats: a post lives on the host of its own language (es.<host>, the
        // domain mapped to es); the translation of the front page is the home of its language. The host
        // comes from the one rule of the plugin, LANGFORGE_Core::host_url_for_language, the same that
        // the switcher and the URL localizer use. The path is the plain permalink: the language is in the host.
        if ($url_format === 'subdomain' || $url_format === 'domain') {
            return LANGFORGE_Core::instance()->host_url_for_language($is_front_page_translation ? $home_url : $permalink, $post_lang);
        }

        if ($url_format === 'parameter') {
            // $hide_default and $default_lang are already read above from the keys
            // the Settings screen actually writes; re-reading them here read a
            // langforge_hide_default_lang that nothing writes and defaulted to true,
            // so the checkbox did nothing in this URL mode.
            if ($hide_default && $post_lang === $default_lang) {
                return $is_front_page_translation ? $home_url : $permalink;
            }
            if ($is_front_page_translation) {
                return add_query_arg('lang', $post_lang, $home_url);
            }
            return add_query_arg('lang', $post_lang, $permalink);
        }

        if ($url_format === 'directory') {

            // Front Page translation: just language prefix, no slug
            if ($is_front_page_translation) {
                return $home_url . $post_lang . '/';
            }

            if (strpos($permalink, $home_url) === 0) {
                $path = substr($permalink, strlen($home_url));
                // Check if already has language prefix
                $path_parts = explode('/', trim($path, '/'));
                if (!empty($path_parts[0]) && isset(LANGFORGE_Core::instance()->get_active_languages()[$path_parts[0]])) {
                    return $permalink;
                }
                return $home_url . $post_lang . '/' . $path;
            }
        }

        return $permalink;
    }
    
    /**
 * Allow same slugs for posts in different languages when using parameter format
 */
    public function allow_same_slug($slug, $post_ID, $post_status, $post_type, $post_parent, $original_slug) {
        // Allow same slugs for posts in different languages
        // Directory format: language prefix in URL prevents conflicts (/en/about/ vs /ru/about/)
        // Parameter format: ?lang= parameter differentiates posts

        // If slug was modified (e.g., -2 added), check if we can use original
        if ($slug !== $original_slug) {
            global $wpdb;
            
            // Find existing posts with the original slug
            $existing = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
                "SELECT ID FROM {$wpdb->posts} WHERE post_name = %s AND post_type = %s AND ID != %d AND post_status != 'trash'",
                $original_slug, $post_type, $post_ID
            ));
            
            if ($existing) {
                // Check if all existing posts are in different languages
                $new_post_lang = get_post_meta($post_ID, '_langforge_language', true);
                if (!$new_post_lang) {
                    // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce verified by WP core post-edit screen; slug uniqueness filter only.
                    $new_post_lang = isset($_POST['lf_language']) ? sanitize_text_field(wp_unslash($_POST['lf_language'])) : '';
                }
                
                $can_use_original = true;
                foreach ($existing as $ex_post) {
                    $ex_lang = get_post_meta($ex_post->ID, '_langforge_language', true);
                    if ($ex_lang === $new_post_lang || (empty($ex_lang) && empty($new_post_lang))) {
                        $can_use_original = false;
                        break;
                    }
                }
                
                if ($can_use_original) {
                    return $original_slug;
                }
            }
        }
        
        return $slug;
    }
    
    /**
 * Add language views filter for all public post types
 */
    /**
 * Register language columns, filters, and views only for translatable post types.
 * Runs on current_screen to know which post type we're on. 
 */
    public function register_post_list_hooks() {
        $screen = get_current_screen();
        if (!$screen) return;

        $translatable = LANGFORGE_Core::get_translatable_post_types();

        // Post list screen (edit.php)
        if ($screen->base === 'edit' && in_array($screen->post_type, $translatable, true)) {
            // Language column
            if ($screen->post_type === 'page') {
                add_filter('manage_pages_columns', [$this, 'add_language_column']);
                add_action('manage_pages_custom_column', [$this, 'render_language_column'], 10, 2);
            } else {
                add_filter('manage_posts_columns', [$this, 'add_language_column']);
                add_action('manage_posts_custom_column', [$this, 'render_language_column'], 10, 2);
            }

            // Language filter dropdown + query filter
            add_action('restrict_manage_posts', [$this, 'add_language_filter']);
            add_filter('parse_query', [$this, 'filter_posts_by_language_admin']);

            // Language views (All | Russian | English | ...)
            add_filter('views_edit-' . $screen->post_type, [$this, 'add_language_views']);
        }
    }
    
    /**
 * Add language filter links to post list views (like WPML)
 */
    public function add_language_views($views) {
        global $wpdb;
        
        $screen = get_current_screen();
        $post_type = $screen ? $screen->post_type : 'post';
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        
        if (empty($languages)) {
            return $views;
        }
        
        // Get current language filter — default to all languages
        if (isset($_GET['lf_lang']) && $_GET['lf_lang'] !== '') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter, no data mutation.
            $current_lang = sanitize_text_field(wp_unslash($_GET['lf_lang'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter, no data mutation.
        } else {
            $current_lang = '';
        }
        
        // Count posts per language — single query for all languages
        $lang_counts = [];
        $total = 0;

        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
            "SELECT pm.meta_value AS lang, COUNT(DISTINCT p.ID) AS cnt
            FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            WHERE p.post_type = %s
            AND p.post_status NOT IN ('trash','auto-draft')
            AND pm.meta_key = '_langforge_language'
            AND pm.meta_value != ''
            GROUP BY pm.meta_value",
            $post_type
        ), ARRAY_A);

        foreach ($rows as $row) {
            $lang_counts[$row['lang']] = intval($row['cnt']);
            $total += intval($row['cnt']);
        }
        // Fill missing languages with 0
        foreach ($languages as $code => $lang) {
            if (!isset($lang_counts[$code])) $lang_counts[$code] = 0;
        }
        
        // Also count posts without language set
        $no_lang_count = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_langforge_language'
            WHERE p.post_type = %s 
            AND p.post_status != 'trash'
            AND p.post_status != 'auto-draft'
            AND (pm.meta_value IS NULL OR pm.meta_value = '')",
            $post_type
        ));
        
        // Build language links HTML
        $lang_links = [];
        
        foreach ($languages as $code => $lang) {
            $url   = add_query_arg(['post_type' => $post_type, 'lf_lang' => $code], admin_url('edit.php'));
            $class = ($current_lang === $code) ? 'current' : '';
            $lang_links[] = sprintf(
                '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
                esc_url($url),
                $class,
                esc_html($lang['native_name']),
                $lang_counts[$code]
            );
        }
        
        // Add "All languages" link — shown as current when no filter is active
        $all_url = add_query_arg(['post_type' => $post_type], admin_url('edit.php'));
        $all_class = empty($current_lang) ? 'current' : '';
        $all_count = $total + $no_lang_count;
        
        array_unshift($lang_links, sprintf(
            '<a href="%s" class="%s">%s <span class="count">(%d)</span></a>',
            esc_url($all_url),
            $all_class,
            esc_html__('All languages', 'langforge'),
            $all_count
        ));
        
        // Add language links as a separate line
        if (!empty($lang_links)) {
            $views['lf_languages'] = '<span class="lf-language-filters">' . implode(' | ', $lang_links) . '</span>';
        }
        
        return $views;
    }
    
    public function add_meta_boxes() {
        // Only show language metabox for configured translatable types 
        $post_types = LANGFORGE_Core::get_translatable_post_types();

        // LearnDash hides generic sidebar postboxes on non-Page
        // tabs via CSS. LangForge still registers the canonical side
        // metabox only; admin.css re-opens this specific box across tabs.
        foreach ($post_types as $post_type) {
            add_meta_box(
                'lf_language_box',
                __('Language', 'langforge'),
                [$this, 'render_meta_box'],
                $post_type,
                'side',
                'high'
            );
        }
    }

    private function get_metabox_language_label($code, $lang) {
        $normalized = strtolower(str_replace('-', '_', (string) $code));
        $labels = [
            'en' => 'En',
            'ru' => 'Ru',
            'uz' => "O'zb",
        ];

        if (isset($labels[$normalized])) {
            return $labels[$normalized];
        }

        $parts = array_values(array_filter(explode('_', $normalized)));
        if (count($parts) > 1) {
            return ucfirst($parts[0]) . '-' . strtoupper($parts[1]);
        }

        if (!empty($parts[0])) {
            return ucfirst($parts[0]);
        }

        return !empty($lang['native_name']) ? $lang['native_name'] : (string) $code;
    }
    
    public function render_meta_box($post) {
        wp_nonce_field('langforge_save_language', 'lf_language_nonce');
        
        $current_lang = get_post_meta($post->ID, '_langforge_language', true);
        if (!$current_lang) {
            $current_lang = LANGFORGE_Core::instance()->get_default_language();
        }
        
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $translations = $this->get_translations($post->ID);
        // Languages whose background machine translation failed (entries of the source post).
        $failures = LANGFORGE_Translation_Failures::get($post->ID);
        ?>
        <?php
        // AI translation is a Pro feature — class lives in langforge-pro.
        // Ask whether the add-on runs the feature, not just whether a key is
        // cached: after a downgrade the add-on can still be active with a key
        // in lf_license_data, and is_configured alone would keep the button
        // visible (and, before the server fix in ajax_ai_translate_post,
        // actually runnable). The add-on switches the feature off the moment
        // its licence lapses, so the button hides with it.
        $ai_available = self::ai_translation_on();
        $qa_available = class_exists('LANGFORGE_Translation_QA')
            && LANGFORGE_Pro_Bridge::instance()->is_enabled('translation_qa')
            && $ai_available;
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        $is_original = ($current_lang === $default_lang);
        ?>
        <div class="lf-language-box">
            <p>
                <label for="lf_language"><strong><?php esc_html_e('Post Language:', 'langforge'); ?></strong></label>
                <?php if (class_exists('Forge_Docs_Link')) Forge_Docs_Link::render('langforge', 'translating-a-post-or-page', __('Post language', 'langforge'), __('Set which language this post is written in; switch via its translation link.', 'langforge')); ?>
                <select name="lf_language" id="lf_language" class="widefat">
                    <?php foreach ($languages as $code => $lang): ?>
                        <option value="<?php echo esc_attr($code); ?>" <?php selected($current_lang, $code); ?>>
                            <?php echo esc_html($lang['native_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </p>

            <?php
            // Find the original (source) post for this translation
            $source_post_id = null;
            $source_lang = $default_lang;
            if (!$is_original && !empty($translations)) {
                // Current post is a translation — find the original
                foreach ($translations as $t_lang => $t_id) {
                    if ($t_lang === $default_lang) {
                        $source_post_id = $t_id;
                        break;
                    }
                }
            }
            ?>

            <div class="lf-translations">
                <strong><?php esc_html_e('Translations:', 'langforge'); ?></strong>
                <?php if (class_exists('Forge_Docs_Link')) Forge_Docs_Link::render('langforge', 'linking-an-already-written-translation', __('Translations', 'langforge'), __('Create, link, or open translations of this post in other active languages.', 'langforge')); ?>

                <?php if (!$is_original && $ai_available && $source_post_id): ?>
                <!-- AI Translate button for translation posts -->
                <div style="margin:8px 0;">
                    <button type="button" class="lf-ai-translate-btn" style="width:100%;padding:8px;border-radius:6px;justify-content:center;gap:6px;font-size:14px;font-weight:600;"
                        data-source="<?php echo esc_attr($source_post_id); ?>"
                        data-target="<?php echo esc_attr($post->ID); ?>"
                        data-source-lang="<?php echo esc_attr($source_lang); ?>"
                        data-target-lang="<?php echo esc_attr($current_lang); ?>">
                        <span class="dashicons dashicons-translation" style="font-size:14px;width:14px;height:14px;"></span>
                        <?php /* translators: %s: the source language code (uppercase) the content is translated from. */ printf(esc_html__('AI Translate from %s', 'langforge'), esc_html(strtoupper($source_lang))); ?>
                        <?php echo class_exists('Forge_Wporg_Disabled_Credits') ? wp_kses( Forge_Wporg_Disabled_Credits::render_badge_html('translate_post', 'lf'), forge_kses_credit_badge() ) : ''; ?>
                    </button>
                </div>
                <?php endif; ?>

                <?php if (!$is_original && $qa_available && $source_post_id): ?>
                <!-- QA Check button for translation posts -->
                <div class="lf-qa-section" style="margin:8px 0;">
                    <button type="button" class="lf-qa-check-btn" style="width:100%;padding:8px;border-radius:6px;justify-content:center;gap:6px;font-size:14px;font-weight:600;"
                        data-original="<?php echo esc_attr($source_post_id); ?>"
                        data-translation="<?php echo esc_attr($post->ID); ?>"
                        data-source-lang="<?php echo esc_attr($source_lang); ?>"
                        data-target-lang="<?php echo esc_attr($current_lang); ?>">
                        <span class="dashicons dashicons-yes-alt" style="font-size:14px;width:14px;height:14px;"></span>
                        <?php esc_html_e('Check Quality', 'langforge'); ?>
                        <?php echo class_exists('Forge_Wporg_Disabled_Credits') ? wp_kses( Forge_Wporg_Disabled_Credits::render_badge_html('qa_check', 'lf'), forge_kses_credit_badge() ) : ''; ?>
                    </button>
                    <div class="lf-qa-results" id="lf-qa-results" style="display:none;"></div>
                </div>
                <?php endif; ?>

                <?php
                // BUG-LANG-GLOSS-02: a translation typed by hand is checked against the glossary; it only warns.
                if (!$is_original && $source_post_id) {
                    echo $this->glossary_warnings_box($this->glossary_warnings($post->ID)); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in glossary_warnings_inner.
                }
                ?>

                <?php
                // Visual Diff panel — show when source was updated after translation
                $needs_update = get_post_meta($post->ID, '_langforge_needs_update', true);
                if (!$is_original && $source_post_id && $needs_update && LANGFORGE_Pro_Bridge::instance()->is_enabled('content_diff')):
                    $updated_ago = human_time_diff(strtotime($needs_update), current_time('timestamp'));
                ?>
                <div class="lf-diff-notice" id="lf-diff-notice">
                    <div class="lf-diff-notice-header">
                        <span class="dashicons dashicons-warning" style="color:#d97706;font-size:16px;width:16px;height:16px;"></span>
                        <strong><?php echo esc_html__('Content Changed', 'langforge'); ?></strong>
                        <span class="lf-diff-ago">(<?php echo esc_html($updated_ago); ?> <?php esc_html_e('ago', 'langforge'); ?>)</span>
                    </div>
                    <div class="lf-diff-actions" style="margin:6px 0;display:flex;gap:6px;flex-wrap:wrap;">
                        <button type="button" class="button button-small" id="lf-toggle-diff" data-post-id="<?php echo esc_attr($post->ID); ?>">
                            <span class="dashicons dashicons-visibility" style="font-size:14px;width:14px;height:14px;vertical-align:text-top;"></span>
                            <?php echo esc_html__('Show Changes', 'langforge'); ?>
                        </button>
                        <button type="button" class="button button-small button-primary" id="lf-mark-current" data-post-id="<?php echo esc_attr($post->ID); ?>">
                            <span class="dashicons dashicons-yes" style="font-size:14px;width:14px;height:14px;vertical-align:text-top;"></span>
                            <?php echo esc_html__('Mark as Current', 'langforge'); ?>
                        </button>
                    </div>
                    <div class="lf-diff-container" id="lf-diff-container" style="display:none;"></div>
                </div>
                <?php
                $lf_diff_js = 'jQuery(function($){
                    // Toggle diff view
                    $(\'#lf-toggle-diff\').on(\'click\', function(){
                        var $c = $(\'#lf-diff-container\');
                        if ($c.is(\':visible\')) {
                            $c.slideUp(200);
                            return;
                        }
                        if ($c.data(\'loaded\')) {
                            $c.slideDown(200);
                            return;
                        }
                        $c.html(\'<p style="color:#64748b;font-size:14px;">Loading...</p>\').slideDown(200);
                        $.post(ajaxurl, {
                            action: \'langforge_get_content_diff\',
                            nonce: \'' . esc_html(wp_create_nonce("langforge_admin_nonce")) . '\',
                            post_id: $(this).data(\'post-id\')
                        }, function(r){
                            if (r.success) {
                                $c.html(r.data.diff_html).data(\'loaded\', true);
                            }
                        });
                    });
                    // Mark as current
                    $(\'#lf-mark-current\').on(\'click\', function(){
                        var $btn = $(this);
                        $btn.prop(\'disabled\', true).text(\'...\');
                        $.post(ajaxurl, {
                            action: \'langforge_mark_translation_current\',
                            nonce: \'' . esc_html(wp_create_nonce("langforge_admin_nonce")) . '\',
                            post_id: $btn.data(\'post-id\')
                        }, function(r){
                            if (r.success) {
                                $(\'#lf-diff-notice\').slideUp(200);
                            } else {
                                $btn.prop(\'disabled\', false).text(\'' . esc_js(__('Mark as Current', 'langforge')) . '\');
                            }
                        });
                    });
                });';
                wp_add_inline_script('lf-admin', $lf_diff_js);
                ?>
                <?php endif; ?>

                <?php
                if (!$is_original) {
                    // Q228: this translation is only partly translated (the credits ended): say so on its own screen and offer to finish it.
                    $partial_source = (int) $this->get_source_post_id($post->ID);
                    if ($partial_source > 0 && $partial_source !== (int) $post->ID) {
                        echo self::partial_note_html($partial_source, $post->ID, (string) $this->get_post_language($partial_source), (string) $current_lang); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped in partial_note_html
                    }
                }
                ?>
                <ul class="lf-translation-list">
                    <?php foreach ($languages as $code => $lang): ?>
                        <?php if ($code === $current_lang) continue; ?>
                        <?php $has_translation = isset($translations[$code]); ?>
                        <?php $full_lang_name = !empty($lang['native_name']) ? $lang['native_name'] : (!empty($lang['name']) ? $lang['name'] : $code); ?>
                        <li class="lf-translation-item <?php echo $has_translation ? 'is-linked' : 'is-empty'; ?>" data-lang="<?php echo esc_attr($code); ?>">
                            <span class="lf-lang-name" title="<?php echo esc_attr($full_lang_name); ?>" aria-label="<?php echo esc_attr($full_lang_name); ?>"><?php echo esc_html($this->get_metabox_language_label($code, $lang)); ?></span>
                            <?php if ($has_translation): ?>
                                <?php echo wp_kses_post(self::edit_link_html($translations[$code], esc_html(get_the_title($translations[$code])), ['class' => 'lf-edit-translation', 'title' => get_the_title($translations[$code])])); ?>
                                <span class="lf-translation-actions">
                                    <?php
                                    if ($is_original && isset($failures[$code])) {
                                        // The draft was kept after a failed machine translation: translate it again from here.
                                        echo self::retry_ai_button_html($post->ID, $translations[$code], $current_lang, $code, $failures[$code]); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped in retry_ai_button_html
                                    }
                                    ?>
                                    <button type="button" class="lf-unlink-btn" data-post-id="<?php echo esc_attr($post->ID); ?>" data-lang="<?php echo esc_attr($code); ?>" title="<?php esc_attr_e('Unlink', 'langforge'); ?>">×</button>
                                </span>
                                <?php if ($is_original) { echo self::partial_note_html($post->ID, $translations[$code], $current_lang, $code); } // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped in partial_note_html ?>
                            <?php else: ?>
                                <?php if (isset($failures[$code])): ?>
                                    <?php // The background translation of this language failed: say so next to its create button (it makes the draft; the AI button of the draft translates it). ?>
                                    <span class="lf-missing lf-missing--failed"><?php echo wp_kses_post(LANGFORGE_Translation_Failures::note_html($failures[$code])); ?></span>
                                <?php else: ?>
                                <span class="lf-missing"><?php esc_html_e('—', 'langforge'); ?></span>
                                <?php endif; ?>
                                <span class="lf-translation-actions">
                                    <?php if ($is_original): ?>
                                    <button type="button" class="button button-small lf-create-translation" data-post-id="<?php echo esc_attr($post->ID); ?>" data-lang="<?php echo esc_attr($code); ?>">
                                        <?php esc_html_e('+ Create', 'langforge'); ?>
                                    </button>
                                    <button type="button" class="button button-small lf-link-translation" data-post-id="<?php echo esc_attr($post->ID); ?>" data-lang="<?php echo esc_attr($code); ?>">
                                        <?php esc_html_e('Link', 'langforge'); ?>
                                    </button>
                                    <?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php
            /**
 * Fires in the Language box, after the list of translations.
 *
 * Add-ons hang their markup here: the hint of a WooCommerce product, the Live Preview buttons of Lang Forge Pro.
 * The callbacks print their own (escaped) HTML.
 *
 * @param WP_Post $post The post being edited.
 */
            do_action('langforge_meta_box_after_translations', $post);
            ?>
        </div>

        <?php
        wp_add_inline_style('lf-admin', <<<'CSS'
        .lf-language-box p{margin-bottom:12px;}
        .lf-language-box select{padding:8px 30px 8px 10px!important;border-radius:6px!important;border:1px solid #e2e8f0!important;-webkit-appearance:none!important;appearance:none!important;background-image:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 12 12'%3E%3Cpath fill='%2364748b' d='M2 4l4 4 4-4'/%3E%3C/svg%3E")!important;background-repeat:no-repeat!important;background-position:right 8px center!important;background-color:#fff!important;}
        /* Translations row uses 3-column grid — language | title/dash | actions —
 so long linked titles stay on a single line with ellipsis and never
 push buttons to wrap, and every row keeps the same visual rhythm
 regardless of which state it's in (linked / empty / original vs
 translation view). Must mirror the .lf-translation-item rules in
 admin.css because this inline block wins on specificity; keep them
 in sync. */
        .lf-translation-list{margin:10px 0 0;padding:0;list-style:none;border:1px solid #e2e8f0;border-radius:6px;overflow:hidden;}
        .lf-translation-item{margin:0;padding:8px 8px 8px 10px;background:#f8fafc;border-left:3px solid #0EC49E;border-bottom:1px solid #e2e8f0;display:grid;grid-template-columns:minmax(34px,max-content) minmax(0,1fr) auto;gap:6px;align-items:center;min-height:44px;line-height:1.4;box-sizing:border-box;transition:background .15s ease;}
        .lf-translation-item:last-child{border-bottom:none;}
        .lf-translation-item:hover{background:#F0FDF9;}
        .lf-lang-name{min-width:34px;max-width:46px;font-weight:600;font-size:13px;line-height:1.4;color:#1e293b;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
        .lf-edit-translation{font-size:14px;line-height:1.4;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:#0EC49E;text-decoration:none;}
        a.lf-edit-translation:hover{text-decoration:underline;color:#0CB38E;}
        .lf-missing{color:#94a3b8;font-size:14px;line-height:1.4;}
        .lf-translation-actions{display:inline-flex;gap:4px;align-items:center;flex-shrink:0;justify-self:end;min-width:0;}
        .lf-unlink-btn{background:#f1f5f9;color:#94a3b8;border:none;border-radius:4px;cursor:pointer;padding:0 6px;min-height:22px;line-height:20px;font-size:14px;display:inline-flex;align-items:center;justify-content:center;vertical-align:middle;box-sizing:border-box;transition:all 0.15s;}
        .lf-unlink-btn:hover{background:#fee2e2;color:#dc2626;}
        .lf-retry-ai-translate{font-size:12px;padding:0 7px;min-height:28px;line-height:26px;white-space:nowrap;}
        /* pin button height via min-height + line-height so bumped admin font-size doesn't bloat these CTAs. Mirrors admin.css rule — both must agree or the later-loaded inline declaration would win. */
        .lf-create-translation,.lf-link-translation{font-size:12px!important;padding:0 7px!important;min-height:28px!important;line-height:26px!important;border-radius:5px!important;border:1px solid #e2e8f0!important;background:#fff!important;color:#0EC49E!important;font-weight:500!important;cursor:pointer;display:inline-flex!important;align-items:center;vertical-align:middle;box-sizing:border-box;white-space:nowrap;transition:all 0.15s!important;}
        .lf-create-translation:hover,.lf-link-translation:hover{background:#F0FDF9!important;border-color:#99F6E0!important;}
        .lf-ai-translate-btn{background:linear-gradient(135deg,#0EC49E,#0A9B7C);color:#fff;border:none;border-radius:6px;cursor:pointer;padding:4px 8px;transition:all 0.15s;display:inline-flex;align-items:center;font-size:14px;}
        .lf-ai-translate-btn:hover{opacity:0.9;}
        .lf-ai-translate-btn .dashicons{font-size:14px;width:14px;height:14px;}
        .lf-ai-translate-btn.loading{opacity:0.5;pointer-events:none;}
        .lf-ai-translate-btn.loading .dashicons{animation:lf-metabox-spin 1s linear infinite;}
        .lf-credits-badge{display:inline-flex;align-items:center;gap:3px;background:rgba(255,255,255,0.25);color:#fff;font-size:14px;font-weight:600;padding:1px 5px;border-radius:3px;vertical-align:middle;margin-left:2px;letter-spacing:0.3px;opacity:0.8;white-space:nowrap;}
        .lf-credits-badge svg{width:11px;height:11px;fill:currentColor;flex-shrink:0;}
        @keyframes lf-metabox-spin{to{transform:rotate(360deg);}}
        /* QA Check styles */
        .lf-qa-check-btn{background:linear-gradient(135deg,#059669,#10b981);color:#fff;border:none;border-radius:6px;cursor:pointer;padding:4px 8px;transition:all 0.15s;display:inline-flex;align-items:center;font-size:14px;}
        .lf-qa-check-btn:hover{opacity:0.9;}
        .lf-qa-check-btn .dashicons{font-size:14px;width:14px;height:14px;}
        .lf-qa-check-btn.loading{opacity:0.5;pointer-events:none;}
        .lf-qa-check-btn.loading .dashicons{animation:lf-metabox-spin 1s linear infinite;}
        .lf-qa-score-circle{width:48px;height:48px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:16px;font-weight:700;margin:8px auto;color:#fff;}
        .lf-qa-score-high{background:linear-gradient(135deg,#059669,#10b981);}
        .lf-qa-score-medium{background:linear-gradient(135deg,#d97706,#f59e0b);}
        .lf-qa-score-low{background:linear-gradient(135deg,#dc2626,#ef4444);}
        .lf-qa-summary{text-align:center;font-size:14px;color:#64748b;margin:4px 0 8px;}
        .lf-qa-issue{padding:8px;margin:6px 0;border-radius:6px;border:1px solid #e2e8f0;background:#f8fafc;font-size:14px;}
        .lf-qa-issue-header{display:flex;align-items:center;gap:6px;margin-bottom:4px;}
        .lf-qa-severity{display:inline-block;padding:1px 6px;border-radius:3px;font-size:14px;font-weight:600;color:#fff;text-transform:uppercase;}
        .lf-qa-severity-critical{background:#dc2626;}
        .lf-qa-severity-warning{background:#d97706;}
        .lf-qa-severity-info{background:#2563eb;}
        .lf-qa-issue-type{font-size:14px;color:#94a3b8;font-weight:500;}
        .lf-qa-issue-text{color:#334155;line-height:1.4;margin:2px 0;}
        .lf-qa-issue-text strong{color:#1e293b;}
        .lf-qa-fix-btn{background:#0EC49E;color:#fff;border:none;border-radius:4px;cursor:pointer;padding:3px 8px;font-size:14px;font-weight:600;margin-top:4px;transition:all 0.15s;}
        .lf-qa-fix-btn:hover{opacity:0.85;}
        .lf-qa-fix-btn:disabled{opacity:0.5;cursor:not-allowed;}
CSS
        );
        ?>
        <?php
        $lf_switcher_js = 'jQuery(function($){
            // Language switcher: navigate to translation post when language changes
            var translations = ' . wp_json_encode(array_map('intval', $translations)) . ';
            var currentLang = ' . wp_json_encode($current_lang) . ';
            var currentPostId = ' . intval($post->ID) . ';

            // Hide languages without translations from dropdown
            $(\'#lf_language option\').each(function(){
                var code = $(this).val();
                if (code === currentLang) return; // keep current
                if (!translations[code]) {
                    $(this).remove();
                }
            });

            $(\'#lf_language\').on(\'change\', function(){
                var newLang = $(this).val();
                if (newLang === currentLang) return;

                if (translations[newLang]) {
                    window.location.href = \'post.php?post=\' + translations[newLang] + \'&action=edit&lang=\' + newLang;
                }
            });
        });';
        wp_add_inline_script('lf-admin', $lf_switcher_js);
        ?>
        <?php
    }
    
    public function save_post_language($post_id, $post) {
        if (!isset($_POST['lf_language_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['lf_language_nonce'])), 'langforge_save_language')) {
            return;
        }
        
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        
        if (!current_user_can('edit_post', $post_id)) {
            return;
        }
        
        if (isset($_POST['lf_language'])) {
            $language = sanitize_text_field(wp_unslash($_POST['lf_language']));
            $old_language = get_post_meta($post_id, '_langforge_language', true);
            
            update_post_meta($post_id, '_langforge_language', $language);
            
            // Update translation group
            $this->update_translation_record($post_id, $post->post_type, $language);
        }
    }
    
    /**
 * Auto-assign default language to any post that's missing _lf_language.
 * Runs at low priority (99) on save_post / wp_insert_post to catch Elementor,
 * REST API, and any other save path that bypasses the metabox nonce.
 */
    public function ensure_post_language($post_id, $post) {
        // Skip revisions, autosaves, nav_menu_items
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        if ($post->post_type === 'revision' || $post->post_type === 'nav_menu_item') {
            return;
        }
        if ($post->post_status === 'auto-draft' || $post->post_status === 'trash') {
            return;
        }

        // Only act on translatable post types
        $translatable = LANGFORGE_Core::get_translatable_post_types();
        if (!in_array($post->post_type, $translatable)) {
            return;
        }

        // If language is already set, nothing to do
        $existing = get_post_meta($post_id, '_langforge_language', true);
        if (!empty($existing)) {
            return;
        }

        // Assign the default language and register in translations table
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        update_post_meta($post_id, '_langforge_language', $default_lang);
        $this->update_translation_record($post_id, $post->post_type, $default_lang);
    }

    /**
 * The address of the edit screen of a post, or '' when there is none.
 *
 * WordPress answers null when the current user may not edit the post (or the post is gone) and '' when
 * its post type has no edit screen; a filter may answer anything. All of that means one thing here:
 * there is nothing to link to. Callers print no link then: never <a href="">, which points at the page
 * the user is already on, and never esc_url(null), a deprecation on PHP 8.1+.
 *
 * The one place Lang Forge and Lang Forge Pro ask WordPress for an edit address to show, and the one rule
 * for the addresses Lang Forge hands to JavaScript (AJAX and REST answers): a string or '', never null.
 *
 * @param int|string $post_id Post ID.
 * @param string $context 'display' (default): for HTML, with &amp; in the query (pass it through esc_url).
 * 'raw': for JSON and redirects, with a plain & in the query.
 * @return string The address as WordPress gives it for that context, or ''.
 */
    public static function edit_url($post_id, $context = 'display') {
        $url = get_edit_post_link((int) $post_id, $context);

        return (is_string($url) && $url !== '') ? $url : '';
    }

    /**
 * A label that links to the edit screen of a post: a link when there is a screen, and when there is none
 * the same label as plain text (or nothing at all, for a button).
 *
 * @param int|string $post_id Post ID.
 * @param string $label_html The label, already escaped.
 * @param array<string,string> $attrs Attributes, name => raw value (escaped here). The names are literals of the caller.
 * @param string $when_missing 'text' (default): the label stays, in a <span> with the same attributes
 * (bare when there are none). 'none': nothing is printed, for a button.
 * @return string HTML; print it through wp_kses_post.
 */
    public static function edit_link_html($post_id, $label_html, array $attrs = [], $when_missing = 'text') {
        $url = self::edit_url($post_id);
        if ($url === '' && $when_missing === 'none') {
            return '';
        }

        $attr_html = '';
        foreach ($attrs as $name => $value) {
            $attr_html .= ' ' . $name . '="' . esc_attr($value) . '"';
        }

        if ($url !== '') {
            return '<a href="' . esc_url($url) . '"' . $attr_html . '>' . $label_html . '</a>';
        }

        return $attr_html === '' ? $label_html : '<span' . $attr_html . '>' . $label_html . '</span>';
    }

    public function add_language_column($columns) {
        $new_columns = [];
        foreach ($columns as $key => $value) {
            $new_columns[$key] = $value;
            if ($key === 'title') {
                $new_columns['lf_language'] = __('Language', 'langforge');
            }
        }
        return $new_columns;
    }
    
    /**
 * Whether the Pro add-on runs AI translation on this site: the AI client is there and configured, and the add-on
 * reports the feature on (it switches it off the moment its licence lapses, while a key may still be cached).
 * One answer for the AI button, the retry button and the column.
 *
 * @return bool
 */
    private static function ai_translation_on() {
        return class_exists('LANGFORGE_AI_Client') && LANGFORGE_AI_Client::instance()->is_configured()
            && LANGFORGE_Pro_Bridge::instance()->is_enabled('ai_translation');
    }

    /**
 * The "Retry AI translation" button of a language whose draft was kept after a failed machine translation: it is
 * the button "AI Translate from XX" for that draft (same class, same four data attributes, so the same click
 * handler, the same AJAX action with its nonce, and the same permissions: edit_post on both posts, checked again
 * by ajax_ai_translate_post). Nothing without the Pro add-on running AI translation, and nothing for a person
 * who may not edit both posts (the handler would refuse the request).
 *
 * @param int $source_id The source post (the one the failure is recorded on).
 * @param int $target_id The kept draft.
 * @param string $source_lang Language of the source.
 * @param string $target_lang Language of the draft.
 * @param array $failure Its entry of the failure log (LANGFORGE_Translation_Failures::get).
 * @param bool $compact True in the posts list: an icon, the words only for screen readers.
 * @return string The button, every part of it escaped; '' where there is none.
 */
    private static function retry_ai_button_html($source_id, $target_id, $source_lang, $target_lang, array $failure, $compact = false) {
        if (!self::ai_translation_on() || !current_user_can('edit_post', $source_id) || !current_user_can('edit_post', $target_id) || !self::may_spend_ai_credits()) {
            return '';
        }
        $label = __('Retry AI translation', 'langforge');
        $why   = LANGFORGE_Translation_Failures::reason_text($failure['code'], !empty($failure['trial']));
        $title = $compact ? $label . ' — ' . $why : $why;

        return '<button type="button" class="' . ($compact ? 'lf-ai-translate-btn lf-retry-ai-translate lf-col-retry' : 'button button-small lf-ai-translate-btn lf-retry-ai-translate') . '"'
            . ' data-source="' . esc_attr($source_id) . '" data-target="' . esc_attr($target_id) . '"'
            . ' data-source-lang="' . esc_attr($source_lang) . '" data-target-lang="' . esc_attr($target_lang) . '"'
            . ' title="' . esc_attr($title) . '">'
            . ($compact
                ? '<span class="dashicons dashicons-update" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html($label) . '</span>'
                : esc_html($label))
            . '</button>';
    }

    /**
 * The strip of a partial translation (Q228): how far it got, what the rest needs, where credits are bought, and the
 * "Finish translation" button, which is the AI button of the draft (same class and data attributes as the retry button: the
 * same handler, the same permissions). Nothing for a translation that is not partial.
 *
 * @param int $source_id The source post.
 * @param int $target_id The translation.
 * @param string $source_lang Language of the source.
 * @param string $target_lang Language of the translation.
 * @param bool $compact True in the posts list: a mark with the words in its title and an icon button.
 * @return string Every part escaped; '' where there is nothing to say.
 */
    private static function partial_note_html($source_id, $target_id, $source_lang, $target_lang, $compact = false) {
        $entry = LANGFORGE_Partial_Translation::get($target_id);
        if ($entry === null) {
            return '';
        }
        $message = LANGFORGE_Partial_Translation::message($entry);
        // "Mark as complete" (Q228 round 5): the person finished it by hand; the mark goes without a request and without a charge.
        $complete = (!$compact && current_user_can('edit_post', $target_id))
            ? ' <button type="button" class="button button-small lf-partial-complete" data-target="' . esc_attr($target_id) . '">' . esc_html(LANGFORGE_Partial_Translation::complete_label()) . '</button>'
            : '';
        if (!$compact && LANGFORGE_Partial_Translation::edited($target_id)) {
            // Edited by hand since the paid parts were written: "Finish translation" would write nothing, so it is not offered.
            return '<span class="lf-partial-note">' . esc_html($message . ' ' . LANGFORGE_Partial_Translation::edited_message()) . $complete . '</span>';
        }
        if (!LANGFORGE_Partial_Translation::finish_available($target_id)) {
            // No AI, no add-on for what the bulk path left, or no original: no button to offer, nothing to buy; the translation may
            // be published, and the person is told to look at the text first (M4).
            $note = $message . ' ' . LANGFORGE_Partial_Translation::unavailable_message();
            return $compact ? '' : '<span class="lf-partial-note">' . esc_html($note) . $complete . '</span>';
        }
        $button  = '';
        if (current_user_can('edit_post', $source_id) && current_user_can('edit_post', $target_id)) {
            $label  = __('Finish translation', 'langforge');
            $button = '<button type="button" class="' . ($compact ? 'lf-ai-translate-btn lf-retry-ai-translate lf-col-retry' : 'button button-small lf-ai-translate-btn lf-retry-ai-translate') . '"'
                . ' data-source="' . esc_attr($source_id) . '" data-target="' . esc_attr($target_id) . '"'
                . ' data-source-lang="' . esc_attr($source_lang) . '" data-target-lang="' . esc_attr($target_lang) . '"'
                . ' title="' . esc_attr($message) . '">'
                . ($compact
                    ? '<span class="dashicons dashicons-update" aria-hidden="true"></span><span class="screen-reader-text">' . esc_html($label) . '</span>'
                    : esc_html($label))
                . '</button>';
        }
        if ($compact) {
            return $button;
        }
        $buy = '<a href="' . esc_url(LANGFORGE_Translation_Failures::BUY_CREDITS_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Buy credits', 'langforge') . '</a>';
        return '<span class="lf-partial-note">' . esc_html($message) . ' ' . $buy . ' ' . $button . $complete . '</span>';
    }

    /** @var bool Whether the meta of the translations of the rows of the list has been read (prime_column_meta). */
    private $column_meta_primed = false;

    /**
 * The password of the original goes to its translations when it changes: a translation of a page behind a password must
 * not be open to everyone at /de/... Only the original is followed (a password typed on a translation stays there).
 *
 * @param int $post_id The post that was updated.
 * @param WP_Post $post_after After the update.
 * @param WP_Post $post_before Before the update.
 */
    public function sync_password_to_translations($post_id, $post_after, $post_before) {
        $after  = isset($post_after->post_password) ? (string) $post_after->post_password : '';
        $before = isset($post_before->post_password) ? (string) $post_before->post_password : '';
        if ($after === $before || $this->get_post_language($post_id) !== LANGFORGE_Core::instance()->get_default_language()) {
            return;
        }
        foreach ((array) $this->get_translations($post_id) as $translation_id) {
            $translation_id = (int) $translation_id;
            if ($translation_id === (int) $post_id) {
                continue;
            }
            $now = get_post($translation_id);
            if ($now && (string) $now->post_password !== $after) {
                wp_update_post(['ID' => $translation_id, 'post_password' => wp_slash($after)]);
            }
        }
    }

    /**
 * The column reads the mark of a partial translation (post meta) of every translation of every row: the translations of the
 * rows of the page are read in one query, and their meta in one more (update_meta_cache), the first time the column is drawn.
 *
 * @param int $post_id The row being drawn (the rows of the main query are read with it).
 */
    private function prime_column_meta($post_id) {
        if ($this->column_meta_primed) {
            return;
        }
        $this->column_meta_primed = true;
        $rows = [(int) $post_id];
        if (isset($GLOBALS['wp_query']) && is_object($GLOBALS['wp_query']) && !empty($GLOBALS['wp_query']->posts) && is_array($GLOBALS['wp_query']->posts)) {
            foreach ($GLOBALS['wp_query']->posts as $row) {
                $rows[] = (int) (is_object($row) ? ($row->ID ?? 0) : $row);
            }
        }
        $rows = array_values(array_unique(array_filter($rows)));
        $this->preload_translations($rows);
        $ids = [];
        foreach ($rows as $row) {
            foreach ((array) $this->get_translations($row) as $member) {
                if ((int) $member !== $row) {
                    $ids[(int) $member] = (int) $member;
                }
            }
        }
        if ($ids && function_exists('update_meta_cache')) {
            update_meta_cache('post', array_values($ids));
        }
    }

    public function render_language_column($column, $post_id) {
        if ($column !== 'lf_language') {
            return;
        }

        $lang = get_post_meta($post_id, '_langforge_language', true);
        if (!$lang) {
            $lang = LANGFORGE_Core::instance()->get_default_language();
        }

        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $this->prime_column_meta($post_id);
        $translations = $this->get_translations($post_id);
        // Languages whose background machine translation failed (entries of this source post).
        $failures = LANGFORGE_Translation_Failures::get($post_id);

        // wrap pills in an inline-flex container so WooCommerce's
        // narrow product-list column doesn't collapse them into a single
        // vertical stack. With wrap + gap they flow horizontally when there
        // is room, and drop into a second line only when the column is
        // genuinely too narrow — and stay vertically aligned either way.
        echo '<span class="lf-lang-cell">';
        echo '<span class="lf-lang-badge">' . esc_html(strtoupper($lang)) . '</span>';

        // Show translation indicators with quick-create links
        foreach ($languages as $code => $info) {
            if ($code === $lang) continue;
            if (isset($translations[$code])) {
                // No edit screen for the translation (the user may not edit it): the language stays, not as a link.
                $failure = isset($failures[$code]) ? $failures[$code] : null;
                $title   = $info['native_name'] . ': ' . get_the_title($translations[$code]);
                if ($failure) {
                    // A draft kept after a failed machine translation: still a link to it, with the reason on its mark.
                    $title .= ' — ' . LANGFORGE_Translation_Failures::reason_text($failure['code'], !empty($failure['trial']));
                }
                echo wp_kses_post(self::edit_link_html($translations[$code], esc_html(strtoupper($code)) . ($failure ? LANGFORGE_Translation_Failures::mark_html($failure['code'], true, !empty($failure['trial'])) : ''), [
                    'class' => 'lf-col-trans lf-col-trans--exists' . ($failure ? ' lf-col-trans--failed' : ''),
                    'title' => $title,
                ]));
                $partial_entry = LANGFORGE_Partial_Translation::get($translations[$code]);
                if ($partial_entry !== null && !$failure) {
                    // Q228: the credits ended in the middle of it: what was paid for is in the draft; finish it from here.
                    echo '<span class="lf-col-trans lf-col-trans--failed" title="' . esc_attr(LANGFORGE_Partial_Translation::message($partial_entry)) . '">' . esc_html(sprintf('%d/%d', $partial_entry['done'], $partial_entry['total'])) . '</span>';
                    echo self::partial_note_html($post_id, $translations[$code], $lang, $code, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped in partial_note_html
                }
                if ($failure) {
                    // The draft is there and the machine translation of it failed: translate it again from here.
                    echo self::retry_ai_button_html($post_id, $translations[$code], $lang, $code, $failure, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped in retry_ai_button_html
                }
            } elseif (isset($failures[$code])) {
                // Not translated, and it is known why: a mark with the reason, not a link. There is nothing to open;
                // the create button of the Translations box of the post makes the draft.
                $why = LANGFORGE_Translation_Failures::reason_text_without_draft($failures[$code]['code'], !empty($failures[$code]['trial']));
                echo '<span class="lf-col-trans lf-col-trans--failed" title="' . esc_attr($info['native_name'] . ': ' . $why) . '">' . esc_html(strtoupper($code)) . wp_kses_post(LANGFORGE_Translation_Failures::mark_html($failures[$code]['code'], false, !empty($failures[$code]['trial']))) . '</span>';
            } else {
                $nonce = wp_create_nonce('langforge_admin_nonce');
                $create_url = add_query_arg([
                    'post_type'   => get_post_type($post_id),
                    'lf_language' => $code,
                    'lf_source'   => $post_id,
                ], admin_url('post-new.php'));
                /* translators: %s: the target language name for which to create a translation. */
                echo '<a href="' . esc_url($create_url) . '" class="lf-col-trans lf-col-trans--create" data-post-id="' . esc_attr($post_id) . '" data-lang="' . esc_attr($code) . '" data-nonce="' . esc_attr($nonce) . '" title="' . esc_attr(sprintf(__('Create %s translation', 'langforge'), $info['native_name'])) . '">+' . esc_html(strtoupper($code)) . '</a>';
            }
        }

        echo '</span>';
    }
    
    public function add_language_filter() {
        global $typenow;

        $languages = LANGFORGE_Core::instance()->get_active_languages();
        // Default to default language when no filter is explicitly set
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        if (isset($_GET['lf_lang'])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter, no data mutation.
            $current = sanitize_text_field(wp_unslash($_GET['lf_lang'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter, no data mutation.
        } else {
            $current = $default_lang;
        }
        ?>
        <select name="lf_lang">
            <option value=""><?php esc_html_e('All languages', 'langforge'); ?></option>
            <?php foreach ($languages as $code => $lang): ?>
                <option value="<?php echo esc_attr($code); ?>" <?php selected($current, $code); ?>>
                    <?php echo esc_html($lang['native_name']); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <?php
    }

    public function filter_posts_by_language_admin($query) {
        global $pagenow;

        if (!is_admin() || $pagenow !== 'edit.php') {
            return;
        }

        // Determine which language to filter by:
        // - explicit ?lf_lang=XX → use that language
        // - no param or empty → show all languages (default)
        $lang = '';
        if (isset($_GET['lf_lang']) && $_GET['lf_lang'] !== '') { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter, no data mutation.
            $lang = sanitize_text_field(wp_unslash($_GET['lf_lang'])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only admin list filter, no data mutation.
        }

        if (!empty($lang)) {
            $meta_query = $query->get('meta_query') ?: [];
            $meta_query[] = [
                'key' => '_langforge_language',
                'value' => $lang,
            ];
            $query->set('meta_query', $meta_query);
        }
    }
    
    // Translation management
    public function get_post_language($post_id) {
        $lang = get_post_meta($post_id, '_langforge_language', true);
        return $lang ?: LANGFORGE_Core::instance()->get_default_language();
    }

    public function is_language_available($language) {
        $language = sanitize_text_field((string) $language);
        return $language !== '' && LANGFORGE_Core::instance()->get_language_info($language) !== null;
    }

    public function require_language_available($language) {
        if ($this->is_language_available($language)) {
            return null;
        }

        return new WP_Error(
            'language_not_available',
            __('This language is not available on the current Lang Forge plan.', 'langforge'),
            ['status' => 403]
        );
    }
    
    public function set_post_language($post_id, $language) {
        update_post_meta($post_id, '_langforge_language', $language);
        $post_type = get_post_type($post_id);
        $this->update_translation_record($post_id, $post_type, $language);
    }
    
    /** @var array Cache for translation group lookups */
    private $group_cache = [];

    /**
 * v2: Thin wrapper — delegates to get_translations which triggers
 * the batched lazy-preload. Eliminates the old point-query pattern
 * (SELECT translation_group WHERE element_id = X) that fired whenever
 * resolve_translated_singular ran on pre_get_posts, before the 'wp'
 * preload hook had a chance to run.
 */
    public function get_translation_group($post_id) {
        $post_id = (int) $post_id;
        if (isset($this->group_cache[$post_id])) {
            return $this->group_cache[$post_id];
        }
        // Triggers lazy bulk preload — also fills $group_cache[$post_id].
        $this->get_translations($post_id);
        return $this->group_cache[$post_id] ?? null;
    }
    
    /**
 * In-memory cache for translations to avoid N+1 queries .
 * @var array
 */
    private $translations_cache = [];
    private $bulk_preloaded = false;

    /**
 * Preload translation groups for a batch of post IDs in a SINGLE query.
 * Eliminates N+1 queries when menu, sidebar, or archive loops call
 * get_translation for each post individually.
 *
 * @since 1.0.0 (fix)
 * @param int $post_ids Array of post IDs to preload.
 */
    public function preload_translations(array $post_ids) {
        if (empty($post_ids)) return;

        // Filter out already-cached IDs
        $post_ids = array_filter(array_map('intval', $post_ids), function($id) {
            return $id > 0 && !isset($this->translations_cache[$id]);
        });
        if (empty($post_ids)) return;

        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';
        $ids_str = implode(',', $post_ids);

        // Single self-join fetches both the translation groups for the
        // requested post IDs AND every sibling translation in those groups.
        // Replaces the previous two-query approach (WHERE element_id IN → then
        // WHERE translation_group IN) with one round-trip, halving the preload
        // cost for both preload_visible_translations and preload_menu_translations.
        // The table holds posts AND terms under one unique key (element_id, element_type, language_code), so a post
        // is the pair (type, ID): both sides of the join are post rows, or a post whose number equals the ID of a
        // translated category would take that category's group (BUG-LANG-SEO-03).
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from $wpdb->prefix; IN list is integer IDs cast via intval; post_row_sql is a fixed fragment with no input.
        $all_translations = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; integer IDs cast via intval.
            "SELECT t2.element_id, t2.language_code, t2.translation_group
             FROM $table t2
             INNER JOIN $table t1 ON t1.translation_group = t2.translation_group
             WHERE t1.element_id IN ($ids_str)
               AND " . self::post_row_sql('t1') . "
               AND " . self::post_row_sql('t2')
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared

        if (empty($all_translations)) {
            foreach ($post_ids as $pid) {
                $this->translations_cache[$pid] = [];
                $this->group_cache[$pid] = null;
            }
            return;
        }

        // Build translations per group
        $by_group = [];
        foreach ($all_translations as $row) {
            $by_group[(int)$row->translation_group][$row->language_code] = (int)$row->element_id;
        }

        // Cache translations + group for every post in each group
        foreach ($by_group as $group => $translations) {
            foreach ($translations as $lang => $tid) {
                $this->translations_cache[$tid] = $translations;
                $this->group_cache[$tid] = $group;
            }
        }

        // Mark posts with no translation group as empty (negative-cache)
        foreach ($post_ids as $pid) {
            if (!isset($this->translations_cache[$pid])) {
                $this->translations_cache[$pid] = [];
                $this->group_cache[$pid] = null;
            }
        }
    }

    public function get_translations($post_id) {
        $post_id = (int) $post_id;

        // Return from cache if available
        if (isset($this->translations_cache[$post_id])) {
            return $this->translations_cache[$post_id];
        }

        // v2: on first cache miss, run a batched bulk-preload covering
        // the requested $post_id plus "likely-needed" sibling posts (front
        // page, posts page, main-query posts). This catches callers that fire
        // BEFORE the 'wp' action (e.g. LANGFORGE_Core::resolve_translated_singular
        // hooked on pre_get_posts) — previously each such call produced two
        // point queries (translation_group WHERE element_id = X, then WHERE
        // translation_group = Y). Now the first miss produces ONE self-join
        // query covering the post + its likely peers, and $bulk_preloaded
        // prevents re-running the "likely-needed" scan on subsequent misses
        // (individual rare misses still fall through to a 1-row preload).
        $ids = [$post_id];
        if (!$this->bulk_preloaded) {
            $this->bulk_preloaded = true;
            global $wp_query;
            if (!empty($wp_query->posts)) {
                foreach ($wp_query->posts as $p) {
                    $ids[] = is_object($p) ? $p->ID : (int) $p;
                }
            }
            // Read raw option values WITHOUT triggering option_page_on_front /
            // option_page_for_posts filters. LANGFORGE_Core registers
            // translate_front_page_id on those filters, which itself calls
            // get_translation — a plain get_option here would cause a
            // nested lazy-preload → split the batch into extra IN(X) queries.
            // wp_load_alloptions serves the raw cached option array with no
            // per-option filter pass.
            $alloptions = function_exists('wp_load_alloptions') ? wp_load_alloptions() : [];
            $front_page = isset($alloptions['page_on_front']) ? (int) $alloptions['page_on_front'] : 0;
            $posts_page = isset($alloptions['page_for_posts']) ? (int) $alloptions['page_for_posts'] : 0;
            if ($front_page) $ids[] = $front_page;
            if ($posts_page) $ids[] = $posts_page;
        }
        $this->preload_translations(array_unique(array_filter($ids)));

        // preload_translations always populates $translations_cache for
        // every id it processed (real translations or empty negative-cache),
        // so by this point the answer is guaranteed to be in cache.
        if (isset($this->translations_cache[$post_id])) {
            return $this->translations_cache[$post_id];
        }

        // Defensive fallback (should not happen) — keep the legacy 2-query
        // path so an unexpected preload bug never breaks the public API.
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        $group = isset($this->group_cache[$post_id]) ? $this->group_cache[$post_id] : null;
        if (!$group) {
            $this->translations_cache[$post_id] = [];
            return [];
        }

        // Get all translations in this group regardless of element_type
        $results = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT element_id, language_code FROM $table WHERE translation_group = %d AND " . self::post_row_sql(), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Table name from $wpdb->prefix, value is %-prepared; post_row_sql is a fixed fragment with no input.
            $group
        ), ARRAY_A);

        $translations = [];

        foreach ($results as $row) {
            $element_id = (int) $row['element_id'];
            // Skip expensive get_post_status on frontend — trust the DB
            // Orphan cleanup runs on admin save, not on every frontend load
            $translations[$row['language_code']] = $element_id;
        }

        // Cache for all posts in this translation group
        foreach ($translations as $lang => $tid) {
            $this->translations_cache[$tid] = $translations;
        }

        return $translations;
    }
    
    public function get_translation($post_id, $language) {
        $translations = $this->get_translations($post_id);
        return $translations[$language] ?? null;
    }

    /**
 * The translation of a post in a language, but only when a visitor can open
 * it: published. A draft, pending, scheduled, private or trashed translation
 * is "no translation" here, so the caller falls back to the original exactly
 * as it does when none exists.
 *
 * get_translation answers "what is linked" and has to keep doing so: the
 * metabox, the Translation Status counters and the create/duplicate guards
 * need the drafts. Everything that puts a translation in front of a visitor
 * (homepage and WooCommerce page ids, menus, the language switcher, the cart,
 * hreflang) asks here.
 *
 * The status read goes through the post object cache, and the caller
 * normally loads the post right after (get_permalink, get_post), so
 * this costs no extra query in practice.
 *
 * @param int $post_id Any post of the translation group.
 * @param string $language Language code.
 * @return int|null Translation post ID, or null.
 */
    public function get_published_translation($post_id, $language) {
        $translation_id = $this->get_translation($post_id, $language);
        if (!$translation_id) {
            return null;
        }
        return get_post_status((int) $translation_id) === 'publish' ? (int) $translation_id : null;
    }

    /**
 * The group as get_translations returns it, minus every member that is not
 * published. For listing alternates to machines (hreflang): a draft must not
 * be announced to search engines.
 *
 * @param int $post_id Any post of the translation group.
 * @return array<string,int> language code => post ID.
 */
    public function get_published_translations($post_id) {
        $published = [];
        foreach ((array) $this->get_translations($post_id) as $language => $translation_id) {
            if (get_post_status((int) $translation_id) === 'publish') {
                $published[$language] = $translation_id;
            }
        }
        return $published;
    }

    /**
 * The translation a front resolver of a key page (homepage, Shop, Cart,
 * Checkout, My account) may put on screen: the published one or, for an
 * editor previewing it, the unpublished one.
 *
 * The Preview link of a draft translation of the homepage is the language
 * root with ?preview=true (filter_permalink folds a front page translation
 * into "/de/"). With get_published_translation alone that URL showed the
 * editor the original instead of their draft. Here a translation that is
 * not published still counts when the request carries ?preview and the user
 * can edit that very translation; a visitor, or an editor on a plain URL,
 * gets exactly what get_published_translation gives.
 *
 * Only the resolvers that build the page being previewed ask here. The
 * hreflang list, the language switcher, the menus and the sitemaps describe
 * the site to everybody and stay on get_published_translation(s).
 *
 * Preview is read from $_GET, not is_preview: these resolvers run on
 * option_page_on_front, long before the main query is parsed.
 *
 * @param int $post_id Any post of the translation group.
 * @param string $language Language code.
 * @return int|null Translation post ID, or null.
 */
    public function get_previewable_translation($post_id, $language) {
        $translation_id = $this->get_translation($post_id, $language);
        if (!$translation_id) {
            return null;
        }
        $translation_id = (int) $translation_id;
        $status         = get_post_status($translation_id);
        if ($status === 'publish') {
            return $translation_id;
        }
        return $this->may_preview($translation_id, $status) ? $translation_id : null;
    }

    /**
 * May this request see the unpublished translation as a preview? Only the
 * states WordPress itself opens in a preview for someone who can edit the
 * post (a trashed, auto-draft or deleted post is a 404 there too), and only
 * for a request that carries ?preview from a user who can edit it.
 *
 * @param int $translation_id Post ID of the translation.
 * @param string|false $status Its post status.
 * @return bool
 */
    private function may_preview($translation_id, $status) {
        return in_array($status, ['draft', 'pending', 'future', 'private'], true) && $this->editor_is_previewing($translation_id);
    }

    /**
 * Does this request carry a preview flag and belong to a user who can edit
 * the translation? Both are needed: a flag alone is a link anybody can type.
 *
 * Two flags count. ?preview is WordPress's own (the Preview button of the
 * editor). ?lf_preview is the one Lang Forge Pro's Live Preview puts on its
 * links (lf_preview=1&lf_preview_post=<id>&lf_preview_nonce=<nonce>): the
 * permalink of a draft translation of the homepage folds into /de/, and with
 * only ?preview recognised the editor opened that link and saw the original.
 * The capability is asked on the translation itself in both cases. A
 * Live Preview link that carries its nonce must carry a valid one (a stale or
 * forged link opens nothing); one without a nonce is judged by the capability
 * alone, as ?preview is.
 *
 * @param int $translation_id Post ID of the unpublished translation.
 * @return bool
 */
    private function editor_is_previewing($translation_id) {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only flags; the capability check below is what grants anything, and a Live Preview nonce, when the link has one, is verified below.
        $core_flag = isset($_GET['preview']);
        $live_flag = isset($_GET['lf_preview']);
        if (!$core_flag && !$live_flag) {
            return false;
        }
        // The page options are also read while plugins load, before pluggable.php
        // defines wp_get_current_user; current_user_can would be a fatal error.
        if (!function_exists('wp_get_current_user')) {
            return false;
        }
        if (!$this->translation_type_is_registered($translation_id)) {
            return false;
        }
        if (!current_user_can('edit_post', (int) $translation_id)) {
            return false;
        }
        if (!$core_flag && isset($_GET['lf_preview_nonce'])) {
            return (bool) wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['lf_preview_nonce'])), 'langforge_live_preview');
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return true;
    }

    /**
 * May the request being served be handed this translation?
 *
 * Published: always. Not published: not on the front of the site. The
 * exceptions are the requests that are not the front:
 * - WP-CLI;
 * - the admin side: an admin screen, admin-post.php, REST, admin-ajax.php.
 * These are judged by capability: the user must be able to edit that very
 * translation (edit_post on its ID). Being signed in is not a right, and
 * neither is is_admin: admin-post.php and admin-ajax.php are is_admin
 * for visitors and for a subscriber too (admin_post_nopriv_*,
 * wp_ajax_nopriv_*);
 * - an editor previewing it (see get_previewable_translation).
 *
 * For theme and third-party code that asks "what is the translation of this
 * post" (icl_object_id, wpml_object_id, langforge_get_translation(s)):
 * the raw get_translation(s) answers "what is linked" and keeps doing so
 * for the metabox, the counters and the create/duplicate guards.
 *
 * @param int $translation_id Post ID of a member of a translation group.
 * @return bool
 */
    public function request_may_see_translation($translation_id) {
        $translation_id = (int) $translation_id;
        $status         = get_post_status($translation_id);
        if ($status === 'publish') {
            return true;
        }
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }
        $async = (defined('REST_REQUEST') && REST_REQUEST) || (function_exists('wp_doing_ajax') && wp_doing_ajax());
        if ($async || is_admin()) {
            // Not is_user_logged_in: a subscriber is signed in too, and
            // admin-post.php / admin-ajax.php are is_admin for them.
            return function_exists('wp_get_current_user')
                && $this->translation_type_is_registered($translation_id)
                && current_user_can('edit_post', $translation_id);
        }
        return $this->may_preview($translation_id, $status);
    }

    /**
 * Is the post type of this translation registered right now?
 *
 * current_user_can('edit_post', $id) for a post whose type does not exist
 * makes WordPress say _doing_it_wrong (map_meta_cap) and judge by
 * edit_others_posts instead, so an editor was handed a draft on the way.
 * The window is wider than "before init": post, page and attachment are
 * registered on init:0, the types of other plugins later (WooCommerce's
 * product on init:5), and a post of a type whose plugin is deactivated stays
 * in the database. Whoever asks - icl_object_id, langforge_get_translation
 * - may do so on plugins_loaded or early on init. No type, no right to ask.
 *
 * Public for the REST field, which asks the same question before it asks
 * current_user_can('read_post') about a member of a translation group.
 *
 * @param int $translation_id Post ID of the translation.
 * @return bool
 */
    public function translation_type_is_registered($translation_id) {
        return post_type_exists((string) get_post_type((int) $translation_id));
    }

    /**
 * May the request be handed $member_id as an answer about $element_id?
 *
 * The element itself: always. Asked about its own language, the element is
 * the answer whatever its status (WPML does the same), so a private page an
 * editor opens on a plain URL does not lose itself. Any other member of the
 * group: as request_may_see_translation says.
 *
 * @param int $element_id Post the question is about.
 * @param int $member_id Post ID of a member of its translation group.
 * @return bool
 */
    public function request_may_see_member($element_id, $member_id) {
        return (int) $member_id === (int) $element_id || $this->request_may_see_translation($member_id);
    }

    /**
 * Loads the posts of a translation group into the object cache with one
 * query, so that the status reads of request_may_see_translation (one
 * get_post_status per member) do not cost one query per uncached member.
 * Language loops - the switcher, a menu - ask the same group again and find
 * it cached.
 *
 * @param int $post_id Any post of the translation group.
 * @return void
 */
    private function prime_group($post_id) {
        $ids = array_values(array_unique(array_map('intval', (array) $this->get_translations($post_id))));
        // function_exists: a WordPress internal, guarded where the plugin calls it
        // elsewhere (the hreflang sitemap, the admin lists); without it the lookups
        // answer as before, minus the warm-up.
        if (count($ids) > 1 && function_exists('_prime_post_caches')) {
            _prime_post_caches($ids, false, false);
        }
    }

    /**
 * get_translations for code that serves the request: members the request
 * may not see (see request_may_see_member) are left out; the element
 * asked about stays.
 *
 * @param int $post_id Any post of the translation group.
 * @return array<string,int> language code => post ID.
 */
    public function get_translations_for_request($post_id) {
        $group = (array) $this->get_translations($post_id);
        $this->prime_group($post_id);
        foreach ($group as $language => $translation_id) {
            if (!$this->request_may_see_member($post_id, $translation_id)) {
                unset($group[$language]);
            }
        }
        return $group;
    }

    /**
 * get_translation for code that serves the request: a translation the
 * request may not see is "no translation" (null). The element itself is
 * always found.
 *
 * @param int $post_id Any post of the translation group.
 * @param string $language Language code.
 * @return int|null
 */
    public function get_translation_for_request($post_id, $language) {
        $translation_id = $this->get_translation($post_id, $language);
        if (!$translation_id) {
            return null;
        }
        $this->prime_group($post_id);
        return $this->request_may_see_member($post_id, $translation_id) ? $translation_id : null;
    }

    /**
 * get_translation_id for code that serves the request (icl_object_id):
 * a translation the request may not see is answered as when there is none,
 * that is null or, with $return_original, the element itself.
 *
 * Terms are not posts and have no status: for a term type the answer is the
 * raw one.
 *
 * @param int $element_id Post or term ID.
 * @param string $element_type 'post', a post type, or a taxonomy.
 * @param string|null $language Language code; the current one when empty.
 * @param bool $return_original Return $element_id when there is no translation.
 * @return int|null
 */
    public function get_translation_id_for_request($element_id, $element_type = 'post', $language = null, $return_original = false) {
        $translation_id = $this->get_translation_id($element_id, $element_type, $language, false);
        if ($translation_id !== null) {
            if (self::is_term_element_type($element_type)) {
                return $translation_id;
            }
            $this->prime_group($element_id);
            if ($this->request_may_see_member($element_id, $translation_id)) {
                return $translation_id;
            }
        }
        return $return_original ? $element_id : null;
    }

    /**
 * How a term row of wp_langforge_translations is told from a post row: the element_type of a term is
 * "tax_<taxonomy>" (LANGFORGE_Taxonomy_Translation), the element_type of a post is its post type.
 */
    const TERM_ELEMENT_PREFIX = 'tax_';

    /**
 * SQL condition: the row is a post's, not a term's.
 *
 * The table keeps posts and terms together, and its unique key is (element_id, element_type,
 * language_code): post 7 and the category with term ID 7 are different elements. Every lookup that
 * starts from a post ID, and every join of the table on a post ID, has to carry this condition, or it
 * reads the translations of a term that has the same number (BUG-LANG-SEO-03). It has no "%" and no
 * backslash, so it can sit inside a string given to $wpdb->prepare.
 *
 * @param string $alias Alias of the table in the statement; empty for none.
 * @return string e.g. "t1.element_type" -> "LEFT(t1.element_type, 4) <> 'tax_'".
 */
    public static function post_row_sql($alias = '') {
        $column = ($alias === '' ? '' : $alias . '.') . 'element_type';
        return 'LEFT(' . $column . ', ' . strlen(self::TERM_ELEMENT_PREFIX) . ") <> '" . self::TERM_ELEMENT_PREFIX . "'";
    }

    /**
 * Is this WPML element type a taxonomy term (category, post_tag, a custom
 * taxonomy, "tax_*", a nav menu) rather than a post?
 *
 * @param mixed $element_type
 * @return bool
 */
    public static function is_term_element_type($element_type) {
        return is_string($element_type) && (
            strpos($element_type, 'tax_') === 0
            || in_array($element_type, ['category', 'post_tag', 'nav_menu'], true)
            || taxonomy_exists($element_type)
        );
    }

    /**
 * The translation of a term in a language, from the term pairs of Lang (LANGFORGE_Taxonomy_Translation).
 *
 * The pairs of terms are kept in wp_langforge_translations under the element_type "tax_<taxonomy>", apart from
 * the posts (post_row_sql), so the lookup is strictly by taxonomy: the same number under another taxonomy, or a
 * post with that number, is another element and is never answered (the "wrong translation" the WPML shim once
 * read from a table that is not told by type).
 *
 * @param int $term_id Term ID.
 * @param string $element_type A taxonomy ("category") or its WPML element type ("tax_category").
 * @param string|null $language Language code; the current one when empty.
 * @return int|null The ID of the term in that language, or null when there is none.
 */
    public function get_term_translation_id($term_id, $element_type, $language = null) {
        if (!$language) {
            $language = LANGFORGE_Core::instance()->get_current_language();
        }
        $taxonomy = (strpos($element_type, self::TERM_ELEMENT_PREFIX) === 0)
            ? substr($element_type, strlen(self::TERM_ELEMENT_PREFIX))
            : $element_type;
        if ($taxonomy === '') {
            return null;
        }
        $found = LANGFORGE_Taxonomy_Translation::instance()->get_term_translation((int) $term_id, $taxonomy, $language);
        return $found ? (int) $found : null;
    }

    public function get_translation_id($element_id, $element_type = 'post', $language = null, $return_original = false) {
        if (!$language) {
            $language = LANGFORGE_Core::instance()->get_current_language();
        }

        // A term is not a post: its pairs are the term pairs, not the group of the post that has its number.
        // 'post' is the default of the callers and never names a taxonomy: the common case asks nothing.
        if ($element_type !== 'post' && self::is_term_element_type($element_type)) {
            $term_translation = $this->get_term_translation_id($element_id, $element_type, $language);
            if ($term_translation !== null) {
                return $term_translation;
            }
            return $return_original ? $element_id : null;
        }

        $translations = $this->get_translations($element_id);
        
        if (isset($translations[$language])) {
            return $translations[$language];
        }
        
        return $return_original ? $element_id : null;
    }
    
    private function update_translation_record($post_id, $post_type, $language) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        // Check if record exists
        $existing = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT * FROM $table WHERE element_id = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $post_id, $post_type
        ));

        if ($existing) {
            // Update language
            $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                $table,
                ['language_code' => $language],
                ['id' => $existing->id]
            );
        } else {
            // Create new translation group
            $max_group = $wpdb->get_var("SELECT MAX(translation_group) FROM $table"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            $new_group = ($max_group ?: 0) + 1;

            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id,
                'element_type' => $post_type,
                'translation_group' => $new_group,
                'language_code' => $language,
            ]);
        }

        // invalidate caches for this post — we just mutated its row
        // in wp_lf_translations. Without this, a subsequent link_translations
        // call (in the same request) reads a stale group_cache[$post_id]=null
        // from an earlier get_translations hit and inserts a DUPLICATE row
        // with a second group, leaving the post in two translation_groups
        // simultaneously. The WooCommerce "Create translation" flow is the
        // canonical repro: save_post_product → sync_product_meta calls
        // get_translations(new_id) during wp_insert_post — that caches the
        // new post as "no group". update_translation_record then inserts a
        // real row, but the cache never learns about it.
        $this->invalidate_post_cache($post_id);
    }

    /**
 * Drop cached translations + group for a single post, so the next
 * get_translations call hits the DB. Call after any write to
 * wp_lf_translations that affects this post.
 */
    private function invalidate_post_cache($post_id) {
        $post_id = (int) $post_id;
        unset($this->translations_cache[$post_id]);
        unset($this->group_cache[$post_id]);
    }

    /**
 * Drop the entire in-memory cache. Use when a mutation affects a whole
 * group (merge / unlink), since the sibling posts' cached translation
 * arrays also need to forget the old group shape.
 */
    private function invalidate_all_cache() {
        $this->translations_cache = [];
        $this->group_cache = [];
        $this->bulk_preloaded = false;
    }
    
    /** @return true|WP_Error True when the links are written, an error when the database refused a write. */
    public function link_translations($post_id_1, $post_id_2) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        $failed = false; // a write the database refused (false; 0 rows changed is not a failure)

        $group1 = $this->get_translation_group($post_id_1);
        $group2 = $this->get_translation_group($post_id_2);

        if ($group1 && $group2 && (int) $group1 === (int) $group2) {
            // BUG-LANG-CLI-03: already translations of each other. Nothing to write: falling through to the
            // "no group on either post" branch made a second group and a second row for each post.
            // The cache drop and the failure log below still run, as after any link.
        } elseif ($group1 && $group2 && $group1 !== $group2) {
            // Merge groups - update all items in group2 to group1
            $failed = (false === $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                $table,
                ['translation_group' => $group1],
                ['translation_group' => $group2]
            )) || $failed;
        } elseif ($group1 && !$group2) {
            // Add post_id_2 to group1
            $lang2 = $this->get_post_language($post_id_2);
            $failed = (false === $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_2,
                'element_type' => get_post_type($post_id_2),
                'translation_group' => $group1,
                'language_code' => $lang2,
            ])) || $failed;
        } elseif (!$group1 && $group2) {
            // Add post_id_1 to group2
            $lang1 = $this->get_post_language($post_id_1);
            $failed = (false === $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_1,
                'element_type' => get_post_type($post_id_1),
                'translation_group' => $group2,
                'language_code' => $lang1,
            ])) || $failed;
        } else {
            // Create new group for both
            $max_group = $wpdb->get_var("SELECT MAX(translation_group) FROM $table"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            $new_group = ($max_group ?: 0) + 1;

            $lang1 = $this->get_post_language($post_id_1);
            $lang2 = $this->get_post_language($post_id_2);

            $failed = (false === $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_1,
                'element_type' => get_post_type($post_id_1),
                'translation_group' => $new_group,
                'language_code' => $lang1,
            ])) || $failed;

            $failed = (false === $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_2,
                'element_type' => get_post_type($post_id_2),
                'translation_group' => $new_group,
                'language_code' => $lang2,
            ])) || $failed;
        }

        // link/merge changes the group shape for every sibling in
        // both groups, not just post_id_1 / post_id_2. Nuke the whole cache
        // so subsequent get_translations calls see the fresh topology.
        $this->invalidate_all_cache();

        // A translation of that language exists now: the failed background translation is no longer news.
        if (!$failed) {
            LANGFORGE_Translation_Failures::on_linked($post_id_1, $post_id_2);
            return true;
        }
        return new WP_Error('langforge_link_failed', __('The translation could not be linked: the database refused the change.', 'langforge'));
    }
    
    public function unlink_translation($post_id, $language) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        $group = $this->get_translation_group($post_id);
        if (!$group) {
            return;
        }
        // The translation that leaves the group has no original any more: "Finish translation" cannot be used on it, so a mark of
        // a partial translation on it goes (its paid parts stay kept).
        $leaving = $this->get_translations($post_id);
        $leaving = is_array($leaving) && isset($leaving[$language]) ? (int) $leaving[$language] : 0;

        // Remove the translation from the group
        $wpdb->delete($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            'translation_group' => $group,
            'language_code' => $language,
        ]);

        // same group-wide invalidation as link_translations.
        $this->invalidate_all_cache();

        if ($leaving > 0) {
            LANGFORGE_Partial_Translation::unmark($leaving);
        }
    }
    
    /**
 * The text fields (postmeta) of the original that the AI translation of one post translates and writes into its translation:
 * key => the text of the original. Also what the fingerprint of a partial translation of that path covers (Q228 round 9,
 * fields_finish_writes): a field "Finish translation" would write over, changed by hand, is an edit.
 *
 * @param int $source_id The original.
 * @return array<string,string>
 */
    public static function meta_to_translate($source_id) {
        $source_meta = get_post_meta($source_id);
        $skip_meta = ['_edit_lock', '_edit_last', '_wp_page_template', '_langforge_language', '_langforge_source_snapshot',
                       '_langforge_needs_update', '_pingme', '_encloseme', '_rankforge_focus_keyword',
                       '_rankforge_meta_title', '_rankforge_meta_description', '_rankforge_schema_type',
                       '_wpml_word_count', '_wpml_media_featured', '_wpml_media_duplicate',
                       '_thumbnail_id', '_wp_attached_file', '_wp_attachment_metadata',
                       '_wp_old_date', '_wp_old_slug'];
        // What belongs to the source page alone (the canonical typed in for it, its redirect) is no text to
        // translate either: a relative target such as /page/ passes looks_non_translatable, and the AI would
        // turn it into words of the other language and write them into the translation.
        $skip_meta = array_merge($skip_meta, self::source_only_meta_keys(array_keys($source_meta)));

        $meta_to_translate = [];
        foreach ($source_meta as $key => $values) {
            if (in_array($key, $skip_meta, true)) continue;
            // SEC-L6: only meta meant for translation goes to the cloud AI, not the hidden fields of other plugins nor secrets.
            if (!self::meta_may_go_to_ai((string) $key, $source_id)) continue;
            $val = $values[0] ?? '';
            // ACF field-reference anchors: _fieldname → 'field_abc123'. Skip.
            if (strpos($key, '_') === 0 && is_string($val) && strpos($val, 'field_') === 0) continue;
            // Quick rejects: numeric IDs, serialized arrays, empty.
            if (!is_string($val)) continue;
            if (is_numeric($val)) continue;
            if (is_serialized($val)) continue;
            if ($val === '' || mb_strlen($val) < 4) continue;
            // Must contain at least one letter (HEX codes, pure digits,
            // punctuation-only all fail this).
            if (!preg_match('/\p{L}/u', $val)) continue;

            // Extra non-translatable patterns that used to slip through
            // and crash translate_bulk. Reported 2026-04-17.
            if (self::looks_non_translatable($val)) continue;

            $meta_to_translate[$key] = $val;
        }
        return $meta_to_translate;
    }

    /**
 * Meta that is kept in the settings or by a plugin for translation: the text fields of the SEO plugins, the keys
 * a plugin registered with register_post_meta, and the list of the site (option `langforge_ai_meta_keys`: an
 * array or keys split by commas or lines). The filter `langforge_ai_meta_keys` can add more.
 *
 * @param string $key The meta key.
 * @param int $source_id The original.
 * @return bool
 */
    public static function meta_may_go_to_ai($key, $source_id = 0) {
        // A name that says it is a secret never goes, whatever a list says.
        // The key is split into words first (apiKey -> api_key; a dash, a dot, a space -> _). The long stems are secrets wherever
        // they stand (clientsecret, token2, passw0rd), except secretary; the short ones (auth, salt, nonce, pwd, pass, signature)
        // only as a word of their own, a digit ending it too, so author_bio, passage and event_passes still go.
        $words = preg_replace('/[^a-z0-9]+/', '_', strtolower(preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', (string) $key)));
        if (preg_match('/secret(?!ar)|token|passw|passphrase|credential|api_?key|private_?key|signing_?key|bearer|authoriz|oauth/', $words)
            || preg_match('/(^|_)(auth|salt|nonce|pwd|pass|signature)s?(_|\d|$)/', $words)) {
            return false;
        }
        // Visible fields (ACF, custom fields of the site) go as they always did.
        if (strpos($key, '_') !== 0) {
            return true;
        }
        // Hidden (_name) fields: only those named for translation.
        static $seo = ['_yoast_wpseo_title', '_yoast_wpseo_metadesc', '_yoast_wpseo_opengraph-title', '_yoast_wpseo_opengraph-description',
            '_yoast_wpseo_twitter-title', '_yoast_wpseo_twitter-description', 'rank_math_title', 'rank_math_description',
            '_seopress_titles_title', '_seopress_titles_desc', '_aioseo_title', '_aioseo_description'];
        if (in_array($key, $seo, true)) {
            return true;
        }
        $listed = get_option('langforge_ai_meta_keys', []);
        if (is_string($listed)) {
            $listed = preg_split('/[\s,]+/', $listed, -1, PREG_SPLIT_NO_EMPTY);
        }
        $listed = array_map('strval', (array) apply_filters('langforge_ai_meta_keys', (array) $listed, $source_id));
        if (in_array($key, $listed, true)) {
            return true;
        }
        $post_type  = $source_id && function_exists('get_post_type') ? get_post_type($source_id) : 'post';
        $registered = function_exists('get_registered_meta_keys') ? get_registered_meta_keys('post', $post_type ?: 'post') : [];
        return isset($registered[$key]);
    }

    /**
 * The keys of the fields of a translation the AI translation of this original writes (sorted): its text fields
 * (meta_to_translate) and the SEO title and description of Rank Forge, when the original has them.
 *
 * @param int $source_id The original.
 * @return string
 */
    public static function fields_finish_writes($source_id) {
        $keys = array_map('strval', array_keys(self::meta_to_translate($source_id)));
        foreach (['_rankforge_meta_title', '_rankforge_meta_description'] as $seo) {
            if (get_post_meta($source_id, $seo, true)) {
                $keys[] = $seo;
            }
        }
        $keys = array_values(array_unique($keys));
        sort($keys, SORT_STRING);
        return $keys;
    }

    /**
 * Post meta keys a translation does not take over from its source page, because
 * their value is about the source page's URL and says something else about a
 * translation: the canonical URL typed in for it in Yoast SEO, Rank Math, SEOPress,
 * The SEO Framework or Rank Forge (CANONICAL_META_KEYS), the redirect of the page set in
 * SEOPress (SEOPRESS_REDIRECT_META_KEYS), and, where The SEO Framework is active, its
 * `redirect` (the 301 target of the page: a translation made from a page that
 * redirects would send its visitors to the same place).
 *
 * `redirect` is held back only for The SEO Framework: as a key it is too common a
 * name (a custom field of a site, an ACF field) to leave out of the copy everywhere.
 *
 * The one list for every routine that copies a source page's meta in bulk:
 * create_translation here, and the copying routines of Lang Forge Pro (bulk
 * actions, the frontend editor).
 *
 * The failure log of a source page has a meta for each language, and a name that has the language
 * in it cannot be listed ahead. A routine that copies hands over the meta keys it is about to copy
 * (array_keys of the source's meta), and the keys of the log among them are added to the list.
 *
 * @param string $present_keys The meta keys of the page that is copied, if the caller has them.
 * @return string
 */
    public static function source_only_meta_keys($present_keys = []) {
        $keys = array_merge(
            self::CANONICAL_META_KEYS,
            self::SEOPRESS_REDIRECT_META_KEYS,
            // The failure log of a source page (the old single meta, and the meta of every language that is among the
            // keys at hand) and the fingerprint of a queued stub draft.
            [LANGFORGE_Translation_Failures::META_KEY, LANGFORGE_Translation_Failures::STUB_META_KEY]
        );
        foreach ((array) $present_keys as $key) {
            if (LANGFORGE_Translation_Failures::is_entry_meta_key($key)) {
                $keys[] = $key;
            }
        }
        if (defined('THE_SEO_FRAMEWORK_VERSION') || defined('THE_SEO_FRAMEWORK_PRESENT')) {
            $keys[] = 'redirect';
        }
        return $keys;
    }

    /**
 * Writes rows of one meta key onto a post so that the database holds the very text of each row.
 *
 * $raw_rows are rows the way get_post_meta($id) (no key) hands them out: the text of the database.
 * The write functions of WordPress cannot simply be given that text: add_metadata strips slashes from
 * what it gets (it expects the slashed data of a request) and serializes an array, an object and also a
 * string that looks serialized (a second time). So each row takes one of two ways.
 *
 * Through add_post_meta, when WordPress stores that same text for it. The row is read to its value (no
 * object is made, a text that does not read gives no warning), and the value, slashed, unslashed and
 * serialized the way add_metadata does it, has to be the row again. That is so for a plain text, a
 * number kept as text and an array of such. Between wp_unslash and the insert add_metadata runs
 * nothing else but sanitize_meta (the callback of a registered meta key), which is its to run.
 *
 * Straight into the table, as the text it is, for every other row: a serialized object, alone or inside
 * an array (wp_slash does not go into an object, wp_unslash does, so backslashes in its properties
 * would be lost, and for a class that is not loaded PHP 8 throws); a serialized text that does not read
 * (its lengths cut by a search-and-replace of a site move); a text WordPress would serialize a second
 * time or store as another one (b:0;, i:0;, N;, an array with a space or a line break around it, an
 * array written by an older PHP); NULL. Such a row does not run the add_post_metadata filter nor the
 * add_post_meta and added_post_meta actions, so a plugin that listens to them (an index, a cache of its
 * own, a sync of the field) does not hear of that row. WordPress has no function that stores these
 * texts unchanged; the cache of the post's meta and the "posts last changed" stamp are refreshed here.
 *
 * The rows are appended in the order given. What the post already holds under the key stays: clear the
 * key first to replace it, or use copy_meta_key_if_unset.
 *
 * @param int $target_id The post that gets the rows.
 * @param string $key The meta key, as the database holds it (not slashed).
 * @param array $raw_rows The rows of the key at the source, from get_post_meta($source_id)[$key].
 */
    public static function copy_meta_rows(int $target_id, string $key, array $raw_rows): void {
        global $wpdb;
        $inserted = false;
        foreach ($raw_rows as $raw) {
            if (null !== $raw && !is_string($raw)) {
                // Not a row of the database (a get_post_metadata filter handed out a value): the text WordPress keeps for it.
                $raw = is_scalar($raw) ? (string) $raw : serialize($raw);
            }
            $slashed = null;
            if (self::meta_row_goes_through_wordpress($raw, $slashed)) {
                add_post_meta($target_id, wp_slash($key), $slashed);
                continue;
            }
            $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- core postmeta table; add_post_meta cannot store this text unchanged (see the comment of the method). The meta cache of the post is dropped right after.
                $wpdb->postmeta,
                ['post_id' => $target_id, 'meta_key' => $key, 'meta_value' => $raw], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key, WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the columns of an insert, not a query by meta.
                ['%d', '%s', '%s']
            );
            wp_cache_delete($target_id, 'post_meta');
            $inserted = true;
        }
        if ($inserted && function_exists('wp_cache_set_posts_last_changed')) {
            wp_cache_set_posts_last_changed(); // what WordPress does on added_post_meta
        }
    }

    /**
 * Gives a post the rows of a meta key, unless it already holds a value under that key.
 *
 * A value is a row that is not empty. A post that has one keeps the key as it is, with all its rows (the
 * language of the translation, what a save_post listener filled in). Rows that are all empty (the blank
 * defaults some plugins put on a new draft) are removed first, so they neither hide nor double the rows
 * of the source.
 *
 * @param int $target_id The post that gets the rows.
 * @param string $key The meta key, as the database holds it (not slashed).
 * @param array $raw_rows The rows of the key at the source, from get_post_meta($source_id)[$key].
 * @return bool Whether the rows were written.
 */
    public static function copy_meta_key_if_unset(int $target_id, string $key, array $raw_rows): bool {
        $all     = get_post_meta($target_id);
        $present = is_array($all) && isset($all[$key]) ? (array) $all[$key] : [];
        foreach ($present as $row) {
            if ('' !== $row && null !== $row) {
                return false;
            }
        }
        if ($present) {
            delete_post_meta($target_id, wp_slash($key));
        }
        self::copy_meta_rows($target_id, $key, $raw_rows);
        return true;
    }

    /**
 * Whether add_post_meta stores exactly the text $raw; $slashed is then the value to hand to it.
 *
 * @param mixed $raw A row of the database: a string or null.
 * @param mixed $slashed Set to the slashed value when the answer is yes.
 */
    private static function meta_row_goes_through_wordpress($raw, &$slashed): bool {
        if (!is_string($raw)) {
            return false;
        }
        // The read of maybe_unserialize, but no object of a real class is made, so nothing of it runs.
        $value = is_serialized($raw) ? @unserialize(trim($raw), ['allowed_classes' => false]) : $raw; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- as maybe_unserialize does: a text that does not read must not fill the log.
        if (self::holds_object($value)) {
            return false;
        }
        $slashed = wp_slash($value);
        return maybe_serialize(wp_unslash($slashed)) === $raw;
    }

    /** Whether a value, or anything inside an array, is an object. */
    private static function holds_object($value): bool {
        if (is_object($value)) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::holds_object($item)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Meta key of the map "element ID in the original -> element ID in the copy" of a translation's Elementor tree. */
    const ELEMENTOR_ID_MAP_META = '_langforge_elementor_id_map';

    /**
 * The map "ID of an element of $source -> ID of the element at the same place in $copy" for two Elementor trees
 * of the same shape (the copy is the original with fresh IDs). Trees are decoded `_elementor_data`.
 *
 * @param mixed $source Tree of the original.
 * @param mixed $copy Tree of the copy.
 * @return array<string,string>
 */
    public static function elementor_id_map($source, $copy): array {
        $map  = [];
        $walk = function ($from, $to) use (&$walk, &$map) {
            if (!is_array($from) || !is_array($to)) {
                return;
            }
            foreach ($from as $i => $element) {
                $twin = $to[$i] ?? null;
                if (!is_array($element) || !is_array($twin)) {
                    continue;
                }
                if (isset($element['id'], $twin['id']) && is_scalar($element['id']) && is_scalar($twin['id'])) {
                    $map[(string) $element['id']] = (string) $twin['id'];
                }
                $walk($element['elements'] ?? null, $twin['elements'] ?? null);
            }
        };
        $walk($source, $copy);
        return $map;
    }

    /**
 * Write the map of the Elementor element IDs next to the copy of the tree (BUG-LANG-VEDIT-01): the visual
 * editor names a text by the original's element IDs and finds the element of the translation by this map. Called
 * wherever the copy of `_elementor_data` is (re)written, so the map is always the one of the tree that is there.
 *
 * @param int $translation_id The translation.
 * @param string|array $source `_elementor_data` of the original, as stored or decoded.
 * @param string|array $copy `_elementor_data` written to the translation, as stored or decoded.
 */
    public static function record_elementor_id_map(int $translation_id, $source, $copy): void {
        $source = is_string($source) ? json_decode($source, true) : $source;
        $copy   = is_string($copy) ? json_decode($copy, true) : $copy;
        $map    = self::elementor_id_map($source, $copy);
        if ($map) {
            update_post_meta($translation_id, self::ELEMENTOR_ID_MAP_META, wp_slash(wp_json_encode($map)));
        } else {
            delete_post_meta($translation_id, self::ELEMENTOR_ID_MAP_META);
        }
    }

    /**
 * Create a translation draft of $post_id in $target_lang.
 *
 * The whole creation routine that used to live inline in
 * ajax_create_translation: insert the draft, set its language, link it
 * into the source's translation group, run the LearnDash relationship
 * mapper, copy meta / Elementor data / featured image / taxonomies, take
 * the Content Diff snapshot and fire `langforge_translation_created`.
 *
 * Authentication is deliberately NOT part of this method — every caller
 * owns its own capability check. The AJAX handler keeps the nonce +
 * `edit_post` + require_language_available gate; cron / queue / sibling
 * plugin callers reach this method after their own gate.
 *
 * @since 2.0.0
 * @param int $post_id Source post to translate from.
 * @param string $target_lang Target language code (already validated).
 * @param int $author_id Post author for the new draft. 0 (default)
 * keeps the historical behaviour and uses
 * get_current_user_id, so a cron or queue
 * caller with no current user can pass an
 * explicit author instead.
 * @return int|WP_Error New post ID, or WP_Error on failure.
 */
    public function create_translation( int $post_id, string $target_lang, int $author_id = 0 ) {
        if ($author_id <= 0) {
            $author_id = get_current_user_id();
        }
        $original_post = get_post($post_id);
        if (!$original_post) {
            return new WP_Error('post_not_found', __('Original post not found', 'langforge'));
        }
        
        // Create new post
        $new_post_data = [
            'post_title' => $original_post->post_title,
            'post_content' => $original_post->post_content,
            'post_excerpt' => $original_post->post_excerpt,
            'post_status' => 'draft',
            'post_type' => $original_post->post_type,
            'post_author' => $author_id,
            // A page behind a password stays behind it in every language when the translation is published.
            'post_password' => isset($original_post->post_password) ? (string) $original_post->post_password : '',
        ];
        
        // For both formats, use same slug - WP will auto-suffix if conflict exists
        // In directory format, different language prefixes prevent URL conflicts
        // In parameter format, ?lang= differentiates the posts
        $new_post_data['post_name'] = $original_post->post_name;
        
        // wp_insert_post takes slashed data (it unslashes what it is given), and get_post hands the text out unslashed: a
        // backslash of the source (a path, a pattern, LaTeX) is kept only if the data is slashed on the way in.
        $new_post_id = wp_insert_post(wp_slash($new_post_data));
        
        if (is_wp_error($new_post_id)) {
            return $new_post_id;
        }
        
        // Set language and link translations
        $this->set_post_language($new_post_id, $target_lang);
        $this->link_translations($post_id, $new_post_id);

        // v9 (2026-05-03): write LearnDash relationship-meta SYNCHRONOUSLY
        // here, before generic meta copy and before langforge_translation_created hook
        // chain. Sergei (11x retest) called out the architectural gap:
        // shutdown / save_post / scanner are RECOVERY mechanisms — by the time
        // they run, the data has already been wrong for an arbitrary window.
        // The mapper writes the remapped values via direct $wpdb upsert with
        // read-back verify and up to 3 retries, so a SELECT immediately after
        // wp_insert_post sees the correct EN-id values. No deferred work.
        // LearnDash mapper lives in langforge-pro. On Free-only sites the
        // class is absent → the relationship-meta write is skipped (LearnDash
        // integration is a Pro feature).
        if (class_exists('LANGFORGE_LearnDash_Mapper') && LANGFORGE_LearnDash_Mapper::is_learndash_active()) {
            LANGFORGE_LearnDash_Mapper::apply($post_id, $new_post_id, $target_lang);
        }

        // Copy all custom meta (ACF fields, SEO meta, etc.)
        // Direct meta copy is the most reliable method for ACF repeaters/flexible content
        $source_meta = get_post_meta($post_id);
        $skip_keys = array_merge([
            '_edit_lock', '_edit_last',
            '_langforge_language', '_langforge_source_snapshot', '_langforge_needs_update',
            '_pingme', '_encloseme',
            '_elementor_data', self::ELEMENTOR_ID_MAP_META,
        ],
        // What belongs to the source page alone (the canonical URL typed in for it, ...). The
        // integrations that copy SEO fields later leave these out too, but this loop runs first
        // and takes everything, so the keys have to be held back here.
        self::source_only_meta_keys(array_keys($source_meta)),
        // v9: relationship keys MUST be sourced from
        // LANGFORGE_LearnDash_Mapper::skip_keys_for_generic_copy so the
        // gen-copy paths can't drift from the mapper's contract.
        // On Free-only sites the mapper isn't loaded → no extra skip keys.
        class_exists('LANGFORGE_LearnDash_Mapper')
            ? LANGFORGE_LearnDash_Mapper::skip_keys_for_generic_copy()
            : []);
        foreach ($source_meta as $key => $values) {
            if (in_array($key, $skip_keys)) continue;
            // A key the new post already has a value for stays as it is (like _langforge_language). Else
            // every row of the key goes over, in the same order, as the text the database holds.
            self::copy_meta_key_if_unset((int) $new_post_id, (string) $key, (array) $values);
        }
        
        // Elementor compatibility: copy data from SOURCE, regenerate IDs (, )
        // Read raw JSON from source post (not from new post — generic meta copy corrupts Unicode)
        $elementor_data = get_post_meta($post_id, '_elementor_data', true);
        if ($elementor_data) {
            // Ensure edit mode is set so Elementor editor can open the translated page
            update_post_meta($new_post_id, '_elementor_edit_mode', 'builder');

            // Regenerate unique element IDs to prevent duplicates
            $data = LANGFORGE_Elementor_Integration::with_fresh_element_ids($elementor_data);
            update_post_meta($new_post_id, '_elementor_data', wp_slash($data));
            delete_post_meta($new_post_id, '_elementor_element_cache');
            // The visual editor finds the element of this copy by the original's element ID through this map.
            self::record_elementor_id_map((int) $new_post_id, $elementor_data, $data);

            // Copy Elementor CSS cache settings so styles render
            $elementor_css = get_post_meta($post_id, '_elementor_css', true);
            if ($elementor_css) {
                update_post_meta($new_post_id, '_elementor_css', wp_slash($elementor_css));
            }
        }

        // Copy featured image
        $thumbnail_id = get_post_thumbnail_id($post_id);
        if ($thumbnail_id) {
            set_post_thumbnail($new_post_id, $thumbnail_id);
        }
        
        // Copy taxonomies
        $taxonomies = get_object_taxonomies($original_post->post_type);
        foreach ($taxonomies as $taxonomy) {
            $terms = wp_get_object_terms($post_id, $taxonomy, ['fields' => 'ids']);
            if (!is_wp_error($terms)) {
                wp_set_object_terms($new_post_id, $terms, $taxonomy);
            }
        }

        // Save source content snapshot for future diff tracking. Content Diff
        // lives in langforge-pro — Free-only sites skip the snapshot (Content
        // Diff is a Pro feature anyway).
        if (class_exists('LANGFORGE_Content_Diff')) {
            LANGFORGE_Content_Diff::save_initial_snapshot($post_id, $new_post_id);
        }

        // Fire action for integrations (WooCommerce, Elementor, etc.)
        do_action('langforge_translation_created', $post_id, $new_post_id, $target_lang); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
        return $new_post_id;
    }

    // AJAX: Create translation
    public function ajax_create_translation() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');

        $post_id = intval($_POST['post_id'] ?? 0);
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        $target_lang = sanitize_text_field(wp_unslash($_POST['language'] ?? ''));
        if ($err = $this->require_language_available($target_lang)) {
            wp_send_json_error(['message' => $err->get_error_message()], 403);
        }

        $new_post_id = $this->create_translation($post_id, $target_lang);
        if (is_wp_error($new_post_id)) {
            wp_send_json_error(['message' => $new_post_id->get_error_message()]);
        }

        wp_send_json_success([
            'post_id' => $new_post_id,
            // '' (never null) when this user has no edit screen for the new post: the script then reloads instead of jumping.
            'edit_url' => self::edit_url($new_post_id, 'raw'),
            'message' => __('Translation created successfully', 'langforge'),
        ]);
    }
    
    /**
 * The source post of $post_id inside its translation group, or 0 when
 * $post_id is not a translation.
 *
 * "Source" is the post in the group that carries the site's default
 * language. A post that IS that post gets 0 back — it is the original, not
 * a translation of anything. Used by the langforge/translate_post entry
 * point (never translate a translation) and by the
 * langforge/translation_published emitter.
 *
 * @since 2.0.0
 * @param int $post_id
 * @return int Source post ID, or 0.
 */
    public function get_source_post_id($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return 0;
        }

        $translations = $this->get_translations($post_id);
        if (empty($translations) || !is_array($translations)) {
            return 0;
        }

        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        $source_id = isset($translations[$default_lang]) ? (int) $translations[$default_lang] : 0;

        return ($source_id > 0 && $source_id !== $post_id) ? $source_id : 0;
    }

    /**
 * The glossary check of a translation as it is saved (BUG-LANG-GLOSS-02).
 *
 * The glossary promises that a term has one translation across every translated page, and the machine
 * translation is told so (get_payload_for_translate). A translation typed by hand was never looked at. This
 * reads the saved text of a translation (title, excerpt, content, without tags) against the text of its source
 * and returns one warning for each glossary term the source has and the translation does not follow
 * (LANGFORGE_Glossary::validate_translation). It only reports: the translation is saved whatever it says.
 *
 * Nothing is reported for a post that is not a translation, for a translation that has no text yet, and for one
 * whose text is still the copy of its source (it is not translated yet: every term would be named).
 *
 * @param int $post_id The translation.
 * @return string
 */
    public function glossary_warnings($post_id) {
        $post_id = (int) $post_id;
        if ($post_id <= 0 || !class_exists('LANGFORGE_Glossary')) {
            return [];
        }
        $source_id = $this->get_source_post_id($post_id);
        if ($source_id <= 0) {
            return [];
        }
        $source_lang = LANGFORGE_Core::instance()->get_default_language();
        $target_lang = (string) get_post_meta($post_id, '_langforge_language', true);
        if ($target_lang === '' || $target_lang === $source_lang) {
            return [];
        }
        $own    = $this->glossary_text($post_id);
        $source = $this->glossary_text($source_id);
        if ($own === '' || $own === $source) {
            return [];
        }
        return LANGFORGE_Glossary::instance()->validate_translation($source, $own, $source_lang, $target_lang);
    }

    /**
 * The words of a post for the glossary check: title, excerpt and content, tags stripped and entities read as the
 * characters they stand for (the block editor stores "Fish & Chips" as "Fish &amp; Chips", the glossary term is
 * typed with "&": without this a term with a sign of that kind is never found or is reported as missing).
 */
    private function glossary_text($post_id) {
        $post = get_post((int) $post_id);
        if (!is_object($post)) {
            return '';
        }
        $parts = [];
        foreach (['post_title', 'post_excerpt', 'post_content'] as $field) {
            $text = isset($post->$field) ? trim(html_entity_decode(wp_strip_all_tags((string) $post->$field), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
            if ($text !== '') {
                $parts[] = $text;
            }
        }
        return implode("\n", $parts);
    }

    /** The heading and the list of the warnings (escaped), for the box of the Language metabox and for the notice. */
    private function glossary_warnings_inner(array $warnings) {
        $items = '';
        foreach ($warnings as $warning) {
            $items .= '<li>' . esc_html($warning) . '</li>';
        }
        return '<p style="margin:0;"><strong>' . esc_html__('Glossary: this translation does not follow the glossary.', 'langforge') . '</strong></p>'
            . '<ul style="margin:6px 0 0 18px;list-style:disc;">' . $items . '</ul>';
    }

    /** The warning box inside the Language metabox. Empty when there is nothing to say. */
    private function glossary_warnings_box(array $warnings) {
        if (!$warnings) {
            return '';
        }
        return '<div class="lf-glossary-warning" role="alert" style="margin:8px 0;padding:8px 10px;border-left:4px solid #dba617;background:#fff8e5;">'
            . $this->glossary_warnings_inner($warnings) . '</div>';
    }

    /**
 * admin_notices: in the classic editor, the glossary check of the translation just saved, at the top of the
 * screen. The block editor does not reload and does not read the Language box again after a save: there, the
 * script of the sidebar (assets/js/gutenberg-sidebar.js) reads the REST field `langforge_glossary_warnings` of the
 * saved post and shows the same list as a notice of the editor.
 */
    public function maybe_show_glossary_notice() {
        if (!function_exists('get_current_screen')) {
            return;
        }
        $screen = get_current_screen();
        if (!is_object($screen) || $screen->base !== 'post') {
            return;
        }
        if (method_exists($screen, 'is_block_editor') && $screen->is_block_editor()) {
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only: whether the screen was reached by a save.
        if (!isset($_GET['message'], $_GET['post'])) {
            return;
        }
        $post_id = absint(wp_unslash($_GET['post']));
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) {
            return;
        }
        $warnings = $this->glossary_warnings($post_id);
        if (!$warnings) {
            return;
        }
        echo '<div class="notice notice-warning">' . $this->glossary_warnings_inner($warnings) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in glossary_warnings_inner.
    }

    /**
 * PUBLIC API — listener for do_action('langforge/translate_post', int $post_id, array $context).
 *
 * The entry point sibling Forge plugins (ContentForge today) call to hand
 * a post over to LangForge. For every active language other than the
 * post's own it creates a linked draft — unless a translation already
 * exists, which is left untouched — and queues the machine translation of
 * each draft it created.
 *
 * Free-only sites: nothing hooks langforge_cron_translate_post, so the
 * scheduled events fire into an empty hook. The linked drafts are created
 * and stay untranslated. No fatal, no warning, no credits.
 *
 * Idempotent: existing translations are never duplicated, and a draft is
 * queued at most once (see queue_machine_translation).
 *
 * $context is caller-supplied and NOT trusted — it is carried for logging
 * and future routing only, never used to pick a language or a post.
 *
 * @since 2.0.0
 * @param int $post_id
 * @param array $context Free-form caller context, e.g. ['source' => 'contentforge'].
 * @return void
 */
    public function handle_translate_post($post_id, $context = []) {
        $post_id = (int) $post_id;
        if ($post_id <= 0) {
            return;
        }
        if (!is_array($context)) {
            $context = [];
        }

        // Never on autosaves or revisions.
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }

        $post = get_post($post_id);
        if (!$post || empty($post->ID)) {
            return;
        }
        if (in_array($post->post_status, ['trash', 'auto-draft'], true)) {
            return;
        }
        if ($post->post_type === 'revision') {
            return;
        }

        // A post type LangForge does not translate is a no-op, not an error.
        $translatable = (array) LANGFORGE_Core::get_translatable_post_types();
        if (!in_array($post->post_type, $translatable, true)) {
            return;
        }

        // Do not translate a translation.
        if ($this->get_source_post_id($post_id) > 0) {
            return;
        }

        $core = LANGFORGE_Core::instance();

        $source_lang = (string) get_post_meta($post_id, '_langforge_language', true);
        if ($source_lang === '') {
            $source_lang = (string) $core->get_default_language();
        }

        // One reading of the clock for the whole run: the step between two events is the stagger and nothing
        // else, however long creating a draft takes (a clock read per event made it one second longer
        // whenever the run crossed a second).
        $run_started = time();
        $queued      = 0;
        foreach (array_keys((array) $core->get_active_languages()) as $target_lang) {
            $target_lang = (string) $target_lang;
            if ($target_lang === '' || $target_lang === $source_lang) {
                continue;
            }

            // Already translated → leave it alone.
            if ($this->get_translation($post_id, $target_lang)) {
                continue;
            }

            $target_id = $this->create_translation($post_id, $target_lang);
            if (is_wp_error($target_id) || !$target_id) {
                continue;
            }

            if ($this->queue_machine_translation($post_id, (int) $target_id, $source_lang, $target_lang, $queued, $run_started)) {
                // The job may throw this draft away if it cannot translate it, but only while the draft is still as it is now.
                LANGFORGE_Translation_Failures::stamp_stub((int) $target_id);
            }
            $queued++;
        }
    }

    /**
 * Queue the machine translation of one freshly created draft.
 *
 * Schedules langforge_cron_translate_post with exactly the four arguments
 * LANGFORGE_Bulk_Actions::cron_translate_single_post is hooked for:
 * ($source_id, $target_id, $source_lang, $target_lang). Free-only sites
 * have no listener on that hook — the event fires into nothing.
 *
 * Events are staggered so ten languages do not all fire in the same
 * second and stampede the translation API.
 *
 * @since 2.0.0
 * @param int $source_id
 * @param int $target_id
 * @param string $source_lang
 * @param string $target_lang
 * @param int $index Position in this run, used for the stagger.
 * @param int $run_started Time the run began (Unix); the stagger counts from it. 0 = now.
 * @return bool Whether an event was scheduled.
 */
    protected function queue_machine_translation($source_id, $target_id, $source_lang, $target_lang, $index = 0, $run_started = 0) {
        $source_id   = (int) $source_id;
        $target_id   = (int) $target_id;
        $source_lang = (string) $source_lang;
        $target_lang = (string) $target_lang;

        if ($source_id <= 0 || $target_id <= 0 || $source_lang === '' || $target_lang === '') {
            return false;
        }

        // One queue attempt per draft. wp_schedule_single_event already
        // refuses a duplicate hook+args pair inside its ten-minute window; the
        // meta keeps the guarantee outside it too, so a second
        // langforge/translate_post for the same post can never spend credits
        // on work that is already queued.
        if (get_post_meta($target_id, '_langforge_mt_queued', true)) {
            return false;
        }

        $timestamp = ((int) $run_started > 0 ? (int) $run_started : time()) + self::MT_QUEUE_DELAY + ($index * self::MT_QUEUE_STAGGER);

        $scheduled = wp_schedule_single_event(
            $timestamp,
            'langforge_cron_translate_post',
            [$source_id, $target_id, $source_lang, $target_lang]
        );

        if ($scheduled === false) {
            return false;
        }

        update_post_meta($target_id, '_langforge_mt_queued', time());

        return true;
    }

    /**
 * PUBLIC API emitter — do_action('langforge/translation_published',
 * (int) $post_id, (string) $lang, (int) $source_post_id, (string) $source).
 *
 * Hooked on transition_post_status rather than instrumented into every
 * path that can publish a translation. The manual editor, the AI path, the
 * bulk path and the frontend editor all finish by moving a post into
 * 'publish', so one hook catches all four and none of them can drift.
 *
 * Fires only when the post moves INTO 'publish' from something else, has a
 * _langforge_language meta, and has a source post in its translation group
 * that is not itself. Publishing the source fires nothing; re-saving an
 * already-published translation fires nothing.
 *
 * @since 2.0.0
 * @param string $new_status
 * @param string $old_status
 * @param WP_Post $post
 * @return void
 */
    public function maybe_emit_translation_published($new_status, $old_status, $post) {
        if ($new_status !== 'publish' || $old_status === 'publish') {
            return;
        }
        if (!is_object($post) || empty($post->ID)) {
            return;
        }

        // Revisions, autosaves and auto-drafts never count as a publication.
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }
        if (!empty($post->post_type) && in_array($post->post_type, ['revision', 'nav_menu_item'], true)) {
            return;
        }

        $post_id = (int) $post->ID;
        if (wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
            return;
        }
        // A partial translation whose publication the guard turned back (LANGFORGE_Partial_Translation::on_status_change).
        if (LANGFORGE_Partial_Translation::was_turned_back($post_id)) {
            return;
        }

        // No language meta → not a LangForge-managed post.
        $lang = (string) get_post_meta($post_id, '_langforge_language', true);
        if ($lang === '') {
            return;
        }

        // No source in the group (or the source IS this post) → this is an
        // original, not a translation.
        $source_post_id = $this->get_source_post_id($post_id);
        if ($source_post_id <= 0) {
            return;
        }

        do_action(
            'langforge/translation_published',
            $post_id,
            $lang,
            $source_post_id,
            $this->detect_publish_source($post_id)
        );
    }

    /**
 * What produced the translation being published: 'manual', 'ai', 'bulk',
 * or 'unknown'.
 *
 * The only signal the plugin records today is the LANGFORGE_BULK_TRANSLATING
 * constant the bulk path defines for the duration of its request. Anything
 * else reports 'unknown' — a guess would be worse than an honest gap,
 * because the consumer (Cascade Forge) routes on this value. Enriching it is a
 * one-line change here once the AI / manual paths stamp a marker.
 *
 * @since 2.0.0
 * @param int $post_id
 * @return string
 */
    protected function detect_publish_source($post_id) {
        if (defined('LANGFORGE_BULK_TRANSLATING') && LANGFORGE_BULK_TRANSLATING) {
            return 'bulk';
        }

        return 'unknown';
    }

    // AJAX: Link existing translation
    public function ajax_link_translation() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');

        $post_id = intval($_POST['post_id'] ?? 0);
        $target_post_id = intval($_POST['target_post_id'] ?? 0);
        if (!$post_id || !$target_post_id) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        // A post that does not exist: say so. current_user_can answers false for it, which would read as a bare
        // "Forbidden". The errors below carry no HTTP status on purpose: the page shows the message of a 200 answer
        // and only a generic error for a 4xx.
        $source = get_post($post_id);
        $target = get_post($target_post_id);
        if (!$source || !$target) {
            wp_send_json_error(['message' => __('Post not found.', 'langforge')]);
        }

        if (!current_user_can('edit_post', $post_id)
            || !current_user_can('edit_post', $target_post_id)) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        $target_lang = sanitize_text_field(wp_unslash($_POST['language'] ?? ''));
        if ($err = $this->require_language_available($target_lang)) {
            wp_send_json_error(['message' => $err->get_error_message()], 403);
        }

        // The target has to be able to be a translation of the original, before anything is written. The original
        // itself would get the language of its own translation; a page cannot translate a post; a post in the Trash
        // is gone from the site.
        if ($post_id === $target_post_id) {
            wp_send_json_error(['message' => __('A post cannot be its own translation.', 'langforge')]);
        }
        if ($source->post_type !== $target->post_type) {
            wp_send_json_error(['message' => __('Only posts of the same type can be linked as translations, for example a page to a page.', 'langforge')]);
        }
        if ($target->post_status === 'trash') {
            wp_send_json_error(['message' => __('A post in the Trash cannot be linked as a translation.', 'langforge')]);
        }

        // The language of this post already has a translation: it is replaced only by a person who may edit that one
        // (the same check as the REST route).
        $existing    = $this->get_translations($post_id);
        $existing_id = is_array($existing) && isset($existing[$target_lang]) ? (int) $existing[$target_lang] : 0;
        if ($existing_id && $existing_id !== $target_post_id && !current_user_can('edit_post', $existing_id)) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        // Set language for target post
        $this->set_post_language($target_post_id, $target_lang);
        
        // Link translations
        $linked = $this->link_translations($post_id, $target_post_id);
        if (is_wp_error($linked)) {
            wp_send_json_error(['message' => $linked->get_error_message()]);
        }
        
        wp_send_json_success([
            'message' => __('Translation linked successfully', 'langforge'),
        ]);
    }
    
    // AJAX: Unlink translation
    public function ajax_unlink_translation() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');

        $post_id = intval($_POST['post_id'] ?? 0);
        if (!$post_id || !current_user_can('edit_post', $post_id)) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        $language = sanitize_text_field(wp_unslash($_POST['language'] ?? ''));

        // The translation that leaves the group is another post: the person may edit it too.
        $members = $this->get_translations($post_id);
        $leaving = is_array($members) && isset($members[$language]) ? (int) $members[$language] : 0;
        if ($leaving && $leaving !== $post_id && !current_user_can('edit_post', $leaving)) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        $this->unlink_translation($post_id, $language);
        
        wp_send_json_success([
            'message' => __('Translation unlinked successfully', 'langforge'),
        ]);
    }

    /**
 * AJAX: AI translate a post into its translation
 * Takes source post → translates title + content → saves into target post
 */
    /**
 * Translate all text-capable Field Forge values from source post to
 * target post. Returns count of successfully translated rows.
 *
 * Field Forge's storage table schema (wp_fieldforge_values):
 * id, post_id, field_group_id, field_name, field_key, field_value,
 * field_type, parent_id, row_index, layout
 *
 * field_type whitelist: text, textarea, wysiwyg — the UI surfaces that
 * are text-editable. Skip file/image/color_picker/select/page_link and
 * container types (group/repeater/flexible_content — their field_value
 * is a child count, not translatable).
 *
 * Row matching between source and target posts: we can't match by
 * parent_id because that's a DB row id local to each post. Instead
 * build a "logical path" per row by climbing the parent chain:
 *
 * textblock[0] ← top-level wysiwyg
 * blocks_sizes[0].editor[0] ← flex-content row → nested wysiwyg
 *
 * Paths are stable across post copies because Lang Forge's
 * create_translation duplicates Field Forge rows preserving
 * field_name + row_index ordering.
 */
    private function translate_fieldforge_values($table, $source_id, $target_id, $ai, $source_lang, $target_lang) {
        global $wpdb;

        $src_by_path = self::fieldforge_rows_by_path($table, $source_id);
        $tgt_by_path = self::fieldforge_rows_by_path($table, $target_id);
        if (!$src_by_path) return 0;

        $queue = self::fieldforge_queue($src_by_path);
        if (empty($queue)) return 0;

        $segments = [];
        foreach ($queue as $path => $v) {
            $segments[] = ['key' => $path, 'text' => $v];
        }
        $bulk = $ai->translate_bulk($segments, $source_lang, $target_lang);
        if (is_wp_error($bulk) || !is_array($bulk)) return 0;

        $count = 0;
        foreach ($bulk as $path => $translated) {
            if (empty($translated)) continue;
            if (!isset($tgt_by_path[$path])) continue;  // target missing this row (structure drift)
            $target_row_id = (int) $tgt_by_path[$path]->id;
            $ok = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Related Forge table; custom plugin table, direct write intended.
                $table,
                ['field_value' => self::clean_ai_text($translated, isset($queue[$path]) ? $queue[$path] : '')],
                ['id' => $target_row_id],
                ['%s'],
                ['%d']
            );
            if ($ok !== false) $count++;
        }
        return $count;
    }

    /**
 * The rows of Field Forge of a post by their logical path (see translate_fieldforge_values): `name[row]`, and for a row
 * inside another, the path of that one, a dot and its own.
 *
 * @return array<string,object> Path => row (id, field_name, field_value, field_type, parent_id, row_index).
 */
    private static function fieldforge_rows_by_path($table, $post_id) {
        global $wpdb;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Related Forge table from $wpdb->prefix, value is %-prepared.
        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- related Forge table from $wpdb->prefix; direct query intended.
            "SELECT id, field_name, field_value, field_type, parent_id, row_index
             FROM $table WHERE post_id = %d",
            $post_id
        ));
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $by_id = [];
        foreach ((array) $rows as $r) $by_id[(int) $r->id] = $r;

        // Compute logical path for each row.
        $path_to_row = [];
        foreach ((array) $rows as $r) {
            $parts = [];
            $cur = $r;
            // Safety cap to avoid infinite loops on corrupt data.
            for ($depth = 0; $cur && $depth < 32; $depth++) {
                array_unshift($parts, $cur->field_name . '[' . (int) $cur->row_index . ']');
                $pid = (int) $cur->parent_id;
                $cur = ($pid && isset($by_id[$pid])) ? $by_id[$pid] : null;
            }
            $path = implode('.', $parts);
            $path_to_row[$path] = $r;
        }
        return $path_to_row;
    }

    /**
 * The rows of Field Forge of the original the AI translation translates: path => text. Text types only (whitelist), with the
 * same quality filter as the postmeta loop, so non-translatable junk doesn't bloat the API call.
 *
 * @param array<string,object> $src_by_path fieldforge_rows_by_path of the original.
 * @return array<string,string>
 */
    private static function fieldforge_queue(array $src_by_path) {
        $translatable_types = ['text', 'textarea', 'wysiwyg'];
        $queue = [];
        foreach ($src_by_path as $path => $row) {
            if (!in_array($row->field_type, $translatable_types, true)) continue;
            $v = (string) $row->field_value;
            if ($v === '' || mb_strlen($v) < 4) continue;
            if (is_numeric($v)) continue;
            if (is_serialized($v)) continue;
            if (!preg_match('/\p{L}/u', $v)) continue;
            if (self::looks_non_translatable($v)) continue;
            $queue[$path] = $v;
        }
        return $queue;
    }

    /** The table of Field Forge's values, or '' when the site has none. */
    private static function fieldforge_table() {
        global $wpdb;
        if (!isset($wpdb) || !is_object($wpdb)) {
            return '';
        }
        $table = $wpdb->prefix . 'fieldforge_values';
        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table ? $table : ''; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- related Forge table existence check
    }

    /**
 * The places of Field Forge "Finish translation" of the AI button writes into the translation of this original (Q228 round
 * 10): the paths of the rows it translates (fieldforge_queue, what translate_fieldforge_values asks for), sorted. A path
 * the translation has no row at is written nothing; one it has is written over.
 *
 * @return string
 */
    public static function fieldforge_paths_finish_writes($source_id) {
        $table = self::fieldforge_table();
        if ($table === '') {
            return [];
        }
        $paths = array_map('strval', array_keys(self::fieldforge_queue(self::fieldforge_rows_by_path($table, (int) $source_id))));
        sort($paths, SORT_STRING);
        return $paths;
    }

    /**
 * The values of Field Forge of a post at these paths, as its table holds them now (Q228 round 10, the fingerprint of a partial
 * translation): path => [value, type]; a path with no row is left out. Null when the site has no table of Field Forge.
 *
 * @param string $paths
 * @return array<string,array{0:string,1:string}>|null
 */
    public static function fieldforge_values_at($post_id, array $paths) {
        $table = self::fieldforge_table();
        if ($table === '') {
            return null;
        }
        $rows   = self::fieldforge_rows_by_path($table, (int) $post_id);
        $values = [];
        foreach ($paths as $path) {
            if (isset($rows[$path])) {
                $values[$path] = [(string) $rows[$path]->field_value, (string) $rows[$path]->field_type];
            }
        }
        return $values;
    }

    /**
 * What "Finish translation" of the AI button writes into this translation besides its texts and fields (Q228 round 10): the
 * values of Field Forge (`ff` => paths, fieldforge_paths_finish_writes) and the descriptions of the variations of a
 * WooCommerce product (`variations` => ids of the variations of the translation,
 * LANGFORGE_WooCommerce_Variations::descriptions_finish_writes). A kind with none is left out.
 *
 * @return array{ff?:string,variations?:int}
 */
    public static function places_finish_writes($source_id, $target_id) {
        $places = [];
        $ff = self::fieldforge_paths_finish_writes($source_id);
        if ($ff) {
            $places['ff'] = $ff;
        }
        if (class_exists('LANGFORGE_WooCommerce_Variations') && method_exists('LANGFORGE_WooCommerce_Variations', 'descriptions_finish_writes')) {
            $variations = LANGFORGE_WooCommerce_Variations::instance()->descriptions_finish_writes($source_id, $target_id);
            if ($variations) {
                $places['variations'] = $variations;
            }
        }
        return $places;
    }

    /**
 * Heuristic: does $val look like something the AI shouldn't be asked
 * to translate? Matches HEX colours, JSON blobs, URLs, file paths,
 * CSS/style values, enum-like single tokens. These used to sneak into
 * translate_bulk and crash the whole batch on empty-response retry.
 */
    private static function looks_non_translatable($val) {
        // Whitespace-trimmed for pattern checks.
        $t = trim($val);

        // HEX colour: #fff or #ffffff or #ffffffff
        if (preg_match('/^#[0-9a-fA-F]{3,8}$/', $t)) return true;

        // Starts with JSON opening (object or array of scalars).
        if ($t !== '' && ($t[0] === '{' || $t[0] === '[')) {
            $decoded = json_decode($t, true);
            if (is_array($decoded)) return true;
        }

        // URL / protocol-less URL / email.
        if (preg_match('#^(https?:)?//#', $t)) return true;
        if (preg_match('/^[\w.\-+]+@[\w.\-]+\.[a-z]{2,}$/i', $t)) return true;

        // File path (server FS or WP uploads).
        if (preg_match('#^/[\w\-./]+\.(jpe?g|png|gif|webp|svg|mp4|mp3|pdf|zip)$#i', $t)) return true;

        // CSS-value-ish: rgb(...), rgba(...), calc(...), N(px|em|rem|%).
        if (preg_match('/^(rgba?|hsla?|calc|var|url)\s*\(/i', $t)) return true;
        if (preg_match('/^-?\d+(\.\d+)?(px|em|rem|%|pt|vh|vw|ch|ex)$/i', $t)) return true;

        // Single-word enum/slug/ID (no spaces, no punctuation except -_,
        // shorter than 30 chars) — things like "video", "marketplace",
        // "my-slug", "published". These ARE technically translatable but
        // they're almost always stored as programmatic values; translating
        // them breaks conditional logic / URL slugs.
        if (preg_match('/^[a-z][a-z0-9_-]{1,29}$/', $t) && strpos($t, ' ') === false) {
            return true;
        }

        return false;
    }

    /**
 * Ends the request with the error of the AI that lost a shortcode (LANGFORGE_Forge_API::SHORTCODES_LOST), if
 * that is what $result is: the person reads what the error says (it names what vanished, that nothing was
 * saved, and what to do), and the screens can tell it from the credits error by 'error'. Anything else is left
 * to the caller.
 *
 * @param mixed $result The answer of the AI client for one text.
 * @param int $created_id The page that "Create + AI translate" has just made and this request translates (0 for the AI
 * button of a page that already exists): it is flagged, so that its edit screen says why it is
 * not translated.
 */
    private static function refuse_lost_shortcodes($result, $created_id = 0) {
        // The code as a string: the add-on's copy of the client (which has the constant) may not be the one that is loaded.
        if (is_wp_error($result) && $result->get_error_code() === 'langforge_ai_shortcodes_lost') {
            if ($created_id) {
                LANGFORGE_Translation_Failures::flag_created($created_id, LANGFORGE_Translation_Failures::CODE_SHORTCODES);
            }
            wp_send_json_error([
                'message' => $result->get_error_message(),
                'error'   => 'shortcodes_lost',
            ]);
        }
    }

    /** The answer of the handler when the credits ran out: the one the button turns into the checkout offer. */
    private static function refuse_exhausted_credits($result, $created_id = 0) {
        $err_data = $result->get_error_data();
        if ($created_id) {
            LANGFORGE_Translation_Failures::flag_created($created_id, LANGFORGE_Translation_Failures::CODE_CREDITS, is_array($err_data) ? $err_data : null);
        }
        wp_send_json_error([
            'message'    => $result->get_error_message(),
            'error'      => 'credits_exhausted',
            // A free trial that cannot pay is told so (the screen does not say "your account has no credits" to it).
            'trial'      => !empty($err_data['trial']),
            'remaining'  => $err_data['remaining'] ?? 0,
            'reset_date' => $err_data['reset_date'] ?? '',
            // Where credits are bought (LANGFORGE_Forge_API: the server's avakode.com page, else the credits page).
            'link'       => $err_data['link'] ?? '',
        ] + (isset($err_data['partial']) && is_array($err_data['partial']) ? ['partial' => $err_data['partial']] : []));
    }

    /**
 * Whether a text that went out did not come back translated: an error, something that is not text, or nothing.
 * A source text that is not there (an empty excerpt) was not sent, and owes nothing.
 */
    private static function ai_part_failed($source_text, $result) {
        if (trim((string) $source_text) === '') {
            return false;
        }
        return is_wp_error($result) || !is_string($result) || trim($result) === '';
    }

    /**
 * The parts a body is translated in: one for a short body (the request it always was), the pieces the cutter of the
 * AI button makes of a long one (LANGFORGE_Forge_API::split_content_for_translation: at the end of a block, a line, a
 * row or a sentence), and what stood between two pieces (the translated pieces are put together with it). A client of
 * the service without the cutter (an older Pro add-on whose copy of it is loaded) gets the body whole, as before.
 *
 * @return array|WP_Error ['parts' => string, 'glue' => string], or the error of a body that has no place to cut.
 */
    private static function content_parts($content) {
        if (class_exists('LANGFORGE_Forge_API') && is_callable(['LANGFORGE_Forge_API', 'split_content_for_translation'])) {
            $glue  = [];
            $parts = LANGFORGE_Forge_API::split_content_for_translation($content, $glue);
            if (is_wp_error($parts)) {
                return $parts;
            }
            if (is_array($parts) && $parts) {
                return ['parts' => array_values($parts), 'glue' => is_array($glue) ? array_values($glue) : []];
            }
        }
        return ['parts' => [(string) $content], 'glue' => []];
    }

    /** The translated parts of a body put together the way the body was written (one line break where the cutter knows no glue). */
    private static function join_content_parts(array $pieces, array $glue) {
        $out = '';
        foreach (array_values($pieces) as $i => $piece) {
            if ($i > 0) {
                $out .= isset($glue[$i - 1]) ? $glue[$i - 1] : "\n";
            }
            $out .= trim((string) $piece);
        }
        return $out;
    }

    /**
 * Whether the comments of the blocks of the editor are not the same in the text that came back as in the source: the
 * number of <!-- wp:name --> and of <!-- /wp:name --> must be (a body that lost one would be a page the editor cannot open).
 */
    private static function block_comments_differ($source, $translated) {
        foreach (['<!-- wp:', '<!-- /wp:'] as $comment) {
            if (substr_count((string) $source, $comment) !== substr_count((string) $translated, $comment)) {
                return true;
            }
        }
        return false;
    }

    /** Whether an error is the service's word that it took nothing for the request: a 5xx with `charged: 0` (LANGFORGE_Forge_API::post keeps the figure). */
    private static function charged_nothing($error) {
        $data = is_wp_error($error) ? $error->get_error_data() : null;
        return is_array($data) && isset($data['status']) && (int) $data['status'] >= 500
            && isset($data['charged']) && is_numeric($data['charged']) && (float) $data['charged'] === 0.0;
    }

    /** The seconds a request of the AI may take before PHP gives up on the script (the client waits 90 seconds for the service). */
    const AI_REQUEST_TIME_LIMIT = 120;

    /**
 * Before every request of the AI: the time limit of the script starts again. A long post is a dozen requests one after
 * the other in the same call, and the limit of a host (30 seconds is usual) would stop it in the middle of the job.
 */
    protected function extend_time_limit() {
        if (!function_exists('set_time_limit')) {
            return;
        }
        $disabled = array_map('trim', explode(',', (string) $this->php_disabled_functions()));
        if (in_array('set_time_limit', $disabled, true)) {
            return;
        }
        $this->set_php_time_limit(self::AI_REQUEST_TIME_LIMIT);
    }

    /** The functions the host switched off (a seam: the setting cannot be changed in a running script). */
    protected function php_disabled_functions() {
        return ini_get('disable_functions');
    }

    /** set_time_limit (a seam). */
    protected function set_php_time_limit($seconds) {
        // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a long translation is many requests in one call; checked for availability above
        @set_time_limit($seconds);
    }

    /** What the person is told when no text came back: the reason of the service if there is one. */
    private static function ai_failure_message($ai_error) {
        $detail = is_wp_error($ai_error) ? (string) $ai_error->get_error_message() : '';
        // The idempotency layer's own sentences (a lost answer, a request still running) are said as they are: they are about the
        // repeat being free, not about a failure of the translation, and they have no «AI translation failed:» in front of them.
        if ($detail !== '' && in_array((string) $ai_error->get_error_code(), ['ai_connection_lost', 'ai_in_progress', 'ai_key_reused'], true)) {
            return $detail;
        }
        if ($detail !== '' && stripos($detail, 'daily_limit') !== false) {
            return __('AI daily translation limit reached. Please try again later or upgrade your plan.', 'langforge');
        }
        if ($detail !== '') {
            /* translators: %s: the underlying AI error message. */
            return sprintf(__('AI translation failed: %s', 'langforge'), $detail);
        }
        return __('AI translation returned no content — nothing was changed. Check your AI credits/limits and try again.', 'langforge');
    }

    /**
 * A refusal of run_ai_translation: the WP_Error a caller reads, and the answer the button makes of it.
 *
 * @param array|null $ajax What the button answers (wp_send_json_error): ['message' => $message] when null.
 * @param int|null $status The HTTP status the button answers with (null: the default one).
 * @param array|null $credits What the service has charged for this run so far (see credits_since); null: none known.
 */
    private static function run_refusal($code, $message, $ajax = null, $status = null, $credits = null) {
        $data = ['ajax' => $ajax !== null ? $ajax : ['message' => $message]];
        if ($status !== null) {
            $data['status'] = $status;
        }
        if ($credits !== null) {
            $data['credits'] = $credits;
        }
        return new WP_Error($code, $message, $data);
    }

    /** An error that was made before (a refusal of a caller's check, of the service) with what the run has charged added to its data. */
    private static function with_credits(WP_Error $error, $credits) {
        if ($credits === null) {
            return $error;
        }
        $data = $error->get_error_data();
        $data = is_array($data) ? $data : [];
        $data['credits'] = $credits;
        return new WP_Error($error->get_error_code(), $error->get_error_message(), $data);
    }

    /** The AI client's running count of what the service charged (null when the client keeps none). */
    private static function credits_snapshot($ai) {
        if (!method_exists($ai, 'credits_report')) {
            return null;
        }
        $report = $ai->credits_report();
        return is_array($report) ? $report : null;
    }

    /**
 * What the service has charged for the calls since $before: ['charged' => int|null, 'remaining' => int|null].
 * 'charged' is null when a call of the run came back without the figure (it was made and its price is not known).
 */
    private static function credits_since($ai, $before) {
        $after = $before === null ? null : self::credits_snapshot($ai);
        if ($after === null) {
            return null;
        }
        $uncounted = (int) ($after['uncounted'] ?? 0) - (int) ($before['uncounted'] ?? 0);
        return [
            'charged'   => $uncounted > 0 ? null : max(0, (int) ($after['charged'] ?? 0) - (int) ($before['charged'] ?? 0)),
            'remaining' => isset($after['remaining']) && is_numeric($after['remaining']) ? (int) $after['remaining'] : null,
        ];
    }

    /** The error of a text the service refused for lack of credits, or that came back without its shortcodes: null for any other answer. */
    private static function part_error($result, $created_id, $credits) {
        if (!is_wp_error($result)) {
            return null;
        }
        $code = $result->get_error_code();
        if ($code === 'credits_exhausted') {
            $err_data = $result->get_error_data();
            if ($created_id) {
                LANGFORGE_Translation_Failures::flag_created($created_id, LANGFORGE_Translation_Failures::CODE_CREDITS, is_array($err_data) ? $err_data : null);
            }
            return self::with_credits($result, $credits);
        }
        // The code as a string: the add-on's copy of the client (which has the constant) may not be the one that is loaded.
        if ($code === 'langforge_ai_shortcodes_lost') {
            if ($created_id) {
                LANGFORGE_Translation_Failures::flag_created($created_id, LANGFORGE_Translation_Failures::CODE_SHORTCODES);
            }
            return self::with_credits($result, $credits);
        }
        return null;
    }

    /** What the button sends when run_ai_translation refused: the answer it always sent for that refusal. */
    private static function answer_run_refusal(WP_Error $error) {
        if ($error->get_error_code() === 'credits_exhausted') {
            // The page "Create + AI translate" made was flagged by the run; the button only sends the answer.
            self::refuse_exhausted_credits($error, 0);
        }
        self::refuse_lost_shortcodes($error, 0);
        $data   = $error->get_error_data();
        $ajax   = is_array($data) && isset($data['ajax']) && is_array($data['ajax']) ? $data['ajax'] : ['message' => $error->get_error_message()];
        $status = is_array($data) && isset($data['status']) ? (int) $data['status'] : null;
        if ($status !== null) {
            wp_send_json_error($ajax, $status);
        }
        wp_send_json_error($ajax);
    }

    /**
 * Whether the current user may spend the credits of the site on an AI translation. Credits are the owner's money: the
 * right to edit one's own draft is not enough. By default the roles that edit the posts of others (editor and up); the
 * owner of the site moves the line with the `langforge_ai_credits_capability` filter (e.g. to 'edit_posts', or to a
 * capability of his own).
 *
 * @return bool
 */
    public static function may_spend_ai_credits() {
        $capability = apply_filters('langforge_ai_credits_capability', 'edit_others_posts');
        return is_string($capability) && $capability !== '' && current_user_can($capability);
    }

    /**
 * What an AI answer may put into a page: no new script, frame or event handler. WordPress filters a save only for a user
 * without unfiltered_html; an administrator is not filtered, so an answer that carries markup the model added (or was told
 * to add by the text it translated) would land in the page as it is. An answer that holds no more of that kind of markup
 * than the text it translates (the video of the post stays a video) is kept as it is; one that holds more is cleaned of it
 * (LANGFORGE_Html_Guard).
 *
 * @param mixed $answer The answer of the AI for one text.
 * @param string|null $source The text it translates.
 * @return mixed The answer, cleaned where it brought new markup of that kind; what is not a string comes back as it came.
 */
    public static function clean_ai_text($answer, $source = null) {
        if (!is_string($answer)) {
            return $answer;
        }
        // Standard WordPress: whoever writes without unfiltered_html (an author, an editor on a multisite, cron with no user)
        // gets the filtered text, always. A person WordPress does not filter gets what the source already holds, no more
        // (LANGFORGE_Html_Guard: sets of tags, attribute+value pairs and blocks, not a count of patterns).
        if (!class_exists('LANGFORGE_Html_Guard', false)) {
            require_once __DIR__ . '/class-html-guard.php';
        }
        return LANGFORGE_Html_Guard::clean_untrusted($answer, $source, current_user_can('unfiltered_html'));
    }

    /**
 * The AI Translate button. The nonce, the rights and the reading of the request are its own; the translation is
 * run_ai_translation, the one core every caller translates a post by.
 */
    public function ajax_ai_translate_post() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');

        $source_id   = intval($_POST['source_id'] ?? 0);
        $target_id   = intval($_POST['target_id'] ?? 0);
        if (!$source_id || !$target_id
            || !current_user_can('edit_post', $source_id)
            || !current_user_can('edit_post', $target_id)
            || !self::may_spend_ai_credits()) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        $source_lang = sanitize_text_field(wp_unslash($_POST['source_lang'] ?? ''));
        $target_lang = sanitize_text_field(wp_unslash($_POST['target_lang'] ?? ''));

        // The second step of "Create + AI translate" says so (admin.js): the run flags the page it made, so that
        // whatever failed is told on its edit screen (see run_ai_translation).
        $result = $this->run_ai_translation($source_id, $target_lang, [
            'target_id'    => $target_id,
            'source_lang'  => $source_lang,
            'after_create' => !empty($_POST['after_create']),
        ]);
        if (is_wp_error($result)) {
            self::answer_run_refusal($result);
            return;
        }

        wp_send_json_success([
            /* translators: %d: number of fields that were translated. */
            'message'    => sprintf(_n('Translated %d field successfully.', 'Translated %d fields successfully.', (int) $result['translated_count'], 'langforge'), (int) $result['translated_count']),
            'target_id'  => $result['target_id'],
            'edit_url'   => $result['edit_url'],
        ]);
    }

    /**
 * Translates a post with the AI of Lang Forge into a translation of it: the title, the content and the excerpt
 * one request each, the meta of the post in one batch, the fields of Field Forge, the descriptions of the
 * variations of a WooCommerce product, the SEO meta; with the glossary and the model of the site, the shortcodes
 * kept out of the AI's hands, and what came back kept for a day (LANGFORGE_Part_Cache) so that a second try pays
 * only for what failed. This is what the AI button of the Translations box does (ajax_ai_translate_post), and
 * nothing else translates a post differently.
 *
 * Rights are the caller's: the method checks none (like create_translation).
 *
 * @param int $source_id The post to translate from.
 * @param string $target_lang The language to translate into.
 * @param array $opts {
 * @type int $target_id The translation to write into. Without it the translation the post has in that
 * language is used.
 * @type string $source_lang The language of the source (default: the language of the post).
 * @type string $mode 'write' (default: as the button, whatever the status of the translation is) or
 * 'draft_only': no translation makes a draft (after the texts came back, so that
 * a refusal leaves nothing behind), a draft or a pending translation is
 * updated, any other status is refused before the AI is asked for anything.
 * @type bool $after_create The translation is the page "Create + AI translate" has just made: a failure
 * is flagged on it, so that its edit screen says why it is not translated.
 * @type callable $verify_before_write function (int $target_id): true|WP_Error, called after the texts came back and
 * before anything is written (the caller's last look; 0 when nothing exists yet).
 * @type int $max_credits The most the run may spend (default: no limit, as the button runs). Before every
 * request (a text, a custom field, a field of Field Forge, a description of a variation,
 * an SEO field) the run checks that what the service has charged so far plus the table
 * price of that request stays within it; when it does not, nothing more is asked, what
 * came back is written, and the answer says which parts were left (see below).
 * A request that is dearer than the table says (a very long text) cannot be known
 * beforehand: the one after it is not started.
 * @type int $part_credits The table price of one request (default 1, the price of the action `translate`).
 * }
 * @return array|WP_Error ['target_id', 'translated_count', 'edit_url', 'created', 'credits' => ['charged', 'remaining']
 * (only from a client that counts), and when max_credits stopped the run 'stopped_at_budget' => true and
 * 'untranslated' => the parts that were left (title, content, excerpt, custom_fields, field_forge_fields,
 * variation_descriptions, seo_title, seo_description)]; or the error (langforge_ai_over_budget: not even the
 * first request fits, nothing was asked or written). The error's data may hold 'ajax' (what the
 * button answers), 'status', and 'credits' (what the service has charged for the run, when the
 * AI was already asked). credits_exhausted and langforge_ai_shortcodes_lost are the errors of the
 * client, as they came.
 */
    public function run_ai_translation(int $source_id, string $target_lang, array $opts = []) {
        $draft_only = isset($opts['mode']) && $opts['mode'] === 'draft_only';
        $target_id  = isset($opts['target_id']) ? (int) $opts['target_id'] : 0;

        // The second step of "Create + AI translate" says so. The button then leaves for the edit screen of
        // the page it made, and whatever failed must be told there, once, from here: the screen reads the flag, not the
        // address (LANGFORGE_Translation_Failures::render_created_notice). Until a good answer takes the flag back,
        // the page counts as one the AI did not translate, so every way out below is covered, and a request that ends
        // with no answer at all (a fatal error, a timeout) too; a refusal that knows its reason replaces it. The AI
        // button of a page that already exists does not ask: its person stays on the screen and reads the toast.
        $created_id = !empty($opts['after_create']) ? $target_id : 0;
        if ($created_id) {
            LANGFORGE_Translation_Failures::flag_created($created_id, LANGFORGE_Translation_Failures::CREATED_OTHER);
        }

        // AI translation lives in langforge-pro. On Free-only sites the
        // class is absent — return a clean error rather than fataling.
        if (!class_exists('LANGFORGE_AI_Client')) {
            return self::run_refusal('langforge_ai_unavailable', __('AI translation requires the Lang Forge Pro add-on.', 'langforge'));
        }
        $ai = LANGFORGE_AI_Client::instance();
        if (!$ai->is_configured()) {
            return self::run_refusal('langforge_ai_not_configured', __('AI translation not configured. Go to Lang Forge → Settings.', 'langforge'));
        }
        // Enforce it server-side too. is_configured only proves a key is
        // cached — after a downgrade (licence revoked, add-on still active) that
        // key lingers, so without this check a lapsed site could keep spending
        // AI credits. The add-on reports the feature off on Free / expired plans.
        if (!LANGFORGE_Pro_Bridge::instance()->is_enabled('ai_translation')) {
            return self::run_refusal('langforge_ai_disabled', __('AI translation is not enabled in Lang Forge Pro on this site.', 'langforge'), null, 403);
        }

        $source_lang = array_key_exists('source_lang', $opts) ? (string) $opts['source_lang'] : (string) $this->get_post_language($source_id);

        if (!$source_lang || !$target_lang) {
            return self::run_refusal('langforge_ai_missing_params', __('Missing required parameters.', 'langforge'));
        }

        $source = get_post($source_id);
        if ($target_id <= 0 && $source) {
            // A caller that names no translation means the one the post has (and the button always names one).
            $target_id = $draft_only ? (int) $this->get_translation($source_id, $target_lang) : 0;
            if ($target_id <= 0 && !$draft_only) {
                return self::run_refusal('langforge_ai_no_target', 'The post has no translation to write into in this language: name it with the option target_id.');
            }
        }
        $target = $target_id > 0 ? get_post($target_id) : null;
        // When the translation was last saved, before the AI is asked: a save while it works (a person, a publication) means the
        // paid parts of a stop for credits are not written over it (partial_after_credit_stop).
        $target_saved = $target ? (string) ($target->post_modified_gmt ?? '') : '';
        if (!$source || ($target_id > 0 && !$target)) {
            if ($draft_only && $source) {
                return self::run_refusal('langforge_ai_target_missing', sprintf('Lang Forge links post %d to a translation (post %d) that no longer exists.', $source_id, $target_id));
            }
            return self::run_refusal('langforge_ai_post_not_found', __('Post not found.', 'langforge'));
        }

        if ($draft_only) {
            // A draft is all this mode writes into, and it is known before the AI is asked: a refusal here costs nothing.
            $refusal = $this->draft_only_refusal($source_id, $source, $target, $target_id, $target_lang, false);
            if ($refusal === null && trim((string) $source->post_title) === '' && trim((string) $source->post_content) === '' && trim((string) $source->post_excerpt) === '') {
                $refusal = new WP_Error('langforge_ai_nothing_to_translate', sprintf('Post %d has no title, body or excerpt to translate.', $source_id));
            }
            if ($refusal !== null) {
                return $refusal;
            }
        }

        // "Finish translation" of a translation that keeps paid parts (Q228 round 5), known before the AI is asked, so that a refusal
        // costs nothing: one in the trash is not written into, and a partial one a person has edited since its parts were written is
        // not written over (a mixed body would put what they translated by hand back into the language of the original).
        if ($target_id > 0 && LANGFORGE_Partial_Translation::has_paid_parts($target_id)) {
            if (LANGFORGE_Partial_Translation::is_trashed($target_id)) {
                return self::run_refusal('langforge_ai_target_trashed', LANGFORGE_Partial_Translation::trashed_message());
            }
            if (LANGFORGE_Partial_Translation::edited($target_id)) {
                return self::run_refusal('langforge_partial_edited', LANGFORGE_Partial_Translation::edited_message());
            }
        }

        // A translation the bulk path of the Pro add-on left partial (Q228) is finished by that path: its paid parts are kept
        // under the keys of that path (the title and the excerpt in one request, the body in pieces of its own), which this
        // path does not ask by, and asked here they would all be paid for again. Only the missing parts are paid for, whatever
        // became of the run it was part of (finished, dismissed, another one started).
        if ($target_id > 0 && LANGFORGE_Partial_Translation::via($target_id) === LANGFORGE_Partial_Translation::VIA_BULK
            && class_exists('LANGFORGE_Bulk_Actions') && LANGFORGE_Partial_Translation::bulk_finish_available()) {
            return LANGFORGE_Bulk_Actions::finish_partial($source_id, $target_id, $source_lang, $target_lang, [
                'draft_only'          => $draft_only,
                'verify_before_write' => isset($opts['verify_before_write']) && is_callable($opts['verify_before_write']) ? $opts['verify_before_write'] : null,
                'max_credits'         => array_key_exists('max_credits', $opts) && $opts['max_credits'] !== null ? (int) $opts['max_credits'] : null,
            ]);
        }

        // The body is cut before the first request: a body with no place to cut cannot go out whole (the service would cut the
        // answer at 4096 tokens and say nothing), and the refusal costs nothing, not even the title.
        $body = !empty($source->post_content) ? self::content_parts($source->post_content) : ['parts' => [], 'glue' => []];
        if (is_wp_error($body)) {
            return self::run_refusal($body->get_error_code(), $body->get_error_message());
        }

        // What the service charges for this run is what the client counts from here (null: it keeps no count).
        $credits_before = self::credits_snapshot($ai);
        $credits_now    = function () use ($ai, $credits_before) {
            return self::credits_since($ai, $credits_before);
        };

        // With a budget every request below goes through the gate (it stands in for the client from here on); without one
        // the AI client is asked directly, as it always was. What the service charged is still read from the client itself
        // ($credits_now above holds it).
        $gate = null;
        if (array_key_exists('max_credits', $opts) && $opts['max_credits'] !== null) {
            $gate = new LANGFORGE_AI_Budget_Gate($ai, (int) $opts['max_credits'], isset($opts['part_credits']) ? (int) $opts['part_credits'] : 1, $credits_before);
            $ai   = $gate;
        }
        $begin = function ($part) use ($gate) {
            if ($gate !== null) {
                $gate->begin($part);
            }
        };
        // A request of the AI starts the time limit of the script again (a long post is a dozen of them in one call).
        $extend = function () {
            $this->extend_time_limit();
        };

        $translated_count = 0;
        // a failed run is never reported as a success: when a text of the page did not come back, the error
        // below tells why (a limit of the service, a failure) instead of a green "Translated 0 fields successfully".

        // The three texts are translated first and written afterwards. A text in which the AI lost or changed a
        // shortcode comes back as the error LANGFORGE_Forge_API::SHORTCODES_LOST, and that refuses the whole
        // translation (self::part_error): a title in the language of the translation over a content
        // that is not, or a green "Translated 1 fields successfully" about a page whose form or gallery is broken,
        // would be worse than telling the person and leaving the translation as it was.

        // The service charges for every text that works, so a text that came back is kept for a day
        // (LANGFORGE_Part_Cache: under the kind of text, the languages, the model and the glossary it was translated
        // with), and a second try - the Retry button, the AI button again - asks only for what failed. The keys of this
        // request are dropped when the page is written: a person who translates it again wants a new one.
        $cache_keys = [];
        $last_key = null;
        $translate_part = function ($kind, $text, $context) use ($ai, $source_lang, $target_lang, &$cache_keys, &$last_key, $extend) {
            $last_key = null;
            if (trim((string) $text) === '') {
                return $ai->translate($text, $source_lang, $target_lang, $context);
            }
            $glossary = [];
            if (class_exists('LANGFORGE_Glossary')) {
                $terms = LANGFORGE_Glossary::instance();
                if (is_object($terms) && method_exists($terms, 'get_payload_for_translate')) {
                    $glossary = $terms->get_payload_for_translate($source_lang, $target_lang, $text);
                }
            }
            $model = method_exists($ai, 'current_model') ? $ai->current_model() : '';
            $key   = LANGFORGE_Part_Cache::key($kind, $source_lang, $target_lang, $text, [$model, $glossary]);
            $cache_keys[] = $key;
            $last_key     = $key;
            $kept = LANGFORGE_Part_Cache::get($key);
            if (is_string($kept) && trim($kept) !== '') {
                return $kept;
            }
            $extend();
            $translated = $ai->translate($text, $source_lang, $target_lang, $context);
            if (is_string($translated) && trim($translated) !== '') {
                LANGFORGE_Part_Cache::put($key, $translated);
            }
            return $translated;
        };

        // A request the budget refused is a stop, not a failure: the part stays as it is (null here), the parts after it
        // are asked in their turn (the gate refuses them too, and a part kept from an earlier try is still free).
        // A translation the credits stopped in the middle of (Q228): the parts that were paid for are put back into the cache of
        // parts, so that this run asks for the missing ones only, also when the cache has expired in the meantime.
        if ($target_id > 0) {
            LANGFORGE_Partial_Translation::seed($target_id);
        }
        // Translate title
        $begin(LANGFORGE_AI_Budget_Gate::PART_TITLE);
        $title_result = $translate_part('title', $source->post_title, 'page/post title');
        $title_held   = LANGFORGE_AI_Budget_Gate::is_denial($title_result);
        if ($title_held) {
            $title_result = null;
        }
        // The credits ended: what was paid for is kept (see the end of the texts below); a lost shortcode refuses the run as before.
        $credit_stop = null;
        if (($refused = self::part_error($title_result, $created_id, $credits_now())) !== null) {
            if ($refused->get_error_code() !== 'credits_exhausted') {
                return $refused;
            }
            $credit_stop  = $refused;
            $title_result = null;
        }

        // A part that went out and did not come back whole (an error, nothing, blanks) ends the request: the page
        // cannot be written half translated, and the texts after it are not paid for.
        $broken = !$title_held && $credit_stop === null && self::ai_part_failed($source->post_title, $title_result) ? $title_result : null;

        // Translate content. A long body goes out in parts (the service answers with 4096 tokens at most and does not say
        // when it stopped there, so a long text in one request would come back cut and look like a success), every part
        // one request through the same gate; the body is one field of the translation: it is written when all its parts
        // are here, and never half. The parts that did come back are in the cache of the parts for a day.
        $content_result = null;
        // How many parts of the body came back, and of how many (the body of one part is the request it always was).
        $content_came  = 0;
        $content_total = 0;
        // The cache keys of the parts of the body, and of those whose own block comments came back changed.
        $content_keys = [];
        $lost_keys    = [];
        $content_pieces = [];
        $content_parts  = [];
        if ($broken === null && $credit_stop === null && !empty($source->post_content)) {
            $begin(LANGFORGE_AI_Budget_Gate::PART_CONTENT);
            $content_parts = $body['parts'];
            $content_total = count($content_parts);
            if ($content_total < 2) {
                $content_result = $translate_part('content', $source->post_content, 'blog post/page content with HTML');
                $content_keys[] = $last_key;
                $content_held   = LANGFORGE_AI_Budget_Gate::is_denial($content_result);
                if ($content_held) {
                    $content_result = null;
                }
                if (($refused = self::part_error($content_result, $created_id, $credits_now())) !== null) {
                    if ($refused->get_error_code() !== 'credits_exhausted') {
                        return $refused;
                    }
                    $credit_stop    = $refused;
                    $content_result = null;
                }
                $broken = $credit_stop === null && !$content_held && self::ai_part_failed($source->post_content, $content_result) ? $content_result : null;
            } else {
                $pieces = [];
                // The parts of the body that are not in the translation when the credits end (what "the rest" is priced by).
                $content_rest_parts = $content_parts;
                foreach ($content_parts as $i => $content_part) {
                    $piece = $translate_part('chunk', $content_part, sprintf('HTML content part %d of %d. Preserve all HTML tags.', $i + 1, $content_total));
                    $content_keys[] = $last_key;
                    if (LANGFORGE_AI_Budget_Gate::is_denial($piece)) {
                        break;
                    }
                    if (($refused = self::part_error($piece, $created_id, $credits_now())) !== null) {
                        if ($refused->get_error_code() !== 'credits_exhausted') {
                            return $refused;
                        }
                        // The credits ended inside the body: the parts that came back are kept, the rest is not asked.
                        $credit_stop = $refused;
                        break;
                    }
                    if (self::ai_part_failed($content_part, $piece)) {
                        // The parts after it are not paid for.
                        $broken = $piece === null ? '' : $piece;
                        break;
                    }
                    if (self::block_comments_differ($content_part, $piece)) {
                        $lost_keys[] = $last_key;
                    }
                    $pieces[] = $piece;
                }
                $content_came = count($pieces);
                if ($content_came === $content_total) {
                    $content_result = self::join_content_parts($pieces, $body['glue']);
                } elseif ($credit_stop !== null && $content_came > 0) {
                    // The paid parts in their places, the original's own parts in the others: the body stays whole, partly in each
                    // language. A paid part whose block comments came back changed cannot be written and would only be refused again
                    // (a whole answer drops it, below): it is dropped from the cache too and not kept (kept, "Finish translation" would
                    // put it back and be refused every time), its original stays in its place, and it counts with the rest (m5).
                    $mixed = $content_parts;
                    $good  = 0;
                    foreach ($pieces as $i => $piece) {
                        if (in_array($content_keys[$i], $lost_keys, true)) {
                            continue;
                        }
                        $mixed[$i] = $piece;
                        unset($content_rest_parts[$i]);
                        $good++;
                    }
                    LANGFORGE_Part_Cache::forget(array_filter($lost_keys));
                    $content_came   = $good;
                    $content_result = $good > 0 ? self::join_content_parts(array_values($mixed), $body['glue']) : null;
                }
                $content_pieces = $pieces;
            }
            // A body that came back with another number of block comments than it went out with is not written: the editor
            // cannot open such a page. What came back stays in the cache of the parts, so that a second try pays only for the
            // texts that are missing, and the texts after the body are not asked.
            if ($credit_stop !== null && is_string($content_result) && self::block_comments_differ($source->post_content, $content_result)) {
                // The credits ended and what was paid for does not make a body the editor can open: the body is not written, the parts
                // stay in the cache of parts (and are kept with the translation), the finishing pays for the rest only.
                $content_result = null;
                $content_came   = 0;
            }
            if (is_string($content_result) && trim($content_result) !== '' && self::block_comments_differ($source->post_content, $content_result)) {
                // The parts whose comments changed are asked again by a second try (an answer kept would fail the same way for a
                // day); the others are kept. When no single part changed (a comment moved to the next one), none is trusted.
                LANGFORGE_Part_Cache::forget(array_filter($lost_keys ? $lost_keys : $content_keys));
                $message = __('The translation of this post was not saved: the number of block comments of the editor in it does not match the original. What came back is kept for a day, so a second try pays only for what still has to be translated. Try again, or translate this post by hand.', 'langforge');
                return self::run_refusal('langforge_ai_blocks_lost', $message, ['message' => $message, 'error' => 'blocks_lost'], null, $credits_now());
            }
        }

        // Translate excerpt
        $excerpt_result = null;
        if ($broken === null && $credit_stop === null && !empty($source->post_excerpt)) {
            $begin(LANGFORGE_AI_Budget_Gate::PART_EXCERPT);
            $excerpt_result = $translate_part('excerpt', $source->post_excerpt, 'post excerpt/summary');
            $excerpt_held   = LANGFORGE_AI_Budget_Gate::is_denial($excerpt_result);
            if ($excerpt_held) {
                $excerpt_result = null;
            }
            if (($refused = self::part_error($excerpt_result, $created_id, $credits_now())) !== null) {
                if ($refused->get_error_code() !== 'credits_exhausted') {
                    return $refused;
                }
                $credit_stop    = $refused;
                $excerpt_result = null;
            }
            $broken = $credit_stop === null && !$excerpt_held && self::ai_part_failed($source->post_excerpt, $excerpt_result) ? $excerpt_result : null;
        }

        // The credits ended (Q228): what was paid for is not thrown away.
        $partial = null;
        if ($credit_stop !== null) {
            $partial = $this->partial_after_credit_stop($credit_stop, $source, $target, $target_id, $title_result, $content_result, $excerpt_result, $content_parts, $content_came, $content_total, $cache_keys, $target_saved, isset($content_rest_parts) && $content_result !== null ? array_values($content_rest_parts) : null);
            if (is_wp_error($partial)) {
                return self::with_credits($partial, $credits_now());
            }
        }

        if ($broken !== null) {
            // Some of the texts came back and one did not: that is "only part of the post"; nothing came back: the
            // reason of the service, as before. Either way nothing is written - not the title that did come back,
            // not the snapshot of the source, and the failure record of the language stays (the Retry button).
            $came_back = $content_came > 0;
            foreach ([$title_result, $content_result, $excerpt_result] as $result) {
                if (is_string($result) && trim($result) !== '') {
                    $came_back = true;
                }
            }
            // The service refused the answer of the part before it charged (a 5xx that says `charged: 0`: an empty, cut or unusable
            // answer, Q228): the key of the part is closed (Forge_AI_Retry), so the person is told that nothing was charged for it and
            // to try again, and - when other parts came back, paid for and kept in the cache of parts - that a second try pays for the
            // rest only. Nothing is written, as for any part that did not come back.
            if (self::charged_nothing($broken)) {
                $message = trim((string) $broken->get_error_message());
                if ($message === '' || $message === 'API error') {
                    $message = __('The AI answer could not be used, so nothing was charged for it. Try again.', 'langforge');
                }
                if (!$came_back) {
                    return self::run_refusal('langforge_ai_failed', $message, null, null, $credits_now());
                }
                $message .= ' ' . __('The parts that came back are kept for a day, so a second try pays only for the rest.', 'langforge');
                return self::run_refusal(LANGFORGE_Translation_Failures::CODE_PARTIAL, $message, [
                    'message' => $message,
                    'error'   => LANGFORGE_Translation_Failures::CODE_PARTIAL,
                ], null, $credits_now());
            }
            if ($came_back) {
                $message = LANGFORGE_Translation_Failures::reason_text(LANGFORGE_Translation_Failures::CODE_PARTIAL);
                return self::run_refusal(LANGFORGE_Translation_Failures::CODE_PARTIAL, $message, [
                    'message' => $message,
                    'error'   => LANGFORGE_Translation_Failures::CODE_PARTIAL,
                ], null, $credits_now());
            }
            // The idempotency layer's codes (a lost answer, a request still running, a key used for other figures) keep their
            // code, so that a caller (the MCP tool) can tell them from a failure of the translation; the words are the layer's.
            $broken_code = is_wp_error($broken) ? (string) $broken->get_error_code() : '';
            if (in_array($broken_code, ['ai_connection_lost', 'ai_in_progress', 'ai_key_reused'], true)) {
                $message = self::ai_failure_message($broken);
                $ajax    = ['message' => $message, 'error' => $broken_code];
                $edata   = $broken->get_error_data();
                if ($broken_code === 'ai_in_progress' && is_array($edata) && isset($edata['retry_after'])) {
                    $ajax['retry_after'] = max(1, (int) $edata['retry_after']);
                }
                return self::run_refusal($broken_code, $message, $ajax, null, $credits_now());
            }
            return self::run_refusal('langforge_ai_failed', self::ai_failure_message($broken), null, null, $credits_now());
        }

        // The budget did not even cover the first request (no request went out, so nothing came back and nothing is
        // owed): there is nothing to write, and no draft is made for it.
        if ($gate !== null && $gate->stopped()) {
            $any_text = false;
            foreach ([$title_result, $content_result, $excerpt_result] as $result) {
                if (is_string($result) && trim($result) !== '') {
                    $any_text = true;
                }
            }
            if (!$any_text) {
                // A body that stopped between its parts (a post with nothing but a body) has been paid for in part: the parts
                // that came back are kept, nothing is written, and the one who asks again pays for the rest only.
                $message = $content_came > 0
                    ? sprintf('The budget of this translation (max_credits %d) ended inside the body: %d of its %d parts came back and are kept for a day, so that a second try pays only for the rest. Nothing was written.', (int) $opts['max_credits'], $content_came, $content_total)
                    : sprintf('The first request of this translation does not fit in max_credits (%d): the AI was not asked and nothing was written.', (int) $opts['max_credits']);
                return self::run_refusal(LANGFORGE_AI_Budget_Gate::DENIED, $message, null, null, $credits_now());
            }
        }

        // A draft is all draft_only writes into, and the world may have changed while the service worked: the
        // translation may have been published, and the caller's own rights may have gone. The texts are paid for; a
        // refusal here writes nothing, and says what the run has charged.
        if ($draft_only && $target_id > 0) {
            clean_post_cache($target_id);
            $now     = get_post($target_id);
            $refusal = $now
                ? $this->draft_only_refusal($source_id, $source, $now, $target_id, $target_lang, true)
                : new WP_Error('langforge_ai_target_missing', sprintf('The %s translation (post %d) is gone. It disappeared while the AI was translating; nothing was written.', $target_lang, $target_id));
            if ($refusal !== null) {
                return self::with_credits($refusal, $credits_now());
            }
        }
        if (isset($opts['verify_before_write']) && is_callable($opts['verify_before_write'])) {
            $verdict = call_user_func($opts['verify_before_write'], $target_id);
            if (is_wp_error($verdict)) {
                return self::with_credits($verdict, $credits_now());
            }
        }

        // The draft of a language that has none is made now, when what goes into it is in hand.
        $created = false;
        if ($draft_only && $target_id <= 0) {
            $made = $this->create_translation($source_id, $target_lang);
            if (is_wp_error($made)) {
                return self::with_credits($made, $credits_now());
            }
            $target_id = (int) $made;
            $created   = true;
        }

        // Nothing was refused: write what came through.
        if (is_string($title_result) && trim($title_result) !== '') {
            // wp_update_post takes slashed data (it unslashes what it is given): a text is slashed first, or each backslash
            // of the translation (a path, a pattern, LaTeX) is eaten.
            wp_update_post(['ID' => $target_id, 'post_title' => wp_slash(self::clean_ai_text($title_result, $source->post_title))]);
            $translated_count++;
        }

        if (is_string($content_result) && trim($content_result) !== '') {
            wp_update_post(['ID' => $target_id, 'post_content' => wp_slash(self::clean_ai_text($content_result, $source->post_content))]);
            $translated_count++;
        }

        if (is_string($excerpt_result) && trim($excerpt_result) !== '') {
            wp_update_post(['ID' => $target_id, 'post_excerpt' => wp_slash(self::clean_ai_text($excerpt_result, $source->post_excerpt))]);
            $translated_count++;
        }

        // The credits ended: the parts that came back are in the draft, which is marked and stays a draft. Nothing else is asked
        // (the service would refuse it), the snapshot of the source is not taken, and the parts stay for "Finish translation".
        if ($partial !== null) {
            LANGFORGE_Partial_Translation::mark($target_id, $partial['done'], $partial['total'], $partial['need'], $partial['pieces'], LANGFORGE_Partial_Translation::VIA_SINGLE, self::fields_finish_writes($source_id), self::places_finish_writes($source_id, $target_id));
            return $this->partial_credit_error($credit_stop, $partial, $target_id, $credits_now());
        }

        // The three texts are in the page: what was kept for a second try is spent. (A run that stopped at its budget keeps
        // them: the try with a higher budget pays only for what is left.)
        if ($gate === null || !$gate->stopped()) {
            LANGFORGE_Part_Cache::forget($cache_keys);
        }

        // Translate ALL text postmeta in ONE batch API call
        $meta_to_translate = self::meta_to_translate($source_id);

        if (!empty($meta_to_translate)) {
            // Use bulk translate — single API call for all fields
            $segments = [];
            foreach ($meta_to_translate as $key => $val) {
                $segments[] = ['key' => $key, 'text' => $val];
            }
            $begin(LANGFORGE_AI_Budget_Gate::PART_FIELDS);
            $extend();
            $bulk_result = $ai->translate_bulk($segments, $source_lang, $target_lang);
            if (!is_wp_error($bulk_result) && is_array($bulk_result)) {
                foreach ($bulk_result as $key => $translated_val) {
                    if (!empty($translated_val)) {
                        // update_post_meta unslashes the value it is given: slashed here, the backslashes survive.
                        update_post_meta($target_id, $key, wp_slash(self::clean_ai_text($translated_val, isset($meta_to_translate[$key]) ? $meta_to_translate[$key] : '')));
                        $translated_count++;
                    }
                }
            }
        }

        // The descriptions of the variations of a variable WooCommerce product: the one text of a variation that
        // the translation says in its own words (the variations themselves are made when the translation is).
        if (class_exists('LANGFORGE_WooCommerce_Variations')) {
            $begin(LANGFORGE_AI_Budget_Gate::PART_VARIATIONS);
            $extend();
            $translated_count += LANGFORGE_WooCommerce_Variations::instance()->translate_descriptions($source_id, $target_id, $ai, $source_lang, $target_lang);
        }

        // ── Field Forge integration ──────────────────────────────
        // Field Forge stores values in its own wp_fieldforge_values table —
        // NOT wp_postmeta. Our postmeta loop above misses every Field Forge
        // field (text/textarea/wysiwyg inside groups, repeaters, flexible
        // content). Without this block, testers see "translation complete"
        // but Field Forge WYSIWYG editors keep the source-language text.
        // Reported 2026-04-17 on a tester site.

        // Matching algorithm: since parent_id is a DB row id (local to each
        // post), source and target rows share structure but not ids. Build
        // a "logical path" per row — chain of (field_name[row_index]) up
        // the parent tree — and match source→target rows by this path.
        global $wpdb;
        $ff_table = $wpdb->prefix . 'fieldforge_values';
        $ff_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $ff_table)) === $ff_table; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- related Forge table existence check
        if ($ff_exists) {
            // The table of Field Forge is written with $wpdb, which takes the text as it is: no slashing here.
            $begin(LANGFORGE_AI_Budget_Gate::PART_FF_FIELDS);
            $extend();
            $translated_count += $this->translate_fieldforge_values(
                $ff_table, $source_id, $target_id, $ai, $source_lang, $target_lang
            );
        }

        // Translate SEO meta if Rank Forge is active
        $seo_title = get_post_meta($source_id, '_rankforge_meta_title', true);
        if ($seo_title) {
            $begin(LANGFORGE_AI_Budget_Gate::PART_SEO_TITLE);
            $extend();
            $seo_title_t = $ai->translate($seo_title, $source_lang, $target_lang, 'SEO meta title');
            if (!is_wp_error($seo_title_t)) update_post_meta($target_id, '_rankforge_meta_title', wp_slash($seo_title_t));
        }
        $seo_desc = get_post_meta($source_id, '_rankforge_meta_description', true);
        if ($seo_desc) {
            $begin(LANGFORGE_AI_Budget_Gate::PART_SEO_DESC);
            $extend();
            $seo_desc_t = $ai->translate($seo_desc, $source_lang, $target_lang, 'SEO meta description');
            if (!is_wp_error($seo_desc_t)) update_post_meta($target_id, '_rankforge_meta_description', wp_slash($seo_desc_t));
        }

        // a successful re-translate brings the translation back in
        // sync with the source. Refresh the snapshot used by Content Diff
        // and clear the outdated flag so the post stops appearing in the
        // Translation Status "Out of Date" tile/list. Without this, the
        // user re-translates and the row still shows up flagged.
        // A run that stopped at its budget leaves parts untranslated: the translation is not in sync with the source,
        // so the snapshot is not taken and the flag stays.
        $stopped = $gate !== null && $gate->stopped();
        if ($translated_count > 0 && !$stopped) {
            $fresh_source = get_post($source_id);
            if ($fresh_source) {
                // The array goes through update_post_meta too, which unslashes every string in it.
                update_post_meta($target_id, '_langforge_source_snapshot', wp_slash([
                    'title'   => (string) $fresh_source->post_title,
                    'content' => (string) $fresh_source->post_content,
                ]));
            }
            delete_post_meta($target_id, '_langforge_needs_update');
            // Every part is translated now: a mark of a partial translation (Q228) goes.
            LANGFORGE_Partial_Translation::clear($target_id);
            // This language is translated now: a failed background translation of it is no longer news.
            LANGFORGE_Translation_Failures::clear($source_id, $target_lang);
        }

        if ($translated_count === 0) {
            return self::run_refusal('langforge_ai_failed', self::ai_failure_message(null), null, null, $credits_now());
        }

        if ($created_id && !$stopped) {
            LANGFORGE_Translation_Failures::unflag_created($created_id);
        }

        $done = [
            'target_id'        => $target_id,
            'translated_count' => $translated_count,
            'edit_url'         => self::edit_url($target_id, 'raw'),
            'created'          => $created,
        ];
        if ($stopped) {
            $done['stopped_at_budget'] = true;
            $done['untranslated']      = $gate->untranslated();
        }
        $credits = $credits_now();
        if ($credits !== null) {
            $done['credits'] = $credits;
        }
        return $done;
    }

    /**
 * The credits ended in the middle of a run: how far it got, and what is to be written. Returns the error of the run as it
 * was when nothing was paid for, an error when the paid parts are only kept (the translation is live, or it was saved while
 * the AI worked: it is read again here), or the facts of the partial translation that the run goes on to write into a draft.
 * N ('done') counts the parts that are written; a part that was paid for and cannot be written (a body whose block comments
 * came back changed) is kept with the translation, and "Finish translation" takes it for nothing.
 *
 * @param string $target_saved post_modified_gmt of the translation before the AI was asked.
 * @param string|null $content_rest The parts of a body in parts that are not in the written body (null: the parts after the ones that came).
 * @return array|WP_Error ['done','total','need','pieces'], or the error to end the run with.
 */
    private function partial_after_credit_stop($credit_stop, $source, $target, $target_id, $title_result, $content_result, $excerpt_result, array $content_parts, $content_came, $content_total, array $cache_keys, $target_saved = '', $content_rest = null) {
        $has = function ($text) {
            return is_string($text) && trim($text) !== '';
        };
        $title_owed   = trim((string) $source->post_title) !== '';
        $excerpt_owed = trim((string) $source->post_excerpt) !== '';
        $body_owed    = trim((string) $source->post_content) !== '';
        $title_done   = $title_owed && $has($title_result);
        $excerpt_done = $excerpt_owed && $has($excerpt_result);
        $body_whole   = $body_owed && $content_total < 2 && $has($content_result);
        $body_came    = $content_total < 2 ? ($body_whole ? 1 : 0) : (int) $content_came;
        $body_parts   = $body_owed ? max(1, (int) $content_total) : 0;

        $pieces = [];
        foreach ($cache_keys as $key) {
            $kept = LANGFORGE_Part_Cache::get($key);
            if ($kept !== null) {
                $pieces[$key] = $kept;
            }
        }

        $done  = ($title_done ? 1 : 0) + ($excerpt_done ? 1 : 0) + $body_came;
        $total = ($title_owed ? 1 : 0) + ($excerpt_owed ? 1 : 0) + $body_parts;
        if ($done === 0 && !$pieces) {
            return $credit_stop; // nothing was paid for: nothing to write
        }

        $rest_body = '';
        if ($body_owed && $body_came < $body_parts) {
            if ($content_total < 2) {
                $rest_body = (string) $source->post_content;
            } elseif (is_array($content_rest)) {
                $rest_body = implode("\n", $content_rest); // the parts that are not in the written body (m5)
            } else {
                $rest_body = implode("\n", array_slice($content_parts, $body_came));
            }
        }
        $need = LANGFORGE_Partial_Translation::credits_for_rest(
            $title_owed && !$title_done ? (string) $source->post_title : '',
            $rest_body,
            $excerpt_owed && !$excerpt_done ? (string) $source->post_excerpt : ''
        );

        $partial = ['done' => $done, 'total' => $total, 'need' => $need, 'pieces' => $pieces];
        if ($target_id <= 0 || !$target) {
            return $partial;
        }

        // A translation that is live is not written with half a translation; the paid parts are kept for the finishing.
        if (LANGFORGE_Partial_Translation::is_live_status($target->post_status)) {
            LANGFORGE_Partial_Translation::hold($target_id, $done, $total, $pieces);
            $partial['live'] = true;
            return $this->partial_credit_error($credit_stop, $partial, $target_id, null);
        }
        // The world may have changed while the AI worked: the translation is read again. Published or saved since the start
        // (by a person, by another run), it is not written over; the paid parts are kept, and the person is told that nothing changed.
        clean_post_cache($target_id);
        $now = get_post($target_id);
        if (!$now || LANGFORGE_Partial_Translation::is_live_status($now->post_status) || (string) ($now->post_modified_gmt ?? '') !== (string) $target_saved
            || LANGFORGE_Partial_Translation::edited($target_id)) {
            if ($now) {
                LANGFORGE_Partial_Translation::hold($target_id, $done, $total, $pieces);
            }
            $partial['changed'] = true;
            return $this->partial_credit_error($credit_stop, $partial, $target_id, null);
        }
        return $partial;
    }

    /** The credits_exhausted error of a run that kept what was paid for: the data of the server stay, 'partial' says what was kept. */
    private function partial_credit_error($credit_stop, array $partial, $target_id, $credits) {
        $entry = ['done' => $partial['done'], 'total' => $partial['total'], 'need' => $partial['need']];
        if (!empty($partial['changed'])) {
            $message = LANGFORGE_Partial_Translation::changed_message($partial['done'], $partial['total']);
        } elseif (!empty($partial['live'])) {
            $message = LANGFORGE_Partial_Translation::held_message($partial['done'], $partial['total']);
        } else {
            $message = LANGFORGE_Partial_Translation::message($entry);
        }
        $data = $credit_stop->get_error_data();
        $data = is_array($data) ? $data : [];
        $data['partial'] = [
            'target_id' => (int) $target_id,
            'done'      => $partial['done'],
            'total'     => $partial['total'],
            'need'      => $partial['need'],
            'held'      => !empty($partial['live']) || !empty($partial['changed']),
            'reason'    => !empty($partial['changed']) ? 'edited' : (!empty($partial['live']) ? 'published' : ''),
            'message'   => $message,
            'edit_url'  => self::edit_url($target_id, 'raw'),
        ];
        if ($credits !== null) {
            $data['credits'] = $credits;
        }
        // A free trial is told in the words of the client what is wrong (the button shows them as they are), and then how far it got.
        $words = !empty($data['trial']) ? trim($credit_stop->get_error_message() . ' ' . $message) : $message;
        return new WP_Error('credits_exhausted', $words, $data);
    }

    /**
 * Why draft_only does not write into this translation (null: it may). The record must be a translation of this post
 * (the same kind of post, kept in this language), and of any status but draft and pending it is live or on its way to
 * be (published, private, scheduled), or gone (trash, auto-draft).
 *
 * @param object|null $target The translation as it is read now (null: the language has none).
 */
    private function draft_only_refusal($source_id, $source, $target, $target_id, $target_lang, $after_the_call) {
        if ($target === null) {
            return null;
        }
        $kept_in = (string) $this->get_post_language($target_id);
        if ((string) $target->post_type !== (string) $source->post_type || $kept_in !== $target_lang) {
            return new WP_Error('langforge_ai_target_mismatch', sprintf(
                'Post %d is linked as the %s translation of post %d, but it is a %s kept in "%s". The link looks broken: check it in the Lang Forge box of the post. Nothing was written.',
                $target_id,
                $target_lang,
                $source_id,
                (string) $target->post_type,
                $kept_in
            ));
        }
        if (!in_array((string) $target->post_status, ['draft', 'pending'], true)) {
            return new WP_Error('langforge_ai_target_live', sprintf(
                'The %s translation (post %d) is %s, and this mode writes into a draft or a pending translation only.%s',
                $target_lang,
                $target_id,
                (string) $target->post_status,
                $after_the_call ? ' It changed while the AI was translating; nothing was written.' : ''
            ));
        }
        return null;
    }
}
