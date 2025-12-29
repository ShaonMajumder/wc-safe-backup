<?php
/**
 * Plugin Name: WC Safe Backup
 * Description: Safer WooCommerce backups for shared hosting environments.
 * Version: 0.1.0
 * Author: Shaon Majumder
 * Text Domain: wc-safe-backup
 * Requires at least: 6.0
 * Requires PHP: 7.4
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WCSB_VERSION', '0.1.0');
define('WCSB_PLUGIN_FILE', __FILE__);
define('WCSB_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('WCSB_PLUGIN_URL', plugin_dir_url(__FILE__));

require_once WCSB_PLUGIN_DIR . 'includes/Plugin.php';
require_once WCSB_PLUGIN_DIR . 'includes/Logger.php';
require_once WCSB_PLUGIN_DIR . 'includes/Admin/Settings.php';
require_once WCSB_PLUGIN_DIR . 'includes/Backup/Runner.php';
require_once WCSB_PLUGIN_DIR . 'includes/Backup/DbDumper.php';
require_once WCSB_PLUGIN_DIR . 'includes/Backup/FileArchiver.php';
require_once WCSB_PLUGIN_DIR . 'includes/Restore/Wizard.php';

register_activation_hook(__FILE__, array('WCSB\\Plugin', 'activate'));
register_deactivation_hook(__FILE__, array('WCSB\\Plugin', 'deactivate'));

add_action('plugins_loaded', function () {
    if (!class_exists('WooCommerce')) {
        return;
    }
    $plugin = new WCSB\Plugin();
    $plugin->init();
});
