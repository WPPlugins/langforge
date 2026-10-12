<?php
/**
 * Pure URL-path helpers for LangForge.
 *
 * No WordPress dependencies, so the directory-mode rewrite — which has
 * historically been bug-prone — can be unit-tested in isolation.
 * See tests/class-url-helper-test.php.
 *
 * @package LangForge
 */

if (!defined('ABSPATH')) {
    exit;
}

// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedClassFound -- LANGFORGE_ is the established plugin class prefix
class LANGFORGE_Url_Helper {

    /**
 * Directory-mode path rewrite: ensure exactly one /<code>/ language segment
 * sits right after the site's home subdirectory.
 *
 * Pure function of its inputs (no $this, no WP calls) so it is directly
 * testable. `$active_languages` is the keyed map from
 * LANGFORGE_Core::get_active_languages; only its keys matter here.
 *
 * @param string $path URL path, e.g. "/shop/about/".
 * @param string $home_prefix Home subdirectory, slash-trimmed, e.g. "shop" ("" for root installs).
 * @param array $active_languages Keyed language map (code => data).
 * @param string $code Target language code.
 * @param bool $is_default Whether $code is the site default language.
 * @return string Rewritten path with a leading slash.
 */
    public static function localize_dir_path($path, $home_prefix, array $active_languages, $code, $is_default) {
        $rel = ltrim($path, '/');

        // Strip the home subdirectory, but only on a path-segment boundary — a
        // bare strpos===0 would mangle top-level paths that merely share the
        // prefix string (home "/shop" + "/shopping-cart/" -> "ping-cart/").
        if ($home_prefix !== '' && ($rel === $home_prefix || strpos($rel, $home_prefix . '/') === 0)) {
            $rel = ltrim(substr($rel, strlen($home_prefix)), '/');
        }

        $segs = $rel === '' ? [] : explode('/', $rel);

        // Drop a language segment that is already present so we never stack two.
        if ($segs && isset($active_languages[$segs[0]])) {
            array_shift($segs);
        }
        if (!$is_default) {
            array_unshift($segs, $code);
        }

        $new_path = '/' . ($home_prefix !== '' ? $home_prefix . '/' : '') . implode('/', $segs);

        // Preserve a trailing slash (WP permalinks are trailing-slashed).
        if (substr($path, -1) === '/' && substr($new_path, -1) !== '/') {
            $new_path .= '/';
        }

        return $new_path;
    }

    /**
 * The language the ADDRESS of a request names, or '' when it names none.
 *
 * The one reading of an address that LANGFORGE_Core::detect_language (init 1) and
 * LANGFORGE_Core::detect_language_early (plugins_loaded) share: a language subdomain, a mapped
 * domain, a /<code>/ folder right after the home subdirectory, then ?lang=, in that order. Cookies,
 * browser preference and the site default are not addresses and are not looked at.
 *
 * Pure function of its inputs (no WP calls). The caller passes '' for $lang_param where ?lang= does
 * not count (wp-admin).
 *
 * @param array $active_languages Keyed language map (code => data).
 * @param string $url_format directory|parameter|subdomain|domain.
 * @param array $domain_map Language => host map (domain format).
 * @param string $host Request host, e.g. "es.example.com".
 * @param string $site_host Host of home_url.
 * @param string $path URL path, e.g. "/shop/es/about/".
 * @param string $home_prefix Home subdirectory, slash-trimmed ("" for root installs).
 * @param string $lang_param Sanitized ?lang= value ("" when absent or not to be used).
 * @return string Code of an active language, '' for none.
 */
    public static function language_named_by_request(array $active_languages, $url_format, array $domain_map, $host, $site_host, $path, $home_prefix, $lang_param) {
        $host = (string) $host;

        // Host-carried language: subdomain format (es.example.com).
        if ($url_format === 'subdomain' && $host !== $site_host && strpos($host, '.') !== false) {
            $subdomain = explode('.', $host)[0];
            if (isset($active_languages[$subdomain])) {
                return (string) $subdomain;
            }
        }

        // Host-carried language: domain-mapping format (en => en.site.com or en.other-domain.com).
        if ($url_format === 'domain') {
            foreach ($domain_map as $lang => $domain) {
                if ($host === $domain && isset($active_languages[$lang])) {
                    return (string) $lang;
                }
            }
        }

        // Path-carried language: /<code>/ right after the home subdirectory, cut on a path-segment
        // boundary (home "/blog" and a page "/blogen/" must not leave "en").
        $rel = ltrim((string) $path, '/');
        if ($home_prefix !== '' && ($rel === $home_prefix || strpos($rel, $home_prefix . '/') === 0)) {
            $rel = ltrim(substr($rel, strlen($home_prefix)), '/');
        }
        $first = $rel === '' ? '' : explode('/', $rel)[0];
        if ($first !== '' && isset($active_languages[$first])) {
            return $first;
        }

        // Query-carried language.
        if ($lang_param !== '' && isset($active_languages[$lang_param])) {
            return (string) $lang_param;
        }

        return '';
    }

