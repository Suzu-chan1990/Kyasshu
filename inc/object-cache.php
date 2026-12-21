<?php
/**
 * Object cache (Redis): installs, updates and removes Kyasshu's drop-in
 * (dropins/object-cache.php -> wp-content/object-cache.php) and reports its state.
 *
 * Kyasshu never touches an object-cache.php that belongs to another plugin.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

/** Version of the drop-in template shipped with this plugin version. */
const KYASSHU_OBJECT_CACHE_TEMPLATE = '2.10.1';

add_action( 'admin_init', 'kyasshu_oc_maybe_update_dropin' );

/** Path of the drop-in in wp-content. */
function kyasshu_oc_target(): string {
    return WP_CONTENT_DIR . '/object-cache.php';
}

/** Path of the drop-in template shipped with Kyasshu. */
function kyasshu_oc_source(): string {
    return KYASSHU_PATH . 'dropins/object-cache.php';
}

/**
 * State of wp-content/object-cache.php.
 *
 * @return array{state:string,version:string} state: none, ours, foreign
 */
function kyasshu_oc_state(): array {
    $file = kyasshu_oc_target();
    if ( ! is_file( $file ) ) return [ 'state' => 'none', 'version' => '' ];
    $head = (string) @file_get_contents( $file, false, null, 0, 2048 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reads the header of a local drop-in.
    if ( preg_match( '/Kyasshu-Object-Cache:\s*([0-9.]+)/', $head, $m ) ) {
        return [ 'state' => 'ours', 'version' => $m[1] ];
    }
    return [ 'state' => 'foreign', 'version' => '' ];
}

/**
 * Connection settings and key prefix, the same as the drop-in uses (kyasshu_oc_dropin_config()).
 */
function kyasshu_oc_config(): array {
    if ( function_exists( 'kyasshu_oc_dropin_config' ) ) return kyasshu_oc_dropin_config();

    $c = static function ( string $name, $default ) {
        return defined( $name ) ? constant( $name ) : $default;
    };
    // A set prefix is used as given (only plain characters); otherwise a short hash of
    // WP_CACHE_KEY_SALT, or of database and table prefix: one prefix per installation, so
    // several sites can share one Redis without collisions
    $prefix = preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) $c( 'KYASSHU_REDIS_PREFIX', '' ) );
    if ( $prefix === '' ) {
        // The prefix the drop-in has (or will get) written into it
        $prefix = kyasshu_oc_site_prefix();
    }
    if ( $prefix === '' ) {
        $tp     = isset( $GLOBALS['table_prefix'] ) ? (string) $GLOBALS['table_prefix'] : '';
        $seed   = ( defined( 'WP_CACHE_KEY_SALT' ) && WP_CACHE_KEY_SALT !== '' )
            ? (string) WP_CACHE_KEY_SALT
            : ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . '|' . ( defined( 'DB_HOST' ) ? DB_HOST : '' ) . '|' . $tp;
        // The installation path makes the prefix unique even when a wp-config.php (with the
        // same salt) was copied to another site on the same server
        $prefix = 'kys_' . substr( md5( $seed . '|' . ABSPATH ), 0, 12 );
    }
    return [
        'host'     => (string) $c( 'KYASSHU_REDIS_HOST', '127.0.0.1' ),
        'port'     => (int) $c( 'KYASSHU_REDIS_PORT', 6379 ),
        'socket'   => (string) $c( 'KYASSHU_REDIS_SOCKET', '' ),
        'username' => (string) $c( 'KYASSHU_REDIS_USERNAME', '' ),
        'password' => (string) $c( 'KYASSHU_REDIS_PASSWORD', '' ),
        'database' => (int) $c( 'KYASSHU_REDIS_DATABASE', 0 ),
        'timeout'  => (float) $c( 'KYASSHU_REDIS_TIMEOUT', 1 ),
        'tls'      => (bool) $c( 'KYASSHU_REDIS_TLS', false ),
        'tls_ca'   => (string) $c( 'KYASSHU_REDIS_TLS_CAFILE', '' ),
        'tls_verify' => (bool) $c( 'KYASSHU_REDIS_TLS_VERIFY', true ),
        'tls_version' => (string) $c( 'KYASSHU_REDIS_TLS_VERSION', '1.2' ),
        'maxttl'   => (int) $c( 'KYASSHU_REDIS_MAXTTL', kyasshu_oc_shared() ? DAY_IN_SECONDS : 0 ),
        'prefix'   => rtrim( (string) $prefix, ':' ),
    ];
}

/** Human readable address of the Redis server. */
function kyasshu_oc_address( array $cfg ): string {
    $addr = $cfg['socket'] !== '' ? 'unix:' . $cfg['socket'] : ( ! empty( $cfg['tls'] ) ? 'tls://' : '' ) . $cfg['host'] . ':' . $cfg['port'];
    return $addr . ' · DB ' . $cfg['database'];
}

