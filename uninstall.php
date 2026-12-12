<?php
/**
 * Uninstall: keep everything unless the explicit Data setting
 * "Delete all plugin data on uninstall" was switched on.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$brc_settings = get_option( 'brc_settings', array() );
$brc_delete   = is_array( $brc_settings )
	&& isset( $brc_settings['data']['delete_data_on_uninstall'] )
	&& ! empty( $brc_settings['data']['delete_data_on_uninstall'] );

if ( ! $brc_delete ) {
	return;
}

global $wpdb;

$brc_tables = array(
	'brc_social_drafts',
	'brc_corrections',
	'brc_audit_log',
	'brc_narratives',
	'brc_tag_links',
	'brc_tags',
	'brc_scores',
	'brc_photos',
	'brc_practical_observations',
	'brc_drink_observations',
	'brc_dish_observations',
	'brc_person_reviews',
	'brc_visits',
	'brc_reviewer_private',
	'brc_reviewer_profiles',
	'brc_venues',
	'brc_method_versions',
);

foreach ( $brc_tables as $brc_table ) {
	$table = $wpdb->prefix . $brc_table;
	$wpdb->query( "DROP TABLE IF EXISTS $table" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
}

delete_option( 'brc_settings' );
delete_option( 'brc_db_version' );
delete_option( 'brc_version' );
delete_option( 'brc_notification_templates' );

$brc_administrator = get_role( 'administrator' );
if ( $brc_administrator ) {
	$brc_administrator->remove_cap( 'brc_submit_reviews' );
	$brc_administrator->remove_cap( 'brc_moderate_reviews' );
	$brc_administrator->remove_cap( 'brc_manage' );
}
if ( get_role( 'brc_reviewer' ) ) {
	remove_role( 'brc_reviewer' );
}
