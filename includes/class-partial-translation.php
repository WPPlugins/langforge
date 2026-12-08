<?php
/**
 * A translation that stopped for lack of credits keeps what was paid for (Q228).
 *
 * When the credits of the account end in the middle of an AI translation, the parts that came back were paid for.
 * They are written into the translation, which stays a DRAFT and is marked here as partial: the parts that did not
 * come back stay in the text of the original. "Finish translation" runs the translation again; it pays for the
 * missing parts only (the paid ones are put back into the cache of parts from the copy kept here, so that this holds
 * after the cache has expired too).
 *
 * _langforge_partial (post meta of the translation) ['done' => int, 'total' => int, 'need' => int|null, 'time' => int,
 * 'via' => 'single'|'bulk', 'print' => string, 'print_uncut' => string]
 * (a mark without 'via' is of the single path; 'print' and
 * 'print_uncut' are the fingerprints of the title, the body and the
 * excerpt as they were written, in the canonical form and in the form
 * without kses, see edited; a mark of round 7 has no 'print_uncut')
 * _langforge_partial_pieces (post meta of the translation) cache key of LANGFORGE_Part_Cache => the part as the cache holds it
 * _langforge_partial_held (post meta of the translation) ['via', 'done', 'total', 'time']: paid parts kept for a translation
 * that is not marked (it is live, or was changed while the AI worked)
 *
 * 'via' is the path that asked for the parts: the AI button of one post ('single': the title, the body and the excerpt one
 * request each) or the bulk path of the Pro add-on ('bulk': the title and the excerpt in one request, the body in its own
 * pieces). The cache keys of the two paths differ, so a translation is finished by the path that started it (see
 * LANGFORGE_Post_Translation::run_ai_translation).
 *
 * A translation that is already live (published, scheduled, private) is never written with half a translation: its
 * paid parts are only kept (hold), and the person is told that nothing was changed on it.
 *
 * While the mark stands and "Finish translation" can be used (finish_available: the AI is on, the original is there and
 * linked, and for a mark of the bulk path the add-on can finish it), the translation cannot be published, by any way (button,
 * quick edit, REST, bulk edit, wp_publish_post): guard_publish and on_status_change keep it a draft (a pending one stays
 * pending) and say why on the next screen. When "Finish translation" cannot be used, nothing is blocked: the strip says that
 * part of the text is in the original language, and the mark goes when the translation is published or loses its original
 * (the paid parts stay kept). The mark goes when the translation is complete (clear, called by the translation that
 * translated every part), or when the person says it is complete ("Mark as complete", ajax_complete: it was finished by hand).
 *
 * A partial translation a person has edited since its paid parts were written (edited: its title, body, excerpt or a field
 * the finish writes over is not what was written) is not written into again by any way of finishing it ("Finish translation",
 * "Resume" of a bulk run, a job of the queue): a mixed body would put the parts they translated by hand back into the language of the original. Nothing is asked
 * and nothing is written; they are told so, and that "Mark as complete" is the way to publish what they finished by hand.
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-part-cache.php';

class LANGFORGE_Partial_Translation {

    const META        = '_langforge_partial';
    const PIECES_META = '_langforge_partial_pieces';
    const HELD_META   = '_langforge_partial_held';

    /** The paths that ask for the parts (see the head of the file). */
    const VIA_SINGLE = 'single';
    const VIA_BULK   = 'bulk';

    /** @var array<int,true> The translations whose publication on_status_change turned back in this request. */
    private static $turned_back = [];

    /** Transient (per user) that tells the next screen that a publication was turned back into a draft. */
    const BLOCKED_PREFIX = 'langforge_partial_blocked_';

    /** Hooks the guard and the notice. */
    public static function init() {
        add_filter('wp_insert_post_data', [__CLASS__, 'guard_publish'], 10, 2);
        // Before the listeners of a publication (the emitter of "translation published" is at 10): wp_publish_post and the
        // cron of a scheduled post write the status straight into the table, past the filter above.
        add_action('transition_post_status', [__CLASS__, 'on_status_change'], 1, 3);
        add_action('admin_notices', [__CLASS__, 'render_blocked_notice']);
        add_action('wp_ajax_langforge_partial_complete', [__CLASS__, 'ajax_complete']);
    }

    /**
 * Marks a translation as partial and keeps the paid parts.
 *
 * @param int $post_id The translation (a draft).
 * @param int $done Parts translated.
 * @param int $total Parts in all.
 * @param int|null $need About how many credits the rest needs (null: not known).
 * @param array $pieces Cache key => part, as LANGFORGE_Part_Cache holds it.
 * @param string $via The path that asked for the parts (VIA_SINGLE, VIA_BULK).
 * @param string $fields The keys of the fields (postmeta) "Finish translation" of this path writes over
 * (LANGFORGE_Post_Translation::fields_finish_writes; round 9): they are in the fingerprint too.
 * @param array $places What else that finish writes over (LANGFORGE_Post_Translation::places_finish_writes; round 10):
 * `ff` => the paths of the values of Field Forge, `variations` => the ids of the variations of
 * the translation whose descriptions it writes. In the fingerprint too.
 */
    public static function mark($post_id, $done, $total, $need, array $pieces, $via = self::VIA_SINGLE, array $fields = [], array $places = []) {
        $fields = self::clean_fields($fields);
        $places = self::clean_places($places);
        $entry  = [
            'done'  => max(0, (int) $done),
            'total' => max(0, (int) $total),
            'need'  => $need === null ? null : max(0, (int) $need),
            'time'  => time(),
            'via'   => self::clean_via($via),
            'print' => self::fingerprint($post_id),
            // The form without kses (round 8): what a person with `unfiltered_html` puts in by hand and kses would take out.
            'print_uncut' => self::uncut_fingerprint($post_id),
        ];
        if ($fields) {
            // Round 9: the fields the finish writes over, in both forms (an edit of one by hand is an edit of the translation).
            $entry['fields']             = $fields;
            $entry['print_fields']       = self::print_of_fields($post_id, $fields, false);
            $entry['print_fields_uncut'] = self::print_of_fields($post_id, $fields, true);
        }
        list($places, $print_places) = self::places_for_mark($post_id, $places);
        if ($places) {
            // Round 10: the values of Field Forge and the descriptions of the variations the finish writes over (one form, see
            // places_now), each place with its own fingerprint (round 11: a place that is gone is left out, see edited).
            $entry['places']       = $places;
            $entry['print_places'] = $print_places;
        }
        update_post_meta($post_id, self::META, $entry);
        self::keep_pieces($post_id, $pieces);
    }

    /** @return string The keys of fields, each once, sorted (nothing but strings that are not empty). */
    private static function clean_fields(array $fields) {
        $keys = [];
        foreach ($fields as $key) {
            if (is_string($key) && $key !== '') {
                $keys[$key] = true;
            }
        }
        $keys = array_keys($keys);
        sort($keys, SORT_STRING);
        return array_map('strval', $keys);
    }

    /** @return array{ff?:string,variations?:int} The places of round 10, each kind with none left out (paths: strings; variations: ids > 0), sorted. */
    private static function clean_places(array $places) {
        $clean = [];
        $ff = [];
        foreach ((array) ($places['ff'] ?? []) as $path) {
            if (is_string($path) && $path !== '') {
                $ff[$path] = true;
            }
        }
        if ($ff) {
            $ff = array_map('strval', array_keys($ff));
            sort($ff, SORT_STRING);
            $clean['ff'] = $ff;
        }
        $variations = [];
        foreach ((array) ($places['variations'] ?? []) as $id) {
            if (is_numeric($id) && (int) $id > 0) {
                $variations[(int) $id] = true;
            }
        }
        if ($variations) {
            $variations = array_keys($variations);
            sort($variations, SORT_NUMERIC);
            $clean['variations'] = array_map('intval', $variations);
        }
        return $clean;
    }

    /**
 * The places of round 10 of a post as they are now, place by place (round 11): `ff` => path => the fingerprint of the value of
 * Field Forge at it, `variations` => id => the one of the description of that variation, each in its canonical form. A place that
 * is gone is null: no row of Field Forge at the path (none at all when the site has no table of Field Forge any more), or a
 * variation that is not one of this translation any more (deleted; the sync of the structure made it again under another id).
 * The finish writes nothing at a place that is gone, and it holds no text of a person. `ff_read` tells whether the values of
 * Field Forge could be read (a table, the core class). Variations whose query fails are each taken to be there.
 *
 * One form, not two as the texts and the fields: Field Forge cleans every value of a field on each save of it, whoever saves
 * (field-forge FIELDFORGE_Field_Renderer::sanitize_field_value: wysiwyg through wp_kses_post, textarea through
 * sanitize_textarea_field, the rest through sanitize_text_field; its REST route the same), and WooCommerce a description of
 * a variation through wp_kses_post for any user (the box of the variations, its REST API). What kses would take out cannot be
 * put there by hand, so there is no form without kses to compare; comparing one would take a save of the draft by an
 * administrator, which cleans what the AI wrote, for an edit.
 *
 * @return array{ff:array<string,string|null>,variations:array<int,string|null>,ff_read:bool}
 */
    private static function places_now($post_id, array $places) {
        $now = ['ff' => [], 'variations' => [], 'ff_read' => true];
        if (!empty($places['ff'])) {
            $values = class_exists('LANGFORGE_Post_Translation') && method_exists('LANGFORGE_Post_Translation', 'fieldforge_values_at')
                ? LANGFORGE_Post_Translation::fieldforge_values_at((int) $post_id, $places['ff'])
                : null;
            $now['ff_read'] = $values !== null;
            foreach ($places['ff'] as $path) {
                $now['ff'][$path] = is_array($values) && isset($values[$path])
                    ? md5(self::canonical(self::fieldforge_saved($values[$path][0], $values[$path][1]), 'post_content'))
                    : null;
            }
        }
        if (!empty($places['variations'])) {
            $there = class_exists('LANGFORGE_WooCommerce_Variations') && method_exists('LANGFORGE_WooCommerce_Variations', 'variations_of')
                ? LANGFORGE_WooCommerce_Variations::instance()->variations_of((int) $post_id)
                : null;
            $there = $there === null ? null : array_flip(array_map('intval', $there));
            foreach ($places['variations'] as $id) {
                $now['variations'][$id] = $there === null || isset($there[$id])
                    ? md5(self::canonical(self::field_text(get_post_meta((int) $id, '_variation_description', true)), 'post_content'))
                    : null;
            }
        }
        return $now;
    }

    /**
 * The places a mark keeps and their fingerprints. A place that is not there at the mark (a path of the original the translation
 * has no row at: the finish writes nothing there) is kept as an empty text, so a row put in later with a text is an edit. Such a
 * path of Field Forge is kept in `ff_absent` too (round 12), with the fingerprint of the default value of its field at the mark
 * ('' when it has none, fieldforge_default_print): a save of the draft without an edit puts that value in. The values of Field
 * Forge are left out when they cannot be read at the mark (no table, no core class): they are not compared.
 *
 * @return array{0:array{ff?:string,variations?:int},1:array{ff?:array<string,string>,variations?:array<int,string>,ff_absent?:array<string,string>}}
 */
    private static function places_for_mark($post_id, array $places) {
        if (!$places) {
            return [[], []];
        }
        $now   = self::places_now($post_id, $places);
        $empty = md5(self::canonical('', 'post_content'));
        $print = [];
        if (!empty($places['ff'])) {
            if (!$now['ff_read']) {
                unset($places['ff']);
            } else {
                $print['ff'] = array_map(function ($hash) use ($empty) { return $hash === null ? $empty : $hash; }, $now['ff']);
                foreach ($now['ff'] as $path => $hash) {
                    if ($hash === null) {
                        $print['ff_absent'][$path] = (string) self::fieldforge_default_print($post_id, $path);
                    }
                }
            }
        }
        if (!empty($places['variations'])) {
            $print['variations'] = array_map(function ($hash) use ($empty) { return $hash === null ? $empty : $hash; }, $now['variations']);
        }
        return [$places, $print];
    }

    /**
 * Whether a place of round 10 that is there now was changed since the mark (its fingerprint is not the one kept). A place that is
 * gone is left out (round 11); every place gone tells nothing, and the rest of edited (the texts, the fields) decides. A row of
 * Field Forge the translation had not at the mark that holds now the default value of its field, as its save puts it in (round
 * 12: the one of the mark, or the one of now; a field of the top level or of a group, round 13, fieldforge_default_print), is
 * not changed: the save of the draft without an edit put it there.
 */
    private static function a_place_changed($post_id, array $now, array $kept) {
        $absent = isset($kept['ff_absent']) && is_array($kept['ff_absent']) ? $kept['ff_absent'] : [];
        foreach (['ff', 'variations'] as $kind) {
            foreach ((array) ($now[$kind] ?? []) as $place => $hash) {
                if ($hash === null) {
                    continue; // round 11: gone (a row of Field Forge, a variation deleted or made again): no text of a person, nothing written there
                }
                $was = $kept[$kind][$place] ?? null;
                if (is_string($was) && $was === $hash) {
                    continue;
                }
                if ($kind === 'ff' && array_key_exists($place, $absent)
                    && (($absent[$place] !== '' && $absent[$place] === $hash) || self::fieldforge_default_print($post_id, $place) === $hash)) {
                    continue; // round 12: no row at the mark, and now the default value of the field Field Forge's save puts in
                }
                return true;
            }
        }
        return false;
    }

    /**
 * The fingerprint of the default value of the field of Field Forge at this path of a post (round 12), in the form of a value of it
 * (fieldforge_saved by the type of the field, then canonical); null when it has none, or when Field Forge's box shows no
 * default value there. The box shows it, and the save of the draft puts it in through the sanitizer of the field's type (a save
 * without an edit), only for a field it renders through FIELDFORGE_Field_Renderer::render_field, which shows
 * `$value ?? $field['default_value']`:
 * - a field of the top level (`name[0]`), its definition found as the save finds it (FIELDFORGE_Field_Groups::find_field by its
 * name, for this post);
 * - a field of a group (round 13: `group[i].name[0]`, and of a group inside a group, every row above it a row of type `group` of
 * this post): the compound renderer of Pro renders the fields of a group, and of a group in it, through render_field under
 * the record of the group; the definition is the one of the group's sub-fields (find_field of the group that holds the row,
 * then its `sub_fields` by name), as the save of a field of a group finds it, not find_field of the name of the field, which
 * may be another field of that name.
 * Not a field of a row of a repeater or of flexible content, nor of a group inside such a row: their rows are rendered through
 * render_field_input with the value of the row or '', never the default value, so a row put in with that text was written by a
 * person. No Field Forge, no such field: null.
 */
    private static function fieldforge_default_print($post_id, $path) {
        if (!preg_match('/^(?:(.+)\.)?([^.\[\]]+)\[0\]$/', (string) $path, $m) || !class_exists('FIELDFORGE_Field_Groups') || !method_exists('FIELDFORGE_Field_Groups', 'instance')) {
            return null;
        }
        $holder = '';
        if ($m[1] !== '') {
            $holder = self::fieldforge_group_holding($post_id, $m[1]);
            if ($holder === null) {
                return null;
            }
        }
        try {
            $groups = FIELDFORGE_Field_Groups::instance();
            $field  = is_object($groups) && method_exists($groups, 'find_field') ? $groups->find_field($holder !== '' ? $holder : $m[2], (int) $post_id) : null;
        } catch (\Throwable $e) {
            return null;
        }
        if ($holder !== '') {
            $field = self::fieldforge_sub_field($field, $m[2]);
        }
        $default = is_array($field) ? ($field['default_value'] ?? null) : null;
        if (!is_scalar($default) || (string) $default === '') {
            return null;
        }
        return md5(self::canonical(self::fieldforge_saved((string) $default, (string) ($field['type'] ?? 'text')), 'post_content'));
    }

    /**
 * The name of the group that holds a row of Field Forge at `$parent.name[0]` (round 13), when every row of this post on the path
 * $parent (`a[i]`, `a[i].b[j]`, …) is there and is a row of type `group`; null otherwise (a repeater, flexible content, a row
 * that is not there, no table of Field Forge).
 */
    private static function fieldforge_group_holding($post_id, $parent) {
        if (!class_exists('LANGFORGE_Post_Translation') || !method_exists('LANGFORGE_Post_Translation', 'fieldforge_values_at')) {
            return null;
        }
        $above = [];
        $path  = '';
        foreach (explode('.', (string) $parent) as $segment) {
            if (!preg_match('/^([^.\[\]]+)\[\d+\]$/', $segment, $m)) {
                return null;
            }
            $path    = $path === '' ? $segment : $path . '.' . $segment;
            $above[] = $path;
            $name    = $m[1];
        }
        $rows = LANGFORGE_Post_Translation::fieldforge_values_at((int) $post_id, $above);
        foreach ($above as $path) {
            if (!is_array($rows) || !isset($rows[$path]) || $rows[$path][1] !== 'group') {
                return null;
            }
        }
        return $name;
    }

    /** The sub-field of this name of a definition of a group of Field Forge, or null (no group, no such sub-field). */
    private static function fieldforge_sub_field($group, $name) {
        if (!is_array($group) || ($group['type'] ?? '') !== 'group' || !is_array($group['sub_fields'] ?? null)) {
            return null;
        }
        foreach ($group['sub_fields'] as $sub) {
            if (is_array($sub) && (string) ($sub['name'] ?? '') === (string) $name) {
                return $sub;
            }
        }
        return null;
    }

    /**
 * A value of Field Forge as its save of the field makes it (FIELDFORGE_Field_Renderer::sanitize_field_value for the text types
 * the AI translates): a text field without tags and runs of white space, a textarea without tags; a wysiwyg field goes through
 * kses, which canonical does. A sanitizer that is not there (a test stand) is left out.
 */
    private static function fieldforge_saved($value, $type) {
        if ($type === 'textarea') {
            return function_exists('sanitize_textarea_field') ? (string) sanitize_textarea_field($value) : (string) $value;
        }
        if ($type !== 'wysiwyg' && function_exists('sanitize_text_field')) {
            return (string) sanitize_text_field($value);
        }
        return (string) $value;
    }

    /**
 * The fingerprint of the values of these fields of a post as the table holds them now (round 9): each in the canonical form of a
 * body (canonical), or in its form without kses ($uncut, uncut); a field that is not there is an empty text.
 */
    private static function print_of_fields($post_id, array $fields, $uncut) {
        $parts = [];
        foreach ($fields as $key) {
            $value   = self::field_text(get_post_meta((int) $post_id, $key, true));
            $parts[] = $key . "\0" . ($uncut ? self::uncut($value, 'post_content') : self::canonical($value, 'post_content'));
        }
        return md5(implode("\0\0", $parts));
    }

    /** A value of a field as a text (a value that is not a text, as PHP writes it out). */
    private static function field_text($value) {
        if (is_string($value)) {
            return $value;
        }
        return is_scalar($value) || $value === null ? (string) $value : serialize($value); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- only hashed, never read back
    }

    /**
 * The fingerprint of the title, the body and the excerpt of a post as the table holds them now ('' when there is no post). mark keeps the
 * one of the moment the paid parts were written, read back from the table after the write (round 6); edited compares it with the one of
 * now. Each text is compared in its canonical form (canonical, round 7): what WordPress makes of a text with no person's edit is not in
 * it, so a save of the draft without an edit is not taken for an edit, whoever saves it and from whichever editor; the words and the
 * markup kses keeps count (a word or a link changed by hand is an edit).
 */
    public static function fingerprint($post_id) {
        $post = self::fresh_post($post_id);
        return $post ? self::print_of_texts($post) : '';
    }

    /** The fingerprint of the texts of a post as the table holds them now, in the form without kses (uncut; '' when there is no post). */
    public static function uncut_fingerprint($post_id) {
        $post = self::fresh_post($post_id);
        return $post ? self::print_of_uncut_texts($post) : '';
    }

    /** The post as the table holds it now (the object cache dropped first). */
    private static function fresh_post($post_id) {
        if (function_exists('clean_post_cache')) {
            clean_post_cache((int) $post_id);
        }
        return get_post((int) $post_id);
    }

    /**
 * The fingerprint of the texts of a post object (the title, the body, the excerpt; see fingerprint). Two posts with the same one hold
 * the same texts, as far as a person can tell: state_of_translation of the add-on tells by it a copy of the original (round 7).
 *
 * @param object $post A post (WP_Post or a row).
 * @return string
 */
    public static function print_of_texts($post) {
        return md5(
            self::canonical((string) ($post->post_title ?? ''), 'post_title') . "\0"
            . self::canonical((string) ($post->post_content ?? ''), 'post_content') . "\0"
            . self::canonical((string) ($post->post_excerpt ?? ''), 'post_excerpt')
        );
    }

    /** The fingerprint of the texts of a post object in the form without kses (uncut, round 8). */
    public static function print_of_uncut_texts($post) {
        return md5(
            self::uncut((string) ($post->post_title ?? ''), 'post_title') . "\0"
            . self::uncut((string) ($post->post_content ?? ''), 'post_content') . "\0"
            . self::uncut((string) ($post->post_excerpt ?? ''), 'post_excerpt')
        );
    }

    /**
 * Whether a text of the post holds something kses would take out: its canonical form is not its form without kses. A save of a
 * user without `unfiltered_html` leaves nothing of the kind (kses done twice does nothing more); a person with it can put it in.
 */
    private static function holds_what_kses_takes($post, array $fields = []) {
        foreach (['post_title', 'post_content', 'post_excerpt'] as $field) {
            $text = (string) ($post->$field ?? '');
            if (self::canonical($text, $field) !== self::uncut($text, $field)) {
                return true;
            }
        }
        foreach ($fields as $key) { // round 9: the fields of the fingerprint, in the forms of a body
            $text = self::field_text(get_post_meta((int) ($post->ID ?? 0), $key, true));
            if (self::canonical($text, 'post_content') !== self::uncut($text, 'post_content')) {
                return true;
            }
        }
        return false;
    }

    /**
 * A text in the form without kses (round 8): the canonical form (canonical) without its kses step. The entities are made one as
 * kses makes them (wp_kses_normalize_entities: a bare `&` and `&amp;` are one; the visual editor writes the first as the second),
 * the paragraphs are put back for the body and the excerpt (wpautop), and the white space is made one (normalize_for_print).
 * What kses would take out (an iframe, a script, an attribute of an event) stays in it. A step whose function is not there is left out.
 *
 * @param string $text The text.
 * @param string $field post_title, post_content or post_excerpt.
 * @return string
 */
    public static function uncut($text, $field = 'post_content') {
        $text = self::lone_lt((string) $text);
        if (function_exists('wp_kses_normalize_entities')) {
            $text = (string) wp_kses_normalize_entities($text);
        }
        if ($field !== 'post_title' && function_exists('wpautop')) {
            $text = (string) wpautop($text);
        }
        return self::normalize_for_print(self::one_way_of_writing($text));
    }

    /**
 * A `<` that opens no tag (`a < b`) written as `&lt;`, as TinyMCE writes it (round 8): kses would take it for the start of a tag
 * and eat what follows, so the text saved from the visual editor would not be the one the AI wrote.
 */
    private static function lone_lt($text) {
        return (string) preg_replace('/<(?![a-zA-Z\/!?])/', '&lt;', (string) $text);
    }

    /**
 * One way of writing what is written several ways with the same meaning (round 8, after wpautop, both forms): a line break is
 * `<br />` with no white space around it (wpautop gives it with no line end, the classic editor's removep with one); the value of
 * an attribute is in double quotes (TinyMCE writes them so); an entity is its character (`&nbsp;` and U+00A0, `&#038;` and
 * `&amp;` are one), except `&`, which stays `&amp;`, and `<`, which stays `&lt;` (as a character it would open a tag). Only for
 * the fingerprint: the text written is not changed.
 */
    private static function one_way_of_writing($text) {
        $text = (string) preg_replace('#\s*<br\s*/?>\s*#i', '<br />', (string) $text);
        $text = (string) preg_replace_callback('/<[a-zA-Z][^>]*>/', function ($tag) {
            return (string) preg_replace_callback("/(\\s[a-zA-Z_:][-a-zA-Z0-9_:.]*)\\s*=\\s*'([^']*)'/", function ($attr) {
                return $attr[1] . '="' . str_replace('"', '&quot;', $attr[2]) . '"';
            }, $tag[0]);
        }, $text);
        $decoded = preg_replace_callback('/&(?:#[0-9]+|#[xX][0-9a-fA-F]+|[a-zA-Z][a-zA-Z0-9]*);/', function ($entity) {
            $char = html_entity_decode($entity[0], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($char === $entity[0] || $char === '') {
                return $entity[0]; // not an entity PHP knows: left as it is
            }
            return strtr($char, ['&' => '&amp;', '<' => '&lt;']);
        }, $text);
        return is_string($decoded) ? $decoded : $text;
    }

    /**
 * A text as the fingerprint compares it (round 7): what WordPress makes of it with no person's edit is gone from it.
 * 1. kses as a save by a user without `unfiltered_html` runs it (the title as title_save_pre filters it, the body and the excerpt as
 * wp_kses_post). kses done twice does nothing more, so what an administrator wrote and the same text saved again by an author
 * (the iframe, the event attribute taken out, a bare `&` made `&amp;`) are one text.
 * 2. wpautop for the body and the excerpt: the classic editor keeps paragraphs without <p> and line breaks without <br />, and
 * gives them back on a save; with the paragraphs put back both ways the two are one text.
 * 3. one_way_of_writing: a line break, the quotes of an attribute, the entities written one way (round 8; before step 1, a `<`
 * that opens no tag is written `&lt;`, lone_lt).
 * 4. normalize_for_print: line ends, runs of white space, the white space at the ends (round 6).
 * A step whose function is not there (a test stand without WordPress) is left out; nothing fails.
 *
 * @param string $text The text.
 * @param string $field post_title, post_content or post_excerpt.
 * @return string
 */
    public static function canonical($text, $field = 'post_content') {
        $text = self::lone_lt((string) $text);
        if ($field === 'post_title') {
            if (function_exists('wp_kses')) {
                $text = (string) wp_kses($text, 'title_save_pre');
            }
        } else {
            if (function_exists('wp_kses_post')) {
                $text = (string) wp_kses_post($text);
            }
            if (function_exists('wpautop')) {
                $text = (string) wpautop($text);
            }
        }
        return self::normalize_for_print(self::one_way_of_writing($text));
    }

    /** A text as the fingerprint compares it: line ends as "\n", every run of white space one space, no white space at the ends. */
    public static function normalize_for_print($text) {
        $text = str_replace(["\r\n", "\r"], "\n", (string) $text);
        $flat = preg_replace('/\s+/u', ' ', $text);
        if (!is_string($flat)) {
            $flat = (string) preg_replace('/[ \t\n\r\f\x0B]+/', ' ', $text); // not valid UTF-8: the white space of ASCII only
        }
        return trim($flat);
    }

    /**
 * Whether a person has edited this partial translation since its paid parts were written: its title, body or excerpt is not what was
 * written. Then nothing may write into it again (see the head of the file). A mark of an older release has no fingerprint: it
 * cannot be told, and counts as not edited.
 *
 * It is edited when the canonical forms differ (round 7), or (round 8) when a text of it now holds what kses would take out and its
 * form without kses is not the one of the moment of mark: an iframe put in, or its src changed, by a person with
 * `unfiltered_html`. What an administrator wrote with an iframe and an author saved again (kses took it out) holds nothing of the
 * kind now, and is not an edit; a save from the classic editor without an edit gives the same form without kses. A mark of round 7
 * has no fingerprint of that form: it is told by the canonical form only, as then. What kses would take out and is gone now is an
 * edit when the last save was made by a user with `unfiltered_html` (round 9, saved_last_unfiltered): kses did not take it out,
 * the person did.
 *
 * The fields "Finish translation" of the AI button writes over (round 9: the text fields of the original and the SEO texts, the
 * keys kept in the mark) are compared in the same two forms, each as a body: one changed by hand is an edit. A mark without them
 * (round 8, or of the bulk path, whose finish writes no field) is told by the title, the body and the excerpt only.
 *
 * The values of Field Forge and the descriptions of the variations that finish writes over (round 10, the places kept in the
 * mark) are compared in their canonical form (places_now), place by place: one changed by hand is an edit. A place that is
 * gone (round 11: a row of Field Forge the translation has no more, a variation deleted or made again under another id) is left
 * out: it holds no text of a person and the finish writes nothing there; the same variation with its description emptied or
 * changed, or a row put in with a text, is an edit. The places gone, the rest decides as without them. A row put in with the
 * default value of its field (round 12: the translation had no row at the mark, and the save of Field Forge put that value in) is
 * no edit; one put in with another text is. A mark of rounds 8 and 9 has none, and is told as then.
 */
    public static function edited($post_id) {
        $entry = self::get($post_id);
        if ($entry === null || $entry['print'] === '') {
            return false;
        }
        $post = self::fresh_post($post_id);
        if (!$post || self::print_of_texts($post) !== $entry['print']) {
            return true;
        }
        $fields = $entry['fields'];
        if ($fields && self::print_of_fields($post_id, $fields, false) !== $entry['print_fields']) {
            return true; // round 9: a field "Finish translation" writes over was changed by hand
        }
        if ($entry['places'] && self::a_place_changed($post_id, self::places_now($post_id, $entry['places']), $entry['print_places'])) {
            return true; // round 10: a value of Field Forge or a description of a variation it writes over was changed by hand
        }
        if ($entry['print_uncut'] === '') {
            return false;
        }
        $uncut_same = self::print_of_uncut_texts($post) === $entry['print_uncut']
            && (!$fields || $entry['print_fields_uncut'] === '' || self::print_of_fields($post_id, $fields, true) === $entry['print_fields_uncut']);
        if ($uncut_same) {
            return false;
        }
        // The forms without kses differ while the canonical ones do not: something kses would take out came, changed or went. Came
        // or changed, it is there now, so a person who may write it put it there. Went, it is the person's edit when the last save was
        // made by a user kses does not run for (round 9: an administrator took out an iframe the AI wrote); a save of anyone else
        // has kses take it out by itself, which is no edit.
        return self::holds_what_kses_takes($post, $fields) || self::saved_last_unfiltered($post);
    }

    /**
 * Whether the last save of the post was made by a user kses does not run for (`unfiltered_html`; in a multisite the super admins
 * only, which user_can tells through map_meta_cap). The last save is told by the latest revision when it is the one of the
 * last save (dated with the time of it, and with the texts of the post now: the block editor saves through REST, which does not
 * write `_edit_last`), else by `_edit_last`. No user: false.
 */
    private static function saved_last_unfiltered($post) {
        if (!function_exists('user_can')) {
            return false;
        }
        $user = self::last_editor($post);
        return $user > 0 && user_can($user, 'unfiltered_html');
    }

    /** The user who saved the texts of the post as they are now (see saved_last_unfiltered); 0 when it cannot be told. */
    private static function last_editor($post) {
        $id = (int) ($post->ID ?? 0);
        if (function_exists('wp_get_post_revisions')) {
            $revisions = wp_get_post_revisions($id, ['posts_per_page' => 1]);
            $latest    = is_array($revisions) ? reset($revisions) : false;
            // The revision of the last save: dated with its time (a save that changes no text, only a field, makes none, and moves it).
            if (is_object($latest) && (string) ($latest->post_date_gmt ?? '') === (string) ($post->post_modified_gmt ?? '')) {
                $same = true;
                foreach (['post_title', 'post_content', 'post_excerpt'] as $field) {
                    $same = $same && (string) ($latest->$field ?? '') === (string) ($post->$field ?? '');
                }
                if ($same) {
                    return (int) ($latest->post_author ?? 0);
                }
            }
        }
        return (int) get_post_meta($id, '_edit_last', true);
    }

    /** Whether this translation keeps parts that were paid for: it is partial, or its paid parts are held (hold). */
    public static function has_paid_parts($post_id) {
        return self::is_partial($post_id) || is_array(get_post_meta($post_id, self::HELD_META, true));
    }

    /** Whether the post is in the trash (a translation there is not one to finish or write into). */
    public static function is_trashed($post_id) {
        $post = get_post((int) $post_id);
        return $post && (string) ($post->post_status ?? '') === 'trash';
    }

    /**
 * Keeps the paid parts of a translation that is not written: it is live, or it was changed while the AI worked. It is not
 * marked; the parts (and the path that asked for them) stay for the next translation of it, which pays only for the rest.
 */
    public static function hold($post_id, $done, $total, array $pieces, $via = self::VIA_SINGLE) {
        self::keep_pieces($post_id, $pieces);
        update_post_meta($post_id, self::HELD_META, [
            'via'   => self::clean_via($via),
            'done'  => max(0, (int) $done),
            'total' => max(0, (int) $total),
            'time'  => time(),
        ]);
    }

    private static function clean_via($via) {
        return $via === self::VIA_BULK ? self::VIA_BULK : self::VIA_SINGLE;
    }

    /**
 * The path whose paid parts this translation keeps: the one of its mark, else the one of the parts kept without a mark,
 * else null (nothing is kept).
 */
    public static function via($post_id) {
        $entry = self::get($post_id);
        if ($entry !== null) {
            return $entry['via'];
        }
        $held = get_post_meta($post_id, self::HELD_META, true);
        return is_array($held) ? self::clean_via($held['via'] ?? '') : null;
    }

    private static function keep_pieces($post_id, array $pieces) {
        if ($pieces) {
            update_post_meta($post_id, self::PIECES_META, wp_slash($pieces));
        }
    }

    /** @return array|null ['done','total','need','time','via','print','print_uncut','fields','print_fields','print_fields_uncut','places','print_places'] of a partial translation, null for any other. */
    public static function get($post_id) {
        $entry = get_post_meta($post_id, self::META, true);
        if (!is_array($entry) || !isset($entry['done'], $entry['total'])) {
            return null;
        }
        return [
            'done'  => (int) $entry['done'],
            'total' => (int) $entry['total'],
            'need'  => isset($entry['need']) && $entry['need'] !== null ? (int) $entry['need'] : null,
            'time'  => (int) ($entry['time'] ?? 0),
            'via'   => self::clean_via($entry['via'] ?? ''),
            'print' => isset($entry['print']) && is_string($entry['print']) ? $entry['print'] : '',
            'print_uncut' => isset($entry['print_uncut']) && is_string($entry['print_uncut']) ? $entry['print_uncut'] : '',
            // Round 9: a mark of round 8 has none (the fields are not compared, as then).
            'fields'      => isset($entry['fields'], $entry['print_fields']) && is_array($entry['fields']) && is_string($entry['print_fields']) ? self::clean_fields($entry['fields']) : [],
            'print_fields'       => isset($entry['print_fields']) && is_string($entry['print_fields']) ? $entry['print_fields'] : '',
            'print_fields_uncut' => isset($entry['print_fields_uncut']) && is_string($entry['print_fields_uncut']) ? $entry['print_fields_uncut'] : '',
            // Round 10: a mark of rounds 8 and 9 has none (the places are not compared, as then). Round 11: a fingerprint for each place.
            'places'       => isset($entry['places'], $entry['print_places']) && is_array($entry['places']) && is_array($entry['print_places']) ? self::clean_places($entry['places']) : [],
            'print_places' => isset($entry['print_places']) && is_array($entry['print_places']) ? $entry['print_places'] : [],
        ];
    }

    public static function is_partial($post_id) {
        return self::get($post_id) !== null;
    }

    /** The translation is whole (or gone): the mark and the kept parts go. */
    public static function clear($post_id) {
        delete_post_meta($post_id, self::META);
        delete_post_meta($post_id, self::PIECES_META);
        delete_post_meta($post_id, self::HELD_META);
    }

    /**
 * The mark goes, the paid parts stay (with the path that asked for them): the translation was published while "Finish
 * translation" could not be used, or it lost its original. A later translation of it still pays only for the rest.
 */
    public static function unmark($post_id) {
        $entry = self::get($post_id);
        if ($entry === null) {
            return;
        }
        delete_post_meta($post_id, self::META);
        update_post_meta($post_id, self::HELD_META, ['via' => $entry['via'], 'done' => $entry['done'], 'total' => $entry['total'], 'time' => time()]);
    }

    /**
 * Whether "Finish translation" can be used on this translation now: it is partial, the AI of the Pro add-on is on (configured
 * and allowed by the licence), the original is there and the translation is linked to it, and a mark of the bulk path has the
 * add-on that can finish it. Only then is the publication blocked; the strip offers the button only then.
 */
    public static function finish_available($post_id) {
        $entry = self::get($post_id);
        if ($entry === null || !self::ai_available()) {
            return false;
        }
        if ($entry['via'] === self::VIA_BULK && !self::bulk_finish_available()) {
            return false;
        }
        return self::source_of($post_id) > 0;
    }

    /** The AI of the Pro add-on runs on this site (the same answer as the AI button). */
    public static function ai_available() {
        return class_exists('LANGFORGE_AI_Client') && LANGFORGE_AI_Client::instance()->is_configured()
            && class_exists('LANGFORGE_Pro_Bridge') && LANGFORGE_Pro_Bridge::instance()->is_enabled('ai_translation');
    }

    /** The Pro add-on can finish what its bulk path left (LANGFORGE_Bulk_Actions::finish_partial). */
    public static function bulk_finish_available() {
        return class_exists('LANGFORGE_Bulk_Actions') && is_callable(['LANGFORGE_Bulk_Actions', 'can_finish_partial']) && is_callable(['LANGFORGE_Bulk_Actions', 'finish_partial'])
            && LANGFORGE_Bulk_Actions::can_finish_partial();
    }

    /** The original this translation is linked to, while it is there (not deleted, not in the trash); 0 otherwise. */
    public static function source_of($post_id) {
        if (!class_exists('LANGFORGE_Post_Translation')) {
            return 0;
        }
        $source = (int) LANGFORGE_Post_Translation::instance()->get_source_post_id($post_id);
        if ($source <= 0 || $source === (int) $post_id) {
            return 0;
        }
        $post = get_post($source);
        return ($post && (string) $post->post_status !== 'trash') ? $source : 0;
    }

    /** Puts the kept paid parts back into the cache of parts, except the ones that are still there. */
    public static function seed($post_id) {
        $pieces = get_post_meta($post_id, self::PIECES_META, true);
        if (!is_array($pieces)) {
            return;
        }
        foreach ($pieces as $key => $value) {
            if (is_string($key) && strpos($key, LANGFORGE_Part_Cache::PREFIX) === 0 && LANGFORGE_Part_Cache::get($key) === null) {
                LANGFORGE_Part_Cache::put($key, $value);
            }
        }
    }

    /**
 * About how many credits the missing parts need: the estimate of the badge of the button (the Pro add-on's table of prices),
 * null where it cannot be known.
 */
    public static function credits_for_rest($title, $content, $excerpt) {
        if (class_exists('LANGFORGE_Bulk_Actions') && is_callable(['LANGFORGE_Bulk_Actions', 'estimate_remaining_credits'])) {
            $n = LANGFORGE_Bulk_Actions::estimate_remaining_credits((string) $title, (string) $content, (string) $excerpt);
            return is_numeric($n) ? (int) $n : null;
        }
        return null;
    }

    /** Whether a post in this status is (or is on its way to be) seen by visitors, so that it must not be written with half a translation. */
    public static function is_live_status($status) {
        return in_array((string) $status, ['publish', 'future', 'private'], true);
    }

    /**
 * "Translated N of M parts. The rest needs about K credits." (the figure left out when it is not known).
 *
 * @param array $entry See get.
 * @return string
 */
    public static function message(array $entry) {
        $done  = (int) $entry['done'];
        $total = (int) $entry['total'];
        if (!isset($entry['need']) || $entry['need'] === null) {
            /* translators: 1: parts translated, 2: parts in all. */
            return sprintf(__('Translated %1$d of %2$d parts.', 'langforge'), $done, $total);
        }
        $need = (int) $entry['need'];
        /* translators: 1: parts translated, 2: parts in all, 3: credits the rest needs (the sentence takes the form of that number). */
        return sprintf(_n('Translated %1$d of %2$d parts. The rest needs about %3$s credit.', 'Translated %1$d of %2$d parts. The rest needs about %3$s credits.', $need, 'langforge'), $done, $total, number_format_i18n($need));
    }

    /** What the strip says when "Finish translation" cannot be used now (no AI, no add-on for the bulk path, no original). */
    public static function unavailable_message() {
        return __('Part of this translation is still in the original language. Finish translation is not available right now — check the text before you publish.', 'langforge');
    }

    /** What is said of a translation that was edited or published while the AI worked: the paid parts are kept, nothing was written. */
    public static function changed_message($done, $total) {
        /* translators: 1: parts translated, 2: parts in all. */
        return sprintf(__('Translated %1$d of %2$d parts; nothing was changed on the translation, because it was edited or published while the AI worked. Finish after topping up.', 'langforge'), (int) $done, (int) $total);
    }

    /** What is said when "Finish translation" or "Resume" meets a partial translation the person has edited (edited): nothing was asked or written. */
    public static function edited_message() {
        return __('You edited this draft, so nothing was changed. If you finished it by hand, click Mark as complete.', 'langforge');
    }

    /**
 * What is said when "Resume" meets a translation whose paid parts are held and that is not marked (round 9): it was edited or
 * published while the AI worked. It is not partial, so it has no "Mark as complete" (there is no mark to take off); what is there
 * is the AI button on it, which uses the kept parts and pays only for the rest (and replaces its text, which is the person's call).
 */
    public static function held_changed_message() {
        return __('This translation was edited or published after part of it was paid for, so nothing was changed. The paid parts are kept: AI Translate on this translation replaces its text and pays only for the rest.', 'langforge');
    }

    /** What is said when "Finish translation" or "Resume" meets a translation that is in the trash: nothing was asked or written. */
    public static function trashed_message() {
        return __('This translation is in the trash, so nothing was changed. Restore it to finish it.', 'langforge');
    }

    /** The label of the action that says a partial translation is complete (finished by hand). */
    public static function complete_label() {
        return __('Mark as complete', 'langforge');
    }

    /**
 * AJAX "Mark as complete": the person finished the translation by hand. The mark and the kept parts go, without a request to the
 * AI and without a charge; "Finish translation" is not offered for it any more and the guard lets it be published. The nonce of
 * the admin screens and the right to edit the translation.
 */
    public static function ajax_complete() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');
        $id = isset($_POST['post_id']) ? (int) $_POST['post_id'] : 0;
        if ($id <= 0 || !current_user_can('edit_post', $id)) {
            wp_send_json_error(['message' => __('Forbidden', 'langforge')], 403);
            return;
        }
        self::clear($id);
        wp_send_json_success(['post_id' => $id]);
    }

    /** What is said of a published translation that the paid parts could not be written into. */
    public static function held_message($done, $total) {
        /* translators: 1: parts translated, 2: parts in all. */
        return sprintf(__('Translated %1$d of %2$d parts; nothing was changed on the published translation. Finish after topping up.', 'langforge'), (int) $done, (int) $total);
    }

    /**
 * wp_insert_post_data: a partial translation is not published, by whatever way it is asked.
 *
 * @param array $data The post as it is going to be saved.
 * @param array $postarr What was asked.
 * @return array
 */
    public static function guard_publish($data, $postarr) {
        $id = isset($postarr['ID']) ? (int) $postarr['ID'] : 0;
        if ($id <= 0 || !is_array($data) || !isset($data['post_status']) || !in_array($data['post_status'], ['publish', 'future'], true)) {
            return $data;
        }
        $now = get_post_status($id);
        if (!self::is_partial($id) || $now === 'publish' || !self::finish_available($id)) {
            // Not partial, already out, or "Finish translation" cannot be used now: nothing to hold it back for (the mark goes when it
            // is published, on_status_change).
            return $data;
        }
        // A pending translation is not public: it stays pending; anything else goes back to a draft.
        $data['post_status'] = $now === 'pending' ? 'pending' : 'draft';
        self::tell_blocked($id);
        return $data;
    }

    /**
 * transition_post_status: the second guard. wp_publish_post (a scheduled post coming due, a plugin) writes the status straight
 * into the table, past wp_insert_post_data: a partial translation that can still be finished goes back to what it was (a draft,
 * or pending), the next screen says why, and the emitter of "translation published" stays quiet (was_turned_back). A partial
 * translation published while "Finish translation" cannot be used loses its mark (the paid parts stay kept).
 *
 * @param string $new_status The status now.
 * @param string $old_status The status before.
 * @param object $post The post.
 */
    public static function on_status_change($new_status, $old_status, $post) {
        if (!in_array($new_status, ['publish', 'future'], true) || $new_status === $old_status || !is_object($post) || empty($post->ID)) {
            return;
        }
        $id = (int) $post->ID;
        if (!self::is_partial($id)) {
            return;
        }
        if (!self::finish_available($id)) {
            self::unmark($id);
            return;
        }
        global $wpdb;
        $back = $old_status === 'pending' ? 'pending' : 'draft';
        $wpdb->update($wpdb->posts, ['post_status' => $back], ['ID' => $id]); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the status wp_publish_post wrote the same way; the cache is cleaned next.
        clean_post_cache($id);
        $post->post_status       = $back;
        self::$turned_back[$id] = true;
        self::tell_blocked($id);
    }

    /** Whether on_status_change turned the publication of this translation back in this request. */
    public static function was_turned_back($post_id) {
        return isset(self::$turned_back[(int) $post_id]);
    }

    private static function tell_blocked($id) {
        $user = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        set_transient(self::BLOCKED_PREFIX . $user, (int) $id, 5 * MINUTE_IN_SECONDS);
    }

    /** admin_notices: says once that the publication was turned back into a draft, and why. */
    public static function render_blocked_notice() {
        $user = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;
        $id   = get_transient(self::BLOCKED_PREFIX . $user);
        if (!$id) {
            return;
        }
        delete_transient(self::BLOCKED_PREFIX . $user);
        $entry = self::get((int) $id);
        $text  = __('This translation was not published: it is only partly translated, so it stays a draft until it is finished. Press "Finish translation" first.', 'langforge');
        if ($entry !== null) {
            $text .= ' ' . self::message($entry);
            if (self::edited((int) $id)) {
                // "Finish translation" writes nothing into a draft edited by hand (round 5): the way to publish it is Mark as complete.
                $text .= ' ' . self::edited_message();
            }
        }
        echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html($text) . '</p></div>';
    }
}
