<?php
/**
 * The pieces of the Strings screen that tell a person how a string gets into the list, and the button that finds
 * the WooCommerce ones.
 *
 * They live here, and not inside the page, so a test can read them: the hint of the screen and its empty state said
 * strings were "scanned from your code" (Lang Forge scans nothing), and pointed to "the form above" (the form is at
 * the bottom of the page).
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_Strings_Screen {

    /** The longest excerpt of a source text shown next to a key. */
    const EXCERPT_LENGTH = 80;

    // =========================================================================
    // What the screen says
    // =========================================================================

    /** The hint of the docs link next to the title (a sentence or two). */
    public static function help_text() {
        return __('Translate the texts your site shows. A string joins this list when a page that shows it is opened, when WooCommerce attribute names and email texts are saved, or when you add it by hand.', 'langforge');
    }

    /** What the empty list says (not escaped: the caller escapes). */
    public static function empty_text($woo_active) {
        $text = __('No strings yet. Open a page of the site that shows the text you want to translate, or add a string with the form below.', 'langforge');
        if ($woo_active) {
            $text .= ' ' . __('WooCommerce attribute names, attribute values and email texts can be found with the "Find WooCommerce strings" button above.', 'langforge');
        }
        return $text;
    }

    /** The introduction under the title: how a string gets into the list, and what to do when one is missing. */
    public static function render_intro($woo_active) {
        $sentences = [
            esc_html__('A string joins this list when a page that shows it is opened on the site (theme and plugin texts, in the domains allowed in Settings), or when you add it by hand with the form at the bottom of this page.', 'langforge'),
        ];
        if ($woo_active) {
            $sentences[] = esc_html__('WooCommerce attribute names, attribute values and the texts of your emails (subject, heading, additional content, footer) join it as soon as they are saved; the "Find WooCommerce strings" button below finds the ones saved before.', 'langforge');
        }
        $sentences[] = esc_html__('If a string you need is not here, open the page that shows it once, or add it by hand.', 'langforge');
        echo '<p class="lf-strings-intro" style="max-width:820px;color:#475569;font-size:14px;line-height:1.55;">' . implode(' ', $sentences) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each sentence is escaped with esc_html__ above.
        if ($woo_active) {
            // What the list cannot do for a shop, said once. Lang Forge keeps no record of which text a translation was made from, so it
            // cannot mark a translation whose original changed; and the name of a term linked to a value is read after this list (priority
            // 11, the list is 10), so for a linked value the linked name wins.
            $notes = [
                esc_html__('When you change the text of an email in WooCommerce, its translations here are kept as they are and are not marked as out of date: check them after a change.', 'langforge'),
                esc_html__('For a value of a global attribute, the translation linked in the "Translations" field of the value wins over the one entered here.', 'langforge'),
            ];
            echo '<p class="lf-strings-intro-notes" style="max-width:820px;color:#475569;font-size:14px;line-height:1.55;">' . implode(' ', $notes) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each sentence is escaped with esc_html__ above.
        }
    }

    // =========================================================================
    // The button
    // =========================================================================

    /** The box with the "Find WooCommerce strings" button (drawn where WooCommerce runs). */
    public static function render_find_box() {
        // A pass that stopped before it was done leaves its place on the server: the button goes on from there.
        $stopped = LANGFORGE_Woo_Strings::instance()->saved_place() !== null;
        ?>
        <div class="lf-find-woo">
            <button type="button" class="button" id="lf-find-woo-strings"><?php esc_html_e('Find WooCommerce strings', 'langforge'); ?></button>
            <span id="lf-find-woo-status" class="lf-find-woo-status" role="status" aria-live="polite"></span>
            <?php if ($stopped) : ?>
            <p class="description" id="lf-find-woo-resume"><?php esc_html_e('The last search stopped before it was done. The button goes on from where it stopped.', 'langforge'); ?> <button type="button" class="button-link" id="lf-find-woo-restart"><?php esc_html_e('Start over', 'langforge'); ?></button></p>
            <?php endif; ?>
            <p class="description"><?php esc_html_e('Looks through the shop in small steps and lists attribute names, attribute values and saved email texts. Nothing is changed or deleted, and the translations you have are kept.', 'langforge'); ?></p>
        </div>
        <?php
    }

    /**
 * The script of the button: it asks the server for one step at a time and goes on where the server says, until the
 * server says it is done. The page is not reloaded by itself (there may be edits waiting to be saved): when
 * something new was found, a link offers the reload.
 */
    public static function find_script() {
        // The numbers are said by the server (LANGFORGE_Woo_Strings::progress_text), with the plural of the language.
        $texts = [
            'attributes' => __('Reading attribute names…', 'langforge'),
            'emails'     => __('Reading email texts…', 'langforge'),
            'terms'      => __('Reading attribute values…', 'langforge'),
            'products'   => __('Reading the attributes of products…', 'langforge'),
            'reload'     => __('Show the updated list', 'langforge'),
            'error'      => __('Something went wrong. Please try again.', 'langforge'),
        ];
        $script = <<<'JS'
(function ($) {
    var $btn = $('#lf-find-woo-strings');
    var $status = $('#lf-find-woo-status');
    var $note = $('#lf-find-woo-resume');
    var $restart = $('#lf-find-woo-restart');
    if (!$btn.length) { return; }
    var t = __TEXTS__;
    var found = 0;
    var skipped = 0;
    var sofar = '';
    var requests = 0;
    // The first request of a press asks the server for the place the last pass stopped at (or, with "Start over", to throw it away);
    // the server answers with a run, which every later request of the press sends back.
    var starting = false;
    var restarting = false;
    var run = '';

    function stop(text) {
        $btn.prop('disabled', false);
        $status.text(text);
    }

    function finish(message) {
        $btn.prop('disabled', false);
        $status.text(message);
        if (found > 0) {
            $status.append(' ');
            $('<a href="#"></a>').text(t.reload).on('click', function (e) {
                e.preventDefault();
                window.location.reload();
            }).appendTo($status);
        }
    }

    function step(name, cursor) {
        $status.text((t[name] || '') + (sofar !== '' ? ' ' + sofar : ''));
        $.post(langforgeAdmin.ajaxUrl, {
            action: '__ACTION__',
            nonce: langforgeAdmin.nonce,
            step: name,
            cursor: cursor,
            found: found,
            skipped: skipped,
            begin: starting && !restarting ? 1 : 0,
            restart: starting && restarting ? 1 : 0,
            run: run
        }).done(function (r) {
            if (!r || !r.success || !r.data) {
                stop(r && r.data && r.data.message ? r.data.message : t.error);
                return;
            }
            var d = r.data;
            starting = false;
            run = typeof d.run === 'string' ? d.run : '';
            found = parseInt(d.total_added, 10) || 0;
            skipped = parseInt(d.total_skipped, 10) || 0;
            var message = typeof d.message === 'string' ? d.message : '';
            if (d.done) { finish(message); return; }
            sofar = message;
            var next = parseInt(d.cursor, 10) || 0;
            requests++;
            // The server always moves on; if it does not, stop instead of asking for ever.
            if ((d.step === name && next <= cursor) || requests > 20000) { stop(t.error); return; }
            step(d.step, next);
        }).fail(function () {
            stop(t.error);
        });
    }

    function press(over) {
        found = 0;
        skipped = 0;
        sofar = '';
        requests = 0;
        run = '';
        starting = true;
        restarting = over;
        $note.hide();
        $btn.prop('disabled', true);
        step('__FIRST__', 0);
    }

    $btn.on('click', function () { press(false); });
    $restart.on('click', function (e) {
        if (e && e.preventDefault) { e.preventDefault(); }
        press(true);
    });
})(jQuery);
JS;
        return str_replace(
            ['__TEXTS__', '__ACTION__', '__FIRST__'],
            [wp_json_encode($texts), LANGFORGE_Woo_Strings::AJAX_ACTION, LANGFORGE_Woo_Strings::STEPS[0]],
            $script
        );
    }

    // =========================================================================
    // What a translation may hold
    // =========================================================================

    /**
 * A translation as it is saved. The texts of the emails are saved the way WooCommerce saves the fields they come from
 * (WC_Settings_API::validate_text_field and validate_textarea_field both give wp_kses_post( trim( $text ) )): a link in
 * the footer or in the additional content ("<a href>") is part of the text, and the tags WordPress allows in a post are
 * the ones that stay. The same goes for the domains whose strings a plugin hands over through the WPML string hooks
 * (LANGFORGE_WPML_Strings): they are texts its admin typed in an editor (the message of the Complianz cookie banner may
 * hold a link), and the plugin prints the translation where it prints its own text. Every other domain is plain text,
 * as it was.
 *
 * @param string $domain The domain of the string.
 * @param mixed $value What was posted (already unslashed).
 * @return string
 */
    public static function sanitize_translation($domain, $value) {
        if ($domain === LANGFORGE_Woo_Strings::DOMAIN_EMAILS || (class_exists('LANGFORGE_WPML_Strings') && LANGFORGE_WPML_Strings::is_wpml_domain($domain))) {
            return is_string($value) ? wp_kses_post(trim($value)) : '';
        }
        return sanitize_textarea_field($value);
    }

    // =========================================================================
    // The list
    // =========================================================================

    /**
 * The rows of the strings table as the list shows them: one entry per name, with its source language and its
 * translations. Two strings of one name in two domains ("Weight" of an attribute and "Weight" of the shop) are two
 * strings: the entry keeps the first domain the list met and holds that domain's texts only (saving the row writes to
 * that domain, so texts of the other one in it would be written over its own), and names the other domains in 'also_in'.
 *
 * @param object $rows Rows of the table, sorted by domain, name and language.
 * @return array<string,array{source_lang:string,source_id:int,domain:string,translations:array<string,string>,also_in:string}>
 */
    public static function group_rows(array $rows) {
        $unique = [];
        foreach ($rows as $row) {
            $name = $row->string_name;
            if (!isset($unique[$name])) {
                $unique[$name] = [
                    'source_lang'  => $row->string_language,
                    'source_id'    => (int) $row->id,
                    'domain'       => $row->string_domain,
                    'translations' => [],
                    'also_in'      => [],
                ];
            }
            if ($unique[$name]['domain'] !== $row->string_domain) {
                if (!in_array($row->string_domain, $unique[$name]['also_in'], true)) {
                    $unique[$name]['also_in'][] = $row->string_domain;
                }
                continue;
            }
            // The earliest record is the real source (the first language registered for this string).
            if ((int) $row->id < $unique[$name]['source_id']) {
                $unique[$name]['source_lang'] = $row->string_language;
                $unique[$name]['source_id'] = (int) $row->id;
            }
            $unique[$name]['translations'][$row->string_language] = $row->string_value;
        }
        return $unique;
    }

    /**
 * Whether the cell of the language a text is written in is read-only. The source text of an email is edited in the settings
 * of the email (the list takes it from there when they are saved): a change typed here would change nothing a customer reads.
 * The source of any other string is read on a page in the language of the site, so there it stays editable.
 */
    public static function source_cell_is_locked($domain) {
        return $domain === LANGFORGE_Woo_Strings::DOMAIN_EMAILS;
    }

    /**
 * The inside of one cell of the list: the text of a string in one language.
 *
 * @param string $name The name of the string (the key of an email text).
 * @param string $code The language of the cell.
 * @param string $domain The domain of the string.
 * @param bool $is_source The cell is the one of the language the text was written in.
 * @param string $value What the cell holds.
 */
    public static function render_translation_cell($name, $code, $domain, $is_source, $value) {
        if ($is_source && self::source_cell_is_locked($domain)) {
            ?>
            <textarea readonly rows="2" class="widefat lf-source-readonly" style="background:#f0f0f0;"
                      aria-label="<?php esc_attr_e('Source value (read-only)', 'langforge'); ?>"><?php echo esc_textarea($value); ?></textarea>
            <small style="color:#666;"><?php esc_html_e('(source: edit it in the email settings of WooCommerce)', 'langforge'); ?></small>
            <?php
            return;
        }
        ?>
        <textarea name="strings[<?php echo esc_attr($name); ?>][<?php echo esc_attr($code); ?>]"
                  class="widefat" rows="2" <?php echo $is_source ? 'style="background:#f0f0f0;"' : ''; ?>><?php echo esc_textarea($value); ?></textarea>
        <?php if ($is_source): ?>
            <small style="color:#666;"><?php esc_html_e('(source)', 'langforge'); ?></small>
        <?php endif; ?>
        <?php
    }

    /**
 * The glossary check of a save of translated strings (BUG-LANG-GLOSS-02).
 *
 * Each saved text of a language other than the source is checked against the source text of its string
 * (LANGFORGE_Glossary::validate_translation); the terms of a language pair are read once. A string whose source
 * text was not posted (the source cell of an email text is read-only on the screen) takes it from the table. It
 * only reports: the texts are saved before this runs.
 *
 * @param array<int,array{name:string,domain:string,lang:string,value:string,source:?string}> $saved
 * @param string $source_lang The language the strings are written in.
 * @return array<int,array{name:string,domain:string,lang:string,warnings:string}>
 */
    public static function glossary_report(array $saved, $source_lang) {
        if (!$saved || !class_exists('LANGFORGE_Glossary')) {
            return [];
        }
        $glossary = LANGFORGE_Glossary::instance();
        $terms    = [];
        $sources  = [];
        $report   = [];
        foreach ($saved as $row) {
            $lang = $row['lang'];
            if (!isset($terms[$lang])) {
                $terms[$lang] = (array) $glossary->get_terms($source_lang, $lang);
            }
            if (!$terms[$lang]) {
                continue; // no term for this pair: nothing to follow
            }
            $source = $row['source'];
            if ($source === null || $source === '') {
                $domain = $row['domain'];
                if (!isset($sources[$domain])) {
                    $sources[$domain] = [];
                    foreach ((array) LANGFORGE_String_Translation::instance()->get_strings($domain, $source_lang) as $source_row) {
                        $sources[$domain][$source_row->string_name] = (string) $source_row->string_value;
                    }
                }
                $source = $sources[$domain][$row['name']] ?? '';
            }
            if ($source === '') {
                continue;
            }
            $warnings = $glossary->validate_translation($source, $row['value'], $source_lang, $lang, $terms[$lang]);
            if ($warnings) {
                $report[] = ['name' => $row['name'], 'domain' => $row['domain'], 'lang' => $lang, 'warnings' => $warnings];
            }
        }
        return $report;
    }

    /** The notice after a save: which saved translations do not follow the glossary, and which terms. Nothing when none. */
    public static function render_glossary_report(array $report) {
        if (!$report) {
            return;
        }
        echo '<div class="notice notice-warning"><p><strong>' . esc_html__('Glossary: saved, but these translations do not follow the glossary.', 'langforge') . '</strong></p><ul style="list-style:disc;margin-left:18px;">';
        foreach ($report as $item) {
            echo '<li><strong>' . esc_html($item['name']) . '</strong> (' . esc_html(strtoupper($item['lang'])) . '): ' . esc_html(implode(' ', $item['warnings'])) . '</li>';
        }
        echo '</ul></div>';
    }

    /** The note under a name that other domains use too. */
    public static function render_other_domains_note(array $domains) {
        if (!$domains) {
            return;
        }
        /* translators: %s: names of the other domains that hold a string of the same name. */
        $text = sprintf(__('Same name also in: %s. Pick that domain in the domain filter to translate it.', 'langforge'), implode(', ', $domains));
        echo '<br><small class="lf-also-in" style="color:#92400e;">' . esc_html($text) . '</small>';
    }

    /**
 * A short one-line look at the text behind a name that is a key (the texts of the emails are listed under keys such as
 * "customer_processing_order:subject", which tell a person little). Other strings are their own name: no excerpt.
 */
    public static function source_excerpt($domain, $value) {
        if ($domain !== LANGFORGE_Woo_Strings::DOMAIN_EMAILS || !is_string($value)) {
            return '';
        }
        $line = trim((string) preg_replace('/\s+/u', ' ', $value));
        if ($line === '') {
            return '';
        }
        return mb_strlen($line) > self::EXCERPT_LENGTH ? rtrim(mb_substr($line, 0, self::EXCERPT_LENGTH - 1)) . '…' : $line;
    }
}
