<?php
/** Preserve the uninstall choice when only one package has been updated. */
if (!defined('ABSPATH')) exit;

// Both packages carry this file: register once, independently of Pro boot/licensing.
if (!function_exists('langforge_mirror_uninstall_preference')) {
    function langforge_mirror_uninstall_preference() {
        // Released Free reads the opposite flag. No new option means no consent to delete.
        $keep = empty(get_option('langforge_delete_data_on_uninstall', 0)) ? 1 : 0;
        $stored = get_option('langforge_keep_data_on_uninstall', null);
        if ($stored !== null && (string) $stored === (string) $keep) {
            return;
        }
        update_option('langforge_keep_data_on_uninstall', $keep);
    }

    add_action('admin_init', 'langforge_mirror_uninstall_preference');
    add_action('add_option_langforge_delete_data_on_uninstall', 'langforge_mirror_uninstall_preference');
    add_action('update_option_langforge_delete_data_on_uninstall', 'langforge_mirror_uninstall_preference');
}
