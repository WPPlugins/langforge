<?php
/**
 * The reader of the Strings screen: the page it shows, the numbers of its AI buttons and the segments of the whole-domain AI
 * run, each read from the table in the part that is needed and not the table whole.
 *
 * 1.2.10 read every row of the table (or of the domain) into PHP, grouped them by name and cut the page out of that list. On
 * a table of 600 000 rows that is 548 MB at the peak, over the 256 MB a page of the admin gets. Here the server finds the names
 * of the page (LIMIT / OFFSET on one row per name, in the order the list has always had), then only the rows of those names are
 * read and grouped by LANGFORGE_Strings_Screen::group_rows, which is unchanged. What a person sees is what 1.2.10 showed.
 *
 * Two ways of reading, by the schema of the name column (not by what became of the migration of the key in 1.2.10):
 * - the column is binary (*_bin, what a table has after the migration and a new table has from 1.2.10): the server's own comparison
 * of names is byte for byte, the statements group and order by the column and the key (domain, name, language) is an index;
 * - the column is not (a table above 500 000 rows is not migrated in a request, and a migration can fail: such a site keeps the
 * collation of the site, case and accent insensitive, "Size" and "size" are one key for its server): the statements group by
 * BINARY string_name, so the names a person sees are the ones PHP tells apart, as 1.2.10 did; the ties of the server's order
 * ("Size" and "size" sort as one) are put in the order of the bytes. The column that cannot be read is read this way too:
 * it is right on any table, only slower.
 *
 * The meaning of an entry (LANGFORGE_Strings_Screen::group_rows):
 * - without a domain: one entry per name over the whole table; the domain of the entry is the first one in the order
 * LOWER(domain), domain that holds the name, the other domains go to 'also_in', and their texts are not taken;
 * - with a domain: one entry per name of that domain;
 * - the source of an entry is the record with the smallest id of its domain;
 * - the entries are in the order of their first record: by domain (the first domain of the name), then by LOWER(name), name;
 * - names are compared byte for byte ("Size" and "size" are two; so are "Search for:" and "Search for: ", which a binary
 * collation that pads with spaces would make one - the length of the name is part of the group for that).
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_Strings_List {

    /** Names a whole-domain AI run reads at a time. */
    const RUN_CHUNK = 500;

    /** @var array<string,bool> Table => the name column is binary; asked of the server once per request and table. */
    private static $binary_names = [];

    /** Forgets what was read of the schema (a test that changes the collation of a table; a request never needs it). */
    public static function forget_schema() {
        self::$binary_names = [];
    }

    /**
 * Whether the name column of the strings table is binary (see the header). Read from the table, once; false when it cannot
 * be read, which takes the way that tells the names apart by their bytes.
 *
 * @return bool
 */
    private static function names_are_binary() {
        $table = self::table();
        if (!isset(self::$binary_names[$table])) {
            if (!class_exists('LANGFORGE_Schema')) {
                require_once dirname(__DIR__) . '/includes/class-schema.php';
            }
            self::$binary_names[$table] = LANGFORGE_Schema::strings_name_is_binary() === true;
        }
        return self::$binary_names[$table];
    }

    /** @return string The strings table. */
    private static function table() {
        global $wpdb;
        return $wpdb->prefix . 'langforge_strings';
    }

    /**
 * One page of the list, with the numbers around it, as the screen of 1.2.10 cut it.
 *
 * @param string|null $domain The domain filter ('' or null: all domains).
 * @param int $per_page Entries on a page.
 * @param int $paged The page asked for (a page past the last one is the last).
 * @return array{entries:array<string|int,array>,total:int,pages:int,page:int}
 */
    public static function page($domain, $per_page, $paged) {
        $per_page = max(1, (int) $per_page);
        $total    = self::count_names($domain);
        $pages    = max(1, (int) ceil($total / $per_page));
        $current  = max(1, (int) $paged);
        if ($current > $pages) {
            $current = $pages;
        }
        $names = $total > 0 ? self::page_names($domain, $per_page, ($current - 1) * $per_page) : [];
        return [
            'entries' => self::entries($domain, $names),
            'total'   => $total,
            'pages'   => $pages,
            'page'    => $current,
        ];
    }

    /**
 * How many entries the list has: one per name (of the domain, or of the whole table). A domain is counted over the groups
 * its page is cut from: COUNT(DISTINCT) of a domain goes through the rows of the table by the domain key, the groups through
 * the covering key (75 ms against 500 on 577 000 records); the whole table is counted by COUNT(DISTINCT) (300 ms against 570).
 *
 * @param string|null $domain The domain filter.
 * @return int
 */
    public static function count_names($domain) {
        global $wpdb;
        $table  = self::table();
        $binary = self::names_are_binary();
        if ($domain) {
            $group = $binary ? 'string_name, CHAR_LENGTH(string_name)' : 'BINARY string_name';
            $sql = "SELECT COUNT(*) FROM (SELECT 1 FROM $table WHERE string_domain = %s GROUP BY $group) AS names"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; the value is %-prepared below.
            return (int) $wpdb->get_var($wpdb->prepare($sql, $domain)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; admin read.
        }
        // The length of the name is in the key of the group: a collation that ignores trailing spaces would join "Search for:" and "Search for: " of two domains.
        // On the old key BINARY tells the names apart by their bytes (spaces included).
        $distinct = $binary ? 'COUNT(DISTINCT string_name, CHAR_LENGTH(string_name))' : 'COUNT(DISTINCT BINARY string_name)';
        $sql = "SELECT $distinct FROM $table"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; static query.
        return (int) $wpdb->get_var($sql); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; static query.
    }

    /**
 * The names of one page of the list, in the order of the list.
 *
 * @param string|null $domain The domain filter.
 * @param int $limit Names to give.
 * @param int $offset Names to skip.
 * @return string
 */
    public static function page_names($domain, $limit, $offset) {
        global $wpdb;
        $table  = self::table();
        $binary = self::names_are_binary();
        if ($domain) {
            $sql = $binary
                ? "SELECT string_name FROM $table WHERE string_domain = %s GROUP BY string_name, CHAR_LENGTH(string_name) ORDER BY LOWER(string_name), string_name, CHAR_LENGTH(string_name) LIMIT %d OFFSET %d"
                : "SELECT MIN(string_name) FROM $table WHERE string_domain = %s GROUP BY BINARY string_name ORDER BY LOWER(MIN(string_name)), BINARY string_name LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; values are %-prepared below.
            return array_map('strval', (array) $wpdb->get_col($wpdb->prepare($sql, $domain, (int) $limit, (int) $offset))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; admin read.
        }
        // A name stands where its first domain puts it: the rank of that domain in the order LOWER(domain), domain, then the name.
        list($rank, $rank_args) = self::domain_rank_sql();
        if (!$rank_args) {
            return []; // no domain, no string
        }
        $sql = $binary
            ? "SELECT string_name FROM $table GROUP BY string_name, CHAR_LENGTH(string_name) ORDER BY MIN($rank), LOWER(string_name), string_name, CHAR_LENGTH(string_name) LIMIT %d OFFSET %d"
            : "SELECT MIN(string_name) FROM $table GROUP BY BINARY string_name ORDER BY MIN($rank), LOWER(MIN(string_name)), BINARY string_name LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; $rank is a CASE of %s placeholders; values are %-prepared below.
        $args = array_merge($rank_args, [(int) $limit, (int) $offset]);
        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare($sql, $args))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; admin read.
    }

    /**
 * The names of a domain after a name, in the order of the list: the next part of a run that reads a domain in parts. It
 * goes on from the name it stopped at, so a string the visitors register meanwhile moves nothing (a page by OFFSET would
 * read one name twice, or skip one).
 *
 * @param string $domain The domain.
 * @param string|null $after The last name of the part before (null for the first part). On a binary column that pads with spaces
 * "Search for:" and "Search for: " are two names the server calls equal: the length of the name is the
 * last key of the order here, in the group and in entries, or the second of a pair is skipped.
 * @param int $limit Names to give.
 * @return string
 */
    private static function names_after($domain, $after, $limit) {
        global $wpdb;
        $table = self::table();
        if ($after === null) {
            return self::page_names($domain, $limit, 0);
        }
        $binary = self::names_are_binary();
        $sql = $binary
            ? "SELECT string_name FROM $table WHERE string_domain = %s AND (LOWER(string_name) > LOWER(%s) OR (LOWER(string_name) = LOWER(%s) AND (string_name > %s OR (string_name = %s AND CHAR_LENGTH(string_name) > CHAR_LENGTH(%s))))) GROUP BY string_name, CHAR_LENGTH(string_name) ORDER BY LOWER(string_name), string_name, CHAR_LENGTH(string_name) LIMIT %d"
            : "SELECT MIN(string_name) FROM $table WHERE string_domain = %s AND (string_name > %s OR (string_name = %s AND BINARY string_name > BINARY %s)) GROUP BY BINARY string_name ORDER BY LOWER(MIN(string_name)), BINARY string_name LIMIT %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; values are %-prepared below.
        return array_map('strval', (array) $wpdb->get_col($wpdb->prepare($sql, $binary ? [$domain, $after, $after, $after, $after, $after, (int) $limit] : [$domain, $after, $after, $after, (int) $limit]))); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; admin read.
    }

    /**
 * The domains in the order of the list, as a CASE that gives each its place: `CASE string_domain WHEN %s THEN 0 ... END`.
 *
 * @return array{0:string,1:string} The expression and the domains for its placeholders.
 */
    private static function domain_rank_sql() {
        global $wpdb;
        $table = self::table();
        $sql = "SELECT string_domain FROM $table GROUP BY string_domain ORDER BY LOWER(string_domain), string_domain"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; static query.
        $domains = array_map('strval', (array) $wpdb->get_col($sql)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; static query.
        $case = 'CASE string_domain';
        foreach ($domains as $i => $unused) {
            $case .= ' WHEN %s THEN ' . (int) $i;
        }
        $case .= ' ELSE ' . count($domains) . ' END';
        return [$case, $domains];
    }

    /**
 * The entries of some names, as LANGFORGE_Strings_Screen::group_rows makes them from the rows of those names, in the order
 * of the list.
 *
 * @param string|null $domain The domain filter.
 * @param string $names Names of the page.
 * @return array<string|int,array>
 */
    public static function entries($domain, array $names) {
        global $wpdb;
        if (!$names) {
            return [];
        }
        $table        = self::table();
        $placeholders = implode(',', array_fill(0, count($names), '%s'));
        // On the old key the names the server calls one stand side by side in the order of their bytes, as the page of names has them.
        $by_name      = self::names_are_binary() ? 'LOWER(string_name), string_name, CHAR_LENGTH(string_name)' : 'LOWER(string_name), BINARY string_name';
        if ($domain) {
            $sql  = "SELECT * FROM $table WHERE string_domain = %s AND string_name IN ($placeholders) ORDER BY $by_name, string_language"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; IN is built from %s placeholders, values are %-prepared below.
            $args = array_merge([$domain], array_values($names));
        } else {
            $sql  = "SELECT * FROM $table WHERE string_name IN ($placeholders) ORDER BY LOWER(string_domain), string_domain, $by_name, string_language"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; IN is built from %s placeholders, values are %-prepared below.
            $args = array_values($names);
        }
        $rows = (array) $wpdb->get_results($wpdb->prepare($sql, $args)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; admin read.
        // The server may call two names one (a trailing space, a collation that ignores case): the rows of a name it calls the same as one
        // of the page are read too, and only the names of the page are entries (the keys are compared by PHP, byte for byte).
        $wanted = array_flip($names);
        $rows   = array_filter($rows, static function ($row) use ($wanted) {
            return isset($wanted[$row->string_name]);
        });
        return LANGFORGE_Strings_Screen::group_rows($rows);
    }

    /**
 * What the two AI buttons of a domain count: the slots a person would pay for. A slot is a string with a source text, in a
 * language that is not the language of the site; it is missing when the language has nothing in it ('' or '0').
 * Counted by the server (the table was read whole for this in 1.2.10).
 *
 * @param string $domain The domain.
 * @param string $target_langs The languages the buttons translate to (the active ones but the language of the site).
 * @return array{pending:int,all_slots:int,missing_langs:array<string,bool>,all_langs:array<string,bool>}
 */
    public static function ai_slots($domain, array $target_langs) {
        global $wpdb;
        $table  = self::table();
        $binary = self::names_are_binary();
        $group  = $binary ? 'string_name, CHAR_LENGTH(string_name)' : 'BINARY string_name';
        // The source of a string is its record with the smallest id in the domain; with no text in it there is nothing to translate
        // (CHAR_LENGTH, not = '': a collation that ignores trailing spaces calls " " empty).
        $source = "FROM $table s INNER JOIN (SELECT MIN(id) AS mid FROM $table WHERE string_domain = %s GROUP BY $group) m ON s.id = m.mid"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; the value is %-prepared with the statements that use this.
        $sql    = "SELECT COUNT(*) $source WHERE CHAR_LENGTH(s.string_value) > 0"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; the value is %-prepared below.
        $sources = (int) $wpdb->get_var($wpdb->prepare($sql, $domain)); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; admin read.

        // How many of those strings have a text in each language ('' and '0' are empty, as empty has it; the cast makes the comparison byte for byte).
        $present = [];
        if ($sources > 0 && $target_langs) {
            $placeholders = implode(',', array_fill(0, count($target_langs), '%s'));
            // On the old key the join is by the name as the server compares it (the unique key answers that), and then by its bytes: BINARY
            // on its own would keep the server from the key (a join over 560 000 rows took minutes).
            $same = $binary ? '' : ' AND BINARY tr.string_name = BINARY s.string_name';
            $sql  = "SELECT tr.string_language AS lang, COUNT(*) AS n $source INNER JOIN $table tr ON tr.string_domain = s.string_domain AND tr.string_name = s.string_name$same WHERE CHAR_LENGTH(s.string_value) > 0 AND tr.string_language IN ($placeholders) AND CAST(tr.string_value AS BINARY) NOT IN ('', '0') GROUP BY tr.string_language"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- own table from $wpdb->prefix; IN is built from %s placeholders, values are %-prepared below.
            $args = array_merge([$domain], array_values($target_langs));
            foreach ((array) $wpdb->get_results($wpdb->prepare($sql, $args)) as $row) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- own table from $wpdb->prefix; admin read.
                $present[(string) $row->lang] = (int) $row->n;
            }
        }

        $out = ['pending' => 0, 'all_slots' => 0, 'missing_langs' => [], 'all_langs' => []];
        if ($sources === 0) {
            return $out;
        }
        foreach ($target_langs as $lang) {
            $missing = $sources - (isset($present[$lang]) ? $present[$lang] : 0);
            $out['all_slots']       += $sources;
            $out['all_langs'][$lang] = true;
            if ($missing > 0) {
                $out['pending']          += $missing;
                $out['missing_langs'][$lang] = true;
            }
        }
        return $out;
    }

    /**
 * The segments of a whole-domain AI run for one target language: ['key' => name, 'text' => source text], in the order of
 * the list, the same set and order the run built from the whole domain in 1.2.10. The domain is read in parts of $chunk
 * names, so the memory a run holds does not grow with the domain.
 *
 * @param string $domain The domain.
 * @param string $target The language translated to.
 * @param string $mode 'missing' (the slots with nothing in them) or 'all' (every slot with a source text).
 * @param int $chunk Names read at a time.
 * @param array|null $frozen The source texts of the strings whose source row a pass of this run writes over (the language of
 * the source is a language the run translates to: only 'all' does that). A run that goes language by
 * language hands the same array to each pass: the later passes take these strings' source text as it
 * was when the run began, which the run of 1.2.10 had in its list; null for a single pass.
 * @param string|null $start_after The name to go on after (a run that stopped there), null to begin at the first name.
 * @param callable|null $stop Asked after each part has been read and handed out: true ends the generator there (the run goes on in
 * another request), so a domain with nothing to translate is read in steps too.
 * @param array|null $pos Set to ['after' => the last name of the part the generator ended on, 'stopped' => whether $stop ended it].
 * @return \Generator<int,array{key:string|int,text:string}>
 */
    public static function ai_segments($domain, $target, $mode, $chunk = self::RUN_CHUNK, &$frozen = null, $start_after = null, $stop = null, &$pos = null) {
        $chunk = max(1, (int) $chunk);
        if (!$domain) {
            return;
        }
        $after = $start_after === null ? null : (string) $start_after;
        $pos   = ['after' => $after, 'stopped' => false];
        while (true) {
            $names = self::names_after($domain, $after, $chunk);
            if (!$names) {
                return;
            }
            // A part must go on from the name before it. One that holds it again would be read (and paid for) again and again.
            if ($after !== null && in_array((string) $after, array_map('strval', $names), true)) {
                $message = 'Lang Forge: the cursor of the strings run did not move on from "' . $after . '" in the domain "' . $domain . '"; the run is stopped.';
 // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- a stopped run must leave a trace in the server log.
                throw new \RuntimeException($message); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the strings run catches it and returns the text in JSON, it is never printed as HTML
            }
            foreach (self::entries($domain, $names) as $name => $data) {
                if ($mode !== 'all' && !empty($data['translations'][$target])) {
                    continue;
                }
                $source_text = isset($data['translations'][$data['source_lang']]) ? $data['translations'][$data['source_lang']] : '';
                if (is_array($frozen) && isset($frozen[$name])) {
                    $source_text = $frozen[$name];
                }
                if ($source_text === '') {
                    continue;
                }
                if ($mode === 'all' && is_array($frozen) && (string) $data['source_lang'] === (string) $target && !isset($frozen[$name])) {
                    $frozen[$name] = $source_text; // this pass writes over the source row
                }
                yield ['key' => $name, 'text' => $source_text];
            }
            if (count($names) < $chunk) {
                return;
            }
            $after = (string) end($names);
            $pos['after'] = $after;
            if ($stop !== null && count($names) >= $chunk && call_user_func($stop)) {
                $pos['stopped'] = true;
                return;
            }
        }
    }
}
