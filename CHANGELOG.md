# Changelog

All notable changes to Kyasshu are listed here.

## [2.10.1] - 2026-12-21

### Fixed
- `wp_cache_incr()`/`wp_cache_decr()` were not atomic (GET, change in PHP, SET) and lost steps under parallel requests. They now run as one Lua script in Redis (INCRBY, floor at 0, lifetime kept); integers are stored as plain numbers, older serialized counters are converted on their first step.
- Deleting orphaned data did not invalidate the object cache. The affected meta, term and relationship groups are dropped now.
- Redis older than 4.0: UNLINK falls back to DEL.

### Added
- TLS: `KYASSHU_REDIS_TLS`, `KYASSHU_REDIS_TLS_CAFILE`, `KYASSHU_REDIS_TLS_VERIFY`, `KYASSHU_REDIS_TLS_VERSION`. Default TLS 1.2: with TLS 1.3, phpredis 5.x can block while it reads session tickets after the handshake; `'1.3'` allows TLS 1.3.
- Connection check with PING: an open socket alone (e.g. a plain connection to a TLS port) no longer counts as connected.
- Documented requirements (Redis 2.6+, 4.0+ recommended, Valkey, phpredis) and security notes: key prefixes are no security boundary, use ACL users, local binding or TLS.

## [2.10.0] - 2026-12-21

### Added
- Redis object cache: Kyasshu installs its own drop-in (`dropins/object-cache.php` -> `wp-content/object-cache.php`) from the new "Object cache" tab and removes it when switched off, deactivated or uninstalled. A newer drop-in from a plugin update replaces the old copy automatically.
- Full object cache API including `wp_cache_*_multiple()`, `wp_cache_flush_group()`, `wp_cache_flush_runtime()`, global and non-persistent groups and multisite (`switch_to_blog`).
- Key prefix per site set automatically from the site address plus four characters of the installation path (e.g. `vtubes_tokyo_3f9a`), written into the drop-in on installation and kept on updates; `KYASSHU_REDIS_PREFIX` overrides it, a hash is the fallback. Flushing deletes only this prefix with SCAN + UNLINK.
- "Redis is shared with other sites": a read-only sample of Redis finds keys of other sites; the tab warns, switching the object cache on turns the shared mode on by itself; in shared mode every key expires after one day at the latest unless `KYASSHU_REDIS_MAXTTL` is set. The switch is written into the drop-in.
- The Object cache tab shows the `wp-config.php` lines filled with the values the site uses right now.
- Settings via `KYASSHU_REDIS_*` constants and an emergency switch `KYASSHU_OBJECT_CACHE_DISABLE`.
- Fallback: without the redis extension, or when Redis cannot be reached, the drop-in defines nothing and WordPress uses its own cache. A Redis error during a request ends Redis use for that request only.
- Object cache status in the overview's system table.
- Database tab: autoload report of the 30 biggest options with size and owner (found by searching the code of all installed plugins, must-use plugins and themes, with status active, inactive, must-use, theme or not installed; cached for a day); autoloading can be switched off per option (value kept, undo list); options WordPress needs are locked.
- Database tab: orphaned post, comment, term and user meta and term relationships of deleted posts – read-only analysis and deletion in batches of 1000 rows (20 s per click).

### Changed
- `kyasshu_purge_all()` no longer calls `wp_cache_flush()`: clearing pages does not throw away the object cache any more.
- Another plugin's `object-cache.php` is never overwritten or removed.
- The database cleanup drops cached copies of the affected groups from a persistent object cache.

## [2.9.0] - 2026-12-20

