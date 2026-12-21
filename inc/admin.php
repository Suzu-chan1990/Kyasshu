<?php
/**
 * Kyasshu admin page (Tegatai style): header, tab navigation, cards.
 *
 * Tabs: Overview, Cache, Compression, Preload, Frontend, Log.
 * Every tab has its own form and only saves its own fields, so a switch that is not on
 * the current tab is never reset by saving.
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'admin_menu', 'kyasshu_menu' );
add_action( 'admin_enqueue_scripts', 'kyasshu_admin_assets' );

function kyasshu_menu() {
    // Same menu entry and position as before
    add_menu_page( 'Kyasshu', 'Kyasshu', 'manage_options', 'kyasshu', 'kyasshu_render_admin', 'dashicons-performance', 99 );
}

/** Styles and script of the settings page, only on that page. */
function kyasshu_admin_assets( $hook ) {
    if ( $hook !== 'toplevel_page_kyasshu' ) return;
    wp_enqueue_style( 'kyasshu-admin', KYASSHU_URL . 'css/admin.css', [], KYASSHU_VERSION );
    wp_enqueue_script( 'kyasshu-admin', KYASSHU_URL . 'js/admin.js', [], KYASSHU_VERSION, [ 'in_footer' => true ] );
}

/** Text with <code> and <strong> only. */
function kyasshu_kses( string $html ): string {
    return wp_kses( $html, [ 'code' => [], 'strong' => [] ] );
}

/** Tabs and the switches / fields each tab saves. */
function kyasshu_admin_tabs(): array {
    return [
        'overview' => [ 'label' => __( 'Overview', 'kyasshu' ),    'toggles' => [],                                                              'fields' => [] ],
        'cache'    => [ 'label' => __( 'Cache', 'kyasshu' ),       'toggles' => [ 'kyasshu_enabled', 'kyasshu_minify_html', 'kyasshu_smart_purge' ], 'fields' => [ 'kyasshu_lifespan', 'kyasshu_exclusions' ] ],
        'compress' => [ 'label' => __( 'Compression', 'kyasshu' ), 'toggles' => [ 'kyasshu_zstd', 'kyasshu_dict' ],                                'fields' => [] ],
        'objcache' => [ 'label' => __( 'Object cache', 'kyasshu' ),'toggles' => [],                                                              'fields' => [] ],
        'preload'  => [ 'label' => __( 'Preload', 'kyasshu' ),     'toggles' => [ 'kyasshu_preload' ],                                             'fields' => [ 'kyasshu_sitemap_url' ] ],
        'frontend' => [ 'label' => __( 'Frontend', 'kyasshu' ),    'toggles' => array_merge( [ 'kyasshu_instant_page', 'kyasshu_lazy_load', 'kyasshu_tweak_bloat', 'kyasshu_tweak_dns', 'kyasshu_hb_front', 'kyasshu_hb_limit' ], kyasshu_site_tweak_keys() ), 'fields' => [ 'kyasshu_tweak_fonts' ] ],
        'database' => [ 'label' => __( 'Database', 'kyasshu' ),    'toggles' => [],                                                              'fields' => [] ],
        'log'      => [ 'label' => __( 'Log', 'kyasshu' ),         'toggles' => [ 'kyasshu_debug' ],                                               'fields' => [] ],
    ];
}

/**
 * Handles a submitted form. Returns the toast text ('' = nothing done).
 */
