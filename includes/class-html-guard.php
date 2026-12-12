<?php
/**
 * The one cleaning of text that came from outside (an AI answer, an import file, the frontend editor) before it is saved
 * into a page.
 *
 * WordPress filters a save only for a user without unfiltered_html; an administrator is not filtered, so the text goes in as
 * it is. For that user this class lets through what the source text of the same page already holds and nothing new:
 * - every tag and attribute of the text must be one WordPress allows in a post (wp_kses_allowed_html('post')) or one the
 * source has, an attribute of the second kind only with the very value it has in the source (on* handlers included);
 * - a script, style or iframe block stays only if the same block, byte for byte, is in the source;
 * - the protocols are the standard ones (wp_allowed_protocols): javascript: and data: never get through, whatever the
 * spelling (entities, tabs, line breaks), because wp_kses decides on the parsed attribute, not on a pattern.
 * Sets, not counts: one handler or one block the source has does not pay for another one the answer made up.
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_Html_Guard {

    /** Blocks whose content is code or a frame: kept only as a whole, and only if the source has the same one. */
    const BLOCK_RE = '~<(script|style|iframe)\b(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>.*?</\1\s*>~is';

    /** A start tag: name and the attribute text. */
    const TAG_RE = '~<([a-zA-Z][a-zA-Z0-9:-]*)((?:"[^"]*"|\'[^\']*\'|[^>"\'])*)>~';

    /**
 * @param mixed $text The incoming text.
 * @param string|null $source The text it replaces or translates (what the page already holds).
 * @param bool $user_can_unfiltered Whether the current user has unfiltered_html.
 * @return mixed The cleaned text; what is not a string comes back as it came.
 */
    public static function clean_untrusted($text, $source = null, $user_can_unfiltered = false) {
        if (!is_string($text)) {
            return $text;
        }
        if (!$user_can_unfiltered) {
            return wp_kses_post($text);
        }

        $source = is_string($source) ? $source : '';

        // Text without a single tag has nothing to filter; kses would only rewrite its entities (& -> &amp;).
        if (strpos($text, '<') === false) {
            return wp_kses_no_null($text);
        }

        // 1. The blocks of the source, whole. In the text each of them is taken out for the filter and put back after it.
        $known_blocks = [];
        if (preg_match_all(self::BLOCK_RE, $source, $m)) {
            $known_blocks = array_flip($m[0]);
        }
        $marker = '[lfblk-' . bin2hex(random_bytes(8)) . '-';
        $kept   = [];
        $text   = preg_replace_callback(self::BLOCK_RE, function ($found) use (&$kept, $known_blocks, $marker) {
            if (!isset($known_blocks[$found[0]])) {
                return '';
            }
            $kept[] = $found[0];
            return $marker . (count($kept) - 1) . ']';
        }, $text);
        if (!is_string($text)) {
            return '';
        }

        // 2. What WordPress allows in a post, plus the tags and the attribute+value pairs of the source (outside its blocks).
        $allowed = wp_kses_allowed_html('post');
        $pairs   = [];
        $plain   = preg_replace(self::BLOCK_RE, '', $source);
        if (is_string($plain) && preg_match_all(self::TAG_RE, $plain, $tags, PREG_SET_ORDER)) {
            foreach ($tags as $tag) {
                $name = strtolower($tag[1]);
                if (in_array($name, ['script', 'style', 'iframe'], true)) {
                    continue;
                }
                if (!isset($allowed[$name])) {
                    $allowed[$name] = [];
                }
                foreach (wp_kses_hair($tag[2], wp_allowed_protocols()) as $attr) {
                    $attr_name = strtolower($attr['name']);
                    if (isset($allowed[$name][$attr_name])) {
                        continue; // WordPress allows it with any value already.
                    }
                    $pairs[$name][$attr_name][$attr['value']] = true;
                }
            }
        }
        foreach ($pairs as $name => $attrs) {
            foreach ($attrs as $attr_name => $values) {
                $allowed[$name][$attr_name] = [
                    'value_callback' => function ($value) use ($values) {
                        return isset($values[$value]);
                    },
                ];
            }
        }

        $clean = wp_kses($text, $allowed, wp_allowed_protocols());

        foreach ($kept as $i => $block) {
            $clean = str_replace($marker . $i . ']', $block, $clean);
        }
        return $clean;
    }
}
