<?php
/**
 * Grouped settings for Breakfast Review Club.
 *
 * Behaviour that could plausibly change later lives here, grouped by
 * function and defaulting to the site owner's decisions of December 2026.
 *
 * Deliberately NOT settings, because they are method integrity rather
 * than preferences: unknown is never zero or "no"; access and practical
 * facts carry zero headline points; a legacy joint visit counts once;
 * private demographic data is never public; serious issue codes always
 * need moderation. Scoring weights, tariffs and verdict bands are not
 * casual toggles either: they live in versioned method records (see
 * BRC_DB::method_config()), so changing them creates a new method
 * version instead of silently rewriting history.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BRC_Settings {

	const OPTION = 'brc_settings';

	/**
	 * Default settings, grouped by function.
	 *
	 * @return array
	 */
	public static function defaults() {
		return array(
			'scoring'       => array(
				// A food headline needs at least this share of the dish
				// template by weight (see docs/PROJECT_CONTEXT.md).
				'minimum_dish_weight_percent' => 50,
				// Rankings show evidence counts; single visits are
				// included until the dataset justifies a threshold.
				'include_single_visit_venues' => 1,
				'stale_evidence_months'       => 12,
			),
			'reviews'       => array(
				'template_full_english'   => 1,
				'template_avocado_toast'  => 1,
				'template_other'          => 1,
				'template_drink_only'     => 1,
				'photo_limit_per_review'  => 10,
				'menu_limit_per_visit'    => 4,
				// 0 = published edits always return to moderation,
				// with no time limit on asking for an edit.
				'edit_window_days'        => 0,
				// 0 = no minimum interval between repeat visits.
				'repeat_visit_days'       => 0,
			),
			'members'       => array(
				// Phase 1: closed founding team. Enforced in the main
				// plugin file, not merely hidden.
				'registration_open'           => 0,
				'approval_required'           => 1,
				// Date of birth and sex are collected at registration
				// (fields arrive in 0.6.0), held in the private table,
				// never public. Exact wording needs approval first.
				'collect_demographics'        => 1,
				'demographic_min_segment'     => 20,
				'demographic_min_venue_reviews' => 10,
				'demographic_purpose' => 'Held privately to understand, in aggregate only, which venues work for different age groups. Never shown publicly or used in scoring.',
				'sex_options' => 'Female,Male,Intersex,Prefer not to say',
				'registration_wording' => 'Registration is closed while the founding team tests the club.',
			),
			'display'       => array(
				'map_provider'     => 'openstreetmap',
				'public_decimals'  => 1,
				'scope_label'      => 'Worthing and West Sussex',
				'map_centre_lat'   => '',
				'map_centre_lng'   => '',
				'map_tile_url' => 'https://tile.openstreetmap.org/{z}/{x}/{y}.png',
				'map_attribution' => '© OpenStreetMap contributors',
				'social_drafts_enabled' => 1,
			),
			'notifications' => array(
				// Editable templates arrive with moderation in 0.6.0.
				'notifications_enabled' => 0,
				'admin_email'           => '',
			),
			'data'          => array(
				// Uninstall keeps everything unless this is switched on.
				'delete_data_on_uninstall' => 0,
			),
		);
	}

	/**
	 * Settings merged over defaults, so new keys in later stages work
	 * without a migration of the option.
	 *
	 * @return array
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}
		$settings = self::defaults();
		foreach ( $settings as $group => $values ) {
			if ( isset( $stored[ $group ] ) && is_array( $stored[ $group ] ) ) {
				$settings[ $group ] = array_merge( $values, array_intersect_key( $stored[ $group ], $values ) );
			}
		}
		return $settings;
	}

	/**
	 * Sanitise a submitted settings array against the known keys.
	 * Unknown groups and keys are dropped.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public static function sanitize( $input ) {
		$defaults = self::defaults();
		$clean    = $defaults;
		if ( ! is_array( $input ) ) {
			return $clean;
		}

		$checkboxes = array(
			'scoring'       => array( 'include_single_visit_venues' ),
			'reviews'       => array( 'template_full_english', 'template_avocado_toast', 'template_other', 'template_drink_only' ),
			'members'       => array( 'registration_open', 'approval_required', 'collect_demographics' ),
			'notifications' => array( 'notifications_enabled' ),
			'display'       => array( 'social_drafts_enabled' ),
			'data'          => array( 'delete_data_on_uninstall' ),
		);
		$ranges = array(
			'minimum_dish_weight_percent'   => array( 0, 100 ),
			'stale_evidence_months'         => array( 1, 120 ),
			'photo_limit_per_review'        => array( 0, 50 ),
			'menu_limit_per_visit'          => array( 0, 20 ),
			'edit_window_days'              => array( 0, 3650 ),
			'repeat_visit_days'             => array( 0, 3650 ),
			'demographic_min_segment'       => array( 1, 10000 ),
			'demographic_min_venue_reviews' => array( 1, 10000 ),
			'public_decimals'               => array( 0, 2 ),
		);

		foreach ( $defaults as $group => $values ) {
			$submitted = ( isset( $input[ $group ] ) && is_array( $input[ $group ] ) ) ? $input[ $group ] : array();
			foreach ( $values as $key => $default ) {
				if ( isset( $checkboxes[ $group ] ) && in_array( $key, $checkboxes[ $group ], true ) ) {
					$clean[ $group ][ $key ] = empty( $submitted[ $key ] ) ? 0 : 1;
				} elseif ( isset( $ranges[ $key ] ) ) {
					$value = isset( $submitted[ $key ] ) ? absint( $submitted[ $key ] ) : $default;
					$clean[ $group ][ $key ] = max( $ranges[ $key ][0], min( $ranges[ $key ][1], $value ) );
				} elseif ( 'map_provider' === $key ) {
					$value = isset( $submitted[ $key ] ) ? sanitize_key( $submitted[ $key ] ) : $default;
					$clean[ $group ][ $key ] = in_array( $value, array( 'openstreetmap', 'google', 'none' ), true ) ? $value : $default;
				} elseif ( 'admin_email' === $key ) {
					$clean[ $group ][ $key ] = isset( $submitted[ $key ] ) ? sanitize_email( $submitted[ $key ] ) : '';
				} elseif ( 'map_centre_lat' === $key || 'map_centre_lng' === $key ) {
					$value = isset( $submitted[ $key ] ) ? trim( (string) $submitted[ $key ] ) : '';
					$limit = ( 'map_centre_lat' === $key ) ? 90 : 180;
					$clean[ $group ][ $key ] = ( '' !== $value && is_numeric( $value ) && abs( (float) $value ) <= $limit )
						? (string) (float) $value : '';
				} elseif ( in_array( $key, array( 'demographic_purpose', 'registration_wording', 'sex_options', 'map_attribution' ), true ) ) {
					$value = isset( $submitted[ $key ] ) ? sanitize_textarea_field( $submitted[ $key ] ) : $default;
					$clean[ $group ][ $key ] = ( '' === $value ) ? $default : $value;
				} elseif ( 'map_tile_url' === $key ) {
					$value = isset( $submitted[ $key ] ) ? trim( (string) $submitted[ $key ] ) : $default;
					$clean[ $group ][ $key ] = ( 0 === strpos( $value, 'https://' ) && false !== strpos( $value, '{z}' ) && false !== strpos( $value, '{x}' ) && false !== strpos( $value, '{y}' ) ) ? esc_url_raw( str_replace( array( '{z}', '{x}', '{y}' ), array( 'BRCZ', 'BRCX', 'BRCY' ), $value ) ) : $default;
					$clean[ $group ][ $key ] = str_replace( array( 'BRCZ', 'BRCX', 'BRCY' ), array( '{z}', '{x}', '{y}' ), $clean[ $group ][ $key ] );
				} elseif ( 'scope_label' === $key ) {
					$value = isset( $submitted[ $key ] ) ? sanitize_text_field( $submitted[ $key ] ) : $default;
					$clean[ $group ][ $key ] = ( '' === $value ) ? $default : $value;
				}
			}
		}
		return $clean;
	}
}
