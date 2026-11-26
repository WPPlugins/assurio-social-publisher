<?php
/**
 * Uninstall: only removes data when "delete on uninstall" was ticked in the settings.
 *
 * @package Assurio\SocialPublisher
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$assurio_sp_settings = get_option( 'assurio_sp_settings', array() );

wp_clear_scheduled_hook( 'assurio_sp_health_check' );

if ( empty( $assurio_sp_settings['delete_on_uninstall'] ) ) {
	return;
}

foreach ( array( 'assurio_sp_settings', 'assurio_sp_connections', 'assurio_sp_health', 'assurio_sp_log', 'assurio_sp_first_share' ) as $assurio_sp_option ) {
	delete_option( $assurio_sp_option );
}

foreach ( array( '_assurio_sp_targets', '_assurio_sp_text_facebook', '_assurio_sp_text_instagram', '_assurio_sp_image', '_assurio_sp_when', '_assurio_sp_at', '_assurio_sp_status' ) as $assurio_sp_meta ) {
	delete_post_meta_by_key( $assurio_sp_meta );
}

$assurio_sp_uploads = wp_upload_dir( null, false );
$assurio_sp_dir     = trailingslashit( $assurio_sp_uploads['basedir'] ) . 'assurio-social-publisher';
if ( is_dir( $assurio_sp_dir ) ) {
	foreach ( (array) glob( $assurio_sp_dir . '/*' ) as $assurio_sp_file ) {
		if ( is_file( $assurio_sp_file ) ) {
			wp_delete_file( $assurio_sp_file );
		}
	}
	@rmdir( $assurio_sp_dir ); // phpcs:ignore
}
