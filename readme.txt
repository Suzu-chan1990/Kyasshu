=== Kyasshu ===
Contributors: saguya
Tags: cache, page cache, object cache, redis, brotli
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 2.10.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Static page cache served by nginx or Apache (HTML plus gzip, Brotli, zstd and dictionary copies), Redis object cache and preloader.

== Description ==

Kyasshu (キャッシュ, "cache") saves every page of your site as a finished HTML file, together with pre-compressed copies. The web server delivers these files straight from disk, so a cached page never starts PHP or touches the database.

Only Kyasshu's own preloader writes cache files. A normal visitor can never fill the cache with a broken, personal or half-loaded page.

= Cache engine =

* Cache files in the common layout `wp-content/cache/wp-rocket/<host>/<path>/index.html`, served by the web server
* Only the preloader writes cache files (secret token header); visitors are always served, never written
* Atomic writes (temp file + rename) with a lock per page: the web server never sees a half-written file
* Only real HTML with status 200 is cached; very short output (white screen, fatal error) and output that another plugin already compressed are skipped
* Tracking parameters (`utm_*`, `fbclid`, `gclid` …) are ignored; any other query string means a dynamic page and is not cached
* REST API, AJAX, search, 404, feeds and logged-in users are never cached
* Optional HTML minifier and URL exclusions

= Pre-compressed copies =

* `index.html_gzip` – gzip (PHP zlib, level 9; every copy is unpacked once and compared with the page before it is stored)
* `index.html_br` – Brotli quality 11 (PHP brotli extension or `brotli` command-line tool)
* `index.html_zst` – zstd level 19 (PHP zstd extension or `zstd` command-line tool)
* `index.html_dcb_<hash>` and `index.html_dcz_<hash>` – Brotli and zstd with the site's own compression dictionary (RFC 9842)

Every format is tested with a small sample compression, so it only counts if it really works for the PHP user. Without Brotli or zstd, Kyasshu still works with gzip.

= Compression dictionary (DCB / DCZ) =

With Compression Dictionary Transport the browser keeps a dictionary made from your own site. Header, navigation, footer and card markup are then almost free on every following page. Kyasshu builds the dictionary from cached pages and tunes it so its hash can be used directly as file suffix: no generated server configuration and no reload when the dictionary changes. Off by default. Browsers without dictionary support get zstd, Brotli or gzip.

= Redis object cache =

* Optional persistent object cache: Kyasshu installs its own drop-in (`wp-content/object-cache.php`) with one click and removes it again when switched off, deactivated or uninstalled
* Speeds up everything the page cache cannot serve: the admin, logged-in users, building pages for the preloader, WP-Cron and WP-CLI
* Key prefix per site set automatically from the site address (e.g. `example_com_3f9a`), so several sites can share one Redis without any setting; clearing only deletes this site's keys (SCAN + UNLINK, never FLUSHDB)
* "Redis is shared with other sites": Kyasshu finds keys of other sites in Redis, warns and switches the shared mode on by itself when you switch the object cache on; in shared mode every key expires after one day at the latest, so one site cannot fill the shared memory
* Full WordPress object cache API (multiple get/set/delete, flush_group, flush_runtime, global and non-persistent groups, multisite); counters (incr/decr) are atomic in Redis, so parallel requests never lose a step
* Connection by TCP, Unix socket or TLS, with ACL user and password
* If Redis is missing or goes away, WordPress simply runs without it – no white screen
* Another plugin's `object-cache.php` is never overwritten
* Settings via constants in `wp-config.php` (host, port, socket, TLS, user, password, database, prefix, maximum lifetime, emergency switch)
* Requires Redis 2.6+ (4.0+ recommended) and the PHP extension "redis"

= Purge and preload =

* Smart purge on save: the post, the home page, its term archives and its author archive are removed and warmed again shortly after
* Full flush removes all cache files and starts the preloader; the object cache is not touched (it has its own button)
* The preloader works through a queue in batches of 20 via WP-Cron (home page and optional sitemap)
* Hourly cleanup removes files older than the cache timeout

