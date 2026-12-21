<?php
/**
 * Kyasshu Object Cache – persistent object cache for WordPress (Redis).
 *
 * Kyasshu-Object-Cache: 2.10.1
 *
 * This file is a WordPress drop-in. Kyasshu copies it to wp-content/object-cache.php when the
 * object cache is switched on, and removes it again when it is switched off, deactivated or
 * uninstalled. It runs before any plugin is loaded, so it does not depend on Kyasshu itself.
 *
 * Settings (wp-config.php, all optional):
 *   KYASSHU_REDIS_HOST      default 127.0.0.1
 *   KYASSHU_REDIS_PORT      default 6379
 *   KYASSHU_REDIS_SOCKET    path of a Unix socket, used instead of host and port
 *   KYASSHU_REDIS_USERNAME  ACL user (Redis 6+)
 *   KYASSHU_REDIS_PASSWORD
 *   KYASSHU_REDIS_DATABASE  default 0
 *   KYASSHU_REDIS_PREFIX    key prefix (A-Z a-z 0-9 _ . -); default: kys_ + hash of WP_CACHE_KEY_SALT
 *                           (or database and table prefix) and the installation path
 *   KYASSHU_REDIS_TIMEOUT   connect and read timeout in seconds, default 1
 *   KYASSHU_REDIS_TLS       true = connect with TLS (Redis 6+ with tls-port)
 *   KYASSHU_REDIS_TLS_CAFILE  CA certificate file for TLS (optional)
 *   KYASSHU_REDIS_TLS_VERIFY  false = do not check the server certificate (not recommended)
 *   KYASSHU_REDIS_TLS_VERSION '1.3' = allow TLS 1.3 (default '1.2', see kyasshu_oc_dropin_connect())
 *
 * Requirements: Redis 2.6 or newer (Lua for atomic counters); 4.0 or newer recommended (UNLINK,
 * older versions fall back to DEL). Valkey works the same way.
 *   KYASSHU_REDIS_MAXTTL    longest lifetime of a key in seconds, 0 = as WordPress asks
 *                           (default; one day when Redis is marked as shared)
 *   KYASSHU_OBJECT_CACHE_DISABLE  true = this file does nothing, WordPress uses its own cache
 *
 * If the Redis extension is missing or Redis cannot be reached, this file defines nothing and
 * WordPress falls back to its normal (per-request) cache: the site keeps working.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

/** Version of this drop-in; Kyasshu replaces an older copy automatically. */
define( 'KYASSHU_OBJECT_CACHE_VERSION', '2.10.1' );

/*
 * Key prefix of this site, written by Kyasshu when it installs this file: the site address plus
 * four characters from the installation path, e.g. "vtubes_tokyo_3f9a". Kept on updates.
 * Kyasshu-Redis-Prefix: (none)
 */
const KYASSHU_OBJECT_CACHE_SITE_PREFIX = '';

/*
 * Redis is shared with other sites (switch on Kyasshu's Object cache tab, written into this file).
 * Then every key gets a lifetime of at most one day unless KYASSHU_REDIS_MAXTTL says otherwise,
 * so one site cannot fill the shared memory with keys that never expire.
 */
const KYASSHU_OBJECT_CACHE_SHARED = false;

/**
 * Connection settings and key prefix. The same logic lives in Kyasshu (kyasshu_oc_config()),
 * so the settings page can test a connection before this file is installed.
 */
function kyasshu_oc_dropin_config(): array {
    $c = static function ( string $name, $default ) {
        return defined( $name ) ? constant( $name ) : $default;
    };

    // 1. KYASSHU_REDIS_PREFIX from wp-config.php, used as given (only plain characters)
    // 2. the prefix Kyasshu wrote into this file (site address, e.g. "vtubes_tokyo_3f9a")
    // 3. a hash of WP_CACHE_KEY_SALT (or database and table prefix) and the installation path
    // Every way gives one prefix per site, so several sites can share one Redis
    $prefix = preg_replace( '/[^A-Za-z0-9_.-]/', '', (string) $c( 'KYASSHU_REDIS_PREFIX', '' ) );
    if ( $prefix === '' ) {
        $prefix = preg_replace( '/[^A-Za-z0-9_.-]/', '', KYASSHU_OBJECT_CACHE_SITE_PREFIX );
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
        'maxttl'   => (int) $c( 'KYASSHU_REDIS_MAXTTL', KYASSHU_OBJECT_CACHE_SHARED ? 86400 : 0 ),
        'prefix'   => rtrim( (string) $prefix, ':' ),
    ];
}

