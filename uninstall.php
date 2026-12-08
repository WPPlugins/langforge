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
 * - delete postmeta keys (_langforge_*) and the dynamic _langforge_caption_* and _langforge_alt_* sets.
 * - delete user_meta keys with the langforge_ / _langforge_ prefix (+ the one
 * known legacy lf_ key by exact match).
 *
 * - 'forge_license_last_pro_at' (the suite's Pro stamp) always; the suite's
 * 'forge_account_binding' only when no other Forge product is left on the
 * site (Forge_Suite_Registry::neighbour_on_site, the rule every Forge
 * plugin applies). Both above the delete-data gate.
 *
 * The content (translations, translation memory, glossary, strings, analytics,
 * every setting) goes ONLY when the operator asked for it: the "Delete LangForge
 * data on uninstall" checkbox on the Settings screen, stored as the
 * langforge_delete_data_on_uninstall option, off by default (decision Q125,
 * 2026-10-26: the same rule Guard, Flow, Velocity and Draft Forge follow). Until
 * then deleting the plugin wiped everything unless a developer had set a keep
 * flag by hand, which nothing in the interface mentioned, so removing the plugin
 * by accident took every translation with it.
 *
 * What goes whatever the checkbox says: the licence record (langforge_license_data
 * and its legacy lf_license_data twin, with the licence key and the encrypted
 * Worker token), the plugin's cron events, and the suite's shared state by the
 * last-Forge-product rule. Secrets are not content.
 *
 * The old keep-data switches are still honoured, now as a veto: when
 * LANGFORGE_KEEP_DATA_ON_UNINSTALL (or its pre-1.0.16 name LF_KEEP_DATA_ON_UNINSTALL)
 * is defined in wp-config.php, or the langforge_keep_data_on_uninstall option is
 * truthy, the content stays even if the checkbox is ticked. A developer who wrote
 * that down meant it.
 *
 * @package LangForge
 */

// WordPress sets this constant before including uninstall.php. If it's
// missing we're being included by something else — refuse to drop anything.
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}



// Who else is on the site — decided once, for the whole network

// The plugin files are the network's, the options and tables are each site's. Whether another Forge
// product is left is asked once, from the line-up at the moment of deletion
// (Forge_Suite_Registry::neighbour_on_site); everything below that touches a site's database then
// runs on every site of the network (Forge_Queue::for_each_site; a single call on a site without a
// network). Plugin classes are not loaded while this file runs, so the registry and the queue class
// are loaded from this plugin's own folder unless a sibling already did. No registry, an older copy
// without the method (a sibling loaded it, so a neighbour is still here), no plugin API, a registry
// that names nobody else: the answer is not false, and the suite's state stays, the harmless answer.
if (!class_exists('Forge_Suite_Registry') && is_readable(__DIR__ . '/includes/class-forge-suite-registry.php')) {
    require_once __DIR__ . '/includes/class-forge-suite-registry.php';
}
if (!class_exists('Forge_Queue') && is_readable(__DIR__ . '/includes/class-forge-queue.php')) {
    require_once __DIR__ . '/includes/class-forge-queue.php';
}
$langforge_alone = method_exists('Forge_Suite_Registry', 'neighbour_on_site') // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- LANGFORGE_ established prefix
    && false === Forge_Suite_Registry::neighbour_on_site('langforge');

$langforge_uninstall_site = function () use ($langforge_alone) {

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

// The AI retry layer's rows (Forge_AI_Retry, prefix 'lfa': one per unit of paid AI work, the locks, the kept plans, the
// sweep mark) and what its earlier version kept in transients: technical state of this plugin's requests, not the
// site's content, so they go with or without the opt-in (Q125 is about content), on every site. The prefix is Lang's
// alone (the core and the add-on share it); esc_like keeps `_` a literal, so no other product's rows match.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall: one prepared DELETE of this plugin's own rows by whole-word prefix through esc_like
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
    $wpdb->esc_like('_forge_ai_retry_lfa_') . '%',
    '_transient_' . $wpdb->esc_like('forge_ai_retry_lfa_') . '%',
    '_transient_timeout_' . $wpdb->esc_like('forge_ai_retry_lfa_') . '%'
));

