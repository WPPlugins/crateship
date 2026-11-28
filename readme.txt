=== Crateship ===
Contributors: nswpuser
Tags: migration, backup, export, import, clone
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Move a WordPress site to a new host, domain or database prefix. Export the database, plugins, themes and uploads into one package and import it elsewhere.

== Description ==

Crateship exports your site into a single package and imports it on another WordPress site. It is built for the cases that usually break migrations: a different **table prefix**, a different **site URL**, large files and strict hosts.

**What you get**

* One-click export of the database, plugins, themes and uploads.
* Import with automatic **table-prefix rewrite** (for example `EHrxa_` to `wp_`), including user roles and capabilities.
* **Serialization-safe URL replacement** across all tables, so widgets, theme options and page-builder data keep working. `siteurl` and `home` are updated for you.
* **Chunked uploads** sized from your server's PHP limits, so a large package uploads even when the host allows only 2 MB per request. Failed chunks are retried automatically.
* A **backup of your current database is taken before every import**.
* Resumable, step-by-step processing for big sites.
* Works on PHP 7.4 to 8.5.

**What is in a package**

* `database.sql` with only the tables that use your site's table prefix.
* `manifest.json` with the source prefix and URLs.
* `plugins/`, `themes/` and `uploads/` with relative paths. WordPress core files are never included.

**Optional Pro add-on**

A separate add-on, Crateship Pro, adds scheduled database backups with retention. The free plugin is fully functional on its own and contains no locked features.

== Installation ==

1. Upload the plugin folder to `/wp-content/plugins/`, or install it from the Plugins screen.
2. Activate it. A Crateship menu appears in the admin.
3. To move a site: open **Crateship > Export** on the old site and download the package.
4. On the new site, install Crateship, open **Crateship > Import**, choose the package and start the import.

== Frequently Asked Questions ==

= Do the source and destination need the same table prefix? =

No. The import renames the prefix in the database package and in the prefixed user meta keys and roles.

= Do the source and destination need the same URL? =

No. URLs from the package are replaced with the destination URLs everywhere, including inside serialized data.

= Is my current database kept safe during an import? =

Yes. A SQL backup of your current tables is written to a protected folder in your uploads folder before anything is changed. MySQL cannot roll back table creation, so that backup is your safety net.

= Where are temporary files and backups stored? =

In a protected folder at `uploads/crateship/` followed by a site-specific suffix, which is never included in an export. They are outside the plugin folder, so plugin updates do not delete them.

= What is the largest site I can move? =

There is no built-in limit. Uploads are chunked. You need free disk space of roughly two to three times the package size, and your host's time limits for unpacking and database import still apply.

= Does it support multisite? =

Not yet.

== Privacy ==

Crateship does not collect data, set cookies or contact external servers. Packages and backups stay on your own server.

== Changelog ==

= 1.0.0 =
* Table-prefix rewrite on import, including usermeta keys and roles.
* Serialization-safe URL replacement and siteurl/home update.
* manifest.json in every package; only this site's tables and plugins, themes and uploads are exported.
* Server-sized upload chunks with retries; no more 2 MB package limit.
* Backup of the destination database before import.
* Data folder moved out of the plugin directory.
* Fixed corruption of line breaks and spacing inside imported text.
* Compatible with PHP 7.4 to 8.5.

== Upgrade Notice ==

= 1.0.0 =
First stable release.
