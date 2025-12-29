<?php
namespace WCSB\Restore;

use WCSB\Logger;
use WCSB\Plugin;

class Wizard
{
    public function init()
    {
        add_action('admin_post_wcsb_restore_step', array($this, 'handle_restore_step'));
        add_action('admin_post_wcsb_restore_reset', array($this, 'handle_restore_reset'));
    }

    public function render_page()
    {
        $state = get_option(Plugin::OPTION_RESTORE_STATE, array());
        $backups = $this->list_backups();

        echo '<h3>' . esc_html__('Restore Wizard', 'wc-safe-backup') . '</h3>';

        if (!empty($state)) {
            echo '<p>' . esc_html__('Current step:', 'wc-safe-backup') . ' ' . esc_html($state['step']) . '</p>';
            $next_url = wp_nonce_url(admin_url('admin-post.php?action=wcsb_restore_step'), 'wcsb_restore_step');
            echo '<p><a class="button button-primary" href="' . esc_url($next_url) . '">' . esc_html__('Run Next Step', 'wc-safe-backup') . '</a></p>';
            $reset_url = wp_nonce_url(admin_url('admin-post.php?action=wcsb_restore_reset'), 'wcsb_restore_reset');
            echo '<p><a class="button" href="' . esc_url($reset_url) . '">' . esc_html__('Reset Wizard', 'wc-safe-backup') . '</a></p>';
            return;
        }

        if (empty($backups)) {
            echo '<p>' . esc_html__('No backup archives available.', 'wc-safe-backup') . '</p>';
            return;
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('wcsb_restore_step');
        echo '<input type="hidden" name="action" value="wcsb_restore_step" />';
        echo '<p><label>' . esc_html__('Select a backup archive:', 'wc-safe-backup') . '</label><br />';
        echo '<select name="backup_file">';
        foreach ($backups as $file) {
            echo '<option value="' . esc_attr(basename($file)) . '">' . esc_html(basename($file)) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label><input type="checkbox" name="restore_files" value="1" /> ' . esc_html__('Restore files (uploads/plugins/themes)', 'wc-safe-backup') . '</label></p>';
        submit_button(__('Start Restore', 'wc-safe-backup'));
        echo '</form>';
    }

    public function handle_restore_step()
    {
        check_admin_referer('wcsb_restore_step');
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Permission denied.', 'wc-safe-backup'));
        }

        $state = get_option(Plugin::OPTION_RESTORE_STATE, array());
        if (empty($state)) {
            $backup = isset($_POST['backup_file']) ? sanitize_file_name(wp_unslash($_POST['backup_file'])) : '';
            $restore_files = !empty($_POST['restore_files']);
            if (!$backup) {
                wp_safe_redirect(admin_url('admin.php?page=wc-safe-backup&tab=restore'));
                exit;
            }
            $state = $this->init_state($backup, $restore_files);
        }

        $result = $this->run_step($state);
        if ($result === true) {
            Logger::log('info', 'Restore completed', array('backup' => $state['backup']), 'restore');
            delete_option(Plugin::OPTION_RESTORE_STATE);
        }

        wp_safe_redirect(admin_url('admin.php?page=wc-safe-backup&tab=restore'));
        exit;
    }

    public function handle_restore_reset()
    {
        check_admin_referer('wcsb_restore_reset');
        delete_option(Plugin::OPTION_RESTORE_STATE);
        wp_safe_redirect(admin_url('admin.php?page=wc-safe-backup&tab=restore'));
        exit;
    }

    private function init_state($backup, $restore_files)
    {
        $uploads = wp_upload_dir();
        $base_dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        $tmp_dir = trailingslashit($base_dir) . 'restore-' . gmdate('Ymd-His');
        wp_mkdir_p($tmp_dir);

        $state = array(
            'backup' => $backup,
            'step' => 'unpack',
            'tmp_dir' => $tmp_dir,
            'sql_offset' => 0,
            'restore_files' => $restore_files,
        );
        update_option(Plugin::OPTION_RESTORE_STATE, $state);
        return $state;
    }

    private function run_step($state)
    {
        if ($state['step'] === 'unpack') {
            if ($this->unpack_zip($state)) {
                $state['step'] = 'import_sql';
                update_option(Plugin::OPTION_RESTORE_STATE, $state);
            } else {
                Logger::log('error', 'Restore unpack failed', array('backup' => $state['backup']), 'corruption');
                Logger::alert('WC Safe Backup restore failed', 'Unpack failed for ' . $state['backup']);
                return false;
            }
        }

        if ($state['step'] === 'import_sql') {
            $done = $this->import_sql_chunk($state);
            if ($done) {
                $state['step'] = 'restore_files';
                update_option(Plugin::OPTION_RESTORE_STATE, $state);
            } else {
                return false;
            }
        }

        if ($state['step'] === 'restore_files') {
            if (!empty($state['restore_files'])) {
                if (!$this->restore_files($state)) {
                    Logger::log('error', 'Restore files failed', array('backup' => $state['backup']), 'restore');
                    Logger::alert('WC Safe Backup restore failed', 'File restore failed for ' . $state['backup']);
                    return false;
                }
            }
            $state['step'] = 'validate';
            update_option(Plugin::OPTION_RESTORE_STATE, $state);
        }

        if ($state['step'] === 'validate') {
            $this->post_restore_checks();
            $state['step'] = 'done';
            update_option(Plugin::OPTION_RESTORE_STATE, $state);
        }

        if ($state['step'] === 'done') {
            $this->cleanup($state);
            return true;
        }

        return false;
    }

    private function unpack_zip($state)
    {
        $uploads = wp_upload_dir();
        $base_dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        $zip_path = trailingslashit($base_dir) . $state['backup'];

        $zip = new \ZipArchive();
        if ($zip->open($zip_path) !== true) {
            return false;
        }
        $zip->extractTo($state['tmp_dir']);
        $zip->close();

        return true;
    }

    private function import_sql_chunk($state)
    {
        global $wpdb;

        $sql_file = $this->find_file($state['tmp_dir'], 'wcsb-db-');
        if (!$sql_file) {
            Logger::log('error', 'SQL file not found in backup', array('tmp_dir' => $state['tmp_dir']), 'restore');
            return false;
        }

        $handle = fopen($sql_file, 'r');
        if (!$handle) {
            return false;
        }

        fseek($handle, (int) $state['sql_offset']);
        $buffer = '';
        $statements = 0;
        while (!feof($handle) && $statements < 200) {
            $line = fgets($handle);
            if ($line === false) {
                break;
            }
            $buffer .= $line;
            if (preg_match('/;\s*$/', trim($line))) {
                $wpdb->query($buffer);
                $buffer = '';
                $statements++;
            }
        }

        $offset = ftell($handle);
        $eof = feof($handle);
        fclose($handle);
        $state['sql_offset'] = $offset;
        update_option(Plugin::OPTION_RESTORE_STATE, $state);

        if ($eof || $statements < 200) {
            return true;
        }

        return false;
    }

    private function restore_files($state)
    {
        $files_zip = $this->find_file($state['tmp_dir'], 'wcsb-files-');
        if (!$files_zip) {
            return true;
        }

        $zip = new \ZipArchive();
        if ($zip->open($files_zip) !== true) {
            return false;
        }

        $base = wp_normalize_path(WP_CONTENT_DIR);
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!$stat) {
                continue;
            }
            $name = $stat['name'];
            if (strpos($name, 'uploads/') !== 0 && strpos($name, 'plugins/') !== 0 && strpos($name, 'themes/') !== 0) {
                continue;
            }
            $dest = wp_normalize_path(trailingslashit($base) . $name);
            $dir = dirname($dest);
            if (!file_exists($dir)) {
                wp_mkdir_p($dir);
            }
            $stream = $zip->getStream($name);
            if (!$stream) {
                continue;
            }
            $out = fopen($dest, 'w');
            if ($out) {
                while (!feof($stream)) {
                    fwrite($out, fread($stream, 8192));
                }
                fclose($out);
            }
            fclose($stream);
        }

