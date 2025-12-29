<?php
namespace WCSB\Admin;

use WCSB\Plugin;
use WCSB\Logger;
use WCSB\Backup\Runner;

class Settings
{
    public function init()
    {
        add_action('admin_menu', array($this, 'menu'));
        add_action('admin_init', array($this, 'register_settings'));
        add_action('admin_post_wcsb_run_now', array($this, 'handle_run_now'));
        add_action('admin_post_wcsb_delete_backup', array($this, 'handle_delete_backup'));
        add_action('admin_post_wcsb_download_backup', array($this, 'handle_download_backup'));
    }

    public function menu()
    {
        add_submenu_page(
            'woocommerce',
            __('WC Safe Backup', 'wc-safe-backup'),
            __('WC Safe Backup', 'wc-safe-backup'),
            'manage_woocommerce',
            'wc-safe-backup',
            array($this, 'render_page')
        );
    }

    public function register_settings()
    {
        register_setting('wcsb_settings', Plugin::OPTION_SETTINGS, array($this, 'sanitize'));

        add_settings_section('wcsb_main', __('Backup Settings', 'wc-safe-backup'), '__return_false', 'wcsb_settings');

        $fields = array(
            'enabled' => __('Enable backups', 'wc-safe-backup'),
            'window_start' => __('Backup window start', 'wc-safe-backup'),
            'window_end' => __('Backup window end', 'wc-safe-backup'),
            'activity_threshold' => __('Order activity threshold', 'wc-safe-backup'),
            'activity_window' => __('Activity window (minutes)', 'wc-safe-backup'),
            'retention_count' => __('Retention count', 'wc-safe-backup'),
            'include_uploads' => __('Include uploads folder', 'wc-safe-backup'),
            'include_plugins_themes' => __('Include active plugins/themes', 'wc-safe-backup'),
            'enable_email' => __('Enable email alerts', 'wc-safe-backup'),
            'alert_email' => __('Alert email address', 'wc-safe-backup'),
            'use_system_cron' => __('Use system cron', 'wc-safe-backup'),
            'lock_ttl' => __('Lock expiry (minutes)', 'wc-safe-backup'),
            'min_dump_size_kb' => __('Minimum DB dump size (KB)', 'wc-safe-backup'),
            'cleanup_on_uninstall' => __('Clean data on uninstall', 'wc-safe-backup'),
        );

        foreach ($fields as $key => $label) {
            add_settings_field($key, $label, array($this, 'field_' . $key), 'wcsb_settings', 'wcsb_main');
        }
    }

    public function sanitize($input)
    {
        $output = array();
        $output['enabled'] = !empty($input['enabled']) ? 1 : 0;
        $output['window_start'] = isset($input['window_start']) ? sanitize_text_field($input['window_start']) : '01:00';
        $output['window_end'] = isset($input['window_end']) ? sanitize_text_field($input['window_end']) : '05:00';
        $output['activity_threshold'] = isset($input['activity_threshold']) ? absint($input['activity_threshold']) : 5;
        $output['activity_window'] = isset($input['activity_window']) ? absint($input['activity_window']) : 10;
        $output['retention_count'] = isset($input['retention_count']) ? absint($input['retention_count']) : 5;
        $output['include_uploads'] = !empty($input['include_uploads']) ? 1 : 0;
        $output['include_plugins_themes'] = !empty($input['include_plugins_themes']) ? 1 : 0;
        $output['enable_email'] = !empty($input['enable_email']) ? 1 : 0;
        $output['alert_email'] = isset($input['alert_email']) ? sanitize_email($input['alert_email']) : '';
        $output['use_system_cron'] = !empty($input['use_system_cron']) ? 1 : 0;
        $output['lock_ttl'] = isset($input['lock_ttl']) ? max(5, absint($input['lock_ttl'])) : 30;
        $output['min_dump_size_kb'] = isset($input['min_dump_size_kb']) ? max(10, absint($input['min_dump_size_kb'])) : 50;
        $output['cleanup_on_uninstall'] = !empty($input['cleanup_on_uninstall']) ? 1 : 0;

        Plugin::maybe_schedule_event();
        return $output;
    }

