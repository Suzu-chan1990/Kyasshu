<p align="center"><img src="./assets/banner-772x250.png" width="772" alt="Kyasshu"></p>

![WordPress](https://img.shields.io/badge/WordPress-7.2%2B-blue)
![PHP](https://img.shields.io/badge/PHP-8.4%2B-purple)
![Server](https://img.shields.io/badge/server-nginx%20%7C%20Apache-009639)
![License](https://img.shields.io/badge/license-GPLv2%2B-green)

# Kyasshu キャッシュ

Static page cache for WordPress on nginx and Apache. Kyasshu saves every page as a finished HTML file, together with pre-compressed copies (gzip, Brotli, zstd and the dictionary formats DCB and DCZ). The web server serves these files straight from disk, so a cached page never starts PHP or touches the database.

Only Kyasshu's own preloader writes cache files. A normal visitor can never fill the cache with a broken, personal or half-loaded page.

Current version: `2.10.1` – see [CHANGELOG.md](CHANGELOG.md).

---

## Requirements

* WordPress 7.2 or newer
* PHP 8.4 or newer with zlib
* nginx, or Apache / LiteSpeed with mod_rewrite and mod_headers (see [Server setup](#server-setup))
* `proc_open()` (or `exec()`) allowed for PHP, if you want Brotli, zstd or DCB/DCZ through the command-line tools
* Optional: `brotli` command-line tool (1.1 or newer for DCB) or the PHP brotli extension
* Optional: `zstd` command-line tool or the PHP zstd extension
* Optional: WP-CLI for `wp kyasshu flush | gc | warmup`

Every format is only written if the server can produce it. Without Brotli or zstd, Kyasshu still works with gzip.

Installed but shown as missing? The Compression tab shows the reason below the badges. On Ubuntu, "Permission denied" usually comes from the AppArmor profile of PHP-FPM: add `/usr/bin/brotli ixr,` and `/usr/bin/zstd ixr,` to `/etc/apparmor.d/local/php-fpm` and run `apparmor_parser -r /etc/apparmor.d/php-fpm`.

---

## Features

### Cache engine

* Cache files in the WP Rocket layout: `wp-content/cache/wp-rocket/<host>/<path>/index.html`
* Only the preloader writes cache files (secret token header). Visitors are always served, never written.
* Atomic writes (temp file + rename) with a lock per page: the web server never sees a half-written file
* Only real HTML is cached; very short output (white screen, fatal error) is skipped, and so is output that another plugin already compressed inside Kyasshu's buffer (it would otherwise be stored as binary `index.html` and compressed twice)
* Tracking parameters (`utm_*`, `fbclid`, `gclid` …) are ignored; any other query string means a dynamic page and is not cached
* REST API and AJAX requests are never cached
* Optional HTML minifier
* URL exclusions (one per line)

### Pre-compressed copies

| File | Encoding | Made with |
|---|---|---|
| `index.html_gzip` | gzip (level 9, unpacked and compared before it is stored) | PHP zlib |
| `index.html_br` | Brotli (quality 11) | PHP brotli extension or `brotli` CLI |
| `index.html_zst` | zstd (level 19) | PHP zstd extension or `zstd` CLI |
| `index.html_dcb_<hash>` | DCB – Brotli with dictionary | PHP brotli ≥ 0.15 or `brotli` CLI ≥ 1.1 |
| `index.html_dcz_<hash>` | DCZ – zstd with dictionary | PHP zstd extension or `zstd` CLI |

Every format is tested with a small sample compression, so it only counts if it really works for the PHP user. The admin page shows each format as active, available but switched off, or missing, and whether the PHP extension or the CLI tool is used.

### Compression dictionary (DCB / DCZ)

[Compression Dictionary Transport](https://www.rfc-editor.org/rfc/rfc9842) lets the browser keep a dictionary made from your own site. Header, navigation, footer and card markup are then almost free on every following page, so a page is often only a fraction of its Brotli size.

* Kyasshu builds the dictionary from the cached home page and a few other cached pages (max. 256 KB)
* Pages announce it with `<link rel="compression-dictionary">`; the browser fetches it when idle
* The file name is the SHA-256 of the dictionary in Base64. Kyasshu tunes the dictionary so this hash only contains letters and digits, so the web server can use the browser's `Available-Dictionary` header directly as file suffix. **No generated server config and no reload when the dictionary changes.**
* "Rebuild dictionary" rebuilds it and rebuilds the cache
* The file is checked against its hash on every use: a changed or damaged dictionary is ignored
* Off by default, because it needs the server rules

Browsers without dictionary support (currently everything except Chromium-based browsers) automatically get zstd, Brotli or gzip. Dictionaries only work over HTTPS.

### Purge and preload

* Smart purge on save: the post, the home page, its term archives, its author archive and pages that list all artists (`[artist_grid]`, filter `kyasshu_dependent_urls`)
* Changed pages are queued and warmed again shortly after
* Full flush removes all cache files and starts the preloader (pure PHP, no shell commands; only Kyasshu's own files are touched)
* The preloader works through a queue in batches of 20 via WP-Cron (home page, optional sitemap, pages, categories)
* Hourly garbage collection removes files older than the cache timeout and empty folders (the dictionary is kept)

### Hooks for themes and plugins

* `do_action( 'kyasshu_purge_tree', $url )` – removes the cached page of `$url` and of every URL below it
* `do_action( 'kyasshu_warm_later', $url )` – the preloader fetches `$url` about a minute later
* `add_filter( 'kyasshu_min_length', … )` – minimum size of a page that may be cached (default 1000 bytes, white-screen protection); for fragments that are short on purpose
* `add_filter( 'kyasshu_cli_timeout', … )` – seconds a compression tool may run (default 30)
* `add_filter( 'kyasshu_preload_sslverify', '__return_false' )` – for sites with a self-signed certificate (the preloader checks certificates)
* `add_filter( 'kyasshu_preload_skip_url', fn( $skip, $url ) => …, 10, 2 )` – URLs the preloader leaves out (default: numeric short links when Hydro Shortlinks is active)
* `add_filter( 'kyasshu_dependent_urls', … )` – extra pages purged and rewarmed with every save
* `do_action( 'kyasshu_flush' )` – clears the whole cache

### Redis object cache

* Optional persistent object cache: one click installs Kyasshu's own drop-in `wp-content/object-cache.php`; switching off, deactivating or uninstalling removes it again
* Helps everything the page cache cannot serve: the admin, logged-in users, pages built for the preloader, WP-Cron and WP-CLI
* Key prefix per site set automatically: Kyasshu writes it into the drop-in when the object cache is switched on, made from the site address plus four characters of the installation path (e.g. `vtubes_tokyo_3f9a`); kept on updates, `KYASSHU_REDIS_PREFIX` overrides it; clearing deletes only this site's keys (SCAN + UNLINK, never FLUSHDB)
* "Redis is shared with other sites": Kyasshu samples Redis for keys of other sites, warns, and switches the shared mode on by itself when the object cache is switched on; in shared mode every key expires after one day at the latest (`KYASSHU_REDIS_MAXTTL` overrides it)
* The Object cache tab shows the `wp-config.php` lines with the values the site uses right now
* Full object cache API: `*_multiple`, `flush_group`, `flush_runtime`, global and non-persistent groups, multisite
* Atomic counters: `wp_cache_incr()`/`wp_cache_decr()` run as one Lua script in Redis (INCRBY, floor at 0, lifetime kept), so parallel requests never lose a step; integers are stored as plain numbers for that
* Requires Redis 2.6+ (4.0+ recommended: UNLINK, older versions get DEL); Valkey works the same
* Security: prefixes separate sites logically but are no security boundary – bind Redis to localhost or a socket, use an ACL user and password per site, TLS for a remote Redis
* Redis missing or gone: WordPress runs with its normal per-request cache, no white screen
* Never overwrites another plugin's `object-cache.php`
* "Clear cache" only clears pages; the object cache has its own button

Optional settings in `wp-config.php`:

```php
define( 'KYASSHU_REDIS_HOST', '127.0.0.1' );          // default
define( 'KYASSHU_REDIS_PORT', 6379 );                 // default
define( 'KYASSHU_REDIS_SOCKET', '/run/redis/redis-server.sock' ); // instead of host/port
define( 'KYASSHU_REDIS_USERNAME', '' );               // ACL user (Redis 6+)
define( 'KYASSHU_REDIS_PASSWORD', '' );
define( 'KYASSHU_REDIS_DATABASE', 0 );
define( 'KYASSHU_REDIS_PREFIX', 'mysite' );           // only to override the automatic prefix
define( 'KYASSHU_REDIS_TIMEOUT', 1 );                 // seconds
define( 'KYASSHU_REDIS_TLS', true );                  // TLS (Redis 6+ tls-port)
define( 'KYASSHU_REDIS_TLS_CAFILE', '/path/ca.pem' ); // CA for the server certificate
define( 'KYASSHU_REDIS_TLS_VERIFY', true );           // default; false is not recommended
define( 'KYASSHU_REDIS_TLS_VERSION', '1.2' );         // default; '1.3' allows TLS 1.3 (phpredis 5.x can hang with it)
define( 'KYASSHU_REDIS_MAXTTL', 86400 );              // longest key lifetime, 0 = as WordPress asks
define( 'KYASSHU_OBJECT_CACHE_DISABLE', true );       // emergency switch
```

### Database tools

* Autoload report: the 30 biggest options that are loaded on every request, with size and owner – found by searching the code of all installed plugins, must-use plugins and themes for the option name (also names built at runtime, by their stem); options of no installed plugin are marked as leftovers; switch autoloading off per option (the value stays, every change can be undone); options WordPress needs are locked
* Orphaned data: meta of deleted posts, comments, terms and users and term relationships of deleted posts – read-only analysis, deletion in batches
* Cleanup of revisions, old auto-drafts, spam comments and expired transients
* No SQL query cache on purpose: the object cache already keeps query results and knows when they change

### Frontend tweaks (each with its own switch)

* Instant Page: preload on mouse hover (instant.page 5.2.0, bundled – no CDN)
* Native lazy loading for images
* Preload of local fonts (one URL per line)
* DNS prefetch for YouTube, i.ytimg.com and Google Fonts
* Remove bloat: emoji scripts, wp-embed, oEmbed discovery links, XML-RPC
* Heartbeat off in the frontend, throttled to 60 seconds in the admin

Site tweaks – they change how the site itself behaves. Off for new installs; installs that had them before 2.9.0 keep them on:

* YouTube facade: thumbnail first, player only after a click
* Rendering CSS: `content-visibility:auto` for posts
* Search in titles only
* No row counting for main queries (only for infinite scroll – numbered pagination stops working)
* No 404 guessing

### Housekeeping

* Database cleanup: revisions, auto-drafts older than 7 days, spam comments (with their meta) and expired transients – in small batches, max. 20 seconds per click
* Dashboard widget with cache size and file count
* Debug log (`kyasshu-debug.log` in the cache folder) with a viewer on the settings page
* Settings in their own table `{prefix}kyasshu_settings`, not in `wp_options`; reactivating the plugin keeps them
* English interface with German translation (`languages/`)
* Uninstall removes the settings table, options, events and Kyasshu's own cache files

---

## Installation

1. Download `kyasshu.zip` from the [latest release](https://github.com/Suzu-chan1990/Kyasshu/releases/latest)
2. WordPress → Plugins → Add New → Upload Plugin, then activate
3. Add the server rules (next section)
4. Kyasshu → **Clear cache** to fill the cache
5. Optional: switch on **Compression dictionary** on the "Compression" tab

Updates are offered in the WordPress plugin list as soon as a new GitHub release exists.

---

## Server setup

The admin page (tab "Compression" → "Server rules") shows the rules for nginx and for Apache / LiteSpeed and preselects the server the site runs on. The paths are detected automatically – also for a renamed content folder – and the card shows whether document root, cache folder and URL path fit together. Generic copies: [`docs/nginx-kyasshu.conf`](docs/nginx-kyasshu.conf) and [`docs/apache-kyasshu.conf`](docs/apache-kyasshu.conf).

### nginx

Put the rules into the `server { }` block before your `location` blocks, for example as an include:

```nginx
server {
    server_name example.com;
    root /var/www/example;

    include /etc/nginx/snippets/nginx-kyasshu.conf;

    location / {
        try_files $uri $uri/ /index.php?$args;
    }
    # ... PHP location etc.
}
```

What the rules do:

1. Skip the cache for POST requests, query strings and logged-in users or commenters
2. Pick the best file that exists: dictionary (DCZ/DCB) → zstd → Brotli → gzip → plain HTML. A compressed copy is only used when its plain `index.html` exists, so a copy left over from a purge or the cleanup is never served (since 2.9.0 – replace older rules)
3. Hand it to a location that sets the right `Content-Type`; `Content-Encoding` and `Vary` come from the server level
4. Serve the dictionary with `Use-As-Dictionary` and a 30-day cache lifetime

Notes:

* The rules set their own headers (`Content-Encoding`, `Vary`, `Use-As-Dictionary`) on server level and the Kyasshu locations have no `add_header`, so security headers of the server block (HSTS, CSP, X-Frame-Options …) also reach cached pages.
* Regexes that contain `{43}` must stay in quotes.
* The rules also block `kyasshu-debug.log` and the lock files from the web.
* No nginx module is needed: the files are already compressed.
* A CDN in front of the site may not pass DCB/DCZ through. zstd, Brotli and gzip still work.

Test:

```bash
curl -sI -H 'Accept-Encoding: gzip, br, zstd' https://example.com/ | grep -i content-encoding
# content-encoding: zstd
```

For DCB/DCZ open two pages in Chrome; on the second one DevTools → Network shows `Content-Encoding: dcz`.

### Apache / LiteSpeed

Put the block into the `.htaccess` of the WordPress root, **above** `# BEGIN WordPress` (or into the vhost, which is faster). It needs `mod_rewrite` and `mod_headers`; no restart is needed.

* Same order and bypass rules as nginx (also: no compressed copy without its `index.html`); the dictionary hash is taken from `Available-Dictionary` with a rewrite condition
* `no-gzip` / `no-brotli` stop mod_deflate and mod_brotli from compressing the files a second time
* The dictionary is served with `Use-As-Dictionary` (without `id`) and a 30-day cache lifetime
* Other plugins' blocks (WordPress core, security plugins) can stay where they are; only the Kyasshu block has to be above `# BEGIN WordPress`. Do not run a second page cache (WP Rocket uses the same cache folder).

---

## WP-CLI

Run WP-CLI as the site's PHP-FPM user, not as root.

```bash
wp kyasshu flush     # delete all cache files and start the preloader
wp kyasshu gc        # remove expired cache files
wp kyasshu warmup    # warm the cache and check every file
```

`warmup` reports per URL which files were written, for example
`[HTTP 200, Cache OK + gzip + br + zstd + dcb + dcz]`.

---

## Files and folders

```
kyasshu/
├── kyasshu.php            main file, settings, activation, GitHub updater
├── inc/object-cache.php   installs, updates and removes the drop-in, object cache tab data
├── uninstall.php          removes settings, options, cache files and the object cache drop-in
├── dropins/object-cache.php  Redis object cache drop-in (copied to wp-content when switched on)
├── inc/
│   ├── engine.php         output buffer and cache writer
│   ├── compress.php       gzip / Brotli / zstd / DCB / DCZ, dictionary, server rules
│   ├── filesystem.php     purge, smart purge, rewarm queue, stats
│   ├── preload.php        preloader queue
│   ├── cron.php           garbage collection
│   ├── api.php            WP-CLI commands
│   ├── admin.php          settings page
│   ├── dashboard.php      dashboard widget
│   ├── tweaks.php         frontend tweaks
│   ├── heartbeat.php      Heartbeat control
│   └── db-clean.php       database cleanup
├── css/, js/              admin page, YouTube facade, instant.page (bundled)
├── languages/             kyasshu.pot, German translation
├── images/kyasshu-banner.webp  banner on the settings page
├── lib/plugin-update-checker/   updates from GitHub releases
└── docs/                      generic nginx and Apache rules
```

---

## Privacy

Kyasshu sends no data to third parties. The preloader only requests pages of your own site. With the YouTube facade on, visitors' browsers load preview images from i.ytimg.com and the player from youtube.com after a click. The GitHub updater contacts `api.github.com` from the admin area, WP-Cron and WP-CLI to look for new releases.

---

## License

GPL v2 or later – see [LICENSE](LICENSE).

Bundled: [Plugin Update Checker](https://github.com/YahnisElsts/plugin-update-checker) by Yahnis Elsts (MIT) and [instant.page](https://instant.page/) 5.2.0 by Alexandre Dieulot (MIT).