/**
 * Opens the Redis connection. Returns the connection or an error message.
 *
 * @return Redis|string
 */
function kyasshu_oc_dropin_connect( array $cfg ) {
    if ( ! class_exists( 'Redis' ) ) return 'PHP extension "redis" is not loaded';
    try {
        $redis = new Redis();
        if ( $cfg['socket'] !== '' ) {
            $ok = $redis->connect( $cfg['socket'], 0, $cfg['timeout'] );
        } elseif ( $cfg['tls'] ) {
            // TLS connection (Redis 6+ with tls-port); certificates are checked unless switched off
            $ssl = [ 'verify_peer' => $cfg['tls_verify'], 'verify_peer_name' => $cfg['tls_verify'] ];
            if ( $cfg['tls_ca'] !== '' ) $ssl['cafile'] = $cfg['tls_ca'];
            // TLS 1.2 by default: with TLS 1.3, phpredis 5.x can block forever while it reads the
            // session tickets after the handshake (the read timeout does not apply there), which
            // would hang the whole site. KYASSHU_REDIS_TLS_VERSION '1.3' allows TLS 1.3.
            $ssl['crypto_method'] = $cfg['tls_version'] === '1.3'
                ? STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
                : STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
            $ok = $redis->connect( 'tls://' . $cfg['host'], $cfg['port'], $cfg['timeout'], null, 0, $cfg['timeout'], [ 'stream' => $ssl ] );
        } else {
            $ok = $redis->connect( $cfg['host'], $cfg['port'], $cfg['timeout'] );
        }
        if ( ! $ok ) return 'connection failed';
        $redis->setOption( Redis::OPT_READ_TIMEOUT, $cfg['timeout'] );
        if ( $cfg['password'] !== '' ) {
            $auth = $cfg['username'] !== '' ? [ $cfg['username'], $cfg['password'] ] : $cfg['password'];
            if ( ! $redis->auth( $auth ) ) return 'authentication failed';
        }
        if ( $cfg['database'] > 0 && ! $redis->select( $cfg['database'] ) ) return 'database ' . $cfg['database'] . ' cannot be selected';
        // An open socket is not enough (e.g. a plain connection to a TLS port): Redis must answer
        if ( $redis->ping() === false ) return 'Redis does not answer';
        return $redis;
    } catch ( Throwable $e ) {
        return $e->getMessage();
    }
}

// Switched off in wp-config.php, or no Redis: define nothing. WordPress then loads its own
// per-request cache and treats the object cache as not external (transients go to the database).
// The class and the wp_cache_*() functions below are declared inside an if-block on purpose:
// PHP would declare them at compile time on file level, even after an early return.
if ( defined( 'KYASSHU_OBJECT_CACHE_DISABLE' ) && KYASSHU_OBJECT_CACHE_DISABLE ) {
    $GLOBALS['kyasshu_oc_status'] = [ 'active' => false, 'error' => 'switched off with KYASSHU_OBJECT_CACHE_DISABLE' ];
    $GLOBALS['kyasshu_oc_redis'] = null;
} else {
    // $GLOBALS on purpose: WordPress includes this file inside a function (wp_start_object_cache),
    // so a plain variable here would be local to that function
    $GLOBALS['kyasshu_oc_redis'] = kyasshu_oc_dropin_connect( kyasshu_oc_dropin_config() );
    $GLOBALS['kyasshu_oc_status'] = $GLOBALS['kyasshu_oc_redis'] instanceof Redis
        ? [ 'active' => true, 'error' => '' ]
        : [ 'active' => false, 'error' => (string) $GLOBALS['kyasshu_oc_redis'] ];
}

if ( $GLOBALS['kyasshu_oc_redis'] instanceof Redis ) :

/**
 * The object cache: every value is kept for the request in memory and, unless its group is
 * non-persistent, in Redis.
 */
class WP_Object_Cache {

    /** Values of this request, by group and key. */
    private array $cache = [];

    /** Groups shared by all sites of a multisite network. */
    private array $global_groups = [];

    /** Groups that are only kept for the request. */
    private array $non_persistent_groups = [];

