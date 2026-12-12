<?php
/**
 * Taxonomy Translation class - manages taxonomy term translations
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_Taxonomy_Translation {

    private static $instance = null;

    /** @var array In-memory cache: "element_type:element_id" => language_code */
    private $lang_cache = [];

    /** @var array In-memory cache: "element_type:element_id" => [lang => term_id, ...] */
    private $translations_cache = [];

    /** @var array In-memory cache: "element_type:element_id" => translation_group */
    private $group_cache = [];

    /** @var bool Whether taxonomy translations have been preloaded */
    private $preloaded = false;

    /** @var string|null While the title of a variation is made: the language its attribute names are read in. */
    private $naming_language = null;

    /**
 * @var bool The attributes of a variation were read and no term read has found since that no text is being made. WooCommerce
 * makes every text it stores for a variation (a save, a load, the summary made again) from the attributes it reads first, and
 * has no hook around any of them that a variation has of its own (variation_text_may_be_in_the_making).
 */
    private $variation_attributes_read = false;

    /**
 * @var array<string,array<int,array{0:\WeakReference,1:string}>> "taxonomy:term_id" of a term being read => its reads that are
 * not over, the latest last: [the term, held weakly; its name before any filter renamed it] (see keep_stored_term_name). The two
 * hooks stand around the other filters of get_term, and one of them may hand over a copy of the term (a clone), so the term is
 * known by what it is, not by which object it is. A filter between the two hooks may fail, and then nothing runs after it: the
 * entry must not keep the term alive. WordPress holds the term it made until the filters are done, so a term that is gone
 * belongs to a read that is over (forget_names_of_gone_terms).
 */
    private $names_before_renaming = [];

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        $this->init_hooks();
        $this->init_stored_names_hooks();
    }

    /**
 * What WooCommerce stores for a variation of a product in the default language (the attribute summary in its
 * post_excerpt, the values in its title) keeps the names the terms are stored with: the two filters stand around
 * every other filter that renames a term (the string translation at 10, the linked term at 11).
 */
    private function init_stored_names_hooks() {
        add_filter('get_term', [$this, 'note_term_name'], PHP_INT_MIN, 2);
        add_filter('get_term', [$this, 'keep_stored_term_name'], PHP_INT_MAX, 2);
        // Where WooCommerce can be making that text (a save, a load, the summary made again): every path reads the attributes of the
        // variation first, and that is told here. A variation has no action of its own around a save (it does those of a product).
        add_filter('woocommerce_product_variation_get_attributes', [$this, 'note_variation_attributes_read'], PHP_INT_MIN);
    }

    /**
 * woocommerce_product_variation_get_attributes: the attributes of a variation were read (WC_Data::get_prop, the 'view' context).
 *
 * @param mixed $attributes The attributes, handed back as they came.
 * @return mixed
 */
    public function note_variation_attributes_read($attributes = null) {
        $this->variation_attributes_read = true;
        return $attributes;
    }

    private function init_hooks() {
        // Add language fields to term edit screens
        add_action('created_term', [$this, 'save_term_language'], 10, 3);
        add_action('edited_term', [$this, 'save_term_language'], 10, 3);

        // Add language column to term list
        add_action('admin_init', [$this, 'register_taxonomy_columns']);

        // Add language fields to term forms
        add_action('admin_init', [$this, 'register_taxonomy_fields']);

        // Filter terms by language on frontend
        add_filter('get_terms_args', [$this, 'filter_terms_by_language'], 10, 2);
        add_filter('get_terms', [$this, 'filter_terms_results'], 10, 4);

        // The value of a global attribute (pa_*) is read in the language of the page by its name only: the slug stays
        // the original's, which is what the variations and the cart hold. After the string translation (10).
        add_filter('get_term', [$this, 'translate_attribute_term_name'], 11, 2);
        add_filter('woocommerce_product_variation_title', [$this, 'name_variation_in_its_language'], 1, 4);
        // WooCommerce keeps the terms of a product in the object cache under a key with no language in it; with a
        // persistent cache (Redis, Memcached) the names in it are those of the language of the first request.
        add_filter('woocommerce_get_product_terms', [$this, 'rename_cached_product_terms'], 1, 4);

        // AJAX handlers
        add_action('wp_ajax_langforge_link_term_translation', [$this, 'ajax_link_term_translation']);
        add_action('wp_ajax_langforge_unlink_term_translation', [$this, 'ajax_unlink_term_translation']);

        // Clean up on term deletion
        add_action('pre_delete_term', [$this, 'delete_term_translation_record'], 10, 2);
    }

    /**
 * Register language column for all public taxonomies
 */
    public function register_taxonomy_columns() {
        $taxonomies = get_taxonomies(['public' => true], 'names');
        foreach ($taxonomies as $taxonomy) {
            add_filter("manage_edit-{$taxonomy}_columns", [$this, 'add_language_column']);
            add_filter("manage_{$taxonomy}_custom_column", [$this, 'render_language_column'], 10, 3);
        }
    }

    /**
 * Register language fields for all public taxonomy forms
 *
 * The values of a global attribute (pa_*) are terms of a taxonomy that WooCommerce makes public only when the
 * attribute has Enable archives? ticked; without it there are no such fields, and the screen of the values gets a
 * note on how else they are translated (render_attribute_values_hint).
 */
    public function register_taxonomy_fields() {
        $taxonomies = get_taxonomies(['public' => true], 'names');
        foreach ($taxonomies as $taxonomy) {
            add_action("{$taxonomy}_add_form_fields", [$this, 'add_term_language_field']);
            add_action("{$taxonomy}_edit_form_fields", [$this, 'edit_term_language_field'], 10, 2);
        }
        foreach (get_taxonomies(['public' => false], 'names') as $taxonomy) {
            if ($this->is_attribute_taxonomy($taxonomy)) {
                add_action("{$taxonomy}_pre_add_form", [$this, 'render_attribute_values_hint']);
            }
        }
    }

    /**
 * The note above the Add New form of the values of a global attribute that has no archives (Products > Attributes >
 * Configure terms): there are no Language and Translations fields on its values, and this says how else they are
 * translated. Since 1.2.9 the values are listed on the String Translation screen as they are saved (the button of that
 * screen finds the earlier ones), so that is what is said, not Add New String. Admin only, attributes without
 * archives only.
 *
 * @param mixed $taxonomy The taxonomy of the screen.
 */
    public function render_attribute_values_hint($taxonomy = '') {
        if (!is_admin() || !is_string($taxonomy) || !$this->is_attribute_taxonomy($taxonomy)) {
            return;
        }
        $object = get_taxonomy($taxonomy);
        if (!is_object($object) || !empty($object->public)) {
            return;
        }
        ?>
        <div class="notice notice-info inline lf-attribute-values-hint">
            <p>
                <?php esc_html_e('The Language and Translations fields show on the values of an attribute that has Enable archives? ticked. To get them, tick Enable archives? in the settings of this attribute (Products > Attributes); that also gives the attribute public archive pages on the front end.', 'langforge'); ?>
            </p>
            <p>
                <?php
                echo wp_kses(
                    sprintf(
                        /* translators: %s: the word taxonomy in a code tag (the domain of the string). */
                        esc_html__('Without archives, the values are translated as strings: each value you save is listed in Lang Forge > Translations > String Translation under the domain %s, and the "Find WooCommerce strings" button on that screen lists the values saved before. A value without a translation stays as the original has it.', 'langforge'),
                        '<code>taxonomy</code>'
                    ),
                    ['code' => []]
                );
                ?>
            </p>
        </div>
        <?php
    }

    /**
 * Add language field to "Add New Term" form
 */
    public function add_term_language_field($taxonomy) {
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        ?>
        <div class="form-field">
            <label for="lf_term_language"><?php esc_html_e('Language', 'langforge'); ?></label>
            <select name="lf_term_language" id="lf_term_language">
                <?php foreach ($languages as $code => $lang): ?>
                    <option value="<?php echo esc_attr($code); ?>" <?php selected($default_lang, $code); ?>>
                        <?php echo esc_html($lang['native_name']); ?>
                    </option>
                <?php endforeach; ?>
            </select>
            <p><?php esc_html_e('Select the language for this term.', 'langforge'); ?></p>
        </div>
        <?php
    }

    /**
 * Add language field to "Edit Term" form
 */
    public function edit_term_language_field($term, $taxonomy) {
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $current_lang = $this->get_term_language($term->term_id, $taxonomy);
        $translations = $this->get_term_translations($term->term_id, $taxonomy);
        ?>
        <tr class="form-field">
            <th scope="row"><label for="lf_term_language"><?php esc_html_e('Language', 'langforge'); ?></label></th>
            <td>
                <select name="lf_term_language" id="lf_term_language">
                    <?php foreach ($languages as $code => $lang): ?>
                        <option value="<?php echo esc_attr($code); ?>" <?php selected($current_lang, $code); ?>>
                            <?php echo esc_html($lang['native_name']); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </td>
        </tr>
        <tr class="form-field">
            <th scope="row"><?php esc_html_e('Translations', 'langforge'); ?></th>
            <td>
                <div class="avl-term-translations">
                    <?php foreach ($languages as $code => $lang): ?>
                        <?php if ($code === $current_lang) continue; ?>
                        <div class="avl-term-translation-item" style="margin-bottom:8px;">
                            <strong><?php echo esc_html($lang['native_name']); ?>:</strong>
                            <?php if (isset($translations[$code])): ?>
                                <?php $trans_term = get_term($translations[$code]); ?>
                                <?php if ($trans_term && !is_wp_error($trans_term)): ?>
                                    <a href="<?php echo esc_url(get_edit_term_link($translations[$code], $taxonomy)); ?>">
                                        <?php echo esc_html($trans_term->name); ?>
                                    </a>
                                    <button type="button" class="button button-small avl-unlink-term-translation"
                                            data-term-id="<?php echo esc_attr($term->term_id); ?>"
                                            data-taxonomy="<?php echo esc_attr($taxonomy); ?>"
                                            data-lang="<?php echo esc_attr($code); ?>"
                                            style="color:#dc3232;">x</button>
                                <?php endif; ?>
                            <?php else: ?>
                                <input type="number" name="lf_term_link[<?php echo esc_attr($code); ?>]"
                                       placeholder="<?php esc_attr_e('Term ID to link', 'langforge'); ?>"
                                       style="width:120px;" min="1">
                                <span class="description"><?php esc_html_e('Enter term ID', 'langforge'); ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </td>
        </tr>
        <?php
    }

    /**
 * Save term language when created or edited
 */
    public function save_term_language($term_id, $tt_id, $taxonomy) {
        // Nonce verified by WP core edit-term screen (created_term/edited_term hooks).
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Nonce verified by WP core edit-term screen.
        if (!isset($_POST['lf_term_language'])) {
            return;
        }

        $language = sanitize_text_field(wp_unslash($_POST['lf_term_language']));
        $this->set_term_language($term_id, $taxonomy, $language);

        // Handle linking translations
        if (isset($_POST['lf_term_link']) && is_array($_POST['lf_term_link'])) {
            foreach (wp_unslash($_POST['lf_term_link']) as $lang => $target_term_id) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Keys/values sanitized per-item below (intval + sanitize_text_field).
                $target_term_id = intval($target_term_id);
                if ($target_term_id > 0) {
                    $lang = sanitize_text_field($lang);
                    $this->set_term_language($target_term_id, $taxonomy, $lang);
                    $this->link_term_translations($term_id, $target_term_id, $taxonomy);
                }
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    /**
 * Preload all taxonomy translations in one query to avoid N+1.
 * Called automatically on first taxonomy lookup on frontend.
 */
    public function preload_taxonomy_translations() {
        if ($this->preloaded) return;
        $this->preloaded = true;

        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        // Load ALL taxonomy translations (element_type starts with 'tax_') in one query
        $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT element_id, element_type, language_code, translation_group FROM $table WHERE element_type LIKE 'tax_%'" // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix; static query, no user values.
        );

        if (!$rows) return;

        // Build lang_cache and group_cache
        foreach ($rows as $r) {
            $key = $r->element_type . ':' . $r->element_id;
            $this->lang_cache[$key] = $r->language_code;
            $this->group_cache[$key] = (int) $r->translation_group;
        }

        // Build translations_cache (group all rows by translation_group)
        $groups = [];
        foreach ($rows as $r) {
            $groups[(int) $r->translation_group][] = $r;
        }
        foreach ($groups as $group_rows) {
            $translations = [];
            $element_type = $group_rows[0]->element_type;
            foreach ($group_rows as $r) {
                $translations[$r->language_code] = (int) $r->element_id;
            }
            // Cache for every member of the group
            foreach ($group_rows as $r) {
                $key = $r->element_type . ':' . $r->element_id;
                $this->translations_cache[$key] = $translations;
            }
        }
    }

    /**
 * Get the language of a term (cached)
 *
 * on the frontend we preload EVERY tax_* row in a single query,
 * then treat any term missing from the cache as "default language, no
 * translation record". Previously only the very first cache-miss ran
 * the preload path — every subsequent miss after `preloaded=true` fell
 * through to an individual SELECT. With many untranslated terms (menu
 * items, category widgets, related-posts blocks) that regressed N+1.
 *
 * Now: whenever we're on the frontend and the key is missing, we
 * guarantee preload has run once, then negatively cache misses as the
 * site's default language. Admin keeps the individual-query fallback
 * because admin screens touch a bounded set of terms.
 */
    public function get_term_language($term_id, $taxonomy = '') {
        $element_type = 'tax_' . $taxonomy;
        $key = $element_type . ':' . $term_id;

        if (isset($this->lang_cache[$key])) {
            return $this->lang_cache[$key];
        }

        if (!is_admin()) {
            if (!$this->preloaded) {
                $this->preload_taxonomy_translations();
                if (isset($this->lang_cache[$key])) {
                    return $this->lang_cache[$key];
                }
            }
            // Preload already ran (or just did) and this term has no row →
            // default language. Negative-cache so repeated lookups stay O(1).
            $default = LANGFORGE_Core::instance()->get_default_language();
            $this->lang_cache[$key] = $default;
            return $default;
        }

        // Admin fallback: individual query + cache
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';
        $lang = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT language_code FROM $table WHERE element_id = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $term_id, $element_type
        ));

        $this->lang_cache[$key] = $lang ?: LANGFORGE_Core::instance()->get_default_language();
        return $this->lang_cache[$key];
    }

    /**
 * Set the language of a term
 */
    public function set_term_language($term_id, $taxonomy, $language) {
        // Invalidate cache
        $key = 'tax_' . $taxonomy . ':' . $term_id;
        unset($this->lang_cache[$key], $this->translations_cache[$key], $this->group_cache[$key]);

        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';
        $element_type = 'tax_' . $taxonomy;

        $existing = $wpdb->get_row($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT * FROM $table WHERE element_id = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $term_id, $element_type
        ));

        if ($existing) {
            $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                $table,
                ['language_code' => $language],
                ['id' => $existing->id]
            );
        } else {
            $max_group = $wpdb->get_var("SELECT MAX(translation_group) FROM $table"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            $new_group = ($max_group ?: 0) + 1;

            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $term_id,
                'element_type' => $element_type,
                'translation_group' => $new_group,
                'language_code' => $language,
            ]);
        }
    }

    /**
 * Get all translations for a term (cached)
 *
 * Same fix as get_term_language: frontend preload + negative
 * cache on miss, so post-preload lookups never run per-term SQL.
 */
    public function get_term_translations($term_id, $taxonomy) {
        $element_type = 'tax_' . $taxonomy;
        $key = $element_type . ':' . $term_id;

        if (isset($this->translations_cache[$key])) {
            return $this->translations_cache[$key];
        }

        if (!is_admin()) {
            if (!$this->preloaded) {
                $this->preload_taxonomy_translations();
                if (isset($this->translations_cache[$key])) {
                    return $this->translations_cache[$key];
                }
            }
            $this->translations_cache[$key] = [];
            return [];
        }

        // Admin fallback: individual query + cache
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        $group = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT translation_group FROM $table WHERE element_id = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $term_id, $element_type
        ));

        if (!$group) {
            $this->translations_cache[$key] = [];
            return [];
        }

        $results = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT element_id, language_code FROM $table WHERE translation_group = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $group, $element_type
        ), ARRAY_A);

        $translations = [];
        foreach ($results as $row) {
            $translations[$row['language_code']] = (int) $row['element_id'];
        }

        // Cache for all members of this group
        foreach ($translations as $lang => $tid) {
            $this->translations_cache[$element_type . ':' . $tid] = $translations;
        }

        return $translations;
    }

    /**
 * Get a specific translation for a term
 */
    public function get_term_translation($term_id, $taxonomy, $language) {
        $translations = $this->get_term_translations($term_id, $taxonomy);
        return $translations[$language] ?? null;
    }

    /**
 * Link two terms as translations
 */
    public function link_term_translations($term_id_1, $term_id_2, $taxonomy) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';
        $element_type = 'tax_' . $taxonomy;

        $group1 = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT translation_group FROM $table WHERE element_id = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $term_id_1, $element_type
        ));

        $group2 = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT translation_group FROM $table WHERE element_id = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $term_id_2, $element_type
        ));

        if ($group1 && $group2 && $group1 !== $group2) {
            $wpdb->update( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                $table,
                ['translation_group' => $group1],
                ['translation_group' => $group2, 'element_type' => $element_type]
            );
        } elseif ($group1 && !$group2) {
            $lang2 = $this->get_term_language($term_id_2, $taxonomy);
            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $term_id_2,
                'element_type' => $element_type,
                'translation_group' => $group1,
                'language_code' => $lang2,
            ]);
        } elseif (!$group1 && $group2) {
            $lang1 = $this->get_term_language($term_id_1, $taxonomy);
            $wpdb->insert($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'element_id' => $term_id_1,
                'element_type' => $element_type,
                'translation_group' => $group2,
                'language_code' => $lang1,
            ]);
        }
    }

    /**
 * Add language column to term list tables
 */
    public function add_language_column($columns) {
        $columns['lf_language'] = __('Language', 'langforge');
        return $columns;
    }

    /**
 * Render language column in term list
 */
    public function render_language_column($content, $column_name, $term_id) {
        if ($column_name !== 'lf_language') {
            return $content;
        }

        $screen = get_current_screen();
        $taxonomy = $screen ? $screen->taxonomy : '';
        $lang = $this->get_term_language($term_id, $taxonomy);

        return '<span class="lf-lang-badge">' . esc_html(strtoupper($lang)) . '</span>';
    }

    /**
 * Filter terms by language on frontend queries
 */
    public function filter_terms_by_language($args, $taxonomies) {
        if (is_admin()) {
            return $args;
        }

        // Don't filter if explicitly told not to
        if (!empty($args['lf_skip_language_filter'])) {
            return $args;
        }

        return $args;
    }

    /**
 * Filter term results by current language on frontend
 */
    public function filter_terms_results($terms, $taxonomies, $args, $term_query) {
        if (is_admin() || empty($terms)) {
            return $terms;
        }

        if (!empty($args['lf_skip_language_filter'])) {
            return $terms;
        }

        // The terms a post holds (the query names the post: wp_get_object_terms, get_the_terms), read by a request
        // that is not a page: REST, XML-RPC, WP-CLI, cron, a form that posts. Such a request has no language of its
        // own, so "the current language" is the site's, and the Spanish category of a Spanish post was "not the
        // current language". Core reads the categories this way to save a post again (wp_update_post with no
        // post_category), saw none and filed the post under the default category: a REST update of only the title
        // of a Spanish post moved it to Uncategorized (BUG-LANG-POST-01); an app, an AI agent and wp_update_post
        // in code lost the categories the same way. A client gets the terms the post holds. Lists of terms (no
        // object_ids) and the pages of the visitor are filtered as before, and so are the values of a global
        // attribute, whose own branch below is made for the shopper.
        if (!empty($args['object_ids']) && !$this->request_is_a_page_view() && !$this->names_an_attribute_taxonomy($taxonomies)) {
            return $terms;
        }

        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        $default_lang = LANGFORGE_Core::instance()->get_default_language();

        // Only filter if terms are objects (not just IDs or names)
        if (!is_object(reset($terms))) {
            return $terms;
        }

        $taxonomy = is_array($taxonomies) ? reset($taxonomies) : $taxonomies;

        // The terms of a product itself (the query names the product): what a variable product offers to choose from.
        $of_a_product = !empty($args['object_ids']);
        $present = [];
        if ($of_a_product) {
            foreach ($terms as $term) {
                $present[(int) $term->term_id] = true;
            }
        }

        $filtered = [];
        foreach ($terms as $term) {
            $term_lang = $this->get_term_language($term->term_id, $taxonomy);

            // Show term if it matches current language or has no language set
            if ($term_lang === $current_lang || $term_lang === $default_lang) {
                // Prefer current language translation if available
                $translations = $this->get_term_translations($term->term_id, $taxonomy);
                if (isset($translations[$current_lang])) {
                    // If this term IS the current language version, keep it
                    if ($translations[$current_lang] == $term->term_id) {
                        $filtered[] = $term;
                    } elseif ($of_a_product && $this->is_attribute_taxonomy($taxonomy) && !isset($present[(int) $translations[$current_lang]])) {
                        // The value of a global attribute of a translated product: the product keeps the term of its
                        // original (the translated term is attached to nothing) and its variations hold the slug of
                        // that term. Dropping it left the product with no value to choose; it is kept, and the name
                        // the shopper reads is the translated one (translate_attribute_term_name).
                        $filtered[] = $term;
                    }
                    // If there's a translation, skip the default version (will be added via translation)
                } else {
                    $filtered[] = $term;
                }
            } elseif ($term_lang === $current_lang) {
                $filtered[] = $term;
            }
        }

        return $filtered;
    }

    /** Whether a taxonomy is a global attribute of WooCommerce (pa_color, pa_size, ...). */
    private function is_attribute_taxonomy($taxonomy) {
        return is_string($taxonomy) && strpos($taxonomy, 'pa_') === 0;
    }

    /** Whether the query names a global attribute of WooCommerce (one taxonomy or a list). */
    private function names_an_attribute_taxonomy($taxonomies) {
        foreach ((array) $taxonomies as $taxonomy) {
            if ($this->is_attribute_taxonomy($taxonomy)) {
                return true;
            }
        }
        return false;
    }

    /**
 * Is the request a page the visitor reads (a GET or HEAD of the front end, in the language of its URL)? Anything
 * that can save (the admin, AJAX, cron, WP-CLI, REST, XML-RPC, a form that posts) is not: it has no language of
 * its own. The same line variation_text_may_be_made_here draws.
 */
    private function request_is_a_page_view() {
        if (defined('XMLRPC_REQUEST') && XMLRPC_REQUEST) {
            return false;
        }
        return !$this->variation_text_may_be_made_here();
    }

    /**
 * The name of a value of a global attribute (a term of pa_*) in the language of the page.
 *
 * The product in another language keeps the term of its original and its variations the slug of that term, so
 * the slug cannot change. A person translates the value as a term of its own, linked to the original ("Language
 * & Translations" of the value); that term is attached to nothing. The shopper reads the name of the linked
 * term wherever WooCommerce reads the name of the term it holds: the list of variations, the cart, the checkout,
 * the order, the mails, the name of the variation. Only the name changes, only for the terms of attributes, only
 * outside the admin (but in an email the plugin writes in the language of an order, from the admin too) and only on a language other than the site's; a value without a linked term, or one whose
 * linked term has no name, is read as before.
 *
 * @param mixed $term The term (what get_term hands over).
 * @param string $taxonomy Its taxonomy.
 * @return mixed The term.
 */
    public function translate_attribute_term_name($term, $taxonomy = '') {
        if (!is_object($term) || !isset($term->term_id)) {
            return $term;
        }
        // The admin reads the names as they are, except while the plugin works in another language for somebody (an
        // order email sent from wp-admin is written in the language of the order: switch_language).
        if ($this->naming_language === null && is_admin() && !wp_doing_ajax() && !LANGFORGE_Core::instance()->is_language_switched()) {
            return $term;
        }
        $taxonomy = isset($term->taxonomy) ? $term->taxonomy : $taxonomy;
        if (!$this->is_attribute_taxonomy($taxonomy)) {
            return $term;
        }
        $current_lang = $this->naming_language !== null ? $this->naming_language : LANGFORGE_Core::instance()->get_current_language();
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        if (!$current_lang || $current_lang === $default_lang) {
            return $term;
        }
        if ($this->get_term_language($term->term_id, $taxonomy) !== $default_lang) {
            return $term;
        }
        $linked = (int) $this->get_term_translation($term->term_id, $taxonomy, $current_lang);
        if ($linked <= 0 || $linked === (int) $term->term_id) {
            return $term;
        }
        $translated = get_term($linked, $taxonomy);
        if (!is_object($translated) || is_wp_error($translated) || !isset($translated->name) || $translated->name === '') {
            return $term;
        }
        // wp_update_term reads the term with get_term and writes back every field the caller did not give, the
        // name among them: a partial update (REST on /es/?lang=es, an AJAX call from a page in /es/) would rename the
        // original after its translation. Inside an update the term is the term as it is stored.
        if ($this->is_term_being_updated()) {
            return $term;
        }
        $term->name = $translated->name;
        return $term;
    }

    /**
 * The names of the values of a global attribute that WooCommerce hands over from its cache, in the language of
 * this request.
 *
 * `_wc_get_cached_product_terms` keeps what `wp_get_post_terms` returned in the object cache, under a key made
 * of the product, the taxonomy and the arguments and nothing else. The objects it keeps carry the names the first
 * request read, in its language: with a cache that outlives the request (Redis, Memcached) the shopper on /es/
 * read "Red" in the choices of a variable product and in the name of its variation, and the visitor on the main
 * language could read "Rojo", until the cache was flushed. The key cannot be changed from outside (the cache and
 * its key are WooCommerce's, and there is no filter before it), and the rest of what it keeps (the list of terms,
 * their order, their slugs, ids, counts) is the same in every language. So the list is kept and only the name is
 * read again, with the same get_term the uncached path reads it with: the linked term, the string of the domain
 * `taxonomy`, the admin reading the names as they are. The terms of the term cache are in memory or one query
 * (primed together), and the list is not read from the database again.
 *
 * The shapes of names (`names`, `id=>name`) hold no term to read again: they are made from the terms of the
 * same request (the objects, read through the same filter, so from the same cache entry the shop page uses), in the
 * order WordPress makes them in. The other shapes carry no name and are left as they are, like the terms of every
 * taxonomy that is not an attribute.
 *
 * @param mixed $terms What WooCommerce read from its cache or from the database.
 * @param mixed $product_id The product.
 * @param mixed $taxonomy The taxonomy asked for.
 * @param mixed $args The arguments of the request (`fields` among them).
 * @return mixed The terms, with the names of the language of this request.
 */
    public function rename_cached_product_terms($terms, $product_id = 0, $taxonomy = '', $args = []) {
        if (!is_array($terms) || !$terms || !is_string($taxonomy) || !$this->is_attribute_taxonomy($taxonomy)) {
            return $terms;
        }
        $args = is_array($args) ? $args : [];
        $fields = isset($args['fields']) && is_string($args['fields']) ? $args['fields'] : 'all';

        if ($fields === 'names' || $fields === 'id=>name') {
            if (!function_exists('wc_get_product_terms')) {
                return $terms;
            }
            // The same request for the objects: the same order, and the names of the objects are made as above.
            $objects = wc_get_product_terms($product_id, $taxonomy, array_merge($args, ['fields' => 'all']));
            if (!is_array($objects) || count($objects) !== count($terms)) {
                return $terms;
            }
            $names = [];
            foreach ($objects as $object) {
                if (!is_object($object) || !isset($object->term_id, $object->name)) {
                    return $terms;
                }
                if ($fields === 'names') {
                    $names[] = $object->name;
                } else {
                    $names[(int) $object->term_id] = $object->name;
                }
            }
            return $names;
        }
        if ($fields !== 'all' && $fields !== 'all_with_object_id') {
            return $terms;
        }

        $ids = [];
        foreach ($terms as $term) {
            if (is_object($term) && isset($term->term_id)) {
                $ids[] = (int) $term->term_id;
            }
        }
        if (!$ids) {
            return $terms;
        }
        // The terms the term cache has lost are read together, not one query for each.
        if (function_exists('_prime_term_caches')) {
            _prime_term_caches($ids, false);
        }
        $renamed = [];
        foreach ($terms as $key => $term) {
            if (is_object($term) && isset($term->term_id, $term->name)) {
                $current = get_term((int) $term->term_id, $taxonomy);
                if (is_object($current) && !is_wp_error($current) && isset($current->name) && $current->name !== $term->name) {
                    // Not the object of the cache: an in-memory cache hands over the very objects it keeps.
                    $term = clone $term;
                    $term->name = $current->name;
                }
            }
            $renamed[$key] = $term;
        }
        return $renamed;
    }

    /** Is the code running inside wp_update_term? */
    private function is_term_being_updated() {
        if (!function_exists('wp_debug_backtrace_summary')) {
            return false;
        }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_wp_debug_backtrace_summary -- only the names of the callers are read to see whether wp_update_term is running; nothing is logged or printed, and get_term tells nothing of its caller
        foreach ((array) wp_debug_backtrace_summary(null, 0, false) as $caller) {
            if ($caller === 'wp_update_term') {
                return true;
            }
        }
        return false;
    }

    /**
 * The title WooCommerce stores for a variation ("Shirt - Red") is made in the language of the product it belongs to.
 *
 * The title is stored, and WooCommerce makes it again each time it loads the variation and finds it different
 * from the stored one. The names of the values are read through get_term, which now answers in the language of
 * the request: a title made on a page in /es/, then in the Store API request that places the order (the default
 * language), then in the admin, would be written to the database each time the language changed, and an order
 * line would carry the language the checkout request happened to have. Made in the language of the product, the
 * title is the same whoever asks: "Camisa - Rojo" for the Spanish product, "Shirt - Red" for its original.
 *
 * Runs first, so the title is still as WooCommerce made it; a title another filter changed is left to it.
 *
 * @param mixed $title The title WooCommerce made.
 * @param mixed $product The variation.
 * @param mixed $title_base The title of the parent product.
 * @param mixed $title_suffix The formatted values it was made with.
 * @return mixed
 */
    public function name_variation_in_its_language($title, $product = null, $title_base = '', $title_suffix = '') {
        try {
            if (!is_string($title) || !is_string($title_suffix) || $title_suffix === '' || !is_object($product)
                || !method_exists($product, 'get_attributes') || !method_exists($product, 'get_parent_id')
                || !function_exists('wc_get_formatted_variation')) {
                return $title;
            }
            $has_attribute_terms = false;
            foreach (array_keys((array) $product->get_attributes()) as $name) {
                if ($this->is_attribute_taxonomy((string) $name)) {
                    $has_attribute_terms = true;
                    break;
                }
            }
            $length = strlen($title_suffix);
            if (!$has_attribute_terms || strlen($title) < $length || substr($title, -$length) !== $title_suffix) {
                return $title;
            }
            $core = LANGFORGE_Core::instance();
            $parent = (int) $product->get_parent_id();
            $language = ($parent > 0 && class_exists('LANGFORGE_Post_Translation'))
                ? LANGFORGE_Post_Translation::instance()->get_post_language($parent)
                : $core->get_default_language();
            $before = $this->naming_language;
            $this->naming_language = (string) $language;
            try {
                $suffix = wc_get_formatted_variation($product, true, false);
            } finally {
                $this->naming_language = $before;
            }
            if (!is_string($suffix) || $suffix === '' || $suffix === $title_suffix) {
                return $title;
            }
            return substr($title, 0, strlen($title) - $length) . $suffix;
        } catch (\Throwable $e) {
            return $title;
        }
    }

    /**
 * get_term, before any filter has renamed the term: note the name it is stored with.
 *
 * Only the terms of attributes, and only where the text of a variation can be made with them: on a language other than
 * the site's (the filters rename the terms there), and in a request that can write (the admin, AJAX, cron, REST, WP-CLI:
 * WooCommerce saves a variation there, and the text of a variation of a product in another language is made in the
 * language of that product whatever the request speaks). A page in the language of the site notes nothing.
 *
 * @param mixed $term The term.
 * @param string $taxonomy Its taxonomy.
 * @return mixed The term, as it came.
 */
    public function note_term_name($term, $taxonomy = '') {
        if (is_object($term) && isset($term->name) && is_string($term->name)
            && $this->is_attribute_taxonomy(isset($term->taxonomy) ? $term->taxonomy : $taxonomy)) {
            $core = LANGFORGE_Core::instance();
            $current = $core->get_current_language();
            $key = $this->term_read_key($term, $taxonomy);
            if ($key !== null && (($current && $current !== $core->get_default_language()) || $this->variation_text_may_be_made_here())) {
                $this->forget_names_of_gone_terms();
                $this->names_before_renaming[$key][] = [\WeakReference::create($term), $term->name];
            }
        }
        return $term;
    }

    /**
 * Which term a read is of: its taxonomy and id, the same for the term and for a copy of it.
 *
 * @param object $term The term.
 * @param string $taxonomy The taxonomy get_term was given.
 * @return string|null Null for an object that has no id.
 */
    private function term_read_key($term, $taxonomy = '') {
        if (!isset($term->term_id) || !is_numeric($term->term_id)) {
            return null;
        }
        return (string) (isset($term->taxonomy) ? $term->taxonomy : $taxonomy) . ':' . (int) $term->term_id;
    }

    /**
 * The entries of terms that are gone: the chain of get_term of a term whose filter failed never reached
 * keep_stored_term_name, and nothing runs after a failure but the code that caught it. Called with every term noted, so
 * a failure leaves its entry until the next read of an attribute and not a moment longer.
 */
    private function forget_names_of_gone_terms() {
        foreach ($this->names_before_renaming as $key => $entries) {
            foreach ($entries as $i => $entry) {
                if ($entry[0]->get() === null) {
                    unset($entries[$i]);
                }
            }
            if ($entries) {
                $this->names_before_renaming[$key] = array_values($entries);
            } else {
                unset($this->names_before_renaming[$key]);
            }
        }
    }

    /**
 * Can the request save a variation (or ask for the text WooCommerce makes of one to store it)? The admin, AJAX, cron,
 * WP-CLI and REST can; so can a page that posts (an order reduces the stock and saves the variation). A page that is
 * read (GET, HEAD) cannot, so it never looks for the text being made.
 */
    private function variation_text_may_be_made_here() {
        if ((function_exists('is_admin') && is_admin()) || (function_exists('wp_doing_ajax') && wp_doing_ajax())
            || (function_exists('wp_doing_cron') && wp_doing_cron()) || (defined('WP_CLI') && WP_CLI)) {
            return true;
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with constants, never used.
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            return true;
        }
        return function_exists('wp_is_serving_rest_request') ? (bool) wp_is_serving_rest_request() : (defined('REST_REQUEST') && REST_REQUEST);
    }

    /**
 * get_term, after every filter: while WooCommerce makes the text it stores for a variation, the term is named in the
 * language of the product the variation belongs to.
 *
 * The text is stored and read by everyone, in every language (the admin, the order lines, the other languages):
 * written with the name of the language of the request, it changed with every request that saved the variation.
 * WooCommerce has no filter around it, and the names are changed by more than one filter (the string of the domain
 * `taxonomy` of String Translation, the linked term, another plugin), so it is settled here, after them, and only
 * while the text is being made (variation_text_language):
 *
 * - a variation of a product in the default language: the name the term was stored with is put back where a filter
 * changed it;
 * - a variation of a product in another language: the name of the linked term in that language, as the title of the
 * variation is made (name_variation_in_its_language), unless the request speaks that language itself and a filter
 * renamed the term, in which case the filters have done it (the admin on the host of that language reads the names
 * as stored, and the term is named here).
 *
 * @param mixed $term The term.
 * @param string $taxonomy Its taxonomy.
 * @return mixed The term.
 */
    public function keep_stored_term_name($term, $taxonomy = '') {
        if (!is_object($term)) {
            return $term;
        }
        $key = $this->term_read_key($term, $taxonomy);
        if ($key === null || empty($this->names_before_renaming[$key])) {
            return $term;
        }
        // The read that is not over, of this term or of the copy of it a filter handed over: the latest one (a read of the same term
        // may come inside it).
        $entry = array_pop($this->names_before_renaming[$key]);
        if (!$this->names_before_renaming[$key]) {
            unset($this->names_before_renaming[$key]);
        }
        $stored = $entry[1];
        // A page that nobody renamed a term on is a page: only a request that can write, or a name a filter changed, is
        // asked what is being made.
        if (!isset($term->name) || ($term->name === $stored && !$this->variation_text_may_be_made_here())) {
            return $term;
        }
        $language = $this->variation_text_language();
        if ($language === null) {
            return $term;
        }
        $core = LANGFORGE_Core::instance();
        if ($language === $core->get_default_language()) {
            if ($term->name !== $stored) {
                $term->name = $stored;
            }
            return $term;
        }
        // The title of a variation names the terms itself (naming_language). The request that speaks the language of the product has
        // had them named by the filters only where a filter renamed the term: the admin reads the names as stored (see
        // translate_attribute_term_name), and the host of a language (the subdomain and domain formats: es.<host>/wp-admin) is in
        // that language while the term is still "Red". Where nobody renamed it, it is named here, as the title of the variation is.
        if ($this->naming_language !== null || ($language === $core->get_current_language() && $term->name !== $stored)) {
            return $term;
        }
        $term->name = $stored;
        $this->naming_language = $language;
        try {
            $term = $this->translate_attribute_term_name($term, $taxonomy);
        } finally {
            $this->naming_language = null;
        }
        return $term;
    }

    /**
 * The language of the product a variation belongs to, while WooCommerce makes the text it stores for that variation.
 *
 * That is: inside generate_attribute_summary (the post_excerpt of the variation: when it is created, saved, or its
 * summary made again after a term or an attribute changed) or generate_product_title of the data store of the
 * variations. WooCommerce has no hook there, so the call stack tells; it is read only where a name is looked at that
 * could be part of such a text (see note_term_name, keep_stored_term_name) and not deeper than a few dozen frames
 * (the data store is a handful of frames above the term filter, the rest is room for hooks and wrappers).
 *
 * The stack is not cheap (a few dozen frames, with their objects, for every name of every value the admin lists), so it is
 * taken only where the data store can be in it (variation_text_may_be_in_the_making).
 *
 * @return string|null The language code (the default language for a product with no language), null when no such text
 * is being made.
 */
    public function variation_text_language() {
        if (!$this->variation_text_may_be_in_the_making()) {
            return null;
        }
        $language = null;
        foreach ($this->read_call_stack() as $frame) {
            if (!isset($frame['class'], $frame['function'])
                || !in_array($frame['function'], ['generate_attribute_summary', 'generate_product_title'], true)
                || !is_a($frame['class'], 'WC_Product_Variation_Data_Store_CPT', true)) {
                continue;
            }
            $product = isset($frame['args'][0]) ? $frame['args'][0] : null;
            if (is_object($product) && method_exists($product, 'get_parent_id')) {
                $core = LANGFORGE_Core::instance();
                $parent = (int) $product->get_parent_id();
                $found = ($parent > 0 && class_exists('LANGFORGE_Post_Translation'))
                    ? LANGFORGE_Post_Translation::instance()->get_post_language($parent)
                    : $core->get_default_language();
                $language = $found ? (string) $found : $core->get_default_language();
            }
            break;
        }
        if ($language === null) {
            // Nothing is being made: the terms read from here on are not read for a variation, until the next variation is read.
            $this->variation_attributes_read = false;
        }
        return $language;
    }

    /**
 * Can WooCommerce (WooCommerce 11.2.1: WC_Product_Variation_Data_Store_CPT) be making the text it stores for a variation now?
 *
 * Where it makes it (generate_product_title, generate_attribute_summary): create and update (WC_Product::save: the
 * admin, REST, WP-CLI, an order), read (the title, each time a variation is loaded), get_attribute_summary (WC_Post_Data
 * makes the summaries again after a term or an attribute changed). No action of WooCommerce stands around them that a
 * variation has of its own: WC_Product_Variation keeps the object type of a product, so a save does woocommerce_before_product_object_save
 * and woocommerce_after_product_object_save, and the actions named for a variation are never done. What all of the paths do first
 * is read the attributes of the variation (get_attributes, WC_Data::get_prop: the filter
 * woocommerce_product_variation_get_attributes), before the first term: that is told by $variation_attributes_read. (The title
 * made by read ends in name_variation_in_its_language, which reads the values again from inside generate_product_title:
 * naming_language.)
 * The signal goes when a term read finds no text being made (variation_text_language), and a save that failed leaves it on:
 * the stack is taken once more, never less.
 *
 * @return bool
 */
    private function variation_text_may_be_in_the_making() {
        return $this->variation_attributes_read || $this->naming_language !== null;
    }

    /**
 * The call stack, as far as the data store of the variations can be in it: the names of the callers and the variation they
 * were given. A method of its own, so that a test can count how often it is taken.
 *
 * @return array<int,array<string,mixed>>
 */
    protected function read_call_stack() {
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- only the names of the callers and the variation they were given are read, to see whether the data store of the variations is making its text; nothing is logged or printed.
        return debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, 61); // the 61st is this method: 60 frames of the caller's own.
    }

    /**
 * Whether the person may manage the terms of this taxonomy: the capability the taxonomy itself names (a product
 * taxonomy may ask for another than manage_categories), not the one of categories for all. The terms the request names
 * must belong to that taxonomy: a right over one taxonomy is not a right over the terms of another.
 *
 * @param string $taxonomy The taxonomy of the request.
 * @param int $term_ids Terms of the request (all must exist in $taxonomy); none: only the right is asked.
 */
    public static function may_manage_taxonomy($taxonomy, array $term_ids = []) {
        $object = $taxonomy !== '' ? get_taxonomy($taxonomy) : null;
        if (!$object) {
            return false;
        }
        foreach ($term_ids as $term_id) {
            $term = get_term((int) $term_id);
            if (!$term || is_wp_error($term) || !isset($term->taxonomy) || $term->taxonomy !== $taxonomy) {
                return false;
            }
        }
        $capability = isset($object->cap->manage_terms) ? $object->cap->manage_terms : 'manage_categories';
        return current_user_can($capability);
    }

    /**
 * AJAX: Link term translation
 */
    public function ajax_link_term_translation() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');

        $term_id = intval($_POST['term_id'] ?? 0);
        $target_term_id = intval($_POST['target_term_id'] ?? 0);
        $taxonomy = sanitize_text_field(wp_unslash($_POST['taxonomy'] ?? ''));
        $language = sanitize_text_field(wp_unslash($_POST['language'] ?? ''));

        if (!self::may_manage_taxonomy($taxonomy, [$term_id, $target_term_id])) {
            wp_send_json_error(['message' => __('Permission denied', 'langforge')]);
        }

        $this->set_term_language($target_term_id, $taxonomy, $language);
        $this->link_term_translations($term_id, $target_term_id, $taxonomy);

        wp_send_json_success(['message' => __('Term translation linked', 'langforge')]);
    }

    /**
 * AJAX: Unlink term translation
 */
    public function ajax_unlink_term_translation() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');

        $term_id = intval($_POST['term_id'] ?? 0);
        $taxonomy = sanitize_text_field(wp_unslash($_POST['taxonomy'] ?? ''));
        $language = sanitize_text_field(wp_unslash($_POST['language'] ?? ''));

        if (!self::may_manage_taxonomy($taxonomy, [$term_id])) {
            wp_send_json_error(['message' => __('Permission denied', 'langforge')]);
        }

        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';
        $element_type = 'tax_' . $taxonomy;

        $group = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            "SELECT translation_group FROM $table WHERE element_id = %d AND element_type = %s", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
            $term_id, $element_type
        ));

        if ($group) {
            $wpdb->delete($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
                'translation_group' => $group,
                'language_code' => $language,
                'element_type' => $element_type,
            ]);
        }

        wp_send_json_success(['message' => __('Term translation unlinked', 'langforge')]);
    }

    /**
 * Clean up translation records when a term is deleted
 */
    public function delete_term_translation_record($term_id, $taxonomy) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';
        $element_type = 'tax_' . $taxonomy;

        $wpdb->delete($table, [ // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; direct query intended.
            'element_id' => $term_id,
            'element_type' => $element_type,
        ]);
    }
}
