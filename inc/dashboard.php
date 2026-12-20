<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'wp_dashboard_setup', 'kyasshu_add_dashboard_widget' );

function kyasshu_add_dashboard_widget() {
    if ( ! current_user_can( 'manage_options' ) ) return;
    wp_add_dashboard_widget( 'kyasshu_dashboard_widget', '⚡ ' . __( 'Kyasshu Status', 'kyasshu' ), 'kyasshu_render_dashboard_widget' );
}

function kyasshu_render_dashboard_widget() {
    if ( isset( $_POST['kyasshu_dash_flush'] ) && current_user_can( 'manage_options' ) && check_admin_referer( 'kyasshu_dash_action', 'kyasshu_dash_nonce' ) ) {
        kyasshu_purge_all();
        echo '<div style="background:#d1fae5; color:#065f46; padding:10px; border-radius:6px; margin-bottom:15px; border:1px solid #a7f3d0;">' . esc_html__( 'Cache cleared, preload started!', 'kyasshu' ) . '</div>';
    }
    $stats   = kyasshu_get_stats();
    $enabled = kyasshu_get_setting( 'kyasshu_enabled', 1 );
    ?>
    <div style="font-family: 'Inter', system-ui, sans-serif;">
        <div style="display:flex; justify-content:space-between; margin-bottom:15px; border-bottom:1px solid #f0f0f1; padding-bottom:10px;">
            <span><?php esc_html_e( 'Engine status:', 'kyasshu' ); ?></span>
            <?php if ( $enabled ) : ?>
                <span style="color:#10b981; font-weight:bold;">● <?php esc_html_e( 'Active', 'kyasshu' ); ?></span>
            <?php else : ?>
                <span style="color:#ef4444; font-weight:bold;">● <?php esc_html_e( 'Inactive', 'kyasshu' ); ?></span>
            <?php endif; ?>
        </div>
        <div style="display:grid; grid-template-columns:1fr 1fr; gap:10px; margin-bottom:20px;">
            <div style="background:#f8fafc; padding:10px; border-radius:6px; text-align:center; border:1px solid #e2e8f0;">
                <div style="font-size:18px; font-weight:bold; color:#0f1720;"><?php echo esc_html( (string) $stats['pages'] ); ?></div>
                <div style="font-size:11px; color:#64748b; text-transform:uppercase;"><?php esc_html_e( 'Pages', 'kyasshu' ); ?></div>
            </div>
            <div style="background:#f8fafc; padding:10px; border-radius:6px; text-align:center; border:1px solid #e2e8f0;">
                <div style="font-size:18px; font-weight:bold; color:#0f1720;"><?php echo esc_html( (string) $stats['size'] ); ?></div>
                <div style="font-size:11px; color:#64748b; text-transform:uppercase;"><?php esc_html_e( 'Disk space', 'kyasshu' ); ?></div>
            </div>
        </div>
        <form method="post">
            <?php wp_nonce_field( 'kyasshu_dash_action', 'kyasshu_dash_nonce' ); ?>
            <button type="submit" name="kyasshu_dash_flush" value="1" class="button" style="width:100%; text-align:center; color:#dc2626; border-color:#fecaca;">
                🗑️ <?php esc_html_e( 'Clear cache now', 'kyasshu' ); ?>
            </button>
        </form>
    </div>
    <?php
}
