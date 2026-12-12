<?php
/**
 * Shared data and domain layer for Breakfast Review Club.
 *
 * Other modules (forms, admin, public pages, importer, export) should
 * go through BRC_Data rather than inventing their own queries, status
 * rules or aggregate arithmetic. Capability and nonce checks belong to
 * the caller, except where a method says otherwise (serious issue codes
 * and social approval are re-checked here as a backstop).
 *
 * Integrity rules baked in, never settings:
 *  - unknown is not zero and not "no"; a did-not-check observation
 *    never supersedes real evidence;
 *  - access and practical facts carry zero headline points;
 *  - a legacy joint visit counts once and is never split into
 *    invented person reviews;
 *  - venue overall is the mean of published visit scores, so a large
 *    party does not outweigh a solo visit;
 *  - the private reviewer table is never read by this class;
 *  - serious issue codes need a moderator, and a social draft is
 *    never created approved.
 *
 * Assumed schema beyond 0.1.0 (coordinator to add to migrations):
 *  - brc_visits.shared_inputs LONGTEXT NULL -- legacy joint visit JSON:
 *    {service, comfort, value:{dishes:{dish_type:score}, overall},
 *     issues:{food:[], service:[]}, signals:{}, comment:""}.
 *    Comments inside it are private until an editorial pass and are
 *    never used by narratives, social drafts or aggregates.
 *  - brc_corrections: id, venue_id, entity_type VARCHAR(30),
 *    entity_id, correction_type VARCHAR(40), contact_name VARCHAR(100),
 *    contact_email VARCHAR(190), message LONGTEXT, status VARCHAR(20)
 *    default 'pending' (pending/reviewed/actioned/rejected),
 *    admin_notes LONGTEXT NULL, handled_by, handled_at DATETIME NULL,
 *    created_at, updated_at. A dedicated table, NOT the audit log:
 *    audit details must not hold contact emails or free-text claims.
 *  - brc_social_drafts: id, entity_type VARCHAR(30), entity_id,
 *    venue_id, channel VARCHAR(40), draft_text LONGTEXT,
 *    flags LONGTEXT NULL (JSON list), status VARCHAR(20) default
 *    'pending_approval' (pending_approval/approved/rejected/posted),
 *    created_by, approved_by, approved_at DATETIME NULL, created_at,
 *    updated_at. Approval is separate from review publication.
 * Methods using the two new tables return WP_Error until they exist.
 *
 * Assumed BRC_Scoring contract (pure, no database):
 *  calculate_person( array $input, array $config ): array
 *  calculate_legacy( array $input, array $config ): array
 *    Result is flat: {headline, breakfast, dish, dishes:[{dish_type,
 *    score, completeness}], drink, service, comfort, value,
 *    penalties, verdict, serious, completeness, dish_completeness,
 *    breakdown, warnings}. normalise_result() also accepts a nested
 *    scores array and maps dishes/coffee to benchmark score types.
 *  visit_score( array $person_scores ): float|null
 *  venue_score( array $visit_scores ): float|null
 *  verdict( $score, $config = null ), format( $score, $decimals = 1 )
 *  has_serious( array $issues ): bool
 *
 * Rows are returned as associative arrays. Writes return an ID, true,
 * or WP_Error. Entity types are canonicalised: 'review' becomes
 * 'person_review'; others are venue, visit, photo, correction, tag.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }
class BRC_Data {
	const REVIEW_STATUSES = array( 'draft', 'pending', 'published', 'rejected', 'private' );
	const VENUE_STATUSES  = array( 'draft', 'active', 'closed', 'duplicate' );
	const FACT_STATUSES   = array( 'pending', 'published', 'rejected' );
	const SCORE_TYPES     = array( 'headline', 'breakfast', 'dish', 'drink', 'coffee', 'service', 'comfort', 'value', 'full_english', 'avocado_toast', 'other' );
	// --- Small helpers ---
	/** Current site time in MySQL format. */
	public static function now() {
		return current_time( 'mysql' );
	}
	/** Full table name. Accepts 'venues' or 'brc_venues'. */
	public static function table( $name ) {
		$name = sanitize_key( $name );
		if ( 0 !== strpos( $name, 'brc_' ) ) { $name = 'brc_' . $name; }
		return BRC_DB::table( $name );
	}
	/** JSON-encode for a LONGTEXT column; null stays null. */
	public static function encode( $value ) {
		if ( null === $value ) { return null; }
		$json = wp_json_encode( $value );
		return ( false === $json ) ? null : $json;
	}
	/**
	 * Decode a JSON column. Arrays pass through; anything unreadable
	 * returns the default rather than guessing.
	 */
	public static function decode( $json, $default = array() ) {
		if ( is_array( $json ) ) { return $json; }
		if ( ! is_string( $json ) || '' === trim( $json ) ) { return $default; }
		$value = json_decode( $json, true );
		return ( null === $value ) ? $default : $value;
	}
	/** Grouped plugin settings (BRC_Settings::get()). */
	public static function settings() {
		return class_exists( 'BRC_Settings' ) ? BRC_Settings::get() : array();
	}
	/** Active method version. */
	public static function active_method() {
		global $wpdb;
		$table = self::table( 'method_versions' );
		$row   = $wpdb->get_row( "SELECT * FROM $table WHERE status = 'active' ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		if ( ! $row ) { return array( 'id' => 0, 'label' => 'v2', 'config' => BRC_DB::method_config() ); }
		$config = self::decode( $row['config'] );
		return array(
			'id'     => (int) $row['id'], 'label'  => (string) $row['version_label'],
			'config' => is_array( $config ) && $config ? $config : BRC_DB::method_config(),
		);
	}
	private static function entity( $type ) {
		$type = sanitize_key( $type );
		return ( 'review' === $type ) ? 'person_review' : $type;
	}
	private static function num( $value ) {
		return ( null === $value || '' === $value || ! is_numeric( $value ) ) ? null : (float) $value;
	}
	private static function mean( $values ) {
		$values = array_values( array_filter( (array) $values, function ( $v ) { return null !== $v && is_numeric( $v ); } ) );
		return $values ? array_sum( $values ) / count( $values ) : null;
	}
	private static function valid_date( $date ) {
		$date = is_string( $date ) ? trim( $date ) : '';
		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) { return null; }
		return $date;
	}
	private static function table_exists( $name ) {
		global $wpdb;
		static $cache = array();
		$table = self::table( $name );
		if ( ! isset( $cache[ $table ] ) ) { $cache[ $table ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ); }
		return $cache[ $table ];
	}
	/**
	 * Insert (no $where) or update, with real SQL NULLs. $wpdb->insert
	 * turns null into an empty string, which would quietly turn "no
	 * headline" or "no pin" into data. Column names come from code
	 * only; every value is prepared.
	 */
	private static function write( $table, $data, $where = null ) {
		global $wpdb;
		$sets = array(); $cols = array(); $vals = array(); $args = array();
		foreach ( $data as $column => $value ) {
			$column = sanitize_key( $column );
			$cols[] = "`$column`";
			if ( null === $value ) { $sets[] = "`$column` = NULL"; $vals[] = 'NULL'; continue; }
			if ( is_bool( $value ) ) { $value = $value ? 1 : 0; }
			$format = is_int( $value ) ? '%d' : ( is_float( $value ) ? '%f' : '%s' );
			$sets[] = "`$column` = $format"; $vals[] = $format; $args[] = $value;
		}
		if ( null === $where ) {
			$sql = "INSERT INTO $table (" . implode( ',', $cols ) . ') VALUES (' . implode( ',', $vals ) . ')';
			$ok  = $wpdb->query( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared above when args exist.
			return $ok ? (int) $wpdb->insert_id : false;
		}
		$clauses = array();
		foreach ( $where as $column => $value ) {
			$clauses[] = '`' . sanitize_key( $column ) . '` = ' . ( is_int( $value ) ? '%d' : '%s' );
			$args[]    = $value;
		}
		$sql = "UPDATE $table SET " . implode( ',', $sets ) . ' WHERE ' . implode( ' AND ', $clauses );
		return false !== $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
	}
	private static function row_by_id( $table, $id ) {
		global $wpdb;
		$table = self::table( $table );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", absint( $id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $row ? $row : null;
	}
	// --- Practical fact definitions ---
	/**
	 * Phase 1 dated observations. Each: label, group, scope
	 * ('structural' rolls up to the venue, 'visit' belongs to the day
	 * and time), values (code => label, always including unknown) and
	 * detail (hint for the optional free-text detail, '' for none).
	 * Observations, not certifications: labels say "seen/observed".
	 */
	public static function fact_definitions() {
		$yn    = array( 'yes' => 'Yes', 'no' => 'No', 'partial' => 'Partial / varies', 'unknown' => 'Not recorded' );
		$defs  = array();
		$add   = function ( $code, $label, $group, $scope = 'structural', $values = null, $detail = '' ) use ( &$defs, $yn ) {
			$defs[ $code ] = array( 'label' => $label, 'group' => $group, 'scope' => $scope, 'values' => $values ? $values : $yn, 'detail' => $detail );
		};
		// Access: zero headline points, prominent facts.
		$add( 'step_free_entrance', 'Step-free entrance observed', 'access' );
		$add( 'steps_handrail', 'Steps with handrail', 'access', 'structural', null, 'Number of steps, if known' );
		$add( 'ramp', 'Ramp observed', 'access' );
		$add( 'heavy_door', 'Heavy or awkward door', 'access', 'structural', null, 'Door type, if obvious' );
		$add( 'accessible_toilet_seen', 'Accessible toilet seen', 'access' );
		$add( 'toilet_same_level', 'Toilet on same level as seating', 'access' );
		$add( 'wheelchair_access_historic', 'Wheelchair access (historic old-form yes/no, not a detailed access check)', 'access', 'structural',
			array( 'yes' => 'Yes (historic)', 'no' => 'No (historic)', 'unknown' => 'Not recorded' ) );
		// Getting there.
		$add( 'parking', 'Parking', 'getting_there', 'structural',
			array( 'own_car_park' => 'Own car park', 'nearby_public' => 'Nearby public car park', 'street' => 'Street parking', 'none_seen' => 'None seen', 'unknown' => 'Not recorded' ),
			'Approximate distance or surface, if known' );
		$add( 'blue_badge_bays', 'Blue Badge bays seen', 'getting_there' );
		$add( 'bike_parking', 'Bike parking seen', 'getting_there' );
		$add( 'public_transport', 'Public transport nearby', 'getting_there', 'structural', null, 'Stop or station, if known' );
		// Room and sensory. Time-sensitive ones belong to the visit.
		$add( 'noise', 'Noise at time of visit', 'room_sensory', 'visit',
			array( '1' => '1 - quiet', '2' => '2', '3' => '3 - moderate', '4' => '4', '5' => '5 - very noisy', 'unknown' => 'Not recorded' ),
			'Day and approximate time matter' );
		$add( 'crowding', 'Crowding at time of visit', 'room_sensory', 'visit',
			array( 'quiet' => 'Quiet', 'moderate' => 'Moderate', 'busy' => 'Busy', 'very_busy' => 'Very busy', 'unknown' => 'Not recorded' ) );
		$add( 'queue', 'Queue at time of visit', 'room_sensory', 'visit',
			array( 'none' => 'No queue', 'short' => 'Short queue', 'long' => 'Long queue', 'unknown' => 'Not recorded' ) );
		$add( 'music', 'Music playing', 'room_sensory', 'visit',
			array( 'none' => 'None', 'quiet' => 'Quiet', 'loud' => 'Loud', 'unknown' => 'Not recorded' ) );
		$add( 'lighting', 'Lighting', 'room_sensory', 'structural',
			array( 'bright' => 'Bright', 'moderate' => 'Moderate', 'dim' => 'Dim', 'unknown' => 'Not recorded' ) );
		$add( 'seating', 'Seating types', 'room_sensory', 'structural',
			array( 'tables_chairs' => 'Tables and chairs', 'benches' => 'Benches', 'sofas' => 'Sofas', 'mixed' => 'Mixed', 'unknown' => 'Not recorded' ), 'Detail, if useful' );
		$add( 'table_spacing', 'Space between tables', 'room_sensory', 'structural',
			array( 'spacious' => 'Spacious', 'moderate' => 'Moderate', 'tight' => 'Tight', 'unknown' => 'Not recorded' ) );
		$add( 'outdoor_seating', 'Outdoor seating', 'room_sensory' );
		$add( 'view', 'View observed', 'room_sensory', 'structural',
			array( 'sea' => 'Sea', 'harbour' => 'Harbour', 'garden' => 'Garden', 'street' => 'Street', 'none' => 'None in particular', 'unknown' => 'Not recorded' ),
			'As observed, not marketing copy' );
		// Practical.
		$add( 'dogs', 'Dogs', 'practical', 'structural',
			array( 'inside' => 'Welcome inside', 'outside' => 'Outside only', 'no' => 'Not allowed', 'not_seen' => 'Not seen', 'unknown' => 'Not recorded' ) );
		$add( 'high_chairs', 'High chairs seen', 'practical' );
		$add( 'baby_changing', 'Baby changing seen', 'practical' );
		$add( 'pushchair_space', 'Room for a pushchair', 'practical' );
		$add( 'service_type', 'Service type', 'practical', 'structural',
			array( 'table' => 'Table service', 'counter' => 'Counter ordering', 'both' => 'Both', 'unknown' => 'Not recorded' ) );
		$add( 'payment', 'Payment observed', 'practical', 'structural',
			array( 'card' => 'Card accepted', 'cash_only' => 'Cash only', 'both' => 'Cash and card', 'unknown' => 'Not recorded' ) );
		// Food and menu facts. Availability is dated and never penalised.
		$available = array( 'available' => 'Available', 'not_available' => 'Not on the menu', 'sold_out' => 'Sold out that day', 'unknown' => 'Not recorded' );
		$add( 'avocado_availability', 'Avocado on toast availability', 'food_menu', 'visit', $available );
		$add( 'full_english_availability', 'Full English availability', 'food_menu', 'visit', $available );
		$add( 'dietary_options', 'Dietary options seen on menu', 'food_menu', 'structural', null, 'Which options were seen' );
		$add( 'vegetarian_options', 'Vegetarian options seen', 'food_menu' );
		$add( 'vegan_options', 'Vegan options seen', 'food_menu' );
		$add( 'gluten_free_options', 'Gluten-free options seen', 'food_menu' );
		$add( 'milk_alternatives', 'Milk alternatives', 'food_menu', 'structural', null, 'Which alternatives were offered' );
		$add( 'tea_options', 'Tea options', 'food_menu', 'structural', null, 'Teas offered, if known' );
		return $defs;
	}
	// --- Venues ---
	/**
	 * Venue by ID or slug. A duplicate resolves to its surviving venue
	 * (chain followed, loops stopped) unless $resolve is false; the
	 * resolved row then carries 'resolved_from_id'.
	 */
	public static function get_venue( $id_or_slug, $resolve = true ) {
		global $wpdb;
		$table = self::table( 'venues' );
		$row   = null;
		if ( is_int( $id_or_slug ) || ( is_string( $id_or_slug ) && ctype_digit( $id_or_slug ) ) ) { $row = self::row_by_id( 'venues', (int) $id_or_slug ); }
		if ( ! $row ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE slug = %s", sanitize_title( (string) $id_or_slug ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		}
		if ( ! $row ) { return null; }
		if ( $resolve ) {
			$seen = array( (int) $row['id'] );
			while ( 'duplicate' === $row['status'] && ! empty( $row['duplicate_of_id'] ) && ! in_array( (int) $row['duplicate_of_id'], $seen, true ) ) {
				$next = self::row_by_id( 'venues', (int) $row['duplicate_of_id'] );
				if ( ! $next ) { break; }
				$seen[] = (int) $next['id'];
				$row    = $next;
			}
			if ( count( $seen ) > 1 ) { $row['resolved_from_id'] = $seen[0]; }
		}
		return $row;
	}
	/**
	 * Venues by status ('active' default, a list, or 'all'), name order.
	 * Args: town, search (name/town/postcode), limit (0 = all).
	 */
	public static function venues( $status = 'active', $args = array() ) {
		global $wpdb;
		$table = self::table( 'venues' );
		$where = array( '1=1' ); $params = array();
		if ( 'all' !== $status ) {
			$statuses = array_values( array_intersect( self::VENUE_STATUSES, (array) $status ) );
			if ( ! $statuses ) { return array(); }
			$where[] = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			$params  = array_merge( $params, $statuses );
		}
		if ( ! empty( $args['town'] ) ) { $where[] = 'town = %s'; $params[] = sanitize_text_field( $args['town'] ); }
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( sanitize_text_field( $args['search'] ) ) . '%';
			$where[] = '(name LIKE %s OR town LIKE %s OR postcode LIKE %s)';
			array_push( $params, $like, $like, $like );
		}
		$sql = "SELECT * FROM $table WHERE " . implode( ' AND ', $where ) . ' ORDER BY name ASC';
		if ( ! empty( $args['limit'] ) ) { $sql .= ' LIMIT %d'; $params[] = absint( $args['limit'] ); }
		$rows = $wpdb->get_results( $params ? $wpdb->prepare( $sql, $params ) : $sql, ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared when params exist.
		return $rows ? $rows : array();
	}
	/** Unique slug from a name, ignoring one venue ID. */
	public static function unique_slug( $name, $exclude_id = 0 ) {
		global $wpdb;
		$table = self::table( 'venues' );
		$base  = sanitize_title( (string) $name );
		$base  = $base ? $base : 'venue';
		$slug  = $base; $n = 2;
		while ( $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE slug = %s AND id <> %d", $slug, absint( $exclude_id ) ) ) ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			$slug = $base . '-' . $n++;
		}
		return $slug;
	}
	/**
	 * Create or update a venue. Recognised keys mirror the table; 'id'
	 * updates. The slug is generated once and locked: renaming never
	 * re-derives it, only an explicit 'slug' changes it. Coordinates
	 * are stored only as given (never guessed from a postcode), and an
	 * empty latitude/longitude means no pin.
	 */
	public static function save_venue( $data, $user_id = 0 ) {
		$id       = isset( $data['id'] ) ? absint( $data['id'] ) : 0;
		$existing = $id ? self::row_by_id( 'venues', $id ) : null;
		if ( $id && ! $existing ) { return new WP_Error( 'brc_venue_missing', __( 'Venue not found.', 'breakfast-review-club' ) ); }
		if ( ! $id && empty( $data['name'] ) ) { return new WP_Error( 'brc_venue_name', __( 'A venue needs a name.', 'breakfast-review-club' ) ); }
		$clean = array();
		foreach ( array( 'name', 'venue_type', 'address_1', 'address_2', 'town', 'county', 'country', 'phone' ) as $key ) {
			if ( isset( $data[ $key ] ) ) { $clean[ $key ] = sanitize_text_field( $data[ $key ] ); }
		}
		if ( isset( $data['postcode'] ) ) { $clean['postcode'] = strtoupper( trim( preg_replace( '/\s+/', ' ', sanitize_text_field( $data['postcode'] ) ) ) ); }
		if ( isset( $data['website'] ) ) { $clean['website'] = esc_url_raw( $data['website'] ); }
		if ( isset( $data['status'] ) && in_array( $data['status'], self::VENUE_STATUSES, true ) ) { $clean['status'] = $data['status']; }
		foreach ( array( 'latitude' => 90, 'longitude' => 180 ) as $key => $limit ) {
			if ( array_key_exists( $key, $data ) ) {
				$value         = self::num( $data[ $key ] );
				$clean[ $key ] = ( null !== $value && abs( $value ) <= $limit ) ? $value : null;
			}
		}
		if ( isset( $data['pin_confirmed'] ) ) { $clean['pin_confirmed'] = empty( $data['pin_confirmed'] ) ? 0 : 1; }
		if ( array_key_exists( 'duplicate_of_id', $data ) ) {
			$target = absint( $data['duplicate_of_id'] );
			$clean['duplicate_of_id'] = ( $target && $target !== $id && self::row_by_id( 'venues', $target ) ) ? $target : null;
		}
		if ( array_key_exists( 'closed_on', $data ) ) { $clean['closed_on'] = self::valid_date( $data['closed_on'] ); }
		if ( isset( $data['admin_notes'] ) ) { $clean['admin_notes'] = sanitize_textarea_field( $data['admin_notes'] ); }
		$clean['updated_at'] = self::now();
		if ( $existing ) {
			if ( ! empty( $data['slug'] ) ) { $clean['slug'] = self::unique_slug( $data['slug'], $id ); }
			self::write( self::table( 'venues' ), $clean, array( 'id' => $id ) );
		} else {
			$clean += array( 'status' => 'draft', 'created_by' => $user_id ? absint( $user_id ) : get_current_user_id(), 'created_at' => self::now() );
			$clean['slug'] = self::unique_slug( ! empty( $data['slug'] ) ? $data['slug'] : $clean['name'] );
			$id = self::write( self::table( 'venues' ), $clean );
			if ( ! $id ) { return new WP_Error( 'brc_venue_save', __( 'The venue could not be saved.', 'breakfast-review-club' ) ); }
		}
		BRC_DB::audit( $existing ? 'venue_updated' : 'venue_created', 'venue', $id, array( 'status' => isset( $clean['status'] ) ? $clean['status'] : '' ) );
		return (int) $id;
	}
	/**
	 * Possible duplicates: same postcode (spacing ignored) or a
	 * similar name. A warning for a human, never an automatic merge.
	 * Each row gains 'duplicate_reason' and 'similarity' (0-100).
	 */
	public static function duplicate_candidates( $name, $postcode = '', $exclude_id = 0 ) {
		$normalise = function ( $s ) { return preg_replace( '/[^a-z0-9]/', '', strtolower( (string) $s ) ); };
		$wanted_pc = $normalise( $postcode );
		$wanted    = $normalise( $name );
		$out       = array();
		foreach ( self::venues( 'all' ) as $venue ) {
			if ( (int) $venue['id'] === absint( $exclude_id ) ) { continue; }
			$percent = 0;
			if ( $wanted ) { similar_text( $wanted, $normalise( $venue['name'] ), $percent ); }
			$same_pc = $wanted_pc && $wanted_pc === $normalise( $venue['postcode'] );
			if ( $same_pc || $percent >= 70 || ( $wanted && false !== strpos( $normalise( $venue['name'] ), $wanted ) ) ) {
				$venue['duplicate_reason'] = $same_pc ? 'postcode' : 'similar_name';
				$venue['similarity']       = round( $percent, 1 );
				$out[] = $venue;
			}
		}
		usort( $out, function ( $a, $b ) { return $b['similarity'] <=> $a['similarity']; } );
		return $out;
	}
	/** Visit row by ID, or null. */
	public static function get_visit( $visit_id ) {
		return self::row_by_id( 'visits', $visit_id );
	}
	/** Person review row by ID, or null. */
	public static function get_review( $review_id ) {
		return self::row_by_id( 'person_reviews', $review_id );
	}
	// --- Reviewer profiles (public table only, ever) ---
	/** Profile row for a user, or null. */
	public static function profile( $user_id ) {
		global $wpdb;
		$table = self::table( 'reviewer_profiles' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE user_id = %d", absint( $user_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $row ? $row : null;
	}
	/**
	 * Create a profile if missing; update only the keys supplied.
	 * Approval is never granted by creation alone. Keys: display_name,
	 * reviewer_type (team|member), approval_status, town, bio,
	 * profile_visibility (public|private), conflict_declaration,
	 * approved_by. Demographics do not belong here.
	 */
	public static function ensure_profile( $user_id, $data = array() ) {
		$user_id = absint( $user_id );
		if ( ! $user_id || ! get_userdata( $user_id ) ) { return null; }
		$clean = array();
		if ( isset( $data['display_name'] ) ) { $clean['display_name'] = sanitize_text_field( $data['display_name'] ); }
		if ( isset( $data['reviewer_type'] ) && in_array( $data['reviewer_type'], array( 'team', 'member' ), true ) ) { $clean['reviewer_type'] = $data['reviewer_type']; }
		if ( isset( $data['approval_status'] ) && in_array( $data['approval_status'], array( 'pending', 'approved', 'suspended', 'rejected' ), true ) ) {
			$clean['approval_status'] = $data['approval_status'];
			if ( 'approved' === $data['approval_status'] ) {
				$clean['approved_by'] = ! empty( $data['approved_by'] ) ? absint( $data['approved_by'] ) : get_current_user_id();
				$clean['approved_at'] = self::now();
			}
		}
		if ( isset( $data['town'] ) ) { $clean['town'] = sanitize_text_field( $data['town'] ); }
		if ( isset( $data['bio'] ) ) { $clean['bio'] = sanitize_textarea_field( $data['bio'] ); }
		if ( isset( $data['profile_visibility'] ) && in_array( $data['profile_visibility'], array( 'public', 'private' ), true ) ) {
			$clean['profile_visibility'] = $data['profile_visibility'];
		}
		if ( isset( $data['conflict_declaration'] ) ) {
			$clean['conflict_declaration'] = sanitize_textarea_field( $data['conflict_declaration'] );
			$clean['conflict_declared_at'] = self::now();
		}
		$existing = self::profile( $user_id );
		if ( $existing ) {
			if ( $clean ) {
				$clean['updated_at'] = self::now();
				self::write( self::table( 'reviewer_profiles' ), $clean, array( 'user_id' => $user_id ) );
			}
		} else {
			$user  = get_userdata( $user_id );
			$clean += array(
				'user_id'      => $user_id, 'display_name' => $user->display_name ? $user->display_name : __( 'BRC reviewer', 'breakfast-review-club' ),
				'created_at'   => self::now(), 'updated_at'   => self::now(),
			);
			self::write( self::table( 'reviewer_profiles' ), $clean );
		}
		return self::profile( $user_id );
	}
	/**
	 * Stable public display name. A closed or deleted account keeps a
	 * label, so published reviews never become anonymous.
	 */
	public static function display_name( $user_id ) {
		$profile = self::profile( $user_id );
		if ( $profile && '' !== trim( (string) $profile['display_name'] ) ) { return $profile['display_name']; }
		$user = get_userdata( absint( $user_id ) );
		return $user && $user->display_name ? $user->display_name : __( 'Former member', 'breakfast-review-club' );
	}
	/**
	 * Public-safe profile: display name, team/member label, joining
	 * year and published review count, plus town and bio only when the
	 * reviewer keeps the profile public. Never email, never the
	 * private table, never conflict or approval detail.
	 */
	public static function public_profile( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		$profile = self::profile( $user_id );
		$reviews = self::table( 'person_reviews' );
		$public  = array(
			'user_id'           => $user_id, 'display_name'      => self::display_name( $user_id ),
			'reviewer_type'     => $profile ? $profile['reviewer_type'] : 'member',
			'joined_year'       => $profile && $profile['created_at'] ? (int) substr( $profile['created_at'], 0, 4 ) : null,
			'published_reviews' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $reviews WHERE reviewer_user_id = %d AND status = 'published'", $user_id ) ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			'town'              => '', 'bio'               => '',
		);
		if ( $profile && 'public' === $profile['profile_visibility'] ) {
			$public['town'] = (string) $profile['town'];
			$public['bio']  = (string) $profile['bio'];
		}
		return $public;
	}
	// --- Scores ---
	/** Accept the documented result shape, flat keys and aliases. */
	private static function normalise_result( $result ) {
		$result = is_array( $result ) ? $result : array();
		$scores = ( isset( $result['scores'] ) && is_array( $result['scores'] ) ) ? $result['scores'] : array();
		foreach ( array( 'overall' => 'headline', 'main_dish' => 'dish', 'venue_comfort' => 'comfort', 'avocado' => 'avocado_toast', 'other_dish' => 'other' ) as $alias => $key ) {
			foreach ( array( $result, $scores ) as $source ) {
				if ( isset( $source[ $alias ] ) && ! isset( $scores[ $key ] ) ) { $scores[ $key ] = $source[ $alias ]; }
			}
		}
		foreach ( self::SCORE_TYPES as $type ) {
			if ( ! isset( $scores[ $type ] ) && isset( $result[ $type ] ) ) { $scores[ $type ] = $result[ $type ]; }
			$scores[ $type ] = isset( $scores[ $type ] ) ? self::num( $scores[ $type ] ) : null;
		}
		foreach ( isset( $result['dishes'] ) && is_array( $result['dishes'] ) ? $result['dishes'] : array() as $dish ) {
			if ( is_array( $dish ) && isset( $dish['dish_type'] ) && array_key_exists( $dish['dish_type'], $scores ) ) { $scores[ $dish['dish_type'] ] = self::num( isset( $dish['score'] ) ? $dish['score'] : null ); }
		}
		return array(
			'headline'     => $scores['headline'], 'scores'       => $scores,
			'breakdown'    => isset( $result['breakdown'] ) && is_array( $result['breakdown'] ) ? $result['breakdown'] : array(),
			'penalties'    => isset( $result['penalties'] ) && is_array( $result['penalties'] ) ? $result['penalties'] : array(),
			'weights'      => isset( $result['weights'] ) && is_array( $result['weights'] ) ? $result['weights'] : array(),
			'inputs'       => isset( $result['inputs'] ) && is_array( $result['inputs'] ) ? $result['inputs'] : array(),
			'completeness' => isset( $result['completeness'] ) ? self::num( $result['completeness'] ) : null,
			'verdict'      => isset( $result['verdict'] ) ? (string) $result['verdict'] : '',
			'serious'      => ! empty( $result['serious'] ) || ! empty( $result['has_serious'] ), 'warnings' => isset( $result['warnings'] ) && is_array( $result['warnings'] ) ? $result['warnings'] : array(), 'dish_completeness' => isset( $result['dish_completeness'] ) ? self::num( $result['dish_completeness'] ) : null, 'dishes' => isset( $result['dishes'] ) && is_array( $result['dishes'] ) ? $result['dishes'] : array(),
		);
	}
	/**
	 * Store a scoring result, one row per score type, unrounded. The
	 * headline row is always written (null for drink-only) because it
	 * carries the full breakdown, penalties and inputs; stale
	 * subscores from an earlier calculation are removed.
	 */
	public static function save_score( $entity_type, $entity_id, $method_id, $result ) {
		global $wpdb;
		$entity_type = self::entity( $entity_type );
		$entity_id   = absint( $entity_id );
		$method_id   = absint( $method_id );
		$result      = self::normalise_result( $result );
		$result['breakdown'] += array( 'warnings' => $result['warnings'], 'dishes' => $result['dishes'] );
		$table       = self::table( 'scores' );
		foreach ( self::SCORE_TYPES as $type ) {
			$where = array( 'entity_type' => $entity_type, 'entity_id' => $entity_id, 'method_version_id' => $method_id, 'score_type' => $type );
			if ( 'headline' !== $type && null === $result['scores'][ $type ] ) {
				$wpdb->delete( $table, $where, array( '%s', '%d', '%d', '%s' ) );
				continue;
			}
			$row = $where + array(
				'unrounded_score' => $result['scores'][ $type ], 'inputs'          => 'headline' === $type ? self::encode( $result['inputs'] ) : null,
				'weights'         => 'headline' === $type ? self::encode( $result['weights'] ) : null,
				'breakdown'       => self::encode( 'headline' === $type ? $result['breakdown'] : ( isset( $result['breakdown'][ $type ] ) ? $result['breakdown'][ $type ] : array() ) ),
				'penalties'       => 'headline' === $type ? self::encode( $result['penalties'] ) : null, 'completeness'    => $result['completeness'],
				'calculated_at'   => self::now(),
			);
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $table WHERE entity_type = %s AND entity_id = %d AND method_version_id = %d AND score_type = %s", $entity_type, $entity_id, $method_id, $type ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			if ( $exists ) {
				self::write( $table, $row, array( 'id' => (int) $exists ) );
			} else { self::write( $table, $row ); }
		}
		return $result;
	}
	/**
	 * All stored scores for an entity as type => float (numeric only),
	 * under the active method unless a method ID is given.
	 */
	public static function scores( $entity_type, $entity_id, $method_id = null ) {
		global $wpdb;
		$table     = self::table( 'scores' );
		$method_id = null === $method_id ? self::active_method()['id'] : absint( $method_id );
		$rows      = $wpdb->get_results( $wpdb->prepare( "SELECT score_type, unrounded_score FROM $table WHERE entity_type = %s AND entity_id = %d AND method_version_id = %d", self::entity( $entity_type ), absint( $entity_id ), $method_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		$out       = array();
		foreach ( (array) $rows as $row ) {
			if ( null !== self::num( $row['unrounded_score'] ) ) { $out[ $row['score_type'] ] = (float) $row['unrounded_score']; }
		}
		return $out;
	}
	/** One stored score, or null when there is no such evidence. */
	public static function score( $entity_type, $entity_id, $score_type = 'headline', $method_id = null ) {
		$scores = self::scores( $entity_type, $entity_id, $method_id );
		return isset( $scores[ $score_type ] ) ? $scores[ $score_type ] : null;
	}
	/**
	 * Stored result with breakdown and penalties, for "show the
	 * working" screens. Null when nothing has been calculated.
	 */
	public static function score_result( $entity_type, $entity_id, $method_id = null ) {
		global $wpdb;
		$table     = self::table( 'scores' );
		$method_id = null === $method_id ? self::active_method()['id'] : absint( $method_id );
		$head      = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE entity_type = %s AND entity_id = %d AND method_version_id = %d AND score_type = 'headline'", self::entity( $entity_type ), absint( $entity_id ), $method_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		if ( ! $head ) { return null; }
		return array(
			'headline'          => self::num( $head['unrounded_score'] ), 'scores'            => self::scores( $entity_type, $entity_id, $method_id ),
			'breakdown'         => self::decode( $head['breakdown'] ), 'penalties'         => self::decode( $head['penalties'] ),
			'weights'           => self::decode( $head['weights'] ), 'completeness'      => self::num( $head['completeness'] ), 'method_version_id' => $method_id,
			'calculated_at'     => $head['calculated_at'],
		);
	}
	private static function dish_input( $row ) {
		$dish = self::decode( $row['template_values'] );
		$dish = is_array( $dish ) ? $dish : array();
		$dish += array( 'dish_type' => $row['dish_type'], 'availability' => $row['availability'], 'price' => self::num( $row['price'] ) );
		return $dish;
	}
	private static function drink_input( $row ) {
		if ( ! $row ) { return array( 'ordered' => false, 'drink_type' => '', 'quality' => null, 'presentation' => null ); }
		return array(
			'ordered'      => in_array( $row['ordered_status'], array( 'ordered', 'yes', '1' ), true ),
			'ordered_status' => $row['ordered_status'], 'drink_type'   => $row['drink_type'], 'quality'      => self::num( $row['quality'] ),
			'presentation' => self::num( $row['presentation'] ), 'price'        => self::num( $row['price'] ), 'options'      => self::decode( $row['options'] ),
		);
	}
	private static function child_rows( $table, $column, $id, $null_review = false ) {
		global $wpdb;
		$table = self::table( $table );
		$extra = $null_review ? ' AND person_review_id IS NULL' : '';
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE " . sanitize_key( $column ) . " = %d$extra ORDER BY id ASC", absint( $id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column from code.
		return $rows ? $rows : array();
	}
	/**
	 * Assemble the BRC_Scoring::calculate_person() input from a review:
	 * review_type, dish_type, dish (the full template_values JSON),
	 * drink {ordered, drink_type, quality, presentation, price,
	 * options}, service, comfort, value, issues {food, service} and
	 * unscored signals. Stored JSON is passed through exactly; the
	 * human comment is deliberately not scoring input.
	 */
	public static function person_input( $review_id ) {
		$review = self::get_review( $review_id );
		if ( ! $review ) { return null; }
		$dishes = self::child_rows( 'dish_observations', 'person_review_id', $review_id );
		$drinks = self::child_rows( 'drink_observations', 'person_review_id', $review_id );
		$issues = self::decode( $review['issue_codes'] ); $issues = is_array( $issues ) ? $issues : array();
		return array(
			'review_type' => $review['review_type'], 'dish_type'   => $dishes ? $dishes[0]['dish_type'] : $review['dish_template'],
			'dish'        => $dishes ? self::dish_input( $dishes[0] ) : array(),
			'drink'       => self::drink_input( $drinks ? $drinks[0] : null ), 'service'     => self::decode( $review['service_inputs'] ),
			'comfort'     => self::decode( $review['comfort_inputs'] ), 'value'       => self::decode( $review['value_inputs'] ),
			'issues'      => array(
				'food'    => isset( $issues['food'] ) && is_array( $issues['food'] ) ? $issues['food'] : array(),
				'service' => isset( $issues['service'] ) && is_array( $issues['service'] ) ? $issues['service'] : array(),
			),
			'signals'     => array( 'would_return' => $review['would_return'], 'would_recommend' => self::num( $review['would_recommend'] ), 'memorable' => self::num( $review['memorable'] ) ), 'minimum_dish_weight_percent' => isset( self::settings()['scoring']['minimum_dish_weight_percent'] ) ? self::settings()['scoring']['minimum_dish_weight_percent'] : 50,
		);
	}
	/**
	 * Assemble the BRC_Scoring::calculate_legacy() input for a legacy
	 * joint visit: dishes as a list of {dish_type, dish}, the shared
	 * drink, and service,
	 * comfort, value {dishes, overall}, issues and signals from
	 * visits.shared_inputs. The private shared comment is excluded.
	 */
	public static function legacy_input( $visit_id ) {
		$visit = self::get_visit( $visit_id );
		if ( ! $visit ) { return null; }
		$shared = isset( $visit['shared_inputs'] ) ? self::decode( $visit['shared_inputs'] ) : array();
		$shared = is_array( $shared ) ? $shared : array();
		$dishes = array();
		foreach ( self::child_rows( 'dish_observations', 'visit_id', $visit_id, true ) as $row ) { $dishes[] = array( 'dish_type' => $row['dish_type'], 'dish' => self::dish_input( $row ) ); }
		$drinks = self::child_rows( 'drink_observations', 'visit_id', $visit_id, true );
		$issues = isset( $shared['issues'] ) && is_array( $shared['issues'] ) ? $shared['issues'] : array();
		$input  = array(
			'visit_type' => $visit['visit_type'], 'dishes'     => $dishes, 'drink'      => self::drink_input( $drinks ? $drinks[0] : null ),
			'service'    => isset( $shared['service'] ) ? $shared['service'] : array(),
			'comfort'    => isset( $shared['comfort'] ) ? $shared['comfort'] : array(),
			'value'      => isset( $shared['value'] ) ? $shared['value'] : array( 'dishes' => array(), 'overall' => null ),
			'issues'     => array(
				'food'    => isset( $issues['food'] ) && is_array( $issues['food'] ) ? $issues['food'] : array(),
				'service' => isset( $issues['service'] ) && is_array( $issues['service'] ) ? $issues['service'] : array(),
			),
			'signals'    => isset( $shared['signals'] ) ? $shared['signals'] : array(), 'minimum_dish_weight_percent' => isset( self::settings()['scoring']['minimum_dish_weight_percent'] ) ? self::settings()['scoring']['minimum_dish_weight_percent'] : 50,
		);
		return $input;
	}
	/** Serious issue codes present? Scoring owns the code list. */
	public static function has_serious_issues( $issues ) {
		if ( class_exists( 'BRC_Scoring' ) && method_exists( 'BRC_Scoring', 'has_serious' ) ) {
			try {
				return (bool) BRC_Scoring::has_serious( (array) $issues );
			} catch ( Throwable $e ) {
				return true; // Unreadable codes go to a moderator, never past one.
			}
		}
		return ! empty( $issues['food'] ) || ! empty( $issues['service'] );
	}
	/**
	 * Recalculate one person review and store scores, headline,
	 * completeness, method, and the dish/drink row scores. Safe for a
	 * draft: aggregates only ever read published evidence, so a stored
	 * draft calculation is a preview, not publication.
	 */
	public static function recalculate_review( $review_id ) {
		$input = self::person_input( $review_id );
		if ( ! $input || ! class_exists( 'BRC_Scoring' ) ) {
			return new WP_Error( 'brc_scoring_unavailable', __( 'Review or scoring engine not found.', 'breakfast-review-club' ) );
		}
		$method = self::active_method();
		try {
			$result = BRC_Scoring::calculate_person( $input, $method['config'] );
		} catch ( Throwable $e ) { return new WP_Error( 'brc_scoring_failed', $e->getMessage() ); }
		$result = self::normalise_result( $result );
		// Benchmark and coffee scores must be findable without knowing
		// which dish or drink this review happened to be.
		if ( in_array( $input['dish_type'], array( 'full_english', 'avocado_toast', 'other' ), true ) && null === $result['scores'][ $input['dish_type'] ] ) {
			$result['scores'][ $input['dish_type'] ] = $result['scores']['dish'];
		}
		if ( 'coffee' === $input['drink']['drink_type'] && null === $result['scores']['coffee'] ) { $result['scores']['coffee'] = $result['scores']['drink']; }
		$result['inputs'] = $result['inputs'] ? $result['inputs'] : $input;
		$result           = self::save_score( 'person_review', $review_id, $method['id'], $result );
		self::write( self::table( 'person_reviews' ), array(
			'headline_score'    => $result['headline'], 'completeness'      => $result['completeness'], 'method_version_id' => $method['id'] ? $method['id'] : null,
			'updated_at'        => self::now(),
		), array( 'id' => absint( $review_id ) ) );
		foreach ( self::child_rows( 'dish_observations', 'person_review_id', $review_id ) as $row ) {
			self::write( self::table( 'dish_observations' ), array( 'dish_score' => $result['scores']['dish'], 'updated_at' => self::now() ), array( 'id' => (int) $row['id'] ) );
		}
		foreach ( self::child_rows( 'drink_observations', 'person_review_id', $review_id ) as $row ) {
			self::write( self::table( 'drink_observations' ), array( 'drink_score' => $result['scores']['drink'], 'updated_at' => self::now() ), array( 'id' => (int) $row['id'] ) );
		}
		return $result;
	}
	/**
	 * Recalculate a visit. Legacy: one joint calculation, counted
	 * once. Standard: every person review is recalculated, but the
	 * stored visit headline and subscores come from published reviews
	 * only; 'preview_headline' in the return is the mean of all
	 * non-rejected reviews and is never stored as evidence. Drink-only
	 * reviews have no headline and cannot create one.
	 */
	public static function recalculate_visit( $visit_id ) {
		$visit = self::get_visit( $visit_id );
		if ( ! $visit || ! class_exists( 'BRC_Scoring' ) ) {
			return new WP_Error( 'brc_scoring_unavailable', __( 'Visit or scoring engine not found.', 'breakfast-review-club' ) );
		}
		$method = self::active_method();
		if ( 'legacy_joint' === $visit['visit_type'] ) {
			$input = self::legacy_input( $visit_id );
			try {
				$result = BRC_Scoring::calculate_legacy( $input, $method['config'] );
			} catch ( Throwable $e ) { return new WP_Error( 'brc_scoring_failed', $e->getMessage() ); }
			$result           = self::normalise_result( $result );
			$result['inputs'] = $result['inputs'] ? $result['inputs'] : $input;
			if ( 'coffee' === $input['drink']['drink_type'] && null === $result['scores']['coffee'] ) { $result['scores']['coffee'] = $result['scores']['drink']; }
			$result = self::save_score( 'visit', $visit_id, $method['id'], $result );
			foreach ( self::child_rows( 'dish_observations', 'visit_id', $visit_id, true ) as $row ) {
				if ( isset( $result['scores'][ $row['dish_type'] ] ) ) {
					self::write( self::table( 'dish_observations' ), array( 'dish_score' => $result['scores'][ $row['dish_type'] ], 'updated_at' => self::now() ), array( 'id' => (int) $row['id'] ) );
				}
			}
			foreach ( self::child_rows( 'drink_observations', 'visit_id', $visit_id, true ) as $row ) {
				self::write( self::table( 'drink_observations' ), array( 'drink_score' => $result['scores']['drink'], 'updated_at' => self::now() ), array( 'id' => (int) $row['id'] ) );
			}
			$result['preview_headline']  = $result['headline'];
			$result['published_reviews'] = 'published' === $visit['status'] ? 1 : 0;
		} else {
			$published = array(); $preview = array(); $by_type = array();
			foreach ( self::child_rows( 'person_reviews', 'visit_id', $visit_id ) as $review ) {
				$one = self::recalculate_review( (int) $review['id'] );
				if ( is_wp_error( $one ) ) { continue; }
				if ( 'rejected' !== $review['status'] && null !== $one['headline'] ) { $preview[] = $one['headline']; }
				if ( 'published' === $review['status'] ) {
					if ( null !== $one['headline'] ) { $published[] = $one['headline']; }
					foreach ( $one['scores'] as $type => $value ) {
						if ( null !== $value ) { $by_type[ $type ][] = $value; }
					}
				}
			}
			$scores = array();
			foreach ( $by_type as $type => $values ) { $scores[ $type ] = self::mean( $values ); }
			$headline = null;
			if ( $published ) {
				try {
					$headline = self::num( BRC_Scoring::visit_score( $published ) );
				} catch ( Throwable $e ) { $headline = null; }
				$headline = null === $headline ? self::mean( $published ) : $headline;
			}
			$scores['headline'] = $headline;
			$result = self::save_score( 'visit', $visit_id, $method['id'], array( 'scores' => $scores, 'breakdown' => array( 'published_person_headlines' => $published ) ) );
			$result['preview_headline']  = self::mean( $preview );
			$result['published_reviews'] = count( array_filter( self::child_rows( 'person_reviews', 'visit_id', $visit_id ), function ( $r ) { return 'published' === $r['status']; } ) );
		}
		self::write( self::table( 'visits' ), array(
			'headline_score'    => $result['headline'], 'method_version_id' => $method['id'] ? $method['id'] : null, 'updated_at'        => self::now(),
		), array( 'id' => absint( $visit_id ) ) );
		$result['method_version_id'] = $method['id'];
		return $result;
	}
	// --- Published aggregates ---
	/**
	 * Published evidence only: headline is the mean of published visit
	 * headlines; subscores average within a visit, then across visits.
	 * Returns headline, verdict, scores, noise_mean, visits,
	 * scored_visits, reviews, dishes(_by_type), first/last_visit,
	 * stale, has_evidence, method_version_id.
	 */
	public static function venue_summary( $venue_id ) {
		global $wpdb;
		$venue    = self::get_venue( absint( $venue_id ) );
		$venue_id = $venue ? (int) $venue['id'] : absint( $venue_id );
		$method   = self::active_method();
		$visits_t = self::table( 'visits' );
		$visits   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $visits_t WHERE venue_id = %d AND status = 'published' ORDER BY visit_date ASC, id ASC", $venue_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		$visits   = $visits ? $visits : array();
		$headlines = array(); $per_visit = array(); $reviews = 0; $dates = array();
		foreach ( $visits as $visit ) {
			if ( null !== self::num( $visit['headline_score'] ) ) { $headlines[] = (float) $visit['headline_score']; }
			if ( $visit['visit_date'] ) { $dates[] = $visit['visit_date']; }
			if ( 'legacy_joint' === $visit['visit_type'] ) {
				$reviews++;
				$one = self::scores( 'visit', (int) $visit['id'], $method['id'] );
			} else {
				$by_type = array();
				foreach ( self::child_rows( 'person_reviews', 'visit_id', (int) $visit['id'] ) as $review ) {
					if ( 'published' !== $review['status'] ) { continue; }
					$reviews++;
					foreach ( self::scores( 'person_review', (int) $review['id'], $method['id'] ) as $type => $value ) { $by_type[ $type ][] = $value; }
				}
				$one = array();
				foreach ( $by_type as $type => $values ) { $one[ $type ] = self::mean( $values ); }
			}
			foreach ( $one as $type => $value ) {
				if ( 'headline' !== $type && null !== $value ) { $per_visit[ $type ][] = $value; }
			}
		}
		$scores = array();
		foreach ( self::SCORE_TYPES as $type ) {
			if ( 'headline' !== $type ) { $scores[ $type ] = isset( $per_visit[ $type ] ) ? self::mean( $per_visit[ $type ] ) : null; }
		}
		$headline = null;
		if ( $headlines ) {
			if ( class_exists( 'BRC_Scoring' ) && method_exists( 'BRC_Scoring', 'venue_score' ) ) {
				try {
					$headline = self::num( BRC_Scoring::venue_score( $headlines ) );
				} catch ( Throwable $e ) { $headline = null; }
			}
			$headline = null === $headline ? self::mean( $headlines ) : $headline;
		}
		// Dishes with a score, from published visits and, where a
		// person review exists, only when that review is published.
		$dishes_t = self::table( 'dish_observations' ); $reviews_t = self::table( 'person_reviews' );
		$dish_rows = $wpdb->get_results( $wpdb->prepare( "SELECT d.dish_type, COUNT(*) AS n FROM $dishes_t d INNER JOIN $visits_t v ON v.id = d.visit_id LEFT JOIN $reviews_t r ON r.id = d.person_review_id WHERE d.venue_id = %d AND v.status = 'published' AND d.dish_score IS NOT NULL AND (d.person_review_id IS NULL OR r.status = 'published') GROUP BY d.dish_type", $venue_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
		$by_type = array(); $dishes = 0;
		foreach ( (array) $dish_rows as $row ) {
			$by_type[ $row['dish_type'] ] = (int) $row['n'];
			$dishes += (int) $row['n'];
		}
		$facts_t = self::table( 'practical_observations' );
		$noise   = $wpdb->get_col( $wpdb->prepare( "SELECT fact_value FROM $facts_t WHERE venue_id = %d AND fact_code = 'noise' AND status = 'published'", $venue_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		$noise   = array_filter( array_map( function ( $v ) { return self::num( $v ); }, (array) $noise ), function ( $v ) { return null !== $v; } );
		sort( $dates );
		$last     = $dates ? end( $dates ) : null;
		$settings = self::settings();
		$months   = isset( $settings['scoring']['stale_evidence_months'] ) ? (int) $settings['scoring']['stale_evidence_months'] : 12;
		return array(
			'venue_id'          => $venue_id, 'headline'          => $headline, 'verdict'           => null === $headline ? '' : self::verdict_for( $headline ),
			'scores'            => $scores, 'noise_mean'        => self::mean( $noise ), 'visits'            => count( $visits ),
			'scored_visits'     => count( $headlines ), 'reviews'           => $reviews, 'dishes'            => $dishes, 'dishes_by_type'    => $by_type,
			'first_visit'       => $dates ? $dates[0] : null, 'last_visit'        => $last,
			'stale'             => (bool) ( $last && strtotime( $last ) < strtotime( '-' . $months . ' months', current_time( 'timestamp' ) ) ),
			'has_evidence'      => (bool) $visits, 'method_version_id' => $method['id'],
		);
	}
	/** Verdict label from scoring, falling back to the method bands. */
	public static function verdict_for( $score ) {
		$method = self::active_method();
		if ( class_exists( 'BRC_Scoring' ) && method_exists( 'BRC_Scoring', 'verdict' ) ) {
			try {
				$verdict = BRC_Scoring::verdict( (float) $score, $method['config'] );
				if ( is_string( $verdict ) && '' !== $verdict ) { return $verdict; }
			} catch ( Throwable $e ) {
				// Fall through to the stored bands.
			}
		}
		foreach ( isset( $method['config']['verdicts'] ) ? $method['config']['verdicts'] : array() as $band ) {
			if ( $score >= $band['minimum'] ) { return $band['label']; }
		}
		return '';
	}
	/** Display score: half-up via scoring where available, else here. */
	public static function format_score( $score, $decimals = null ) {
		if ( null === self::num( $score ) ) { return __( 'Not recorded', 'breakfast-review-club' ); }
		if ( null === $decimals ) {
			$settings = self::settings();
			$decimals = isset( $settings['display']['public_decimals'] ) ? (int) $settings['display']['public_decimals'] : 1;
		}
		if ( class_exists( 'BRC_Scoring' ) && method_exists( 'BRC_Scoring', 'format' ) ) {
			try {
				return (string) BRC_Scoring::format( (float) $score, (int) $decimals );
			} catch ( Throwable $e ) {
				// Fall through.
			}
		}
		return number_format( round( (float) $score, (int) $decimals, PHP_ROUND_HALF_UP ), (int) $decimals, '.', '' );
	}
	/**
	 * Rankings by intent over active venues with published evidence.
	 * Intents: overall, full_english, avocado_toast (avocado), coffee,
	 * drink, breakfast, service, comfort, value, quiet (raw noise,
	 * lowest first). Filters: town, limit, min_visits, facts
	 * (code => value, matched against the latest published fact, so
	 * unknown never passes a filter by silence). Closed venues leave rankings.
	 */
	public static function rankings( $intent = 'overall', $filters = array() ) {
		$intent = 'avocado' === $intent ? 'avocado_toast' : sanitize_key( $intent );
		$rows   = array();
		foreach ( self::venues( 'active', array( 'town' => isset( $filters['town'] ) ? $filters['town'] : '' ) ) as $venue ) {
			$summary = self::venue_summary( (int) $venue['id'] );
			$score   = 'overall' === $intent ? $summary['headline']
				: ( 'quiet' === $intent ? $summary['noise_mean']
				: ( isset( $summary['scores'][ $intent ] ) ? $summary['scores'][ $intent ] : null ) );
			if ( null === $score || $summary['visits'] < ( isset( $filters['min_visits'] ) ? absint( $filters['min_visits'] ) : 1 ) ) { continue; }
			$settings = self::settings();
			if ( empty( $settings['scoring']['include_single_visit_venues'] ) && $summary['visits'] < 2 && empty( $filters['min_visits'] ) ) { continue; }
			if ( ! empty( $filters['facts'] ) && is_array( $filters['facts'] ) ) {
				$latest = self::latest_facts( (int) $venue['id'] );
				$pass   = true;
				foreach ( $filters['facts'] as $code => $value ) {
					if ( ! isset( $latest[ $code ] ) || (string) $latest[ $code ]['fact_value'] !== (string) $value ) { $pass = false; }
				}
				if ( ! $pass ) { continue; }
			}
			$rows[] = array( 'venue' => $venue, 'summary' => $summary, 'ranking_score' => $score, 'intent' => $intent );
		}
		usort( $rows, function ( $a, $b ) use ( $intent ) {
			$by_score = 'quiet' === $intent ? $a['ranking_score'] <=> $b['ranking_score'] : $b['ranking_score'] <=> $a['ranking_score'];
			return $by_score ? $by_score : strcmp( $a['venue']['name'], $b['venue']['name'] );
		} );
		return ! empty( $filters['limit'] ) ? array_slice( $rows, 0, absint( $filters['limit'] ) ) : $rows;
	}
	// --- Practical observations ---
	/**
	 * Latest published fact per code, keyed by code. Unknown and
	 * did-not-check rows are not evidence and never supersede a real
	 * observation; a missing code means "not recorded yet".
	 */
	public static function latest_facts( $venue_id ) {
		$latest = array();
		foreach ( self::facts_history( $venue_id ) as $row ) {
			if ( 'unknown' === $row['fact_value'] || 'did_not_check' === $row['observation_basis'] ) { continue; }
			if ( ! isset( $latest[ $row['fact_code'] ] ) ) { $latest[ $row['fact_code'] ] = $row; }
		}
		return $latest;
	}
	/** Observation history, newest first, published only by default. */
	public static function facts_history( $venue_id, $fact_code = '', $published_only = true ) {
		global $wpdb;
		$table  = self::table( 'practical_observations' );
		$where  = array( 'venue_id = %d' ); $params = array( absint( $venue_id ) );
		if ( $fact_code ) { $where[] = 'fact_code = %s'; $params[] = sanitize_key( $fact_code ); }
		if ( $published_only ) { $where[] = "status = 'published'"; }
		$sql  = "SELECT * FROM $table WHERE " . implode( ' AND ', $where ) . ' ORDER BY observed_on DESC, id DESC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
		return $rows ? $rows : array();
	}
	/**
	 * Save dated observations. $observations is code => value, or a
	 * list of {fact_code, fact_value, value_detail, note,
	 * observation_basis}. Context: visit_id, person_review_id,
	 * observed_on, observed_time, observer_user_id, status (pending
	 * default), observation_basis (observed|used|did_not_check).
	 * Unknown codes and values outside fact_definitions() are dropped, not coerced.
	 */
	public static function save_observations( $venue_id, $observations, $context = array() ) {
		global $wpdb;
		$defs   = self::fact_definitions();
		$status = isset( $context['status'] ) && in_array( $context['status'], self::FACT_STATUSES, true ) ? $context['status'] : 'pending';
		$ids    = array();
		foreach ( (array) $observations as $key => $item ) {
			if ( ! is_array( $item ) ) { $item = array( 'fact_code' => $key, 'fact_value' => $item ); }
			$code  = isset( $item['fact_code'] ) ? sanitize_key( $item['fact_code'] ) : sanitize_key( (string) $key );
			$value = isset( $item['fact_value'] ) ? (string) $item['fact_value'] : 'unknown';
			if ( ! isset( $defs[ $code ] ) || ! isset( $defs[ $code ]['values'][ $value ] ) ) { continue; }
			$basis = isset( $item['observation_basis'] ) ? $item['observation_basis'] : ( isset( $context['observation_basis'] ) ? $context['observation_basis'] : 'observed' );
			$row   = array(
				'venue_id'          => absint( $venue_id ), 'visit_id'          => ! empty( $context['visit_id'] ) ? absint( $context['visit_id'] ) : null,
				'person_review_id'  => ! empty( $context['person_review_id'] ) ? absint( $context['person_review_id'] ) : null, 'fact_code'         => $code,
				'fact_value'        => $value, 'value_detail'      => isset( $item['value_detail'] ) ? sanitize_text_field( $item['value_detail'] ) : '',
				'note'              => isset( $item['note'] ) ? sanitize_textarea_field( $item['note'] ) : null,
				'observed_on'       => self::valid_date( isset( $item['observed_on'] ) ? $item['observed_on'] : ( isset( $context['observed_on'] ) ? $context['observed_on'] : '' ) ),
				'observed_time'     => isset( $context['observed_time'] ) && preg_match( '/^\d{2}:\d{2}(:\d{2})?$/', $context['observed_time'] ) ? $context['observed_time'] : null,
				'observer_user_id'  => ! empty( $context['observer_user_id'] ) ? absint( $context['observer_user_id'] ) : get_current_user_id(),
				'observation_basis' => in_array( $basis, array( 'observed', 'used', 'did_not_check' ), true ) ? $basis : 'observed',
				'status'            => $status, 'created_at'        => self::now(), 'updated_at'        => self::now(),
			);
			$id = self::write( self::table( 'practical_observations' ), $row );
			if ( ! $id ) { continue; }
			$ids[] = $id;
			if ( 'published' === $status && 'unknown' !== $value ) {
				$table = self::table( 'practical_observations' );
				$wpdb->query( $wpdb->prepare( "UPDATE $table SET superseded_by_id = %d WHERE venue_id = %d AND fact_code = %s AND status = 'published' AND id <> %d AND superseded_by_id IS NULL AND (observed_on IS NULL OR observed_on <= %s)", $id, absint( $venue_id ), $code, $id, $row['observed_on'] ? $row['observed_on'] : '9999-12-31' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			}
		}
		return $ids;
	}
	// --- Controlled tags ---
	/**
	 * Find or create a tag by slug. Tags are controlled vocabulary
	 * with IDs, never regex over prose. Args: label, tag_group,
	 * polarity (positive|neutral|negative), status, sort_order.
	 */
	public static function ensure_tag( $slug, $args = array() ) {
		global $wpdb;
		$slug = sanitize_title( (string) $slug );
		if ( ! $slug ) { return null; }
		$table = self::table( 'tags' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE slug = %s", $slug ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		if ( $row ) { return $row; }
		$id = self::write( $table, array(
			'slug'       => $slug, 'label'      => isset( $args['label'] ) ? sanitize_text_field( $args['label'] ) : ucwords( str_replace( '-', ' ', $slug ) ),
			'tag_group'  => isset( $args['tag_group'] ) ? sanitize_key( $args['tag_group'] ) : '',
			'polarity'   => isset( $args['polarity'] ) && in_array( $args['polarity'], array( 'positive', 'neutral', 'negative' ), true ) ? $args['polarity'] : '',
			'status'     => isset( $args['status'] ) && in_array( $args['status'], array( 'active', 'retired' ), true ) ? $args['status'] : 'active',
			'sort_order' => isset( $args['sort_order'] ) ? (int) $args['sort_order'] : 0, 'created_at' => self::now(), 'updated_at' => self::now(),
		) );
		return $id ? self::row_by_id( 'tags', $id ) : null;
	}
	/** Active tags, optionally one group, in display order. */
	public static function tags( $tag_group = '' ) {
		global $wpdb;
		$table = self::table( 'tags' );
		$sql   = "SELECT * FROM $table WHERE status = 'active'";
		$rows  = $tag_group
			? $wpdb->get_results( $wpdb->prepare( $sql . ' AND tag_group = %s ORDER BY sort_order ASC, label ASC', sanitize_key( $tag_group ) ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
			: $wpdb->get_results( $sql . ' ORDER BY tag_group ASC, sort_order ASC, label ASC', ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- no user input.
		return $rows ? $rows : array();
	}
	/**
	 * Link tags (IDs or slugs) to an entity. Slugs must already exist
	 * unless $create is true, so a form cannot invent vocabulary.
	 */
	public static function link_tags( $entity_type, $entity_id, $tags, $args = array() ) {
		global $wpdb;
		$entity_type = self::entity( $entity_type );
		if ( ! empty( $args['replace'] ) ) {
			$wpdb->delete( self::table( 'tag_links' ), array( 'entity_type' => $entity_type, 'entity_id' => absint( $entity_id ) ), array( '%s', '%d' ) );
		}
		foreach ( (array) $tags as $tag ) {
			$row = is_numeric( $tag ) ? self::row_by_id( 'tags', (int) $tag )
				: ( ! empty( $args['create'] ) ? self::ensure_tag( $tag ) : $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table( 'tags' ) . ' WHERE slug = %s', sanitize_title( (string) $tag ) ), ARRAY_A ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
			if ( ! $row ) { continue; }
			$links  = self::table( 'tag_links' );
			$exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $links WHERE tag_id = %d AND entity_type = %s AND entity_id = %d", (int) $row['id'], $entity_type, absint( $entity_id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			if ( ! $exists ) {
				self::write( $links, array( 'tag_id' => (int) $row['id'], 'entity_type' => $entity_type, 'entity_id' => absint( $entity_id ), 'created_by' => ! empty( $args['user_id'] ) ? absint( $args['user_id'] ) : get_current_user_id(), 'created_at' => self::now() ) );
			}
		}
		return self::tags_for( $entity_type, $entity_id );
	}
	/** Tags linked to an entity, in display order. */
	public static function tags_for( $entity_type, $entity_id ) {
		global $wpdb;
		$tags  = self::table( 'tags' ); $links = self::table( 'tag_links' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT t.* FROM $tags t INNER JOIN $links l ON l.tag_id = t.id WHERE l.entity_type = %s AND l.entity_id = %d ORDER BY t.sort_order ASC, t.label ASC", self::entity( $entity_type ), absint( $entity_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
		return $rows ? $rows : array();
	}
	// --- Deterministic narrative ---
	/** Issue codes for a visit: published reviews once public, else drafts too. */
	private static function visit_issues( $visit ) {
		if ( 'legacy_joint' === $visit['visit_type'] ) { return self::legacy_input( (int) $visit['id'] )['issues']; }
		$issues = array( 'food' => array(), 'service' => array() );
		foreach ( self::child_rows( 'person_reviews', 'visit_id', (int) $visit['id'] ) as $one ) {
			if ( 'published' === $visit['status'] ? 'published' === $one['status'] : 'rejected' !== $one['status'] ) {
				$found = self::person_input( (int) $one['id'] )['issues'];
				$issues['food'] = array_merge( $issues['food'], $found['food'] ); $issues['service'] = array_merge( $issues['service'], $found['service'] );
			}
		}
		return $issues;
	}
	private static function date_label( $date ) {
		return $date ? date_i18n( get_option( 'date_format' ), strtotime( $date ) ) : __( 'an unrecorded date', 'breakfast-review-club' );
	}
	/** Practical line from dated facts only; unknown access is said. */
	private static function practical_sentence( $facts ) {
		$parts = array();
		if ( isset( $facts['step_free_entrance'] ) ) {
			$fact    = $facts['step_free_entrance'];
			$parts[] = 'yes' === $fact['fact_value']
				? sprintf( __( 'a step-free entrance was observed on %s', 'breakfast-review-club' ), self::date_label( $fact['observed_on'] ) )
				: ( 'no' === $fact['fact_value']
					? sprintf( __( 'no step-free entrance was observed on %s', 'breakfast-review-club' ), self::date_label( $fact['observed_on'] ) )
					: sprintf( __( 'entrance access was partial or varied on %s', 'breakfast-review-club' ), self::date_label( $fact['observed_on'] ) ) );
		} elseif ( isset( $facts['wheelchair_access_historic'] ) ) {
			$fact    = $facts['wheelchair_access_historic'];
			$parts[] = sprintf(
				/* translators: 1: yes or no, 2: date. */
				__( 'historic old-form wheelchair access was recorded as %1$s on %2$s, and detailed access has not been reconfirmed', 'breakfast-review-club' ),
				$fact['fact_value'], self::date_label( $fact['observed_on'] )
			);
		} else { $parts[] = __( 'access not recorded yet', 'breakfast-review-club' ); }
		$defs = self::fact_definitions();
		foreach ( array( 'parking', 'view', 'avocado_availability' ) as $code ) {
			if ( isset( $facts[ $code ] ) && isset( $defs[ $code ]['values'][ $facts[ $code ]['fact_value'] ] ) ) {
				$parts[] = strtolower( $defs[ $code ]['label'] ) . ': ' . strtolower( $defs[ $code ]['values'][ $facts[ $code ]['fact_value'] ] )
					. ( $facts[ $code ]['observed_on'] ? ' (' . self::date_label( $facts[ $code ]['observed_on'] ) . ')' : '' );
			}
		}
		return ucfirst( implode( '; ', $parts ) ) . '.';
	}
	private static function score_sentence( $scores ) {
		$labels = array( 'breakfast' => 'breakfast', 'full_english' => 'Full English', 'avocado_toast' => 'avocado on toast', 'coffee' => 'coffee', 'service' => 'service', 'comfort' => 'venue comfort', 'value' => 'value' );
		$known  = array();
		foreach ( $labels as $type => $label ) {
			if ( isset( $scores[ $type ] ) && null !== self::num( $scores[ $type ] ) ) { $known[ $type ] = (float) $scores[ $type ]; }
		}
		if ( ! $known ) { return ''; }
		$listed = array();
		foreach ( $known as $type => $value ) { $listed[] = $labels[ $type ] . ' ' . self::format_score( $value ); }
		$sentence = ucfirst( implode( ', ', $listed ) ) . '.';
		if ( count( $known ) > 2 ) {
			$best  = array_search( max( $known ), $known, true );
			$worst = array_search( min( $known ), $known, true );
			if ( $best !== $worst && max( $known ) - min( $known ) >= 1.5 ) {
				$sentence .= ' ' . sprintf(
					/* translators: 1: strongest element, 2: weakest element. */
					__( 'The strongest rated element was %1$s; the weakest was %2$s.', 'breakfast-review-club' ),
					$labels[ $best ], $labels[ $worst ]
				);
			}
		}
		return $sentence;
	}
	/**
	 * Deterministic generated text from structured data only, for a
	 * person_review, visit or venue. No fact, tag or superlative that
	 * is not in the data; unknown access is stated; noise is "at the
	 * time of this visit"; serious codes get neutral wording and need
	 * human editorial approval before any detail is published. The
	 * reviewer's own comment is never folded in.
	 */
	public static function generate_narrative( $entity_type, $entity_id ) {
		$entity_type = self::entity( $entity_type );
		$sentences   = array();
		if ( 'venue' === $entity_type ) {
			$venue = self::get_venue( absint( $entity_id ) );
			if ( ! $venue ) { return ''; }
			$summary = self::venue_summary( (int) $venue['id'] );
			if ( ! $summary['has_evidence'] ) {
				return sprintf( __( '%s has no published Breakfast Review Club visit yet. Access not recorded yet.', 'breakfast-review-club' ), $venue['name'] );
			}
			$sentences[] = null === $summary['headline']
				? sprintf( __( '%1$s has %2$d published visit(s), most recently %3$s, with drink and venue evidence but no breakfast headline yet.', 'breakfast-review-club' ), $venue['name'], $summary['visits'], self::date_label( $summary['last_visit'] ) )
				: sprintf( __( '%1$s scores %2$s (%3$s) across %4$d published visit(s) and %5$d review(s), most recently %6$s.', 'breakfast-review-club' ), $venue['name'], self::format_score( $summary['headline'] ), $summary['verdict'], $summary['visits'], $summary['reviews'], self::date_label( $summary['last_visit'] ) );
			if ( $summary['stale'] ) { $sentences[] = __( 'That evidence is old enough to need a revisit.', 'breakfast-review-club' ); }
			$sentences[] = self::score_sentence( $summary['scores'] );
			$sentences[] = self::practical_sentence( self::latest_facts( (int) $venue['id'] ) );
			return implode( ' ', array_filter( $sentences ) );
		}
		$review = 'person_review' === $entity_type ? self::get_review( $entity_id ) : null;
		$visit  = $review ? self::get_visit( (int) $review['visit_id'] ) : self::get_visit( $entity_id );
		if ( ! $visit || ( 'person_review' === $entity_type && ! $review ) ) { return ''; }
		$venue    = self::get_venue( (int) $visit['venue_id'] );
		$name     = $venue ? $venue['name'] : __( 'This venue', 'breakfast-review-club' );
		$scores   = self::scores( $entity_type, $entity_id );
		$headline = isset( $scores['headline'] ) ? $scores['headline'] : self::num( $review ? $review['headline_score'] : $visit['headline_score'] );
		$who      = $review ? self::display_name( (int) $review['reviewer_user_id'] )
			: ( 'legacy_joint' === $visit['visit_type'] ? __( 'The BRC team', 'breakfast-review-club' ) : __( 'The reviewers', 'breakfast-review-club' ) );
		$sentences[] = null === $headline
			? sprintf( __( '%1$s visited %2$s on %3$s. No breakfast headline applies to this visit.', 'breakfast-review-club' ), $who, $name, self::date_label( $visit['visit_date'] ) )
			: sprintf( __( '%1$s visited %2$s on %3$s and scored it %4$s: %5$s.', 'breakfast-review-club' ), $who, $name, self::date_label( $visit['visit_date'] ), self::format_score( $headline ), self::verdict_for( $headline ) );
		$sentences[] = self::score_sentence( $scores );
		$tags        = self::tags_for( $entity_type, $entity_id );
		if ( $tags ) { $sentences[] = sprintf( __( 'Recorded tags: %s.', 'breakfast-review-club' ), implode( ', ', wp_list_pluck( $tags, 'label' ) ) ); }
		// This visit's own observations (a draft narrative may precede
		// moderation), falling back to the venue's published facts.
		$facts = array();
		foreach ( self::child_rows( 'practical_observations', 'visit_id', (int) $visit['id'] ) as $row ) {
			if ( 'rejected' !== $row['status'] && 'unknown' !== $row['fact_value'] && 'did_not_check' !== $row['observation_basis'] ) { $facts[ $row['fact_code'] ] = $row; }
		}
		if ( isset( $facts['noise'] ) ) {
			$words = array( '1' => 'quiet', '2' => 'fairly quiet', '3' => 'moderately noisy', '4' => 'noisy', '5' => 'very noisy' );
			if ( isset( $words[ $facts['noise']['fact_value'] ] ) ) {
				$sentences[] = sprintf( __( 'It was %s at the time of this visit.', 'breakfast-review-club' ), $words[ $facts['noise']['fact_value'] ] );
			}
		}
		$issues = $review ? self::person_input( (int) $review['id'] )['issues'] : self::visit_issues( $visit );
		if ( self::has_serious_issues( $issues ) ) { $sentences[] = __( 'Serious food or service issues were recorded on this visit.', 'breakfast-review-club' ); }
		$sentences[] = self::practical_sentence( $facts + self::latest_facts( (int) $visit['venue_id'] ) );
		return implode( ' ', array_filter( $sentences ) );
	}
	/** Stored narrative row, or null. */
	public static function get_narrative( $entity_type, $entity_id ) {
		global $wpdb;
		$table = self::table( 'narratives' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE entity_type = %s AND entity_id = %d", self::entity( $entity_type ), absint( $entity_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $row ? $row : null;
	}
	/**
	 * Store a narrative. Generated draft, human published text and
	 * editor stay separate, and editing prose never changes a score.
	 * Args: generated_text (generated here when omitted and none is
	 * stored), regenerate (bool), published_text, editor_user_id,
	 * status (draft|published). Published text is only touched when
	 * the key is supplied.
	 */
	public static function save_narrative( $entity_type, $entity_id, $args = array() ) {
		$entity_type = self::entity( $entity_type );
		$existing    = self::get_narrative( $entity_type, $entity_id );
		$row         = array( 'updated_at' => self::now() );
		if ( isset( $args['generated_text'] ) || ! empty( $args['regenerate'] ) || ! $existing ) {
			$row['generated_text'] = isset( $args['generated_text'] ) ? sanitize_textarea_field( $args['generated_text'] ) : self::generate_narrative( $entity_type, $entity_id );
			$row['generated_at']   = self::now();
		}
		if ( array_key_exists( 'published_text', $args ) ) {
			$row['published_text'] = null === $args['published_text'] ? null : sanitize_textarea_field( $args['published_text'] );
			$row['editor_user_id'] = ! empty( $args['editor_user_id'] ) ? absint( $args['editor_user_id'] ) : get_current_user_id();
			$row['edited_at']      = self::now();
		}
		if ( isset( $args['status'] ) && in_array( $args['status'], array( 'draft', 'published' ), true ) ) { $row['status'] = $args['status']; }
		if ( $existing ) {
			self::write( self::table( 'narratives' ), $row, array( 'id' => (int) $existing['id'] ) );
		} else {
			self::write( self::table( 'narratives' ), $row + array( 'entity_type' => $entity_type, 'entity_id' => absint( $entity_id ), 'created_at' => self::now() ) );
		}
		return self::get_narrative( $entity_type, $entity_id );
	}
	// --- Moderation transitions ---
	/**
	 * Validated status change with an audit row (from/to only, never
	 * note text). Entities: person_review and visit (draft, pending,
	 * published, rejected, private), venue, photo (pending, published,
	 * rejected), practical_observation, correction. Publishing a
	 * review or legacy visit should go through publish_review() /
	 * publish_visit(), which apply the serious-code rule; this method delegates.
	 */
	public static function set_status( $entity_type, $entity_id, $status, $user_id = 0, $note = '' ) {
		$map = array(
			'person_review'         => array( 'person_reviews', 'status', self::REVIEW_STATUSES ),
			'visit'                 => array( 'visits', 'status', self::REVIEW_STATUSES ),
			'venue'                 => array( 'venues', 'status', self::VENUE_STATUSES ),
			'photo'                 => array( 'photos', 'moderation_status', self::FACT_STATUSES ),
			'practical_observation' => array( 'practical_observations', 'status', self::FACT_STATUSES ),
			'correction'            => array( 'corrections', 'status', array( 'pending', 'reviewed', 'actioned', 'rejected' ) ),
		);
		$entity_type = self::entity( $entity_type );
		if ( ! isset( $map[ $entity_type ] ) || ! in_array( $status, $map[ $entity_type ][2], true ) ) {
			return new WP_Error( 'brc_bad_status', __( 'That status does not apply to this record.', 'breakfast-review-club' ) );
		}
		if ( 'published' === $status && in_array( $entity_type, array( 'person_review', 'visit' ), true ) ) {
			return 'visit' === $entity_type ? self::publish_visit( $entity_id, $user_id ) : self::publish_review( $entity_id, $user_id );
		}
		list( $table, $column ) = $map[ $entity_type ];
		if ( ! self::table_exists( $table ) ) { return new WP_Error( 'brc_table_missing', __( 'That table has not been migrated yet.', 'breakfast-review-club' ) ); }
		$row = self::row_by_id( $table, $entity_id );
		if ( ! $row ) { return new WP_Error( 'brc_missing', __( 'Record not found.', 'breakfast-review-club' ) ); }
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		$update  = array( $column => $status, 'updated_at' => self::now() );
		if ( 'person_review' === $entity_type ) {
			$update += array( 'moderated_by' => $user_id, 'moderated_at' => self::now() );
			if ( '' !== $note ) { $update['moderation_note'] = sanitize_textarea_field( $note ); }
			if ( 'pending' === $status && empty( $row['submitted_at'] ) ) { $update['submitted_at'] = self::now(); }
		}
		if ( 'correction' === $entity_type && 'pending' !== $status ) { $update += array( 'handled_by' => $user_id, 'handled_at' => self::now() ); }
		self::write( self::table( $table ), $update, array( 'id' => absint( $entity_id ) ) );
		BRC_DB::audit( 'status_changed', $entity_type, $entity_id, array( 'from' => $row[ $column ], 'to' => $status ) );
		if ( 'person_review' === $entity_type ) { self::sync_visit( (int) $row['visit_id'] ); }
		return true;
	}
	/**
	 * A standard visit is published exactly while at least one person
	 * review is published, and its stored scores follow. Legacy visits
	 * keep their own editorial state.
	 */
	public static function sync_visit( $visit_id ) {
		$visit = self::get_visit( $visit_id );
		if ( ! $visit ) { return null; }
		if ( 'legacy_joint' !== $visit['visit_type'] ) {
			$published = array_filter( self::child_rows( 'person_reviews', 'visit_id', $visit_id ), function ( $r ) { return 'published' === $r['status']; } );
			$status    = $published ? 'published' : ( 'published' === $visit['status'] ? 'pending' : $visit['status'] );
			self::write( self::table( 'visits' ), array(
				'status'       => $status, 'published_at' => $published ? ( $visit['published_at'] ? $visit['published_at'] : self::now() ) : null,
				'updated_at'   => self::now(),
			), array( 'id' => absint( $visit_id ) ) );
			$visit['status'] = $status;
		}
		if ( class_exists( 'BRC_Scoring' ) ) { self::recalculate_visit( $visit_id ); }
		return $visit['status'];
	}
	private static function publish_facts( $column, $id ) {
		global $wpdb;
		$table = self::table( 'practical_observations' );
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET status = 'published', updated_at = %s WHERE " . sanitize_key( $column ) . " = %d AND status = 'pending'", self::now(), absint( $id ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column from code.
	}
	/**
	 * Publish a person review: recalculate, publish its pending
	 * practical observations with it (photos stay separately
	 * moderated), then sync the visit. The caller checks capabilities
	 * and nonces; as a backstop, serious issue codes still refuse to
	 * publish without brc_moderate_reviews.
	 */
	public static function publish_review( $review_id, $user_id = 0 ) {
		$review  = self::get_review( $review_id );
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! $review ) { return new WP_Error( 'brc_missing', __( 'Review not found.', 'breakfast-review-club' ) ); }
		if ( self::has_serious_issues( self::person_input( $review_id )['issues'] ) && ! user_can( $user_id, 'brc_moderate_reviews' ) ) {
			return new WP_Error( 'brc_serious_needs_moderator', __( 'Serious issue codes need a moderator before publication.', 'breakfast-review-club' ) );
		}
		$result = self::recalculate_review( $review_id );
		if ( is_wp_error( $result ) ) { return $result; }
		self::write( self::table( 'person_reviews' ), array(
			'status' => 'published', 'published_at' => $review['published_at'] ? $review['published_at'] : self::now(),
			'moderated_by' => $user_id, 'moderated_at' => self::now(), 'updated_at' => self::now(),
		), array( 'id' => absint( $review_id ) ) );
		self::publish_facts( 'person_review_id', $review_id );
		BRC_DB::audit( 'review_published', 'person_review', $review_id, array( 'from' => $review['status'] ) );
		self::sync_visit( (int) $review['visit_id'] );
		return true;
	}
	/**
	 * Publish a visit. Legacy: the joint visit itself, after the same
	 * serious-code check, with its pending facts. Standard: a visit
	 * cannot be published empty, so this only syncs it to its reviews
	 * and errors when none is published.
	 */
	public static function publish_visit( $visit_id, $user_id = 0 ) {
		$visit   = self::get_visit( $visit_id );
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! $visit ) { return new WP_Error( 'brc_missing', __( 'Visit not found.', 'breakfast-review-club' ) ); }
		if ( 'legacy_joint' !== $visit['visit_type'] ) {
			return 'published' === self::sync_visit( $visit_id ) ? true
				: new WP_Error( 'brc_visit_empty', __( 'Publish a person review first; an empty visit cannot be published.', 'breakfast-review-club' ) );
		}
		if ( self::has_serious_issues( self::legacy_input( $visit_id )['issues'] ) && ! user_can( $user_id, 'brc_moderate_reviews' ) ) {
			return new WP_Error( 'brc_serious_needs_moderator', __( 'Serious issue codes need a moderator before publication.', 'breakfast-review-club' ) );
		}
		$result = self::recalculate_visit( $visit_id );
		if ( is_wp_error( $result ) ) { return $result; }
		self::write( self::table( 'visits' ), array(
			'status' => 'published', 'published_at' => $visit['published_at'] ? $visit['published_at'] : self::now(), 'updated_at' => self::now(),
		), array( 'id' => absint( $visit_id ) ) );
		self::publish_facts( 'visit_id', $visit_id );
		BRC_DB::audit( 'visit_published', 'visit', $visit_id, array( 'from' => $visit['status'], 'visit_type' => 'legacy_joint' ) );
		return true;
	}
	// --- URLs, corrections, social drafts, share card ---
	/**
	 * Shortcode routing is query arguments on a base page, so the club
	 * can move pages without rewrite rules: brc_venue (slug),
	 * brc_review, brc_visit, brc_reviewer (user ID). With no base, the
	 * current page is used inside the loop, else the home page.
	 */
	private static function base_url( $base ) {
		$url = $base ? $base : ( get_the_ID() ? get_permalink() : home_url( '/' ) );
		return remove_query_arg( array( 'brc_venue', 'brc_review', 'brc_visit', 'brc_reviewer' ), $url ? $url : home_url( '/' ) );
	}
	/** Venue URL from a row, ID or slug. */
	public static function venue_url( $venue, $base = '' ) {
		$row  = is_array( $venue ) ? $venue : self::get_venue( $venue );
		$slug = $row && ! empty( $row['slug'] ) ? $row['slug'] : sanitize_title( (string) $venue );
		return add_query_arg( 'brc_venue', $slug, self::base_url( $base ) );
	}
	/** Person review URL. */
	public static function review_url( $review_id, $base = '' ) {
		return add_query_arg( 'brc_review', absint( $review_id ), self::base_url( $base ) );
	}
	/** Visit URL (the route for a legacy joint visit). */
	public static function visit_url( $visit_id, $base = '' ) {
		return add_query_arg( 'brc_visit', absint( $visit_id ), self::base_url( $base ) );
	}
	/** Reviewer URL. */
	public static function reviewer_url( $user_id, $base = '' ) {
		return add_query_arg( 'brc_reviewer', absint( $user_id ), self::base_url( $base ) );
	}
	/**
	 * Correction or right-of-reply request in brc_corrections (see the
	 * file header), pending for a human. Keys: venue_id, entity_type,
	 * entity_id, correction_type, contact_name, contact_email,
	 * message. Nothing here changes a score or a fact by itself, and
	 * the audit row carries no email or message text. The caller owns
	 * nonce, spam and rate-limit checks.
	 */
	public static function create_correction( $data ) {
		if ( ! self::table_exists( 'corrections' ) ) {
			return new WP_Error( 'brc_table_missing', __( 'Corrections have not been migrated yet.', 'breakfast-review-club' ) );
		}
		$email   = isset( $data['contact_email'] ) ? sanitize_email( $data['contact_email'] ) : '';
		$message = isset( $data['message'] ) ? sanitize_textarea_field( $data['message'] ) : '';
		if ( ! is_email( $email ) || '' === $message ) {
			return new WP_Error( 'brc_correction_incomplete', __( 'A contact email and a message are needed.', 'breakfast-review-club' ) );
		}
		$id = self::write( self::table( 'corrections' ), array(
			'venue_id'        => isset( $data['venue_id'] ) ? absint( $data['venue_id'] ) : 0,
			'entity_type'     => isset( $data['entity_type'] ) ? self::entity( $data['entity_type'] ) : 'venue',
			'entity_id'       => isset( $data['entity_id'] ) ? absint( $data['entity_id'] ) : 0,
			'correction_type' => isset( $data['correction_type'] ) ? sanitize_key( $data['correction_type'] ) : 'correction',
			'contact_name'    => isset( $data['contact_name'] ) ? sanitize_text_field( $data['contact_name'] ) : '', 'contact_email'   => $email,
			'message'         => $message, 'status'          => 'pending', 'created_at'      => self::now(), 'updated_at'      => self::now(),
		) );
		if ( ! $id ) { return new WP_Error( 'brc_correction_save', __( 'The request could not be saved.', 'breakfast-review-club' ) ); }
		BRC_DB::audit( 'correction_received', 'correction', $id, array( 'venue_id' => isset( $data['venue_id'] ) ? absint( $data['venue_id'] ) : 0 ) );
		return $id;
	}
	/** Corrections, newest first, optionally one status. Admin only. */
	public static function corrections( $status = '' ) {
		global $wpdb;
		if ( ! self::table_exists( 'corrections' ) ) { return array(); }
		$table = self::table( 'corrections' );
		$rows  = $status
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status = %s ORDER BY id DESC", sanitize_key( $status ) ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			: $wpdb->get_results( "SELECT * FROM $table ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $rows ? $rows : array();
	}
	/**
	 * Social draft from a published person review or visit, in
	 * brc_social_drafts (see the file header). Always created
	 * pending_approval, never approved and never posted here; serious
	 * codes and low scores are flagged so a human decides whether it
	 * should be shared at all. Text is the deterministic narrative
	 * plus the link, so no unpublished comment can leak into it.
	 */
	public static function create_social_draft( $entity_type, $entity_id, $args = array() ) {
		if ( ! self::table_exists( 'social_drafts' ) ) {
			return new WP_Error( 'brc_table_missing', __( 'Social drafts have not been migrated yet.', 'breakfast-review-club' ) );
		}
		$entity_type = self::entity( $entity_type );
		$review      = 'person_review' === $entity_type ? self::get_review( $entity_id ) : null;
		$visit       = $review ? self::get_visit( (int) $review['visit_id'] ) : ( 'visit' === $entity_type ? self::get_visit( $entity_id ) : null );
		if ( ! $visit || ( $review && 'published' !== $review['status'] ) || ( ! $review && 'published' !== $visit['status'] ) ) {
			return new WP_Error( 'brc_social_unpublished', __( 'Only a published review or visit can become a social draft.', 'breakfast-review-club' ) );
		}
		$headline = self::num( $review ? $review['headline_score'] : $visit['headline_score'] );
		$issues   = $review ? self::person_input( $entity_id )['issues'] : self::visit_issues( $visit );
		$flags    = array();
		if ( self::has_serious_issues( $issues ) ) { $flags[] = 'serious_issues'; }
		if ( null !== $headline && $headline < 6 ) { $flags[] = 'low_score'; }
		if ( null === $headline ) { $flags[] = 'no_headline'; }
		$base = isset( $args['base'] ) ? $args['base'] : '';
		$id   = self::write( self::table( 'social_drafts' ), array(
			'entity_type' => $entity_type, 'entity_id'   => absint( $entity_id ), 'venue_id'    => (int) $visit['venue_id'],
			'channel'     => isset( $args['channel'] ) ? sanitize_key( $args['channel'] ) : '',
			'draft_text'  => self::generate_narrative( $entity_type, $entity_id ) . "\n" . ( $review ? self::review_url( $entity_id, $base ) : self::visit_url( $entity_id, $base ) ),
			'flags'       => self::encode( $flags ), 'status'      => 'pending_approval',
			'created_by'  => ! empty( $args['user_id'] ) ? absint( $args['user_id'] ) : get_current_user_id(), 'created_at'  => self::now(),
			'updated_at'  => self::now(),
		) );
		if ( ! $id ) { return new WP_Error( 'brc_social_save', __( 'The draft could not be saved.', 'breakfast-review-club' ) ); }
		BRC_DB::audit( 'social_draft_created', $entity_type, $entity_id, array( 'draft_id' => $id, 'flags' => $flags ) );
		return $id;
	}
	/** Social drafts, newest first, optionally one status. */
	public static function social_drafts( $status = '' ) {
		global $wpdb;
		if ( ! self::table_exists( 'social_drafts' ) ) { return array(); }
		$table = self::table( 'social_drafts' );
		$rows  = $status
			? $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status = %s ORDER BY id DESC", sanitize_key( $status ) ), ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			: $wpdb->get_results( "SELECT * FROM $table ORDER BY id DESC", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		foreach ( (array) $rows as $i => $row ) { $rows[ $i ]['flags'] = self::decode( $row['flags'] ); }
		return $rows ? $rows : array();
	}
	/**
	 * Approve, reject or mark a social draft posted. Approval is a
	 * separate human act from publishing the review and needs
	 * brc_moderate_reviews; nothing is posted by this plugin layer.
	 */
	public static function set_social_status( $draft_id, $status, $user_id = 0 ) {
		$user_id = $user_id ? absint( $user_id ) : get_current_user_id();
		if ( ! self::table_exists( 'social_drafts' ) || ! in_array( $status, array( 'pending_approval', 'approved', 'rejected', 'posted' ), true ) ) {
			return new WP_Error( 'brc_bad_status', __( 'That social draft status is not available.', 'breakfast-review-club' ) );
		}
		if ( in_array( $status, array( 'approved', 'posted' ), true ) && ! user_can( $user_id, 'brc_moderate_reviews' ) ) {
			return new WP_Error( 'brc_social_needs_moderator', __( 'A moderator must approve a social draft.', 'breakfast-review-club' ) );
		}
		$row = self::row_by_id( 'social_drafts', $draft_id );
		if ( ! $row || ( 'posted' === $status && 'approved' !== $row['status'] ) ) {
			return new WP_Error( 'brc_social_state', __( 'Draft not found, or not approved yet.', 'breakfast-review-club' ) );
		}
		$update = array( 'status' => $status, 'updated_at' => self::now() );
		if ( 'approved' === $status ) { $update += array( 'approved_by' => $user_id, 'approved_at' => self::now() ); }
		self::write( self::table( 'social_drafts' ), $update, array( 'id' => absint( $draft_id ) ) );
		BRC_DB::audit( 'social_draft_status', 'social_draft', $draft_id, array( 'from' => $row['status'], 'to' => $status ) );
		return true;
	}
	/**
	 * Self-contained 1200x630 SVG share card for a venue: no external
	 * assets, fonts or images, every value escaped, score always
	 * beside visits and last visit, and no score invented where there
	 * is no published breakfast headline.
	 */
	public static function share_card_svg( $venue_id, $args = array() ) {
		$venue = self::get_venue( absint( $venue_id ) );
		if ( ! $venue ) { return ''; }
		$summary = self::venue_summary( (int) $venue['id'] );
		$esc     = function ( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); };
		$club    = ! empty( $args['club_name'] ) ? $args['club_name'] : __( 'Breakfast Review Club', 'breakfast-review-club' );
		$lines   = array_slice( explode( "\n", wordwrap( $venue['name'], 24, "\n", true ) ), 0, 2 );
		$score   = null === $summary['headline'] ? __( 'No breakfast score yet', 'breakfast-review-club' )
			: self::format_score( $summary['headline'] ) . ' / 10 - ' . $summary['verdict'];
		$evidence = $summary['has_evidence']
			? sprintf( __( '%1$d published visit(s), %2$d review(s), most recently %3$s', 'breakfast-review-club' ), $summary['visits'], $summary['reviews'], self::date_label( $summary['last_visit'] ) )
			: __( 'No published visit yet', 'breakfast-review-club' );
		$place   = trim( $venue['town'] . ( $venue['town'] && $venue['county'] ? ', ' : '' ) . $venue['county'] );
		$svg     = '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="630" viewBox="0 0 1200 630" role="img" aria-label="' . $esc( $venue['name'] . ' - ' . $score ) . '">';
		$svg    .= '<rect width="1200" height="630" fill="#fff7ea"/><circle cx="600" cy="660" r="330" fill="#f4a825"/><circle cx="600" cy="660" r="230" fill="#e86a17"/>';
		$svg    .= '<text x="80" y="100" font-family="Georgia,serif" font-size="34" fill="#5b3413">' . $esc( $club ) . '</text>';
		$y       = 210;
		foreach ( $lines as $line ) {
			$svg .= '<text x="80" y="' . $y . '" font-family="Georgia,serif" font-size="72" font-weight="bold" fill="#2b1a08">' . $esc( $line ) . '</text>';
			$y   += 84;
		}
		if ( $place ) {
			$svg .= '<text x="80" y="' . $y . '" font-family="Verdana,sans-serif" font-size="32" fill="#5b3413">' . $esc( $place ) . '</text>';
			$y   += 60;
		}
		$svg .= '<text x="80" y="' . max( $y, 470 ) . '" font-family="Verdana,sans-serif" font-size="44" font-weight="bold" fill="#2b1a08">' . $esc( $score ) . '</text>';
		$svg .= '<text x="80" y="545" font-family="Verdana,sans-serif" font-size="28" fill="#5b3413">' . $esc( $evidence ) . '</text></svg>';
		return $svg;
	}
}
