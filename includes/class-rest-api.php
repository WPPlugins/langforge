<?php
/**
 * REST API class - provides REST endpoints for translations
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_Rest_Api {

    private static $instance = null;
    private $namespace = 'langforge/v1';

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
        add_action('rest_api_init', [$this, 'register_post_fields']);
    }

    /**
 * Register REST API routes
 */
    public function register_routes() {
        // GET /langforge/v1/languages (requires auth - prevents site structure enumeration)
        register_rest_route($this->namespace, '/languages', [
            'methods' => 'GET',
            'callback' => [$this, 'get_languages'],
            'permission_callback' => [$this, 'edit_permission_check'],
        ]);

        // GET /langforge/v1/translations/<post_id> (requires auth)
        register_rest_route($this->namespace, '/translations/(?P<post_id>\d+)', [
            'methods' => 'GET',
            'callback' => [$this, 'get_translations'],
            'permission_callback' => [$this, 'edit_permission_check'],
            'args' => [
                'post_id' => [
                    'required' => true,
                    'type' => 'integer',
                    'sanitize_callback' => 'absint',
                ],
            ],
        ]);

        // POST /langforge/v1/translations
        register_rest_route($this->namespace, '/translations', [
            'methods' => 'POST',
            'callback' => [$this, 'create_translation_link'],
            'permission_callback' => [$this, 'edit_permission_check'],
            'args' => [
                'post_id' => ['required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint'],
                'target_post_id' => ['required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint'],
                'language' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);

        // DELETE /langforge/v1/translations/<post_id>/<lang>
        register_rest_route($this->namespace, '/translations/(?P<post_id>\d+)/(?P<lang>[a-z]{2,5})', [
            'methods' => 'DELETE',
            'callback' => [$this, 'delete_translation_link'],
            'permission_callback' => [$this, 'edit_permission_check'],
            'args' => [
                'post_id' => ['required' => true, 'type' => 'integer', 'sanitize_callback' => 'absint'],
                'lang' => ['required' => true, 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            ],
        ]);

        // GET /langforge/v1/translation-status
        // Site-wide translation completeness report — gated to manage_options
        // to match the Translation Status admin page (lf-status) that consumes
        // it, instead of the broader edit_posts used by the per-post routes.
        register_rest_route($this->namespace, '/translation-status', [
            'methods' => 'GET',
            'callback' => [$this, 'get_translation_status'],
            'permission_callback' => [$this, 'manage_permission_check'],
            'args' => [
                'post_type' => ['type' => 'string', 'default' => 'post'],
            ],
        ]);
    }

    /**
 * Register language/translations fields on all post type REST responses
 */
    public function register_post_fields() {
        $post_types = get_post_types(['show_in_rest' => true], 'names');

        $language_field = [
            'get_callback' => [$this, 'get_post_language_field'],
            'update_callback' => [$this, 'update_post_language_field'],
            'schema' => [
                'description' => 'Post language code',
                'type' => 'string',
            ],
        ];
        $translations_field = [
            'get_callback' => [$this, 'get_post_translations_field'],
            'schema' => [
                'description' => 'Translation IDs keyed by language code',
                'type' => 'object',
            ],
        ];

        // BUG-LANG-GLOSS-02: the glossary terms a saved translation does not follow. Read-only and for the edit
        // context (the response of a save, the editor): a warning never refuses or changes a save.
        $glossary_field = [
            'get_callback' => [$this, 'get_post_glossary_warnings_field'],
            'schema' => [
                'description' => 'Warnings of the glossary check of a translation: the terms it does not follow',
                'type' => 'array',
                'items' => ['type' => 'string'],
                'context' => ['edit'],
                'readonly' => true,
            ],
        ];

        foreach ($post_types as $post_type) {
            // Canonical prefixed REST fields.
            register_rest_field($post_type, 'langforge_language', $language_field);
            register_rest_field($post_type, 'langforge_translations', $translations_field);
            register_rest_field($post_type, 'langforge_glossary_warnings', $glossary_field);
            // Deprecated lf_ aliases — kept so the block-editor sidebar and any
            // existing headless client that reads/writes the old field names
            // keep working after the lf_ -> langforge_ rename.
            register_rest_field($post_type, 'lf_language', $language_field);
            register_rest_field($post_type, 'lf_translations', $translations_field);
        }
    }

    /**
 * GET /languages - List all active languages
 */
    public function get_languages($request) {
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $default = LANGFORGE_Core::instance()->get_default_language();
        $current = LANGFORGE_Core::instance()->get_current_language();

        $result = [];
        foreach ($languages as $code => $lang) {
            $result[] = [
                'code' => $code,
                'name' => $lang['name'],
                'native_name' => $lang['native_name'],
                'locale' => $lang['locale'],
                'flag' => LANGFORGE_Core::instance()->get_flag_url($lang['flag']),
                'is_default' => ($code === $default),
                'is_current' => ($code === $current),
                'url' => LANGFORGE_Core::instance()->get_language_url($code),
            ];
        }

        return rest_ensure_response($result);
    }

    /**
 * GET /translations/<post_id>
 */
    public function get_translations($request) {
        $post_id = (int) $request['post_id'];
        $post = get_post($post_id);

        if (!$post) {
            return new WP_Error('not_found', __('Post not found', 'langforge'), ['status' => 404]);
        }

        if (!current_user_can('edit_post', $post_id)) {
            return new WP_Error('forbidden', __('You are not allowed to view translations of this post.', 'langforge'), ['status' => 403]);
        }

        $translations = LANGFORGE_Post_Translation::instance()->get_translations($post_id);
        $language = get_post_meta($post_id, '_langforge_language', true);

        $result = [
            'post_id' => $post_id,
            'language' => $language ?: LANGFORGE_Core::instance()->get_default_language(),
            'translations' => [],
        ];

        foreach ($translations as $lang => $trans_id) {
            $trans_post = get_post($trans_id);
            // The title, status and address of a translation that is not published are for the people who may edit it.
            if ($trans_post && $trans_post->post_status !== 'publish' && !current_user_can('edit_post', (int) $trans_id)) {
                continue;
            }
            if ($trans_post) {
                $result['translations'][$lang] = [
                    'id' => $trans_id,
                    'title' => $trans_post->post_title,
                    'status' => $trans_post->post_status,
                    // '' (never null) when the user has no edit screen for it: the sidebar prints no Edit link then.
                    'edit_link' => LANGFORGE_Post_Translation::edit_url($trans_id, 'raw'),
                    'permalink' => get_permalink($trans_id),
                ];
            }
        }

        return rest_ensure_response($result);
    }

    /**
 * POST /translations - Create translation link
 */
    public function create_translation_link($request) {
        $post_id = (int) $request['post_id'];
        $target_post_id = (int) $request['target_post_id'];
        $language = sanitize_text_field($request['language']);

        if (!get_post($post_id) || !get_post($target_post_id)) {
            return new WP_Error('not_found', __('Post not found', 'langforge'), ['status' => 404]);
        }
        if ($err = LANGFORGE_Post_Translation::instance()->require_language_available($language)) {
            return $err;
        }

        // BOLA guard: linking translations mutates _lf_language meta and the
        // translation group on BOTH posts — without per-post checks any author
        // can rewire any other author's translation linkage.
        if (!current_user_can('edit_post', $post_id) || !current_user_can('edit_post', $target_post_id)) {
            return new WP_Error('forbidden', __('You are not allowed to edit one of these posts.', 'langforge'), ['status' => 403]);
        }

        // Only a post of the same type, and not one in the trash, is a translation of this post.
        $source_post = get_post($post_id);
        $target_post = get_post($target_post_id);
        if ($source_post->post_type !== $target_post->post_type || $source_post->post_status === 'trash' || $target_post->post_status === 'trash') {
            return new WP_Error('invalid_translation', __('You are not allowed to edit one of these posts.', 'langforge'), ['status' => 400]);
        }
        // The language of this post already has a translation: it is replaced only by a person who may edit that one.
        $existing = LANGFORGE_Post_Translation::instance()->get_translations($post_id);
        $existing_id = is_array($existing) && isset($existing[$language]) ? (int) $existing[$language] : 0;
        if ($existing_id && $existing_id !== $target_post_id && !current_user_can('edit_post', $existing_id)) {
            return new WP_Error('forbidden', __('You are not allowed to edit one of these posts.', 'langforge'), ['status' => 403]);
        }

        LANGFORGE_Post_Translation::instance()->set_post_language($target_post_id, $language);
        $linked = LANGFORGE_Post_Translation::instance()->link_translations($post_id, $target_post_id);
        if (is_wp_error($linked)) {
            return new WP_Error('link_failed', $linked->get_error_message(), ['status' => 500]);
        }

        return rest_ensure_response([
            'success' => true,
            'message' => __('Translation linked', 'langforge'),
        ]);
    }

    /**
 * DELETE /translations/<post_id>/<lang>
 */
    public function delete_translation_link($request) {
        $post_id = (int) $request['post_id'];
        $language = $request['lang'];

        if (!get_post($post_id)) {
            return new WP_Error('not_found', __('Post not found', 'langforge'), ['status' => 404]);
        }

        if (!current_user_can('edit_post', $post_id)) {
            return new WP_Error('forbidden', __('You are not allowed to edit this post.', 'langforge'), ['status' => 403]);
        }

        // BOLA guard: unlink_translation removes the sibling translation row
        // for $language from the whole group, so it mutates the linked post —
        // require edit rights on that affected sibling, not just on the source.
        $sibling_id = LANGFORGE_Post_Translation::instance()->get_translation($post_id, $language);
        if ($sibling_id && !current_user_can('edit_post', (int) $sibling_id)) {
            return new WP_Error('forbidden', __('You are not allowed to edit the linked translation.', 'langforge'), ['status' => 403]);
        }

        LANGFORGE_Post_Translation::instance()->unlink_translation($post_id, $language);

        return rest_ensure_response([
            'success' => true,
            'message' => __('Translation unlinked', 'langforge'),
        ]);
    }

    /**
 * GET /translation-status - Overview of translation completeness
 */
    public function get_translation_status($request) {
        global $wpdb;

        $post_type = sanitize_text_field($request['post_type']);
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $default_lang = LANGFORGE_Core::instance()->get_default_language();

        // Count total posts in default language
        $total = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
            "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
            INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
            WHERE p.post_type = %s AND p.post_status = 'publish'
            AND pm.meta_key = '_langforge_language' AND pm.meta_value = %s",
            $post_type, $default_lang
        ));

        $stats = [];
        foreach ($languages as $code => $lang) {
            if ($code === $default_lang) {
                $stats[$code] = [
                    'name' => $lang['native_name'],
                    'total' => (int) $total,
                    'translated' => (int) $total,
                    'percentage' => 100,
                ];
                continue;
            }

            $translated = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
                "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                WHERE p.post_type = %s AND p.post_status = 'publish'
                AND pm.meta_key = '_langforge_language' AND pm.meta_value = %s",
                $post_type, $code
            ));

            $stats[$code] = [
                'name' => $lang['native_name'],
                'total' => (int) $total,
                'translated' => (int) $translated,
                'percentage' => $total > 0 ? round(($translated / $total) * 100) : 0,
            ];
        }

        return rest_ensure_response($stats);
    }

    /**
 * REST field callbacks
 */

    /**
 * Resolve a post ID from the object passed to a register_rest_field
 * get_callback. That object is normally the prepared response array, but
 * in some block-editor REST preload contexts it arrives without an 'id'
 * key — reading $post['id'] directly emitted "Undefined index: id" on
 * every editor load, which (with display_errors on) printed before the
 * doctype and tipped the block editor into Quirks Mode (blocks then
 * overlay the meta boxes, hiding ACF and other fields). Accept an array
 * with or without 'id', or a WP_Post, and return 0 when unresolvable.
 *
 * @param array|WP_Post|mixed $post
 * @return int
 */
    private function rest_object_id($post) {
        if (is_array($post)) {
            return isset($post['id']) ? (int) $post['id'] : 0;
        }
        if ($post instanceof WP_Post) {
            return (int) $post->ID;
        }
        if (is_object($post) && isset($post->ID)) {
            return (int) $post->ID;
        }
        return 0;
    }

    public function get_post_language_field($post) {
        $post_id = $this->rest_object_id($post);
        if (!$post_id) {
            return LANGFORGE_Core::instance()->get_default_language();
        }
        $lang = get_post_meta($post_id, '_langforge_language', true);
        return $lang ?: LANGFORGE_Core::instance()->get_default_language();
    }

    /** @return string The glossary warnings of a translation, for who may edit it (LANGFORGE_Post_Translation::glossary_warnings). */
    public function get_post_glossary_warnings_field($post) {
        $post_id = $this->rest_object_id($post);
        if ($post_id <= 0 || !current_user_can('edit_post', $post_id)) {
            return [];
        }
        return LANGFORGE_Post_Translation::instance()->glossary_warnings($post_id);
    }

    public function update_post_language_field($value, $post) {
        if (!current_user_can('edit_post', $post->ID)) {
            return new WP_Error('forbidden', __('You are not allowed to edit this post.', 'langforge'), ['status' => 403]);
        }
        $language = sanitize_text_field($value);
        if ($err = LANGFORGE_Post_Translation::instance()->require_language_available($language)) {
            return $err;
        }
        LANGFORGE_Post_Translation::instance()->set_post_language($post->ID, $language);
        return true;
    }

    public function get_post_translations_field($post) {
        $post_id = $this->rest_object_id($post);
        $translations = $post_id ? LANGFORGE_Post_Translation::instance()->get_translations($post_id) : [];
        if (!is_array($translations)) {
            return $translations;
        }
        // Only expose translations the requester may read, so a public post's
        // REST entry doesn't leak draft/private translation topology.
        // A member whose post type WordPress does not know (the plugin that registered it is
        // deactivated, or it registers later than this request asks) is left out without being
        // asked about: current_user_can('read_post') for such a post is a _doing_it_wrong in
        // map_meta_cap and judged by another capability. No type, no right to read.
        // A published translation is public, and a visitor who is not signed in has no capability
        // at all, `read` included: current_user_can('read_post') is false for him even for a
        // published post. So a published member is listed for everyone, the way core's own
        // WP_REST_Posts_Controller::check_read_permission lets a visitor read a published post;
        // a draft, a pending, a scheduled or a private member only for who may read it
        // (BUG-LANG-REST-01).

        // And only a member of the type of the post asked about: a group links posts of one type
        // (the metabox and the link command refuse the rest), so a member of another type is a
        // migrated or hand-edited row, and its id is not handed out to anyone, with whatever status.
        $pt      = LANGFORGE_Post_Translation::instance();
        $type    = get_post_type($post_id);
        $visible = [];
        foreach ($translations as $lang => $tid) {
            if (get_post_type((int) $tid) !== $type) {
                continue;
            }
            if (!$pt->translation_type_is_registered((int) $tid)) {
                continue;
            }
            if (current_user_can('read_post', (int) $tid) || get_post_status((int) $tid) === 'publish') {
                $visible[$lang] = $tid;
            }
        }
        return $visible;
    }

    /**
 * Permission check - user can edit posts
 */
    public function edit_permission_check($request) {
        return current_user_can('edit_posts');
    }

    /**
 * Permission check - administrator (site-wide reporting / settings scope).
 * Used by endpoints whose data spans the whole site rather than a single
 * post the caller owns.
 */
    public function manage_permission_check($request) {
        return current_user_can('manage_options');
    }
}
