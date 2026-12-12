<?php
/**
 * Breakfast Review Club frontend: public shortcodes, the logged-in
 * one-review-per-person form, photo/menu uploads, the map, corrections
 * and social basics (0.4.0-0.10.0 public surfaces).
 *
 * Routing convention (no rewrite rules, pages can move): query
 * arguments on the page holding a shortcode.
 *   brc_venue=<slug>  brc_review=<person review ID>
 *   brc_visit=<visit ID>  brc_reviewer=<user ID>
 *   brc_correct=1 (correction form)  brc_edit=<own review ID>
 *   brc_form=1 (new review form, on a My Reviews page)
 * The list shortcodes ([brc_venues], [brc_map], [brc_rankings],
 * [brc_latest]) render the detail view when one of those arguments is
 * present, so a single page can hold a whole directory. Put only one
 * list shortcode on such a page, or the detail would print twice.
 * Every shortcode accepts base="https://..." to point its links at a
 * different page from the one it sits on.
 *
 * Publication rules baked in here:
 *  - Public output reads published evidence only. A venue must be
 *    active or closed (closed keeps its history, clearly marked, and
 *    leaves rankings and the map); a review, visit, fact and photo
 *    must each be published, and a fact or photo whose source review
 *    or visit has left publication is hidden with it. Draft, pending,
 *    rejected and private records never leak, and the private
 *    reviewer table is never read.
 *  - Unknown is shown as "Not recorded yet", never as no or zero, and
 *    a chosen filter excludes unknowns rather than passing them by
 *    silence.
 *  - Scores sit beside dated practical facts, visit/review counts and
 *    the last-visit date. Accessibility carries zero headline points.
 *  - No review structured data is emitted. Self-serving review schema
 *    for a club's own reviews is against search-engine policy and
 *    would claim more certainty than dated visits support; Open Graph
 *    basics only.
 *
 * Form conventions: one POST to admin-post.php
 * (action=brc_save_review), fields under brc[...], scores 0-10 with
 * blank meaning unknown/not applicable, stored exactly in the shapes
 * BRC_Data::person_input() and BRC_Scoring expect. Draft, preview
 * (saves a draft, then shows the full working) and submit (pending
 * moderation). Editing a published review takes it out of public view
 * at once; submitting the edit returns it to pending.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BRC_Frontend {

	/** Base URL for links in the shortcode currently rendering. */
	private static $base = '';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register_assets' ) );
		$shortcodes = array(
			'brc_venues'          => 'sc_venues',
			'brc_map'             => 'sc_map',
			'brc_rankings'        => 'sc_rankings',
			'brc_venue'           => 'sc_venue',
			'brc_review'          => 'sc_review',
			'brc_reviewer'        => 'sc_reviewer',
			'brc_review_form'     => 'sc_review_form',
			'brc_my_reviews'      => 'sc_my_reviews',
			'brc_method'          => 'sc_method',
			'brc_stat'            => 'sc_stat',
			'brc_correction_form' => 'sc_correction_form',
			'brc_latest'          => 'sc_latest',
		);
		foreach ( $shortcodes as $tag => $method ) {
			add_shortcode( $tag, array( __CLASS__, $method ) );
		}
		add_action( 'admin_post_brc_save_review', array( __CLASS__, 'handle_save_review' ) );
		add_action( 'admin_post_brc_correction', array( __CLASS__, 'handle_correction' ) );
		add_action( 'admin_post_nopriv_brc_correction', array( __CLASS__, 'handle_correction' ) );
		add_action( 'wp_head', array( __CLASS__, 'open_graph' ), 5 );
	}

	// ------------------------------------------------------------------
	// Assets. Registered once, enqueued only by a shortcode that needs
	// them, versioned by file modification time.
	// ------------------------------------------------------------------

	public static function register_assets() {
		$css = BRC_PLUGIN_DIR . 'assets/brc.css';
		$js  = BRC_PLUGIN_DIR . 'assets/brc-map.js';
		wp_register_style(
			'brc',
			plugins_url( 'assets/brc.css', BRC_PLUGIN_FILE ),
			array(),
			file_exists( $css ) ? (string) filemtime( $css ) : BRC_VERSION
		);
		wp_register_script(
			'brc-map',
			plugins_url( 'assets/brc-map.js', BRC_PLUGIN_FILE ),
			array( 'brc-leaflet' ),
			file_exists( $js ) ? (string) filemtime( $js ) : BRC_VERSION,
			true
		);
		// Leaflet from its CDN, registered but only enqueued when a map
		// actually renders. No integrity hash: a guessed one would
		// silently break the map.
		wp_register_style( 'brc-leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.css', array(), '1.9.4' );
		wp_register_script( 'brc-leaflet', 'https://unpkg.com/leaflet@1.9.4/dist/leaflet.js', array(), '1.9.4', true );
	}

	private static function enqueue_css() {
		if ( ! wp_style_is( 'brc', 'registered' ) ) {
			self::register_assets();
		}
		wp_enqueue_style( 'brc' );
	}

	// ------------------------------------------------------------------
	// Small helpers.
	// ------------------------------------------------------------------

	private static function settings() {
		return BRC_Settings::get();
	}

	/** One sanitised GET value as a string ('' when absent or an array). */
	private static function get_param( $key ) {
		if ( ! isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only routing/filters.
			return '';
		}
		$value = wp_unslash( $_GET[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
	}

	private static function get_int( $key ) {
		return absint( self::get_param( $key ) );
	}

	private static function atts( $atts, $defaults ) {
		$atts = shortcode_atts( $defaults + array( 'base' => '' ), is_array( $atts ) ? $atts : array() );
		self::$base = $atts['base'] ? esc_url_raw( $atts['base'] ) : '';
		return $atts;
	}

	private static function current_url() {
		$url = get_the_ID() ? get_permalink() : home_url( '/' );
		return $url ? $url : home_url( '/' );
	}

	private static function num( $value ) {
		return ( null === $value || '' === $value || ! is_numeric( $value ) ) ? null : (float) $value;
	}

	private static function date_label( $date ) {
		if ( ! $date || '0000-00-00' === substr( (string) $date, 0, 10 ) ) {
			return __( 'date not recorded', 'breakfast-review-club' );
		}
		return date_i18n( get_option( 'date_format' ), strtotime( $date ) );
	}

	private static function humanise( $key ) {
		$labels = array(
			'full_english' => 'Full English', 'avocado_toast' => 'Avocado on toast',
			'hash_brown' => 'Hash brown / potato', 'noise_raw' => 'Noise (raw, 1 quiet to 5 very noisy)',
			'headline' => 'Headline', 'comfort' => 'Venue comfort', 'dish' => 'Main dish',
			'other' => 'Other breakfast', 'toast_table' => 'Toast and table',
			'component_quality' => 'Component quality', 'menu_ordering' => 'Menu and ordering',
			'disruption_free' => 'Disruption-free visit', 'overall_quality' => 'Overall quality',
			'portion_presentation' => 'Portion and presentation', 'brown_sauce' => 'Brown sauce',
			'hot_sauce' => 'Hot sauce', 'first_impression' => 'First impression',
			'table_basics' => 'Table basics', 'noise_comfort' => 'Noise comfort',
			'main_dish' => 'Main dish', 'access' => 'Access and practical facts',
		);
		$key = (string) $key;
		return isset( $labels[ $key ] ) ? $labels[ $key ] : ucfirst( str_replace( '_', ' ', $key ) );
	}

	private static function plural( $count, $singular, $plural ) {
		return sprintf( '%d %s', (int) $count, 1 === (int) $count ? $singular : $plural );
	}

	/**
	 * Insert or update with real SQL NULLs, so "no headline" and "not
	 * recorded" never become empty strings. Column names come from
	 * code only; every value is prepared. Mirrors the data layer.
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

	// ------------------------------------------------------------------
	// Published-only reads.
	// ------------------------------------------------------------------

	/** A venue the public may see (active or closed), duplicates resolved. */
	private static function public_venue( $id_or_slug ) {
		$venue = BRC_Data::get_venue( $id_or_slug );
		return ( $venue && in_array( $venue['status'], array( 'active', 'closed' ), true ) ) ? $venue : null;
	}

	private static function published_visits( $venue_id ) {
		global $wpdb;
		$table = BRC_Data::table( 'visits' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE venue_id = %d AND status = 'published' ORDER BY visit_date DESC, id DESC", absint( $venue_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $rows ? $rows : array();
	}

	private static function visit_reviews( $visit_id, $published_only = true ) {
		global $wpdb;
		$table = BRC_Data::table( 'person_reviews' );
		$sql   = "SELECT * FROM $table WHERE visit_id = %d" . ( $published_only ? " AND status = 'published'" : '' ) . ' ORDER BY id ASC';
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, absint( $visit_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
		return $rows ? $rows : array();
	}

	/**
	 * Published facts whose source visit/review is also still
	 * published, newest first. Stricter than the data layer's latest
	 * facts on purpose: unpublishing a review hides its facts too.
	 */
	private static function published_facts( $venue_id, $visit_id = 0, $review_id = 0 ) {
		global $wpdb;
		$facts   = BRC_Data::table( 'practical_observations' );
		$visits  = BRC_Data::table( 'visits' );
		$reviews = BRC_Data::table( 'person_reviews' );
		$where   = array( 'f.venue_id = %d', "f.status = 'published'", "(f.visit_id IS NULL OR v.status = 'published')", "(f.person_review_id IS NULL OR r.status = 'published')" );
		$params  = array( absint( $venue_id ) );
		if ( $visit_id ) { $where[] = 'f.visit_id = %d'; $params[] = absint( $visit_id ); }
		if ( $review_id ) { $where[] = 'f.person_review_id = %d'; $params[] = absint( $review_id ); }
		$sql  = "SELECT f.* FROM $facts f LEFT JOIN $visits v ON v.id = f.visit_id LEFT JOIN $reviews r ON r.id = f.person_review_id WHERE "
			. implode( ' AND ', $where ) . ' ORDER BY f.observed_on DESC, f.id DESC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
		return $rows ? $rows : array();
	}

	/** Latest real observation per fact code; unknown never supersedes. */
	private static function latest_facts( $venue_id ) {
		$latest = array();
		foreach ( self::published_facts( $venue_id ) as $row ) {
			if ( 'unknown' === $row['fact_value'] || 'did_not_check' === $row['observation_basis'] ) {
				continue;
			}
			if ( ! isset( $latest[ $row['fact_code'] ] ) ) {
				$latest[ $row['fact_code'] ] = $row;
			}
		}
		return $latest;
	}

	/** Published photos/menus whose source is still published. */
	private static function published_photos( $venue_id, $visit_id = 0, $review_id = 0 ) {
		global $wpdb;
		$photos  = BRC_Data::table( 'photos' );
		$visits  = BRC_Data::table( 'visits' );
		$reviews = BRC_Data::table( 'person_reviews' );
		$where   = array( 'p.venue_id = %d', "p.moderation_status = 'published'", "(p.visit_id IS NULL OR v.status = 'published')", "(p.person_review_id IS NULL OR r.status = 'published')" );
		$params  = array( absint( $venue_id ) );
		if ( $visit_id ) { $where[] = 'p.visit_id = %d'; $params[] = absint( $visit_id ); }
		if ( $review_id ) { $where[] = 'p.person_review_id = %d'; $params[] = absint( $review_id ); }
		$sql  = "SELECT p.* FROM $photos p LEFT JOIN $visits v ON v.id = p.visit_id LEFT JOIN $reviews r ON r.id = p.person_review_id WHERE "
			. implode( ' AND ', $where ) . ' ORDER BY p.taken_on DESC, p.id DESC';
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
		return $rows ? $rows : array();
	}

	private static function child_rows( $table, $column, $id ) {
		global $wpdb;
		$table = BRC_Data::table( $table );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE " . sanitize_key( $column ) . ' = %d ORDER BY id ASC', absint( $id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column from code.
		return $rows ? $rows : array();
	}

	/** Latest published dish price paid, or null when no price evidence. */
	private static function latest_price( $venue_id ) {
		global $wpdb;
		$dishes  = BRC_Data::table( 'dish_observations' );
		$visits  = BRC_Data::table( 'visits' );
		$reviews = BRC_Data::table( 'person_reviews' );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT d.price, d.currency, v.visit_date FROM $dishes d INNER JOIN $visits v ON v.id = d.visit_id LEFT JOIN $reviews r ON r.id = d.person_review_id WHERE d.venue_id = %d AND d.price IS NOT NULL AND v.status = 'published' AND (d.person_review_id IS NULL OR r.status = 'published') ORDER BY v.visit_date DESC, d.id DESC LIMIT 1", absint( $venue_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
		return $row ? $row : null;
	}

	private static function price_label( $price, $currency = 'GBP' ) {
		$symbol = 'GBP' === $currency ? '£' : esc_html( $currency ) . ' ';
		return $symbol . number_format( (float) $price, 2 );
	}

	// ------------------------------------------------------------------
	// Shared public rendering.
	// ------------------------------------------------------------------

	/**
	 * Accessible score bar: the number is always text, the bar is
	 * decoration with a meter role, never colour alone.
	 */
	private static function score_bar( $label, $score, $max = 10, $note = '' ) {
		if ( null === self::num( $score ) ) {
			return '<div class="brc-bar brc-bar-unknown"><span class="brc-bar-label">' . esc_html( $label )
				. '</span><span class="brc-bar-value">' . esc_html__( 'Not recorded yet', 'breakfast-review-club' ) . '</span></div>';
		}
		$score   = (float) $score;
		$percent = max( 0, min( 100, $score / $max * 100 ) );
		$text    = BRC_Data::format_score( $score ) . ' / ' . (int) $max;
		return '<div class="brc-bar"><span class="brc-bar-label">' . esc_html( $label ) . '</span>'
			. '<span class="brc-bar-track" role="meter" aria-label="' . esc_attr( $label . ': ' . $text ) . '" aria-valuemin="0" aria-valuemax="' . (int) $max . '" aria-valuenow="' . esc_attr( (string) round( $score, 2 ) ) . '">'
			. '<span class="brc-bar-fill" style="width:' . esc_attr( (string) round( $percent, 1 ) ) . '%"></span></span>'
			. '<span class="brc-bar-value">' . esc_html( $text ) . ( $note ? ' <span class="brc-note">' . esc_html( $note ) . '</span>' : '' ) . '</span></div>';
	}

	private static function score_bars( $scores, $types ) {
		$html = '<div class="brc-bars">';
		foreach ( $types as $type ) {
			$html .= self::score_bar( self::humanise( $type ), isset( $scores[ $type ] ) ? $scores[ $type ] : null );
		}
		return $html . '</div>';
	}

	private static function evidence_line( $summary ) {
		if ( empty( $summary['has_evidence'] ) ) {
			return '<p class="brc-evidence">' . esc_html__( 'No published visit yet.', 'breakfast-review-club' ) . '</p>';
		}
		$parts = array(
			self::plural( $summary['visits'], __( 'visit', 'breakfast-review-club' ), __( 'visits', 'breakfast-review-club' ) ),
			self::plural( $summary['reviews'], __( 'review', 'breakfast-review-club' ), __( 'reviews', 'breakfast-review-club' ) ),
			sprintf( __( 'last visit %s', 'breakfast-review-club' ), self::date_label( $summary['last_visit'] ) ),
		);
		$html = '<p class="brc-evidence">' . esc_html( implode( ' · ', $parts ) );
		if ( ! empty( $summary['stale'] ) ) {
			$html .= ' <span class="brc-flag">' . esc_html__( 'Needs a revisit — evidence is getting old', 'breakfast-review-club' ) . '</span>';
		}
		return $html . '</p>';
	}

	private static function fact_value_label( $code, $value ) {
		$defs = BRC_Data::fact_definitions();
		return isset( $defs[ $code ]['values'][ $value ] ) ? $defs[ $code ]['values'][ $value ] : self::humanise( $value );
	}

	/**
	 * The facts that decide whether a trip works, kept beside the score
	 * rather than buried under it. Missing means not recorded, in words.
	 */
	private static function key_facts_html( $latest, $compact = false ) {
		$defs  = BRC_Data::fact_definitions();
		$codes = $compact
			? array( 'step_free_entrance', 'accessible_toilet_seen', 'parking', 'noise' )
			: array( 'step_free_entrance', 'accessible_toilet_seen', 'toilet_same_level', 'parking', 'blue_badge_bays', 'noise', 'view', 'dogs', 'avocado_availability', 'full_english_availability' );
		$html = '<ul class="brc-key-facts">';
		foreach ( $codes as $code ) {
			if ( 'step_free_entrance' === $code && ! isset( $latest[ $code ] ) && isset( $latest['wheelchair_access_historic'] ) ) {
				$code = 'wheelchair_access_historic';
			}
			$label = isset( $defs[ $code ] ) ? $defs[ $code ]['label'] : self::humanise( $code );
			if ( isset( $latest[ $code ] ) ) {
				$fact  = $latest[ $code ];
				$value = self::fact_value_label( $code, $fact['fact_value'] );
				if ( ! empty( $fact['value_detail'] ) ) {
					$value .= ' — ' . $fact['value_detail'];
				}
				$html .= '<li><strong>' . esc_html( $label ) . ':</strong> ' . esc_html( $value )
					. ' <span class="brc-note">(' . esc_html( self::date_label( $fact['observed_on'] ) ) . ')</span></li>';
			} else {
				$html .= '<li class="brc-unknown"><strong>' . esc_html( $label ) . ':</strong> '
					. esc_html__( 'Not recorded yet', 'breakfast-review-club' ) . '</li>';
			}
		}
		return $html . '</ul>';
	}

	private static function facts_table( $rows, $latest_only = true ) {
		$defs = BRC_Data::fact_definitions();
		if ( $latest_only ) {
			$seen = array(); $kept = array();
			foreach ( $rows as $row ) {
				if ( 'unknown' === $row['fact_value'] || 'did_not_check' === $row['observation_basis'] || isset( $seen[ $row['fact_code'] ] ) ) {
					continue;
				}
				$seen[ $row['fact_code'] ] = true;
				$kept[] = $row;
			}
			$rows = $kept;
		}
		if ( ! $rows ) {
			return '<p>' . esc_html__( 'No practical facts recorded yet. Unknown is not a no — it means nobody has checked.', 'breakfast-review-club' ) . '</p>';
		}
		$groups = array( 'access' => __( 'Access', 'breakfast-review-club' ), 'getting_there' => __( 'Getting there', 'breakfast-review-club' ), 'room_sensory' => __( 'Room and sensory', 'breakfast-review-club' ), 'practical' => __( 'Practical', 'breakfast-review-club' ), 'food_menu' => __( 'Food and menu', 'breakfast-review-club' ) );
		$html = '';
		foreach ( $groups as $group => $group_label ) {
			$in_group = array_filter( $rows, function ( $row ) use ( $defs, $group ) {
				return isset( $defs[ $row['fact_code'] ] ) && $defs[ $row['fact_code'] ]['group'] === $group;
			} );
			if ( ! $in_group ) {
				continue;
			}
			$html .= '<h4>' . esc_html( $group_label ) . '</h4><div class="brc-table-wrap"><table class="brc-table"><tbody>';
			foreach ( $in_group as $row ) {
				$value = self::fact_value_label( $row['fact_code'], $row['fact_value'] );
				if ( ! empty( $row['value_detail'] ) ) {
					$value .= ' — ' . $row['value_detail'];
				}
				$html .= '<tr><th scope="row">' . esc_html( $defs[ $row['fact_code'] ]['label'] ) . '</th><td>' . esc_html( $value )
					. ( ! empty( $row['note'] ) ? '<br><span class="brc-note">' . esc_html( $row['note'] ) . '</span>' : '' )
					. '</td><td class="brc-note">' . esc_html( self::date_label( $row['observed_on'] ) ) . '</td></tr>';
			}
			$html .= '</tbody></table></div>';
		}
		return $html . '<p class="brc-note">' . esc_html__( 'Observations on a date, not certifications. Things change; check with the venue if a fact decides your trip.', 'breakfast-review-club' ) . '</p>';
	}

	private static function address_line( $venue ) {
		$parts = array_filter( array( $venue['address_1'], $venue['address_2'], $venue['town'], $venue['county'], $venue['postcode'] ) );
		return implode( ', ', $parts );
	}

	private static function venue_card( $venue, $summary = null, $latest = null ) {
		$summary = null === $summary ? BRC_Data::venue_summary( (int) $venue['id'] ) : $summary;
		$latest  = null === $latest ? self::latest_facts( (int) $venue['id'] ) : $latest;
		$html    = '<article class="brc-card"><h3><a href="' . esc_url( BRC_Data::venue_url( $venue, self::$base ) ) . '">' . esc_html( $venue['name'] ) . '</a></h3>';
		if ( 'closed' === $venue['status'] ) {
			$html .= '<p class="brc-flag">' . esc_html__( 'Closed — history kept', 'breakfast-review-club' ) . '</p>';
		}
		if ( $venue['town'] ) {
			$html .= '<p class="brc-note">' . esc_html( $venue['town'] . ( $venue['venue_type'] ? ' · ' . $venue['venue_type'] : '' ) ) . '</p>';
		}
		if ( null !== $summary['headline'] ) {
			$html .= '<p class="brc-score"><span class="brc-score-number">' . esc_html( BRC_Data::format_score( $summary['headline'] ) )
				. '</span> <span class="brc-note">/ 10</span> <strong>' . esc_html( $summary['verdict'] ) . '</strong></p>';
		} elseif ( $summary['has_evidence'] ) {
			$html .= '<p class="brc-score">' . esc_html__( 'Drink and venue evidence, no breakfast headline yet', 'breakfast-review-club' ) . '</p>';
		}
		$html .= self::evidence_line( $summary );
		$html .= self::key_facts_html( $latest, true );
		return $html . '</article>';
	}

	private static function correction_url( $venue, $entity_type = 'venue', $entity_id = 0 ) {
		$args = array( 'brc_correct' => 1, 'brc_venue' => $venue['slug'] );
		if ( 'venue' !== $entity_type && $entity_id ) {
			$args['brc_entity']    = $entity_type;
			$args['brc_entity_id'] = absint( $entity_id );
		}
		$base = self::$base ? self::$base : self::current_url();
		return add_query_arg( $args, remove_query_arg( array( 'brc_review', 'brc_visit', 'brc_reviewer' ), $base ) );
	}

	private static function photos_html( $photos, $venue ) {
		if ( ! $photos ) {
			return '';
		}
		$menus  = array_filter( $photos, function ( $p ) { return 'menu' === $p['photo_type']; } );
		$others = array_filter( $photos, function ( $p ) { return 'menu' !== $p['photo_type']; } );
		$render = function ( $list ) use ( $venue ) {
			$html = '<div class="brc-photos">';
			foreach ( $list as $photo ) {
				$image = wp_get_attachment_image( (int) $photo['attachment_id'], 'medium', false, array( 'loading' => 'lazy', 'alt' => $photo['caption'] ? $photo['caption'] : self::humanise( $photo['photo_type'] ) . ' photo' ) );
				if ( ! $image ) {
					continue;
				}
				$full  = wp_get_attachment_url( (int) $photo['attachment_id'] );
				$html .= '<figure>' . ( $full ? '<a href="' . esc_url( $full ) . '">' . $image . '</a>' : $image )
					. '<figcaption>' . esc_html( $photo['caption'] ? $photo['caption'] . ' · ' : '' )
					. esc_html( self::humanise( $photo['photo_type'] ) . ', ' . self::date_label( $photo['taken_on'] ) )
					. ' <a class="brc-note" href="' . esc_url( self::correction_url( $venue, 'photo', (int) $photo['id'] ) ) . '">' . esc_html__( 'Flag this image', 'breakfast-review-club' ) . '</a>'
					. '</figcaption></figure>';
			}
			return $html . '</div>';
		};
		$html = '';
		if ( $others ) {
			$html .= '<h3>' . esc_html__( 'Photos', 'breakfast-review-club' ) . '</h3>' . $render( $others );
		}
		if ( $menus ) {
			$html .= '<h3>' . esc_html__( 'Menus', 'breakfast-review-club' ) . '</h3><p class="brc-note">'
				. esc_html__( 'A menu photo is evidence from its date, not a promise that prices are still current.', 'breakfast-review-club' ) . '</p>' . $render( $menus );
		}
		return $html;
	}

	/**
	 * Detail routing for list shortcodes. Returns HTML, or null when the
	 * request is a plain list.
	 */
	private static function maybe_route() {
		if ( self::get_int( 'brc_correct' ) ) {
			return self::correction_form_html();
		}
		if ( self::get_int( 'brc_review' ) ) {
			return self::review_html( self::get_int( 'brc_review' ) );
		}
		if ( self::get_int( 'brc_visit' ) ) {
			return self::visit_html( self::get_int( 'brc_visit' ) );
		}
		if ( self::get_int( 'brc_reviewer' ) ) {
			return self::reviewer_html( self::get_int( 'brc_reviewer' ) );
		}
		if ( '' !== self::get_param( 'brc_venue' ) ) {
			return self::venue_html( self::get_param( 'brc_venue' ) );
		}
		return null;
	}

	private static function not_found( $what ) {
		return '<div class="brc"><p>' . esc_html( sprintf( __( 'That %s is not published, or does not exist.', 'breakfast-review-club' ), $what ) ) . '</p></div>';
	}

	/**
	 * Unscored signals from published person reviews: would return,
	 * would recommend, memorable. Shown beside the score, never folded
	 * into it (that would double-count the visit).
	 */
	private static function venue_signals( $venue_id ) {
		global $wpdb;
		$reviews = BRC_Data::table( 'person_reviews' );
		$visits  = BRC_Data::table( 'visits' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.would_return, r.would_recommend, r.memorable FROM $reviews r INNER JOIN $visits v ON v.id = r.visit_id WHERE r.venue_id = %d AND r.status = 'published' AND v.status = 'published'", absint( $venue_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
		$return = array( 'yes' => 0, 'maybe' => 0, 'no' => 0 );
		$recommend = array(); $memorable = array();
		foreach ( (array) $rows as $row ) {
			if ( isset( $return[ $row['would_return'] ] ) ) { $return[ $row['would_return'] ]++; }
			if ( null !== self::num( $row['would_recommend'] ) ) { $recommend[] = (float) $row['would_recommend']; }
			if ( null !== self::num( $row['memorable'] ) ) { $memorable[] = (float) $row['memorable']; }
		}
		$mean = function ( $values ) { return $values ? array_sum( $values ) / count( $values ) : null; };
		return array(
			'return' => $return, 'return_total' => array_sum( $return ),
			'recommend' => $mean( $recommend ), 'recommend_count' => count( $recommend ),
			'memorable' => $mean( $memorable ), 'memorable_count' => count( $memorable ),
		);
	}

	private static function signals_html( $signals ) {
		$parts = array();
		if ( $signals['return_total'] ) {
			$parts[] = sprintf(
				/* translators: 1: yes count, 2: total, 3: maybe count, 4: no count. */
				__( 'Would return: %1$d of %2$d said yes (%3$d maybe, %4$d no)', 'breakfast-review-club' ),
				$signals['return']['yes'], $signals['return_total'], $signals['return']['maybe'], $signals['return']['no']
			);
		}
		if ( null !== $signals['recommend'] ) {
			$parts[] = sprintf( __( 'Would recommend %1$s / 10 (%2$d answers)', 'breakfast-review-club' ), BRC_Data::format_score( $signals['recommend'] ), $signals['recommend_count'] );
		}
		if ( null !== $signals['memorable'] ) {
			$parts[] = sprintf( __( 'Memorable %1$s / 10 (%2$d answers)', 'breakfast-review-club' ), BRC_Data::format_score( $signals['memorable'] ), $signals['memorable_count'] );
		}
		if ( ! $parts ) {
			return '';
		}
		return '<p class="brc-signals">' . esc_html( implode( ' · ', $parts ) )
			. ' <span class="brc-note">' . esc_html__( '(signals, not scored)', 'breakfast-review-club' ) . '</span></p>';
	}

	/** Room feel in one line: size and spacing, crowding, noise, dated. */
	private static function room_line( $latest ) {
		$parts = array();
		foreach ( array( 'seating', 'table_spacing', 'crowding', 'music', 'lighting' ) as $code ) {
			if ( isset( $latest[ $code ] ) ) {
				$value = self::fact_value_label( $code, $latest[ $code ]['fact_value'] );
				if ( ! empty( $latest[ $code ]['value_detail'] ) ) {
					$value .= ' — ' . $latest[ $code ]['value_detail'];
				}
				$parts[] = self::humanise( $code ) . ': ' . $value . ' (' . self::date_label( $latest[ $code ]['observed_on'] ) . ')';
			}
		}
		return $parts ? '<p class="brc-room">' . esc_html( implode( ' · ', $parts ) ) . '</p>' : '';
	}

	// ------------------------------------------------------------------
	// [brc_venues] search and honest filters.
	// ------------------------------------------------------------------

	public static function sc_venues( $atts ) {
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'town' => '', 'limit' => 0, 'filters' => 'yes' ) );
		$routed = self::maybe_route();
		if ( null !== $routed ) {
			return $routed;
		}
		$search = self::get_param( 'brc_q' );
		$town   = self::get_param( 'brc_town' ) ? self::get_param( 'brc_town' ) : sanitize_text_field( $atts['town'] );
		$venues = BRC_Data::venues( array( 'active', 'closed' ), array( 'search' => $search, 'town' => $town ) );
		$towns  = array();
		foreach ( BRC_Data::venues( array( 'active', 'closed' ) ) as $one ) {
			if ( $one['town'] ) { $towns[ $one['town'] ] = true; }
		}
		ksort( $towns );

		$f = array(
			'dish'         => sanitize_key( self::get_param( 'brc_dish' ) ),
			'availability' => sanitize_key( self::get_param( 'brc_availability' ) ),
			'step_free'    => self::get_int( 'brc_step_free' ),
			'toilet'       => self::get_int( 'brc_toilet' ),
			'parking'      => sanitize_key( self::get_param( 'brc_parking' ) ),
			'noise_max'    => self::get_param( 'brc_noise_max' ),
			'view'         => sanitize_key( self::get_param( 'brc_view' ) ),
			'dogs'         => sanitize_key( self::get_param( 'brc_dogs' ) ),
			'max_price'    => self::get_param( 'brc_max_price' ),
		);
		$kept = array();
		foreach ( $venues as $venue ) {
			$summary = BRC_Data::venue_summary( (int) $venue['id'] );
			$latest  = self::latest_facts( (int) $venue['id'] );
			$fact    = function ( $code ) use ( $latest ) { return isset( $latest[ $code ] ) ? (string) $latest[ $code ]['fact_value'] : null; };
			// A chosen filter needs positive evidence: unknown fails it
			// honestly rather than passing by silence.
			if ( $f['dish'] ) {
				$has = 'coffee' === $f['dish']
					? isset( $summary['scores']['coffee'] ) && null !== $summary['scores']['coffee']
					: ! empty( $summary['dishes_by_type'][ $f['dish'] ] );
				if ( ! $has ) { continue; }
			}
			if ( 'avocado' === $f['availability'] && 'available' !== $fact( 'avocado_availability' ) ) { continue; }
			if ( 'full_english' === $f['availability'] && 'available' !== $fact( 'full_english_availability' ) ) { continue; }
			if ( $f['step_free'] && 'yes' !== $fact( 'step_free_entrance' ) ) { continue; }
			if ( $f['toilet'] && 'yes' !== $fact( 'accessible_toilet_seen' ) ) { continue; }
			if ( $f['parking'] ) {
				$parking = $fact( 'parking' );
				if ( 'any' === $f['parking'] ? ! in_array( $parking, array( 'own_car_park', 'nearby_public', 'street' ), true ) : $parking !== $f['parking'] ) { continue; }
			}
			if ( '' !== $f['noise_max'] && is_numeric( $f['noise_max'] ) ) {
				$noise = self::num( $fact( 'noise' ) );
				if ( null === $noise || $noise > (float) $f['noise_max'] ) { continue; }
			}
			if ( $f['view'] ) {
				$view = $fact( 'view' );
				if ( 'any' === $f['view'] ? ! in_array( $view, array( 'sea', 'harbour', 'garden' ), true ) : $view !== $f['view'] ) { continue; }
			}
			if ( $f['dogs'] ) {
				$dogs = $fact( 'dogs' );
				if ( 'any' === $f['dogs'] ? ! in_array( $dogs, array( 'inside', 'outside' ), true ) : $dogs !== $f['dogs'] ) { continue; }
			}
			$price = self::latest_price( (int) $venue['id'] );
			if ( '' !== $f['max_price'] && is_numeric( $f['max_price'] ) && ( ! $price || (float) $price['price'] > (float) $f['max_price'] ) ) { continue; }
			$kept[] = array( $venue, $summary, $latest, $price );
		}
		if ( ! empty( $atts['limit'] ) ) {
			$kept = array_slice( $kept, 0, absint( $atts['limit'] ) );
		}

		$html = '<div class="brc">';
		if ( 'no' !== $atts['filters'] ) {
			$select = function ( $name, $label, $options, $current ) {
				$out = '<label>' . esc_html( $label ) . ' <select name="' . esc_attr( $name ) . '">';
				foreach ( $options as $value => $text ) {
					$out .= '<option value="' . esc_attr( $value ) . '" ' . selected( (string) $value, (string) $current, false ) . '>' . esc_html( $text ) . '</option>';
				}
				return $out . '</select></label>';
			};
			$any = __( 'Any', 'breakfast-review-club' );
			$html .= '<form class="brc-filters" method="get" action="' . esc_url( self::current_url() ) . '">';
			$html .= '<label>' . esc_html__( 'Search', 'breakfast-review-club' ) . ' <input type="search" name="brc_q" value="' . esc_attr( $search ) . '"></label>';
			$town_options = array( '' => $any );
			foreach ( array_keys( $towns ) as $one_town ) { $town_options[ $one_town ] = $one_town; }
			$html .= $select( 'brc_town', __( 'Town', 'breakfast-review-club' ), $town_options, $town );
			$html .= $select( 'brc_dish', __( 'Reviewed dish', 'breakfast-review-club' ), array( '' => $any, 'full_english' => 'Full English', 'avocado_toast' => __( 'Avocado on toast', 'breakfast-review-club' ), 'other' => __( 'Other breakfast', 'breakfast-review-club' ), 'coffee' => __( 'Coffee', 'breakfast-review-club' ) ), $f['dish'] );
			$html .= $select( 'brc_availability', __( 'Availability seen', 'breakfast-review-club' ), array( '' => $any, 'full_english' => 'Full English', 'avocado' => __( 'Avocado on toast', 'breakfast-review-club' ) ), $f['availability'] );
			$html .= $select( 'brc_parking', __( 'Parking', 'breakfast-review-club' ), array( '' => $any, 'any' => __( 'Some parking seen', 'breakfast-review-club' ), 'own_car_park' => __( 'Own car park', 'breakfast-review-club' ), 'nearby_public' => __( 'Nearby public', 'breakfast-review-club' ), 'street' => __( 'Street', 'breakfast-review-club' ) ), $f['parking'] );
			$html .= $select( 'brc_noise_max', __( 'Noise at last check', 'breakfast-review-club' ), array( '' => $any, '1' => __( '1 — quiet', 'breakfast-review-club' ), '2' => __( '2 or quieter', 'breakfast-review-club' ), '3' => __( '3 or quieter', 'breakfast-review-club' ) ), $f['noise_max'] );
			$html .= $select( 'brc_view', __( 'View', 'breakfast-review-club' ), array( '' => $any, 'any' => __( 'Sea, harbour or garden', 'breakfast-review-club' ), 'sea' => __( 'Sea', 'breakfast-review-club' ), 'harbour' => __( 'Harbour', 'breakfast-review-club' ), 'garden' => __( 'Garden', 'breakfast-review-club' ) ), $f['view'] );
			$html .= $select( 'brc_dogs', __( 'Dogs', 'breakfast-review-club' ), array( '' => $any, 'any' => __( 'Welcome somewhere', 'breakfast-review-club' ), 'inside' => __( 'Welcome inside', 'breakfast-review-club' ), 'outside' => __( 'Outside only', 'breakfast-review-club' ) ), $f['dogs'] );
			$html .= '<label><input type="checkbox" name="brc_step_free" value="1" ' . checked( 1, $f['step_free'], false ) . '> ' . esc_html__( 'Step-free entrance observed', 'breakfast-review-club' ) . '</label>';
			$html .= '<label><input type="checkbox" name="brc_toilet" value="1" ' . checked( 1, $f['toilet'], false ) . '> ' . esc_html__( 'Accessible toilet seen', 'breakfast-review-club' ) . '</label>';
			$html .= '<label>' . esc_html__( 'Dish price last paid up to £', 'breakfast-review-club' ) . ' <input type="number" min="0" step="0.50" name="brc_max_price" value="' . esc_attr( $f['max_price'] ) . '"></label>';
			$html .= '<button type="submit">' . esc_html__( 'Filter', 'breakfast-review-club' ) . '</button> <a href="' . esc_url( self::current_url() ) . '">' . esc_html__( 'Clear', 'breakfast-review-club' ) . '</a>';
			$html .= '<p class="brc-note">' . esc_html__( 'Filters need dated evidence. A venue with a fact not recorded yet will not appear under that filter — unknown is never treated as yes or no.', 'breakfast-review-club' ) . '</p></form>';
		}
		$html .= '<p class="brc-evidence">' . esc_html( self::plural( count( $kept ), __( 'venue', 'breakfast-review-club' ), __( 'venues', 'breakfast-review-club' ) ) ) . '</p>';
		if ( ! $kept ) {
			$html .= '<p>' . esc_html__( 'No published venue matches that evidence yet.', 'breakfast-review-club' ) . '</p>';
		}
		$html .= '<div class="brc-grid">';
		foreach ( $kept as $item ) {
			list( $venue, $summary, $latest, $price ) = $item;
			$card = self::venue_card( $venue, $summary, $latest );
			$extra = self::signals_html( self::venue_signals( (int) $venue['id'] ) ) . self::room_line( $latest );
			if ( $price ) {
				$extra .= '<p class="brc-note">' . esc_html( sprintf( __( 'Dish price last paid %1$s (%2$s)', 'breakfast-review-club' ), self::price_label( $price['price'], $price['currency'] ), self::date_label( $price['visit_date'] ) ) ) . '</p>';
			}
			$html .= $extra ? str_replace( '</article>', $extra . '</article>', $card ) : $card;
		}
		return $html . '</div></div>';
	}

	// ------------------------------------------------------------------
	// [brc_venue] one venue: score and facts side by side, then visits.
	// ------------------------------------------------------------------

	public static function sc_venue( $atts ) {
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'slug' => '', 'id' => 0 ) );
		if ( self::get_int( 'brc_correct' ) || self::get_int( 'brc_review' ) || self::get_int( 'brc_visit' ) || self::get_int( 'brc_reviewer' ) ) {
			return self::maybe_route();
		}
		$key = $atts['slug'] ? sanitize_title( $atts['slug'] ) : ( $atts['id'] ? absint( $atts['id'] ) : self::get_param( 'brc_venue' ) );
		return $key ? self::venue_html( $key ) : '<div class="brc"><p>' . esc_html__( 'Choose a venue from the directory.', 'breakfast-review-club' ) . '</p></div>';
	}

	private static function venue_html( $id_or_slug ) {
		$venue = self::public_venue( $id_or_slug );
		if ( ! $venue ) {
			return self::not_found( __( 'venue', 'breakfast-review-club' ) );
		}
		$summary = BRC_Data::venue_summary( (int) $venue['id'] );
		$latest  = self::latest_facts( (int) $venue['id'] );
		$visits  = self::published_visits( (int) $venue['id'] );
		$html    = '<div class="brc brc-venue"><h2>' . esc_html( $venue['name'] ) . '</h2>';
		if ( 'closed' === $venue['status'] ) {
			$html .= '<p class="brc-flag">' . esc_html__( 'Closed', 'breakfast-review-club' )
				. ( $venue['closed_on'] ? ' (' . esc_html( self::date_label( $venue['closed_on'] ) ) . ')' : '' )
				. ' — ' . esc_html__( 'history kept, out of current rankings.', 'breakfast-review-club' ) . '</p>';
		}
		if ( self::address_line( $venue ) ) {
			$html .= '<p class="brc-note">' . esc_html( self::address_line( $venue ) )
				. ( $venue['venue_type'] ? ' · ' . esc_html( $venue['venue_type'] ) : '' ) . '</p>';
		}
		if ( $venue['website'] || $venue['phone'] ) {
			$html .= '<p>' . ( $venue['website'] ? '<a href="' . esc_url( $venue['website'] ) . '" rel="noopener">' . esc_html__( 'Venue website', 'breakfast-review-club' ) . '</a> ' : '' )
				. esc_html( $venue['phone'] ) . '</p>';
		}
		// Score and suitability at the same level: neither buries the other.
		$html .= '<div class="brc-split"><section class="brc-panel"><h3>' . esc_html__( 'How good was it?', 'breakfast-review-club' ) . '</h3>';
		if ( null !== $summary['headline'] ) {
			$html .= '<p class="brc-score brc-score-large"><span class="brc-score-number">' . esc_html( BRC_Data::format_score( $summary['headline'] ) )
				. '</span> <span class="brc-note">/ 10</span> <strong>' . esc_html( $summary['verdict'] ) . '</strong></p>';
		} elseif ( $summary['has_evidence'] ) {
			$html .= '<p>' . esc_html__( 'Drink and venue evidence so far; no breakfast headline yet.', 'breakfast-review-club' ) . '</p>';
		} else {
			$html .= '<p>' . esc_html__( 'No published visit yet.', 'breakfast-review-club' ) . '</p>';
		}
		$html .= self::evidence_line( $summary );
		if ( $summary['visits'] > 1 ) {
			$html .= '<p class="brc-repeat">' . esc_html( sprintf(
				/* translators: 1: visit count, 2: first date, 3: last date. */
				__( 'Visited %1$d times, first %2$s, most recently %3$s. The overall is the mean of visit scores, so one big party does not outweigh a solo morning.', 'breakfast-review-club' ),
				$summary['visits'], self::date_label( $summary['first_visit'] ), self::date_label( $summary['last_visit'] )
			) ) . '</p>';
		}
		$html .= self::signals_html( self::venue_signals( (int) $venue['id'] ) );
		if ( $summary['has_evidence'] ) {
			$html .= self::score_bars( $summary['scores'], array( 'breakfast', 'full_english', 'avocado_toast', 'coffee', 'service', 'comfort', 'value' ) );
			if ( null !== $summary['noise_mean'] ) {
				$html .= self::score_bar( __( 'Noise (raw mean, 1 quiet to 5 very noisy)', 'breakfast-review-club' ), $summary['noise_mean'], 5 );
			}
			$price = self::latest_price( (int) $venue['id'] );
			if ( $price ) {
				$html .= '<p class="brc-note">' . esc_html( sprintf( __( 'Dish price last paid %1$s (%2$s). Prices are dated facts, not a current menu.', 'breakfast-review-club' ), self::price_label( $price['price'], $price['currency'] ), self::date_label( $price['visit_date'] ) ) ) . '</p>';
			}
		}
		$html .= '</section><section class="brc-panel"><h3>' . esc_html__( 'Will it work for me?', 'breakfast-review-club' ) . '</h3>'
			. self::key_facts_html( $latest ) . self::room_line( $latest )
			. '<p class="brc-note">' . esc_html__( 'Access and practical facts carry zero headline points. There is no single accessibility score.', 'breakfast-review-club' ) . '</p></section></div>';

		$narrative = self::narrative_html( 'venue', (int) $venue['id'], $venue );
		if ( $narrative ) {
			$html .= '<section class="brc-narrative"><h3>' . esc_html__( 'In short', 'breakfast-review-club' ) . '</h3>' . $narrative . '</section>';
		}
		$html .= '<h3>' . esc_html__( 'Practical facts, latest first', 'breakfast-review-club' ) . '</h3>'
			. self::facts_table( self::published_facts( (int) $venue['id'] ) );
		$html .= self::photos_html( self::published_photos( (int) $venue['id'] ), $venue );

		$html .= '<h3>' . esc_html__( 'Visits and reviews', 'breakfast-review-club' ) . '</h3>';
		if ( ! $visits ) {
			$html .= '<p>' . esc_html__( 'Nothing published yet.', 'breakfast-review-club' ) . '</p>';
		}
		foreach ( $visits as $visit ) {
			$html .= '<article class="brc-visit-summary"><h4><a href="' . esc_url( BRC_Data::visit_url( (int) $visit['id'], self::$base ) ) . '">'
				. esc_html( self::date_label( $visit['visit_date'] ) ) . '</a>'
				. ( null !== self::num( $visit['headline_score'] ) ? ' — ' . esc_html( BRC_Data::format_score( $visit['headline_score'] ) . ' / 10, ' . BRC_Data::verdict_for( (float) $visit['headline_score'] ) ) : ' — ' . esc_html__( 'no breakfast headline', 'breakfast-review-club' ) )
				. '</h4>';
			if ( 'legacy_joint' === $visit['visit_type'] ) {
				$html .= '<p class="brc-note">' . esc_html__( 'Legacy joint visit by the BRC team, counted once.', 'breakfast-review-club' ) . '</p>';
			}
			foreach ( self::visit_reviews( (int) $visit['id'] ) as $review ) {
				$html .= self::review_summary_html( $review, $visit );
			}
			$html .= '</article>';
		}
		$html .= '<p><a href="' . esc_url( self::correction_url( $venue ) ) . '">'
			. esc_html__( 'Suggest a correction, reply, or flag something stale', 'breakfast-review-club' ) . '</a></p>';
		return $html . '</div>';
	}

	/** One published review in a list, human comment included, not buried. */
	private static function review_summary_html( $review, $visit ) {
		$scores = BRC_Data::scores( 'person_review', (int) $review['id'] );
		$html   = '<div class="brc-review-summary"><p><a href="' . esc_url( BRC_Data::review_url( (int) $review['id'], self::$base ) ) . '"><strong>'
			. esc_html( BRC_Data::display_name( (int) $review['reviewer_user_id'] ) ) . '</strong></a> · '
			. esc_html( 'drink_only' === $review['review_type'] ? __( 'Drink only', 'breakfast-review-club' ) : self::humanise( $review['dish_template'] ) );
		if ( isset( $scores['headline'] ) ) {
			$html .= ' · ' . esc_html( BRC_Data::format_score( $scores['headline'] ) . ' / 10' );
		} elseif ( isset( $scores['drink'] ) ) {
			$html .= ' · ' . esc_html( sprintf( __( 'drink %s / 10', 'breakfast-review-club' ), BRC_Data::format_score( $scores['drink'] ) ) );
		}
		if ( isset( $scores['comfort'] ) ) {
			$html .= ' · ' . esc_html( sprintf( __( 'comfort %s', 'breakfast-review-club' ), BRC_Data::format_score( $scores['comfort'] ) ) );
		}
		$html .= '</p>' . self::review_signals_html( $review );
		if ( ! empty( $review['comment'] ) ) {
			$html .= '<blockquote class="brc-comment"><p>' . esc_html( wp_trim_words( $review['comment'], 55 ) ) . '</p>'
				. '<cite>' . esc_html( BRC_Data::display_name( (int) $review['reviewer_user_id'] ) ) . '</cite></blockquote>';
		}
		return $html . '</div>';
	}

	private static function review_signals_html( $review ) {
		$parts = array();
		if ( in_array( $review['would_return'], array( 'yes', 'maybe', 'no' ), true ) ) {
			$parts[] = sprintf( __( 'Would return: %s', 'breakfast-review-club' ), $review['would_return'] );
		}
		if ( null !== self::num( $review['would_recommend'] ) ) {
			$parts[] = sprintf( __( 'would recommend %s / 10', 'breakfast-review-club' ), BRC_Data::format_score( $review['would_recommend'], 0 ) );
		}
		if ( null !== self::num( $review['memorable'] ) ) {
			$parts[] = sprintf( __( 'memorable %s / 10', 'breakfast-review-club' ), BRC_Data::format_score( $review['memorable'], 0 ) );
		}
		return $parts ? '<p class="brc-signals">' . esc_html( implode( ' · ', $parts ) ) . '</p>' : '';
	}

	/**
	 * Published human narrative when an editor published one; otherwise
	 * deterministic text from published evidence only. The reviewer's
	 * own comment is always shown separately, never folded in.
	 */
	private static function narrative_html( $entity_type, $entity_id, $venue, $visit = null, $review = null ) {
		$row = BRC_Data::get_narrative( $entity_type, $entity_id );
		if ( $row && 'published' === $row['status'] && ! empty( $row['published_text'] ) ) {
			return wpautop( esc_html( $row['published_text'] ) );
		}
		if ( 'venue' === $entity_type ) {
			// The data layer's venue narrative reads published evidence.
			$text = BRC_Data::generate_narrative( 'venue', $entity_id );
			return $text ? '<p>' . esc_html( $text ) . '</p>' : '';
		}
		$scores   = BRC_Data::scores( $entity_type, $entity_id );
		$who      = $review ? BRC_Data::display_name( (int) $review['reviewer_user_id'] )
			: ( $visit && 'legacy_joint' === $visit['visit_type'] ? __( 'The BRC team', 'breakfast-review-club' ) : __( 'The reviewers', 'breakfast-review-club' ) );
		$sentences = array();
		$sentences[] = isset( $scores['headline'] )
			? sprintf( __( '%1$s visited %2$s on %3$s and scored it %4$s / 10: %5$s.', 'breakfast-review-club' ), $who, $venue['name'], self::date_label( $visit['visit_date'] ), BRC_Data::format_score( $scores['headline'] ), BRC_Data::verdict_for( $scores['headline'] ) )
			: sprintf( __( '%1$s visited %2$s on %3$s. No breakfast headline applies to this visit.', 'breakfast-review-club' ), $who, $venue['name'], self::date_label( $visit['visit_date'] ) );
		$listed = array();
		foreach ( array( 'breakfast', 'full_english', 'avocado_toast', 'coffee', 'service', 'comfort', 'value' ) as $type ) {
			if ( isset( $scores[ $type ] ) ) {
				$listed[] = self::humanise( $type ) . ' ' . BRC_Data::format_score( $scores[ $type ] );
			}
		}
		if ( $listed ) {
			$sentences[] = implode( ', ', $listed ) . '.';
		}
		$facts  = self::published_facts( (int) $venue['id'], $visit ? (int) $visit['id'] : 0 );
		$by_code = array();
		foreach ( $facts as $fact ) {
			if ( 'unknown' !== $fact['fact_value'] && ! isset( $by_code[ $fact['fact_code'] ] ) ) {
				$by_code[ $fact['fact_code'] ] = $fact;
			}
		}
		if ( isset( $by_code['noise'] ) ) {
			$words = array( '1' => 'quiet', '2' => 'fairly quiet', '3' => 'moderately noisy', '4' => 'noisy', '5' => 'very noisy' );
			if ( isset( $words[ $by_code['noise']['fact_value'] ] ) ) {
				$sentences[] = sprintf( __( 'It was %s at the time of this visit.', 'breakfast-review-club' ), $words[ $by_code['noise']['fact_value'] ] );
			}
		}
		$latest = self::latest_facts( (int) $venue['id'] );
		if ( isset( $latest['step_free_entrance'] ) ) {
			$fact = $latest['step_free_entrance'];
			$sentences[] = sprintf(
				__( 'Step-free entrance: %1$s, observed %2$s.', 'breakfast-review-club' ),
				self::fact_value_label( 'step_free_entrance', $fact['fact_value'] ), self::date_label( $fact['observed_on'] )
			);
		} else {
			$sentences[] = __( 'Access not recorded yet.', 'breakfast-review-club' );
		}
		return '<p>' . esc_html( implode( ' ', $sentences ) ) . '</p>';
	}

	// ------------------------------------------------------------------
	// [brc_review] one person review or one visit, full working shown.
	// ------------------------------------------------------------------

	public static function sc_review( $atts ) {
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'id' => 0, 'visit' => 0 ) );
		if ( self::get_int( 'brc_correct' ) || self::get_int( 'brc_reviewer' ) ) {
			return self::maybe_route();
		}
		$visit_id  = $atts['visit'] ? absint( $atts['visit'] ) : self::get_int( 'brc_visit' );
		$review_id = $atts['id'] ? absint( $atts['id'] ) : self::get_int( 'brc_review' );
		if ( $review_id ) {
			return self::review_html( $review_id );
		}
		if ( $visit_id ) {
			return self::visit_html( $visit_id );
		}
		return '<div class="brc"><p>' . esc_html__( 'Choose a review from a venue page.', 'breakfast-review-club' ) . '</p></div>';
	}

	/** Recursive, escaped breakdown table: the working, not a black box. */
	private static function breakdown_html( $data, $depth = 0 ) {
		if ( ! is_array( $data ) || ! $data || $depth > 4 ) {
			return '';
		}
		$html = '<div class="brc-table-wrap"><table class="brc-table brc-breakdown"><tbody>';
		foreach ( $data as $key => $value ) {
			if ( 'warnings' === $key ) {
				continue; // Machine codes are explained in words elsewhere.
			}
			$label = is_int( $key ) ? '#' . ( $key + 1 ) : self::humanise( $key );
			if ( is_array( $value ) ) {
				if ( ! $value ) {
					continue;
				}
				$scalars = true;
				foreach ( $value as $one ) { $scalars = $scalars && ! is_array( $one ); }
				$cell = $scalars && array_keys( $value ) === range( 0, count( $value ) - 1 )
					? esc_html( implode( ', ', array_map( function ( $v ) { return null === $v ? 'not recorded' : (string) $v; }, $value ) ) )
					: self::breakdown_html( $value, $depth + 1 );
				if ( '' === $cell ) {
					continue;
				}
			} elseif ( null === $value || '' === $value ) {
				$cell = '<span class="brc-unknown">' . esc_html__( 'Not recorded', 'breakfast-review-club' ) . '</span>';
			} elseif ( is_bool( $value ) ) {
				$cell = esc_html( $value ? __( 'Yes', 'breakfast-review-club' ) : __( 'No', 'breakfast-review-club' ) );
			} elseif ( is_numeric( $value ) ) {
				$cell = esc_html( rtrim( rtrim( number_format( (float) $value, 3, '.', '' ), '0' ), '.' ) );
			} else {
				$cell = esc_html( self::humanise( (string) $value ) );
			}
			$html .= '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $cell . '</td></tr>';
		}
		return $html . '</tbody></table></div>';
	}

	private static function working_html( $entity_type, $entity_id ) {
		$result = BRC_Data::score_result( $entity_type, $entity_id );
		if ( ! $result ) {
			return '<p>' . esc_html__( 'No stored calculation yet.', 'breakfast-review-club' ) . '</p>';
		}
		$html = '';
		if ( null !== $result['completeness'] ) {
			$html .= '<p class="brc-note">' . esc_html( sprintf( __( 'Evidence completeness %d%%. Missing elements are excluded and the remaining weights re-normalised — never counted as zero.', 'breakfast-review-club' ), round( $result['completeness'] * 100 ) ) ) . '</p>';
		}
		$penalties = is_array( $result['penalties'] ) ? $result['penalties'] : array();
		if ( ! empty( $penalties['food'] ) || ! empty( $penalties['service'] ) ) {
			$html .= '<p>' . esc_html( sprintf(
				__( 'Capped issue penalties applied: food −%1$s, service −%2$s.', 'breakfast-review-club' ),
				number_format( (float) ( isset( $penalties['food'] ) ? $penalties['food'] : 0 ), 2 ),
				number_format( (float) ( isset( $penalties['service'] ) ? $penalties['service'] : 0 ), 2 )
			) ) . '</p>';
		}
		$html .= '<details class="brc-working"><summary>' . esc_html__( 'Show the full working', 'breakfast-review-club' ) . '</summary>'
			. self::breakdown_html( is_array( $result['breakdown'] ) ? $result['breakdown'] : array() ) . '</details>';
		return $html;
	}

	private static function tags_html( $entity_type, $entity_id ) {
		$tags = BRC_Data::tags_for( $entity_type, $entity_id );
		if ( ! $tags ) {
			return '';
		}
		$html = '<p class="brc-tags">';
		foreach ( $tags as $tag ) {
			$html .= '<span class="brc-tag">' . esc_html( $tag['label'] ) . '</span> ';
		}
		return $html . '</p>';
	}

	private static function review_html( $review_id ) {
		$review = BRC_Data::get_review( $review_id );
		$visit  = $review ? BRC_Data::get_visit( (int) $review['visit_id'] ) : null;
		$venue  = $visit ? self::public_venue( (int) $visit['venue_id'] ) : null;
		if ( ! $review || 'published' !== $review['status'] || ! $visit || 'published' !== $visit['status'] || ! $venue ) {
			return self::not_found( __( 'review', 'breakfast-review-club' ) );
		}
		$scores = BRC_Data::scores( 'person_review', (int) $review['id'] );
		$latest = self::latest_facts( (int) $venue['id'] );
		$html   = '<div class="brc brc-review"><h2><a href="' . esc_url( BRC_Data::venue_url( $venue, self::$base ) ) . '">' . esc_html( $venue['name'] ) . '</a></h2>'
			. '<p class="brc-evidence">' . esc_html( self::date_label( $visit['visit_date'] ) )
			. ( $visit['visit_time'] ? ' · ' . esc_html( substr( $visit['visit_time'], 0, 5 ) ) : '' )
			. ' · <a href="' . esc_url( BRC_Data::reviewer_url( (int) $review['reviewer_user_id'], self::$base ) ) . '">'
			. esc_html( BRC_Data::display_name( (int) $review['reviewer_user_id'] ) ) . '</a> · '
			. esc_html( 'drink_only' === $review['review_type'] ? __( 'Drink only — no breakfast headline', 'breakfast-review-club' ) : self::humanise( $review['dish_template'] ) ) . '</p>';
		$html .= '<div class="brc-split"><section class="brc-panel"><h3>' . esc_html__( 'How good was it?', 'breakfast-review-club' ) . '</h3>';
		if ( isset( $scores['headline'] ) ) {
			$html .= '<p class="brc-score brc-score-large"><span class="brc-score-number">' . esc_html( BRC_Data::format_score( $scores['headline'] ) )
				. '</span> <span class="brc-note">/ 10</span> <strong>' . esc_html( BRC_Data::verdict_for( $scores['headline'] ) ) . '</strong></p>';
		}
		$html .= self::review_signals_html( $review );
		$html .= self::score_bars( $scores, array( 'breakfast', 'dish', 'drink', 'service', 'comfort', 'value' ) );
		foreach ( self::child_rows( 'dish_observations', 'person_review_id', (int) $review['id'] ) as $dish ) {
			$values = BRC_Data::decode( $dish['template_values'] );
			$html .= '<p class="brc-note">' . esc_html( self::humanise( $dish['dish_type'] )
				. ( ! empty( $values['dish_name'] ) ? ': ' . $values['dish_name'] : '' )
				. ( null !== self::num( $dish['price'] ) ? ' · ' . sprintf( __( 'paid %s', 'breakfast-review-club' ), self::price_label( $dish['price'], $dish['currency'] ) ) : '' ) ) . '</p>';
		}
		foreach ( self::child_rows( 'drink_observations', 'person_review_id', (int) $review['id'] ) as $drink ) {
			if ( 'ordered' === $drink['ordered_status'] ) {
				$html .= '<p class="brc-note">' . esc_html( self::humanise( $drink['drink_type'] ? $drink['drink_type'] : 'drink' )
					. ( null !== self::num( $drink['price'] ) ? ' · ' . sprintf( __( 'paid %s', 'breakfast-review-club' ), self::price_label( $drink['price'], $drink['currency'] ) ) : '' ) ) . '</p>';
			}
		}
		$html .= self::tags_html( 'person_review', (int) $review['id'] );
		$html .= '</section><section class="brc-panel"><h3>' . esc_html__( 'Will it work for me?', 'breakfast-review-club' ) . '</h3>'
			. self::key_facts_html( $latest ) . self::room_line( $latest ) . '</section></div>';
		$html .= '<section class="brc-narrative"><h3>' . esc_html__( 'In short', 'breakfast-review-club' ) . '</h3>'
			. self::narrative_html( 'person_review', (int) $review['id'], $venue, $visit, $review ) . '</section>';
		if ( ! empty( $review['comment'] ) ) {
			$html .= '<section><h3>' . esc_html__( 'In their own words', 'breakfast-review-club' ) . '</h3><blockquote class="brc-comment">'
				. wpautop( esc_html( $review['comment'] ) )
				. '<cite>' . esc_html( BRC_Data::display_name( (int) $review['reviewer_user_id'] ) ) . '</cite></blockquote></section>';
		}
		$html .= '<h3>' . esc_html__( 'The working', 'breakfast-review-club' ) . '</h3>' . self::working_html( 'person_review', (int) $review['id'] );
		$own_facts = self::published_facts( (int) $venue['id'], (int) $visit['id'], (int) $review['id'] );
		if ( $own_facts ) {
			$html .= '<h3>' . esc_html__( 'Facts observed on this visit', 'breakfast-review-club' ) . '</h3>' . self::facts_table( $own_facts );
		}
		$html .= self::photos_html( self::published_photos( (int) $venue['id'], 0, (int) $review['id'] ), $venue );
		$others = array_filter( self::visit_reviews( (int) $visit['id'] ), function ( $r ) use ( $review ) { return (int) $r['id'] !== (int) $review['id']; } );
		if ( $others ) {
			$html .= '<h3>' . esc_html__( 'Also at the table', 'breakfast-review-club' ) . '</h3>';
			foreach ( $others as $other ) {
				$html .= self::review_summary_html( $other, $visit );
			}
		}
		$html .= '<p><a href="' . esc_url( self::correction_url( $venue, 'person_review', (int) $review['id'] ) ) . '">'
			. esc_html__( 'Suggest a correction or reply', 'breakfast-review-club' ) . '</a></p>';
		return $html . '</div>';
	}

	private static function visit_html( $visit_id ) {
		$visit = BRC_Data::get_visit( $visit_id );
		$venue = $visit ? self::public_venue( (int) $visit['venue_id'] ) : null;
		if ( ! $visit || 'published' !== $visit['status'] || ! $venue ) {
			return self::not_found( __( 'visit', 'breakfast-review-club' ) );
		}
		$legacy = 'legacy_joint' === $visit['visit_type'];
		$scores = BRC_Data::scores( 'visit', (int) $visit['id'] );
		$latest = self::latest_facts( (int) $venue['id'] );
		$html   = '<div class="brc brc-review"><h2><a href="' . esc_url( BRC_Data::venue_url( $venue, self::$base ) ) . '">' . esc_html( $venue['name'] ) . '</a></h2>'
			. '<p class="brc-evidence">' . esc_html( self::date_label( $visit['visit_date'] ) )
			. ( $visit['visit_time'] ? ' · ' . esc_html( substr( $visit['visit_time'], 0, 5 ) ) : '' )
			. ( $legacy ? ' · ' . esc_html__( 'Legacy joint visit by the BRC team, counted once', 'breakfast-review-club' ) : '' )
			. ( ! empty( $visit['party_size'] ) ? ' · ' . esc_html( sprintf( __( 'party of %d', 'breakfast-review-club' ), $visit['party_size'] ) ) : '' ) . '</p>';
		$html .= '<div class="brc-split"><section class="brc-panel"><h3>' . esc_html__( 'How good was it?', 'breakfast-review-club' ) . '</h3>';
		if ( isset( $scores['headline'] ) ) {
			$html .= '<p class="brc-score brc-score-large"><span class="brc-score-number">' . esc_html( BRC_Data::format_score( $scores['headline'] ) )
				. '</span> <span class="brc-note">/ 10</span> <strong>' . esc_html( BRC_Data::verdict_for( $scores['headline'] ) ) . '</strong></p>';
		} else {
			$html .= '<p>' . esc_html__( 'No breakfast headline for this visit.', 'breakfast-review-club' ) . '</p>';
		}
		if ( $legacy ) {
			// Signals only. Any shared historic comment stays private
			// until an editorial pass and is never read here.
			$input   = BRC_Data::legacy_input( (int) $visit['id'] );
			$signals = isset( $input['signals'] ) && is_array( $input['signals'] ) ? $input['signals'] : array();
			$html .= self::review_signals_html( array(
				'would_return'    => isset( $signals['would_return'] ) ? $signals['would_return'] : '',
				'would_recommend' => isset( $signals['would_recommend'] ) ? $signals['would_recommend'] : null,
				'memorable'       => isset( $signals['memorable'] ) ? $signals['memorable'] : null,
			) );
		}
		$html .= self::score_bars( $scores, array( 'breakfast', 'full_english', 'avocado_toast', 'coffee', 'drink', 'service', 'comfort', 'value' ) );
		$html .= self::tags_html( 'visit', (int) $visit['id'] );
		$html .= '</section><section class="brc-panel"><h3>' . esc_html__( 'Will it work for me?', 'breakfast-review-club' ) . '</h3>'
			. self::key_facts_html( $latest ) . self::room_line( $latest ) . '</section></div>';
		$html .= '<section class="brc-narrative"><h3>' . esc_html__( 'In short', 'breakfast-review-club' ) . '</h3>'
			. self::narrative_html( 'visit', (int) $visit['id'], $venue, $visit ) . '</section>';
		$reviews = self::visit_reviews( (int) $visit['id'] );
		if ( $reviews ) {
			$html .= '<h3>' . esc_html__( 'Reviews from this visit', 'breakfast-review-club' ) . '</h3>';
			foreach ( $reviews as $review ) {
				$html .= self::review_summary_html( $review, $visit );
			}
		}
		$html .= '<h3>' . esc_html__( 'The working', 'breakfast-review-club' ) . '</h3>' . self::working_html( 'visit', (int) $visit['id'] );
		$visit_facts = self::published_facts( (int) $venue['id'], (int) $visit['id'] );
		if ( $visit_facts ) {
			$html .= '<h3>' . esc_html__( 'Facts observed on this visit', 'breakfast-review-club' ) . '</h3>' . self::facts_table( $visit_facts );
		}
		$html .= self::photos_html( self::published_photos( (int) $venue['id'], (int) $visit['id'] ), $venue );
		$html .= '<p><a href="' . esc_url( self::correction_url( $venue, 'visit', (int) $visit['id'] ) ) . '">'
			. esc_html__( 'Suggest a correction or reply', 'breakfast-review-club' ) . '</a></p>';
		return $html . '</div>';
	}

	// ------------------------------------------------------------------
	// [brc_reviewer] public profile. Public table only, ever.
	// ------------------------------------------------------------------

	public static function sc_reviewer( $atts ) {
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'id' => 0 ) );
		if ( self::get_int( 'brc_review' ) || self::get_int( 'brc_visit' ) || '' !== self::get_param( 'brc_venue' ) ) {
			return self::maybe_route();
		}
		$user_id = $atts['id'] ? absint( $atts['id'] ) : self::get_int( 'brc_reviewer' );
		return $user_id ? self::reviewer_html( $user_id ) : '<div class="brc"><p>' . esc_html__( 'Choose a reviewer from a review.', 'breakfast-review-club' ) . '</p></div>';
	}

	private static function reviewer_html( $user_id ) {
		global $wpdb;
		$user_id = absint( $user_id );
		$profile = BRC_Data::profile( $user_id );
		$public  = BRC_Data::public_profile( $user_id );
		if ( ! $profile && ! $public['published_reviews'] ) {
			return self::not_found( __( 'reviewer', 'breakfast-review-club' ) );
		}
		$reviews_t = BRC_Data::table( 'person_reviews' );
		$visits_t  = BRC_Data::table( 'visits' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.*, v.visit_date FROM $reviews_t r INNER JOIN $visits_t v ON v.id = r.visit_id WHERE r.reviewer_user_id = %d AND r.status = 'published' AND v.status = 'published' ORDER BY v.visit_date DESC, r.id DESC", $user_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
		$html = '<div class="brc brc-reviewer"><h2>' . esc_html( $public['display_name'] ) . '</h2>'
			. '<p class="brc-evidence">' . esc_html( 'team' === $public['reviewer_type'] ? __( 'BRC team', 'breakfast-review-club' ) : __( 'Club member', 'breakfast-review-club' ) )
			. ( $public['joined_year'] ? ' · ' . esc_html( sprintf( __( 'reviewing since %d', 'breakfast-review-club' ), $public['joined_year'] ) ) : '' )
			. ' · ' . esc_html( self::plural( $public['published_reviews'], __( 'published review', 'breakfast-review-club' ), __( 'published reviews', 'breakfast-review-club' ) ) )
			. ( $public['town'] ? ' · ' . esc_html( $public['town'] ) : '' ) . '</p>';
		if ( $public['bio'] ) {
			$html .= wpautop( esc_html( $public['bio'] ) );
		}
		$html .= '<h3>' . esc_html__( 'Published reviews', 'breakfast-review-club' ) . '</h3>';
		$shown = 0;
		foreach ( (array) $rows as $review ) {
			$venue = self::public_venue( (int) $review['venue_id'] );
			$visit = BRC_Data::get_visit( (int) $review['visit_id'] );
			if ( ! $venue || ! $visit ) {
				continue;
			}
			$shown++;
			$html .= '<article class="brc-visit-summary"><h4><a href="' . esc_url( BRC_Data::venue_url( $venue, self::$base ) ) . '">'
				. esc_html( $venue['name'] ) . '</a> <span class="brc-note">' . esc_html( self::date_label( $review['visit_date'] ) ) . '</span></h4>'
				. self::review_summary_html( $review, $visit ) . '</article>';
		}
		if ( ! $shown ) {
			$html .= '<p>' . esc_html__( 'No published reviews yet.', 'breakfast-review-club' ) . '</p>';
		}
		return $html . '</div>';
	}

	// ------------------------------------------------------------------
	// [brc_rankings] by intent, evidence counts always visible.
	// ------------------------------------------------------------------

	public static function sc_rankings( $atts ) {
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'intent' => 'overall', 'limit' => 0, 'town' => '', 'nav' => 'yes' ) );
		$routed = self::maybe_route();
		if ( null !== $routed ) {
			return $routed;
		}
		$intents = array(
			'overall' => __( 'Overall', 'breakfast-review-club' ), 'full_english' => 'Full English',
			'avocado' => __( 'Avocado on toast', 'breakfast-review-club' ), 'coffee' => __( 'Coffee', 'breakfast-review-club' ),
			'service' => __( 'Service', 'breakfast-review-club' ), 'comfort' => __( 'Venue comfort', 'breakfast-review-club' ),
			'quiet' => __( 'Quietest', 'breakfast-review-club' ), 'value' => __( 'Value', 'breakfast-review-club' ),
		);
		$intent = sanitize_key( self::get_param( 'brc_intent' ) ? self::get_param( 'brc_intent' ) : $atts['intent'] );
		if ( 'avocado_toast' === $intent ) {
			$intent = 'avocado';
		}
		if ( ! isset( $intents[ $intent ] ) ) {
			$intent = 'overall';
		}
		$rows = BRC_Data::rankings( $intent, array( 'town' => sanitize_text_field( $atts['town'] ), 'limit' => absint( $atts['limit'] ) ) );
		$html = '<div class="brc brc-rankings">';
		if ( 'no' !== $atts['nav'] ) {
			$html .= '<nav class="brc-intents" aria-label="' . esc_attr__( 'Ranking by intent', 'breakfast-review-club' ) . '">';
			foreach ( $intents as $key => $label ) {
				$html .= '<a href="' . esc_url( add_query_arg( 'brc_intent', $key, self::current_url() ) ) . '"'
					. ( $key === $intent ? ' aria-current="page" class="brc-current"' : '' ) . '>' . esc_html( $label ) . '</a> ';
			}
			$html .= '</nav>';
		}
		$html .= '<h3>' . esc_html( $intents[ $intent ] ) . '</h3>';
		if ( 'quiet' === $intent ) {
			$html .= '<p class="brc-note">' . esc_html__( 'Raw noise observed, 1 quiet to 5 very noisy, quietest first. Noise belongs to a day and time, so treat this as evidence, not a promise.', 'breakfast-review-club' ) . '</p>';
		}
		if ( ! $rows ) {
			return $html . '<p>' . esc_html__( 'No published evidence for this ranking yet.', 'breakfast-review-club' ) . '</p></div>';
		}
		$html .= '<ol class="brc-ranking-list">';
		foreach ( $rows as $row ) {
			$venue = $row['venue']; $summary = $row['summary'];
			$latest = self::latest_facts( (int) $venue['id'] );
			$html .= '<li><article class="brc-card"><h4><a href="' . esc_url( BRC_Data::venue_url( $venue, self::$base ) ) . '">'
				. esc_html( $venue['name'] ) . '</a>' . ( $venue['town'] ? ' <span class="brc-note">' . esc_html( $venue['town'] ) . '</span>' : '' ) . '</h4>';
			$html .= 'quiet' === $intent
				? self::score_bar( __( 'Noise', 'breakfast-review-club' ), $row['ranking_score'], 5, __( 'lower is quieter', 'breakfast-review-club' ) )
				: self::score_bar( $intents[ $intent ], $row['ranking_score'] );
			if ( 'overall' === $intent && $summary['verdict'] ) {
				$html .= '<p><strong>' . esc_html( $summary['verdict'] ) . '</strong></p>';
			}
			$html .= self::evidence_line( $summary )
				. self::signals_html( self::venue_signals( (int) $venue['id'] ) )
				. self::key_facts_html( $latest, true ) . self::room_line( $latest )
				. '</article></li>';
		}
		$html .= '</ol><p class="brc-note">' . esc_html__( 'Rankings use unrounded values, show their evidence, and apply no hidden shrinkage or recency decay. Closed venues leave current rankings.', 'breakfast-review-club' ) . '</p>';
		return $html . '</div>';
	}

	// ------------------------------------------------------------------
	// [brc_latest], [brc_stat], [brc_method].
	// ------------------------------------------------------------------

	public static function sc_latest( $atts ) {
		global $wpdb;
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'limit' => 5 ) );
		$routed = self::maybe_route();
		if ( null !== $routed ) {
			return $routed;
		}
		$visits_t = BRC_Data::table( 'visits' );
		$venues_t = BRC_Data::table( 'venues' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.* FROM $visits_t v INNER JOIN $venues_t n ON n.id = v.venue_id WHERE v.status = 'published' AND n.status IN ('active','closed') ORDER BY v.visit_date DESC, v.id DESC LIMIT %d", max( 1, min( 50, absint( $atts['limit'] ) ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
		$html = '<div class="brc brc-latest">';
		if ( ! $rows ) {
			return $html . '<p>' . esc_html__( 'No published visits yet.', 'breakfast-review-club' ) . '</p></div>';
		}
		foreach ( $rows as $visit ) {
			$venue = self::public_venue( (int) $visit['venue_id'] );
			if ( ! $venue ) {
				continue;
			}
			$summary = BRC_Data::venue_summary( (int) $venue['id'] );
			$html .= '<article class="brc-visit-summary"><h3><a href="' . esc_url( BRC_Data::visit_url( (int) $visit['id'], self::$base ) ) . '">'
				. esc_html( $venue['name'] ) . '</a> <span class="brc-note">' . esc_html( self::date_label( $visit['visit_date'] ) ) . '</span></h3>';
			if ( null !== self::num( $visit['headline_score'] ) ) {
				$html .= '<p class="brc-score"><span class="brc-score-number">' . esc_html( BRC_Data::format_score( $visit['headline_score'] ) )
					. '</span> <span class="brc-note">/ 10</span> <strong>' . esc_html( BRC_Data::verdict_for( (float) $visit['headline_score'] ) ) . '</strong></p>';
			}
			$html .= self::evidence_line( $summary );
			foreach ( self::visit_reviews( (int) $visit['id'] ) as $review ) {
				$html .= self::review_summary_html( $review, $visit );
			}
			$html .= '</article>';
		}
		return $html . '</div>';
	}

	public static function sc_stat( $atts ) {
		global $wpdb;
		$atts = self::atts( $atts, array( 'type' => '', 'label' => '' ) );
		$venues  = BRC_Data::table( 'venues' );
		$visits  = BRC_Data::table( 'visits' );
		$reviews = BRC_Data::table( 'person_reviews' );
		$type    = sanitize_key( $atts['type'] );
		// Bare [brc_stat] prints nothing: a number without a meaning is
		// decoration pretending to be evidence.
		if ( 'venues' === $type ) {
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $venues WHERE status = 'active'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			$label = __( 'venues', 'breakfast-review-club' );
		} elseif ( 'visits' === $type ) {
			$count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $visits v INNER JOIN $venues n ON n.id = v.venue_id WHERE v.status = 'published' AND n.status IN ('active','closed')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
			$label = __( 'published visits', 'breakfast-review-club' );
		} elseif ( 'reviews' === $type ) {
			// Person reviews plus legacy joint visits, each counted once.
			$people = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $reviews r INNER JOIN $visits v ON v.id = r.visit_id INNER JOIN $venues n ON n.id = v.venue_id WHERE r.status = 'published' AND v.status = 'published' AND n.status IN ('active','closed')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
			$legacy = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $visits v INNER JOIN $venues n ON n.id = v.venue_id WHERE v.status = 'published' AND v.visit_type = 'legacy_joint' AND n.status IN ('active','closed')" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
			$count = $people + $legacy;
			$label = __( 'published reviews', 'breakfast-review-club' );
		} elseif ( 'reviewers' === $type ) {
			$count = (int) $wpdb->get_var( "SELECT COUNT(DISTINCT reviewer_user_id) FROM $reviews WHERE status = 'published'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			$label = __( 'reviewers', 'breakfast-review-club' );
		} else {
			return '';
		}
		self::enqueue_css();
		$label = $atts['label'] ? sanitize_text_field( $atts['label'] ) : $label;
		return '<span class="brc-stat"><strong>' . esc_html( number_format_i18n( $count ) ) . '</strong> ' . esc_html( $label ) . '</span>';
	}

	public static function sc_method( $atts ) {
		self::enqueue_css();
		self::atts( $atts, array() );
		$method   = BRC_Data::active_method();
		$config   = is_array( $method['config'] ) ? $method['config'] : array();
		$settings = self::settings();
		$weights  = function ( $title, $values ) {
			if ( ! is_array( $values ) || ! $values ) {
				return '';
			}
			$html = '<h4>' . esc_html( $title ) . '</h4><div class="brc-table-wrap"><table class="brc-table"><tbody>';
			foreach ( $values as $key => $value ) {
				if ( is_array( $value ) ) {
					continue;
				}
				$html .= '<tr><th scope="row">' . esc_html( self::humanise( $key ) ) . '</th><td>'
					. esc_html( is_numeric( $value ) ? rtrim( rtrim( number_format( (float) $value, 2, '.', '' ), '0' ), '.' ) . '%' : (string) $value ) . '</td></tr>';
			}
			return $html . '</tbody></table></div>';
		};
		$get = function ( $key ) use ( $config ) { return isset( $config[ $key ] ) ? $config[ $key ] : array(); };
		$html = '<div class="brc brc-method"><h3>' . esc_html( sprintf( __( 'Method %s', 'breakfast-review-club' ), $method['label'] ) ) . '</h3>'
			. '<p>' . esc_html__( 'Scores answer "how good was it?" Dated facts answer "will it work for me?" Never bury the second answer inside the first. This page is drawn from the active method record, so it cannot drift from the arithmetic.', 'breakfast-review-club' ) . '</p>';
		$html .= $weights( __( 'Headline', 'breakfast-review-club' ), $get( 'headline' ) );
		$html .= '<p>' . esc_html__( 'Step-free access, toilets, parking, noise, view, dogs and similar facts carry zero headline points. They are prominent, dated and filterable instead of being averaged away, and there is no single accessibility score. Would return, would recommend and memorable are shown as signals, not scored.', 'breakfast-review-club' ) . '</p>';
		$html .= $weights( __( 'Breakfast', 'breakfast-review-club' ), $get( 'breakfast' ) );
		$html .= $weights( __( 'Drink', 'breakfast-review-club' ), $get( 'drink' ) );
		$fe = $get( 'full_english' );
		$html .= $weights( 'Full English', $fe );
		if ( ! empty( $fe['core_components'] ) ) {
			$html .= '<p>' . esc_html( sprintf( __( 'Benchmark components: %s. Served, not offered, sold out, declined and swapped are different states; a declined item is excluded from quality and coverage.', 'breakfast-review-club' ), implode( ', ', array_map( array( __CLASS__, 'humanise' ), $fe['core_components'] ) ) ) ) . '</p>';
		}
		$html .= $weights( __( 'Toast and table', 'breakfast-review-club' ), isset( $fe['toast_table_parts'] ) ? $fe['toast_table_parts'] : array() );
		$html .= $weights( __( 'Avocado on toast', 'breakfast-review-club' ), $get( 'avocado_toast' ) );
		$html .= '<p>' . esc_html__( 'A dish that is not available is not scored and not penalised. It is shown as a dated fact.', 'breakfast-review-club' ) . '</p>';
		$html .= $weights( __( 'Other breakfast', 'breakfast-review-club' ), $get( 'other_dish' ) );
		$html .= $weights( __( 'Service', 'breakfast-review-club' ), $get( 'service' ) );
		$html .= $weights( __( 'Venue comfort', 'breakfast-review-club' ), $get( 'comfort' ) );
		$html .= '<p>' . esc_html__( 'Noise is also kept raw, 1 quiet to 5 very noisy at the time of the visit, because a comfort average does not tell a noise-sensitive person what they need. Comfort is not an accessibility score.', 'breakfast-review-club' ) . '</p>';
		$html .= $weights( __( 'Value', 'breakfast-review-club' ), $get( 'value' ) );
		$penalties = $get( 'issue_penalties' );
		if ( $penalties ) {
			$html .= '<h4>' . esc_html__( 'Issue codes', 'breakfast-review-club' ) . '</h4><p>'
				. esc_html( sprintf(
					__( 'Problem codes carry capped penalties (food up to −%1$s, service up to −%2$s, scores floor at 0) and serious codes always need a moderator, so a serious issue cannot hide behind generous component scores.', 'breakfast-review-club' ),
					number_format( (float) ( isset( $penalties['food']['cap'] ) ? $penalties['food']['cap'] : 0 ), 2 ),
					number_format( (float) ( isset( $penalties['service']['cap'] ) ? $penalties['service']['cap'] : 0 ), 2 )
				) ) . '</p>';
		}
		if ( ! empty( $config['verdicts'] ) ) {
			$html .= '<h4>' . esc_html__( 'Verdicts', 'breakfast-review-club' ) . '</h4><div class="brc-table-wrap"><table class="brc-table"><tbody>';
			foreach ( $config['verdicts'] as $band ) {
				$html .= '<tr><th scope="row">' . esc_html( number_format( (float) $band['minimum'], 2 ) . '+' ) . '</th><td>' . esc_html( $band['label'] ) . '</td></tr>';
			}
			$html .= '</tbody></table></div><p class="brc-note">' . esc_html__( 'Verdicts always sit beside visit count and date.', 'breakfast-review-club' ) . '</p>';
		}
		$html .= '<h4>' . esc_html__( 'Missing, unknown and repeat visits', 'breakfast-review-club' ) . '</h4><p>'
			. esc_html( sprintf(
				__( 'Unknown is never zero and never no: missing elements are excluded and the remaining weights re-normalised. A food headline needs at least %1$d%% of the dish template by weight. Drink-only visits have no breakfast headline. Each visit keeps its own score and a venue overall is the mean of its published visit scores, so repeat visits matter and a large party does not outweigh a solo morning. Evidence older than %2$d months is flagged as needing a revisit; there is no hidden recency decay. Reviewers pay like normal customers: no freebies, invites or comps.', 'breakfast-review-club' ),
				(int) $settings['scoring']['minimum_dish_weight_percent'], (int) $settings['scoring']['stale_evidence_months']
			) ) . '</p>';
		return $html . '</div>';
	}

	// ------------------------------------------------------------------
	// [brc_map] manual confirmed pins only, list always underneath.
	// ------------------------------------------------------------------

	public static function sc_map( $atts ) {
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'town' => '', 'height' => 460 ) );
		$routed = self::maybe_route();
		if ( null !== $routed ) {
			return $routed;
		}
		$settings = self::settings();
		$display  = isset( $settings['display'] ) ? $settings['display'] : array();
		$venues   = BRC_Data::venues( 'active', array( 'town' => sanitize_text_field( $atts['town'] ) ) );
		$pins = array(); $unpinned = 0;
		foreach ( $venues as $venue ) {
			if ( empty( $venue['pin_confirmed'] ) || null === self::num( $venue['latitude'] ) || null === self::num( $venue['longitude'] ) ) {
				$unpinned++;
				continue;
			}
			$summary = BRC_Data::venue_summary( (int) $venue['id'] );
			$latest  = self::latest_facts( (int) $venue['id'] );
			$pins[]  = array(
				'venue' => $venue, 'summary' => $summary, 'latest' => $latest,
				'marker' => array(
					'name'  => $venue['name'],
					'town'  => $venue['town'],
					'lat'   => (float) $venue['latitude'],
					'lng'   => (float) $venue['longitude'],
					'url'   => BRC_Data::venue_url( $venue, self::$base ),
					'score' => null === $summary['headline'] ? '' : BRC_Data::format_score( $summary['headline'] ) . ' / 10 — ' . $summary['verdict'],
					'evidence' => $summary['has_evidence']
						? self::plural( $summary['visits'], 'visit', 'visits' ) . ', last ' . self::date_label( $summary['last_visit'] )
						: __( 'No published visit yet', 'breakfast-review-club' ),
					'access' => isset( $latest['step_free_entrance'] )
						? __( 'Step-free entrance: ', 'breakfast-review-club' ) . self::fact_value_label( 'step_free_entrance', $latest['step_free_entrance']['fact_value'] ) . ' (' . self::date_label( $latest['step_free_entrance']['observed_on'] ) . ')'
						: __( 'Access not recorded yet', 'breakfast-review-club' ),
				),
			);
		}
		$provider = isset( $display['map_provider'] ) ? $display['map_provider'] : 'openstreetmap';
		$html = '<div class="brc brc-map">';
		if ( 'openstreetmap' === $provider && $pins ) {
			$tile_url = ! empty( $display['map_tile_url'] ) ? $display['map_tile_url'] : 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';
			$credit   = ! empty( $display['map_attribution'] ) ? $display['map_attribution'] : '© OpenStreetMap contributors';
			// Visible attribution with the copyright link, whatever the
			// setting's plain text says around it.
			$attribution = str_replace(
				'OpenStreetMap',
				'<a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap</a>',
				esc_html( $credit )
			);
			$config = array(
				'tileUrl'     => $tile_url,
				'attribution' => $attribution,
				'centre'      => ( isset( $display['map_centre_lat'] ) && '' !== $display['map_centre_lat'] && isset( $display['map_centre_lng'] ) && '' !== $display['map_centre_lng'] )
					? array( (float) $display['map_centre_lat'], (float) $display['map_centre_lng'] ) : null,
				'markers'     => wp_list_pluck( $pins, 'marker' ),
			);
			wp_enqueue_style( 'brc-leaflet' );
			wp_enqueue_script( 'brc-map' );
			$height = max( 260, min( 800, absint( $atts['height'] ) ) );
			$html .= '<div class="brc-map-canvas" style="height:' . (int) $height . 'px" role="application" aria-label="'
				. esc_attr__( 'Map of reviewed venues. The same venues are listed below the map.', 'breakfast-review-club' )
				. '" data-brc-map="' . esc_attr( wp_json_encode( $config ) ) . '"><p class="brc-note">'
				. esc_html__( 'Map loading. Every pinned venue is also in the list below.', 'breakfast-review-club' ) . '</p></div>';
		} elseif ( 'google' === $provider ) {
			$html .= '<p class="brc-note">' . esc_html__( 'The Google map provider is not configured in this plugin, so here is the list instead of a broken map.', 'breakfast-review-club' ) . '</p>';
		}
		if ( $unpinned ) {
			$html .= '<p class="brc-note">' . esc_html( sprintf( __( '%d active venue(s) have no manually confirmed pin and are not guessed onto the map.', 'breakfast-review-club' ), $unpinned ) ) . '</p>';
		}
		$html .= '<div class="brc-grid">';
		foreach ( $pins as $pin ) {
			$html .= self::venue_card( $pin['venue'], $pin['summary'], $pin['latest'] );
		}
		$html .= '</div>';
		if ( ! $pins ) {
			$html .= '<p>' . esc_html__( 'No confirmed pins yet.', 'breakfast-review-club' ) . '</p>';
		}
		return $html . '</div>';
	}

	// ------------------------------------------------------------------
	// Reviewer access, notices, [brc_my_reviews].
	// ------------------------------------------------------------------

	/**
	 * Who may use the review form: logged in, brc_submit_reviews, and an
	 * approved profile. Managers are allowed and get an approved profile
	 * ensured, so the founding team is never locked out by its own gate.
	 * Returns true, or the reason in words.
	 */
	private static function submit_access() {
		if ( ! is_user_logged_in() ) {
			return __( 'Please log in to write a review. Registration is closed while the founding team tests the club.', 'breakfast-review-club' );
		}
		$user_id = get_current_user_id();
		$manager = current_user_can( 'brc_manage' ) || current_user_can( 'manage_options' );
		if ( ! $manager && ! current_user_can( 'brc_submit_reviews' ) ) {
			return __( 'Your account does not have reviewer access yet.', 'breakfast-review-club' );
		}
		$profile = $manager
			? BRC_Data::ensure_profile( $user_id, array( 'approval_status' => 'approved' ) )
			: BRC_Data::ensure_profile( $user_id );
		if ( ! $profile ) {
			return __( 'Your reviewer profile could not be found.', 'breakfast-review-club' );
		}
		if ( in_array( $profile['approval_status'], array( 'suspended', 'rejected', 'closed' ), true ) ) {
			return __( 'Your reviewer profile is not active. Please contact the club.', 'breakfast-review-club' );
		}
		$settings = self::settings();
		if ( ! $manager && ! empty( $settings['members']['approval_required'] ) && 'approved' !== $profile['approval_status'] ) {
			return __( 'Your reviewer profile is waiting for approval.', 'breakfast-review-club' );
		}
		return true;
	}

	private static function set_notice( $success, $errors = array() ) {
		set_transient(
			'brc_notice_' . get_current_user_id(),
			array( 'success' => array_values( (array) $success ), 'errors' => array_values( (array) $errors ) ),
			10 * MINUTE_IN_SECONDS
		);
	}

	private static function notice_html() {
		$notice = get_transient( 'brc_notice_' . get_current_user_id() );
		if ( ! is_array( $notice ) ) {
			return '';
		}
		delete_transient( 'brc_notice_' . get_current_user_id() );
		$html = '';
		foreach ( isset( $notice['success'] ) ? $notice['success'] : array() as $message ) {
			$html .= '<p class="brc-notice brc-notice-success" role="status">' . esc_html( $message ) . '</p>';
		}
		foreach ( isset( $notice['errors'] ) ? $notice['errors'] : array() as $message ) {
			$html .= '<p class="brc-notice brc-notice-error" role="alert">' . esc_html( $message ) . '</p>';
		}
		return $html;
	}

	public static function sc_my_reviews( $atts ) {
		global $wpdb;
		self::enqueue_css();
		$atts = self::atts( $atts, array( 'form_url' => '' ) );
		// A My Reviews page can hold the form too: brc_form=1 or brc_edit.
		if ( ! $atts['form_url'] && ( self::get_int( 'brc_form' ) || self::get_int( 'brc_edit' ) ) ) {
			return self::review_form_html();
		}
		$access = self::submit_access();
		$html   = '<div class="brc brc-my-reviews">' . self::notice_html();
		if ( true !== $access ) {
			$html .= '<p>' . esc_html( $access ) . '</p>';
			if ( ! is_user_logged_in() ) {
				$html .= '<p><a href="' . esc_url( wp_login_url( self::current_url() ) ) . '">' . esc_html__( 'Log in', 'breakfast-review-club' ) . '</a></p>';
			}
			return $html . '</div>';
		}
		$form_base = $atts['form_url'] ? esc_url_raw( $atts['form_url'] ) : add_query_arg( 'brc_form', 1, self::current_url() );
		$html .= '<p><a class="brc-button" href="' . esc_url( $form_base ) . '">' . esc_html__( 'Write a review', 'breakfast-review-club' ) . '</a></p>';
		$reviews_t = BRC_Data::table( 'person_reviews' );
		$visits_t  = BRC_Data::table( 'visits' );
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT r.*, v.visit_date, v.status AS visit_status FROM $reviews_t r INNER JOIN $visits_t v ON v.id = r.visit_id WHERE r.reviewer_user_id = %d ORDER BY v.visit_date DESC, r.id DESC", get_current_user_id() ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
		if ( ! $rows ) {
			return $html . '<p>' . esc_html__( 'No reviews yet. Breakfast deserves standards — and a first visit.', 'breakfast-review-club' ) . '</p></div>';
		}
		$html .= '<div class="brc-table-wrap"><table class="brc-table"><thead><tr><th>' . esc_html__( 'Venue', 'breakfast-review-club' )
			. '</th><th>' . esc_html__( 'Date', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Dish', 'breakfast-review-club' )
			. '</th><th>' . esc_html__( 'Headline', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Status', 'breakfast-review-club' )
			. '</th><th></th></tr></thead><tbody>';
		foreach ( $rows as $review ) {
			$venue = BRC_Data::get_venue( (int) $review['venue_id'] );
			$html .= '<tr><td>' . esc_html( $venue ? $venue['name'] : __( 'Venue removed', 'breakfast-review-club' ) ) . '</td>'
				. '<td>' . esc_html( self::date_label( $review['visit_date'] ) ) . '</td>'
				. '<td>' . esc_html( 'drink_only' === $review['review_type'] ? __( 'Drink only', 'breakfast-review-club' ) : self::humanise( $review['dish_template'] ) ) . '</td>'
				. '<td>' . esc_html( null === self::num( $review['headline_score'] ) ? '—' : BRC_Data::format_score( $review['headline_score'] ) ) . '</td>'
				. '<td><span class="brc-status brc-status-' . esc_attr( $review['status'] ) . '">' . esc_html( self::humanise( $review['status'] ) ) . '</span>'
				. ( 'rejected' === $review['status'] && ! empty( $review['moderation_note'] ) ? '<br><span class="brc-note">' . esc_html( $review['moderation_note'] ) . '</span>' : '' ) . '</td><td>';
			if ( in_array( $review['status'], array( 'draft', 'pending', 'published' ), true ) ) {
				$edit_url = $atts['form_url']
					? add_query_arg( 'brc_edit', (int) $review['id'], esc_url_raw( $atts['form_url'] ) )
					: add_query_arg( 'brc_edit', (int) $review['id'], self::current_url() );
				$html .= '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'breakfast-review-club' ) . '</a> ';
			}
			if ( 'published' === $review['status'] && $venue ) {
				$html .= '<a href="' . esc_url( BRC_Data::review_url( (int) $review['id'], self::$base ) ) . '">' . esc_html__( 'View', 'breakfast-review-club' ) . '</a>';
			}
			$html .= '</td></tr>';
		}
		return $html . '</tbody></table></div><p class="brc-note">'
			. esc_html__( 'Editing a published review takes it out of public view; submitting the edit sends it back to moderation.', 'breakfast-review-club' ) . '</p></div>';
	}

	// ------------------------------------------------------------------
	// [brc_review_form] rendering. Phone first: minimal required fields,
	// blank means unknown, drafts save, detail is invited not extracted.
	// ------------------------------------------------------------------

	private static function field_id( $name ) {
		return 'brc-' . sanitize_title( str_replace( array( '[', ']' ), '-', $name ) );
	}

	private static function score_field( $name, $label, $value, $help = '' ) {
		return '<label class="brc-field" for="' . esc_attr( self::field_id( $name ) ) . '"><span>' . esc_html( $label ) . '</span>'
			. '<input type="number" id="' . esc_attr( self::field_id( $name ) ) . '" name="' . esc_attr( $name )
			. '" min="0" max="10" step="0.5" inputmode="decimal" value="' . esc_attr( null === self::num( $value ) ? '' : (string) (float) $value ) . '">'
			. ( $help ? '<small>' . esc_html( $help ) . '</small>' : '' ) . '</label>';
	}

	private static function select_field( $name, $label, $options, $current, $help = '' ) {
		$html = '<label class="brc-field" for="' . esc_attr( self::field_id( $name ) ) . '"><span>' . esc_html( $label ) . '</span>'
			. '<select id="' . esc_attr( self::field_id( $name ) ) . '" name="' . esc_attr( $name ) . '">';
		foreach ( $options as $value => $text ) {
			$html .= '<option value="' . esc_attr( $value ) . '" ' . selected( (string) $value, (string) $current, false ) . '>' . esc_html( $text ) . '</option>';
		}
		return $html . '</select>' . ( $help ? '<small>' . esc_html( $help ) . '</small>' : '' ) . '</label>';
	}

	private static function text_field( $name, $label, $value, $type = 'text', $attrs = '' ) {
		return '<label class="brc-field" for="' . esc_attr( self::field_id( $name ) ) . '"><span>' . esc_html( $label ) . '</span>'
			. '<input type="' . esc_attr( $type ) . '" id="' . esc_attr( self::field_id( $name ) ) . '" name="' . esc_attr( $name )
			. '" value="' . esc_attr( (string) $value ) . '"' . $attrs . '></label>';
	}

	/** Nested array value or null. */
	private static function in( $data, $keys ) {
		foreach ( (array) $keys as $key ) {
			if ( ! is_array( $data ) || ! array_key_exists( $key, $data ) ) {
				return null;
			}
			$data = $data[ $key ];
		}
		return $data;
	}

	private static function templates() {
		$settings = self::settings();
		$all = array(
			'full_english'   => 'Full English',
			'avocado_toast'  => __( 'Avocado on toast', 'breakfast-review-club' ),
			'other'          => __( 'Other breakfast', 'breakfast-review-club' ),
			'drink_only'     => __( 'Drink only (no breakfast headline)', 'breakfast-review-club' ),
		);
		foreach ( array_keys( $all ) as $key ) {
			if ( isset( $settings['reviews'][ 'template_' . $key ] ) && empty( $settings['reviews'][ 'template_' . $key ] ) ) {
				unset( $all[ $key ] );
			}
		}
		return $all;
	}

	/** Recent standard visits an approved reviewer may join. */
	private static function joinable_visits( $venue_id = 0 ) {
		global $wpdb;
		$visits_t = BRC_Data::table( 'visits' );
		$venues_t = BRC_Data::table( 'venues' );
		$since    = gmdate( 'Y-m-d', current_time( 'timestamp' ) - 180 * DAY_IN_SECONDS );
		$where    = "v.visit_type = 'standard' AND v.status IN ('draft','pending','published') AND n.status = 'active' AND v.visit_date >= %s";
		$params   = array( $since );
		if ( $venue_id ) {
			$where .= ' AND v.venue_id = %d';
			$params[] = absint( $venue_id );
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT v.*, n.name AS venue_name FROM $visits_t v INNER JOIN $venues_t n ON n.id = v.venue_id WHERE $where ORDER BY v.visit_date DESC, v.id DESC LIMIT 25", $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
		return $rows ? $rows : array();
	}

	public static function sc_review_form( $atts ) {
		self::enqueue_css();
		self::atts( $atts, array() );
		return self::review_form_html();
	}

	private static function review_form_html() {
		$access = self::submit_access();
		$html   = '<div class="brc brc-form-wrap">' . self::notice_html();
		if ( true !== $access ) {
			$html .= '<p>' . esc_html( $access ) . '</p>';
			if ( ! is_user_logged_in() ) {
				$html .= '<p><a href="' . esc_url( wp_login_url( self::current_url() ) ) . '">' . esc_html__( 'Log in', 'breakfast-review-club' ) . '</a></p>';
			}
			return $html . '</div>';
		}
		$user_id  = get_current_user_id();
		$settings = self::settings();
		$review   = null; $visit = null; $input = array();
		$edit_id  = self::get_int( 'brc_edit' );
		if ( $edit_id ) {
			$review = BRC_Data::get_review( $edit_id );
			if ( ! $review || (int) $review['reviewer_user_id'] !== $user_id ) {
				return $html . '<p>' . esc_html__( 'That review is not yours to edit.', 'breakfast-review-club' ) . '</p></div>';
			}
			if ( ! in_array( $review['status'], array( 'draft', 'pending', 'published' ), true ) ) {
				return $html . '<p>' . esc_html__( 'That review cannot be edited here. Please contact a moderator.', 'breakfast-review-club' ) . '</p></div>';
			}
			$visit = BRC_Data::get_visit( (int) $review['visit_id'] );
			$input = BRC_Data::person_input( $edit_id );
			$input = is_array( $input ) ? $input : array();
		}
		$dish    = isset( $input['dish'] ) && is_array( $input['dish'] ) ? $input['dish'] : array();
		$drink   = isset( $input['drink'] ) && is_array( $input['drink'] ) ? $input['drink'] : array();
		$service = isset( $input['service'] ) && is_array( $input['service'] ) ? $input['service'] : array();
		$comfort = isset( $input['comfort'] ) && is_array( $input['comfort'] ) ? $input['comfort'] : array();
		$value   = isset( $input['value'] ) && is_array( $input['value'] ) ? $input['value'] : array();
		$issues  = isset( $input['issues'] ) && is_array( $input['issues'] ) ? $input['issues'] : array( 'food' => array(), 'service' => array() );
		$template = $review ? ( 'drink_only' === $review['review_type'] ? 'drink_only' : $review['dish_template'] ) : sanitize_key( self::get_param( 'brc_template' ) );
		$templates = self::templates();
		if ( $template && ! isset( $templates[ $template ] ) && $review ) {
			$templates[ $template ] = self::humanise( $template ); // An existing review keeps its template.
		}
		if ( ! isset( $templates[ $template ] ) ) {
			$template = $templates ? key( $templates ) : '';
		}
		$venues   = BRC_Data::venues( 'active' );
		$venue_id = $visit ? (int) $visit['venue_id'] : self::get_int( 'brc_venue_id' );
		$shared   = $visit && count( self::visit_reviews( (int) $visit['id'], false ) ) > 1;

		if ( $review && self::get_int( 'brc_preview' ) ) {
			$html .= self::preview_html( $review, $visit );
		}
		$html .= '<h3>' . esc_html( $review ? __( 'Edit your review', 'breakfast-review-club' ) : __( 'Write a review', 'breakfast-review-club' ) ) . '</h3>'
			. '<p class="brc-note">' . esc_html__( 'One review per person, for the dish you ate. Scores are 0-10; leave anything you did not check or that does not apply blank — blank is unknown, never zero. Drafts save, so a café table form need not feel like a tax return.', 'breakfast-review-club' ) . '</p>';
		if ( $review && 'published' === $review['status'] ) {
			$html .= '<p class="brc-notice brc-notice-error">' . esc_html__( 'This review is published. Saving any edit takes it out of public view; submitting sends it back to moderation.', 'breakfast-review-club' ) . '</p>';
		}
		if ( ! $review && $venues ) {
			// A plain GET step so practical facts can prefill from the
			// chosen venue without any script.
			$html .= '<form class="brc-filters" method="get" action="' . esc_url( self::current_url() ) . '">'
				. ( self::get_int( 'brc_form' ) ? '<input type="hidden" name="brc_form" value="1">' : '' )
				. '<label>' . esc_html__( 'Start with a venue (loads its last known facts)', 'breakfast-review-club' ) . ' <select name="brc_venue_id"><option value="">'
				. esc_html__( 'Choose…', 'breakfast-review-club' ) . '</option>';
			foreach ( $venues as $one ) {
				$html .= '<option value="' . (int) $one['id'] . '" ' . selected( (int) $one['id'], $venue_id, false ) . '>'
					. esc_html( $one['name'] . ( $one['town'] ? ' — ' . $one['town'] : '' ) ) . '</option>';
			}
			$html .= '</select></label><button type="submit">' . esc_html__( 'Load facts', 'breakfast-review-club' ) . '</button></form>';
		}

		$html .= '<form class="brc-review-form" method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="brc_save_review">'
			. '<input type="hidden" name="brc_review_id" value="' . ( $review ? (int) $review['id'] : 0 ) . '">'
			. '<input type="hidden" name="brc_return_url" value="' . esc_url( self::current_url() ) . '">'
			. wp_nonce_field( 'brc_save_review', '_brc_nonce', true, false );

		// Visit.
		$html .= '<fieldset><legend>' . esc_html__( 'The visit', 'breakfast-review-club' ) . '</legend>';
		if ( $shared ) {
			$venue = BRC_Data::get_venue( $venue_id );
			$html .= '<p>' . esc_html( sprintf( __( 'Shared visit: %1$s, %2$s. Venue and date are locked because other reviewers are on this visit; your own review below is yours alone.', 'breakfast-review-club' ), $venue ? $venue['name'] : '', self::date_label( $visit['visit_date'] ) ) ) . '</p>'
				. '<input type="hidden" name="brc[venue_id]" value="' . (int) $venue_id . '">'
				. '<input type="hidden" name="brc[visit_date]" value="' . esc_attr( $visit['visit_date'] ) . '">';
		} else {
			$options = array( '' => __( 'Choose a venue…', 'breakfast-review-club' ) );
			foreach ( $venues as $one ) {
				$options[ (int) $one['id'] ] = $one['name'] . ( $one['town'] ? ' — ' . $one['town'] : '' );
			}
			if ( $visit && ! isset( $options[ $venue_id ] ) ) {
				$venue = BRC_Data::get_venue( $venue_id );
				if ( $venue ) { $options[ $venue_id ] = $venue['name'] . ' (' . $venue['status'] . ')'; }
			}
			$html .= self::select_field( 'brc[venue_id]', __( 'Venue (active venues only; an admin creates new ones)', 'breakfast-review-club' ), $options, $venue_id );
			$html .= self::text_field( 'brc[visit_date]', __( 'Date of visit', 'breakfast-review-club' ), $visit ? $visit['visit_date'] : current_time( 'Y-m-d' ), 'date', ' required' );
		}
		$html .= self::text_field( 'brc[visit_time]', __( 'Approximate time', 'breakfast-review-club' ), $visit && $visit['visit_time'] ? substr( $visit['visit_time'], 0, 5 ) : '', 'time' );
		$html .= self::text_field( 'brc[party_size]', __( 'Party size', 'breakfast-review-club' ), $visit ? $visit['party_size'] : '', 'number', ' min="1" max="50" inputmode="numeric"' );
		$html .= self::select_field( 'brc[service_type]', __( 'Service type', 'breakfast-review-club' ), array( '' => __( 'Not recorded', 'breakfast-review-club' ), 'table' => __( 'Table service', 'breakfast-review-club' ), 'counter' => __( 'Counter ordering', 'breakfast-review-club' ), 'both' => __( 'Both', 'breakfast-review-club' ) ), $visit ? $visit['service_type'] : '' );
		if ( ! $review ) {
			$join_options = array( '' => __( 'No — this is my own visit', 'breakfast-review-club' ) );
			foreach ( self::joinable_visits( $venue_id ) as $one ) {
				$count = count( self::visit_reviews( (int) $one['id'], false ) );
				$join_options[ (int) $one['id'] ] = sprintf(
					'#%d %s — %s%s (%s)',
					$one['id'], $one['venue_name'], self::date_label( $one['visit_date'] ),
					$one['visit_time'] ? ' ' . substr( $one['visit_time'], 0, 5 ) : '',
					self::plural( $count, 'review', 'reviews' )
				);
			}
			$html .= self::select_field( 'brc[join_visit_id]', __( 'Visited together? Join a recent shared visit', 'breakfast-review-club' ), $join_options, self::get_int( 'brc_join' ), __( 'Venue and date above must match the visit you join. One review per person per visit: joining a visit you already reviewed edits your existing review. No forced consensus — your scores are your own.', 'breakfast-review-club' ) );
			$html .= self::text_field( 'brc[join_visit_manual]', __( '…or a shared visit ID someone gave you', 'breakfast-review-club' ), '', 'number', ' min="1" inputmode="numeric"' );
		} elseif ( $visit ) {
			$html .= '<p class="brc-note">' . esc_html( sprintf( __( 'Shared visit ID %d — people who were with you can join it from their own form.', 'breakfast-review-club' ), $visit['id'] ) ) . '</p>';
		}
		$html .= '</fieldset>';

		// Template choice, then every enabled template in a details block.
		$html .= '<fieldset><legend>' . esc_html__( 'What you had', 'breakfast-review-club' ) . '</legend>'
			. self::select_field( 'brc[template]', __( 'Template', 'breakfast-review-club' ), $templates, $template, __( 'Fill in only the template you chose; the others are ignored.', 'breakfast-review-club' ) );
		$config = BRC_Data::active_method()['config'];
		if ( isset( $templates['full_english'] ) ) {
			$html .= '<details class="brc-template"' . ( 'full_english' === $template ? ' open' : '' ) . '><summary>Full English</summary>';
			$core = isset( $config['full_english']['core_components'] ) ? $config['full_english']['core_components'] : array( 'sausage', 'bacon', 'eggs', 'beans', 'mushroom', 'tomato', 'hash_brown' );
			$states = array( 'unknown' => __( 'Not recorded', 'breakfast-review-club' ), 'served' => __( 'Served', 'breakfast-review-club' ), 'not_offered' => __( 'Not offered', 'breakfast-review-club' ), 'sold_out' => __( 'Sold out', 'breakfast-review-club' ), 'declined' => __( 'Declined by me', 'breakfast-review-club' ), 'swapped' => __( 'Swapped', 'breakfast-review-club' ) );
			foreach ( $core as $code ) {
				$html .= '<div class="brc-row">'
					. self::select_field( 'brc[fe][components][' . $code . '][state]', self::humanise( $code ), $states, self::in( $dish, array( 'components', $code, 'state' ) ) ? self::in( $dish, array( 'components', $code, 'state' ) ) : 'unknown' )
					. self::score_field( 'brc[fe][components][' . $code . '][score]', __( 'Score if served/swapped', 'breakfast-review-club' ), self::in( $dish, array( 'components', $code, 'score' ) ) )
					. '</div>';
			}
			$html .= '<h4>' . esc_html__( 'Toast and table — yes, we will notice your toast', 'breakfast-review-club' ) . '</h4>'
				. self::score_field( 'brc[fe][toast]', __( 'Toast or bread (0 = nothing included, a real score)', 'breakfast-review-club' ), self::in( $dish, array( 'toast_table', 'toast' ) ) )
				. self::score_field( 'brc[fe][butter]', __( 'Butter or spread', 'breakfast-review-club' ), self::in( $dish, array( 'toast_table', 'butter' ) ) );
			$condiments = array();
			foreach ( array( 'core', 'extras' ) as $group ) {
				$condiments = array_merge( $condiments, isset( $config['full_english']['condiments'][ $group ] ) ? $config['full_english']['condiments'][ $group ] : array() );
			}
			foreach ( $condiments as $code ) {
				$html .= self::select_field(
					'brc[fe][condiments][' . $code . ']',
					sprintf( __( '%s without asking?', 'breakfast-review-club' ), self::humanise( $code ) ),
					array( 'unknown' => __( 'Not recorded', 'breakfast-review-club' ), 'yes' => __( 'Yes', 'breakfast-review-club' ), 'no' => __( 'No', 'breakfast-review-club' ) ),
					self::in( $dish, array( 'toast_table', 'condiments', $code ) ) ? self::in( $dish, array( 'toast_table', 'condiments', $code ) ) : 'unknown'
				);
			}
			$html .= self::text_field( 'brc[fe][toast_quantity]', __( 'Toast quantity / variants (fact, not scored)', 'breakfast-review-club' ), self::in( $dish, array( 'toast_table', 'toast_quantity' ) ) );
			$html .= self::text_field( 'brc[fe][extra_charges]', __( 'Extra charges noticed (fact)', 'breakfast-review-club' ), self::in( $dish, array( 'toast_table', 'extra_charges' ) ) );
			$html .= '</details>';
		}
		if ( isset( $templates['avocado_toast'] ) ) {
			$html .= '<details class="brc-template"' . ( 'avocado_toast' === $template ? ' open' : '' ) . '><summary>' . esc_html__( 'Avocado on toast', 'breakfast-review-club' ) . '</summary>'
				. '<p class="brc-note">' . esc_html__( 'If avocado was not available, review what you actually ate and record availability under practical facts — an unavailable dish is never penalised.', 'breakfast-review-club' ) . '</p>';
			foreach ( array( 'avocado', 'toast', 'assembly', 'portion' ) as $key ) {
				$html .= self::score_field( 'brc[avocado][' . $key . ']', self::humanise( $key ), isset( $dish[ $key ] ) ? $dish[ $key ] : null );
			}
			$html .= self::select_field( 'brc[avocado][egg_state]', __( 'Egg', 'breakfast-review-club' ), array( 'included' => __( 'Part of the dish', 'breakfast-review-club' ), 'not_part' => __( 'Not part of the dish', 'breakfast-review-club' ), 'declined' => __( 'Declined by me', 'breakfast-review-club' ) ), isset( $dish['egg_state'] ) ? $dish['egg_state'] : 'included' );
			$html .= self::score_field( 'brc[avocado][egg]', __( 'Egg quality, where egg was part of it', 'breakfast-review-club' ), isset( $dish['egg'] ) ? $dish['egg'] : null );
			$html .= '</details>';
		}
		if ( isset( $templates['other'] ) ) {
			$html .= '<details class="brc-template"' . ( 'other' === $template ? ' open' : '' ) . '><summary>' . esc_html__( 'Other breakfast', 'breakfast-review-club' ) . '</summary>'
				. self::text_field( 'brc[other][dish_name]', __( 'What was it?', 'breakfast-review-club' ), isset( $dish['dish_name'] ) ? $dish['dish_name'] : '' );
			foreach ( array( 'overall_quality', 'ingredients', 'cooking', 'portion_presentation' ) as $key ) {
				$html .= self::score_field( 'brc[other][' . $key . ']', self::humanise( $key ), isset( $dish[ $key ] ) ? $dish[ $key ] : null );
			}
			$html .= '</details>';
		}
		$html .= self::text_field( 'brc[dish_price]', __( 'Dish price paid £ (dated fact)', 'breakfast-review-club' ), isset( $dish['price'] ) ? $dish['price'] : '', 'number', ' min="0" step="0.01" inputmode="decimal"' );
		$html .= '</fieldset>';

		// Drink.
		$drink_status = isset( $drink['ordered_status'] ) ? $drink['ordered_status'] : ( $review ? 'not_ordered' : 'ordered' );
		$html .= '<fieldset><legend>' . esc_html__( 'Drink', 'breakfast-review-club' ) . '</legend>'
			. self::select_field( 'brc[drink][ordered_status]', __( 'Drink ordered?', 'breakfast-review-club' ), array( 'ordered' => __( 'Yes', 'breakfast-review-club' ), 'not_ordered' => __( 'No — no penalty', 'breakfast-review-club' ), 'unknown' => __( 'Not recorded', 'breakfast-review-club' ) ), $drink_status )
			. self::select_field( 'brc[drink][drink_type]', __( 'Drink', 'breakfast-review-club' ), array( 'coffee' => __( 'Coffee', 'breakfast-review-club' ), 'tea' => __( 'Tea', 'breakfast-review-club' ), 'hot_chocolate' => __( 'Hot chocolate', 'breakfast-review-club' ), 'juice' => __( 'Juice', 'breakfast-review-club' ), 'other' => __( 'Other', 'breakfast-review-club' ) ), isset( $drink['drink_type'] ) && $drink['drink_type'] ? $drink['drink_type'] : 'coffee' )
			. self::score_field( 'brc[drink][quality]', __( 'Drink quality', 'breakfast-review-club' ), isset( $drink['quality'] ) ? $drink['quality'] : null )
			. self::score_field( 'brc[drink][presentation]', __( 'Drink presentation', 'breakfast-review-club' ), isset( $drink['presentation'] ) ? $drink['presentation'] : null )
			. self::text_field( 'brc[drink][price]', __( 'Drink price paid £', 'breakfast-review-club' ), isset( $drink['price'] ) ? $drink['price'] : '', 'number', ' min="0" step="0.01" inputmode="decimal"' )
			. self::text_field( 'brc[drink][options]', __( 'Milk / tea options noticed (fact)', 'breakfast-review-club' ), is_array( self::in( $drink, array( 'options' ) ) ) ? self::in( $drink, array( 'options', 'note' ) ) : '' )
			. '</fieldset>';

		// Service, comfort, value.
		$html .= '<fieldset><legend>' . esc_html__( 'Service', 'breakfast-review-club' ) . '</legend>'
			. self::score_field( 'brc[service][helpfulness]', __( 'Staff helpfulness', 'breakfast-review-club' ), isset( $service['helpfulness'] ) ? $service['helpfulness'] : null )
			. self::score_field( 'brc[service][attitude]', __( 'Staff attitude', 'breakfast-review-club' ), isset( $service['attitude'] ) ? $service['attitude'] : null );
		foreach ( array( 'seated' => __( 'Speed: seated', 'breakfast-review-club' ), 'order_taken' => __( 'Speed: order taken', 'breakfast-review-club' ), 'food_arrived' => __( 'Speed: food arrived', 'breakfast-review-club' ), 'bill_settled' => __( 'Speed: bill settled', 'breakfast-review-club' ) ) as $stage => $label ) {
			$html .= self::score_field( 'brc[service][speed][' . $stage . ']', $label, self::in( $service, array( 'speed', $stage ) ), __( 'Blank if this stage does not apply.', 'breakfast-review-club' ) );
		}
		foreach ( array( 'ordering_process', 'clarity', 'visibility', 'condition', 'flexibility' ) as $key ) {
			$html .= self::score_field( 'brc[service][menu][' . $key . ']', __( 'Menu and ordering: ', 'breakfast-review-club' ) . self::humanise( $key ), self::in( $service, array( 'menu', $key ) ) );
		}
		$html .= self::text_field( 'brc[service][missing_reason]', __( 'If service could not be rated, why?', 'breakfast-review-club' ), isset( $service['missing_reason'] ) ? $service['missing_reason'] : '' );
		$html .= '</fieldset>';

		$html .= '<fieldset><legend>' . esc_html__( 'Venue comfort and room feel', 'breakfast-review-club' ) . '</legend>'
			. '<p class="brc-note">' . esc_html__( 'It is not just about the food: atmosphere, room size and noise decide whether a place works for someone. Comfort is scored; size and noise are also dated facts below.', 'breakfast-review-club' ) . '</p>'
			. self::score_field( 'brc[comfort][atmosphere]', __( 'Atmosphere', 'breakfast-review-club' ), isset( $comfort['atmosphere'] ) ? $comfort['atmosphere'] : null )
			. self::select_field( 'brc[comfort][noise_raw]', __( 'Noise at the time of this visit', 'breakfast-review-club' ), array( '' => __( 'Not recorded', 'breakfast-review-club' ), '1' => __( '1 — quiet', 'breakfast-review-club' ), '2' => '2', '3' => __( '3 — moderate', 'breakfast-review-club' ), '4' => '4', '5' => __( '5 — very noisy', 'breakfast-review-club' ) ), isset( $comfort['noise_raw'] ) && null !== $comfort['noise_raw'] ? (string) $comfort['noise_raw'] : '' )
			. self::score_field( 'brc[comfort][first_impression]', __( 'First impression', 'breakfast-review-club' ), isset( $comfort['first_impression'] ) ? $comfort['first_impression'] : null )
			. self::score_field( 'brc[comfort][disruption_free]', __( 'Disruption-free visit', 'breakfast-review-club' ), isset( $comfort['disruption_free'] ) ? $comfort['disruption_free'] : null )
			. self::score_field( 'brc[comfort][table_basics]', __( 'Table basics', 'breakfast-review-club' ), isset( $comfort['table_basics'] ) ? $comfort['table_basics'] : null )
			. '</fieldset>';

		$html .= '<fieldset><legend>' . esc_html__( 'Value', 'breakfast-review-club' ) . '</legend>'
			. self::score_field( 'brc[value][dish]', __( 'Dish (or drink) value', 'breakfast-review-club' ), isset( $value['dish'] ) ? $value['dish'] : null )
			. self::score_field( 'brc[value][overall]', __( 'Overall visit value', 'breakfast-review-club' ), isset( $value['overall'] ) ? $value['overall'] : null )
			. '<p class="brc-note">' . esc_html__( 'Value is your judgement, not calculated from price alone.', 'breakfast-review-club' ) . '</p></fieldset>';

		// Issue codes.
		$html .= '<fieldset><legend>' . esc_html__( 'Problems, if any', 'breakfast-review-club' ) . '</legend>'
			. '<p class="brc-note">' . esc_html__( 'Capped penalties apply, and serious codes always go to a moderator before anything is published.', 'breakfast-review-club' ) . '</p>';
		foreach ( BRC_Scoring::issue_codes() as $group => $codes ) {
			$html .= '<h4>' . esc_html( self::humanise( $group ) ) . '</h4>';
			foreach ( $codes as $code => $definition ) {
				$checked = isset( $issues[ $group ] ) && in_array( $code, (array) $issues[ $group ], true );
				$html .= '<label class="brc-check"><input type="checkbox" name="brc[issues][' . esc_attr( $group ) . '][]" value="' . esc_attr( $code ) . '" ' . checked( true, $checked, false ) . '> '
					. esc_html( $definition['label'] . ( ! empty( $definition['serious'] ) ? ' ' . __( '(serious — moderated)', 'breakfast-review-club' ) : '' ) ) . '</label>';
			}
		}
		$html .= '</fieldset>';

		// Signals, comment, tags.
		$html .= '<fieldset><legend>' . esc_html__( 'Would you go back?', 'breakfast-review-club' ) . '</legend>'
			. self::select_field( 'brc[would_return]', __( 'Would return?', 'breakfast-review-club' ), array( '' => __( 'Not recorded', 'breakfast-review-club' ), 'yes' => __( 'Yes', 'breakfast-review-club' ), 'maybe' => __( 'Maybe', 'breakfast-review-club' ), 'no' => __( 'No', 'breakfast-review-club' ) ), $review ? $review['would_return'] : '' )
			. self::score_field( 'brc[would_recommend]', __( 'Would recommend', 'breakfast-review-club' ), $review ? $review['would_recommend'] : null )
			. self::score_field( 'brc[memorable]', __( 'Memorable', 'breakfast-review-club' ), $review ? $review['memorable'] : null )
			. '<p class="brc-note">' . esc_html__( 'Signals shown beside the score, never scored themselves.', 'breakfast-review-club' ) . '</p>'
			. '<label class="brc-field" for="brc-comment"><span>' . esc_html__( 'Your comment, in your own words', 'breakfast-review-club' ) . '</span>'
			. '<textarea id="brc-comment" name="brc[comment]" rows="5">' . esc_textarea( $review ? (string) $review['comment'] : '' ) . '</textarea>'
			. '<small>' . esc_html__( 'Shown separately from the generated summary, after moderation. Fair, consistent, slightly obsessive, never cruel.', 'breakfast-review-club' ) . '</small></label>';
		$tags = BRC_Data::tags();
		if ( $tags ) {
			$mine = $review ? wp_list_pluck( BRC_Data::tags_for( 'person_review', (int) $review['id'] ), 'id' ) : array();
			$html .= '<h4>' . esc_html__( 'Tags', 'breakfast-review-club' ) . '</h4>';
			foreach ( $tags as $tag ) {
				$html .= '<label class="brc-check"><input type="checkbox" name="brc[tags][]" value="' . (int) $tag['id'] . '" '
					. checked( true, in_array( $tag['id'], $mine, false ), false ) . '> ' . esc_html( $tag['label'] ) . '</label>';
			}
		}
		$html .= '</fieldset>';

		// Practical facts: did-not-check by default, last known shown,
		// still-correct or changed. Nobody certifies what they did not use.
		$latest = $venue_id ? self::latest_facts( $venue_id ) : array();
		$own    = array();
		if ( $review ) {
			foreach ( self::child_rows( 'practical_observations', 'person_review_id', (int) $review['id'] ) as $row ) {
				$own[ $row['fact_code'] ] = $row;
			}
		}
		$html .= '<fieldset><legend>' . esc_html__( 'Practical facts — will it work for someone?', 'breakfast-review-club' ) . '</legend>'
			. '<p class="brc-note">' . esc_html__( 'Zero headline points, and often the part that matters most. Observations, not certifications: leave anything you did not check as "Did not check". Room size lives here too, as seating, table spacing and crowding.', 'breakfast-review-club' ) . '</p>';
		$groups = array( 'access' => __( 'Access', 'breakfast-review-club' ), 'getting_there' => __( 'Getting there', 'breakfast-review-club' ), 'room_sensory' => __( 'Room and sensory', 'breakfast-review-club' ), 'practical' => __( 'Practical', 'breakfast-review-club' ), 'food_menu' => __( 'Food and menu', 'breakfast-review-club' ) );
		$defs   = BRC_Data::fact_definitions();
		foreach ( $groups as $group => $group_label ) {
			$html .= '<details class="brc-facts-group"><summary>' . esc_html( $group_label ) . '</summary>';
			foreach ( $defs as $code => $definition ) {
				if ( $definition['group'] !== $group || in_array( $code, array( 'noise', 'wheelchair_access_historic' ), true ) ) {
					continue; // Noise comes from comfort above; historic is import-only.
				}
				$options = array( 'did_not_check' => __( 'Did not check', 'breakfast-review-club' ) );
				$current = 'did_not_check';
				if ( isset( $latest[ $code ] ) && ! isset( $own[ $code ] ) ) {
					$options['still_correct'] = sprintf(
						__( 'Still correct: %1$s (last seen %2$s)', 'breakfast-review-club' ),
						self::fact_value_label( $code, $latest[ $code ]['fact_value'] ),
						self::date_label( $latest[ $code ]['observed_on'] )
					);
				}
				foreach ( $definition['values'] as $value => $label ) {
					if ( 'unknown' !== $value ) {
						$options[ 'observed:' . $value ] = ( isset( $latest[ $code ] ) ? __( 'Changed / observed: ', 'breakfast-review-club' ) : __( 'Observed: ', 'breakfast-review-club' ) ) . $label;
					}
				}
				if ( isset( $own[ $code ] ) && 'unknown' !== $own[ $code ]['fact_value'] ) {
					$current = 'observed:' . $own[ $code ]['fact_value'];
				}
				$help = isset( $latest[ $code ] )
					? sprintf( __( 'Last known: %1$s, %2$s.', 'breakfast-review-club' ), self::fact_value_label( $code, $latest[ $code ]['fact_value'] ), self::date_label( $latest[ $code ]['observed_on'] ) )
					: __( 'Not recorded yet.', 'breakfast-review-club' );
				$html .= '<div class="brc-row">'
					. self::select_field( 'brc[facts][' . $code . '][choice]', $definition['label'], $options, $current, $help );
				if ( ! empty( $definition['detail'] ) ) {
					$html .= self::text_field( 'brc[facts][' . $code . '][detail]', $definition['detail'], isset( $own[ $code ] ) ? $own[ $code ]['value_detail'] : '' );
				}
				$html .= '</div>';
			}
			$html .= '</details>';
		}
		$html .= '</fieldset>';

		// Photos and menus.
		$html .= '<fieldset><legend>' . esc_html__( 'Photos and menus', 'breakfast-review-club' ) . '</legend>'
			. '<p class="brc-note">' . esc_html( sprintf(
				__( 'JPEG, PNG or WebP. Up to %1$d photos per review and %2$d menu images per visit. Images are re-encoded on upload to strip EXIF and GPS data, and every image is moderated before it appears. A menu photo is evidence from its date.', 'breakfast-review-club' ),
				(int) $settings['reviews']['photo_limit_per_review'], (int) $settings['reviews']['menu_limit_per_visit']
			) ) . '</p>';
		if ( $review ) {
			$mine = self::child_rows( 'photos', 'person_review_id', (int) $review['id'] );
			if ( $mine ) {
				$html .= '<ul class="brc-my-photos">';
				foreach ( $mine as $photo ) {
					$html .= '<li>' . wp_get_attachment_image( (int) $photo['attachment_id'], 'thumbnail' )
						. ' ' . esc_html( self::humanise( $photo['photo_type'] ) . ' · ' . self::date_label( $photo['taken_on'] ) . ' · ' . self::humanise( $photo['moderation_status'] ) ) . '</li>';
				}
				$html .= '</ul>';
			}
		}
		foreach ( array( 'food' => __( 'Food photos', 'breakfast-review-club' ), 'venue' => __( 'Venue / room photos', 'breakfast-review-club' ), 'entrance' => __( 'Entrance and access photos', 'breakfast-review-club' ), 'menu' => __( 'Menu images', 'breakfast-review-club' ) ) as $type => $label ) {
			$html .= '<label class="brc-field"><span>' . esc_html( $label ) . '</span>'
				. '<input type="file" name="brc_photos_' . esc_attr( $type ) . '[]" accept="image/jpeg,image/png,image/webp" multiple></label>'
				. self::text_field( 'brc[photo_caption][' . $type . ']', __( 'Caption for these', 'breakfast-review-club' ), '' );
		}
		$html .= self::text_field( 'brc[menu_date]', __( 'Menu date (defaults to the visit date)', 'breakfast-review-club' ), '', 'date' );
		$html .= '<label class="brc-check"><input type="checkbox" name="brc[photo_consent]" value="1"> '
			. esc_html__( 'These are my images, or I may use them, and the club may publish them after moderation. No identifiable strangers without their agreement.', 'breakfast-review-club' ) . '</label>';
		$html .= '</fieldset>';

		$html .= '<p class="brc-actions">'
			. '<button type="submit" name="brc_save_mode" value="draft">' . esc_html__( 'Save draft', 'breakfast-review-club' ) . '</button> '
			. '<button type="submit" name="brc_save_mode" value="preview">' . esc_html__( 'Save and preview score', 'breakfast-review-club' ) . '</button> '
			. '<button type="submit" class="brc-button-primary" name="brc_save_mode" value="submit">' . esc_html__( 'Submit for moderation', 'breakfast-review-club' ) . '</button>'
			. '</p></form></div>';
		return $html;
	}

	/** Draft preview: the same working the public will eventually see. */
	private static function preview_html( $review, $visit ) {
		$result = BRC_Data::score_result( 'person_review', (int) $review['id'] );
		$html   = '<section class="brc-panel brc-preview"><h3>' . esc_html__( 'Score preview (draft, not public)', 'breakfast-review-club' ) . '</h3>';
		if ( ! $result ) {
			return $html . '<p>' . esc_html__( 'Nothing to calculate yet.', 'breakfast-review-club' ) . '</p></section>';
		}
		if ( null !== $result['headline'] ) {
			$html .= '<p class="brc-score brc-score-large"><span class="brc-score-number">' . esc_html( BRC_Data::format_score( $result['headline'] ) )
				. '</span> <span class="brc-note">/ 10</span> <strong>' . esc_html( BRC_Data::verdict_for( $result['headline'] ) ) . '</strong></p>';
		} else {
			$html .= '<p>' . esc_html( 'drink_only' === $review['review_type']
				? __( 'Drink only: drink, service, comfort and value below, and no breakfast headline by design.', 'breakfast-review-club' )
				: __( 'No headline yet — the dish evidence is below the minimum, or missing. The working shows what is there.', 'breakfast-review-club' ) ) . '</p>';
		}
		$html .= self::score_bars( $result['scores'], array( 'breakfast', 'dish', 'drink', 'service', 'comfort', 'value' ) );
		$warnings = isset( $result['breakdown']['warnings'] ) ? (array) $result['breakdown']['warnings'] : array();
		$words = array(
			'service_missing' => __( 'Service is missing: rate it, or say why it could not be rated, before submitting.', 'breakfast-review-club' ),
			'comfort_missing' => __( 'Venue comfort is missing.', 'breakfast-review-club' ),
			'value_missing' => __( 'Value is missing.', 'breakfast-review-club' ),
			'drink_unscored' => __( 'A drink was ordered but not rated.', 'breakfast-review-club' ),
			'drink_missing' => __( 'Drink not recorded.', 'breakfast-review-club' ),
			'dish_below_minimum_weight' => __( 'The dish template is below the minimum weight for a headline.', 'breakfast-review-club' ),
			'dish_missing' => __( 'No dish recorded.', 'breakfast-review-club' ),
			'dish_not_available' => __( 'That dish was not available: a dated fact, no score and no penalty.', 'breakfast-review-club' ),
		);
		foreach ( $warnings as $warning ) {
			if ( isset( $words[ $warning ] ) ) {
				$html .= '<p class="brc-notice brc-notice-error">' . esc_html( $words[ $warning ] ) . '</p>';
			}
		}
		$html .= self::working_html( 'person_review', (int) $review['id'] );
		return $html . '</section>';
	}

	// ------------------------------------------------------------------
	// Form handling: admin-post, nonce, capability, ownership.
	// ------------------------------------------------------------------

	private static function return_url() {
		$url = isset( $_POST['brc_return_url'] ) ? wp_unslash( $_POST['brc_return_url'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by callers before use.
		$url = is_scalar( $url ) ? esc_url_raw( (string) $url ) : '';
		return wp_validate_redirect( $url, home_url( '/' ) );
	}

	private static function redirect_with( $url, $success = array(), $errors = array() ) {
		if ( is_user_logged_in() && ( $success || $errors ) ) {
			self::set_notice( $success, $errors );
		}
		wp_safe_redirect( $url );
		exit;
	}

	private static function clean_score( $value ) {
		return ( null === $value || '' === $value || ! is_numeric( $value ) ) ? null : max( 0.0, min( 10.0, (float) $value ) );
	}

	private static function clean_price( $value ) {
		return ( null === $value || '' === $value || ! is_numeric( $value ) || (float) $value < 0 ) ? null : round( (float) $value, 2 );
	}

	private static function clean_date( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) ? $value : null;
	}

	public static function handle_save_review() {
		global $wpdb;
		if ( ! isset( $_POST['_brc_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_brc_nonce'] ) ), 'brc_save_review' ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'breakfast-review-club' ) );
		}
		$return = self::return_url();
		$access = self::submit_access();
		if ( true !== $access ) {
			self::redirect_with( $return, array(), array( $access ) );
		}
		$user_id  = get_current_user_id();
		$settings = self::settings();
		$p        = isset( $_POST['brc'] ) && is_array( $_POST['brc'] ) ? wp_unslash( $_POST['brc'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field sanitised below.
		$mode     = isset( $_POST['brc_save_mode'] ) ? sanitize_key( wp_unslash( $_POST['brc_save_mode'] ) ) : 'draft';
		$mode     = in_array( $mode, array( 'draft', 'preview', 'submit' ), true ) ? $mode : 'draft';
		$errors   = array();
		$notes    = array();

		$review = null; $visit = null;
		$review_id = isset( $_POST['brc_review_id'] ) ? absint( $_POST['brc_review_id'] ) : 0;
		if ( $review_id ) {
			$review = BRC_Data::get_review( $review_id );
			if ( ! $review || (int) $review['reviewer_user_id'] !== $user_id || ! in_array( $review['status'], array( 'draft', 'pending', 'published' ), true ) ) {
				self::redirect_with( $return, array(), array( __( 'That review is not yours to edit.', 'breakfast-review-club' ) ) );
			}
			$visit = BRC_Data::get_visit( (int) $review['visit_id'] );
			$window = (int) $settings['reviews']['edit_window_days'];
			if ( 'published' === $review['status'] && $window > 0 && $review['published_at']
				&& strtotime( $review['published_at'] ) < current_time( 'timestamp' ) - $window * DAY_IN_SECONDS
				&& ! current_user_can( 'brc_manage' ) ) {
				self::redirect_with( $return, array(), array( __( 'The edit window for this published review has closed. Please contact a moderator.', 'breakfast-review-club' ) ) );
			}
		}
		$shared = $visit && count( self::visit_reviews( (int) $visit['id'], false ) ) > 1;

		$template  = isset( $p['template'] ) ? sanitize_key( $p['template'] ) : '';
		$templates = self::templates();
		if ( $review ) {
			$own = 'drink_only' === $review['review_type'] ? 'drink_only' : $review['dish_template'];
			$templates[ $own ] = self::humanise( $own );
		}
		if ( ! isset( $templates[ $template ] ) ) {
			self::redirect_with( $return, array(), array( __( 'Choose a template.', 'breakfast-review-club' ) ) );
		}
		$venue_id   = $shared ? (int) $visit['venue_id'] : ( isset( $p['venue_id'] ) ? absint( $p['venue_id'] ) : 0 );
		$visit_date = $shared ? $visit['visit_date'] : self::clean_date( isset( $p['visit_date'] ) ? $p['visit_date'] : '' );
		if ( ! $venue_id || ! $visit_date ) {
			self::redirect_with( $return, array(), array( __( 'A venue and a visit date are needed, even for a draft.', 'breakfast-review-club' ) ) );
		}

		// Joining a shared visit: same venue, same date, standard visit.
		$join_id = 0;
		if ( ! $review ) {
			$join_id = ! empty( $p['join_visit_manual'] ) ? absint( $p['join_visit_manual'] ) : ( isset( $p['join_visit_id'] ) ? absint( $p['join_visit_id'] ) : 0 );
		}
		if ( $join_id ) {
			$joined = BRC_Data::get_visit( $join_id );
			if ( ! $joined || 'standard' !== $joined['visit_type'] || ! in_array( $joined['status'], array( 'draft', 'pending', 'published' ), true ) ) {
				self::redirect_with( $return, array(), array( __( 'That shared visit cannot be joined.', 'breakfast-review-club' ) ) );
			}
			if ( (int) $joined['venue_id'] !== $venue_id || $joined['visit_date'] !== $visit_date ) {
				self::redirect_with( $return, array(), array( __( 'The venue and date must match the shared visit you are joining.', 'breakfast-review-club' ) ) );
			}
			$visit  = $joined;
			$shared = true;
			foreach ( self::visit_reviews( (int) $visit['id'], false ) as $one ) {
				if ( (int) $one['reviewer_user_id'] === $user_id ) {
					$review = $one; // One review per person per visit: edit it.
					$notes[] = __( 'You already had a review on that visit, so your existing review was updated.', 'breakfast-review-club' );
					if ( ! in_array( $review['status'], array( 'draft', 'pending', 'published' ), true ) ) {
						self::redirect_with( $return, array(), array( __( 'Your review on that visit cannot be edited here.', 'breakfast-review-club' ) ) );
					}
				}
			}
		}
		$venue = BRC_Data::get_venue( $venue_id );
		if ( ! $venue || ( 'active' !== $venue['status'] && ! ( $visit && (int) $visit['venue_id'] === $venue_id ) ) ) {
			self::redirect_with( $return, array(), array( __( 'Choose an active venue. An admin creates new venues.', 'breakfast-review-club' ) ) );
		}
		$interval = (int) $settings['reviews']['repeat_visit_days'];
		if ( ! $review && ! $visit && $interval > 0 ) {
			$reviews_t = BRC_Data::table( 'person_reviews' );
			$visits_t  = BRC_Data::table( 'visits' );
			$recent = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $reviews_t r INNER JOIN $visits_t v ON v.id = r.visit_id WHERE r.reviewer_user_id = %d AND r.venue_id = %d AND r.status <> 'rejected' AND ABS(DATEDIFF(v.visit_date, %s)) < %d", $user_id, $venue_id, $visit_date, $interval ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
			if ( $recent ) {
				self::redirect_with( $return, array(), array( sprintf( __( 'Repeat visits to one venue need %d days between them.', 'breakfast-review-club' ), $interval ) ) );
			}
		}

		// --- Sanitise every input into the scoring shapes first. ---
		$config = BRC_Data::active_method()['config'];
		$dish   = array();
		if ( 'full_english' === $template ) {
			$core = isset( $config['full_english']['core_components'] ) ? $config['full_english']['core_components'] : array();
			$components = array();
			foreach ( $core as $code ) {
				$state = sanitize_key( (string) self::in( $p, array( 'fe', 'components', $code, 'state' ) ) );
				$state = in_array( $state, array( 'served', 'not_offered', 'sold_out', 'declined', 'swapped', 'unknown' ), true ) ? $state : 'unknown';
				$components[ $code ] = array(
					'state' => $state,
					'score' => in_array( $state, array( 'served', 'swapped' ), true ) ? self::clean_score( self::in( $p, array( 'fe', 'components', $code, 'score' ) ) ) : null,
				);
			}
			$condiments = array();
			foreach ( array( 'core', 'extras' ) as $group ) {
				foreach ( isset( $config['full_english']['condiments'][ $group ] ) ? $config['full_english']['condiments'][ $group ] : array() as $code ) {
					$answer = sanitize_key( (string) self::in( $p, array( 'fe', 'condiments', $code ) ) );
					$condiments[ $code ] = in_array( $answer, array( 'yes', 'no', 'unknown' ), true ) ? $answer : 'unknown';
				}
			}
			$dish = array(
				'availability' => 'ordered',
				'components'   => $components,
				'toast_table'  => array(
					'toast'          => self::clean_score( self::in( $p, array( 'fe', 'toast' ) ) ),
					'butter'         => self::clean_score( self::in( $p, array( 'fe', 'butter' ) ) ),
					'condiments'     => $condiments,
					'toast_quantity' => sanitize_text_field( (string) self::in( $p, array( 'fe', 'toast_quantity' ) ) ),
					'extra_charges'  => sanitize_text_field( (string) self::in( $p, array( 'fe', 'extra_charges' ) ) ),
				),
			);
		} elseif ( 'avocado_toast' === $template ) {
			$egg_state = sanitize_key( (string) self::in( $p, array( 'avocado', 'egg_state' ) ) );
			$egg_state = in_array( $egg_state, array( 'included', 'not_part', 'declined' ), true ) ? $egg_state : 'included';
			$dish = array( 'availability' => 'ordered', 'egg_state' => $egg_state );
			foreach ( array( 'avocado', 'toast', 'assembly', 'portion' ) as $key ) {
				$dish[ $key ] = self::clean_score( self::in( $p, array( 'avocado', $key ) ) );
			}
			// Egg not part of the dish, or declined: excluded, re-normalised.
			$dish['egg'] = 'included' === $egg_state ? self::clean_score( self::in( $p, array( 'avocado', 'egg' ) ) ) : null;
		} elseif ( 'other' === $template ) {
			$dish = array(
				'availability' => 'ordered',
				'dish_name'    => sanitize_text_field( (string) self::in( $p, array( 'other', 'dish_name' ) ) ),
			);
			foreach ( array( 'overall_quality', 'ingredients', 'cooking', 'portion_presentation' ) as $key ) {
				$dish[ $key ] = self::clean_score( self::in( $p, array( 'other', $key ) ) );
			}
		}
		$drink_status = sanitize_key( (string) self::in( $p, array( 'drink', 'ordered_status' ) ) );
		$drink_status = in_array( $drink_status, array( 'ordered', 'not_ordered', 'unknown' ), true ) ? $drink_status : 'unknown';
		if ( 'drink_only' === $template ) {
			$drink_status = 'ordered';
		}
		$drink_type = sanitize_key( (string) self::in( $p, array( 'drink', 'drink_type' ) ) );
		$drink = array(
			'ordered_status' => $drink_status,
			'drink_type'     => in_array( $drink_type, array( 'coffee', 'tea', 'hot_chocolate', 'juice', 'other' ), true ) ? $drink_type : 'other',
			'quality'        => 'ordered' === $drink_status ? self::clean_score( self::in( $p, array( 'drink', 'quality' ) ) ) : null,
			'presentation'   => 'ordered' === $drink_status ? self::clean_score( self::in( $p, array( 'drink', 'presentation' ) ) ) : null,
			'price'          => self::clean_price( self::in( $p, array( 'drink', 'price' ) ) ),
			'options'        => array( 'note' => sanitize_text_field( (string) self::in( $p, array( 'drink', 'options' ) ) ) ),
		);
		$speed = array();
		foreach ( array( 'seated', 'order_taken', 'food_arrived', 'bill_settled' ) as $stage ) {
			$score = self::clean_score( self::in( $p, array( 'service', 'speed', $stage ) ) );
			if ( null !== $score ) {
				$speed[ $stage ] = $score; // Blank stages do not apply; omitted, not zero.
			}
		}
		$menu = array();
		foreach ( array( 'ordering_process', 'clarity', 'visibility', 'condition', 'flexibility' ) as $key ) {
			$menu[ $key ] = self::clean_score( self::in( $p, array( 'service', 'menu', $key ) ) );
		}
		$service = array(
			'helpfulness'    => self::clean_score( self::in( $p, array( 'service', 'helpfulness' ) ) ),
			'attitude'       => self::clean_score( self::in( $p, array( 'service', 'attitude' ) ) ),
			'speed'          => $speed,
			'menu'           => $menu,
			'missing_reason' => sanitize_text_field( (string) self::in( $p, array( 'service', 'missing_reason' ) ) ),
		);
		$noise_raw = self::in( $p, array( 'comfort', 'noise_raw' ) );
		$comfort = array(
			'atmosphere'       => self::clean_score( self::in( $p, array( 'comfort', 'atmosphere' ) ) ),
			'noise_raw'        => ( is_numeric( $noise_raw ) && (int) $noise_raw >= 1 && (int) $noise_raw <= 5 ) ? (int) $noise_raw : null,
			'first_impression' => self::clean_score( self::in( $p, array( 'comfort', 'first_impression' ) ) ),
			'disruption_free'  => self::clean_score( self::in( $p, array( 'comfort', 'disruption_free' ) ) ),
			'table_basics'     => self::clean_score( self::in( $p, array( 'comfort', 'table_basics' ) ) ),
		);
		$value = array(
			'dish'    => self::clean_score( self::in( $p, array( 'value', 'dish' ) ) ),
			'overall' => self::clean_score( self::in( $p, array( 'value', 'overall' ) ) ),
		);
		$issues = array( 'food' => array(), 'service' => array() );
		foreach ( BRC_Scoring::issue_codes() as $group => $codes ) {
			foreach ( (array) self::in( $p, array( 'issues', $group ) ) as $code ) {
				$code = strtoupper( sanitize_key( (string) $code ) );
				if ( isset( $codes[ $code ] ) && ! in_array( $code, $issues[ $group ], true ) ) {
					$issues[ $group ][] = $code;
				}
			}
		}
		$visit_time = isset( $p['visit_time'] ) && preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', (string) $p['visit_time'] ) ? $p['visit_time'] . ':00' : null;
		$service_type = isset( $p['service_type'] ) ? sanitize_key( $p['service_type'] ) : '';
		$service_type = in_array( $service_type, array( 'table', 'counter', 'both' ), true ) ? $service_type : '';
		$latest_before = self::latest_facts( $venue_id );

		// --- Visit. ---
		$now = BRC_Data::now();
		if ( ! $visit ) {
			$visit_id = self::write( BRC_Data::table( 'visits' ), array(
				'venue_id' => $venue_id, 'visit_date' => $visit_date, 'visit_time' => $visit_time,
				'visit_type' => 'standard', 'status' => 'draft', 'service_type' => $service_type,
				'party_size' => ! empty( $p['party_size'] ) ? max( 1, min( 50, absint( $p['party_size'] ) ) ) : null,
				'created_by' => $user_id, 'created_at' => $now, 'updated_at' => $now,
			) );
			if ( ! $visit_id ) {
				self::redirect_with( $return, array(), array( __( 'The visit could not be saved.', 'breakfast-review-club' ) ) );
			}
			$visit = BRC_Data::get_visit( $visit_id );
		} else {
			$update = array(
				'visit_time' => $visit_time, 'service_type' => $service_type,
				'party_size' => ! empty( $p['party_size'] ) ? max( 1, min( 50, absint( $p['party_size'] ) ) ) : null,
				'updated_at' => $now,
			);
			if ( ! $shared ) {
				$update['venue_id']   = $venue_id;
				$update['visit_date'] = $visit_date;
			}
			self::write( BRC_Data::table( 'visits' ), $update, array( 'id' => (int) $visit['id'] ) );
			$visit = BRC_Data::get_visit( (int) $visit['id'] );
		}

		// --- Review, always saved as a draft first. ---
		$was_published = $review && 'published' === $review['status'];
		$would_return  = isset( $p['would_return'] ) ? sanitize_key( $p['would_return'] ) : '';
		$row = array(
			'visit_id' => (int) $visit['id'], 'venue_id' => $venue_id, 'reviewer_user_id' => $user_id,
			'review_type' => 'drink_only' === $template ? 'drink_only' : 'food',
			'dish_template' => 'drink_only' === $template ? '' : $template,
			'status' => 'draft',
			'service_inputs' => BRC_Data::encode( $service ), 'comfort_inputs' => BRC_Data::encode( $comfort ),
			'value_inputs' => BRC_Data::encode( $value ), 'issue_codes' => BRC_Data::encode( $issues ),
			'would_return' => in_array( $would_return, array( 'yes', 'maybe', 'no' ), true ) ? $would_return : '',
			'would_recommend' => self::clean_score( isset( $p['would_recommend'] ) ? $p['would_recommend'] : null ),
			'memorable' => self::clean_score( isset( $p['memorable'] ) ? $p['memorable'] : null ),
			'comment' => isset( $p['comment'] ) ? sanitize_textarea_field( $p['comment'] ) : '',
			'updated_at' => $now,
		);
		if ( $review ) {
			self::write( BRC_Data::table( 'person_reviews' ), $row, array( 'id' => (int) $review['id'] ) );
			$review_id = (int) $review['id'];
		} else {
			$row['created_at'] = $now;
			$review_id = self::write( BRC_Data::table( 'person_reviews' ), $row );
			if ( ! $review_id ) {
				self::redirect_with( $return, array(), array( __( 'The review could not be saved. You may already have a review on that visit.', 'breakfast-review-club' ) ) );
			}
		}
		// Children are replaced whole: an edit can never leave stale
		// components, facts or a previously published observation behind.
		foreach ( array( 'dish_observations', 'drink_observations', 'practical_observations' ) as $table ) {
			$wpdb->delete( BRC_Data::table( $table ), array( 'person_review_id' => $review_id ), array( '%d' ) );
		}
		$wpdb->update( BRC_Data::table( 'photos' ), array( 'venue_id' => $venue_id, 'visit_id' => (int) $visit['id'] ), array( 'person_review_id' => $review_id ), array( '%d', '%d' ), array( '%d' ) );
		if ( 'drink_only' !== $template ) {
			self::write( BRC_Data::table( 'dish_observations' ), array(
				'visit_id' => (int) $visit['id'], 'person_review_id' => $review_id, 'venue_id' => $venue_id,
				'dish_type' => $template, 'availability' => 'ordered',
				'price' => self::clean_price( isset( $p['dish_price'] ) ? $p['dish_price'] : null ), 'currency' => 'GBP',
				'template_values' => BRC_Data::encode( $dish ),
				'components' => isset( $dish['components'] ) ? BRC_Data::encode( $dish['components'] ) : null,
				'toast_table' => isset( $dish['toast_table'] ) ? BRC_Data::encode( $dish['toast_table'] ) : null,
				'created_at' => $now, 'updated_at' => $now,
			) );
		}
		self::write( BRC_Data::table( 'drink_observations' ), array(
			'visit_id' => (int) $visit['id'], 'person_review_id' => $review_id, 'venue_id' => $venue_id,
			'drink_type' => $drink['drink_type'], 'ordered_status' => $drink['ordered_status'],
			'quality' => $drink['quality'], 'presentation' => $drink['presentation'],
			'price' => $drink['price'], 'currency' => 'GBP', 'options' => BRC_Data::encode( $drink['options'] ),
			'created_at' => $now, 'updated_at' => $now,
		) );

		// Facts: did-not-check stores nothing, so it can never supersede
		// real evidence. Everything stored is pending with the review.
		$observations = array();
		$defs = BRC_Data::fact_definitions();
		foreach ( isset( $p['facts'] ) && is_array( $p['facts'] ) ? $p['facts'] : array() as $code => $item ) {
			$code = sanitize_key( $code );
			if ( ! isset( $defs[ $code ] ) || in_array( $code, array( 'noise', 'wheelchair_access_historic' ), true ) || ! is_array( $item ) ) {
				continue;
			}
			$choice = isset( $item['choice'] ) ? sanitize_text_field( $item['choice'] ) : 'did_not_check';
			$detail = isset( $item['detail'] ) ? sanitize_text_field( $item['detail'] ) : '';
			if ( 'still_correct' === $choice && isset( $latest_before[ $code ] ) ) {
				$observations[ $code ] = array(
					'fact_code' => $code, 'fact_value' => $latest_before[ $code ]['fact_value'],
					'value_detail' => $detail ? $detail : $latest_before[ $code ]['value_detail'],
					'observation_basis' => 'observed',
				);
			} elseif ( 0 === strpos( $choice, 'observed:' ) ) {
				$fact_value = substr( $choice, 9 );
				if ( isset( $defs[ $code ]['values'][ $fact_value ] ) && 'unknown' !== $fact_value ) {
					$observations[ $code ] = array( 'fact_code' => $code, 'fact_value' => $fact_value, 'value_detail' => $detail, 'observation_basis' => 'observed' );
				}
			}
		}
		if ( null !== $comfort['noise_raw'] ) {
			$observations['noise'] = array( 'fact_code' => 'noise', 'fact_value' => (string) $comfort['noise_raw'], 'observation_basis' => 'observed' );
		}
		if ( 'full_english' === $template && ! isset( $observations['full_english_availability'] ) ) {
			$observations['full_english_availability'] = array( 'fact_code' => 'full_english_availability', 'fact_value' => 'available', 'observation_basis' => 'observed' );
		}
		if ( 'avocado_toast' === $template && ! isset( $observations['avocado_availability'] ) ) {
			$observations['avocado_availability'] = array( 'fact_code' => 'avocado_availability', 'fact_value' => 'available', 'observation_basis' => 'observed' );
		}
		if ( $service_type && ! isset( $observations['service_type'] ) ) {
			$observations['service_type'] = array( 'fact_code' => 'service_type', 'fact_value' => $service_type, 'observation_basis' => 'observed' );
		}
		if ( $observations ) {
			BRC_Data::save_observations( $venue_id, array_values( $observations ), array(
				'visit_id' => (int) $visit['id'], 'person_review_id' => $review_id,
				'observed_on' => $visit_date, 'observed_time' => $visit_time,
				'observer_user_id' => $user_id, 'status' => 'pending',
			) );
		}
		$active_tags = wp_list_pluck( BRC_Data::tags(), 'id' );
		$tag_ids = array_values( array_intersect( array_map( 'absint', isset( $p['tags'] ) ? (array) $p['tags'] : array() ), array_map( 'absint', $active_tags ) ) );
		BRC_Data::link_tags( 'person_review', $review_id, $tag_ids, array( 'replace' => true, 'user_id' => $user_id ) );

		$result = BRC_Data::recalculate_review( $review_id );
		if ( is_wp_error( $result ) ) {
			$errors[] = $result->get_error_message();
			$result = array( 'headline' => null, 'scores' => array(), 'warnings' => array() );
		}
		BRC_Data::save_narrative( 'person_review', $review_id, array( 'regenerate' => true, 'status' => 'draft' ) );
		$errors = array_merge( $errors, self::handle_uploads( $p, $venue_id, (int) $visit['id'], $review_id, $visit_date ) );

		$status = 'draft';
		if ( 'submit' === $mode ) {
			$blocked = array();
			if ( 'drink_only' === $template && ( ! isset( $result['scores']['drink'] ) || null === $result['scores']['drink'] ) ) {
				$blocked[] = __( 'A drink-only review needs a rated drink.', 'breakfast-review-club' );
			}
			if ( 'drink_only' !== $template && null === $result['headline'] ) {
				$blocked[] = __( 'No headline yet: the dish evidence is below the minimum or missing. Saved as a draft with the working shown.', 'breakfast-review-club' );
			}
			if ( ( ! isset( $result['scores']['service'] ) || null === $result['scores']['service'] ) && '' === $service['missing_reason'] ) {
				$blocked[] = __( 'Rate the service, or say why it could not be rated. Saved as a draft.', 'breakfast-review-club' );
			}
			if ( $blocked ) {
				$errors = array_merge( $errors, $blocked );
				$mode   = 'preview';
			} else {
				$status = 'pending';
				self::write( BRC_Data::table( 'person_reviews' ), array(
					'status' => 'pending', 'submitted_at' => $now, 'updated_at' => $now,
				), array( 'id' => $review_id ) );
			}
		}
		BRC_Data::sync_visit( (int) $visit['id'] );
		if ( 'pending' === $status && class_exists( 'BRC_Admin_Tools' ) ) { $v = BRC_Data::get_venue( $venue_id ); BRC_Admin_Tools::notify( 'review_submitted', array( 'venue_name' => $v ? $v['name'] : '', 'reviewer_name' => BRC_Data::display_name( $user_id ), 'review_id' => $review_id, 'admin_url' => admin_url( 'admin.php?page=breakfast-review-club-moderation' ) ) ); }
		BRC_DB::audit( 'review_saved', 'person_review', $review_id, array( 'mode' => $mode, 'status' => $status, 'was_published' => $was_published ? 1 : 0 ) );

		$success = $notes;
		if ( 'pending' === $status ) {
			$success[] = BRC_Data::has_serious_issues( $issues )
				? __( 'Submitted. A serious issue code is included, so a moderator must review it before anything is published.', 'breakfast-review-club' )
				: __( 'Submitted for moderation. Nothing is public yet.', 'breakfast-review-club' );
		} elseif ( 'preview' === $mode ) {
			$success[] = __( 'Draft saved. The preview below is the full working; nothing is public.', 'breakfast-review-club' );
		} else {
			$success[] = __( 'Draft saved.', 'breakfast-review-club' );
		}
		if ( $was_published ) {
			$success[] = __( 'Your previously published review is out of public view until this edit is moderated.', 'breakfast-review-club' );
		}
		$target = add_query_arg( 'brc_edit', $review_id, remove_query_arg( array( 'brc_preview', 'brc_venue_id', 'brc_join' ), $return ) );
		if ( 'preview' === $mode ) {
			$target = add_query_arg( 'brc_preview', 1, $target );
		}
		self::redirect_with( $target, $success, $errors );
	}

	// ------------------------------------------------------------------
	// Uploads: validated images, EXIF/GPS stripped by re-encoding, or
	// rejected. Consent required, everything pending moderation.
	// ------------------------------------------------------------------

	/**
	 * Re-encode an image so no EXIF, GPS or text metadata can survive.
	 * GD first (a fresh encode carries nothing over, and phone
	 * orientation is applied before the tag is dropped); the WordPress
	 * image editor second, with the result checked. Returns a temp
	 * path, or null when stripping cannot be guaranteed — the caller
	 * then rejects the file rather than hoping.
	 */
	private static function strip_image( $path, $mime ) {
		$extensions = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' );
		if ( ! isset( $extensions[ $mime ] ) ) {
			return null;
		}
		$target = get_temp_dir() . 'brc-' . wp_generate_password( 12, false ) . '.' . $extensions[ $mime ];
		if ( function_exists( 'imagecreatefromstring' ) ) {
			$bytes = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local upload temp file.
			$image = $bytes ? @imagecreatefromstring( $bytes ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid images are rejected below.
			if ( $image ) {
				if ( 'image/jpeg' === $mime && function_exists( 'exif_read_data' ) ) {
					$exif = @exif_read_data( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- orientation only, then discarded.
					$orientation = isset( $exif['Orientation'] ) ? (int) $exif['Orientation'] : 1;
					if ( 3 === $orientation ) { $image = imagerotate( $image, 180, 0 ); }
					if ( 6 === $orientation ) { $image = imagerotate( $image, -90, 0 ); }
					if ( 8 === $orientation ) { $image = imagerotate( $image, 90, 0 ); }
					if ( 2 === $orientation && function_exists( 'imageflip' ) ) { imageflip( $image, IMG_FLIP_HORIZONTAL ); }
					if ( 4 === $orientation && function_exists( 'imageflip' ) ) { imageflip( $image, IMG_FLIP_VERTICAL ); }
				}
				$width = imagesx( $image ); $height = imagesy( $image );
				if ( max( $width, $height ) > 2000 ) {
					$scale  = 2000 / max( $width, $height );
					$resized = imagecreatetruecolor( max( 1, (int) round( $width * $scale ) ), max( 1, (int) round( $height * $scale ) ) );
					imagealphablending( $resized, false );
					imagesavealpha( $resized, true );
					imagecopyresampled( $resized, $image, 0, 0, 0, 0, imagesx( $resized ), imagesy( $resized ), $width, $height );
					imagedestroy( $image );
					$image = $resized;
				}
				$saved = false;
				if ( 'image/jpeg' === $mime ) {
					$saved = imagejpeg( $image, $target, 88 );
				} elseif ( 'image/png' === $mime ) {
					imagesavealpha( $image, true );
					$saved = imagepng( $image, $target, 6 );
				} elseif ( function_exists( 'imagewebp' ) ) {
					$saved = imagewebp( $image, $target, 88 );
				}
				imagedestroy( $image );
				if ( $saved && file_exists( $target ) ) {
					return $target;
				}
			}
		}
		$editor = wp_get_image_editor( $path );
		if ( is_wp_error( $editor ) ) {
			return null;
		}
		$editor->set_quality( 88 );
		$size = $editor->get_size();
		if ( $size && max( $size['width'], $size['height'] ) > 2000 ) {
			$editor->resize( 2000, 2000, false );
		}
		$saved = $editor->save( $target, $mime );
		if ( is_wp_error( $saved ) || ! file_exists( $target ) ) {
			return null;
		}
		if ( 'image/jpeg' === $mime && function_exists( 'exif_read_data' ) ) {
			$exif = @exif_read_data( $target, null, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- verification read.
			if ( ! empty( $exif['GPS'] ) || ! empty( $exif['EXIF'] ) || ! empty( $exif['IFD0'] ) ) {
				unlink( $target ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- own temp file.
				return null; // Metadata survived: reject, never publish and hope.
			}
		}
		return $target;
	}

	/** Process the four upload groups. Returns error strings. */
	private static function handle_uploads( $p, $venue_id, $visit_id, $review_id, $visit_date ) {
		global $wpdb;
		$groups = array();
		foreach ( array( 'food', 'venue', 'entrance', 'menu' ) as $type ) {
			$key = 'brc_photos_' . $type;
			if ( empty( $_FILES[ $key ]['name'] ) || ! is_array( $_FILES[ $key ]['name'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked in handle_save_review().
				continue;
			}
			foreach ( $_FILES[ $key ]['name'] as $index => $name ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				if ( '' === $name || ! isset( $_FILES[ $key ]['error'][ $index ] ) || UPLOAD_ERR_NO_FILE === (int) $_FILES[ $key ]['error'][ $index ] ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
					continue;
				}
				$groups[] = array(
					'type' => $type, 'name' => sanitize_file_name( wp_unslash( $name ) ),
					'tmp'  => isset( $_FILES[ $key ]['tmp_name'][ $index ] ) ? $_FILES[ $key ]['tmp_name'][ $index ] : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- PHP upload path, verified with is_uploaded_file().
					'error' => (int) $_FILES[ $key ]['error'][ $index ], // phpcs:ignore WordPress.Security.NonceVerification.Missing
					'size'  => isset( $_FILES[ $key ]['size'][ $index ] ) ? (int) $_FILES[ $key ]['size'][ $index ] : 0, // phpcs:ignore WordPress.Security.NonceVerification.Missing
				);
			}
		}
		if ( ! $groups ) {
			return array();
		}
		if ( empty( $p['photo_consent'] ) ) {
			return array( __( 'Images were not uploaded: the consent confirmation is required.', 'breakfast-review-club' ) );
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
		$settings = self::settings();
		$photos_t = BRC_Data::table( 'photos' );
		$photo_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $photos_t WHERE person_review_id = %d AND photo_type <> 'menu' AND moderation_status <> 'rejected'", $review_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		$menu_count  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $photos_t WHERE visit_id = %d AND photo_type = 'menu' AND moderation_status <> 'rejected'", $visit_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		$menu_date   = self::clean_date( isset( $p['menu_date'] ) ? $p['menu_date'] : '' );
		$allowed     = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' );
		$errors      = array();
		foreach ( $groups as $file ) {
			$label = $file['name'] ? $file['name'] : __( 'image', 'breakfast-review-club' );
			if ( 'menu' === $file['type'] && $menu_count >= (int) $settings['reviews']['menu_limit_per_visit'] ) {
				$errors[] = sprintf( __( '%s was not uploaded: the menu limit for this visit is reached.', 'breakfast-review-club' ), $label );
				continue;
			}
			if ( 'menu' !== $file['type'] && $photo_count >= (int) $settings['reviews']['photo_limit_per_review'] ) {
				$errors[] = sprintf( __( '%s was not uploaded: the photo limit for this review is reached.', 'breakfast-review-club' ), $label );
				continue;
			}
			if ( UPLOAD_ERR_OK !== $file['error'] || ! $file['tmp'] || ! is_uploaded_file( $file['tmp'] ) || $file['size'] > wp_max_upload_size() ) {
				$errors[] = sprintf( __( '%s was not uploaded: the upload failed or the file is too large.', 'breakfast-review-club' ), $label );
				continue;
			}
			$info = @getimagesize( $file['tmp'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- invalid images rejected below.
			if ( ! $info || ! isset( $allowed[ $info['mime'] ] ) || $info[0] * $info[1] > 40000000 ) {
				$errors[] = sprintf( __( '%s was not uploaded: JPEG, PNG or WebP images only.', 'breakfast-review-club' ), $label );
				continue;
			}
			$stripped = self::strip_image( $file['tmp'], $info['mime'] );
			if ( ! $stripped ) {
				$errors[] = sprintf( __( '%s was rejected: its EXIF/GPS data could not be stripped with certainty on this server.', 'breakfast-review-club' ), $label );
				continue;
			}
			$base = sanitize_file_name( pathinfo( $label, PATHINFO_FILENAME ) );
			$sideload = wp_handle_sideload(
				array(
					'name'     => ( $base ? $base : 'brc-image' ) . '.' . $allowed[ $info['mime'] ],
					'type'     => $info['mime'],
					'tmp_name' => $stripped,
					'error'    => 0,
					'size'     => filesize( $stripped ),
				),
				array( 'test_form' => false, 'mimes' => array( 'jpg|jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp' ) )
			);
			if ( file_exists( $stripped ) ) {
				unlink( $stripped ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- own temp file.
			}
			if ( ! empty( $sideload['error'] ) || empty( $sideload['file'] ) ) {
				$errors[] = sprintf( __( '%s was not uploaded: %s', 'breakfast-review-club' ), $label, isset( $sideload['error'] ) ? $sideload['error'] : __( 'unknown error', 'breakfast-review-club' ) );
				continue;
			}
			$caption = sanitize_text_field( (string) self::in( $p, array( 'photo_caption', $file['type'] ) ) );
			$attachment_id = wp_insert_attachment( array(
				'post_mime_type' => $info['mime'],
				'post_title'     => $caption ? $caption : self::humanise( $file['type'] ) . ' photo',
				'post_status'    => 'private', // Moderation decides visibility in the club; the media library does not.
				'post_author'    => get_current_user_id(),
			), $sideload['file'] );
			if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
				$errors[] = sprintf( __( '%s could not be stored.', 'breakfast-review-club' ), $label );
				continue;
			}
			wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $sideload['file'] ) );
			self::write( $photos_t, array(
				'attachment_id' => (int) $attachment_id, 'venue_id' => $venue_id, 'visit_id' => $visit_id,
				'person_review_id' => $review_id, 'photo_type' => $file['type'],
				'taken_on' => 'menu' === $file['type'] && $menu_date ? $menu_date : $visit_date,
				'caption' => $caption, 'consent_confirmed' => 1, 'moderation_status' => 'pending',
				'uploaded_by' => get_current_user_id(), 'created_at' => BRC_Data::now(), 'updated_at' => BRC_Data::now(),
			) );
			if ( 'menu' === $file['type'] ) { $menu_count++; } else { $photo_count++; }
		}
		return $errors;
	}

	// ------------------------------------------------------------------
	// [brc_correction_form] corrections, right of reply, takedown, stale.
	// ------------------------------------------------------------------

	public static function sc_correction_form( $atts ) {
		self::enqueue_css();
		self::atts( $atts, array() );
		return self::correction_form_html();
	}

	/** A correction may only point at published evidence. */
	private static function valid_correction_entity( $venue, $entity_type, $entity_id ) {
		$entity_id = absint( $entity_id );
		if ( 'person_review' === $entity_type || 'review' === $entity_type ) {
			$review = BRC_Data::get_review( $entity_id );
			$visit  = $review ? BRC_Data::get_visit( (int) $review['visit_id'] ) : null;
			if ( $review && 'published' === $review['status'] && $visit && 'published' === $visit['status'] && (int) $visit['venue_id'] === (int) $venue['id'] ) {
				return array( 'person_review', $entity_id );
			}
		} elseif ( 'visit' === $entity_type ) {
			$visit = BRC_Data::get_visit( $entity_id );
			if ( $visit && 'published' === $visit['status'] && (int) $visit['venue_id'] === (int) $venue['id'] ) {
				return array( 'visit', $entity_id );
			}
		} elseif ( 'photo' === $entity_type ) {
			foreach ( self::published_photos( (int) $venue['id'] ) as $photo ) {
				if ( (int) $photo['id'] === $entity_id ) {
					return array( 'photo', $entity_id );
				}
			}
		}
		return array( 'venue', (int) $venue['id'] );
	}

	private static function correction_form_html() {
		$html = '<div class="brc brc-form-wrap">';
		if ( self::get_int( 'brc_sent' ) ) {
			$html .= '<p class="brc-notice brc-notice-success" role="status">'
				. esc_html__( 'Thank you. A person will read it; nothing changes automatically, and scores are never edited by a form.', 'breakfast-review-club' ) . '</p>';
		}
		$error = sanitize_key( self::get_param( 'brc_correction_error' ) );
		$words = array(
			'incomplete' => __( 'A venue, a contact email and a message are needed.', 'breakfast-review-club' ),
			'rate'       => __( 'Too many requests from this connection just now. Please try again later.', 'breakfast-review-club' ),
			'save'       => __( 'The request could not be saved. Please try again.', 'breakfast-review-club' ),
		);
		if ( isset( $words[ $error ] ) ) {
			$html .= '<p class="brc-notice brc-notice-error" role="alert">' . esc_html( $words[ $error ] ) . '</p>';
		}
		$venue  = self::get_param( 'brc_venue' ) ? self::public_venue( self::get_param( 'brc_venue' ) ) : null;
		$entity = $venue ? self::valid_correction_entity( $venue, sanitize_key( self::get_param( 'brc_entity' ) ), self::get_int( 'brc_entity_id' ) ) : array( 'venue', 0 );
		$return = add_query_arg( array_filter( array(
			'brc_correct' => 1,
			'brc_venue'   => $venue ? $venue['slug'] : '',
		) ), self::current_url() );
		$html .= '<h3>' . esc_html__( 'Correction, right of reply, or takedown', 'breakfast-review-club' ) . '</h3>'
			. '<p class="brc-note">' . esc_html__( 'Facts change, menus age, and venues deserve a reply. Tell us what is wrong, stale, or should come down, and a person will look at the dated evidence. Your email is used only to answer you.', 'breakfast-review-club' ) . '</p>'
			. '<form class="brc-review-form" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">'
			. '<input type="hidden" name="action" value="brc_correction">'
			. '<input type="hidden" name="brc_return_url" value="' . esc_url( $return ) . '">'
			. '<input type="hidden" name="brc_entity" value="' . esc_attr( $entity[0] ) . '">'
			. '<input type="hidden" name="brc_entity_id" value="' . (int) $entity[1] . '">'
			. wp_nonce_field( 'brc_correction', '_brc_nonce', true, false )
			. '<p class="brc-honeypot" aria-hidden="true"><label>Company <input type="text" name="brc_company" value="" tabindex="-1" autocomplete="off"></label></p>';
		$options = array( '' => __( 'Choose a venue…', 'breakfast-review-club' ) );
		foreach ( BRC_Data::venues( array( 'active', 'closed' ) ) as $one ) {
			$options[ (int) $one['id'] ] = $one['name'] . ( $one['town'] ? ' — ' . $one['town'] : '' );
		}
		$html .= self::select_field( 'brc_venue_id', __( 'Venue', 'breakfast-review-club' ), $options, $venue ? (int) $venue['id'] : '' );
		if ( 'venue' !== $entity[0] ) {
			$html .= '<p class="brc-note">' . esc_html( sprintf( __( 'About a specific published %s (#%d).', 'breakfast-review-club' ), self::humanise( $entity[0] ), $entity[1] ) ) . '</p>';
		}
		$html .= self::select_field( 'brc_correction_type', __( 'What is this?', 'breakfast-review-club' ), array(
			'correction'     => __( 'A fact is wrong', 'breakfast-review-club' ),
			'stale_evidence' => __( 'Evidence is stale — things have changed', 'breakfast-review-club' ),
			'right_of_reply' => __( 'Right of reply from the venue', 'breakfast-review-club' ),
			'takedown'       => __( 'Photo or menu takedown', 'breakfast-review-club' ),
			'other'          => __( 'Something else', 'breakfast-review-club' ),
		), 'photo' === $entity[0] ? 'takedown' : 'correction' );
		$html .= self::text_field( 'brc_contact_name', __( 'Your name', 'breakfast-review-club' ), '' );
		$html .= self::text_field( 'brc_contact_email', __( 'Your email', 'breakfast-review-club' ), '', 'email', ' required' );
		$html .= '<label class="brc-field" for="brc-correction-message"><span>' . esc_html__( 'Message', 'breakfast-review-club' ) . '</span>'
			. '<textarea id="brc-correction-message" name="brc_message" rows="6" required></textarea></label>';
		$html .= '<p class="brc-actions"><button type="submit" class="brc-button-primary">' . esc_html__( 'Send', 'breakfast-review-club' ) . '</button></p></form></div>';
		return $html;
	}

	public static function handle_correction() {
		if ( ! isset( $_POST['_brc_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_brc_nonce'] ) ), 'brc_correction' ) ) {
			wp_die( esc_html__( 'Security check failed. Please go back and try again.', 'breakfast-review-club' ) );
		}
		$return = remove_query_arg( array( 'brc_sent', 'brc_correction_error' ), self::return_url() );
		if ( ! empty( $_POST['brc_company'] ) ) {
			// Honeypot: answer like success, store nothing.
			wp_safe_redirect( add_query_arg( 'brc_sent', 1, $return ) );
			exit;
		}
		// Basic rate limit by hashed address. REMOTE_ADDR only: forwarded
		// headers are a claim, not evidence. No address is stored.
		$ip  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$key = 'brc_corr_' . hash_hmac( 'sha256', $ip, wp_salt() );
		$count = (int) get_transient( $key );
		if ( $count >= 3 ) {
			wp_safe_redirect( add_query_arg( 'brc_correction_error', 'rate', $return ) );
			exit;
		}
		$venue = isset( $_POST['brc_venue_id'] ) ? self::public_venue( absint( $_POST['brc_venue_id'] ) ) : null;
		$email = isset( $_POST['brc_contact_email'] ) ? sanitize_email( wp_unslash( $_POST['brc_contact_email'] ) ) : '';
		$message = isset( $_POST['brc_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['brc_message'] ) ) : '';
		if ( ! $venue || ! is_email( $email ) || '' === $message ) {
			wp_safe_redirect( add_query_arg( 'brc_correction_error', 'incomplete', $return ) );
			exit;
		}
		$entity = self::valid_correction_entity(
			$venue,
			isset( $_POST['brc_entity'] ) ? sanitize_key( wp_unslash( $_POST['brc_entity'] ) ) : 'venue',
			isset( $_POST['brc_entity_id'] ) ? absint( $_POST['brc_entity_id'] ) : 0
		);
		$type = isset( $_POST['brc_correction_type'] ) ? sanitize_key( wp_unslash( $_POST['brc_correction_type'] ) ) : 'correction';
		$result = BRC_Data::create_correction( array(
			'venue_id'        => (int) $venue['id'],
			'entity_type'     => $entity[0],
			'entity_id'       => $entity[1],
			'correction_type' => in_array( $type, array( 'correction', 'stale_evidence', 'right_of_reply', 'takedown', 'other' ), true ) ? $type : 'correction',
			'contact_name'    => isset( $_POST['brc_contact_name'] ) ? sanitize_text_field( wp_unslash( $_POST['brc_contact_name'] ) ) : '',
			'contact_email'   => $email,
			'message'         => $message,
		) );
		if ( is_wp_error( $result ) ) {
			wp_safe_redirect( add_query_arg( 'brc_correction_error', 'save', $return ) );
			exit;
		}
		set_transient( $key, $count + 1, HOUR_IN_SECONDS );
		if ( class_exists( 'BRC_Admin_Tools' ) ) { BRC_Admin_Tools::notify( 'correction_received', array( 'venue_name' => $venue['name'], 'correction_id' => is_numeric( $result ) ? (int) $result : 0, 'admin_url' => admin_url( 'admin.php?page=breakfast-review-club-corrections' ) ) ); }
		wp_safe_redirect( add_query_arg( 'brc_sent', 1, $return ) );
		exit;
	}

	// ------------------------------------------------------------------
	// Open Graph basics for a published venue, visit or review. No
	// review structured data: see the file header.
	// ------------------------------------------------------------------

	public static function open_graph() {
		if ( is_admin() || self::get_int( 'brc_correct' ) || self::get_int( 'brc_edit' ) || self::get_int( 'brc_form' ) ) {
			return;
		}
		$title = ''; $description = ''; $url = ''; $venue = null; $photos = array();
		$review_id = self::get_int( 'brc_review' );
		$visit_id  = self::get_int( 'brc_visit' );
		if ( $review_id ) {
			$review = BRC_Data::get_review( $review_id );
			$visit  = $review ? BRC_Data::get_visit( (int) $review['visit_id'] ) : null;
			$venue  = $visit ? self::public_venue( (int) $visit['venue_id'] ) : null;
			if ( ! $review || 'published' !== $review['status'] || ! $visit || 'published' !== $visit['status'] || ! $venue ) {
				return;
			}
			$title = $venue['name'] . ' — ' . __( 'Breakfast Review Club', 'breakfast-review-club' );
			$description = wp_strip_all_tags( self::narrative_html( 'person_review', $review_id, $venue, $visit, $review ) );
			$url = BRC_Data::review_url( $review_id );
			$photos = self::published_photos( (int) $venue['id'], 0, $review_id );
		} elseif ( $visit_id ) {
			$visit = BRC_Data::get_visit( $visit_id );
			$venue = $visit ? self::public_venue( (int) $visit['venue_id'] ) : null;
			if ( ! $visit || 'published' !== $visit['status'] || ! $venue ) {
				return;
			}
			$title = $venue['name'] . ' — ' . __( 'Breakfast Review Club', 'breakfast-review-club' );
			$description = wp_strip_all_tags( self::narrative_html( 'visit', $visit_id, $venue, $visit ) );
			$url = BRC_Data::visit_url( $visit_id );
			$photos = self::published_photos( (int) $venue['id'], $visit_id );
		} elseif ( '' !== self::get_param( 'brc_venue' ) ) {
			$venue = self::public_venue( self::get_param( 'brc_venue' ) );
			if ( ! $venue ) {
				return;
			}
			$title = $venue['name'] . ( $venue['town'] ? ', ' . $venue['town'] : '' ) . ' — ' . __( 'Breakfast Review Club', 'breakfast-review-club' );
			$description = BRC_Data::generate_narrative( 'venue', (int) $venue['id'] );
			$url = BRC_Data::venue_url( $venue );
			$photos = self::published_photos( (int) $venue['id'] );
		} else {
			return;
		}
		$image = '';
		foreach ( $photos as $photo ) {
			if ( 'menu' !== $photo['photo_type'] ) {
				$image = wp_get_attachment_image_url( (int) $photo['attachment_id'], 'large' );
				break;
			}
		}
		$description = wp_trim_words( $description, 45 );
		echo '<meta property="og:type" content="article">' . "\n";
		echo '<meta property="og:title" content="' . esc_attr( $title ) . '">' . "\n";
		echo '<meta property="og:description" content="' . esc_attr( $description ) . '">' . "\n";
		echo '<meta property="og:url" content="' . esc_url( $url ) . '">' . "\n";
		echo '<meta property="og:site_name" content="' . esc_attr( get_bloginfo( 'name' ) ) . '">' . "\n";
		if ( $image ) {
			echo '<meta property="og:image" content="' . esc_url( $image ) . '">' . "\n";
		}
		echo '<meta name="twitter:card" content="' . ( $image ? 'summary_large_image' : 'summary' ) . '">' . "\n";
		echo '<meta name="description" content="' . esc_attr( $description ) . '">' . "\n";
	}
}
