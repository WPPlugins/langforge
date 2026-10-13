<?php
/**
 * WooCommerce texts in the list of strings, without a page being shown.
 *
 * A string reached the list only after a page that prints it had been shown to a visitor (the gettext filter
 * queues it, the end of the request writes it). The texts of a shop that matter most never wait on a page:
 * the names of attributes and of their values, and the subject, heading and additional content a shop owner
 * writes in the email settings. This class puts them in the list when they are saved, and finds the ones that
 * were saved before (the "Find WooCommerce strings" button of the Strings screen runs it in small batches).
 *
 * Each kind is listed under the domain and the name the code that shows it already looks it up by, so a
 * translation a person enters on the Strings screen is the one the shop reads, and a row that is there is
 * never replaced or doubled:
 *
 * - the name of an attribute (global or local to a product): domain woocommerce-attributes, the name is the
 * label; read by the woocommerce_attribute_label filter (LANGFORGE_WooCommerce::translate_attribute_label);
 * - the name of a value of a global attribute (a term of pa_*): domain taxonomy, the name is the term name as a
 * person reads it; read by the term filters of LANGFORGE_String_Translation. A value that has a translated
 * value of its own (linked in "Language & Translations") is read from that one, as before;
 * - the texts of an email and the footer text: domain woocommerce-emails, the name is a key "<email id>:<field>".
 * A text is long and has line breaks and brackets, which the Strings screen cannot post as a name; the key
 * stays when a person edits the text, so the translation stays with it. read by translate_email_settings
 * and filter_footer_text when an email is written in another language than the site's.
 *
 * A name the screen could not save a translation for (brackets, line breaks, tags, more than 160 characters) is
 * left out: it would be a cell that does nothing.
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

if (false) {
    class LANGFORGE_Core {}
    class LANGFORGE_String_Translation {}
    class LANGFORGE_Post_Translation {}
    class LANGFORGE_Taxonomy_Translation {}
}

class LANGFORGE_Woo_Strings {

    const DOMAIN_ATTRIBUTES = 'woocommerce-attributes';
    const DOMAIN_TERMS      = 'taxonomy';
    const DOMAIN_EMAILS     = 'woocommerce-emails';
    const FOOTER_OPTION     = 'woocommerce_email_footer_text';
    const FOOTER_KEY        = 'footer_text';
    const NAME_LENGTH       = 160;
    /** The admin-ajax action of the "Find WooCommerce strings" button of the Strings screen. */
    const AJAX_ACTION       = 'langforge_find_woo_strings';
    /** The option that holds where the pass stands (not autoloaded: only the button reads it). */
    const PLACE_OPTION      = 'langforge_find_woo_place';
    /** How long a saved place is trusted, in seconds: older than this, the pass starts from the beginning. */
    const PLACE_TTL         = 86400;
    /** How many left-out names the place remembers (a hash each); past this a name is still counted, but may be counted twice. */
    const MAX_SKIPPED_KEYS  = 1000;

    /**
 * The fields of an email's settings that hold a text a person writes: the subject and the heading with the variants
 * WooCommerce adds to them (subject_full, subject_paid, subject_partial, heading_partial, ...), the additional
 * content and the preheader. Found by their shape, not from a list, so a version of WooCommerce that names a new
 * variant needs no release of this plugin; recipient, cc, bcc, email_type and the like are never texts.
 */
    const EMAIL_FIELD_PATTERN = '/^(?:(?:subject|heading)(?:_[a-z]+)?|additional_content|preheader)$/';

    private static $instance = null;

    /** @var array<string,bool> The rows already sent in this request ("domain\0name"). */
    private $sent = [];

    /** @var array<string,bool> The names this request left out, by the hash of "domain\0name" (see take_skipped_keys). */
    private $skipped_keys = [];

    private $hooked = false;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
    }

    /** Start listening: the saves that list a string, and (in the admin) the button that finds the ones saved before. */
    public function register_hooks() {
        if ($this->hooked) {
            return;
        }
        $this->hooked = true;
        add_action('woocommerce_attribute_added', [$this, 'on_attribute_saved'], 10, 2);
        add_action('woocommerce_attribute_updated', [$this, 'on_attribute_saved'], 10, 2);
        // After Lang Forge has saved the language of the term (priority 10).
        add_action('created_term', [$this, 'on_term_saved'], 20, 3);
        add_action('edited_term', [$this, 'on_term_saved'], 20, 3);
        // After the variations and the synchronisation of the product (20, 30).
        add_action('woocommerce_new_product', [$this, 'on_product_saved'], 25, 2);
        add_action('woocommerce_update_product', [$this, 'on_product_saved'], 25, 2);
        add_action('added_option', [$this, 'on_option_added'], 10, 2);
        add_action('updated_option', [$this, 'on_option_updated'], 10, 3);
        // The texts of an email are read where WooCommerce makes the email objects (an email written for the order of
        // a customer is also rewritten by LANGFORGE_WooCommerce when it switches the language), and the footer text
        // where the template reads it.
        add_action('woocommerce_email', [$this, 'on_mailer_ready']);
        add_filter('option_' . self::FOOTER_OPTION, [$this, 'filter_footer_text']);
        // The button of the Strings screen that lists what the shop saved before.
        add_action('wp_ajax_' . self::AJAX_ACTION, [$this, 'ajax_find']);
    }

    // =========================================================================
    // Names
    // =========================================================================

    /**
 * Whether a name survives the Strings screen: what the screen posts back (the name as a person reads it, whitespace
 * as sanitize_text_field leaves it, brackets would split the field name) is the name itself.
 */
    public static function is_savable_name($name) {
        if (!is_string($name) || $name === '' || mb_strlen($name) > self::NAME_LENGTH) {
            return false;
        }
        if (strpbrk($name, '[]') !== false) {
            return false;
        }
        return sanitize_text_field($name) === $name && wp_specialchars_decode($name, ENT_QUOTES) === $name;
    }

    /** The email id of the option that holds the settings of an email ("woocommerce_new_order_settings"), or null. */
    public static function email_id_of_option($option) {
        if (!is_string($option) || preg_match('/^woocommerce_([A-Za-z0-9_\-]+)_settings$/', $option, $m) !== 1) {
            return null;
        }
        return $m[1];
    }

    /** Whether a field of an email's settings holds a text a person writes (see EMAIL_FIELD_PATTERN). */
    public static function is_email_text_field($field) {
        return is_string($field) && preg_match(self::EMAIL_FIELD_PATTERN, $field) === 1;
    }

    private static function email_key($email_id, $field) {
        return $email_id . ':' . $field;
    }

    private function default_language() {
        return LANGFORGE_Core::instance()->get_default_language();
    }

    // =========================================================================
    // Registration: what is listed
    // =========================================================================

    /**
 * List names of attributes (labels), as the label filter looks them up.
 *
 * @param array<int,mixed> $labels
 * @return array{seen:int,added:int,skipped:int}
 */
    public function register_labels(array $labels) {
        return $this->register_named(self::DOMAIN_ATTRIBUTES, $labels, false);
    }

    /**
 * List the names of values of global attributes, as a person reads them. The names are given as stored
 * ("Black &amp; White"); the row is named the way the screen posts it ("Black & White") and found again by
 * LANGFORGE_String_Translation::translate_taxonomy_string.
 *
 * @param array<int,mixed> $names
 * @return array{seen:int,added:int,skipped:int}
 */
    public function register_term_names(array $names) {
        return $this->register_named(self::DOMAIN_TERMS, $names, true);
    }

    /**
 * @param string $domain
 * @param array<int,mixed> $names
 * @param bool $decode Names come as WordPress stores them (entities).
 * @return array{seen:int,added:int,skipped:int}
 */
    private function register_named($domain, array $names, $decode) {
        $rows = [];
        $skipped = 0;
        foreach ($names as $name) {
            if (!is_string($name) || trim($name) === '') {
                continue;
            }
            $name = $decode ? wp_specialchars_decode($name, ENT_QUOTES) : $name;
            // A number or a single character ("42", "M") is the same in every language, and a page that shows it does not
            // list it either: the one rule of the gettext path.
            if (!LANGFORGE_String_Translation::is_listable_text($name)) {
                continue;
            }
            // The same name twice in a request (a local attribute many products share) is listed, or left out, once.
            $key = $domain . "\0" . $name;
            if (isset($this->sent[$key])) {
                continue;
            }
            $this->sent[$key] = true;
            if (!self::is_savable_name($name)) {
                $skipped++;
                $this->skipped_keys[md5($key)] = true;
                continue;
            }
            $rows[] = ['domain' => $domain, 'name' => $name, 'value' => $name];
        }
        $added = $rows ? LANGFORGE_String_Translation::instance()->register_missing($rows) : 0;
        return ['seen' => count($rows), 'added' => $added, 'skipped' => $skipped];
    }

    /**
 * List the texts of one email: the fields of its settings that hold a text. The row of a field says what the
 * settings say now; its translations stay.
 *
 * @param string $email_id
 * @param array<string,mixed> $settings
 * @return array{seen:int,added:int,skipped:int}
 */
    public function register_email_settings($email_id, array $settings) {
        $seen = 0;
        $added = 0;
        $skipped = 0;
        foreach ($settings as $field => $text) {
            if (!self::is_email_text_field($field) || !is_string($text) || trim($text) === '') {
                continue;
            }
            $key = self::email_key($email_id, $field);
            if (!self::is_savable_name($key)) {
                $skipped++;
                $this->skipped_keys[md5(self::DOMAIN_EMAILS . "\0" . $key)] = true;
                continue;
            }
            $seen++;
            if (LANGFORGE_String_Translation::instance()->upsert_source(self::DOMAIN_EMAILS, $key, $text) === 'added') {
                $added++;
            }
        }
        return ['seen' => $seen, 'added' => $added, 'skipped' => $skipped];
    }

    /**
 * List the footer text of the emails.
 *
 * @param mixed $text
 * @return array{seen:int,added:int,skipped:int}
 */
    public function register_footer($text) {
        if (!is_string($text) || trim($text) === '') {
            return ['seen' => 0, 'added' => 0, 'skipped' => 0];
        }
        $added = LANGFORGE_String_Translation::instance()->upsert_source(self::DOMAIN_EMAILS, self::FOOTER_KEY, $text) === 'added' ? 1 : 0;
        return ['seen' => 1, 'added' => $added, 'skipped' => 0];
    }

    // =========================================================================
    // Registration: when it is saved
    // =========================================================================

    /** A global attribute was added or changed (woocommerce_attribute_added / _updated). */
    public function on_attribute_saved($attribute_id, $data = []) {
        if (is_array($data) && isset($data['attribute_label'])) {
            $this->register_labels([$data['attribute_label']]);
        }
    }

    /** A term was created or edited (created_term / edited_term): a value of a global attribute in the language of the site is listed. */
    public function on_term_saved($term_id, $tt_id = 0, $taxonomy = '') {
        if (!is_string($taxonomy) || strpos($taxonomy, 'pa_') !== 0) {
            return;
        }
        $core = LANGFORGE_Core::instance();
        // A term made on a page of another language would be read through the translations of that language.
        if ($core->get_current_language() !== $core->get_default_language()) {
            return;
        }
        $term = get_term($term_id, $taxonomy);
        if (!is_object($term) || is_wp_error($term) || !isset($term->name)) {
            return;
        }
        if (LANGFORGE_Taxonomy_Translation::instance()->get_term_language($term_id, $taxonomy) !== $core->get_default_language()) {
            return;
        }
        $this->register_term_names([$term->name]);
    }

    /** A product was saved (woocommerce_new_product / woocommerce_update_product): the names of its local attributes are listed. */
    public function on_product_saved($product_id, $product = null) {
        if (!is_object($product) || !method_exists($product, 'get_attributes')) {
            $product = function_exists('wc_get_product') ? wc_get_product($product_id) : null;
        }
        if (!is_object($product) || !method_exists($product, 'get_attributes')) {
            return;
        }
        if (LANGFORGE_Post_Translation::instance()->get_post_language($product_id) !== $this->default_language()) {
            return;
        }
        $labels = [];
        foreach ((array) $product->get_attributes() as $attribute) {
            if (is_object($attribute) && method_exists($attribute, 'is_taxonomy') && !$attribute->is_taxonomy() && method_exists($attribute, 'get_name')) {
                $labels[] = $attribute->get_name();
            }
        }
        if ($labels) {
            $this->register_labels($labels);
        }
    }

    /** An option was added (added_option). */
    public function on_option_added($option, $value) {
        $this->on_option_updated($option, null, $value);
    }

    /** An option was changed (updated_option): the settings of an email, or the footer text. */
    public function on_option_updated($option, $old_value, $value) {
        if (!is_string($option) || strpos($option, 'woocommerce_') !== 0) {
            return;
        }
        if ($option === self::FOOTER_OPTION) {
            $this->register_footer($value);
            return;
        }
        $email_id = self::email_id_of_option($option);
        if ($email_id !== null && is_array($value)) {
            $this->register_email_settings($email_id, $value);
        }
    }

    // =========================================================================
    // Reading: what an email says
    // =========================================================================

    /**
 * Whether what is being written now is written in another language than the site's: a page in that language, or
 * an email the plugin writes in the language of an order (from the admin too, switch_language). The settings
 * screens of WooCommerce are neither: they show the text as the owner saved it.
 */
    private function writes_in_another_language() {
        $core = LANGFORGE_Core::instance();
        $current = $core->get_current_language();
        if (!$current || $current === $core->get_default_language()) {
            return false;
        }
        return !(is_admin() && !wp_doing_ajax() && !$core->is_language_switched());
    }

    /**
 * The settings of an email with the texts the Strings screen holds for the language in use. A field with no
 * translation keeps the text the owner wrote.
 *
 * @param array<string,mixed> $settings
 * @param string $email_id
 * @return array<string,mixed>
 */
    public function translate_email_settings(array $settings, $email_id) {
        if (!$this->writes_in_another_language() || !is_string($email_id) || $email_id === '') {
            return $settings;
        }
        $strings = LANGFORGE_String_Translation::instance();
        foreach ($settings as $field => $text) {
            if (!self::is_email_text_field($field) || !is_string($text) || trim($text) === '') {
                continue;
            }
            $translated = $strings->translate_known(self::email_key($email_id, $field), self::DOMAIN_EMAILS);
            if (is_string($translated) && trim($translated) !== '') {
                $settings[$field] = $translated;
            }
        }
        return $settings;
    }

    /** An email object (WC_Email) holds the translated settings from now on. */
    public function translate_email_object($email) {
        if (!is_object($email) || !isset($email->id) || !is_string($email->id) || !isset($email->settings) || !is_array($email->settings)) {
            return;
        }
        $email->settings = $this->translate_email_settings($email->settings, $email->id);
    }

    /**
 * Whether this request can save the settings of an email. WC_Settings_API::update_option writes the whole
 * $this->settings of the email, so an email object that holds translations would put them over the owner's text:
 * the mailer is not translated in such a request.
 *
 * What saves: a REST request that is not a read (the REST controller of the emails, the block email editor), and
 * a POST to the settings screen of WooCommerce in the admin (process_admin_options). A read that asks WordPress
 * for another method (?_method=, X-HTTP-Method-Override) is a write. REST is known from WordPress, and from the
 * address too: the mailer may be made on init, before WordPress defines REST_REQUEST.
 *
 * An email written for the language of an order does not come through here (translate_email_object reads the
 * saved row again for it), and neither does a page that posts (the checkout sends emails, it never saves them).
 */
    private function request_may_save_email_settings() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- compared with constants, never used.
        $override = (isset($_GET['_method']) && is_string($_GET['_method']) && $_GET['_method'] !== '') // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only told apart from a read, nothing is saved here.
            || !empty($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
        if (in_array($method, ['GET', 'HEAD'], true) && !$override) {
            return false;
        }

        $rest = function_exists('wp_is_serving_rest_request') ? (bool) wp_is_serving_rest_request() : (defined('REST_REQUEST') && REST_REQUEST);
        if (!$rest) {
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- searched for a prefix, never used.
            $prefix = function_exists('rest_get_url_prefix') ? rest_get_url_prefix() : 'wp-json';
            $rest = (is_string($prefix) && $prefix !== '' && strpos($uri, rtrim($prefix, '/') . '/') !== false)
                || !empty($_GET['rest_route']); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only told apart from a page, nothing is saved here.
        }
        if ($rest) {
            return true;
        }

        $screen = isset($_REQUEST['page']) && is_string($_REQUEST['page']) ? $_REQUEST['page'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- compared with a constant, never used.
        return $method === 'POST' && is_admin() && $screen === 'wc-settings';
    }

    /** WooCommerce made its emails ('woocommerce_email'): on a page in another language they are written in it. */
    public function on_mailer_ready($mailer) {
        if (!is_object($mailer) || !method_exists($mailer, 'get_emails') || !$this->writes_in_another_language()
            || $this->request_may_save_email_settings()) {
            return;
        }
        foreach ((array) $mailer->get_emails() as $email) {
            $this->translate_email_object($email);
        }
    }

    /** The footer text of the emails, read by the template from its option. */
    public function filter_footer_text($value) {
        if (!is_string($value) || trim($value) === '' || !$this->writes_in_another_language()) {
            return $value;
        }
        $translated = LANGFORGE_String_Translation::instance()->translate_known(self::FOOTER_KEY, self::DOMAIN_EMAILS);
        return (is_string($translated) && trim($translated) !== '') ? $translated : $value;
    }

    // =========================================================================
    // The pass: what was saved before this version
    // =========================================================================

    /** The steps of the pass, in order. */
    const STEPS = ['attributes', 'emails', 'terms', 'products'];

    /** The most rows a request reads of a big list (values of attributes, products). */
    const MAX_BATCH = 200;

    /**
 * One step of the pass that lists what the shop already holds. The "Find WooCommerce strings" button asks for a
 * step, gets where to go on, and asks again until nothing is left; a request never reads more than a batch of a
 * long list, so a shop with tens of thousands of products is read in as many small requests as it takes.
 *
 * The pass reads the site in its own language (what is listed is the text the owner wrote, not a translation
 * of it) and lists under the keys saving uses, so the two never double a string and a second pass adds nothing.
 *
 * @param string $step One of STEPS; anything else starts from the beginning.
 * @param int $cursor Where to go on in the step: the offset in the values of attributes, the id of the last
 * row read in the products. 0 starts the step.
 * @param int $batch How many rows of a long list to read.
 * @return array{step:string,cursor:int,done:bool,seen:int,added:int,skipped:int} step is the one to ask for next,
 * '' when everything was read.
 */
    public function sweep($step = 'attributes', $cursor = 0, $batch = 100) {
        $step = in_array($step, self::STEPS, true) ? $step : self::STEPS[0];
        $cursor = max(0, (int) $cursor);
        $batch = max(1, min(self::MAX_BATCH, (int) $batch));

        $core = LANGFORGE_Core::instance();
        $default = $core->get_default_language();
        $switched = $core->get_current_language() !== $default && $core->switch_language($default);
        try {
            switch ($step) {
                case 'emails':
                    $result = $this->sweep_emails();
                    $next = ['terms', 0];
                    break;
                case 'terms':
                    $result = $this->sweep_terms($cursor, $batch, $default);
                    $next = $result['more'] ? ['terms', $cursor + $batch] : ['products', 0];
                    break;
                case 'products':
                    $result = $this->sweep_products($cursor, $batch, $default);
                    $next = $result['more'] ? ['products', $result['last']] : ['', 0];
                    break;
                default:
                    $result = $this->sweep_attributes();
                    $next = ['emails', 0];
            }
        } finally {
            if ($switched) {
                $core->restore_language();
            }
        }

        return [
            'step'    => $next[0],
            'cursor'  => $next[1],
            'done'    => $next[0] === '',
            'seen'    => $result['seen'],
            'added'   => $result['added'],
            'skipped' => $result['skipped'],
        ];
    }

    /** @return array{seen:int,added:int,skipped:int} The labels of the global attributes. */
    private function sweep_attributes() {
        $labels = [];
        if (function_exists('wc_get_attribute_taxonomies')) {
            foreach ((array) wc_get_attribute_taxonomies() as $attribute) {
                if (is_object($attribute) && isset($attribute->attribute_label)) {
                    $labels[] = $attribute->attribute_label;
                }
            }
        }
        return $labels ? $this->register_labels($labels) : ['seen' => 0, 'added' => 0, 'skipped' => 0];
    }

    /**
 * @return array{seen:int,added:int,skipped:int} The texts saved in the settings of the emails, and the footer text.
 *
 * The emails are the ones WooCommerce made (WC->mailer->get_emails: its own, and the ones other plugins add),
 * each read from the option that holds its settings, "woocommerce_<id>_settings". The options are not searched by a
 * pattern of their names: the settings of the payment and shipping methods carry the same pattern, and a shop with
 * many shipping zones has hundreds of them, which would crowd the emails out of any limit.
 */
    private function sweep_emails() {
        $total = ['seen' => 0, 'added' => 0, 'skipped' => 0];
        foreach ($this->email_ids() as $email_id) {
            $settings = get_option('woocommerce_' . $email_id . '_settings');
            if (is_array($settings)) {
                $total = self::sum($total, $this->register_email_settings($email_id, $settings));
            }
        }
        return self::sum($total, $this->register_footer(get_option(self::FOOTER_OPTION, '')));
    }

    /** @return string The ids of the emails WooCommerce has, once each, in the order it lists them. */
    private function email_ids() {
        if (!function_exists('WC')) {
            return [];
        }
        $woocommerce = WC();
        $mailer = is_object($woocommerce) && method_exists($woocommerce, 'mailer') ? $woocommerce->mailer() : null;
        if (!is_object($mailer) || !method_exists($mailer, 'get_emails')) {
            return [];
        }
        $ids = [];
        foreach ((array) $mailer->get_emails() as $email) {
            // The id the settings are saved under, which the screen can post (the same test as for a saved option).
            if (is_object($email) && isset($email->id) && is_string($email->id) && self::email_id_of_option('woocommerce_' . $email->id . '_settings') === $email->id) {
                $ids[$email->id] = $email->id;
            }
        }
        return array_values($ids);
    }

    /**
 * A batch of the values of global attributes, in the language of the site.
 *
 * @return array{seen:int,added:int,skipped:int,more:bool}
 */
    private function sweep_terms($offset, $batch, $default) {
        $result = ['seen' => 0, 'added' => 0, 'skipped' => 0, 'more' => false];
        $taxonomies = function_exists('wc_get_attribute_taxonomy_names') ? array_values(array_filter((array) wc_get_attribute_taxonomy_names(), 'is_string')) : [];
        if (!$taxonomies) {
            return $result;
        }
        $terms = get_terms([
            'taxonomy'               => $taxonomies,
            'hide_empty'             => false,
            'number'                 => $batch,
            'offset'                 => $offset,
            'orderby'                => 'term_id',
            'order'                  => 'ASC',
            'update_term_meta_cache' => false,
            // The list is read whole, as stored: a language filter would take rows out of a batch and end the step early.
            'lf_skip_language_filter' => true,
        ]);
        if (!is_array($terms)) {
            return $result;
        }
        $result['more'] = count($terms) >= $batch;
        $ids = [];
        foreach ($terms as $term) {
            if (is_object($term) && isset($term->term_id)) {
                $ids[] = (int) $term->term_id;
            }
        }
        // The translations of a value are values of their own; only the ones in the language of the site are sources.
        $elsewhere = array_flip($this->term_ids_in_other_languages($ids, $default));
        $names = [];
        foreach ($terms as $term) {
            if (is_object($term) && isset($term->term_id, $term->name) && !isset($elsewhere[(int) $term->term_id])) {
                $names[] = $term->name;
            }
        }
        return array_merge($result, $names ? $this->register_term_names($names) : []);
    }

    /**
 * A batch of the names of local attributes (the ones a product holds of its own), by the id of the row of the
 * product's attributes read last.
 *
 * @return array{seen:int,added:int,skipped:int,more:bool,last:int}
 */
    private function sweep_products($after, $batch, $default) {
        global $wpdb;
        $result = ['seen' => 0, 'added' => 0, 'skipped' => 0, 'more' => false, 'last' => (int) $after];
        $rows = $wpdb->get_results($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A bounded read of one meta key, paged by the primary key.
            "SELECT meta_id, post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_attributes' AND meta_id > %d ORDER BY meta_id ASC LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Core table name.
            (int) $after,
            $batch
        ));
        if (!is_array($rows) || !$rows) {
            return $result;
        }
        $result['more'] = count($rows) >= $batch;
        $post_ids = [];
        foreach ($rows as $row) {
            $post_ids[] = (int) $row->post_id;
            $result['last'] = max($result['last'], (int) $row->meta_id);
        }
        // A translation of a product holds the attributes in its language: they are not sources.
        $elsewhere = array_flip($this->post_ids_in_other_languages($post_ids, $default));
        $labels = [];
        foreach ($rows as $row) {
            if (isset($elsewhere[(int) $row->post_id])) {
                continue;
            }
            $attributes = maybe_unserialize($row->meta_value);
            if (!is_array($attributes)) {
                continue;
            }
            foreach ($attributes as $attribute) {
                if (is_array($attribute) && empty($attribute['is_taxonomy']) && isset($attribute['name']) && is_string($attribute['name'])) {
                    $labels[] = $attribute['name'];
                }
            }
        }
        return array_merge($result, $labels ? $this->register_labels($labels) : []);
    }

    /**
 * Of these terms, the ones a person put in another language than the site's, in one statement.
 *
 * @param int $ids
 * @return int
 */
    private function term_ids_in_other_languages(array $ids, $default) {
        global $wpdb;
        if (!$ids) {
            return [];
        }
        $found = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table; one bounded statement per batch.
            "SELECT element_id FROM {$wpdb->prefix}langforge_translations WHERE element_type LIKE %s AND language_code <> %s AND element_id IN (" . implode(', ', array_fill(0, count($ids), '%d')) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Own table; the list holds %d placeholders only.
            array_merge([$wpdb->esc_like('tax_pa_') . '%', $default], $ids)
        ));
        return array_map('intval', (array) $found);
    }

    /**
 * Of these posts, the ones a person put in another language than the site's, in one statement.
 *
 * @param int $ids
 * @return int
 */
    private function post_ids_in_other_languages(array $ids, $default) {
        global $wpdb;
        if (!$ids) {
            return [];
        }
        $found = $wpdb->get_col($wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One bounded statement per batch.
            "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_langforge_language' AND meta_value <> %s AND meta_value <> '' AND post_id IN (" . implode(', ', array_fill(0, count($ids), '%d')) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Core table; the list holds %d placeholders only.
            array_merge([$default], $ids)
        ));
        return array_map('intval', (array) $found);
    }

    /** @return array{seen:int,added:int,skipped:int} */
    private static function sum(array $a, array $b) {
        return ['seen' => $a['seen'] + $b['seen'], 'added' => $a['added'] + $b['added'], 'skipped' => $a['skipped'] + $b['skipped']];
    }

    /**
 * The "Find WooCommerce strings" button: one step of the pass (admin-ajax, for people who manage the site).
 *
 * The server writes where the pass stands after each step (see the place below), so a page that was closed or a
 * connection that dropped does not throw the work away: the next press (it asks with "begin") goes on from the place and
 * says so, "Start over" ("restart") throws the place away. Every press gets a new run, a token the page sends back with each
 * step; only the page that holds the run the server holds writes the place, so an old tab, or one that kept going after the
 * pass was finished elsewhere, cannot move it. A request with no run is the old stateless one: the page carries the counts
 * and nothing is saved.
 */
    public function ajax_find() {
        check_ajax_referer('langforge_admin_nonce', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Permission denied.', 'langforge')], 403);
            return;
        }
        if (!class_exists('WooCommerce')) {
            wp_send_json_error(['message' => __('WooCommerce is not active.', 'langforge')]);
            return;
        }
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above by check_ajax_referer.
        $step = isset($_POST['step']) ? sanitize_key(wp_unslash($_POST['step'])) : '';
        $cursor = isset($_POST['cursor']) ? absint(wp_unslash($_POST['cursor'])) : 0;
        // What the pass found and skipped in the steps before this one: with no place on the server the button keeps the
        // count and the server says it in words.
        $found = isset($_POST['found']) ? absint(wp_unslash($_POST['found'])) : 0;
        $skipped = isset($_POST['skipped']) ? absint(wp_unslash($_POST['skipped'])) : 0;
        $restart = isset($_POST['restart']) && absint(wp_unslash($_POST['restart'])) === 1;
        $begin = $restart || (isset($_POST['begin']) && absint(wp_unslash($_POST['begin'])) === 1);
        $run = isset($_POST['run']) ? sanitize_key(wp_unslash($_POST['run'])) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $place = null;
        $resumed = false;
        if ($begin) {
            $place = $restart ? null : $this->saved_place();
            $resumed = $place !== null;
            if ($resumed) {
                $step = $place['step'];
                $cursor = $place['cursor'];
            } else {
                $place = ['step' => in_array($step, self::STEPS, true) ? $step : self::STEPS[0], 'cursor' => $cursor, 'found' => 0, 'skipped_keys' => [], 'lang' => $this->default_language(), 'started' => time()];
            }
            $place['run'] = bin2hex(random_bytes(8));
            $this->write_place($place);
        } elseif ($run !== '') {
            $place = $this->place_of_run($run);
        }

        $this->skipped_keys = [];
        $result = $this->sweep($step, $cursor);

        if ($place === null) {
            $result['total_added'] = $found + $result['added'];
            $result['total_skipped'] = $skipped + $result['skipped'];
            $result['run'] = '';
        } else {
            $place['found'] += $result['added'];
            $over = $this->remember_skipped($place, $this->take_skipped_keys());
            $result['total_added'] = $place['found'];
            $result['total_skipped'] = count($place['skipped_keys']) + $over + (int) ($place['skipped_over'] ?? 0);
            $place['skipped_over'] = $over + (int) ($place['skipped_over'] ?? 0);
            $result['run'] = $place['run'];
            if ($result['done']) {
                delete_option(self::PLACE_OPTION);
            } else {
                $place['step'] = $result['step'];
                $place['cursor'] = $result['cursor'];
                $this->write_place($place);
            }
        }
        $result['resumed'] = $resumed;
        $message = self::progress_text($result['total_added'], $result['total_skipped'], $result['done']);
        $result['message'] = $resumed ? trim(__('Continuing the last search from where it stopped.', 'langforge') . ' ' . $message) : $message;
        wp_send_json_success($result);
    }

    // =========================================================================
    // The place of the pass
    // =========================================================================

    /**
 * The names the last sweep left out, by the hash of "domain\0name" (the request has registered each name once; the
 * hashes let the server count a name once over all the requests of a pass).
 *
 * @return array<string,bool>
 */
    public function take_skipped_keys() {
        $keys = $this->skipped_keys;
        $this->skipped_keys = [];
        return $keys;
    }

    /**
 * The place a pass stopped at, when it can be trusted: written by this code, for a step that exists, for the language of
 * the site, and not older than PLACE_TTL. Anything else is not a place (the pass starts from the beginning).
 *
 * @return array{run:string,step:string,cursor:int,found:int,skipped_keys:array<string,bool>,lang:string,started:int,updated:int}|null
 */
    public function saved_place() {
        $place = $this->read_place();
        if ($place === null || $place['lang'] !== $this->default_language() || time() - $place['updated'] > self::PLACE_TTL) {
            return null;
        }
        return $place;
    }

    /** @return array|null The place of the pass the page with this run is running: the run is the one the server holds. */
    private function place_of_run($run) {
        $place = $this->read_place();
        return $place !== null && hash_equals($place['run'], (string) $run) ? $place : null;
    }

    /** @return array|null The place as saved, if it has the shape this code writes. */
    private function read_place() {
        $place = get_option(self::PLACE_OPTION, null);
        if (!is_array($place)
            || !isset($place['run'], $place['step'], $place['cursor'], $place['found'], $place['lang'], $place['updated'])
            || !is_string($place['run']) || $place['run'] === ''
            || !is_string($place['step']) || !in_array($place['step'], self::STEPS, true)
            || !is_string($place['lang']) || (int) $place['updated'] <= 0) {
            return null;
        }
        $keys = isset($place['skipped_keys']) && is_array($place['skipped_keys']) ? $place['skipped_keys'] : [];
        return [
            'run'          => $place['run'],
            'step'         => $place['step'],
            'cursor'       => max(0, (int) $place['cursor']),
            'found'        => max(0, (int) $place['found']),
            'skipped_keys' => $keys,
            'skipped_over' => max(0, (int) ($place['skipped_over'] ?? 0)),
            'lang'         => $place['lang'],
            'started'      => (int) ($place['started'] ?? $place['updated']),
            'updated'      => (int) $place['updated'],
        ];
    }

    private function write_place(array $place) {
        $place['updated'] = time();
        update_option(self::PLACE_OPTION, $place, false);
    }

    /**
 * Add the names of one request to the ones the pass has left out. Past MAX_SKIPPED_KEYS a new name is not kept.
 *
 * @param array $place The place, by reference.
 * @param array $keys The hashes of this request.
 * @return int How many of the new names did not fit (they are counted, not kept).
 */
    private function remember_skipped(array &$place, array $keys) {
        $over = 0;
        foreach (array_keys($keys) as $key) {
            if (isset($place['skipped_keys'][$key])) {
                continue;
            }
            if (count($place['skipped_keys']) < self::MAX_SKIPPED_KEYS) {
                $place['skipped_keys'][$key] = true;
            } else {
                $over++;
            }
        }
        return $over;
    }

    /**
 * What the button says about the pass: how many strings were found so far, and at the end what the pass found and
 * what it left out. The server says it, not the script, so every count has the plural its language needs.
 *
 * "Nothing new" is said only when nothing was found and nothing was left out: a name the pass skipped (the screen
 * cannot save a translation under it) is not "already in the list".
 *
 * @param int $added New strings found by the steps so far.
 * @param int $skipped Names the steps left out.
 * @param bool $done The last step was done.
 * @return string Plain text ('' when there is nothing to say yet).
 */
    public static function progress_text($added, $skipped, $done) {
        $added = max(0, (int) $added);
        $skipped = max(0, (int) $skipped);
        if (!$done) {
            if ($added === 0) {
                return '';
            }
            /* translators: %d: number of new strings found so far. */
            return sprintf(_n('%d new string found so far.', '%d new strings found so far.', $added, 'langforge'), $added);
        }
        if ($added > 0) {
            /* translators: %d: number of new strings found. */
            $text = sprintf(_n('Done. %d new string is in the list.', 'Done. %d new strings are in the list.', $added, 'langforge'), $added);
        } elseif ($skipped > 0) {
            $text = __('Done. Nothing new was added.', 'langforge');
        } else {
            return __('Done. Nothing new: the list already has everything.', 'langforge');
        }
        if ($skipped > 0) {
            /* translators: %d: number of names the pass left out. */
            $text .= ' ' . sprintf(_n(
                '%d name was skipped: the screen cannot save a translation under a name with square brackets, line breaks, tags or more than 160 characters.',
                '%d names were skipped: the screen cannot save a translation under a name with square brackets, line breaks, tags or more than 160 characters.',
                $skipped,
                'langforge'
            ), $skipped);
        }
        return $text;
    }
}
