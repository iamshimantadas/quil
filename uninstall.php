<?php
/**
 * Remove plugin data and temporary files.
 *
 * @package Spinda
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

global $wpdb;

$spinda_key = get_option( 'spinda_dir_key' );
if ( $spinda_key ) {
	$spinda_upload = wp_upload_dir();
	$spinda_dir    = trailingslashit( $spinda_upload['basedir'] ) . 'spinda-' . $spinda_key . '/';
	foreach ( array_merge( (array) glob( $spinda_dir . '*' ), array( $spinda_dir . '.htaccess' ) ) as $spinda_file ) {
		if ( is_file( $spinda_file ) ) {
			wp_delete_file( $spinda_file );
		}
	}
	@rmdir( $spinda_dir ); // phpcs:ignore
}
delete_option( 'spinda_dir_key' );
delete_option( 'spinda_history' );
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'spinda\\_job\\_%'" );
