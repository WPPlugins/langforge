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
    }
    
    /**
 * Delete translation record when post is permanently deleted
 */
    public function delete_translation_record($post_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        $wpdb->delete($table, ['element_id' => $post_id]); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.

        // sibling posts' cached translation arrays listed this
        // deleted post — flush them so stale IDs don't leak into the next
        // get_translations call.
        $this->invalidate_all_cache();
    }

    /**
 * Enqueue Gutenberg sidebar script
 */
    public function enqueue_gutenberg_sidebar() {
        $languages = LANGFORGE_Core::instance()->get_active_languages();

        wp_enqueue_script(
            'avl-gutenberg-sidebar',
            LANGFORGE_PLUGIN_URL . 'assets/js/gutenberg-sidebar.js',
            ['wp-plugins', 'wp-edit-post', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', 'wp-api-fetch'],
            LANGFORGE_VERSION,
            true
        );

        wp_localize_script('avl-gutenberg-sidebar', 'langforgeGutenberg', [
            'languages' => $languages,
            'defaultLanguage' => LANGFORGE_Core::instance()->get_default_language(),
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce' => wp_create_nonce('langforge_admin_nonce'),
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

        // Don't modify URL for default language if hide option is enabled
        if ($hide_default && $post_lang === $default_lang) {
            return $permalink;
        }

        // Check if this post is a translation of the Front Page (fix)
        $front_page_id = (int) get_option('page_on_front');
        $is_front_page_translation = false;
        if ($front_page_id && get_option('show_on_front') === 'page') {
            $translations = $this->get_translations($front_page_id);
            if (isset($translations[$post_lang]) && (int) $translations[$post_lang] === $post_id) {
                $is_front_page_translation = true;
            }
        }

        // Always the *unlocalized* site root: on an /es/ page home_url('/')
        // returns `.../es/`, which no default-language permalink starts with —
        // the strpos test below would then fail and the language prefix would
        // never be applied to any link rendered on a non-default page.
        $home_url = LANGFORGE_Core::instance()->get_raw_home_url('/');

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
        if (!self::ai_translation_on() || !current_user_can('edit_post', $source_id) || !current_user_can('edit_post', $target_id)) {
            return '';
        }
        $label = __('Retry AI translation', 'langforge');
        $why   = LANGFORGE_Translation_Failures::reason_text($failure['code']);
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

    public function render_language_column($column, $post_id) {
        if ($column !== 'lf_language') {
            return;
        }

        $lang = get_post_meta($post_id, '_langforge_language', true);
        if (!$lang) {
            $lang = LANGFORGE_Core::instance()->get_default_language();
        }

        $languages = LANGFORGE_Core::instance()->get_active_languages();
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
                    $title .= ' — ' . LANGFORGE_Translation_Failures::reason_text($failure['code']);
                }
                echo wp_kses_post(self::edit_link_html($translations[$code], esc_html(strtoupper($code)) . ($failure ? LANGFORGE_Translation_Failures::mark_html($failure['code'], true) : ''), [
                    'class' => 'lf-col-trans lf-col-trans--exists' . ($failure ? ' lf-col-trans--failed' : ''),
                    'title' => $title,
                ]));
                if ($failure) {
                    // The draft is there and the machine translation of it failed: translate it again from here.
                    echo self::retry_ai_button_html($post_id, $translations[$code], $lang, $code, $failure, true); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every part is escaped in retry_ai_button_html
                }
            } elseif (isset($failures[$code])) {
                // Not translated, and it is known why: a mark with the reason, not a link. There is nothing to open;
                // the create button of the Translations box of the post makes the draft.
                $why = LANGFORGE_Translation_Failures::reason_text_without_draft($failures[$code]['code']);
                echo '<span class="lf-col-trans lf-col-trans--failed" title="' . esc_attr($info['native_name'] . ': ' . $why) . '">' . esc_html(strtoupper($code)) . wp_kses_post(LANGFORGE_Translation_Failures::mark_html($failures[$code]['code'])) . '</span>';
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
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix; IN list is integer IDs cast via intval.
        $all_translations = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom plugin table; integer IDs cast via intval.
            "SELECT t2.element_id, t2.language_code, t2.translation_group
             FROM $table t2
             INNER JOIN $table t1 ON t1.translation_group = t2.translation_group
             WHERE t1.element_id IN ($ids_str)"
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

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
            "SELECT element_id, language_code FROM $table WHERE translation_group = %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, value is %-prepared.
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

    public function get_translation_id($element_id, $element_type = 'post', $language = null, $return_original = false) {
        if (!$language) {
            $language = LANGFORGE_Core::instance()->get_current_language();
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
    
    public function link_translations($post_id_1, $post_id_2) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        $group1 = $this->get_translation_group($post_id_1);
        $group2 = $this->get_translation_group($post_id_2);

        if ($group1 && $group2 && $group1 !== $group2) {
            // Merge groups - update all items in group2 to group1
            $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                $table,
                ['translation_group' => $group1],
                ['translation_group' => $group2]
            );
        } elseif ($group1 && !$group2) {
            // Add post_id_2 to group1
            $lang2 = $this->get_post_language($post_id_2);
            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_2,
                'element_type' => get_post_type($post_id_2),
                'translation_group' => $group1,
                'language_code' => $lang2,
            ]);
        } elseif (!$group1 && $group2) {
            // Add post_id_1 to group2
            $lang1 = $this->get_post_language($post_id_1);
            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_1,
                'element_type' => get_post_type($post_id_1),
                'translation_group' => $group2,
                'language_code' => $lang1,
            ]);
        } else {
            // Create new group for both
            $max_group = $wpdb->get_var("SELECT MAX(translation_group) FROM $table"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            $new_group = ($max_group ?: 0) + 1;

            $lang1 = $this->get_post_language($post_id_1);
            $lang2 = $this->get_post_language($post_id_2);

            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_1,
                'element_type' => get_post_type($post_id_1),
                'translation_group' => $new_group,
                'language_code' => $lang1,
            ]);

            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $post_id_2,
                'element_type' => get_post_type($post_id_2),
                'translation_group' => $new_group,
                'language_code' => $lang2,
            ]);
        }

        // link/merge changes the group shape for every sibling in
        // both groups, not just post_id_1 / post_id_2. Nuke the whole cache
        // so subsequent get_translations calls see the fresh topology.
        $this->invalidate_all_cache();

        // A translation of that language exists now: the failed background translation is no longer news.
        LANGFORGE_Translation_Failures::on_linked($post_id_1, $post_id_2);
    }
    
    public function unlink_translation($post_id, $language) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        $group = $this->get_translation_group($post_id);
        if (!$group) {
            return;
        }

        // Remove the translation from the group
        $wpdb->delete($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            'translation_group' => $group,
            'language_code' => $language,
        ]);

        // same group-wide invalidation as link_translations.
        $this->invalidate_all_cache();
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
        ];
        
        // For both formats, use same slug - WP will auto-suffix if conflict exists
        // In directory format, different language prefixes prevent URL conflicts
        // In parameter format, ?lang= differentiates the posts
        $new_post_data['post_name'] = $original_post->post_name;
        
        $new_post_id = wp_insert_post($new_post_data);
        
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
            '_elementor_data',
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
            $data = is_string($elementor_data) ? $elementor_data : wp_json_encode($elementor_data, JSON_UNESCAPED_UNICODE);
            $data = preg_replace_callback('/"id"\s*:\s*"([a-f0-9]+)"/', function () {
                return '"id":"' . dechex(random_int(0x1000000, 0xFFFFFFF)) . '"';
            }, $data);
            update_post_meta($new_post_id, '_elementor_data', wp_slash($data));
            delete_post_meta($new_post_id, '_elementor_element_cache');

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

        $queued = 0;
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

            if ($this->queue_machine_translation($post_id, (int) $target_id, $source_lang, $target_lang, $queued)) {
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
 * @return bool Whether an event was scheduled.
 */
    protected function queue_machine_translation($source_id, $target_id, $source_lang, $target_lang, $index = 0) {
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

        $timestamp = time() + self::MT_QUEUE_DELAY + ($index * self::MT_QUEUE_STAGGER);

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

        // Set language for target post
        $this->set_post_language($target_post_id, $target_lang);
        
        // Link translations
        $this->link_translations($post_id, $target_post_id);
        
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

        $load = function ($pid) use ($wpdb, $table) {
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Related Forge table from $wpdb->prefix, value is %-prepared.
            $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- related Forge table from $wpdb->prefix; direct query intended.
                "SELECT id, field_name, field_value, field_type, parent_id, row_index
                 FROM $table WHERE post_id = %d",
                $pid
            ));
            // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $by_id = [];
            foreach ($rows as $r) $by_id[(int) $r->id] = $r;

            // Compute logical path for each row.
            $path_to_row = [];
            foreach ($rows as $r) {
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
        };

        $src_by_path = $load($source_id);
        $tgt_by_path = $load($target_id);
        if (!$src_by_path) return 0;

        // Build translation queue from source rows — whitelist text types,
        // apply same quality filter as postmeta loop so non-translatable
        // junk doesn't bloat the API call.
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
                ['field_value' => $translated],
                ['id' => $target_row_id],
                ['%s'],
                ['%d']
            );
            if ($ok !== false) $count++;
        }
        return $count;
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
        if ($created_id) {
            LANGFORGE_Translation_Failures::flag_created($created_id, LANGFORGE_Translation_Failures::CODE_CREDITS);
        }
        $err_data = $result->get_error_data();
        wp_send_json_error([
            'message'    => $result->get_error_message(),
            'error'      => 'credits_exhausted',
            'remaining'  => $err_data['remaining'] ?? 0,
            'reset_date' => $err_data['reset_date'] ?? '',
            // Where credits are bought (LANGFORGE_Forge_API: the server's avakode.com page, else the credits page).
            'link'       => $err_data['link'] ?? '',
        ]);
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

    /** What the person is told when no text came back: the reason of the service if there is one. */
    private static function ai_failure_message($ai_error) {
        $detail = is_wp_error($ai_error) ? (string) $ai_error->get_error_message() : '';
        if ($detail !== '' && stripos($detail, 'daily_limit') !== false) {
            return __('AI daily translation limit reached. Please try again later or upgrade your plan.', 'langforge');
        }
        if ($detail !== '') {
            /* translators: %s: the underlying AI error message. */
            return sprintf(__('AI translation failed: %s', 'langforge'), $detail);
        }
        return __('AI translation returned no content — nothing was changed. Check your AI credits/limits and try again.', 'langforge');
    }

    public function ajax_ai_translate_post() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');

        $source_id   = intval($_POST['source_id'] ?? 0);
        $target_id   = intval($_POST['target_id'] ?? 0);
        if (!$source_id || !$target_id
            || !current_user_can('edit_post', $source_id)
            || !current_user_can('edit_post', $target_id)) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
        }

        // The second step of "Create + AI translate" says so (admin.js). The button then leaves for the edit screen of
        // the page it made, and whatever failed must be told there, once, from here: the screen reads the flag, not the
        // address (LANGFORGE_Translation_Failures::render_created_notice). Until a good answer takes the flag back,
        // the page counts as one the AI did not translate, so every way out below is covered, and a request that ends
        // with no answer at all (a fatal error, a timeout) too; a refusal that knows its reason replaces it. The AI
        // button of a page that already exists does not ask: its person stays on the screen and reads the toast.
        $created_id = !empty($_POST['after_create']) ? $target_id : 0;
        if ($created_id) {
            LANGFORGE_Translation_Failures::flag_created($created_id, LANGFORGE_Translation_Failures::CREATED_OTHER);
        }

        // AI translation lives in langforge-pro. On Free-only sites the
        // class is absent — return a clean error rather than fataling.
        if (!class_exists('LANGFORGE_AI_Client')) {
            wp_send_json_error(['message' => __('AI translation requires the Lang Forge Pro add-on.', 'langforge')]);
        }
        $ai = LANGFORGE_AI_Client::instance();
        if (!$ai->is_configured()) {
            wp_send_json_error(['message' => __('AI translation not configured. Go to Lang Forge → Settings.', 'langforge')]);
        }
        // Enforce it server-side too. is_configured only proves a key is
        // cached — after a downgrade (licence revoked, add-on still active) that
        // key lingers, so without this check a lapsed site could keep spending
        // AI credits. The add-on reports the feature off on Free / expired plans.
        if (!LANGFORGE_Pro_Bridge::instance()->is_enabled('ai_translation')) {
            wp_send_json_error(['message' => __('AI translation is not enabled in Lang Forge Pro on this site.', 'langforge')], 403);
        }

        $source_lang = sanitize_text_field(wp_unslash($_POST['source_lang'] ?? ''));
        $target_lang = sanitize_text_field(wp_unslash($_POST['target_lang'] ?? ''));

        if (!$source_lang || !$target_lang) {
            wp_send_json_error(['message' => __('Missing required parameters.', 'langforge')]);
        }

        $source = get_post($source_id);
        $target = get_post($target_id);
        if (!$source || !$target) {
            wp_send_json_error(['message' => __('Post not found.', 'langforge')]);
        }

        $translated_count = 0;
        // a failed run is never reported as a success: when a text of the page did not come back, the error
        // below tells why (a limit of the service, a failure) instead of a green "Translated 0 fields successfully".

        // The three texts are translated first and written afterwards. A text in which the AI lost or changed a
        // shortcode comes back as the error LANGFORGE_Forge_API::SHORTCODES_LOST, and that refuses the whole
        // translation (self::refuse_lost_shortcodes): a title in the language of the translation over a content
        // that is not, or a green "Translated 1 fields successfully" about a page whose form or gallery is broken,
        // would be worse than telling the person and leaving the translation as it was.

        // The service charges for every text that works, so a text that came back is kept for an hour
        // (LANGFORGE_Part_Cache: under the kind of text, the languages, the model and the glossary it was translated
        // with), and a second try - the Retry button, the AI button again - asks only for what failed. The keys of this
        // request are dropped when the page is written: a person who translates it again wants a new one.
        $cache_keys = [];
        $translate_part = function ($kind, $text, $context) use ($ai, $source_lang, $target_lang, &$cache_keys) {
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
            $kept = LANGFORGE_Part_Cache::get($key);
            if (is_string($kept) && trim($kept) !== '') {
                return $kept;
            }
            $translated = $ai->translate($text, $source_lang, $target_lang, $context);
            if (is_string($translated) && trim($translated) !== '') {
                LANGFORGE_Part_Cache::put($key, $translated);
            }
            return $translated;
        };

        // Translate title
        $title_result = $translate_part('title', $source->post_title, 'page/post title');
        if (is_wp_error($title_result) && $title_result->get_error_code() === 'credits_exhausted') {
            self::refuse_exhausted_credits($title_result, $created_id);
        }
        self::refuse_lost_shortcodes($title_result, $created_id);

        // A part that went out and did not come back whole (an error, nothing, blanks) ends the request: the page
        // cannot be written half translated, and the texts after it are not paid for.
        $broken = self::ai_part_failed($source->post_title, $title_result) ? $title_result : null;

        // Translate content
        $content_result = null;
        if ($broken === null && !empty($source->post_content)) {
            $content_result = $translate_part('content', $source->post_content, 'blog post/page content with HTML');
            if (is_wp_error($content_result) && $content_result->get_error_code() === 'credits_exhausted') {
                self::refuse_exhausted_credits($content_result, $created_id);
            }
            self::refuse_lost_shortcodes($content_result, $created_id);
            $broken = self::ai_part_failed($source->post_content, $content_result) ? $content_result : null;
        }

        // Translate excerpt
        $excerpt_result = null;
        if ($broken === null && !empty($source->post_excerpt)) {
            $excerpt_result = $translate_part('excerpt', $source->post_excerpt, 'post excerpt/summary');
            if (is_wp_error($excerpt_result) && $excerpt_result->get_error_code() === 'credits_exhausted') {
                self::refuse_exhausted_credits($excerpt_result, $created_id);
            }
            self::refuse_lost_shortcodes($excerpt_result, $created_id);
            $broken = self::ai_part_failed($source->post_excerpt, $excerpt_result) ? $excerpt_result : null;
        }

        if ($broken !== null) {
            // Some of the texts came back and one did not: that is "only part of the post"; nothing came back: the
            // reason of the service, as before. Either way nothing is written - not the title that did come back,
            // not the snapshot of the source, and the failure record of the language stays (the Retry button).
            $came_back = false;
            foreach ([$title_result, $content_result, $excerpt_result] as $result) {
                if (is_string($result) && trim($result) !== '') {
                    $came_back = true;
                }
            }
            if ($came_back) {
                wp_send_json_error([
                    'message' => LANGFORGE_Translation_Failures::reason_text(LANGFORGE_Translation_Failures::CODE_PARTIAL),
                    'error'   => LANGFORGE_Translation_Failures::CODE_PARTIAL,
                ]);
            }
            wp_send_json_error(['message' => self::ai_failure_message($broken)]);
        }

        // Nothing was refused: write what came through.
        if (is_string($title_result) && trim($title_result) !== '') {
            wp_update_post(['ID' => $target_id, 'post_title' => $title_result]);
            $translated_count++;
        }

        if (is_string($content_result) && trim($content_result) !== '') {
            wp_update_post(['ID' => $target_id, 'post_content' => $content_result]);
            $translated_count++;
        }

        if (is_string($excerpt_result) && trim($excerpt_result) !== '') {
            wp_update_post(['ID' => $target_id, 'post_excerpt' => $excerpt_result]);
            $translated_count++;
        }

        // The three texts are in the page: what was kept for a second try is spent.
        LANGFORGE_Part_Cache::forget($cache_keys);

        // Translate ALL text postmeta in ONE batch API call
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

        if (!empty($meta_to_translate)) {
            // Use bulk translate — single API call for all fields
            $segments = [];
            foreach ($meta_to_translate as $key => $val) {
                $segments[] = ['key' => $key, 'text' => $val];
            }
            $bulk_result = $ai->translate_bulk($segments, $source_lang, $target_lang);
            if (!is_wp_error($bulk_result) && is_array($bulk_result)) {
                foreach ($bulk_result as $key => $translated_val) {
                    if (!empty($translated_val)) {
                        update_post_meta($target_id, $key, $translated_val);
                        $translated_count++;
                    }
                }
            }
        }

        // The descriptions of the variations of a variable WooCommerce product: the one text of a variation that
        // the translation says in its own words (the variations themselves are made when the translation is).
        if (class_exists('LANGFORGE_WooCommerce_Variations')) {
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
            $translated_count += $this->translate_fieldforge_values(
                $ff_table, $source_id, $target_id, $ai, $source_lang, $target_lang
            );
        }

        // Translate SEO meta if Rank Forge is active
        $seo_title = get_post_meta($source_id, '_rankforge_meta_title', true);
        if ($seo_title) {
            $seo_title_t = $ai->translate($seo_title, $source_lang, $target_lang, 'SEO meta title');
            if (!is_wp_error($seo_title_t)) update_post_meta($target_id, '_rankforge_meta_title', $seo_title_t);
        }
        $seo_desc = get_post_meta($source_id, '_rankforge_meta_description', true);
        if ($seo_desc) {
            $seo_desc_t = $ai->translate($seo_desc, $source_lang, $target_lang, 'SEO meta description');
            if (!is_wp_error($seo_desc_t)) update_post_meta($target_id, '_rankforge_meta_description', $seo_desc_t);
        }

        // a successful re-translate brings the translation back in
        // sync with the source. Refresh the snapshot used by Content Diff
        // and clear the outdated flag so the post stops appearing in the
        // Translation Status "Out of Date" tile/list. Without this, the
        // user re-translates and the row still shows up flagged.
        if ($translated_count > 0) {
            $fresh_source = get_post($source_id);
            if ($fresh_source) {
                update_post_meta($target_id, '_langforge_source_snapshot', [
                    'title'   => (string) $fresh_source->post_title,
                    'content' => (string) $fresh_source->post_content,
                ]);
            }
            delete_post_meta($target_id, '_langforge_needs_update');
            // This language is translated now: a failed background translation of it is no longer news.
            LANGFORGE_Translation_Failures::clear($source_id, $target_lang);
        }

        if ($translated_count === 0) {
            wp_send_json_error(['message' => self::ai_failure_message(null)]);
        }

        if ($created_id) {
            LANGFORGE_Translation_Failures::unflag_created($created_id);
        }

        wp_send_json_success([
            /* translators: %d: number of fields that were translated. */
            'message'    => sprintf(__('Translated %d fields successfully.', 'langforge'), $translated_count),
            'target_id'  => $target_id,
            'edit_url'   => self::edit_url($target_id, 'raw'),
        ]);
    }
}