### Fixed
- nginx and Apache: a compressed copy (`index.html_gzip`, `_br`, `_zst`, `_dcb_*`, `_dcz_*`) was served even when its plain `index.html` was gone – for example after a single purge or when the hourly cleanup had removed the page a moment before its copies. The visitor then got an outdated page until the next cleanup run. A copy is now only delivered next to its `index.html`. **Replace the Kyasshu block in the server config with the new rules.**
- When another plugin compressed the page inside Kyasshu's output buffer (`ob_gzhandler()` and similar), the gzip bytes were stored as `index.html` and every copy was compressed twice. Such output is not cached any more (gzip/zstd/deflate magic bytes, or a `Content-Encoding` header that does not come from `zlib.output_compression`).
- Reactivating the plugin reset every setting to its default; only missing settings are written now.
- Overview and dashboard widget count cached pages; the number of files is shown below.
- Brotli, DCB and the zstd CLI were shown as missing on servers with `open_basedir` (Froxlor, Plesk, ISPConfig): `proc_open()` failed because PHP may not open `/dev/null` there. CLI tools are now started with pipes only and a fixed `PATH` (PHP-FPM clears the environment); stderr of a failed run goes to the debug log.

### Changed
- gzip copies are written at level 9 (like Brotli 11 and zstd 19) and unpacked and compared with the page before they are stored, so a truncated or broken copy can never be served.
- The dictionary is checked against its hash on every use; a changed or damaged file is ignored.
- Full purge, garbage collection and the statistics work in PHP without `find`/`du`, remove empty folders and only touch Kyasshu's own files (other data in `wp-content/cache/wp-rocket` stays). The statistics are cached for five minutes.
- The preloader checks certificates (filter `kyasshu_preload_sslverify`); the WP-CLI sitemap request too.
- The skip rule for numeric URLs only applies when Hydro Shortlinks is active (filter `kyasshu_preload_skip_url`), so year archives like `/2026/` of other sites are preloaded.
- `mag_grid_version` is only raised where My Artist Grid created it.
- Requires WordPress 7.2.

### Added
- Switches for the site tweaks that were always on: YouTube facade, rendering CSS, title-only search, no row counting, no 404 guessing. Off for new installs, on for existing ones.
- instant.page 5.2.0 is bundled and loaded as a script module instead of from the CDN; admin and frontend styles and scripts are enqueued files (`css/`, `js/`), no inline `<script>` any more.
- English interface with German translation (`languages/kyasshu-de_DE`).
- `uninstall.php`: settings table, options, transients, scheduled events, update-checker state and Kyasshu's own cache files, dictionary and debug log.
- WordPress.org edition without the GitHub updater (this repository keeps it).

### Removed
- The old compatibility function `k_toggle()`.

## [2.8.9] - 2026-11-23