= Database tools =

* Autoload report: the 30 biggest options loaded on every request, with size and the plugin, must-use plugin or theme whose code uses them (found by searching the installed code; options of no installed plugin are marked as leftovers); switch autoloading off per option (value kept, every change can be undone); options WordPress needs are locked
* Orphaned data: post, comment, term and user meta of deleted objects and term relationships of deleted posts – analyse (read-only) and delete in batches
* Cleanup of revisions, old auto-drafts, spam comments and expired transients

= Frontend tweaks (each with its own switch) =

* Instant Page (bundled instant.page 5.2.0): preloads a link as soon as the pointer rests on it
* Native lazy load for content images, DNS prefetch, preload of local fonts
* Remove emoji scripts, wp-embed, oEmbed discovery links and XML-RPC; Heartbeat off in the frontend and throttled in the admin
* YouTube facade: a preview image instead of the player, the player loads on click
* Rendering CSS (content-visibility for posts), title-only search, no row counting for main queries, no 404 guessing – off for new installs

= Tools =

* Settings page with overview, format badges, server rules for nginx and Apache with the paths of your site filled in, and a log viewer
* Dashboard widget with status and "Clear cache"
* WP-CLI: `wp kyasshu flush`, `wp kyasshu gc`, `wp kyasshu warmup`

= Hooks =

* `do_action( 'kyasshu_flush' )` – clears the whole cache
* `do_action( 'kyasshu_purge_tree', $url )` – removes the cached page of `$url` and of every URL below it
* `do_action( 'kyasshu_warm_later', $url )` – the preloader fetches `$url` about a minute later
* Filters: `kyasshu_min_length`, `kyasshu_cli_timeout`, `kyasshu_preload_sslverify`, `kyasshu_preload_skip_url`, `kyasshu_dependent_urls`

== External services ==

Apart from the update check below, Kyasshu sends no data to any outside service. The preloader only requests pages of your own site.

= YouTube (only with the "YouTube facade" switch on) =

The facade replaces YouTube iframes in your post content with a preview image. Visitors' browsers load this image from YouTube's image server (i.ytimg.com) when the page is shown; this sends the visitor's IP address and the video ID to YouTube. The YouTube player (youtube.com/embed) is only loaded after the visitor clicks the image – the same request the original embed would have made right away.

* YouTube Terms of Service: https://www.youtube.com/t/terms
* Google Privacy Policy: https://policies.google.com/privacy

= GitHub (update checks of this GitHub edition) =

In the admin area, during WP-Cron and in WP-CLI the bundled Plugin Update Checker asks api.github.com for the latest release of Suzu-chan1990/Kyasshu and downloads the release ZIP when you update. It sends the site's request to GitHub (IP address, user agent); no site content is sent.

* GitHub Terms of Service: https://docs.github.com/site-policy/github-terms/github-terms-of-service
* GitHub Privacy Statement: https://docs.github.com/site-policy/privacy-policies/github-general-privacy-statement

= DNS prefetch (only with the "DNS prefetch" switch on) =

The pages contain `dns-prefetch` hints for www.youtube.com, i.ytimg.com and fonts.googleapis.com. A browser may then look up these host names in advance; no request is sent to the hosts themselves.

== Installation ==

1. Upload the `kyasshu` folder to `/wp-content/plugins/` or install the plugin from the plugin directory, and activate it.
2. Open **Kyasshu → Compression** and copy the server rules for nginx (into the `server { }` block, then `nginx -t` and reload) or Apache / LiteSpeed (into the `.htaccess` above `# BEGIN WordPress`).
3. Optional: enter your sitemap URL under **Preload**, then click **Clear cache** to fill the cache.

Without the server rules the cache files are written but not delivered.

== Frequently Asked Questions ==

= Why does the cache stay empty when I browse my site? =

Only the preloader writes cache files. Visitors and you yourself never do, so a page is cached after "Clear cache", after the preloader ran, after a post was saved (smart purge) or with `wp kyasshu warmup`.

= Do I need the brotli or zstd command-line tools? =

