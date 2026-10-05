<?php
/**
 * LangForge uninstall handler.
 *
 * WordPress fires this file when the user clicks "Delete" on the plugin row
 * (NOT on plain deactivation — that's the deactivation hook). It runs in a
 * minimal WP environment: $wpdb is available, but plugin classes are not.
 *
 * Behavior:
 * - DROP the 5 langforge_* custom tables (+ legacy lf_* names, by exact match).
 * - delete_option everything matching the unambiguous langforge_% prefix,
 * plus a fixed list of known legacy lf_* option names by EXACT match. The
 * bare `lf_` prefix is never wildcard-swept: it is too short and could match
 * unrelated options owned by other plugins.
 * - delete postmeta keys (_langforge_*) and the dynamic _langforge_caption_* set.
 * - delete user_meta keys with the langforge_ / _langforge_ prefix (+ the one
 * known legacy lf_ key by exact match).
 *
 * - 'forge_license_last_pro_at' (the suite's Pro stamp) always; the suite's
 * 'forge_account_binding' only when no other Forge product is left on the
 * site (Forge_Suite_Registry::neighbour_on_site, the rule every Forge
 * plugin applies). Both above the keep-data gate.
 *
 * Skip everything EXCEPT the credential options (langforge_license_data and its
 * legacy lf_license_data twin, deleted first and unconditionally) if:
 * - LANGFORGE_KEEP_DATA_ON_UNINSTALL constant is defined (set in wp-config.php
 * by ops folks who want to preserve translation data across reinstall).
 * - lf_keep_data_on_uninstall option is truthy (set via a future toggle in
 * Settings → Advanced — UI not shipped yet but the gate is wired).
 *
 * @package LangForge
 */

// WordPress sets this constant before including uninstall.php. If it's
// missing we're being included by something else — refuse to drop anything.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}


// 0. ALWAYS: credential material, whatever the operator's data preference.

// langforge_license_data holds the licence key and the encrypted per-site
// Worker token the Pro add-on's Connect flow writes. Keep-data is meant to preserve
// translations across a reinstall, not secrets: a token the removed plugin can
// no longer use still travels with every backup, export and staging clone.
// Same rule guard-forge/plugin/uninstall.php states for its TOTP table.

foreach (['langforge_license_data', 'lf_license_data'] as $langforge_credential) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_ established prefix
    delete_option($langforge_credential);
    delete_site_option($langforge_credential); // multisite: drop any network-stored copy
}


// Shared site state — the binding goes only when this was the last Forge product

// 'forge_account_binding' (the one Avakode account this site is bound to) and
// 'forge_license_last_pro_at' (the Pro-confirmation stamp every Forge plugin
// reads and re-sets) belong to the whole suite, not to Lang Forge. The stamp
// goes every time, as in Forge_Wporg_Disabled_Connect::disconnect_product: a neighbour that
// still holds a licence re-sets it on its next check, and one that does not
// must not inherit up to a day of grace from this one. The binding goes only
// when no other Forge product is left on the site, Free or add-on, active or
// not: Forge_Suite_Registry::neighbour_on_site answers that for every Forge
// plugin, from the line-up at the moment of deletion. Plugin classes are not
// loaded while this file runs, so the registry is loaded from this plugin's
// own folder unless a sibling already did. No registry, an older copy without
// the method (a sibling loaded it, so a neighbour is still here), no plugin
// API: the binding stays — the harmless answer. Above the keep-data gate: that
// preference is about this product's content, not the suite's state.
if (!class_exists('Forge_Suite_Registry') && is_readable(__DIR__ . '/includes/class-forge-suite-registry.php')) {
    require_once __DIR__ . '/includes/class-forge-suite-registry.php';
}
$langforge_alone = method_exists('Forge_Suite_Registry', 'neighbour_on_site') // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_ established prefix
    && false === Forge_Suite_Registry::neighbour_on_site('langforge');
delete_option('forge_license_last_pro_at');
if ($langforge_alone) {
    delete_option('forge_account_binding');
    // The suite's hourly telemetry flush (every package that ships Forge_Telemetry
    // schedules it) goes with the binding: only the last product clears it.
    wp_clear_scheduled_hook('forge_telemetry_flush');
}

// Above the opt-in gate on purpose: that preference is about keeping THIS
// product's content, and the helper only acts when no Forge product is left
// to own the rows — below the gate, a site that kept its data would keep two
// recurring cron events with no code behind them for good.

// Shared Forge queue — removed only when this was the last Forge product here

// The queue is the whole suite's, so the shared helper that owns it decides:
// it counts the Forge products still on this site and leaves everything —
// table, cron hooks, DB version — standing for the first neighbour it finds.
// A sibling may already have loaded an older copy of the class that predates
// the helper, and that is itself a neighbour still here.
if ( ! class_exists( 'Forge_Queue' ) ) {
    require_once __DIR__ . '/includes/class-forge-queue.php';
}
if ( method_exists( 'Forge_Queue', 'uninstall_shared_queue' ) ) {
    Forge_Queue::uninstall_shared_queue( 'langforge' );
}

// Honor opt-out: constant takes precedence (ops-friendly), then option.
// LF_KEEP_DATA_ON_UNINSTALL is the pre-1.0.16 constant name, still honored so
// sites that set it in wp-config.php before the prefix rename keep their data.
if (defined('LANGFORGE_KEEP_DATA_ON_UNINSTALL') && LANGFORGE_KEEP_DATA_ON_UNINSTALL) {
    return;
}
if (defined('LF_KEEP_DATA_ON_UNINSTALL') && LF_KEEP_DATA_ON_UNINSTALL) {
    return;
}
if (get_option('langforge_keep_data_on_uninstall')) {
    return;
}

global $wpdb;