### Fixed
- nginx: cached pages lost every `add_header` of the server block (HSTS, X-Frame-Options, Content-Security-Policy, Tegatai's X-Robots-Tag …), because the Kyasshu locations had their own `add_header` lines – in nginx that drops all inherited ones. `Content-Encoding`, `Vary`, `Use-As-Dictionary` and the dictionary's `Cache-Control` are now set on server level through variables (empty values are not sent); the Kyasshu locations have no `add_header` any more. **Replace the Kyasshu block in the nginx config with the new rules.**

### Changed
- nginx: the compressed copies are `internal` – they can only be reached through the cache rewrite, not opened directly.
- nginx: the plain cached page also gets `Vary: Accept-Encoding, Available-Dictionary`.

## [2.8.8] - 2026-11-23

### Added
- Hook `kyasshu_purge_tree`: removes the cached page of a URL and of every URL below it (used by the theme for its day/hour card packets).
- Hook `kyasshu_warm_later`: queue a URL for the preloader (the theme queues card packets that were served by PHP, so the next visitor gets the file).
- Filter `kyasshu_min_length` for the white-screen protection (default 1000 bytes), so short fragments can be cached.

### Changed
- The rewarm queue holds up to 1000 URLs (was 300).

## [2.8.7] - 2026-11-23

### Changed
- Format badges have three states: green = active (works and is switched on), grey = available but switched off, struck through = missing. Before, DCB/DCZ showed green even with the dictionary switched off.
- The chip in the tab bar counts active formats ("3/5 Formate aktiv").
- Every format is tested with a small sample compression (zstd and DCZ also check the output), so a tool that is installed but does not work for the PHP user no longer counts as available. An old brotli without `-D` drops DCB automatically.

### Added
- Path detection for the server rules: the URL path of the cache folder is taken from the file system (cache folder minus document root, symlinks resolved) and cross-checked with `content_url()`, so renamed content folders (e.g. `kontentsu`) and a CDN content URL give correct rules. The "Server-Regeln" card shows web server, document root, cache folder, URL path and whether everything matches; the rules start with a header naming site and paths.
- Apache / LiteSpeed rules (`.htaccess`, mod_rewrite + mod_headers) for all formats including DCB/DCZ, tested on Apache 2.4. The "Server-Regeln" card switches between nginx and Apache and preselects the server the site runs on. Generic copy in `docs/apache-kyasshu.conf`.
- CLI tools start through `proc_open()` with an argument list (no shell involved at all), stdin and stderr on `/dev/null`, and a timeout of 30 seconds (filter `kyasshu_cli_timeout`); a hanging tool is killed. If `proc_open()` is disabled, `exec()` is used with every argument escaped and the coreutils `timeout` command as limit.
- Program paths must be absolute and only contain plain characters; temp file names use random bytes.
- nginx and Apache rules block `kyasshu-debug.log` and the lock files from the web (the debug log was reachable under the cache URL before).
- Failed starts, non-zero exit codes, timeouts and missing output files are written to the debug log; temp files are always removed.

## [2.8.6] - 2026-11-22

### Added
- zstd: every cached page is also written as `index.html_zst` (level 19), with the PHP zstd extension or the `zstd` command-line tool. Switch "zstd" in the new "🗜️ Kompression" card, on by default.
- Compression dictionaries (RFC 9842): `index.html_dcb_<hash>` (Brotli with dictionary) and `index.html_dcz_<hash>` (zstd with dictionary). Kyasshu builds the dictionary from cached pages of the site and links it with `<link rel="compression-dictionary">`. Switch "Compression Dictionary (DCB / DCZ)", off by default.
- The dictionary's hash contains only letters and digits, so nginx uses the browser's `Available-Dictionary` header directly as file suffix: no generated nginx config, no reload after a rebuild.
- Action "Wörterbuch neu bauen" (rebuilds the dictionary and the cache).
- Status badges per format (gzip, Brotli, zstd, DCB, DCZ) showing whether the PHP extension or the CLI tool is used.
- Complete nginx rules on the admin page, with the cache path of the site filled in; a generic copy in `docs/nginx-kyasshu.conf`.
- `wp kyasshu warmup` also reports `+ zstd`, `+ dcb`, `+ dcz`.
- Switches for "Bloat entfernen", "DNS Prefetch", "Heartbeat im Frontend aus" and "Heartbeat drosseln".
- Updates from GitHub releases (Plugin Update Checker 5.6).

### Changed
- New settings page in the Tegatai look: header, tabs (Übersicht, Cache, Kompression, Preload, Frontend, Log), metrics, format badges, log viewer with "Log leeren". Every tab saves only its own fields. The menu entry stays where it was.
- The compressed copies are written by one function for all formats (`inc/compress.php`). Each format is only written if the server can produce it.
- Copies of an older state (format switched off, old dictionary) are removed when a page is written again.
- Purging a single page removes every compressed copy; a full purge also removes `_zst`, `_dcb_*` and `_dcz_*`.
- Placeholders on the settings page no longer show site-specific paths.

### Fixed
- Saving the settings switched off the bloat, DNS prefetch and both Heartbeat tweaks, because the page had no switches for them.
- The hourly garbage collection would have deleted the dictionary after the cache timeout; it is kept now. A full purge without `exec()` keeps it too.
- The CLI tools are found even with `open_basedir` set.

## [2.8.5] and earlier

First versions before the GitHub release: static cache in the WP Rocket layout served by nginx, gzip and Brotli copies, token-protected preloader with a WP-Cron queue, smart purge with rewarm queue, WP-CLI commands, frontend tweaks, database cleanup and dashboard widget.