/**
 * Opens a test connection with the drop-in's settings.
 *
 * @return Redis|WP_Error
 */
function kyasshu_oc_connect() {
    if ( ! class_exists( 'Redis' ) ) {
        return new WP_Error( 'kyasshu_oc', __( 'The PHP extension "redis" (phpredis) is not loaded for this site.', 'kyasshu' ) );
    }
    $cfg = kyasshu_oc_config();
    try {
        $redis = new Redis();
        if ( $cfg['socket'] !== '' ) {
            $ok = @$redis->connect( $cfg['socket'], 0, $cfg['timeout'] );
        } elseif ( $cfg['tls'] ) {
            $ssl = [ 'verify_peer' => $cfg['tls_verify'], 'verify_peer_name' => $cfg['tls_verify'] ];
            if ( $cfg['tls_ca'] !== '' ) $ssl['cafile'] = $cfg['tls_ca'];
            // TLS 1.2 by default: with TLS 1.3, phpredis 5.x can block forever while it reads the
            // session tickets after the handshake (the read timeout does not apply there), which
            // would hang the whole site. KYASSHU_REDIS_TLS_VERSION '1.3' allows TLS 1.3.
            $ssl['crypto_method'] = $cfg['tls_version'] === '1.3'
                ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
                : STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            $ok = @$redis->connect( 'tls://' . $cfg['host'], $cfg['port'], $cfg['timeout'], null, 0, $cfg['timeout'], [ 'stream' => $ssl ] );
        } else {
            $ok = @$redis->connect( $cfg['host'], $cfg['port'], $cfg['timeout'] );
        }
        if ( ! $ok ) {
            /* translators: %s: address of the Redis server */
            return new WP_Error( 'kyasshu_oc', sprintf( __( 'Redis is not reachable at %s.', 'kyasshu' ), kyasshu_oc_address( $cfg ) ) );
        }
        $redis->setOption( Redis::OPT_READ_TIMEOUT, $cfg['timeout'] );
        if ( $cfg['password'] !== '' ) {
            $auth = $cfg['username'] !== '' ? [ $cfg['username'], $cfg['password'] ] : $cfg['password'];
            if ( ! $redis->auth( $auth ) ) {
                return new WP_Error( 'kyasshu_oc', __( 'Redis refused the password (KYASSHU_REDIS_PASSWORD).', 'kyasshu' ) );
            }
        }
        if ( $cfg['database'] > 0 && ! $redis->select( $cfg['database'] ) ) {
            /* translators: %d: Redis database number */
            return new WP_Error( 'kyasshu_oc', sprintf( __( 'Redis database %d cannot be selected.', 'kyasshu' ), $cfg['database'] ) );
        }
        if ( $redis->ping() === false ) {
            return new WP_Error( 'kyasshu_oc', __( 'Redis does not answer.', 'kyasshu' ) );
        }
        return $redis;
    } catch ( Throwable $e ) {
        /* translators: %s: error message */
        return new WP_Error( 'kyasshu_oc', sprintf( __( 'Redis error: %s', 'kyasshu' ), $e->getMessage() ) );
    }
}

/** True if Kyasshu's drop-in is loaded in this request and talks to Redis. */
function kyasshu_oc_running(): bool {
    global $wp_object_cache;
    return defined( 'KYASSHU_OBJECT_CACHE_VERSION' )
        && $wp_object_cache instanceof WP_Object_Cache
        && method_exists( $wp_object_cache, 'is_connected' )
        && $wp_object_cache->is_connected();
}

/**
 * Switches the object cache on: tests Redis, then copies the drop-in into wp-content.
 *
 * @return true|WP_Error
 */
function kyasshu_oc_enable() {
    $state = kyasshu_oc_state();
    if ( $state['state'] === 'foreign' ) {
        return new WP_Error( 'kyasshu_oc', __( 'wp-content/object-cache.php belongs to another plugin. Switch that object cache off first; Kyasshu does not overwrite it.', 'kyasshu' ) );
    }
    $redis = kyasshu_oc_connect();
    if ( is_wp_error( $redis ) ) return $redis;
    $redis->close();

    // Other sites already use this Redis: switch the shared mode on right away
    $foreign = kyasshu_oc_foreign_prefixes();
    if ( $foreign && ! kyasshu_oc_shared() ) {
        kyasshu_update_setting( 'kyasshu_oc_shared', 1 );
        kyasshu_log( 'OBJECT CACHE: keys of other sites found (' . implode( ', ', $foreign ) . '), shared mode switched on' );
    }

    // Start clean: values written while no persistent cache was active may be outdated
    $cfg = kyasshu_oc_config();
    kyasshu_oc_delete_prefix( $cfg );

    return kyasshu_oc_copy_dropin();
}

