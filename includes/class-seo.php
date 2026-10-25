<?php
/**
 * SEO class - hreflang tags, canonical URLs, Open Graph, sitemap
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

class LANGFORGE_SEO {

    private static $instance = null;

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
        // Hreflang and canonical tags
        add_action('wp_head', [$this, 'output_hreflang_tags'], 1);
        add_action('wp_head', [$this, 'output_canonical_tag'], 2);

        // Rank Math, Yoast SEO and All in One SEO print the canonical themselves, and ask
        // one filter for the URL right before they do (see language_aware_canonical).
        // Priority 5: a filter a site adds at the default priority still has the last word.
        add_filter('rank_math/frontend/canonical', [$this, 'filter_rank_math_canonical'], 5);
        add_filter('wpseo_canonical', [$this, 'filter_yoast_canonical'], 5, 2);
        // Yoast SEO takes og:url and the URLs of its schema graph from the same model as the canonical,
        // and wpseo_canonical reaches only the tag: two more filters, so all three say the same.
        add_filter('wpseo_opengraph_url', [$this, 'filter_yoast_open_graph_url'], 5, 2);
        add_filter('wpseo_schema_graph', [$this, 'filter_yoast_schema_graph'], 100, 2);
        add_filter('aioseo_canonical_url', [$this, 'filter_aioseo_canonical'], 5);

        // SEOPress and The SEO Framework print the canonical themselves too, and take the core tag
        // off the page when they load. Each has one filter for it: SEOPress gets the whole <link>
        // tag; The SEO Framework the render data of every tag it prints (canonical and og:url among them).
        add_filter('seopress_titles_canonical', [$this, 'filter_seopress_canonical'], 5);
        add_filter('the_seo_framework_meta_render_data', [$this, 'filter_framework_render_data'], 5);

        // Rank Forge (of this suite) prints the canonical typed in for a post itself, and asks this
        // filter for it first: a translation that only repeats the canonical of its source has none.
        add_filter('rankforge_canonical_url', [$this, 'filter_rankforge_canonical'], 10, 2);

        // Open Graph locale tags
        add_filter('language_attributes', [$this, 'filter_language_attributes']);
        add_action('wp_head', [$this, 'output_og_locale_tags'], 3);

        // Remove WP's default canonical ONLY when LangForge is the one
        // emitting it. When we defer to WPML (is_wpml_active), our own
        // output_canonical_tag/output_hreflang_tags bail out — so if we
        // ALSO stripped rel_canonical here the page would end up with no
        // canonical at all. Decide on `wp` (after the main query is known)
        // so should_defer_to_wpml can run its is_admin/conditional checks.
        add_action('wp', [$this, 'maybe_remove_default_canonical'], 20);

        // WordPress native sitemap. No wp_sitemaps_posts_entry filter here (and none
        // in LANGFORGE_Sitemap): core's renderer draws loc, lastmod, changefreq and
        // priority only, so the `links` / `languages` keys were never written and
        // WordPress said _doing_it_wrong for each entry, which under WP_DEBUG_DISPLAY
        // prints a notice into the XML. Alternates live in /sitemap-hreflang-N.xml.
        add_filter('wp_sitemaps_posts_query_args', [$this, 'filter_sitemap_query'], 10, 2);

        // Yoast SEO compatibility
        add_filter('wpseo_sitemap_entry', [$this, 'yoast_sitemap_entry'], 10, 3);

        // Copy Yoast SEO meta on translation creation
        add_action('langforge_translation_created', [$this, 'copy_yoast'], 15, 3);
    }

    private function should_defer_to_wpml() {
        return LANGFORGE_Core::instance()->is_wpml_active();
    }

    /**
 * The SEO plugin that prints the canonical link and og:locale of the page
 * itself: 'rank_math', 'yoast', 'aioseo', 'seopress' or 'tsf' (The SEO Framework); '' when there is none.
 *
 * Asked when the head is printed, not when the hooks are added: a plugin
 * loaded after this one has defined its constant by then.
 *
 * @return string
 */
    private function active_seo_plugin() {
        if (defined('RANK_MATH_VERSION') || class_exists('RankMath', false)) {
            return 'rank_math';
        }
        if (defined('WPSEO_VERSION')) {
            return 'yoast';
        }
        if (defined('AIOSEO_VERSION')) {
            return 'aioseo';
        }
        if (defined('SEOPRESS_VERSION')) {
            return 'seopress';
        }
        if (defined('THE_SEO_FRAMEWORK_VERSION')) {
            return 'tsf';
        }
        return '';
    }

    /**
 * Strip WordPress' built-in canonical link ONLY when LangForge is going
 * to output its own. If WPML is active we defer the canonical to it (and
 * our output_canonical_tag returns early), so removing rel_canonical in
 * that case would leave the page with no canonical tag whatsoever — the
 * exact regression this guard fixes. The same holds for Rank Math, Yoast
 * SEO and All in One SEO: they take the core tag off the page when they
 * print theirs, and a page they print nothing for (their head switched off
 * for it) keeps the core canonical. SEOPress and The SEO Framework take it
 * off when they load, whatever the page and whichever of their modules is on, so with SEOPress's
 * Titles & metas module off this plugin's canonical (see output_canonical_tag) is the only one.
 * Hooked on `wp` so the conditional tags inside should_defer_to_wpml are available.
 */
    public function maybe_remove_default_canonical() {
        if (is_admin()) {
            return;
        }
        if ($this->should_defer_to_wpml() || $this->active_seo_plugin() !== '') {
            return; // WPML / an SEO plugin / WP core own the canonical here.
        }
        remove_action('wp_head', 'rel_canonical');
    }

    /**
 * Output hreflang link tags for all translations of the current page
 */
    public function output_hreflang_tags() {
        if (is_admin() || $this->should_defer_to_wpml()) {
            return;
        }

        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $default_lang = LANGFORGE_Core::instance()->get_default_language();

        if (count($languages) < 2) {
            return;
        }

        $hreflang_urls = $this->get_hreflang_urls();

        if (empty($hreflang_urls)) {
            return;
        }

        echo "\n<!-- LangForge hreflang tags -->\n";

        foreach ($hreflang_urls as $lang_code => $url) {
            $locale = $this->get_hreflang_code($lang_code);
            printf(
                '<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                esc_attr($locale),
                esc_url($url)
            );
        }

        // x-default points to default language
        if (isset($hreflang_urls[$default_lang])) {
            printf(
                '<link rel="alternate" hreflang="x-default" href="%s" />' . "\n",
                esc_url($hreflang_urls[$default_lang])
            );
        }

        echo "<!-- /LangForge hreflang tags -->\n\n";
    }

    /**
 * Output canonical tag with language awareness.
 *
 * Not while WPML or Rank Math / Yoast SEO / All in One SEO / SEOPress / The SEO Framework is active: they
 * print the canonical themselves, and a page with two canonicals (which
 * differ on the front page, archives, paginated pages and wherever one was
 * typed in by hand) is one search engines trust neither of. The URL goes
 * into the filter of the SEO plugin instead; an old version without that
 * filter prints its own tag and gets no second one from here.
 *
 * An SEO plugin that is active but prints no canonical at all leaves the page to this plugin, as on
 * a site without one (seo_plugin_prints_canonical: SEOPress with its Titles & metas module off).
 */
    public function output_canonical_tag() {
        if (is_admin() || is_search() || is_404() || $this->should_defer_to_wpml()
            || ($this->active_seo_plugin() !== '' && $this->seo_plugin_prints_canonical())) {
            return;
        }

        $canonical = $this->get_canonical_url();

        if ($canonical) {
            printf(
                '<link rel="canonical" href="%s" />' . "\n",
                esc_url($canonical)
            );
        }
    }

    /**
 * Rank Math: the canonical it is about to print (class-paper.php, Paper::generate_canonical,
 * after the one typed in for the page has been applied; one argument).
 */
    public function filter_rank_math_canonical($canonical) {
        return $this->language_aware_canonical($canonical, 'rank_math');
    }

    /**
 * Yoast SEO: the canonical it is about to print (Canonical_Presenter::get; the URL and the
 * presentation of the page, whose model holds the canonical typed in for it).
 */
    public function filter_yoast_canonical($canonical, $presentation = null) {
        return $this->language_aware_canonical($canonical, 'yoast', $presentation);
    }

    /**
 * Yoast SEO: og:url (Url_Presenter::get: the address it is about to print and the presentation of the
 * page; its open_graph_url is the canonical of the model, else the permalink).
 *
 * A translation that holds the canonical typed in for its source (see yoast_canonical_is_copy) names its own
 * address here, as the canonical tag does. Any other page, and a canonical typed in for this one, come back
 * as they came.
 *
 * @param mixed $url The og:url Yoast is about to print.
 * @param object|null $presentation Yoast's presentation of the page.
 * @return mixed
 */
    public function filter_yoast_open_graph_url($url, $presentation = null) {
        if (!is_string($url) || $url === '' || !$this->yoast_canonical_is_copy($presentation)) {
            return $url;
        }
        $own = $this->get_canonical_url();
        return is_string($own) && $own !== '' ? $own : $url;
    }

    /**
 * Yoast SEO: the schema graph of the page (Schema_Generator::generate_graph, after every piece was built
 * and filtered). The WebPage's url and ReadAction target, and the ids of the pieces built on the canonical
 * (#breadcrumb, #primaryimage, #article ...), are made of context->canonical, which is the canonical of the
 * model and not the one wpseo_canonical gives the tag. For a translation that holds the canonical typed in
 * for its source, each string that is that address, or that address and then a '#' or a '?' (see
 * replace_address), takes the address of the translation instead. The id of the WebPage is the permalink
 * and is not touched. The context is read, never written: the indexable is shared with everything else that
 * asks for it.
 *
 * The address of a home page is not moved: it is the address of the site as well, which the WebSite and the
 * Organization (their ids and url), the home crumb and the search target are made of, and a string does not
 * say which of the two it stands for. There the tag and og:url name the translation, and the graph stays as
 * Yoast made it.
 *
 * Late (priority 100): the pieces other plugins add to the graph are made of the same canonical.
 *
 * @param mixed $graph The pieces of the graph.
 * @param object|null $context Yoast's Meta_Tags_Context.
 * @return mixed
 */
    public function filter_yoast_schema_graph($graph, $context = null) {
        if (!is_array($graph) || !is_object($context)) {
            return $graph;
        }
        $presentation = isset($context->presentation) && is_object($context->presentation) ? $context->presentation : null;
        if (!$this->yoast_canonical_is_copy($presentation)) {
            return $graph;
        }
        try {
            $old = $context->canonical;
        } catch (\Throwable $e) {
            return $graph;
        }
        $own = $this->get_canonical_url();
        if (!is_string($old) || $old === '' || !is_string($own) || $own === '' || $old === $own) {
            return $graph;
        }
        if ($this->is_site_address($old)) {
            return $graph;
        }
        return $this->replace_address($graph, $old, $own);
    }

    /**
 * All in One SEO: the canonical it is about to print (WpUri::canonicalUrl, also for one typed in;
 * one argument).
 */
    public function filter_aioseo_canonical($canonical) {
        return $this->language_aware_canonical($canonical, 'aioseo');
    }

    /**
 * SEOPress: the whole tag it is about to print (seopress_titles_canonical, in the hooks of
 * options-titles-metas.php that print the canonical of a post, a term or any other page on wp_head;
 * one argument): <link rel="canonical" href="...">.
 *
 * Only the address in it is changed, by the rule of language_aware_canonical; a tag of another
 * form comes back as it came.
 *
 * @param mixed $tag The tag SEOPress is about to print.
 * @return mixed
 */
    public function filter_seopress_canonical($tag) {
        if (!is_string($tag) || !preg_match('/^(\s*<link\s+rel="canonical"\s+href=")([^"]*)(".*)$/s', $tag, $parts)) {
            return $tag;
        }
        $chosen = $this->language_aware_canonical($parts[2], 'seopress');
        if (!is_string($chosen) || $chosen === $parts[2]) {
            return $tag;
        }
        $address = esc_url($chosen);
        return $address === '' ? $tag : $parts[1] . $address . $parts[3];
    }

    /**
 * The SEO Framework: the render data of the tags it is about to print (the_seo_framework_meta_render_data,
 * in Head::print_tags; the data returned is what is printed). The tag 'canonical' holds the address in
 * attributes.href; 'og:url', when there is one, holds the same address in attributes.content.
 *
 * The canonical is changed by the rule of language_aware_canonical; og:url follows it where it said the
 * same address, so the two never name different pages. Every other tag is left as it is.
 *
 * @param mixed $data The render data: tag id => [tag, attributes, content].
 * @return mixed
 */
    public function filter_framework_render_data($data) {
        if (!is_array($data) || !isset($data['canonical']['attributes']['href']) || !is_string($data['canonical']['attributes']['href'])) {
            return $data;
        }
        $href   = $data['canonical']['attributes']['href'];
        $chosen = $this->language_aware_canonical($href, 'tsf');
        if (!is_string($chosen) || $chosen === '' || $chosen === $href) {
            return $data;
        }
        $data['canonical']['attributes']['href'] = $chosen;
        if (isset($data['og:url']['attributes']['content']) && $data['og:url']['attributes']['content'] === $href) {
            $data['og:url']['attributes']['content'] = $chosen;
        }
        return $data;
    }

    /**
 * Rank Forge: the canonical it holds for a post (RANKFORGE_Meta_Generator::get_custom_canonical_url:
 * the checked value of the meta _rankforge_canonical_url and the post id, asked before it prints its
 * own tag and takes this plugin's off the page).
 *
 * '' says "this post has no canonical of its own": Rank Forge prints nothing and leaves the
 * language-aware canonical of this plugin in place (the meta box of Rank Forge asks the same
 * function, so its field is empty for such a translation). That is the answer for a translation
 * whose meta is the very value its source holds under the same key: a copy made before the
 * copy was stopped, not a choice made for this page (see canonical_typed_for_post). Any other
 * value, and any call that is not about a post with a value of its own, comes back as it came.
 * A Rank Forge without the filter never asks, and the page is printed as before.
 *
 * @param mixed $url The checked canonical URL of the post.
 * @param int $post_id The post.
 * @return mixed
 */
    public function filter_rankforge_canonical($url, $post_id = 0) {
        $post_id = (int) $post_id;
        if (!is_string($url) || $url === '' || $post_id < 1) {
            return $url;
        }
        $key   = '_rankforge_canonical_url';
        $typed = get_post_meta($post_id, $key, true);
        if (!is_string($typed) || trim($typed) === '') {
            return $url; // Not from the meta of this post: nothing here to take for a copy.
        }
        $chosen = $this->canonical_typed_for_post($typed, $post_id, function ($source_id) use ($key) {
            return get_post_meta($source_id, $key, true);
        });
        return $chosen ? $url : '';
    }

    /**
 * The canonical an SEO plugin is about to print: this plugin's language-aware URL where it
 * has one to give, the SEO plugin's own otherwise.
 *
 * Left as the SEO plugin made it:
 * - when it has none to print (an empty URL: noindex, 404, search);
 * - outside the head of a page being viewed (REST, AMP, headless output: the request is not
 * the page, so the URL built from it would not be either);
 * - on search results and 404, in the admin, and while WPML owns the canonical;
 * - when a canonical was typed into the SEO plugin for this page: that is the answer of
 * whoever runs the site, and ours is only the default that stands in for the plugin's own.
 *
 * @param mixed $canonical The URL the plugin is about to print.
 * @param string $plugin rank_math | yoast | aioseo | seopress | tsf.
 * @param object|null $presentation Yoast's presentation of the page.
 * @return mixed
 */
    private function language_aware_canonical($canonical, $plugin, $presentation = null) {
        if (!is_string($canonical) || $canonical === '' || !doing_action('wp_head')) {
            return $canonical;
        }
        if (is_admin() || is_search() || is_404() || $this->should_defer_to_wpml()) {
            return $canonical;
        }
        if ($this->canonical_typed_into($plugin, $presentation)) {
            return $canonical;
        }

        $own = $this->get_canonical_url();
        return is_string($own) && $own !== '' ? $own : $canonical;
    }

    /**
 * Was a canonical URL typed into the SEO plugin for the page being viewed (a post or page,
 * or a category / tag / term, or with Rank Math an author)?
 *
 * Where each plugin keeps it: Rank Math, the rank_math_canonical_url meta of the post, term or
 * user (Post::get_meta / Term::get_meta / User::get_meta('canonical_url')); Yoast SEO, model->canonical of the
 * presentation it hands to the filter (what generate_canonical answers first), and for a
 * post the _yoast_wpseo_canonical meta behind it; All in One SEO, canonical_url of the
 * post's own record (aioseo->meta->metaData->getMetaData), posts only: it keeps none for terms;
 * SEOPress, the _seopress_robots_canonical meta of a post, of the posts page and of a term (the three
 * it prints a canonical of its own for); The SEO Framework, _genesis_canonical_uri of a post, and in
 * its settings the front page ('homepage_canonical'), a term and a post type archive.
 *
 * On a translation, the address its source holds under the same key does not count (see
 * canonical_typed_for_post).
 *
 * @param string $plugin rank_math | yoast | aioseo | seopress | tsf.
 * @param object|null $presentation Yoast's presentation of the page.
 * @return bool
 */
    private function canonical_typed_into($plugin, $presentation = null) {
        // SEOPress and The SEO Framework keep one for kinds of pages the code below does not look at
        // (the posts page, the front page, a post type archive): each has a reader of its own.
        if ($plugin === 'seopress') {
            return $this->seopress_canonical_typed();
        }
        if ($plugin === 'tsf') {
            return $this->framework_canonical_typed();
        }
        $id = (int) get_queried_object_id();
        if ($id < 1) {
            return false;
        }
        $singular = is_singular();
        // Rank Math keeps one for an author too (the user meta of the queried user) and applies it
        // over the author URL the way it does for a post or a term. Yoast SEO and All in One SEO
        // have no such field for an author.
        $author = !$singular && $plugin === 'rank_math' && is_author();
        if (!$singular && !$author && !(is_category() || is_tag() || is_tax())) {
            return false;
        }

        if ($plugin === 'rank_math') {
            if ($singular) {
                return $this->canonical_typed_for_post(
                    get_post_meta($id, 'rank_math_canonical_url', true),
                    $id,
                    function ($source_id) {
                        return get_post_meta($source_id, 'rank_math_canonical_url', true);
                    }
                );
            }
            $typed = $author
                ? get_user_meta($id, 'rank_math_canonical_url', true)
                : get_term_meta($id, 'rank_math_canonical_url', true);
            return is_string($typed) && trim($typed) !== '';
        }

        if ($plugin === 'yoast') {
            $model = '';
            if (is_object($presentation) && isset($presentation->model) && is_object($presentation->model)
                && isset($presentation->model->canonical)) {
                $model = $presentation->model->canonical;
            }
            if (!$singular) {
                return is_string($model) && trim($model) !== '';
            }
            $of_source = function ($source_id) {
                return get_post_meta($source_id, '_yoast_wpseo_canonical', true);
            };
            return $this->canonical_typed_for_post($model, $id, $of_source)
                || $this->canonical_typed_for_post(get_post_meta($id, '_yoast_wpseo_canonical', true), $id, $of_source);
        }

        if ($plugin === 'aioseo') {
            return $singular && $this->canonical_typed_for_post(
                $this->aioseo_post_canonical($id),
                $id,
                function ($source_id) {
                    return $this->aioseo_post_canonical($source_id);
                }
            );
        }

        return false;
    }

    /**
 * Is $value, the canonical an SEO plugin holds for post $post_id, one typed in for this post?
 *
 * Not when it is empty. And not when the post is a translation and its source holds the very
 * same address under the same key: a translation made before the copy was stopped took the
 * canonical typed in for its source along with the rest of its meta (create_translation
 * copied every field), and the page then named the source as its own canonical. A copy is not
 * a choice made for this page, so the translation's own URL goes in as for any page with none.
 * What somebody typed in for the translation itself is another address, and stays.
 *
 * Not covered: a source whose canonical was changed after the translation was made (the
 * translation keeps the old address, which no longer equals the source's), and a translation
 * made from another translation (its source here is the page of the default language).
 *
 * @param mixed $value What the plugin holds for the post.
 * @param int $post_id The post being viewed.
 * @param callable $of_source Reads the same field for a post id: function ($source_id).
 * @return bool
 */
    private function canonical_typed_for_post($value, $post_id, $of_source) {
        $value = is_string($value) ? trim($value) : '';
        return $value !== '' && !$this->canonical_copied_from_source($value, $post_id, $of_source);
    }

    /**
 * Is $value, the canonical an SEO plugin holds for post $post_id, the very address its source holds
 * under the same key? That is a copy (see canonical_typed_for_post), not a choice made for this page.
 *
 * @param mixed $value What the plugin holds for the post.
 * @param int $post_id The post being viewed.
 * @param callable $of_source Reads the same field for a post id: function ($source_id).
 * @return bool
 */
    private function canonical_copied_from_source($value, $post_id, $of_source) {
        $value = is_string($value) ? trim($value) : '';
        if ($value === '') {
            return false;
        }
        $source_id = (int) LANGFORGE_Post_Translation::instance()->get_source_post_id($post_id);
        if ($source_id < 1) {
            return false;
        }
        $source_value = $of_source($source_id);
        return is_string($source_value) && trim($source_value) === $value;
    }

    /**
 * Is the page being viewed a translation that holds, as its Yoast SEO canonical, the one typed in for its
 * source (in the model of its indexable or in its meta), and nothing else of its own? Only inside the head
 * of a page, and only for a post: where the request is not the page, the address built from it would not be either.
 *
 * @param object|null $presentation Yoast's presentation of the page.
 * @return bool
 */
    private function yoast_canonical_is_copy($presentation) {
        if (!doing_action('wp_head') || is_admin() || is_search() || is_404() || $this->should_defer_to_wpml() || !is_singular()) {
            return false;
        }
        $id = (int) get_queried_object_id();
        if ($id < 1 || $this->canonical_typed_into('yoast', $presentation)) {
            return false;
        }
        $model = '';
        if (is_object($presentation) && isset($presentation->model) && is_object($presentation->model)
            && isset($presentation->model->canonical)) {
            $model = $presentation->model->canonical;
        }
        $of_source = function ($source_id) {
            return get_post_meta($source_id, '_yoast_wpseo_canonical', true);
        };
        return $this->canonical_copied_from_source($model, $id, $of_source)
            || $this->canonical_copied_from_source(get_post_meta($id, '_yoast_wpseo_canonical', true), $id, $of_source);
    }

    /**
 * Whether $address is the address of a home page of the site: the front page the page sees (home_url answers
 * with the front page of the language of the page) or the front page of any language. Yoast builds the WebSite and
 * the Organization on it (site_url). Compared without the closing slash.
 *
 * @param string $address
 * @return bool
 */
    private function is_site_address($address) {
        $address = rtrim((string) $address, '/');
        $core    = LANGFORGE_Core::instance();
        $fronts  = [home_url('/')];
        foreach (array_keys((array) $core->get_active_languages()) as $code) {
            $fronts[] = $core->get_language_url($code);
        }
        foreach ($fronts as $front) {
            if (is_string($front) && $front !== '' && rtrim($front, '/') === $address) {
                return true;
            }
        }
        return false;
    }

    /**
 * $value with every string that is the address $old moved to $new: the whole string, or $old followed by a
 * '#' (an id built on it) or a '?' (a query). A longer path ($old . '/sub', $old . '-two') is another
 * address and stays. Arrays are walked, everything else is returned as it is.
 *
 * @param mixed $value
 * @param string $old
 * @param string $new
 * @return mixed
 */
    private function replace_address($value, $old, $new) {
        if (is_string($value)) {
            if ($value === $old) {
                return $new;
            }
            $end = strlen($old);
            if ($end > 0 && strncmp($value, $old, $end) === 0 && ($value[$end] === '#' || $value[$end] === '?')) {
                return $new . substr($value, $end);
            }
            return $value;
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->replace_address($item, $old, $new);
            }
        }
        return $value;
    }

    /**
 * Was a canonical typed into SEOPress for the page being viewed? It prints one it holds for a post
 * (the meta _seopress_robots_canonical), for the posts page (the same meta of the page that holds the
 * posts) and for a term (term meta), in that order, and its own address for every other page.
 *
 * @return bool
 */
    private function seopress_canonical_typed() {
        $key       = '_seopress_robots_canonical';
        $of_source = function ($source_id) use ($key) {
            return get_post_meta($source_id, $key, true);
        };
        if (is_singular()) {
            $id = (int) get_queried_object_id();
            return $id > 0 && $this->canonical_typed_for_post(get_post_meta($id, $key, true), $id, $of_source);
        }
        if (is_home()) {
            $page_id = (int) get_option('page_for_posts');
            return $page_id > 0 && $this->canonical_typed_for_post(get_post_meta($page_id, $key, true), $page_id, $of_source);
        }
        if (is_category() || is_tag() || is_tax()) {
            $id    = (int) get_queried_object_id();
            $typed = $id > 0 ? get_term_meta($id, $key, true) : '';
            return is_string($typed) && trim($typed) !== '';
        }
        return false;
    }

    /**
 * Was a canonical typed into The SEO Framework for the page being viewed? Where it keeps it, by the
 * page (Meta\URI::get_custom_canonical_url_from_query): the front page, 'homepage_canonical' of its
 * settings and, for a static front page, the meta of the page next; a post, _genesis_canonical_uri;
 * the page that holds the posts, like a post, _genesis_canonical_uri of that page; a term, 'canonical' in its
 * term settings; a post type archive, 'canonical' of the settings of the archive.
 *
 * @return bool
 */
    private function framework_canonical_typed() {
        $filled = function ($value) {
            return is_string($value) && trim($value) !== '';
        };
        $site = get_option('autodescription-site-settings', []);
        $site = is_array($site) ? $site : [];
        $id   = (int) get_queried_object_id();
        $key  = '_genesis_canonical_uri';

        $of_post = function ($post_id) use ($key) {
            return $post_id > 0 && $this->canonical_typed_for_post(
                get_post_meta($post_id, $key, true),
                $post_id,
                function ($source_id) use ($key) {
                    return get_post_meta($source_id, $key, true);
                }
            );
        };

        if (is_front_page()) {
            return $filled($site['homepage_canonical'] ?? '') || (is_singular() && $of_post($id));
        }
        if (is_singular()) {
            return $of_post($id);
        }
        // The page that holds the posts: for The SEO Framework it is a singular page too (Query::is_singular is
        // true there, is_singular_archive), so it reads _genesis_canonical_uri of that page as for any post.
        if (is_home()) {
            return $of_post((int) get_option('page_for_posts'));
        }
        if (is_category() || is_tag() || is_tax()) {
            $settings = $id > 0 ? get_term_meta($id, 'autodescription-term-settings', true) : '';
            return is_array($settings) && $filled($settings['canonical'] ?? '');
        }
        if (is_post_type_archive()) {
            $post_type = get_query_var('post_type');
            $post_type = is_array($post_type) ? reset($post_type) : $post_type;
            $settings  = is_string($post_type) && isset($site['pta'][$post_type]) ? $site['pta'][$post_type] : [];
            return is_array($settings) && $filled($settings['canonical'] ?? '');
        }
        return false;
    }

    /**
 * The canonical URL All in One SEO holds for the post: its own data, read the way it reads it;
 * anything that is not as expected counts as "none typed in" ('').
 *
 * @param int $post_id
 * @return string
 */
    private function aioseo_post_canonical($post_id) {
        if (!function_exists('aioseo')) {
            return '';
        }
        try {
            $aioseo = aioseo();
            if (!is_object($aioseo) || !isset($aioseo->meta->metaData) || !method_exists($aioseo->meta->metaData, 'getMetaData')) {
                return '';
            }
            $data = $aioseo->meta->metaData->getMetaData($post_id);
        } catch (\Throwable $e) {
            return '';
        }
        return is_object($data) && !empty($data->canonical_url) && is_string($data->canonical_url) ? $data->canonical_url : '';
    }

    /**
 * Filter html lang attribute
 */
    public function filter_language_attributes($output) {
        if ($this->should_defer_to_wpml()) {
            return $output;
        }
        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        $languages = LANGFORGE_Core::instance()->get_active_languages();

        if (isset($languages[$current_lang]['locale'])) {
            $locale = str_replace('_', '-', $languages[$current_lang]['locale']);
            $output = preg_replace('/lang="[^"]*"/', 'lang="' . esc_attr($locale) . '"', $output);
        }

        return $output;
    }

    /**
 * Output Open Graph locale tags.
 *
 * og:locale is one tag per page. Rank Math, Yoast SEO, All in One SEO, SEOPress and
 * The SEO Framework print their own from get_locale, and the `locale` filter of this plugin
 * (LANGFORGE_Core::filter_locale) makes that the locale of the language of the page: on /de/
 * they print de_DE, as this plugin would. So with one of them active this plugin leaves its
 * own out rather than add a second one. The alternates are printed next to theirs: none of
 * them has the languages of this plugin, and the locale of the page is not among them.
 *
 * Where the SEO plugin prints no og:locale (its Open Graph is off, or it prints
 * none on this kind of page) there is no main one on the page, and alternates
 * without a main one say nothing: a reader takes en_US for the main one. Then
 * this plugin prints neither, rather than a main og:locale of its own. The two
 * ways out were weighed by what can be told from the plugins' code: that a
 * plugin does NOT print its og:locale can be read from the one switch each has
 * (seo_plugin_prints_og_locale), but that it DOES, in every setup (a filter
 * can blank it), cannot; a main tag of our own that guessed wrong would be a
 * second og:locale, the very thing this method exists to avoid, while alternates
 * left out by a wrong guess cost nothing the page needed.
 *
 * An SEO plugin whose Open Graph code is not loaded at all is another case, and that is not a guess: SEOPress
 * with its Social module off (seopress_module_on). Nothing of it can print an og:locale, so for og:locale it
 * is as good as absent, and the page has this plugin's og:locale and its alternates as on a site without an SEO
 * plugin. The switch of "Open Graph" inside the module, like that of the other plugins, leaves the page without.
 */
    public function output_og_locale_tags() {
        if (is_admin() || $this->should_defer_to_wpml()) {
            return;
        }

        $current_lang = LANGFORGE_Core::instance()->get_current_language();
        $languages = LANGFORGE_Core::instance()->get_active_languages();

        if (!isset($languages[$current_lang])) {
            return;
        }

        $plugin = $this->active_seo_plugin();
        if ($plugin !== '' && !$this->seo_plugin_prints_og_locale()) {
            if ($plugin !== 'seopress' || $this->seopress_module_on('social')) {
                return;
            }
            // SEOPress with its Social module off: none of its Open Graph code is loaded (see above).
            $plugin = '';
        }

        // Current locale — fall back to language code when admin saved the
        // language without an explicit locale (e.g. legacy fixtures from
        // earlier releases that omitted the field). Avoids the PHP 8.0+
        // warning "Undefined array key 'locale'".
        if ($plugin === '') {
            $current_locale = $languages[$current_lang]['locale'] ?? $current_lang;
            printf(
                '<meta property="og:locale" content="%s" />' . "\n",
                esc_attr($current_locale)
            );
        }

        // Alternate locales — same fallback.
        foreach ($languages as $code => $lang) {
            if ($code === $current_lang) {
                continue;
            }
            $alt_locale = isset($lang['locale']) ? $lang['locale'] : $code;
            printf(
                '<meta property="og:locale:alternate" content="%s" />' . "\n",
                esc_attr($alt_locale)
            );
        }
    }

    /**
 * Does the active SEO plugin print the canonical link of the page itself (when it prints one at all:
 * a 404 or a noindex page has none)?
 *
 * Yes for every plugin but SEOPress with its Titles & metas module off. SEOPress includes the file that
 * prints its canonical (inc/functions/options-titles-metas.php) only while that module is on
 * (inc/functions/options.php), and takes the core canonical off the page whichever module is on
 * (seopress-functions.php): with the module off a page has none, unless this plugin prints its own.
 *
 * @return bool
 */
    private function seo_plugin_prints_canonical() {
        if ($this->active_seo_plugin() === 'seopress') {
            return $this->seopress_module_on('titles');
        }
        return true;
    }

    /**
 * Is a module of SEOPress on: 'titles' (titles and metas: the canonical, the robots tag ...) or 'social'
 * (Open Graph and the like)? SEOPress keeps them in the option seopress_toggle, as 'toggle-titles' and
 * 'toggle-social' = '1' or '0' (seopress_get_toggle_option answers with that value, null when the option
 * or the key is not there), and loads the code of a module only while its value is '1'. A fresh install has
 * both on.
 *
 * A version without the function has no modules to switch off and prints everything, so it counts as on.
 *
 * @param string $feature titles | social.
 * @return bool
 */
    private function seopress_module_on($feature) {
        if (!function_exists('seopress_get_toggle_option')) {
            return true;
        }
        $value = seopress_get_toggle_option($feature);
        return is_scalar($value) && (string) $value === '1';
    }

    /**
 * Does the active SEO plugin print an og:locale on this page?
 *
 * Answered "no" only where the plugin's own code says so; anything that is not as
 * expected (a version without the class or the switch, an unusual object) is "yes", which
 * leaves the page as it was.
 *
 * - Yoast SEO: the Open Graph presenters (og:locale among them) are added only while the
 * "opengraph" option is on (Front_End_Integration::get_all_presenters).
 * - All in One SEO: Social\Output::getFacebookMeta answers nothing unless isAllowed (the
 * front page, the posts page, posts and pages, post type archives and the shop: not category,
 * tag, author or date archives) and its Facebook switch (Social Networks > Facebook > Enable
 * Open Graph Markup) are on.
 * - SEOPress: seopress_social_facebook_og_locale_hook prints it while "Open Graph" is on
 * (SocialOption::getSocialFacebookOGEnable is '1'), and not on a 404; its file (options-social.php)
 * is loaded only while the Social module is on (seopress_module_on).
 * - The SEO Framework: the Open Graph tags are left out while the option og_tags of its settings is off
 * (Head::print_tags), and all of its tags but a few on a 404.
 * - Rank Math: it has no setting for it. Its Open Graph block is what is hooked on the action
 * rank_math/opengraph/facebook (og:locale is its first callback, Facebook::locale); nothing
 * is left on it where a site took the block off in code (remove_all_actions, or
 * rank_math/frontend/disable_integration, which keeps the block from being set up).
 *
 * @return bool
 */
    private function seo_plugin_prints_og_locale() {
        switch ($this->active_seo_plugin()) {
            case 'yoast':
                if (class_exists('WPSEO_Options', false) && method_exists('WPSEO_Options', 'get')) {
                    return (bool) WPSEO_Options::get('opengraph', true);
                }
                return true;

            case 'aioseo':
                return $this->aioseo_prints_social_meta();

            case 'rank_math':
                return (bool) has_action('rank_math/opengraph/facebook');

            case 'seopress':
                if (is_404() || !$this->seopress_module_on('social')) {
                    return false;
                }
                if (function_exists('seopress_get_service')) {
                    try {
                        $service = seopress_get_service('SocialOption');
                        if (is_object($service) && method_exists($service, 'getSocialFacebookOGEnable')) {
                            return $service->getSocialFacebookOGEnable() === '1';
                        }
                    } catch (\Throwable $e) {
                        return true;
                    }
                }
                return true;

            case 'tsf':
                if (is_404()) {
                    return false;
                }
                $site = get_option('autodescription-site-settings', []);
                return !(is_array($site) && array_key_exists('og_tags', $site) && !$site['og_tags']);
        }
        return true;
    }

    /**
 * Does All in One SEO print its social meta (og:*) on this page? Asked of its own objects, the
 * way its output class does; anything that is not as expected counts as "yes".
 *
 * @return bool
 */
    private function aioseo_prints_social_meta() {
        if (!function_exists('aioseo')) {
            return true;
        }
        try {
            $aioseo = aioseo();
            if (!is_object($aioseo)) {
                return true;
            }
            if (isset($aioseo->social->output) && is_object($aioseo->social->output)
                && method_exists($aioseo->social->output, 'isAllowed') && !$aioseo->social->output->isAllowed()) {
                return false;
            }
            // Read one step at a time: its options object answers each group with itself.
            $social   = is_object($aioseo->options) ? $aioseo->options->social : null;
            $facebook = is_object($social) ? $social->facebook : null;
            $general  = is_object($facebook) ? $facebook->general : null;
            if (is_object($general) && !$general->enable) {
                return false;
            }
        } catch (\Throwable $e) {
            return true;
        }
        return true;
    }

    /**
 * Get hreflang URLs for the current page
 */
    private function get_hreflang_urls() {
        $languages = LANGFORGE_Core::instance()->get_active_languages();
        $urls = [];

        if (is_singular()) {
            $post_id = get_queried_object_id();
            $pt = LANGFORGE_Post_Translation::instance();
            $translations = $pt->get_translations($post_id);

            foreach ($languages as $code => $lang) {
                if (isset($translations[$code])) {
                    // Only include published translations in hreflang. get_post_status,
                    // not ->post_status: an attachment is "inherit" and takes its
                    // parent's status there (publish when it has no parent).
                    if (get_post_status((int) $translations[$code]) === 'publish') {
                        // Own-language URL: a hreflang="es" that resolves to the
                        // page currently being viewed is worse than no hreflang.
                        $urls[$code] = $pt->get_own_language_permalink($translations[$code]);
                    }
                } elseif (get_post_meta($post_id, '_langforge_language', true) === $code) {
                    $urls[$code] = $pt->get_own_language_permalink($post_id);
                }
            }
        } elseif (is_front_page() || is_home()) {
            // Homepage - generate language URLs
            foreach ($languages as $code => $lang) {
                $urls[$code] = $this->in_canonical_ending(LANGFORGE_Core::instance()->get_language_url($code));
            }
        } elseif (is_archive() || is_tax() || is_category() || is_tag()) {
            $urls = $this->get_archive_hreflang_urls($languages);
        }

        return $urls;
    }

    /**
 * Hreflang addresses of an archive (BUG-LANG-SEO-02).
 *
 * An archive is announced in a language only where it exists as the same archive:
 * - the archive of a term (category, tag, any taxonomy): the languages the term is translated into, each
 * with the archive of its own translation (/category/journeys/ and /es/category/viajes-es/), none for a
 * language it has no translation in. A term with no translation is announced in its own language only.
 * - any other archive (date, author, post type): the language the page is in, nothing else. The main
 * query of every archive is limited to the language of the request (filter_posts_by_language), so the
 * archive of another language lists other posts and may be empty: it is not a translation of this one,
 * and there is no record that says otherwise.
 * - a page of the archive after the first: the language the page is in only; the translation of the term
 * may have fewer pages, and an alternate that does not exist is worse than none.
 *
 * @param array $languages Active languages (code => data).
 * @return array<string,string> Language code => address.
 */
    private function get_archive_hreflang_urls(array $languages) {
        $core = LANGFORGE_Core::instance();
        $urls = [];

        $term = (is_category() || is_tag() || is_tax()) ? get_queried_object() : null;
        $is_term_archive = is_object($term) && !empty($term->term_id) && !empty($term->taxonomy)
            && class_exists('LANGFORGE_Taxonomy_Translation') && (int) get_query_var('paged') < 2;

        if ($is_term_archive) {
            $terms = LANGFORGE_Taxonomy_Translation::instance();
            $translations = $terms->get_term_translations((int) $term->term_id, $term->taxonomy);
            if (!$translations) {
                // No translation record: the term is a term of one language (the default one when none was set).
                $translations = [$terms->get_term_language((int) $term->term_id, $term->taxonomy) => (int) $term->term_id];
            }
            foreach ($languages as $code => $lang) {
                if (!isset($translations[$code])) {
                    continue;
                }
                $url = $core->get_term_link_in_language($translations[$code], $term->taxonomy, $code);
                if ($url !== '') {
                    $urls[$code] = $url;
                }
            }
            return $urls;
        }

        $current = $core->get_current_language();
        if (isset($languages[$current])) {
            $urls[$current] = $this->in_canonical_ending($core->get_language_url($current));
        }
        return $urls;
    }

    /**
 * The path of the request, as WordPress parsed it ($wp->request: no slashes at the ends, no query).
 * Empty on the front page, and on every page of a site with plain permalinks.
 *
 * @return string
 */
    private function request_path() {
        global $wp;
        return isset($wp->request) ? trim((string) $wp->request, '/') : '';
    }

    /**
 * An address built from the request path (LANGFORGE_Core::get_language_url) ended the way the canonical
 * of the page is: by user_trailingslashit, with the slash or without it as the permalink structure
 * of the site says. That method gives the path without the closing slash, so a hreflang of the page
 * itself differed from the canonical of the page by a slash (a date archive, an author archive, a later page
 * of the front page or of an archive).
 *
 * The slash goes on the path, ahead of ?lang= and of a fragment. The home of the site and of a language
 * is left as it is: that address is the one with the slash, in both structures. The home of the site is
 * a request with no path; the home of a language in the directory format is a request whose whole path is
 * the language code ('es' for /es/).
 *
 * @param string $url Address from get_language_url.
 * @return string
 */
    private function in_canonical_ending($url) {
        $url  = (string) $url;
        $path = $this->request_path();
        if ($url === '' || $path === '' || isset(LANGFORGE_Core::instance()->get_active_languages()[$path])) {
            return $url;
        }
        $at = strcspn($url, '?#');
        return user_trailingslashit(substr($url, 0, $at)) . substr($url, $at);
    }

    /**
 * Get canonical URL for the current page.
 *
 * A page and the front page of a language have a URL of their own. Anything else (an archive,
 * a page of one) is the address being viewed, pagination included, in the ending the site's
 * permalink structure gives it (user_trailingslashit: with the slash or without it).
 *
 * With plain permalinks the request path is empty on every archive (the page is told apart
 * by ?cat=3, ?m=202610 and the like): there is no URL to build from it, and the site root is
 * the answer to none of them. An empty string says so, and the SEO plugin keeps its own URL.
 *
 * @return string
 */
    private function get_canonical_url() {
        if (is_singular()) {
            $post_id = get_queried_object_id();
            // Self-referential: the canonical of a page is that page, never the
            // sibling translation the current-language remap would pick.
            return LANGFORGE_Post_Translation::instance()->get_own_language_permalink($post_id);
        }

        if (is_front_page() || is_home()) {
            $current_lang = LANGFORGE_Core::instance()->get_current_language();
            return $this->in_canonical_ending(LANGFORGE_Core::instance()->get_language_url($current_lang));
        }

        $request = $this->request_path();
        if ($request === '') {
            return '';
        }
        return user_trailingslashit(home_url($request));
    }

    /**
 * Convert language code to hreflang format
 * E.g., 'en' -> 'en-US', 'de' -> 'de', 'zh' -> 'zh-CN', 'es_MX' -> 'es-MX'.
 *
 * The one place that does it: the <head> block above and the hreflang
 * sitemap (LANGFORGE_Sitemap) both ask this method, so a page announces the
 * same code in both. Public for that reason.
 *
 * @param string $lang_code Language code of the site (a key of get_active_languages).
 * @return string
 */
    public function get_hreflang_code($lang_code) {
        $languages = LANGFORGE_Core::instance()->get_active_languages();

        if (!isset($languages[$lang_code])) {
            return $lang_code;
        }

        // Defensive: legacy language fixtures may omit 'locale'; fall back to
        // the WordPress-canonical form (e.g. `en` → `en_US`).
        $locale = isset($languages[$lang_code]['locale'])
            ? $languages[$lang_code]['locale']
            : $lang_code;

        // If locale has country code (e.g., pt_BR, zh_CN), use full hreflang
        if (strpos($locale, '_') !== false) {
            $parts = explode('_', $locale);
            $language = strtolower($parts[0]);
            $country = strtoupper($parts[1]);

            // For common languages where country matters (pt-BR vs pt-PT, zh-CN vs zh-TW)
            $needs_country = ['zh', 'pt', 'en'];
            if (in_array($language, $needs_country)) {
                return $language . '-' . $country;
            }
        }

        // A language that carries its region in its own code (es_MX next to es, fr_CA next
        // to fr): "es-MX". The underscore is not a form hreflang takes, and the region keeps
        // the language apart from the one it is a variety of.
        if (preg_match('/^([a-z]{2,3})[_-]([a-z]{2})$/i', $lang_code, $m)) {
            return strtolower($m[1]) . '-' . strtoupper($m[2]);
        }

        return str_replace('_', '-', strtolower($lang_code));
    }

    /**
 * Filter sitemap queries to only include posts in their primary language
 * (prevent duplicate entries for translations)
 */
    public function filter_sitemap_query($args, $post_type) {
        $translatable = LANGFORGE_Core::get_translatable_post_types();

        if (!in_array($post_type, $translatable)) {
            return $args;
        }

        // Include all posts that have a language set - the hreflang links
        // will point to translations. Don't filter by language so all
        // language versions appear in the sitemap.
        return $args;
    }

    /**
 * Copy Yoast SEO meta fields when creating a translation.
 *
 * Not _yoast_wpseo_canonical: a canonical typed in for the source page is that page's
 * answer, and on the translation it would say the translation is a copy of the source.
 * The translation has its own URL, which is its canonical until someone types another.
 */
    public function copy_yoast($source_id, $new_id, $target_lang) {
        if (!defined('WPSEO_VERSION')) {
            return;
        }

        $meta_keys = [
            '_yoast_wpseo_title',
            '_yoast_wpseo_metadesc',
            '_yoast_wpseo_focuskw',
            '_yoast_wpseo_meta-robots-noindex',
            '_yoast_wpseo_meta-robots-nofollow',
            '_yoast_wpseo_opengraph-title',
            '_yoast_wpseo_opengraph-description',
            '_yoast_wpseo_opengraph-image',
            '_yoast_wpseo_twitter-title',
            '_yoast_wpseo_twitter-description',
            '_yoast_wpseo_twitter-image',
            '_yoast_wpseo_schema_article_type',
            '_yoast_wpseo_schema_page_type',
            '_yoast_wpseo_primary_category',
        ];

        foreach ($meta_keys as $key) {
            $val = get_post_meta($source_id, $key, true);
            if ($val !== '' && $val !== false) {
                update_post_meta($new_id, $key, wp_slash($val));
            }
        }
    }

    /**
 * Yoast SEO sitemap compatibility - add hreflang to entries
 */
    public function yoast_sitemap_entry($url, $type, $post) {
        if (!is_object($post) || !isset($post->ID)) {
            return $url;
        }

        $languages = LANGFORGE_Core::instance()->get_active_languages();
        if (count($languages) < 2) {
            return $url;
        }

        $pt = LANGFORGE_Post_Translation::instance();
        // Published only: a draft must not be announced to search engines.
        $translations = $pt->get_published_translations($post->ID);

        if (empty($translations)) {
            return $url;
        }

        // Yoast uses 'languages' key for hreflang
        if (!isset($url['languages'])) {
            $url['languages'] = [];
        }

        foreach ($languages as $code => $lang) {
            $trans_url = null;
            if (isset($translations[$code])) {
                $trans_url = $pt->get_own_language_permalink($translations[$code]);
            } elseif (get_post_meta($post->ID, '_langforge_language', true) === $code) {
                $trans_url = $pt->get_own_language_permalink($post->ID);
            }

            if ($trans_url) {
                $url['languages'][$this->get_hreflang_code($code)] = $trans_url;
            }
        }

        return $url;
    }
}
