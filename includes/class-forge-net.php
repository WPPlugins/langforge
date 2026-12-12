<?php
/**
 * SSRF-safe wp_remote_* wrapper for any caller that fetches a URL
 * derived from user input (webhooks, oEmbed-style probes, link checkers,
 * etc.). Built as a shared helper so each plugin doesn't re-roll the
 * gate and forget the cloud-metadata IPs.
 *
 * NOT for calls to fixed, trusted endpoints — a DNS round trip there adds
 * latency and protects nothing. In particular the Avakode API is never
 * fetched through this class: its address is Forge_Net::api_base, and the
 * checks below are for addresses that are not ours.
 *
 * What it blocks:
 * - non-http(s) schemes (file://, gopher://, ftp://, …)
 * - obvious loopback hostnames (localhost, 127.0.0.1, ::1, 0.0.0.0)
 * - hostnames that fail DNS resolution
 * - a hostname with ANY non-public address, IPv4 or IPv6 (RFC 1918,
 * loopback, link-local, CGNAT, documentation and benchmarking blocks,
 * multicast, cloud metadata 169.254.169.254, and IPv4 hidden inside IPv6:
 * ::ffff:a.b.c.d, NAT64, 6to4)
 * The refusal is one error, 'forge_net_ssrf' with one text; its data says
 * which of these it was (['reason' => …], see safe_remote_get).
 *
 * The name is resolved ONCE. safe_remote_* then connects to exactly the
 * addresses that were checked: CURLOPT_RESOLVE, set through the http_api_curl
 * action for this one request and taken off again in a finally. A second
 * lookup by the HTTP layer would be the DNS-rebinding window (a name that
 * answers "public" for the check and "private" for the connection)
 * (BUG-SUITE-NET-01). Redirects are off (`redirection => 0`): the pin covers
 * one host, and a hop would be looked up unchecked. A caller that needs them
 * asks safe_remote_get/head for them (`forge_net_follow_redirects`, below):
 * the hops are walked here, one request each, and every Location goes through
 * the same check and the same pin as the first address.
 *
 * Where the address cannot be pinned (the HTTP transport is not cURL, or a
 * proxy would do the lookup) a request to a NAME is refused with a WP_Error
 * rather than sent blind. The same holds when cURL does not take the pin on
 * its handle: the transfer is stopped before it connects and the answer is
 * the same WP_Error. An IP written in the URL needs no lookup and no pin.
 * is_safe_url answers the question about the address only and leaves the
 * lookup window open: a caller that goes on to send the request itself
 * should send it with safe_remote_* instead.
 *
 * Independent security review 2026-05-26 (HIGH-Sec #5): SSRF surface in
 * plugins via wp_remote_* with user-controlled URL. Fillin Forge's webhook
 * sender (`FORMFORGE_Webhooks::resolve_safe_target`) is the pattern this
 * follows.
 *
 * This file is a SHARED file (copy-on-edit), byte-identical in the eight
 * Free plugins: lang (the canonical copy), rank, form, field, guard, flow,
 * velocity and draft. Edit it in lang-forge and copy it into the other
 * seven; forge-check-shared (forge-meta) reports a copy that differs.
 */

defined('ABSPATH') || exit;

