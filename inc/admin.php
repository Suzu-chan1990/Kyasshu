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
        'preload'  => [ 'label' => __( 'Preload', 'kyasshu' ),     'toggles' => [ 'kyasshu_preload' ],                                             'fields' => [ 'kyasshu_sitemap_url' ] ],
        'frontend' => [ 'label' => __( 'Frontend', 'kyasshu' ),    'toggles' => array_merge( [ 'kyasshu_instant_page', 'kyasshu_lazy_load', 'kyasshu_tweak_bloat', 'kyasshu_tweak_dns', 'kyasshu_hb_front', 'kyasshu_hb_limit' ], kyasshu_site_tweak_keys() ), 'fields' => [ 'kyasshu_tweak_fonts' ] ],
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
            case 'preload':  kyasshu_tab_preload( $queue_n );        break;
            case 'frontend': kyasshu_tab_frontend();                 break;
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
