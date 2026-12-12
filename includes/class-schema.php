<?php
/**
 * LangForge schema versioning.
 *
 * Plugin updates from wp.org do NOT re-fire the activation hook,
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
 * Versions: 1.0.2 = lf_ -> langforge_ prefix rename; 1.0.3 = the migrations reach existing tables again (see
 * langforge.php); 1.0.4 = the key of wp_langforge_strings (string_domain, string_name) is compared byte for byte
 * (migrate_strings_key: dbDelta never compares collations, so an existing table needs its own ALTER).
 *
 * @package LangForge
 * @since 1.0.1
 */

if (!defined('ABSPATH')) exit;

class LANGFORGE_Schema {

    const OPTION_KEY = 'langforge_db_version';

    /**
 * What became of the change of the key of the strings table: ['status' => done|failed|skipped|no_table, 'tries', 'at',
 * 'error', 'version'] ('version' only for no_table: the schema version the answer was given under).
 */
    const STRINGS_KEY_STATE = 'langforge_strings_key_state';
    /** Held (a timestamp) while a request rebuilds the strings table. */
    const STRINGS_KEY_LOCK = 'langforge_strings_key_lock';
    /** A table with more rows than this is not rebuilt in the request of an administrator (a rebuild of that size is minutes, not seconds). */
    const STRINGS_KEY_MAX_ROWS = 500000;
    /** How many times a refused change is attempted in all. */
    const STRINGS_KEY_MAX_TRIES = 3;
    /** The least time between two attempts. */
    const STRINGS_KEY_RETRY_AFTER = 21600;
    /**
 * How long "there is no strings table" holds before the table is looked for again. The table is made by the activation
 * and by run_migrations (a new schema version), and a version change is looked at once, so a day is only the net under
 * a table that appears some other way (an import, a restored backup).
 */
    const STRINGS_KEY_NO_TABLE_RETRY_AFTER = 86400;
    /** How long a lock nobody let go of holds the table (a request that died). */
    const STRINGS_KEY_LOCK_TTL = 900;

    /** What became of the unique key (group, language) of the links table: ['status' => done|failed|no_table, 'at', 'error']. */
    const GROUP_LANGUAGE_STATE = 'langforge_group_language_key_state';
    /** Held (a timestamp) while a request sorts out the duplicates and adds the key. */
    const GROUP_LANGUAGE_LOCK = 'langforge_group_language_key_lock';
    /** The links the migration removed as duplicates (the newest 200): id, element, type, group, language. */
    const GROUP_LANGUAGE_LOG = 'langforge_group_language_dedupe_log';
    /** The least time between two attempts after a refusal. */
    const GROUP_LANGUAGE_RETRY_AFTER = 21600;

