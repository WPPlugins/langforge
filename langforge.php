<?php
/**
 * Plugin Name: Lang Forge – Multilingual, Translation & hreflang SEO
 * Plugin URI: https://langforgewp.com
 * Description: Multilingual plugin for WordPress — language routing (4 URL formats), manual translation, language switcher, string translation, hreflang SEO, Glossary, WooCommerce, unlimited languages, REST/WP-CLI, WPML compatibility, and one-click migration. AI translation available via the Lang Forge Pro add-on.
 * Version: 1.7.0
 * Author: Avakode
 * Author URI: https://avakode.com
 * Text Domain: langforge
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/includes/uninstall-preference.php';

define('LANGFORGE_VERSION', '1.7.0');
// Schema version is independent from plugin version. Bump only when one of
// the langforge_* tables changes shape; LANGFORGE_Schema::maybe_upgrade compares
// this against the `langforge_db_version` option on every plugins_loaded.
// 1.0.2 = lf_ -> langforge_ prefix rename (tables, options, meta migrated).
// 1.0.3 = the migrations reach existing tables again: CREATE TABLE IF NOT EXISTS
// dropped (dbDelta read the table name as `IF` and compared no column)
// and DEFAULT '' dropped from the TEXT columns. Both landed after 1.0.2
// shipped, so without this bump the pin matches and neither is applied.
define('LANGFORGE_DB_VERSION', '1.0.4');
define('LANGFORGE_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('LANGFORGE_PLUGIN_URL', plugin_dir_url(__FILE__));
define('LANGFORGE_PLUGIN_BASENAME', plugin_basename(__FILE__));

// Oldest Lang Forge Pro this core can work with. The mirror of LANGFORGE_PRO_MIN_CORE,
// which guards the other direction.

// 1.1.0 is the floor because it is the first add-on whose entitlement verdict
// this package can read at all: the free plugin stopped bundling a licensing
// SDK, and a Pro feature is now switched on only by the add-on calling
// LANGFORGE_Pro_Bridge::enable_feature off the Forge licence API. A
// pre-1.1.0 add-on answers that question from a licensing SDK that no longer
// ships here and that nothing on the site can reach, so its verdict can be
// neither refreshed nor revoked.

// Warning and carrying on is the wrong answer to that, because it leaves a
// feature that is present and lies. The gate is
// LANGFORGE_Pro_Bridge::pro_addon_is_too_old, whose docblock argues the choice;
// the operator is told by LANGFORGE_Admin::pro_addon_outdated_notice.


// 1.1.4 since free 1.0.40 (30.09.2026): the licence class, the License
// screen and the upgrade prompt moved out of this core into the add-on
// (wp.org Guideline 5 — the free package may know whether the add-on is
// installed and nothing about licences). An older add-on reaches on boot for
// a class this core no longer carries and would fatal, so
// LANGFORGE_Pro_Bridge::keep_outdated_addon_from_booting keeps it from
// booting and the outdated notice asks for the update.
define('LANGFORGE_MIN_PRO', '1.1.4');
// Shared ed25519 public key for verifying signed auto-update packages (#8/M6).
// Same value across all Forge plugins → guard against double-define when several
// are active. Verification stays inert until a release manifest carries a signature.
if (!defined('FORGE_UPDATE_PUBKEY')) define('FORGE_UPDATE_PUBKEY', '54EEDBTTEytITaNTDKTcP+ugpv9JFBOLAJRJMeLGaQo=');

/**
 * Safe replacement for maybe_unserialize: mirrors its semantics
 * (non-serialized values pass through) but never instantiates objects,
 * blocking PHP object-injection via unserialize gadget chains. Shared
 * across all Forge plugins behind a function_exists guard.
 */
if (!function_exists('forge_safe_unserialize')) {
    function forge_safe_unserialize($value) {
        if (!is_string($value)) {
            return $value;
        }
        return is_serialized($value)
            ? unserialize($value, ['allowed_classes' => false])
            : $value;
    }
}

// Autoload classes
spl_autoload_register(function ($class) {
    $prefix = 'LANGFORGE_';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    
    $class_name = str_replace($prefix, '', $class);
    $class_name = strtolower(str_replace('_', '-', $class_name));
    
    // Check includes directory first
    $file = LANGFORGE_PLUGIN_DIR . 'includes/class-' . $class_name . '.php';
    
    if (file_exists($file)) {
        require_once $file;
        return;
    }
    
    // Check admin directory
    $admin_file = LANGFORGE_PLUGIN_DIR . 'admin/class-' . $class_name . '.php';
    if (file_exists($admin_file)) {
        require_once $admin_file;
    }
});


