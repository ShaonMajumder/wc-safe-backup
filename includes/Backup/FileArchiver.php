<?php
namespace WCSB\Backup;

use WCSB\Logger;

class FileArchiver
{
    public function create_archive($path, $settings)
    {
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            Logger::log('error', 'Unable to open files zip', array('path' => $path), 'file_archive');
            return false;
        }

        $base = wp_normalize_path(WP_CONTENT_DIR);

        if (!empty($settings['include_uploads'])) {
            $uploads = wp_upload_dir();
            $upload_dir = wp_normalize_path($uploads['basedir']);
            $this->add_path($zip, $upload_dir, $base);
        }

        if (!empty($settings['include_plugins_themes'])) {
            $plugins = (array) get_option('active_plugins', array());
            foreach ($plugins as $plugin_file) {
                $plugin_path = wp_normalize_path(WP_PLUGIN_DIR . '/' . dirname($plugin_file));
                if (is_dir($plugin_path)) {
                    $this->add_path($zip, $plugin_path, $base);
                }
            }

            $theme_paths = array_unique(array(
                wp_normalize_path(get_stylesheet_directory()),
                wp_normalize_path(get_template_directory()),
            ));
            foreach ($theme_paths as $theme_path) {
                if (is_dir($theme_path)) {
                    $this->add_path($zip, $theme_path, $base);
                }
            }
        }

        $zip->close();

        $verify = new \ZipArchive();
        if ($verify->open($path) !== true) {
            Logger::log('error', 'Unable to verify files zip', array('path' => $path), 'file_archive');
            return false;
        }
        $count = $verify->numFiles;
        $verify->close();

        if ($count < 1) {
            Logger::log('warning', 'Files zip is empty', array('path' => $path), 'file_archive');
        }
        return true;
    }

    private function add_path($zip, $path, $base)
    {
        $path = wp_normalize_path($path);
        if (!file_exists($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                continue;
            }
            $file_path = wp_normalize_path($file->getPathname());
            $relative = ltrim(str_replace($base, '', $file_path), '/');
            $zip->addFile($file_path, $relative);
        }
    }
}