    /**
 * Hook for `plugins_loaded`. Cheap on the hot path: one option read,
 * one strcmp, return.
 */
    public static function maybe_upgrade() {
        $current = defined('LANGFORGE_DB_VERSION') ? LANGFORGE_DB_VERSION : '1.0.1';
        $stored  = (string) get_option(self::OPTION_KEY, '');

        if ($stored !== $current) {
            self::run_migrations();

            update_option(self::OPTION_KEY, $current, false);
        }

        // Rebuilding the strings table is a job for a page of the admin (see maybe_migrate_strings_key): the request
        // that finds the new version may be a visitor's, who must never wait for an ALTER. Nothing is added to the front.
        if (is_admin()) {
            add_action('admin_init', [__CLASS__, 'maybe_migrate_strings_key']);
            add_action('admin_init', [__CLASS__, 'maybe_migrate_group_language_key']);
        }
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

    // =========================================================================
    // The key of the strings table
    // =========================================================================

    /**
 * The column clause that makes the domain and the name of a string compare byte for byte, for the CREATE TABLE
 * of the strings table: " CHARACTER SET utf8mb4 COLLATE utf8mb4_bin" in the charset of the site (and the binary
 * collation of the family of the site's collation, see below), or '' when the server has no such collation (the
 * table is then made as before and the migration tries again later).
 *
 * @return string
 */
    public static function strings_key_charset_clause() {
        global $wpdb;
        $charset = strtolower((string) $wpdb->charset);
        // The family of the collation the site makes its tables in, as a migration takes it from the column: on MySQL 8
        // (utf8mb4_0900_ai_ci, NO PAD) the key is utf8mb4_0900_bin, so that a new table and a migrated one tell "a" from "a "
        // alike; utf8mb4_unicode_520_ci, utf8mb4_general_ci and the like give utf8mb4_bin.
        $collation = self::binary_collation_for($charset, strtolower((string) ($wpdb->collate ?? '')));
        return $collation === '' ? '' : " CHARACTER SET {$charset} COLLATE {$collation}";
    }

    /**
 * The binary collation of a charset that the server knows, in the family of a collation the column has: the
 * *_0900_* collations of MySQL 8 and the *_nopad_* ones of MariaDB do not ignore trailing spaces, utf8mb4_bin
 * does, so a column that kept "a" and "a " apart is moved to the binary collation of its own family, or the
 * change would make two rows one and the ALTER would stop on the unique key.
 *
 * @param string $charset The charset of the column ("utf8mb4").
 * @param string $family_of A collation of the column today ("utf8mb4_0900_ai_ci"), or '' for a new column.
 * @return string The collation ("utf8mb4_bin"), or '' when there is none.
 */
    private static function binary_collation_for($charset, $family_of) {
        global $wpdb;
        // The name goes into a statement: only a plain word does.
        if (!preg_match('/^[a-z0-9]+$/', $charset)) {
            return '';
        }
        $family = '';
        if (strpos($family_of, '_0900_') !== false) {
            $family = '0900_';
        } elseif (strpos($family_of, '_nopad_') !== false) {
            $family = 'nopad_';
        }
        $names = [$charset . '_' . $family . 'bin'];
        if ($charset === 'utf8') {
            // MySQL 8 lists the collations of utf8 as utf8mb3_*.
            $names[] = 'utf8mb3_' . $family . 'bin';
        }
        foreach ($names as $name) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- a question to the server about its own collations.
            if ((string) $wpdb->get_var($wpdb->prepare('SHOW COLLATION WHERE Collation = %s', $name)) === $name) {
                return $name;
            }
        }
        return '';
    }

    /** The schema version that runs now (the one maybe_upgrade compares with the stored one). */
    private static function schema_version() {
        return defined('LANGFORGE_DB_VERSION') ? (string) LANGFORGE_DB_VERSION : '1.0.1';
    }

    /**
 * `admin_init`: make the key of the strings table binary on a page of the admin, once.
 *
 * Never on the request of a visitor (the front of the site, admin-ajax.php that visitors reach, cron), and only
 * for a person who manages the site. Once it is done (or given up on) this is one option read, and the
 * option is autoloaded. A refused change is tried again after a few hours, three times in all.
 */
    public static function maybe_migrate_strings_key() {
        if (!is_admin() || wp_doing_ajax() || wp_doing_cron() || !current_user_can('manage_options')) {
            return;
        }
        $state = get_option(self::STRINGS_KEY_STATE, []);
        if (is_array($state)) {
            $status = isset($state['status']) ? (string) $state['status'] : '';
            if ($status === 'done' || $status === 'skipped') {
                return;
            }
            if ($status === 'failed') {
                if ((int) ($state['tries'] ?? 0) >= self::STRINGS_KEY_MAX_TRIES) {
                    return;
                }
                if (time() < (int) ($state['at'] ?? 0) + self::STRINGS_KEY_RETRY_AFTER) {
                    return;
                }
            }
            // No table: asked at most once a day, and at once when the schema version is not the one the answer was given
            // under (that is when the migrations make the table). Not a question to the server on every page of the admin.
            if ($status === 'no_table'
                && (string) ($state['version'] ?? '') === self::schema_version()
                && time() < (int) ($state['at'] ?? 0) + self::STRINGS_KEY_NO_TABLE_RETRY_AFTER) {
                return;
            }
        }
        self::migrate_strings_key();
    }