// 1. DROP custom tables

$langforge_tables = [ // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_/lf_ is the established (short) plugin prefix; not auto-detected by Plugin Check
    $wpdb->prefix . 'langforge_translations',
    $wpdb->prefix . 'langforge_translation_memory',
    $wpdb->prefix . 'langforge_glossary',
    $wpdb->prefix . 'langforge_strings',
    $wpdb->prefix . 'langforge_analytics',
    // Legacy lf_ tables — defensive, in case uninstall runs on a site that was
    // never upgraded past the lf_ -> langforge_ rename migration.
    $wpdb->prefix . 'lf_translations',
    $wpdb->prefix . 'lf_translation_memory',
    $wpdb->prefix . 'lf_glossary',
    $wpdb->prefix . 'lf_strings',
    $wpdb->prefix . 'lf_analytics',
];

foreach ($langforge_tables as $langforge_table) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_/lf_ is the established (short) plugin prefix; not auto-detected by Plugin Check
    // Table identifier is built from $wpdb->prefix + a hard-coded literal —
    // safe to interpolate, no user input. Cannot use $wpdb->prepare for
    // identifiers anyway.
    $wpdb->query("DROP TABLE IF EXISTS `{$langforge_table}`"); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table name from $wpdb->prefix; custom plugin table; direct query intended.
}


// 2. Drop wp_options entries

// Only the unambiguous `langforge_` prefix (10 chars) is swept with a wildcard.
// The pre-1.0.16 short prefix `lf_` is intentionally NOT wildcard-swept — it is
// too short and would match unrelated options owned by other plugins (exactly
// the concern the WP.org review raised). On any site that ran the plugin after
// the prefix rename, LANGFORGE_Schema::migrate_lf_prefix has already renamed
// every `lf_` option to `langforge_`, so the wildcard sweep below covers them.
// The explicit legacy list afterwards is a defensive exact-match cleanup for
// the (rare) case where the migration never ran.

$langforge_option_names = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'langforge\\_%'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- own table from $wpdb->prefix; one-time/admin read; LANGFORGE_ prefix not auto-detected
foreach ($langforge_option_names as $langforge_option_name) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_ is the established plugin prefix; not auto-detected by Plugin Check
    delete_option($langforge_option_name);
    delete_site_option($langforge_option_name); // multisite: drop any network-stored copy
}

// Defensive exact-match cleanup of known pre-rename lf_ option names. Matched
// by exact name (never a bare `lf_%` wildcard) so a sibling plugin's lf_* option
// can never be removed by accident.
$langforge_legacy_options = [ // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_ established prefix
    'lf_default_language',
    'lf_active_languages',
    'lf_db_version',
    'lf_installed_at',
    'lf_translation_model',
    'lf_url_format',
    'lf_domain_map',
    'lf_hide_default_lang',
    'lf_email_notifications',
    'lf_license_data',
    'lf_keep_data_on_uninstall',
];
foreach ($langforge_legacy_options as $langforge_legacy_option) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_ established prefix
    delete_option($langforge_legacy_option);
    delete_site_option($langforge_legacy_option); // multisite: drop any network-stored copy
}

// Clean langforge_* transients (value + timeout rows). Legacy _transient_lf_*
// rows are renamed/dropped by the prefix migration and expire on their own, so
// they are not swept here — the bare `lf_` pattern is too broad to be safe.
$langforge_transient_rows = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_langforge\\_%' OR option_name LIKE '\\_transient\\_timeout\\_langforge\\_%'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- own table from $wpdb->prefix; one-time/admin read; LANGFORGE_ prefix not auto-detected
foreach ($langforge_transient_rows as $langforge_option_name) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_ is the established plugin prefix; not auto-detected by Plugin Check
    delete_option($langforge_option_name);
}


// 3. Drop postmeta keys

// Every LangForge postmeta key uses the unambiguous `_langforge_` prefix, so a
// single wildcard sweep cleans them ALL — the static keys (_langforge_language,
// _langforge_translation_group, _langforge_needs_update, _langforge_qa_result,
// _langforge_media_translations, _langforge_menu_item_language, …), the dynamic
// _langforge_caption_<lang> set, and the importer markers
// (_langforge_migrated_from_translatepress[_language]).
// Legacy `_lf_` keys are renamed to `_langforge_` by the prefix migration, so
// they are covered too. The prefix is long enough that this can never match a
// sibling plugin's meta (the concern the WP.org review raised for the bare `lf_`).

$wpdb->query("DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE '\\_langforge\\_%'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; one-time/admin read


// 4. Drop user_meta keys

// Currently only one: langforge_upgrade_notice_dismissed (stored per
// user; pre-rename it was lf_upgrade_notice_dismissed). Sweep the safe
// langforge_/_langforge_ prefixes; the bare `lf_` prefix is too broad to
// wildcard-sweep here.

$wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE 'langforge\\_%' OR meta_key LIKE '\\_langforge\\_%'"); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; one-time/admin read

// Defensive exact-match cleanup of the one known legacy lf_ user_meta key
// (removed for all users). No bare `lf_%` wildcard, so sibling plugins' lf_*
// user meta is never touched.
delete_metadata('user', 0, 'lf_upgrade_notice_dismissed', '', true); // $delete_all = true


// 5. Roles cleanup is intentionally NOT done here — `register_deactivation_hook`
// in langforge.php already calls LANGFORGE_Roles::remove_roles at deactivation time,
// which fires before uninstall. By the time we get here, custom roles have
// been removed. If the deactivation hook somehow didn't run, leaving stale
// `lf_translator` capability assignments on users is harmless (the role
// definition is gone; capabilities resolve to false).


// Flush cache so admin UI doesn't show stale data after Reinstall.
wp_cache_flush();