    public int $cache_hits = 0;
    public int $cache_misses = 0;
    public int $redis_calls = 0;

    public string $blog_prefix = '';
    public bool $multisite = false;

    /** Key prefix of this installation. */
    public string $prefix;

    private ?Redis $redis;
    private int $maxttl;
    private bool $igbinary;

    public function __construct( Redis $redis, array $cfg ) {
        $this->redis     = $redis;
        $this->prefix    = $cfg['prefix'];
        $this->maxttl    = max( 0, $cfg['maxttl'] );
        $this->igbinary  = function_exists( 'igbinary_serialize' );
        $this->multisite = is_multisite();
        $this->blog_prefix = $this->multisite ? get_current_blog_id() . ':' : '';
    }

    /* ---------------- helpers ---------------- */

    private static function valid_key( $key ): bool {
        if ( is_int( $key ) ) return true;
        if ( is_string( $key ) && trim( $key ) !== '' ) return true;
        $type = gettype( $key );
        if ( function_exists( '_doing_it_wrong' ) ) {
            _doing_it_wrong(
                'WP_Object_Cache',
                is_string( $key ) ? 'Cache key must not be an empty string.' : 'Cache key must be an integer or a non-empty string, ' . $type . ' given.',
                '6.1.0'
            );
        }
        return false;
    }

    private static function group( $group ): string {
        return ( $group === '' || $group === null ) ? 'default' : (string) $group;
    }

    private function persistent( string $group ): bool {
        return $this->redis !== null && ! isset( $this->non_persistent_groups[ $group ] );
    }

    /** Redis key of a cache entry. */
    private function rkey( $key, string $group ): string {
        $site = isset( $this->global_groups[ $group ] ) ? '' : $this->blog_prefix;
        return $this->prefix . ':' . $site . $group . ':' . $key;
    }

    /** Runtime key (per site for non-global groups, like WordPress core). */
    private function mkey( $key, string $group ): string {
        return ( $this->multisite && ! isset( $this->global_groups[ $group ] ) ) ? $this->blog_prefix . $key : (string) $key;
    }

    /**
     * Value as stored in Redis. Integers are stored as plain digits ("42", "-3"), so INCRBY can
     * work on them directly; everything else is serialized with a one-letter marker ("i" =
     * igbinary, "s" = PHP), which never starts a plain number.
     */
    private function pack( $value ): string {
        if ( is_int( $value ) ) return (string) $value;
        return $this->igbinary ? 'i' . igbinary_serialize( $value ) : 's' . serialize( $value );
    }

    /** @return array{0:bool,1:mixed} found, value */
    private function unpack( $raw ): array {
        if ( ! is_string( $raw ) || $raw === '' ) return [ false, false ];
        if ( preg_match( '/^-?[0-9]+$/D', $raw ) ) return [ true, (int) $raw ];
        if ( $raw[0] === 'i' && $this->igbinary ) {
            $v = @igbinary_unserialize( substr( $raw, 1 ) );
            return [ $v !== null || substr( $raw, 1 ) === igbinary_serialize( null ), $v ];
        }
        if ( $raw[0] === 's' ) {
            $body = substr( $raw, 1 );
            $v    = @unserialize( $body, [ 'allowed_classes' => true ] );
            return [ $v !== false || $body === 'b:0;', $v ];
        }
        return [ false, false ];
    }

    private function ttl( $expire ): int {
        $expire = max( 0, (int) $expire );
        if ( $this->maxttl > 0 && ( $expire === 0 || $expire > $this->maxttl ) ) $expire = $this->maxttl;
        return $expire;
    }

    private static function copy( $value ) {
        return is_object( $value ) ? clone $value : $value;
    }