/**
 * Readable key prefix from the site address: "https://vtubes.tokyo/" -> "vtubes_tokyo_3f9a".
 * The last four characters come from the installation path, so a copy of the site with the same
 * address (staging) still gets a prefix of its own.
 */
function kyasshu_oc_new_prefix(): string {
    $url  = (string) wp_parse_url( home_url(), PHP_URL_HOST ) . (string) wp_parse_url( home_url(), PHP_URL_PATH );
    $name = strtolower( trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '_', $url ), '_' ) );
    $name = $name !== '' ? substr( $name, 0, 40 ) : 'site';
    return $name . '_' . substr( md5( ABSPATH ), 0, 4 );
}

/** "Redis is shared with other sites" (switch on the Object cache tab). */
function kyasshu_oc_shared(): bool {
    return (bool) kyasshu_get_setting( 'kyasshu_oc_shared', 0 );
}

/**
 * Looks into Redis for keys that do not belong to this site (a quick sample, at most about 3000
 * keys, read-only). Returns the foreign prefixes found (text before the first ":"), at most 10.
 *
 * @return string[]|null null if Redis could not be asked
 */
function kyasshu_oc_foreign_prefixes(): ?array {
    $own   = kyasshu_oc_config()['prefix'];
    $redis = kyasshu_oc_running() ? $GLOBALS['wp_object_cache']->redis() : kyasshu_oc_connect();
    if ( ! $redis instanceof Redis ) return null;
    $found = [];
    try {
        $redis->setOption( Redis::OPT_SCAN, Redis::SCAN_RETRY );
        $it    = null;
        $round = 0;
        while ( $round++ < 3 && ( $keys = $redis->scan( $it, '*', 1000 ) ) !== false ) {
            foreach ( $keys as $key ) {
                $p = strstr( (string) $key, ':', true );
                $p = $p === false ? '(no prefix)' : $p;
                if ( $p !== $own ) $found[ $p ] = true;
                if ( count( $found ) >= 10 ) break 2;
            }
            if ( $it === 0 ) break;
        }
    } catch ( Throwable $e ) {
        return null;
    }
    return array_keys( $found );
}

