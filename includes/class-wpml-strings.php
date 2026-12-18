<?php
/**
 * The WPML string API, answered through its hooks only.
 *
 * Plugins that let an admin type texts (a cookie banner, a form, a notice) and want them translated call WPML's
 * single-string hooks whatever multilingual plugin is active:
 *
 * apply_filters('wpml_translate_single_string', $original, $context, $name, $language = null)
 * do_action('wpml_register_single_string', $context, $name, $value, $allow_empty = false, $source_language = '')
 *
 * Complianz – GDPR/CCPA Cookie Consent is the case that asked for it: the texts of its banner are translated only through
 * pll__, icl_translate and the filter above (CMPLZ_COOKIEBANNER::translate), and registered through the action above
 * when a banner is saved. The context becomes the domain of the string on the String Translation screen ("complianz"),
 * the name its key ("message_optin", "accept2"), and the text is listed in the language of the site, as every other string.
 *
 * What is deliberately not done: no WPML or Polylang function is declared (icl_translate, icl_register_string, icl_t,
 * pll__, pll_register_string, ...). Plugins read their existence as "WPML (or Polylang) is active" and then call more of
 * that API, which is not here (fatal errors), or change what they do (Complianz then sets its consent cookies on the root
 * path). A plugin that only calls those functions, and not the hooks, is not covered. See also the note at the top of
 * class-formforge-integration.php, the narrow integration made before this one.
 *
 * The language. The filter answers in the language passed to it, or else in the language of the request
 * (LANGFORGE_Core::get_current_language: the address of the page, or ?lang= on a REST call; ?lang= is dropped under
 * is_admin, so an admin-ajax.php call answers in the site language unless the plugin passes the language). Complianz
 * renders its banner on wp_footer of the page, after init 1 has settled the language, and its REST calls carry
 * ?lang=<language of the page>, so the banner comes out in the visitor's language with no other WPML filter.
 * The language the plugin passes may be a WPML code ("pt-br", "zh-hans"); it is matched to the codes Lang Forge has
 * (resolve_language), and a code it does not know has no translation (the original comes back).
 * wpml_current_language, wpml_default_language, wpml_active_languages and wpml_object_id are answered in langforge.php
 * already; Complianz asks the first three only when icl_register_string exists, which stays false here.
 *
 * Which translation. A string is one (context, name) with one source text. A translation is given only when the plugin
 * passes the text the string is listed with: Complianz gives one name to many texts (every cookie's purpose is
 * "cookie_purpose"), and the translation of one of them must not stand in for the others. WPML answers the same way.
 * When the text of a string changes in the plugin and the plugin registers it again, the source row follows and its
 * translations are kept as they are, not marked as out of date: Lang Forge keeps no record of which text a translation
 * was made from (LANGFORGE_String_Translation::upsert_source, the note on the Strings screen).
 *
 * Limits. The filter lists strings by itself, so a request cannot grow the table without end: a text over
 * MAX_FILTER_VALUE_BYTES is not listed, at most MAX_NEW_PER_REQUEST strings are queued per request, and a context that
 * holds MAX_STRINGS_PER_CONTEXT strings takes no new one from the filter (a plugin that passes the text of a search or of
 * a form as a string would otherwise fill the table, and the memory of every page, one visitor at a time). The action,
 * called when an admin saves, is not held to those two. In a multisite the cache and the queue belong to the blog they
 * were made in.
 *
 * Cost. wp-admin screens (not AJAX) are left alone: nothing is looked up or listed there, the plugin shows what it stores.
 * Elsewhere the source texts of a context are read once per request (one query per context), the translations come from
 * the rows of the language that String Translation reads once per request, and new strings are written in one statement
 * on shutdown. No request leaves the server.
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

if (false) {
    class LANGFORGE_Core {}
    class LANGFORGE_String_Translation {}
}

class LANGFORGE_WPML_Strings {

    /** Option: the contexts strings came in through these hooks (their translations keep the HTML a post may hold). */
    const DOMAINS_OPTION = 'langforge_wpml_string_domains';

    /** The longest context and name the strings table keeps (varchar(160)); a longer one would be cut and never found again. */
    const MAX_KEY_LENGTH = 160;

    /** The longest text the table keeps (TEXT, bytes); the action may list a text up to this size. */
    const MAX_VALUE_BYTES = 65535;

    /**
 * The longest text the filter lists by itself (bytes): it runs on the front end for anyone, and a banner or a notice is
 * a few paragraphs at most. A longer text is not listed and comes back as the original.
 */
    const MAX_FILTER_VALUE_BYTES = 4096;

    /**
 * How many strings a context may hold before the filter stops listing new ones. The texts a plugin lets an admin type
 * come to a few dozen (Complianz: about twenty); a context that is full is one where request data got in as a name.
 * Strings the context has already, and those the action registers, are not affected.
 */
    const MAX_STRINGS_PER_CONTEXT = 500;

    /** How many unknown strings one request lists through the filter. */
    const MAX_NEW_PER_REQUEST = 100;

    /** How many contexts the option remembers. */
    const MAX_DOMAINS = 200;

    private static $instance = null;

    /** @var bool */
    private $hooked = false;

    /** @var array<int,array<string,array<string,string>>> blog => context => name => source text, read once per request. */
    private $sources = [];

    /** @var array<int,array<int,array{domain:string,name:string,value:string}>> blog => unknown strings met by the filter, written on shutdown. */
    private $pending = [];

    /** @var array<string,true> blog."\0".context."\0".name => written by the action in this request. */
    private $written = [];

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
    }

    /**
 * Listen to the two hooks. Called by langforge_init unless the real WPML is in play (its String Translation answers them).
 */
    public function register_hooks() {
        if ($this->hooked) {
            return;
        }
        $this->hooked = true;
        add_filter('wpml_translate_single_string', [$this, 'translate'], 10, 4); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional WPML string API compatibility
        add_action('wpml_register_single_string', [$this, 'register'], 10, 5); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- intentional WPML string API compatibility
        add_action('shutdown', [$this, 'flush_pending']);
    }

    /**
 * Filter wpml_translate_single_string: the translation of a string in the language asked for (or the language of the
 * request), or the original. A string that is not listed yet is listed (written on shutdown) and the original returned.
 *
 * @param mixed $original The text the plugin has.
 * @param mixed $context The context (WPML "domain"): the domain on the String Translation screen.
 * @param mixed $name The name of the string in that context.
 * @param string|null $language The language to answer in; null for the language of the request.
 * @return mixed
 */
    public function translate($original, $context = '', $name = '', $language = null) {
        if (!is_string($original) || $original === '' || !self::is_key($context) || !self::is_key($name)) {
            return $original;
        }
        if (is_admin() && !wp_doing_ajax()) {
            return $original;
        }

        $default = self::default_language();
        $source = $this->source_text($context, $name, $default);
        if ($source === null) {
            $this->queue($context, $name, $original);
            return $original;
        }
        if ($source !== $original) {
            // Another text under the same name, or a text changed in the plugin and not registered again.
            return $original;
        }

        if (is_string($language) && trim($language) !== '') {
            // A language Lang Forge does not have has no translation: the original, not the language of the request.
            $language = self::resolve_language($language);
            if ($language === '') {
                return $original;
            }
        } else {
            $language = (string) LANGFORGE_Core::instance()->get_current_language();
        }
        if ($language === '' || $language === $default) {
            return $original;
        }
        $translation = LANGFORGE_String_Translation::instance()->translate_known($name, $context, $language);
        return (is_string($translation) && $translation !== '') ? $translation : $original;
    }

    /**
 * Action wpml_register_single_string: list a string, or make its source row say the new text. Its translations are
 * kept as they are (see the header). A text declared in a language other than the language of the site is not
 * listed: the list holds every string in the language of the site, and this one would sit there as a source it is
 * not (Complianz declares the texts of its cookie database as English).
 *
 * @param mixed $context The context: the domain on the String Translation screen.
 * @param mixed $name The name of the string.
 * @param mixed $value Its text.
 * @param mixed $allow_empty WPML's flag for empty texts; an empty text is never listed.
 * @param mixed $source_language The language the text is written in, '' when not said.
 */
    public function register($context = '', $name = '', $value = '', $allow_empty = false, $source_language = '') {
        if (!self::is_key($context) || !self::is_key($name) || !self::is_listable($value)) {
            return;
        }
        $default = self::default_language();
        if (is_string($source_language) && $source_language !== '') {
            // A code Lang Forge knows is compared as its own code ("pt-br" is "pt_BR"); one it does not know cannot be the site language.
            $declared = self::resolve_language($source_language);
            if (self::normalize_code($declared !== '' ? $declared : $source_language) !== self::normalize_code($default)) {
                return;
            }
        }
        $key = self::blog() . "\0" . $context . "\0" . $name;
        if (isset($this->written[$key])) {
            // One name carrying many texts in one request (every cookie of a scan) is written once, not once per text.
            return;
        }
        $this->written[$key] = true;
        if ($this->source_text($context, $name, $default) === $value) {
            return;
        }
        $result = LANGFORGE_String_Translation::instance()->upsert_source($context, $name, $value);
        $this->sources[self::blog()][$context][$name] = $value;
        if ($result === 'added') {
            $this->remember_domains([$context]);
        }
    }

    /**
 * Write the strings the filter met and the list did not have (shutdown), in one statement, the way the gettext path
 * lists the strings of a page. A row that is there by then is left as it is.
 */
    public function flush_pending() {
        if (!$this->pending) {
            return;
        }
        $by_blog = $this->pending;
        $this->pending = [];
        $current = self::blog();
        foreach ($by_blog as $blog => $rows) {
            // A string belongs to the table (and the option) of the blog that met it, not of the one active now.
            $switch = $blog !== $current && function_exists('switch_to_blog') && function_exists('restore_current_blog');
            if ($switch) {
                switch_to_blog($blog);
            }
            try {
                LANGFORGE_String_Translation::instance()->register_missing($rows);
                $this->remember_domains(array_column($rows, 'domain'));
            } finally {
                if ($switch) {
                    restore_current_blog();
                }
            }
        }
    }

    /**
 * Whether strings of this domain came in through the WPML hooks. Their texts are the plugin's own (a banner message
 * may hold a link), so the Strings screen keeps in a translation the HTML a post may hold.
 *
 * @param string $domain
 * @return bool
 */
    public static function is_wpml_domain($domain) {
        $known = get_option(self::DOMAINS_OPTION, []);
        return is_array($known) && in_array((string) $domain, $known, true);
    }



    /** The source text of a string, or null when it is not listed. The context is read once per request (per blog). */
    private function source_text($context, $name, $default) {
        $blog = self::blog();
        if (!isset($this->sources[$blog][$context])) {
            $this->sources[$blog][$context] = [];
            foreach ((array) LANGFORGE_String_Translation::instance()->get_strings($context, $default) as $row) {
                if (is_object($row) && isset($row->string_name)) {
                    $this->sources[$blog][$context][(string) $row->string_name] = (string) $row->string_value;
                }
            }
            if ($this->sources[$blog][$context]) {
                // Rows that are there (imported from WPML, listed before this option existed) mark the domain too: their
                // translations keep the links a banner message holds.
                $this->remember_domains([$context]);
            }
        }
        return isset($this->sources[$blog][$context][$name]) ? $this->sources[$blog][$context][$name] : null;
    }

    /**
 * Queue an unknown string for shutdown. From here on this request treats it as listed with this text. Nothing is
 * queued past the caps (see the header): the string is shown as the plugin has it.
 */
    private function queue($context, $name, $value) {
        $blog = self::blog();
        if (count($this->sources[$blog][$context]) >= self::MAX_STRINGS_PER_CONTEXT) {
            return;
        }
        $this->sources[$blog][$context][$name] = $value;
        if (!self::is_listable($value, self::MAX_FILTER_VALUE_BYTES) || $this->pending_count() >= self::MAX_NEW_PER_REQUEST) {
            return;
        }
        $this->pending[$blog][] = ['domain' => $context, 'name' => $name, 'value' => $value];
    }

    private function pending_count() {
        $count = 0;
        foreach ($this->pending as $rows) {
            $count += count($rows);
        }
        return $count;
    }

    /** Add contexts to the option, once each. */
    private function remember_domains(array $domains) {
        $known = get_option(self::DOMAINS_OPTION, []);
        $known = is_array($known) ? $known : [];
        $new = array_values(array_diff(array_unique(array_map('strval', $domains)), $known));
        if (!$new || count($known) >= self::MAX_DOMAINS) {
            return;
        }
        update_option(self::DOMAINS_OPTION, array_slice(array_merge($known, $new), 0, self::MAX_DOMAINS), false);
    }

    /** A context or a name the table can hold and find again. */
    private static function is_key($key) {
        return is_string($key) && $key !== '' && mb_strlen($key) <= self::MAX_KEY_LENGTH;
    }

    /** A text worth a row (not one character, not a number) that fits in $max bytes (the table's own limit by default). */
    private static function is_listable($value, $max = self::MAX_VALUE_BYTES) {
        return is_string($value) && strlen($value) <= $max && LANGFORGE_String_Translation::is_listable_text($value);
    }

    /** The blog the request is in; strings, caches and queues are kept per blog. */
    private static function blog() {
        return function_exists('get_current_blog_id') ? (int) get_current_blog_id() : 1;
    }

    /** A language code compared as WPML writes it or as Lang Forge does: lower case, "-" for "_". */
    private static function normalize_code($code) {
        return strtolower(str_replace('_', '-', trim((string) $code)));
    }

    /**
 * The code Lang Forge has for a language a plugin names the WPML way ("pt-br", "ZH-hans"), or '' when it names none
 * of the active languages (or nothing). Matched on the code, then on the locale ("pt_BR"), then on the part before
 * the dash ("zh-hans" is "zh").
 *
 * @param mixed $language
 * @return string
 */
    private static function resolve_language($language) {
        if (!is_string($language) || trim($language) === '') {
            return '';
        }
        $wanted = self::normalize_code($language);
        $active = (array) LANGFORGE_Core::instance()->get_active_languages();
        foreach (['code', 'locale', 'base'] as $by) {
            $probe = $by === 'base' ? strtok($wanted, '-') : $wanted;
            foreach ($active as $code => $info) {
                $own = $by === 'locale'
                    ? (is_array($info) && isset($info['locale']) ? self::normalize_code($info['locale']) : '')
                    : self::normalize_code($code);
                if ($own !== '' && $own === $probe) {
                    return (string) $code;
                }
            }
        }
        return '';
    }

    /** The language strings are listed in, as String Translation has it. */
    private static function default_language() {
        return (string) (LANGFORGE_Core::instance()->get_default_language() ?: LANGFORGE_Core::site_language_code());
    }
}
