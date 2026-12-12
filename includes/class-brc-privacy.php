<?php
/**
 * WordPress privacy hooks: personal data export and erasure.
 *
 * 0.1.0 collects nothing yet (registration is closed and the fields
 * arrive in 0.6.0), but the private table exists, so the exporter and
 * eraser exist from the start rather than as an afterthought.
 *
 * Erasure deletes the private row outright and anonymises the public
 * profile. Published reviews are a later-stage editorial decision;
 * there are none in 0.1.0, and this eraser does not pretend otherwise.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BRC_Privacy {

	public static function init() {
		add_filter( 'wp_privacy_personal_data_exporters', array( __CLASS__, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( __CLASS__, 'register_eraser' ) );
	}

	/**
	 * @param array $exporters Registered exporters.
	 * @return array
	 */
	public static function register_exporter( $exporters ) {
		$exporters['breakfast-review-club'] = array(
			'exporter_friendly_name' => __( 'Breakfast Review Club', 'breakfast-review-club' ),
			'callback'               => array( __CLASS__, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param array $erasers Registered erasers.
	 * @return array
	 */
	public static function register_eraser( $erasers ) {
		$erasers['breakfast-review-club'] = array(
			'eraser_friendly_name' => __( 'Breakfast Review Club', 'breakfast-review-club' ),
			'callback'             => array( __CLASS__, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Export the profile and private rows for one user.
	 *
	 * @param string $email_address User email.
	 * @param int    $page Page number, unused: one user, two rows.
	 * @return array
	 */
	public static function export( $email_address, $page = 1 ) {
		global $wpdb;
		$data = array();
		$user = get_user_by( 'email', $email_address );
		if ( ! $user ) {
			return array( 'data' => $data, 'done' => true );
		}

		$profiles = BRC_DB::table( 'brc_reviewer_profiles' );
		$private  = BRC_DB::table( 'brc_reviewer_private' );
		// Table names come from code, never from input.
		$profile = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $profiles WHERE user_id = %d", $user->ID ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$private_row  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $private WHERE user_id = %d", $user->ID ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$fields = array();
		if ( $profile ) {
			foreach ( array( 'display_name', 'reviewer_type', 'approval_status', 'town', 'bio', 'profile_visibility', 'conflict_declaration' ) as $key ) {
				$fields[] = array( 'name' => $key, 'value' => isset( $profile[ $key ] ) ? $profile[ $key ] : '' );
			}
		}
		if ( $private_row ) {
			foreach ( array( 'date_of_birth', 'sex', 'purpose_version', 'demographics_provided_at', 'email_verified_at' ) as $key ) {
				$fields[] = array( 'name' => $key, 'value' => isset( $private_row[ $key ] ) ? $private_row[ $key ] : '' );
			}
		}
		if ( $fields ) {
			$data[] = array(
				'group_id'    => 'breakfast-review-club',
				'group_label' => __( 'Breakfast Review Club', 'breakfast-review-club' ),
				'item_id'     => 'brc-reviewer-' . $user->ID,
				'data'        => $fields,
			);
		}
		return array( 'data' => $data, 'done' => true );
	}

	/**
	 * Erase private data and anonymise the profile for one user.
	 *
	 * @param string $email_address User email.
	 * @param int    $page Page number, unused.
	 * @return array
	 */
	public static function erase( $email_address, $page = 1 ) {
		global $wpdb;
		$removed = false;
		$user    = get_user_by( 'email', $email_address );
		if ( $user ) {
			$deleted = $wpdb->delete( BRC_DB::table( 'brc_reviewer_private' ), array( 'user_id' => $user->ID ), array( '%d' ) );
			$updated = $wpdb->update(
				BRC_DB::table( 'brc_reviewer_profiles' ),
				array(
					'display_name'         => __( 'Former member', 'breakfast-review-club' ),
					'town'                 => '',
					'bio'                  => '',
					'conflict_declaration' => '',
					'profile_visibility'   => 'private',
					'approval_status'      => 'closed',
					'updated_at'           => current_time( 'mysql' ),
				),
				array( 'user_id' => $user->ID ),
				array( '%s', '%s', '%s', '%s', '%s', '%s', '%s' ),
				array( '%d' )
			);
			$removed = (bool) ( $deleted || $updated );
			if ( $removed ) {
				BRC_DB::audit( 'privacy_erasure', 'reviewer', $user->ID, array() );
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