    /** A Redis error ends Redis use for this request; the runtime cache keeps working. */
    private function fail( Throwable $e ): void {
        $this->redis = null;
        $GLOBALS['kyasshu_oc_status'] = [ 'active' => false, 'error' => 'Redis error during the request: ' . $e->getMessage() ];
        if ( function_exists( 'error_log' ) ) error_log( 'Kyasshu object cache: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
    }

    /** Glob-escapes text for SCAN MATCH patterns. */
    private static function glob( string $s ): string {
        return (string) preg_replace( '/([*?\[\]\\\\])/', '\\\\$1', $s );
    }

    /* ---------------- API ---------------- */

    public function add( $key, $data, $group = 'default', $expire = 0 ) {
        if ( function_exists( 'wp_suspend_cache_addition' ) && wp_suspend_cache_addition() ) return false;
        if ( ! self::valid_key( $key ) ) return false;
        $group = self::group( $group );
        $mk    = $this->mkey( $key, $group );

        if ( isset( $this->cache[ $group ] ) && array_key_exists( $mk, $this->cache[ $group ] ) ) return false;

        if ( $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                $ttl  = $this->ttl( $expire );
                $opts = $ttl > 0 ? [ 'nx', 'ex' => $ttl ] : [ 'nx' ];
                if ( ! $this->redis->set( $this->rkey( $key, $group ), $this->pack( $data ), $opts ) ) return false;
            } catch ( Throwable $e ) {
                $this->fail( $e );
            }
        }
        $this->cache[ $group ][ $mk ] = self::copy( $data );
        return true;
    }

    public function add_multiple( array $data, $group = '', $expire = 0 ): array {
        $out = [];
        foreach ( $data as $key => $value ) $out[ $key ] = $this->add( $key, $value, $group, $expire );
        return $out;
    }

