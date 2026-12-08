<?php
/**
 * The loader of Forge_AI_Retry: of every copy the Forge plugins on a site carry, the newest serves them all.
 *
 * Shared file, kept beside class-forge-ai-retry.php and identical in every product that carries the class. Several
 * plugins carry that class under one name, and PHP defines a class once: whichever copy is read first serves every
 * plugin. The plugins are released and updated one at a time, so an old copy read first would hand a newer caller a
 * method it lacks — a fatal error on the customer's site. So no plugin reads the class itself. Each includes this
 * file while it loads; the file offers the copy beside it with its version, and the class is read by an autoloader
 * on first use, when every active plugin has made its offer. The newest copy wins; of equal versions, the first
 * offered. (Action Scheduler picks its newest copy the same way.)
 *
 * Rules:
 * - forge_ai_retry_offer is declared by the first plugin that loads this file and then serves every other copy
 * of it, old or new: its body never changes. Only the figure in the last line does.
 * - The figure is Forge_AI_Retry::VERSION of the class beside it (bin/forge-check-shared compares the two in every
 * copy). A change to the class raises both.
 * - Use the class from plugins_loaded on, never while the plugins are still being included: read early, the copy
 * chosen so far serves the whole request even when a newer one is offered later. That newer offer is reported
 * once with _doing_it_wrong, naming both files and both versions; nothing stops. The notice is not translated:
 * it is raised while plugins load, before a text domain may be loaded, and it is for the site's developer.
 */
if (!defined('ABSPATH')) exit;

if (!function_exists('forge_ai_retry_offer')) {
    /**
 * Offers a copy of Forge_AI_Retry; the newest copy offered is read when the class is first used.
 *
 * @param int $version Forge_AI_Retry::VERSION of the copy.
 * @param string $file Its class-forge-ai-retry.php.
 */
    function forge_ai_retry_offer($version, $file) {
        static $chosen = null;      // [version, file] of the newest readable copy offered so far
        static $autoloader = false; // registered on the first offer
        static $reported = false;   // a newer copy offered too late has been reported
        $version = (int) $version;
        $file = (string) $file;
        if ($file === '' || !is_readable($file)) {
            return;
        }
        if (class_exists('Forge_AI_Retry', false)) {
            // A copy without the constant is one from before this loader: version 1.
            $loaded = defined('Forge_AI_Retry::VERSION') ? (int) constant('Forge_AI_Retry::VERSION') : 1;
            if ($version > $loaded && !$reported && function_exists('_doing_it_wrong')) {
                $reported = true;
                $class = new ReflectionClass('Forge_AI_Retry');
                _doing_it_wrong(
                    'forge_ai_retry_offer',
                    esc_html(sprintf(
                        'Forge_AI_Retry was used before every plugin had offered its copy: %1$s (version %2$d) serves this request, although %3$s (version %4$d) is newer. Use the class from plugins_loaded on.',
                        (string) $class->getFileName(),
                        $loaded,
                        $file,
                        $version
                    )),
                    ''
                );
            }
            return;
        }
        if ($chosen === null || $version > $chosen[0]) {
            $chosen = [$version, $file];
        }
        if (!$autoloader) {
            $autoloader = true;
            spl_autoload_register(function ($class) use (&$chosen) {
                // Readable again at the moment of use: an update of the plugin that offered it may have removed it since.
                if (is_array($chosen) && strtolower(ltrim((string) $class, '\\')) === 'forge_ai_retry' && is_readable($chosen[1])) {
                    require_once $chosen[1];
                }
            });
        }
    }
}

forge_ai_retry_offer(3, __DIR__ . '/class-forge-ai-retry.php');
