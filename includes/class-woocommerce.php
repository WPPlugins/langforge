<?php
/**
 * WooCommerce Integration - product translation, cart, checkout language support
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_WooCommerce {

    private static $instance = null;
    private $hooks_initialized = false;

    private const ORDER_LANGUAGE_META = '_langforge_order_language';
    /** WooCommerce session key: the language of the cart or checkout page the shopper was last shown. */
    private const SESSION_LANGUAGE = 'langforge_language';

    /** @var int Orders of the notifications being run, innermost last (0: not an order). */
    private $email_orders = [];
    /** @var array<string,bool> Notification hooks remember_email_order already listens on. */
    private $email_hooks = [];
    /** @var bool The current language is switched for the email being written. */
    private $email_language = false;
    /** @var int Locale switches held for that email: its own, plus any made on top of it. */
    private $email_locale_depth = 0;
    /** @var int How many notifications were running when that email started. */
    private $email_level = 0;
    /** @var bool The email that switched the language is one to the shop staff, written in the language of the site. */
    private $email_staff = false;
    /** @var int How many notifications were running when each email action started, innermost last. */
    private $email_action_marks = [];
    /** @var string The locale in use right before the locale of an email is switched to. */
    private $email_request_locale = '';
    /** @var array<string,callable> page => the filter that answers wc_get_page_id with the page being served, while WooCommerce checks whether it is one of its own. */
    private $cache_check_pages = [];
    /** @var object|null The email WooCommerce is about to set up the locale of (asked "may I switch?" a moment before). */
    private $email_next = null;
    /** @var array|null The email whose texts are written in the language of its order: the object, and its settings and form fields as they were. */
    private $email_texts = null;
    /** @var \SplObjectStorage|null Email object => the id it was registered under (see registered_email_id). Made when first needed. */
    private $email_ids = null;
    /** @var string The locale WP_Translation_Controller was on before the switch of an email whose texts were stale; it is given back when that switch is gone. '' for every other email. */
    private $email_translator_locale = '';

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function __construct() {
        add_action('plugins_loaded', [$this, 'maybe_init_hooks'], 20);
        add_action('woocommerce_loaded', [$this, 'maybe_init_hooks']);
        add_action('init', [$this, 'maybe_init_hooks'], 5);
        add_action('langforge_translation_created', [$this, 'maybe_init_hooks'], 1, 0);
        $this->maybe_init_hooks();
    }

    public function maybe_init_hooks() {
        if ($this->hooks_initialized) {
            return;
        }

        if (!class_exists('WooCommerce')) {
            return;
        }

        $this->init_hooks();
        $this->hooks_initialized = true;
    }

    private function init_hooks() {
        // The translated Shop page is the product archive of its language. After the Core resolver of translated pages
        // (priority 1) and before WooCommerce reads the query (WC_Query::pre_get_posts, priority 10).
        add_action('pre_get_posts', [$this, 'shop_page_as_product_archive'], 9);

        // Filter products by language on shop pages
        add_action('pre_get_posts', [$this, 'filter_products_by_language'], 20);

        // Cart: map product IDs when switching languages
        add_filter('woocommerce_cart_item_product_id', [$this, 'translate_cart_product_id']);
        add_filter('woocommerce_cart_item_permalink', [$this, 'translate_cart_item_permalink'], 10, 3);

        // Product URL translation
        add_filter('woocommerce_product_get_permalink', [$this, 'translate_product_permalink'], 10, 2);

        // Copy product data when creating translation
        add_action('langforge_translation_created', [$this, 'copy_product_data'], 10, 3);

        // The variations of a variable product go over to its translations (and stay in step with them)
        if (class_exists('LANGFORGE_WooCommerce_Variations')) {
            LANGFORGE_WooCommerce_Variations::instance()->register_hooks();
        }

        // The names of attributes and the texts of emails reach the list of strings when they are saved
        if (class_exists('LANGFORGE_Woo_Strings')) {
            LANGFORGE_Woo_Strings::instance()->register_hooks();
        }

        // Translate WooCommerce pages (shop, cart, checkout, account)
        add_filter('woocommerce_get_shop_page_id', [$this, 'translate_page_id']);
        add_filter('woocommerce_get_cart_page_id', [$this, 'translate_page_id']);
        add_filter('woocommerce_get_checkout_page_id', [$this, 'translate_page_id']);
        add_filter('woocommerce_get_myaccount_page_id', [$this, 'translate_page_id']);

        // Page caches: the translated Cart, Checkout and My account are kept out of them like the originals.
        // WooCommerce decides on 'wp_headers' at 5 (before 10.1: on 'wp' at 10), so these go around it.
        add_filter('wp_headers', [$this, 'cache_check_starts'], 4);
        add_filter('wp_headers', [$this, 'cache_check_ends'], 6);
        add_action('wp', [$this, 'cache_check_starts'], 9);
        add_action('wp', [$this, 'cache_check_ends'], 11);

        // Order email language
        add_action('woocommerce_new_order', [$this, 'save_order_language'], 10, 2);
        // The Checkout block places its order through the Store API, a REST request whose address
        // names no language: the language comes from the pages the shopper was shown before it.
        add_action('woocommerce_store_api_checkout_update_order_meta', [$this, 'save_draft_order_language']);
        add_action('template_redirect', [$this, 'remember_storefront_language'], 20);
        // ...and so is the address WooCommerce sends the shopper to afterwards (the thank-you page).
        add_filter('woocommerce_get_checkout_order_received_url', [$this, 'order_received_url_in_order_language'], PHP_INT_MAX, 2);
        // The email objects as their constructors made them: before any of them has sent anything.
        add_action('woocommerce_email', [$this, 'remember_email_ids'], PHP_INT_MIN);
        add_filter('woocommerce_allow_switching_email_locale', [$this, 'email_comes_next'], PHP_INT_MIN, 2);
        add_filter('woocommerce_email_setup_locale', [$this, 'setup_email_locale']);
        // Last on both filters of WC_Email::restore_locale: what counts is the answer WooCommerce acts on.
        add_filter('woocommerce_allow_restoring_email_locale', [$this, 'email_restore_allowed'], PHP_INT_MAX, 2);
        add_filter('woocommerce_email_restore_locale', [$this, 'restore_email_locale'], PHP_INT_MAX);
        add_action('switch_locale', [$this, 'count_locale_switch']);
        add_action('restore_previous_locale', [$this, 'count_locale_restore']);
        // Which order an email is about: the notifications WooCommerce runs for its email actions,
        // the ones it fires directly, and "send order details" of the order screen and the REST API.
        add_filter('woocommerce_email_actions', [$this, 'watch_email_actions'], PHP_INT_MAX);
        $this->watch_order_email_hook('woocommerce_fulfillment_created_notification');
        $this->watch_order_email_hook('woocommerce_fulfillment_updated_notification');
        $this->watch_order_email_hook('woocommerce_fulfillment_deleted_notification');
        $this->watch_order_email_hook('woocommerce_rest_order_actions_email_send');
        add_action('woocommerce_before_resend_order_emails', [$this, 'remember_email_order'], PHP_INT_MIN);
        add_action('woocommerce_after_resend_order_email', [$this, 'forget_email_order'], PHP_INT_MAX);
        // An email that fails never comes back through the hooks above. Where the request goes on
        // after it (the background email queue, an Action Scheduler job), the next one starts clean.
        add_filter('woocommerce_allow_send_queued_transactional_email', [$this, 'queued_email_starts'], PHP_INT_MIN);
        add_action('action_scheduler_before_execute', [$this, 'reset_email_state'], PHP_INT_MIN, 0);
        add_action('action_scheduler_failed_execution', [$this, 'reset_email_state'], PHP_INT_MIN, 0);

        // Translate add-to-cart button text and other WC strings
        add_filter('woocommerce_product_add_to_cart_text', [$this, 'translate_add_to_cart_text'], 10, 2);
        add_filter('woocommerce_product_single_add_to_cart_text', [$this, 'translate_single_add_to_cart_text'], 10, 2);

        // Sync product price/SKU between translations. WooCommerce writes the meta of a product AFTER save_post_product
        // has fired (its meta box runs on save_post, and a CRUD save, $product->save, does not fire save_post_product at
        // all unless the post row changes), so the values are taken when the data store is done: woocommerce_update_product
        // and woocommerce_new_product (second argument the WC_Product). save_post_product stays for saves that do not go
        // through the data store (wp_update_post with meta_input, an importer that writes the meta first); running both
        // is harmless, the pass is the same one and writes only what differs.
        add_action('woocommerce_update_product', [$this, 'sync_product_meta'], 20, 2);
        add_action('woocommerce_new_product', [$this, 'sync_product_meta'], 20, 2);
        add_action('save_post_product', [$this, 'sync_product_meta'], 20, 2);

        // Add WooCommerce specific data to product translation meta box
        add_action('langforge_meta_box_after_translations', [$this, 'product_meta_box_info']);

        // Translate product attributes
        add_filter('woocommerce_attribute_label', [$this, 'translate_attribute_label'], 10, 3);

        // Mini cart widget translation
        add_filter('woocommerce_cart_item_name', [$this, 'translate_cart_item_name'], 10, 3);

        // Breadcrumb translation for shop
        add_filter('woocommerce_get_breadcrumb', [$this, 'translate_breadcrumbs']);
    }

    /**
 * The Shop page of a language is the product archive of that language.
 *
 * `/shop/` is a product archive query: WooCommerce registers the archive on the address of its Shop page, and
 * WC_Query::pre_get_posts builds the catalogue for it (ordering, per page, visibility, the layered filters).
 * The translated Shop page has no such rule, so `/es/tienda/` reaches WordPress as the page it is (`pagename=tienda`,
 * `/es/tienda/page/2/` as `pagename=tienda&paged=2`, and `/es/shop/` as `page_id=<translation>` once the Core
 * resolver has swapped it): translate_page_id made is_shop true, but the main query was the page itself and the
 * archive template found no products.
 *
 * The page query becomes the product archive query before WooCommerce looks at it (the same conversion WooCommerce
 * does itself for a Shop page on the front), so everything it does for /shop/ is done here: is_post_type_archive(
 * 'product'), is_shop, `?orderby=` and the other catalogue arguments, the pages of the archive (`paged` is kept)
 * and, after it, the language filter of filter_products_by_language.
 *
 * A Shop page that is the static front page is left to WooCommerce (SHOP_IS_ON_FRONT); so is every other page.
 *
 * @param \WP_Query $query The query being set up.
 */
    public function shop_page_as_product_archive($query) {
        if (is_admin() || !$query->is_main_query() || !$query->is_page()) {
            return;
        }

        // The Shop page of the language being read (translate_page_id); -1 or 0 when the shop has none.
        $shop_page_id = (int) wc_get_page_id('shop');
        if ($shop_page_id <= 0) {
            return;
        }

        // The page being asked for: by number (the resolver of translated pages swaps the name for it), else the page core found by name.
        $page_id = (int) $query->get('page_id');
        if (!$page_id) {
            $page_id = (int) $query->queried_object_id;
        }
        if ($page_id !== $shop_page_id) {
            return;
        }

        // The Shop page on the front has a branch of its own in WC_Query::pre_get_posts.
        if (get_option('show_on_front') === 'page' && (int) get_option('page_on_front') === $shop_page_id) {
            return;
        }

        $query->set('pagename', '');
        $query->set('page_id', '');
        $query->set('name', '');
        $query->set('post_type', 'product');
        $query->is_page = false;
        $query->is_singular = false;
        $query->is_archive = true;
        $query->is_post_type_archive = true;
        // Core found the page by name (or the Core resolver left the English one): WooCommerce puts the Shop page of the language in its place.
        $query->queried_object = null;
        $query->queried_object_id = null;
    }

    /**
 * Filter WooCommerce products by current language on shop/archive pages
 */
    public function filter_products_by_language($query) {
        if (is_admin() || !$query->is_main_query()) {
            return;
        }

        if (!is_shop() && !is_product_category() && !is_product_tag() && !is_product_taxonomy()) {
            return;
        }

        if ($query->get('lf_filtered')) {
            return;
        }

        $current_lang = LANGFORGE_Core::instance()->get_current_language();

        $meta_query = $query->get('meta_query') ?: [];
        $meta_query[] = [
            'relation' => 'OR',
            [
                'key' => '_langforge_language',
                'value' => $current_lang,
            ],
            [
                'key' => '_langforge_language',
                'compare' => 'NOT EXISTS',
            ],
        ];

        $query->set('meta_query', $meta_query);
        $query->set('lf_filtered', true);
    }

    /**
 * Translate product ID in cart when language changes
 */
    public function translate_cart_product_id($product_id) {
        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        $product_lang = get_post_meta($product_id, '_langforge_language', true);

        if ($product_lang && $product_lang !== $current_lang) {
            // Published only: a draft product cannot be added to the cart.
            $translation_id = LANGFORGE_Post_Translation::instance()->get_published_translation($product_id, $current_lang);
            if ($translation_id) {
                return $translation_id;
            }
        }

        return $product_id;
    }

    /**
 * Translate cart item permalink
 */
    public function translate_cart_item_permalink($permalink, $cart_item, $cart_item_key) {
        $product_id = $cart_item['product_id'];
        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        $translation_id = LANGFORGE_Post_Translation::instance()->get_published_translation($product_id, $current_lang);

        if ($translation_id) {
            return get_permalink($translation_id);
        }

        return $permalink;
    }

    /**
 * Translate product permalink on frontend
 */
    public function translate_product_permalink($permalink, $product) {
        if (is_admin()) {
            return $permalink;
        }

        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        $product_id = $product->get_id();
        $translation_id = LANGFORGE_Post_Translation::instance()->get_published_translation($product_id, $current_lang);

        if ($translation_id && $translation_id != $product_id) {
            return get_permalink($translation_id);
        }

        return $permalink;
    }

    /**
 * Copy WooCommerce product data when creating a translation
 */
    public function copy_product_data($original_post_id, $new_post_id, $target_lang) {
        if (get_post_type($original_post_id) !== 'product') {
            return;
        }

        // Copy product meta (price, SKU, stock, etc.)
        $meta_to_copy = [
            '_regular_price', '_sale_price', '_price', '_sku',
            '_stock', '_stock_status', '_manage_stock', '_backorders',
            '_weight', '_length', '_width', '_height',
            '_virtual', '_downloadable', '_tax_status', '_tax_class',
            '_product_image_gallery', '_product_attributes',
        ];

        foreach ($meta_to_copy as $meta_key) {
            $value = get_post_meta($original_post_id, $meta_key, true);
            if ($value !== '') {
                update_post_meta($new_post_id, $meta_key, wp_slash($value));
            }
        }

        // Copy product type term
        $product_type = wp_get_object_terms($original_post_id, 'product_type', ['fields' => 'slugs']);
        if (!empty($product_type)) {
            wp_set_object_terms($new_post_id, $product_type, 'product_type');
        }

        // Copy product visibility
        $visibility = wp_get_object_terms($original_post_id, 'product_visibility', ['fields' => 'slugs']);
        if (!empty($visibility)) {
            wp_set_object_terms($new_post_id, $visibility, 'product_visibility');
        }
    }

    /**
 * Translate WooCommerce page IDs (shop, cart, checkout, myaccount)
 */
    public function translate_page_id($page_id) {
        if (is_admin() || !$page_id) {
            return $page_id;
        }

        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        // Published only: Shop, Cart, Checkout and My account must never resolve to a draft
        // for a visitor. An editor previewing the draft of one of them gets the draft.
        $translation_id = LANGFORGE_Post_Translation::instance()->get_previewable_translation($page_id, $current_lang);

        return $translation_id ?: $page_id;
    }

    /**
 * WooCommerce is about to check whether the page being served is its Cart, Checkout or My account.
 *
 * WC_Cache_Helper::prevent_caching asks is_page about the pages wc_get_page_id names, and
 * translate_page_id makes that the translation of the visitor's language. The main query of
 * /es/cart/ is the original page, so the two never met and the translated pages went out without
 * the headers and the constants (DONOTCACHEPAGE and the others) that keep the originals out of
 * page caches. Here, for the one check, wc_get_page_id names the page being served when it is
 * one of the three pages as the shop has set them. Nothing else changes: WooCommerce does the rest,
 * for the same pages, in the same cases (any cart, any visitor) and with the same headers as for
 * the originals.
 *
 * @param mixed $headers The 'wp_headers' filter's value, passed on; the 'wp' action has none.
 * @return mixed
 */
    public function cache_check_starts($headers = null) {
        $this->cache_check_ends();
        if (is_admin() || !function_exists('get_queried_object_id')) {
            return $headers;
        }
        $queried = (int) get_queried_object_id();
        if ($queried > 0) {
            foreach (['cart', 'checkout', 'myaccount'] as $page) {
                if ((int) get_option('woocommerce_' . $page . '_page_id') === $queried) {
                    $filter = static function () use ($queried) {
                        return $queried;
                    };
                    $this->cache_check_pages[$page] = $filter;
                    add_filter('woocommerce_get_' . $page . '_page_id', $filter, PHP_INT_MAX);
                }
            }
        }
        return $headers;
    }

    /** WooCommerce has checked: its page ids are the pages of the visitor's language again. */
    public function cache_check_ends($headers = null) {
        foreach ($this->cache_check_pages as $page => $filter) {
            remove_filter('woocommerce_get_' . $page . '_page_id', $filter, PHP_INT_MAX);
        }
        $this->cache_check_pages = [];
        return $headers;
    }

    /**
 * Save order language when order is created
 *
 * The language of the request, except in a REST request that names none (the Checkout block,
 * see request_names_no_language).
 *
 * Through the order object, so the value is stored where WooCommerce keeps the order (the
 * orders tables with HPOS, post meta without). Only the meta is saved. With HPOS the data
 * store may follow a meta change with a full $order->save; from inside woocommerce_new_order
 * that would run the status hooks before the other listeners of this action, so it is told
 * not to for this one write, whether the write succeeds or throws.
 */
    public function save_order_language($order_id, $order = null) {
        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        if (!is_object($order) && function_exists('wc_get_order')) {
            $order = wc_get_order($order_id);
        }
        if ($this->request_names_no_language()) {
            // The Store API request of the Checkout block: the page the shopper was shown, or else
            // what the order already says. Never the default language over either of them.
            $known = $this->storefront_language();
            if ($known === null && is_object($order) && method_exists($order, 'get_meta')) {
                $known = $this->active_language($order->get_meta(self::ORDER_LANGUAGE_META, true));
            }
            if ($known !== null) {
                $current_lang = $known;
            }
        }
        if (is_object($order) && method_exists($order, 'update_meta_data') && method_exists($order, 'save_meta_data')) {
            $order->update_meta_data(self::ORDER_LANGUAGE_META, $current_lang);
            add_filter('woocommerce_orders_table_datastore_should_save_after_meta_change', [$this, 'no_order_save_after_meta'], PHP_INT_MAX);
            try {
                $order->save_meta_data();
            } finally {
                remove_filter('woocommerce_orders_table_datastore_should_save_after_meta_change', [$this, 'no_order_save_after_meta'], PHP_INT_MAX);
            }
            return;
        }
        update_post_meta($order_id, self::ORDER_LANGUAGE_META, $current_lang);
    }

    /**
 * The Checkout block made or updated its draft order.
 *
 * woocommerce_new_order does not run for a draft, only when the draft becomes a real order,
 * and that happens in the REST request that places it. The draft itself is first made while
 * the checkout page is rendered (the block preloads /wc/store/v1/checkout inside the page
 * request), where the language is the language of the page: it is written to the draft there,
 * and kept with the session for a block that sits on a page is_checkout does not know.
 * In the REST request this runs again and save_order_language keeps what is known.
 *
 * @param mixed $order WC_Order.
 */
    public function save_draft_order_language($order) {
        if (!is_object($order) || !method_exists($order, 'get_id') || LANGFORGE_Core::instance()->is_wpml_active()) {
            return;
        }
        // An exception out of this hook turns the Checkout block into a warning and the shopper cannot
        // pay: the language is written again when the order is placed, so a failure here costs nothing.
        try {
            $this->keep_storefront_language();
            $this->save_order_language($order->get_id(), $order);
        } catch (\Throwable $e) {
        }
    }

    /**
 * The address of the thank-you page of an order placed with the Checkout block is in the language of the order.
 *
 * WooCommerce builds it from the Checkout page of the language being served, and the Store API
 * request that places the order names none (see request_names_no_language): the shopper who
 * paid on /es/checkout/ was sent to /checkout/order-received/ID/ in the default language. The order
 * knows better: it carries the language of the page it was placed from (save_order_language).
 *
 * Only in that request, only for an order with a recorded language that is on and is not the one
 * being served, and only when the address is still the one WooCommerce itself made: an address
 * another plugin replaced (a thank-you page of its own) is theirs. The address is made again the
 * way WooCommerce makes it, with the language of the order current for that moment. Anything else,
 * and any failure, leaves the address as it was. With WPML running nothing changes.
 *
 * @param mixed $url The address WooCommerce made.
 * @param mixed $order WC_Order.
 * @return mixed
 */
    public function order_received_url_in_order_language($url, $order = null) {
        $core = LANGFORGE_Core::instance();
        $switched = false;
        try {
            if (!is_string($url) || !is_object($order) || !method_exists($order, 'get_meta') || !$this->request_names_no_language()) {
                return $url;
            }
            if (!function_exists('wc_get_endpoint_url') || !function_exists('wc_get_checkout_url') || !method_exists($order, 'get_order_key') || !method_exists($order, 'get_id')) {
                return $url;
            }
            $language = $this->active_language($order->get_meta(self::ORDER_LANGUAGE_META, true));
            if ($language === null || $language === $core->get_current_language()) {
                return $url;
            }
            if ($this->order_received_url_as_woocommerce_makes_it($order) !== $url) {
                return $url;
            }
            $switched = $core->switch_language($language);
            if (!$switched) {
                return $url;
            }
            $mine = $this->order_received_url_as_woocommerce_makes_it($order);
            return (is_string($mine) && $mine !== '') ? $mine : $url;
        } catch (\Throwable $e) {
            return $url;
        } finally {
            if ($switched) {
                $core->restore_language();
            }
        }
    }

    /** WC_Order::get_checkout_order_received_url without its filter, for the language being served. */
    private function order_received_url_as_woocommerce_makes_it($order) {
        $url = wc_get_endpoint_url('order-received', $order->get_id(), wc_get_checkout_url());
        return add_query_arg('key', $order->get_order_key(), $url);
    }

    /**
 * The shopper is shown the cart or the checkout page: keep its language with their session.
 *
 * Only these two pages. WooCommerce keeps its Cart and Checkout out of page caches, and
 * cache_check_starts makes the translated ones count as its own, so the request that renders
 * them always runs and always knows its language; another page may be served from a cache
 * without this code running at all. Read back in a Store API request of the same shopper
 * (the Checkout block, express payment buttons on the cart page).
 */
    public function remember_storefront_language() {
        // The memory of the language must not break the page it is taken from: an exception out of
        // template_redirect is a blank cart or checkout. The language is written again on the next
        // visit of either page, and a Store API request without it falls back as it always did.
        try {
            if (!function_exists('is_cart') || !function_exists('is_checkout') || (!is_cart() && !is_checkout())) {
                return;
            }
            $this->keep_storefront_language();
        } catch (\Throwable $e) {
        }
    }

    /** Write the language of this page request to the WooCommerce session, when the shopper has one. */
    private function keep_storefront_language() {
        $core = LANGFORGE_Core::instance();
        $session = $this->storefront_session();
        if ($session === null || $core->is_wpml_active() || $this->is_rest_request()) {
            return;
        }
        // No session cookie (an empty cart): there is nothing to place an order from, and starting
        // a session would take the visitor out of the page cache.
        if (method_exists($session, 'has_session') && !$session->has_session()) {
            return;
        }
        $language = $core->get_current_language();
        if ($session->get(self::SESSION_LANGUAGE) !== $language) {
            $session->set(self::SESSION_LANGUAGE, $language);
        }
    }

    /** The language kept by keep_storefront_language, when it still is a language of the site. */
    private function storefront_language() {
        $session = $this->storefront_session();
        return $session === null ? null : $this->active_language($session->get(self::SESSION_LANGUAGE));
    }

    /** @return object|null The WooCommerce session of the shopper, where this request has one. */
    private function storefront_session() {
        $woocommerce = function_exists('WC') ? WC() : null;
        $session = (is_object($woocommerce) && isset($woocommerce->session)) ? $woocommerce->session : null;
        return (is_object($session) && method_exists($session, 'get') && method_exists($session, 'set')) ? $session : null;
    }

    /** @return string|null $code when it is the code of an active language. */
    private function active_language($code) {
        return (is_string($code) && $code !== '' && isset(LANGFORGE_Core::instance()->get_active_languages()[$code])) ? $code : null;
    }

    private function is_rest_request() {
        return function_exists('wp_is_serving_rest_request') ? (bool) wp_is_serving_rest_request() : (defined('REST_REQUEST') && REST_REQUEST);
    }

    /**
 * A REST request whose address says nothing about the language.
 *
 * With language folders and with ?lang= the REST address is the same for every language, and
 * the plugin answers such a request with the default language. A REST request in another
 * language carried it (a subdomain, a domain of its own, ?lang=) and is taken at its word,
 * like every request that is not REST. With WPML running nothing changes.
 */
    private function request_names_no_language() {
        $core = LANGFORGE_Core::instance();
        return $this->is_rest_request() && $core->get_current_language() === $core->get_default_language() && !$core->is_wpml_active();
    }

    /** While the order language is written: no full save of the order after the meta change. */
    public function no_order_save_after_meta() {
        return false;
    }

    /**
 * WooCommerce's list of actions that send emails: watch the ones that carry an order.
 *
 * The list is filterable, so the email of a custom order status is covered as well. An action
 * about something else (stock, a new account) is left alone: its first argument is not an order.
 */
    public function watch_email_actions($actions) {
        if (is_array($actions)) {
            foreach ($actions as $action) {
                if (is_string($action) && (strpos($action, 'woocommerce_order_status_') === 0 || in_array($action, ['woocommerce_order_fully_refunded', 'woocommerce_order_partially_refunded', 'woocommerce_new_customer_note'], true))) {
                    $this->watch_order_email_hook($action . '_notification');
                    $this->watch_email_action($action);
                }
            }
        }
        return $actions;
    }

    /**
 * Know the order while $hook runs: before every other callback, and until the last one is done.
 */
    private function watch_order_email_hook($hook) {
        if (isset($this->email_hooks[$hook])) {
            return;
        }
        $this->email_hooks[$hook] = true;
        add_action($hook, [$this, 'remember_email_order'], PHP_INT_MIN);
        add_action($hook, [$this, 'forget_email_order'], PHP_INT_MAX);
    }

    /**
 * Put brackets around an email action itself (woocommerce_order_status_completed, not its
 * "_notification").
 *
 * WC_Emails::send_transactional_email listens on the action at priority 10, runs the
 * notification inside a try and, when an email throws an Exception, logs it and lets the request
 * go on. forget_email_order and WC_Email::restore_locale are never reached then. Whatever
 * the notification left behind is undone right after WooCommerce's callback, and once more when
 * the action is over, for code that sends from another priority.
 */
    private function watch_email_action($action) {
        if (isset($this->email_hooks[$action])) {
            return;
        }
        $this->email_hooks[$action] = true;
        add_action($action, [$this, 'email_action_starts'], PHP_INT_MIN, 0);
        add_action($action, [$this, 'email_action_settles'], 11, 0);
        add_action($action, [$this, 'email_action_ends'], PHP_INT_MAX, 0);
    }

    /** An email action starts: this many notifications are running, and no more may be when it ends. */
    public function email_action_starts() {
        $this->email_action_marks[] = count($this->email_orders);
    }

    /** WooCommerce has sent, or failed to send, the emails of the action. */
    public function email_action_settles() {
        if ($this->email_action_marks) {
            $this->cut_email_orders(end($this->email_action_marks));
        }
    }

    /** The email action is over. */
    public function email_action_ends() {
        $mark = array_pop($this->email_action_marks);
        if ($mark !== null) {
            $this->cut_email_orders($mark);
        }
    }

    /**
 * Forget the notifications above $depth that never ended, and give the request its language
 * back when the email that switched it belonged to one of them.
 */
    private function cut_email_orders($depth) {
        if (count($this->email_orders) > $depth) {
            array_splice($this->email_orders, $depth);
        }
        if (count($this->email_orders) < $this->email_level) {
            $this->release_email_language(false);
        }
    }

    /** An email of the background queue is about to be sent. The answer of the filter is not ours. */
    public function queued_email_starts($allow) {
        $this->reset_email_state();
        return $allow;
    }

    /**
 * No notification is running: nothing of an earlier one may stay.
 *
 * For the places that take one job after another in the same process and survive a job that
 * failed. Action Scheduler also catches an Error, which WooCommerce's own try does not.
 */
    public function reset_email_state() {
        $this->email_orders = [];
        $this->email_action_marks = [];
        $this->release_email_language(false);
    }

    /**
 * A notification about an order starts: its customer emails are about this order.
 *
 * @param mixed $order Order id, order object, or the array the customer note notification passes.
 */
    public function remember_email_order($order = null) {
        // An email of an earlier notification that failed and never gave the language back.
        $this->release_email_language(false);
        if (is_array($order)) {
            $order = isset($order['order_id']) ? $order['order_id'] : 0;
        }
        if (is_object($order)) {
            $order = method_exists($order, 'get_id') ? $order->get_id() : 0;
        }
        $this->email_orders[] = is_numeric($order) ? (int) $order : 0;
    }

    /**
 * The notification is over: a later email is not about its order. Also undoes an email of
 * this notification that never reached WC_Email::restore_locale.
 */
    public function forget_email_order() {
        array_pop($this->email_orders);
        if (count($this->email_orders) < $this->email_level) {
            $this->release_email_language(false);
        }
    }

    /**
 * The language an order was placed in, as [code, locale]. Null when the email has to go out
 * the way it always did: no order, no recorded language, a language that is no longer active
 * or has no locale, WPML running.
 */
    private function order_email_language($order_id) {
        $core = LANGFORGE_Core::instance();
        if (!$order_id || !function_exists('wc_get_order') || $core->is_wpml_active()) {
            return null;
        }
        $order = wc_get_order($order_id);
        if (!is_object($order) || !method_exists($order, 'get_meta')) {
            return null;
        }
        $lang = $order->get_meta(self::ORDER_LANGUAGE_META, true);
        if (!is_string($lang) || $lang === '') {
            // Orders saved by earlier versions have it in post meta only, also where HPOS is on. With
            // HPOS in compatibility mode (orders synced to posts) it lasts until the order is next
            // saved: WooCommerce then writes the meta of the orders tables over the post, and the
            // tables never had this one. From then on the order has no language and is sent as before.
            $lang = get_post_meta($order_id, self::ORDER_LANGUAGE_META, true);
        }
        if (!is_string($lang) || $lang === '') {
            return null;
        }
        $languages = $core->get_active_languages();
        $locale = isset($languages[$lang]['locale']) ? $languages[$lang]['locale'] : '';
        return (is_string($locale) && $locale !== '') ? [$lang, $locale] : null;
    }

    /**
 * A customer email is about to be written: write it in the language of its order.
 *
 * WooCommerce asks this filter in WC_Email::setup_locale, for customer emails only and before
 * the email knows its order, so the order is the one of the notification being run. An email
 * sent with no notification around it has no order here and goes out as before.
 *
 * The plugin language goes first, the locale second. Switching the locale builds a new
 * WP_Locale (month and weekday names) and translates more on the 'change_locale' action, and
 * outside wp-admin screens every one of those strings passes LANGFORGE_String_Translation,
 * which remembers its answer under the plugin language of that moment. Locale first, the month
 * names of the request would be handed to the email, and strings first met at that moment
 * would stay in the language of the order for the rest of the request. The way back keeps the
 * same order for the same reason: language, then locale (release_email_language).
 *
 * Once the plugin language is the order's, get_locale answers the order's locale and
 * switch_to_locale would find nothing to switch: its first question, determine_locale, is
 * answered once with the locale that was in use (locale_before_email). WooCommerce then
 * switches to get_locale itself, which by now is the locale in use, so it adds nothing to the
 * stack. The way back is restore_email_locale.
 */
    public function setup_email_locale($setup) {
        // An earlier email that never came back through restore_email_locale.
        $this->release_email_language(false);
        $email = $this->email_next;
        $this->email_next = null;

        // Reading the language of the order must not cost the shopper the email: a failure of the read
        // (an Exception would stop this email, an Error the status change that sends it) is an order
        // with no language, and its email goes out as before. Nothing is switched at this point.
        $language = null;
        if ($setup) {
            try {
                $language = $this->order_email_language(end($this->email_orders));
            } catch (\Throwable $e) {
            }
        }
        if ($language === null || !function_exists('switch_to_locale') || !function_exists('restore_previous_locale')) {
            return $setup;
        }

        // After the email WordPress goes back to the locale the request started with. A storefront
        // page in another language is not in that locale, so from such a page an email in a third
        // language is sent as before rather than leave the rest of the page in the wrong one.
        $core = LANGFORGE_Core::instance();
        if ($language[0] !== $core->get_current_language() && $core->get_current_language() !== $core->get_default_language()) {
            return $setup;
        }

        $this->start_email_language($language, $email);
        return $setup;
    }

    /**
 * Write the email being set up in $language: switch the plugin language and the locale, and write
 * the texts of the email again. The caller has checked that the email may be written in it.
 *
 * Everything that has to be undone is remembered here and undone by release_email_language.
 *
 * @param array $language As [code, locale].
 * @param object|null $email The email object, for its texts.
 * @return bool Whether the email is now written in $language.
 */
    private function start_email_language(array $language, $email) {
        $core = LANGFORGE_Core::instance();
        $request_locale = function_exists('determine_locale') ? determine_locale() : get_locale();
        // A page in a language other than the default one, in the locale of the order (the classic
        // checkout of /es/, whose request is /es/?wc-ajax=checkout): WooCommerce and WordPress load
        // their texts on init, before this plugin has learned the language of the address, so they
        // hold the language of the site although determine_locale answers the locale of the page by
        // now. WordPress refuses to switch to the locale it believes the request is in, and nothing
        // would reload them: the email came out in the language of the site. The switch is asked
        // for with another locale as the answer to its one question, and reloads the texts.
        // Outside wp-admin they were loaded for the locale of the site ($locale of get_locale), so a
        // default language of another locale is as stale as a page in another language. In wp-admin
        // they may be in the locale of the user, which is not known here: the page language decides.
        $texts_locale = !is_admin() && isset($GLOBALS['locale']) && is_string($GLOBALS['locale']) ? $GLOBALS['locale'] : '';
        $texts_may_be_stale = $request_locale === $language[1]
            && ($texts_locale !== '' ? $texts_locale !== $request_locale : $core->get_current_language() !== $core->get_default_language());
        if (!$core->switch_language($language[0])) {
            return false;
        }
        $switched = false;
        $translator_locale = '';
        if ($request_locale !== $language[1] || $texts_may_be_stale) {
            // WordPress 6.5+: restore_previous_locale leaves the translator on the locale WordPress
            // started with, and the texts loaded after the language was known (plugins on init 10)
            // are not found under it. Where the switch is a real one for a page that already was in
            // that locale, the translator is given back what it had (give_translator_back).
            if ($texts_may_be_stale && class_exists('WP_Translation_Controller')) {
                $translator_locale = (string) WP_Translation_Controller::get_instance()->get_locale();
            }
            $this->email_request_locale = $texts_may_be_stale ? ($language[1] === 'en_US' ? 'en_GB' : 'en_US') : $request_locale;
            add_filter('pre_determine_locale', [$this, 'locale_before_email'], PHP_INT_MAX);
            $switched = switch_to_locale($language[1]);
            remove_filter('pre_determine_locale', [$this, 'locale_before_email'], PHP_INT_MAX);
            if (!$switched) {
                // No language pack for that locale. Left alone, WooCommerce falls back to the site language.
                $core->restore_language();
                return false;
            }
        }
        $this->email_translator_locale = $translator_locale;
        $this->email_language = true;
        $this->email_locale_depth = $switched ? 1 : 0;
        $this->email_level = count($this->email_orders);
        $this->write_email_texts_in_this_language($email);
        return true;
    }

    /**
 * WooCommerce asks whether it may switch the locale for this email, and does it a moment later:
 * the only place before setup_email_locale that names the email object.
 */
    public function email_comes_next($allow, $email = null) {
        // The first time an email is asked about is before it has sent anything through this request.
        $this->registered_email_id($email);
        // Asked for every email, but only a customer email is followed by woocommerce_email_setup_locale.
        $this->email_next = is_object($email) && method_exists($email, 'is_customer_email') && $email->is_customer_email() ? $email : null;
        if ($allow && is_object($email) && method_exists($email, 'is_customer_email') && !$email->is_customer_email()) {
            $this->setup_staff_email_language($email);
        }
        return $allow;
    }

    /**
 * An email to the shop staff is about to be written: write it in the language of the site, whatever
 * language the page it is sent from is in ("Emails to the shop staff stay in the language of the site").
 *
 * WooCommerce switches nothing for such an email, so it takes the language of the request. A page in
 * another language (/es/) used to get the language of the site by accident, because WooCommerce had
 * loaded its texts before the plugin knew the language of the address; since the language of the
 * address is known on plugins_loaded those texts are the page's, and the staff email has to be moved
 * back on purpose, the way a customer email is moved to the language of its order.
 *
 * Only where the language of the page was known from the start (LANGFORGE_Core::language_known_from_start):
 * only there does WordPress's locale switcher go back, after the email, to the locale of the page.
 * Nothing is switched for a page in the language of the site, in wp-admin (the language of the
 * request is the default one there), with WPML, or for a language without a locale or a language pack.
 * The end is release_email_language, asked for in email_restore_allowed: WooCommerce itself
 * restores nothing after an email that is not a customer's.
 *
 * @param object $email The email object.
 */
    private function setup_staff_email_language($email) {
        // An earlier email to the staff that never came back. A customer email being written is not touched:
        // an email to the staff sent from inside it goes out the way it did before.
        if ($this->email_staff) {
            $this->release_email_language(false);
        }
        $core = LANGFORGE_Core::instance();
        $default = $core->get_default_language();
        if ($this->email_language || !function_exists('switch_to_locale') || !function_exists('restore_previous_locale')
            || !$core->language_known_from_start() || $core->get_current_language() === $default) {
            return;
        }
        $languages = $core->get_active_languages();
        $locale = isset($languages[$default]['locale']) ? $languages[$default]['locale'] : '';
        if (!is_string($locale) || $locale === '') {
            return;
        }
        try {
            $started = $this->start_email_language([$default, $locale], $email);
        } catch (\Throwable $e) {
            $this->release_email_language(false);
            return;
        }
        if ($started) {
            $this->email_staff = true;
            // The notification around the email (if any) ends this email too, should it never be restored.
            $this->email_level++;
        }
    }

    /**
 * The texts of the email in the language it is written in, for as long as it is written.
 *
 * An email object lives as long as the request and keeps the words it settled on. WC_Settings_API
 * caches in $settings whatever default it falls back to (the subject and heading it translates
 * when asked), and WC_Email builds the default of "additional content" into its form field when
 * the object is made. The second email of a class would take the first one's subject, heading
 * and text, whichever order it is about. So for the one email the form fields are built again
 * in this language and the settings are read from the saved row again, which is also where the
 * words the shop typed come from: they are never replaced by a default. release_email_language
 * puts back what the object held.
 *
 * @param object|null $email
 */
    private function write_email_texts_in_this_language($email) {
        if (!is_object($email) || !method_exists($email, 'init_form_fields') || !method_exists($email, 'init_settings')
            || !property_exists($email, 'settings') || !property_exists($email, 'form_fields')) {
            return;
        }
        $this->email_texts = ['email' => $email, 'settings' => $email->settings, 'form_fields' => $email->form_fields];
        // The settings are read from, and the translations are kept under, the id the email is registered with
        // (its constructor's), not the one it holds right now: WC_Email_Customer_Refunded_Order::trigger sets
        // $this->id to 'customer_partially_refunded_order' AFTER setup_locale, so the second email of a request
        // finds the id of the first one's kind, a row that is not there and a key nobody translated.
        $registered = $this->registered_email_id($email);
        $held_id = isset($email->id) ? $email->id : null;
        $swap_id = $registered !== null && $held_id !== $registered;
        try {
            if ($swap_id) {
                $email->id = $registered;
            }
            $email->init_form_fields();
            $email->init_settings();
            // What a person typed on the Strings screen for this language: the texts the shop owner wrote are
            // read from the saved row as they are, and a translation of them is the only thing that changes them.
            if (class_exists('LANGFORGE_Woo_Strings')) {
                LANGFORGE_Woo_Strings::instance()->translate_email_object($email);
            }
        } catch (\Throwable $e) {
            // A class that cannot rebuild its fields is written the way it was; what it caches while
            // it is written is still taken back with the rest.
        } finally {
            // The id is WooCommerce's own state (the email goes on with it, and the next send starts from it).
            if ($swap_id) {
                $email->id = $held_id;
            }
        }
    }

    /**
 * WooCommerce made its emails: note the id each of them was registered with.
 *
 * @param mixed $mailer WC_Emails.
 */
    public function remember_email_ids($mailer = null) {
        if (!is_object($mailer) || !method_exists($mailer, 'get_emails')) {
            return;
        }
        foreach ((array) $mailer->get_emails() as $email) {
            $this->registered_email_id($email);
        }
    }

    /**
 * The id an email was registered with, which is the one its constructor gave it and the one the shop's settings
 * of that email are saved under ('woocommerce_<id>_settings'); null for an object that is no email.
 *
 * An email may change $this->id while it works (the refund email does, per send), so the id is noted the first
 * time the email is seen, before it sends anything: when WooCommerce announces its emails, else when it first
 * asks whether it may switch the locale for one (the first thing every send does).
 *
 * @param mixed $email
 * @return string|null
 */
    private function registered_email_id($email) {
        if (!is_object($email) || !isset($email->id) || !is_string($email->id) || $email->id === '') {
            return null;
        }
        if ($this->email_ids === null) {
            $this->email_ids = new \SplObjectStorage();
        }
        if (!isset($this->email_ids[$email])) {
            $this->email_ids[$email] = $email->id;
        }
        return $this->email_ids[$email];
    }

    /** The email object gets back the settings and form fields it had before it was written. */
    private function restore_email_texts() {
        if ($this->email_texts !== null) {
            $email = $this->email_texts['email'];
            $email->settings = $this->email_texts['settings'];
            $email->form_fields = $this->email_texts['form_fields'];
            $this->email_texts = null;
        }
    }

    /**
 * The first determine_locale of the switch_to_locale in setup_email_locale: the locale
 * that was in use before the plugin language changed. Once only: the next question comes from
 * WordPress loading the translations of the new locale and must get the new locale.
 */
    public function locale_before_email($locale) {
        remove_filter('pre_determine_locale', [$this, 'locale_before_email'], PHP_INT_MAX);
        return $this->email_request_locale !== '' ? $this->email_request_locale : $locale;
    }

    /**
 * The email is written: the request gets its own language back.
 *
 * WooCommerce asks this filter in WC_Email::restore_locale and, when the answer stays true,
 * calls restore_previous_locale once. That call takes the switch of setup_email_locale,
 * so that one stays on the stack here. Told not to restore, WooCommerce will not take it.
 * Asked last (PHP_INT_MAX): a "no" from a filter after this one would leave the switch in place.
 */
    public function restore_email_locale($restore) {
        $this->release_email_language((bool) $restore);
        return $restore;
    }

    /**
 * WooCommerce's first question in WC_Email::restore_locale, asked for every email. On "no"
 * it restores nothing and does not ask woocommerce_email_restore_locale either, so the switch
 * of setup_email_locale is taken back here. Only a customer email switches, so only the end
 * of a customer email counts.
 */
    public function email_restore_allowed($allowed, $email = null) {
        if (!$allowed && (!is_object($email) || !method_exists($email, 'is_customer_email') || $email->is_customer_email())) {
            $this->release_email_language(false);
        }
        // An email to the staff is written in the language of the site by setup_staff_email_language,
        // and WooCommerce restores nothing after it: this is its end, whatever the answer.
        if ($this->email_staff && is_object($email) && method_exists($email, 'is_customer_email') && !$email->is_customer_email()) {
            $this->release_email_language(false);
        }
        return $allowed;
    }

    /**
 * Undo what setup_email_locale switched.
 *
 * @param bool $woocommerce_restores WooCommerce is about to call restore_previous_locale itself.
 */
    private function release_email_language($woocommerce_restores) {
        $this->email_staff = false;
        $this->restore_email_texts();
        if ($this->email_language) {
            $this->email_language = false;
            LANGFORGE_Core::instance()->restore_language();
        }
        for ($extra = $this->email_locale_depth - ($woocommerce_restores ? 1 : 0); $extra > 0; $extra--) {
            restore_previous_locale();
        }
        if (!$woocommerce_restores) {
            $this->email_locale_depth = 0;
            $this->email_translator_locale = '';
        }
    }

    /** A locale was switched on top of the email's own switch. */
    public function count_locale_switch() {
        if ($this->email_locale_depth > 0) {
            $this->email_locale_depth++;
        }
    }

    /** A locale switch was taken back. At zero the email's own switch is gone. */
    public function count_locale_restore() {
        if ($this->email_locale_depth > 0) {
            $this->email_locale_depth--;
            if ($this->email_locale_depth === 0) {
                $this->give_translator_back();
            }
        }
    }

    /**
 * The switch of an email whose texts were stale is gone: the translator of WordPress 6.5+ gets
 * back the locale it had, which restore_previous_locale replaced with the locale WordPress
 * started with. Only when nothing else is switched (a switch of other code that was there before
 * the email is not ours to undo) and where WP_Translation_Controller exists; before 6.5 the
 * translations are not kept per locale and there is nothing to give back.
 */
    private function give_translator_back() {
        $locale = $this->email_translator_locale;
        $this->email_translator_locale = '';
        if ($locale === '' || !class_exists('WP_Translation_Controller') || !function_exists('is_locale_switched') || is_locale_switched()) {
            return;
        }
        WP_Translation_Controller::get_instance()->set_locale($locale);
    }

    /**
 * Translate "Add to cart" button text
 */
    public function translate_add_to_cart_text($text, $product) {
        return langforge_translate_dynamic($text, 'woocommerce');
    }

    /**
 * Translate single product "Add to cart" text
 */
    public function translate_single_add_to_cart_text($text, $product) {
        return langforge_translate_dynamic($text, 'woocommerce');
    }

    /**
 * Sync price and SKU across product translations.
 *
 * The product in the default language of the site is the master of the values: when it is saved its price, SKU
 * and stock go to its translations. A translation that is saved pushes nothing (it used to write its own
 * values over the original and the others, stock status included). A group with no product in the default
 * language has no master and nothing is pushed. What is in stock goes every way, whichever product an order,
 * a refund or a person changed it on: that is done by the stock hooks of WooCommerce
 * (LANGFORGE_WooCommerce_Variations::on_stock_changed), not here.
 *
 * A variable product does not push its price rows: WooCommerce keeps one _price row per price of its
 * variations and takes them from the variations again, and writing the first row over the others would leave it
 * with one price (the variations of a translation follow those of the original, see the variations class).
 *
 * @param int $post_id The product.
 * @param \WP_Post|\WC_Product $post What the hook hands over: the post (save_post_product) or the product
 * (woocommerce_update_product, woocommerce_new_product). Not used.
 */
    public function sync_product_meta($post_id, $post = null) {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        // Prevent infinite loop
        static $syncing = false;
        if ($syncing) {
            return;
        }

        $translations = LANGFORGE_Post_Translation::instance()->get_translations($post_id);
        if (empty($translations)) {
            return;
        }

        $default = LANGFORGE_Core::instance()->get_default_language();
        if (!isset($translations[$default]) || (int) $translations[$default] !== (int) $post_id) {
            return;
        }

        $syncing = true;
        try {
            $sync_meta = ['_regular_price', '_sale_price', '_price', '_sku', '_stock', '_stock_status', '_manage_stock'];
            $types = wp_get_object_terms($post_id, 'product_type', ['fields' => 'slugs']);
            if (is_array($types) && in_array('variable', $types, true)) {
                $sync_meta = array_values(array_diff($sync_meta, ['_regular_price', '_sale_price', '_price']));
            }

            foreach ($translations as $lang => $trans_id) {
                if ($trans_id == $post_id) continue;

                foreach ($sync_meta as $meta_key) {
                    $value = get_post_meta($post_id, $meta_key, true);
                    update_post_meta($trans_id, $meta_key, wp_slash($value));
                }
            }
        } finally {
            $syncing = false;
        }
    }

    /**
 * Show product sync info in meta box
 */
    public function product_meta_box_info($post) {
        if (get_post_type($post) !== 'product') {
            return;
        }
        ?>
        <p class="description" style="margin-top:10px;padding:8px;background:#f0f6fc;border-radius:3px;">
            <?php esc_html_e('Price, SKU, and stock are automatically synced across all product translations.', 'langforge'); ?>
        </p>
        <?php
    }

    /**
 * Translate product attribute labels
 *
 * The label is part of the attribute summary WooCommerce stores for a variation ("Color: Red"): that text is stored in
 * the language of the product the variation belongs to, not of the request. For a product in the default language the
 * label is the one the owner wrote; for a product in another language it is the one the Strings screen has for that
 * language, whatever language the request speaks (the admin saves it in the language of the site).
 */
    public function translate_attribute_label($label, $name, $product) {
        $translated = langforge_translate_dynamic($label, 'woocommerce-attributes');
        // A page in the language of the site reads no translation, and nothing is made for it, unless the label is asked
        // for a variation (the one place the text of a variation is made: it is looked for only there).
        if ($translated === $label && !($product instanceof \WC_Product_Variation)) {
            return $translated;
        }
        $language = $this->variation_text_language();
        if ($language === null) {
            return $translated;
        }
        $core = LANGFORGE_Core::instance();
        if ($language === $core->get_default_language()) {
            return $label;
        }
        if ($language === $core->get_current_language() || !$core->switch_language($language)) {
            return $translated;
        }
        try {
            return langforge_translate_dynamic($label, 'woocommerce-attributes');
        } finally {
            $core->restore_language();
        }
    }

    /** The language of the product whose variation WooCommerce is making a text of (summary, title) right now, else null. */
    private function variation_text_language() {
        if (!class_exists('LANGFORGE_Taxonomy_Translation')) {
            return null;
        }
        $taxonomy = LANGFORGE_Taxonomy_Translation::instance();
        return is_callable([$taxonomy, 'variation_text_language']) ? $taxonomy->variation_text_language() : null;
    }

    /**
 * Translate product name in cart
 */
    public function translate_cart_item_name($name, $cart_item, $cart_item_key) {
        $product_id = $cart_item['product_id'];
        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        $translation_id = LANGFORGE_Post_Translation::instance()->get_published_translation($product_id, $current_lang);

        if ($translation_id && $translation_id != $product_id) {
            $translated_product = wc_get_product($translation_id);
            if ($translated_product) {
                $link = get_permalink($translation_id);
                return sprintf('<a href="%s">%s</a>', esc_url($link), esc_html($translated_product->get_name()));
            }
        }

        return $name;
    }

    /**
 * Translate WooCommerce breadcrumbs
 */
    public function translate_breadcrumbs($crumbs) {
        foreach ($crumbs as &$crumb) {
            // Translate "Shop" breadcrumb
            if (isset($crumb[0])) {
                $crumb[0] = langforge_translate_dynamic($crumb[0], 'woocommerce');
            }
        }
        return $crumbs;
    }
}