    public function replace( $key, $data, $group = 'default', $expire = 0 ) {
        if ( ! self::valid_key( $key ) ) return false;
        $group = self::group( $group );
        $mk    = $this->mkey( $key, $group );

        if ( $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                $ttl  = $this->ttl( $expire );
                $opts = $ttl > 0 ? [ 'xx', 'ex' => $ttl ] : [ 'xx' ];
                if ( ! $this->redis->set( $this->rkey( $key, $group ), $this->pack( $data ), $opts ) ) return false;
            } catch ( Throwable $e ) {
                $this->fail( $e );
                if ( ! isset( $this->cache[ $group ] ) || ! array_key_exists( $mk, $this->cache[ $group ] ) ) return false;
            }
        } elseif ( ! isset( $this->cache[ $group ] ) || ! array_key_exists( $mk, $this->cache[ $group ] ) ) {
            return false;
        }
        $this->cache[ $group ][ $mk ] = self::copy( $data );
        return true;
    }

    public function set( $key, $data, $group = 'default', $expire = 0 ) {
        if ( ! self::valid_key( $key ) ) return false;
        $group = self::group( $group );

        if ( $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                $ttl = $this->ttl( $expire );
                $rk  = $this->rkey( $key, $group );
                $ok  = $ttl > 0 ? $this->redis->setex( $rk, $ttl, $this->pack( $data ) ) : $this->redis->set( $rk, $this->pack( $data ) );
                if ( ! $ok ) return false;
            } catch ( Throwable $e ) {
                $this->fail( $e );
            }
        }
        $this->cache[ $group ][ $this->mkey( $key, $group ) ] = self::copy( $data );
        return true;
    }

    public function set_multiple( array $data, $group = '', $expire = 0 ): array {
        $group = self::group( $group );
        $out   = [];
        $valid = [];
        foreach ( $data as $key => $value ) {
            if ( self::valid_key( $key ) ) {
                $valid[ $key ] = $value;
            } else {
                $out[ $key ] = false;
            }
        }
        if ( $valid && $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                $ttl  = $this->ttl( $expire );
                $pipe = $this->redis->multi( Redis::PIPELINE );
                foreach ( $valid as $key => $value ) {
                    $rk = $this->rkey( $key, $group );
                    $ttl > 0 ? $pipe->setex( $rk, $ttl, $this->pack( $value ) ) : $pipe->set( $rk, $this->pack( $value ) );
                }
                $pipe->exec();
            } catch ( Throwable $e ) {
                $this->fail( $e );
            }
        }
        foreach ( $valid as $key => $value ) {
            $this->cache[ $group ][ $this->mkey( $key, $group ) ] = self::copy( $value );
            $out[ $key ] = true;
        }
        return $out;
    }

    public function get( $key, $group = 'default', $force = false, &$found = null ) {
        if ( ! self::valid_key( $key ) ) {
            $found = false;
            return false;
        }
        $group = self::group( $group );
        $mk    = $this->mkey( $key, $group );

        if ( ! $force && isset( $this->cache[ $group ] ) && array_key_exists( $mk, $this->cache[ $group ] ) ) {
            $found = true;
            $this->cache_hits++;
            return self::copy( $this->cache[ $group ][ $mk ] );
        }

        if ( $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                [ $ok, $value ] = $this->unpack( $this->redis->get( $this->rkey( $key, $group ) ) );
                if ( $ok ) {
                    $this->cache[ $group ][ $mk ] = $value;
                    $found = true;
                    $this->cache_hits++;
                    return self::copy( $value );
                }
            } catch ( Throwable $e ) {
                $this->fail( $e );
            }
        } elseif ( $force && isset( $this->cache[ $group ] ) && array_key_exists( $mk, $this->cache[ $group ] ) ) {
            // Non-persistent group: "force" can only mean the runtime value
            $found = true;
            $this->cache_hits++;
            return self::copy( $this->cache[ $group ][ $mk ] );
        }

        $found = false;
        $this->cache_misses++;
        return false;
    }

    public function get_multiple( $keys, $group = 'default', $force = false ): array {
        $group = self::group( $group );
        $out   = [];
        $fetch = [];
        foreach ( $keys as $key ) {
            if ( ! self::valid_key( $key ) ) {
                $out[ $key ] = false;
                continue;
            }
            $mk = $this->mkey( $key, $group );
            if ( ! $force && isset( $this->cache[ $group ] ) && array_key_exists( $mk, $this->cache[ $group ] ) ) {
                $out[ $key ] = self::copy( $this->cache[ $group ][ $mk ] );
                $this->cache_hits++;
            } else {
                $out[ $key ] = false;
                $fetch[]     = $key;
            }
        }
        if ( $fetch && $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                $raw = $this->redis->mget( array_map( fn( $k ) => $this->rkey( $k, $group ), $fetch ) );
                foreach ( $fetch as $i => $key ) {
                    [ $ok, $value ] = $this->unpack( $raw[ $i ] ?? false );
                    if ( $ok ) {
                        $this->cache[ $group ][ $this->mkey( $key, $group ) ] = $value;
                        $out[ $key ] = self::copy( $value );
                        $this->cache_hits++;
                    } else {
                        $this->cache_misses++;
                    }
                }
                return $out;
            } catch ( Throwable $e ) {
                $this->fail( $e );
            }
        }
        $this->cache_misses += count( $fetch );
        return $out;
    }

    public function delete( $key, $group = 'default', $deprecated = false ) {
        if ( ! self::valid_key( $key ) ) return false;
        $group   = self::group( $group );
        $mk      = $this->mkey( $key, $group );
        $existed = isset( $this->cache[ $group ] ) && array_key_exists( $mk, $this->cache[ $group ] );
        unset( $this->cache[ $group ][ $mk ] );

        if ( $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                return (bool) $this->redis->del( $this->rkey( $key, $group ) ) || $existed;
            } catch ( Throwable $e ) {
                $this->fail( $e );
            }
        }
        return $existed;
    }

    public function delete_multiple( array $keys, $group = '' ): array {
        $out = [];
        foreach ( $keys as $key ) $out[ $key ] = $this->delete( $key, $group );
        return $out;
    }

    public function incr( $key, $offset = 1, $group = 'default' ) {
        return $this->step( $key, (int) $offset, $group );
    }

    public function decr( $key, $offset = 1, $group = 'default' ) {
        return $this->step( $key, -(int) $offset, $group );
    }

    /**
     * Atomic counter step in Redis (Lua, so no other request can come in between):
     * missing key -> false; plain integer -> INCRBY (keeps the lifetime), or 0 if the result would
     * be negative (lifetime kept as well, like WordPress core never goes below 0); anything else
     * -> "not a counter", which PHP then handles once and stores as a plain integer.
     */
    private const STEP_LUA = <<<'LUA'
local v = redis.call('GET', KEYS[1])
if not v then return {0} end
if not string.match(v, '^%-?%d+$') then return {1} end
local offset = tonumber(ARGV[1])
if tonumber(v) + offset >= 0 then
    return {2, redis.call('INCRBY', KEYS[1], offset)}