        $zip->close();
        return true;
    }

    private function post_restore_checks()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'woocommerce_order_items';
        $exists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table));
        if (!$exists) {
            Logger::log('warning', 'WooCommerce tables not found after restore', array(), 'restore');
        }

        if (function_exists('wc_get_orders')) {
            $orders = wc_get_orders(array('limit' => 1));
            if (empty($orders)) {
                Logger::log('warning', 'No orders returned after restore', array(), 'restore');
            }
        }

        $option = get_option('woocommerce_settings');
        if ($option && !is_array($option)) {
            Logger::log('warning', 'WooCommerce settings option unserialize issue', array(), 'restore');
        }
    }

    private function cleanup($state)
    {
        $this->delete_dir($state['tmp_dir']);
    }

    private function list_backups()
    {
        $uploads = wp_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        $files = glob($dir . '/wcsb-backup-*.zip');
        if (!$files) {
            return array();
        }
        rsort($files);
        return $files;
    }

    private function find_file($dir, $prefix)
    {
        $files = glob(trailingslashit($dir) . $prefix . '*.sql');
        if (!empty($files)) {
            return $files[0];
        }
        $files = glob(trailingslashit($dir) . $prefix . '*.zip');
        if (!empty($files)) {
            return $files[0];
        }
        return '';
    }

    private function delete_dir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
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
}
