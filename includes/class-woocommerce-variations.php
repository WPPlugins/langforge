<?php
/**
 * WooCommerce variations of translated products.
 *
 * A translation of a WooCommerce product is a product of its own (LANGFORGE_Post_Translation::create_translation
 * copies the product and LANGFORGE_WooCommerce::copy_product_data its price, SKU and stock). The variations of a
 * variable product are products too (the post type product_variation, their post_parent is the product), and
 * nothing copied them: a variable product in another language had nothing to choose from and nothing to buy.
 *
 * Here the translation gets a variation of its own for every variation of the original, the way it gets its own
 * price. One model for every product of a translation group (simple products, variable products and their
 * variations):
 * - the values (price, SKU, GTIN, image, size, shipping class, the values of the attributes) go from the product
 * in the default language of the site to the others and only that way: what a translation says about them is
 * not news to anyone, and saving a translation never writes into the original;
 * - what is in stock goes every way: an order, a refund, a cancellation or a person changing the quantity on
 * any product of the group changes it on all (the stock hooks of WooCommerce, on_stock_changed);
 * - saving a translation only catches up what it lacks (the variations of the original) and its own words.
 * The description of a variation is the translation's own: it starts as a copy and the sync never writes over
 * it. The name of a variation is built by WooCommerce from the name of its product and its attributes, so it
 * follows the translated name (refresh_titles).
 *
 * The two variations of a pair are tied by one meta on the translation's variation, _langforge_variation_source:
 * the id of the variation it was made from. A translation made from a translation points at that one; the chain is
 * followed to its end, which names the variation of the original (root). Nothing is written on the original, so
 * a site that goes back to an older version of the plugin only has some meta it does not know.
 *
 * Which variations exist is decided by the product in the default language of the site (the authority of its
 * group): what is added there is added to its translations, what is deleted there for good is deleted from them,
 * and only what this class made (what carries the meta above) is ever deleted. Putting the original in the trash
 * (or deleting it) deletes nothing of the translations, and bringing it back from the trash finds them as they
 * were. A variation made by hand in a translation stays as it is; one whose attributes match a variation that
 * has no pair yet is taken as that pair instead of being doubled (when two are first put together the original
 * is the master of the values).
 *
 * Nothing here may break the save of a product or an order: every entry point catches what it meets.
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_WooCommerce_Variations {

    /** Meta of a variation made for a translation: the id of the variation it was made from. */
    const LINK_META = '_langforge_variation_source';

    /**
 * What a variation and its translation have in common, besides the values of the attributes (attribute_*):
 * what the shopper pays, what is in stock, what is sent and what is shown. The description is not in it.
 */
    const SHARED_META = [
        '_regular_price', '_sale_price', '_price', '_sale_price_dates_from', '_sale_price_dates_to',
        '_sku', '_stock', '_stock_status', '_manage_stock', '_backorders', '_low_stock_amount',
        '_weight', '_length', '_width', '_height', '_tax_class',
        '_virtual', '_downloadable', '_downloadable_files', '_download_limit', '_download_expiry',
        '_thumbnail_id', '_product_image_gallery', '_global_unique_id',
    ];

    /** The taxonomy a variation keeps its shipping class in. */
    const SHIPPING_CLASS = 'product_shipping_class';

    /** The text of a variation that the translation writes in its own words. */
    const DESCRIPTION_META = '_variation_description';

    private static $instance = null;

    /** @var bool A sync is running: what it writes is not news to the hooks. */
    private $busy = false;

    /** @var array<int,bool> Products that are being deleted: their variations go with them, and their translations keep theirs. */
    private $deleting = [];

    /** @var array<int,bool> Variable products whose variations changed in this request: their prices are taken again once, at the end. */
    private $pending = [];

    /** @var bool The pass at the end of the request is hooked. */
    private $flush_hooked = false;

    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /** Every way a variation comes to be, changes or goes. Called once, when WooCommerce is there. */
    public function register_hooks() {
        // A translation is made (by any of the paths that fire it), after copy_product_data has copied the product.
        add_action('langforge_translation_created', [$this, 'on_translation_created'], 20, 3);
        // A product is saved: the variations of an old translation, and the ways in that never fired the hook above.
        add_action('save_post_product', [$this, 'on_product_saved'], 30, 1);
        // One variation is saved: the variations panel of the product screen, the REST API, an import.
        add_action('woocommerce_new_product_variation', [$this, 'on_variation_saved'], 20, 1);
        add_action('woocommerce_update_product_variation', [$this, 'on_variation_saved'], 20, 1);
        // Deleted for good (not the trash: a variation in the trash comes back, and so does its pair's place).
        add_action('woocommerce_before_delete_product_variation', [$this, 'on_variation_deleting'], 10, 1);
        add_action('before_delete_post', [$this, 'on_product_deleting'], 5, 2);
        // The stock changed on a product or a variation (an order, a refund, a cancellation, a person): it changes on the whole group.
        add_action('woocommerce_product_set_stock', [$this, 'on_stock_changed'], 20, 1);
        add_action('woocommerce_variation_set_stock', [$this, 'on_stock_changed'], 20, 1);
        // The status alone changed (out of stock set by hand on a product that counts no stock fires only these two).
        add_action('woocommerce_product_set_stock_status', [$this, 'on_stock_status_changed'], 20, 3);
        add_action('woocommerce_variation_set_stock_status', [$this, 'on_stock_status_changed'], 20, 3);
        // A SKU and a GTIN may be on every product of a group, and on no other pair of products than before.
        add_filter('wc_product_has_unique_sku', [$this, 'allow_group_sku'], 20, 3);
        add_filter('wc_product_has_global_unique_id', [$this, 'allow_group_global_unique_id'], 20, 3);
    }

    // ------------------------------------------------------------------ entry points

    /**
 * A translation was made: it gets the variations of its source.
 *
 * @param int $source_id The product it was made from.
 * @param int $target_id The new product.
 */
    public function on_translation_created($source_id, $target_id, $language = '') {
        try {
            $source_id = (int) $source_id;
            $target_id = (int) $target_id;
            if ($source_id <= 0 || $target_id <= 0 || $this->busy) {
                return;
            }
            if (get_post_type($source_id) !== 'product' || get_post_type($target_id) !== 'product') {
                return;
            }
            $this->busy = true;
            try {
                $this->structure($source_id, $target_id);
            } finally {
                $this->busy = false;
            }
        } catch (\Throwable $e) {
            $this->busy = false;
        }
    }

    /**
 * A product was saved. The product in the default language lays out the variations of all its translations
 * and brings its values to them; a translation that was saved only gets what the original has that it still
 * lacks and has the names of its variations made again. A translation never writes values into the others.
 */
    public function on_product_saved($post_id) {
        try {
            $post_id = (int) $post_id;
            if ($post_id <= 0 || $this->busy) {
                return;
            }
            if ((defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) || wp_is_post_revision($post_id) || wp_is_post_autosave($post_id)) {
                return;
            }
            if (get_post_type($post_id) !== 'product' || !$this->is_live($post_id)) {
                return;
            }
            $members = $this->members_of($post_id);
            if (!$members) {
                return;
            }
            $authority = $this->authority_of($post_id);
            $this->busy = true;
            try {
                $touched = [];
                if ($authority > 0) {
                    foreach (($authority === $post_id ? $members : [$post_id]) as $member) {
                        $touched += $this->structure($authority, $member);
                    }
                }
                if ($authority === $post_id) {
                    foreach ($members as $member) {
                        $this->share($post_id, $member, $touched);
                    }
                } else {
                    $this->refresh_titles($post_id);
                }
            } finally {
                $this->busy = false;
            }
        } catch (\Throwable $e) {
            $this->busy = false;
        }
    }

    /** One variation was saved (made, changed): its pair in every translation follows. */
    public function on_variation_saved($variation_id) {
        try {
            $variation_id = (int) $variation_id;
            if ($variation_id <= 0 || $this->busy) {
                return;
            }
            $parent = $this->parent_of($variation_id);
            if ($parent <= 0) {
                return;
            }
            $members = $this->members_of($parent);
            if (!$members) {
                return;
            }
            // What a translation says about its variation (the values) is not news to anyone: they come from the original.
            if ($this->authority_of($parent) !== $parent || !$this->is_live($parent)) {
                return;
            }
            $root = $this->root($variation_id);
            $this->busy = true;
            try {
                foreach ($members as $member) {
                    $pairs = $this->by_root($this->children($member));
                    if (isset($pairs[$root])) {
                        $changed = $this->copy_shared($variation_id, $pairs[$root]);
                    } else {
                        $changed = $this->adopt_or_create($variation_id, $member, []) > 0;
                    }
                    if ($changed) {
                        $this->finish($member);
                    }
                }
            } finally {
                $this->busy = false;
            }
        } catch (\Throwable $e) {
            $this->busy = false;
        }
    }

    /**
 * A variation of the original is about to be deleted for good: so are the variations this class made for it.
 * Not when it is only in the trash (it can be brought back), and not when its product is the one that is being
 * deleted or is in the trash: the translations are other products and keep theirs.
 */
    public function on_variation_deleting($variation_id) {
        try {
            $variation_id = (int) $variation_id;
            if ($variation_id <= 0 || $this->busy) {
                return;
            }
            $post = get_post($variation_id);
            $parent = $this->parent_of($variation_id);
            if (!$post || $post->post_status === 'trash' || $parent <= 0 || !$this->is_live($parent) || $this->authority_of($parent) !== $parent) {
                return;
            }
            $root = $this->root($variation_id);
            $this->busy = true;
            try {
                foreach ($this->members_of($parent) as $member) {
                    $pairs = $this->by_root($this->children($member));
                    if (isset($pairs[$root]) && $this->link_of($pairs[$root]) > 0) {
                        wp_delete_post($pairs[$root], true);
                        $this->finish($member);
                    }
                }
            } finally {
                $this->busy = false;
            }
        } catch (\Throwable $e) {
            $this->busy = false;
        }
    }

    /** A product is about to be deleted (before WooCommerce deletes its variations). */
    public function on_product_deleting($post_id, $post = null) {
        $post_id = (int) $post_id;
        if ($post_id > 0 && get_post_type($post_id) === 'product') {
            $this->deleting[$post_id] = true;
        }
    }

    /**
 * WooCommerce asks whether a SKU is taken (wc_product_has_unique_sku, $found = it is): the products of one
 * translation group may share one. That is the simple products, the variable products and the variations
 * (a variation shares with its pairs, not with the products).
 *
 * The SKU is in the table of lookups of WooCommerce for every product it has saved, and "taken" is asked
 * there. A translation carries the SKU of its original, and without this answer the original could not be
 * saved again once WooCommerce has written the translation's row.
 *
 * @param mixed $found Whether another product has the SKU.
 * @param int $product_id The product being saved.
 * @param string $sku The SKU.
 * @return mixed
 */
    public function allow_group_sku($found, $product_id, $sku) {
        return $this->identifier_is_the_groups($found, $product_id, (string) $sku, 'sku');
    }

    /** The same for the GTIN, UPC, EAN or ISBN (wc_product_has_global_unique_id). */
    public function allow_group_global_unique_id($found, $product_id, $global_unique_id) {
        return $this->identifier_is_the_groups($found, $product_id, (string) $global_unique_id, 'global_unique_id');
    }

    /**
 * The stock of a product or a variation has changed (woocommerce_product_set_stock, woocommerce_variation_set_stock:
 * an order, a refund, a cancellation, a person changing the quantity). It changes the same on the whole group,
 * whichever product it came from. WooCommerce hands over the product that holds the stock: a variation, or
 * the product when it keeps the stock of its variations. What is written is the quantity, not the change.
 *
 * @param mixed $product The WC_Product whose stock changed.
 */
    public function on_stock_changed($product) {
        try {
            if ($this->busy || !is_object($product) || !method_exists($product, 'get_id')) {
                return;
            }
            $quantity = method_exists($product, 'get_stock_quantity') ? $product->get_stock_quantity('edit') : null;
            $status = method_exists($product, 'get_stock_status') ? (string) $product->get_stock_status('edit') : '';
            $this->spread_stock((int) $product->get_id(), $quantity, $status);
        } catch (\Throwable $e) {
            // The stock of the others is set the next time one of them is saved by their original.
        }
    }

    /**
 * The stock status of a product or a variation has changed (woocommerce_product_set_stock_status,
 * woocommerce_variation_set_stock_status). The quantity hooks above do not fire when only the status moves: a
 * person puts "out of stock" on a product that keeps no count of its stock, and that is a change of the status
 * and of nothing else. It goes the same way as the quantity does, to the whole group, and only the status: the
 * quantity is not part of this change. It is written by update_post_meta in place, which fires none of the
 * hooks of WooCommerce, so nothing comes back from the others.
 *
 * @param int $product_id The product or variation whose status changed.
 * @param string $stock_status Its new status ('instock', 'outofstock', 'onbackorder').
 * @param mixed $product The WC_Product (WooCommerce hands it over; an old one does not).
 */
    public function on_stock_status_changed($product_id, $stock_status = '', $product = null) {
        try {
            if ($this->busy) {
                return;
            }
            if (is_object($product) && method_exists($product, 'get_stock_status')) {
                $stock_status = $product->get_stock_status('edit');
            }
            $this->spread_stock((int) $product_id, null, is_string($stock_status) ? $stock_status : '');
        } catch (\Throwable $e) {
            // The status of the others is set the next time one of them is saved by their original.
        }
    }

    /**
 * Writes the stock of the product $id (and its status) on every other product of its group: the product's
 * translations, or the pairs of a variation in the translations of its product. A null quantity writes none.
 */
    private function spread_stock($id, $quantity, $status) {
        if ($id <= 0) {
            return;
        }
        $type = get_post_type($id);
        if ($type === 'product') {
            foreach ($this->members_of($id) as $member) {
                $this->write_stock($member, $quantity, $status);
            }
        } elseif ($type === 'product_variation') {
            $parent = $this->parent_of($id);
            $root = $this->root($id);
            foreach ($parent > 0 ? $this->members_of($parent) : [] as $member) {
                $pairs = $this->by_root($this->children($member));
                if (isset($pairs[$root]) && $pairs[$root] !== $id) {
                    $this->write_stock($pairs[$root], $quantity, $status);
                    $this->finish($member);
                }
            }
        }
    }

    /** The pass at the end of the request: the variable products whose variations changed take their prices again. */
    public function flush_pending() {
        $parents = array_keys($this->pending);
        $this->pending = [];
        foreach ($parents as $parent) {
            try {
                if (function_exists('wc_delete_product_transients')) {
                    wc_delete_product_transients((int) $parent);
                }
                if (class_exists('WC_Product_Variable') && method_exists('WC_Product_Variable', 'sync')) {
                    // Without the save of the product: that would run the sync of its own price and stock once more.
                    // What sync does without it: the prices of the product (_price, and its lookup row) are taken from
                    // the variations and written; the stock status is set on the object it returns and not saved, so
                    // it is stored the next time WooCommerce saves the product.
                    WC_Product_Variable::sync((int) $parent, false);
                }
            } catch (\Throwable $e) {
                // The prices are taken again the next time the product is saved.
            }
        }
    }

    /**
 * Machine translation of the descriptions of the variations of a product: the one text of a variation that is
 * the translation's own. Every description of $source_id that has a pair in $target_id goes to the AI in one
 * batch and the answers are written into the pairs.
 *
 * @param int $source_id The product the texts are taken from.
 * @param int $target_id The translation they are written into.
 * @param object $ai The AI client (translate_bulk($segments, $from, $to) => key => text).
 * @param string $source_lang Language of the source.
 * @param string $target_lang Language of the translation.
 * @param bool $only_untouched Leave a description alone that is not still the copy of its source (a person has put words in it).
 * @return int How many descriptions were written.
 */
    public function translate_descriptions($source_id, $target_id, $ai, $source_lang, $target_lang, $only_untouched = false) {
        try {
            $source_id = (int) $source_id;
            $target_id = (int) $target_id;
            if (!is_object($ai) || !method_exists($ai, 'translate_bulk')) {
                return 0;
            }
            if (get_post_type($source_id) !== 'product' || get_post_type($target_id) !== 'product') {
                return 0;
            }
            $pairs = $this->by_root($this->children($target_id));
            $segments = [];
            $targets = [];
            foreach ($this->children($source_id) as $variation) {
                $root = $this->root($variation);
                if (!isset($pairs[$root])) {
                    continue;
                }
                $text = (string) get_post_meta($variation, self::DESCRIPTION_META, true);
                // Nothing to translate in an empty text or one without a letter in it.
                if (trim($text) === '' || !preg_match('/\p{L}/u', $text)) {
                    continue;
                }
                if ($only_untouched) {
                    $have = (string) get_post_meta($pairs[$root], self::DESCRIPTION_META, true);
                    if ($have !== '' && $have !== $text) {
                        continue;
                    }
                }
                $key = 'variation_description:' . $pairs[$root];
                $segments[] = ['key' => $key, 'text' => $text];
                $targets[$key] = $pairs[$root];
            }
            if (!$segments) {
                return 0;
            }
            $answers = $ai->translate_bulk($segments, (string) $source_lang, (string) $target_lang);
            if (is_wp_error($answers) || !is_array($answers)) {
                return 0;
            }
            $written = 0;
            foreach ($targets as $key => $variation) {
                $translated = isset($answers[$key]) ? $answers[$key] : '';
                if (is_string($translated) && trim($translated) !== '') {
                    update_post_meta($variation, self::DESCRIPTION_META, wp_slash($translated));
                    $written++;
                }
            }
            return $written;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    // ------------------------------------------------------------------ the work

    /**
 * The variations of $to are those of $from: the missing ones are made (or taken as pairs), the ones this
 * class made whose original is gone for good are removed. Nothing is decided while either product is in the
 * trash or being deleted: the list of variations of such a product is not a list of what is deleted.
 *
 * @return array<int,bool> The variations of $to that were made or taken: their values are the original's now.
 */
    private function structure($from, $to) {
        $touched = [];
        if (!$this->is_live($from) || !$this->is_live($to)) {
            return $touched;
        }
        $from_variations = $this->children($from);
        $pairs = $this->by_root($this->children($to));
        $roots = [];
        $consumed = [];
        $changed = false;
        foreach ($from_variations as $variation) {
            $root = $this->root($variation);
            $roots[$root] = true;
            if (isset($pairs[$root])) {
                continue;
            }
            $made = $this->adopt_or_create($variation, $to, $consumed);
            if ($made > 0) {
                $consumed[$made] = true;
                $touched[$made] = true;
                $changed = true;
            }
        }
        // A variation this class made whose original is gone for good (the removal was missed): it goes. One whose
        // original is only in the trash is kept. A variation without the meta was never made here.
        foreach ($this->children($to) as $variation) {
            if ($this->link_of($variation) <= 0) {
                continue;
            }
            $root = $this->root($variation);
            if (!isset($roots[$root]) && !get_post($root)) {
                wp_delete_post($variation, true);
                $changed = true;
            }
        }
        if ($changed) {
            $this->finish($to);
        }
        return $touched;
    }

    /**
 * The variation of $to that is the pair of $variation: one without a pair of its own that has the same
 * attributes (it becomes the pair, with the values of $variation), else a new one.
 *
 * @param int $variation $from's variation.
 * @param int $to The product that gets it.
 * @param array<int,bool> $consumed Variations of $to that were taken in this run.
 * @return int The variation of $to that is the pair now, or 0.
 */
    private function adopt_or_create($variation, $to, array $consumed) {
        $wanted = $this->attribute_map($variation);
        foreach ($this->children($to) as $candidate) {
            if (isset($consumed[$candidate]) || $this->link_of($candidate) > 0 || $this->attribute_map($candidate) !== $wanted) {
                continue;
            }
            update_post_meta($candidate, self::LINK_META, (int) $variation);
            $this->copy_shared($variation, $candidate);
            return $candidate;
        }
        return $this->create_counterpart($variation, $to);
    }

    /** The variations of $from, to the pairs they have in $to, except those that were just made or taken. */
    private function share($from, $to, array $touched) {
        $pairs = $this->by_root($this->children($to));
        $changed = false;
        foreach ($this->children($from) as $variation) {
            $root = $this->root($variation);
            if (!isset($pairs[$root]) || isset($touched[$variation]) || isset($touched[$pairs[$root]])) {
                continue;
            }
            if ($this->copy_shared($variation, $pairs[$root])) {
                $changed = true;
            }
        }
        if ($changed) {
            $this->finish($to);
        }
    }

    /**
 * A variation for $to_parent made from $from_variation: its posts row and every meta but the ones that are
 * the original's own.
 *
 * @return int The new variation, or 0.
 */
    private function create_counterpart($from_variation, $to_parent) {
        $source = get_post($from_variation);
        if (!$source) {
            return 0;
        }
        $new_id = wp_insert_post([
            'post_type'      => 'product_variation',
            'post_status'    => $source->post_status,
            'post_title'     => $this->title_in($source, $to_parent),
            'post_excerpt'   => $source->post_excerpt,
            'post_content'   => '',
            'post_parent'    => (int) $to_parent,
            'post_author'    => $source->post_author ? (int) $source->post_author : get_current_user_id(),
            'menu_order'     => (int) $source->menu_order,
            'comment_status' => 'closed',
            'ping_status'    => 'closed',
            'post_name'      => 'product-' . (int) $to_parent . '-variation',
        ]);
        if (is_wp_error($new_id) || (int) $new_id <= 0) {
            return 0;
        }
        $new_id = (int) $new_id;
        update_post_meta($new_id, self::LINK_META, (int) $from_variation);

        foreach ((array) get_post_meta($from_variation) as $key => $rows) {
            if ($this->is_own_meta((string) $key)) {
                continue;
            }
            // Every row over, as the text the database holds, unless the new variation has a value for the key.
            LANGFORGE_Post_Translation::copy_meta_key_if_unset($new_id, (string) $key, (array) $rows);
        }
        // Terms: the shipping class of a variation is one (and what a plugin puts on its variations).
        foreach ((array) get_object_taxonomies('product_variation') as $taxonomy) {
            $terms = wp_get_object_terms($from_variation, $taxonomy, ['fields' => 'ids']);
            if (!is_wp_error($terms) && $terms) {
                wp_set_object_terms($new_id, $terms, $taxonomy);
            }
        }
        $this->copy_terms((int) $from_variation, $new_id, self::SHIPPING_CLASS);
        return $new_id;
    }

    /**
 * What the two variations of a pair have in common goes from $from to $to.
 *
 * @return bool Whether anything was written.
 */
    private function copy_shared($from, $to) {
        $source = (array) get_post_meta($from);
        $target = (array) get_post_meta($to);
        $keys = self::SHARED_META;
        foreach (array_merge(array_keys($source), array_keys($target)) as $key) {
            if (strpos((string) $key, 'attribute_') === 0) {
                $keys[] = (string) $key;
            }
        }
        $changed = false;
        foreach (array_unique($keys) as $key) {
            $rows = isset($source[$key]) ? array_values((array) $source[$key]) : [];
            $have = isset($target[$key]) ? array_values((array) $target[$key]) : [];
            if ($rows === $have) {
                continue;
            }
            $this->write_rows((int) $to, $key, $rows, $have);
            $changed = true;
        }
        // The shipping class is a term.
        if ($this->copy_terms((int) $from, (int) $to, self::SHIPPING_CLASS)) {
            $changed = true;
        }

        // Switched on or off, and its place among the others (what the product screen lets one change).
        $from_post = get_post($from);
        $to_post = get_post($to);
        if ($from_post && $to_post) {
            $update = [];
            if ($from_post->post_status !== $to_post->post_status && in_array($from_post->post_status, ['publish', 'private'], true)) {
                $update['post_status'] = $from_post->post_status;
            }
            if ((int) $from_post->menu_order !== (int) $to_post->menu_order) {
                $update['menu_order'] = (int) $from_post->menu_order;
            }
            if ($update) {
                $update['ID'] = (int) $to;
                wp_update_post($update);
                $changed = true;
            }
        }
        return $changed;
    }

    /**
 * The variations of $parent have changed: WooCommerce is to forget what it kept of them (the list, the prices)
 * and the variable product to take its prices from them again. Once for a product at the end of the request
 * (flush_pending), not for every variation: fifty variations saved are one pass, not fifty.
 */
    private function finish($parent) {
        $this->pending[(int) $parent] = true;
        if (!$this->flush_hooked) {
            $this->flush_hooked = true;
            add_action('shutdown', [$this, 'flush_pending'], 20);
        }
    }

    /**
 * A meta key of $to is written as the rows of the source. A single plain value over a single plain value is
 * overwritten in place: the row is never missing, so a change of the stock that WooCommerce makes in the same
 * moment (an UPDATE of the row) has a row to change. Any other row (a list, several rows, one missing) is
 * cleared and copied as the database holds it.
 */
    private function write_rows($to, $key, array $rows, array $have) {
        if (count($rows) === 1 && count($have) === 1 && $this->is_plain_row($rows[0]) && $this->is_plain_row($have[0])) {
            update_post_meta($to, $key, wp_slash((string) $rows[0]));
            return;
        }
        if ($have) {
            delete_post_meta($to, wp_slash($key));
        }
        if ($rows) {
            LANGFORGE_Post_Translation::copy_meta_rows($to, $key, $rows);
        }
    }

    /** Whether a row is a text that update_post_meta stores as it is (not serialized, not NULL). */
    private function is_plain_row($row) {
        return is_string($row) && !preg_match('/^(?:[aOsibdCE]:|N;)/', ltrim($row));
    }

    /** The terms of $from in a taxonomy go to $to. @return bool Whether $to changed. */
    private function copy_terms($from, $to, $taxonomy) {
        $want = $this->term_ids($from, $taxonomy);
        $have = $this->term_ids($to, $taxonomy);
        if ($want === null || $have === null || $want === $have) {
            return false;
        }
        wp_set_object_terms($to, $want, $taxonomy);
        return true;
    }

    /** @return int|null The term ids of a post in a taxonomy, sorted; null when the taxonomy is not there for it. */
    private function term_ids($post_id, $taxonomy) {
        $terms = wp_get_object_terms($post_id, $taxonomy, ['fields' => 'ids']);
        if (is_wp_error($terms)) {
            return null;
        }
        $ids = array_map('intval', (array) $terms);
        sort($ids);
        return $ids;
    }

    /** One stock of a product or a variation of the group: the quantity and the status as they are on the product that changed. */
    private function write_stock($post_id, $quantity, $status) {
        if ($quantity !== null && $quantity !== '') {
            update_post_meta((int) $post_id, '_stock', wp_slash((string) $quantity));
        }
        if ($status !== '') {
            update_post_meta((int) $post_id, '_stock_status', wp_slash($status));
        }
    }

    /**
 * The name of a variation of $source for the product $to_parent: the name of $to_parent where the name of
 * the source's product stands, and what WooCommerce put after it (" - small") as it is. WooCommerce reads it
 * again, from its own generator, the next time it loads the variation (refresh_titles does that).
 */
    private function title_in($source, $to_parent) {
        $title = (string) $source->post_title;
        $from_parent = get_post((int) $source->post_parent);
        $to = get_post((int) $to_parent);
        if ($from_parent && $to && $from_parent->post_title !== '' && strpos($title, $from_parent->post_title) === 0) {
            return $to->post_title . substr($title, strlen($from_parent->post_title));
        }
        return $title;
    }

    /**
 * The variations this class made for $parent are named after its name (the product was given another one:
 * the AI button and a person do that by wp_update_post, which WooCommerce does not follow). WooCommerce
 * makes the title of a variation again from the name of its product when it reads it (WC_Product_Variation
 * data store, read), so reading the ones that no longer begin with the name is all it takes.
 */
    private function refresh_titles($parent) {
        $post = get_post((int) $parent);
        if (!$post || $post->post_title === '' || !function_exists('wc_get_product')) {
            return;
        }
        foreach ($this->children((int) $parent) as $variation) {
            if ($this->link_of($variation) <= 0) {
                continue;
            }
            $current = get_post($variation);
            if ($current && strpos((string) $current->post_title, $post->post_title) !== 0) {
                wc_get_product($variation);
            }
        }
    }

    // ------------------------------------------------------------------ reading

    /** Meta that belongs to the variation it is on and goes nowhere. */
    private function is_own_meta($key) {
        return in_array($key, ['_edit_lock', '_edit_last', '_wp_old_slug', self::LINK_META], true)
            || strpos($key, '_langforge_') === 0
            || strpos($key, '_wp_trash_meta') === 0;
    }

    /** @return int The variations of a product that are on sale or switched off (not the deleted ones), in WooCommerce's order. */
    private function children($parent) {
        $ids = get_posts([
            'post_type'        => 'product_variation',
            'post_parent'      => (int) $parent,
            'post_status'      => ['publish', 'private'],
            'fields'           => 'ids',
            'numberposts'      => -1, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- the variations of one product, as WooCommerce reads them.
            'orderby'          => ['menu_order' => 'ASC', 'ID' => 'ASC'],
            'order'            => 'ASC',
            'no_found_rows'    => true,
            // No 'suppress_filters': get_posts suppresses the filters by default, so the language filter of the
            // plugin (it skips such queries) does not hide the variations of another language.
        ]);
        $ids = array_values(array_map('intval', (array) $ids));
        // The meta of every variation is read below: one query for all of them, not one each.
        if ($ids && function_exists('update_meta_cache')) {
            update_meta_cache('post', $ids);
        }
        return $ids;
    }

    /** A product that is there, not in the trash and not being deleted: one whose variations are what they are. */
    private function is_live($post_id) {
        $post = get_post((int) $post_id);
        return $post && !in_array($post->post_status, ['trash', 'auto-draft'], true) && !isset($this->deleting[(int) $post_id]);
    }

    private function parent_of($variation_id) {
        $post = get_post($variation_id);
        return ($post && $post->post_type === 'product_variation') ? (int) $post->post_parent : 0;
    }

    /** The variation a variation was made from, or 0 for one that was not made here. */
    private function link_of($variation_id) {
        return (int) get_post_meta($variation_id, self::LINK_META, true);
    }

    /**
 * The variation at the end of the chain of links: the one in the original. For a variation that was not made
 * here, itself.
 */
    private function root($variation_id) {
        $id = (int) $variation_id;
        $seen = [$id => true];
        for ($step = 0; $step < 8; $step++) {
            $next = $this->link_of($id);
            if ($next <= 0 || isset($seen[$next])) {
                break;
            }
            $seen[$next] = true;
            $id = $next;
        }
        return $id;
    }

    /**
 * @param int $variations
 * @return array<int,int> Root => variation (the first one, should two have the same root).
 */
    private function by_root(array $variations) {
        $map = [];
        foreach ($variations as $variation) {
            $root = $this->root($variation);
            if (!isset($map[$root])) {
                $map[$root] = (int) $variation;
            }
        }
        return $map;
    }

    /** @return array<string,string> The attributes of a variation: attribute_pa_size => small, sorted by name. */
    private function attribute_map($variation_id) {
        $map = [];
        foreach ((array) get_post_meta($variation_id) as $key => $rows) {
            if (strpos((string) $key, 'attribute_') === 0) {
                $rows = (array) $rows;
                $map[(string) $key] = (string) reset($rows);
            }
        }
        ksort($map);
        return $map;
    }

    /** @return int The other products of the translation group of a post. */
    private function members_of($post_id) {
        $members = [];
        foreach ((array) $this->translations_of($post_id) as $id) {
            $id = (int) $id;
            if ($id > 0 && $id !== (int) $post_id) {
                $members[$id] = $id;
            }
        }
        return array_values($members);
    }

    /** The product of the group in the default language of the site, or 0. */
    private function authority_of($post_id) {
        $group = (array) $this->translations_of($post_id);
        $default = $this->default_language();
        return isset($group[$default]) ? (int) $group[$default] : 0;
    }

    /** @return array<string,int> Language => post, for the group the post is in (empty when it is in none). */
    protected function translations_of($post_id) {
        if (!class_exists('LANGFORGE_Post_Translation')) {
            return [];
        }
        return (array) LANGFORGE_Post_Translation::instance()->get_translations((int) $post_id);
    }

    protected function default_language() {
        return (string) LANGFORGE_Core::instance()->get_default_language();
    }

    /**
 * The one rule of the SKU and the GTIN: found, but held only by the other products of the group of the
 * product (for a variation: by its pairs), is not found. Anything else is the answer WooCommerce gave.
 *
 * @param mixed $found The answer so far: whether another product has the value.
 * @param int $product_id The product being saved.
 * @param string $value The SKU or the GTIN.
 * @param string $column 'sku' or 'global_unique_id'.
 * @return mixed
 */
    private function identifier_is_the_groups($found, $product_id, $value, $column) {
        try {
            $product_id = (int) $product_id;
            if (!$found || $product_id <= 0 || $value === '') {
                return $found;
            }
            $type = get_post_type($product_id);
            if ($type !== 'product' && $type !== 'product_variation') {
                return $found;
            }
            $holders = $this->identifier_holders($product_id, $value, $column);
            if (!$holders) {
                return $found;
            }
            if ($type === 'product_variation') {
                $root = $this->root($product_id);
                foreach ($holders as $holder) {
                    if (get_post_type($holder) !== 'product_variation' || $this->root($holder) !== $root) {
                        return $found;
                    }
                }
                return false;
            }
            $group = $this->members_of($product_id);
            foreach ($holders as $holder) {
                if (!in_array($holder, $group, true) || get_post_type($holder) !== 'product') {
                    return $found;
                }
            }
            return false;
        } catch (\Throwable $e) {
            return $found;
        }
    }

    /** @return int The other products, not in the trash, that WooCommerce has a lookup row with this SKU or GTIN for (as it asks itself). */
    private function identifier_holders($product_id, $value, $column) {
        global $wpdb;
        $lookup = isset($wpdb->wc_product_meta_lookup) ? $wpdb->wc_product_meta_lookup : $wpdb->prefix . 'wc_product_meta_lookup';
        $posts = isset($wpdb->posts) ? $wpdb->posts : $wpdb->prefix . 'posts';
        if ($column === 'global_unique_id') {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table names are WooCommerce's own ($wpdb properties or prefix); the values are %-prepared; the row has to be read now.
            $ids = $wpdb->get_col($wpdb->prepare("SELECT lookup.product_id FROM {$lookup} AS lookup INNER JOIN {$posts} AS posts ON posts.ID = lookup.product_id WHERE posts.post_type IN ( 'product', 'product_variation' ) AND posts.post_status <> 'trash' AND lookup.global_unique_id = %s AND lookup.product_id <> %d", wp_slash($value), $product_id));
        } else {
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table names are WooCommerce's own ($wpdb properties or prefix); the values are %-prepared; the row has to be read now.
            $ids = $wpdb->get_col($wpdb->prepare("SELECT lookup.product_id FROM {$lookup} AS lookup INNER JOIN {$posts} AS posts ON posts.ID = lookup.product_id WHERE posts.post_type IN ( 'product', 'product_variation' ) AND posts.post_status <> 'trash' AND lookup.sku = %s AND lookup.product_id <> %d", wp_slash($value), $product_id));
        }
        return array_values(array_filter(array_map('intval', (array) $ids)));
    }
}