    /**
 * Whether an address (or the path given to site_url) is the login screen of the site: its path ends in
 * wp-login.php, as a whole file name.
 *
 * Only what comes before the query and the fragment counts. An address with a host (absolute or
 * protocol-relative) is the login screen of THIS site only when the host is $site_host: a redirect to
 * another host, to "example.com.evil.net" or to "example.com@evil.net" is none. The port is not compared.
 *
 * Pure function of its inputs (no WP calls).
 *
 * @param mixed $location Address, or path relative to the site ("wp-login.php?action=register").
 * @param string $site_host Host of the site, without port ("" when not known: no address with a host matches).
 * @return bool
 */
    public static function is_login_address($location, $site_host = '') {
        if (!is_string($location) || $location === '') {
            return false;
        }
        $head = preg_split('/[?#]/', $location, 2)[0];
        $path = $head;
        if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:)?//([^/]*)(.*)$#is', $head, $parts)) {
            $authority = $parts[1];
            $path = $parts[2];
            // A user name in front of the host stays in $host and never equals the host of the site.
            $host = strtolower((string) preg_replace('/:\d*$/', '', $authority));
            if ((string) $site_host === '' || $host !== strtolower((string) $site_host)) {
                return false;
            }
        } elseif (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $head)) {
            return false; // mailto:, javascript:, and the like
        }
        return preg_match('#(?:^|/)wp-login\.php$#', $path) === 1;
    }

    /**
 * The address with ?lang=<code> added at the end of its query (before the fragment), every other byte
 * as it was. An address that already has a lang argument is returned as it is.
 *
 * Not add_query_arg: that re-encodes what is already in the query, and the address of the link to
 * reset a password is written into an email, where its bytes matter.
 *
 * Pure function of its inputs (no WP calls).
 *
 * @param string $url Address or relative address.
 * @param string $code Language code ("" leaves the address alone).
 * @return string
 */
    public static function with_language_arg($url, $code) {
        $url = (string) $url;
        $code = (string) $code;
        if ($url === '' || $code === '') {
            return $url;
        }
        $fragment = '';
        $hash = strpos($url, '#');
        if ($hash !== false) {
            $fragment = substr($url, $hash);
            $url = substr($url, 0, $hash);
        }
        $mark = strpos($url, '?');
        $query = $mark === false ? '' : substr($url, $mark + 1);
        if ($query !== '' && preg_match('/(?:^|&)lang=/', $query)) {
            return $url . $fragment;
        }
        if ($mark === false) {
            $glue = '?';
        } elseif ($query === '' || substr($url, -1) === '&') {
            $glue = '';
        } else {
            $glue = '&';
        }
        return $url . $glue . 'lang=' . rawurlencode($code) . $fragment;
    }

    /**
 * Whether the request itself names a language — a /<code>/ path prefix,
 * a ?lang= query, a language subdomain / mapped domain, or the
 * lf_language switch cookie.
 *
 * LANGFORGE_Core::detect_language resolves signal-less frontend URLs to
 * the site default, so "a current language is set" is NOT evidence that
 * the visitor asked for one. The 404→language-home fallback gates on this
 * predicate instead: without it, every dead bare URL 302-bounced to the
 * homepage (a soft-404) and the theme's 404 page never rendered.
 *
 * Pure function of its inputs (no WP calls) so every request shape is
 * unit-testable. See tests/class-request-language-signal-test.php.
 *
 * @param array $active_languages Keyed language map (code => data).
 * @param string $url_format directory|parameter|subdomain|domain.
 * @param array $domain_map Language => host map (domain format).
 * @param string $host Request host, e.g. "es.example.com".
 * @param string $site_host Host of home_url.
 * @param string $path URL path, e.g. "/shop/es/about/".
 * @param string $home_prefix Home subdirectory, slash-trimmed ("" for root installs).
 * @param string $lang_param Sanitized ?lang= value ("" when absent).
 * @param string $cookie_lang Sanitized lf_language cookie ("" when absent).
 * @return bool
 */
    public static function request_names_language(array $active_languages, $url_format, array $domain_map, $host, $site_host, $path, $home_prefix, $lang_param, $cookie_lang) {
        // Host-carried language: subdomain format (es.example.com).
        if ($url_format === 'subdomain' && $host !== '' && $host !== $site_host && strpos($host, '.') !== false) {
            $subdomain = explode('.', $host)[0];
            if (isset($active_languages[$subdomain])) {
                return true;
            }
        }

        // Host-carried language: domain-mapping format.
        if ($url_format === 'domain' && $host !== '') {
            foreach ($domain_map as $lang => $domain) {
                if ($host === $domain && isset($active_languages[$lang])) {
                    return true;
                }
            }
        }

        // Path-carried language: /<code>/ right after the home subdirectory.
        // Same boundary-aware strip as localize_dir_path — a bare
        // strpos===0 strip would manufacture a language segment out of a
        // top-level path that merely shares the prefix string.
        $rel = ltrim((string) $path, '/');
        if ($home_prefix !== '' && ($rel === $home_prefix || strpos($rel, $home_prefix . '/') === 0)) {
            $rel = ltrim(substr($rel, strlen($home_prefix)), '/');
        }
        $first = $rel === '' ? '' : explode('/', $rel)[0];
        if ($first !== '' && isset($active_languages[$first])) {
            return true;
        }

        // Query-carried (?lang=) and cookie-carried (lf_language) language.
        if ($lang_param !== '' && isset($active_languages[$lang_param])) {
            return true;
        }
        if ($cookie_lang !== '' && isset($active_languages[$cookie_lang])) {
            return true;
        }

        return false;
    }
}