// The tries counter of the queue's jobs (meta of a draft: `_langforge_ai_layer_tries`, and one per job after it): a count the
// layer's retry keeps, not the site's content, so it goes with or without the opt-in, on every site. Never the layer's own
// rows (`_forge_ai_retry_*`: the repeat key and the charge marks).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall: one prepared DELETE of this plugin's own tries counters by whole-word prefix through esc_like
$wpdb->query($wpdb->prepare(
    "DELETE FROM {$wpdb->postmeta} WHERE meta_key LIKE %s",
    $wpdb->esc_like('_langforge_ai_layer_tries') . '%'
));


// Cron events of this plugin, on every site of the network

// The machine-translation queue is one-shot events, one per draft, scheduled with the post ids as arguments.
// Deactivation clears them on the site it runs on only (a network deactivation, or a plugin
// deleted after the hooks were lost, leaves the rest), so uninstall.php takes them from each
// site itself. wp_unschedule_hook takes every event of a hook, with arguments or without.
foreach ([
    'langforge_cron_translate_post',
] as $langforge_hook) {
    wp_unschedule_hook($langforge_hook);
}


// Shared site state — the Pro stamp always, the rest only when this was the last Forge product

// 'forge_license_last_pro_at' (the Pro-confirmation stamp every Forge plugin reads and re-sets) goes
// every time: a neighbour that still holds a licence re-sets it on its next check, and one that
// does not must not inherit up to a day of grace from this one. Everything else the suite keeps on
// the site (the account binding, the Connect errors, the statistics options, the queue table and
// its events, the credits and updater caches) belongs to the whole suite and goes only with the last
// Forge product; while one is left, this product takes just its own entry in the Connect error
// list. The exact list, and the rule, are Forge_Queue::settle_site_on_uninstall's. Above the
// delete-data gate: that preference is about this product's content, not the suite's state. A
// sibling's older copy of the class has no such method: then only the stamp goes, and the queue is
// left to its own helper, as before.
if (method_exists('Forge_Queue', 'settle_site_on_uninstall')) {
    Forge_Queue::settle_site_on_uninstall('langforge', $langforge_alone);
} else {
    delete_option('forge_license_last_pro_at');
    if (method_exists('Forge_Queue', 'uninstall_shared_queue')) {
        Forge_Queue::uninstall_shared_queue('langforge');
    }
}

// Opt-IN (Q125): everything from here on is the operator's content, and it goes only when they ticked
// "Delete LangForge data on uninstall" on the Settings screen (off by default). Read straight from the
// option, so no plugin class has to load. A stored 0, an empty string or no row at all keeps the data.
if (!get_option('langforge_delete_data_on_uninstall')) {
    return;
}

// The keep switches that predate the checkbox stay as a veto, constant first (ops-friendly), then option.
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
// _langforge_media_translations, _langforge_menu_item_language, the paid parts of a
// translation the credits stopped (_langforge_partial, _langforge_partial_pieces,
// _langforge_partial_held: client data, so they go with the data, Q125), …), the dynamic
// _langforge_caption_<lang> and _langforge_alt_<lang> (the alt text of a language of an attachment) sets, and the importer markers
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

};

// Every site of the network (one call on a single site); a sibling's older Forge_Queue cannot walk
// the network, and then only the current site is settled, as before.
if (method_exists('Forge_Queue', 'for_each_site')) {
    Forge_Queue::for_each_site($langforge_uninstall_site);
} else {
    $langforge_uninstall_site(0);
}

// Network-wide, once: the updater's site transients, licence rows kept for the network and the
// suite's user meta (one table for all sites). Only the last Forge product removes them.
if (method_exists('Forge_Queue', 'settle_network_on_uninstall')) {
    Forge_Queue::settle_network_on_uninstall($langforge_alone);
}
