<?php
namespace WCSB\Backup;

use WCSB\Logger;

class DbDumper
{
    public function dump($path, $settings)
    {
        global $wpdb;

        $tables = $this->get_tables();
        if (empty($tables)) {
            Logger::log('error', 'No tables found for export', array(), 'db_dump');
            return false;
        }

        $expected = $this->expected_tables();
        $missing = array_diff($expected, $tables);
        if (!empty($missing)) {
            Logger::log('warning', 'Some expected tables missing', array('missing' => $missing), 'db_dump');
        }

        $handle = fopen($path, 'w');
        if (!$handle) {
            Logger::log('error', 'Unable to open dump file', array('path' => $path), 'permissions');
            return false;
        }

        fwrite($handle, "-- WC Safe Backup SQL Dump\n");
        fwrite($handle, "-- Generated: " . gmdate('c') . "\n\n");
        foreach ($tables as $table) {
            $create = $wpdb->get_row("SHOW CREATE TABLE `{$table}`", ARRAY_N);
            if (!$create) {
                Logger::log('warning', 'Skipping table, create statement missing', array('table' => $table), 'db_dump');
                continue;
            }

            fwrite($handle, "DROP TABLE IF EXISTS `{$table}`;\n");
            fwrite($handle, $create[1] . ";\n\n");

            $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
            $offset = 0;
            $chunk = 500;

            while ($offset < $total) {
                $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM `{$table}` LIMIT %d OFFSET %d", $chunk, $offset), ARRAY_A);
                if (empty($rows)) {
                    break;
                }

                foreach ($rows as $row) {
                    $columns = array();
                    $values = array();
                    foreach ($row as $col => $val) {
                        $columns[] = "`{$col}`";
                        if (is_null($val)) {
                            $values[] = 'NULL';
                        } else {
                            $values[] = "'" . esc_sql($val) . "'";
                        }
                    }
                    $line = "INSERT INTO `{$table}` (" . implode(',', $columns) . ") VALUES (" . implode(',', $values) . ");\n";
                    fwrite($handle, $line);
                }

                $offset += $chunk;
            }

            fwrite($handle, "\n");
        }

        fclose($handle);

        $min_size = isset($settings['min_dump_size_kb']) ? (int) $settings['min_dump_size_kb'] : 50;
        $size = filesize($path);
        if ($size < ($min_size * 1024)) {
            Logger::log('warning', 'Dump size below expected minimum', array('size' => $size), 'db_dump');
        }

        $this->row_sanity_check();

        return true;
    }

    private function get_tables()
    {
        global $wpdb;
        return $wpdb->get_col("SHOW TABLES LIKE '{$wpdb->prefix}%'" );
    }

    private function expected_tables()
    {
        global $wpdb;
        $tables = array(
            $wpdb->prefix . 'posts',
            $wpdb->prefix . 'postmeta',
            $wpdb->prefix . 'woocommerce_order_items',
            $wpdb->prefix . 'woocommerce_order_itemmeta',
            $wpdb->prefix . 'woocommerce_sessions',
            $wpdb->prefix . 'woocommerce_api_keys',
            $wpdb->prefix . 'woocommerce_attribute_taxonomies',
            $wpdb->prefix . 'wc_order_stats',
            $wpdb->prefix . 'wc_order_product_lookup',
            $wpdb->prefix . 'wc_order_tax_lookup',
            $wpdb->prefix . 'wc_order_coupon_lookup',
        );

        if (class_exists('Automattic\\WooCommerce\\Utilities\\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $tables[] = $wpdb->prefix . 'wc_orders';
            $tables[] = $wpdb->prefix . 'wc_order_addresses';
            $tables[] = $wpdb->prefix . 'wc_order_operational_data';
            $tables[] = $wpdb->prefix . 'wc_orders_meta';
        }

        return $tables;
    }

    private function row_sanity_check()
    {
        global $wpdb;
        $checks = array(
            $wpdb->prefix . 'posts',
            $wpdb->prefix . 'woocommerce_order_items',
        );
        foreach ($checks as $table) {
            $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM `{$table}`");
            if ($count === 0) {
                Logger::log('warning', 'Row count is zero for key table', array('table' => $table), 'db_dump');
            }
        }
    }
}
