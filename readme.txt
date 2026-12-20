=== Kyasshu ===
Contributors: saguya
Tags: cache, page cache, brotli, zstd, performance
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.4
Stable tag: 2.9.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Static page cache served by nginx or Apache: finished HTML plus gzip, Brotli, zstd and compression dictionary copies, with preloader.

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

= Purge and preload =

* Smart purge on save: the post, the home page, its term archives and its author archive are removed and warmed again shortly after
* Full flush removes all cache files and starts the preloader
* The preloader works through a queue in batches of 20 via WP-Cron (home page and optional sitemap)
* Hourly cleanup removes files older than the cache timeout

= Frontend tweaks (each with its own switch) =

* Instant Page (bundled instant.page 5.2.0): preloads a link as soon as the pointer rests on it
* Native lazy load for content images, DNS prefetch, preload of local fonts
* Remove emoji scripts, wp-embed, oEmbed discovery links and XML-RPC; Heartbeat off in the frontend and throttled in the admin
* YouTube facade: a preview image instead of the player, the player loads on click
* Rendering CSS (content-visibility for posts), title-only search, no row counting for main queries, no 404 guessing – off for new installs

= Tools =

* Settings page with overview, format badges, server rules for nginx and Apache with the paths of your site filled in, and a log viewer
* Dashboard widget with status and "Clear cache"
* Database cleanup: revisions, auto-drafts older than 7 days, spam comments and expired transients, in batches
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

= Does Kyasshu work together with WP Rocket? =

No. Kyasshu uses the same folder layout, so only one of the two should be active.

= Can I use a self-signed certificate? =

The preloader checks certificates. On a site with a self-signed certificate, switch the check off with `add_filter( 'kyasshu_preload_sslverify', '__return_false' );`.

= What does uninstalling remove? =

The settings table, all Kyasshu options and scheduled events, the cached pages with their compressed copies, the dictionary and the debug log. Other files in `wp-content/cache` stay. Remove the Kyasshu block from your nginx config or `.htaccess` yourself.

== Screenshots ==

1. Overview with cache files, preload queue and the formats on this server.
2. Compression: formats, dictionary and the server rules for nginx and Apache.

== Changelog ==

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
* Requires WordPress 7.2.

= 2.8.9 =
* Fixed: nginx dropped every `add_header` of the server block on cached pages. Headers are now set on server level.

= 2.8.6 =
* New: zstd, compression dictionaries (DCB / DCZ), format badges, server rules on the admin page.

== Upgrade Notice ==

= 2.9.0 =
Replace the Kyasshu block in your nginx configuration or .htaccess with the new rules from Kyasshu → Compression: compressed copies are only served next to their page now.
