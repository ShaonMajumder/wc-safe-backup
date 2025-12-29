<?php
namespace WCSB;

class Logger
{
    public static function log($level, $message, $context = array(), $label = 'unknown')
    {
        global $wpdb;

        $uploads = wp_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        if (!file_exists($dir)) {
            wp_mkdir_p($dir);
        }

        $line = sprintf(
            "[%s] %s: %s | %s\n",
            gmdate('c'),
            strtoupper($level),
            $message,
            wp_json_encode($context)
        );
        $log_file = trailingslashit($dir) . 'wcsb.log';
        file_put_contents($log_file, $line, FILE_APPEND);

        $table = $wpdb->prefix . 'wc_safe_backup_logs';
        $wpdb->insert(
            $table,
            array(
                'ts' => current_time('mysql'),
                'level' => $level,
                'message' => $message,
                'context_json' => wp_json_encode($context),
                'label' => $label,
            ),
            array('%s', '%s', '%s', '%s', '%s')
        );
    }

    public static function alert($subject, $message)
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        if (empty($settings['enable_email'])) {
            return;
        }
        $email = !empty($settings['alert_email']) ? $settings['alert_email'] : get_option('admin_email');
        wp_mail($email, $subject, $message);
    }

    public static function create_table()
    {
        global $wpdb;
        $table = $wpdb->prefix . 'wc_safe_backup_logs';
        $charset = $wpdb->get_charset_collate();

        $sql = "CREATE TABLE IF NOT EXISTS {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ts DATETIME NOT NULL,
            level VARCHAR(20) NOT NULL,
            message TEXT NOT NULL,
            context_json LONGTEXT NULL,
            label VARCHAR(30) NOT NULL,
            PRIMARY KEY (id),
            KEY level (level),
            KEY ts (ts)
        ) {$charset};";

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }
}
