<?php
/**
 * The parts of an AI translation that came back, kept for a second try.
 *
 * The service charges for every request that works. A post is translated in several (its title with the excerpt,
 * every piece of its text), and when one of them fails the whole translation fails and nothing is written. What
 * came back was paid for, so it is kept here (a transient, TTL seconds) and the next try - the queue, the Retry
 * button - asks only for what failed. The one who asked drops the parts when the translation is done (forget),
 * and does not keep a part that came back damaged: this is a cache of answers, not a judge of them.
 *
 * It sends nothing anywhere and knows nothing of the service: the translation code of Free (the AI button) and the
 * client of the service (the copy in the Pro add-on) both use it.
 */
if (!defined('ABSPATH')) exit;

class LANGFORGE_Part_Cache {

    /** How long (seconds) a part that came back is kept: a day, as long as the idempotency key of the layer. */
    const TTL    = 86400;
    /** Like every other transient of the plugin (`langforge_…`): uninstall.php sweeps that family, and never the bare `lf_`. */
    const PREFIX = 'langforge_aipart_';

    /**
 * The name under which a part is kept: everything the answer depends on. The kind of request, the pair of
 * languages, whatever else changes the translation (the glossary sent with it, the model) and the exact text that
 * went out (after the shortcodes were hidden); another text, language, glossary or model is another part. The
 * place of a piece in a long text ("part 2 of 5") is not in it: it does not change what a text is translated
 * to, and a post edited between two tries then keeps the pieces it did not touch.
 *
 * @param string $kind 'meta' (title and excerpt), 'chunk' (a piece of the content), 'title', 'content', 'excerpt'.
 * @param string $source_lang
 * @param string $target_lang
 * @param string $sent The text that goes out.
 * @param mixed $extra Anything else the answer depends on.
 * @return string
 */
    public static function key($kind, $source_lang, $target_lang, $sent, $extra = '') {
        return self::PREFIX . md5(serialize([(string) $kind, (string) $source_lang, (string) $target_lang, $extra, (string) $sent]));
    }

    /** What is kept under this name, or null. The caller checks that it is what it expects. */
    public static function get($key) {
        $value = get_transient($key);
        return $value === false ? null : $value;
    }

    /** Keep a part that came back (only what came back: the failed ones are not kept). */
    public static function put($key, $value) {
        set_transient($key, $value, self::TTL);
    }

    /** Drop the parts of a translation that is over (or refused): $keys is a list of names. */
    public static function forget(array $keys) {
        foreach ($keys as $key) {
            delete_transient($key);
        }
    }
}
