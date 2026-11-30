<?php
defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'potoorder_settings' );
delete_option( 'potoorder_aliases' );
delete_option( 'potoorder_usage' );
delete_option( 'potoorder_imap_error' );
delete_option( 'potoorder_imap_cursor' );
delete_option( 'potoorder_api_error' );
delete_option( 'potoorder_lock' );
delete_option( 'potoorder_retries' );
delete_option( 'potoorder_ms_token' );
delete_option( 'potoorder_ms_cursor' );
delete_transient( 'potoorder_ms_access' );
delete_transient( 'potoorder_ms_device' );
delete_transient( 'potoorder_ms_pkce' );
delete_transient( 'potoorder_service_usage' );
wp_clear_scheduled_hook( 'potoorder_check_mailbox' );

// Files that were still waiting to be read (they can hold personal data), and their private folder.
$potoorder_up  = wp_upload_dir( null, false );
$potoorder_dir = trailingslashit( $potoorder_up['basedir'] ) . 'potoorder-queue';
foreach ( array_merge( (array) glob( $potoorder_dir . '/*' ), (array) glob( $potoorder_dir . '/.htaccess' ) ) as $potoorder_tmp ) {
	wp_delete_file( $potoorder_tmp );
}
if ( is_dir( $potoorder_dir ) ) {
	rmdir( $potoorder_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
wp_clear_scheduled_hook( 'potoorder_sweep' );
if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( 'potoorder_read_queued' );
}
delete_option( 'potoorder_reading' );

// Received purchase-order records. Created WooCommerce orders stay untouched.
$potoorder_ids = get_posts( array( 'post_type' => 'potoorder_po', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) );
foreach ( $potoorder_ids as $potoorder_id ) {
	wp_delete_post( $potoorder_id, true );
}
