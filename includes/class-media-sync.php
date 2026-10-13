<?php
/**
 * Media Sync class - handles media library synchronization between translations
 * 
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

// IDE hints for autoloaded classes
if (false) {
    class LANGFORGE_Core {}
}

class LANGFORGE_Media_Sync {
    
    private static $instance = null;
    
    /**
 * How many outer WooCommerce "Product Gallery" blocks are being rendered now (one, unless they nest; the blocks
 * inside it are not counted, see is_gallery_block). The alt text of the language is swapped in while it is above 0.
 */
    private $gallery_depth = 0;
    
    /** The key of the alt text of a language is `_langforge_alt_<code>`: not in the namespace of WordPress, and uninstall.php sweeps `_langforge_%`. */
    const ALT_META_PREFIX = '_langforge_alt_';
    
    public static function instance() {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }
    
    private function __construct() {
        $this->init_hooks();
    }
    
    private function init_hooks() {
        // Media library doesn't need language filtering by default
        // All translations share the same media library
        
        // Note on the attachment details of the media modal
        add_filter('attachment_fields_to_edit', [$this, 'add_attachment_fields'], 10, 2);
        
        // The fields of the Media Translations box reach $_POST through post.php (edit_post ->
        // wp_update_post), which fires edit_attachment for an existing attachment.
        add_action('edit_attachment', [$this, 'save_attachment_translations']);
        
        // Sync featured image when creating translation
        add_action('langforge_translation_created', [$this, 'sync_featured_image'], 10, 2);
        
        // Add media translation support for alt text, captions
        add_action('add_meta_boxes_attachment', [$this, 'add_attachment_meta_box']);
        
        // Show them: the alt text and the caption of the language of the page (front end only).
        add_filter('wp_get_attachment_image_attributes', [$this, 'filter_image_attributes'], 10, 2);
        add_filter('wp_get_attachment_caption', [$this, 'filter_attachment_caption'], 10, 2);
        
        // WooCommerce draws its images through wp_get_attachment_image, so the alt text attribute above
        // covers them; these are the places where it prints alt text or caption by itself.
        add_filter('woocommerce_gallery_image_html_attachment_image_params', [$this, 'filter_woo_gallery_params'], 10, 2);
        add_filter('woocommerce_single_product_image_thumbnail_html', [$this, 'filter_woo_thumbnail_html'], 10, 2);
        add_filter('woocommerce_available_variation', [$this, 'filter_woo_variation'], 10, 1);
        
        // The "Product Gallery" block of WooCommerce reads the alt text from the meta itself and prints the image
        // by hand. While the gallery block (and every block inside it) renders, the read of that meta gives the alt text of the language.
        add_filter('render_block_data', [$this, 'enter_gallery_block'], 10, 1);
        add_filter('render_block', [$this, 'leave_gallery_block'], 10, 2);
        // An exception thrown inside a block and caught by someone above it means render_block never fires for that
        // block, and the swap would stay on for what is left of the request. The end of the request lets it go.
        add_action('shutdown', [$this, 'end_gallery_swap']);
    }
    
    /**
 * Add language fields to attachment edit screen
 *
 * The media modal has no per-language fields: only a note that says where the alt text and the caption
 * are translated (the Media Translations box of the full Edit Media screen). The description and the
 * title of a file are not translated.
 */
    public function add_attachment_fields($form_fields, $post) {
        // The Media Translations box is there only for pictures, so is the note that points to it.
        if (!$this->is_picture($post)) {
            return $form_fields;
        }
        $form_fields['lf_info'] = [
            'label' => __('Translations', 'langforge'),
            'input' => 'html',
            'html' => '<p class="description">' . esc_html__('Media files are shared across all languages. You can translate the alt text and the caption in the Media Translations box on the full Edit Media screen; a language left empty shows the text of the main language.', 'langforge') . '</p>',
        ];
        
        return $form_fields;
    }
    
    /**
 * Save the alt text and the caption of each language other than the main one.
 *
 * Runs on edit_attachment, with the fields of the Media Translations box in $_POST. The main language
 * has no field of its own: its alt text and caption are the native ones of WordPress. Only active
 * languages are read, so a made-up field name writes nothing. An empty value removes the row of that
 * language (the native text is the fallback again); a field that was not sent leaves its row alone.
 */
    public function save_attachment_translations($attachment_id) {
        $attachment_id = (int) $attachment_id;
        if ($attachment_id < 1 || !isset($_POST['lf_attachment_nonce']) || !is_string($_POST['lf_attachment_nonce'])) {
            return;
        }
        if (!wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['lf_attachment_nonce'])), 'langforge_attachment_meta')) {
            return;
        }
        if (!current_user_can('edit_post', $attachment_id)) {
            return;
        }
        if (!$this->is_picture($attachment_id)) {
            return;
        }
        
        $core = LANGFORGE_Core::instance();
        $main = $core->get_default_language();
        foreach (array_keys($core->get_active_languages()) as $code) {
            $code = (string) $code;
            if ($code === '' || $code === $main) {
                continue;
            }
            if (isset($_POST['lf_alt_' . $code]) && is_string($_POST['lf_alt_' . $code])) {
                $this->store_language_value($attachment_id, self::ALT_META_PREFIX . $code, sanitize_text_field(wp_unslash($_POST['lf_alt_' . $code])));
            }
            if (isset($_POST['lf_caption_' . $code]) && is_string($_POST['lf_caption_' . $code])) {
                $this->store_language_value($attachment_id, '_langforge_caption_' . $code, wp_kses_post(wp_unslash($_POST['lf_caption_' . $code])));
            }
        }
    }
    
    /**
 * Keep a sanitized value under a meta key, or drop the row when there is nothing left of it.
 * update_post_meta unslashes what it gets, so the value goes in slashed, like core does for the alt text.
 */
    private function store_language_value($attachment_id, $meta_key, $value) {
        if (trim($value) === '') {
            delete_post_meta($attachment_id, $meta_key);
            return;
        }
        update_post_meta($attachment_id, $meta_key, wp_slash($value));
    }
    
    /**
 * Whether the attachment is a picture. The alt text and the caption of a language belong to pictures: a PDF
 * or a video has no <img alt> for them to fill.
 *
 * @param int|object $attachment ID or post.
 */
    private function is_picture($attachment) {
        return (bool) wp_attachment_is_image($attachment);
    }
    
    /**
 * Add meta box for attachment translations: only on the screen of a picture.
 *
 * @param object|null $post The attachment, as add_meta_boxes_attachment hands it over.
 */
    public function add_attachment_meta_box($post = null) {
        if (!is_object($post) || !$this->is_picture($post)) {
            return;
        }
        add_meta_box(
            'lf_attachment_translations',
            __('Media Translations', 'langforge'),
            [$this, 'render_attachment_meta_box'],
            'attachment',
            'side',
            'low'
        );
    }
    
    /**
 * Render attachment meta box
 *
 * One pair of fields (alt text, caption) for each active language other than the main one. The main
 * language is the native Alternative Text and Caption of the screen: it gets a note, not a second place
 * for the same value. What a language leaves empty falls back to the native text, shown as the placeholder.
 */
    public function render_attachment_meta_box($post) {
        $core = LANGFORGE_Core::instance();
        $languages = $core->get_active_languages();
        $main = $core->get_default_language();
        $others = $languages;
        unset($others[$main]);
        $native_alt = (string) get_post_meta($post->ID, '_wp_attachment_image_alt', true);
        $native_caption = isset($post->post_excerpt) ? (string) $post->post_excerpt : '';
        ?>
        <div class="lf-attachment-translations">
            <?php if (isset($languages[$main])): ?>
            <p class="description"><?php
                /* translators: %s: name of the main language of the site */
                echo esc_html(sprintf(__('%s is the main language: its alt text and caption are the Alternative Text and Caption fields of this screen.', 'langforge'), $languages[$main]['native_name']));
            ?></p>
            <?php endif; ?>
            <?php if (!$others): ?>
            <p class="description"><?php esc_html_e('Add another language in the Lang Forge settings to translate the alt text and the caption of this file.', 'langforge'); ?></p>
            <?php else: ?>
            <p><strong><?php esc_html_e('Alt Text Translations:', 'langforge'); ?></strong>
                <?php if (class_exists('Forge_Docs_Link')) Forge_Docs_Link::render('langforge', 'translating-a-post-or-page', __('Alt text per language', 'langforge'), __('Per-language alt text for this image; falls back to the default when empty.', 'langforge')); ?></p>
            <?php foreach ($others as $code => $lang): 
                $alt_value = get_post_meta($post->ID, self::ALT_META_PREFIX . $code, true);
            ?>
            <p>
                <label for="lf_alt_<?php echo esc_attr($code); ?>"><?php echo esc_html($lang['native_name']); ?>:</label><br>
                <input type="text" id="lf_alt_<?php echo esc_attr($code); ?>" name="lf_alt_<?php echo esc_attr($code); ?>" 
                       value="<?php echo esc_attr($alt_value); ?>" placeholder="<?php echo esc_attr($native_alt); ?>" class="widefat">
            </p>
            <?php endforeach; ?>
            
            <p><strong><?php esc_html_e('Caption Translations:', 'langforge'); ?></strong>
                <?php if (class_exists('Forge_Docs_Link')) Forge_Docs_Link::render('langforge', 'translating-a-post-or-page', __('Caption per language', 'langforge'), __('Per-language caption for this attachment; used when rendered in that language.', 'langforge')); ?></p>
            <?php foreach ($others as $code => $lang): 
                $caption_value = get_post_meta($post->ID, '_langforge_caption_' . $code, true);
            ?>
            <p>
                <label for="lf_caption_<?php echo esc_attr($code); ?>"><?php echo esc_html($lang['native_name']); ?>:</label><br>
                <textarea id="lf_caption_<?php echo esc_attr($code); ?>" name="lf_caption_<?php echo esc_attr($code); ?>" class="widefat" rows="2" placeholder="<?php echo esc_attr(wp_strip_all_tags($native_caption)); ?>"><?php echo esc_textarea($caption_value); ?></textarea>
            </p>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php
        wp_nonce_field('langforge_attachment_meta', 'lf_attachment_nonce');
    }
    
    /**
 * Sync featured image when translation is created
 */
    public function sync_featured_image($original_id, $translation_id) {
        $thumbnail_id = get_post_thumbnail_id($original_id);
        if ($thumbnail_id) {
            set_post_thumbnail($translation_id, $thumbnail_id);
        }
    }
    
    /**
 * Get translated alt text
 */
    public function get_alt_text($attachment_id, $language = null) {
        if (!$language) {
            $language = LANGFORGE_Core::instance()->get_current_language();
        }
        
        // Try language-specific alt
        $alt = $this->get_language_value($attachment_id, self::ALT_META_PREFIX, $language);
        
        // Fall back to default
        if ($alt === '') {
            $alt = get_post_meta($attachment_id, '_wp_attachment_image_alt', true);
        }
        
        return $alt;
    }
    
    /**
 * Get translated caption
 */
    public function get_caption($attachment_id, $language = null) {
        if (!$language) {
            $language = LANGFORGE_Core::instance()->get_current_language();
        }
        
        // Try language-specific caption
        $caption = $this->get_language_value($attachment_id, '_langforge_caption_', $language);
        
        // Fall back to default
        if ($caption === '') {
            $attachment = get_post($attachment_id);
            $caption = $attachment ? $attachment->post_excerpt : '';
        }
        
        return $caption;
    }
    
    /** @return string What is stored for a language under $meta_prefix . $language, '' when nothing is. */
    private function get_language_value($attachment_id, $meta_prefix, $language) {
        if (!is_string($language) || $language === '') {
            return '';
        }
        $value = get_post_meta((int) $attachment_id, $meta_prefix . $language, true);
        return (is_string($value) && $value !== '') ? $value : '';
    }
    
    /**
 * The language whose alt text and caption this request shows, '' for the text of the main language.
 *
 * Not the main language, and not an admin screen or the REST API, which show what is stored (the media
 * modal saves the alt text it was given: it must never be handed the text of another language). Front-end
 * AJAX (the mini cart is refreshed through admin-ajax.php) and work done in another language on purpose
 * (switch_language: an order email sent from the admin) do show it.
 */
    private function language_shown() {
        if (!class_exists('LANGFORGE_Core')) {
            return '';
        }
        $core = LANGFORGE_Core::instance();
        $code = $core->get_current_language();
        if (!is_string($code) || $code === '' || $code === $core->get_default_language()) {
            return '';
        }
        $rest = function_exists('wp_is_serving_rest_request') ? (bool) wp_is_serving_rest_request() : (defined('REST_REQUEST') && REST_REQUEST);
        if ($rest) {
            return '';
        }
        if (is_admin() && !wp_doing_ajax() && !$core->is_language_switched()) {
            return '';
        }
        return $code;
    }
    
    /** @return string The alt text of the language of this request for an attachment, '' when it has none (the native one stays). */
    private function alt_shown($attachment_id) {
        $code = $this->language_shown();
        return $code === '' ? '' : $this->get_language_value($attachment_id, self::ALT_META_PREFIX, $code);
    }
    
    /** @return string The caption of the language of this request for an attachment, '' when it has none. */
    private function caption_shown($attachment_id) {
        $code = $this->language_shown();
        return $code === '' ? '' : $this->get_language_value($attachment_id, '_langforge_caption_', $code);
    }
    
    /**
 * Copy all media attachments from one post to another
 */
    public function copy_attachments($source_id, $target_id) {
        // Featured image
        $thumbnail_id = get_post_thumbnail_id($source_id);
        if ($thumbnail_id) {
            set_post_thumbnail($target_id, $thumbnail_id);
        }
        
        // Gallery images (if stored as meta)
        $gallery = get_post_meta($source_id, '_gallery_images', true);
        if ($gallery) {
            update_post_meta($target_id, '_gallery_images', $gallery);
        }
    }
    
    /**
 * wp_get_attachment_image_attributes: the alt text of the language of the page, when there is one.
 * Whatever alt text the caller made up (WooCommerce passes the title of the product when the native
 * one is empty) gives way to a text somebody wrote for this language.
 */
    public function filter_image_attributes($attr, $attachment = null) {
        if (!is_array($attr) || !is_object($attachment) || empty($attachment->ID)) {
            return $attr;
        }
        $alt = $this->alt_shown((int) $attachment->ID);
        if ($alt !== '') {
            $attr['alt'] = $alt;
        }
        return $attr;
    }
    
    /**
 * wp_get_attachment_caption: the caption of the language of the page, when there is one.
 */
    public function filter_attachment_caption($caption, $attachment_id = 0) {
        $translated = $this->caption_shown((int) $attachment_id);
        return $translated !== '' ? $translated : $caption;
    }
    
    /**
 * WooCommerce gallery image: its lightbox caption (data-caption) is the native caption, escaped the way
 * wc_get_gallery_image_html escapes it. The alt text of the image is done by wp_get_attachment_image.
 */
    public function filter_woo_gallery_params($params, $attachment_id = 0) {
        if (!is_array($params) || !array_key_exists('data-caption', $params)) {
            return $params;
        }
        $caption = $this->caption_shown((int) $attachment_id);
        if ($caption !== '') {
            $params['data-caption'] = _wp_specialchars($caption, ENT_QUOTES, 'UTF-8', true);
        }
        return $params;
    }
    
    /**
 * WooCommerce gallery: the wrapper of each image carries data-thumb-alt, the alt text of the thumbnail in
 * the strip under the main image (the slider script builds that <img> from it).
 */
    public function filter_woo_thumbnail_html($html, $attachment_id = 0) {
        if (!is_string($html) || strpos($html, ' data-thumb-alt="') === false) {
            return $html;
        }
        $alt = $this->alt_shown((int) $attachment_id);
        if ($alt === '') {
            return $html;
        }
        $escaped = esc_attr($alt);
        $changed = preg_replace_callback('/(\sdata-thumb-alt=")[^"]*(")/', function ($m) use ($escaped) {
            return $m[1] . $escaped . $m[2];
        }, $html, 1);
        return is_string($changed) ? $changed : $html;
    }
    
    /**
 * @return bool Whether the block is the outer WooCommerce "Product Gallery" block. Only this one is counted: the
 * blocks inside it (product-gallery-large-image, -thumbnails, -large-image-next-previous...) live only inside it
 * (block.json: "ancestor": ["woocommerce/product-gallery"]), so the swap held by the outer block covers them.
 * Counting them as well is wrong: WooCommerce draws some of them with a direct (new WP_Block)->render, which
 * fires render_block but not render_block_data, so their ends outnumber their starts and the swap would be taken
 * off before the outer block is done (the dialog of the gallery is drawn after the inner blocks).
 */
    private function is_gallery_block($name) {
        return $name === 'woocommerce/product-gallery';
    }
    
    /**
 * render_block_data: the outer gallery block starts to render. The first one (a counter, not a flag, in case one
 * nests) hooks the read of the alt text meta; the filter is on only while the gallery is drawn, with all the blocks
 * inside it, so no other read is touched. Fires only for a block that is going to render, and render_block fires
 * for it when it is done.
 */
    public function enter_gallery_block($parsed_block) {
        if (is_array($parsed_block) && $this->is_gallery_block($parsed_block['blockName'] ?? null)) {
            $this->gallery_depth++;
            if ($this->gallery_depth === 1) {
                add_filter('get_post_metadata', [$this, 'filter_gallery_alt_read'], 10, 4);
            }
        }
        return $parsed_block;
    }
    
    /** render_block: the outer gallery block is done. The outermost one takes the read filter off again; an end without a start does nothing. */
    public function leave_gallery_block($block_content, $parsed_block = null) {
        if (is_array($parsed_block) && $this->is_gallery_block($parsed_block['blockName'] ?? null) && $this->gallery_depth > 0) {
            $this->gallery_depth--;
            if ($this->gallery_depth === 0) {
                remove_filter('get_post_metadata', [$this, 'filter_gallery_alt_read'], 10);
            }
        }
        return $block_content;
    }
    
    /**
 * shutdown: a gallery block that was started and never ended (an exception inside it, caught further up, so
 * render_block did not fire) must not leave the swap on. Takes the read filter off and zeroes the counter.
 */
    public function end_gallery_swap() {
        $this->gallery_depth = 0;
        remove_filter('get_post_metadata', [$this, 'filter_gallery_alt_read'], 10);
    }
    
    /**
 * get_post_metadata, on only while the outer gallery block renders (with all the blocks inside it): the read of `_wp_attachment_image_alt` of an
 * attachment gives the alt text of the language of the page, when there is one. language_shown is
 * checked on every read, so the admin, the REST API and the main language read what is stored.
 * The value is returned the way get_metadata wants it: the text for a single read, a list otherwise.
 */
    public function filter_gallery_alt_read($value, $object_id = 0, $meta_key = '', $single = false) {
        if ($value !== null || $meta_key !== '_wp_attachment_image_alt' || (int) $object_id < 1 || get_post_type((int) $object_id) !== 'attachment') {
            return $value;
        }
        $alt = $this->alt_shown((int) $object_id);
        if ($alt === '') {
            return $value;
        }
        return $single ? $alt : [$alt];
    }
    
    /**
 * WooCommerce variation: the image data the page script swaps in when a variation is chosen is made by
 * wc_get_product_attachment_props, which reads the native alt text and caption itself.
 */
    public function filter_woo_variation($variation) {
        if (!is_array($variation) || empty($variation['image_id']) || !isset($variation['image']) || !is_array($variation['image'])) {
            return $variation;
        }
        $id = (int) $variation['image_id'];
        $alt = $this->alt_shown($id);
        if ($alt !== '') {
            $variation['image']['alt'] = $alt;
        }
        $caption = $this->caption_shown($id);
        if ($caption !== '') {
            $variation['image']['caption'] = wp_strip_all_tags($caption);
        }
        return $variation;
    }
    
    /**
 * Duplicate media for translation (if needed)
 * Usually not needed as media is shared
 */
    public function duplicate_attachment($attachment_id) {
        $attachment = get_post($attachment_id);
        if (!$attachment || $attachment->post_type !== 'attachment') {
            return false;
        }
        
        $new_attachment = [
            'post_title' => $attachment->post_title,
            'post_content' => $attachment->post_content,
            'post_excerpt' => $attachment->post_excerpt,
            'post_status' => 'inherit',
            'post_type' => 'attachment',
            'post_mime_type' => $attachment->post_mime_type,
            'guid' => $attachment->guid,
        ];
        
        $new_id = wp_insert_attachment($new_attachment);
        
        if ($new_id) {
            // Copy attachment metadata
            $metadata = wp_get_attachment_metadata($attachment_id);
            wp_update_attachment_metadata($new_id, $metadata);
            
            // Copy attached file
            update_post_meta($new_id, '_wp_attached_file', get_post_meta($attachment_id, '_wp_attached_file', true));
        }
        
        return $new_id;
    }
}
