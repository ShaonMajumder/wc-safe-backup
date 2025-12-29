<?php
namespace WCSB\Backup;

use WCSB\Logger;
use WCSB\Plugin;

class Runner
{
    public function run($source = 'cron')
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        if (empty($settings['enabled'])) {
            return;
        }

        if (!$this->acquire_lock()) {
            Logger::log('warning', 'Backup skipped due to existing lock', array('source' => $source), 'lock');
            return;
        }

        try {
            if (!$this->within_window($settings['window_start'], $settings['window_end'])) {
                $this->defer('Outside off-peak window');
                return;
            }

            $activity = $this->recent_order_count((int) $settings['activity_window']);
            if ($activity > (int) $settings['activity_threshold']) {
                $this->defer('Recent order activity above threshold');
                return;
            }

            if ($this->is_resource_tight()) {
                $this->defer('Resource constraints detected');
                return;
            }

            $state = get_option(Plugin::OPTION_STATE, array());
            if (!empty($state) && isset($state['step']) && isset($state['retry']) && $state['retry'] < 3) {
                $result = $this->resume_state($state, $settings);
            } else {
                $result = $this->run_pipeline($settings);
            }

            if ($result === true) {
                update_option('wcsb_last_backup', current_time('mysql'));
                Logger::log('info', 'Backup completed', array('source' => $source), 'backup');
            }
        } catch (\Exception $e) {
            Logger::log('error', 'Backup failed with exception', array('error' => $e->getMessage()), 'backup');
            Logger::alert('WC Safe Backup failed', $e->getMessage());
        } finally {
            $this->release_lock();
        }
    }

    private function acquire_lock()
    {
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        $ttl = isset($settings['lock_ttl']) ? (int) $settings['lock_ttl'] : 30;
        $lock = get_option(Plugin::OPTION_LOCK);
        $now = time();
        if (!empty($lock) && isset($lock['ts']) && ($now - (int) $lock['ts']) < ($ttl * 60)) {
            return false;
        }
        update_option(Plugin::OPTION_LOCK, array('ts' => $now));
        return true;
    }

    private function release_lock()
    {
        delete_option(Plugin::OPTION_LOCK);
    }

    private function within_window($start, $end)
    {
        $now = current_time('H:i');
        list($sh, $sm) = array_map('intval', explode(':', $start));
        list($eh, $em) = array_map('intval', explode(':', $end));
        list($nh, $nm) = array_map('intval', explode(':', $now));

        $start_min = ($sh * 60) + $sm;
        $end_min = ($eh * 60) + $em;
        $now_min = ($nh * 60) + $nm;

        if ($start_min === $end_min) {
            return true;
        }

        if ($start_min < $end_min) {
            return ($now_min >= $start_min && $now_min <= $end_min);
        }
        return ($now_min >= $start_min || $now_min <= $end_min);
    }

    private function recent_order_count($minutes)
    {
        if (!function_exists('wc_get_orders')) {
            return 0;
        }

        $after = gmdate('Y-m-d H:i:s', time() - ($minutes * 60));
        $query = new \WC_Order_Query(
            array(
                'limit' => 1,
                'return' => 'ids',
                'paginate' => true,
                'date_created' => '>' . $after,
            )
        );
        $result = $query->get_orders();
        if (is_object($result) && isset($result->total)) {
            return (int) $result->total;
        }
        if (is_array($result)) {
            return count($result);
        }
        return 0;
    }

    private function is_resource_tight()
    {
        $uploads = wp_upload_dir();
        $free = @disk_free_space($uploads['basedir']);
        if ($free !== false && $free < (200 * 1024 * 1024)) {
            Logger::log('warning', 'Low disk space detected', array('free_bytes' => $free), 'disk_space');
            Logger::alert('WC Safe Backup low disk space', 'Free space is below 200MB.');
            return true;
        }

        $limit = $this->memory_limit_bytes();
        if ($limit > 0) {
            $usage = memory_get_usage(true);
            if ($usage / $limit > 0.85) {
                Logger::log('warning', 'Memory usage high', array('usage' => $usage, 'limit' => $limit), 'resources');
                return true;
            }
        }
        $max_time = (int) ini_get('max_execution_time');
        if ($max_time > 0 && $max_time < 60) {
            Logger::log('warning', 'Execution time limit low', array('max_execution_time' => $max_time), 'resources');
            return true;
        }
        return false;
    }

    private function memory_limit_bytes()
    {
        $limit = ini_get('memory_limit');
        if ($limit === '-1') {
            return -1;
        }
        $unit = strtolower(substr($limit, -1));
        $bytes = (int) $limit;
        switch ($unit) {
            case 'g':
                $bytes *= 1024;
            case 'm':
                $bytes *= 1024;
            case 'k':
                $bytes *= 1024;
        }
        return $bytes;
    }

    private function defer($reason)
    {
        Logger::log('info', 'Backup deferred', array('reason' => $reason), 'defer');
        $settings = get_option(Plugin::OPTION_SETTINGS, array());
        if (empty($settings['use_system_cron'])) {
            wp_schedule_single_event(time() + 900, 'wc_safe_backup_run');
        }
    }

    private function run_pipeline($settings)
    {
        $id = gmdate('Ymd-His');
        $uploads = wp_upload_dir();
        $base_dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        if (!file_exists($base_dir)) {
            wp_mkdir_p($base_dir);
        }

        $state = array(
            'id' => $id,
            'step' => 'db_dump',
            'retry' => 0,
            'paths' => array(),
        );

        return $this->resume_state($state, $settings);
    }

    private function resume_state($state, $settings)
    {
        $base_dir = $this->ensure_base_dir();
        $paths = isset($state['paths']) ? $state['paths'] : array();
        $id = $state['id'];
        $retry = (int) $state['retry'];

        if (empty($paths['db'])) {
            $paths['db'] = trailingslashit($base_dir) . 'wcsb-db-' . $id . '.sql';
        }
        if (empty($paths['files'])) {
            $paths['files'] = trailingslashit($base_dir) . 'wcsb-files-' . $id . '.zip';
        }
        if (empty($paths['final'])) {
            $paths['final'] = trailingslashit($base_dir) . 'wcsb-backup-' . $id . '.zip';
        }

        $state['paths'] = $paths;
        update_option(Plugin::OPTION_STATE, $state);

        try {
            if ($state['step'] === 'db_dump') {
                $dumper = new DbDumper();
                if (!$dumper->dump($paths['db'], $settings)) {
                    throw new \RuntimeException('DB dump failed');
                }
                $state['step'] = 'file_archive';
                $state['retry'] = 0;
                update_option(Plugin::OPTION_STATE, $state);
            }

            if ($state['step'] === 'file_archive') {
                if (!empty($settings['include_uploads']) || !empty($settings['include_plugins_themes'])) {
                    $archiver = new FileArchiver();
                    if (!$archiver->create_archive($paths['files'], $settings)) {
                        throw new \RuntimeException('File archive failed');
                    }
                }
                $state['step'] = 'zip_package';
                $state['retry'] = 0;
                update_option(Plugin::OPTION_STATE, $state);
            }

            if ($state['step'] === 'zip_package') {
                if (!$this->package($paths, $settings)) {
                    throw new \RuntimeException('Packaging failed');
                }
                $state['step'] = 'finalize';
                $state['retry'] = 0;
                update_option(Plugin::OPTION_STATE, $state);
            }

            if ($state['step'] === 'finalize') {
                $this->cleanup($paths, $settings);
                delete_option(Plugin::OPTION_STATE);
                return true;
            }
        } catch (\Exception $e) {
            $retry++;
            $state['retry'] = $retry;
            update_option(Plugin::OPTION_STATE, $state);
            Logger::log('error', 'Backup step failed', array('step' => $state['step'], 'error' => $e->getMessage()), 'backup');
            if ($retry >= 3) {
                Logger::alert('WC Safe Backup failed after retries', 'Backup failed at step: ' . $state['step']);
            }
        }

        return false;
    }

    private function ensure_base_dir()
    {
        $uploads = wp_upload_dir();
        $base_dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        if (!file_exists($base_dir)) {
            wp_mkdir_p($base_dir);
        }
        $htaccess = trailingslashit($base_dir) . '.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, "Deny from all\n");
        }
        return $base_dir;
    }

    private function package($paths, $settings)
    {
        $zip = new \ZipArchive();
        if ($zip->open($paths['final'], \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            Logger::log('error', 'Unable to open final zip', array('path' => $paths['final']), 'backup');
            return false;
        }

        $zip->addFile($paths['db'], basename($paths['db']));
        if (file_exists($paths['files'])) {
            $zip->addFile($paths['files'], basename($paths['files']));
        }

        $manifest = array(
            'db' => $this->file_manifest($paths['db']),
        );
        if (file_exists($paths['files'])) {
            $manifest['files'] = $this->file_manifest($paths['files']);
        }

        $manifest_file = $this->write_manifest($manifest, $paths['final']);
        $zip->addFile($manifest_file, 'manifest.json');

        $zip->close();

        if (!$this->verify_zip($paths['final'])) {
            Logger::log('error', 'Final zip verification failed', array('path' => $paths['final']), 'corruption');
            return false;
        }

        $this->write_checksums($paths, $manifest, $settings);
        @unlink($manifest_file);

        return true;
    }

    private function write_checksums($paths, $manifest, $settings)
    {
        $final_size = filesize($paths['final']);
        $checksum = array(
            'db' => hash_file('sha256', $paths['db']),
        );

        if ($final_size <= 200 * 1024 * 1024) {
            $checksum['archive'] = hash_file('sha256', $paths['final']);
        } else {
            $checksum['archive'] = 'skipped_large_file';
        }

        $checksum_path = str_replace('.zip', '-checksums.json', $paths['final']);
        file_put_contents($checksum_path, wp_json_encode($checksum));
    }

    private function file_manifest($path)
    {
        return array(
            'path' => basename($path),
            'size' => filesize($path),
            'mtime' => filemtime($path),
        );
    }

    private function write_manifest($manifest, $final_path)
    {
        $path = str_replace('.zip', '-manifest.json', $final_path);
        file_put_contents($path, wp_json_encode($manifest));
        return $path;
    }

    private function verify_zip($path)
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return false;
        }
        $count = $zip->numFiles;
        $zip->close();
        return $count > 0;
    }

    private function cleanup($paths, $settings)
    {
        if (file_exists($paths['db'])) {
            @unlink($paths['db']);
        }
        if (file_exists($paths['files'])) {
            @unlink($paths['files']);
        }
        $this->apply_retention((int) $settings['retention_count']);
        Logger::log('info', 'Backup finalized', array('file' => basename($paths['final'])), 'backup');
    }

    private function apply_retention($keep)
    {
        $uploads = wp_upload_dir();
        $dir = trailingslashit($uploads['basedir']) . 'wc-safe-backup';
        $files = glob($dir . '/wcsb-backup-*.zip');
        if (!$files || count($files) <= $keep) {
            return;
        }
        usort($files, function ($a, $b) {
            return filemtime($b) - filemtime($a);
        });
        $remove = array_slice($files, $keep);
        foreach ($remove as $file) {
            @unlink($file);
        }
    }
}