function kyasshu_admin_handle_post(): string {
    if ( ! isset( $_POST['kyasshu_action'] ) || ! check_admin_referer( 'kyasshu_admin_action', 'kyasshu_nonce' ) ) {
        return '';
    }
    if ( ! current_user_can( 'manage_options' ) ) return '';
    $act = sanitize_key( wp_unslash( $_POST['kyasshu_action'] ) );

    if ( $act === 'save' ) {
        $tab  = sanitize_key( wp_unslash( $_POST['kyasshu_tab'] ?? '' ) );
        $tabs = kyasshu_admin_tabs();
        if ( ! isset( $tabs[ $tab ] ) ) return '';

        $old_zstd = (int) kyasshu_get_setting( 'kyasshu_zstd', 1 );
        $old_dict = (int) kyasshu_get_setting( 'kyasshu_dict', 0 );

        foreach ( $tabs[ $tab ]['toggles'] as $key ) {
            kyasshu_update_setting( $key, isset( $_POST[ $key ] ) ? 1 : 0 );
        }
        foreach ( $tabs[ $tab ]['fields'] as $key ) {
            $raw = isset( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
            switch ( $key ) {
                case 'kyasshu_lifespan':
                    kyasshu_update_setting( $key, max( 0, (int) $raw ) );
                    break;
                case 'kyasshu_sitemap_url':
                    kyasshu_update_setting( $key, esc_url_raw( trim( $raw ) ) );
                    break;
                default:
                    kyasshu_update_setting( $key, $raw );
            }
        }

        $msg = __( 'Settings saved.', 'kyasshu' );
        if ( $tab === 'compress' ) {
            // A changed format needs fresh files, so the cache is rebuilt
            $new_zstd = (int) kyasshu_get_setting( 'kyasshu_zstd', 1 );
            $new_dict = (int) kyasshu_get_setting( 'kyasshu_dict', 0 );
            if ( $new_dict && ! $old_dict ) {
                $built = kyasshu_build_dictionary();
                $msg  .= ' ' . ( is_wp_error( $built )
                    /* translators: %s: error message */
                    ? sprintf( __( 'Dictionary: %s', 'kyasshu' ), $built->get_error_message() )
                    : __( 'Dictionary built, the cache is being rebuilt.', 'kyasshu' ) );
            } elseif ( ! $new_dict && $old_dict ) {
                kyasshu_remove_dictionary();
                $msg .= ' ' . __( 'Dictionary removed, the cache is being rebuilt.', 'kyasshu' );
            }
            if ( $new_zstd !== $old_zstd || $new_dict !== $old_dict ) kyasshu_purge_all();
        }
        return $msg;
    }

    if ( $act === 'flush' ) {
        kyasshu_purge_all();
        return '🔥 ' . __( 'Cache cleared, preloader started.', 'kyasshu' );
    }

    if ( $act === 'dict_build' ) {
        $built = kyasshu_build_dictionary();
        if ( is_wp_error( $built ) ) return '⚠️ ' . $built->get_error_message();
        kyasshu_purge_all();
        /* translators: 1: dictionary size, 2: number of pages */
        return '📖 ' . sprintf( __( 'Dictionary rebuilt (%1$s from %2$d pages), the cache is being rebuilt.', 'kyasshu' ), size_format( $built['size'] ), (int) $built['pages'] );
    }

    if ( $act === 'oc_enable' ) {
        $shared_before = kyasshu_oc_shared();
        $r = kyasshu_oc_enable();
        if ( is_wp_error( $r ) ) return '⚠️ ' . $r->get_error_message();
        $msg = '⚡ ' . __( 'Object cache switched on. It is used from the next page view.', 'kyasshu' );
        if ( ! $shared_before && kyasshu_oc_shared() ) {
            $msg .= ' ' . __( 'Other sites already use this Redis, so the shared mode was switched on as well.', 'kyasshu' );
        }
        return $msg;
    }

    if ( $act === 'oc_disable' ) {
        return kyasshu_oc_disable()
            ? __( 'Object cache switched off.', 'kyasshu' )
            : '⚠️ ' . __( 'wp-content/object-cache.php could not be removed. Delete it yourself.', 'kyasshu' );
    }

    if ( $act === 'oc_shared' ) {
        $on = isset( $_POST['kyasshu_oc_shared'] );
        $r  = kyasshu_oc_set_shared( $on );
        if ( is_wp_error( $r ) ) return '⚠️ ' . $r->get_error_message();
        return $on
            ? __( 'Shared mode on: every key of this site expires after one day at the latest.', 'kyasshu' )
            : __( 'Shared mode off.', 'kyasshu' );
    }

    if ( $act === 'oc_flush' ) {
        if ( ! kyasshu_oc_running() ) return '⚠️ ' . __( 'The object cache is not running.', 'kyasshu' );
        wp_cache_flush();
        return '🧹 ' . __( 'Object cache cleared (only the keys of this site).', 'kyasshu' );
    }

    if ( $act === 'db_autoload_off' || $act === 'db_autoload_on' ) {
        $name = isset( $_POST['kyasshu_option'] ) ? sanitize_text_field( wp_unslash( $_POST['kyasshu_option'] ) ) : '';
        $r    = kyasshu_autoload_set( $name, $act === 'db_autoload_on' );
        if ( is_wp_error( $r ) ) return '⚠️ ' . $r->get_error_message();
        return $act === 'db_autoload_on'
            /* translators: %s: option name */
            ? sprintf( __( '%s is autoloaded again.', 'kyasshu' ), $name )
            /* translators: %s: option name */
            : sprintf( __( '%s is no longer autoloaded; it is loaded only when it is needed.', 'kyasshu' ), $name );
    }

    if ( $act === 'db_orphans_scan' ) {
        $n = array_sum( kyasshu_orphans_count() );
        /* translators: %s: number of rows */
        return '🔎 ' . sprintf( __( 'Analysis finished: %s orphaned rows.', 'kyasshu' ), number_format_i18n( $n ) );
    }

    if ( $act === 'db_orphans_delete' ) {
        $r = kyasshu_orphans_delete();
        kyasshu_orphans_count();
        /* translators: %s: number of rows */
        $msg = '🧹 ' . sprintf( __( '%s orphaned rows deleted.', 'kyasshu' ), number_format_i18n( $r['deleted'] ) );
        return $r['done'] ? $msg : $msg . ' ' . __( 'Time limit reached – click again to continue.', 'kyasshu' );
    }

    if ( $act === 'db_clean' ) {
        /* translators: %d: number of removed rows */
        return '🧹 ' . sprintf( __( 'Database cleaned: %d entries.', 'kyasshu' ), (int) kyasshu_db_cleanup() );
    }

    if ( $act === 'test_log' ) {
        // Force a log entry (debug is enabled for this one call)
        $old_debug = kyasshu_get_setting( 'kyasshu_debug' );
        kyasshu_update_setting( 'kyasshu_debug', 1 );
        kyasshu_log( 'TEST ENTRY from Admin Panel at ' . wp_date( 'H:i:s' ) );
        if ( ! $old_debug ) kyasshu_update_setting( 'kyasshu_debug', 0 );
        return '📝 ' . __( 'Test entry written.', 'kyasshu' );
    }

    if ( $act === 'clear_log' ) {
        $file = KYASSHU_CACHE_ROOT . 'kyasshu-debug.log';
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- empties Kyasshu's own debug log.
        if ( is_file( $file ) ) @file_put_contents( $file, '' );
        return __( 'Log cleared.', 'kyasshu' );
    }

    return '';
}

/** Last lines of the debug log, newest first. */
function kyasshu_admin_log_tail( int $lines = 200 ): string {
    $file = KYASSHU_CACHE_ROOT . 'kyasshu-debug.log';
    if ( ! is_readable( $file ) ) return '';
    $size = filesize( $file );
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- reads only the end of a possibly big log.
    $fp   = @fopen( $file, 'rb' );
    if ( ! $fp ) return '';
    // Only read the end of a big log
    if ( $size > 262144 ) fseek( $fp, -262144, SEEK_END );
    $data = (string) stream_get_contents( $fp );
    // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
    fclose( $fp );
    $rows = array_slice( array_filter( explode( "\n", $data ), 'strlen' ), -$lines );
    return implode( "\n", array_reverse( $rows ) );
}

function kyasshu_render_admin() {
    if ( ! current_user_can( 'manage_options' ) ) return;

    $toast = kyasshu_admin_handle_post();

    $tabs = kyasshu_admin_tabs();
    $tab  = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab navigation only.
    $tab  = isset( $tabs[ $tab ] ) ? $tab : 'overview';
    $base = admin_url( 'admin.php?page=kyasshu' );

    $enabled = (int) kyasshu_get_setting( 'kyasshu_enabled', 1 );
    $caps    = kyasshu_capabilities( $tab === 'compress' || $tab === 'overview' ); // fresh here, so a newly installed tool shows up
    $dict    = kyasshu_dictionary();
    $queue   = get_option( 'kyasshu_preload_queue', [] );
    $queue_n = is_array( $queue ) ? count( $queue ) : 0;
    $formats = count( array_filter( kyasshu_active_formats() ) );
    $banner  = KYASSHU_URL . 'images/kyasshu-banner.webp';
    ?>
    <div class="kys-wrap">
        <div class="kys-header">
            <div class="kys-title"><img class="kys-banner" src="<?php echo esc_url( $banner ); ?>" width="772" height="250" alt="Kyasshu"></div>
            <div class="kys-badge">v<?php echo esc_html( KYASSHU_VERSION ); ?></div>
        </div>

        <nav class="kys-nav">
            <?php foreach ( $tabs as $key => $t ) : ?>
                <a class="kys-tab <?php echo $tab === $key ? 'active' : ''; ?>" href="<?php echo esc_url( $key === 'overview' ? $base : add_query_arg( 'tab', $key, $base ) ); ?>"><?php echo esc_html( $t['label'] ); ?></a>
            <?php endforeach; ?>
            <div class="kys-nav-info">
                <span class="kys-chip"><span class="kys-dot" style="background:<?php echo $enabled ? '#10b981' : '#ef4444'; ?>"></span><?php echo $enabled ? esc_html__( 'Cache on', 'kyasshu' ) : esc_html__( 'Cache off', 'kyasshu' ); ?></span>
                <span class="kys-chip"><span class="kys-dot" style="background:#06b6d4"></span><?php
                    /* translators: %d: number of active formats (of 5) */
                    echo esc_html( sprintf( __( '%d/5 formats active', 'kyasshu' ), (int) $formats ) );
                ?></span>
            </div>
        </nav>

        <?php if ( ! $enabled ) : ?>
            <div class="kys-alert"><?php esc_html_e( 'The cache engine is switched off. Switch it on under "Cache".', 'kyasshu' ); ?></div>
        <?php endif; ?>

        <?php
        switch ( $tab ) {
            case 'cache':    kyasshu_tab_cache();                    break;
            case 'compress': kyasshu_tab_compress( $caps, $dict );   break;
            case 'objcache': kyasshu_tab_objcache();                 break;
            case 'preload':  kyasshu_tab_preload( $queue_n );        break;
            case 'frontend': kyasshu_tab_frontend();                 break;
            case 'database': kyasshu_tab_database();                 break;
            case 'log':      kyasshu_tab_log();                      break;
            default:         kyasshu_tab_overview( $caps, $dict, $queue_n );
        }
        ?>
    </div>
    <?php if ( $toast !== '' ) : ?>
        <div class="kys-toast" id="kys-toast"><?php echo esc_html( $toast ); ?></div>
    <?php endif;
}

/* =================================================================
 * Building blocks
 * ================================================================= */

/** Opens a form for one tab (nonce + action + tab). */
function kyasshu_form_open( string $tab ): void {
    echo '<form method="post">';
    wp_nonce_field( 'kyasshu_admin_action', 'kyasshu_nonce' );
    echo '<input type="hidden" name="kyasshu_tab" value="' . esc_attr( $tab ) . '">';
}

/** Save button row, closes the form. */
function kyasshu_form_save(): void {
    echo '<div class="kys-actions"><button type="submit" name="kyasshu_action" value="save" class="kys-btn">' . esc_html__( 'Save', 'kyasshu' ) . '</button></div></form>';
}

/** One action button in its own small form (no settings are sent with it). $confirm asks first (js/admin.js). */
function kyasshu_action_button( string $action, string $label, string $class = 'kys-btn', string $confirm = '' ): void {
    echo '<form method="post" class="kys-inline">';
    wp_nonce_field( 'kyasshu_admin_action', 'kyasshu_nonce' );
    $data = $confirm !== '' ? ' data-kys-confirm="' . esc_attr( $confirm ) . '"' : '';
    echo '<button type="submit" name="kyasshu_action" value="' . esc_attr( $action ) . '" class="' . esc_attr( $class ) . '"' . $data . '>' . esc_html( $label ) . '</button>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $data is escaped above.
    echo '</form>';
}

/** Action button that sends one extra value (e.g. an option name) along. */
function kyasshu_action_button_with( string $action, string $field, string $value, string $label, string $class = 'kys-btn kys-btn-secondary kys-btn-small' ): void {
    echo '<form method="post" class="kys-inline">';
    wp_nonce_field( 'kyasshu_admin_action', 'kyasshu_nonce' );
    echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $value ) . '">';
    echo '<button type="submit" name="kyasshu_action" value="' . esc_attr( $action ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button>';
    echo '</form>';
}

/** Switch row. $disabled greys it out (format not available on this server). */
function kyasshu_switch( string $name, string $label, string $desc, $val, bool $disabled = false ): void {
    ?>
    <label class="kys-switch-row<?php echo $disabled ? ' is-disabled' : ''; ?>">
        <span class="kys-switch-text">
            <span class="kys-switch-label"><?php echo esc_html( $label ); ?></span>
            <span class="kys-desc"><?php echo esc_html( $desc ); ?></span>
        </span>
        <span class="kys-switch">
            <input type="checkbox" name="<?php echo esc_attr( $name ); ?>" value="1" <?php checked( (bool) $val ); ?> <?php disabled( $disabled && ! $val ); ?>>
            <span class="kys-slider"></span>
        </span>
    </label>
    <?php
}

/* =================================================================
 * Tabs
 * ================================================================= */

function kyasshu_tab_overview( array $caps, ?array $dict, int $queue_n ): void {
    $stats = kyasshu_get_stats();
    ?>
    <div class="kys-metrics">
        <div class="kys-metric">
            <div class="kys-metric-label"><?php esc_html_e( 'Cached pages', 'kyasshu' ); ?></div>
            <div class="kys-metric-value"><?php echo esc_html( (string) $stats['pages'] ); ?></div>
            <div class="kys-metric-note"><?php
                /* translators: %s: number of files */
                echo esc_html( sprintf( __( '%s files incl. every compressed copy', 'kyasshu' ), $stats['count'] ) );
            ?></div>
        </div>
        <div class="kys-metric">
            <div class="kys-metric-label"><?php esc_html_e( 'Disk space', 'kyasshu' ); ?></div>
            <div class="kys-metric-value info"><?php echo esc_html( (string) $stats['size'] ); ?></div>
        </div>
        <div class="kys-metric">
            <div class="kys-metric-label"><?php esc_html_e( 'Preload queue', 'kyasshu' ); ?></div>
            <div class="kys-metric-value <?php echo $queue_n ? 'warn' : 'ok'; ?>"><?php echo (int) $queue_n; ?></div>
            <div class="kys-metric-note"><?php echo $queue_n ? esc_html__( 'processed in batches by WP-Cron', 'kyasshu' ) : esc_html__( 'nothing pending', 'kyasshu' ); ?></div>
        </div>
        <div class="kys-metric">
            <div class="kys-metric-label"><?php esc_html_e( 'Dictionary', 'kyasshu' ); ?></div>
            <div class="kys-metric-value kys-metric-small <?php echo $dict ? 'ok' : ''; ?>"><?php echo $dict ? esc_html( size_format( $dict['size'] ) ) : esc_html__( 'off', 'kyasshu' ); ?></div>
            <div class="kys-metric-note"><?php echo $dict ? esc_html__( 'DCB / DCZ active', 'kyasshu' ) : esc_html__( 'switch it on under "Compression"', 'kyasshu' ); ?></div>
        </div>
    </div>

    <div class="kys-grid">
        <div class="kys-card">
            <h3><?php esc_html_e( 'Actions', 'kyasshu' ); ?></h3>
            <div class="kys-btn-row">
                <?php kyasshu_action_button( 'flush', '🔥 ' . __( 'Clear cache', 'kyasshu' ), 'kys-btn', __( 'Delete the whole cache and build it again?', 'kyasshu' ) ); ?>
                <?php kyasshu_action_button( 'db_clean', '🧹 ' . __( 'Clean database', 'kyasshu' ), 'kys-btn kys-btn-secondary', __( 'Permanently delete revisions, auto-drafts and spam comments?', 'kyasshu' ) ); ?>
            </div>
            <span class="kys-desc"><?php esc_html_e( '"Clear cache" deletes every page and starts the preloader. The database cleanup deletes revisions, auto-drafts older than 7 days, spam comments and expired transients – in batches, at most 20 seconds per click.', 'kyasshu' ); ?></span>
        </div>

        <div class="kys-card">
            <h3><?php esc_html_e( 'Formats on this server', 'kyasshu' ); ?></h3>
            <?php kyasshu_format_badges( $caps ); ?>
            <?php kyasshu_format_legend(); ?>
        </div>
    </div>

    <div class="kys-card">
        <h3><?php esc_html_e( 'System', 'kyasshu' ); ?></h3>
        <table class="kys-table kys-table-boxed">
            <tr><td><?php esc_html_e( 'Cache folder', 'kyasshu' ); ?></td><td><code><?php echo esc_html( KYASSHU_CACHE_ROOT ); ?></code></td></tr>
            <tr><td><?php esc_html_e( 'Log file', 'kyasshu' ); ?></td><td><code><?php echo esc_html( KYASSHU_CACHE_ROOT . 'kyasshu-debug.log' ); ?></code></td></tr>
            <tr><td>PHP</td><td><?php echo esc_html( PHP_VERSION ); ?> · <?php esc_html_e( 'Command-line tools', 'kyasshu' ); ?>
                <?php if ( kyasshu_can_exec() ) : ?>
                    <span class="kys-pill kys-pill-ok"><?php
                        /* translators: %s: PHP function name */
                        echo esc_html( sprintf( __( 'via %s()', 'kyasshu' ), kyasshu_runner() ) );
                    ?></span>
                <?php else : ?>
                    <span class="kys-pill kys-pill-bad"><?php esc_html_e( 'blocked', 'kyasshu' ); ?></span>
                <?php endif; ?>
            </td></tr>
            <tr><td><?php esc_html_e( 'Object cache', 'kyasshu' ); ?></td><td>
                <?php if ( kyasshu_oc_running() ) : ?>
                    <span class="kys-pill kys-pill-ok"><?php esc_html_e( 'Redis active', 'kyasshu' ); ?></span>
                <?php elseif ( kyasshu_oc_state()['state'] === 'foreign' ) : ?>
                    <span class="kys-pill"><?php esc_html_e( 'another plugin', 'kyasshu' ); ?></span>
                <?php else : ?>
                    <span class="kys-pill"><?php esc_html_e( 'off', 'kyasshu' ); ?></span>
                <?php endif; ?>
            </td></tr>
            <tr><td>WP-CLI</td><td><code>wp kyasshu flush</code> · <code>wp kyasshu gc</code> · <code>wp kyasshu warmup</code></td></tr>
        </table>
    </div>
    <?php
}

function kyasshu_tab_cache(): void {
    kyasshu_form_open( 'cache' );
    ?>
    <div class="kys-grid">
        <div class="kys-card">
            <h3><?php esc_html_e( 'Core & Speed', 'kyasshu' ); ?></h3>
            <?php
            kyasshu_switch( 'kyasshu_enabled', __( 'Cache engine', 'kyasshu' ), __( 'Switches the whole cache on or off', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_enabled', 1 ) );
            kyasshu_switch( 'kyasshu_smart_purge', __( 'Smart purge', 'kyasshu' ), __( 'On save, only delete and rewarm the pages that are affected', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_smart_purge', 1 ) );
            kyasshu_switch( 'kyasshu_minify_html', __( 'HTML minifier', 'kyasshu' ), __( 'Removes needless whitespace (experimental)', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_minify_html', 0 ) );
            ?>
        </div>
        <div class="kys-card">
            <h3><?php esc_html_e( 'Lifetime & exclusions', 'kyasshu' ); ?></h3>
            <label class="kys-label" for="kys-lifespan"><?php esc_html_e( 'Cache timeout (hours)', 'kyasshu' ); ?></label>
            <input id="kys-lifespan" type="number" min="0" name="kyasshu_lifespan" value="<?php echo esc_attr( (string) kyasshu_get_setting( 'kyasshu_lifespan', 10 ) ); ?>" class="kys-input kys-input-short">
            <span class="kys-desc"><?php esc_html_e( 'The hourly cleanup deletes older files. 0 = never.', 'kyasshu' ); ?></span>

            <label class="kys-label" for="kys-excl"><?php esc_html_e( 'Exclude (URLs, one per line)', 'kyasshu' ); ?></label>
            <textarea id="kys-excl" name="kyasshu_exclusions" class="kys-input" rows="5" placeholder="/shop/checkout"><?php echo esc_textarea( (string) kyasshu_get_setting( 'kyasshu_exclusions', '' ) ); ?></textarea>
        </div>
    </div>
    <?php
    kyasshu_form_save();
}

function kyasshu_tab_compress( array $caps, ?array $dict ): void {
    $has_dict_tool = $caps['dcb'] !== '' || $caps['dcz'] !== '';
    $dict_on       = (int) kyasshu_get_setting( 'kyasshu_dict', 0 );
    ?>
    <div class="kys-card">
        <h3><?php esc_html_e( 'Formats on this server', 'kyasshu' ); ?></h3>
        <?php kyasshu_format_badges( $caps ); ?>
        <?php kyasshu_format_legend(); ?>
        <span class="kys-desc"><?php echo kyasshu_kses( __( 'gzip and Brotli are always written when available. Every page is then stored as <code>index.html</code> plus <code>_gzip</code>, <code>_br</code>, <code>_zst</code>, <code>_dcb_…</code>, <code>_dcz_…</code>; the web server delivers the best file the browser understands. Every gzip copy is unpacked once and compared with the page before it is stored.', 'kyasshu' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kyasshu_kses() ?></span>
    </div>

    <div class="kys-grid">
        <div class="kys-card">
            <h3><?php esc_html_e( 'Settings', 'kyasshu' ); ?></h3>
            <?php kyasshu_form_open( 'compress' ); ?>
            <?php
            kyasshu_switch( 'kyasshu_zstd', 'zstd', $caps['zstd'] !== '' ? __( 'Writes index.html_zst (level 19)', 'kyasshu' ) : __( 'Not available – neither PHP zstd nor the zstd command-line tool', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_zstd', 1 ), $caps['zstd'] === '' );
            kyasshu_switch( 'kyasshu_dict', __( 'Compression dictionary (DCB / DCZ)', 'kyasshu' ), $has_dict_tool ? __( 'Own dictionary built from the pages of the site. Needs the server rules below.', 'kyasshu' ) : __( 'Not available – needs the brotli command-line tool 1.1 or newer, or zstd', 'kyasshu' ), $dict_on, ! $has_dict_tool );
            ?>
            <span class="kys-desc"><?php esc_html_e( 'A change clears the cache, so every page is written with the new formats.', 'kyasshu' ); ?></span>
            <?php kyasshu_form_save(); ?>
        </div>

        <div class="kys-card">
            <h3><?php esc_html_e( 'Dictionary', 'kyasshu' ); ?></h3>
            <?php if ( $dict ) : ?>
                <table class="kys-table kys-table-boxed">
                    <tr><td><?php esc_html_e( 'Hash', 'kyasshu' ); ?></td><td><code><?php echo esc_html( substr( $dict['id'], 0, 16 ) ); ?>…</code></td></tr>
                    <tr><td><?php esc_html_e( 'Size', 'kyasshu' ); ?></td><td><?php echo esc_html( size_format( $dict['size'] ) ); ?></td></tr>
                    <tr><td><?php esc_html_e( 'Built', 'kyasshu' ); ?></td><td><?php
                        /* translators: %s: time span, e.g. "3 hours" */
                        echo esc_html( sprintf( __( '%s ago', 'kyasshu' ), human_time_diff( (int) kyasshu_get_setting( 'kyasshu_dict_built', time() ) ) ) );
                    ?></td></tr>
                    <tr><td><?php esc_html_e( 'File', 'kyasshu' ); ?></td><td><a class="kys-link" href="<?php echo esc_url( $dict['url'] ); ?>" target="_blank" rel="noopener">dictionary/….dict ↗</a></td></tr>
                </table>
                <div class="kys-btn-row kys-mt">
                    <?php kyasshu_action_button( 'dict_build', '📖 ' . __( 'Rebuild dictionary', 'kyasshu' ), 'kys-btn kys-btn-secondary', __( 'Rebuild the dictionary? The whole cache is rebuilt afterwards.', 'kyasshu' ) ); ?>
                </div>
                <span class="kys-desc"><?php esc_html_e( 'Rebuilding is worth it after big changes to the theme or layout. nginx needs no reload for it.', 'kyasshu' ); ?></span>
            <?php elseif ( $dict_on ) : ?>
                <p class="kys-empty kys-empty-warn"><?php esc_html_e( 'No dictionary yet.', 'kyasshu' ); ?></p>
                <?php kyasshu_action_button( 'dict_build', '📖 ' . __( 'Build dictionary', 'kyasshu' ), 'kys-btn' ); ?>
            <?php else : ?>
                <p class="kys-empty kys-empty-muted"><?php esc_html_e( 'Switched off.', 'kyasshu' ); ?></p>
                <span class="kys-desc"><?php esc_html_e( 'With a dictionary the browser already knows header, navigation and footer – every further page is only a fraction of its size. Works in Chromium browsers over HTTPS; all others get zstd, Brotli or gzip.', 'kyasshu' ); ?></span>
            <?php endif; ?>
        </div>
    </div>

    <div class="kys-card">
        <h3><?php esc_html_e( 'Server rules', 'kyasshu' ); ?></h3>
        <?php
        // Preselect the server this site runs on (Apache and LiteSpeed both read the .htaccess)
        $software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
        $server   = ( str_contains( strtolower( $software ), 'apache' ) || str_contains( strtolower( $software ), 'litespeed' ) ) ? 'apache' : 'nginx';
        $paths    = kyasshu_rule_paths();
        ?>
        <div class="kys-detect kys-detect-<?php echo esc_attr( $paths['status'] ); ?>">
            <div class="kys-detect-head">
                <?php if ( $paths['status'] === 'ok' ) : ?>
                    <?php echo '✓ ' . esc_html__( 'Detected automatically – the rules below are ready for this site.', 'kyasshu' ); ?>
                <?php elseif ( $paths['status'] === 'mismatch' ) : ?>
                    <?php echo '⚠ ' . esc_html__( 'The paths do not clearly match – please check the rules before using them.', 'kyasshu' ); ?>
                <?php else : ?>
                    <?php esc_html_e( 'Document root unknown – the paths come from the WordPress configuration.', 'kyasshu' ); ?>
                <?php endif; ?>
            </div>
            <table class="kys-table">
                <tr><td><?php esc_html_e( 'Web server', 'kyasshu' ); ?></td><td><?php echo esc_html( $software !== '' ? $software : __( 'unknown', 'kyasshu' ) ); ?></td></tr>
                <tr><td><?php esc_html_e( 'Document root', 'kyasshu' ); ?></td><td><code><?php echo esc_html( $paths['docroot'] !== '' ? $paths['docroot'] : '–' ); ?></code></td></tr>
                <tr><td><?php esc_html_e( 'Cache folder', 'kyasshu' ); ?></td><td><code><?php echo esc_html( $paths['fs'] ); ?></code></td></tr>
                <tr><td><?php esc_html_e( 'URL path', 'kyasshu' ); ?></td><td><code><?php echo esc_html( $paths['web'] ); ?></code><?php if ( $paths['web'] !== $paths['web_from_url'] ) : ?> <span class="kys-desc kys-inline-desc"><?php
                    /* translators: %s: URL path */
                    echo kyasshu_kses( sprintf( __( '(WordPress reports <code>%s</code>)', 'kyasshu' ), esc_html( $paths['web_from_url'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kyasshu_kses()
                ?></span><?php endif; ?></td></tr>
            </table>
        </div>
        <div class="kys-seg" role="tablist">
            <button type="button" class="kys-seg-btn<?php echo $server === 'nginx' ? ' active' : ''; ?>" data-kys-rules="nginx">nginx</button>
            <button type="button" class="kys-seg-btn<?php echo $server === 'apache' ? ' active' : ''; ?>" data-kys-rules="apache">Apache / LiteSpeed</button>
        </div>

        <div class="kys-rules" data-kys-panel="nginx"<?php echo $server === 'nginx' ? '' : ' hidden'; ?>>
            <span class="kys-desc kys-mb"><?php echo kyasshu_kses( __( 'Into the <code>server { }</code> block, before the <code>location</code> blocks, then <code>nginx -t</code> and reload. Replaces an older Kyasshu block (before 2.9.0 a leftover compressed copy could be served without its page).', 'kyasshu' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kyasshu_kses() ?></span>
            <textarea readonly class="kys-input kys-code" rows="18" data-kys-select><?php echo esc_textarea( kyasshu_nginx_rules() ); ?></textarea>
        </div>
        <div class="kys-rules" data-kys-panel="apache"<?php echo $server === 'apache' ? '' : ' hidden'; ?>>
            <span class="kys-desc kys-mb"><?php echo kyasshu_kses( __( 'Into the <code>.htaccess</code> of the WordPress folder, <strong>above</strong> <code># BEGIN WordPress</code> (or into the vhost, which is faster). Needs <code>mod_rewrite</code> and <code>mod_headers</code>; no reload needed.', 'kyasshu' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kyasshu_kses() ?></span>
            <textarea readonly class="kys-input kys-code" rows="18" data-kys-select><?php echo esc_textarea( kyasshu_apache_rules() ); ?></textarea>
        </div>
        <span class="kys-desc"><?php esc_html_e( 'Without these rules the files just sit unused in the cache. A new dictionary needs no change to the rules.', 'kyasshu' ); ?></span>
    </div>
    <?php
}

function kyasshu_tab_objcache(): void {
    $i       = kyasshu_oc_info();
    $state   = $i['state']['state'];
    $cfg     = kyasshu_oc_config();
    $shared  = kyasshu_oc_shared();
    $foreign = ( $state !== 'foreign' && $i['ext'] ) ? kyasshu_oc_foreign_prefixes() : null;
    ?>
    <?php if ( $foreign && ! $shared ) : ?>
        <div class="kys-alert"><?php
            /* translators: %s: list of key prefixes */
            echo esc_html( sprintf( __( 'This Redis is also used by other sites or programs (keys found with: %s). Switch on "Redis is shared with other sites" below.', 'kyasshu' ), implode( ', ', $foreign ) ) );
        ?></div>
    <?php endif; ?>
    <div class="kys-grid">
        <div class="kys-card">
            <h3><?php esc_html_e( 'Redis object cache', 'kyasshu' ); ?></h3>
            <table class="kys-table kys-table-boxed">
                <tr><td><?php esc_html_e( 'Status', 'kyasshu' ); ?></td><td>
                    <?php if ( $i['running'] ) : ?>
                        <span class="kys-pill kys-pill-ok"><?php esc_html_e( 'active', 'kyasshu' ); ?></span>
                    <?php elseif ( $state === 'ours' ) : ?>
                        <span class="kys-pill kys-pill-bad"><?php esc_html_e( 'installed, but not connected', 'kyasshu' ); ?></span>
                    <?php elseif ( $state === 'foreign' ) : ?>
                        <span class="kys-pill"><?php esc_html_e( 'another plugin provides the object cache', 'kyasshu' ); ?></span>
                    <?php else : ?>
                        <span class="kys-pill"><?php esc_html_e( 'off', 'kyasshu' ); ?></span>
                    <?php endif; ?>
                </td></tr>
                <tr><td><?php esc_html_e( 'PHP extension', 'kyasshu' ); ?></td><td>
                    <?php echo $i['ext'] ? '<span class="kys-pill kys-pill-ok">phpredis</span>' : '<span class="kys-pill kys-pill-bad">' . esc_html__( 'missing', 'kyasshu' ) . '</span>'; ?>
                    <?php if ( $i['igbinary'] ) : ?><span class="kys-pill kys-pill-ok">igbinary</span><?php endif; ?>
                </td></tr>
                <tr><td><?php esc_html_e( 'Server', 'kyasshu' ); ?></td><td><code><?php echo esc_html( $i['address'] ); ?></code></td></tr>
                <tr><td><?php esc_html_e( 'Key prefix', 'kyasshu' ); ?></td><td><code><?php echo esc_html( $i['prefix'] ); ?>:</code>
                    <span class="kys-desc kys-inline-desc"><?php echo defined( 'KYASSHU_REDIS_PREFIX' ) ? esc_html__( '(from KYASSHU_REDIS_PREFIX in wp-config.php)', 'kyasshu' ) : esc_html__( '(set automatically from the site address – nothing to configure)', 'kyasshu' ); ?></span></td></tr>
                <?php if ( is_array( $i['server'] ) ) : ?>
                    <tr><td><?php esc_html_e( 'Redis version', 'kyasshu' ); ?></td><td><?php echo esc_html( $i['server']['version'] ); ?></td></tr>
                    <tr><td><?php esc_html_e( 'Memory', 'kyasshu' ); ?></td><td><?php
                        echo esc_html( $i['server']['memory'] );
                        if ( $i['server']['maxmem'] > 0 ) echo ' / ' . esc_html( size_format( $i['server']['maxmem'] ) ) . ' · ' . esc_html( $i['server']['policy'] );
                    ?></td></tr>
                    <?php if ( $i['server']['ratio'] !== null ) : ?>
                        <tr><td><?php esc_html_e( 'Hit rate (whole server)', 'kyasshu' ); ?></td><td><?php echo esc_html( number_format_i18n( $i['server']['ratio'], 1 ) ); ?> %</td></tr>
                    <?php endif; ?>
                <?php endif; ?>
                <?php if ( $i['error'] !== '' ) : ?>
                    <tr><td><?php esc_html_e( 'Last error', 'kyasshu' ); ?></td><td><?php echo esc_html( $i['error'] ); ?></td></tr>
                <?php endif; ?>
            </table>
            <div class="kys-btn-row kys-mt">
                <?php if ( $state === 'ours' ) : ?>
                    <?php kyasshu_action_button( 'oc_flush', '🧹 ' . __( 'Clear object cache', 'kyasshu' ), 'kys-btn kys-btn-secondary' ); ?>
                    <?php kyasshu_action_button( 'oc_disable', __( 'Switch off', 'kyasshu' ), 'kys-btn kys-btn-secondary kys-btn-danger', __( 'Switch the object cache off and remove wp-content/object-cache.php?', 'kyasshu' ) ); ?>
                <?php elseif ( $state === 'none' ) : ?>
                    <?php kyasshu_action_button( 'oc_enable', '⚡ ' . __( 'Switch on', 'kyasshu' ), 'kys-btn' ); ?>
                <?php endif; ?>
            </div>
            <?php if ( $state !== 'foreign' ) : ?>
                <form method="post" class="kys-mt">
                    <?php wp_nonce_field( 'kyasshu_admin_action', 'kyasshu_nonce' ); ?>
                    <?php kyasshu_switch( 'kyasshu_oc_shared', __( 'Redis is shared with other sites', 'kyasshu' ), __( 'Switch this on when other WordPress sites or programs use the same Redis. Every site keeps its own key prefix anyway; in shared mode every key of this site also expires after one day at the latest, so one site cannot fill the shared memory.', 'kyasshu' ), $shared ); ?>
                    <?php if ( is_array( $foreign ) ) : ?>
                        <span class="kys-desc"><?php echo $foreign
                            /* translators: %s: list of key prefixes */
                            ? esc_html( sprintf( __( 'Other keys in this Redis: %s', 'kyasshu' ), implode( ', ', $foreign ) ) )
                            : esc_html__( 'No keys of other sites found in this Redis.', 'kyasshu' ); ?></span>
                    <?php endif; ?>
                    <div class="kys-actions"><button type="submit" name="kyasshu_action" value="oc_shared" class="kys-btn kys-btn-secondary"><?php esc_html_e( 'Save', 'kyasshu' ); ?></button></div>
                </form>
            <?php endif; ?>
            <?php if ( $state === 'foreign' ) : ?>
                <span class="kys-desc"><?php esc_html_e( 'wp-content/object-cache.php comes from another plugin. Kyasshu leaves it alone; switch that plugin\'s object cache off first if you want to use Kyasshu\'s.', 'kyasshu' ); ?></span>
            <?php endif; ?>
        </div>

        <div class="kys-card">
            <h3><?php esc_html_e( 'What it does', 'kyasshu' ); ?></h3>
            <span class="kys-desc"><?php esc_html_e( 'Pages in Kyasshu\'s page cache are delivered by the web server without PHP; the object cache speeds up everything else: the admin, logged-in users, building pages for the preloader, WP-Cron and WP-CLI. Options, post data and query results are kept in Redis instead of being loaded from the database on every request.', 'kyasshu' ); ?></span>
            <span class="kys-desc"><?php esc_html_e( '"Clear cache" only removes pages; the object cache has its own button. Clearing it only deletes the keys of this site, never the rest of the Redis server.', 'kyasshu' ); ?></span>
            <span class="kys-desc"><?php esc_html_e( 'If Redis cannot be reached, WordPress simply runs without the object cache.', 'kyasshu' ); ?></span>
            <h3 class="kys-h3-spaced"><?php esc_html_e( 'Settings in wp-config.php (optional)', 'kyasshu' ); ?></h3>
            <?php
            // The values this site uses right now, ready to copy
            $lines   = [];
            $lines[] = $cfg['socket'] !== ''
                ? "define( 'KYASSHU_REDIS_SOCKET', '" . $cfg['socket'] . "' );"
                : "define( 'KYASSHU_REDIS_HOST', '" . $cfg['host'] . "' );\ndefine( 'KYASSHU_REDIS_PORT', " . (int) $cfg['port'] . ' );';
            $lines[] = "define( 'KYASSHU_REDIS_DATABASE', " . (int) $cfg['database'] . ' );';
            $lines[] = "define( 'KYASSHU_REDIS_PREFIX', '" . $cfg['prefix'] . "' ); // " . ( defined( 'KYASSHU_REDIS_PREFIX' ) ? 'set in wp-config.php' : 'automatic; this line is only needed to change it' );
            $lines[] = $cfg['password'] !== '' ? "define( 'KYASSHU_REDIS_PASSWORD', '********' );" : "// define( 'KYASSHU_REDIS_PASSWORD', '' );";
            $lines[] = "define( 'KYASSHU_REDIS_MAXTTL', " . (int) $cfg['maxttl'] . ' ); // ' . ( $cfg['maxttl'] > 0 ? 'seconds' : '0 = as WordPress asks' );
            $lines[] = ! empty( $cfg['tls'] )
                ? "define( 'KYASSHU_REDIS_TLS', true ); // TLS " . $cfg['tls_version'] . ( $cfg['tls_ca'] !== '' ? ', CA ' . $cfg['tls_ca'] : '' )
                : "// define( 'KYASSHU_REDIS_TLS', true ); // + KYASSHU_REDIS_TLS_CAFILE for a remote Redis";
            $lines[] = '// Emergency switch: WordPress runs without the drop-in';
            $lines[] = "// define( 'KYASSHU_OBJECT_CACHE_DISABLE', true );";
            ?>
            <textarea readonly class="kys-input kys-code" rows="10" data-kys-select><?php echo esc_textarea( implode( "\n", $lines ) ); ?></textarea>
            <span class="kys-desc"><?php esc_html_e( 'These are the values this site uses right now. Nothing has to be added to wp-config.php: without settings Kyasshu uses 127.0.0.1:6379, database 0 and the prefix made from the site address. Copy a line only to change a value.', 'kyasshu' ); ?></span>
        </div>
    </div>
    <?php
}

function kyasshu_tab_preload( int $queue_n ): void {
    kyasshu_form_open( 'preload' );
    ?>
    <div class="kys-grid">
        <div class="kys-card">
            <h3><?php esc_html_e( 'Preloader', 'kyasshu' ); ?></h3>
            <?php kyasshu_switch( 'kyasshu_preload', __( 'Auto preloader', 'kyasshu' ), __( 'Warms the cache again after every "Clear cache"', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_preload', 1 ) ); ?>
            <span class="kys-desc"><?php
                /* translators: %d: number of pending URLs */
                echo kyasshu_kses( sprintf( __( 'Only the preloader writes cache files – normal visitors never do. It works through a queue with WP-Cron, 20 pages per batch. Pending: <strong>%d</strong>', 'kyasshu' ), (int) $queue_n ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kyasshu_kses()
            ?></span>
        </div>
        <div class="kys-card">
            <h3><?php esc_html_e( 'Sources', 'kyasshu' ); ?></h3>
            <label class="kys-label" for="kys-sitemap"><?php esc_html_e( 'Sitemap URL (optional)', 'kyasshu' ); ?></label>
            <input id="kys-sitemap" type="url" name="kyasshu_sitemap_url" value="<?php echo esc_attr( (string) kyasshu_get_setting( 'kyasshu_sitemap_url', '' ) ); ?>" class="kys-input" placeholder="https://example.com/sitemap.xml">
            <span class="kys-desc"><?php echo kyasshu_kses( __( 'Without a sitemap only the home page is preloaded; smart purge rewarms changed posts, their archives and the home page by itself. For everything at once: <code>wp kyasshu warmup</code>.', 'kyasshu' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- kyasshu_kses() ?></span>
        </div>
    </div>
    <?php
    kyasshu_form_save();
}

function kyasshu_tab_frontend(): void {
    kyasshu_form_open( 'frontend' );
    ?>
    <div class="kys-grid">
        <div class="kys-card">
            <h3><?php esc_html_e( 'Loading & display', 'kyasshu' ); ?></h3>
            <?php
            kyasshu_switch( 'kyasshu_instant_page', __( 'Instant Page', 'kyasshu' ), __( 'Preloads a link as soon as the pointer rests on it (instant.page, bundled)', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_instant_page', 1 ) );
            kyasshu_switch( 'kyasshu_lazy_load', __( 'Native lazy load', 'kyasshu' ), __( 'Images in the content only load when they become visible', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_lazy_load', 0 ) );
            kyasshu_switch( 'kyasshu_tweak_dns', __( 'DNS prefetch', 'kyasshu' ), __( 'Resolves YouTube, i.ytimg.com and Google Fonts in advance', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_tweak_dns', 1 ) );
            kyasshu_switch( 'kyasshu_yt_facade', __( 'YouTube facade', 'kyasshu' ), __( 'Shows a preview image instead of the YouTube player; the player loads on click', 'kyasshu' ), kyasshu_tweak_on( 'kyasshu_yt_facade' ) );
            kyasshu_switch( 'kyasshu_render_fix', __( 'Rendering CSS', 'kyasshu' ), __( 'content-visibility:auto for posts: off-screen cards are rendered later', 'kyasshu' ), kyasshu_tweak_on( 'kyasshu_render_fix' ) );
            ?>
            <label class="kys-label" for="kys-fonts"><?php esc_html_e( 'Preload local fonts (one URL per line)', 'kyasshu' ); ?></label>
            <textarea id="kys-fonts" name="kyasshu_tweak_fonts" class="kys-input" rows="4" placeholder="/wp-content/themes/mytheme/fonts/inter.woff2"><?php echo esc_textarea( (string) kyasshu_get_setting( 'kyasshu_tweak_fonts', '' ) ); ?></textarea>
        </div>
        <div class="kys-card">
            <h3><?php esc_html_e( 'Bloat & Heartbeat', 'kyasshu' ); ?></h3>
            <?php
            kyasshu_switch( 'kyasshu_tweak_bloat', __( 'Remove bloat', 'kyasshu' ), __( 'Emoji scripts, wp-embed, oEmbed links and XML-RPC off', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_tweak_bloat', 1 ) );
            kyasshu_switch( 'kyasshu_hb_front', __( 'Heartbeat off in the frontend', 'kyasshu' ), __( 'No Heartbeat script for visitors', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_hb_front', 1 ) );
            kyasshu_switch( 'kyasshu_hb_limit', __( 'Throttle Heartbeat', 'kyasshu' ), __( 'Only every 60 seconds in the admin', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_hb_limit', 1 ) );
            ?>
            <h3 class="kys-h3-spaced"><?php esc_html_e( 'Database load', 'kyasshu' ); ?></h3>
            <?php
            kyasshu_switch( 'kyasshu_search_titles', __( 'Search in titles only', 'kyasshu' ), __( 'The site search only looks at post titles (much faster on big sites)', 'kyasshu' ), kyasshu_tweak_on( 'kyasshu_search_titles' ) );
            kyasshu_switch( 'kyasshu_no_found_rows', __( 'No row counting', 'kyasshu' ), __( 'Main queries skip counting all results. Only for themes with infinite scroll: numbered pagination stops working.', 'kyasshu' ), kyasshu_tweak_on( 'kyasshu_no_found_rows' ) );
            kyasshu_switch( 'kyasshu_no_guess_404', __( 'No 404 guessing', 'kyasshu' ), __( 'WordPress no longer looks for a similar URL when a page is not found', 'kyasshu' ), kyasshu_tweak_on( 'kyasshu_no_guess_404' ) );
            ?>
        </div>
    </div>
    <?php
    kyasshu_form_save();
}

/** Owner of an option with its status (active, inactive, must-use, theme, not installed). */
function kyasshu_owner_cell( string $label, string $status ): void {
    $pills = [
        'active'    => [ 'kys-pill-ok', __( 'active', 'kyasshu' ) ],
        'inactive'  => [ '', __( 'inactive', 'kyasshu' ) ],
        'mu'        => [ 'kys-pill-ok', __( 'must-use', 'kyasshu' ) ],
        'theme'     => [ 'kys-pill-ok', __( 'theme', 'kyasshu' ) ],
    ];
    if ( $status === 'none' ) {
        echo '<span class="kys-pill kys-pill-bad">' . esc_html__( 'not found in any installed plugin', 'kyasshu' ) . '</span>';
        echo ' <span class="kys-desc kys-inline-desc">' . esc_html__( 'probably left over from a removed plugin', 'kyasshu' ) . '</span>';
        return;
    }
    echo esc_html( $label );
    if ( isset( $pills[ $status ] ) ) {
        echo ' <span class="kys-pill ' . esc_attr( $pills[ $status ][0] ) . '">' . esc_html( $pills[ $status ][1] ) . '</span>';
    }
}

function kyasshu_tab_database(): void {
    $report  = kyasshu_autoload_report( 30 );
    $changed = (array) kyasshu_get_setting( 'kyasshu_autoload_off', [] );
    $orphans = get_transient( 'kyasshu_orphans' );
    $kinds   = kyasshu_orphan_kinds();
    // Site Health warns from 800 KB of autoloaded data on
    $warn    = $report['total'] > 800 * KB_IN_BYTES;
    ?>
    <div class="kys-metrics">
        <div class="kys-metric">
            <div class="kys-metric-label"><?php esc_html_e( 'Autoloaded data', 'kyasshu' ); ?></div>
            <div class="kys-metric-value <?php echo $warn ? 'warn' : 'ok'; ?>"><?php echo esc_html( size_format( $report['total'], 1 ) ); ?></div>
            <div class="kys-metric-note"><?php
                /* translators: %s: number of options */
                echo esc_html( sprintf( __( '%s options, loaded on every request', 'kyasshu' ), number_format_i18n( $report['count'] ) ) );
            ?></div>
        </div>
        <div class="kys-metric">
            <div class="kys-metric-label"><?php esc_html_e( 'Orphaned rows', 'kyasshu' ); ?></div>
            <div class="kys-metric-value <?php echo is_array( $orphans ) && array_sum( $orphans['counts'] ) ? 'warn' : ''; ?>"><?php echo is_array( $orphans ) ? esc_html( number_format_i18n( array_sum( $orphans['counts'] ) ) ) : '–'; ?></div>
            <div class="kys-metric-note"><?php
                echo is_array( $orphans )
                    /* translators: %s: time span */
                    ? esc_html( sprintf( __( 'analysed %s ago', 'kyasshu' ), human_time_diff( (int) $orphans['time'] ) ) )
                    : esc_html__( 'not analysed yet', 'kyasshu' );
            ?></div>
        </div>
    </div>

    <div class="kys-card">
        <h3><?php esc_html_e( 'Autoload', 'kyasshu' ); ?> <span class="kys-h3-note"><?php esc_html_e( 'the 30 biggest options', 'kyasshu' ); ?></span></h3>
        <span class="kys-desc kys-mb"><?php esc_html_e( 'These options are read from the database (or the object cache) on every single request, even when nothing on the page uses them. WordPress Site Health warns from 800 KB on. "Do not autoload" keeps the option and its value; it is just loaded when a plugin asks for it. Nothing is deleted, and every change can be undone below.', 'kyasshu' ); ?></span>
        <span class="kys-desc kys-mb"><?php esc_html_e( 'The owner is found by searching the code of all installed plugins, must-use plugins and themes for the option name (kept for a day, searched again when plugins change). Options of inactive plugins or of no installed plugin at all are the usual candidates.', 'kyasshu' ); ?></span>
        <?php if ( $warn ) : ?>
            <div class="kys-alert"><?php esc_html_e( 'More than 800 KB are autoloaded. Look for big options of plugins you no longer use.', 'kyasshu' ); ?></div>
        <?php endif; ?>
        <table class="kys-table kys-table-boxed">
            <tr><th><?php esc_html_e( 'Option', 'kyasshu' ); ?></th><th><?php esc_html_e( 'Size', 'kyasshu' ); ?></th><th><?php esc_html_e( 'Probably from', 'kyasshu' ); ?></th><th></th></tr>
            <?php foreach ( $report['rows'] as $row ) : ?>
                <tr>
                    <td><code><?php echo esc_html( $row['name'] ); ?></code></td>
                    <td><?php echo esc_html( size_format( $row['size'], 1 ) ); ?></td>
                    <td><?php kyasshu_owner_cell( $row['origin'], $row['status'] ); ?></td>
                    <td><?php
                        if ( $row['protected'] ) {
                            echo '<span class="kys-pill" title="' . esc_attr__( 'WordPress needs this option on every request', 'kyasshu' ) . '">🔒 ' . esc_html__( 'needed', 'kyasshu' ) . '</span>';
                        } else {
                            kyasshu_action_button_with( 'db_autoload_off', 'kyasshu_option', $row['name'], __( 'Do not autoload', 'kyasshu' ) );
                        }
                    ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php if ( $changed ) : ?>
            <h3 class="kys-h3-spaced"><?php esc_html_e( 'No longer autoloaded (changed by Kyasshu)', 'kyasshu' ); ?></h3>
            <table class="kys-table kys-table-boxed">
                <?php foreach ( $changed as $name ) : ?>
                    <tr><td><code><?php echo esc_html( (string) $name ); ?></code></td><td><?php kyasshu_action_button_with( 'db_autoload_on', 'kyasshu_option', (string) $name, __( 'Autoload again', 'kyasshu' ) ); ?></td></tr>
                <?php endforeach; ?>
            </table>
        <?php endif; ?>
    </div>

    <div class="kys-grid">
        <div class="kys-card">
            <h3><?php esc_html_e( 'Orphaned data', 'kyasshu' ); ?></h3>
            <span class="kys-desc kys-mb"><?php esc_html_e( 'Rows that belong to posts, comments, terms or users that no longer exist. They are never shown anywhere and only make the tables bigger and slower.', 'kyasshu' ); ?></span>
            <table class="kys-table kys-table-boxed">
                <?php foreach ( $kinds as $key => $k ) : ?>
                    <tr><td><?php echo esc_html( $k['label'] ); ?></td><td><?php echo is_array( $orphans ) ? esc_html( number_format_i18n( (int) ( $orphans['counts'][ $key ] ?? 0 ) ) ) : '–'; ?></td></tr>
                <?php endforeach; ?>
            </table>
            <div class="kys-btn-row kys-mt">
                <?php kyasshu_action_button( 'db_orphans_scan', '🔎 ' . __( 'Analyse', 'kyasshu' ), 'kys-btn kys-btn-secondary' ); ?>
                <?php if ( is_array( $orphans ) && array_sum( $orphans['counts'] ) ) : ?>
                    <?php kyasshu_action_button( 'db_orphans_delete', '🧹 ' . __( 'Delete orphaned data', 'kyasshu' ), 'kys-btn', __( 'Permanently delete the orphaned rows? Make a database backup first.', 'kyasshu' ) ); ?>
                <?php endif; ?>
            </div>
            <span class="kys-desc"><?php esc_html_e( 'The analysis only reads. Deleting works in batches of 1000 rows, at most 20 seconds per click.', 'kyasshu' ); ?></span>
        </div>

        <div class="kys-card">
            <h3><?php esc_html_e( 'Cleanup', 'kyasshu' ); ?></h3>
            <span class="kys-desc kys-mb"><?php esc_html_e( 'Revisions, auto-drafts older than 7 days, spam comments and expired transients – in batches, at most 20 seconds per click.', 'kyasshu' ); ?></span>
            <?php kyasshu_action_button( 'db_clean', '🧹 ' . __( 'Clean database', 'kyasshu' ), 'kys-btn kys-btn-secondary', __( 'Permanently delete revisions, auto-drafts and spam comments?', 'kyasshu' ) ); ?>
        </div>
    </div>
    <?php
}

function kyasshu_tab_log(): void {
    $tail = kyasshu_admin_log_tail();
    ?>
    <div class="kys-card">
        <h3><?php esc_html_e( 'Debug', 'kyasshu' ); ?></h3>
        <?php kyasshu_form_open( 'log' ); ?>
        <?php kyasshu_switch( 'kyasshu_debug', __( 'Debug mode', 'kyasshu' ), __( 'Writes every cache action into kyasshu-debug.log in the cache folder', 'kyasshu' ), kyasshu_get_setting( 'kyasshu_debug', 0 ) ); ?>
        <?php kyasshu_form_save(); ?>
    </div>

    <div class="kys-card">
        <h3><?php esc_html_e( 'Log', 'kyasshu' ); ?> <span class="kys-h3-note"><?php esc_html_e( 'newest entries first', 'kyasshu' ); ?></span></h3>
        <div class="kys-btn-row kys-mb">
            <?php kyasshu_action_button( 'test_log', '📝 ' . __( 'Test entry', 'kyasshu' ), 'kys-btn kys-btn-secondary' ); ?>
            <?php kyasshu_action_button( 'clear_log', __( 'Clear log', 'kyasshu' ), 'kys-btn kys-btn-secondary kys-btn-danger', __( 'Really clear the log?', 'kyasshu' ) ); ?>
        </div>
        <div class="kys-terminal"><?php echo $tail !== '' ? esc_html( $tail ) : esc_html__( 'No entries yet.', 'kyasshu' ); ?></div>
    </div>
    <?php
}

/**
 * Format badges with three states:
 * green = in use (works on this server and switched on), grey = works but switched off,
 * struck through = does not work on this server (the capability test failed).
 */
function kyasshu_format_badges( array $caps ): void {
    $active = kyasshu_active_formats();
    echo '<div class="kys-formats">';
    foreach ( [ 'gzip' => 'gzip', 'br' => 'Brotli', 'zstd' => 'zstd', 'dcb' => 'DCB', 'dcz' => 'DCZ' ] as $k => $label ) {
        $how = $caps[ $k ] ?? '';
        if ( $how === '' ) {
            $state = 'is-off';
            $note  = __( 'missing', 'kyasshu' );
            $tip   = __( 'Not available on this server (test failed)', 'kyasshu' );
            $why   = get_transient( 'kyasshu_caps_why' );
            if ( is_array( $why ) && ! empty( $why[ $k ] ) ) $tip .= ': ' . $why[ $k ];
        } else {
            $state = ! empty( $active[ $k ] ) ? 'is-on' : 'is-avail';
            $note  = ! empty( $active[ $k ] ) ? __( 'active', 'kyasshu' ) : __( 'off', 'kyasshu' );
            /* translators: %s: path of the command-line tool */
            $tip   = ( $how === 'php' ? __( 'PHP extension', 'kyasshu' ) : sprintf( __( 'CLI: %s', 'kyasshu' ), $how ) )
                   . ( $state === 'is-avail' ? ' – ' . __( 'available, but switched off', 'kyasshu' ) : '' );
        }
        echo '<span class="kys-format ' . esc_attr( $state ) . '" title="' . esc_attr( $tip ) . '">' . esc_html( $label )
           . '<small>' . esc_html( $note ) . '</small></span>';
    }
    echo '</div>';
    // Reasons for missing formats, visible without hovering
    $why = get_transient( 'kyasshu_caps_why' );
    if ( is_array( $why ) ) {
        foreach ( $why as $k => $reason ) {
            if ( ( $caps[ $k ] ?? '' ) !== '' || $reason === '' ) continue;
            /* translators: 1: format name, 2: reason */
            echo '<span class="kys-desc kys-format-why">' . esc_html( sprintf( __( '%1$s missing: %2$s', 'kyasshu' ), $k, $reason ) ) . '</span>';
        }
    }
}

function kyasshu_format_legend(): void {
    echo '<span class="kys-desc"><span class="kys-legend is-on"></span>' . esc_html__( 'active – is written', 'kyasshu' )
       . ' &nbsp; <span class="kys-legend is-avail"></span>' . esc_html__( 'available, but off', 'kyasshu' )
       . ' &nbsp; <span class="kys-legend is-off"></span>' . esc_html__( 'missing on the server.', 'kyasshu' ) . ' '
       . esc_html__( 'Every format is tested with a small sample compression; hovering shows whether the PHP extension or the command-line tool is used.', 'kyasshu' ) . '</span>';
}
