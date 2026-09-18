<?php
/**
 * LangForge schema versioning.
 *
 * Plugin updates from Freemius / wp.org do NOT re-fire the activation hook,
 * so any new column / index / table added across versions has to be applied
 * in a separate code path that runs on every page load (cheaply gated by an
 * option flag). Pattern mirrors `RANKFORGE_Redirects::maybe_create_table`.
 *
 * Bump LANGFORGE_DB_VERSION in `langforge.php` when:
 * - any of the 5 lf_* tables gains/loses a column or index
 * - the migration logic itself changes shape
 *
 * `maybe_upgrade` is a no-op when the stored version matches LANGFORGE_DB_VERSION.
 *
 * @package LangForge
 * @since 1.0.1
 */

if (!defined('ABSPATH')) exit;

class LANGFORGE_Schema {

    const OPTION_KEY = 'langforge_db_version';

    /**
 * Hook for `plugins_loaded`. Cheap on the hot path: one option read,
 * one strcmp, return.
 */
    public static function maybe_upgrade() {
        $current = defined('LANGFORGE_DB_VERSION') ? LANGFORGE_DB_VERSION : '1.0.1';
        $stored  = (string) get_option(self::OPTION_KEY, '');

        if ($stored === $current) {
            return;
        }

        self::run_migrations();

        update_option(self::OPTION_KEY, $current, false);
    }

    /**
 * Idempotent migration runner. Each step is `CREATE TABLE`
 * + `dbDelta`, so repeated runs are safe — a cold install on activation
 * and a warm bump-from-update both end up with the same schema.
 *
 * Keep the calls in the order they are introduced; new versions append.
 */
    public static function run_migrations() {
        // v1.0.2 — lf_ -> langforge_ prefix rename. Move any pre-rename storage
        // (tables, options, post/user meta) onto the new prefix BEFORE the
        // CREATE-TABLE pass below, so dbDelta sees the renamed tables and stays
        // a no-op instead of creating empty duplicates. No-op on cold installs.
        self::migrate_lf_prefix();

        // v1.0.0 baseline Free schema — langforge_translations + langforge_strings
        // via LANGFORGE_Core::activate. The Pro-only tables
        // (langforge_translation_memory, langforge_glossary, langforge_analytics) are
        // created by langforge-pro on its own activation hook + its own
        // plugins_loaded schema check, so this method stays no-op on Free-only
        // sites for those tables.
        if (!class_exists('LANGFORGE_Core')) { require_once LANGFORGE_PLUGIN_DIR . 'includes/class-core.php'; }
        LANGFORGE_Core::activate();

        // Best-effort Pro table creation — only fires when Pro is also active
        // in the current process. On Free-only sites these class_exists checks
        // return false and the call is skipped.
        if (class_exists('LANGFORGE_Translation_Memory')) { LANGFORGE_Translation_Memory::create_table(); }
        if (class_exists('LANGFORGE_Glossary'))           { LANGFORGE_Glossary::create_table(); }
        if (class_exists('LANGFORGE_Analytics'))          { LANGFORGE_Analytics::create_table(); }

        // Future migrations: append here, gated by version comparison if the
        // migration is destructive or expensive.
    }

