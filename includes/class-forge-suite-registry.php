<?php
/**
 * Forge Suite registry — GENERATED, do not edit by hand.
 * Source: forge-meta products/registry.json (updated 2026-10-05),
 * generator: forge-meta scripts/gen-plugin-suite-registry.py.
 * Shared Free-side file (forge-check-shared) — identical in all 8 plugins.
 *
 * The 12 tools of the Forge Suite line-up, in the order of the wall on avakode.com:
 * name, main plugin file, core class, admin page, wordpress.org slug. What the shared
 * queue, uninstall.php and the Forge Suite dashboard ask of the line-up (which tools
 * there are, which are on this site, is another one still here).
 *
 * The make-up of the set and nothing more: whatever the dashboard shows beyond it
 * is the dashboard's own.
 */
if (!defined('ABSPATH')) exit;

if (!class_exists('Forge_Suite_Registry')) {
class Forge_Suite_Registry {
    const UPDATED = '2026-10-05';

    /** slug => tool. Order = the wall order on avakode.com. */
    const TOOLS = [
        'langforge' => [
            'name'       => 'Lang Forge',
            'tagline'    => 'AI translation & multilingual sites',
            'accent'     => '#0EC49E',
            'site'       => 'https://langforgewp.com',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'langforge/langforge.php',
            'wporg_file' => '',
            'core_class' => 'LANGFORGE_Core',
            'admin_page' => 'langforge-settings',
            'wporg'      => true,
            'wporg_slug' => 'langforge',
            'draft'      => false,
        ],
        'rankforge' => [
            'name'       => 'Rank Forge',
            'tagline'    => 'AI SEO & content optimization',
            'accent'     => '#FF6B35',
            'site'       => 'https://rankforgewp.com',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'rankforge/rankforge.php',
            'wporg_file' => 'rank-forge/rankforge.php',
            'core_class' => 'RANKFORGE_Core',
            'admin_page' => 'rankforge',
            'wporg'      => true,
            'wporg_slug' => 'rank-forge',
            'draft'      => false,
        ],
        'formforge' => [
            'name'       => 'Fillin Forge',
            'tagline'    => 'AI forms, flows & submissions',
            'accent'     => '#3B82F6',
            'site'       => 'https://fillinforge.com',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'formforge/formforge.php',
            'wporg_file' => 'fillinforge/formforge.php',
            'core_class' => 'FORMFORGE_Core',
            'admin_page' => 'formforge',
            'wporg'      => true,
            'wporg_slug' => 'fillinforge',
            'draft'      => false,
        ],
        'fieldforge' => [
            'name'       => 'Field Forge',
            'tagline'    => 'Custom fields + GraphQL',
            'accent'     => '#F43F5E',
            'site'       => 'https://fieldforgewp.com',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'fieldforge/fieldforge.php',
            'wporg_file' => '',
            'core_class' => 'FIELDFORGE_Core',
            'admin_page' => 'fieldforge',
            'wporg'      => true,
            'wporg_slug' => 'fieldforge',
            'draft'      => false,
        ],
        'guardforge' => [
            'name'       => 'Guard Forge',
            'tagline'    => 'WordPress security & threat defence',
            'accent'     => '#2ABE55',
            'site'       => 'https://guardforge.app',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'guardforge/guardforge.php',
            'wporg_file' => '',
            'core_class' => 'GUARDFORGE_Core',
            'admin_page' => 'guardforge',
            'wporg'      => true,
            'wporg_slug' => 'guardforge',
            'draft'      => false,
        ],
        'velocityforge' => [
            'name'       => 'Velocity Forge',
            'tagline'    => 'Core Web Vitals, safely',
            'accent'     => '#A2C700',
            'site'       => 'https://velocityforge.app',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'velocityforge/velocityforge.php',
            'wporg_file' => '',
            'core_class' => 'VELOCITYFORGE_Core',
            'admin_page' => 'velocityforge',
            'wporg'      => true,
            'wporg_slug' => 'velocityforge',
            'draft'      => false,
        ],
        'draftforge' => [
            'name'       => 'Draft Forge',
            'tagline'    => 'AI drafts, on your schedule',
            'accent'     => '#0D9296',
            'site'       => 'https://draftforgewp.com',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'draftforge/draftforge.php',
            'wporg_file' => '',
            'core_class' => 'DRAFTFORGE_Core',
            'admin_page' => 'draftforge',
            'wporg'      => false,
            'wporg_slug' => '',
            'draft'      => false,
        ],
        'flowforge' => [
            'name'       => 'Cascade Forge',
            'tagline'    => 'Automation that runs in your site',
            'accent'     => '#DA76BB',
            'site'       => 'https://cascadeforge.app',
            'family'     => 'forge-wp',
            'status'     => 'live',
            'file'       => 'flowforge/flowforge.php',
            'wporg_file' => 'cascadeforge/flowforge.php',
            'core_class' => 'FLOWFORGE_Core',
            'admin_page' => 'flowforge',
            'wporg'      => true,
            'wporg_slug' => 'cascadeforge',
            'draft'      => false,
        ],
        'clearwayforge' => [
            'name'       => 'Clearway Forge',
            'tagline'    => 'See, serve & control AI shoppers in WooCommerce',
            'accent'     => '#06B6D4',
            'site'       => 'https://clearwayforge.com',
            'family'     => 'forge-woo',
            'status'     => 'live',
            'file'       => 'clearwayforge/clearwayforge.php',
            'wporg_file' => '',
            'core_class' => '',
            'admin_page' => 'cwforge',
            'wporg'      => true,
            'wporg_slug' => 'clearwayforge',
            'draft'      => false,
        ],
        'profitforge' => [
            'name'       => 'Profit Forge',
            'tagline'    => 'Money audit for WooCommerce',
            'accent'     => '#C98A4B',
            'site'       => 'https://profit-forge.com',
            'family'     => 'forge-woo',
            'status'     => 'live',
            'file'       => 'profitforge/profitforge.php',
            'wporg_file' => '',
            'core_class' => '',
            'admin_page' => 'pforge-report',
            'wporg'      => true,
            'wporg_slug' => 'profitforge',
            'draft'      => false,
        ],
        'inclusiveforge' => [
            'name'       => 'Inclusive Forge',
            'tagline'    => 'EAA accessibility audits for EU stores',
            'accent'     => '#2456D6',
            'site'       => 'https://inclusiveforge.com',
            'family'     => 'forge-woo',
            'status'     => 'live',
            'file'       => 'inclusiveforge/inclusiveforge.php',
            'wporg_file' => '',
            'core_class' => '',
            'admin_page' => 'inclusiveforge',
            'wporg'      => true,
            'wporg_slug' => 'inclusiveforge',
            'draft'      => false,
        ],
        'renewforge' => [
            'name'       => 'Renew Forge',
            'tagline'    => 'UK subscription rules for WooCommerce Subscriptions',
            'accent'     => '#6FA287',
            'site'       => 'https://renewforgewp.com',
            'family'     => 'forge-woo',
            'status'     => 'live',
            'file'       => 'renewforge/renewforge.php',
            'wporg_file' => '',
            'core_class' => '',
            'admin_page' => 'rnwf-compliance',
            'wporg'      => true,
            'wporg_slug' => 'renewforge',
            'draft'      => false,
        ],
    ];

    /**
 * @deprecated Compatibility with released dashboards only; nothing in this
 * generation reads it. A dashboard released before 23.10.2026
 * iterates this constant in its bundle banner, and whichever
 * plugin loads this class first declares it for every plugin on
 * the site, so an older plugin's dashboard can find itself asking
 * this copy. Empty on purpose: the steps of the discount are the
 * dashboard's own and ship with it.
 */
    const LADDER = [];

    public static function tools() {
        return array_map([__CLASS__, 'installed_file'], self::TOOLS);
    }

    public static function slugs() {
        return array_keys(self::TOOLS);
    }

    public static function tool($slug) {
        return isset(self::TOOLS[$slug]) ? self::installed_file(self::TOOLS[$slug]) + ['slug' => $slug] : null;
    }

    /**
 * Point 'file' at the copy that is on disk: wordpress.org installs Rank Forge
 * as rank-forge/, the avakode.com bridge build as rankforge/.
 */
    public static function installed_file(array $tool) {
        if ($tool['wporg_file'] !== '' && defined('WP_PLUGIN_DIR')
            && !file_exists(WP_PLUGIN_DIR . '/' . $tool['file'])
            && file_exists(WP_PLUGIN_DIR . '/' . $tool['wporg_file'])) {
            $tool['file'] = $tool['wporg_file'];
        }
        return $tool;
    }

    public static function total() {
        return count(self::TOOLS);
    }

    /** Main plugin file exists on disk (installed, active or not). */
    public static function is_installed($slug) {
        $tool = self::tool($slug);
        if (!$tool) return false;
        // WP_PLUGIN_DIR and nothing else (wp.org reviews of 23 and 24.09.2026).
        // Any fallback built from another constant guesses at a layout the site
        // may have changed — a moved content directory, or a plugin directory
        // set on its own — and WordPress defines this one before any plugin
        // loads, so outside WordPress the answer is simply "not installed".
        $dir = defined('WP_PLUGIN_DIR') ? WP_PLUGIN_DIR : '';
        return $dir !== '' && file_exists(rtrim($dir, '/') . '/' . $tool['file']);
    }

    /** Legacy cores announce themselves with a *_Core class; the others via active_plugins. */
    public static function is_active($slug) {
        $tool = self::tool($slug);
        if (!$tool) return false;
        if ($tool['core_class'] !== '') {
            return class_exists($tool['core_class']);
        }
        $active = function_exists('get_option') ? (array) get_option('active_plugins', []) : [];
        if (function_exists('get_site_option') && function_exists('is_multisite') && is_multisite()) {
            $active = array_merge($active, array_keys((array) get_site_option('active_sitewide_plugins', [])));
        }
        return in_array($tool['file'], $active, true);
    }

    public static function active_count() {
        $n = 0;
        foreach (self::slugs() as $slug) {
            if (self::is_active($slug)) $n++;
        }
        return $n;
    }

    /**
 * Tools with no plugin on this site — what the builder can still sell here.
 * A copy of this class with no builder beside it (the wordpress.org package)
 * sells nothing, so it names nobody: the bundle banner of a dashboard released
 * before 23.10.2026 asks this list first and prints nothing on an empty one.
 */
    public static function missing_slugs() {
        if (!self::builder_beside()) return [];
        return array_values(array_filter(self::slugs(), function ($slug) {
            return !self::is_installed($slug);
        }));
    }

    /**
 * Is another Forge product still on this site, besides $slug's own Free
 * plugin and add-on? uninstall.php asks before it removes what the whole
 * suite shares (the account binding, a shared cron hook): deleting that
 * while a neighbour is installed unbinds the neighbour too.
 *
 * true — yes: another product's Free plugin or add-on is on disk or active;
 * false — no: this is the last Forge product on the site;
 * null — cannot tell: no plugin API, or a registry that names nobody but
 * $slug. Leave shared state standing on null: that is the harmless
 * answer, deleting it is not.
 *
 * On disk counts as well as active: a deactivated neighbour still wants its
 * binding on the day it is switched back on. WordPress still lists the
 * plugin whose uninstall.php runs, and its add-on is the same product:
 * neither is a neighbour.
 *
 * Only a product of the 'forge-wp' family can be a neighbour: those eight are
 * the ones whose classes write and read the shared state (the binding, the
 * install id, the queue table and its cron). Clearway, Profit, Inclusive and
 * Renew (family 'forge-woo') touch none of it and would never remove it, so
 * counting them keeps it on the site for good. The family comes from the
 * registry, so a ninth product of that family is counted the day it is added;
 * Forge_Queue::SUITE_PRODUCTS names the same set (a test keeps the two equal).
 *
 * "On disk" is the file at WP_PLUGIN_DIR/<plugin file>, read now. The
 * get_plugins list is a cache that delete_plugins does not reset between
 * the uninstall.php runs of a bulk delete, so it still names the plugins
 * deleted a moment ago; trusting it would keep the suite's options (the
 * statistics settings, the install id) on the site for a neighbour that is
 * gone. Without WP_PLUGIN_DIR (no WordPress to ask) the list is all there is.
 */
    public static function neighbour_on_site($slug) {
        if ((!function_exists('get_plugins') || !function_exists('is_plugin_active'))
            && defined('ABSPATH') && is_readable(ABSPATH . 'wp-admin/includes/plugin.php')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        if (!function_exists('get_plugins') || !function_exists('is_plugin_active')) return null;
        $on_disk    = (array) get_plugins();
        $plugin_dir = defined('WP_PLUGIN_DIR') ? rtrim((string) WP_PLUGIN_DIR, '/\\') : null;
        $others     = 0;
        foreach ((array) static::tools() as $other => $tool) {
            if ($other === $slug) continue;
            // A product that keeps no shared state is no reason to keep it on the site.
            if (!isset($tool['family']) || $tool['family'] !== 'forge-wp') continue;
            $others++;
            $files = [$other . '-pro/' . $other . '-pro.php'];
            if (!empty($tool['file'])) $files[] = $tool['file'];
            if (!empty($tool['wporg_file'])) $files[] = $tool['wporg_file'];
            foreach ($files as $file) {
                if ($plugin_dir !== null) {
                    // The file itself, not the get_plugins cache or the active_plugins option:
                    // delete_plugins resets neither between the uninstall.php runs of a bulk delete,
                    // so a product deleted a moment ago would still count as a neighbour.
                    if (file_exists($plugin_dir . '/' . $file)) return true;
                    continue;
                }
                if (isset($on_disk[$file]) || is_plugin_active($file)) return true;
            }
        }
        // A registry that names nobody else is no registry: nothing to count.
        return $others > 0 ? false : null;
    }

    // ── What released dashboards still ask (BUG-SUITE-MIX-01) ─────────────────

    // Dashboards released before 23.10.2026 put four questions to this class that
    // moved to the dashboard's own class. The plugins of a site are updated one at
    // a time and each shared class belongs to whichever plugin loaded it first, so
    // an older dashboard can run against this copy. Each shim below answers from the
    // dashboard's class where there is one on the site (or its file lies beside this
    // one); without it the answer is neutral and carries no number and no address to buy at.

    /**
 * The dashboard's own class, loaded from beside this file when it is there.
 *
 * @return bool Whether there is a builder on this site to ask.
 */
    private static function builder_beside() {
        $file = __DIR__ . '/class-forge-dashboard-prices.php';
        if (!class_exists('Forge_Suite_Prices', false) && is_file($file)) {
            require_once $file;
        }
        return class_exists('Forge_Suite_Prices', false);
    }

    /**
 * @deprecated Compatibility with released dashboards (their cards ask it for the
 * plan to preselect); nothing in this generation calls it.
 * @param string $slug Tool slug.
 * @return string|null The plan key; null without a builder.
 */
    public static function starter_plan($slug) {
        return self::builder_beside() && class_exists('Forge_Suite_Prices', false) ? Forge_Suite_Prices::starter_plan($slug) : null;
    }

    /**
 * @deprecated Compatibility with released dashboards (their cards print it as the
 * href of the "Get it" button); nothing in this generation calls it.
 * Without a builder it answers the page of the first tool of $set, which
 * this class already holds: the button leads somewhere, and no address to
 * buy at travels in this file. An empty string would print href="".
 * @param array $set Tool slug => plan key.
 * @return string A URL, or '' when $set names no tool of the line-up.
 */
    public static function builder_url(array $set = []) {
        if (self::builder_beside() && class_exists('Forge_Suite_Prices', false)) return Forge_Suite_Prices::builder_url($set);
        foreach ($set as $slug => $plan) {
            if (isset(self::TOOLS[$slug]) && self::TOOLS[$slug]['site'] !== '') return self::TOOLS[$slug]['site'];
        }
        return '';
    }

    /**
 * @deprecated Compatibility with released dashboards (their bundle banner); nothing
 * in this generation calls it. Without a builder missing_slugs is empty
 * and that banner is not printed, so '' is not shown as a link.
 * @return string
 */
    public static function builder_url_for_missing() {
        return self::builder_beside() && class_exists('Forge_Suite_Prices', false) ? Forge_Suite_Prices::builder_url_for_missing() : '';
    }

    /**
 * @deprecated Compatibility with released dashboards (the headline of their bundle
 * banner); nothing in this generation calls it.
 * @return int The top percent of the discount; 0 without a builder.
 */
    public static function ladder_max_percent() {
        return self::builder_beside() && class_exists('Forge_Suite_Prices', false) ? Forge_Suite_Prices::ladder_max_percent() : 0;
    }
}
}
