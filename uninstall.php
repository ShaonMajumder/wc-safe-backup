<?php
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$settings = get_option('wcsb_settings', array());
if (empty($settings['cleanup_on_uninstall'])) {
    return;
}

global $wpdb;

$wpdb->query('DROP TABLE IF EXISTS ' . $wpdb->prefix . 'wc_safe_backup_logs');

delete_option('wcsb_settings');
delete_option('wcsb_backup_state');
delete_option('wcsb_restore_state');
delete_option('wcsb_lock');
delete_option('wcsb_cron_token');
delete_option('wcsb_last_backup');

$uploads = wp_upload_dir();
$dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
if (is_dir($dir)) {
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($files as $file) {
        if ($file->isDir()) {
            rmdir($file->getRealPath());
        } else {
            unlink($file->getRealPath());
        }
    }
    rmdir($dir);
}