// Pro Bridge — the Free side of the Free/Pro extension contract.
// Loaded before any other class so everything downstream can consult it.
// See SPLIT_PLAN.md §5.3.

require_once LANGFORGE_PLUGIN_DIR . 'includes/class-pro-bridge.php';
LANGFORGE_Pro_Bridge::instance();

// The shared Forge classes (Forge_Queue, Forge_Email_Template, Forge_Net, Forge_Telemetry, the dashboard...): only
// their loader is included here. It offers this copy, and each class is read on first use, from plugins_loaded on,
// from the newest copy any Forge plugin on the site offered (never here, while plugins load: the copy read first would
// serve every plugin, however old). See includes/class-forge-shared-loader.php.
require_once LANGFORGE_PLUGIN_DIR . 'includes/class-forge-shared-loader.php';

// Shared AI retry layer: one idempotency key per unit of paid AI work. Only its loader is included here: it offers
// this copy, and the newest copy any Forge plugin offered is read on first use (never here, while plugins load).
require_once LANGFORGE_PLUGIN_DIR . 'includes/class-forge-ai-retry-register.php';

// Shared opt-in telemetry. Off by default: nothing is sent without explicit consent (see class-forge-telemetry.php).
// It watches this plugin's errors from plugins_loaded on, once the newest copy can be read.
add_action('plugins_loaded', function () {
    if (class_exists('Forge_Telemetry')) {
        Forge_Telemetry::watch_plugin_errors(LANGFORGE_PLUGIN_DIR);
    }
}, 0);
register_activation_hook(__FILE__, function () {
    if (class_exists('Forge_Telemetry')) {
        Forge_Telemetry::on_activate();
    }
});
register_deactivation_hook(__FILE__, function () {
    if (class_exists('Forge_Telemetry')) {
        Forge_Telemetry::on_deactivate();
    }
});

/**
 * Retired one-time license-option consolidation (kept as a guarded no-op).
 *
 * Historically LangForge stored its license under the short `lf_license_data`
 * option while the shared Connect/credits/dashboard glue used the
 * directory-slug `langforge_license_data`, so this routine merged the orphan
 * into the native store. After the lf_ -> langforge_ prefix rename the license
 * lives natively in `langforge_license_data`, and the one-time
 * `lf_license_data` -> `langforge_license_data` merge (lf_ runtime data wins
 * over the stale orphan) now happens inside
 * LANGFORGE_Schema::migrate_lf_prefix. This stays a guarded no-op so the init
 * call site is stable across upgrades and never re-touches the live license.
 */
function langforge_migrate_license_option() {
    if (get_option('langforge_license_option_unified')) {
        return;
    }
    update_option('langforge_license_option_unified', 1, false);
}