No. gzip always works with PHP's zlib. Brotli, zstd and the dictionary formats are added when the PHP extension or the command-line tool is available and PHP may start it (`proc_open()` or `exec()`). The overview shows which formats work on your server. If a tool is installed but shown as missing, switch on the debug mode and open the Compression tab: the log names the reason.

= Brotli or zstd is installed, but shown as missing =

Hover over the badge or look below the badges on the Compression tab: Kyasshu shows the reason. "Permission denied" on Ubuntu usually means the AppArmor profile of PHP-FPM does not allow starting the tool (the kernel log shows `apparmor="DENIED" ... name="/usr/bin/brotli"`). Allow both tools in `/etc/apparmor.d/local/php-fpm`:

`/usr/bin/brotli ixr,`
`/usr/bin/zstd ixr,`

and reload the profile with `apparmor_parser -r /etc/apparmor.d/php-fpm`. "ix" keeps the tools inside the PHP-FPM profile, so they get no more rights than PHP-FPM itself.

= Is a gzip copy ever served without its page? =

No. Since 2.9.0 the server rules only deliver a compressed copy when the plain `index.html` next to it exists, and every gzip copy is checked before it is stored.

= Do I need Redis? =

Only for the object cache. The page cache works without it. For the object cache you need a Redis (or Valkey) server, version 2.6 or newer (4.0 or newer recommended), and the PHP extension "redis" (phpredis); igbinary is used when available. The Object cache tab shows what is missing.

= Which Redis version is needed? =

Redis 2.6 or newer (Lua scripts for atomic counters); Redis 4.0 or newer is recommended, because Kyasshu deletes keys with UNLINK there and falls back to DEL on older versions. Valkey works the same way. PHP needs the extension "redis" (phpredis); igbinary is used when available.

= Is a shared Redis secure? =

The key prefixes keep the sites apart logically; they are no security boundary. Everybody who can reach the Redis server can read and change every key. For a Redis that other people or programs use: bind it to 127.0.0.1 or a Unix socket, give every site its own ACL user and password (KYASSHU_REDIS_USERNAME, KYASSHU_REDIS_PASSWORD), and use TLS for a Redis on another machine (KYASSHU_REDIS_TLS, KYASSHU_REDIS_TLS_CAFILE). TLS uses TLS 1.2 by default, because with TLS 1.3 phpredis 5.x can hang while reading session tickets after the handshake; KYASSHU_REDIS_TLS_VERSION '1.3' allows TLS 1.3.

= Several sites on one server share one Redis. Is that safe? =

Yes, and nothing has to be configured for it. When you switch the object cache on, Kyasshu writes a key prefix made from the site address into its drop-in, e.g. `example_com_3f9a`; the last four characters come from the installation path, so even a copy of the site with the same address gets a prefix of its own. The prefix is kept on updates. KYASSHU_REDIS_PREFIX in wp-config.php overrides it. "Clear object cache" and `wp cache flush` only delete the keys of the site itself. "Clear object cache" and `wp cache flush` only delete the keys of the site itself. If Kyasshu finds keys of other sites, it asks you to switch on "Redis is shared with other sites" (and does so by itself when you switch the object cache on): then every key of the site expires after one day at the latest.

= Redis is down. Is my site down too? =

No. The drop-in notices that Redis is not reachable and WordPress runs with its normal per-request cache. In an emergency you can also add `define( 'KYASSHU_OBJECT_CACHE_DISABLE', true );` to wp-config.php.

= Why is there no database (query) cache? =

With the object cache, WordPress already keeps query results, options and meta data in Redis, and it knows exactly when they change. A cache below WordPress, on the SQL level, does not know that and would serve outdated results after imports or changes made with WP-CLI.

= Does Kyasshu work together with WP Rocket? =

No. Kyasshu uses the same folder layout, so only one of the two should be active.

= Can I use a self-signed certificate? =

The preloader checks certificates. On a site with a self-signed certificate, switch the check off with `add_filter( 'kyasshu_preload_sslverify', '__return_false' );`.

= What does uninstalling remove? =

