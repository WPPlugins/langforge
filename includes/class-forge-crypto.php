<?php
if (!defined('ABSPATH')) exit;

/**
 * Authenticated encryption for secrets stored in the WP options table — the
 * per-site token (`site_token`). The key is derived from wp_salt,
 * which lives in wp-config.php, NOT in the database, so a DB-only compromise
 * (SQL injection, a leaked DB backup) can't read the tokens.
 *
 * Format: "ffc1:" . base64( iv(12) | tag(16) | ciphertext ) — AES-256-GCM.
 * decrypt returns any value WITHOUT the "ffc1:" prefix unchanged, so legacy
 * plaintext keeps working and gets re-encrypted on the next write (migration).
 *
 * Shared class — an identical copy ships in each Forge plugin. The key derives
 * from the site's wp_salt, so a token written by one plugin decrypts in
 * another (bundle installs share tokens across plugins).
 */
if (!class_exists('Forge_Crypto')) {
class Forge_Crypto {
    const PREFIX = 'ffc1:';
    const CIPHER = 'aes-256-gcm';

    /** 32-byte key from the install's auth salt (wp-config, not the DB). */
    private static function key() {
        return hash('sha256', 'forge-crypto|v1|' . wp_salt('auth'), true);
    }

    /**
 * Encrypt a secret for at-rest storage. Empty input stays empty. Without the OpenSSL extension nothing is stored
 * in the clear: the result is '' (the secret is not kept) and the administrator is told why (problem).
 */
    public static function encrypt($plaintext) {
        $plaintext = (string) $plaintext;
        if ($plaintext === '') return '';
        if (!static::openssl_ready()) {
            static::remember('no_openssl');
            return '';
        }
        $iv  = random_bytes(12);
        $tag = '';
        $ct  = openssl_encrypt($plaintext, self::CIPHER, self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            static::remember('no_openssl');
            return '';
        }
        // A secret that was kept again settles the 'no_openssl' problem only: 'reconnect' stays until the connection
        // itself is stored again (clear_problem).
        if (function_exists('get_option') && (string) get_option('forge_crypto_problem', '') === 'no_openssl') {
            static::remember('');
        }
        return self::PREFIX . base64_encode($iv . $tag . $ct);
    }

    /**
 * Decrypt a value produced by encrypt. Values without the "ffc1:" prefix
 * are returned as-is (legacy plaintext / empty). A tampered or undecodable
 * ciphertext returns '' so a corrupt token is never used.
 */
    public static function decrypt($stored) {
        $stored = (string) $stored;
        $plen = strlen(self::PREFIX);
        if ($stored === '' || strncmp($stored, self::PREFIX, $plen) !== 0) {
            return $stored; // legacy plaintext or empty — passthrough
        }
        if (!static::openssl_ready()) {
            static::remember('no_openssl');
            return '';
        }
        $raw = base64_decode(substr($stored, $plen), true);
        $pt  = false;
        if ($raw !== false && strlen($raw) >= 28) {
            $pt = openssl_decrypt(substr($raw, 28), self::CIPHER, self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        }
        if ($pt === false) {
            // The salts changed (a migration, a security plugin) or the value was tampered with: the site is no
            // longer connected, and the administrator is told to reconnect it instead of seeing it quietly logged out.
            static::remember('reconnect');
            return '';
        }
        return $pt;
    }

    /** Whether this PHP can encrypt (the OpenSSL extension). A seam for the tests. */
    protected static function openssl_ready() {
        return function_exists('openssl_encrypt') && function_exists('openssl_decrypt');
    }

    /**
 * Records the last problem ('' clears it): 'no_openssl' or 'reconnect'. Kept in an option so the notice reaches
 * the next admin page (the failure is often in an AJAX request).
 */
    protected static function remember($code) {
        if (!function_exists('get_option') || !function_exists('update_option')) return;
        if ((string) get_option('forge_crypto_problem', '') !== $code) {
            update_option('forge_crypto_problem', $code, false);
        }
    }

    /**
 * The site's connection was stored again (or removed): whatever was remembered about the old one is over.
 * Called by Forge_Wporg_Disabled_Connect::save_license after the new site token was kept, and when the licence is removed.
 */
    public static function clear_problem() {
        static::remember('');
    }

    /** The notice for the administrator ('' when there is no problem). */
    public static function problem() {
        $code = function_exists('get_option') ? (string) get_option('forge_crypto_problem', '') : '';
        if ($code === 'no_openssl') {
            return __('Forge could not store a connection key securely: this server\'s PHP has no OpenSSL extension. Ask your host to enable OpenSSL, then connect the site again.', 'langforge');
        }
        if ($code === 'reconnect') {
            return __('Reconnect this site: a stored Forge connection key can no longer be read (the site\'s security keys in wp-config.php may have changed).', 'langforge');
        }
        return '';
    }

    /** admin_notices: the problem, for administrators. */
    public static function admin_notice() {
        if (!function_exists('current_user_can') || !current_user_can('manage_options')) return;
        $message = static::problem();
        if ($message === '') return;
        echo '<div class="notice notice-error"><p>' . esc_html($message) . '</p></div>';
    }
}
}