// Initialize plugin
function langforge_init() {
    // Schema migrations — runs only when stored `lf_db_version` differs from
    // the LANGFORGE_DB_VERSION constant. Cold installs hit this on the very first
    // page load after activation; warm updates from wp.org get
    // their schema bump here (the activation hook itself doesn't fire on
    // updates, so a separate path is mandatory).
    require_once LANGFORGE_PLUGIN_DIR . 'includes/class-schema.php';
    LANGFORGE_Schema::maybe_upgrade();

    // One-time: consolidate the license store onto lf_license_data (see
    // langforge_migrate_license_option). Runs before LANGFORGE_Forge_API reads
    // the option so a freshly-migrated key is visible on the same request.
    langforge_migrate_license_option();

    // An add-on too old for this core is kept from booting (LANGFORGE_MIN_PRO).
    LANGFORGE_Pro_Bridge::keep_outdated_addon_from_booting();

    // Initialize core. From here on the locale is the one of the page (the language of an address
    // such as /es/ is set when the core is made), so the text domains below and the ones of the add-on
    // (plugins_loaded 6) and of WooCommerce load for the language of the page.
    LANGFORGE_Core::instance();

    // Text domain 'langforge' is loaded automatically by WordPress (just-in-time
    // since 4.6) from the plugin's Domain Path (/languages) and from
    // wp-content/languages/plugins — no load_plugin_textdomain call needed.
    // Shared Forge UI (class-forge-*.php) uses the 'forge' textdomain — alias it
    // to this plugin's own compiled catalog so the shared dashboard/credits/
    // connect/feedback/updater strings translate (they're extracted into this
    // plugin's .po/.mo too). Without this, 'forge' loads nowhere → English-only.
    // Prefer the community language pack from translate.wordpress.org when one
    // exists: WordPress installs it into WP_LANG_DIR/plugins/ and it already
    // overrides our bundled catalog for the 'langforge' textdomain, so reading the
    // bundled file here would alias 'forge' to an older, unreviewed translation.
    $forge_locale = determine_locale();
    $lf_forge_mo = WP_LANG_DIR . '/plugins/langforge-' . $forge_locale . '.mo';
    if (!is_readable($lf_forge_mo)) {
        $lf_forge_mo = LANGFORGE_PLUGIN_DIR . 'languages/langforge-' . $forge_locale . '.mo';
    }
    if (is_readable($lf_forge_mo)) { load_textdomain('forge', $lf_forge_mo); }

    // Initialize Free components.
    // Pro killer features (Translation Memory, Visual Editor, Frontend Editor,
    // Analytics, Import/Export, Bulk Actions, Translation QA, Content Diff,
    // Live Preview, Media/Comment Translation, Roles, Integrations-Extra,
    // LearnDash mapper) live in langforge-pro and are booted via
    // LANGFORGE_Pro_Loader::boot. See SPLIT_PLAN.md §5.3.
    // 2026-05-29 Free/Pro rebalance: Glossary + WooCommerce moved into the
    // Free core (pure-local, free in Weglot / TranslatePress). They run on
    // every site, and the glossary table is created by
    // LANGFORGE_Schema::run_migrations (class_exists check now true).
    LANGFORGE_Post_Translation::instance();
    LANGFORGE_ACF_Integration::instance();
    LANGFORGE_String_Translation::instance();
    LANGFORGE_Menu_Translation::instance();
    LANGFORGE_Media_Sync::instance();
    LANGFORGE_Language_Switcher::instance();
    LANGFORGE_SEO::instance();
    LANGFORGE_Taxonomy_Translation::instance();
    LANGFORGE_Rest_Api::instance();
    LANGFORGE_Elementor_Integration::instance();
    LANGFORGE_Divi_Integration::instance();

    // Initialize Forge Queue singleton. Pro registers the translate_post
    // handler when LANGFORGE_Pro_Loader::boot runs.
    Forge_Queue::instance();

    LANGFORGE_Sitemap::instance();

    // 2026-05-29 Free/Pro rebalance — Glossary + WooCommerce are Free now.
    if (class_exists('LANGFORGE_Glossary'))    { LANGFORGE_Glossary::instance(); }
    if (class_exists('LANGFORGE_WooCommerce')) { LANGFORGE_WooCommerce::instance(); }

    // Cross-plugin integrations (loaded after String Translation so the
    // listener can rely on LANGFORGE_String_Translation::instance). Form Forge
    // listener auto-registers form labels/options/buttons for translation.
    if (file_exists(LANGFORGE_PLUGIN_DIR . 'includes/class-formforge-integration.php')) {
        require_once LANGFORGE_PLUGIN_DIR . 'includes/class-formforge-integration.php';
        LANGFORGE_FormForge_Integration::instance();
    }

    // The WPML string API, through its hooks only (wpml_translate_single_string, wpml_register_single_string): the texts
    // of plugins that translate through it, such as the Complianz cookie banner, are listed on the String Translation
    // screen and shown translated. No WPML function is declared for it (see class-wpml-strings.php). Not while the real
    // WPML is in play (its String Translation answers these hooks), nor while Polylang is: its WPML compatibility layer
    // answers them as well, and a text it has translated already could be listed here as a source.
    if (!langforge_wpml_real_plugin_in_play() && !defined('POLYLANG_VERSION')) {
        LANGFORGE_WPML_Strings::instance()->register_hooks();
    }

    // WP-CLI commands
    if (defined('WP_CLI') && WP_CLI) {
        require_once LANGFORGE_PLUGIN_DIR . 'includes/class-cli.php';
        WP_CLI::add_command('langforge', 'LANGFORGE_CLI');
    }
    
    // Admin
    if (is_admin()) {
        // Pro-side updater + Connect + Credits widget + Telemetry are loaded
        // by LANGFORGE_Pro_Loader::boot (langforge-pro) per SPLIT_PLAN §5.4 —
        // wp.org forbids external update channels and license-bearing telemetry
        // in Free packages.
        $lf_dashboard_file = LANGFORGE_PLUGIN_DIR . 'includes/class-forge-dashboard.php';
        if (is_readable($lf_dashboard_file)) {
            require_once $lf_dashboard_file;
            if (class_exists('Forge_Suite_Dashboard')) {
                Forge_Suite_Dashboard::instance();
            }
        }
        require_once LANGFORGE_PLUGIN_DIR . 'includes/class-forge-docs-link.php';
        require_once LANGFORGE_PLUGIN_DIR . 'includes/class-forge-support-link.php';
        // The Pro tip is Avakode-channel only (the wp.org package leaves it out).
        if (is_readable(LANGFORGE_PLUGIN_DIR . 'includes/class-forge-pro-tip.php')) {
            require_once LANGFORGE_PLUGIN_DIR . 'includes/class-forge-pro-tip.php';
        }
        $lf_feedback_file = LANGFORGE_PLUGIN_DIR . 'includes/class-forge-feedback-widget.php';
        if (is_readable($lf_feedback_file)) {
            require_once $lf_feedback_file;
        }
        LANGFORGE_Admin::instance();
        require_once LANGFORGE_PLUGIN_DIR . 'includes/class-migration.php';
        LANGFORGE_Migration::instance();
    }
}
add_action('plugins_loaded', 'langforge_init', 5);

