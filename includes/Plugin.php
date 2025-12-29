<?php
namespace WCSB;

use WCSB\Admin\Settings;
use WCSB\Backup\Runner;
use WCSB\Restore\Wizard;

class Plugin
{
    const OPTION_SETTINGS = 'wcsb_settings';
    const OPTION_STATE = 'wcsb_backup_state';
    const OPTION_RESTORE_STATE = 'wcsb_restore_state';
    const OPTION_LOCK = 'wcsb_lock';
    const OPTION_TOKEN = 'wcsb_cron_token';

    public function init()
    {
        $settings = new Settings();
        $settings->init();

        $runner = new Runner();
        add_action('wc_safe_backup_run', array($runner, 'run'));

        $wizard = new Wizard();
        $wizard->init();

        add_action('admin_post_wc_safe_backup_run', array($this, 'handle_cron_request'));
        add_action('admin_post_nopriv_wc_safe_backup_run', array($this, 'handle_cron_request'));
    }

    public static function activate()
    {
        self::ensure_settings();
        self::ensure_token();
        Logger::create_table();
        self::maybe_schedule_event();
    }

    public static function deactivate()
    {
        wp_clear_scheduled_hook('wc_safe_backup_run');
    }

    public static function ensure_settings()
    {
        $defaults = array(
            'enabled' => 1,
            'window_start' => '01:00',
            'window_end' => '05:00',
            'activity_threshold' => 5,
            'activity_window' => 10,
            'retention_count' => 5,
            'include_uploads' => 1,
            'include_plugins_themes' => 0,
            'enable_email' => 0,
            'alert_email' => get_option('admin_email'),
            'use_system_cron' => 0,
            'lock_ttl' => 30,
            'min_dump_size_kb' => 50,
            'cleanup_on_uninstall' => 0,
        );

        $existing = get_option(self::OPTION_SETTINGS, array());
        if (empty($existing)) {
            update_option(self::OPTION_SETTINGS, $defaults);
            return;
        }

        $merged = wp_parse_args($existing, $defaults);
        update_option(self::OPTION_SETTINGS, $merged);
    }

    public static function ensure_token()
    {
        $token = get_option(self::OPTION_TOKEN);
        if (!$token) {
            $token = wp_generate_password(24, false, false);
            update_option(self::OPTION_TOKEN, $token);
        }
    }

    public static function maybe_schedule_event()
    {
        $settings = get_option(self::OPTION_SETTINGS, array());
        if (!empty($settings['use_system_cron'])) {
            wp_clear_scheduled_hook('wc_safe_backup_run');
            return;
        }

        if (!wp_next_scheduled('wc_safe_backup_run')) {
            wp_schedule_event(time() + 300, 'hourly', 'wc_safe_backup_run');
        }
    }

    public function handle_cron_request()
    {
        $token = isset($_GET['token']) ? sanitize_text_field(wp_unslash($_GET['token'])) : '';
        $saved = get_option(self::OPTION_TOKEN);
        if (!$token || !hash_equals($saved, $token)) {
            wp_die(__('Invalid token.', 'wc-safe-backup'), 403);
        }

        $runner = new Runner();
        $runner->run('system_cron');
        wp_die(__('Backup triggered.', 'wc-safe-backup'));
    }
}