/** Prefix written into the installed drop-in, or the one it will get when it is installed. */
function kyasshu_oc_site_prefix(): string {
    static $prefix = null;
    if ( $prefix !== null ) return $prefix;
    $file = kyasshu_oc_target();
    if ( is_file( $file ) ) {
        $head = (string) @file_get_contents( $file, false, null, 0, 4096 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- header of a local drop-in.
        if ( str_contains( $head, 'Kyasshu-Object-Cache:' ) && preg_match( "/const KYASSHU_OBJECT_CACHE_SITE_PREFIX = '([A-Za-z0-9_.-]*)';/", $head, $m ) && $m[1] !== '' ) {
            return $prefix = $m[1];
        }
    }
    return $prefix = kyasshu_oc_new_prefix();
}

/**
 * Copies the template atomically to wp-content/object-cache.php and writes the site's key prefix
 * into it (an update keeps the prefix the installed copy already has).
 */
function kyasshu_oc_copy_dropin() {
    $target = kyasshu_oc_target();
    $tmp    = $target . '.kyasshu-' . wp_generate_password( 8, false, false );
    $code   = (string) @file_get_contents( kyasshu_oc_source() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- template shipped with the plugin.
    $prefix = kyasshu_oc_site_prefix();
    $code   = str_replace(
        [ " * Kyasshu-Redis-Prefix: (none)", "const KYASSHU_OBJECT_CACHE_SITE_PREFIX = '';", 'const KYASSHU_OBJECT_CACHE_SHARED = false;' ],
        [ " * Kyasshu-Redis-Prefix: $prefix", "const KYASSHU_OBJECT_CACHE_SITE_PREFIX = '$prefix';", 'const KYASSHU_OBJECT_CACHE_SHARED = ' . ( kyasshu_oc_shared() ? 'true' : 'false' ) . ';' ],
        $code
    );
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- atomic install of a drop-in (temp file + rename).
    if ( $code === '' || ! str_contains( $code, "'$prefix'" ) || @file_put_contents( $tmp, $code ) === false || ! @rename( $tmp, $target ) ) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
        @unlink( $tmp );
        return new WP_Error( 'kyasshu_oc', __( 'wp-content/object-cache.php could not be written. Check that PHP may write into wp-content, or copy dropins/object-cache.php from the Kyasshu folder there yourself.', 'kyasshu' ) );
    }
    if ( function_exists( 'opcache_invalidate' ) ) @opcache_invalidate( $target, true );
    kyasshu_log( 'OBJECT CACHE: drop-in installed (' . KYASSHU_VERSION . ', prefix ' . $prefix . ')' );
    return true;
}

/**
 * Switches the object cache off: removes Kyasshu's drop-in (never another plugin's file)
 * and deletes this site's keys in Redis.
 */
function kyasshu_oc_disable(): bool {
    if ( kyasshu_oc_state()['state'] !== 'ours' ) return true;
    // Remove this installation's keys first, so nothing outdated is left for a later switch-on
    if ( kyasshu_oc_running() ) {
        wp_cache_flush();
    }
    // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Kyasshu's own drop-in.
    $ok = @unlink( kyasshu_oc_target() );
    if ( function_exists( 'opcache_invalidate' ) ) @opcache_invalidate( kyasshu_oc_target(), true );
    kyasshu_log( 'OBJECT CACHE: drop-in removed' );
    return $ok;
}

/** Deletes every key with this installation's prefix (used before the drop-in is active). */
function kyasshu_oc_delete_prefix( array $cfg ): void {
    $redis = kyasshu_oc_connect();
    if ( is_wp_error( $redis ) ) return;
    try {
        $redis->setOption( Redis::OPT_SCAN, Redis::SCAN_RETRY );
        $pattern = preg_replace( '/([*?\[\]\\\\])/', '\\\\$1', $cfg['prefix'] ) . ':*';
        $it      = null;
        while ( ( $keys = $redis->scan( $it, $pattern, 1000 ) ) !== false ) {
            if ( $keys ) {
                // UNLINK needs Redis 4.0; older servers get DEL
                try {
                    $r = $redis->unlink( $keys );
                } catch ( RedisException $e ) {
                    $r = false;
                }
                if ( $r === false ) $redis->del( $keys );
            }
            if ( $it === 0 ) break;
        }
        $redis->close();
    } catch ( Throwable $e ) {
        kyasshu_log( 'OBJECT CACHE: keys could not be removed: ' . $e->getMessage() );
    }
}

/** Replaces an older copy of Kyasshu's drop-in after a plugin update. */
function kyasshu_oc_maybe_update_dropin(): void {
    if ( ! current_user_can( 'manage_options' ) ) return;
    $state = kyasshu_oc_state();
    if ( $state['state'] === 'ours' && version_compare( $state['version'], KYASSHU_OBJECT_CACHE_TEMPLATE, '<' ) ) {
        kyasshu_oc_copy_dropin();
    }
}

/**
 * Facts for the settings page.
 *
 * @return array<string,mixed>
 */
function kyasshu_oc_info(): array {
    $cfg  = kyasshu_oc_config();
    $info = [
        'ext'       => class_exists( 'Redis' ),
        'igbinary'  => function_exists( 'igbinary_serialize' ),
        'state'     => kyasshu_oc_state(),
        'running'   => kyasshu_oc_running(),
        'error'     => isset( $GLOBALS['kyasshu_oc_status']['error'] ) ? (string) $GLOBALS['kyasshu_oc_status']['error'] : '',
        'address'   => kyasshu_oc_address( $cfg ),
        'prefix'    => $cfg['prefix'],
        'server'    => null,
    ];

    // Server facts only while the cache runs (no extra connection on every page view otherwise)
    if ( $info['running'] ) {
        try {
            $redis = $GLOBALS['wp_object_cache']->redis();
            $srv   = (array) $redis->info( 'server' );
            $mem   = (array) $redis->info( 'memory' );
            $st    = (array) $redis->info( 'stats' );
            $hits  = (int) ( $st['keyspace_hits'] ?? 0 );
            $miss  = (int) ( $st['keyspace_misses'] ?? 0 );
            $info['server'] = [
                'version' => (string) ( $srv['redis_version'] ?? ( $srv['valkey_version'] ?? '?' ) ),
                'memory'  => (string) ( $mem['used_memory_human'] ?? '?' ),
                'maxmem'  => (int) ( $mem['maxmemory'] ?? 0 ),
                'policy'  => (string) ( $mem['maxmemory_policy'] ?? '' ),
                'ratio'   => ( $hits + $miss ) > 0 ? round( $hits / ( $hits + $miss ) * 100, 1 ) : null,
            ];
        } catch ( Throwable $e ) {
            $info['error'] = $e->getMessage();
        }
    }
    return $info;
}

/**
 * Saves the "shared Redis" switch and writes it into the installed drop-in.
 *
 * @return true|WP_Error
 */
function kyasshu_oc_set_shared( bool $shared ) {
    $was = kyasshu_oc_shared();
    kyasshu_update_setting( 'kyasshu_oc_shared', $shared ? 1 : 0 );
    if ( kyasshu_oc_state()['state'] !== 'ours' ) return true;
    $r = kyasshu_oc_copy_dropin();
    // Switched on: the keys written so far have no lifetime; clear them once so every key of this
    // site gets the one-day limit from now on
    if ( $r === true && $shared && ! $was && kyasshu_oc_running() ) wp_cache_flush();
    return $r;
}
