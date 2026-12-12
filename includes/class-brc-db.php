<?php
/**
 * Database tables, migrations, capabilities, method seed and audit log.
 *
 * Tables are designed for the later stages in docs/STAGE_PLAN.md, but
 * 0.1.0 builds no forms, scoring or public pages on top of them.
 * Flexible structured inputs (dish template values, score breakdowns,
 * method config) are stored as JSON in LONGTEXT columns; anything that
 * must be filtered, joined or ranked has a real column and an index.
 * No foreign key constraints: dbDelta and shared hosting handle them
 * poorly, so integrity is enforced in code.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BRC_DB {

	/**
	 * Table names without the WordPress prefix.
	 *
	 * @return string[]
	 */
	public static function table_names() {
		return array(
			'brc_venues',
			'brc_reviewer_profiles',
			'brc_reviewer_private',
			'brc_visits',
			'brc_person_reviews',
			'brc_dish_observations',
			'brc_drink_observations',
			'brc_practical_observations',
			'brc_photos',
			'brc_scores',
			'brc_tags',
			'brc_tag_links',
			'brc_narratives',
			'brc_method_versions',
			'brc_audit_log',
			'brc_corrections',
			'brc_social_drafts',
		);
	}

	/**
	 * Full table name.
	 *
	 * @param string $name Name without prefix.
	 * @return string
	 */
	public static function table( $name ) {
		global $wpdb;
		return $wpdb->prefix . $name;
	}

	/**
	 * Create or migrate tables, seed the method version, store versions.
	 * Safe to run repeatedly: dbDelta is additive and the seed checks
	 * before inserting.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$p       = $wpdb->prefix;
		$sql     = array();

		$sql[] = "CREATE TABLE {$p}brc_venues (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			name VARCHAR(190) NOT NULL DEFAULT '',
			slug VARCHAR(190) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			venue_type VARCHAR(60) NOT NULL DEFAULT '',
			address_1 VARCHAR(190) NOT NULL DEFAULT '',
			address_2 VARCHAR(190) NOT NULL DEFAULT '',
			town VARCHAR(100) NOT NULL DEFAULT '',
			county VARCHAR(100) NOT NULL DEFAULT '',
			postcode VARCHAR(20) NOT NULL DEFAULT '',
			country VARCHAR(60) NOT NULL DEFAULT '',
			latitude DECIMAL(10,7) NULL,
			longitude DECIMAL(10,7) NULL,
			pin_confirmed TINYINT(1) NOT NULL DEFAULT 0,
			website VARCHAR(255) NOT NULL DEFAULT '',
			phone VARCHAR(40) NOT NULL DEFAULT '',
			duplicate_of_id BIGINT UNSIGNED NULL,
			closed_on DATE NULL,
			admin_notes LONGTEXT NULL,
			editorial_checked TINYINT(1) NOT NULL DEFAULT 0,
			photos_checked TINYINT(1) NOT NULL DEFAULT 0,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY status (status),
			KEY town (town),
			KEY postcode (postcode)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_reviewer_profiles (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			display_name VARCHAR(100) NOT NULL DEFAULT '',
			reviewer_type VARCHAR(20) NOT NULL DEFAULT 'member',
			approval_status VARCHAR(20) NOT NULL DEFAULT 'pending',
			town VARCHAR(100) NOT NULL DEFAULT '',
			bio TEXT NULL,
			profile_visibility VARCHAR(20) NOT NULL DEFAULT 'public',
			conflict_declaration TEXT NULL,
			conflict_declared_at DATETIME NULL,
			approved_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			approved_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY user_id (user_id),
			KEY approval_status (approval_status)
		) $charset;";

		// Private reviewer data, separate from the public profile on
		// purpose. Nothing in this table is ever shown publicly or put
		// in a publication export.
		$sql[] = "CREATE TABLE {$p}brc_reviewer_private (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			date_of_birth DATE NULL,
			sex VARCHAR(32) NOT NULL DEFAULT '',
			purpose_version VARCHAR(20) NOT NULL DEFAULT '',
			demographics_provided_at DATETIME NULL,
			email_verified_at DATETIME NULL,
			application_notes LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY user_id (user_id)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_visits (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			visit_date DATE NULL,
			visit_time TIME NULL,
			time_label VARCHAR(60) NOT NULL DEFAULT '',
			visit_type VARCHAR(20) NOT NULL DEFAULT 'standard',
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			service_type VARCHAR(60) NOT NULL DEFAULT '',
			party_size SMALLINT UNSIGNED NULL,
			legacy_reference VARCHAR(40) NULL,
			method_version_id BIGINT UNSIGNED NULL,
			shared_inputs LONGTEXT NULL,
			headline_score DECIMAL(10,6) NULL,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			published_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY legacy_reference (legacy_reference),
			KEY venue_status (venue_id,status),
			KEY visit_date (visit_date)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_person_reviews (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			visit_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			reviewer_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			review_type VARCHAR(20) NOT NULL DEFAULT 'food',
			dish_template VARCHAR(40) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			service_inputs LONGTEXT NULL,
			comfort_inputs LONGTEXT NULL,
			value_inputs LONGTEXT NULL,
			issue_codes LONGTEXT NULL,
			would_return VARCHAR(20) NOT NULL DEFAULT '',
			would_recommend DECIMAL(4,2) NULL,
			memorable DECIMAL(4,2) NULL,
			comment LONGTEXT NULL,
			completeness DECIMAL(6,3) NULL,
			method_version_id BIGINT UNSIGNED NULL,
			headline_score DECIMAL(10,6) NULL,
			submitted_at DATETIME NULL,
			published_at DATETIME NULL,
			moderated_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			moderated_at DATETIME NULL,
			moderation_note TEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY visit_reviewer (visit_id,reviewer_user_id),
			KEY venue_status (venue_id,status),
			KEY reviewer (reviewer_user_id),
			KEY status (status)
		) $charset;";

		// person_review_id is NULL for a legacy joint visit dish: shared
		// historic data is never split into invented person reviews.
		$sql[] = "CREATE TABLE {$p}brc_dish_observations (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			visit_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			person_review_id BIGINT UNSIGNED NULL,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			dish_type VARCHAR(40) NOT NULL DEFAULT '',
			availability VARCHAR(20) NOT NULL DEFAULT 'unknown',
			price DECIMAL(8,2) NULL,
			currency VARCHAR(3) NOT NULL DEFAULT 'GBP',
			template_values LONGTEXT NULL,
			components LONGTEXT NULL,
			toast_table LONGTEXT NULL,
			dish_score DECIMAL(10,6) NULL,
			notes LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY visit_id (visit_id),
			KEY person_review_id (person_review_id),
			KEY venue_dish (venue_id,dish_type)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_drink_observations (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			visit_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			person_review_id BIGINT UNSIGNED NULL,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			drink_type VARCHAR(40) NOT NULL DEFAULT '',
			ordered_status VARCHAR(20) NOT NULL DEFAULT 'unknown',
			quality DECIMAL(4,2) NULL,
			presentation DECIMAL(4,2) NULL,
			price DECIMAL(8,2) NULL,
			currency VARCHAR(3) NOT NULL DEFAULT 'GBP',
			options LONGTEXT NULL,
			drink_score DECIMAL(10,6) NULL,
			notes LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY visit_id (visit_id),
			KEY person_review_id (person_review_id),
			KEY venue_drink (venue_id,drink_type)
		) $charset;";

		// Dated observations, not certifications. Unknown is a real
		// value and is never stored or shown as no.
		$sql[] = "CREATE TABLE {$p}brc_practical_observations (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			visit_id BIGINT UNSIGNED NULL,
			person_review_id BIGINT UNSIGNED NULL,
			fact_code VARCHAR(60) NOT NULL DEFAULT '',
			fact_value VARCHAR(40) NOT NULL DEFAULT 'unknown',
			value_detail VARCHAR(190) NOT NULL DEFAULT '',
			note TEXT NULL,
			observed_on DATE NULL,
			observed_time TIME NULL,
			observer_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			observation_basis VARCHAR(20) NOT NULL DEFAULT 'did_not_check',
			superseded_by_id BIGINT UNSIGNED NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY venue_fact (venue_id,fact_code),
			KEY visit_id (visit_id),
			KEY fact_value (fact_code,fact_value)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_photos (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			attachment_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			visit_id BIGINT UNSIGNED NULL,
			person_review_id BIGINT UNSIGNED NULL,
			photo_type VARCHAR(20) NOT NULL DEFAULT 'food',
			taken_on DATE NULL,
			caption VARCHAR(255) NOT NULL DEFAULT '',
			consent_confirmed TINYINT(1) NOT NULL DEFAULT 0,
			moderation_status VARCHAR(20) NOT NULL DEFAULT 'pending',
			uploaded_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY venue_type (venue_id,photo_type),
			KEY visit_id (visit_id),
			KEY attachment_id (attachment_id)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_scores (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			entity_type VARCHAR(30) NOT NULL DEFAULT '',
			entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			method_version_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			score_type VARCHAR(40) NOT NULL DEFAULT '',
			unrounded_score DECIMAL(10,6) NULL,
			inputs LONGTEXT NULL,
			weights LONGTEXT NULL,
			breakdown LONGTEXT NULL,
			penalties LONGTEXT NULL,
			completeness DECIMAL(6,3) NULL,
			calculated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY entity_method_score (entity_type,entity_id,method_version_id,score_type),
			KEY score_type (score_type)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_tags (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			slug VARCHAR(80) NOT NULL DEFAULT '',
			label VARCHAR(150) NOT NULL DEFAULT '',
			tag_group VARCHAR(40) NOT NULL DEFAULT '',
			polarity VARCHAR(20) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'active',
			sort_order INT NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug),
			KEY tag_group (tag_group)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_tag_links (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			tag_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			entity_type VARCHAR(30) NOT NULL DEFAULT '',
			entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY tag_entity (tag_id,entity_type,entity_id),
			KEY entity (entity_type,entity_id)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_narratives (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			entity_type VARCHAR(30) NOT NULL DEFAULT '',
			entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			generated_text LONGTEXT NULL,
			published_text LONGTEXT NULL,
			editor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			generated_at DATETIME NULL,
			edited_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY entity (entity_type,entity_id)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_method_versions (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			version_label VARCHAR(40) NOT NULL DEFAULT '',
			status VARCHAR(20) NOT NULL DEFAULT 'draft',
			config LONGTEXT NULL,
			notes LONGTEXT NULL,
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			activated_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			UNIQUE KEY version_label (version_label),
			KEY status (status)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_audit_log (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			actor_user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			action VARCHAR(80) NOT NULL DEFAULT '',
			entity_type VARCHAR(30) NOT NULL DEFAULT '',
			entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			details LONGTEXT NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY entity (entity_type,entity_id),
			KEY action (action),
			KEY created_at (created_at)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_corrections (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			entity_type VARCHAR(30) NOT NULL DEFAULT '',
			entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			correction_type VARCHAR(40) NOT NULL DEFAULT '',
			contact_name VARCHAR(100) NOT NULL DEFAULT '',
			contact_email VARCHAR(190) NOT NULL DEFAULT '',
			message LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending',
			admin_notes LONGTEXT NULL,
			handled_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			handled_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY venue_status (venue_id,status),
			KEY status (status)
		) $charset;";

		$sql[] = "CREATE TABLE {$p}brc_social_drafts (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			entity_type VARCHAR(30) NOT NULL DEFAULT '',
			entity_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			venue_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
			channel VARCHAR(40) NOT NULL DEFAULT '',
			draft_text LONGTEXT NULL,
			flags LONGTEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'pending_approval',
			created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			approved_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
			approved_at DATETIME NULL,
			created_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated_at DATETIME NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY entity (entity_type,entity_id),
			KEY status (status)
		) $charset;";

		foreach ( $sql as $statement ) {
			dbDelta( $statement );
		}

		self::seed_method_version();
		update_option( 'brc_db_version', BRC_DB_VERSION );
		update_option( 'brc_version', BRC_VERSION );
	}

	/**
	 * Reviewer role plus capabilities. Code checks capabilities, never
	 * role names.
	 */
	public static function add_capabilities() {
		if ( ! get_role( 'brc_reviewer' ) ) {
			add_role(
				'brc_reviewer',
				__( 'Breakfast Reviewer', 'breakfast-review-club' ),
				array(
					'read'               => true,
					'brc_submit_reviews' => true,
				)
			);
		}
		$reviewer = get_role( 'brc_reviewer' );
		if ( $reviewer ) {
			$reviewer->add_cap( 'read' );
			$reviewer->add_cap( 'brc_submit_reviews' );
		}
		$administrator = get_role( 'administrator' );
		if ( $administrator ) {
			$administrator->add_cap( 'brc_submit_reviews' );
			$administrator->add_cap( 'brc_moderate_reviews' );
			$administrator->add_cap( 'brc_manage' );
		}
	}

	/**
	 * The documented Method v2 config, exactly as decided in
	 * docs/PROJECT_CONTEXT.md. The scoring engine itself is 0.2.0;
	 * 0.1.0 only stores the versioned record it will read.
	 *
	 * @return array
	 */
	public static function method_config() {
		return array(
			'label'    => 'v2',
			'headline' => array(
				'breakfast' => 60,
				'service'   => 20,
				'comfort'   => 10,
				'value'     => 10,
				// Access and practical facts: zero points, always.
				'access'    => 0,
			),
			'breakfast' => array(
				'main_dish' => 90,
				'drink'     => 10,
			),
			'drink' => array(
				'quality'      => 75,
				'presentation' => 25,
			),
			'full_english' => array(
				'component_quality' => 75,
				'coverage'          => 10,
				'toast_table'       => 15,
				'core_components'   => array( 'sausage', 'bacon', 'eggs', 'beans', 'mushroom', 'tomato', 'hash_brown' ),
				'toast_table_parts' => array(
					'toast'      => 50,
					'butter'     => 15,
					'condiments' => 35,
				),
				'condiments' => array(
					'core_weight'   => 80,
					'extras_weight' => 20,
					'core'          => array( 'salt', 'pepper', 'ketchup', 'brown_sauce' ),
					'extras'        => array( 'sugar', 'hot_sauce', 'vinegar' ),
				),
			),
			'avocado_toast' => array(
				'avocado'  => 30,
				'egg'      => 20,
				'toast'    => 20,
				'assembly' => 20,
				'portion'  => 10,
			),
			'other_dish' => array(
				'overall_quality'      => 40,
				'ingredients'          => 25,
				'cooking'              => 20,
				'portion_presentation' => 15,
			),
			'service' => array(
				'staff'           => 40,
				'speed'           => 40,
				'menu_ordering'   => 20,
				'menu_ordering_parts' => array(
					'ordering_process' => 40,
					'clarity'          => 25,
					'visibility'       => 15,
					'condition'        => 10,
					'flexibility'      => 10,
				),
			),
			'comfort' => array(
				'atmosphere'       => 30,
				'noise_comfort'    => 25,
				'first_impression' => 20,
				'disruption_free'  => 15,
				'table_basics'     => 10,
				// Raw noise 1 (quiet) to 5 (very noisy), comfort only.
				'noise_conversion' => array( 1 => 10, 2 => 7.5, 3 => 5, 4 => 2.5, 5 => 0 ),
			),
			'value' => array(
				'dish'    => 70,
				'overall' => 30,
			),
			'issue_penalties' => array(
				'food' => array(
					'serious_each' => 1.00,
					'other_each'   => 0.25,
					'cap'          => 2.50,
				),
				'service' => array(
					'arguing_rude_each'     => 0.75,
					'no_apology_refund_each' => 0.50,
					'gossiping'             => 0.25,
					'cap'                   => 2.00,
				),
				'score_floor' => 0,
			),
			'verdicts' => array(
				array( 'minimum' => 9, 'label' => 'Worth travelling for' ),
				array( 'minimum' => 8, 'label' => 'A local gem' ),
				array( 'minimum' => 7, 'label' => 'A solid BRC recommendation' ),
				array( 'minimum' => 6, 'label' => 'Worth trying, with caveats' ),
				array( 'minimum' => 5, 'label' => 'Once was enough' ),
				array( 'minimum' => 0, 'label' => 'Not recommended on this visit' ),
			),
			'rules' => array(
				'unknown_is_not_zero'          => true,
				'access_zero_headline_points'  => true,
				'legacy_joint_visit_counts_once' => true,
				'drink_only_no_breakfast_headline' => true,
				'unavailable_dish_not_penalised' => true,
				'venue_overall'                => 'mean_of_visit_scores',
				'display_rounding'             => 'half_up',
			),
		);
	}

	/**
	 * Insert the Method v2 record once. An existing record, active or
	 * not, is never overwritten by activation or migration.
	 */
	public static function seed_method_version() {
		global $wpdb;
		$table  = self::table( 'brc_method_versions' );
		$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE version_label = %s", 'v2' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		if ( $exists ) {
			return;
		}
		$now = current_time( 'mysql' );
		$wpdb->insert(
			$table,
			array(
				'version_label' => 'v2',
				'status'        => 'active',
				'config'        => wp_json_encode( self::method_config() ),
				'notes'         => 'Method v2 as decided in December 2026. See docs/PROJECT_CONTEXT.md.',
				'created_by'    => get_current_user_id(),
				'activated_at'  => $now,
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s' )
		);
	}

	/**
	 * Write an audit log row. Details must never contain private
	 * demographic values, credentials or unpublished review text.
	 *
	 * @param string $action Action code.
	 * @param string $entity_type Entity type.
	 * @param int    $entity_id Entity ID.
	 * @param array  $details Safe detail array.
	 */
	public static function audit( $action, $entity_type = '', $entity_id = 0, $details = array() ) {
		global $wpdb;
		$table = self::table( 'brc_audit_log' );
		// Deactivation can run before tables exist on a broken install.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( ! $found ) {
			return;
		}
		$wpdb->insert(
			$table,
			array(
				'actor_user_id' => get_current_user_id(),
				'action'        => sanitize_key( $action ),
				'entity_type'   => sanitize_key( $entity_type ),
				'entity_id'     => absint( $entity_id ),
				'details'       => wp_json_encode( is_array( $details ) ? $details : array() ),
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%d', '%s', '%s', '%d', '%s', '%s' )
		);
	}
}