// Activation hook
register_activation_hook(__FILE__, function() {
    require_once LANGFORGE_PLUGIN_DIR . 'includes/class-schema.php';

    // Single source of truth for schema creation. LANGFORGE_Schema::run_migrations
    // is the same routine maybe_upgrade calls on plugins_loaded, so cold
    // activation and warm version bump share one code path. Running it here
    // (rather than calling maybe_upgrade) skips the stored-version check and
    // re-asserts the schema, which is what activation should always do.
    LANGFORGE_Schema::run_migrations();
    update_option(LANGFORGE_Schema::OPTION_KEY, LANGFORGE_DB_VERSION, false);

    // LANGFORGE_Roles + Forge_Telemetry live in langforge-pro after the split. On
    // Pro-active sites the activation hook fires for Pro separately and Pro
    // handles its own role registration / telemetry there. On Free-only sites
    // these calls are simply skipped — no-op.
    if (class_exists('LANGFORGE_Roles')) {
        LANGFORGE_Roles::register_roles();
    }

    if (class_exists('Forge_Telemetry')) {
        $prev = (string) get_option('langforge_previous_version', '');
        Forge_Telemetry::track('plugin.activated', [
            'first_install'    => $prev === '',
            'previous_version' => $prev,
        ]);
        update_option('langforge_previous_version', LANGFORGE_VERSION, false);
    }
});

// Deactivation hook
register_deactivation_hook(__FILE__, function() {
    if (class_exists('LANGFORGE_Roles')) {
        LANGFORGE_Roles::remove_roles();
    }

    if (class_exists('Forge_Telemetry')) {
        $installed_at = (int) get_option('langforge_installed_at', time());
        Forge_Telemetry::track('plugin.deactivated', [
            'uptime_days' => max(0, (int) floor((time() - $installed_at) / DAY_IN_SECONDS)),
        ]);
        // Flush synchronously so the event makes it out before the plugin
        // stops running.
        Forge_Telemetry::flush();
    }
});

// First-install timestamp — used for plugin.deactivated uptime.
add_action('admin_init', function() {
    if (!get_option('langforge_installed_at')) {
        update_option('langforge_installed_at', time(), false);
    }
});

