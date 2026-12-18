<?php
/**
 * The loader of the shared Forge classes: of every copy the Forge plugins on a site carry, the newest serves them all.
 *
 * Shared file, identical in the Free plugin and the Pro add-on of every product (plugin/includes and pro/includes).
 * Several plugins carry the shared classes (Forge_Net, Forge_Queue, Forge_Suite_Registry, Forge_Telemetry, the
 * dashboard, Connect, the credits widget...) under one name each, and PHP defines a class once: whichever copy is
 * read first serves every plugin. WordPress includes the active plugins in the order of the active_plugins option,
 * so before this loader the first plugin in that list served its copy, however old, and a fix in the shared code did
 * nothing on a site until every Forge plugin there was updated.
 *
 * So a plugin no longer reads a shared class itself. It includes this file while it loads; the file offers the
 * directory beside it with the version of the shared code (the figure in the last line), and a class is read by the
 * autoloader below on first use, from the newest copy that carries its file (of equal versions, the first offered).
 * Every class is read once. The choice is final on plugins_loaded at the earliest priority, when every active plugin
 * has made its offer; the classes in the boot list are read there on every request (Forge_Queue: its cron interval,
 * forge_every_minute, must exist on every request that may run or reschedule the queue's event).
 *
 * The plugins released before this loader read their copies while they are included. Their copies are still
 * guarded by class_exists with autoload, so once the loader is registered an old copy asks it first and gets the
 * newest one; a copy read before the loader is registered serves the request. So the plugins that offered a copy put
 * themselves where they load before every such old Forge plugin (forge_shared_order_check: on activated_plugin,
 * after an update on the next admin_init, and once on admin_init for a user who may activate plugins, remembered until
 * active_plugins or the offers change): the newest just before the first Forge plugin in active_plugins, and every
 * other plugin with a copy that sat after the first old Forge plugin just before it, in their order (an add-on of the
 * newest version may not carry the Free classes at all). The plugins of others keep their order among themselves, and
 * those before the first Forge plugin still load first: a main file may look at other plugins (WooCommerce, ACF) while
 * it is included. A plugin of others that sat between two Forge plugins does end up after the moved ones; nothing of
 * ours runs while it is included, so only a plugin that itself expects to load after a Forge plugin would notice.
 * When the order is already right nothing is written. A Forge plugin is one that offered a copy, or one whose main file
 * names Avakode as the author and whose includes/ carries class-forge-*.php (released before the loader).
 * WordPress includes the network-active plugins first, in name order, and that list is never reordered: an old Forge
 * plugin there that loads before a plugin with a copy is only written to the PHP error log.
 *
 * Rules:
 * - Use the shared classes from plugins_loaded on, never while the plugins are still being included: read early, the
 * copy chosen so far serves the whole request even when a newer one is offered later. That newer offer is reported
 * once with _doing_it_wrong; nothing stops. The notice is not translated: it is raised while plugins load. An
 * offer after plugins_loaded is not reported: the activation sandbox includes the plugin being activated then.
 * - The functions below are declared by the first copy loaded and serve every other copy; their signatures never
 * change. The newest copy is moved to the front, so after the first admin page its bodies serve the site.
 * - Any change to a shared file raises the figure in the last line (bin/forge-check-shared in the forge repo holds
 * each figure to the files it was released with: bin/forge-shared-versions.txt).
 * - The class-forge-ai-retry.php layer has its own loader (class-forge-ai-retry-register.php) and is not listed here.
 */
if (!defined('ABSPATH')) exit;