    public function render_page()
    {
        if (!current_user_can('manage_woocommerce')) {
            return;
        }

        $tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])) : 'overview';
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        $token = get_option(Plugin::OPTION_TOKEN);

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('WC Safe Backup', 'wc-safe-backup') . '</h1>';
        echo '<h2 class="nav-tab-wrapper">';
        $this->tab_link('overview', $tab, __('Overview', 'wc-safe-backup'));
        $this->tab_link('settings', $tab, __('Settings', 'wc-safe-backup'));
        $this->tab_link('backups', $tab, __('Backups', 'wc-safe-backup'));
        $this->tab_link('restore', $tab, __('Restore', 'wc-safe-backup'));
        $this->tab_link('logs', $tab, __('Logs', 'wc-safe-backup'));
        echo '</h2>';

        if ($tab === 'settings') {
            echo '<form method="post" action="options.php">';
            settings_fields('wcsb_settings');
            do_settings_sections('wcsb_settings');
            submit_button();
            echo '</form>';

            if (!empty($settings['use_system_cron'])) {
                echo '<h3>' . esc_html__('System Cron Instructions', 'wc-safe-backup') . '</h3>';
                echo '<p>' . esc_html__('Use a system cron job to call this URL:', 'wc-safe-backup') . '</p>';
                echo '<code>' . esc_url(admin_url('admin-post.php?action=wc_safe_backup_run&token=' . $token)) . '</code>';
            }
        } elseif ($tab === 'backups') {
            $this->render_backups_tab();
        } elseif ($tab === 'restore') {
            $this->render_restore_tab();
        } elseif ($tab === 'logs') {
            $this->render_logs_tab();
        } else {
            $this->render_overview_tab();
        }

        echo '</div>';
    }

    private function tab_link($slug, $active, $label)
    {
        $class = $slug === $active ? 'nav-tab nav-tab-active' : 'nav-tab';
        $url = admin_url('admin.php?page=wc-safe-backup&tab=' . $slug);
        echo '<a class="' . esc_attr($class) . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    private function render_overview_tab()
    {
        $last = get_option('wcsb_last_backup');
        $last_label = $last ? esc_html($last) : esc_html__('No backups yet.', 'wc-safe-backup');
        $run_url = wp_nonce_url(admin_url('admin-post.php?action=wcsb_run_now'), 'wcsb_run_now');

        echo '<p>' . esc_html__('Status: Ready', 'wc-safe-backup') . '</p>';
        echo '<p>' . esc_html__('Last backup:', 'wc-safe-backup') . ' ' . $last_label . '</p>';
        echo '<p><a class="button button-primary" href="' . esc_url($run_url) . '">' . esc_html__('Run Backup Now', 'wc-safe-backup') . '</a></p>';
    }

    private function render_backups_tab()
    {
        $backups = $this->list_backups();
        echo '<h3>' . esc_html__('Available Backups', 'wc-safe-backup') . '</h3>';

        if (empty($backups)) {
            echo '<p>' . esc_html__('No backups found.', 'wc-safe-backup') . '</p>';
            return;
        }

        echo '<table class="widefat">';
        echo '<thead><tr><th>' . esc_html__('File', 'wc-safe-backup') . '</th><th>' . esc_html__('Size', 'wc-safe-backup') . '</th><th>' . esc_html__('Actions', 'wc-safe-backup') . '</th></tr></thead><tbody>';
        foreach ($backups as $file) {
            $download_url = wp_nonce_url(admin_url('admin-post.php?action=wcsb_download_backup&file=' . rawurlencode(basename($file))), 'wcsb_download_backup');
            $delete_url = wp_nonce_url(admin_url('admin-post.php?action=wcsb_delete_backup&file=' . rawurlencode(basename($file))), 'wcsb_delete_backup');
            echo '<tr>';
            echo '<td>' . esc_html(basename($file)) . '</td>';
            echo '<td>' . esc_html(size_format(filesize($file))) . '</td>';
            echo '<td><a href="' . esc_url($download_url) . '">' . esc_html__('Download', 'wc-safe-backup') . '</a> | <a href="' . esc_url($delete_url) . '">' . esc_html__('Delete', 'wc-safe-backup') . '</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    private function render_restore_tab()
    {
        $wizard = new \WCSB\Restore\Wizard();
        $wizard->render_page();
    }

    private function render_logs_tab()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_safe_backup_logs';
        $rows = $wpdb->get_results("SELECT * FROM {$table} ORDER BY id DESC LIMIT 50");

        echo '<h3>' . esc_html__('Recent Logs', 'wc-safe-backup') . '</h3>';
        if (empty($rows)) {
            echo '<p>' . esc_html__('No logs yet.', 'wc-safe-backup') . '</p>';
            return;
        }

        echo '<table class="widefat">';
        echo '<thead><tr><th>' . esc_html__('Time', 'wc-safe-backup') . '</th><th>' . esc_html__('Level', 'wc-safe-backup') . '</th><th>' . esc_html__('Message', 'wc-safe-backup') . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            echo '<td>' . esc_html($row->ts) . '</td>';
            echo '<td>' . esc_html($row->level) . '</td>';
            echo '<td>' . esc_html($row->message) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
    }

    public function field_enabled()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="checkbox" name="%s[enabled]" value="1" %s />', esc_attr(Plugin::OPTION_SETTINGS), checked(1, $settings['enabled'] ?? 0, false));
    }

    public function field_window_start()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="time" name="%s[window_start]" value="%s" />', esc_attr(Plugin::OPTION_SETTINGS), esc_attr($settings['window_start'] ?? '01:00'));
    }

    public function field_window_end()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="time" name="%s[window_end]" value="%s" />', esc_attr(Plugin::OPTION_SETTINGS), esc_attr($settings['window_end'] ?? '05:00'));
    }

    public function field_activity_threshold()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="number" min="0" name="%s[activity_threshold]" value="%d" />', esc_attr(Plugin::OPTION_SETTINGS), intval($settings['activity_threshold'] ?? 5));
    }

    public function field_activity_window()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="number" min="1" name="%s[activity_window]" value="%d" />', esc_attr(Plugin::OPTION_SETTINGS), intval($settings['activity_window'] ?? 10));
    }

    public function field_retention_count()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="number" min="1" name="%s[retention_count]" value="%d" />', esc_attr(Plugin::OPTION_SETTINGS), intval($settings['retention_count'] ?? 5));
    }

    public function field_include_uploads()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="checkbox" name="%s[include_uploads]" value="1" %s />', esc_attr(Plugin::OPTION_SETTINGS), checked(1, $settings['include_uploads'] ?? 0, false));
    }

    public function field_include_plugins_themes()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="checkbox" name="%s[include_plugins_themes]" value="1" %s />', esc_attr(Plugin::OPTION_SETTINGS), checked(1, $settings['include_plugins_themes'] ?? 0, false));
    }

    public function field_enable_email()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="checkbox" name="%s[enable_email]" value="1" %s />', esc_attr(Plugin::OPTION_SETTINGS), checked(1, $settings['enable_email'] ?? 0, false));
    }

    public function field_alert_email()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="email" name="%s[alert_email]" value="%s" class="regular-text" />', esc_attr(Plugin::OPTION_SETTINGS), esc_attr($settings['alert_email'] ?? get_option('admin_email')));
    }

    public function field_use_system_cron()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="checkbox" name="%s[use_system_cron]" value="1" %s />', esc_attr(Plugin::OPTION_SETTINGS), checked(1, $settings['use_system_cron'] ?? 0, false));
        echo '<p class="description">' . esc_html__('If enabled, WP-Cron scheduling is disabled and you must call the secure URL via system cron.', 'wc-safe-backup') . '</p>';
    }

    public function field_lock_ttl()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="number" min="5" name="%s[lock_ttl]" value="%d" />', esc_attr(Plugin::OPTION_SETTINGS), intval($settings['lock_ttl'] ?? 30));
    }

    public function field_min_dump_size_kb()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="number" min="10" name="%s[min_dump_size_kb]" value="%d" />', esc_attr(Plugin::OPTION_SETTINGS), intval($settings['min_dump_size_kb'] ?? 50));
    }

    public function field_cleanup_on_uninstall()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        printf('<input type="checkbox" name="%s[cleanup_on_uninstall]" value="1" %s />', esc_attr(Plugin::OPTION_SETTINGS), checked(1, $settings['cleanup_on_uninstall'] ?? 0, false));
        echo '<p class="description">' . esc_html__('Remove plugin data and logs when uninstalling.', 'wc-safe-backup') . '</p>';
    }

    private function list_backups()
    {
        $uploads = wp_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        if (!file_exists($dir)) {
            return array();
        }
        $files = glob($dir . '/wcsb-backup-*.zip');
        if (!$files) {
            return array();
        }
        rsort($files);
        return $files;
    }

    public function handle_run_now()
    {
        check_admin_referer('wcsb_run_now');
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Permission denied.', 'wc-safe-backup'));
        }

        $runner = new Runner();
        $runner->run('manual');
        wp_safe_redirect(admin_url('admin.php?page=wc-safe-backup&tab=overview'));
        exit;
    }

    public function handle_delete_backup()
    {
        check_admin_referer('wcsb_delete_backup');
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Permission denied.', 'wc-safe-backup'));
        }

        $file = isset($_GET['file']) ? sanitize_file_name(wp_unslash($_GET['file'])) : '';
        if ($file) {
            $uploads = wp_upload_dir();
            $path = trailingslashit($uploads['basedir']) . 'wc-safe-backup/' . $file;
            if (file_exists($path)) {
                unlink($path);
                Logger::log('info', 'Backup deleted', array('file' => $file), 'cleanup');
            }
        }
        wp_safe_redirect(admin_url('admin.php?page=wc-safe-backup&tab=backups'));
        exit;
    }

    public function handle_download_backup()
    {
        check_admin_referer('wcsb_download_backup');
        if (!current_user_can('manage_woocommerce')) {
            wp_die(__('Permission denied.', 'wc-safe-backup'));
        }

        $file = isset($_GET['file']) ? sanitize_file_name(wp_unslash($_GET['file'])) : '';
        $uploads = wp_upload_dir();
        $path = trailingslashit($uploads['basedir']) . 'wc-safe-backup/' . $file;
        if (!$file || !file_exists($path)) {
            wp_die(__('File not found.', 'wc-safe-backup'));
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
}