// WPML compatibility layer - provide same hooks/functions
function langforge_wpml_compatibility() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
    // icl_language_selector action for theme compatibility
    if (!has_action('icl_language_selector')) {
        add_action('icl_language_selector', function() {
            LANGFORGE_Language_Switcher::instance()->render();
        });
    }

    // don't declare the WPML shim functions if the real WPML plugin
    // is active OR is being activated in the current request. WPML's
    // template-functions.php declares icl_get_languages, icl_object_id,
    // icl_get_current_language, icl_get_default_language unconditionally
    // (no function_exists guard). If LangForge declared them first, WPML's
    // include fatals with "Cannot redeclare". Skipping the shim entirely
    // when WPML is in play lets WPML own the functions; LangForge's other
    // hooks (wpml_object_id filter, icl_language_selector action) still
    // run and hand off correctly. The function_exists guards remain as
    // belt-and-suspenders for race conditions during plugins_loaded.
    if (langforge_wpml_real_plugin_in_play()) {
        return;
    }

    // WPML API functions
    if (!function_exists('icl_get_languages')) {
        function icl_get_languages($args = '') { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            return LANGFORGE_Core::instance()->get_languages_for_switcher($args);
        }
    }

    if (!function_exists('icl_object_id')) {
        function icl_object_id($element_id, $element_type = 'post', $return_original = false, $ulanguage_code = null) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            // Front of the site: a draft translation is no translation (get_translation_id stays the raw lookup).
            return LANGFORGE_Post_Translation::instance()->get_translation_id_for_request($element_id, $element_type, $ulanguage_code, $return_original);
        }
    }

    if (!function_exists('icl_get_current_language')) {
        function icl_get_current_language() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            return LANGFORGE_Core::instance()->get_current_language();
        }
    }

    if (!function_exists('icl_get_default_language')) {
        function icl_get_default_language() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
            return LANGFORGE_Core::instance()->get_default_language();
        }
    }

    // WPML API filters — modern themes prefer apply_filters('wpml_object_id', $id, $type)
    // over the legacy icl_object_id function. Without these LangForge can't be a drop-in
    // WPML replacement: themes using `wpml_object_id` to translate page IDs render links
    // pointing to the original-language post regardless of the visitor's current language.
    add_filter('wpml_object_id', function ($element_id, $element_type = 'post', $return_original = false, $language_code = null) {
        if (!$language_code) {
            $language_code = LANGFORGE_Core::instance()->get_current_language();
        }

        // Decide which translation source to consult based on element type.

        // - Taxonomy terms (`category`, `post_tag`, `tax_*`, any registered taxonomy):
        // LangForge's own term pairs first (LANGFORGE_Taxonomy_Translation,
        // element_type `tax_<taxonomy>`: the lookup is strictly by taxonomy), then
        // the legacy WPML table `wp_icl_translations`. The post lookup of
        // `get_translations` is never asked for a term: it doesn't filter by
        // element_type, so a stray row with the same element_id under a different
        // element_type (e.g. an acf-field-group row carrying a numeric ID that
        // happens to match a term_id) returns the wrong translation. The legacy
        // table is filtered by element_type too, which matches WPML's behavior
        // even on partly-migrated sites.

        // - Posts / pages / custom post types: consult LangForge's native table
        // first. Fall back to the WPML legacy table only when LF has no row
        // (covers half-migrated sites).
        global $wpdb;
        $is_term_type = LANGFORGE_Post_Translation::is_term_element_type($element_type);

        $wpml_lookup = function ($id, $type) use ($wpdb, $language_code) {
            if (!$wpdb) return null;
            $icl = $wpdb->prefix . 'icl_translations';
            static $has_table = null;
            if ($has_table === null) {
                $has_table = $wpdb->get_var("SHOW TABLES LIKE '{$icl}'") === $icl; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; one-time/admin read
            }
            if (!$has_table) return null;
            $trid = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; one-time/admin read
                "SELECT trid FROM {$icl} WHERE element_id = %d AND element_type = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
                (int) $id, $type
            ));
            if (!$trid) return null;
            $translated = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; one-time/admin read
                "SELECT element_id FROM {$icl} WHERE trid = %d AND language_code = %s AND element_type = %s LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix, values are %-prepared.
                (int) $trid, $language_code, $type
            ));
            return $translated ? (int) $translated : null;
        };

        if ($is_term_type) {
            // Lang's own pairs of terms first (strictly by taxonomy), the legacy table only as the fallback.
            $own = LANGFORGE_Post_Translation::instance()->get_term_translation_id($element_id, $element_type, $language_code);
            if ($own !== null) return $own;
            $wpml_type = (strpos($element_type, 'tax_') === 0) ? $element_type : 'tax_' . $element_type;
            $found = $wpml_lookup($element_id, $wpml_type);
            if ($found !== null) return $found;
        } else {
            // Front of the site: a draft translation is no translation, whichever table names it.
            $tr = LANGFORGE_Post_Translation::instance()->get_translation_id_for_request($element_id, $element_type, $language_code, false);
            if ($tr !== null) return $tr;
            // Post fallback to WPML legacy table for half-migrated sites.
            $wpml_type = (strpos($element_type, 'post_') === 0) ? $element_type : 'post_' . $element_type;
            $found = $wpml_lookup($element_id, $wpml_type);
            if ($found !== null && LANGFORGE_Post_Translation::instance()->request_may_see_member($element_id, $found)) return $found;
        }

        return $return_original ? $element_id : null;
    }, 10, 4);

    add_filter('wpml_current_language', function ($current = null) {
        return LANGFORGE_Core::instance()->get_current_language();
    });

    add_filter('wpml_default_language', function ($default = null) {
        return LANGFORGE_Core::instance()->get_default_language();
    });

    add_filter('wpml_active_languages', function ($languages, $args = '') {
        return LANGFORGE_Core::instance()->get_languages_for_switcher($args);
    }, 10, 2);

    // Resolve the language a given post belongs to. WPML's contract: returns an
    // associative array { language_code, locale, text_direction, display_name, ... }
    // or false when the post isn't tracked. We hand back the minimum shape that
    // theme code typically reads (language_code) plus a few common keys.
    add_filter('wpml_post_language_details', function ($details, $post_id = 0) {
        $code = LANGFORGE_Post_Translation::instance()->get_post_language($post_id);
        if (!$code) return $details;
        $info = LANGFORGE_Core::instance()->get_language_info($code);
        return [
            'language_code' => $code,
            'locale' => $info['locale'] ?? $code,
            'text_direction' => !empty($info['rtl']) ? 'rtl' : 'ltr',
            'display_name' => $info['display_name'] ?? ($info['name'] ?? $code),
            'native_name' => $info['native_name'] ?? $code,
            'different_language' => $code !== LANGFORGE_Core::instance()->get_current_language(),
        ];
    }, 10, 2);
}
add_action('init', 'langforge_wpml_compatibility', 1);