    /**
 * Make the domain and the name of the strings table compare byte for byte, on a table made before.
 *
 * dbDelta compares types, defaults and indexes, never collations, so the CREATE TABLE of a new version does not
 * reach an existing table; this is the one ALTER that does. Under the old key (utf8mb4_unicode_ci and its
 * relatives) "Size" and "size", "Résumé" and "Resume" were one key. A binary collation of the same charset
 * (and family: see binary_collation_for) can only make rows more different, never equal, so the unique key
 * holds and no row is lost; the ALTER is one statement, atomic, and changes nothing when the server refuses.
 * The language column and the text are left alone.
 *
 * What it does not do: it does not run on a request of a visitor (see maybe_migrate_strings_key), nor on a table
 * of more than STRINGS_KEY_MAX_ROWS rows (unless $ignore_row_limit, which is what `wp langforge strings-key --yes`
 * passes: a command may take as long as the ALTER takes, a page of the admin may not), nor while another request
 * holds the lock. A failure leaves the table as it was and the site working as before.
 *
 * @param bool $ignore_row_limit True from the command line: the table is rebuilt however many rows it has.
 * @return string 'migrated', 'already' (the key was binary), 'skipped' (too big), 'busy' (another request is
 * at it), 'failed' or 'no_table' (the activation makes it, with the new statement; the answer is kept
 * with its time and the schema version, see maybe_migrate_strings_key).
 */
    public static function migrate_strings_key($ignore_row_limit = false) {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_strings';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- one change of the plugin's own table; the name is $wpdb->prefix plus a literal, the clauses are built from the server's own answers (SHOW FULL COLUMNS, SHOW COLLATION: a plain word and a type that matched a pattern) and the one default value goes through prepare.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            update_option(self::STRINGS_KEY_STATE, ['status' => 'no_table', 'at' => time(), 'version' => self::schema_version()], true);
            return 'no_table';
        }

        $columns = self::strings_key_columns($table);
        if ($columns === null) {
            return self::strings_key_failed('The columns of the strings table could not be read.');
        }
        $changes = self::strings_key_changes($columns);
        if (is_string($changes)) {
            return self::strings_key_failed($changes);
        }
        if (!$changes) {
            update_option(self::STRINGS_KEY_STATE, ['status' => 'done', 'at' => time()], true);
            return 'already';
        }

