<?php
/**
 * Failed background machine translation: what is written down, and who is told.
 *
 * Lang Forge Pro translates the drafts that handle_translate_post queues in WP-Cron jobs, with
 * nobody watching. When such a job fails the page must not just end up without a translation: the
 * failure is kept on the SOURCE post, one entry per language, until a translation of that language
 * appears (it is then created or linked) or somebody presses "Dismiss".
 *
 * Why one meta for each language: the jobs of two languages of the same post run at the same time (WP-Cron
 * starts several requests). When all the languages were one array, a job read the whole array and wrote it
 * back whole, and of two jobs that overlapped the later write took away the entry the earlier one had made.
 * Now a job writes only the meta of its own language and reads nothing of the others, so there is nothing
 * to take away. The old single meta (the form of the versions before) is still read, so that the failures
 * users already have are not lost: get adds its entries to the entries of the languages (the newer meta of
 * a language wins), and the first record or clear on a post moves them into metas of their own
 * (migrate_old_meta, which never replaces an entry that is already there) and removes the old meta.
 *
 * _langforge_translate_failure_<lang> (post meta of the source; one meta for each language)
 * ['code' => 'credits_exhausted'|'shortcodes_lost'|'temporary_error', 'text' => '...', 'time' => 1790000000]
 * _langforge_translate_failures (post meta of the source; the old form, read and moved, never written)
 * [ 'de' => [the entry above], ... ]
 * _langforge_stub_fingerprint (post meta of a queued draft)
 * md5 of what the draft looked like when it was queued; see is_untouched_stub.
 *
 * `credits_exhausted` is its own code because it has its own cure (top up), and so is `shortcodes_lost` (the AI
 * changed or dropped a shortcode, so the translation was refused: translate again, or by hand); every other
 * error is a `temporary_error`. The text shown on the screens comes from the code, translated for the person
 * who looks at it; `text` is what was true when the failure was written down. Nothing here retries
 * anything: what a person presses to get the translation is the create button of the Translations
 * box and then the AI button of the new draft (reason_text says so).
 *
 * An entry goes when a translation of its language is created or linked (on_linked), when a
 * translation that is not a copy of the source is published (on_status_change), when a person
 * translates the post with the AI button, or when "Dismiss" is pressed for it. The job of the Pro
 * add-on does not depend on the entry: it writes into a draft only while that draft is still an
 * untouched stub (is_untouched_stub), whatever happened to the entry.
 *
 * Where the entries are shown: the Translations box of the source post (LANGFORGE_Post_Translation::
 * render_meta_box), the Language column of the posts list (render_language_column), and the
 * notice printed here: on the screens of Lang Forge, and on the edit screen of the source post.
 *
 * One more case has no entry: the page that the "Create + AI translate" button made and the AI did not
 * translate. The person is on the screen of that page when it fails, so it is told there, by a notice
 * (render_created_notice). What it says is not in the address: the server that saw the failure leaves a flag
 * for this page and this user (flag_created, a transient that lives minutes), the button adds the mark
 * CREATED_ARG to the address of the screen only to ask for it, and the notice takes the flag, once, and prints
 * the text of the reason that the flag holds. An address made up by hand or by somebody else gets no notice.
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-partial-translation.php'; // the canonical form of a copy (has_the_text_of)

class LANGFORGE_Translation_Failures {

    /**
 * Post meta of the source post in the form of the versions before the meta of a language: all the entries,
 * language => entry. It is still read, and moved by migrate_old_meta; nothing writes it any more.
 */
    const META_KEY = '_langforge_translate_failures';

    /** Post meta of the source post: the entry of ONE language, under this prefix and the language code. */
    const LANG_META_PREFIX = '_langforge_translate_failure_';

    /** Post meta of a queued draft: its fingerprint at the moment it was queued. */
    const STUB_META_KEY = '_langforge_stub_fingerprint';

    const CODE_CREDITS    = 'credits_exhausted';
    const CODE_SHORTCODES = 'shortcodes_lost';
    const CODE_TEMPORARY  = 'temporary_error';
    const CODE_PARTIAL    = 'partial_answer';
    /**
 * The background job that was to finish a partial translation (Q228: the credits ran out in the middle of it, the paid parts are
 * written into the draft) failed: the draft stays as it was, and "Finish translation" in its line is the way on.
 */
    const CODE_PARTIAL_KEPT = 'partial_kept';

    /** The one page where Avakode credits are bought (the same address the credits toast of the client falls back to). */
    const BUY_CREDITS_URL = 'https://avakode.com/dashboard/credits/';

    /** The error code of the translation client that says a shortcode was lost (LANGFORGE_Forge_API::SHORTCODES_LOST). */
    const SHORTCODES_ERROR = 'langforge_ai_shortcodes_lost';

    /** The error code of the translation client that says a part of the post did not come back translated (LANGFORGE_Forge_API::PARTIAL_ANSWER). */
    const PARTIAL_ERROR = 'langforge_ai_partial';

    /** admin-post.php action of the "Dismiss" button. */
    const DISMISS_ACTION = 'langforge_dismiss_translate_failures';

    /**
 * The argument of the address of the edit screen of a page that "Create + AI translate" made and the AI did
 * not translate. It asks render_created_notice to look for the flag of the page (flag_created) and
 * is not what the notice says: its value (CODE_SHORTCODES, CODE_CREDITS or CREATED_OTHER, what the button
 * was told) is only checked to be one of the three; the text comes from the flag.
 */
    const CREATED_ARG = 'langforge_ai_failed';

    /** The reason of the mark and of the flag when the AI failed in any other way, or did not answer at all. */
    const CREATED_OTHER = 'failed';

    /**
 * How long the flag of such a page lives, in seconds: the time the request of the AI may take, and the way to the
 * screen. A flag that nobody takes goes by itself.
 */
    const CREATED_FLAG_TTL = 600;

    /** How many posts/languages the notice names before it says "and N more". */
    const NOTICE_LIMIT = 5;

    /** How many source posts the notice of a Lang screen reads at most. */
    const SCAN_LIMIT = 100;

    /** The small "!" of the mark in the Language column (the title of the mark says why). */
    const MARK_HTML = '<span class="lf-col-trans__mark" aria-hidden="true">!</span>';

    /**
 * The notice and its "Dismiss" button (both only ever run in the admin), and the status hook that
 * ends an entry when its translation goes live (wherever a post is published: cron included).
 */
    public static function init() {
        add_action('admin_notices', [__CLASS__, 'render_notice']);
        add_action('admin_notices', [__CLASS__, 'render_created_notice']);
        add_action('admin_post_' . self::DISMISS_ACTION, [__CLASS__, 'handle_dismiss']);
        add_action('transition_post_status', [__CLASS__, 'on_status_change'], 10, 3);
        // The mark of the page "Create + AI translate" made is taken off the address once the screen is open,
        // so that a reload or a bookmark does not bring the notice back.
        add_filter('removable_query_args', [__CLASS__, 'removable_args']);
    }

    // ------------------------------------------------------------------ the record

    /**
 * The code of an error: the credit shortage and a lost shortcode each on their own, everything else is temporary.
 *
 * The shortage comes as the error code, as the HTTP status 402 of the translation service,
 * or - on the parallel path of the Pro add-on, which hands over only the words of the answer -
 * as a message that says the credits are exhausted ("credits_exhausted", "Trial credits
 * exhausted", and since 16.10.2026 "Your Avakode account has no credits left."), or - since 20.10.2026 - as the
 * words of the client for a free trial that cannot pay ("Your free trial has too few credits left ..."). A daily limit
 * is not that: it passes on its own.
 *
 * The refusal of a translation in which the AI lost or changed a shortcode is its own code too: it is
 * recognised by the error code of the client (or by its own code), and by nothing in its words.
 *
 * @param \WP_Error|string $error An error, or a code.
 * @return string CODE_CREDITS, CODE_SHORTCODES, CODE_PARTIAL or CODE_TEMPORARY.
 */
    public static function classify($error) {
        if (is_string($error)) {
            if (in_array($error, [self::CODE_CREDITS, self::CODE_SHORTCODES, self::CODE_PARTIAL, self::CODE_PARTIAL_KEPT], true)) {
                return $error;
            }
            return self::CODE_TEMPORARY;
        }
        if (is_object($error) && method_exists($error, 'get_error_code')) {
            if ((string) $error->get_error_code() === self::CODE_CREDITS) {
                return self::CODE_CREDITS;
            }
            $data = method_exists($error, 'get_error_data') ? $error->get_error_data() : null;
            if (is_array($data) && isset($data['status']) && (int) $data['status'] === 402) {
                return self::CODE_CREDITS;
            }
            $message = method_exists($error, 'get_error_message') ? (string) $error->get_error_message() : '';
            if (preg_match('/credits[\s_]+exhausted|no credits left|free trial has too few credits/i', $message)) {
                return self::CODE_CREDITS;
            }
            if ((string) $error->get_error_code() === self::SHORTCODES_ERROR) {
                return self::CODE_SHORTCODES;
            }
            if ((string) $error->get_error_code() === self::PARTIAL_ERROR) {
                return self::CODE_PARTIAL;
            }
        }
        return self::CODE_TEMPORARY;
    }

    /**
 * The short human text of a code, for the person who looks at the screen.
 *
 * @param string $code CODE_CREDITS, CODE_SHORTCODES or anything else.
 * @param bool $trial Whether the credit shortage is a free trial's (its credits did not cover the action), which
 * has its own words: it is not "out of credits" and is not sent to buy credits.
 * @return string
 */
    public static function reason_text($code, $trial = false) {
        if ($code === self::CODE_CREDITS && $trial) {
            return __('Not translated: the free trial has too few credits left. Connect a licence or choose a plan.', 'langforge');
        }
        if ($code === self::CODE_CREDITS) {
            return __('Not translated: out of credits', 'langforge');
        }
        if ($code === self::CODE_SHORTCODES) {
            // The words of the error of the client, one string for every place that tells it (the button, the
            // background job, the page "Create + AI translate" made): what vanished, that nothing was saved, what
            // to do. It is true of all of them: a background job leaves no draft behind to edit, so it does not
            // say "edit it".
            return __('The AI changed or dropped a shortcode while translating, so the translation was not saved. Try again, or translate this post by hand.', 'langforge');
        }
        if ($code === self::CODE_PARTIAL_KEPT) {
            // The draft holds the parts that were paid for; its line offers "Finish translation", which pays only for the rest.
            return __('The translation did not finish. The parts already translated are kept in the draft: press "Finish translation" to translate the rest.', 'langforge');
        }
        if ($code === self::CODE_PARTIAL) {
            // Same words as the error of the client: a part of the post (title, excerpt or a piece of the text)
            // did not come back translated, nothing was saved, and a second try is the way on.
            return __('The AI translated only part of this post, so the translation was not saved. Try again.', 'langforge');
        }
        // What a person presses to get the translation: "+ Create" in the Translations box of the post makes
        // the draft (a copy of the source), and the AI button of that draft translates it.
        return __('Translation failed. Press + Create, then AI Translate.', 'langforge');
    }

    /**
 * The reason as it is told where the language has no draft yet (the note next to "+ Create", the mark in the
 * list of posts, a row of the notice of a language that has none): there is nothing to "try again" there, the way on is to create the draft and press its AI
 * button, which is what the general text says (and exists in every language). Only the "partial" failure
 * differs; the others already say what to do.
 *
 * @param string $code CODE_CREDITS, CODE_SHORTCODES, CODE_PARTIAL or anything else.
 * @param bool $trial Whether the credit shortage is a free trial's (reason_text).
 * @return string
 */
    public static function reason_text_without_draft($code, $trial = false) {
        return self::reason_text(in_array($code, [self::CODE_PARTIAL, self::CODE_PARTIAL_KEPT], true) ? '' : $code, $trial);
    }

    /**
 * The sign of a free trial that cannot pay, and the page the server sent it to, in what the client hands over: the
 * data of its error (`trial`, `link`; LANGFORGE_Forge_API::credits_refusal), or - where no data came with it - the
 * client's own words for a trial. The words of the server alone ("Trial credits exhausted") are no sign, as in the
 * client. The page is kept only when it is an https page of avakode.com or account.avakode.com (plan_link).
 *
 * @param \WP_Error|array|string|null $from An error, or the data of one.
 * @return array{trial:true,link:string}|null Null when it is not a trial's.
 */
    private static function trial_of($from) {
        $data = $from;
        if (is_object($from) && method_exists($from, 'get_error_data')) {
            $data = $from->get_error_data();
        }
        if (is_array($data) && !empty($data['trial'])) {
            return ['trial' => true, 'link' => self::plan_link(isset($data['link']) ? $data['link'] : '')];
        }
        if (is_object($from) && method_exists($from, 'get_error_message')
            && preg_match('/free trial has too few credits/i', (string) $from->get_error_message())) {
            return ['trial' => true, 'link' => ''];
        }
        return null;
    }

    /**
 * The page where a trial chooses a plan, as the client lets it through: an https page on avakode.com or
 * account.avakode.com, with no credentials and no port. Anything else is no link ('').
 *
 * @param mixed $url What was stored or handed over.
 * @return string
 */
    private static function plan_link($url) {
        if (!is_string($url) || $url === '') {
            return '';
        }
        $parts = wp_parse_url($url);
        if (is_array($parts) && strtolower(isset($parts['scheme']) ? $parts['scheme'] : '') === 'https'
            && in_array(strtolower(isset($parts['host']) ? $parts['host'] : ''), ['avakode.com', 'account.avakode.com'], true)
            && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port'])) {
            return $url;
        }
        return '';
    }

    /**
 * The name of the meta that holds the entry of one language.
 *
 * @param string $lang A language code: letters, digits, "-" and "_", up to 32 of them.
 * @return string The meta key, or '' when the code cannot be part of one.
 */
    public static function lang_meta_key($lang) {
        $lang = (string) $lang;
        return preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $lang) ? self::LANG_META_PREFIX . $lang : '';
    }

    /**
 * Whether a post meta key is where a failure entry is kept (the old single meta, or the meta of a language):
 * what is the source's own and is not copied into its translations.
 *
 * @param string $key A meta key.
 * @return bool
 */
    public static function is_entry_meta_key($key) {
        if (!is_string($key)) {
            return false;
        }
        return $key === self::META_KEY
            || (strpos($key, self::LANG_META_PREFIX) === 0 && self::lang_meta_key(substr($key, strlen(self::LANG_META_PREFIX))) !== '');
    }

    /**
 * Write down that the translation of $source_id into $lang failed. The same language failing
 * again replaces its entry; the entries of the other languages are neither read nor written.
 *
 * @param int $source_id The source post.
 * @param string $lang The target language.
 * @param \WP_Error|string $error What went wrong.
 * @return bool Whether an entry was written.
 */
    public static function record($source_id, $lang, $error) {
        $source_id = (int) $source_id;
        $lang      = (string) $lang;
        $meta_key  = self::lang_meta_key($lang);
        if ($source_id <= 0 || $meta_key === '') {
            return false;
        }

        $code  = self::classify($error);
        $trial = $code === self::CODE_CREDITS ? self::trial_of($error) : null;
        $entry = [
            'code' => $code,
            'text' => self::reason_text($code, $trial !== null),
            'time' => time(),
        ];
        if ($trial !== null) {
            // A free trial that cannot pay: it is told so, and sent to the page the server named, not to the credits page.
            $entry['trial'] = true;
            $entry['link']  = $trial['link'];
        }
        // The entry of this language is written first: what the old meta says of it is older than this failure.
        update_post_meta($source_id, $meta_key, $entry);
        self::migrate_old_meta($source_id);

        return true;
    }

    /**
 * The entries of a source post, language => ['code', 'text', 'time']. Whatever is not a
 * well-formed entry is left out; a code nobody knows reads as a temporary error.
 *
 * The old single meta is read too (the entries of the versions before are not lost); when both have an
 * entry for a language, the meta of the language is the newer one.
 *
 * @param int $source_id The source post.
 * @return array<string,array{code:string,text:string,time:int}>
 */
    public static function get($source_id) {
        $source_id = (int) $source_id;

        $entries = [];
        $old     = get_post_meta($source_id, self::META_KEY, true);
        if (is_array($old)) {
            foreach ($old as $lang => $entry) {
                $clean = is_string($lang) && $lang !== '' ? self::well_formed($entry) : null;
                if ($clean !== null) {
                    $entries[$lang] = $clean;
                }
            }
        }
        foreach (self::language_meta_keys($source_id) as $lang => $meta_key) {
            $clean = self::well_formed(get_post_meta($source_id, $meta_key, true));
            if ($clean !== null) {
                $entries[$lang] = $clean;
            }
        }
        return $entries;
    }

    /**
 * An entry as the screens may read it, or null when it is not one.
 *
 * @param mixed $entry What a meta holds.
 * @return array{code:string,text:string,time:int,trial?:true,link?:string}|null
 */
    private static function well_formed($entry) {
        if (!is_array($entry)) {
            return null;
        }
        $clean = [
            'code' => (isset($entry['code']) && in_array($entry['code'], [self::CODE_CREDITS, self::CODE_SHORTCODES, self::CODE_PARTIAL, self::CODE_PARTIAL_KEPT], true)) ? $entry['code'] : self::CODE_TEMPORARY,
            'text' => isset($entry['text']) ? (string) $entry['text'] : '',
            'time' => isset($entry['time']) ? (int) $entry['time'] : 0,
        ];
        if ($clean['code'] === self::CODE_CREDITS && !empty($entry['trial'])) {
            // The sign of a free trial and its plan page (an entry of before 20.10.2026 has neither); the page is checked again here.
            $clean['trial'] = true;
            $clean['link']  = self::plan_link(isset($entry['link']) ? $entry['link'] : '');
        }
        return $clean;
    }

    /**
 * The metas of the languages that a post has: language code => meta key. Read from the metas of the
 * post that are in memory anyway (WordPress loads them all at the first read).
 *
 * @param int $source_id The source post.
 * @return array<string,string>
 */
    private static function language_meta_keys($source_id) {
        $found = [];
        foreach (array_keys((array) get_post_meta((int) $source_id)) as $key) {
            if (!is_string($key) || strpos($key, self::LANG_META_PREFIX) !== 0) {
                continue;
            }
            $lang = substr($key, strlen(self::LANG_META_PREFIX));
            if (self::lang_meta_key($lang) !== '') {
                $found[$lang] = $key;
            }
        }
        return $found;
    }

    /**
 * Move the entries of the old single meta into the metas of their languages, and remove it. An entry
 * is added only for a language that has no meta yet (add_post_meta with $unique), so that what a job
 * wrote after the old meta was made is never replaced by it. Nothing is written when there is no old meta.
 *
 * @param int $source_id The source post.
 * @return bool Whether there was an old meta.
 */
    private static function migrate_old_meta($source_id) {
        $old = get_post_meta((int) $source_id, self::META_KEY, true);
        if ($old === '' || $old === false || $old === null) {
            return false;
        }
        if (is_array($old)) {
            foreach ($old as $lang => $entry) {
                $meta_key = is_string($lang) ? self::lang_meta_key($lang) : '';
                $clean    = self::well_formed($entry);
                if ($meta_key !== '' && $clean !== null) {
                    add_post_meta((int) $source_id, $meta_key, $clean, true);
                }
            }
        }
        delete_post_meta((int) $source_id, self::META_KEY);
        return true;
    }

    /**
 * Remove the entry of one language (its translation has appeared). Only the meta of this language goes;
 * nothing is written when there is no such entry. An old single meta, if the post still has one, is moved
 * first (migrate_old_meta), so that the language does not come back from it.
 *
 * @param int $source_id The source post.
 * @param string $lang The language.
 */
    public static function clear($source_id, $lang) {
        $source_id = (int) $source_id;
        $meta_key  = self::lang_meta_key((string) $lang);
        if ($source_id <= 0 || $meta_key === '') {
            return;
        }

        self::migrate_old_meta($source_id);
        if (get_post_meta($source_id, $meta_key, true) !== '') {
            delete_post_meta($source_id, $meta_key);
        }
    }

    /**
 * Remove every entry of one source post: the old single meta and the meta of every language.
 *
 * @param int $source_id The source post.
 */
    public static function clear_all($source_id) {
        $source_id = (int) $source_id;
        delete_post_meta($source_id, self::META_KEY);
        foreach (self::language_meta_keys($source_id) as $meta_key) {
            delete_post_meta($source_id, $meta_key);
        }
    }

    /**
 * Two posts have just been linked as translations of each other: whichever of them is a
 * source with an entry for the language of the other has no failure to show any more.
 *
 * @param int $post_id_1 One post.
 * @param int $post_id_2 The other.
 */
    public static function on_linked($post_id_1, $post_id_2) {
        $pairs = [[(int) $post_id_1, (int) $post_id_2], [(int) $post_id_2, (int) $post_id_1]];
        foreach ($pairs as $pair) {
            list($source_id, $other_id) = $pair;
            if ($source_id <= 0 || $other_id <= 0) {
                continue;
            }
            $entries = self::get($source_id);
            if (!$entries) {
                continue;
            }
            $lang = (string) get_post_meta($other_id, '_langforge_language', true);
            if ($lang !== '' && isset($entries[$lang])) {
                self::clear($source_id, $lang);
            }
        }
    }

    // ------------------------------------------------------------------ the stub draft

    /**
 * Take the fingerprint of a draft that has just been queued for machine translation.
 *
 * A failed job may delete the draft only while nobody has worked on it: the fingerprint of the
 * moment of the queue (title, content, excerpt and the time of the last save) is what "nobody
 * has" is measured against. The time is in it so that a draft saved again with the same text
 * (a picture set, a category ticked) counts as touched too.
 *
 * @param int $target_id The draft.
 */
    public static function stamp_stub($target_id) {
        $post = get_post((int) $target_id);
        if (!$post) {
            return;
        }
        update_post_meta((int) $target_id, self::STUB_META_KEY, self::fingerprint($post));
    }

    /**
 * Whether a draft is still the stub that was queued and nobody has worked on: the one thing a
 * background job may write machine text into, or delete when the translation fails. When in
 * doubt it is not a stub: a draft a person wrote in is never touched.
 *
 * It is a draft (not a published, pending or private post), and it is as it was when it was
 * queued: with a fingerprint, the same title, text, excerpt and time of the last save; without
 * one (queued by an older version, or by another route), still the copy of its source. And
 * nobody is at it now: no edit lock younger than the window of wp_check_post_lock, and no
 * autosave newer than the draft (a user who is not its author types into an autosave and leaves
 * the row as it is).
 *
 * The row is read afresh. The job calls this after a minute-long call to the translation
 * service, and the process still holds the row it read before that call.
 *
 * @param int $target_id The draft.
 * @param int $source_id Its source post.
 * @return bool
 */
    public static function is_untouched_stub($target_id, $source_id) {
        $target_id = (int) $target_id;
        clean_post_cache($target_id);
        $target = get_post($target_id);
        if (!$target || !isset($target->post_status) || $target->post_status !== 'draft') {
            return false;
        }
        if (self::is_open_in_an_editor($target_id) || self::has_newer_autosave($target)) {
            return false;
        }

        $stamp = get_post_meta($target_id, self::STUB_META_KEY, true);
        if (is_string($stamp) && $stamp !== '') {
            return hash_equals($stamp, self::fingerprint($target));
        }

        $source = get_post((int) $source_id);
        if (!$source) {
            return false;
        }
        return self::has_the_text_of($target, $source);
    }

    /**
 * Whether somebody has the post open in an editor: its edit lock ("time:user") is younger than
 * the window of wp_check_post_lock (150 seconds; the same filter).
 *
 * @param int $post_id The post.
 * @return bool
 */
    private static function is_open_in_an_editor($post_id) {
        $lock = get_post_meta($post_id, '_edit_lock', true);
        if (!is_string($lock) || $lock === '') {
            return false;
        }
        $parts  = explode(':', $lock);
        $time   = (int) $parts[0];
        $window = (int) apply_filters('wp_check_post_lock_window', 150); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own filter: the window core's wp_check_post_lock uses.

        return $time > time() - $window;
    }

    /**
 * Whether the draft has an autosave (of any user) newer than the draft itself. An autosave that
 * does not say when it was made counts as newer.
 *
 * @param object $draft The draft row.
 * @return bool
 */
    private static function has_newer_autosave($draft) {
        $autosave = wp_get_post_autosave((int) $draft->ID);
        if (!$autosave) {
            return false;
        }
        $saved = (string) (isset($autosave->post_modified_gmt) ? $autosave->post_modified_gmt : '');

        return $saved === '' || $saved > (string) (isset($draft->post_modified_gmt) ? $draft->post_modified_gmt : '');
    }

    /**
 * Whether a post has the title, text and excerpt of another (a copy). They are compared in their canonical form
 * (LANGFORGE_Partial_Translation::print_of_texts, Q228 round 8): a copy an author saved without an edit went through kses (an
 * iframe, an attribute of an event out, a bare `&` made `&amp;`), and a copy saved from the classic editor lost its <p>; each is
 * still the copy. A word or a link changed by hand makes it not one. Without the class, the same strings.
 *
 * @param object $post A post row.
 * @param object $other Another.
 * @return bool
 */
    private static function has_the_text_of($post, $other) {
        if (class_exists('LANGFORGE_Partial_Translation')) {
            return LANGFORGE_Partial_Translation::print_of_texts($post) === LANGFORGE_Partial_Translation::print_of_texts($other);
        }
        return (string) $post->post_title === (string) $other->post_title
            && (string) $post->post_content === (string) $other->post_content
            && (string) (isset($post->post_excerpt) ? $post->post_excerpt : '') === (string) (isset($other->post_excerpt) ? $other->post_excerpt : '');
    }

    /**
 * A post has moved into "publish". When it is a translation of a post that has a failure entry
 * for its language, the entry goes - but only when what went live is a translation. A draft that
 * is still the copy of the source (the failure left it as it was) goes live in the language of
 * the source, and the failure is still news.
 *
 * @param string $new_status The status it moves into.
 * @param string $old_status The status it was in.
 * @param object $post The post.
 */
    public static function on_status_change($new_status, $old_status, $post) {
        if ($new_status !== 'publish' || $old_status === 'publish' || !is_object($post) || empty($post->ID)) {
            return;
        }
        $lang = (string) get_post_meta((int) $post->ID, '_langforge_language', true);
        if ($lang === '' || !class_exists('LANGFORGE_Post_Translation')) {
            return;
        }

        foreach ((array) LANGFORGE_Post_Translation::instance()->get_translations((int) $post->ID) as $other_id) {
            $other_id = (int) $other_id;
            if ($other_id <= 0 || $other_id === (int) $post->ID) {
                continue;
            }
            $entries = self::get($other_id);
            if (!isset($entries[$lang])) {
                continue;
            }
            $other = get_post($other_id);
            if ($other && self::has_the_text_of($post, $other)) {
                continue;
            }
            self::clear($other_id, $lang);
        }
    }

    /**
 * @param object $post A post row.
 * @return string
 */
    private static function fingerprint($post) {
        return md5(implode("\x1f", [
            (string) ($post->post_title ?? ''),
            (string) ($post->post_content ?? ''),
            (string) ($post->post_excerpt ?? ''),
            (string) ($post->post_modified_gmt ?? ''),
        ]));
    }

    // ------------------------------------------------------------------ the Translations box

    /**
 * The mark of the Language column: the "!", and the reason as text a screen reader reads (the
 * title of the mark is not read, and the "!" is hidden from it).
 *
 * It is printed at a language without a draft (nothing to try again: create the draft, then its AI button) and
 * on the link of a draft that was kept, next to its Retry button, where "Try again" is true.
 *
 * @param string $code The code of an entry.
 * @param bool $has_draft Whether the language has a draft (a translation post) now.
 * @param bool $trial Whether the entry is a free trial's credit shortage (its own words).
 * @return string HTML, escaped.
 */
    public static function mark_html($code, $has_draft = false, $trial = false) {
        $text = $has_draft ? self::reason_text($code, $trial) : self::reason_text_without_draft($code, $trial);
        return self::MARK_HTML . '<span class="screen-reader-text">' . esc_html($text) . '</span>';
    }

    /**
 * The note at an empty language of the Translations box, next to its create button.
 *
 * @param array{code:string,trial?:bool} $entry An entry of get.
 * @return string HTML, escaped.
 */
    public static function note_html($entry) {
        $text = self::reason_text_without_draft(isset($entry['code']) ? $entry['code'] : '', !empty($entry['trial']));
        return '<span class="lf-failure-note">' . esc_html($text) . '</span>';
    }

    // ------------------------------------------------------------------ the notice

    /**
 * The notice. On a screen of Lang Forge it names the posts of the whole site (up to five, then
 * "and N more"); on the edit screen of a source post it names that post's own languages. It is
 * not printed anywhere else, and only for those who may act on it.
 */
    public static function render_notice() {
        $scope = self::notice_scope();
        if ($scope === null || !self::can_manage($scope)) {
            return;
        }

        $languages = self::active_languages();
        $items     = $scope > 0 ? self::items_of_post($scope, $languages) : self::items_of_site($languages);
        if (!$items) {
            return;
        }

        $shown   = array_slice($items, 0, self::NOTICE_LIMIT);
        $more    = count($items) - count($shown);
        $drafts  = self::languages_with_a_draft($shown);
        // Two kinds of credit shortage, each with its own way on: an empty account buys credits, a free trial chooses a plan
        // (on the page the server named; none named, no button).
        $credits   = false;
        $plan_link = '';
        foreach ($items as $item) {
            if ($item['code'] !== self::CODE_CREDITS) {
                continue;
            }
            if (!empty($item['trial'])) {
                if ($plan_link === '' && !empty($item['link'])) {
                    $plan_link = $item['link'];
                }
            } else {
                $credits = true;
            }
        }

        echo '<div class="notice notice-warning langforge-translate-failures">';
        echo '<p><strong>' . esc_html__('Automatic translation did not finish for:', 'langforge') . '</strong></p>';
        echo '<ul class="langforge-translate-failures__list">';
        foreach ($shown as $item) {
            $title = esc_html($item['title']);
            if ($scope === 0 && class_exists('LANGFORGE_Post_Translation')) {
                $title = LANGFORGE_Post_Translation::edit_link_html($item['post_id'], $title);
            }
            $reason = $item['reason'];
            if (in_array($item['code'], [self::CODE_PARTIAL, self::CODE_PARTIAL_KEPT], true) && !isset($drafts[$item['post_id'] . ':' . $item['lang']])) {
                // No draft to retry: "Try again" would send a person to a button that is not there.
                $reason = self::reason_text_without_draft($item['code']);
            }
            echo '<li class="langforge-translate-failures__item">'
                . wp_kses_post($title)
                . ' (' . esc_html($item['language']) . ') &mdash; ' . esc_html($reason)
                . '</li>';
        }
        if ($more > 0) {
            /* translators: %d: how many more posts/languages were not translated. */
            echo '<li class="langforge-translate-failures__more">' . esc_html(sprintf(__('and %d more', 'langforge'), $more)) . '</li>';
        }
        echo '</ul>';

        echo '<div class="langforge-translate-failures__actions">';
        // The page of the link is for those who manage the site; an editor is told, and not sent to a page she cannot open.
        if ($credits && current_user_can('manage_options')) {
            // Where credits are bought: the one page, not a Lang Forge screen from which the way is one step longer.
            echo '<a class="button button-primary" href="' . esc_url(self::BUY_CREDITS_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Buy credits', 'langforge') . '</a> ';
        }
        if ($plan_link !== '' && current_user_can('manage_options')) {
            // A trial's way on is the server's plan page (checked at record time and again when read), not the credits page.
            echo '<a class="button button-primary" href="' . esc_url($plan_link) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Choose a plan', 'langforge') . '</a> ';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="langforge-translate-failures__dismiss">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::DISMISS_ACTION) . '" />';
        if ($scope > 0) {
            echo '<input type="hidden" name="post_id" value="' . esc_attr((string) $scope) . '" />';
        }
        // "Dismiss" clears what this notice shows, and nothing else: the entries it names, not every entry of the site.
        foreach ($shown as $item) {
            echo '<input type="hidden" name="entries[]" value="' . esc_attr($item['post_id'] . ':' . $item['lang']) . '" />';
        }
        wp_nonce_field(self::nonce_action($scope), '_wpnonce');
        echo '<button type="submit" class="button">' . esc_html__('Dismiss', 'langforge') . '</button>';
        echo '</form>';
        echo '</div>';
        echo '</div>';
    }

    /**
 * Which of the rows of the notice that failed with a partial answer have a draft now ("Try again" is true of a
 * draft, the way on for a language without one is to create it). Only those rows are asked about, and the posts
 * of all of them in one query (the translations of a set of posts are loaded together); a list with no partial
 * answer in it asks nothing.
 *
 * @param array<int,array{post_id:int,lang:string,code:string}> $items Rows of the notice.
 * @return array<string,true> "post:lang" => true for the rows that have a draft.
 */
    private static function languages_with_a_draft($items) {
        $post_ids = [];
        foreach ($items as $item) {
            if (in_array($item['code'], [self::CODE_PARTIAL, self::CODE_PARTIAL_KEPT], true)) {
                $post_ids[(int) $item['post_id']] = (int) $item['post_id'];
            }
        }
        if (!$post_ids || !class_exists('LANGFORGE_Post_Translation')) {
            return [];
        }

        $translator = LANGFORGE_Post_Translation::instance();
        $translator->preload_translations(array_values($post_ids));

        $drafts = [];
        foreach ($items as $item) {
            if (in_array($item['code'], [self::CODE_PARTIAL, self::CODE_PARTIAL_KEPT], true) && isset($translator->get_translations($item['post_id'])[$item['lang']])) {
                $drafts[$item['post_id'] . ':' . $item['lang']] = true;
            }
        }
        return $drafts;
    }

    /**
 * The name of the transient that flags the page $post_id for the user $user_id (see flag_created).
 *
 * @param int $post_id The page "Create + AI translate" made.
 * @param int $user_id The person who pressed the button.
 * @return string
 */
    public static function created_flag_name($post_id, $user_id) {
        return 'langforge_ai_failed_' . (int) $post_id . '_' . (int) $user_id;
    }

    /**
 * Flags that the AI did not translate the page $post_id that the logged-in person made with "Create + AI
 * translate": the one-time flag that render_created_notice takes. It is for this page and this person
 * alone, lives CREATED_FLAG_TTL seconds, and says why: CODE_SHORTCODES, CODE_CREDITS, and for anything else
 * CREATED_OTHER. Flagging the page again replaces the reason. A credit shortage of a free trial says so (and where
 * the server sent it to choose a plan), so that the notice does not tell it to buy credits.
 *
 * @param int $post_id The page.
 * @param string $reason The reason (any other string is the plain failure, CREATED_OTHER).
 * @param array|null $data The data of the client's error for a credit shortage (`trial`, `link`); read for CODE_CREDITS only.
 */
    public static function flag_created($post_id, $reason, $data = null) {
        $reason = in_array($reason, [self::CODE_SHORTCODES, self::CODE_CREDITS], true) ? $reason : self::CREATED_OTHER;
        $trial  = $reason === self::CODE_CREDITS ? self::trial_of($data) : null;
        set_transient(
            self::created_flag_name($post_id, get_current_user_id()),
            $trial === null ? $reason : ['reason' => $reason, 'trial' => true, 'link' => $trial['link']],
            self::CREATED_FLAG_TTL
        );
    }

    /**
 * Takes the flag of flag_created back (the translation came through after all).
 *
 * @param int $post_id The page.
 */
    public static function unflag_created($post_id) {
        delete_transient(self::created_flag_name($post_id, get_current_user_id()));
    }

    /**
 * The reason in the flag of the page for the logged-in person, and the flag is gone: it is shown once.
 *
 * @param int $post_id The page.
 * @return array{reason:string,trial:bool,link:string} The reason is CODE_SHORTCODES, CODE_CREDITS or CREATED_OTHER, and '' when
 * there is no flag or it holds nothing known; the page is the trial's plan page ('' when none).
 */
    private static function take_created_flag($post_id) {
        $name  = self::created_flag_name($post_id, get_current_user_id());
        $value = get_transient($name);
        $none  = ['reason' => '', 'trial' => false, 'link' => ''];
        if ($value === false) {
            return $none;
        }
        delete_transient($name);
        $reason = is_array($value) ? (isset($value['reason']) ? $value['reason'] : '') : $value;
        if (!is_string($reason) || !in_array($reason, [self::CODE_SHORTCODES, self::CODE_CREDITS, self::CREATED_OTHER], true)) {
            return $none;
        }
        $trial = is_array($value) && $reason === self::CODE_CREDITS && !empty($value['trial']);
        return [
            'reason' => $reason,
            'trial'  => $trial,
            'link'   => $trial ? self::plan_link(isset($value['link']) ? $value['link'] : '') : '',
        ];
    }

    /**
 * The notice on the edit screen of a page that "Create + AI translate" made and the AI did not translate.
 *
 * That button makes the page (a copy of the source) and asks the AI to translate it; when the AI fails,
 * the page stays, in the language of the source, and the toast that said so goes away with the page it
 * was on, because the button then leaves for the edit screen. The failure record of this class is kept on
 * the SOURCE post and is not on the screen of the page that was made. What carries the failure there is the
 * flag that the server left when it saw the AI fail (flag_created: this page, this person, minutes), and
 * the notice prints the text of the reason in the flag and takes the flag, so it is shown once. The mark
 * CREATED_ARG that the button adds to the address only asks to look for the flag; a mark without a flag
 * (an address typed in, or sent by somebody else) prints nothing, and nothing of the address is printed.
 * It is for the edit screen of a post its reader may edit, and for nothing else.
 */
    public static function render_created_notice() {
        if (!isset($_GET[self::CREATED_ARG]) || !is_string($_GET[self::CREATED_ARG])) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read only; the value is only asked to be one of three words, it is never printed and never picks the text.
            return;
        }
        $mark = sanitize_key(wp_unslash($_GET[self::CREATED_ARG])); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above.
        if (!in_array($mark, [self::CODE_SHORTCODES, self::CODE_CREDITS, self::CREATED_OTHER], true)) {
            return;
        }

        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen || !isset($screen->base) || $screen->base !== 'post') {
            return;
        }
        $post = get_post();
        if (!$post || empty($post->ID) || !current_user_can('edit_post', (int) $post->ID)) {
            return;
        }

        // The flag decides, not the mark: no flag of this page for this person, no notice.
        $flag   = self::take_created_flag((int) $post->ID);
        $reason = $flag['reason'];
        if ($reason === '') {
            return;
        }

        $why = $reason === self::CREATED_OTHER
            ? __('The AI translation did not finish. Press AI Translate to try again.', 'langforge')
            : self::reason_text($reason, $flag['trial']);

        echo '<div class="notice notice-warning is-dismissible langforge-translate-failures langforge-translate-failures--created">';
        echo '<p><strong>' . esc_html__('This page was created, but the AI did not translate it.', 'langforge') . '</strong> '
            . esc_html($why) . '</p>';
        if ($reason === self::CODE_CREDITS && $flag['trial']) {
            // A free trial is sent to the plan page the server named, under its own label; none named, only the words.
            if ($flag['link'] !== '' && current_user_can('manage_options')) {
                echo '<p><a class="button button-primary" href="' . esc_url($flag['link']) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Choose a plan', 'langforge') . '</a></p>';
            }
        } elseif ($reason === self::CODE_CREDITS && current_user_can('manage_options')) {
            // The toast of "Create + AI translate" has already left for this screen: the button goes to where credits are bought, not to a screen from which the way is one step longer.
            echo '<p><a class="button button-primary" href="' . esc_url(self::BUY_CREDITS_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Buy credits', 'langforge') . '</a></p>';
        }
        echo '</div>';
    }

    /**
 * Adds the argument of render_created_notice to the arguments WordPress takes off the address of an
 * admin screen once it is open (the filter removable_query_args).
 *
 * @param mixed $args The list so far.
 * @return array
 */
    public static function removable_args($args) {
        $args   = is_array($args) ? $args : [];
        $args[] = self::CREATED_ARG;
        return $args;
    }

    /**
 * "Dismiss": clears the entries the notice showed - the ones its form names, one "post:language"
 * each - and goes back. A POST request only. On the edit screen of a post it clears entries of
 * that post only; on a Lang screen, those of any post, but never an entry the form does not name
 * (those after the fifth, and the posts the notice never read, stay).
 */
    public static function handle_dismiss() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with a constant, never used.
        if ($method !== 'POST') {
            wp_die(esc_html__('Permission denied.', 'langforge'), '', ['response' => 405]);
        }

        $post_id = isset($_POST['post_id']) ? absint(wp_unslash($_POST['post_id'])) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is checked on the next line, and its action names this post id.

        check_admin_referer(self::nonce_action($post_id));
        if (!self::can_manage($post_id)) {
            wp_die(esc_html__('Permission denied.', 'langforge'), '', ['response' => 403]);
        }

        foreach (self::posted_entries($post_id) as $entry_post => $languages) {
            foreach ($languages as $lang) {
                self::clear($entry_post, $lang);
            }
        }

        $back = wp_get_referer();
        wp_safe_redirect($back ? $back : admin_url('admin.php?page=langforge-settings'));
        exit;
    }

    /**
 * The entries the Dismiss form names: "post:language" pairs, anything else is left out.
 *
 * @param int $post_id The post of the edit screen the button is on, 0 on a Lang screen.
 * @return array<int,string> post id => languages. On an edit screen only that post.
 */
    private static function posted_entries($post_id) {
        $raw = isset($_POST['entries']) ? wp_unslash($_POST['entries']) : []; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- the nonce was checked by the caller; every value is matched against a pattern below.
        if (!is_array($raw)) {
            return [];
        }

        $found = [];
        foreach ($raw as $value) {
            if (!is_string($value) || !preg_match('/^(\d+):([A-Za-z0-9_-]+)$/', $value, $m)) {
                continue;
            }
            $entry_post = absint($m[1]);
            if ($entry_post <= 0 || ($post_id > 0 && $entry_post !== (int) $post_id)) {
                continue;
            }
            $found[$entry_post][$m[2]] = $m[2];
        }
        return array_map('array_values', $found);
    }

    /**
 * Where the notice belongs on this screen.
 *
 * @return int|null null: not here. 0: a screen of Lang Forge (every post). A post id: the edit screen of that post.
 */
    private static function notice_scope() {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        if (!$screen) {
            return null;
        }

        $id = isset($screen->id) ? (string) $screen->id : '';
        if (strpos($id, 'langforge') !== false || strpos($id, 'lang-forge') !== false) {
            return 0;
        }
        if (isset($screen->base) && $screen->base === 'post') {
            $post = get_post();
            return $post && !empty($post->ID) ? (int) $post->ID : null;
        }
        return null;
    }

    /**
 * Whether the current user may see the notice and press its button: for the screens of Lang
 * Forge, those who manage the site; for the edit screen of a post, those who may edit it.
 *
 * @param int $post_id 0 for the whole site.
 * @return bool
 */
    private static function can_manage($post_id) {
        return $post_id > 0 ? current_user_can('edit_post', $post_id) : current_user_can('manage_options');
    }

    /** The nonce of the button: one per post, 0 for the whole site. */
    private static function nonce_action($post_id) {
        return self::DISMISS_ACTION . '_' . (int) $post_id;
    }

    /**
 * @param array<string,array> $languages The active languages.
 * @return array<int,array{post_id:int,title:string,lang:string,language:string,code:string,trial:bool,link:string,reason:string}>
 */
    private static function items_of_site($languages) {
        $types = 'any';
        if (class_exists('LANGFORGE_Core') && method_exists('LANGFORGE_Core', 'get_translatable_post_types')) {
            $types = (array) LANGFORGE_Core::get_translatable_post_types();
        }

        $ids = get_posts([
            'post_type'        => $types,
            'post_status'      => 'any',
            // The meta of any language, or the old single meta: one clause (one join), so that a post that has both is
            // found once. The pattern is the two forms and nothing near them (is_entry_meta_key).
            'meta_query'       => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one key pattern, only on a screen of Lang Forge.
                [
                    'key'         => '^' . self::META_KEY . '$|^' . self::LANG_META_PREFIX . '.+$',
                    'compare_key' => 'REGEXP',
                ],
            ],
            'fields'           => 'ids',
            'posts_per_page'   => self::SCAN_LIMIT,
            'orderby'          => 'ID',
            'order'            => 'DESC',
            'no_found_rows'    => true,
        ]);

        // The posts and their meta in one go: without it, every post of the list is a query of its own.
        $ids = array_map('intval', (array) $ids);
        if ($ids && function_exists('_prime_post_caches')) {
            _prime_post_caches($ids, false, true);
        }

        $items = [];
        foreach ($ids as $id) {
            $items = array_merge($items, self::items_of_post($id, $languages));
        }
        return $items;
    }

    /**
 * @param int $post_id A source post.
 * @param array<string,array> $languages The active languages.
 * @return array<int,array{post_id:int,title:string,lang:string,language:string,code:string,trial:bool,link:string,reason:string}>
 */
    private static function items_of_post($post_id, $languages) {
        $post = get_post($post_id);
        if (!$post || (isset($post->post_status) && $post->post_status === 'trash')) {
            return [];
        }

        $title = (string) get_the_title($post_id);
        if ($title === '') {
            $title = '#' . $post_id;
        }

        $items = [];
        foreach (self::get($post_id) as $lang => $entry) {
            // A language that is no longer active cannot be retried from anywhere.
            if ($languages && !isset($languages[$lang])) {
                continue;
            }
            $items[] = [
                'post_id'  => $post_id,
                'title'    => $title,
                'lang'     => (string) $lang,
                'language' => self::language_label($lang, $languages),
                'code'     => $entry['code'],
                'trial'    => !empty($entry['trial']),
                'link'     => isset($entry['link']) ? (string) $entry['link'] : '',
                'reason'   => self::reason_text($entry['code'], !empty($entry['trial'])),
            ];
        }
        return $items;
    }

    /** @return array<string,array> The active languages, code => info. */
    private static function active_languages() {
        if (!class_exists('LANGFORGE_Core')) {
            return [];
        }
        return (array) LANGFORGE_Core::instance()->get_active_languages();
    }

    /**
 * @param string $code A language code.
 * @param array<string,array> $languages The active languages.
 * @return string Its name in its own language, or the code.
 */
    private static function language_label($code, $languages) {
        $info = isset($languages[$code]) ? (array) $languages[$code] : [];
        if (!empty($info['native_name'])) {
            return (string) $info['native_name'];
        }
        if (!empty($info['name'])) {
            return (string) $info['name'];
        }
        return strtoupper($code);
    }
}