/**
 * WPML's language constants (BUG-LANG-INTEG-01). WPML defines ICL_LANGUAGE_CODE, ICL_LANGUAGE_NAME and
 * ICL_LANGUAGE_NAME_EN together with the filters above, and a neighbour that sees the filters reads the
 * constants next: WP Recipe Maker stops every post.php with "Undefined constant ICL_LANGUAGE_CODE" without
 * them. Polylang's WPML layer defines the same three, so neighbours already live with them and no SitePress.
 *
 * Defined on init 2, after detect_language on init 1 has settled the language of the request. Never when
 * the real WPML is in play (it defines them itself) nor when another plugin got there first.
 */
function langforge_wpml_language_constants() { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility
    if (langforge_wpml_real_plugin_in_play() || defined('ICL_LANGUAGE_CODE')) {
        return;
    }
    $core = LANGFORGE_Core::instance();
    $code = $core->get_current_language();
    $info = $core->get_language_info($code) ?: [];
    define('ICL_LANGUAGE_CODE', $code); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WPML's own constant, read by neighbours
    if (!defined('ICL_LANGUAGE_NAME')) {
        define('ICL_LANGUAGE_NAME', $info['native_name'] ?? $code); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WPML's own constant, read by neighbours
    }
    if (!defined('ICL_LANGUAGE_NAME_EN')) {
        define('ICL_LANGUAGE_NAME_EN', $info['name'] ?? $code); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WPML's own constant, read by neighbours
    }
}
add_action('init', 'langforge_wpml_language_constants', 2);

/**
 * Detect whether the real WPML (sitepress-multilingual-cms) is or is
 * about to be active in the current request. Used by the WPML
 * compatibility shim above to avoid declaring functions WPML's
 * template-functions.php declares unconditionally.
 *
 * - Already loaded: ICL_SITEPRESS_VERSION constant or SitePress class
 * are present after plugins_loaded.
 * - Active in registry: is_plugin_active reads wp_options.
 * - Being activated this request: WP's plugins.php POST carries
 * `action=activate&plugin=...` (single) or
 * `action=activate-selected&checked=...` (bulk). LangForge runs
 * on init priority 1, BEFORE WP's activation handler invokes the
 * plugin's main file via plugin_sandbox_scrape, so we have to
 * detect from the request.
 */
function langforge_wpml_real_plugin_in_play() {
    if (defined('ICL_SITEPRESS_VERSION')) return true;
    if (class_exists('SitePress', false)) return true;

    $wpml_main = 'sitepress-multilingual-cms/sitepress.php';

    // is_plugin_active is in wp-admin/includes/plugin.php — load it on
    // demand. plugins_loaded → init: in admin context plugin.php is
    // already loaded, but we guard anyway for cron / REST contexts.
    if (!function_exists('is_plugin_active')) {
        $admin_plugin = ABSPATH . 'wp-admin/includes/plugin.php';
        if (is_readable($admin_plugin)) require_once $admin_plugin;
    }
    if (function_exists('is_plugin_active') && is_plugin_active($wpml_main)) {
        return true;
    }

    // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only detection of an in-progress WPML activation request, no data mutation.
    if (empty($_REQUEST)) return false;
    $action = isset($_REQUEST['action']) ? sanitize_text_field(wp_unslash($_REQUEST['action'])) : '';
    if ($action === 'activate' || $action === 'activate-selected') {
        $plugin = isset($_REQUEST['plugin']) ? sanitize_text_field(wp_unslash($_REQUEST['plugin'])) : '';
        if ($plugin === $wpml_main) return true;
        $checked = isset($_REQUEST['checked']) && is_array($_REQUEST['checked'])
            ? array_map('sanitize_text_field', wp_unslash($_REQUEST['checked'])) : [];
        foreach ($checked as $c) {
            if ((string) $c === $wpml_main) return true;
        }
    }
    // phpcs:enable WordPress.Security.NonceVerification.Recommended
    return false;
}