        if (!$ignore_row_limit && (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`") > self::STRINGS_KEY_MAX_ROWS) {
            update_option(self::STRINGS_KEY_STATE, ['status' => 'skipped', 'at' => time(), 'error' => 'The table is too big to be rebuilt in a request.'], true);
            return 'skipped';
        }

        if (!self::take_strings_key_lock()) {
            return 'busy';
        }
        try {
            $suppressed = $wpdb->suppress_errors(true);
            $result = $wpdb->query("ALTER TABLE `{$table}` " . implode(', ', $changes));
            $error = (string) $wpdb->last_error;
            $wpdb->suppress_errors($suppressed);
            if ($result === false) {
                return self::strings_key_failed($error !== '' ? $error : 'The server refused the change.');
            }
            // Look again: a server that said yes and kept the old collation is not "done".
            $after = self::strings_key_columns($table);
            if ($after === null || self::strings_key_changes($after) !== []) {
                return self::strings_key_failed('The collation of the key did not change.');
            }
        } finally {
            delete_option(self::STRINGS_KEY_LOCK);
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        update_option(self::STRINGS_KEY_STATE, ['status' => 'done', 'at' => time()], true);
        return 'migrated';
    }

    /**
 * What the key of the strings table is now, for `wp langforge strings-key`: whether the table is there, how many
 * rows it has, whether the key compares byte for byte (null when the columns cannot be read or are not the varchar
 * the change is made for), and the answer a page of the admin left (see maybe_migrate_strings_key).
 *
 * @return array{table:bool,rows:int,binary:?bool,state:array}
 */
    public static function strings_key_overview() {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_strings';
        $state = get_option(self::STRINGS_KEY_STATE, []);
        $state = is_array($state) ? $state : [];

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- reads of the plugin's own table; the name is $wpdb->prefix plus a literal.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            return ['table' => false, 'rows' => 0, 'binary' => null, 'state' => $state];
        }
        $columns = self::strings_key_columns($table);
        $changes = $columns === null ? null : self::strings_key_changes($columns);
        $rows = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
        // phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        return ['table' => true, 'rows' => $rows, 'binary' => is_array($changes) ? $changes === [] : null, 'state' => $state];
    }

    /**
 * Whether the server compares the names of the strings byte for byte: the column is in a *_bin collation. The Strings screen
 * reads by the name through the index when it does, and tells the names apart by their bytes in the statements when it does not
 * (a table above STRINGS_KEY_MAX_ROWS rows that the migration skipped, or failed on, still has the key of the collation of the
 * site: "Size" and "size" are one key there). What the column is, not what became of the migration: a table can be restored
 * from another site, or changed by hand.
 *
 * @return bool|null True: binary; false: not; null: the columns could not be read (read as "not" by whoever has to decide).
 */
    public static function strings_name_is_binary() {
        global $wpdb;
        $columns = self::strings_key_columns($wpdb->prefix . 'langforge_strings');
        if ($columns === null) {
            return null;
        }
        $collation = isset($columns['string_name']->Collation) ? strtolower((string) $columns['string_name']->Collation) : '';
        if ($collation === '') {
            return null;
        }
        return substr($collation, -4) === '_bin';
    }

    /**
 * The columns of the key as the server has them now.
 *
 * @return array<string,object>|null Field => row of SHOW FULL COLUMNS, null when the table cannot be read.
 */
    private static function strings_key_columns($table) {
        global $wpdb;
        $rows = $wpdb->get_results("SHOW FULL COLUMNS FROM `{$table}`"); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the plugin's own table: $wpdb->prefix plus a literal.
        if (!is_array($rows)) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_object($row) && isset($row->Field) && in_array($row->Field, ['string_domain', 'string_name'], true)) {
                $out[$row->Field] = $row;
            }
        }
        return count($out) === 2 ? $out : null;
    }

    /**
 * The MODIFY clauses that make the key binary, from the columns as they are.
 *
 * @param array<string,object> $columns
 * @return string|string The clauses ( when the key is binary already), or a sentence saying why it cannot be done.
 */
    private static function strings_key_changes(array $columns) {
        global $wpdb;
        $changes = [];
        foreach (['string_domain', 'string_name'] as $field) {
            $column = $columns[$field];
            $collation = strtolower((string) $column->Collation);
            if ($collation === '') {
                return "The column {$field} is not a text column.";
            }
            if (substr($collation, -4) === '_bin') {
                continue;
            }
            $type = strtolower((string) $column->Type);
            if (!preg_match('/^varchar\(\d{1,4}\)$/', $type)) {
                return "The column {$field} is {$type}, not the varchar this change is made for.";
            }
            $charset = (string) strtok($collation, '_');
            $binary = self::binary_collation_for($charset, $collation);
            if ($binary === '') {
                return "The server has no binary collation for {$charset}.";
            }
            $clause = "MODIFY `{$field}` {$type} CHARACTER SET {$charset} COLLATE {$binary} " . (strtoupper((string) $column->Null) === 'YES' ? 'NULL' : 'NOT NULL');
            if ($column->Default !== null) {
                $clause .= ' DEFAULT ' . $wpdb->prepare('%s', (string) $column->Default);
            }
            $changes[] = $clause;
        }
        return $changes;
    }

    private static function strings_key_failed($message) {
        $state = get_option(self::STRINGS_KEY_STATE, []);
        $tries = is_array($state) ? (int) ($state['tries'] ?? 0) : 0;
        update_option(self::STRINGS_KEY_STATE, [
            'status' => 'failed',
            'tries'  => $tries + 1,
            'at'     => time(),
            'error'  => function_exists('mb_substr') ? mb_substr((string) $message, 0, 200) : substr((string) $message, 0, 200),
        ], true);
        return 'failed';
    }

    /**
 * `admin_init`: put the unique key (translation_group, language_code) on the links table, once. A page of the admin
 * for a person who manages the site, never a visitor, an AJAX call or cron. After 'done' it is one option read.
 */
    public static function maybe_migrate_group_language_key() {
        if (!is_admin() || wp_doing_ajax() || wp_doing_cron() || !current_user_can('manage_options')) {
            return;
        }
        $state = get_option(self::GROUP_LANGUAGE_STATE, []);
        if (is_array($state) && isset($state['status'])) {
            if ($state['status'] === 'done') {
                return;
            }
            if (time() < (int) ($state['at'] ?? 0) + self::GROUP_LANGUAGE_RETRY_AFTER) {
                return;
            }
        }
        self::migrate_group_language_key();
    }

    /**
 * One translation per language in a group: first the links that break that are sorted out (the oldest link of a
 * group and language that still points to a live record stays, the others are removed and written to the log GROUP_LANGUAGE_LOG), then the unique key
 * is added. One request at a time (lock). A refusal leaves the table as it was; the site works as before.
 *
 * @return string 'done', 'locked' (another request is at it), 'failed' or 'no_table'.
 */
    public static function migrate_group_language_key() {
        global $wpdb;
        $table = $wpdb->prefix . 'langforge_translations';

        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- one change of the plugin's own table; the name is $wpdb->prefix plus a literal.
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) !== $table) {
            update_option(self::GROUP_LANGUAGE_STATE, ['status' => 'no_table', 'at' => time()], true);
            return 'no_table';
        }
        $indexes = (array) $wpdb->get_results("SHOW INDEX FROM `{$table}` WHERE Key_name = 'group_language'");
        if ($indexes) {
            update_option(self::GROUP_LANGUAGE_STATE, ['status' => 'done', 'at' => time()], true);
            return 'done';
        }
        if (!self::take_group_language_lock()) {
            return 'locked';
        }
        try {
            // Every row of a (group, language) pair that has more than one, oldest first.
            $rows = (array) $wpdb->get_results(
                "SELECT t.id, t.element_id, t.element_type, t.translation_group, t.language_code FROM `{$table}` t
                  JOIN (SELECT translation_group, language_code FROM `{$table}` GROUP BY translation_group, language_code HAVING COUNT(*) > 1) d
                    ON d.translation_group = t.translation_group AND d.language_code = t.language_code
                  ORDER BY t.id ASC"
            );
            // Which of these rows still point to something: a record gone from the posts (or terms) table of this blog has
            // no say, and neither has one in the trash while a live one is there. (A table of a network site has its own
            // prefix: $wpdb->posts and $wpdb->term_taxonomy are those of the current blog.)
            $state_of = self::group_language_row_states($rows);
            $by_pair  = [];
            foreach ($rows as $row) {
                $by_pair[$row->translation_group . '|' . $row->language_code][] = $row;
            }
            $log = (array) get_option(self::GROUP_LANGUAGE_LOG, []);
            foreach ($by_pair as $pair_rows) {
                $keep = null;
                foreach (['alive', 'trash'] as $wanted) {
                    foreach ($pair_rows as $row) { // oldest first
                        if ($state_of[(int) $row->id] === $wanted) {
                            $keep = (int) $row->id;
                            break 2;
                        }
                    }
                }
                foreach ($pair_rows as $row) {
                    if ((int) $row->id === $keep) {
                        continue;
                    }
                    if ($wpdb->delete($table, ['id' => (int) $row->id])) {
                        $log[] = [
                            'id' => (int) $row->id, 'element_id' => (int) $row->element_id, 'element_type' => (string) $row->element_type,
                            'group' => (int) $row->translation_group, 'language' => (string) $row->language_code, 'at' => time(),
                            'why' => $state_of[(int) $row->id] === 'gone' ? 'record gone' : ($state_of[(int) $row->id] === 'trash' ? 'record in the trash' : 'older duplicate'),
                        ];
                    }
                }
            }
            // The whole log, never cut: it is the way back for a person who looks for a link that is gone. Not autoloaded.
            update_option(self::GROUP_LANGUAGE_LOG, $log, false);

            $suppressed = $wpdb->suppress_errors(true);
            $result = $wpdb->query("ALTER TABLE `{$table}` ADD UNIQUE KEY group_language (translation_group, language_code)");
            $error  = (string) $wpdb->last_error;
            $wpdb->suppress_errors($suppressed);
            if ($result === false) {
                update_option(self::GROUP_LANGUAGE_STATE, ['status' => 'failed', 'at' => time(), 'error' => $error !== '' ? $error : 'The server refused the change.'], true);
                return 'failed';
            }
        } finally {
            delete_option(self::GROUP_LANGUAGE_LOCK);
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter

        update_option(self::GROUP_LANGUAGE_STATE, ['status' => 'done', 'at' => time()], true);
        return 'done';
    }

    /**
 * 'alive', 'trash' or 'gone' for each row (by id): a post that exists and is not in the trash, a post in the trash, or
 * no record at all (for a term: no row of its taxonomy in term_taxonomy).
 *
 * @param array $rows Rows of the links table (id, element_id, element_type).
 * @return array<int,string>
 */
    private static function group_language_row_states(array $rows) {
        global $wpdb;
        $post_ids = [];
        $term_ids = [];
        foreach ($rows as $row) {
            if (strpos((string) $row->element_type, 'tax_') === 0) {
                $term_ids[(int) $row->element_id] = true;
            } else {
                $post_ids[(int) $row->element_id] = true;
            }
        }
        $posts = [];
        $terms = [];
        // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- integers only; the table names are those of the blog.
        foreach (array_chunk(array_keys($post_ids), 500) as $chunk) {
            foreach ((array) $wpdb->get_results("SELECT ID, post_status FROM `{$wpdb->posts}` WHERE ID IN (" . implode(',', array_map('intval', $chunk)) . ')') as $r) {
                $posts[(int) $r->ID] = (string) $r->post_status;
            }
        }
        foreach (array_chunk(array_keys($term_ids), 500) as $chunk) {
            foreach ((array) $wpdb->get_results("SELECT term_id, taxonomy FROM `{$wpdb->term_taxonomy}` WHERE term_id IN (" . implode(',', array_map('intval', $chunk)) . ')') as $r) {
                $terms[(int) $r->term_id][(string) $r->taxonomy] = true;
            }
        }
        // phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
        $state = [];
        foreach ($rows as $row) {
            $id = (int) $row->element_id;
            if (strpos((string) $row->element_type, 'tax_') === 0) {
                $state[(int) $row->id] = isset($terms[$id][substr((string) $row->element_type, 4)]) ? 'alive' : 'gone';
            } elseif (!isset($posts[$id])) {
                $state[(int) $row->id] = 'gone';
            } else {
                $state[(int) $row->id] = $posts[$id] === 'trash' ? 'trash' : 'alive';
            }
        }
        return $state;
    }

    private static function take_group_language_lock() {
        if (add_option(self::GROUP_LANGUAGE_LOCK, time(), '', 'no')) {
            return true;
        }
        $since = (int) get_option(self::GROUP_LANGUAGE_LOCK, 0);
        if ($since > 0 && time() - $since < self::STRINGS_KEY_LOCK_TTL) {
            return false;
        }
        update_option(self::GROUP_LANGUAGE_LOCK, time(), false);
        return true;
    }

    /** One request at a time rebuilds the table; a lock nobody let go of (the request died) is taken over after a while. */
    private static function take_strings_key_lock() {
        if (add_option(self::STRINGS_KEY_LOCK, time(), '', 'no')) {
            return true;
        }
        $since = (int) get_option(self::STRINGS_KEY_LOCK, 0);
        if ($since > 0 && time() - $since < self::STRINGS_KEY_LOCK_TTL) {
            return false;
        }
        update_option(self::STRINGS_KEY_LOCK, time(), false);
        return true;
    }
}
