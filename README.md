# WC Safe Backup

WC Safe Backup is a lightweight, shared-hosting friendly backup plugin for WooCommerce stores. It focuses on safe scheduling, predictable off-peak runs, and simple restore workflows without requiring shell access or external services.

## Problem Statement

Shared hosting WooCommerce backups often fail due to timeouts, memory limits, and peak traffic. WC Safe Backup is built to run inside cPanel environments and adds guardrails so backups defer when stores are busy or resources are tight.

## Features

- Off-peak backup window with activity-based deferral
- WP-Cron scheduling or system cron mode with secure token URL
- Database export using PHP (no mysqldump), table-by-table, chunked rows
- Optional file archive of uploads and active plugins/themes
- Integrity checks: zip validation, checksums, manifest for large archives
- Retention policy to keep the last N backups
- Incremental retry per pipeline step (db_dump, file_archive, zip_package, finalize)
- Restore wizard with step-based resume
- Logging to file + database table, with email alerts for failures

## Designed for cPanel/Shared Hosting

- No shell access required
- Avoids heavy system calls
- Defers runs when memory or execution time is too tight
- Respects off-peak windows to avoid impact on customers

## Limitations

- Not designed for very large stores or multi-GB databases
- File restores are limited to uploads/plugins/themes
- For high-scale stores, use server-level backups or managed hosting

## Installation

1. Upload the `wc-safe-backup` folder to `wp-content/plugins/`.
2. Activate the plugin in WordPress.
3. Go to WooCommerce -> WC Safe Backup and configure settings.

## Scheduling

### Recommended: System Cron

Add a system cron job (recommended on shared hosting):

```cron
*/15 * * * * /usr/bin/curl -s "https://example.com/wp-admin/admin-post.php?action=wc_safe_backup_run&token=YOUR_TOKEN"
```

The secure token is shown on the Settings tab when “Use system cron” is enabled.

### WP-Cron Fallback

If you cannot use system cron, leave “Use system cron” unchecked. WP-Cron will schedule an hourly event and defer based on activity/pressure guards.

## Security Notes

- The cron endpoint is protected by a token.
- Admin actions use nonces.
- Backups are stored under `wp-content/uploads/wc-safe-backup/`.
- Consider adding a `.htaccess` deny rule if your host allows it.

## Demo / Testing

- Use a staging site or local WP install.
- Run “Run Backup Now” from the Overview tab.
- Download a backup and test the restore wizard on a fresh copy.

## Screenshots (Placeholders)

1. Overview tab
2. Settings tab
3. Backups list
4. Restore wizard
5. Logs table

## Changelog

See `CHANGELOG.md`.

## Roadmap

- Optional remote storage (S3, Google Drive)
- WP-CLI integration
- Incremental diffs for large stores

## License

GPL-2.0-or-later

## 👨‍💻 Built & Maintained By

👔 Ready to join a team building high-impact systems
📨 Let’s connect for backend, DevOps, or system design roles
**Shaon Majumder**  
Senior Software Engineer  
Open source contributor | Laravel ecosystem expert | System design advocate  
🔗 [LinkedIn](https://linkedin.com/in/shaonmajumder) • [Portfolio](http://shaonresume.netlify.app/)