    /**
 * One-time, idempotent migration of all pre-rename `lf_` / `_lf_` / `wp_lf_`
 * storage to the `langforge_` prefix. Safe to run repeatedly: every step is
 * guarded so a second pass finds nothing to move. A no-op on cold installs
 * (no legacy `lf_` data exists yet).
 */
    public static function migrate_lf_prefix() {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- one-time move of the plugin's own pre-rename lf_ tables, options and meta; table names are $wpdb->prefix plus literals.

        // 1) Rename the custom tables. Guard against a racing dbDelta (free +
        // pro each run a schema check on plugins_loaded) having already
        // created an empty new-named table.
        $tables = [
            'lf_translations'       => 'langforge_translations',
            'lf_translation_memory' => 'langforge_translation_memory',
            'lf_glossary'           => 'langforge_glossary',
            'lf_strings'            => 'langforge_strings',
            'lf_analytics'          => 'langforge_analytics',
        ];
        foreach ($tables as $old => $new) {
            $old_t = $wpdb->prefix . $old;
            $new_t = $wpdb->prefix . $new;
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $old_t)) !== $old_t) {
                continue; // no legacy table — nothing to move
            }
            $new_present = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $new_t)) === $new_t;
            if (!$new_present) {
                $wpdb->query("RENAME TABLE `{$old_t}` TO `{$new_t}`"); // phpcs:ignore WordPress.DB
            } else {
                // New table already exists (likely an empty auto-create). Swap
                // only when it is empty and the legacy table holds data;
                // otherwise drop whichever is the empty leftover.
                $new_rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$new_t}`"); // phpcs:ignore WordPress.DB
                $old_rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$old_t}`"); // phpcs:ignore WordPress.DB
                if ($new_rows === 0 && $old_rows > 0) {
                    $wpdb->query("DROP TABLE `{$new_t}`"); // phpcs:ignore WordPress.DB
                    $wpdb->query("RENAME TABLE `{$old_t}` TO `{$new_t}`"); // phpcs:ignore WordPress.DB
                } elseif ($old_rows === 0) {
                    $wpdb->query("DROP TABLE `{$old_t}`"); // phpcs:ignore WordPress.DB
                }
                // else both hold data (shouldn't happen) — leave old for manual review.
            }
        }

        // 2) License option is special: the runtime store `lf_license_data` is
        // authoritative, but a stale `langforge_license_data` orphan may
        // already exist (old Connect glue). Merge lf_ over the orphan, drop lf_.
        $lf_lic = get_option('lf_license_data', null);
        if (is_array($lf_lic)) {
            $orphan = get_option('langforge_license_data', []);
            if (!is_array($orphan)) { $orphan = []; }
            update_option('langforge_license_data', array_merge($orphan, $lf_lic), false);
            delete_option('lf_license_data');
        }

        // 3) Rename every remaining `lf_` option to `langforge_`. Collision-safe:
        // if the target already exists, drop the stale source instead.
        $opt_rows = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'lf\\_%'"); // phpcs:ignore WordPress.DB
        foreach ($opt_rows as $old_name) {
            $new_name = 'langforge_' . substr($old_name, 3);
            $exists = $wpdb->get_var($wpdb->prepare("SELECT 1 FROM {$wpdb->options} WHERE option_name = %s", $new_name));
            if ($exists) {
                $wpdb->delete($wpdb->options, ['option_name' => $old_name]);
            } else {
                $wpdb->update($wpdb->options, ['option_name' => $new_name], ['option_name' => $old_name]);
            }
        }

        // 4) Stale lf_ transients — drop both value + timeout rows; they
        // regenerate under the new key names on demand.
        $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_lf\\_%' OR option_name LIKE '\\_transient\\_timeout\\_lf\\_%'"); // phpcs:ignore WordPress.DB

        // 5) Rename post meta (_lf_ -> _langforge_) and user meta (lf_ / _lf_).
        $wpdb->query("UPDATE {$wpdb->postmeta} SET meta_key = CONCAT('_langforge_', SUBSTRING(meta_key, 5)) WHERE meta_key LIKE '\\_lf\\_%'"); // phpcs:ignore WordPress.DB
        $wpdb->query("UPDATE {$wpdb->usermeta} SET meta_key = CONCAT('_langforge_', SUBSTRING(meta_key, 5)) WHERE meta_key LIKE '\\_lf\\_%'"); // phpcs:ignore WordPress.DB
        $wpdb->query("UPDATE {$wpdb->usermeta} SET meta_key = CONCAT('langforge_', SUBSTRING(meta_key, 4)) WHERE meta_key LIKE 'lf\\_%'"); // phpcs:ignore WordPress.DB

        // phpcs:enable

        // Renamed option_name / meta_key rows were written under the cache via
        // direct SQL, so drop the stale object cache to force a fresh read.
        wp_cache_flush();
    }
}
