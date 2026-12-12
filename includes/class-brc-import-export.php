<?php
/**
 * Historic import and publication export (0.9.0).
 *
 * The importer accepts a private historic file uploaded by an
 * administrator at test time. No historic record, venue, comment,
 * score or photo is bundled with the plugin, and an upload is read
 * from PHP's temporary file only: it is never moved into uploads,
 * stored in a transient or option, or written to the audit log. A
 * dry run is the default and writes nothing; importing is a separate,
 * explicit action for which the file must be uploaded again.
 *
 * Accepted historic shapes:
 *  - JSON object with a "records" list, each record carrying
 *    "brc_id", "image_link_count" and a "form_responses" object keyed
 *    by the original form headers (the private-copy shape);
 *  - JSON list of such records, or of flat objects keyed by those
 *    headers, optionally with brc_id / legacy_reference;
 *  - CSV with the original form headers. The private CSV has no
 *    reference column, so references are assigned in row order
 *    (BRC001, BRC002, ...) and the report says so. An explicit
 *    brc_id / legacy_reference column, when present, always wins.
 * Headers are matched after trimming and collapsing whitespace,
 * because several original headers carry trailing spaces.
 *
 * Historic adapter (method spec and migration map, exactly):
 *  - one legacy joint visit per record, counted once, dishes credited
 *    to the team; no person reviews are manufactured;
 *  - Full English component 0 = not rated/served: excluded from
 *    quality and not covered (stored as not_offered with the historic
 *    raw value kept, because the old form cannot distinguish not
 *    offered, sold out, declined or swapped); blank = unknown;
 *  - toast 0 is a real score of 0 for the toast element;
 *  - butter and menu visibility were 1-5 and convert x2;
 *  - menu condition Clean 10 / Online 8 / Sticky 3; swaps Yes 10 /
 *    at a cost 5 / No 0; table basics Yes 10 / No 0; disruptions
 *    None 10, plates dropped alone 7, missing cutlery/napkins 6, the
 *    combined excessive-noise/plates/arguing answer 1. An answer
 *    outside the historic set is left unknown with a warning, never
 *    guessed;
 *  - avocado not available = no score, no penalty, placeholder
 *    ratings and a 0 price discarded; a mixed "Yes, No" answer is
 *    treated as ordered only when a price or real ratings show the
 *    dish was had; historic portion is egg quantity capped at two
 *    (one = 5, two or more = 10); a blank avocado toast rating means
 *    the question was not asked and re-normalises;
 *  - condiments are yes/no without asking, unknown excluded;
 *  - issue codes are parsed by exact code. Blank means the question
 *    was absent (no penalty, but not evidence nothing happened);
 *    NONE means explicitly none. The recorded/not-recorded state is
 *    kept beside the codes;
 *  - wheelchair access stays a dated historic yes/no observation,
 *    zero points, never upgraded into a step-free/toilet claim;
 *  - comments are private until an editorial pass. They live only in
 *    visits.shared_inputs, never in dish notes, narratives, the audit
 *    log or an export. Photo links are not stored at all: only a
 *    count, with attachment as a separate manual step.
 *
 * Assumed schema (coordinator migrations): brc_visits.shared_inputs
 * LONGTEXT NULL, brc_venues.editorial_checked TINYINT(1) and
 * brc_venues.photos_checked TINYINT(1). The screens refuse to run
 * with a clear message until those columns exist.
 *
 * Export is published evidence only: public venue fields, published
 * visits, scores, dishes, published facts, tags, signals and
 * published narrative text. Private demographics are never read,
 * and raw comments (legacy or person) are never included.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BRC_Import_Export {

	const PAGE        = 'breakfast-review-club-import-export';
	const MAX_UPLOAD  = 2097152; // 2 MB: a historic file is a few hundred KB.
	const MAX_RECORDS = 500;

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_post_brc_import_gate', array( __CLASS__, 'handle_gate' ) );
		add_action( 'admin_post_brc_export', array( __CLASS__, 'handle_export' ) );
	}

	public static function menu() {
		add_submenu_page(
			'breakfast-review-club',
			__( 'Import / export', 'breakfast-review-club' ),
			__( 'Import / export', 'breakfast-review-club' ),
			'brc_manage',
			self::PAGE,
			array( __CLASS__, 'page' )
		);
	}

	// --- Schema and small database helpers ---

	/**
	 * Whether a column exists, so a half-migrated install gets a clear
	 * message instead of a database error.
	 *
	 * @param string $table  Table without prefix, e.g. 'brc_visits'.
	 * @param string $column Column name.
	 * @return bool
	 */
	private static function column_exists( $table, $column ) {
		global $wpdb;
		static $cache = array();
		$full = BRC_DB::table( $table );
		$key  = $full . '.' . $column;
		if ( ! isset( $cache[ $key ] ) ) {
			$cache[ $key ] = (bool) $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM $full LIKE %s", $column ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		}
		return $cache[ $key ];
	}

	/** @return string[] Missing assumed columns, as table.column. */
	private static function missing_columns() {
		$missing = array();
		foreach ( array( array( 'brc_visits', 'shared_inputs' ), array( 'brc_venues', 'editorial_checked' ), array( 'brc_venues', 'photos_checked' ) ) as $pair ) {
			if ( ! self::column_exists( $pair[0], $pair[1] ) ) {
				$missing[] = $pair[0] . '.' . $pair[1];
			}
		}
		return $missing;
	}

	/**
	 * Insert (no $where) or update with real SQL NULLs, because
	 * $wpdb->insert would turn "no price" or "no pin" into an empty
	 * string. Column names come from code only; values are prepared.
	 *
	 * @param string     $table Full table name.
	 * @param array      $data  Column => value.
	 * @param array|null $where Column => value, or null to insert.
	 * @return int|bool Insert ID, or success for an update.
	 */
	private static function write_row( $table, $data, $where = null ) {
		global $wpdb;
		$sets = array();
		$cols = array();
		$vals = array();
		$args = array();
		foreach ( $data as $column => $value ) {
			$column = sanitize_key( $column );
			$cols[] = "`$column`";
			if ( null === $value ) {
				$sets[] = "`$column` = NULL";
				$vals[] = 'NULL';
				continue;
			}
			if ( is_bool( $value ) ) {
				$value = $value ? 1 : 0;
			}
			$format = is_int( $value ) ? '%d' : ( is_float( $value ) ? '%f' : '%s' );
			$sets[] = "`$column` = $format";
			$vals[] = $format;
			$args[] = $value;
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

	// --- Historic field map ---

	/**
	 * Internal key => original form header (whitespace-normalised).
	 * The duplicate, always-empty "Avocado Value for money" column is
	 * deliberately absent: 5.3 is the source.
	 *
	 * @return array
	 */
	private static function fields() {
		return array(
			'timestamp'          => 'Timestamp',
			'venue_name'         => '1.1 Venue Name',
			'address'            => '1.2 Address',
			'town'               => '1.3 Town',
			'postcode'           => '1.4 Postcode',
			'county'             => '1.5 County',
			'phone'              => '1.6 Telephone',
			'website'            => '1.7 Website',
			'visit_date'         => '1.8 Visit Date',
			'ease_of_finding'    => '2.1 Ease of finding & accessing the venue',
			'wheelchair'         => '2.2 Is it Wheel Chair accessible?',
			'first_impression'   => '2.3 First impression on arrival',
			'service_type'       => '3.1 Service Type',
			'helpfulness'        => '3.2 Staff helpfulness',
			'attitude'           => '3.3 Staff attitude',
			'speed_seated'       => '3.4 Speed to get seated',
			'speed_order'        => '3.5 Speed to take order',
			'speed_food'         => '3.6 Speed to receive food',
			'speed_bill'         => '3.7 Speed to settle bill',
			'fe_price'           => '4.1 Full English Price',
			'fe_value'           => '4.2 Value for money',
			'fe_included'        => '4.3 What is included (as standard)',
			'sausage'            => '4.4 Sausage Rating',
			'bacon'              => '4.5 Bacon Rating',
			'eggs'               => '4.6 Eggs Rating',
			'beans'              => '4.7 Beans Rating',
			'mushroom'           => '4.8 Mushroom Rating',
			'tomato'             => '4.9 Tomato Rating',
			'hash_brown'         => '4.10 Hash Brown Rating',
			'fe_toast'           => '4.11 Toast Rating',
			'fe_toast_variants'  => '4.12 Toast Variants',
			'toast_quantity'     => '4.13 Quantity of toast',
			'avocado_avail'      => '5.1 Dish availability',
			'avocado_price'      => '5.2 Avocado Price',
			'avocado_value'      => '5.3 Avocado Value for money',
			'avocado'            => '5.4 Avocado Rating',
			'avocado_egg'        => '5.5 Egg Rating',
			'avocado_egg_qty'    => '5.6 Avocado - Egg Qty',
			'avocado_toast'      => '5.7 Toast Rating',
			'avocado_variants'   => '5.8 Toast Variants',
			'avocado_assembly'   => '5.10 Assembly & balance',
			'butter'             => '6.1 Butter quality / availability',
			'salt'               => '6.2 Salt available without asking',
			'pepper'             => '6.3 Pepper available without asking',
			'sugar'              => '6.4 Sugar available without asking',
			'ketchup'            => '6.5 Ketchup available without asking',
			'brown_sauce'        => '6.6 Brown sauce available without asking',
			'hot_sauce'          => '6.7 Hot sauce available',
			'vinegar'            => '6.8 Vinegar available',
			'coffee_ordered'     => '7.1 Coffee ordered?',
			'coffee_quality'     => '7.2 Coffee quality',
			'milk_options'       => '7.3 Milk options',
			'tea_options'        => '7.4 Tea options',
			'coffee_cup'         => '7.5 Cup & presentation',
			'menu_visibility'    => '8.1 Menu visibility',
			'menu_clarity'       => '8.2 Menu clarity',
			'menu_condition'     => '8.3 Menu Condition',
			'ordering'           => '8.4 Ordering process',
			'swaps'              => '8.5 Flexibility & swaps',
			'table_basics'       => '9.1 Table basics present ?',
			'noise'              => '9.2 Noise level',
			'disruptions'        => '9.3 Disruptions observed',
			'overall_value'      => '10.1 Overall Value for Money',
			'would_return'       => '10.2 Would You Return?',
			'would_recommend'    => '10.3 Would You Recommend',
			'atmosphere'         => '10.4 Overall Atmosphere / Vibe',
			'memorable'          => '10.5 Memorable Factor',
			'food_issues'        => 'Did you experience any issues with the food?',
			'service_issues'     => 'Did you experience issues with Service',
			'images'             => 'Images',
		);
	}

	/** Private free text, by internal key. Never auto-published. */
	private static function comment_fields() {
		return array(
			'venue'         => '2.4 Venue Comments',
			'service'       => '3.8 Service Comment',
			'full_english'  => '4.15 Full English Comments',
			'fe_toast'      => '4.14 Toast Comments',
			'avocado'       => '5.11 Avocado Comments',
			'avocado_toast' => '5.9 Toast Comments',
			'menu'          => '8.6 Menu Comments',
			'final'         => '9.4 Final Comments',
		);
	}

	/**
	 * Structured tag cells: header => array( group, polarity, dish ).
	 * Only these cells become tags, by exact cell and comma-separated
	 * label; prose comments are never mined for tags.
	 *
	 * @return array
	 */
	private static function tag_fields() {
		$rows = array(
			array( '2.4A Venue Comments - Positive', 'venue', 'positive', '' ),
			array( '2.4B Venue Comments - Neutral', 'venue', 'neutral', '' ),
			array( '2.4C Venue Comments - Negative', 'venue', 'negative', '' ),
			array( '3.8A Service Comment - Positive', 'service', 'positive', '' ),
			array( '3.8B Service Comment - Neutral', 'service', 'neutral', '' ),
			array( '3.8C Service Comment - Negative', 'service', 'negative', '' ),
			array( '4.15A - Full English Positives', 'full_english', 'positive', 'full_english' ),
			array( '4.15B - Full English Neutral', 'full_english', 'neutral', 'full_english' ),
			array( '4.15C- Full English Negative', 'full_english', 'negative', 'full_english' ),
			array( '4.14A - Full English Toast Positives', 'full_english_toast', 'positive', 'full_english' ),
			array( '4.14B - Full English Toast Neutral', 'full_english_toast', 'neutral', 'full_english' ),
			array( '4.14C - Full English Toast Negative', 'full_english_toast', 'negative', 'full_english' ),
			array( '5.11A Avocado Comments Positive', 'avocado', 'positive', 'avocado_toast' ),
			array( '5.11B Avocado Comments Neutral', 'avocado', 'neutral', 'avocado_toast' ),
			array( '5.11C Avocado Comments Negative', 'avocado', 'negative', 'avocado_toast' ),
			array( '5.9A Toast Comments Positive', 'avocado_toast', 'positive', 'avocado_toast' ),
			array( '5.9B Toast Comments Neutral', 'avocado_toast', 'neutral', 'avocado_toast' ),
			array( '5.9C Toast Comments Negative', 'avocado_toast', 'negative', 'avocado_toast' ),
			array( '8.6A Menu Comments Positive', 'menu', 'positive', '' ),
			array( '8.6B Menu Comments Neutral', 'menu', 'neutral', '' ),
			array( '8.6C Menu Comments Negative', 'menu', 'negative', '' ),
			array( '9.4A Final Comments Positive', 'final', 'positive', '' ),
			array( '9.4B Final Comments Neutral', 'final', 'neutral', '' ),
			array( '9.4C Final Comments Negative', 'final', 'negative', '' ),
		);
		$out = array();
		foreach ( $rows as $row ) {
			$out[ $row[0] ] = array( 'group' => $row[1], 'polarity' => $row[2], 'dish' => $row[3] );
		}
		return $out;
	}

	/** Trim and collapse whitespace, as several headers need. */
	private static function normalise_header( $header ) {
		return trim( preg_replace( '/\s+/', ' ', (string) $header ) );
	}

	// --- Upload reading (temporary file only, never stored) ---

	/**
	 * Validate and read one upload. Returns array( 'content', 'ext' ),
	 * null when no file was supplied and $required is false, or
	 * WP_Error. The file is never moved or copied; PHP discards the
	 * temporary file at the end of the request.
	 *
	 * @param string $key      $_FILES key.
	 * @param array  $exts     Allowed extensions.
	 * @param bool   $required Whether a missing file is an error.
	 * @return array|null|WP_Error
	 */
	private static function read_upload( $key, $exts, $required = true ) {
		if ( empty( $_FILES[ $key ] ) || ! isset( $_FILES[ $key ]['error'] ) || UPLOAD_ERR_NO_FILE === (int) $_FILES[ $key ]['error'] ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated below.
			return $required ? new WP_Error( 'brc_no_file', __( 'Choose a file first.', 'breakfast-review-club' ) ) : null;
		}
		$file = $_FILES[ $key ]; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each element validated below.
		if ( UPLOAD_ERR_OK !== (int) $file['error'] || empty( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			return new WP_Error( 'brc_upload_failed', __( 'The upload did not arrive intact. Try again.', 'breakfast-review-club' ) );
		}
		$size = isset( $file['size'] ) ? (int) $file['size'] : 0;
		if ( $size <= 0 || $size > self::MAX_UPLOAD ) {
			return new WP_Error( 'brc_upload_size', __( 'The file is empty or larger than 2 MB.', 'breakfast-review-club' ) );
		}
		$name = isset( $file['name'] ) ? sanitize_file_name( wp_unslash( $file['name'] ) ) : '';
		$ext  = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, $exts, true ) ) {
			return new WP_Error( 'brc_upload_type', __( 'Only a .json or .csv historic file (and a .json fixtures file) can be uploaded here.', 'breakfast-review-club' ) );
		}
		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );
			$mime  = $finfo ? finfo_file( $finfo, $file['tmp_name'] ) : '';
			if ( $finfo ) {
				finfo_close( $finfo );
			}
			$allowed = array( 'application/json', 'text/json', 'text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel' );
			if ( $mime && ! in_array( $mime, $allowed, true ) ) {
				return new WP_Error( 'brc_upload_mime', __( 'That file does not look like JSON or CSV text.', 'breakfast-review-club' ) );
			}
		}
		$content = file_get_contents( $file['tmp_name'] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP upload temp file, read in place.
		if ( false === $content || '' === trim( $content ) ) {
			return new WP_Error( 'brc_upload_empty', __( 'The file could not be read, or is empty.', 'breakfast-review-club' ) );
		}
		return array( 'content' => $content, 'ext' => $ext );
	}

	/**
	 * Parse an uploaded historic file into raw records:
	 * array( 'reference', 'reference_assigned', 'image_count',
	 * 'values' => normalised header => string ).
	 *
	 * @param string $content File content.
	 * @param string $ext     'json' or 'csv'.
	 * @return array|WP_Error
	 */
	private static function parse_historic( $content, $ext ) {
		$content = preg_replace( '/^\xEF\xBB\xBF/', '', $content );
		$raw     = array();
		if ( 'json' === $ext ) {
			$decoded = json_decode( $content, true );
			if ( ! is_array( $decoded ) ) {
				return new WP_Error( 'brc_bad_json', __( 'That JSON could not be decoded.', 'breakfast-review-club' ) );
			}
			$list = isset( $decoded['records'] ) && is_array( $decoded['records'] ) ? $decoded['records'] : $decoded;
			foreach ( $list as $record ) {
				if ( is_array( $record ) ) {
					$raw[] = $record;
				}
			}
		} else {
			$handle = fopen( 'php://temp', 'r+' );
			fwrite( $handle, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- in-memory stream.
			rewind( $handle );
			$headers = fgetcsv( $handle, 0, ',', '"', '\\' );
			if ( ! $headers ) {
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream.
				return new WP_Error( 'brc_bad_csv', __( 'That CSV has no header row.', 'breakfast-review-club' ) );
			}
			while ( false !== ( $row = fgetcsv( $handle, 0, ',', '"', '\\' ) ) ) {
				if ( 1 === count( $row ) && ( null === $row[0] || '' === trim( (string) $row[0] ) ) ) {
					continue; // Blank line.
				}
				$record = array();
				foreach ( $headers as $i => $header ) {
					$record[ (string) $header ] = isset( $row[ $i ] ) ? $row[ $i ] : '';
				}
				$raw[] = $record;
			}
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- in-memory stream.
		}
		if ( ! $raw ) {
			return new WP_Error( 'brc_no_records', __( 'No records were found in that file.', 'breakfast-review-club' ) );
		}
		if ( count( $raw ) > self::MAX_RECORDS ) {
			return new WP_Error( 'brc_too_many', __( 'That file holds more records than this importer will take in one go.', 'breakfast-review-club' ) );
		}

		$records = array();
		foreach ( $raw as $index => $record ) {
			$source = isset( $record['form_responses'] ) && is_array( $record['form_responses'] ) ? $record['form_responses'] : $record;
			$values = array();
			foreach ( $source as $header => $value ) {
				if ( is_array( $value ) || is_object( $value ) ) {
					continue;
				}
				$values[ self::normalise_header( $header ) ] = null === $value ? '' : (string) $value;
			}
			$reference = '';
			foreach ( array( 'brc_id', 'legacy_reference', 'BRC ID', 'Legacy reference' ) as $key ) {
				if ( ! empty( $record[ $key ] ) && is_scalar( $record[ $key ] ) ) {
					$reference = (string) $record[ $key ];
					break;
				}
				if ( ! empty( $values[ $key ] ) ) {
					$reference = $values[ $key ];
					break;
				}
			}
			$assigned = false;
			if ( '' === trim( $reference ) ) {
				$reference = sprintf( 'BRC%03d', $index + 1 );
				$assigned  = true;
			}
			$records[] = array(
				'reference'          => strtoupper( trim( $reference ) ),
				'reference_assigned' => $assigned,
				'image_count'        => isset( $record['image_link_count'] ) && is_numeric( $record['image_link_count'] ) ? max( 0, (int) $record['image_link_count'] ) : null,
				'values'             => $values,
			);
		}
		return $records;
	}

	// --- Historic adapter: one raw record to normalised evidence ---

	/**
	 * A numeric answer or null. Blank is not recorded, never zero; a
	 * non-numeric or out-of-range answer is a warning and null, never
	 * clamped into looking plausible.
	 *
	 * @param string $value    Raw value.
	 * @param string $label    Field label for warnings.
	 * @param array  $warnings Warnings, by reference.
	 * @param float  $min      Lowest valid.
	 * @param float  $max      Highest valid.
	 * @return float|null
	 */
	private static function number( $value, $label, &$warnings, $min = 0, $max = 10 ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (float) $value < $min || (float) $value > $max ) {
			$warnings[] = sprintf( __( '%s is not a number in range and was left not recorded.', 'breakfast-review-club' ), $label );
			return null;
		}
		return (float) $value;
	}

	/** Yes/No answer as 'yes', 'no' or 'unknown'. */
	private static function yes_no( $value ) {
		$value = strtolower( trim( (string) $value ) );
		if ( 'yes' === $value ) {
			return 'yes';
		}
		if ( 'no' === $value ) {
			return 'no';
		}
		return 'unknown';
	}

	/**
	 * A coded answer from an exact historic map. Blank is unknown; an
	 * answer outside the historic set warns and stays unknown.
	 *
	 * @param string $value    Raw value.
	 * @param array  $map      Lowercase answer => score.
	 * @param string $label    Field label.
	 * @param array  $warnings Warnings, by reference.
	 * @return float|null
	 */
	private static function coded( $value, $map, $label, &$warnings ) {
		$key = strtolower( trim( preg_replace( '/\s+/', ' ', (string) $value ) ) );
		if ( '' === $key ) {
			return null;
		}
		if ( isset( $map[ $key ] ) ) {
			return (float) $map[ $key ];
		}
		$warnings[] = sprintf( __( '%s has an answer outside the historic set and was left not recorded; check it by hand.', 'breakfast-review-club' ), $label );
		return null;
	}

	/** Price paid: a pound sign or plain decimal; blank is not recorded. */
	private static function price( $value, $label, &$warnings ) {
		$value = trim( str_replace( array( '£', ',' ), '', (string) $value ) );
		if ( '' === $value ) {
			return null;
		}
		if ( ! is_numeric( $value ) || (float) $value < 0 || (float) $value > 1000 ) {
			$warnings[] = sprintf( __( '%s could not be read as a price and was left not recorded.', 'breakfast-review-club' ), $label );
			return null;
		}
		return round( (float) $value, 2 );
	}

	/** DD/MM/YYYY (the form) or YYYY-MM-DD, validated, or null. */
	private static function historic_date( $value ) {
		$value = trim( (string) $value );
		if ( preg_match( '#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m ) ) {
			list( $day, $month, $year ) = array( (int) $m[1], (int) $m[2], (int) $m[3] );
		} elseif ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			list( $year, $month, $day ) = array( (int) $m[1], (int) $m[2], (int) $m[3] );
		} else {
			return null;
		}
		return checkdate( $month, $day, $year ) ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : null;
	}

	/**
	 * Postcode case and spacing where complete. A partial postcode is
	 * kept as recorded and warned about; a pin is never guessed.
	 *
	 * @return array array( postcode, complete bool )
	 */
	private static function postcode( $value ) {
		$compact = strtoupper( preg_replace( '/\s+/', '', trim( (string) $value ) ) );
		if ( preg_match( '/^[A-Z]{1,2}\d[A-Z\d]?\d[A-Z]{2}$/', $compact ) ) {
			return array( substr( $compact, 0, -3 ) . ' ' . substr( $compact, -3 ), true );
		}
		return array( strtoupper( trim( preg_replace( '/\s+/', ' ', (string) $value ) ) ), false );
	}

	/**
	 * Issue codes by exact code. The form stored "CODE - label" items
	 * separated by commas that also occur inside labels, so codes are
	 * matched where a code is followed by " -", with a bare code list
	 * as a fallback. Blank is question-absent; NONE is explicitly none.
	 *
	 * @param string $value Raw answer.
	 * @param string $group 'food' or 'service'.
	 * @return array array( 'codes' => string[], 'recorded' => bool )
	 */
	private static function issue_codes( $value, $group ) {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return array( 'codes' => array(), 'recorded' => false );
		}
		$known = 'food' === $group ? array( 'FO', 'OF', 'UC', 'OC', 'QI', 'PF' ) : array( 'ARG', 'RU', 'GOS', 'NA', 'NR' );
		if ( preg_match( '/\bNONE\b/i', $value ) && ! preg_match( '/\b(' . implode( '|', $known ) . ')\s*-/', $value ) ) {
			return array( 'codes' => array(), 'recorded' => true );
		}
		$codes = array();
		if ( preg_match_all( '/\b(' . implode( '|', $known ) . ')\s*-/', $value, $m ) ) {
			$codes = $m[1];
		} else {
			foreach ( preg_split( '/[\s,;]+/', strtoupper( $value ) ) as $token ) {
				if ( in_array( $token, $known, true ) ) {
					$codes[] = $token;
				}
			}
		}
		return array( 'codes' => array_values( array_unique( $codes ) ), 'recorded' => true );
	}

	/**
	 * Normalise one raw record into venue, visit, dishes, drink, shared
	 * inputs, practical observations and tags, with every warning a
	 * human needs. Pure apart from sanitising: no database, so a dry
	 * run and an import see exactly the same evidence.
	 *
	 * @param array $record Raw record from parse_historic().
	 * @return array
	 */
	private static function normalise_record( $record ) {
		$values   = $record['values'];
		$fields   = self::fields();
		$warnings = array();
		$errors   = array();
		$get      = function ( $key ) use ( $values, $fields ) {
			return isset( $fields[ $key ], $values[ $fields[ $key ] ] ) ? trim( (string) $values[ $fields[ $key ] ] ) : '';
		};
		$score    = function ( $key, $label ) use ( $get, &$warnings ) {
			return self::number( $get( $key ), $label, $warnings );
		};

		$reference = $record['reference'];
		if ( ! preg_match( '/^[A-Z0-9][A-Z0-9-]{0,39}$/', $reference ) ) {
			$errors[] = __( 'The legacy reference is missing or not a plain code.', 'breakfast-review-club' );
		}
		if ( ! empty( $record['reference_assigned'] ) ) {
			$warnings[] = __( 'No reference column in the file: the reference was assigned by row order. Check the order before importing.', 'breakfast-review-club' );
		}
		$name = sanitize_text_field( $get( 'venue_name' ) );
		if ( '' === $name ) {
			$errors[] = __( 'No venue name.', 'breakfast-review-club' );
		}
		$date = self::historic_date( $get( 'visit_date' ) );
		if ( ! $date ) {
			$errors[] = __( 'The visit date is missing or not DD/MM/YYYY. The submission timestamp is never used as the visit date.', 'breakfast-review-club' );
		}

		// Venue. Fragments stay fragments, with warnings, until a human
		// completes them; nothing is geocoded or guessed.
		list( $postcode, $postcode_complete ) = self::postcode( $get( 'postcode' ) );
		if ( ! $postcode_complete ) {
			$warnings[] = __( 'Postcode is partial or missing: complete it by hand before confirming a pin.', 'breakfast-review-club' );
		}
		if ( '' === $get( 'address' ) || ! preg_match( '/\d/', $get( 'address' ) ) ) {
			$warnings[] = __( 'Address looks like a fragment: check it by hand.', 'breakfast-review-club' );
		}
		$phone = sanitize_text_field( $get( 'phone' ) );
		if ( '' !== $phone && strlen( preg_replace( '/\D/', '', $phone ) ) < 10 ) {
			$warnings[] = __( 'Telephone looks incomplete.', 'breakfast-review-club' );
		}
		$website_raw = sanitize_text_field( $get( 'website' ) );
		$website     = '';
		if ( '' !== $website_raw ) {
			if ( preg_match( '#^https?://#i', $website_raw ) ) {
				$website = esc_url_raw( $website_raw );
			} else {
				$warnings[] = __( 'Website was recorded without a scheme: it is kept in the admin notes for a manual check, not published as a link.', 'breakfast-review-club' );
			}
		}
		$venue = array(
			'name'      => $name,
			'status'    => 'draft',
			'address_1' => sanitize_text_field( $get( 'address' ) ),
			'town'      => sanitize_text_field( $get( 'town' ) ),
			'county'    => sanitize_text_field( $get( 'county' ) ),
			'postcode'  => $postcode,
			'phone'     => $phone,
			'website'   => $website,
		);

		// Full English. Component 0 is ambiguous historic evidence:
		// not rated/served, not covered, raw value kept.
		$components = array();
		$zero       = array();
		foreach ( array( 'sausage', 'bacon', 'eggs', 'beans', 'mushroom', 'tomato', 'hash_brown' ) as $code ) {
			$rating = $score( $code, ucwords( str_replace( '_', ' ', $code ) ) );
			if ( null === $rating ) {
				$components[ $code ] = array( 'state' => 'unknown', 'score' => null );
			} elseif ( 0.0 === $rating ) {
				$components[ $code ] = array( 'state' => 'not_offered', 'score' => null, 'historic_raw' => 0, 'historic_note' => '0 on the old form: not rated/served; not offered, sold out, declined or swapped cannot be told apart' );
				$zero[]              = $code;
			} else {
				$components[ $code ] = array( 'state' => 'served', 'score' => $rating );
			}
		}
		if ( $zero ) {
			$warnings[] = sprintf( __( 'Components rated 0 (%s): treated as not rated/served and not covered. Sense-check before publishing.', 'breakfast-review-club' ), implode( ', ', $zero ) );
		}
		$fe_toast = $score( 'fe_toast', __( 'Toast rating', 'breakfast-review-club' ) );
		if ( 0.0 === $fe_toast ) {
			$warnings[] = __( 'Toast rated 0: scored 0 for the toast element. Sense-check whether bread was served instead.', 'breakfast-review-club' );
		}
		$butter      = self::number( $get( 'butter' ), __( 'Butter', 'breakfast-review-club' ), $warnings, 0, 5 );
		$condiments  = array();
		foreach ( array( 'salt', 'pepper', 'sugar', 'ketchup', 'brown_sauce', 'hot_sauce', 'vinegar' ) as $code ) {
			$condiments[ $code ] = self::yes_no( $get( $code ) );
		}
		$fe_price = self::price( $get( 'fe_price' ), __( 'Full English price', 'breakfast-review-club' ), $warnings );
		if ( null === $fe_price ) {
			$warnings[] = __( 'No Full English price recorded.', 'breakfast-review-club' );
		}
		$full_english = array(
			'dish_type'    => 'full_english',
			'availability' => 'ordered',
			'price'        => $fe_price,
			'template'     => array(
				'availability'   => 'ordered',
				'components'     => $components,
				'toast_table'    => array(
					'toast'      => $fe_toast,
					'butter'     => null === $butter ? null : $butter * 2,
					'condiments' => $condiments,
				),
				'toast_quantity' => self::number( $get( 'toast_quantity' ), __( 'Quantity of toast', 'breakfast-review-club' ), $warnings, 0, 20 ),
				'toast_variants' => sanitize_text_field( $get( 'fe_toast_variants' ) ),
			),
		);

		// Avocado on toast. Not available is a dated fact with no score
		// and no penalty; placeholders are discarded, not stored.
		$avail_raw     = $get( 'avocado_avail' );
		$avocado_price = self::price( $get( 'avocado_price' ), __( 'Avocado price', 'breakfast-review-club' ), $warnings );
		$avo_ratings   = array(
			'avocado'  => $score( 'avocado', __( 'Avocado rating', 'breakfast-review-club' ) ),
			'egg'      => $score( 'avocado_egg', __( 'Avocado egg rating', 'breakfast-review-club' ) ),
			'toast'    => $score( 'avocado_toast', __( 'Avocado toast rating', 'breakfast-review-club' ) ),
			'assembly' => $score( 'avocado_assembly', __( 'Assembly and balance', 'breakfast-review-club' ) ),
		);
		$has_yes = (bool) preg_match( '/\byes\b/i', $avail_raw );
		$has_no  = (bool) preg_match( '/\bno\b/i', $avail_raw );
		$real    = ( null !== $avocado_price && $avocado_price > 0 );
		foreach ( $avo_ratings as $rating ) {
			$real = $real || ( null !== $rating && $rating > 1 );
		}
		if ( $has_yes && $has_no ) {
			$availability = $real ? 'ordered' : 'not_available';
			$warnings[]   = $real
				? __( 'Avocado availability says both yes and no, but a price or real ratings show the dish was had: treated as ordered.', 'breakfast-review-club' )
				: __( 'Avocado availability says both yes and no, with no price or real ratings: treated as not available. Check by hand.', 'breakfast-review-club' );
		} elseif ( $has_no ) {
			$availability = 'not_available';
		} elseif ( $has_yes ) {
			$availability = 'ordered';
		} else {
			$availability = $real ? 'ordered' : 'unknown';
			$warnings[]   = __( 'Avocado availability was not recorded clearly.', 'breakfast-review-club' );
		}
		$avocado_value = null;
		if ( 'ordered' === $availability ) {
			$egg_qty = self::number( $get( 'avocado_egg_qty' ), __( 'Avocado egg quantity', 'breakfast-review-club' ), $warnings, 0, 20 );
			if ( null === $avo_ratings['toast'] ) {
				$warnings[] = __( 'No avocado toast rating: the question was not asked yet, so it is excluded and re-normalised.', 'breakfast-review-club' );
			}
			$avocado_value = $score( 'avocado_value', __( 'Avocado value', 'breakfast-review-club' ) );
			$avocado       = array(
				'dish_type'    => 'avocado_toast',
				'availability' => 'ordered',
				'price'        => $avocado_price,
				'template'     => array(
					'availability'   => 'ordered',
					'avocado'        => $avo_ratings['avocado'],
					'egg'            => $avo_ratings['egg'],
					'toast'          => $avo_ratings['toast'],
					'assembly'       => $avo_ratings['assembly'],
					// Historic portion proxy only: egg quantity capped at two.
					'portion'        => ( null === $egg_qty || $egg_qty <= 0 ) ? null : min( $egg_qty, 2 ) / 2 * 10,
					'egg_qty'        => $egg_qty,
					'toast_variants' => sanitize_text_field( $get( 'avocado_variants' ) ),
				),
			);
		} else {
			$warnings[] = __( 'Avocado on toast not available on this visit: no score and no penalty; placeholder ratings and any 0 price were discarded.', 'breakfast-review-club' );
			$avocado    = array(
				'dish_type'    => 'avocado_toast',
				'availability' => $availability,
				'price'        => null,
				'template'     => array( 'availability' => $availability ),
			);
		}

		// Shared coffee. Milk and tea free text stays unscored evidence
		// in the drink options; it is not coded into practical facts
		// without a human review.
		$coffee_ordered = 'yes' === self::yes_no( $get( 'coffee_ordered' ) );
		$drink          = array(
			'drink_type'     => 'coffee',
			'ordered_status' => $coffee_ordered ? 'ordered' : ( 'no' === self::yes_no( $get( 'coffee_ordered' ) ) ? 'not_ordered' : 'unknown' ),
			'quality'        => $coffee_ordered ? $score( 'coffee_quality', __( 'Coffee quality', 'breakfast-review-club' ) ) : null,
			'presentation'   => $coffee_ordered ? $score( 'coffee_cup', __( 'Cup and presentation', 'breakfast-review-club' ) ) : null,
			'options'        => array(
				'milk_options' => sanitize_text_field( $get( 'milk_options' ) ),
				'tea_options'  => sanitize_text_field( $get( 'tea_options' ) ),
			),
		);

		// Service and comfort, counted once for the joint visit.
		$visibility = self::number( $get( 'menu_visibility' ), __( 'Menu visibility', 'breakfast-review-club' ), $warnings, 0, 5 );
		$service    = array(
			'helpfulness' => $score( 'helpfulness', __( 'Staff helpfulness', 'breakfast-review-club' ) ),
			'attitude'    => $score( 'attitude', __( 'Staff attitude', 'breakfast-review-club' ) ),
			'speed'       => array(
				'seated' => $score( 'speed_seated', __( 'Speed to get seated', 'breakfast-review-club' ) ),
				'order'  => $score( 'speed_order', __( 'Speed to take order', 'breakfast-review-club' ) ),
				'food'   => $score( 'speed_food', __( 'Speed to receive food', 'breakfast-review-club' ) ),
				'bill'   => $score( 'speed_bill', __( 'Speed to settle bill', 'breakfast-review-club' ) ),
			),
			'menu'        => array(
				'ordering_process' => $score( 'ordering', __( 'Ordering process', 'breakfast-review-club' ) ),
				'clarity'          => $score( 'menu_clarity', __( 'Menu clarity', 'breakfast-review-club' ) ),
				'visibility'       => null === $visibility ? null : $visibility * 2,
				'condition'        => self::coded( $get( 'menu_condition' ), array( 'clean' => 10, 'online' => 8, 'sticky' => 3 ), __( 'Menu condition', 'breakfast-review-club' ), $warnings ),
				'flexibility'      => self::coded( $get( 'swaps' ), array( 'yes' => 10, 'yes but at a cost' => 5, 'at a cost' => 5, 'no' => 0 ), __( 'Flexibility and swaps', 'breakfast-review-club' ), $warnings ),
			),
		);
		$noise_raw = self::number( $get( 'noise' ), __( 'Noise level', 'breakfast-review-club' ), $warnings, 1, 5 );
		$comfort   = array(
			'atmosphere'       => $score( 'atmosphere', __( 'Atmosphere', 'breakfast-review-club' ) ),
			'noise_raw'        => null === $noise_raw ? null : (int) $noise_raw,
			'first_impression' => $score( 'first_impression', __( 'First impression', 'breakfast-review-club' ) ),
			'disruption_free'  => self::disruption_score( $get( 'disruptions' ), $warnings ),
			'table_basics'     => self::coded( $get( 'table_basics' ), array( 'yes' => 10, 'no' => 0 ), __( 'Table basics', 'breakfast-review-club' ), $warnings ),
		);

		$food_issues    = self::issue_codes( $get( 'food_issues' ), 'food' );
		$service_issues = self::issue_codes( $get( 'service_issues' ), 'service' );
		if ( ! $food_issues['recorded'] && ! $service_issues['recorded'] ) {
			$warnings[] = __( 'Issue questions were not on the form yet: no penalty, but not evidence that nothing happened.', 'breakfast-review-club' );
		}
		$issues = array(
			'food'             => $food_issues['codes'],
			'service'          => $service_issues['codes'],
			'food_recorded'    => $food_issues['recorded'],
			'service_recorded' => $service_issues['recorded'],
		);
		if ( class_exists( 'BRC_Scoring' ) && BRC_Scoring::has_serious( $issues ) ) {
			$warnings[] = __( 'Serious issue codes: a moderator and an editorial pass are required before publication.', 'breakfast-review-club' );
		} elseif ( $issues['food'] || $issues['service'] ) {
			$warnings[] = __( 'Issue codes recorded: check the private comments in the editorial pass.', 'breakfast-review-club' );
		}

		$comments = array();
		foreach ( self::comment_fields() as $key => $header ) {
			$text = isset( $values[ $header ] ) ? sanitize_textarea_field( trim( (string) $values[ $header ] ) ) : '';
			if ( '' !== $text ) {
				$comments[ $key ] = $text;
			}
		}
		if ( $comments ) {
			$warnings[] = __( 'Private comments present: stored privately only, never auto-published or exported.', 'breakfast-review-club' );
		}

		// Photos are never bundled or fetched. Only a count is kept,
		// from the record or from an "[N ... omitted]" note; any link
		// in an uploaded file is counted and then discarded.
		$photo_count = $record['image_count'];
		if ( null === $photo_count ) {
			$images      = $get( 'images' );
			$photo_count = 0;
			if ( preg_match( '/^\[\s*(\d+)\b/', $images, $m ) ) {
				$photo_count = (int) $m[1];
			} elseif ( '' !== $images ) {
				$photo_count = max( 1, (int) preg_match_all( '#https?://#i', $images ) );
			}
		}
		if ( $photo_count > 0 ) {
			$warnings[] = sprintf( __( '%d historic photo(s) noted. Photos are not imported here: upload the files to the Media Library and attach them by ID at the publication gate.', 'breakfast-review-club' ), $photo_count );
		}

		$tags = array();
		foreach ( self::tag_fields() as $header => $meta ) {
			if ( empty( $values[ $header ] ) ) {
				continue;
			}
			foreach ( explode( ',', (string) $values[ $header ] ) as $label ) {
				$label = sanitize_text_field( trim( $label ) );
				if ( '' !== $label ) {
					$tags[] = $meta + array( 'label' => $label );
				}
			}
		}

		// Dated practical observations. Historic wheelchair yes/no is
		// its own fact code, never a detailed access claim.
		$facts      = array();
		$wheelchair = self::yes_no( $get( 'wheelchair' ) );
		if ( 'unknown' !== $wheelchair ) {
			$facts[] = array( 'fact_code' => 'wheelchair_access_historic', 'fact_value' => $wheelchair, 'note' => 'Historic old-form yes/no observation; detailed access not reconfirmed.' );
		}
		if ( null !== $noise_raw ) {
			$facts[] = array( 'fact_code' => 'noise', 'fact_value' => (string) (int) $noise_raw );
		}
		$facts[]      = array( 'fact_code' => 'full_english_availability', 'fact_value' => 'available' );
		$facts[]      = array( 'fact_code' => 'avocado_availability', 'fact_value' => 'ordered' === $availability ? 'available' : ( 'not_available' === $availability ? 'not_available' : 'unknown' ) );
		$service_type = sanitize_text_field( $get( 'service_type' ) );
		$type_map     = array( 'waited' => 'table', 'queue and order' => 'counter', 'self' => 'counter' );
		$type_key     = strtolower( trim( $service_type ) );
		if ( isset( $type_map[ $type_key ] ) ) {
			$facts[] = array( 'fact_code' => 'service_type', 'fact_value' => $type_map[ $type_key ], 'value_detail' => $service_type );
		} elseif ( '' !== $service_type ) {
			$warnings[] = __( 'Service type is outside the historic set: kept on the visit, not coded as a fact.', 'breakfast-review-club' );
		}

		$shared = array(
			'service'  => $service,
			'comfort'  => $comfort,
			'value'    => array(
				'dishes'  => array(
					'full_english'  => $score( 'fe_value', __( 'Full English value', 'breakfast-review-club' ) ),
					'avocado_toast' => $avocado_value,
				),
				'overall' => $score( 'overall_value', __( 'Overall value', 'breakfast-review-club' ) ),
			),
			'issues'   => $issues,
			'signals'  => array(
				'would_return'    => $score( 'would_return', __( 'Would you return', 'breakfast-review-club' ) ),
				'would_recommend' => $score( 'would_recommend', __( 'Would you recommend', 'breakfast-review-club' ) ),
				'memorable'       => $score( 'memorable', __( 'Memorable factor', 'breakfast-review-club' ) ),
			),
			'drink'    => array( 'drink_type' => 'coffee', 'ordered_status' => $drink['ordered_status'], 'options' => $drink['options'] ),
			// Private until an editorial pass. BRC_Data excludes the
			// comment from scoring, narratives and aggregates.
			'comment'  => isset( $comments['final'] ) ? $comments['final'] : '',
			'comments' => $comments,
			'audit'    => array(
				'legacy_reference'      => $reference,
				'submission_timestamp'  => sanitize_text_field( $get( 'timestamp' ) ),
				'ease_of_finding'       => $score( 'ease_of_finding', __( 'Ease of finding', 'breakfast-review-club' ) ),
				'disruptions_raw'       => sanitize_text_field( $get( 'disruptions' ) ),
				'menu_condition_raw'    => sanitize_text_field( $get( 'menu_condition' ) ),
				'swaps_raw'             => sanitize_text_field( $get( 'swaps' ) ),
				'avocado_availability_raw' => sanitize_text_field( $avail_raw ),
				'fe_included_as_standard' => sanitize_textarea_field( $get( 'fe_included' ) ),
				'website_as_recorded'   => $website_raw,
				'historic_photo_count'  => $photo_count,
				'photo_note'            => $photo_count > 0 ? 'Historic photos exist outside the plugin; attach moderated Media Library files separately.' : 'No historic photos noted.',
			),
		);

		return array(
			'reference'   => $reference,
			'venue'       => $venue,
			'visit_date'  => $date,
			'service_type' => $service_type,
			'dishes'      => array( $full_english, $avocado ),
			'drink'       => $drink,
			'shared'      => $shared,
			'facts'       => $facts,
			'tags'        => $tags,
			'photo_count' => $photo_count,
			'website_raw' => $website_raw,
			'warnings'    => $warnings,
			'errors'      => $errors,
		);
	}

	/**
	 * Historic disruption mapping, by the answers the old form actually
	 * holds: None 10; plates dropped alone 7; missing cutlery/napkins
	 * 6; the combined excessive noise, plates and arguing answer 1.
	 * Anything else is unknown with a warning, not an invented tariff.
	 *
	 * @param string $value    Raw answer.
	 * @param array  $warnings Warnings, by reference.
	 * @return float|null
	 */
	private static function disruption_score( $value, &$warnings ) {
		$key = strtolower( trim( preg_replace( '/\s+/', ' ', (string) $value ) ) );
		if ( '' === $key ) {
			return null;
		}
		if ( 'none' === $key ) {
			return 10.0;
		}
		$parts = array_filter( array_map( 'trim', explode( ',', $key ) ) );
		sort( $parts );
		$joined = implode( '|', $parts );
		$known  = array(
			'plates dropped'                                            => 7.0,
			'missing cutlery|missing napkins'                           => 6.0,
			'missing cutlery'                                           => 6.0,
			'missing napkins'                                           => 6.0,
			'excessive noise (ac / kitchen)|plates dropped|staff arguing' => 1.0,
		);
		if ( isset( $known[ $joined ] ) ) {
			return $known[ $joined ];
		}
		$warnings[] = __( 'Disruptions has a combination outside the historic mapping and was left not recorded; check it by hand.', 'breakfast-review-club' );
		return null;
	}

	/** The BRC_Scoring::calculate_legacy() input for a normalised record. */
	private static function score_input( $record ) {
		$dishes = array();
		foreach ( $record['dishes'] as $dish ) {
			$dishes[] = array( 'dish_type' => $dish['dish_type'], 'dish' => $dish['template'] );
		}
		$settings = class_exists( 'BRC_Data' ) ? BRC_Data::settings() : array();
		return array(
			'dishes'  => $dishes,
			'drink'   => array(
				'ordered'      => 'ordered' === $record['drink']['ordered_status'],
				'quality'      => $record['drink']['quality'],
				'presentation' => $record['drink']['presentation'],
			),
			'service' => $record['shared']['service'],
			'comfort' => $record['shared']['comfort'],
			'value'   => $record['shared']['value'],
			'issues'  => array( 'food' => $record['shared']['issues']['food'], 'service' => $record['shared']['issues']['service'] ),
			'signals' => $record['shared']['signals'],
			'minimum_dish_weight_percent' => isset( $settings['scoring']['minimum_dish_weight_percent'] ) ? $settings['scoring']['minimum_dish_weight_percent'] : 50,
		);
	}

	// --- Optional private fixtures comparison (admin screen only) ---

	/**
	 * Parse an optional fixtures JSON: an object with a "historic"
	 * list, or a bare list, each case carrying "id" (or brc_id /
	 * legacy_reference) and "expected_unrounded". Expected values are
	 * compared on screen and never stored.
	 *
	 * @param string $content File content.
	 * @return array|WP_Error Reference => expected values.
	 */
	private static function parse_fixtures( $content ) {
		$decoded = json_decode( preg_replace( '/^\xEF\xBB\xBF/', '', $content ), true );
		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'brc_bad_fixtures', __( 'The fixtures JSON could not be decoded.', 'breakfast-review-club' ) );
		}
		$list = isset( $decoded['historic'] ) && is_array( $decoded['historic'] ) ? $decoded['historic']
			: ( isset( $decoded['records'] ) && is_array( $decoded['records'] ) ? $decoded['records'] : $decoded );
		$out  = array();
		foreach ( $list as $case ) {
			if ( ! is_array( $case ) ) {
				continue;
			}
			$reference = '';
			foreach ( array( 'id', 'brc_id', 'legacy_reference' ) as $key ) {
				if ( ! empty( $case[ $key ] ) && is_scalar( $case[ $key ] ) ) {
					$reference = strtoupper( trim( (string) $case[ $key ] ) );
					break;
				}
			}
			$expected = isset( $case['expected_unrounded'] ) && is_array( $case['expected_unrounded'] ) ? $case['expected_unrounded']
				: ( isset( $case['expected'] ) && is_array( $case['expected'] ) ? $case['expected'] : null );
			if ( '' !== $reference && is_array( $expected ) ) {
				$out[ $reference ] = $expected;
			}
		}
		return $out ? $out : new WP_Error( 'brc_no_fixtures', __( 'No fixture cases with an id and expected values were found.', 'breakfast-review-club' ) );
	}

	/**
	 * Flatten a scoring result into the fixture vocabulary, including
	 * breakdown values where the engine exposes them.
	 *
	 * @param array $result BRC_Scoring result.
	 * @return array
	 */
	private static function comparable( $result ) {
		$out = array(
			'headline'        => isset( $result['headline'] ) ? $result['headline'] : null,
			'breakfast'       => isset( $result['breakfast'] ) ? $result['breakfast'] : null,
			'service'         => isset( $result['service'] ) ? $result['service'] : null,
			'comfort'         => isset( $result['comfort'] ) ? $result['comfort'] : null,
			'value'           => isset( $result['value'] ) ? $result['value'] : null,
			'coffee'          => isset( $result['drink'] ) ? $result['drink'] : null,
			'drink'           => isset( $result['drink'] ) ? $result['drink'] : null,
			'food_penalty'    => isset( $result['penalties']['food'] ) ? $result['penalties']['food'] : null,
			'service_penalty' => isset( $result['penalties']['service'] ) ? $result['penalties']['service'] : null,
			'fe'              => null,
			'full_english'    => null,
			'avocado'         => null,
			'avocado_toast'   => null,
		);
		foreach ( isset( $result['dishes'] ) && is_array( $result['dishes'] ) ? $result['dishes'] : array() as $dish ) {
			if ( 'full_english' === $dish['dish_type'] ) {
				$out['fe'] = $out['full_english'] = $dish['score'];
			}
			if ( 'avocado_toast' === $dish['dish_type'] ) {
				$out['avocado'] = $out['avocado_toast'] = $dish['score'];
			}
		}
		$breakdown                = isset( $result['breakdown'] ) && is_array( $result['breakdown'] ) ? $result['breakdown'] : array();
		$out['breakfast_pre']     = isset( $breakdown['breakfast_before_penalty'] ) ? $breakdown['breakfast_before_penalty'] : null;
		$out['service_pre']       = isset( $breakdown['service_before_penalty'] ) ? $breakdown['service_before_penalty'] : null;
		$service                  = isset( $breakdown['service'] ) && is_array( $breakdown['service'] ) ? $breakdown['service'] : array();
		$out['staff']             = isset( $service['staff'] ) ? $service['staff'] : null;
		$out['speed']             = isset( $service['speed'] ) ? $service['speed'] : null;
		$out['menu']              = isset( $service['menu_ordering'] ) ? $service['menu_ordering'] : null;
		foreach ( isset( $breakdown['dish'] ) && is_array( $breakdown['dish'] ) ? $breakdown['dish'] : array() as $entry ) {
			if ( isset( $entry['dish_type'], $entry['breakdown'] ) && 'full_english' === $entry['dish_type'] ) {
				$fe                     = $entry['breakdown'];
				$out['quality']         = isset( $fe['component_quality'] ) ? $fe['component_quality'] : null;
				$out['coverage']        = isset( $fe['coverage'] ) ? $fe['coverage'] : null;
				$out['toast_table']     = isset( $fe['toast_table'] ) ? $fe['toast_table'] : null;
				$out['condiment_score'] = isset( $fe['toast_table_parts']['condiments'] ) ? $fe['toast_table_parts']['condiments'] : null;
			}
		}
		return $out;
	}

	/**
	 * Compare computed records with fixtures by legacy reference.
	 * Returns counts and the differences only; shown in admin, stored
	 * nowhere.
	 *
	 * @param array $records  Normalised records with 'result'.
	 * @param array $fixtures Reference => expected.
	 * @return array
	 */
	private static function compare_fixtures( $records, $fixtures ) {
		$report = array( 'cases' => 0, 'values' => 0, 'matched' => 0, 'differences' => array(), 'missing' => array() );
		foreach ( $records as $record ) {
			if ( ! isset( $fixtures[ $record['reference'] ] ) ) {
				$report['missing'][] = $record['reference'];
				continue;
			}
			$report['cases']++;
			$actual = self::comparable( $record['result'] );
			foreach ( $fixtures[ $record['reference'] ] as $key => $expected ) {
				if ( ! array_key_exists( $key, $actual ) || ( null !== $expected && ! is_numeric( $expected ) ) ) {
					continue;
				}
				$report['values']++;
				$got = $actual[ $key ];
				$ok  = ( null === $expected && null === $got )
					|| ( null !== $expected && null !== $got && abs( (float) $expected - (float) $got ) <= 0.000001 );
				if ( $ok ) {
					$report['matched']++;
				} else {
					$report['differences'][] = array( 'reference' => $record['reference'], 'key' => $key, 'expected' => $expected, 'actual' => $got );
				}
			}
		}
		return $report;
	}

	// --- Idempotent import ---

	/** Existing visit row for a legacy reference, or null. */
	private static function visit_by_reference( $reference ) {
		global $wpdb;
		$table = BRC_DB::table( 'brc_visits' );
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE legacy_reference = %s", $reference ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $row ? $row : null;
	}

	/**
	 * What would happen to one record: create, skip, update or error.
	 * An existing reference is never duplicated; a published visit or a
	 * non-draft venue is never overwritten; updating a draft needs the
	 * explicit checkbox.
	 *
	 * @param array $record Normalised record.
	 * @param bool  $update Update-existing-drafts checkbox.
	 * @return array array( action, reason, visit|null, venue|null )
	 */
	private static function plan( $record, $update ) {
		if ( $record['errors'] ) {
			return array( 'action' => 'error', 'reason' => implode( ' ', $record['errors'] ), 'visit' => null, 'venue' => null );
		}
		$visit = self::visit_by_reference( $record['reference'] );
		if ( ! $visit ) {
			return array( 'action' => 'create', 'reason' => '', 'visit' => null, 'venue' => null );
		}
		$venue = BRC_Data::get_venue( (int) $visit['venue_id'], false );
		if ( 'draft' !== $visit['status'] || ! $venue || 'draft' !== $venue['status'] ) {
			return array( 'action' => 'skip', 'reason' => __( 'Already imported and no longer a plain draft: never overwritten.', 'breakfast-review-club' ), 'visit' => $visit, 'venue' => $venue );
		}
		if ( ! $update ) {
			return array( 'action' => 'skip', 'reason' => __( 'Already imported as a draft. Tick "update existing drafts" to replace its visit evidence.', 'breakfast-review-club' ), 'visit' => $visit, 'venue' => $venue );
		}
		return array( 'action' => 'update', 'reason' => __( 'Draft visit evidence will be replaced; venue manual clean-up, pin and gate checks are preserved.', 'breakfast-review-club' ), 'visit' => $visit, 'venue' => $venue );
	}

	/**
	 * Write one record as a draft venue (new records only), one legacy
	 * joint visit, dish and drink observations, pending practical
	 * observations and tag links, then recalculate through BRC_Data.
	 * Nothing here can publish anything.
	 *
	 * @param array $record Normalised record.
	 * @param array $plan   Plan from plan().
	 * @return true|WP_Error
	 */
	private static function import_record( $record, $plan ) {
		global $wpdb;
		$now = BRC_Data::now();
		$wpdb->query( 'START TRANSACTION' );
		$fail = function ( $message ) use ( $wpdb ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'brc_import_failed', $message );
		};

		if ( 'create' === $plan['action'] ) {
			$notes = sprintf( __( 'Historic import %s. Draft and private until the publication gate: pin, editorial check and photos.', 'breakfast-review-club' ), $record['reference'] );
			if ( '' !== $record['website_raw'] && '' === $record['venue']['website'] ) {
				$notes .= ' ' . sprintf( __( 'Website as recorded, needs a manual check before use: %s', 'breakfast-review-club' ), $record['website_raw'] );
			}
			$venue_id = BRC_Data::save_venue( $record['venue'] + array( 'admin_notes' => $notes ), get_current_user_id() );
			if ( is_wp_error( $venue_id ) ) {
				return $fail( $venue_id->get_error_message() );
			}
			$visit_id = self::write_row(
				BRC_DB::table( 'brc_visits' ),
				array(
					'venue_id'         => (int) $venue_id,
					'visit_date'       => $record['visit_date'],
					'visit_time'       => null,
					'time_label'       => '',
					'visit_type'       => 'legacy_joint',
					'status'           => 'draft',
					'service_type'     => $record['service_type'],
					'party_size'       => null, // Not recorded; never invented.
					'legacy_reference' => $record['reference'],
					'shared_inputs'    => BRC_Data::encode( $record['shared'] ),
					'created_by'       => get_current_user_id(),
					'created_at'       => $now,
					'updated_at'       => $now,
				)
			);
			if ( ! $visit_id ) {
				return $fail( __( 'The legacy visit could not be created.', 'breakfast-review-club' ) );
			}
		} else {
			$venue_id = (int) $plan['venue']['id'];
			$visit_id = (int) $plan['visit']['id'];
			// Fill blank venue fields only: a re-import must not wipe a
			// completed address, a confirmed pin or gate checks.
			$fill = array();
			foreach ( array( 'address_1', 'town', 'county', 'postcode', 'phone', 'website' ) as $key ) {
				if ( empty( $plan['venue'][ $key ] ) && ! empty( $record['venue'][ $key ] ) ) {
					$fill[ $key ] = $record['venue'][ $key ];
				}
			}
			if ( $fill ) {
				BRC_Data::save_venue( $fill + array( 'id' => $venue_id ), get_current_user_id() );
			}
			self::write_row(
				BRC_DB::table( 'brc_visits' ),
				array(
					'visit_date'    => $record['visit_date'],
					'service_type'  => $record['service_type'],
					'shared_inputs' => BRC_Data::encode( $record['shared'] ),
					'updated_at'    => $now,
				),
				array( 'id' => $visit_id )
			);
			// Replace this visit's imported evidence, and only that.
			$dishes = BRC_DB::table( 'brc_dish_observations' );
			$old    = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM $dishes WHERE visit_id = %d AND person_review_id IS NULL", $visit_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			foreach ( (array) $old as $dish_id ) {
				$wpdb->delete( BRC_DB::table( 'brc_tag_links' ), array( 'entity_type' => 'dish_observation', 'entity_id' => (int) $dish_id ), array( '%s', '%d' ) );
			}
			$wpdb->delete( BRC_DB::table( 'brc_tag_links' ), array( 'entity_type' => 'visit', 'entity_id' => $visit_id ), array( '%s', '%d' ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $dishes WHERE visit_id = %d AND person_review_id IS NULL", $visit_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			$drinks = BRC_DB::table( 'brc_drink_observations' );
			$wpdb->query( $wpdb->prepare( "DELETE FROM $drinks WHERE visit_id = %d AND person_review_id IS NULL", $visit_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
			$wpdb->delete( BRC_DB::table( 'brc_practical_observations' ), array( 'visit_id' => $visit_id ), array( '%d' ) );
		}

		$dish_ids = array();
		foreach ( $record['dishes'] as $dish ) {
			$template = $dish['template'];
			$id       = self::write_row(
				BRC_DB::table( 'brc_dish_observations' ),
				array(
					'visit_id'         => $visit_id,
					'person_review_id' => null, // Legacy joint dish: team, not a person.
					'venue_id'         => $venue_id,
					'dish_type'        => $dish['dish_type'],
					'availability'     => $dish['availability'],
					'price'            => $dish['price'],
					'currency'         => 'GBP',
					'template_values'  => BRC_Data::encode( $template ),
					'components'       => isset( $template['components'] ) ? BRC_Data::encode( $template['components'] ) : null,
					'toast_table'      => isset( $template['toast_table'] ) ? BRC_Data::encode( $template['toast_table'] ) : null,
					'notes'            => null, // Private comments never live here.
					'created_at'       => $now,
					'updated_at'       => $now,
				)
			);
			if ( ! $id ) {
				return $fail( __( 'A dish observation could not be created.', 'breakfast-review-club' ) );
			}
			$dish_ids[ $dish['dish_type'] ] = (int) $id;
		}
		$drink_id = self::write_row(
			BRC_DB::table( 'brc_drink_observations' ),
			array(
				'visit_id'         => $visit_id,
				'person_review_id' => null,
				'venue_id'         => $venue_id,
				'drink_type'       => 'coffee',
				'ordered_status'   => $record['drink']['ordered_status'],
				'quality'          => $record['drink']['quality'],
				'presentation'     => $record['drink']['presentation'],
				'price'            => null,
				'currency'         => 'GBP',
				'options'          => BRC_Data::encode( $record['drink']['options'] ),
				'notes'            => null,
				'created_at'       => $now,
				'updated_at'       => $now,
			)
		);
		if ( ! $drink_id ) {
			return $fail( __( 'The drink observation could not be created.', 'breakfast-review-club' ) );
		}

		BRC_Data::save_observations(
			$venue_id,
			$record['facts'],
			array(
				'visit_id'          => $visit_id,
				'observed_on'       => $record['visit_date'],
				'observer_user_id'  => get_current_user_id(),
				'status'            => 'pending',
				'observation_basis' => 'observed',
			)
		);

		// Controlled tags from the structured cells only. The slug
		// carries group and polarity so the same words in two cells
		// cannot silently merge.
		foreach ( $record['tags'] as $tag ) {
			$row = BRC_Data::ensure_tag(
				substr( sanitize_title( $tag['group'] . '-' . $tag['polarity'] . '-' . $tag['label'] ), 0, 80 ),
				array( 'label' => $tag['label'], 'tag_group' => $tag['group'], 'polarity' => $tag['polarity'] )
			);
			if ( ! $row ) {
				continue;
			}
			BRC_Data::link_tags( 'visit', $visit_id, array( (int) $row['id'] ) );
			if ( ! empty( $tag['dish'] ) && isset( $dish_ids[ $tag['dish'] ] ) ) {
				BRC_Data::link_tags( 'dish_observation', $dish_ids[ $tag['dish'] ], array( (int) $row['id'] ) );
			}
		}

		$result = BRC_Data::recalculate_visit( $visit_id );
		if ( is_wp_error( $result ) ) {
			return $fail( $result->get_error_message() );
		}
		if ( 'update' === $plan['action'] && BRC_Data::get_narrative( 'visit', $visit_id ) ) {
			// Generated text follows the replaced evidence; any human
			// published text stays separate and untouched.
			BRC_Data::save_narrative( 'visit', $visit_id, array( 'regenerate' => true ) );
		}
		$wpdb->query( 'COMMIT' );
		// Reference and counts only: no comments, links or file content.
		BRC_DB::audit(
			'create' === $plan['action'] ? 'historic_imported' : 'historic_draft_updated',
			'visit',
			$visit_id,
			array( 'legacy_reference' => $record['reference'], 'photo_count' => $record['photo_count'], 'warnings' => count( $record['warnings'] ) )
		);
		return true;
	}

	/**
	 * Process an upload from the admin screen: dry run by default,
	 * import only on the explicit action. Returns a report array for
	 * the screen, or WP_Error. Nothing from the file is stored beyond
	 * an explicit import's draft records.
	 *
	 * @return array|WP_Error
	 */
	private static function process_upload() {
		$upload = self::read_upload( 'brc_historic_file', array( 'json', 'csv' ) );
		if ( is_wp_error( $upload ) ) {
			return $upload;
		}
		$raw = self::parse_historic( $upload['content'], $upload['ext'] );
		if ( is_wp_error( $raw ) ) {
			return $raw;
		}
		$mode   = isset( $_POST['brc_import_mode'] ) && 'import' === sanitize_key( wp_unslash( $_POST['brc_import_mode'] ) ) ? 'import' : 'dry_run'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the caller.
		$update = ! empty( $_POST['brc_update_drafts'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the caller.
		if ( 'import' === $mode && empty( $_POST['brc_import_confirm'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce checked by the caller.
			return new WP_Error( 'brc_not_confirmed', __( 'Importing needs the confirmation checkbox. Nothing was written; run a dry run first.', 'breakfast-review-club' ) );
		}

		$fixtures = null;
		$second   = self::read_upload( 'brc_fixtures_file', array( 'json' ), false );
		if ( is_wp_error( $second ) ) {
			return $second;
		}
		if ( $second ) {
			$fixtures = self::parse_fixtures( $second['content'] );
			if ( is_wp_error( $fixtures ) ) {
				return $fixtures;
			}
		}

		$method  = BRC_Data::active_method();
		$records = array();
		$seen    = array();
		foreach ( $raw as $one ) {
			$record = self::normalise_record( $one );
			if ( isset( $seen[ $record['reference'] ] ) ) {
				$record['errors'][] = __( 'This reference appears more than once in the file.', 'breakfast-review-club' );
			}
			$seen[ $record['reference'] ] = true;
			$record['result']              = BRC_Scoring::calculate_legacy( self::score_input( $record ), $method['config'] );
			foreach ( $record['result']['warnings'] as $code ) {
				$record['warnings'][] = sprintf( __( 'Scoring: %s', 'breakfast-review-club' ), $code );
			}
			$record['plan'] = self::plan( $record, $update );
			if ( 'create' === $record['plan']['action'] ) {
				$candidates = BRC_Data::duplicate_candidates( $record['venue']['name'], $record['venue']['postcode'] );
				if ( $candidates ) {
					$record['warnings'][] = __( 'A venue with a similar name or the same postcode already exists. The importer never merges automatically; check before importing.', 'breakfast-review-club' );
				}
			}
			$record['outcome'] = '';
			if ( 'import' === $mode && in_array( $record['plan']['action'], array( 'create', 'update' ), true ) ) {
				$done               = self::import_record( $record, $record['plan'] );
				$record['outcome']  = is_wp_error( $done ) ? $done->get_error_message() : __( 'Written as a draft.', 'breakfast-review-club' );
				$record['plan']['action'] = is_wp_error( $done ) ? 'error' : $record['plan']['action'];
			}
			$records[] = $record;
		}
		return array(
			'mode'     => $mode,
			'records'  => $records,
			'fixtures' => $fixtures ? self::compare_fixtures( $records, $fixtures ) : null,
		);
	}

	// --- Admin screen ---

	/**
	 * Import form and report, publication gate, export. The upload is
	 * handled on this screen itself so the private file never has to
	 * be parked anywhere between a dry run and its report.
	 */
	public static function page() {
		if ( ! current_user_can( 'brc_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'breakfast-review-club' ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Import / export', 'breakfast-review-club' ) . '</h1>';
		$missing = self::missing_columns();
		if ( $missing || ! class_exists( 'BRC_Data' ) || ! class_exists( 'BRC_Scoring' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html(
				sprintf(
					/* translators: %s: missing database columns. */
					__( 'Import and export are waiting for a database migration (%s) or the data and scoring modules. Nothing can be uploaded yet.', 'breakfast-review-club' ),
					$missing ? implode( ', ', $missing ) : __( 'columns present', 'breakfast-review-club' )
				)
			) . '</p></div></div>';
			return;
		}
		self::notice();

		$report = null;
		if ( isset( $_POST['brc_historic_upload'] ) ) {
			check_admin_referer( 'brc_historic_upload' );
			$report = self::process_upload();
			if ( is_wp_error( $report ) ) {
				echo '<div class="notice notice-error"><p>' . esc_html( $report->get_error_message() ) . '</p></div>';
				$report = null;
			}
		}

		echo '<h2>' . esc_html__( 'Historic import', 'breakfast-review-club' ) . '</h2>';
		echo '<p>' . esc_html__( 'Upload the private historic JSON or CSV. The file is read in place and never stored on the site; photos are not bundled, only counted. A dry run writes nothing. To import, upload the file again, choose Import and tick the confirmation. Records arrive as draft venues and draft legacy joint visits, counted once, and nothing becomes public until its venue passes the publication gate below.', 'breakfast-review-club' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data">';
		wp_nonce_field( 'brc_historic_upload' );
		echo '<table class="form-table"><tbody>';
		echo '<tr><th scope="row"><label for="brc_historic_file">' . esc_html__( 'Historic file (.json or .csv)', 'breakfast-review-club' ) . '</label></th><td><input type="file" id="brc_historic_file" name="brc_historic_file" accept=".json,.csv" required></td></tr>';
		echo '<tr><th scope="row"><label for="brc_fixtures_file">' . esc_html__( 'Fixtures JSON (optional)', 'breakfast-review-club' ) . '</label></th><td><input type="file" id="brc_fixtures_file" name="brc_fixtures_file" accept=".json"><p class="description">' . esc_html__( 'Private expected values, compared by legacy reference on this screen only and never stored.', 'breakfast-review-club' ) . '</p></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Action', 'breakfast-review-club' ) . '</th><td>';
		echo '<label><input type="radio" name="brc_import_mode" value="dry_run" checked> ' . esc_html__( 'Dry run (default, writes nothing)', 'breakfast-review-club' ) . '</label><br>';
		echo '<label><input type="radio" name="brc_import_mode" value="import"> ' . esc_html__( 'Import as drafts', 'breakfast-review-club' ) . '</label><br>';
		echo '<label><input type="checkbox" name="brc_update_drafts" value="1"> ' . esc_html__( 'Update existing drafts (same reference; published records are never overwritten, and venue clean-up, pin and gate checks are preserved)', 'breakfast-review-club' ) . '</label><br>';
		echo '<label><input type="checkbox" name="brc_import_confirm" value="1"> ' . esc_html__( 'I have seen the dry run and want these draft records written', 'breakfast-review-club' ) . '</label>';
		echo '</td></tr></tbody></table>';
		submit_button( __( 'Run', 'breakfast-review-club' ), 'primary', 'brc_historic_upload' );
		echo '</form>';

		if ( $report ) {
			self::render_report( $report );
		}
		self::render_gate();
		self::render_export();
		echo '</div>';
	}

	/** A redirect notice, from a fixed code list only. */
	private static function notice() {
		$code     = isset( $_GET['brc_notice'] ) ? sanitize_key( wp_unslash( $_GET['brc_notice'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display code only.
		$messages = array(
			'gate_saved'   => array( 'success', __( 'Gate checks saved. The venue is still a draft.', 'breakfast-review-club' ) ),
			'published'    => array( 'success', __( 'Venue and its legacy visit published.', 'breakfast-review-club' ) ),
			'gate_blocked' => array( 'error', __( 'Not published: the gate needs a confirmed pin with coordinates, the editorial check, and photos checked (or no photos acknowledged).', 'breakfast-review-club' ) ),
			'gate_error'   => array( 'error', __( 'That record could not be updated. It may no longer be a draft, or serious issue codes may need a moderator.', 'breakfast-review-club' ) ),
			'bad_media'    => array( 'error', __( 'One or more media IDs are not image attachments, so nothing was attached.', 'breakfast-review-club' ) ),
		);
		if ( isset( $messages[ $code ] ) ) {
			echo '<div class="notice notice-' . esc_attr( $messages[ $code ][0] ) . '"><p>' . esc_html( $messages[ $code ][1] ) . '</p></div>';
		}
	}

	/**
	 * Dry-run or import report: one row per record with its plan,
	 * recalculated headline and every warning. Admin screen only.
	 *
	 * @param array $report Report from process_upload().
	 */
	private static function render_report( $report ) {
		$counts = array( 'create' => 0, 'update' => 0, 'skip' => 0, 'error' => 0 );
		foreach ( $report['records'] as $record ) {
			$counts[ $record['plan']['action'] ]++;
		}
		echo '<h2>' . esc_html( 'import' === $report['mode'] ? __( 'Import report', 'breakfast-review-club' ) : __( 'Dry-run report (nothing written)', 'breakfast-review-club' ) ) . '</h2>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: records, 2: create, 3: update, 4: skip, 5: errors. */
				__( '%1$d record(s): %2$d to create, %3$d draft(s) to update, %4$d skipped, %5$d with errors.', 'breakfast-review-club' ),
				count( $report['records'] ),
				$counts['create'],
				$counts['update'],
				$counts['skip'],
				$counts['error']
			)
		) . '</p>';

		if ( $report['fixtures'] ) {
			$fixtures = $report['fixtures'];
			echo '<h3>' . esc_html__( 'Fixture comparison', 'breakfast-review-club' ) . '</h3>';
			echo '<p>' . esc_html(
				sprintf(
					/* translators: 1: matched values, 2: values compared, 3: cases. */
					__( '%1$d of %2$d expected values match across %3$d case(s), within 0.000001.', 'breakfast-review-club' ),
					$fixtures['matched'],
					$fixtures['values'],
					$fixtures['cases']
				)
			);
			if ( $fixtures['missing'] ) {
				echo ' ' . esc_html( sprintf( __( 'No fixture case for: %s.', 'breakfast-review-club' ), implode( ', ', $fixtures['missing'] ) ) );
			}
			echo '</p>';
			if ( $fixtures['differences'] ) {
				echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Reference', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Value', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Expected', 'breakfast-review-club' ) . '</th><th>' . esc_html__( 'Computed', 'breakfast-review-club' ) . '</th></tr></thead><tbody>';
				foreach ( $fixtures['differences'] as $difference ) {
					echo '<tr><td>' . esc_html( $difference['reference'] ) . '</td><td>' . esc_html( $difference['key'] ) . '</td><td>'
						. esc_html( null === $difference['expected'] ? '—' : number_format( (float) $difference['expected'], 6 ) ) . '</td><td>'
						. esc_html( null === $difference['actual'] ? '—' : number_format( (float) $difference['actual'], 6 ) ) . '</td></tr>';
				}
				echo '</tbody></table>';
			}
		}

		echo '<table class="widefat striped"><thead><tr>';
		foreach ( array( __( 'Reference', 'breakfast-review-club' ), __( 'Venue', 'breakfast-review-club' ), __( 'Visit', 'breakfast-review-club' ), __( 'Plan', 'breakfast-review-club' ), __( 'Headline', 'breakfast-review-club' ), __( 'Warnings', 'breakfast-review-club' ) ) as $heading ) {
			echo '<th>' . esc_html( $heading ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $report['records'] as $record ) {
			$headline = $record['result']['headline'];
			echo '<tr><td>' . esc_html( $record['reference'] ) . '</td>';
			echo '<td>' . esc_html( $record['venue']['name'] ) . '<br><span class="description">' . esc_html( trim( $record['venue']['town'] . ' ' . $record['venue']['postcode'] ) ) . '</span></td>';
			echo '<td>' . esc_html( $record['visit_date'] ? $record['visit_date'] : '—' ) . '</td>';
			echo '<td>' . esc_html( $record['plan']['action'] );
			if ( $record['plan']['reason'] ) {
				echo '<br><span class="description">' . esc_html( $record['plan']['reason'] ) . '</span>';
			}
			if ( $record['outcome'] ) {
				echo '<br>' . esc_html( $record['outcome'] );
			}
			echo '</td>';
			echo '<td>' . esc_html( null === $headline ? '—' : BRC_Scoring::format( $headline, 2 ) ) . '</td><td>';
			if ( $record['warnings'] ) {
				echo '<ul style="margin:0 0 0 1em;list-style:disc">';
				foreach ( $record['warnings'] as $warning ) {
					echo '<li>' . esc_html( $warning ) . '</li>';
				}
				echo '</ul>';
			} else {
				echo '—';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
	}

	/** Draft venues holding a draft legacy visit, with gate state. */
	private static function gate_rows() {
		global $wpdb;
		$venues = BRC_DB::table( 'brc_venues' );
		$visits = BRC_DB::table( 'brc_visits' );
		$rows   = $wpdb->get_results(
			"SELECT v.*, t.id AS visit_id, t.visit_date, t.legacy_reference, t.headline_score, t.shared_inputs
			 FROM $venues v INNER JOIN $visits t ON t.venue_id = v.id
			 WHERE v.status = 'draft' AND t.status = 'draft' AND t.visit_type = 'legacy_joint'
			 ORDER BY t.legacy_reference ASC, v.name ASC",
			ARRAY_A
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code, no input.
		return $rows ? $rows : array();
	}

	/**
	 * Publication gate, per venue: confirmed pin with coordinates,
	 * editorial check, and photos checked or no photos acknowledged.
	 * Historic photos are attached here by Media Library ID, as a
	 * separate manual step, and stay pending until the venue is
	 * published with the photos check ticked.
	 */
	private static function render_gate() {
		echo '<h2>' . esc_html__( 'Publication gate', 'breakfast-review-club' ) . '</h2>';
		$rows = self::gate_rows();
		if ( ! $rows ) {
			echo '<p>' . esc_html__( 'No imported draft venues are waiting. Import a historic file first, or every imported venue has already been released.', 'breakfast-review-club' ) . '</p>';
			return;
		}
		echo '<p>' . esc_html__( 'A venue goes public only with a confirmed pin, an editorial check of its private comments and issue codes, and photos checked (or no photos acknowledged). Serious issue codes also need a moderator. Check the score against the fixtures in a dry run before releasing a venue.', 'breakfast-review-club' ) . '</p>';
		foreach ( $rows as $row ) {
			$shared      = BRC_Data::decode( $row['shared_inputs'] );
			$photo_count = isset( $shared['audit']['historic_photo_count'] ) ? (int) $shared['audit']['historic_photo_count'] : 0;
			$attached    = self::attached_photos( (int) $row['visit_id'] );
			echo '<h3>' . esc_html( $row['legacy_reference'] . ' — ' . $row['name'] ) . '</h3>';
			echo '<p class="description">' . esc_html(
				trim( $row['address_1'] . ', ' . $row['town'] . ' ' . $row['postcode'], ', ' )
				. ' · ' . sprintf( __( 'visit %s', 'breakfast-review-club' ), $row['visit_date'] )
				. ' · ' . ( null === $row['headline_score'] ? __( 'no headline', 'breakfast-review-club' ) : sprintf( __( 'headline %s', 'breakfast-review-club' ), BRC_Scoring::format( (float) $row['headline_score'], 2 ) ) )
				. ' · ' . sprintf( __( '%1$d historic photo(s) noted, %2$d attached', 'breakfast-review-club' ), $photo_count, count( $attached ) )
			) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="brc_import_gate">';
			echo '<input type="hidden" name="venue_id" value="' . esc_attr( $row['id'] ) . '">';
			echo '<input type="hidden" name="visit_id" value="' . esc_attr( $row['visit_id'] ) . '">';
			wp_nonce_field( 'brc_import_gate_' . (int) $row['id'] );
			echo '<p><label>' . esc_html__( 'Latitude', 'breakfast-review-club' ) . ' <input type="text" name="latitude" value="' . esc_attr( null === $row['latitude'] ? '' : $row['latitude'] ) . '" size="12"></label> ';
			echo '<label>' . esc_html__( 'Longitude', 'breakfast-review-club' ) . ' <input type="text" name="longitude" value="' . esc_attr( null === $row['longitude'] ? '' : $row['longitude'] ) . '" size="12"></label> ';
			echo '<label><input type="checkbox" name="pin_confirmed" value="1"' . checked( ! empty( $row['pin_confirmed'] ), true, false ) . '> ' . esc_html__( 'Pin confirmed by hand (never guessed from the postcode)', 'breakfast-review-club' ) . '</label></p>';
			echo '<p><label><input type="checkbox" name="editorial_checked" value="1"' . checked( ! empty( $row['editorial_checked'] ), true, false ) . '> ' . esc_html__( 'Editorial check done: private comments and issue codes read, serious claims stay private until approved wording exists', 'breakfast-review-club' ) . '</label></p>';
			echo '<p><label>' . esc_html__( 'Attach Media Library image IDs (comma-separated, optional)', 'breakfast-review-club' ) . ' <input type="text" name="media_ids" value="" size="24"></label></p>';
			echo '<p><label><input type="checkbox" name="photos_checked" value="1"' . checked( ! empty( $row['photos_checked'] ), true, false ) . '> '
				. esc_html( $photo_count > 0 || $attached
					? __( 'Photos checked: the attached files are the moderated ones, we may use them, and location data is stripped', 'breakfast-review-club' )
					: __( 'No photos: acknowledged, publish without historic photos', 'breakfast-review-club' ) )
				. '</label></p>';
			echo '<p><button type="submit" class="button" name="gate_action" value="save">' . esc_html__( 'Save checks', 'breakfast-review-club' ) . '</button> ';
			echo '<button type="submit" class="button button-primary" name="gate_action" value="publish">' . esc_html__( 'Publish venue and legacy visit', 'breakfast-review-club' ) . '</button></p>';
			echo '</form><hr>';
		}
	}

	/** Photo rows attached to a visit. */
	private static function attached_photos( $visit_id ) {
		global $wpdb;
		$table = BRC_DB::table( 'brc_photos' );
		$rows  = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE visit_id = %d ORDER BY id ASC", absint( $visit_id ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		return $rows ? $rows : array();
	}

	/** Redirect back to this screen with a fixed notice code. */
	private static function redirect( $code ) {
		wp_safe_redirect( add_query_arg( array( 'page' => self::PAGE, 'brc_notice' => $code ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Save gate checks, attach moderated media by ID, and publish only
	 * when every gate condition holds. Publishing goes through
	 * BRC_Data::publish_visit(), so serious codes still need a
	 * moderator and pending facts publish with the visit.
	 */
	public static function handle_gate() {
		if ( ! current_user_can( 'brc_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'breakfast-review-club' ) );
		}
		$venue_id = isset( $_POST['venue_id'] ) ? absint( $_POST['venue_id'] ) : 0;
		check_admin_referer( 'brc_import_gate_' . $venue_id );
		$visit_id = isset( $_POST['visit_id'] ) ? absint( $_POST['visit_id'] ) : 0;
		$venue    = BRC_Data::get_venue( $venue_id, false );
		$visit    = BRC_Data::get_visit( $visit_id );
		if ( ! $venue || ! $visit || (int) $visit['venue_id'] !== $venue_id || 'draft' !== $venue['status'] || 'draft' !== $visit['status'] || 'legacy_joint' !== $visit['visit_type'] || self::missing_columns() ) {
			self::redirect( 'gate_error' );
		}

		// Media IDs first, all or nothing: a typo must not half-attach.
		$media_ids = array();
		if ( ! empty( $_POST['media_ids'] ) ) {
			foreach ( preg_split( '/[\s,]+/', sanitize_text_field( wp_unslash( $_POST['media_ids'] ) ) ) as $piece ) {
				if ( '' === $piece ) {
					continue;
				}
				$id = absint( $piece );
				if ( ! $id || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
					self::redirect( 'bad_media' );
				}
				$media_ids[] = $id;
			}
		}
		$existing = array();
		foreach ( self::attached_photos( $visit_id ) as $photo ) {
			$existing[] = (int) $photo['attachment_id'];
		}
		foreach ( array_unique( $media_ids ) as $id ) {
			if ( in_array( $id, $existing, true ) ) {
				continue;
			}
			self::write_row(
				BRC_DB::table( 'brc_photos' ),
				array(
					'attachment_id'     => $id,
					'venue_id'          => $venue_id,
					'visit_id'          => $visit_id,
					'person_review_id'  => null,
					'photo_type'        => 'food',
					'taken_on'          => $visit['visit_date'],
					'caption'           => '',
					'consent_confirmed' => 0,
					'moderation_status' => 'pending',
					'uploaded_by'       => get_current_user_id(),
					'created_at'        => BRC_Data::now(),
					'updated_at'        => BRC_Data::now(),
				)
			);
		}

		$latitude  = isset( $_POST['latitude'] ) && is_numeric( trim( sanitize_text_field( wp_unslash( $_POST['latitude'] ) ) ) ) ? (float) $_POST['latitude'] : null;
		$longitude = isset( $_POST['longitude'] ) && is_numeric( trim( sanitize_text_field( wp_unslash( $_POST['longitude'] ) ) ) ) ? (float) $_POST['longitude'] : null;
		if ( null !== $latitude && abs( $latitude ) > 90 ) {
			$latitude = null;
		}
		if ( null !== $longitude && abs( $longitude ) > 180 ) {
			$longitude = null;
		}
		$gate = array(
			'latitude'          => $latitude,
			'longitude'         => $longitude,
			'pin_confirmed'     => ! empty( $_POST['pin_confirmed'] ) && null !== $latitude && null !== $longitude ? 1 : 0,
			'editorial_checked' => ! empty( $_POST['editorial_checked'] ) ? 1 : 0,
			'photos_checked'    => ! empty( $_POST['photos_checked'] ) ? 1 : 0,
			'updated_at'        => BRC_Data::now(),
		);
		self::write_row( BRC_DB::table( 'brc_venues' ), $gate, array( 'id' => $venue_id ) );
		BRC_DB::audit( 'publication_gate_saved', 'venue', $venue_id, array( 'pin_confirmed' => $gate['pin_confirmed'], 'editorial_checked' => $gate['editorial_checked'], 'photos_checked' => $gate['photos_checked'], 'media_attached' => count( $media_ids ) ) );

		if ( ! isset( $_POST['gate_action'] ) || 'publish' !== sanitize_key( wp_unslash( $_POST['gate_action'] ) ) ) {
			self::redirect( 'gate_saved' );
		}
		if ( ! $gate['pin_confirmed'] || ! $gate['editorial_checked'] || ! $gate['photos_checked'] ) {
			self::redirect( 'gate_blocked' );
		}
		$published = BRC_Data::publish_visit( $visit_id, get_current_user_id() );
		if ( is_wp_error( $published ) ) {
			self::redirect( 'gate_error' );
		}
		// The photos check was explicit, so checked attachments for
		// this visit publish with it; anything rejected stays rejected.
		global $wpdb;
		$photos = BRC_DB::table( 'brc_photos' );
		$wpdb->query( $wpdb->prepare( "UPDATE $photos SET moderation_status = 'published', consent_confirmed = 1, updated_at = %s WHERE visit_id = %d AND moderation_status = 'pending'", BRC_Data::now(), $visit_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
		self::write_row( BRC_DB::table( 'brc_venues' ), array( 'status' => 'active', 'updated_at' => BRC_Data::now() ), array( 'id' => $venue_id ) );
		BRC_DB::audit( 'historic_venue_published', 'venue', $venue_id, array( 'legacy_reference' => $visit['legacy_reference'] ) );
		self::redirect( 'published' );
	}

	// --- Publication export: published evidence only ---

	private static function render_export() {
		echo '<h2>' . esc_html__( 'Export', 'breakfast-review-club' ) . '</h2>';
		echo '<p>' . esc_html__( 'Published visits only, with public venue fields, scores, dishes, published facts, tags and published narrative text. Private demographics are never read, and raw comments, unmoderated material and private legacy comments are never included.', 'breakfast-review-club' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="brc_export">';
		wp_nonce_field( 'brc_export' );
		echo '<p><label>' . esc_html__( 'Format', 'breakfast-review-club' ) . ' <select name="format"><option value="csv">CSV</option><option value="json">JSON</option></select></label> ';
		submit_button( __( 'Download published records', 'breakfast-review-club' ), 'secondary', 'submit', false );
		echo '</p></form>';
	}

	/**
	 * One export record per published visit. Dishes and reviews are
	 * included only where their own moderation allows it; a reviewer
	 * is a pseudonymous display name, never an email, demographic or
	 * private field.
	 *
	 * @return array
	 */
	private static function export_records() {
		global $wpdb;
		$visits_t = BRC_DB::table( 'brc_visits' );
		$venues_t = BRC_DB::table( 'brc_venues' );
		$visits   = $wpdb->get_results(
			"SELECT t.* FROM $visits_t t INNER JOIN $venues_t v ON v.id = t.venue_id
			 WHERE t.status = 'published' AND v.status IN ('active','closed')
			 ORDER BY t.visit_date ASC, t.id ASC",
			ARRAY_A
		); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code, no input.
		$records = array();
		foreach ( (array) $visits as $visit ) {
			$venue = BRC_Data::get_venue( (int) $visit['venue_id'], false );
			if ( ! $venue ) {
				continue;
			}
			$visit_id = (int) $visit['id'];
			$legacy   = 'legacy_joint' === $visit['visit_type'];
			$shared   = $legacy && isset( $visit['shared_inputs'] ) ? BRC_Data::decode( $visit['shared_inputs'] ) : array();

			$dishes_t  = BRC_DB::table( 'brc_dish_observations' );
			$reviews_t = BRC_DB::table( 'brc_person_reviews' );
			$dish_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT d.* FROM $dishes_t d LEFT JOIN $reviews_t r ON r.id = d.person_review_id
					 WHERE d.visit_id = %d AND (d.person_review_id IS NULL OR r.status = 'published') ORDER BY d.id ASC",
					$visit_id
				),
				ARRAY_A
			); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names from code.
			$dishes = array();
			foreach ( (array) $dish_rows as $dish ) {
				$dishes[] = array(
					'dish_type'    => $dish['dish_type'],
					'availability' => $dish['availability'],
					'price'        => null === $dish['price'] ? null : (float) $dish['price'],
					'currency'     => $dish['currency'],
					'dish_score'   => null === $dish['dish_score'] ? null : (float) $dish['dish_score'],
				);
			}

			$reviews = array();
			if ( ! $legacy ) {
				$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $reviews_t WHERE visit_id = %d AND status = 'published' ORDER BY id ASC", $visit_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
				foreach ( (array) $rows as $review ) {
					$reviews[] = array(
						'reviewer'        => BRC_Data::display_name( (int) $review['reviewer_user_id'] ),
						'review_type'     => $review['review_type'],
						'dish_template'   => $review['dish_template'],
						'scores'          => BRC_Data::scores( 'person_review', (int) $review['id'] ),
						'would_return'    => $review['would_return'],
						'would_recommend' => null === $review['would_recommend'] ? null : (float) $review['would_recommend'],
						'memorable'       => null === $review['memorable'] ? null : (float) $review['memorable'],
						// No raw comment, published or not.
					);
				}
			}

			$facts = array();
			foreach ( BRC_Data::facts_history( (int) $venue['id'] ) as $fact ) {
				if ( (int) $fact['visit_id'] === $visit_id ) {
					$facts[] = array(
						'fact_code'    => $fact['fact_code'],
						'fact_value'   => $fact['fact_value'],
						'value_detail' => $fact['value_detail'],
						'observed_on'  => $fact['observed_on'],
					);
				}
			}
			$photos = array();
			foreach ( self::attached_photos( $visit_id ) as $photo ) {
				if ( 'published' === $photo['moderation_status'] ) {
					$photos[] = array( 'attachment_id' => (int) $photo['attachment_id'], 'photo_type' => $photo['photo_type'], 'taken_on' => $photo['taken_on'], 'caption' => $photo['caption'] );
				}
			}
			$narrative = BRC_Data::get_narrative( 'visit', $visit_id );
			$records[] = array(
				'venue'   => array(
					'name'       => $venue['name'],
					'slug'       => $venue['slug'],
					'status'     => $venue['status'],
					'venue_type' => $venue['venue_type'],
					'address_1'  => $venue['address_1'],
					'address_2'  => $venue['address_2'],
					'town'       => $venue['town'],
					'county'     => $venue['county'],
					'postcode'   => $venue['postcode'],
					// Coordinates only where a human confirmed the pin.
					'latitude'   => ! empty( $venue['pin_confirmed'] ) && null !== $venue['latitude'] ? (float) $venue['latitude'] : null,
					'longitude'  => ! empty( $venue['pin_confirmed'] ) && null !== $venue['longitude'] ? (float) $venue['longitude'] : null,
					'website'    => $venue['website'],
					'phone'      => $venue['phone'],
				),
				'visit'   => array(
					'visit_date'       => $visit['visit_date'],
					'visit_type'       => $visit['visit_type'],
					'legacy_reference' => $visit['legacy_reference'],
					'service_type'     => $visit['service_type'],
					'credited_to'      => $legacy ? 'BRC team' : '',
				),
				'scores'  => BRC_Data::scores( 'visit', $visit_id ),
				'dishes'  => $dishes,
				'reviews' => $reviews,
				'signals' => $legacy && isset( $shared['signals'] ) ? $shared['signals'] : array(),
				'facts'   => $facts,
				'tags'    => wp_list_pluck( BRC_Data::tags_for( 'visit', $visit_id ), 'label' ),
				'photos'  => $photos,
				'narrative' => $narrative && 'published' === $narrative['status']
					? ( $narrative['published_text'] ? $narrative['published_text'] : (string) $narrative['generated_text'] )
					: '',
			);
		}
		return $records;
	}

	/** CSV cell, with spreadsheet formula injection neutralised. */
	private static function csv_cell( $value ) {
		if ( null === $value ) {
			return '';
		}
		if ( is_array( $value ) ) {
			$value = wp_json_encode( $value );
		}
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Download the published export as CSV (one row per visit, nested
	 * evidence as JSON cells) or JSON. Admin capability and nonce, no
	 * caching, and the audit log gets a count only.
	 */
	public static function handle_export() {
		if ( ! current_user_can( 'brc_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to do that.', 'breakfast-review-club' ) );
		}
		check_admin_referer( 'brc_export' );
		$format  = isset( $_POST['format'] ) && 'json' === sanitize_key( wp_unslash( $_POST['format'] ) ) ? 'json' : 'csv';
		$records = self::export_records();
		BRC_DB::audit( 'published_export', 'plugin', 0, array( 'format' => $format, 'records' => count( $records ) ) );
		$filename = 'breakfast-review-club-published-' . current_time( 'Y-m-d' ) . '.' . $format;
		nocache_headers();
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		if ( 'json' === $format ) {
			header( 'Content-Type: application/json; charset=utf-8' );
			echo wp_json_encode(
				array(
					'export'     => 'Breakfast Review Club published records',
					'exported_at' => current_time( 'mysql' ),
					'policy'     => 'Published evidence only. No private demographics, raw comments or unmoderated material.',
					'records'    => $records,
				),
				JSON_PRETTY_PRINT
			); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON download.
			exit;
		}
		header( 'Content-Type: text/csv; charset=utf-8' );
		$out         = fopen( 'php://output', 'w' );
		$score_types = array( 'headline', 'breakfast', 'full_english', 'avocado_toast', 'other', 'drink', 'coffee', 'service', 'comfort', 'value' );
		fputcsv(
			$out,
			array_merge(
				array( 'legacy_reference', 'visit_date', 'visit_type', 'credited_to', 'venue', 'slug', 'venue_status', 'venue_type', 'address_1', 'address_2', 'town', 'county', 'postcode', 'latitude', 'longitude', 'website', 'phone', 'service_type' ),
				array_map(
					function ( $type ) {
						return 'score_' . $type;
					},
					$score_types
				),
				array( 'dishes_json', 'reviews_json', 'signals_json', 'facts_json', 'tags', 'photos_json', 'narrative' )
			),
			',',
			'"',
			'\\'
		);
		foreach ( $records as $record ) {
			$row = array(
				$record['visit']['legacy_reference'],
				$record['visit']['visit_date'],
				$record['visit']['visit_type'],
				$record['visit']['credited_to'],
				$record['venue']['name'],
				$record['venue']['slug'],
				$record['venue']['status'],
				$record['venue']['venue_type'],
				$record['venue']['address_1'],
				$record['venue']['address_2'],
				$record['venue']['town'],
				$record['venue']['county'],
				$record['venue']['postcode'],
				$record['venue']['latitude'],
				$record['venue']['longitude'],
				$record['venue']['website'],
				$record['venue']['phone'],
				$record['visit']['service_type'],
			);
			foreach ( $score_types as $type ) {
				$row[] = isset( $record['scores'][ $type ] ) ? $record['scores'][ $type ] : null;
			}
			$row[] = $record['dishes'];
			$row[] = $record['reviews'];
			$row[] = $record['signals'];
			$row[] = $record['facts'];
			$row[] = implode( '; ', $record['tags'] );
			$row[] = $record['photos'];
			$row[] = $record['narrative'];
			fputcsv(
				$out,
				array_map(
					function ( $value ) {
						return self::csv_cell( $value );
					},
					$row
				),
				',',
				'"',
				'\\'
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- download stream.
		exit;
	}
}