// Global helper functions
function langforge_get_current_language() {
    return LANGFORGE_Core::instance()->get_current_language();
}

function langforge_get_default_language() {
    return LANGFORGE_Core::instance()->get_default_language();
}

function langforge_get_languages() {
    return LANGFORGE_Core::instance()->get_active_languages();
}

function langforge_translate_string($string, $name, $domain = 'default') {
    return LANGFORGE_String_Translation::instance()->translate($string, $name, $domain);
}

function langforge_register_string($string, $name, $domain = 'default') {
    return LANGFORGE_String_Translation::instance()->register_string($string, $name, $domain);
}

/**
 * Translate a string that is only known at run time (a button label WooCommerce passes to a filter,
 * an attribute label, a breadcrumb), through the catalogue of $domain and Lang Forge's gettext filter.
 *
 * Code that ships in the wordpress.org package must call this, never the deprecated lf__ alias:
 * includes/deprecated-aliases.php is not in that package, and lf__ is the same thing on top of this.
 *
 * __ would also do, but a variable cannot be passed to it without static i18n extractors
 * complaining, so this invokes the gettext filter directly, as __ does internally.
 *
 * @param string $string Text to translate.
 * @param string $domain Text domain; an empty one means 'default'.
 * @return string The translation, or $string when the domain has none.
 */
function langforge_translate_dynamic($string, $domain = 'default') {
    if (empty($domain)) {
        $domain = 'default';
    }
    $translations = get_translations_for_domain($domain);
    $translation  = $translations->translate($string);
    return apply_filters('gettext', $translation, $string, $domain); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own gettext filter, which __ fires and Lang Forge's string translation hooks into.
}

function langforge_get_post_language($post_id) {
    return LANGFORGE_Post_Translation::instance()->get_post_language($post_id);
}

function langforge_get_post_translations($post_id) {
    // What the request may see: on the front of the site a draft translation is not listed.
    return LANGFORGE_Post_Translation::instance()->get_translations_for_request($post_id);
}

function langforge_get_translation($post_id, $language) {
    // On the front of the site a draft translation is no translation (null).
    return LANGFORGE_Post_Translation::instance()->get_translation_for_request($post_id, $language);
}

/*
 * Deprecated lf_ public template-tag aliases (lf_get_languages,
 * lf_language_switcher, lf__, etc.) live in includes/deprecated-aliases.php.
 * "lf_" is too short for wp.org's global-prefix rule, so the wp.org build
 * EXCLUDES that file (see FREE_WPORG_EXTRA_EXCLUDE_RE in release_build.py); the
 * Avakode/direct channel ships it so existing themes/integrations keep working.
 * Loaded behind file_exists so the wp.org build runs cleanly without it.
 */
$langforge_deprecated_aliases = __DIR__ . '/includes/deprecated-aliases.php';
if (file_exists($langforge_deprecated_aliases)) {
    require_once $langforge_deprecated_aliases;
}

// Shortcode for string translation. WordPress echoes a shortcode's return
// value, so escape it on the way out: wp_kses_post neutralizes scripts and
// event handlers while preserving the inline formatting a translator may
// legitimately include in a registered string. Registered under the canonical
// langforge_string tag only; legacy [lf_string] content is handled by the
// render-time rewrite below (no lf_-prefixed shortcode is registered, per
// wp.org's prefix rule).
$langforge_string_shortcode = function($atts, $content = '') {
    $atts = shortcode_atts([
        'name' => '',
        'domain' => 'default'
    ], $atts);

    return wp_kses_post(langforge_translate_string($content, $atts['name'], $atts['domain']));
};
add_shortcode('langforge_string', $langforge_string_shortcode);

