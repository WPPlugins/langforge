<?php
/**
 * WP-CLI Commands for LangForge
 *
 * @package LangForge
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if (!defined('WP_CLI') || !WP_CLI) {
    return;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- LANGFORGE_ is the established plugin class prefix
class LANGFORGE_CLI extends WP_CLI_Command {

    /**
 * The language code as the site stores it, or an error that names the languages the site has.
 *
 * Same gate as the REST routes and the metabox (LANGFORGE_Post_Translation::require_language_available):
 * the code, cleaned, must be one of the active languages. A command that skipped it left a post in a language
 * the site does not have, or made a draft in it.
 *
 * @param mixed $language Language code as typed.
 * @return string The cleaned code.
 */
    private static function require_site_language($language) {
        $language = sanitize_text_field((string) $language);
        if (!LANGFORGE_Post_Translation::instance()->is_language_available($language)) {
            $active = array_keys((array) LANGFORGE_Core::instance()->get_active_languages());
            WP_CLI::error(sprintf(
                "Language '%s' is not active on this site. Active languages: %s.",
                $language,
                $active ? implode(', ', $active) : '(none)'
            ));
        }
        return $language;
    }

    /**
 * Show translation status overview.
 *
 * ## EXAMPLES
 * wp langforge status
 *
 * @subcommand status
 */
    public function status($args, $assoc_args) {
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $default_lang = LANGFORGE_Core::instance()->get_default_language();
        $translatable = LANGFORGE_Core::get_translatable_post_types();

        global $wpdb;

        $rows = [];
        foreach ($languages as $code => $lang) {
            $count = $wpdb->get_var($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- own table from $wpdb->prefix; one-time/admin read
                "SELECT COUNT(DISTINCT p.ID) FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                WHERE p.post_status = 'publish' AND pm.meta_key = '_langforge_language' AND pm.meta_value = %s",
                $code
            ));

            $rows[] = [
                'Code' => $code,
                'Language' => $lang['native_name'],
                'Posts' => (int) $count,
                'Default' => $code === $default_lang ? 'Yes' : '',
            ];
        }

        WP_CLI\Utils\format_items('table', $rows, ['Code', 'Language', 'Posts', 'Default']);
    }

    /**
 * List active languages.
 *
 * ## EXAMPLES
 * wp langforge languages
 *
 * @subcommand languages
 */
    public function languages($args, $assoc_args) {
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $default = LANGFORGE_Core::instance()->get_default_language();

        $rows = [];
        foreach ($languages as $code => $lang) {
            $rows[] = [
                'Code' => $code,
                'Name' => $lang['name'],
                'Native' => $lang['native_name'],
                'Locale' => $lang['locale'],
                'Default' => $code === $default ? '*' : '',
            ];
        }

        WP_CLI\Utils\format_items('table', $rows, ['Code', 'Name', 'Native', 'Locale', 'Default']);
    }

    /**
 * Create a translation for a post.
 *
 * ## OPTIONS
 * <post_id>
 * : Source post ID.
 *
 * <language>
 * : Target language code.
 *
 * ## EXAMPLES
 * wp langforge translate 42 en
 *
 * @subcommand translate
 */
    public function translate($args, $assoc_args) {
        list($post_id, $language) = $args;
        $post_id = (int) $post_id;

        $post = get_post($post_id);
        if (!$post) {
            WP_CLI::error("Post $post_id not found.");
        }

        // The REST route and the metabox refuse a language the site does not have; the command asks the same.
        $language = self::require_site_language($language);

        $existing = LANGFORGE_Post_Translation::instance()->get_translation($post_id, $language);
        if ($existing) {
            WP_CLI::warning("Translation already exists: post #$existing");
            return;
        }

        $new_id = wp_insert_post([
            'post_title' => $post->post_title,
            'post_content' => $post->post_content,
            'post_excerpt' => $post->post_excerpt,
            'post_status' => 'draft',
            'post_type' => $post->post_type,
            'post_name' => $post->post_name,
        ]);

        if (is_wp_error($new_id)) {
            WP_CLI::error($new_id->get_error_message());
        }

        LANGFORGE_Post_Translation::instance()->set_post_language($new_id, $language);
        LANGFORGE_Post_Translation::instance()->link_translations($post_id, $new_id);

        // v9: synchronous LearnDash relationship-meta write.
        // The mapper lives in langforge-pro; on Free-only sites this is a no-op
        // (LearnDash integration is a Pro feature).
        if (class_exists('LANGFORGE_LearnDash_Mapper') && LANGFORGE_LearnDash_Mapper::is_learndash_active()) {
            LANGFORGE_LearnDash_Mapper::apply($post_id, $new_id, $language);
        }

        do_action('langforge_translation_created', $post_id, $new_id, $language); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional ACF/WPML/core compatibility

        WP_CLI::success("Created translation #$new_id ($language) for post #$post_id.");
    }

    /**
 * Set language for a post.
 *
 * ## OPTIONS
 * <post_id>
 * : Post ID.
 *
 * <language>
 * : Language code.
 *
 * ## EXAMPLES
 * wp langforge set-language 42 ru
 *
 * @subcommand set-language
 */
    public function set_language($args, $assoc_args) {
        list($post_id, $language) = $args;

        if (!get_post($post_id)) {
            WP_CLI::error("Post $post_id not found.");
        }

        $language = self::require_site_language($language);

        LANGFORGE_Post_Translation::instance()->set_post_language((int) $post_id, $language);
        WP_CLI::success("Set language '$language' for post #$post_id.");
    }

    /**
 * Link two posts as translations of each other.
 *
 * ## OPTIONS
 * <post_id_1>
 * <post_id_2>
 *
 * ## EXAMPLES
 * wp langforge link 42 99
 *
 * @subcommand link
 */
    public function link($args, $assoc_args) {
        list($id1, $id2) = $args;
        $id1 = (int) $id1;
        $id2 = (int) $id2;

        // A row for a post that is not there is an orphan in the translations table: both posts are looked up
        // first, as translate and set-language do, and nothing is written for a missing one.
        foreach ([$id1, $id2] as $id) {
            if ($id <= 0 || !get_post($id)) {
                WP_CLI::error("Post $id not found.");
            }
        }

        LANGFORGE_Post_Translation::instance()->link_translations($id1, $id2);
        WP_CLI::success("Linked posts #$id1 and #$id2 as translations.");
    }

    /**
 * Unlink a translation.
 *
 * ## OPTIONS
 * <post_id>
 * <language>
 *
 * ## EXAMPLES
 * wp langforge unlink 42 en
 *
 * @subcommand unlink
 */
    public function unlink($args, $assoc_args) {
        list($post_id, $language) = $args;
        $post_id = (int) $post_id;

        // As link does: a post that is not there is an error, not a "Success" for nothing.
        if ($post_id <= 0 || !get_post($post_id)) {
            WP_CLI::error("Post $post_id not found.");
        }

        LANGFORGE_Post_Translation::instance()->unlink_translation($post_id, $language);
        WP_CLI::success("Unlinked $language translation from post #$post_id.");
    }

    /**
 * Populate Translation Memory from existing translations.
 *
 * ## EXAMPLES
 * wp langforge tm-populate
 *
 * @subcommand tm-populate
 */
    public function tm_populate($args, $assoc_args) {
        if (!class_exists('LANGFORGE_Translation_Memory')) {
            WP_CLI::error('Translation Memory requires the Lang Forge Pro add-on.');
        }
        WP_CLI::log('Populating Translation Memory from existing translations...');
        $count = LANGFORGE_Translation_Memory::instance()->bulk_populate();
        WP_CLI::success("Added $count segments to Translation Memory.");
    }

    /**
 * Export translations.
 *
 * ## OPTIONS
 * --lang=<language>
 * : Target language code (letters, digits, "-" and "_" only, for example
 * de or pt-BR). It has to be an active language of the site.
 *
 * [--format=<format>]
 * : Export format (xliff or csv). Default: xliff.
 *
 * [--output=<file>]
 * : Output file NAME. The export is always written inside the
 * wp-content/uploads/langforge/ folder; any directory component is
 * ignored. The name must end in an extension of the chosen format
 * (.csv for csv; .xliff or .xlf for xliff). Defaults to
 * langforge-export-<source>-<target>.<ext>.
 *
 * ## EXAMPLES
 * wp langforge export --lang=en --format=xliff --output=export.xliff
 *
 * @subcommand export
 */
    public function export($args, $assoc_args) {
        $target = $assoc_args['lang'] ?? '';
        $format = $assoc_args['format'] ?? 'xliff';
        $output = $assoc_args['output'] ?? '';
        $source = LANGFORGE_Core::instance()->get_default_language();

        if (!$target) {
            WP_CLI::error('--lang is required.');
        }

        // The code becomes part of the generated file name, so it is checked
        // before the exporter is asked for anything and before any name is built.
        // "../../x" or "x.php" would otherwise steer the file out of its folder
        // or give it a script extension.
        if (!is_string($target) || !preg_match('/^[A-Za-z0-9_-]+$/D', $target)) {
            WP_CLI::error(sprintf(
                'Unsupported --lang value "%s": use letters, digits, "-" and "_" only (for example de or pt-BR).',
                is_string($target) ? $target : ''
            ));
        }

        // A language the site does not have gets the same refusal as set-language: the code is an active language
        // of the site (the one gate of the REST route and the metabox), and the error names the languages it has.
        $target = self::require_site_language($target);

        if (!class_exists('LANGFORGE_Import_Export')) {
            WP_CLI::error('Import / Export requires the Lang Forge Pro add-on.');
        }
        $exporter = LANGFORGE_Import_Export::instance();

        // The format decides which file extensions --output may carry.
        if ($format === 'csv') {
            $ext = 'csv';
            $allowed_ext = ['csv'];
        } else {
            $ext = 'xliff';
            $allowed_ext = ['xliff', 'xlf'];
        }

        $default_name = "langforge-export-{$source}-{$target}.{$ext}";

        // Refuse a bad --output (or a generated name that breaks the same rule)
        // before any query or write.
        $filename = self::export_file_name($output, $default_name, $allowed_ext);

        if ($format === 'csv') {
            $content = $exporter->export_csv($source, $target);
        } else {
            $content = $exporter->export_xliff($source, $target);
        }

        // WP.org compliance: the plugin must never write into its own folder
        // (wiped on upgrade, publicly served) and must not default to a bare
        // relative path that lands in the shell's current working directory. The
        // export is therefore ALWAYS written into a plugin-slug folder inside
        // wp_upload_dir. The file name is built by export_file_name: from
        // --output with any directory component (absolute, relative, or with ../
        // traversal) stripped via basename and sanitized, or from the checked
        // language codes. Either way it must match one pattern (letters, digits,
        // "-" and "_", one dot, an export extension), so the write can never
        // escape the uploads folder regardless of the operator's input or
        // current directory.
        $upload = wp_upload_dir();
        if (!empty($upload['error'])) {
            WP_CLI::error('Uploads directory is not available: ' . $upload['error']);
        }
        $export_dir = trailingslashit($upload['basedir']) . 'langforge';
        if (!wp_mkdir_p($export_dir)) {
            WP_CLI::error("Could not create export directory: $export_dir");
        }
        // Harden the folder against directory listing / accidental exposure.
        if (!file_exists($export_dir . '/index.html')) {
            file_put_contents($export_dir . '/index.html', ''); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP-CLI context; wporg-advisory-ok: hardening stub written only inside wp_upload_dir plus the langforge folder
        }
        if (!file_exists($export_dir . '/.htaccess')) {
            file_put_contents($export_dir . '/.htaccess', "Options -Indexes\n"); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP-CLI context; wporg-advisory-ok: hardening stub written only inside wp_upload_dir plus the langforge folder
        }

        $destination = trailingslashit($export_dir) . $filename;

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- wporg-advisory-ok: WP-CLI export written only inside wp_upload_dir plus the langforge folder; the file name, whether from --output or built from the language codes, always passes export_file_name: letters, digits, "-" and "_", exactly one dot, an export extension (csv, xliff, xlf)
        if (false === file_put_contents($destination, $content)) {
            WP_CLI::error("Could not write export to: $destination");
        }
        WP_CLI::success("Exported to $destination");
    }

    /**
 * Give the name of the export file inside the uploads folder.
 *
 * The name comes from --output, or from the generated default when --output
 * is blank or path-only. From --output any path component is discarded and
 * only sane filename characters are kept. The result, whichever way it was
 * made, must be letters, digits, "-" and "_" followed by exactly one dot and
 * one of the extensions of the chosen format, so the command can never
 * replace the folder's .htaccess or leave a script in it. The generated
 * default is built from the language codes and goes through the same
 * pattern, so the one check below guards both. A second dot is refused
 * because Apache (mod_mime AddHandler) runs a file as PHP when any
 * dot-separated part of its name is .php, whatever the last extension is:
 * "a.php.csv" would pass an extension check alone.
 *
 * @param string $output Raw --output value.
 * @param string $default_name Generated name used when --output is blank.
 * @param string $allowed_ext Extensions the format may use, lower case, without a dot.
 * @return string File name, no directory part.
 */
    private static function export_file_name($output, $default_name, array $allowed_ext) {
        $candidate = '';
        if ($output !== '') {
            $candidate = preg_replace('/[^A-Za-z0-9._-]/', '', basename($output));
            if ($candidate === '.' || $candidate === '..') {
                $candidate = '';
            }
        }
        $generated = ($candidate === '');
        if ($generated) {
            $candidate = $default_name;
        }

        $pattern = '/^[A-Za-z0-9_-]+\.(?:' . implode('|', $allowed_ext) . ')$/iD';
        if (!preg_match($pattern, $candidate)) {
            $shown = [];
            foreach ($allowed_ext as $allowed) {
                $shown[] = '.' . $allowed;
            }
            WP_CLI::error(sprintf(
                'Unsupported %s name "%s": use letters, digits, "-" and "_" with one extension (%s).',
                $generated ? 'generated export file' : '--output',
                $generated ? $candidate : $output,
                implode(' or ', $shown)
            ));
        }

        return $candidate;
    }

    /**
 * Import translations from file.
 *
 * ## OPTIONS
 * <file>
 * : Path to XLIFF or CSV file.
 *
 * ## EXAMPLES
 * wp langforge import translations.xliff
 *
 * @subcommand import
 */
    public function import($args, $assoc_args) {
        $file = $args[0];
        if (!file_exists($file)) {
            WP_CLI::error("File not found: $file");
        }

        if (!class_exists('LANGFORGE_Import_Export')) {
            WP_CLI::error('Import / Export requires the Lang Forge Pro add-on.');
        }
        $content = file_get_contents($file);
        $ext = pathinfo($file, PATHINFO_EXTENSION);
        $importer = LANGFORGE_Import_Export::instance();

        if (in_array($ext, ['xliff', 'xlf'])) {
            $result = $importer->import_xliff($content);
        } elseif ($ext === 'csv') {
            $result = $importer->import_csv($content);
        } else {
            WP_CLI::error("Unsupported format: $ext. Use .xliff or .csv");
        }

        if ($result['success']) {
            WP_CLI::success("Imported {$result['imported']} translations.");
            self::print_import_notes($importer, $result);
        } else {
            WP_CLI::error($result['error'] ?? 'Import failed.');
        }
    }

    /**
 * The rows the importer did not take as the file wrote them (`notes` of its answer), one line each, as the screen of
 * the importer lists them: the title of the page, the sentence of what happened to the row, and the link to edit the
 * page. Only what the add-on sent is printed: an add-on that cannot make the sentences (describe_notes) gets the
 * page, the row and the kind it named, and nothing of ours.
 *
 * @param object $importer The importer that answered.
 * @param array $result Its answer.
 */
    private static function print_import_notes($importer, array $result) {
        $notes = isset($result['notes']) && is_array($result['notes']) ? $result['notes'] : [];
        if (!$notes) {
            return;
        }
        WP_CLI::log('Some rows of the file need your attention:');

        if (method_exists($importer, 'describe_notes')) {
            foreach ((array) $importer->describe_notes($notes) as $note) {
                $title   = isset($note['title']) ? (string) $note['title'] : '';
                $message = isset($note['message']) && (string) $note['message'] !== '' ? (string) $note['message'] : (isset($note['row']) ? (string) $note['row'] : '');
                $line    = $title . ': ' . $message;
                if (!empty($note['edit_url'])) {
                    $line .= ' (' . $note['edit_url'] . ')';
                }
                WP_CLI::warning($line);
            }
            return;
        }

        foreach ($notes as $note) {
            if (!is_array($note)) {
                continue;
            }
            $about = (int) (!empty($note['translation']) ? $note['translation'] : ($note['post'] ?? 0));
            $row   = isset($note['row']) ? (string) $note['row'] : '';
            $kind  = isset($note['kind']) ? (string) $note['kind'] : '';
            WP_CLI::warning('Post ' . $about . ($row !== '' ? ', row ' . $row : '') . ': ' . $kind);
        }
    }

    /**
 * Show, or finish, the binary key of the string translation table.
 *
 * Lang Forge tells "Size" from "size" and "Resume" from "Résumé" in the table of its strings. It changes the key of
 * the table when an admin page is opened, except on a site whose table has more than 500,000 rows: a web request
 * must not hold such a table for minutes, so that site stays on the old key until this command is run.
 *
 * Without --yes it only shows the number of rows, the key and the answer the admin pages left. With --yes it
 * rebuilds the key now, whatever the number of rows (the time it takes depends on the server), under the same lock
 * a web request takes, and says "already" when the key is binary.
 *
 * ## OPTIONS
 *
 * [--yes]
 * : Rebuild the key now.
 *
 * ## EXAMPLES
 * wp langforge strings-key
 * wp langforge strings-key --yes
 *
 * @subcommand strings-key
 */
    public function strings_key($args, $assoc_args) {
        $yes = isset($assoc_args['yes']) && filter_var($assoc_args['yes'], FILTER_VALIDATE_BOOLEAN);
        $overview = LANGFORGE_Schema::strings_key_overview();
        if (!$overview['table']) {
            WP_CLI::error('There is no strings table on this site yet: activate Lang Forge once and run this command again.');
        }

        $state = $overview['state'];
        $answer = isset($state['status']) ? (string) $state['status'] : 'none yet';
        if (!empty($state['error'])) {
            $answer .= ' (' . $state['error'] . ')';
        }
        $key = $overview['binary'] === true ? 'binary' : ($overview['binary'] === false ? 'not binary, "Size" and "size" are one string' : 'unknown, the columns could not be read');
        WP_CLI::log('Strings table: ' . $overview['rows'] . ' rows.');
        WP_CLI::log('Key: ' . $key . '.');
        WP_CLI::log('Last answer of the admin pages: ' . $answer . '.');

        if (!$yes) {
            if ($overview['binary'] !== true) {
                WP_CLI::log('To rebuild the key now, run: wp langforge strings-key --yes');
            }
            return;
        }

        $result = LANGFORGE_Schema::migrate_strings_key(true);
        if ($result === 'migrated') {
            WP_CLI::success('The key is rebuilt: the names and domains of the strings now compare byte for byte; ' . $overview['rows'] . ' rows kept.');
        } elseif ($result === 'already') {
            WP_CLI::success('Already done: the key is binary, nothing was changed.');
        } elseif ($result === 'busy') {
            WP_CLI::error('Another process is rebuilding the table now (its lock is held; a lock nobody let go of is taken over after 15 minutes). Nothing was changed; run the command again later.');
        } elseif ($result === 'no_table') {
            WP_CLI::error('There is no strings table on this site yet: activate Lang Forge once and run this command again.');
        } else {
            $after = LANGFORGE_Schema::strings_key_overview();
            $why = !empty($after['state']['error']) ? (string) $after['state']['error'] : 'the server refused the change';
            WP_CLI::error('The key was not changed: ' . rtrim($why, '. ') . '. The table is as it was; the site works as before.');
        }
    }

    /**
 * Flush rewrite rules.
 *
 * ## EXAMPLES
 * wp langforge flush
 *
 * @subcommand flush
 */
    public function flush($args, $assoc_args) {
        flush_rewrite_rules();
        WP_CLI::success('Rewrite rules flushed.');
    }
}