end
local ttl = redis.call('PTTL', KEYS[1])
redis.call('SET', KEYS[1], '0')
if ttl > 0 then redis.call('PEXPIRE', KEYS[1], ttl) end
return {2, 0}
LUA;

    /** incr/decr like WordPress core: no value = false, never below 0; atomic in Redis. */
    private function step( $key, int $offset, $group ) {
        if ( ! self::valid_key( $key ) ) return false;
        $group = self::group( $group );
        $mk    = $this->mkey( $key, $group );

        if ( $this->persistent( $group ) ) {
            try {
                $this->redis_calls++;
                $rk  = $this->rkey( $key, $group );
                $res = $this->redis->eval( self::STEP_LUA, [ $rk, $offset ], 1 );
                if ( is_array( $res ) && (int) $res[0] === 0 ) {
                    unset( $this->cache[ $group ][ $mk ] );
                    return false; // no such key
                }
                if ( is_array( $res ) && (int) $res[0] === 2 ) {
                    $value = (int) $res[1];
                    $this->cache[ $group ][ $mk ] = $value;
                    return $value;
                }
                // Not a plain integer (e.g. stored as "5" string or by an older drop-in): convert
                // once in PHP, keeping the lifetime; later steps are atomic
                [ $ok, $old ] = $this->unpack( $this->redis->get( $rk ) );
                if ( ! $ok ) return false;
                $value = max( 0, ( is_numeric( $old ) ? (int) $old : 0 ) + $offset );
                $ttl   = (int) $this->redis->pttl( $rk );
                $ttl > 0 ? $this->redis->psetex( $rk, $ttl, (string) $value ) : $this->redis->set( $rk, (string) $value );
                $this->cache[ $group ][ $mk ] = $value;
                return $value;
            } catch ( Throwable $e ) {
                $this->fail( $e );
            }
        }

        // Runtime only (non-persistent group, or Redis gone during this request)
        if ( ! isset( $this->cache[ $group ] ) || ! array_key_exists( $mk, $this->cache[ $group ] ) ) return false;
        $value = $this->cache[ $group ][ $mk ];
        $value = max( 0, ( is_numeric( $value ) ? (int) $value : 0 ) + $offset );
        $this->cache[ $group ][ $mk ] = $value;
        return $value;
    }

    /**
     * Removes every key of this installation (all sites of a network), nothing else:
     * other sites on the same Redis keep their cache.
     */
    public function flush(): bool {
        $this->cache = [];
        if ( $this->redis === null ) return true;
        return $this->delete_pattern( self::glob( $this->prefix ) . ':*' );
    }

    public function flush_runtime(): bool {
        $this->cache = [];
        return true;
    }

    /** Removes one group (on every site of a network, like the WordPress default cache). */
    public function flush_group( $group ): bool {
        $group = self::group( $group );
        unset( $this->cache[ $group ] );
        if ( $this->redis === null || isset( $this->non_persistent_groups[ $group ] ) ) return true;
        $g = self::glob( $group );
        $p = self::glob( $this->prefix );
        $ok = $this->delete_pattern( $p . ':' . $g . ':*' );
        if ( $this->multisite && ! isset( $this->global_groups[ $group ] ) ) {
            $ok = $this->delete_pattern( $p . ':[0-9]*:' . $g . ':*' ) && $ok;
        }
        return $ok;
    }

    /** null = not known yet; false once Redis turned UNLINK down (older than 4.0). */
    private ?bool $can_unlink = null;

    /** Deletes keys: UNLINK (frees memory in the background), DEL on Redis older than 4.0. */
    private function remove_keys( array $keys ): void {
        if ( $this->can_unlink !== false ) {
            try {
                $r = $this->redis->unlink( $keys );
                if ( $r !== false ) {
                    $this->can_unlink = true;
                    return;
                }
            } catch ( RedisException $e ) {
                // "unknown command": fall through to DEL
            }
            $this->can_unlink = false;
        }
        $this->redis->del( $keys );
    }

    /** SCAN + UNLINK (or DEL) in batches (no KEYS, no FLUSHDB). */
    private function delete_pattern( string $pattern ): bool {
        try {
            $this->redis->setOption( Redis::OPT_SCAN, Redis::SCAN_RETRY );
            $it = null;
            while ( ( $keys = $this->redis->scan( $it, $pattern, 1000 ) ) !== false ) {
                $this->redis_calls++;
                if ( $keys ) $this->remove_keys( $keys );
                if ( $it === 0 ) break;
            }
            return true;
        } catch ( Throwable $e ) {
            $this->fail( $e );
            return false;
        }
    }

    public function add_global_groups( $groups ): void {
        foreach ( (array) $groups as $g ) $this->global_groups[ (string) $g ] = true;
    }

    public function add_non_persistent_groups( $groups ): void {
        foreach ( (array) $groups as $g ) $this->non_persistent_groups[ (string) $g ] = true;
    }

    public function switch_to_blog( $blog_id ): void {
        $this->blog_prefix = $this->multisite ? (int) $blog_id . ':' : '';
    }

    public function is_connected(): bool {
        return $this->redis !== null;
    }

    public function redis(): ?Redis {
        return $this->redis;
    }

    public function close(): bool {
        if ( $this->redis !== null ) {
            try {
                $this->redis->close();
            } catch ( Throwable $e ) {
                // Connection already gone: nothing to close
            }
        }
        return true;
    }

    public function stats(): void {
        echo '<p><strong>Kyasshu object cache (Redis)</strong><br>';
        echo 'Hits: ' . (int) $this->cache_hits . '<br>';
        echo 'Misses: ' . (int) $this->cache_misses . '<br>';
        echo 'Redis calls: ' . (int) $this->redis_calls . '</p>';
    }
}