/**
 * Back-compat for legacy [lf_string] / [lf_language_switcher] shortcodes.
 *
 * The lf_-prefixed shortcode tags were removed (wp.org requires plugin
 * shortcodes to carry a 4+ char unique prefix). Existing published content may
 * still contain them, so rewrite the legacy tags to their langforge_ equivalents
 * at render time — before do_shortcode runs (priority 7 < the default 11).
 * No lf_ shortcode is registered, so the prefix scanner sees nothing; old
 * content keeps rendering everywhere, including the wp.org build.
 */
function langforge_rewrite_legacy_shortcodes($content) {
    if (!is_string($content) || strpos($content, '[lf_') === false) {
        return $content;
    }
    return str_replace(
        ['[lf_string',  '[/lf_string]',  '[lf_language_switcher'],
        ['[langforge_string', '[/langforge_string]', '[langforge_language_switcher'],
        $content
    );
}
add_filter('the_content', 'langforge_rewrite_legacy_shortcodes', 7);
add_filter('widget_text', 'langforge_rewrite_legacy_shortcodes', 7);

/*
 * Deprecated lf__ / lf_e runtime-translation helpers moved to
 * includes/deprecated-aliases.php (excluded from the wp.org build). Prefer the
 * standard WordPress __ / _e — LangForge auto-registers strings from allowed
 * domains via its gettext filter.
 */

/**
 * Language switcher
 */
/**
 * Language switcher output.
 * Accepts optional args: style, show_flags, show_names, show_current.
 * Defaults from LF Settings → Language Switcher options.
 *
 * @param array $args Optional overrides.
 * @return string HTML output.
 */
function langforge_language_switcher($args = []) {
    // Merge with saved switcher settings (from Settings page or widget defaults)
    $defaults = [
        'style'        => get_option('langforge_switcher_style', 'dropdown'),
        'show_flags'   => (bool) get_option('langforge_switcher_show_flags', '1'),
        'show_names'   => (bool) get_option('langforge_switcher_show_names', '1'),
        'show_current' => (bool) get_option('langforge_switcher_show_current', '1'),
    ];
    $args = wp_parse_args($args, $defaults);

    ob_start(); // wporg-advisory-ok: the markup is returned as a string; ob_get_clean in the finally block closes the buffer on every path, exceptions included
    try {
        LANGFORGE_Language_Switcher::instance()->render($args);
    } finally {
        $html = (string) ob_get_clean();
    }
    return $html;
}

/*
 * Deprecated lf_language_switcher alias moved to
 * includes/deprecated-aliases.php (excluded from the wp.org build); themes
 * calling it via a function_exists guard keep working on the direct channel.
 */

/**
 * Hook for icl_language_selector action (WPML compatibility)
 */
if (!function_exists('forge_kses_credit_badge')) {
    /**
 * Allowed-HTML list for echoing trusted, self-built credit-cost badge and
 * AI-button inner markup. Covers the badge's inline SVG icon (which
 * wp_kses_post would strip) plus the span wrappers. Every dynamic value
 * in that markup is already esc_attr'd / integer-cast by its builder; this
 * list is the late-escape gate applied at the echo site.
 */
    function forge_kses_credit_badge() {
        $attr = array(
            'class' => true, 'style' => true, 'title' => true, 'id' => true,
            'role' => true, 'aria-hidden' => true, 'aria-label' => true,
            'data-cost' => true, 'data-action' => true, 'data-slug' => true,
        );
        return array(
            'span'   => $attr,
            'strong' => $attr,
            'small'  => $attr,
            'b'      => $attr,
            'svg'    => array('class'=>true,'style'=>true,'width'=>true,'height'=>true,'viewbox'=>true,'fill'=>true,'stroke'=>true,'xmlns'=>true,'aria-hidden'=>true,'role'=>true,'focusable'=>true),
            'path'   => array('d'=>true,'fill'=>true,'fill-rule'=>true,'clip-rule'=>true,'stroke'=>true,'stroke-width'=>true,'stroke-linecap'=>true,'stroke-linejoin'=>true,'opacity'=>true),
            'g'      => array('fill'=>true,'stroke'=>true,'transform'=>true),
            'circle' => array('cx'=>true,'cy'=>true,'r'=>true,'fill'=>true,'stroke'=>true),
            'rect'   => array('x'=>true,'y'=>true,'width'=>true,'height'=>true,'rx'=>true,'fill'=>true),
        );
    }
}

add_action('icl_language_selector', function() {
    echo wp_kses_post( langforge_language_switcher() );
});

// Legacy backward compatibility aliases removed (were sml_* -> avl_*, now unified as lf_*)
