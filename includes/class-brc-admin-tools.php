<?php
/**
 * Plain WordPress admin tools: scoring preview, venues and merge,
 * moderation and narratives, reviewers, notification templates,
 * corrections, social drafts and an admin guide.
 *
 * Data rules live in BRC_Data and arithmetic in BRC_Scoring; this class
 * is screens, capability and nonce checks, sanitising and redirects.
 * The exceptions are deliberate and narrow: venue merge (BRC_Data has
 * no merge method, so it is done here with prepared queries, counts
 * and an audit row, keeping the duplicate row as a redirect), the
 * private reviewer table (which BRC_Data never reads, and which is
 * shown here only to brc_manage on one edit screen, only while
 * demographic collection is switched on, and never in a list, an
 * audit row or a notification), and two venue publication-gate flags
 * BRC_Data::save_venue() does not accept.
 *
 * Registration stays closed: there is no sign-up route here, only
 * admin editing of users an administrator has already created.
 * Social drafts are drafts; nothing in this file posts anywhere.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BRC_Admin_Tools {

	const TEMPLATES_OPTION = 'brc_notification_templates';

	const PAGES = array(
		'scoring'       => 'breakfast-review-club-scoring',
		'venues'        => 'breakfast-review-club-venues',
		'moderation'    => 'breakfast-review-club-moderation',
		'reviewers'     => 'breakfast-review-club-reviewers',
		'corrections'   => 'breakfast-review-club-corrections',
		'social'        => 'breakfast-review-club-social-drafts',
		'notifications' => 'breakfast-review-club-notifications',
		'guide'         => 'breakfast-review-club-guide',
	);

	/**
	 * Menus and the one admin-post dispatcher. The menu runs after
	 * BRC_Admin so the parent menu exists first.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_brc_admin_tools', array( __CLASS__, 'handle_post' ) );
	}

	/**
	 * Submenus under the club menu. The parent menu itself needs
	 * brc_manage (see BRC_Admin), but each submenu still carries the
	 * capability that fits the work, so moderation screens are not
	 * quietly manager-only in code if the parent ever changes.
	 */
	public static function menu() {
		$pages = array(
			array( 'scoring', __( 'Scoring preview', 'breakfast-review-club' ), 'brc_manage', 'scoring_page' ),
			array( 'venues', __( 'Venues', 'breakfast-review-club' ), 'brc_manage', 'venues_page' ),
			array( 'moderation', __( 'Moderation', 'breakfast-review-club' ), 'brc_moderate_reviews', 'moderation_page' ),
			array( 'reviewers', __( 'Reviewers', 'breakfast-review-club' ), 'brc_manage', 'reviewers_page' ),
			array( 'corrections', __( 'Corrections', 'breakfast-review-club' ), 'brc_moderate_reviews', 'corrections_page' ),
			array( 'social', __( 'Social drafts', 'breakfast-review-club' ), 'brc_moderate_reviews', 'social_page' ),
			array( 'notifications', __( 'Notification templates', 'breakfast-review-club' ), 'brc_manage', 'notifications_page' ),
			array( 'guide', __( 'Admin guide', 'breakfast-review-club' ), 'brc_manage', 'guide_page' ),
		);
		foreach ( $pages as $page ) {
			add_submenu_page(
				'breakfast-review-club',
				$page[1],
				$page[1],
				$page[2],
				self::PAGES[ $page[0] ],
				array( __CLASS__, $page[3] )
			);
		}
	}

	// --- Small helpers -------------------------------------------------

	private static function require_cap( $capability ) {
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'breakfast-review-club' ) );
		}
	}

	/**
	 * Admin URL for one of these screens.
	 *
	 * @param string $page Page key in self::PAGES.
	 * @param array  $args Extra query arguments.
	 * @return string
	 */
	private static function url( $page, $args = array() ) {
		$slug = isset( self::PAGES[ $page ] ) ? self::PAGES[ $page ] : 'breakfast-review-club';
		return add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) );
	}

	/** Raw unslashed POST value; the caller sanitises. Nonce and capability are checked in handle_post() or the page. */
	private static function input( $key, $default = '' ) {
		return isset( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : $default; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified by the dispatcher/page before use.
	}

	/** Raw unslashed GET value; the caller sanitises. Read-only screens only. */
	private static function query( $key, $default = '' ) {
		return isset( $_GET[ $key ] ) ? wp_unslash( $_GET[ $key ] ) : $default; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display filters.
	}

	private static function settings() {
		return class_exists( 'BRC_Settings' ) ? BRC_Settings::get() : array();
	}

	private static function setting( $group, $key, $default = '' ) {
		$settings = self::settings();
		return isset( $settings[ $group ][ $key ] ) ? $settings[ $group ][ $key ] : $default;
	}

	/** Page opening: wrap, title and any one-shot notice from a redirect. */
	private static function heading( $title ) {
		echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1>';
		$key    = 'brc_tools_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
			delete_transient( $key );
			$class = isset( $notice['type'] ) && 'error' === $notice['type'] ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $class ) . ' is-dismissible"><p>' . esc_html( $notice['message'] ) . '</p></div>';
		}
	}

	/** Store a one-shot notice, redirect, stop. Every state-changing POST ends here. */
	private static function finish( $url, $message, $type = 'success' ) {
		set_transient(
			'brc_tools_notice_' . get_current_user_id(),
			array( 'type' => $type, 'message' => (string) $message ),
			MINUTE_IN_SECONDS
		);
		wp_safe_redirect( $url );
		exit;
	}

	/** Open a state-changing form: admin-post, dispatcher action, per-action nonce. */
	private static function open_form( $do ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="brc_admin_tools" />';
		echo '<input type="hidden" name="brc_do" value="' . esc_attr( $do ) . '" />';
		wp_nonce_field( 'brc_tools_' . $do );
	}

	private static function hidden( $name, $value ) {
		echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
	}

	/**
	 * Remember where a row action came from. Only whitelisted display
	 * arguments survive the round trip (see back_args()), so a tampered
	 * value can at most choose another of these screens' own filters.
	 */
	private static function back_field( $args ) {
		self::hidden( 'brc_back', base64_encode( (string) wp_json_encode( $args ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- opaque form state, whitelisted on return.
	}

	private static function back_args() {
		$raw     = base64_decode( (string) self::input( 'brc_back' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- see back_field().
		$decoded = $raw ? json_decode( $raw, true ) : array();
		$args    = array();
		if ( ! is_array( $decoded ) ) {
			return $args;
		}
		foreach ( array( 'brc_review_id', 'brc_visit_id', 'brc_venue_id', 'brc_draft_id', 'brc_correction_id', 'brc_user_id', 'brc_new' ) as $key ) {
			if ( ! empty( $decoded[ $key ] ) ) {
				$args[ $key ] = absint( $decoded[ $key ] );
			}
		}
		foreach ( array( 'brc_queue', 'brc_status' ) as $key ) {
			if ( ! empty( $decoded[ $key ] ) ) {
				$args[ $key ] = sanitize_key( $decoded[ $key ] );
			}
		}
		if ( ! empty( $decoded['brc_search'] ) ) {
			$args['brc_search'] = sanitize_text_field( $decoded['brc_search'] );
		}
		return $args;
	}

	private static function options_html( $options, $current ) {
		$html = '';
		foreach ( $options as $value => $label ) {
			$html .= '<option value="' . esc_attr( (string) $value ) . '" ' . selected( (string) $value, (string) $current, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return $html;
	}

	private static function select_html( $name, $options, $current, $id = '' ) {
		return '<select name="' . esc_attr( $name ) . '"' . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>'
			. self::options_html( $options, $current ) . '</select>';
	}

	/** One form-table row. $control is HTML built by this class from escaped parts. */
	private static function row( $label, $control, $description = '', $id = '' ) {
		echo '<tr><th scope="row">';
		echo $id ? '<label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>' : esc_html( $label );
		echo '</th><td>' . $control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- controls are built and escaped in this class.
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	private static function text_input( $name, $value, $type = 'text', $class = 'regular-text' ) {
		return '<input type="' . esc_attr( $type ) . '" class="' . esc_attr( $class ) . '" name="' . esc_attr( $name )
			. '" id="' . esc_attr( 'brc-' . sanitize_key( $name ) ) . '" value="' . esc_attr( (string) $value ) . '" />';
	}

	private static function label_for( $code ) {
		$labels = array(
			'draft'            => __( 'Draft', 'breakfast-review-club' ),
			'pending'          => __( 'Pending', 'breakfast-review-club' ),
			'published'        => __( 'Published', 'breakfast-review-club' ),
			'rejected'         => __( 'Rejected', 'breakfast-review-club' ),
			'private'          => __( 'Private', 'breakfast-review-club' ),
			'active'           => __( 'Active', 'breakfast-review-club' ),
			'closed'           => __( 'Closed', 'breakfast-review-club' ),
			'duplicate'        => __( 'Duplicate', 'breakfast-review-club' ),
			'approved'         => __( 'Approved', 'breakfast-review-club' ),
			'suspended'        => __( 'Suspended', 'breakfast-review-club' ),
			'reviewed'         => __( 'Reviewed', 'breakfast-review-club' ),
			'actioned'         => __( 'Actioned', 'breakfast-review-club' ),
			'pending_approval' => __( 'Pending approval', 'breakfast-review-club' ),
			'posted'           => __( 'Marked posted', 'breakfast-review-club' ),
			'legacy_joint'     => __( 'Legacy joint visit', 'breakfast-review-club' ),
			'standard'         => __( 'Standard visit', 'breakfast-review-club' ),
			'food'             => __( 'Food', 'breakfast-review-club' ),
			'drink_only'       => __( 'Drink only', 'breakfast-review-club' ),
			'full_english'     => __( 'Full English', 'breakfast-review-club' ),
			'avocado_toast'    => __( 'Avocado on toast', 'breakfast-review-club' ),
			'other'            => __( 'Other breakfast', 'breakfast-review-club' ),
			'team'             => __( 'Team', 'breakfast-review-club' ),
			'member'           => __( 'Member', 'breakfast-review-club' ),
			'public'           => __( 'Public', 'breakfast-review-club' ),
		);
		return isset( $labels[ $code ] ) ? $labels[ $code ] : ucwords( str_replace( '_', ' ', (string) $code ) );
	}

	private static function status_options( $statuses, $with_all = false ) {
		$options = $with_all ? array( 'all' => __( 'All statuses', 'breakfast-review-club' ) ) : array();
		foreach ( $statuses as $status ) {
			$options[ $status ] = self::label_for( $status );
		}
		return $options;
	}

	/** Display a score or an honest dash; unknown is never zero. */
	private static function score_text( $score, $decimals = 2 ) {
		return ( null === $score || '' === $score || ! is_numeric( $score ) )
			? '—'
			: BRC_Data::format_score( (float) $score, $decimals );
	}

	private static function venue_name( $venue_id ) {
		static $cache = array();
		$venue_id = absint( $venue_id );
		if ( ! isset( $cache[ $venue_id ] ) ) {
			$venue              = $venue_id ? BRC_Data::get_venue( $venue_id, false ) : null;
			$cache[ $venue_id ] = $venue ? $venue['name'] : __( '(venue missing)', 'breakfast-review-club' );
		}
		return $cache[ $venue_id ];
	}

	private static function table_exists( $name ) {
		global $wpdb;
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', BRC_Data::table( $name ) ) );
	}

	private static function json_block( $value ) {
		echo '<details><summary>' . esc_html__( 'Structured data', 'breakfast-review-club' ) . '</summary><pre style="white-space:pre-wrap">'
			. esc_html( (string) wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</pre></details>';
	}

	/** Issue codes as readable text, serious ones marked. */
	private static function issues_text( $issues ) {
		$codes = class_exists( 'BRC_Scoring' ) ? BRC_Scoring::issue_codes() : array();
		$parts = array();
		foreach ( array( 'food', 'service' ) as $group ) {
			foreach ( isset( $issues[ $group ] ) && is_array( $issues[ $group ] ) ? $issues[ $group ] : array() as $code ) {
				$code    = strtoupper( trim( (string) $code ) );
				$label   = isset( $codes[ $group ][ $code ]['label'] ) ? $codes[ $group ][ $code ]['label'] : $code;
				$serious = ! empty( $codes[ $group ][ $code ]['serious'] );
				$parts[] = $label . ( $serious ? ' (' . __( 'serious', 'breakfast-review-club' ) . ')' : '' );
			}
		}
		return $parts ? implode( '; ', $parts ) : __( 'None recorded', 'breakfast-review-club' );
	}

	// --- POST dispatcher -----------------------------------------------

	/**
	 * One entry point for every state-changing form: whitelist the
	 * action, check its capability and its own nonce, then hand over.
	 * Handlers sanitise their own fields and always redirect.
	 */
	public static function handle_post() {
		$actions = array(
			'venue_save'           => 'brc_manage',
			'venue_merge'          => 'brc_manage',
			'reviewer_save'        => 'brc_manage',
			'templates_save'       => 'brc_manage',
			'moderation_status'    => 'brc_moderate_reviews',
			'narrative_regenerate' => 'brc_moderate_reviews',
			'narrative_save'       => 'brc_moderate_reviews',
			'correction_save'      => 'brc_moderate_reviews',
			'social_create'        => 'brc_moderate_reviews',
			'social_status'        => 'brc_moderate_reviews',
		);
		$do = sanitize_key( self::input( 'brc_do' ) );
		if ( ! isset( $actions[ $do ] ) ) {
			wp_die( esc_html__( 'Unknown Breakfast Review Club action.', 'breakfast-review-club' ) );
		}
		self::require_cap( $actions[ $do ] );
		check_admin_referer( 'brc_tools_' . $do );
		$method = 'post_' . $do;
		self::$method();
		// Handlers redirect and exit; this is only a backstop.
		wp_safe_redirect( admin_url( 'admin.php?page=breakfast-review-club' ) );
		exit;
	}

	// --- Scoring preview (0.2.0) ---------------------------------------

	/**
	 * Synthetic fixtures and a manual calculator. Nothing on this
	 * screen is saved, and no real or historic record is read: the
	 * fixture file holds invented edge cases only, and the calculator
	 * starts from an invented preset. Its two POSTs change no state,
	 * so they stay on the page, still behind a capability and a nonce.
	 */
	public static function scoring_page() {
		self::require_cap( 'brc_manage' );
		$action  = '';
		$values  = self::calculator_defaults();
		$issues  = array( 'food' => array(), 'service' => array() );
		$result  = null;
		$report  = null;
		if ( isset( $_POST['brc_scoring_action'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked on the next line.
			check_admin_referer( 'brc_tools_scoring' );
			$action = sanitize_key( self::input( 'brc_scoring_action' ) );
			if ( 'fixtures' === $action ) {
				$report = self::run_fixtures();
			} elseif ( 'calculate' === $action ) {
				$submitted = self::input( 'brc_calc', array() );
				if ( is_array( $submitted ) ) {
					foreach ( $submitted as $key => $value ) {
						if ( is_scalar( $value ) ) {
							$values[ sanitize_key( $key ) ] = sanitize_text_field( (string) $value );
						}
					}
				}
				foreach ( array( 'food', 'service' ) as $group ) {
					$chosen = self::input( 'brc_issues_' . $group, array() );
					$known  = BRC_Scoring::issue_codes();
					foreach ( is_array( $chosen ) ? $chosen : array() as $code ) {
						$code = strtoupper( sanitize_key( $code ) );
						if ( isset( $known[ $group ][ $code ] ) ) {
							$issues[ $group ][] = $code;
						}
					}
				}
				$result = self::calculate_preview( $values, $issues );
			}
		}

		self::heading( __( 'Scoring preview', 'breakfast-review-club' ) );
		echo '<p>' . esc_html__( 'Synthetic data only. Nothing here is saved, no venue or review is read, and access facts are not an input because they carry zero headline points. Blank means unknown, never zero.', 'breakfast-review-club' ) . '</p>';

		echo '<h2>' . esc_html__( 'Synthetic fixtures', 'breakfast-review-club' ) . '</h2>';
		echo '<p>' . esc_html__( 'Runs tests/synthetic-fixtures.json against the scoring engine exactly as tests/README.md describes: expected values are subsets, numbers within the file tolerance, lists at full length. A case whose call this screen does not know is reported as skipped, never as passed.', 'breakfast-review-club' ) . '</p>';
		echo '<form method="post">';
		wp_nonce_field( 'brc_tools_scoring' );
		echo '<input type="hidden" name="brc_scoring_action" value="fixtures" />';
		submit_button( __( 'Run synthetic fixtures', 'breakfast-review-club' ), 'secondary', 'submit', false );
		echo '</form>';
		if ( null !== $report ) {
			self::render_fixture_report( $report );
		}

		echo '<h2>' . esc_html__( 'Manual calculator', 'breakfast-review-club' ) . '</h2>';
		echo '<p>' . esc_html__( 'The fields start from an invented all-eights preset. All scores are 0 to 10, already normalised. Only the sections the chosen mode uses are read; a legacy joint visit combines the Full English and avocado sections and counts once.', 'breakfast-review-club' ) . ' ';
		echo '<a href="' . esc_url( self::url( 'scoring' ) ) . '">' . esc_html__( 'Reset to the preset', 'breakfast-review-club' ) . '</a></p>';
		self::calculator_form( $values, $issues );
		if ( null !== $result ) {
			self::render_calculation( $result );
		}
		echo '</div>';
	}

	/** Run the synthetic fixture file. Returns summary counts and one row per case. */
	private static function run_fixtures() {
		$dir  = defined( 'BRC_PLUGIN_DIR' ) ? BRC_PLUGIN_DIR : plugin_dir_path( __FILE__ ) . '../';
		$file = $dir . 'tests/synthetic-fixtures.json';
		if ( ! is_readable( $file ) ) {
			return array( 'error' => __( 'tests/synthetic-fixtures.json is not present in this install, so no fixture ran. Nothing is claimed as passed.', 'breakfast-review-club' ) );
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local plugin test file.
		if ( ! is_array( $data ) || ! isset( $data['cases'] ) || ! is_array( $data['cases'] ) ) {
			return array( 'error' => __( 'The fixture file could not be read as cases, so no fixture ran.', 'breakfast-review-club' ) );
		}
		$tolerance = isset( $data['tolerance'] ) && is_numeric( $data['tolerance'] ) ? (float) $data['tolerance'] : 1e-9;
		$rows      = array();
		$counts    = array( 'passed' => 0, 'failed' => 0, 'skipped' => 0 );
		foreach ( $data['cases'] as $case ) {
			$id       = isset( $case['id'] ) ? (string) $case['id'] : '(no id)';
			$call     = isset( $case['call'] ) ? (string) $case['call'] : '';
			$purpose  = isset( $case['purpose'] ) ? (string) $case['purpose'] : '';
			$input    = isset( $case['input'] ) && is_array( $case['input'] ) ? $case['input'] : null;
			$expected = isset( $case['expected'] ) && is_array( $case['expected'] ) ? $case['expected'] : null;
			$actual   = null;
			$known    = true;
			if ( null === $input || null === $expected ) {
				$known = false;
			} else {
				try {
					if ( 'calculate_person' === $call ) {
						$actual = BRC_Scoring::calculate_person( $input );
					} elseif ( 'calculate_legacy' === $call ) {
						$actual = BRC_Scoring::calculate_legacy( $input );
					} elseif ( 'verdicts' === $call ) {
						$actual = array( 'verdicts' => array() );
						foreach ( isset( $input['scores'] ) ? (array) $input['scores'] : array() as $score ) {
							$actual['verdicts'][] = BRC_Scoring::verdict( $score );
						}
					} elseif ( 'format' === $call ) {
						$actual = array( 'formatted' => array() );
						foreach ( isset( $input['values'] ) ? (array) $input['values'] : array() as $pair ) {
							$pair                  = (array) $pair;
							$actual['formatted'][] = BRC_Scoring::format( isset( $pair[0] ) ? $pair[0] : null, isset( $pair[1] ) ? (int) $pair[1] : 1 );
						}
					} elseif ( 'visit_venue' === $call ) {
						$visit_scores = array();
						foreach ( isset( $input['visits'] ) ? (array) $input['visits'] : array() as $visit ) {
							$visit_scores[] = BRC_Scoring::visit_score( (array) $visit );
						}
						$actual = array(
							'visit_scores' => $visit_scores,
							'venue_score'  => BRC_Scoring::venue_score( $visit_scores ),
						);
					} elseif ( 'has_serious' === $call ) {
						$actual = array( 'results' => array() );
						foreach ( isset( $input['lists'] ) ? (array) $input['lists'] : array() as $list ) {
							$actual['results'][] = BRC_Scoring::has_serious( (array) $list );
						}
					} else {
						$known = false;
					}
				} catch ( Throwable $e ) {
					$rows[] = array( $id, $call, $purpose, 'failed', $e->getMessage() );
					$counts['failed']++;
					continue;
				}
			}
			if ( ! $known ) {
				$rows[] = array( $id, $call, $purpose, 'skipped', __( 'Call or case shape not recognised by this runner.', 'breakfast-review-club' ) );
				$counts['skipped']++;
				continue;
			}
			$failures = array();
			self::compare_fixture( $expected, $actual, '', $tolerance, $failures );
			$status = $failures ? 'failed' : 'passed';
			$counts[ $status ]++;
			$rows[] = array( $id, $call, $purpose, $status, implode( ' ', $failures ) );
		}
		return array( 'counts' => $counts, 'rows' => $rows, 'tolerance' => $tolerance );
	}

	/**
	 * Expected is a subset of actual: numbers within tolerance,
	 * everything else exact, lists at full length, nested objects as
	 * subsets. An empty expected array must match an empty actual one.
	 */
	private static function compare_fixture( $expected, $actual, $path, $tolerance, &$failures ) {
		$shown = '' === $path ? '(result)' : $path;
		if ( is_array( $expected ) ) {
			if ( ! is_array( $actual ) ) {
				$failures[] = $shown . ': expected an array, got ' . self::fixture_value( $actual ) . '.';
				return;
			}
			$is_list = array() === $expected || array_keys( $expected ) === range( 0, count( $expected ) - 1 );
			if ( $is_list && count( $expected ) !== count( $actual ) ) {
				$failures[] = $shown . ': expected ' . count( $expected ) . ' item(s), got ' . count( $actual ) . '.';
				return;
			}
			foreach ( $expected as $key => $value ) {
				$child = '' === $path ? (string) $key : $path . '.' . $key;
				if ( ! array_key_exists( $key, $actual ) ) {
					$failures[] = $child . ': missing from the result.';
					continue;
				}
				self::compare_fixture( $value, $actual[ $key ], $child, $tolerance, $failures );
			}
			return;
		}
		if ( is_bool( $expected ) || null === $expected || is_string( $expected ) ) {
			if ( $expected !== $actual ) {
				$failures[] = $shown . ': expected ' . self::fixture_value( $expected ) . ', got ' . self::fixture_value( $actual ) . '.';
			}
			return;
		}
		if ( is_numeric( $expected ) ) {
			if ( ! is_numeric( $actual ) || is_bool( $actual ) || abs( (float) $expected - (float) $actual ) > $tolerance ) {
				$failures[] = $shown . ': expected ' . self::fixture_value( $expected ) . ', got ' . self::fixture_value( $actual ) . '.';
			}
		}
	}

	private static function fixture_value( $value ) {
		return (string) wp_json_encode( $value );
	}

	private static function render_fixture_report( $report ) {
		if ( ! empty( $report['error'] ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $report['error'] ) . '</p></div>';
			return;
		}
		$counts = $report['counts'];
		echo '<p><strong>' . esc_html( sprintf(
			/* translators: 1: passed, 2: failed, 3: skipped. */
			__( '%1$d passed, %2$d failed, %3$d skipped.', 'breakfast-review-club' ),
			$counts['passed'],
			$counts['failed'],
			$counts['skipped']
		) ) . '</strong></p>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Case', 'breakfast-review-club' ) . '</th><th>'
			. esc_html__( 'Call', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Purpose', 'breakfast-review-club' ) . '</th><th>'
			. esc_html__( 'Result', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Detail', 'breakfast-review-club' ) . '</th></tr></thead><tbody>';
		foreach ( $report['rows'] as $row ) {
			$style = 'failed' === $row[3] ? ' style="background:#fcf0f1"' : '';
			echo '<tr' . $style . '><td><code>' . esc_html( $row[0] ) . '</code></td><td><code>' . esc_html( $row[1] ) . '</code></td><td>'
				. esc_html( $row[2] ) . '</td><td><strong>' . esc_html( ucfirst( $row[3] ) ) . '</strong></td><td>' . esc_html( $row[4] ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $style is a fixed string from code.
		}
		echo '</tbody></table>';
	}

	/** The invented calculator preset: eights, a quiet-ish room, no issues. */
	private static function calculator_defaults() {
		$config = BRC_Scoring::default_config();
		$values = array(
			'mode'                 => 'full_english',
			'minimum_dish_weight'  => (string) self::setting( 'scoring', 'minimum_dish_weight_percent', 50 ),
			'toast'                => '8',
			'butter'               => '8',
			'avocado_availability' => 'ordered',
			'drink_ordered'        => 'ordered',
			'noise_raw'            => '2',
		);
		foreach ( $config['full_english']['core_components'] as $code ) {
			$values[ 'fe_' . $code . '_state' ] = 'served';
			$values[ 'fe_' . $code . '_score' ] = '8';
		}
		foreach ( $config['full_english']['condiments']['core'] as $code ) {
			$values[ 'cond_' . $code ] = 'yes';
		}
		foreach ( $config['full_english']['condiments']['extras'] as $code ) {
			$values[ 'cond_' . $code ] = 'unknown';
		}
		foreach ( array_keys( $config['avocado_toast'] ) as $key ) {
			$values[ 'avo_' . $key ] = '8';
		}
		foreach ( array_keys( $config['other_dish'] ) as $key ) {
			$values[ 'other_' . $key ] = '8';
		}
		foreach ( array( 'drink_quality', 'drink_presentation', 'helpfulness', 'attitude', 'speed_arrival', 'speed_food', 'speed_bill', 'atmosphere', 'first_impression', 'disruption_free', 'table_basics', 'value_dish', 'value_dish_2', 'value_overall' ) as $key ) {
			$values[ $key ] = '8';
		}
		foreach ( array_keys( $config['service']['menu_ordering_parts'] ) as $key ) {
			$values[ 'menu_' . $key ] = '8';
		}
		return $values;
	}

	private static function calculator_form( $values, $issues ) {
		$config = BRC_Scoring::default_config();
		$get    = function ( $key ) use ( $values ) {
			return isset( $values[ $key ] ) ? $values[ $key ] : '';
		};
		$number = function ( $key, $label ) use ( $get ) {
			self::row(
				$label,
				'<input type="number" step="0.1" min="0" max="10" class="small-text" name="brc_calc[' . esc_attr( $key ) . ']" id="brc-calc-' . esc_attr( $key ) . '" value="' . esc_attr( $get( $key ) ) . '" />',
				'',
				'brc-calc-' . $key
			);
		};
		echo '<form method="post">';
		wp_nonce_field( 'brc_tools_scoring' );
		echo '<input type="hidden" name="brc_scoring_action" value="calculate" />';
		echo '<table class="form-table" role="presentation">';
		self::row(
			__( 'Mode', 'breakfast-review-club' ),
			self::select_html(
				'brc_calc[mode]',
				array(
					'full_english'  => __( 'Person: Full English', 'breakfast-review-club' ),
					'avocado_toast' => __( 'Person: avocado on toast', 'breakfast-review-club' ),
					'other'         => __( 'Person: other breakfast', 'breakfast-review-club' ),
					'drink_only'    => __( 'Person: drink only (no breakfast headline)', 'breakfast-review-club' ),
					'legacy'        => __( 'Legacy joint visit (Full English plus avocado, counted once)', 'breakfast-review-club' ),
				),
				$get( 'mode' ),
				'brc-calc-mode'
			),
			'',
			'brc-calc-mode'
		);
		self::row(
			__( 'Minimum dish template weight (%)', 'breakfast-review-club' ),
			'<input type="number" step="1" min="0" max="100" class="small-text" name="brc_calc[minimum_dish_weight]" id="brc-calc-minimum" value="' . esc_attr( $get( 'minimum_dish_weight' ) ) . '" />',
			__( 'Defaults to the Scoring setting. Below it, a food review gets no headline.', 'breakfast-review-club' ),
			'brc-calc-minimum'
		);
		echo '</table>';

		echo '<h3>' . esc_html__( 'Full English', 'breakfast-review-club' ) . '</h3>';
		echo '<table class="widefat striped" style="max-width:760px"><thead><tr><th>' . esc_html__( 'Component', 'breakfast-review-club' ) . '</th><th>'
			. esc_html__( 'State', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Score', 'breakfast-review-club' ) . '</th></tr></thead><tbody>';
		$states = array(
			'served'      => __( 'Served', 'breakfast-review-club' ),
			'not_offered' => __( 'Not offered', 'breakfast-review-club' ),
			'sold_out'    => __( 'Sold out', 'breakfast-review-club' ),
			'declined'    => __( 'Declined', 'breakfast-review-club' ),
			'swapped'     => __( 'Swapped', 'breakfast-review-club' ),
			'unknown'     => __( 'Unknown', 'breakfast-review-club' ),
		);
		foreach ( $config['full_english']['core_components'] as $code ) {
			echo '<tr><td>' . esc_html( ucwords( str_replace( '_', ' ', $code ) ) ) . '</td><td>'
				. self::select_html( 'brc_calc[fe_' . $code . '_state]', $states, $get( 'fe_' . $code . '_state' ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in this class.
				. '</td><td><input type="number" step="0.1" min="0" max="10" class="small-text" name="brc_calc[fe_' . esc_attr( $code ) . '_score]" value="' . esc_attr( $get( 'fe_' . $code . '_score' ) ) . '" /></td></tr>';
		}
		echo '</tbody></table>';
		echo '<table class="form-table" role="presentation">';
		$number( 'toast', __( 'Toast or bread (0 is a real score: nothing included)', 'breakfast-review-club' ) );
		$number( 'butter', __( 'Butter or spread', 'breakfast-review-club' ) );
		$condiments = '';
		foreach ( array_merge( $config['full_english']['condiments']['core'], $config['full_english']['condiments']['extras'] ) as $code ) {
			$condiments .= '<label style="display:inline-block;margin:0 14px 6px 0">' . esc_html( ucwords( str_replace( '_', ' ', $code ) ) ) . ' '
				. self::select_html(
					'brc_calc[cond_' . $code . ']',
					array( 'yes' => __( 'Yes', 'breakfast-review-club' ), 'no' => __( 'No', 'breakfast-review-club' ), 'unknown' => __( 'Unknown', 'breakfast-review-club' ) ),
					$get( 'cond_' . $code )
				) . '</label>';
		}
		self::row( __( 'Condiments without asking', 'breakfast-review-club' ), $condiments, __( 'Core four first, then extras. Unknown condiments are excluded, not counted as no.', 'breakfast-review-club' ) );
		echo '</table>';

		echo '<h3>' . esc_html__( 'Avocado on toast', 'breakfast-review-club' ) . '</h3><table class="form-table" role="presentation">';
		self::row(
			__( 'Availability', 'breakfast-review-club' ),
			self::select_html(
				'brc_calc[avocado_availability]',
				array(
					'ordered'       => __( 'Ordered', 'breakfast-review-club' ),
					'not_available' => __( 'Not available (no score, no penalty)', 'breakfast-review-club' ),
					'not_ordered'   => __( 'Not ordered', 'breakfast-review-club' ),
					'unknown'       => __( 'Unknown', 'breakfast-review-club' ),
				),
				$get( 'avocado_availability' ),
				'brc-calc-avocado-availability'
			),
			'',
			'brc-calc-avocado-availability'
		);
		foreach ( array_keys( $config['avocado_toast'] ) as $key ) {
			$number( 'avo_' . $key, ucwords( str_replace( '_', ' ', $key ) ) );
		}
		echo '</table>';

		echo '<h3>' . esc_html__( 'Other breakfast', 'breakfast-review-club' ) . '</h3><table class="form-table" role="presentation">';
		foreach ( array_keys( $config['other_dish'] ) as $key ) {
			$number( 'other_' . $key, ucwords( str_replace( '_', ' ', $key ) ) );
		}
		echo '</table>';

		echo '<h3>' . esc_html__( 'Drink, service, comfort and value', 'breakfast-review-club' ) . '</h3><table class="form-table" role="presentation">';
		self::row(
			__( 'Drink', 'breakfast-review-club' ),
			self::select_html(
				'brc_calc[drink_ordered]',
				array(
					'ordered'     => __( 'Ordered', 'breakfast-review-club' ),
					'not_ordered' => __( 'Not ordered (excluded, no penalty)', 'breakfast-review-club' ),
					'unknown'     => __( 'Unknown', 'breakfast-review-club' ),
				),
				$get( 'drink_ordered' ),
				'brc-calc-drink-ordered'
			),
			'',
			'brc-calc-drink-ordered'
		);
		$number( 'drink_quality', __( 'Drink quality', 'breakfast-review-club' ) );
		$number( 'drink_presentation', __( 'Drink presentation', 'breakfast-review-club' ) );
		$number( 'helpfulness', __( 'Staff helpfulness', 'breakfast-review-club' ) );
		$number( 'attitude', __( 'Staff attitude', 'breakfast-review-club' ) );
		$number( 'speed_arrival', __( 'Speed: arrival or seating', 'breakfast-review-club' ) );
		$number( 'speed_food', __( 'Speed: food', 'breakfast-review-club' ) );
		$number( 'speed_bill', __( 'Speed: bill (blank where it does not apply)', 'breakfast-review-club' ) );
		foreach ( array_keys( $config['service']['menu_ordering_parts'] ) as $key ) {
			$number( 'menu_' . $key, sprintf( __( 'Menu and ordering: %s', 'breakfast-review-club' ), str_replace( '_', ' ', $key ) ) );
		}
		$number( 'atmosphere', __( 'Atmosphere', 'breakfast-review-club' ) );
		self::row(
			__( 'Noise at the time of the visit', 'breakfast-review-club' ),
			self::select_html(
				'brc_calc[noise_raw]',
				array(
					''  => __( 'Not recorded', 'breakfast-review-club' ),
					'1' => __( '1 - quiet', 'breakfast-review-club' ),
					'2' => '2',
					'3' => __( '3 - moderate', 'breakfast-review-club' ),
					'4' => '4',
					'5' => __( '5 - very noisy', 'breakfast-review-club' ),
				),
				$get( 'noise_raw' ),
				'brc-calc-noise'
			),
			__( 'Raw noise stays a dated fact as well as feeding comfort.', 'breakfast-review-club' ),
			'brc-calc-noise'
		);
		$number( 'first_impression', __( 'First impression', 'breakfast-review-club' ) );
		$number( 'disruption_free', __( 'Disruption-free visit', 'breakfast-review-club' ) );
		$number( 'table_basics', __( 'Table basics', 'breakfast-review-club' ) );
		$number( 'value_dish', __( 'Dish value (drink value for drink only)', 'breakfast-review-club' ) );
		$number( 'value_dish_2', __( 'Second dish value (legacy only)', 'breakfast-review-club' ) );
		$number( 'value_overall', __( 'Overall visit value', 'breakfast-review-club' ) );
		echo '</table>';

		echo '<h3>' . esc_html__( 'Issue codes', 'breakfast-review-club' ) . '</h3>';
		foreach ( BRC_Scoring::issue_codes() as $group => $codes ) {
			echo '<p><strong>' . esc_html( ucfirst( $group ) ) . '</strong><br />';
			foreach ( $codes as $code => $definition ) {
				echo '<label style="display:inline-block;margin:0 14px 6px 0"><input type="checkbox" name="brc_issues_' . esc_attr( $group ) . '[]" value="' . esc_attr( $code ) . '" '
					. checked( in_array( $code, $issues[ $group ], true ), true, false ) . ' /> ' . esc_html( $definition['label'] )
					. ( $definition['serious'] ? ' <strong>(' . esc_html__( 'serious', 'breakfast-review-club' ) . ')</strong>' : '' ) . '</label>';
			}
			echo '</p>';
		}
		submit_button( __( 'Calculate preview', 'breakfast-review-club' ) );
		echo '</form>';
	}

	/** Build a BRC_Scoring input from the calculator and run it. Blank stays null. */
	private static function calculate_preview( $values, $issues ) {
		$config = BRC_Scoring::default_config();
		$num    = function ( $key ) use ( $values ) {
			return isset( $values[ $key ] ) && '' !== trim( (string) $values[ $key ] ) && is_numeric( $values[ $key ] )
				? (float) $values[ $key ] : null;
		};
		$pick = function ( $key, $allowed, $default ) use ( $values ) {
			return isset( $values[ $key ] ) && in_array( $values[ $key ], $allowed, true ) ? $values[ $key ] : $default;
		};

		$components = array();
		foreach ( $config['full_english']['core_components'] as $code ) {
			$components[ $code ] = array(
				'state' => $pick( 'fe_' . $code . '_state', array( 'served', 'not_offered', 'sold_out', 'declined', 'swapped', 'unknown' ), 'unknown' ),
				'score' => $num( 'fe_' . $code . '_score' ),
			);
		}
		$condiments = array();
		foreach ( array_merge( $config['full_english']['condiments']['core'], $config['full_english']['condiments']['extras'] ) as $code ) {
			$condiments[ $code ] = $pick( 'cond_' . $code, array( 'yes', 'no', 'unknown' ), 'unknown' );
		}
		$full_english = array(
			'components'  => $components,
			'toast_table' => array(
				'toast'      => $num( 'toast' ),
				'butter'     => $num( 'butter' ),
				'condiments' => $condiments,
			),
		);
		$avocado = array( 'availability' => $pick( 'avocado_availability', array( 'ordered', 'not_available', 'not_ordered', 'unknown' ), 'unknown' ) );
		foreach ( array_keys( $config['avocado_toast'] ) as $key ) {
			$avocado[ $key ] = $num( 'avo_' . $key );
		}
		$other = array();
		foreach ( array_keys( $config['other_dish'] ) as $key ) {
			$other[ $key ] = $num( 'other_' . $key );
		}
		$menu = array();
		foreach ( array_keys( $config['service']['menu_ordering_parts'] ) as $key ) {
			$menu[ $key ] = $num( 'menu_' . $key );
		}
		$drink_ordered = $pick( 'drink_ordered', array( 'ordered', 'not_ordered', 'unknown' ), 'unknown' );
		$shared        = array(
			'drink'   => array(
				'ordered'      => 'not_ordered' === $drink_ordered ? false : ( 'ordered' === $drink_ordered ? true : null ),
				'quality'      => $num( 'drink_quality' ),
				'presentation' => $num( 'drink_presentation' ),
			),
			'service' => array(
				'helpfulness' => $num( 'helpfulness' ),
				'attitude'    => $num( 'attitude' ),
				// A blank stage is omitted: a stage that does not
				// apply to the service type is excluded entirely.
				'speed'       => array_filter(
					array(
						'arrival' => $num( 'speed_arrival' ),
						'food'    => $num( 'speed_food' ),
						'bill'    => $num( 'speed_bill' ),
					),
					function ( $value ) {
						return null !== $value;
					}
				),
				'menu'        => $menu,
			),
			'comfort' => array(
				'atmosphere'       => $num( 'atmosphere' ),
				'noise_raw'        => isset( $values['noise_raw'] ) && in_array( (string) $values['noise_raw'], array( '1', '2', '3', '4', '5' ), true ) ? (int) $values['noise_raw'] : null,
				'first_impression' => $num( 'first_impression' ),
				'disruption_free'  => $num( 'disruption_free' ),
				'table_basics'     => $num( 'table_basics' ),
			),
			'issues'  => $issues,
		);
		if ( null !== $num( 'minimum_dish_weight' ) ) {
			$shared['minimum_dish_weight_percent'] = $num( 'minimum_dish_weight' );
		}
		$mode = $pick( 'mode', array( 'full_english', 'avocado_toast', 'other', 'drink_only', 'legacy' ), 'full_english' );
		if ( 'legacy' === $mode ) {
			$dish_values = array_values( array_filter(
				array( $num( 'value_dish' ), $num( 'value_dish_2' ) ),
				function ( $value ) {
					return null !== $value;
				}
			) );
			return BRC_Scoring::calculate_legacy( $shared + array(
				'dishes' => array(
					array( 'dish_type' => 'full_english', 'dish' => $full_english ),
					array( 'dish_type' => 'avocado_toast', 'dish' => $avocado ),
				),
				'value'  => array( 'dishes' => $dish_values, 'overall' => $num( 'value_overall' ) ),
			) );
		}
		$dishes = array( 'full_english' => $full_english, 'avocado_toast' => $avocado, 'other' => $other );
		return BRC_Scoring::calculate_person( $shared + array(
			'review_type' => 'drink_only' === $mode ? 'drink_only' : 'food',
			'dish_type'   => 'drink_only' === $mode ? '' : $mode,
			'dish'        => isset( $dishes[ $mode ] ) ? $dishes[ $mode ] : array(),
			'value'       => array( 'dish' => $num( 'value_dish' ), 'overall' => $num( 'value_overall' ) ),
		) );
	}

	private static function render_calculation( $result ) {
		echo '<h2>' . esc_html__( 'Preview result (not saved)', 'breakfast-review-club' ) . '</h2>';
		echo '<table class="widefat striped" style="max-width:760px"><tbody>';
		$rows = array(
			__( 'Headline', 'breakfast-review-club' )        => self::score_text( $result['headline'], 4 ),
			__( 'Verdict', 'breakfast-review-club' )         => $result['verdict'] ? $result['verdict'] : '—',
			__( 'Breakfast', 'breakfast-review-club' )       => self::score_text( $result['breakfast'], 4 ),
			__( 'Dish (mean for legacy)', 'breakfast-review-club' ) => self::score_text( $result['dish'], 4 ),
			__( 'Drink', 'breakfast-review-club' )           => self::score_text( $result['drink'], 4 ),
			__( 'Service', 'breakfast-review-club' )         => self::score_text( $result['service'], 4 ),
			__( 'Venue comfort', 'breakfast-review-club' )   => self::score_text( $result['comfort'], 4 ),
			__( 'Value', 'breakfast-review-club' )           => self::score_text( $result['value'], 4 ),
			__( 'Penalties (food / service, capped)', 'breakfast-review-club' ) => self::score_text( $result['penalties']['food'] ) . ' / ' . self::score_text( $result['penalties']['service'] ),
			__( 'Serious issue code', 'breakfast-review-club' ) => $result['serious'] ? __( 'Yes: a moderator must see it before publication', 'breakfast-review-club' ) : __( 'No', 'breakfast-review-club' ),
			__( 'Completeness', 'breakfast-review-club' )    => BRC_Scoring::format( $result['completeness'] * 100, 1 ) . '%',
			__( 'Dish completeness', 'breakfast-review-club' ) => null === $result['dish_completeness'] ? '—' : BRC_Scoring::format( $result['dish_completeness'] * 100, 1 ) . '%',
			__( 'Warnings', 'breakfast-review-club' )        => $result['warnings'] ? implode( ', ', $result['warnings'] ) : __( 'None', 'breakfast-review-club' ),
		);
		foreach ( $result['dishes'] as $dish ) {
			$rows[ sprintf( __( 'Dish: %s', 'breakfast-review-club' ), self::label_for( $dish['dish_type'] ) ) ]
				= self::score_text( $dish['score'], 4 ) . ' (' . BRC_Scoring::format( $dish['completeness'] * 100, 1 ) . '%)';
		}
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
		self::json_block( $result['breakdown'] );
	}

	// --- Venues (0.3.0, merge and stale flags 0.10.0) ------------------

	public static function venues_page() {
		self::require_cap( 'brc_manage' );
		$venue_id = absint( self::query( 'brc_venue_id' ) );
		if ( $venue_id || ! empty( self::query( 'brc_new' ) ) ) {
			self::venue_form_page( $venue_id );
			return;
		}
		$status = sanitize_key( self::query( 'brc_status', 'all' ) );
		$status = in_array( $status, array_merge( array( 'all' ), BRC_Data::VENUE_STATUSES ), true ) ? $status : 'all';
		$search = sanitize_text_field( self::query( 'brc_search' ) );
		$venues = BRC_Data::venues( $status, array( 'search' => $search ) );

		self::heading( __( 'Venues', 'breakfast-review-club' ) );
		echo '<p><a class="button button-primary" href="' . esc_url( self::url( 'venues', array( 'brc_new' => 1 ) ) ) . '">'
			. esc_html__( 'Add a venue', 'breakfast-review-club' ) . '</a></p>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGES['venues'] ) . '" />';
		echo self::select_html( 'brc_status', self::status_options( BRC_Data::VENUE_STATUSES, true ), $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in this class.
		echo ' <input type="search" name="brc_search" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Name, town or postcode', 'breakfast-review-club' ) . '" /> ';
		submit_button( __( 'Filter', 'breakfast-review-club' ), 'secondary', 'submit', false );
		echo '</form>';

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Venue', 'breakfast-review-club' ), __( 'Town', 'breakfast-review-club' ), __( 'Postcode', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ), __( 'Pin', 'breakfast-review-club' ), __( 'Published evidence', 'breakfast-review-club' ), __( 'Checks', 'breakfast-review-club' ) ) as $column ) {
			echo '<th>' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if ( ! $venues ) {
			echo '<tr><td colspan="7">' . esc_html__( 'No venues match.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $venues as $venue ) {
			$pin = ( null !== $venue['latitude'] && null !== $venue['longitude'] )
				? $venue['latitude'] . ', ' . $venue['longitude'] . ( $venue['pin_confirmed'] ? ' (' . __( 'confirmed', 'breakfast-review-club' ) . ')' : ' (' . __( 'not confirmed', 'breakfast-review-club' ) . ')' )
				: __( 'No pin', 'breakfast-review-club' );
			if ( 'duplicate' === $venue['status'] ) {
				$evidence = $venue['duplicate_of_id']
					? sprintf( __( 'Redirects to %s', 'breakfast-review-club' ), self::venue_name( $venue['duplicate_of_id'] ) )
					: __( 'Duplicate with no surviving venue set', 'breakfast-review-club' );
			} else {
				$summary  = BRC_Data::venue_summary( (int) $venue['id'] );
				$evidence = $summary['has_evidence']
					? sprintf(
						/* translators: 1: visits, 2: reviews, 3: last visit date. */
						__( '%1$d visit(s), %2$d review(s), last %3$s', 'breakfast-review-club' ),
						$summary['visits'],
						$summary['reviews'],
						$summary['last_visit'] ? $summary['last_visit'] : '—'
					) . ( $summary['stale'] ? ' — ' . __( 'stale evidence, needs a revisit', 'breakfast-review-club' ) : '' )
					: __( 'None yet', 'breakfast-review-club' );
			}
			echo '<tr><td><strong><a href="' . esc_url( self::url( 'venues', array( 'brc_venue_id' => (int) $venue['id'] ) ) ) . '">'
				. esc_html( $venue['name'] ) . '</a></strong><br /><code>' . esc_html( $venue['slug'] ) . '</code></td><td>'
				. esc_html( $venue['town'] ) . '</td><td>' . esc_html( $venue['postcode'] ) . '</td><td>'
				. esc_html( self::label_for( $venue['status'] ) ) . '</td><td>' . esc_html( $pin ) . '</td><td>'
				. esc_html( $evidence ) . '</td><td>'
				. esc_html( ( $venue['editorial_checked'] ? __( 'Editorial yes', 'breakfast-review-club' ) : __( 'Editorial no', 'breakfast-review-club' ) )
					. '; ' . ( $venue['photos_checked'] ? __( 'photos yes', 'breakfast-review-club' ) : __( 'photos no', 'breakfast-review-club' ) ) )
				. '</td></tr>';
		}
		echo '</tbody></table>';
		self::merge_form();
		echo '</div>';
	}

	/** Merge tool. Deliberately a separate, confirmed act, never automatic. */
	private static function merge_form() {
		$options = array( '0' => __( 'Choose a venue', 'breakfast-review-club' ) );
		foreach ( BRC_Data::venues( 'all' ) as $venue ) {
			if ( 'duplicate' !== $venue['status'] ) {
				$options[ (string) $venue['id'] ] = $venue['name'] . ( $venue['town'] ? ' (' . $venue['town'] . ')' : '' ) . ' — ' . self::label_for( $venue['status'] );
			}
		}
		echo '<h2>' . esc_html__( 'Merge a duplicate venue', 'breakfast-review-club' ) . '</h2>';
		echo '<p>' . esc_html__( 'Visits, reviews, dishes, drinks, practical observations, photos, corrections, social drafts and venue tags move to the surviving venue. Nothing is deleted: the duplicate row and its slug stay, marked duplicate, so old links resolve to the survivor. A venue narrative or venue-level score row stays with the duplicate rather than overwriting the survivor. Check both venues first; there is no automatic unmerge.', 'breakfast-review-club' ) . '</p>';
		self::open_form( 'venue_merge' );
		echo '<table class="form-table" role="presentation">';
		self::row( __( 'Duplicate venue (moves away)', 'breakfast-review-club' ), self::select_html( 'brc_source_id', $options, '0', 'brc-source-id' ), '', 'brc-source-id' );
		self::row( __( 'Surviving venue', 'breakfast-review-club' ), self::select_html( 'brc_target_id', $options, '0', 'brc-target-id' ), '', 'brc-target-id' );
		self::row(
			__( 'Confirm', 'breakfast-review-club' ),
			'<label><input type="checkbox" name="brc_confirm_merge" value="1" required /> '
				. esc_html__( 'These are the same venue and I have checked which one survives.', 'breakfast-review-club' ) . '</label>'
		);
		echo '</table>';
		submit_button( __( 'Merge venues', 'breakfast-review-club' ), 'secondary' );
		echo '</form>';
	}

	private static function venue_defaults() {
		return array(
			'id' => 0, 'name' => '', 'slug' => '', 'status' => 'draft', 'venue_type' => '',
			'address_1' => '', 'address_2' => '', 'town' => '', 'county' => '', 'postcode' => '',
			'country' => '', 'latitude' => '', 'longitude' => '', 'pin_confirmed' => 0,
			'website' => '', 'phone' => '', 'duplicate_of_id' => 0, 'closed_on' => '',
			'admin_notes' => '', 'editorial_checked' => 0, 'photos_checked' => 0,
		);
	}

	private static function venue_form_page( $venue_id ) {
		$venue = $venue_id ? BRC_Data::get_venue( $venue_id, false ) : null;
		if ( $venue_id && ! $venue ) {
			self::heading( __( 'Venues', 'breakfast-review-club' ) );
			echo '<p>' . esc_html__( 'Venue not found.', 'breakfast-review-club' ) . '</p></div>';
			return;
		}
		$values     = self::venue_defaults();
		$candidates = array();
		if ( $venue ) {
			foreach ( array_keys( $values ) as $key ) {
				$values[ $key ] = isset( $venue[ $key ] ) && null !== $venue[ $key ] ? $venue[ $key ] : $values[ $key ];
			}
		}
		// Input bounced back by a validation error or the duplicate
		// warning, so nobody retypes a venue to confirm it.
		$pending = get_transient( 'brc_venue_pending_' . get_current_user_id() );
		if ( is_array( $pending ) && isset( $pending['data'] ) && (int) $pending['data']['id'] === (int) $venue_id ) {
			$values     = array_merge( $values, $pending['data'] );
			$candidates = isset( $pending['candidates'] ) ? $pending['candidates'] : array();
		}
		if ( ! $candidates && '' !== $values['name'] ) {
			foreach ( BRC_Data::duplicate_candidates( $values['name'], $values['postcode'], $venue_id ) as $candidate ) {
				$candidates[] = array(
					'id'         => (int) $candidate['id'],
					'reason'     => $candidate['duplicate_reason'],
					'similarity' => $candidate['similarity'],
				);
			}
		}

		self::heading( $venue ? __( 'Edit venue', 'breakfast-review-club' ) : __( 'Add a venue', 'breakfast-review-club' ) );
		echo '<p><a href="' . esc_url( self::url( 'venues' ) ) . '">' . esc_html__( 'Back to venues', 'breakfast-review-club' ) . '</a></p>';
		if ( $candidates ) {
			echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Possible duplicates. Check these before saving; saving needs the confirmation box below.', 'breakfast-review-club' ) . '</strong></p><ul>';
			foreach ( $candidates as $candidate ) {
				$other = BRC_Data::get_venue( absint( $candidate['id'] ), false );
				if ( ! $other ) {
					continue;
				}
				echo '<li><a href="' . esc_url( self::url( 'venues', array( 'brc_venue_id' => (int) $other['id'] ) ) ) . '">'
					. esc_html( $other['name'] ) . '</a> — ' . esc_html( trim( $other['town'] . ' ' . $other['postcode'] ) )
					. ' (' . esc_html( 'postcode' === $candidate['reason'] ? __( 'same postcode', 'breakfast-review-club' ) : __( 'similar name', 'breakfast-review-club' ) )
					. ', ' . esc_html( (string) $candidate['similarity'] ) . '%)</li>';
			}
			echo '</ul></div>';
		}

		self::open_form( 'venue_save' );
		self::hidden( 'brc_venue_id', $venue_id );
		echo '<table class="form-table" role="presentation">';
		self::row( __( 'Name', 'breakfast-review-club' ), self::text_input( 'name', $values['name'] ), '', 'brc-name' );
		self::row(
			__( 'Slug', 'breakfast-review-club' ),
			self::text_input( 'slug', $values['slug'] ),
			__( 'Blank generates one for a new venue and keeps the current one when editing. Renaming never changes it by itself; change it here only on purpose, because old links use it.', 'breakfast-review-club' ),
			'brc-slug'
		);
		self::row( __( 'Status', 'breakfast-review-club' ), self::select_html( 'status', self::status_options( BRC_Data::VENUE_STATUSES ), $values['status'], 'brc-status' ), __( 'Closed venues keep their history and leave current rankings. Duplicate needs a surviving venue below; use the merge tool on the venues list to move records.', 'breakfast-review-club' ), 'brc-status' );
		self::row( __( 'Venue type', 'breakfast-review-club' ), self::text_input( 'venue_type', $values['venue_type'] ), '', 'brc-venue_type' );
		self::row( __( 'Address line 1', 'breakfast-review-club' ), self::text_input( 'address_1', $values['address_1'] ), '', 'brc-address_1' );
		self::row( __( 'Address line 2', 'breakfast-review-club' ), self::text_input( 'address_2', $values['address_2'] ), '', 'brc-address_2' );
		self::row( __( 'Town', 'breakfast-review-club' ), self::text_input( 'town', $values['town'] ), '', 'brc-town' );
		self::row( __( 'County', 'breakfast-review-club' ), self::text_input( 'county', $values['county'] ), '', 'brc-county' );
		self::row( __( 'Postcode', 'breakfast-review-club' ), self::text_input( 'postcode', $values['postcode'] ), '', 'brc-postcode' );
		self::row( __( 'Country', 'breakfast-review-club' ), self::text_input( 'country', $values['country'] ), '', 'brc-country' );
		self::row( __( 'Website', 'breakfast-review-club' ), self::text_input( 'website', $values['website'], 'url' ), '', 'brc-website' );
		self::row( __( 'Phone', 'breakfast-review-club' ), self::text_input( 'phone', $values['phone'], 'tel' ), '', 'brc-phone' );
		self::row(
			__( 'Latitude', 'breakfast-review-club' ),
			'<input type="text" inputmode="decimal" class="regular-text" name="latitude" id="brc-latitude" value="' . esc_attr( (string) $values['latitude'] ) . '" />',
			__( 'Manual coordinates only. No pin is ever guessed from a postcode, complete or not.', 'breakfast-review-club' ),
			'brc-latitude'
		);
		self::row(
			__( 'Longitude', 'breakfast-review-club' ),
			'<input type="text" inputmode="decimal" class="regular-text" name="longitude" id="brc-longitude" value="' . esc_attr( (string) $values['longitude'] ) . '" />',
			__( 'Leave both blank for no pin.', 'breakfast-review-club' ),
			'brc-longitude'
		);
		self::row(
			__( 'Pin confirmed', 'breakfast-review-club' ),
			'<label><input type="checkbox" name="pin_confirmed" value="1" ' . checked( 1, (int) $values['pin_confirmed'], false ) . ' /> '
				. esc_html__( 'A person has checked this pin is the venue. Unconfirmed venues get no map pin.', 'breakfast-review-club' ) . '</label>'
		);
		self::row( __( 'Closed on', 'breakfast-review-club' ), self::text_input( 'closed_on', $values['closed_on'], 'date' ), '', 'brc-closed_on' );
		$targets = array( '0' => __( 'None', 'breakfast-review-club' ) );
		foreach ( BRC_Data::venues( 'all' ) as $other ) {
			if ( (int) $other['id'] !== (int) $venue_id && 'duplicate' !== $other['status'] ) {
				$targets[ (string) $other['id'] ] = $other['name'] . ( $other['town'] ? ' (' . $other['town'] . ')' : '' );
			}
		}
		self::row( __( 'Duplicate of', 'breakfast-review-club' ), self::select_html( 'duplicate_of_id', $targets, (string) (int) $values['duplicate_of_id'], 'brc-duplicate-of' ), __( 'Only used while the status is duplicate.', 'breakfast-review-club' ), 'brc-duplicate-of' );
		self::row(
			__( 'Publication checks', 'breakfast-review-club' ),
			'<label><input type="checkbox" name="editorial_checked" value="1" ' . checked( 1, (int) $values['editorial_checked'], false ) . ' /> '
				. esc_html__( 'Editorial check done', 'breakfast-review-club' ) . '</label><br />'
				. '<label><input type="checkbox" name="photos_checked" value="1" ' . checked( 1, (int) $values['photos_checked'], false ) . ' /> '
				. esc_html__( 'Photos checked', 'breakfast-review-club' ) . '</label>'
		);
		self::row(
			__( 'Admin notes', 'breakfast-review-club' ),
			'<textarea class="large-text" rows="4" name="admin_notes" id="brc-admin-notes">' . esc_textarea( (string) $values['admin_notes'] ) . '</textarea>',
			__( 'Never shown publicly.', 'breakfast-review-club' ),
			'brc-admin-notes'
		);
		if ( $candidates ) {
			self::row(
				__( 'Duplicate warning', 'breakfast-review-club' ),
				'<label><input type="checkbox" name="brc_confirm_duplicates" value="1" required /> '
					. esc_html__( 'I have checked the possible duplicates above and this venue should be saved as its own record.', 'breakfast-review-club' ) . '</label>'
			);
		}
		echo '</table>';
		submit_button( $venue ? __( 'Save venue', 'breakfast-review-club' ) : __( 'Add venue', 'breakfast-review-club' ) );
		echo '</form>';

		if ( $venue ) {
			self::facts_history_section( $venue_id );
		}
		echo '</div>';
	}

	/** Every practical observation for a venue, newest first, all moderation states. */
	private static function facts_history_section( $venue_id ) {
		$definitions = BRC_Data::fact_definitions();
		$rows        = BRC_Data::facts_history( $venue_id, '', false );
		echo '<h2>' . esc_html__( 'Practical facts history', 'breakfast-review-club' ) . '</h2>';
		echo '<p>' . esc_html__( 'Dated observations, not certifications. Later evidence supersedes the display but history is kept, and unknown or did-not-check never replaces a real observation. Pending rows are moderated on the Moderation screen.', 'breakfast-review-club' ) . '</p>';
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No practical observations recorded yet.', 'breakfast-review-club' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Observed', 'breakfast-review-club' ), __( 'Fact', 'breakfast-review-club' ), __( 'Value', 'breakfast-review-club' ), __( 'Detail and note', 'breakfast-review-club' ), __( 'Basis', 'breakfast-review-club' ), __( 'Observer', 'breakfast-review-club' ), __( 'Visit / review', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ) ) as $column ) {
			echo '<th>' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( array_slice( $rows, 0, 200 ) as $row ) {
			$definition = isset( $definitions[ $row['fact_code'] ] ) ? $definitions[ $row['fact_code'] ] : null;
			$value      = $definition && isset( $definition['values'][ $row['fact_value'] ] ) ? $definition['values'][ $row['fact_value'] ] : $row['fact_value'];
			echo '<tr><td>' . esc_html( trim( (string) $row['observed_on'] . ' ' . (string) $row['observed_time'] ) ) . '</td><td>'
				. esc_html( $definition ? $definition['label'] : $row['fact_code'] ) . '</td><td>' . esc_html( $value )
				. ( $row['superseded_by_id'] ? '<br />' . esc_html__( 'Superseded', 'breakfast-review-club' ) : '' ) . '</td><td>'
				. esc_html( trim( $row['value_detail'] . ' ' . (string) $row['note'] ) ) . '</td><td>'
				. esc_html( ucwords( str_replace( '_', ' ', $row['observation_basis'] ) ) ) . '</td><td>'
				. esc_html( $row['observer_user_id'] ? BRC_Data::display_name( (int) $row['observer_user_id'] ) : '—' ) . '</td><td>'
				. esc_html( ( $row['visit_id'] ? '#' . $row['visit_id'] : '—' ) . ' / ' . ( $row['person_review_id'] ? '#' . $row['person_review_id'] : '—' ) ) . '</td><td>'
				. esc_html( self::label_for( $row['status'] ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( count( $rows ) > 200 ) {
			echo '<p>' . esc_html__( 'Showing the newest 200 observations.', 'breakfast-review-club' ) . '</p>';
		}
	}

	private static function valid_date( $date ) {
		return is_string( $date ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m )
			&& checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ? $date : '';
	}

	private static function post_venue_save() {
		global $wpdb;
		$id   = absint( self::input( 'brc_venue_id' ) );
		$data = self::venue_defaults();
		$data['id'] = $id;
		foreach ( array( 'name', 'venue_type', 'address_1', 'address_2', 'town', 'county', 'postcode', 'country', 'phone', 'latitude', 'longitude', 'closed_on' ) as $key ) {
			$data[ $key ] = sanitize_text_field( self::input( $key ) );
		}
		$data['slug']              = sanitize_title( self::input( 'slug' ) );
		$data['website']           = esc_url_raw( self::input( 'website' ) );
		$data['admin_notes']       = sanitize_textarea_field( self::input( 'admin_notes' ) );
		$status                    = sanitize_key( self::input( 'status' ) );
		$data['status']            = in_array( $status, BRC_Data::VENUE_STATUSES, true ) ? $status : 'draft';
		$data['pin_confirmed']     = empty( self::input( 'pin_confirmed' ) ) ? 0 : 1;
		$data['editorial_checked'] = empty( self::input( 'editorial_checked' ) ) ? 0 : 1;
		$data['photos_checked']    = empty( self::input( 'photos_checked' ) ) ? 0 : 1;
		$data['duplicate_of_id']   = absint( self::input( 'duplicate_of_id' ) );

		$back  = self::url( 'venues', $id ? array( 'brc_venue_id' => $id ) : array( 'brc_new' => 1 ) );
		$bounce = function ( $message, $candidates = array() ) use ( $data, $back ) {
			set_transient(
				'brc_venue_pending_' . get_current_user_id(),
				array( 'data' => $data, 'candidates' => $candidates ),
				10 * MINUTE_IN_SECONDS
			);
			self::finish( $back, $message, 'error' );
		};

		if ( '' === $data['name'] ) {
			$bounce( __( 'A venue needs a name.', 'breakfast-review-club' ) );
		}
		$has_lat = '' !== $data['latitude'];
		$has_lng = '' !== $data['longitude'];
		if ( $has_lat !== $has_lng ) {
			$bounce( __( 'Give both latitude and longitude, or neither. A half pin is no pin.', 'breakfast-review-club' ) );
		}
		if ( $has_lat && ( ! is_numeric( $data['latitude'] ) || ! is_numeric( $data['longitude'] )
			|| abs( (float) $data['latitude'] ) > 90 || abs( (float) $data['longitude'] ) > 180 ) ) {
			$bounce( __( 'Those coordinates are not a valid latitude and longitude.', 'breakfast-review-club' ) );
		}
		if ( $data['pin_confirmed'] && ! $has_lat ) {
			$bounce( __( 'A pin cannot be confirmed without coordinates.', 'breakfast-review-club' ) );
		}
		if ( '' !== $data['closed_on'] && '' === self::valid_date( $data['closed_on'] ) ) {
			$bounce( __( 'The closed date is not a valid date.', 'breakfast-review-club' ) );
		}
		if ( 'duplicate' === $data['status'] ) {
			$target = $data['duplicate_of_id'] ? BRC_Data::get_venue( $data['duplicate_of_id'], false ) : null;
			if ( ! $target || (int) $target['id'] === $id || 'duplicate' === $target['status'] ) {
				$bounce( __( 'A duplicate venue needs a surviving venue that is not itself a duplicate. To move its records, use the merge tool.', 'breakfast-review-club' ) );
			}
		} else {
			$data['duplicate_of_id'] = 0;
		}

		// The warning is checked here as well as shown on the form, so
		// a new name or postcode cannot slip past a stale page.
		$candidates = BRC_Data::duplicate_candidates( $data['name'], $data['postcode'], $id );
		if ( $candidates && empty( self::input( 'brc_confirm_duplicates' ) ) ) {
			$summaries = array();
			foreach ( $candidates as $candidate ) {
				$summaries[] = array(
					'id'         => (int) $candidate['id'],
					'reason'     => $candidate['duplicate_reason'],
					'similarity' => $candidate['similarity'],
				);
			}
			$bounce( __( 'Possible duplicates found. Nothing was saved: check them, then tick the confirmation box if this is its own venue.', 'breakfast-review-club' ), $summaries );
		}

		$flags = array( $data['editorial_checked'], $data['photos_checked'] );
		unset( $data['editorial_checked'], $data['photos_checked'] );
		if ( '' === $data['slug'] ) {
			unset( $data['slug'] );
		}
		$saved = BRC_Data::save_venue( $data, get_current_user_id() );
		if ( is_wp_error( $saved ) ) {
			$bounce( $saved->get_error_message() );
		}
		// Publication-gate flags: real columns save_venue() does not accept.
		$table = BRC_Data::table( 'venues' );
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET editorial_checked = %d, photos_checked = %d WHERE id = %d", $flags[0], $flags[1], $saved ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code, values prepared.
		delete_transient( 'brc_venue_pending_' . get_current_user_id() );
		self::finish( self::url( 'venues', array( 'brc_venue_id' => $saved ) ), __( 'Venue saved.', 'breakfast-review-club' ) );
	}

	/**
	 * Merge one venue into another without losing a record. BRC_Data
	 * has no merge method, so this is the one place admin writes
	 * across tables: whitelisted table names, prepared values, a
	 * transaction where the engine supports one, counts in the audit
	 * row, and the duplicate row kept so BRC_Data::get_venue()
	 * resolves its slug to the survivor.
	 */
	private static function post_venue_merge() {
		global $wpdb;
		$source_id = absint( self::input( 'brc_source_id' ) );
		$target_id = absint( self::input( 'brc_target_id' ) );
		$back      = self::url( 'venues' );
		if ( empty( self::input( 'brc_confirm_merge' ) ) ) {
			self::finish( $back, __( 'Tick the confirmation box to merge venues.', 'breakfast-review-club' ), 'error' );
		}
		$source = $source_id ? BRC_Data::get_venue( $source_id, false ) : null;
		$target = $target_id ? BRC_Data::get_venue( $target_id, false ) : null;
		if ( ! $source || ! $target || $source_id === $target_id ) {
			self::finish( $back, __( 'Choose two different venues to merge.', 'breakfast-review-club' ), 'error' );
		}
		if ( 'duplicate' === $source['status'] ) {
			self::finish( $back, __( 'That venue is already a duplicate. Its records were moved when it was merged; edit it if the surviving venue is wrong.', 'breakfast-review-club' ), 'error' );
		}
		if ( 'duplicate' === $target['status'] ) {
			self::finish( $back, __( 'The surviving venue cannot itself be a duplicate.', 'breakfast-review-club' ), 'error' );
		}

		$counts = array();
		$ok     = true;
		$wpdb->query( 'START TRANSACTION' );
		foreach ( array( 'visits', 'person_reviews', 'dish_observations', 'drink_observations', 'practical_observations', 'photos', 'corrections', 'social_drafts' ) as $name ) {
			if ( ! self::table_exists( $name ) ) {
				continue;
			}
			$table           = BRC_Data::table( $name );
			$moved           = $wpdb->query( $wpdb->prepare( "UPDATE $table SET venue_id = %d WHERE venue_id = %d", $target_id, $source_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from a code whitelist, values prepared.
			$counts[ $name ] = false === $moved ? 0 : (int) $moved;
			$ok              = $ok && false !== $moved;
		}
		// Venue tags: drop links the survivor already has (the unique
		// key would refuse them), then move the rest.
		$links = BRC_Data::table( 'tag_links' );
		$ok    = $ok && false !== $wpdb->query( $wpdb->prepare( "DELETE s FROM $links s INNER JOIN $links t ON t.tag_id = s.tag_id AND t.entity_type = 'venue' AND t.entity_id = %d WHERE s.entity_type = 'venue' AND s.entity_id = %d", $target_id, $source_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code, values prepared.
		$moved              = $wpdb->query( $wpdb->prepare( "UPDATE $links SET entity_id = %d WHERE entity_type = 'venue' AND entity_id = %d", $target_id, $source_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code, values prepared.
		$counts['tag_links'] = false === $moved ? 0 : (int) $moved;
		$ok                  = $ok && false !== $moved;
		// Anything already redirecting to the duplicate now points
		// straight at the survivor, so chains never grow.
		$venues = BRC_Data::table( 'venues' );
		$ok     = $ok && false !== $wpdb->query( $wpdb->prepare( "UPDATE $venues SET duplicate_of_id = %d, updated_at = %s WHERE duplicate_of_id = %d", $target_id, BRC_Data::now(), $source_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code, values prepared.
		$ok     = $ok && false !== $wpdb->query( $wpdb->prepare( "UPDATE $venues SET status = 'duplicate', duplicate_of_id = %d, updated_at = %s WHERE id = %d", $target_id, BRC_Data::now(), $source_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code, values prepared.
		$wpdb->query( $ok ? 'COMMIT' : 'ROLLBACK' );
		if ( ! $ok ) {
			self::finish( $back, __( 'The merge failed part way and was rolled back where the database engine allows it. Check both venues before trying again.', 'breakfast-review-club' ), 'error' );
		}
		BRC_DB::audit( 'venue_merged', 'venue', $source_id, array( 'target_venue_id' => $target_id, 'moved' => $counts ) );
		self::finish(
			self::url( 'venues', array( 'brc_venue_id' => $target_id ) ),
			sprintf(
				/* translators: 1: duplicate venue, 2: surviving venue, 3: visits moved. */
				__( '%1$s merged into %2$s (%3$d visit(s) moved). The duplicate slug now resolves to the survivor.', 'breakfast-review-club' ),
				$source['name'],
				$target['name'],
				isset( $counts['visits'] ) ? $counts['visits'] : 0
			)
		);
	}

	// --- Moderation and narratives (0.6.0) -----------------------------

	private static function fetch_row( $name, $id ) {
		global $wpdb;
		$table = BRC_Data::table( $name ); // Table names come from code, never input.
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", absint( $id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $row ? $row : null;
	}

	/** Rows from a code-named table, optionally one status, newest first. */
	private static function queue_rows( $name, $column, $status, $limit = 200 ) {
		global $wpdb;
		$table  = BRC_Data::table( $name );
		$column = sanitize_key( $column );
		if ( 'all' === $status ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE $column = %s ORDER BY id DESC LIMIT %d", $status, $limit ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column from code.
		}
		return $rows ? $rows : array();
	}

	private static function count_where( $name, $column, $status ) {
		global $wpdb;
		$table  = BRC_Data::table( $name );
		$column = sanitize_key( $column );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE $column = %s", $status ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column from code.
	}

	/**
	 * One row of status buttons. $buttons is status => label; the
	 * current status is left out by the caller.
	 */
	private static function status_form( $entity_type, $entity_id, $buttons, $back, $with_note = false ) {
		if ( ! $buttons ) {
			return;
		}
		self::open_form( 'moderation_status' );
		self::hidden( 'brc_entity_type', $entity_type );
		self::hidden( 'brc_entity_id', $entity_id );
		self::back_field( $back );
		if ( $with_note ) {
			echo '<p><label>' . esc_html__( 'Moderation note (admin only)', 'breakfast-review-club' )
				. '<br /><textarea class="large-text" rows="2" name="brc_note"></textarea></label></p>';
		}
		foreach ( $buttons as $status => $label ) {
			$class = in_array( $status, array( 'published', 'active' ), true ) ? 'button button-primary button-small' : 'button button-small';
			echo '<button type="submit" class="' . esc_attr( $class ) . '" name="brc_new_status" value="' . esc_attr( $status ) . '">'
				. esc_html( $label ) . '</button> ';
		}
		echo '</form>';
	}

	private static function review_buttons( $current ) {
		$buttons = array(
			'published' => __( 'Publish', 'breakfast-review-club' ),
			'pending'   => __( 'Send to pending', 'breakfast-review-club' ),
			'rejected'  => __( 'Reject', 'breakfast-review-club' ),
			'draft'     => __( 'Return to draft', 'breakfast-review-club' ),
		);
		unset( $buttons[ $current ] );
		return $buttons;
	}

	public static function moderation_page() {
		self::require_cap( 'brc_moderate_reviews' );
		if ( absint( self::query( 'brc_review_id' ) ) ) {
			self::review_detail( absint( self::query( 'brc_review_id' ) ) );
			return;
		}
		if ( absint( self::query( 'brc_visit_id' ) ) ) {
			self::visit_detail( absint( self::query( 'brc_visit_id' ) ) );
			return;
		}
		$queues = array(
			'reviews' => array( __( 'Person reviews', 'breakfast-review-club' ), BRC_Data::REVIEW_STATUSES, 'pending', self::count_where( 'person_reviews', 'status', 'pending' ) ),
			'visits'  => array( __( 'Visits, including legacy', 'breakfast-review-club' ), BRC_Data::REVIEW_STATUSES, 'pending', self::count_where( 'visits', 'status', 'pending' ) ),
			'venues'  => array( __( 'Venues', 'breakfast-review-club' ), BRC_Data::VENUE_STATUSES, 'draft', self::count_where( 'venues', 'status', 'draft' ) ),
			'photos'  => array( __( 'Photos and menus', 'breakfast-review-club' ), BRC_Data::FACT_STATUSES, 'pending', self::count_where( 'photos', 'moderation_status', 'pending' ) ),
			'facts'   => array( __( 'Practical observations', 'breakfast-review-club' ), BRC_Data::FACT_STATUSES, 'pending', self::count_where( 'practical_observations', 'status', 'pending' ) ),
		);
		$queue  = sanitize_key( self::query( 'brc_queue', 'reviews' ) );
		$queue  = isset( $queues[ $queue ] ) ? $queue : 'reviews';
		$status = sanitize_key( self::query( 'brc_status', $queues[ $queue ][2] ) );
		$status = in_array( $status, array_merge( array( 'all' ), $queues[ $queue ][1] ), true ) ? $status : $queues[ $queue ][2];

		self::heading( __( 'Moderation', 'breakfast-review-club' ) );
		echo '<p>' . esc_html__( 'Serious issue codes are highlighted, come first, and can never publish unmoderated: BRC_Data re-checks the moderator capability as a backstop. Publishing a review also publishes its pending practical observations; photos stay separately moderated. Outliers are moderated for evidence, conflicts and abuse, not for disagreeing.', 'breakfast-review-club' ) . '</p>';
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $queues as $key => $definition ) {
			echo '<a class="nav-tab' . ( $key === $queue ? ' nav-tab-active' : '' ) . '" href="'
				. esc_url( self::url( 'moderation', array( 'brc_queue' => $key ) ) ) . '">'
				. esc_html( $definition[0] . ' (' . $definition[3] . ')' ) . '</a>';
		}
		echo '</nav>';
		echo '<form method="get" style="margin:12px 0"><input type="hidden" name="page" value="' . esc_attr( self::PAGES['moderation'] ) . '" />';
		self::hidden( 'brc_queue', $queue );
		echo self::select_html( 'brc_status', self::status_options( $queues[ $queue ][1], true ), $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in this class.
		echo ' ';
		submit_button( __( 'Filter', 'breakfast-review-club' ), 'secondary', 'submit', false );
		echo '</form>';

		$method = 'queue_' . $queue;
		self::$method( $status );
		echo '</div>';
	}

	private static function table_head( $columns ) {
		echo '<table class="widefat striped"><thead><tr>';
		foreach ( $columns as $column ) {
			echo '<th>' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
	}

	private static function queue_reviews( $status ) {
		global $wpdb;
		$reviews = BRC_Data::table( 'person_reviews' );
		$visits  = BRC_Data::table( 'visits' );
		$sql     = "SELECT r.*, v.visit_date FROM $reviews r LEFT JOIN $visits v ON v.id = r.visit_id";
		$rows    = 'all' === $status
			? $wpdb->get_results( $sql . ' ORDER BY r.id DESC LIMIT 200', ARRAY_A ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table names from code, no input.
			: $wpdb->get_results( $wpdb->prepare( $sql . ' WHERE r.status = %s ORDER BY r.id DESC LIMIT 200', $status ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here.
		$rows    = $rows ? $rows : array();
		foreach ( $rows as $i => $row ) {
			$issues              = BRC_Data::decode( $row['issue_codes'] );
			$rows[ $i ]['_issues']  = is_array( $issues ) ? $issues : array();
			$rows[ $i ]['_serious'] = BRC_Data::has_serious_issues( $rows[ $i ]['_issues'] );
		}
		usort( $rows, function ( $a, $b ) {
			$serious = ( $b['_serious'] ? 1 : 0 ) - ( $a['_serious'] ? 1 : 0 );
			return $serious ? $serious : (int) $b['id'] - (int) $a['id'];
		} );
		self::table_head( array( __( 'Review', 'breakfast-review-club' ), __( 'Venue and visit', 'breakfast-review-club' ), __( 'Reviewer', 'breakfast-review-club' ), __( 'Dish', 'breakfast-review-club' ), __( 'Headline', 'breakfast-review-club' ), __( 'Issues', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ), __( 'Actions', 'breakfast-review-club' ) ) );
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'Nothing in this queue.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			echo '<tr' . ( $row['_serious'] ? ' style="background:#fcf0f1"' : '' ) . '><td><strong><a href="'
				. esc_url( self::url( 'moderation', array( 'brc_review_id' => (int) $row['id'] ) ) ) . '">#' . esc_html( $row['id'] ) . '</a></strong>'
				. ( $row['_serious'] ? '<br /><strong>' . esc_html__( 'Serious', 'breakfast-review-club' ) . '</strong>' : '' )
				. '<br />' . esc_html( (string) $row['submitted_at'] ) . '</td><td>' . esc_html( self::venue_name( $row['venue_id'] ) )
				. '<br />' . esc_html( (string) $row['visit_date'] ) . ' · <a href="'
				. esc_url( self::url( 'moderation', array( 'brc_visit_id' => (int) $row['visit_id'] ) ) ) . '">'
				. esc_html( sprintf( __( 'visit #%d', 'breakfast-review-club' ), $row['visit_id'] ) ) . '</a></td><td>'
				. esc_html( BRC_Data::display_name( (int) $row['reviewer_user_id'] ) ) . '</td><td>'
				. esc_html( 'drink_only' === $row['review_type'] ? self::label_for( 'drink_only' ) : self::label_for( $row['dish_template'] ) ) . '</td><td>'
				. esc_html( self::score_text( $row['headline_score'] ) ) . '</td><td>' . esc_html( self::issues_text( $row['_issues'] ) ) . '</td><td>'
				. esc_html( self::label_for( $row['status'] ) ) . '</td><td>';
			self::status_form( 'person_review', (int) $row['id'], self::review_buttons( $row['status'] ), array( 'brc_queue' => 'reviews', 'brc_status' => $status ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Issues for a visit, and its person reviews. Legacy comments stay out. */
	private static function visit_context( $visit ) {
		global $wpdb;
		if ( 'legacy_joint' === $visit['visit_type'] ) {
			$input = BRC_Data::legacy_input( (int) $visit['id'] );
			return array( 'reviews' => array(), 'issues' => $input ? $input['issues'] : array() );
		}
		$table   = BRC_Data::table( 'person_reviews' );
		$reviews = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE visit_id = %d ORDER BY id ASC", (int) $visit['id'] ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		$issues  = array( 'food' => array(), 'service' => array() );
		foreach ( (array) $reviews as $review ) {
			$found = BRC_Data::decode( $review['issue_codes'] );
			foreach ( array( 'food', 'service' ) as $group ) {
				$issues[ $group ] = array_merge( $issues[ $group ], isset( $found[ $group ] ) && is_array( $found[ $group ] ) ? $found[ $group ] : array() );
			}
		}
		return array( 'reviews' => $reviews ? $reviews : array(), 'issues' => $issues );
	}

	private static function queue_visits( $status ) {
		$rows = self::queue_rows( 'visits', 'status', $status );
		foreach ( $rows as $i => $row ) {
			$context                = self::visit_context( $row );
			$rows[ $i ]['_reviews'] = $context['reviews'];
			$rows[ $i ]['_issues']  = $context['issues'];
			$rows[ $i ]['_serious'] = BRC_Data::has_serious_issues( $context['issues'] );
		}
		usort( $rows, function ( $a, $b ) {
			$serious = ( $b['_serious'] ? 1 : 0 ) - ( $a['_serious'] ? 1 : 0 );
			return $serious ? $serious : (int) $b['id'] - (int) $a['id'];
		} );
		echo '<p>' . esc_html__( 'A legacy joint visit is moderated and published as one visit, counted once, and is never split into invented person reviews. A standard visit follows its reviews: publish a person review first.', 'breakfast-review-club' ) . '</p>';
		self::table_head( array( __( 'Visit', 'breakfast-review-club' ), __( 'Venue', 'breakfast-review-club' ), __( 'Date', 'breakfast-review-club' ), __( 'Type', 'breakfast-review-club' ), __( 'Reviews', 'breakfast-review-club' ), __( 'Headline', 'breakfast-review-club' ), __( 'Issues', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ), __( 'Actions', 'breakfast-review-club' ) ) );
		if ( ! $rows ) {
			echo '<tr><td colspan="9">' . esc_html__( 'Nothing in this queue.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			echo '<tr' . ( $row['_serious'] ? ' style="background:#fcf0f1"' : '' ) . '><td><strong><a href="'
				. esc_url( self::url( 'moderation', array( 'brc_visit_id' => (int) $row['id'] ) ) ) . '">#' . esc_html( $row['id'] ) . '</a></strong>'
				. ( $row['_serious'] ? '<br /><strong>' . esc_html__( 'Serious', 'breakfast-review-club' ) . '</strong>' : '' )
				. '</td><td>' . esc_html( self::venue_name( $row['venue_id'] ) ) . '</td><td>'
				. esc_html( trim( (string) $row['visit_date'] . ' ' . (string) $row['time_label'] ) ) . '</td><td>'
				. esc_html( self::label_for( $row['visit_type'] ) ) . '</td><td>'
				. esc_html( 'legacy_joint' === $row['visit_type'] ? __( 'Joint, once', 'breakfast-review-club' ) : (string) count( $row['_reviews'] ) ) . '</td><td>'
				. esc_html( self::score_text( $row['headline_score'] ) ) . '</td><td>' . esc_html( self::issues_text( $row['_issues'] ) ) . '</td><td>'
				. esc_html( self::label_for( $row['status'] ) ) . '</td><td>';
			self::status_form( 'visit', (int) $row['id'], self::review_buttons( $row['status'] ), array( 'brc_queue' => 'visits', 'brc_status' => $status ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function queue_venues( $status ) {
		$rows = BRC_Data::venues( $status );
		echo '<p>' . esc_html__( 'Duplicates are handled by the merge tool on the Venues screen, not by a queue button, so records are never stranded.', 'breakfast-review-club' ) . '</p>';
		self::table_head( array( __( 'Venue', 'breakfast-review-club' ), __( 'Town and postcode', 'breakfast-review-club' ), __( 'Pin', 'breakfast-review-club' ), __( 'Checks', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ), __( 'Actions', 'breakfast-review-club' ) ) );
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'Nothing in this queue.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$buttons = array(
				'active' => __( 'Make active', 'breakfast-review-club' ),
				'draft'  => __( 'Return to draft', 'breakfast-review-club' ),
				'closed' => __( 'Mark closed', 'breakfast-review-club' ),
			);
			unset( $buttons[ $row['status'] ] );
			if ( 'duplicate' === $row['status'] ) {
				$buttons = array();
			}
			echo '<tr><td><strong>' . esc_html( $row['name'] ) . '</strong>'
				. ( current_user_can( 'brc_manage' ) ? '<br /><a href="' . esc_url( self::url( 'venues', array( 'brc_venue_id' => (int) $row['id'] ) ) ) . '">' . esc_html__( 'Edit venue', 'breakfast-review-club' ) . '</a>' : '' )
				. '</td><td>' . esc_html( trim( $row['town'] . ' ' . $row['postcode'] ) ) . '</td><td>'
				. esc_html( null !== $row['latitude'] ? ( $row['pin_confirmed'] ? __( 'Confirmed', 'breakfast-review-club' ) : __( 'Not confirmed', 'breakfast-review-club' ) ) : __( 'No pin', 'breakfast-review-club' ) )
				. '</td><td>' . esc_html( ( $row['editorial_checked'] ? __( 'Editorial yes', 'breakfast-review-club' ) : __( 'Editorial no', 'breakfast-review-club' ) ) . '; ' . ( $row['photos_checked'] ? __( 'photos yes', 'breakfast-review-club' ) : __( 'photos no', 'breakfast-review-club' ) ) )
				. '</td><td>' . esc_html( self::label_for( $row['status'] ) ) . '</td><td>';
			self::status_form( 'venue', (int) $row['id'], $buttons, array( 'brc_queue' => 'venues', 'brc_status' => $status ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function queue_photos( $status ) {
		$rows = self::queue_rows( 'photos', 'moderation_status', $status );
		echo '<p>' . esc_html__( 'A menu photo is dated evidence, not a promise that prices remain current. A photo without a consent confirmation cannot be published here.', 'breakfast-review-club' ) . '</p>';
		self::table_head( array( __( 'Photo', 'breakfast-review-club' ), __( 'Type and date', 'breakfast-review-club' ), __( 'Venue', 'breakfast-review-club' ), __( 'Caption', 'breakfast-review-club' ), __( 'Consent', 'breakfast-review-club' ), __( 'Uploaded by', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ), __( 'Actions', 'breakfast-review-club' ) ) );
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'Nothing in this queue.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$image   = wp_get_attachment_image( (int) $row['attachment_id'], array( 140, 140 ) );
			$edit    = get_edit_post_link( (int) $row['attachment_id'] );
			$buttons = array(
				'published' => __( 'Publish', 'breakfast-review-club' ),
				'rejected'  => __( 'Reject', 'breakfast-review-club' ),
				'pending'   => __( 'Return to pending', 'breakfast-review-club' ),
			);
			unset( $buttons[ $row['moderation_status'] ] );
			echo '<tr' . ( empty( $row['consent_confirmed'] ) ? ' style="background:#fcf0f1"' : '' ) . '><td>'
				. ( $image ? $image : esc_html( sprintf( __( 'Attachment #%d (no preview)', 'breakfast-review-club' ), $row['attachment_id'] ) ) ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_get_attachment_image() returns escaped core markup.
				. ( $edit ? '<br /><a href="' . esc_url( $edit ) . '">' . esc_html__( 'Media library', 'breakfast-review-club' ) . '</a>' : '' )
				. '</td><td>' . esc_html( ucwords( str_replace( '_', ' ', $row['photo_type'] ) ) ) . '<br />' . esc_html( (string) $row['taken_on'] )
				. '</td><td>' . esc_html( self::venue_name( $row['venue_id'] ) )
				. '<br />' . esc_html( sprintf( __( 'Visit %1$s, review %2$s', 'breakfast-review-club' ), $row['visit_id'] ? '#' . $row['visit_id'] : '—', $row['person_review_id'] ? '#' . $row['person_review_id'] : '—' ) )
				. '</td><td>' . esc_html( $row['caption'] ) . '</td><td>'
				. esc_html( $row['consent_confirmed'] ? __( 'Confirmed', 'breakfast-review-club' ) : __( 'Not confirmed', 'breakfast-review-club' ) )
				. '</td><td>' . esc_html( $row['uploaded_by'] ? BRC_Data::display_name( (int) $row['uploaded_by'] ) : '—' )
				. '</td><td>' . esc_html( self::label_for( $row['moderation_status'] ) ) . '</td><td>';
			self::status_form( 'photo', (int) $row['id'], $buttons, array( 'brc_queue' => 'photos', 'brc_status' => $status ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function queue_facts( $status ) {
		$rows        = self::queue_rows( 'practical_observations', 'status', $status );
		$definitions = BRC_Data::fact_definitions();
		echo '<p>' . esc_html__( 'Observations, not certifications. Unknown and did-not-check rows are not evidence and never supersede a real observation.', 'breakfast-review-club' ) . '</p>';
		self::table_head( array( __( 'Observed', 'breakfast-review-club' ), __( 'Venue', 'breakfast-review-club' ), __( 'Fact', 'breakfast-review-club' ), __( 'Value', 'breakfast-review-club' ), __( 'Detail and note', 'breakfast-review-club' ), __( 'Basis', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ), __( 'Actions', 'breakfast-review-club' ) ) );
		if ( ! $rows ) {
			echo '<tr><td colspan="8">' . esc_html__( 'Nothing in this queue.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$definition = isset( $definitions[ $row['fact_code'] ] ) ? $definitions[ $row['fact_code'] ] : null;
			$buttons    = array(
				'published' => __( 'Publish', 'breakfast-review-club' ),
				'rejected'  => __( 'Reject', 'breakfast-review-club' ),
				'pending'   => __( 'Return to pending', 'breakfast-review-club' ),
			);
			unset( $buttons[ $row['status'] ] );
			echo '<tr><td>' . esc_html( trim( (string) $row['observed_on'] . ' ' . (string) $row['observed_time'] ) ) . '</td><td>'
				. esc_html( self::venue_name( $row['venue_id'] ) ) . '</td><td>'
				. esc_html( $definition ? $definition['label'] : $row['fact_code'] ) . '</td><td>'
				. esc_html( $definition && isset( $definition['values'][ $row['fact_value'] ] ) ? $definition['values'][ $row['fact_value'] ] : $row['fact_value'] )
				. '</td><td>' . esc_html( trim( $row['value_detail'] . ' ' . (string) $row['note'] ) ) . '</td><td>'
				. esc_html( ucwords( str_replace( '_', ' ', $row['observation_basis'] ) ) ) . '</td><td>'
				. esc_html( self::label_for( $row['status'] ) ) . '</td><td>';
			self::status_form( 'practical_observation', (int) $row['id'], $buttons, array( 'brc_queue' => 'facts', 'brc_status' => $status ) );
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function scores_table( $entity_type, $entity_id ) {
		$scores = BRC_Data::scores( $entity_type, $entity_id );
		echo '<h2>' . esc_html__( 'Stored scores', 'breakfast-review-club' ) . '</h2>';
		if ( ! $scores ) {
			echo '<p>' . esc_html__( 'Nothing calculated yet. Publishing recalculates first.', 'breakfast-review-club' ) . '</p>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:520px"><tbody>';
		foreach ( $scores as $type => $score ) {
			echo '<tr><th scope="row">' . esc_html( ucwords( str_replace( '_', ' ', $type ) ) ) . '</th><td>'
				. esc_html( self::score_text( $score, 4 ) ) . '</td></tr>';
		}
		echo '</tbody></table>';
	}

	private static function review_detail( $review_id ) {
		$review = BRC_Data::get_review( $review_id );
		self::heading( sprintf( __( 'Person review #%d', 'breakfast-review-club' ), $review_id ) );
		echo '<p><a href="' . esc_url( self::url( 'moderation' ) ) . '">' . esc_html__( 'Back to moderation', 'breakfast-review-club' ) . '</a></p>';
		if ( ! $review ) {
			echo '<p>' . esc_html__( 'Review not found.', 'breakfast-review-club' ) . '</p></div>';
			return;
		}
		$input   = BRC_Data::person_input( $review_id );
		$visit   = BRC_Data::get_visit( (int) $review['visit_id'] );
		$serious = BRC_Data::has_serious_issues( $input['issues'] );
		if ( $serious ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Serious issue code recorded. Human editorial approval and neutral public wording are required before any detail is published.', 'breakfast-review-club' ) . '</strong></p></div>';
		}
		echo '<table class="widefat striped" style="max-width:760px"><tbody>';
		$rows = array(
			__( 'Venue', 'breakfast-review-club' )        => self::venue_name( $review['venue_id'] ),
			__( 'Visit', 'breakfast-review-club' )        => '#' . $review['visit_id'] . ( $visit ? ' · ' . $visit['visit_date'] : '' ),
			__( 'Reviewer', 'breakfast-review-club' )     => BRC_Data::display_name( (int) $review['reviewer_user_id'] ),
			__( 'Type', 'breakfast-review-club' )         => 'drink_only' === $review['review_type'] ? self::label_for( 'drink_only' ) : self::label_for( $review['dish_template'] ),
			__( 'Status', 'breakfast-review-club' )       => self::label_for( $review['status'] ),
			__( 'Headline', 'breakfast-review-club' )     => self::score_text( $review['headline_score'], 4 ),
			__( 'Issues', 'breakfast-review-club' )       => self::issues_text( $input['issues'] ),
			__( 'Would return', 'breakfast-review-club' ) => $review['would_return'] ? $review['would_return'] : '—',
			__( 'Submitted', 'breakfast-review-club' )    => (string) $review['submitted_at'],
			__( 'Moderation note', 'breakfast-review-club' ) => (string) $review['moderation_note'],
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
		echo '<h2>' . esc_html__( 'Reviewer comment', 'breakfast-review-club' ) . '</h2>';
		echo $review['comment']
			? '<div class="card" style="max-width:760px">' . wp_kses_post( wpautop( esc_html( $review['comment'] ) ) ) . '</div>'
			: '<p>' . esc_html__( 'No comment.', 'breakfast-review-club' ) . '</p>';
		self::scores_table( 'person_review', $review_id );
		self::json_block( $input );
		echo '<h2>' . esc_html__( 'Moderation action', 'breakfast-review-club' ) . '</h2>';
		self::status_form( 'person_review', $review_id, self::review_buttons( $review['status'] ), array( 'brc_review_id' => $review_id ), true );
		self::narrative_section( 'person_review', $review_id, array( 'brc_review_id' => $review_id ) );
		echo '</div>';
	}

	private static function visit_detail( $visit_id ) {
		$visit = BRC_Data::get_visit( $visit_id );
		self::heading( sprintf( __( 'Visit #%d', 'breakfast-review-club' ), $visit_id ) );
		echo '<p><a href="' . esc_url( self::url( 'moderation', array( 'brc_queue' => 'visits' ) ) ) . '">' . esc_html__( 'Back to moderation', 'breakfast-review-club' ) . '</a></p>';
		if ( ! $visit ) {
			echo '<p>' . esc_html__( 'Visit not found.', 'breakfast-review-club' ) . '</p></div>';
			return;
		}
		$context = self::visit_context( $visit );
		if ( BRC_Data::has_serious_issues( $context['issues'] ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Serious issue code recorded on this visit. Human editorial approval and neutral public wording are required.', 'breakfast-review-club' ) . '</strong></p></div>';
		}
		echo '<table class="widefat striped" style="max-width:760px"><tbody>';
		$rows = array(
			__( 'Venue', 'breakfast-review-club' )    => self::venue_name( $visit['venue_id'] ),
			__( 'Date', 'breakfast-review-club' )     => trim( (string) $visit['visit_date'] . ' ' . (string) $visit['visit_time'] . ' ' . $visit['time_label'] ),
			__( 'Type', 'breakfast-review-club' )     => self::label_for( $visit['visit_type'] ),
			__( 'Status', 'breakfast-review-club' )   => self::label_for( $visit['status'] ),
			__( 'Headline', 'breakfast-review-club' ) => self::score_text( $visit['headline_score'], 4 ),
			__( 'Issues', 'breakfast-review-club' )   => self::issues_text( $context['issues'] ),
			__( 'Party size', 'breakfast-review-club' ) => null === $visit['party_size'] ? '—' : (string) $visit['party_size'],
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( 'legacy_joint' === $visit['visit_type'] ) {
			echo '<p>' . esc_html__( 'One legacy joint visit, counted once. The private shared comment is deliberately not scoring input and is not shown in this structured view.', 'breakfast-review-club' ) . '</p>';
			self::json_block( BRC_Data::legacy_input( $visit_id ) );
		} else {
			echo '<h2>' . esc_html__( 'Person reviews', 'breakfast-review-club' ) . '</h2><ul>';
			if ( ! $context['reviews'] ) {
				echo '<li>' . esc_html__( 'None yet. An empty standard visit cannot be published.', 'breakfast-review-club' ) . '</li>';
			}
			foreach ( $context['reviews'] as $review ) {
				echo '<li><a href="' . esc_url( self::url( 'moderation', array( 'brc_review_id' => (int) $review['id'] ) ) ) . '">'
					. esc_html( sprintf( __( 'Review #%d', 'breakfast-review-club' ), $review['id'] ) ) . '</a> — '
					. esc_html( BRC_Data::display_name( (int) $review['reviewer_user_id'] ) . ' · ' . self::label_for( $review['status'] ) . ' · ' . self::score_text( $review['headline_score'] ) ) . '</li>';
			}
			echo '</ul>';
		}
		self::scores_table( 'visit', $visit_id );
		echo '<h2>' . esc_html__( 'Moderation action', 'breakfast-review-club' ) . '</h2>';
		self::status_form( 'visit', $visit_id, self::review_buttons( $visit['status'] ), array( 'brc_visit_id' => $visit_id ) );
		self::narrative_section( 'visit', $visit_id, array( 'brc_visit_id' => $visit_id ) );
		echo '</div>';
	}

	/**
	 * Deterministic draft and human override, stored separately by
	 * BRC_Data::save_narrative(). Editing prose never changes a score.
	 */
	private static function narrative_section( $entity_type, $entity_id, $back ) {
		$narrative = BRC_Data::get_narrative( $entity_type, $entity_id );
		echo '<h2>' . esc_html__( 'Narrative', 'breakfast-review-club' ) . '</h2>';
		echo '<p>' . esc_html__( 'Generated text is deterministic and built only from structured data: no fact that is not in the data, unknown access stated as not recorded yet, noise at the time of that visit. A human override is stored separately and editing prose never changes a score.', 'breakfast-review-club' ) . '</p>';
		if ( $narrative && $narrative['generated_text'] ) {
			echo '<h3>' . esc_html__( 'Generated draft', 'breakfast-review-club' ) . '</h3>';
			echo '<div class="card" style="max-width:760px"><p>' . esc_html( $narrative['generated_text'] ) . '</p></div>';
			echo '<p class="description">' . esc_html( sprintf( __( 'Generated %s. Narrative status: %s.', 'breakfast-review-club' ), (string) $narrative['generated_at'], self::label_for( $narrative['status'] ) ) ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No generated draft stored yet.', 'breakfast-review-club' ) . '</p>';
		}
		self::open_form( 'narrative_regenerate' );
		self::hidden( 'brc_entity_type', $entity_type );
		self::hidden( 'brc_entity_id', $entity_id );
		self::back_field( $back );
		submit_button( $narrative ? __( 'Regenerate draft from current data', 'breakfast-review-club' ) : __( 'Generate draft', 'breakfast-review-club' ), 'secondary', 'submit', false );
		echo '</form>';

		self::open_form( 'narrative_save' );
		self::hidden( 'brc_entity_type', $entity_type );
		self::hidden( 'brc_entity_id', $entity_id );
		self::back_field( $back );
		echo '<table class="form-table" role="presentation">';
		self::row(
			__( 'Human override', 'breakfast-review-club' ),
			'<textarea class="large-text" rows="5" name="published_text" id="brc-narrative-override">'
				. esc_textarea( $narrative ? (string) $narrative['published_text'] : '' ) . '</textarea>',
			__( 'Leave blank to use the generated draft. Serious issues need neutral public wording.', 'breakfast-review-club' ),
			'brc-narrative-override'
		);
		self::row(
			__( 'Narrative status', 'breakfast-review-club' ),
			self::select_html( 'narrative_status', self::status_options( array( 'draft', 'published' ) ), $narrative ? $narrative['status'] : 'draft', 'brc-narrative-status' ),
			'',
			'brc-narrative-status'
		);
		echo '</table>';
		submit_button( __( 'Save narrative', 'breakfast-review-club' ), 'secondary' );
		echo '</form>';
	}

	private static function post_moderation_status() {
		$entity_type = sanitize_key( self::input( 'brc_entity_type' ) );
		$entity_id   = absint( self::input( 'brc_entity_id' ) );
		$status      = sanitize_key( self::input( 'brc_new_status' ) );
		$note        = sanitize_textarea_field( self::input( 'brc_note' ) );
		$back        = self::url( 'moderation', self::back_args() );
		if ( ! in_array( $entity_type, array( 'person_review', 'visit', 'venue', 'photo', 'practical_observation' ), true ) || ! $entity_id ) {
			self::finish( $back, __( 'That record cannot be moderated here.', 'breakfast-review-club' ), 'error' );
		}
		if ( 'venue' === $entity_type ) {
			$venue = BRC_Data::get_venue( $entity_id, false );
			if ( 'duplicate' === $status || ( $venue && 'duplicate' === $venue['status'] ) ) {
				self::finish( $back, __( 'Use the merge tool or the venue edit screen for duplicates, so records are never stranded.', 'breakfast-review-club' ), 'error' );
			}
		}
		if ( 'photo' === $entity_type && 'published' === $status ) {
			$photo = self::fetch_row( 'photos', $entity_id );
			if ( ! $photo || empty( $photo['consent_confirmed'] ) ) {
				self::finish( $back, __( 'That photo has no consent confirmation, so it cannot be published.', 'breakfast-review-club' ), 'error' );
			}
		}
		if ( 'visit' === $entity_type && 'published' !== $status ) {
			$visit = BRC_Data::get_visit( $entity_id );
			if ( $visit && 'legacy_joint' !== $visit['visit_type'] ) {
				foreach ( self::visit_context( $visit )['reviews'] as $review ) {
					if ( 'published' === $review['status'] ) {
						self::finish( $back, __( 'That visit still has a published person review. Moderate the review first; the visit follows it.', 'breakfast-review-club' ), 'error' );
					}
				}
			}
		}
		$review = 'person_review' === $entity_type ? BRC_Data::get_review( $entity_id ) : null;
		$result = BRC_Data::set_status( $entity_type, $entity_id, $status, get_current_user_id(), $note );
		if ( is_wp_error( $result ) ) {
			self::finish( $back, $result->get_error_message(), 'error' );
		}
		if ( $review && in_array( $status, array( 'published', 'rejected' ), true ) ) {
			$user = get_userdata( (int) $review['reviewer_user_id'] );
			self::notify(
				'published' === $status ? 'review_published' : 'review_rejected',
				array(
					'to'            => $user ? $user->user_email : '',
					'venue_name'    => self::venue_name( $review['venue_id'] ),
					'reviewer_name' => BRC_Data::display_name( (int) $review['reviewer_user_id'] ),
					'review_id'     => $entity_id,
					'visit_id'      => (int) $review['visit_id'],
					'status'        => $status,
					'url'           => BRC_Data::review_url( $entity_id ),
				)
			);
		}
		self::finish( $back, sprintf( __( 'Record is now %s.', 'breakfast-review-club' ), strtolower( self::label_for( $status ) ) ) );
	}

	/** Shared guard for the two narrative actions. Returns type, ID and back URL. */
	private static function narrative_target() {
		$entity_type = sanitize_key( self::input( 'brc_entity_type' ) );
		$entity_id   = absint( self::input( 'brc_entity_id' ) );
		$back        = self::url( 'moderation', self::back_args() );
		$exists      = 'person_review' === $entity_type ? BRC_Data::get_review( $entity_id )
			: ( 'visit' === $entity_type ? BRC_Data::get_visit( $entity_id ) : null );
		if ( ! $exists ) {
			self::finish( $back, __( 'That review or visit was not found.', 'breakfast-review-club' ), 'error' );
		}
		return array( $entity_type, $entity_id, $back );
	}

	private static function post_narrative_regenerate() {
		list( $entity_type, $entity_id, $back ) = self::narrative_target();
		BRC_Data::save_narrative( $entity_type, $entity_id, array( 'regenerate' => true ) );
		BRC_DB::audit( 'narrative_regenerated', $entity_type, $entity_id, array() );
		self::finish( $back, __( 'Narrative draft regenerated from the current structured data. Any human override is untouched.', 'breakfast-review-club' ) );
	}

	private static function post_narrative_save() {
		list( $entity_type, $entity_id, $back ) = self::narrative_target();
		$text   = sanitize_textarea_field( self::input( 'published_text' ) );
		$status = sanitize_key( self::input( 'narrative_status' ) );
		BRC_Data::save_narrative(
			$entity_type,
			$entity_id,
			array(
				'published_text' => '' === $text ? null : $text,
				'editor_user_id' => get_current_user_id(),
				'status'         => in_array( $status, array( 'draft', 'published' ), true ) ? $status : 'draft',
			)
		);
		BRC_DB::audit( 'narrative_saved', $entity_type, $entity_id, array( 'override' => '' !== $text ) );
		self::finish( $back, __( 'Narrative saved. No score changed.', 'breakfast-review-club' ) );
	}

	// --- Reviewers (0.6.0) ----------------------------------------------

	public static function reviewers_page() {
		self::require_cap( 'brc_manage' );
		if ( absint( self::query( 'brc_user_id' ) ) ) {
			self::reviewer_form_page( absint( self::query( 'brc_user_id' ) ) );
			return;
		}
		global $wpdb;
		$table    = BRC_Data::table( 'reviewer_profiles' );
		$profiles = array();
		foreach ( (array) $wpdb->get_results( "SELECT * FROM $table", ARRAY_A ) as $profile ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code, no input.
			$profiles[ (int) $profile['user_id'] ] = $profile;
		}
		self::heading( __( 'Reviewers', 'breakfast-review-club' ) );
		echo '<p>' . esc_html__( 'Registration is closed and this plugin offers no public sign-up route. An administrator creates the WordPress user first, then the reviewer profile is edited here. Public names are pseudonymous; nobody is forced into a team or founder label, and founders and later reviewers use identical arithmetic.', 'breakfast-review-club' ) . '</p>';
		$wording = self::setting( 'members', 'registration_wording' );
		if ( $wording ) {
			echo '<p class="description">' . esc_html( sprintf( __( 'Closed-registration wording in Settings: %s', 'breakfast-review-club' ), $wording ) ) . '</p>';
		}
		echo '<p>' . esc_html__( 'Private demographic values are never shown in this list.', 'breakfast-review-club' ) . '</p>';
		self::table_head( array( __( 'WordPress user', 'breakfast-review-club' ), __( 'Public display name', 'breakfast-review-club' ), __( 'Type', 'breakfast-review-club' ), __( 'Approval', 'breakfast-review-club' ), __( 'Town', 'breakfast-review-club' ), __( 'Profile', 'breakfast-review-club' ), __( 'Published reviews', 'breakfast-review-club' ) ) );
		foreach ( get_users( array( 'number' => 500, 'orderby' => 'display_name' ) ) as $user ) {
			$profile = isset( $profiles[ $user->ID ] ) ? $profiles[ $user->ID ] : null;
			$public  = BRC_Data::public_profile( $user->ID );
			echo '<tr><td><strong><a href="' . esc_url( self::url( 'reviewers', array( 'brc_user_id' => $user->ID ) ) ) . '">'
				. esc_html( $user->display_name ) . '</a></strong><br /><code>' . esc_html( $user->user_login ) . '</code>'
				. ( $user->roles ? '<br />' . esc_html( implode( ', ', $user->roles ) ) : '' ) . '</td><td>'
				. esc_html( $profile ? $profile['display_name'] : __( 'No reviewer profile yet', 'breakfast-review-club' ) ) . '</td><td>'
				. esc_html( $profile ? self::label_for( $profile['reviewer_type'] ) : '—' ) . '</td><td>'
				. esc_html( $profile ? self::label_for( $profile['approval_status'] ) : '—' ) . '</td><td>'
				. esc_html( $profile ? $profile['town'] : '' ) . '</td><td>'
				. esc_html( $profile ? self::label_for( $profile['profile_visibility'] ) : '—' ) . '</td><td>'
				. esc_html( (string) $public['published_reviews'] ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function sex_options() {
		$options = array();
		foreach ( explode( ',', (string) self::setting( 'members', 'sex_options', '' ) ) as $option ) {
			$option = sanitize_text_field( trim( $option ) );
			if ( '' !== $option && ! in_array( $option, $options, true ) ) {
				$options[] = $option;
			}
		}
		return $options;
	}

	/**
	 * The private row for one user. Called only from the manager-only
	 * edit screen and its save, and only while collection is on.
	 */
	private static function private_row( $user_id ) {
		global $wpdb;
		$table = BRC_Data::table( 'reviewer_private' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE user_id = %d", absint( $user_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $row ? $row : null;
	}

	private static function reviewer_form_page( $user_id ) {
		$user = get_userdata( $user_id );
		self::heading( __( 'Edit reviewer', 'breakfast-review-club' ) );
		echo '<p><a href="' . esc_url( self::url( 'reviewers' ) ) . '">' . esc_html__( 'Back to reviewers', 'breakfast-review-club' ) . '</a></p>';
		if ( ! $user ) {
			echo '<p>' . esc_html__( 'User not found.', 'breakfast-review-club' ) . '</p></div>';
			return;
		}
		$profile = BRC_Data::profile( $user_id );
		$values  = array(
			'display_name'         => $profile ? $profile['display_name'] : '',
			'reviewer_type'        => $profile ? $profile['reviewer_type'] : 'member',
			'approval_status'      => $profile ? $profile['approval_status'] : 'pending',
			'town'                 => $profile ? $profile['town'] : '',
			'bio'                  => $profile ? (string) $profile['bio'] : '',
			'profile_visibility'   => $profile ? $profile['profile_visibility'] : 'public',
			'conflict_declaration' => $profile ? (string) $profile['conflict_declaration'] : '',
		);
		echo '<p>' . esc_html( sprintf( __( 'WordPress user: %1$s (%2$s). Registration stays closed; this screen creates no account and no sign-up route.', 'breakfast-review-club' ), $user->display_name, $user->user_login ) ) . '</p>';
		self::open_form( 'reviewer_save' );
		self::hidden( 'brc_user_id', $user_id );
		echo '<table class="form-table" role="presentation">';
		self::row(
			__( 'Public display name', 'breakfast-review-club' ),
			self::text_input( 'display_name', $values['display_name'] ),
			__( 'Pseudonymous. Not anonymous, and a real name is not compulsory.', 'breakfast-review-club' ),
			'brc-display_name'
		);
		self::row(
			__( 'Reviewer type', 'breakfast-review-club' ),
			self::select_html( 'reviewer_type', array( 'team' => __( 'Team', 'breakfast-review-club' ), 'member' => __( 'Member', 'breakfast-review-club' ) ), $values['reviewer_type'], 'brc-reviewer-type' ),
			__( 'A label only. Nobody is forced into it and it never changes the arithmetic.', 'breakfast-review-club' ),
			'brc-reviewer-type'
		);
		self::row(
			__( 'Approval', 'breakfast-review-club' ),
			self::select_html( 'approval_status', self::status_options( array( 'pending', 'approved', 'suspended', 'rejected', 'closed' ) ), $values['approval_status'], 'brc-approval' ),
			__( 'Demographics never affect an approval decision.', 'breakfast-review-club' ),
			'brc-approval'
		);
		self::row( __( 'Town', 'breakfast-review-club' ), self::text_input( 'town', $values['town'] ), __( 'Shown only while the profile is public. Never an exact location.', 'breakfast-review-club' ), 'brc-town' );
		self::row(
			__( 'Bio', 'breakfast-review-club' ),
			'<textarea class="large-text" rows="4" name="bio" id="brc-bio">' . esc_textarea( $values['bio'] ) . '</textarea>',
			'',
			'brc-bio'
		);
		self::row(
			__( 'Profile visibility', 'breakfast-review-club' ),
			self::select_html( 'profile_visibility', array( 'public' => __( 'Public', 'breakfast-review-club' ), 'private' => __( 'Private', 'breakfast-review-club' ) ), $values['profile_visibility'], 'brc-visibility' ),
			'',
			'brc-visibility'
		);
		self::row(
			__( 'Conflict declaration', 'breakfast-review-club' ),
			'<textarea class="large-text" rows="3" name="conflict_declaration" id="brc-conflict">' . esc_textarea( $values['conflict_declaration'] ) . '</textarea>',
			__( 'Admin record, never part of the public profile. No freebies, invites or comps.', 'breakfast-review-club' )
				. ( $profile && $profile['conflict_declared_at'] ? ' ' . sprintf( __( 'Last declared %s.', 'breakfast-review-club' ), $profile['conflict_declared_at'] ) : '' ),
			'brc-conflict'
		);
		echo '</table>';

		// Private fields: manager-only screen, collection setting on,
		// one user at a time. Off means not shown and not accepted.
		if ( current_user_can( 'brc_manage' ) && self::setting( 'members', 'collect_demographics', 0 ) ) {
			$private = self::private_row( $user_id );
			$options = array( '' => __( 'Not recorded', 'breakfast-review-club' ) );
			foreach ( self::sex_options() as $option ) {
				$options[ $option ] = $option;
			}
			$sex = $private ? (string) $private['sex'] : '';
			if ( '' !== $sex && ! isset( $options[ $sex ] ) ) {
				$options[ $sex ] = $sex;
			}
			echo '<h2>' . esc_html__( 'Private registration fields', 'breakfast-review-club' ) . '</h2>';
			$purpose = self::setting( 'members', 'demographic_purpose' );
			if ( $purpose ) {
				echo '<p>' . esc_html( $purpose ) . '</p>';
			}
			echo '<p>' . esc_html__( 'Held in the separate private table, never shown publicly, never in a publication export, an audit row or a notification, and never used in scoring or approval. Aggregate reporting only, with the thresholds in Settings. Confirm the exact purpose wording and options before registration ever opens.', 'breakfast-review-club' ) . '</p>';
			echo '<table class="form-table" role="presentation">';
			self::row(
				__( 'Date of birth', 'breakfast-review-club' ),
				self::text_input( 'date_of_birth', $private ? (string) $private['date_of_birth'] : '', 'date' ),
				__( 'Blank clears it. Age is derived into bands for any reporting.', 'breakfast-review-club' ),
				'brc-date_of_birth'
			);
			self::row(
				__( 'Sex', 'breakfast-review-club' ),
				self::select_html( 'sex', $options, $sex, 'brc-sex' ),
				__( 'Options come from Settings, Members.', 'breakfast-review-club' ),
				'brc-sex'
			);
			echo '</table>';
		} else {
			echo '<p class="description">' . esc_html__( 'Private demographic collection is switched off in Settings, so no private fields are shown or accepted here.', 'breakfast-review-club' ) . '</p>';
		}
		submit_button( __( 'Save reviewer', 'breakfast-review-club' ) );
		echo '</form></div>';
	}

	private static function post_reviewer_save() {
		global $wpdb;
		$user_id = absint( self::input( 'brc_user_id' ) );
		$back    = self::url( 'reviewers', array( 'brc_user_id' => $user_id ) );
		if ( ! $user_id || ! get_userdata( $user_id ) ) {
			self::finish( self::url( 'reviewers' ), __( 'User not found.', 'breakfast-review-club' ), 'error' );
		}
		$display = sanitize_text_field( self::input( 'display_name' ) );
		if ( '' === $display ) {
			self::finish( $back, __( 'A reviewer needs a public display name. It can be a pseudonym.', 'breakfast-review-club' ), 'error' );
		}
		$type       = sanitize_key( self::input( 'reviewer_type' ) );
		$approval   = sanitize_key( self::input( 'approval_status' ) );
		$visibility = sanitize_key( self::input( 'profile_visibility' ) );
		$approval   = in_array( $approval, array( 'pending', 'approved', 'suspended', 'rejected', 'closed' ), true ) ? $approval : 'pending';
		$existing   = BRC_Data::profile( $user_id );
		$conflict   = sanitize_textarea_field( self::input( 'conflict_declaration' ) );

		// Validate private fields before writing anything.
		$collect = (bool) self::setting( 'members', 'collect_demographics', 0 );
		$dob     = '';
		$sex     = '';
		if ( $collect ) {
			$dob = sanitize_text_field( self::input( 'date_of_birth' ) );
			if ( '' !== $dob ) {
				if ( '' === self::valid_date( $dob ) || $dob > current_time( 'Y-m-d' )
					|| $dob < gmdate( 'Y-m-d', strtotime( '-120 years', current_time( 'timestamp' ) ) ) ) {
					self::finish( $back, __( 'That date of birth is not a valid past date. Nothing was saved.', 'breakfast-review-club' ), 'error' );
				}
			}
			$sex     = sanitize_text_field( self::input( 'sex' ) );
			$private = self::private_row( $user_id );
			$allowed = self::sex_options();
			if ( $private && '' !== (string) $private['sex'] ) {
				$allowed[] = (string) $private['sex'];
			}
			if ( '' !== $sex && ! in_array( $sex, $allowed, true ) ) {
				self::finish( $back, __( 'That sex option is not one of the options in Settings. Nothing was saved.', 'breakfast-review-club' ), 'error' );
			}
		}

		$data = array(
			'display_name'       => $display,
			'reviewer_type'      => in_array( $type, array( 'team', 'member' ), true ) ? $type : 'member',
			'town'               => sanitize_text_field( self::input( 'town' ) ),
			'bio'                => sanitize_textarea_field( self::input( 'bio' ) ),
			'profile_visibility' => in_array( $visibility, array( 'public', 'private' ), true ) ? $visibility : 'public',
		);
		// Only a changed approval or declaration restamps its date, and
		// BRC_Data does not accept the privacy eraser's closed state.
		if ( 'closed' !== $approval && ( ! $existing || $existing['approval_status'] !== $approval ) ) {
			$data['approval_status'] = $approval;
			$data['approved_by']     = get_current_user_id();
		}
		if ( ( ! $existing && '' !== $conflict ) || ( $existing && (string) $existing['conflict_declaration'] !== $conflict ) ) {
			$data['conflict_declaration'] = $conflict;
		}
		if ( ! BRC_Data::ensure_profile( $user_id, $data ) ) {
			self::finish( $back, __( 'The reviewer profile could not be saved.', 'breakfast-review-club' ), 'error' );
		}
		if ( 'closed' === $approval ) {
			$table = BRC_Data::table( 'reviewer_profiles' );
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET approval_status = 'closed', updated_at = %s WHERE user_id = %d", BRC_Data::now(), $user_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		}
		if ( $collect ) {
			self::save_private( $user_id, $dob, $sex );
		}
		// Approval and type only: audit rows never carry private values.
		BRC_DB::audit( 'reviewer_updated', 'reviewer', $user_id, array( 'approval_status' => $approval, 'reviewer_type' => $data['reviewer_type'] ) );
		self::finish( $back, __( 'Reviewer saved.', 'breakfast-review-club' ) );
	}

	/**
	 * Write the private row with real SQL NULLs. An unchanged pair
	 * keeps its original provided date and purpose version; a changed
	 * pair is stamped now, with a short hash of the purpose wording
	 * in Settings so the wording agreed to can be identified later.
	 */
	private static function save_private( $user_id, $dob, $sex ) {
		global $wpdb;
		$existing = self::private_row( $user_id );
		$present  = '' !== $dob || '' !== $sex;
		$changed  = ! $existing || (string) $existing['date_of_birth'] !== $dob || (string) $existing['sex'] !== $sex;
		if ( ! $existing && ! $present ) {
			return;
		}
		$fields = array(
			'date_of_birth'            => '' === $dob ? null : $dob,
			'sex'                      => $sex,
			'purpose_version'          => ! $present ? '' : ( $changed
				? substr( hash( 'sha256', (string) self::setting( 'members', 'demographic_purpose' ) ), 0, 12 )
				: (string) $existing['purpose_version'] ),
			'demographics_provided_at' => ! $present ? null : ( $changed ? BRC_Data::now() : $existing['demographics_provided_at'] ),
			'updated_at'               => BRC_Data::now(),
		);
		$table = BRC_Data::table( 'reviewer_private' );
		$sets  = array();
		$cols  = array();
		$vals  = array();
		$args  = array();
		if ( ! $existing ) {
			$fields = array( 'user_id' => $user_id, 'created_at' => BRC_Data::now() ) + $fields;
		}
		foreach ( $fields as $column => $value ) {
			$column = sanitize_key( $column ); // Column names are from code above.
			$cols[] = "`$column`";
			if ( null === $value ) {
				$sets[] = "`$column` = NULL";
				$vals[] = 'NULL';
				continue;
			}
			$format = is_int( $value ) ? '%d' : '%s';
			$sets[] = "`$column` = $format";
			$vals[] = $format;
			$args[] = $value;
		}
		if ( $existing ) {
			$args[] = $user_id;
			$wpdb->query( $wpdb->prepare( "UPDATE $table SET " . implode( ', ', $sets ) . ' WHERE user_id = %d', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here, table and columns from code.
		} else {
			$wpdb->query( $wpdb->prepare( "INSERT INTO $table (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', $vals ) . ')', $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- prepared here, table and columns from code.
		}
	}

	// --- Notification templates (0.6.0) ---------------------------------

	/** Editable templates with their defaults. Plain text, placeholders in braces. */
	private static function notification_defaults() {
		return array(
			'review_submitted'    => array(
				'label'   => __( 'Review submitted (to the club inbox)', 'breakfast-review-club' ),
				'subject' => '[{site_name}] Review submitted: {venue_name}',
				'body'    => "{reviewer_name} submitted review #{review_id} for {venue_name}.\n\nModerate it here:\n{admin_url}\n",
			),
			'review_published'    => array(
				'label'   => __( 'Review published (to the reviewer)', 'breakfast-review-club' ),
				'subject' => '[{site_name}] Your review of {venue_name} is published',
				'body'    => "Hello {reviewer_name},\n\nYour review of {venue_name} has been published.\n\n{url}\n",
			),
			'review_rejected'     => array(
				'label'   => __( 'Review rejected (to the reviewer)', 'breakfast-review-club' ),
				'subject' => '[{site_name}] Your review of {venue_name} was not published',
				'body'    => "Hello {reviewer_name},\n\nYour review of {venue_name} was not published. A moderator can explain what evidence was missing.\n",
			),
			'correction_received' => array(
				'label'   => __( 'Correction received (to the club inbox)', 'breakfast-review-club' ),
				'subject' => '[{site_name}] Correction received: {venue_name}',
				'body'    => "Correction #{correction_id} ({correction_type}) was received for {venue_name}.\n\nRead it here, where the contact details stay:\n{admin_url}\n",
			),
		);
	}

	/** Stored templates over the defaults, known keys only. */
	public static function notification_templates() {
		$stored    = get_option( self::TEMPLATES_OPTION, array() );
		$templates = self::notification_defaults();
		if ( is_array( $stored ) ) {
			foreach ( $templates as $key => $template ) {
				if ( isset( $stored[ $key ] ) && is_array( $stored[ $key ] ) ) {
					foreach ( array( 'subject', 'body' ) as $field ) {
						if ( isset( $stored[ $key ][ $field ] ) && is_string( $stored[ $key ][ $field ] ) ) {
							$templates[ $key ][ $field ] = $stored[ $key ][ $field ];
						}
					}
				}
			}
		}
		return $templates;
	}

	/**
	 * Send one templated notification, if notifications are enabled.
	 *
	 * @param string $key  Template key: review_submitted, review_published,
	 *                     review_rejected or correction_received.
	 * @param array  $vars Placeholder values, plus optional 'to'. Without
	 *                     a valid 'to' the Settings notification email is
	 *                     used, then the site admin email. Callers must
	 *                     never pass private demographic values, contact
	 *                     emails or unpublished review text.
	 * @return bool Whether wp_mail() accepted the message.
	 */
	public static function notify( $key, $vars = array() ) {
		if ( ! self::setting( 'notifications', 'notifications_enabled', 0 ) ) {
			return false;
		}
		$templates = self::notification_templates();
		$key       = sanitize_key( $key );
		if ( ! isset( $templates[ $key ] ) ) {
			return false;
		}
		$vars      = is_array( $vars ) ? $vars : array();
		$recipient = isset( $vars['to'] ) ? sanitize_email( $vars['to'] ) : '';
		if ( ! is_email( $recipient ) ) {
			$recipient = sanitize_email( (string) self::setting( 'notifications', 'admin_email' ) );
		}
		if ( ! is_email( $recipient ) ) {
			$recipient = sanitize_email( (string) get_option( 'admin_email' ) );
		}
		if ( ! is_email( $recipient ) ) {
			return false;
		}
		unset( $vars['to'] );
		$vars += array(
			'site_name' => get_bloginfo( 'name' ),
			'admin_url' => self::url( 'correction_received' === $key ? 'corrections' : 'moderation' ),
			'url'       => home_url( '/' ),
		);
		$replace = function ( $text ) use ( $vars ) {
			return preg_replace_callback(
				'/\{([a-z_]+)\}/',
				function ( $match ) use ( $vars ) {
					return isset( $vars[ $match[1] ] ) && is_scalar( $vars[ $match[1] ] ) ? (string) $vars[ $match[1] ] : '';
				},
				(string) $text
			);
		};
		$sent = wp_mail(
			$recipient,
			sanitize_text_field( $replace( $templates[ $key ]['subject'] ) ),
			$replace( $templates[ $key ]['body'] )
		);
		if ( $sent ) {
			// Key only: no address, no body.
			BRC_DB::audit( 'notification_sent', 'notification', 0, array( 'template' => $key ) );
		}
		return (bool) $sent;
	}

	public static function notifications_page() {
		self::require_cap( 'brc_manage' );
		self::heading( __( 'Notification templates', 'breakfast-review-club' ) );
		$enabled = (bool) self::setting( 'notifications', 'notifications_enabled', 0 );
		$inbox   = self::setting( 'notifications', 'admin_email' );
		echo '<p>' . esc_html( $enabled
			? sprintf( __( 'Notifications are enabled. Club-inbox mail goes to %s.', 'breakfast-review-club' ), $inbox ? $inbox : get_option( 'admin_email' ) )
			: __( 'Notifications are switched off in Settings, so these templates send nothing yet.', 'breakfast-review-club' ) )
			. ' <a href="' . esc_url( admin_url( 'admin.php?page=breakfast-review-club-settings' ) ) . '">'
			. esc_html__( 'Notification settings', 'breakfast-review-club' ) . '</a></p>';
		echo '<p>' . esc_html__( 'Placeholders:', 'breakfast-review-club' ) . ' <code>{site_name} {venue_name} {reviewer_name} {review_id} {visit_id} {status} {correction_id} {correction_type} {url} {admin_url}</code>. '
			. esc_html__( 'A placeholder with no value is removed. Private demographic values, correction contact details and unpublished review text are never passed to a template.', 'breakfast-review-club' ) . '</p>';
		self::open_form( 'templates_save' );
		foreach ( self::notification_templates() as $key => $template ) {
			echo '<h2>' . esc_html( $template['label'] ) . '</h2>';
			echo '<table class="form-table" role="presentation">';
			self::row(
				__( 'Subject', 'breakfast-review-club' ),
				'<input type="text" class="large-text" name="brc_templates[' . esc_attr( $key ) . '][subject]" id="brc-template-' . esc_attr( $key ) . '-subject" value="' . esc_attr( $template['subject'] ) . '" />',
				'',
				'brc-template-' . $key . '-subject'
			);
			self::row(
				__( 'Body', 'breakfast-review-club' ),
				'<textarea class="large-text" rows="6" name="brc_templates[' . esc_attr( $key ) . '][body]" id="brc-template-' . esc_attr( $key ) . '-body">'
					. esc_textarea( $template['body'] ) . '</textarea>',
				'',
				'brc-template-' . $key . '-body'
			);
			echo '</table>';
		}
		submit_button( __( 'Save templates', 'breakfast-review-club' ) );
		echo '</form></div>';
	}

	private static function post_templates_save() {
		$submitted = self::input( 'brc_templates', array() );
		$clean     = array();
		foreach ( self::notification_defaults() as $key => $template ) {
			$one            = isset( $submitted[ $key ] ) && is_array( $submitted[ $key ] ) ? $submitted[ $key ] : array();
			$clean[ $key ]  = array(
				'subject' => isset( $one['subject'] ) && '' !== trim( (string) $one['subject'] )
					? sanitize_text_field( $one['subject'] ) : $template['subject'],
				'body'    => isset( $one['body'] ) && '' !== trim( (string) $one['body'] )
					? sanitize_textarea_field( $one['body'] ) : $template['body'],
			);
		}
		update_option( self::TEMPLATES_OPTION, $clean );
		BRC_DB::audit( 'notification_templates_saved', 'notification', 0, array( 'templates' => array_keys( $clean ) ) );
		self::finish( self::url( 'notifications' ), __( 'Notification templates saved. An empty subject or body returns to its default.', 'breakfast-review-club' ) );
	}

	// --- Corrections and right of reply (0.10.0) -------------------------

	public static function corrections_page() {
		self::require_cap( 'brc_moderate_reviews' );
		if ( absint( self::query( 'brc_correction_id' ) ) ) {
			self::correction_detail( absint( self::query( 'brc_correction_id' ) ) );
			return;
		}
		$statuses = array( 'pending', 'reviewed', 'actioned', 'rejected' );
		$status   = sanitize_key( self::query( 'brc_status', 'pending' ) );
		$status   = in_array( $status, array_merge( array( 'all' ), $statuses ), true ) ? $status : 'pending';
		self::heading( __( 'Corrections', 'breakfast-review-club' ) );
		echo '<p>' . esc_html__( 'Correction, right-of-reply and photo takedown requests. A request changes no score and no fact by itself: a person checks the evidence, records what was done, and keeps contact details on this screen only.', 'breakfast-review-club' ) . '</p>';
		if ( ! self::table_exists( 'corrections' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The corrections table has not been migrated yet.', 'breakfast-review-club' ) . '</p></div></div>';
			return;
		}
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGES['corrections'] ) . '" />';
		echo self::select_html( 'brc_status', self::status_options( $statuses, true ), $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in this class.
		echo ' ';
		submit_button( __( 'Filter', 'breakfast-review-club' ), 'secondary', 'submit', false );
		echo '</form>';
		$rows = BRC_Data::corrections( 'all' === $status ? '' : $status );
		self::table_head( array( __( 'Received', 'breakfast-review-club' ), __( 'Venue', 'breakfast-review-club' ), __( 'About', 'breakfast-review-club' ), __( 'Type', 'breakfast-review-club' ), __( 'Contact', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ) ) );
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No corrections in this state.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			echo '<tr><td><strong><a href="' . esc_url( self::url( 'corrections', array( 'brc_correction_id' => (int) $row['id'] ) ) ) . '">'
				. esc_html( '#' . $row['id'] ) . '</a></strong><br />' . esc_html( $row['created_at'] ) . '</td><td>'
				. esc_html( $row['venue_id'] ? self::venue_name( $row['venue_id'] ) : '—' ) . '</td><td>'
				. esc_html( ucwords( str_replace( '_', ' ', $row['entity_type'] ) ) . ( $row['entity_id'] ? ' #' . $row['entity_id'] : '' ) ) . '</td><td>'
				. esc_html( ucwords( str_replace( '_', ' ', $row['correction_type'] ) ) ) . '</td><td>'
				. esc_html( $row['contact_name'] ) . '</td><td>' . esc_html( self::label_for( $row['status'] ) ) . '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function correction_detail( $correction_id ) {
		$row = self::table_exists( 'corrections' ) ? self::fetch_row( 'corrections', $correction_id ) : null;
		self::heading( sprintf( __( 'Correction #%d', 'breakfast-review-club' ), $correction_id ) );
		echo '<p><a href="' . esc_url( self::url( 'corrections' ) ) . '">' . esc_html__( 'Back to corrections', 'breakfast-review-club' ) . '</a></p>';
		if ( ! $row ) {
			echo '<p>' . esc_html__( 'Correction not found.', 'breakfast-review-club' ) . '</p></div>';
			return;
		}
		echo '<table class="widefat striped" style="max-width:760px"><tbody>';
		$rows = array(
			__( 'Received', 'breakfast-review-club' ) => $row['created_at'],
			__( 'Venue', 'breakfast-review-club' )    => $row['venue_id'] ? self::venue_name( $row['venue_id'] ) : '—',
			__( 'About', 'breakfast-review-club' )    => ucwords( str_replace( '_', ' ', $row['entity_type'] ) ) . ( $row['entity_id'] ? ' #' . $row['entity_id'] : '' ),
			__( 'Type', 'breakfast-review-club' )     => ucwords( str_replace( '_', ' ', $row['correction_type'] ) ),
			__( 'Contact', 'breakfast-review-club' )  => trim( $row['contact_name'] . ' ' . $row['contact_email'] ),
			__( 'Handled', 'breakfast-review-club' )  => $row['handled_by']
				? BRC_Data::display_name( (int) $row['handled_by'] ) . ' · ' . (string) $row['handled_at'] : '—',
		);
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( is_email( $row['contact_email'] ) ) {
			echo '<p><a href="' . esc_url( 'mailto:' . $row['contact_email'] ) . '">' . esc_html__( 'Reply by email', 'breakfast-review-club' ) . '</a></p>';
		}
		echo '<h2>' . esc_html__( 'Message', 'breakfast-review-club' ) . '</h2>';
		echo '<div class="card" style="max-width:760px">' . wp_kses_post( wpautop( esc_html( (string) $row['message'] ) ) ) . '</div>';
		self::open_form( 'correction_save' );
		self::hidden( 'brc_correction_id', $correction_id );
		echo '<table class="form-table" role="presentation">';
		self::row(
			__( 'Status', 'breakfast-review-club' ),
			self::select_html( 'correction_status', self::status_options( array( 'pending', 'reviewed', 'actioned', 'rejected' ) ), $row['status'], 'brc-correction-status' ),
			'',
			'brc-correction-status'
		);
		self::row(
			__( 'Admin notes', 'breakfast-review-club' ),
			'<textarea class="large-text" rows="5" name="admin_notes" id="brc-correction-notes">' . esc_textarea( (string) $row['admin_notes'] ) . '</textarea>',
			__( 'What was checked and what changed, if anything. Never shown publicly.', 'breakfast-review-club' ),
			'brc-correction-notes'
		);
		echo '</table>';
		submit_button( __( 'Save correction', 'breakfast-review-club' ) );
		echo '</form></div>';
	}

	private static function post_correction_save() {
		global $wpdb;
		$correction_id = absint( self::input( 'brc_correction_id' ) );
		$back          = self::url( 'corrections', array( 'brc_correction_id' => $correction_id ) );
		if ( ! self::table_exists( 'corrections' ) || ! self::fetch_row( 'corrections', $correction_id ) ) {
			self::finish( self::url( 'corrections' ), __( 'Correction not found.', 'breakfast-review-club' ), 'error' );
		}
		$status = sanitize_key( self::input( 'correction_status' ) );
		$table  = BRC_Data::table( 'corrections' );
		$wpdb->query( $wpdb->prepare( "UPDATE $table SET admin_notes = %s, updated_at = %s WHERE id = %d", sanitize_textarea_field( self::input( 'admin_notes' ) ), BRC_Data::now(), $correction_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		$result = BRC_Data::set_status( 'correction', $correction_id, $status, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::finish( $back, $result->get_error_message(), 'error' );
		}
		self::finish( $back, __( 'Correction saved. No score or fact changed by saving it.', 'breakfast-review-club' ) );
	}

	// --- Social drafts (0.10.0) ------------------------------------------

	private static function social_buttons( $current ) {
		if ( 'pending_approval' === $current ) {
			return array(
				'approved' => __( 'Approve', 'breakfast-review-club' ),
				'rejected' => __( 'Reject', 'breakfast-review-club' ),
			);
		}
		if ( 'approved' === $current ) {
			return array(
				'posted'           => __( 'Mark posted by hand', 'breakfast-review-club' ),
				'pending_approval' => __( 'Return to pending', 'breakfast-review-club' ),
				'rejected'         => __( 'Reject', 'breakfast-review-club' ),
			);
		}
		if ( 'rejected' === $current ) {
			return array( 'pending_approval' => __( 'Return to pending', 'breakfast-review-club' ) );
		}
		return array();
	}

	private static function social_form( $draft_id, $current, $back ) {
		$buttons = self::social_buttons( $current );
		if ( ! $buttons ) {
			return;
		}
		self::open_form( 'social_status' );
		self::hidden( 'brc_draft_id', $draft_id );
		self::back_field( $back );
		foreach ( $buttons as $status => $label ) {
			echo '<button type="submit" class="button button-small' . ( 'approved' === $status ? ' button-primary' : '' )
				. '" name="brc_new_status" value="' . esc_attr( $status ) . '">' . esc_html( $label ) . '</button> ';
		}
		echo '</form>';
	}

	private static function flags_text( $flags ) {
		$labels = array(
			'serious_issues' => __( 'Serious issues recorded', 'breakfast-review-club' ),
			'low_score'      => __( 'Low score', 'breakfast-review-club' ),
			'no_headline'    => __( 'No breakfast headline', 'breakfast-review-club' ),
		);
		$parts  = array();
		foreach ( (array) $flags as $flag ) {
			$parts[] = isset( $labels[ $flag ] ) ? $labels[ $flag ] : ucwords( str_replace( '_', ' ', (string) $flag ) );
		}
		return $parts ? implode( '; ', $parts ) : __( 'None', 'breakfast-review-club' );
	}

	public static function social_page() {
		self::require_cap( 'brc_moderate_reviews' );
		if ( absint( self::query( 'brc_draft_id' ) ) ) {
			self::social_detail( absint( self::query( 'brc_draft_id' ) ) );
			return;
		}
		$statuses = array( 'pending_approval', 'approved', 'rejected', 'posted' );
		$status   = sanitize_key( self::query( 'brc_status', 'all' ) );
		$status   = in_array( $status, array_merge( array( 'all' ), $statuses ), true ) ? $status : 'all';
		self::heading( __( 'Social drafts', 'breakfast-review-club' ) );
		echo '<p>' . esc_html__( 'Drafts only. Approval here is a separate human act from publishing a review, and this plugin never posts to social media: a person copies an approved draft, posts it by hand, then marks it posted. Serious issues and low scores are flagged so a human decides whether a visit should be shared at all.', 'breakfast-review-club' ) . '</p>';
		if ( ! self::table_exists( 'social_drafts' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'The social drafts table has not been migrated yet.', 'breakfast-review-club' ) . '</p></div></div>';
			return;
		}

		if ( self::setting( 'display', 'social_drafts_enabled', 1 ) ) {
			echo '<h2>' . esc_html__( 'Prepare a draft', 'breakfast-review-club' ) . '</h2>';
			echo '<p>' . esc_html__( 'Only a published person review or visit can become a draft, and it is always created pending approval. The text is the deterministic narrative plus the link, so no unpublished comment can leak into it.', 'breakfast-review-club' ) . '</p>';
			self::open_form( 'social_create' );
			echo '<table class="form-table" role="presentation">';
			self::row(
				__( 'Published record', 'breakfast-review-club' ),
				self::select_html(
					'brc_entity_type',
					array(
						'visit'         => __( 'Visit (including legacy joint)', 'breakfast-review-club' ),
						'person_review' => __( 'Person review', 'breakfast-review-club' ),
					),
					'visit',
					'brc-social-type'
				) . ' <input type="number" min="1" class="small-text" name="brc_entity_id" id="brc-social-id" />',
				__( 'Record ID, as shown on the Moderation screen.', 'breakfast-review-club' ),
				'brc-social-type'
			);
			self::row( __( 'Channel', 'breakfast-review-club' ), self::text_input( 'channel', '' ), __( 'Optional label, for example instagram. Nothing is sent there.', 'breakfast-review-club' ), 'brc-channel' );
			echo '</table>';
			submit_button( __( 'Prepare pending draft', 'breakfast-review-club' ), 'secondary' );
			echo '</form>';
		} else {
			echo '<p class="description">' . esc_html__( 'Preparing social drafts is switched off in Settings. Existing drafts stay readable below.', 'breakfast-review-club' ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Drafts', 'breakfast-review-club' ) . '</h2>';
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGES['social'] ) . '" />';
		echo self::select_html( 'brc_status', self::status_options( $statuses, true ), $status ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built and escaped in this class.
		echo ' ';
		submit_button( __( 'Filter', 'breakfast-review-club' ), 'secondary', 'submit', false );
		echo '</form>';
		$rows = BRC_Data::social_drafts( 'all' === $status ? '' : $status );
		self::table_head( array( __( 'Draft', 'breakfast-review-club' ), __( 'Venue and record', 'breakfast-review-club' ), __( 'Text', 'breakfast-review-club' ), __( 'Flags', 'breakfast-review-club' ), __( 'Status', 'breakfast-review-club' ), __( 'Actions', 'breakfast-review-club' ) ) );
		if ( ! $rows ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No drafts in this state.', 'breakfast-review-club' ) . '</td></tr>';
		}
		foreach ( $rows as $row ) {
			$flags = is_array( $row['flags'] ) ? $row['flags'] : array();
			echo '<tr' . ( in_array( 'serious_issues', $flags, true ) ? ' style="background:#fcf0f1"' : '' ) . '><td><strong><a href="'
				. esc_url( self::url( 'social', array( 'brc_draft_id' => (int) $row['id'] ) ) ) . '">#' . esc_html( $row['id'] ) . '</a></strong>'
				. '<br />' . esc_html( $row['created_at'] ) . ( $row['channel'] ? '<br />' . esc_html( $row['channel'] ) : '' )
				. '</td><td>' . esc_html( self::venue_name( $row['venue_id'] ) ) . '<br />'
				. esc_html( ucwords( str_replace( '_', ' ', $row['entity_type'] ) ) . ' #' . $row['entity_id'] )
				. '</td><td>' . esc_html( wp_trim_words( (string) $row['draft_text'], 30 ) ) . '</td><td>'
				. esc_html( self::flags_text( $flags ) ) . '</td><td>' . esc_html( self::label_for( $row['status'] ) )
				. ( $row['approved_by'] ? '<br />' . esc_html( sprintf( __( 'Approved by %1$s, %2$s', 'breakfast-review-club' ), BRC_Data::display_name( (int) $row['approved_by'] ), (string) $row['approved_at'] ) ) : '' )
				. '</td><td>';
			self::social_form( (int) $row['id'], $row['status'], array( 'brc_status' => $status ) );
			echo '</td></tr>';
		}
		echo '</tbody></table></div>';
	}

	private static function social_detail( $draft_id ) {
		$row = self::table_exists( 'social_drafts' ) ? self::fetch_row( 'social_drafts', $draft_id ) : null;
		self::heading( sprintf( __( 'Social draft #%d', 'breakfast-review-club' ), $draft_id ) );
		echo '<p><a href="' . esc_url( self::url( 'social' ) ) . '">' . esc_html__( 'Back to social drafts', 'breakfast-review-club' ) . '</a></p>';
		if ( ! $row ) {
			echo '<p>' . esc_html__( 'Draft not found.', 'breakfast-review-club' ) . '</p></div>';
			return;
		}
		$flags = BRC_Data::decode( $row['flags'] );
		if ( is_array( $flags ) && in_array( 'serious_issues', $flags, true ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Serious issues were recorded on this visit. Decide whether it should be shared at all before approving.', 'breakfast-review-club' ) . '</strong></p></div>';
		}
		echo '<p>' . esc_html( self::venue_name( $row['venue_id'] ) . ' · ' . ucwords( str_replace( '_', ' ', $row['entity_type'] ) )
			. ' #' . $row['entity_id'] . ' · ' . self::label_for( $row['status'] ) . ' · ' . self::flags_text( is_array( $flags ) ? $flags : array() ) ) . '</p>';
		echo '<h2>' . esc_html__( 'Draft text', 'breakfast-review-club' ) . '</h2>';
		echo '<textarea class="large-text" rows="7" readonly>' . esc_textarea( (string) $row['draft_text'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Copy an approved draft and post it by hand. This plugin posts nothing.', 'breakfast-review-club' ) . '</p>';
		self::social_form( $draft_id, $row['status'], array( 'brc_draft_id' => $draft_id ) );

		// The share card as an image, never inline markup: the SVG is
		// built and escaped by BRC_Data, and a data URI keeps it out
		// of the admin page's own DOM either way.
		$svg = BRC_Data::share_card_svg( (int) $row['venue_id'] );
		echo '<h2>' . esc_html__( 'Share card', 'breakfast-review-club' ) . '</h2>';
		if ( $svg ) {
			$uri = 'data:image/svg+xml;base64,' . base64_encode( $svg ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- an image data URI.
			echo '<p><img src="' . esc_attr( $uri ) . '" alt="' . esc_attr( sprintf( __( 'Share card for %s', 'breakfast-review-club' ), self::venue_name( $row['venue_id'] ) ) )
				. '" style="max-width:600px;width:100%;height:auto;border:1px solid #c3c4c7" /></p>';
			echo '<p><a class="button" download="brc-share-card-' . esc_attr( (string) (int) $row['venue_id'] ) . '.svg" href="' . esc_attr( $uri ) . '">'
				. esc_html__( 'Download the SVG share card', 'breakfast-review-club' ) . '</a></p>';
			echo '<p class="description">' . esc_html__( 'Self-contained 1200 by 630 SVG from published evidence only, score always beside visits and last visit, and no score invented where there is no published breakfast headline.', 'breakfast-review-club' ) . '</p>';
		} else {
			echo '<p>' . esc_html__( 'No share card: the venue was not found.', 'breakfast-review-club' ) . '</p>';
		}
		echo '</div>';
	}

	private static function post_social_create() {
		if ( ! self::setting( 'display', 'social_drafts_enabled', 1 ) ) {
			self::finish( self::url( 'social' ), __( 'Preparing social drafts is switched off in Settings.', 'breakfast-review-club' ), 'error' );
		}
		$entity_type = sanitize_key( self::input( 'brc_entity_type' ) );
		$entity_id   = absint( self::input( 'brc_entity_id' ) );
		if ( ! in_array( $entity_type, array( 'visit', 'person_review' ), true ) || ! $entity_id ) {
			self::finish( self::url( 'social' ), __( 'Choose a published visit or person review and give its ID.', 'breakfast-review-club' ), 'error' );
		}
		$result = BRC_Data::create_social_draft(
			$entity_type,
			$entity_id,
			array(
				'channel' => sanitize_key( self::input( 'channel' ) ),
				'user_id' => get_current_user_id(),
			)
		);
		if ( is_wp_error( $result ) ) {
			self::finish( self::url( 'social' ), $result->get_error_message(), 'error' );
		}
		self::finish(
			self::url( 'social', array( 'brc_draft_id' => $result ) ),
			__( 'Draft prepared, pending approval. Nothing was posted.', 'breakfast-review-club' )
		);
	}

	private static function post_social_status() {
		$draft_id = absint( self::input( 'brc_draft_id' ) );
		$status   = sanitize_key( self::input( 'brc_new_status' ) );
		$back     = self::url( 'social', self::back_args() );
		$result   = BRC_Data::set_social_status( $draft_id, $status, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			self::finish( $back, $result->get_error_message(), 'error' );
		}
		self::finish(
			$back,
			'posted' === $status
				? __( 'Marked posted by hand. The plugin posted nothing.', 'breakfast-review-club' )
				: sprintf( __( 'Draft is now %s.', 'breakfast-review-club' ), strtolower( self::label_for( $status ) ) )
		);
	}

	// --- Admin guide (0.10.0 help additions) -----------------------------

	public static function guide_page() {
		self::require_cap( 'brc_manage' );
		self::heading( __( 'Admin guide', 'breakfast-review-club' ) );
		$sections = array(
			__( 'The rules that are not settings', 'breakfast-review-club' ) => __(
				'Scores answer "how good was it?"; dated facts answer "will it work for me?". Accessibility and practical facts carry zero headline points, unknown is never zero or no, an unavailable dish is not penalised, drink-only visits have no breakfast headline, a legacy joint visit counts once, a venue overall is the mean of its published visit scores, private demographic data is never public, and serious issue codes always need a moderator. Weights live in the versioned method record, so changing them means a new method version with preview, never a silent rewrite of history.',
				'breakfast-review-club'
			),
			__( 'Checking the scoring', 'breakfast-review-club' ) => __(
				'Scoring preview runs the synthetic fixture file and offers a manual calculator for a person review, drink only and a legacy joint visit. Both use invented data and save nothing. Run the fixtures on every scoring-touching release and say plainly which sets actually ran; a missing fixture file is reported as nothing run, not as a pass.',
				'breakfast-review-club'
			),
			__( 'Venues, pins, duplicates and stale evidence', 'breakfast-review-club' ) => __(
				'Coordinates are manual and a pin is confirmed by a person; no pin is guessed from a postcode. A same postcode or similar name raises a duplicate warning that needs a ticked confirmation before saving. Merge moves visits, reviews, dishes, drinks, observations, photos, corrections, social drafts and tags to the surviving venue, keeps the duplicate row and slug as a redirect, and writes the counts to the audit log. There is no automatic unmerge, so check both venues first. The venues list flags published evidence older than the stale-evidence setting; that is a revisit prompt, not a hidden recency decay. Closed venues keep their history and leave current rankings.',
				'breakfast-review-club'
			),
			__( 'Moderation and narratives', 'breakfast-review-club' ) => __(
				'Queues cover person reviews, visits including legacy joint visits, venues, photos and menus, and practical observations. Serious codes are highlighted and first. Publishing a review recalculates it and publishes its pending practical observations; photos stay separate and need a consent confirmation. A standard visit follows its reviews, so moderate the review first. Generated narratives come only from structured data, a human override is stored separately, and editing prose never changes a score.',
				'breakfast-review-club'
			),
			__( 'Reviewers, privacy and registration', 'breakfast-review-club' ) => __(
				'Registration is closed and enforced; there is no public sign-up route in this plugin. Administrators create WordPress users, and Reviewers edits the pseudonymous profile, type, approval, town, bio, visibility and conflict declaration. Date of birth and sex, while collection is switched on, appear only on one manager-only edit screen, never in a list, a public profile, a publication export, an audit row or a notification. Demographics never affect a score or an approval. A privacy notice, retention rules and confirmed wording are needed before registration ever opens.',
				'breakfast-review-club'
			),
			__( 'Corrections and social drafts', 'breakfast-review-club' ) => __(
				'A correction or right-of-reply request changes nothing by itself: check the evidence, note what was done, and keep contact details in admin. Social drafts are prepared from published records only, always pending approval, flagged for serious issues or a low score, and posted by hand if at all. The plugin never posts to social media.',
				'breakfast-review-club'
			),
			__( 'Permissions', 'breakfast-review-club' ) => __(
				'Code checks capabilities, never role names: brc_submit_reviews, brc_moderate_reviews and brc_manage. The parent menu needs brc_manage, moderation, corrections and social drafts carry brc_moderate_reviews, and every state-changing form checks its own capability and nonce before writing. Only administrators receive the manage and moderate capabilities by default.',
				'breakfast-review-club'
			),
			__( 'Backup, restore and uninstall', 'breakfast-review-club' ) => __(
				'Back up the whole WordPress database (the club tables carry the site prefix plus brc_, and settings and notification templates are options) together with the uploads folder, because photos are media attachments. Test a restore before relying on it, and take a backup before a merge, an import or a manual ZIP replace. A ZIP replace deletes old plugin files and keeps data; uninstall keeps tables and settings unless the explicit Data setting is switched on. Private historic data must never enter the repository or a test ZIP.',
				'breakfast-review-club'
			),
		);
		foreach ( $sections as $title => $text ) {
			echo '<h2>' . esc_html( $title ) . '</h2><p style="max-width:820px">' . esc_html( $text ) . '</p>';
		}
		echo '</div>';
	}
}