/* ---------------- functions WordPress calls ---------------- */

function wp_cache_init() {
    $GLOBALS['wp_object_cache'] = new WP_Object_Cache( $GLOBALS['kyasshu_oc_redis'], kyasshu_oc_dropin_config() );
}

function wp_cache_add( $key, $data, $group = '', $expire = 0 ) {
    return $GLOBALS['wp_object_cache']->add( $key, $data, $group, (int) $expire );
}

function wp_cache_add_multiple( array $data, $group = '', $expire = 0 ) {
    return $GLOBALS['wp_object_cache']->add_multiple( $data, $group, (int) $expire );
}

function wp_cache_replace( $key, $data, $group = '', $expire = 0 ) {
    return $GLOBALS['wp_object_cache']->replace( $key, $data, $group, (int) $expire );
}

function wp_cache_set( $key, $data, $group = '', $expire = 0 ) {
    return $GLOBALS['wp_object_cache']->set( $key, $data, $group, (int) $expire );
}

function wp_cache_set_multiple( array $data, $group = '', $expire = 0 ) {
    return $GLOBALS['wp_object_cache']->set_multiple( $data, $group, (int) $expire );
}

function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
    return $GLOBALS['wp_object_cache']->get( $key, $group, $force, $found );
}

function wp_cache_get_multiple( $keys, $group = '', $force = false ) {
    return $GLOBALS['wp_object_cache']->get_multiple( $keys, $group, $force );
}

function wp_cache_delete( $key, $group = '' ) {
    return $GLOBALS['wp_object_cache']->delete( $key, $group );
}

function wp_cache_delete_multiple( array $keys, $group = '' ) {
    return $GLOBALS['wp_object_cache']->delete_multiple( $keys, $group );
}

function wp_cache_incr( $key, $offset = 1, $group = '' ) {
    return $GLOBALS['wp_object_cache']->incr( $key, $offset, $group );
}

function wp_cache_decr( $key, $offset = 1, $group = '' ) {
    return $GLOBALS['wp_object_cache']->decr( $key, $offset, $group );
}

function wp_cache_flush() {
    return $GLOBALS['wp_object_cache']->flush();
}

function wp_cache_flush_runtime() {
    return $GLOBALS['wp_object_cache']->flush_runtime();
}

function wp_cache_flush_group( $group ) {
    return $GLOBALS['wp_object_cache']->flush_group( $group );
}

function wp_cache_supports( $feature ) {
    return in_array( $feature, [ 'add_multiple', 'set_multiple', 'get_multiple', 'delete_multiple', 'flush_runtime', 'flush_group' ], true );
}

function wp_cache_close() {
    return $GLOBALS['wp_object_cache']->close();
}

function wp_cache_add_global_groups( $groups ) {
    $GLOBALS['wp_object_cache']->add_global_groups( $groups );
}

function wp_cache_add_non_persistent_groups( $groups ) {
    $GLOBALS['wp_object_cache']->add_non_persistent_groups( $groups );
}

function wp_cache_switch_to_blog( $blog_id ) {
    $GLOBALS['wp_object_cache']->switch_to_blog( $blog_id );
}

/** Deprecated in WordPress 3.5; kept for old plugins. */
function wp_cache_reset() {
    if ( function_exists( '_deprecated_function' ) ) _deprecated_function( __FUNCTION__, '3.5.0', 'wp_cache_switch_to_blog()' );
    return false;
}

endif;