if (!function_exists('forge_shared_offer')) {
    $GLOBALS['forge_shared_loader'] = [
        'offers'   => [],    // [version, dir, classes (lower-case name => [name, file]), boot] in the order offered
        'loaded'   => [],    // lower-case class name => version of the copy read
        'loading'  => [],    // lower-case class name => true while its file is being read
        'booted'   => false, // plugins_loaded has run the boot
        'reported' => false, // a newer offer that came too late has been reported
    ];

    /**
 * Offers the shared classes of one copy.
 *
 * @param int $version Version of the shared code of this copy.
 * @param string $dir The directory the files are in.
 * @param string $classes Class name => file name in $dir.
 * @param string $boot Classes read on plugins_loaded at the earliest priority.
 */
    function forge_shared_offer($version, $dir, $classes, $boot = []) {
        $state = &$GLOBALS['forge_shared_loader'];
        $version = (int) $version;
        $dir = rtrim((string) $dir, '/\\');
        $map = [];
        foreach ((array) $classes as $name => $file) {
            $map[strtolower(ltrim((string) $name, '\\'))] = [(string) $name, (string) $file];
        }
        if ($dir === '' || !$map) {
            return;
        }
        $first = !$state['offers'];
        $state['offers'][] = [$version, $dir, $map, array_values((array) $boot)];
        foreach ($map as $key => $entry) {
            // After plugins_loaded a plugin offers late by design (the activation sandbox includes it then).
            if (!isset($state['loaded'][$key]) || $version <= $state['loaded'][$key] || $state['reported'] || $state['booted']
                || (function_exists('did_action') && did_action('plugins_loaded'))) {
                continue;
            }
            if (!is_readable($dir . '/' . $entry[1]) || !function_exists('_doing_it_wrong')) {
                continue;
            }
            $state['reported'] = true;
            $class = class_exists($entry[0], false) ? new ReflectionClass($entry[0]) : null;
            _doing_it_wrong(
                'forge_shared_offer',
                esc_html(sprintf(
                    '%1$s was used before every Forge plugin had offered its copy: %2$s (version %3$d) serves this request, although %4$s (version %5$d) is newer. Use the shared Forge classes from plugins_loaded on.',
                    $entry[0],
                    $class ? (string) $class->getFileName() : '',
                    $state['loaded'][$key],
                    $dir . '/' . $entry[1],
                    $version
                )),
                ''
            );
        }
        if (!$first) {
            return;
        }
        spl_autoload_register('forge_shared_autoload', true, true);
        if (function_exists('add_action')) {
            add_action('plugins_loaded', 'forge_shared_boot', PHP_INT_MIN);
            add_action('activated_plugin', 'forge_shared_on_activated', 10, 2);
            add_action('upgrader_process_complete', 'forge_shared_order_forget', 99);
            add_action('admin_init', 'forge_shared_order_check');
        }
    }

    /**
 * The file of the newest offered copy that carries a class ('' when none does).
 *
 * @param string $class Class name.
 * @return string
 */
    function forge_shared_pick($class) {
        $key = strtolower(ltrim((string) $class, '\\'));
        $best = null;
        foreach ($GLOBALS['forge_shared_loader']['offers'] as $offer) {
            if (!isset($offer[2][$key]) || ($best !== null && $offer[0] <= $best[0])) {
                continue;
            }
            // Readable at the moment of use: an update of the plugin that offered it may have removed it since.
            $file = $offer[1] . '/' . $offer[2][$key][1];
            if (is_readable($file)) {
                $best = [$offer[0], $file];
            }
        }
        return $best === null ? '' : $best[1];
    }

    /**
 * The autoloader: reads a shared class from the newest copy offered.
 *
 * @param string $class Class name.
 */
    function forge_shared_autoload($class) {
        $state = &$GLOBALS['forge_shared_loader'];
        $key = strtolower(ltrim((string) $class, '\\'));
        if (isset($state['loading'][$key]) || isset($state['loaded'][$key])) {
            return;
        }
        $file = forge_shared_pick($key);
        if ($file === '') {
            return;
        }
        $version = 0;
        foreach ($state['offers'] as $offer) {
            if (isset($offer[2][$key]) && $offer[1] . '/' . $offer[2][$key][1] === $file) {
                $version = $offer[0];
                break;
            }
        }
        $state['loading'][$key] = true;
        try {
            require_once $file;
        } finally {
            unset($state['loading'][$key]);
        }
        $state['loaded'][$key] = $version;
    }

    /** plugins_loaded at the earliest priority: the choice is final; the boot classes are read. */
    function forge_shared_boot() {
        $state = &$GLOBALS['forge_shared_loader'];
        $state['booted'] = true;
        $boot = [];
        foreach ($state['offers'] as $offer) {
            foreach ($offer[3] as $name) {
                $boot[strtolower((string) $name)] = (string) $name;
            }
        }
        foreach ($boot as $name) {
            class_exists($name);
        }
    }

    /** upgrader_process_complete: the files on disk changed, so the order is checked again on the next admin page. */
    function forge_shared_order_forget() {
        if (function_exists('delete_transient')) {
            delete_transient('forge_shared_order');
        }
    }

    /**
 * activated_plugin: the plugin just activated may carry the newest copy.
 *
 * @param string $plugin Its basename.
 * @param bool $network_wide Activated for the whole network.
 */
    function forge_shared_on_activated($plugin = '', $network_wide = false) {
        forge_shared_order_check(true);
    }

    /**
 * Whether a plugin in active_plugins is a Forge plugin released before this loader: its main file names Avakode as
 * the author (Author URI https://avakode.com) and its includes/ carries class-forge-*.php. A plugin of someone else
 * with a file of that name is not one.
 *
 * @param string $basename Its basename (folder/main-file.php).
 * @return bool
 */
    function forge_shared_is_old_forge($basename) {
        $basename = (string) $basename;
        $folder = strtok($basename, '/');
        if (!defined('WP_PLUGIN_DIR') || !function_exists('get_file_data') || $folder === false || $folder === ''
            || $folder === $basename || !is_readable(WP_PLUGIN_DIR . '/' . $basename)
            || !glob(WP_PLUGIN_DIR . '/' . $folder . '/includes/class-forge-*.php')) {
            return false;
        }
        $head = get_file_data(WP_PLUGIN_DIR . '/' . $basename, ['uri' => 'Author URI']);
        $uri = strtolower(rtrim(trim(isset($head['uri']) ? (string) $head['uri'] : ''), '/'));
        return in_array($uri, ['https://avakode.com', 'http://avakode.com'], true);
    }

    /**
 * Puts the plugins that offered a copy where they load before every Forge plugin released before this loader: the
 * newest just before the first Forge plugin, every other one with a copy that sat after the first old Forge plugin
 * just before that plugin, in their order. Every other plugin keeps its place.
 *
 * WordPress includes the network-active plugins first, in name order (wp_get_active_network_plugins), then the
 * site's active_plugins without them. The network's list is never reordered: an old Forge plugin there that loads
 * before a plugin with a copy is only written to the PHP error log.
 *
 * @param bool $force Check even when the same order was checked before, and whoever the user is.
 * @return string What was done: 'moved', 'first', 'network', 'none' or 'cached'.
 */
    function forge_shared_order_check($force = false) {
        if (!function_exists('get_option') || !function_exists('update_option') || !function_exists('plugin_basename')) {
            return 'none';
        }
        if (!$force && function_exists('current_user_can') && !current_user_can('activate_plugins')) {
            return 'none';
        }
        $folders = []; // plugin folder => the highest version it offered
        foreach ($GLOBALS['forge_shared_loader']['offers'] as $offer) {
            $folder = strtok((string) plugin_basename($offer[1]), '/');
            if ($folder !== false && $folder !== '') {
                $folders[$folder] = max(isset($folders[$folder]) ? $folders[$folder] : 0, $offer[0]);
            }
        }
        if (!$folders) {
            return 'none';
        }
        $active = array_values(array_filter((array) get_option('active_plugins', []), 'is_string'));
        $network = [];
        if (function_exists('is_multisite') && is_multisite() && function_exists('get_site_option')) {
            $network = array_values(array_filter(array_keys((array) get_site_option('active_sitewide_plugins', [])), 'is_string'));
            sort($network);
        }
        $sign = md5(serialize([$active, $network, $folders]));
        if (!$force && function_exists('get_transient') && get_transient('forge_shared_order') === $sign) {
            return 'cached';
        }
        $old_network = ''; // the first old Forge plugin of the network that loads before a plugin with a copy
        foreach ($network as $n => $basename) {
            if (isset($folders[(string) strtok($basename, '/')]) || !forge_shared_is_old_forge($basename)) {
                continue;
            }
            foreach (array_merge(array_slice($network, $n + 1), array_diff($active, $network)) as $later) {
                if (isset($folders[(string) strtok($later, '/')])) {
                    $old_network = $basename;
                    break 2;
                }
            }
        }
        $offered = [];  // indexes in $active of the site plugins that offered a copy
        $forge = null;  // index of the first site Forge plugin
        $old = null;    // index of the first site Forge plugin released before the loader
        $newest = null; // index of the first site plugin with the newest copy
        foreach ($active as $i => $basename) {
            if (in_array($basename, $network, true)) {
                continue; // included with the network's plugins, not here
            }
            $folder = (string) strtok($basename, '/');
            if (isset($folders[$folder])) {
                $offered[] = $i;
                if ($newest === null || $folders[$folder] > $folders[(string) strtok($active[$newest], '/')]) {
                    $newest = $i;
                }
            } elseif ($old === null && forge_shared_is_old_forge($basename)) {
                $old = $i;
            } else {
                continue;
            }
            if ($forge === null) {
                $forge = $i;
            }
        }
        $done = 'none';
        if ($newest !== null) {
            $late = []; // the other plugins with a copy after the first old one
            foreach ($offered as $i) {
                if ($old !== null && $i > $old && $i !== $newest) {
                    $late[] = $i;
                }
            }
            $order = [];
            foreach ($active as $i => $basename) {
                if ($i === $forge) {
                    $order[] = $active[$newest];
                }
                if ($i === $old) {
                    foreach ($late as $j) {
                        $order[] = $active[$j];
                    }
                }
                if ($i !== $newest && !in_array($i, $late, true)) {
                    $order[] = $basename;
                }
            }
            $done = 'first';
            if ($order !== $active) {
                update_option('active_plugins', $order);
                $sign = md5(serialize([$order, $network, $folders]));
                $done = 'moved';
            }
        }
        if ($old_network !== '') {
            $done = 'network';
 // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- the network admin's record of an order the loader may not change
        }
        if (function_exists('set_transient')) {
            set_transient('forge_shared_order', $sign, defined('WEEK_IN_SECONDS') ? WEEK_IN_SECONDS : 604800);
        }
        return $done;
    }
}

forge_shared_offer(3, __DIR__, [
    'Forge_Crypto'                             => 'class-forge-crypto.php',
    'Forge_Email_Template'                     => 'class-forge-email.php',
    'Forge_Docs_Link'                          => 'class-forge-docs-link.php',
    'Forge_Net'                                => 'class-forge-net.php',
    'Forge_Queue'                              => 'class-forge-queue.php',
    'Forge_Suite_Registry'                     => 'class-forge-suite-registry.php',
    'Forge_Support_Link'                       => 'class-forge-support-link.php',
], ['Forge_Queue']);