if (!class_exists('Forge_Net')) {

class Forge_Net {

    /** The most hops safe_remote_get/head follow for a caller that asked for redirects. */
    const MAX_REDIRECTS = 5;

    public static function api_base($default = null) {
        if (defined('FORGE_API_URL') && FORGE_API_URL) {
            return rtrim((string) FORGE_API_URL, '/');
        }
        return is_string($default) ? rtrim($default, '/') : '';
    }

    /**
 * Verify a URL is safe to fetch from the server side. Rejects:
 * non-http(s) schemes, loopback, RFC1918, link-local, reserved; for a
 * name, one non-public address among all its addresses is enough.
 *
 * This answers about the address. It does not tie the request to it:
 * for that, send the request with safe_remote_get/post/head.
 *
 * @param string $url
 * @return bool
 */
    public static function is_safe_url($url) {
        return is_array(static::resolve_safe_target($url));
    }

    /**
 * Safe wrapper around wp_remote_get. Returns WP_Error 'forge_net_ssrf'
 * if the URL fails the safety gate, 'forge_net_unpinnable' if the
 * checked address cannot be tied to the connection.
 *
 * The data of a 'forge_net_ssrf' error says why: get_error_data is
 * ['reason' => …], one of
 * 'invalid_url' not an http(s) URL with a host;
 * 'blocked_host' a name or address refused as such (localhost,
 * 127.0.0.1, ::1, 0.0.0.0, metadata.google.internal);
 * 'private' a non-public address: the one written in the URL, or
 * one of the name's addresses;
 * 'nxdomain' the resolver answered and the name has no address
 * (no such name);
 * 'dns_unavailable' the resolver did not answer: nothing is known about
 * the name, a later attempt may get through.
 * The code and the text of the error are the same for all five: a caller
 * that only refuses reads the code, a caller that has to say why (Rank's
 * link check: a dead link is not a private one) reads the reason. The
 * same holds for safe_remote_post and safe_remote_head, and for a refused
 * redirect hop.
 *
 * Redirects are not followed unless the caller says so:
 * `forge_net_follow_redirects => true` (up to MAX_REDIRECTS hops) or a
 * number of hops. Each Location is checked and pinned like the first
 * address; a hop from https to http is refused ('forge_net_redirect'), and
 * so is a chain that is still going after the last hop. A header that
 * carries a credential (Authorization, Proxy-Authorization, Cookie) and the
 * `cookies` argument are not sent to another origin: another host, another
 * port of the same host, or the other scheme.
 */
    public static function safe_remote_get($url, $args = []) {
        return static::send($url, $args, function ($url, $args) { return wp_remote_get($url, $args); }, __('Refused to fetch a non-public URL.', 'langforge'), true);
    }

    /**
 * Safe wrapper around wp_remote_post. Never follows a redirect: the body
 * has been sent once, and sending it again to wherever the answer points
 * is not the caller's decision to leave to a header.
 */
    public static function safe_remote_post($url, $args = []) {
        return static::send($url, $args, function ($url, $args) { return wp_remote_post($url, $args); }, __('Refused to POST to a non-public URL.', 'langforge'));
    }

    /**
 * Safe wrapper around wp_remote_head. Redirects as in safe_remote_get.
 */
    public static function safe_remote_head($url, $args = []) {
        return static::send($url, $args, function ($url, $args) { return wp_remote_head($url, $args); }, __('Refused to HEAD a non-public URL.', 'langforge'), true);
    }

    /**
 * The one path of the three wrappers: check, pin, send, unpin; and, when the caller asked for it, the same again
 * for every redirect.
 *
 * @param string $url
 * @param array $args
 * @param callable $sender function ($url, $args) calling wp_remote_get | wp_remote_post | wp_remote_head (written out in the wrappers, so the call sites stay visible to the external-requests disclosure test)
 * @param string $refusal Text of the 'forge_net_ssrf' error.
 * @param bool $may_follow The wrapper can follow redirects (GET and HEAD); the caller still has to ask.
 * @return array|WP_Error
 */
    protected static function send($url, $args, $sender, $refusal, $may_follow = false) {
        $args = is_array($args) ? $args : [];
        $left = $may_follow ? static::redirect_budget($args) : 0;
        unset($args['forge_net_follow_redirects']);

        // The gate judges the URL we were given; WordPress would otherwise
        // follow up to five hops past it, so the caller sees the 3xx instead
        // (or, when asked, the hops are walked below, each one checked).
        $args['redirection'] = 0;

        $response = static::send_once($url, $args, $sender, $refusal);
        if ($left < 1) return $response;

        $first_origin = static::origin_of($url);
        while (!is_wp_error($response)) {
            $next = static::redirect_target($response, $url);
            if ($next === null) return $response;

            if (static::scheme_of($url) === 'https' && static::scheme_of($next) === 'http') {
                return new WP_Error('forge_net_redirect', __('Refused to follow a redirect from a secure address to an insecure one.', 'langforge'));
            }
            if ($left < 1) {
                return new WP_Error('forge_net_redirect', __('Stopped after too many redirects.', 'langforge'));
            }
            $left--;

            // A credential stays with the origin it was given for: scheme, host and port. Another port of the same
            // name may be another server, and http and https of it are two origins too. Once dropped, it stays
            // dropped for the rest of the chain.
            if (static::origin_of($next) !== $first_origin) {
                $args['headers'] = static::without_credentials(isset($args['headers']) ? $args['headers'] : []);
                unset($args['cookies']);
            }
            $url      = $next;
            $response = static::send_once($url, $args, $sender, $refusal);
        }
        return $response;
    }

    /** One request: check the address, pin it, send, take the pin off. */
    protected static function send_once($url, $args, $sender, $refusal) {
        $target = static::resolve_safe_target($url);
        if (!is_array($target)) {
            return new WP_Error('forge_net_ssrf', $refusal, ['reason' => (string) $target]);
        }
        if ($target['pin'] && !static::can_pin_connection($url)) {
            return new WP_Error('forge_net_unpinnable', __('This request was not sent because this site cannot check the web address safely. That needs the PHP cURL extension and no proxy server.', 'langforge'));
        }

        $pin = null;
        $refused = null;
        if ($target['pin']) {
            $entry = static::resolve_entry($target['host'], $target['port'], $target['addresses']);
            $host  = $target['host'];
            $port  = $target['port'];
            $refused = new \ArrayObject(['pin' => false]);
            $pin = static function ($handle, $request_args = null, $request_url = null) use ($host, $port, $entry, $refused) {
                // Another request made meanwhile keeps its own lookup. Compared by host and port, not by
                // the whole string: WordPress may hand the hook the URL in a normalised form.
                $to = is_string($request_url) ? wp_parse_url($request_url) : null;
                if (!is_array($to) || strtolower(trim((string) ($to['host'] ?? ''), '[]')) !== $host) return;
                $to_port = (int) ($to['port'] ?? (strtolower((string) ($to['scheme'] ?? '')) === 'https' ? 443 : 80));
                if ($to_port !== $port) return;
                if (static::apply_pin($handle, [$entry]) === false) {
                    // cURL did not take the checked address, so it would look the name up again on its own: the
                    // request is stopped before it connects, and send_once answers with an error.
                    $refused['pin'] = true;
                    static::stop_transfer($handle);
                }
            };
            add_action('http_api_curl', $pin, 10, 3);
        }

        try {
            $response = $sender($url, $args);
        } finally {
            if ($pin !== null) remove_action('http_api_curl', $pin, 10);
        }
        if ($refused !== null && $refused['pin']) {
            // The same refusal as a site that cannot pin at all: to the caller and the person reading it, it is one case.
            return new WP_Error('forge_net_unpinnable', __('This request was not sent because this site cannot check the web address safely. That needs the PHP cURL extension and no proxy server.', 'langforge'));
        }
        return $response;
    }

    /** How many hops the caller allows: `forge_net_follow_redirects` true = MAX_REDIRECTS, a number = that many (at most MAX_REDIRECTS), anything else = none. */
    protected static function redirect_budget(array $args) {
        $ask = isset($args['forge_net_follow_redirects']) ? $args['forge_net_follow_redirects'] : false;
        if ($ask === true) return self::MAX_REDIRECTS;
        if (is_int($ask) && $ask > 0) return min($ask, self::MAX_REDIRECTS);
        return 0;
    }

    /**
 * Where a redirect answer points, as an absolute URL; null when the answer is not a redirect (or has no
 * Location). Not judged here: the address goes through send_once like any other.
 */
    protected static function redirect_target($response, $from) {
        if (!in_array((int) wp_remote_retrieve_response_code($response), [301, 302, 303, 307, 308], true)) return null;
        $location = wp_remote_retrieve_header($response, 'location');
        if (is_array($location)) $location = reset($location);
        $location = is_string($location) ? trim(preg_replace('/[\x00-\x1f\x7f]/', '', $location)) : '';
        if ($location === '') return null;

        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location)) return $location; // absolute, in any scheme: the check refuses the wrong ones

        $base = wp_parse_url($from);
        if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) return null;
        $scheme = strtolower($base['scheme']);
        $origin = $scheme . '://' . (strpos($base['host'], ':') !== false ? '[' . trim($base['host'], '[]') . ']' : $base['host']) . (isset($base['port']) ? ':' . (int) $base['port'] : '');
        if (strpos($location, '//') === 0) return $scheme . ':' . $location;
        if ($location[0] === '/') return $origin . $location;
        $path = isset($base['path']) ? (string) $base['path'] : '/';
        if ($location[0] === '?') return $origin . $path . $location;
        return $origin . substr($path, 0, (int) strrpos($path, '/') + 1) . $location;
    }

    protected static function scheme_of($url) {
        return strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
    }

    /**
 * "scheme://host:port" of the URL, with the port of the scheme (80, 443) when the URL has none, as the pin in
 * send_once compares a request with the checked address.
 */
    protected static function origin_of($url) {
        $parts  = wp_parse_url($url);
        $parts  = is_array($parts) ? $parts : [];
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        $port   = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        return $scheme . '://' . $host . ':' . $port;
    }

    /**
 * The headers without the ones that carry a credential, for a request to another host: Authorization,
 * Proxy-Authorization, Cookie and every X-Forge-* header (the credits token, the site's keys).
 */
    protected static function without_credentials($headers) {
        if (!is_array($headers)) return [];
        foreach (array_keys($headers) as $name) {
            $lower = strtolower(trim((string) $name));
            if (in_array($lower, ['authorization', 'proxy-authorization', 'cookie'], true) || strpos($lower, 'x-forge-') === 0) unset($headers[$name]);
        }
        return $headers;
    }

    public static function api_remote_post($url, $args = []) {
        $args = is_array($args) ? $args : [];
        $args['redirection'] = 0;
        return wp_remote_post($url, $args);
    }

    public static function api_remote_get($url, $args = []) {
        $args = is_array($args) ? $args : [];
        $args['redirection'] = 0;
        return wp_remote_get($url, $args);
    }

    /**
 * Checks the address and resolves it, once.
 *
 * @return array{host:string,port:int,addresses:string,pin:bool}|string the target, or why it is refused:
 * 'invalid_url', 'blocked_host', 'private', 'nxdomain' or 'dns_unavailable' (see safe_remote_get).
 * pin is false for an IP written in the URL: nothing is looked up, so nothing to pin.
 */
    protected static function resolve_safe_target($url) {
        if (!is_string($url) || $url === '') return 'invalid_url';
        if (!filter_var($url, FILTER_VALIDATE_URL)) return 'invalid_url';

        $parsed = wp_parse_url($url);
        if (!is_array($parsed)) return 'invalid_url';

        $scheme = strtolower($parsed['scheme'] ?? '');
        $host   = strtolower(trim((string) ($parsed['host'] ?? ''), '[]'));
        if (!in_array($scheme, ['http', 'https'], true)) return 'invalid_url';
        if ($host === '') return 'invalid_url';

        $blocked_hosts = ['localhost', '127.0.0.1', '::1', '0.0.0.0', 'metadata.google.internal'];
        if (in_array($host, $blocked_hosts, true)) return 'blocked_host';
        $port = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));

        // An IP written in the URL is validated directly. A name is resolved
        // once, and if resolution fails we refuse rather than guess.
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (!static::is_public_address($host)) return 'private';
            return ['host' => $host, 'port' => $port, 'addresses' => [$host], 'pin' => false];
        }

        $found = static::resolve_host($host);
        if ($found === false) return 'dns_unavailable';
        $addresses = array_values(array_unique(array_map('strval', (array) $found)));
        if (!$addresses) return 'nxdomain';
        foreach ($addresses as $address) {
            if (!static::is_public_address($address)) return 'private'; // one private address spoils the name
        }

        return ['host' => $host, 'port' => $port, 'addresses' => $addresses, 'pin' => true];
    }

    /**
 * Every IPv4 and IPv6 address of the name, as strings: an empty list when
 * the resolver answered that the name has none (no such name), false when
 * the lookup got no answer, so nothing is known about the name.
 *
 * The DNS is asked first (dns_get_record: A and AAAA). Where it gives no
 * address, the system resolver is asked (gethostbynamel: the hosts file,
 * and a name dns_get_record could not ask about). Only dns_get_record
 * tells "no such name" (an empty list) from "no answer" (false);
 * gethostbyname* answer the same on both.
 *
 * @return string|false
 */
    protected static function resolve_host($host) {
        $addresses = [];
        $records = static::dns_records($host);
        foreach ((array) $records as $record) {
            if (!empty($record['ip'])) $addresses[] = $record['ip'];
            if (!empty($record['ipv6'])) $addresses[] = $record['ipv6'];
        }
        if ($addresses) return $addresses;

        $v4 = static::system_ipv4($host);
        if (is_array($v4) && $v4) return $v4;

        return is_array($records) ? [] : false;
    }

    /** dns_get_record for A and AAAA: a list of records (empty: no such name), false when the lookup got no answer. */
    protected static function dns_records($host) {
        if (!function_exists('dns_get_record')) return false;
        return @dns_get_record($host, DNS_A | DNS_AAAA); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failed lookup is an answer here (false), not something to print
    }

    /** gethostbynamel: the IPv4 addresses the system resolver finds, false when it finds none. */
    protected static function system_ipv4($host) {
        return gethostbynamel($host);
    }

    /** "host:port:ip1,[ip6]" as CURLOPT_RESOLVE wants it. */
    protected static function resolve_entry($host, $port, array $addresses) {
        $list = [];
        foreach ($addresses as $address) {
            $list[] = strpos($address, ':') !== false ? '[' . $address . ']' : $address;
        }
        return $host . ':' . (int) $port . ':' . implode(',', $list);
    }

    /**
 * Pins the cURL handle to the checked address.
 *
 * @return bool false when cURL did not take it: then the request must not go out (see send_once).
 */
    protected static function apply_pin($handle, array $entries) {
        try {
            return curl_setopt($handle, CURLOPT_RESOLVE, $entries) === true; // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- pins the connection to the address already checked (DNS-rebinding guard); the WP HTTP API has no option for it, so this runs on the http_api_curl handle
        } catch (\Throwable $e) {
            return false; // not a cURL handle, or an option this cURL refuses: nothing is pinned
        }
    }

    /**
 * Makes cURL refuse the transfer before it connects: no protocol is allowed, and the address is one in a
 * scheme cURL does not speak. Either one stops it; both are set, each on its own, in case one is not taken.
 */
    protected static function stop_transfer($handle) {
        if (defined('CURLOPT_PROTOCOLS')) {
            try {
                curl_setopt($handle, CURLOPT_PROTOCOLS, 0); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- stops a request whose address could not be pinned (DNS-rebinding guard), on the http_api_curl handle
            } catch (\Throwable $e) {
                // The address below stops it as well.
            }
        }
        try {
            curl_setopt($handle, CURLOPT_URL, 'forge-unpinned://request.invalid/'); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- stops a request whose address could not be pinned (DNS-rebinding guard), on the http_api_curl handle
        } catch (\Throwable $e) {
            // Nothing more can be set on this handle; send_once still answers with an error.
        }
    }

    /**
 * Can the HTTP API be made to connect to the checked address? Only the cURL
 * transport takes CURLOPT_RESOLVE (through the http_api_curl action), and not
 * when a proxy is the one that looks the name up.
 *
 * Asks the transport class itself, \WpOrg\Requests\Transport\Curl::test
 * (public). Requests::get_transport_class is protected since WordPress 6.2
 * and must not be called from here.
 */
    protected static function can_pin_connection($url) {
        if (!extension_loaded('curl') || !defined('CURLOPT_RESOLVE')) return false;

        $transport = class_exists('\\WpOrg\\Requests\\Transport\\Curl')
            ? '\\WpOrg\\Requests\\Transport\\Curl'
            : (class_exists('\\Requests_Transport_cURL') ? '\\Requests_Transport_cURL' : '');
        if ($transport === '') return false;
        $https = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME)) === 'https';
        if ($transport::test(['ssl' => $https]) !== true) return false;

        return !static::proxy_in_the_way($url);
    }

    /**
 * Would the request to this URL go through a proxy: the one WordPress is configured with (WP_PROXY_HOST and
 * friends), or one that cURL takes from the environment (https_proxy, http_proxy, all_proxy, in either case)?
 * A proxy looks the name up itself, so in both cases the address cannot be pinned.
 */
    protected static function proxy_in_the_way($url) {
        if (class_exists('WP_HTTP_Proxy')) {
            $proxy = new \WP_HTTP_Proxy();
            if ($proxy->is_enabled() && $proxy->send_through_proxy($url)) return true;
        }
        return static::environment_proxy_in_the_way($url);
    }

    /**
 * A proxy variable cURL reads is set and the URL's host is not on the no_proxy list. Any of the six counts,
 * whatever the URL's scheme: where cURL would pick another variable for the scheme, the answer is a refusal,
 * not an unpinned request. no_proxy is read as cURL reads it: comma-separated names, `*` for every host, a
 * name matching the host itself or any host under it; address ranges (CIDR) are not understood, so a host
 * covered only by a range counts as proxied. A port in an entry ("name:443") is not read, as cURL does not
 * read it: the entry matches nothing and the host counts as proxied
 * (https://curl.se/libcurl/c/CURLOPT_NOPROXY.html, lib/noproxy.c).
 */
    protected static function environment_proxy_in_the_way($url) {
        $proxied = false;
        foreach (['https_proxy', 'HTTPS_PROXY', 'http_proxy', 'HTTP_PROXY', 'all_proxy', 'ALL_PROXY'] as $variable) {
            $value = getenv($variable);
            if (is_string($value) && trim($value) !== '') {
                $proxied = true;
                break;
            }
        }
        if (!$proxied) return false;

        $host = strtolower(trim((string) wp_parse_url($url, PHP_URL_HOST), '[]'));
        foreach (['no_proxy', 'NO_PROXY'] as $variable) {
            $list = getenv($variable);
            if (!is_string($list) || $list === '') continue;
            foreach (explode(',', $list) as $entry) {
                $entry = strtolower(trim($entry));
                if ($entry === '*') return false;
                // An entry is compared with the host name as it stands: cURL reads no port out of it, so "name:443"
                // equals no host name and does not switch the proxy off (lib/noproxy.c).
                $entry = ltrim($entry, '*.');
                if ($entry === '' || $host === '') continue;
                if ($host === $entry || substr($host, -(strlen($entry) + 1)) === '.' . $entry) return false;
            }
        }
        return true;
    }

    /** Public, routable and not special-purpose: IPv4 and IPv6, with IPv4 hidden inside IPv6 unwrapped. */
    protected static function is_public_address($ip) {
        $ip = (string) $ip;
        if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
        $bin = @inet_pton($ip);
        if ($bin === false) return false;

        if (strlen($bin) === 4) {
            return static::is_public_ipv4(unpack('N', $bin)[1]);
        }

        $b = array_values(unpack('C16', $bin));
        $first_96_zero = array_sum(array_slice($b, 0, 12)) === 0;
        $embedded = ($b[12] << 24) | ($b[13] << 16) | ($b[14] << 8) | $b[15];
        if ($first_96_zero) {
            // :: , ::1 and the old IPv4-compatible ::a.b.c.d
            return false;
        }
        // ::ffff:a.b.c.d (IPv4-mapped)
        if (array_sum(array_slice($b, 0, 10)) === 0 && $b[10] === 0xff && $b[11] === 0xff) {
            return static::is_public_ipv4($embedded);
        }
        // 64:ff9b::/96 (NAT64) carries an IPv4 in the last 32 bits
        if ($b[0] === 0x00 && $b[1] === 0x64 && $b[2] === 0xff && $b[3] === 0x9b && array_sum(array_slice($b, 4, 8)) === 0) {
            return static::is_public_ipv4($embedded);
        }
        // 2002::/16 (6to4) carries an IPv4 in bits 16-48
        if ($b[0] === 0x20 && $b[1] === 0x02) {
            return static::is_public_ipv4(($b[2] << 24) | ($b[3] << 16) | ($b[4] << 8) | $b[5]);
        }
        // Only global unicast 2000::/3 is public; the special blocks inside it are not.
        if (($b[0] & 0xe0) !== 0x20) return false;
        if ($b[0] === 0x20 && $b[1] === 0x01) {
            if ($b[2] === 0x00 && $b[3] === 0x00) return false;                  // 2001::/32 Teredo
            if ($b[2] === 0x0d && $b[3] === 0xb8) return false;                  // 2001:db8::/32 documentation
            if ($b[2] === 0x00 && $b[3] === 0x02 && $b[4] === 0x00 && $b[5] === 0x00) return false; // 2001:2::/48 benchmarking
            if ($b[2] === 0x00 && ($b[3] & 0xf0) === 0x10) return false;         // 2001:10::/28 ORCHID
            if ($b[2] === 0x00 && ($b[3] & 0xf0) === 0x20) return false;         // 2001:20::/28 ORCHIDv2
        }
        if ($b[0] === 0x3f && $b[1] === 0xff && ($b[2] & 0xf0) === 0x00) return false; // 3fff::/20 documentation
        return true;
    }

    protected static function is_public_ipv4($n) {
        $n = (int) $n & 0xFFFFFFFF;
        $blocked = [
            ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8], ['169.254.0.0', 16],
            ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24], ['192.88.99.0', 24], ['192.168.0.0', 16],
            ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24], ['224.0.0.0', 4], ['240.0.0.0', 4],
        ];
        foreach ($blocked as [$base, $bits]) {
            $mask = $bits === 0 ? 0 : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
            if (($n & $mask) === (ip2long($base) & $mask)) return false;
        }
        return true;
    }
}

} // class_exists guard