The settings table, all Kyasshu options and scheduled events, the cached pages with their compressed copies, the dictionary, the debug log and Kyasshu's object cache drop-in with this site's Redis keys. Other files in `wp-content/cache` stay. Remove the Kyasshu block from your nginx config or `.htaccess` yourself.

== Screenshots ==

1. Overview with cache files, preload queue and the formats on this server.
2. Compression: formats, dictionary and the server rules for nginx and Apache.
3. Object cache: Redis connection, memory and hit rate.
4. Database: autoload report and orphaned data.

== Changelog ==

= 2.10.1 =
* Fixed: object cache counters (incr/decr) are atomic in Redis now; parallel requests no longer lose steps. The lifetime of a counter is kept.
* Fixed: deleting orphaned data drops the affected meta, term and relationship groups from a persistent object cache.
* Fixed: on Redis older than 4.0, keys are deleted with DEL instead of UNLINK.
* New: TLS connection to Redis (KYASSHU_REDIS_TLS, KYASSHU_REDIS_TLS_CAFILE, KYASSHU_REDIS_TLS_VERIFY, KYASSHU_REDIS_TLS_VERSION; TLS 1.2 by default).
* New: the connection is checked with PING.
* Docs: Redis requirements and security notes.

= 2.10.0 =
* New: Redis object cache. One click installs Kyasshu's own `object-cache.php` drop-in (and removes it again); one key prefix per site, clearing only deletes this site's keys, WordPress keeps running when Redis is not reachable, another plugin's drop-in is never touched. New "Object cache" tab with connection, memory and hit rate.
* New: Database tab with an autoload report (switch autoloading off per option, undo possible) and removal of orphaned meta data and term relationships.
* Changed: "Clear cache" only removes pages; it no longer flushes the object cache.
* Changed: the database cleanup drops the cached copies of deleted posts and comments from a persistent object cache.

= 2.9.0 =
* Fixed: the server rules could serve a compressed copy (for example `index.html_gzip`) whose plain page had already been removed by a purge or the hourly cleanup. A copy is now only delivered next to its `index.html`. **Replace the Kyasshu block in your server configuration.**
* Fixed: when another plugin compressed the page inside Kyasshu's buffer, binary data was stored as `index.html` and every copy was compressed twice. Such output is not cached any more.
* Fixed: reactivating the plugin reset every setting to its default.
* Fixed: Brotli, DCB and the zstd command-line tool were reported as missing on servers with open_basedir (Froxlor, Plesk, ISPConfig), because PHP may not open /dev/null there. The tools are now started with pipes and a fixed PATH; their error output goes to the debug log.
* Changed: gzip copies are written at level 9 and checked (unpacked and compared) before they are stored.
* Changed: clearing the cache, the cleanup and the statistics work in PHP without shell commands and only touch Kyasshu's own files.
* New: own switches for the YouTube facade, the rendering CSS, title-only search, no row counting and no 404 guessing (off for new installs, unchanged for existing ones).
* New: instant.page is bundled instead of loaded from a CDN; styles and scripts are enqueued from the plugin folder.
* New: English interface with German translation, uninstall routine.
* Changed: the preloader checks certificates (filter `kyasshu_preload_sslverify`).
* Changed: the overview and the dashboard widget count cached pages (files are shown below).
* Requires WordPress 7.2.

= 2.8.9 =
* Fixed: nginx dropped every `add_header` of the server block on cached pages. Headers are now set on server level.

= 2.8.6 =
* New: zstd, compression dictionaries (DCB / DCZ), format badges, server rules on the admin page.

== Upgrade Notice ==

= 2.10.1 =
Atomic object cache counters, TLS for Redis, cache invalidation after deleting orphaned data. The drop-in updates itself.

= 2.10.0 =
New optional Redis object cache (Object cache tab). If you come from 2.8.x: replace the Kyasshu block in your server configuration, see 2.9.0.

= 2.9.0 =
Replace the Kyasshu block in your nginx configuration or .htaccess with the new rules from Kyasshu → Compression: compressed copies are only served next to their page now.
