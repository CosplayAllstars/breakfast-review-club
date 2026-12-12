<?php
/**
 * Breakfast Review Club scoring engine (0.2.0).
 *
 * A pure calculator: no database, no WordPress calls, no output. It takes
 * normalised 0-10 inputs (an importer or form converts 1-5 scales,
 * Yes/No answers and historic encodings first) plus, optionally, a method
 * config array in the shape of BRC_DB::method_config(), and returns
 * unrounded scores with a full breakdown. Access and practical facts are
 * deliberately not an input at all: they carry zero headline points and
 * are shown as dated facts and filters elsewhere.
 *
 * Method integrity baked in here, whatever the config weights say:
 *
 * - Unknown is never zero and never an average. A missing element is
 *   excluded and the remaining weights in its module re-normalise.
 * - A dish that was not available or not ordered has no score and no
 *   penalty. A drink-only review gets drink, service, comfort and value
 *   subscores but no breakfast score and no headline.
 * - No drink ordered: the drink is excluded and the dish re-normalises
 *   to the whole breakfast score.
 * - Full English components: "served" and "swapped" count as covered
 *   (a swap means a substitute was served; its score, if given, is the
 *   substitute's score and enters quality). "not_offered" and "sold_out"
 *   count in the coverage denominator but not in quality. "declined" is
 *   excluded from quality and coverage. "unknown" (or a core component
 *   absent from the input) is excluded from both and reduces
 *   completeness. Non-core components, if supplied scored, enter the
 *   quality mean only, never coverage. Toast scored 0 is a real score
 *   (nothing included), not a missing value. Condiments count yes/no
 *   only; unknown condiments are excluded within their core/extras group.
 * - Issue-code penalties are capped per the config tariff and scores
 *   floor at 0. Duplicate codes count once; unrecognised codes are
 *   ignored and reported in warnings. Serious codes require moderation
 *   elsewhere; this class only flags them.
 * - A food headline requires a scored main dish whose dish completeness
 *   reaches the minimum (input 'minimum_dish_weight_percent', default
 *   50). Missing service, comfort or value does not block the pure
 *   calculation: the headline re-normalises over the modules present and
 *   a warning is returned, so the caller can enforce "service or a stated
 *   reason" (input 'service_missing_reason' suppresses that warning).
 *
 * Completeness is a 0-1 float: the headline-weighted share of template
 * weight backed by usable evidence (for drink-only, the drink takes the
 * breakfast weight for completeness only). The separate
 * 'dish_completeness' (also 0-1) is the dish-template share the headline
 * gate uses. Dish completeness credits known evidence, not just scores:
 * a component recorded not offered is complete evidence, an unknown one
 * is not; an avocado egg left null reduces completeness because this
 * input cannot tell "declined" from "not recorded".
 *
 * Warnings are stable machine codes, e.g. 'service_missing',
 * 'dish_below_minimum_weight', 'unknown_issue_code:ZZZ'.
 */

if ( ! defined( 'ABSPATH' ) && ! defined( 'BRC_SCORING_STANDALONE' ) ) {
	exit;
}

class BRC_Scoring {

	/**
	 * Issue codes, historic-compatible, with labels and serious flags.
	 *
	 * FO, OF, UC, OC, QI, PF and ARG, RU, GOS, NA, NR are the historic
	 * form codes. AL, DIS and REF are added so allergen failures,
	 * discrimination and access or assistance refusal can be recorded;
	 * all three are serious. Serious means "always moderated before
	 * publication"; the penalty tariff lives in the method config.
	 *
	 * @return array array( 'food' => array( code => array( 'label' => string, 'serious' => bool ) ), 'service' => array( ... ) )
	 */
	public static function issue_codes() {
		return array(
			'food'    => array(
				'FO' => array( 'label' => 'Foreign object in food', 'serious' => true ),
				'OF' => array( 'label' => 'Food tasted off or unsafe', 'serious' => true ),
				'AL' => array( 'label' => 'Allergen or dietary requirement not followed', 'serious' => true ),
				'UC' => array( 'label' => 'Undercooked', 'serious' => false ),
				'OC' => array( 'label' => 'Overcooked', 'serious' => false ),
				'QI' => array( 'label' => 'Poor-quality ingredient', 'serious' => false ),
				'PF' => array( 'label' => 'Presentation failure', 'serious' => false ),
			),
			'service' => array(
				'ARG' => array( 'label' => 'Staff arguing', 'serious' => false ),
				'RU'  => array( 'label' => 'Rude staff', 'serious' => false ),
				'DIS' => array( 'label' => 'Discrimination', 'serious' => true ),
				'REF' => array( 'label' => 'Access or assistance refused', 'serious' => true ),
				'NA'  => array( 'label' => 'No apology', 'serious' => false ),
				'NR'  => array( 'label' => 'No refund offered', 'serious' => false ),
				'GOS' => array( 'label' => 'Staff gossiping', 'serious' => false ),
			),
		);
	}

	/**
	 * Penalty tariff group per code. Serious service codes use the
	 * arguing/rude rate; the cap still applies. Moderation, not a bigger
	 * tariff, is what makes a serious code serious.
	 *
	 * @return array
	 */
	private static function penalty_groups() {
		return array(
			'food'    => array(
				'FO' => 'serious_each',
				'OF' => 'serious_each',
				'AL' => 'serious_each',
				'UC' => 'other_each',
				'OC' => 'other_each',
				'QI' => 'other_each',
				'PF' => 'other_each',
			),
			'service' => array(
				'ARG' => 'arguing_rude_each',
				'RU'  => 'arguing_rude_each',
				'DIS' => 'arguing_rude_each',
				'REF' => 'arguing_rude_each',
				'NA'  => 'no_apology_refund_each',
				'NR'  => 'no_apology_refund_each',
				'GOS' => 'gossiping',
			),
		);
	}

	/**
	 * The Method v2 defaults, identical to BRC_DB::method_config(). Kept
	 * here so the calculator stays pure and testable without WordPress;
	 * when BRC_DB is loaded and no config is passed, its config is used.
	 *
	 * @return array
	 */
	public static function default_config() {
		return array(
			'label'          => 'v2',
			'headline'       => array(
				'breakfast' => 60,
				'service'   => 20,
				'comfort'   => 10,
				'value'     => 10,
				'access'    => 0,
			),
			'breakfast'      => array(
				'main_dish' => 90,
				'drink'     => 10,
			),
			'drink'          => array(
				'quality'      => 75,
				'presentation' => 25,
			),
			'full_english'   => array(
				'component_quality' => 75,
				'coverage'          => 10,
				'toast_table'       => 15,
				'core_components'   => array( 'sausage', 'bacon', 'eggs', 'beans', 'mushroom', 'tomato', 'hash_brown' ),
				'toast_table_parts' => array(
					'toast'      => 50,
					'butter'     => 15,
					'condiments' => 35,
				),
				'condiments'        => array(
					'core_weight'   => 80,
					'extras_weight' => 20,
					'core'          => array( 'salt', 'pepper', 'ketchup', 'brown_sauce' ),
					'extras'        => array( 'sugar', 'hot_sauce', 'vinegar' ),
				),
			),
			'avocado_toast'  => array(
				'avocado'  => 30,
				'egg'      => 20,
				'toast'    => 20,
				'assembly' => 20,
				'portion'  => 10,
			),
			'other_dish'     => array(
				'overall_quality'      => 40,
				'ingredients'          => 25,
				'cooking'              => 20,
				'portion_presentation' => 15,
			),
			'service'        => array(
				'staff'               => 40,
				'speed'               => 40,
				'menu_ordering'       => 20,
				'menu_ordering_parts' => array(
					'ordering_process' => 40,
					'clarity'          => 25,
					'visibility'       => 15,
					'condition'        => 10,
					'flexibility'      => 10,
				),
			),
			'comfort'        => array(
				'atmosphere'       => 30,
				'noise_comfort'    => 25,
				'first_impression' => 20,
				'disruption_free'  => 15,
				'table_basics'     => 10,
				'noise_conversion' => array( 1 => 10, 2 => 7.5, 3 => 5, 4 => 2.5, 5 => 0 ),
			),
			'value'          => array(
				'dish'    => 70,
				'overall' => 30,
			),
			'issue_penalties' => array(
				'food'        => array(
					'serious_each' => 1.00,
					'other_each'   => 0.25,
					'cap'          => 2.50,
				),
				'service'     => array(
					'arguing_rude_each'      => 0.75,
					'no_apology_refund_each' => 0.50,
					'gossiping'              => 0.25,
					'cap'                    => 2.00,
				),
				'score_floor' => 0,
			),
			'verdicts'       => array(
				array( 'minimum' => 9, 'label' => 'Worth travelling for' ),
				array( 'minimum' => 8, 'label' => 'A local gem' ),
				array( 'minimum' => 7, 'label' => 'A solid BRC recommendation' ),
				array( 'minimum' => 6, 'label' => 'Worth trying, with caveats' ),
				array( 'minimum' => 5, 'label' => 'Once was enough' ),
				array( 'minimum' => 0, 'label' => 'Not recommended on this visit' ),
			),
		);
	}

	/**
	 * Resolve a config: BRC_DB's when loaded and none is passed, a passed
	 * (possibly partial) config merged over the defaults otherwise.
	 * Lists in a passed config replace, never merge element by element.
	 *
	 * @param array|null $config Config or null.
	 * @return array
	 */
	private static function resolve_config( $config ) {
		if ( null === $config && class_exists( 'BRC_DB' ) ) {
			$config = BRC_DB::method_config();
		}
		if ( ! is_array( $config ) ) {
			return self::default_config();
		}
		$merged = array_replace_recursive( self::default_config(), $config );
		if ( isset( $config['verdicts'] ) && is_array( $config['verdicts'] ) ) {
			$merged['verdicts'] = $config['verdicts'];
		}
		if ( isset( $config['full_english']['core_components'] ) && is_array( $config['full_english']['core_components'] ) ) {
			$merged['full_english']['core_components'] = $config['full_english']['core_components'];
		}
		foreach ( array( 'core', 'extras' ) as $group ) {
			if ( isset( $config['full_english']['condiments'][ $group ] ) && is_array( $config['full_english']['condiments'][ $group ] ) ) {
				$merged['full_english']['condiments'][ $group ] = $config['full_english']['condiments'][ $group ];
			}
		}
		return $merged;
	}

	/**
	 * A numeric value or null. Null, '', booleans and non-numeric values
	 * are missing, never zero. Scores are clamped to 0-10 by default.
	 *
	 * @param mixed $value Raw value.
	 * @param bool  $clamp Clamp to 0-10.
	 * @return float|null
	 */
	private static function num( $value, $clamp = true ) {
		if ( null === $value || is_bool( $value ) || ! is_numeric( $value ) ) {
			return null;
		}
		$value = (float) $value;
		return $clamp ? max( 0.0, min( 10.0, $value ) ) : $value;
	}

	/**
	 * Weighted mean over the values present, re-normalising the weights
	 * of everything missing away. Keys of $values and $weights must line
	 * up (associative, or parallel lists). Values are not clamped here.
	 *
	 * @param array $values  Values, null for missing.
	 * @param array $weights Weights by the same keys.
	 * @return float|null Null when nothing is present.
	 */
	public static function weighted( $values, $weights ) {
		$total = 0.0;
		$sum   = 0.0;
		foreach ( (array) $values as $key => $value ) {
			$value  = self::num( $value, false );
			$weight = isset( $weights[ $key ] ) ? self::num( $weights[ $key ], false ) : null;
			if ( null === $value || null === $weight || $weight <= 0 ) {
				continue;
			}
			$sum   += $value * $weight;
			$total += $weight;
		}
		return $total > 0 ? $sum / $total : null;
	}

	/**
	 * Plain mean of the numeric values present; nulls are excluded.
	 *
	 * @param array $values Values.
	 * @return float|null
	 */
	public static function mean( $values ) {
		$present = array();
		foreach ( (array) $values as $value ) {
			$value = self::num( $value, false );
			if ( null !== $value ) {
				$present[] = $value;
			}
		}
		return $present ? array_sum( $present ) / count( $present ) : null;
	}

	/**
	 * Verdict label for an unrounded score, from the config bands.
	 *
	 * @param float|null $score  Unrounded score.
	 * @param array|null $config Method config.
	 * @return string|null
	 */
	public static function verdict( $score, $config = null ) {
		$score = self::num( $score, false );
		if ( null === $score ) {
			return null;
		}
		$config = self::resolve_config( $config );
		$bands  = array();
		foreach ( (array) $config['verdicts'] as $band ) {
			if ( is_array( $band ) && isset( $band['minimum'], $band['label'] ) && is_numeric( $band['minimum'] ) ) {
				$bands[] = $band;
			}
		}
		usort(
			$bands,
			function ( $a, $b ) {
				return ( $a['minimum'] < $b['minimum'] ) ? 1 : ( ( $a['minimum'] > $b['minimum'] ) ? -1 : 0 );
			}
		);
		foreach ( $bands as $band ) {
			if ( $score >= (float) $band['minimum'] ) {
				return $band['label'];
			}
		}
		return $bands ? $bands[ count( $bands ) - 1 ]['label'] : null;
	}

	/**
	 * Display formatting, half-up. Rankings and storage stay unrounded.
	 *
	 * @param float|null $score    Score.
	 * @param int        $decimals Decimal places.
	 * @return string '' for a missing score.
	 */
	public static function format( $score, $decimals = 1 ) {
		$score = self::num( $score, false );
		if ( null === $score ) {
			return '';
		}
		$decimals = max( 0, min( 6, (int) $decimals ) );
		return number_format( round( $score, $decimals, PHP_ROUND_HALF_UP ), $decimals, '.', '' );
	}

	/**
	 * Whether any issue code is serious. Accepts a flat code list or
	 * array( 'food' => codes, 'service' => codes ).
	 *
	 * @param array $issues Issue codes.
	 * @return bool
	 */
	public static function has_serious( $issues ) {
		$codes = self::issue_codes();
		foreach ( self::issue_lists( $issues ) as $group => $list ) {
			foreach ( $list as $code ) {
				$code = strtoupper( trim( (string) $code ) );
				if ( ! empty( $codes[ $group ][ $code ]['serious'] ) ) {
					return true;
				}
				// A flat list is checked against both groups.
				if ( 'food' === $group && ! isset( $codes['food'][ $code ] ) && ! empty( $codes['service'][ $code ]['serious'] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Normalise issue input to food/service lists.
	 *
	 * @param mixed $issues Raw issues.
	 * @return array
	 */
	private static function issue_lists( $issues ) {
		$issues = is_array( $issues ) ? $issues : array();
		if ( isset( $issues['food'] ) || isset( $issues['service'] ) ) {
			return array(
				'food'    => isset( $issues['food'] ) && is_array( $issues['food'] ) ? $issues['food'] : array(),
				'service' => isset( $issues['service'] ) && is_array( $issues['service'] ) ? $issues['service'] : array(),
			);
		}
		return array( 'food' => $issues, 'service' => array() );
	}

	/**
	 * Visit score: mean of its person headlines. Items may be numbers or
	 * result arrays with a 'headline' (or 'score') key; nulls, such as
	 * drink-only reviews, are excluded.
	 *
	 * @param array $person_scores Person headlines or results.
	 * @return float|null
	 */
	public static function visit_score( $person_scores ) {
		return self::mean( self::extract_scores( $person_scores ) );
	}

	/**
	 * Venue overall: mean of visit scores, never of all people, so a big
	 * party on one morning does not outweigh a solo visit. Items may be
	 * numbers or result arrays; nulls are excluded.
	 *
	 * @param array $visit_scores Visit scores or results.
	 * @return float|null
	 */
	public static function venue_score( $visit_scores ) {
		return self::mean( self::extract_scores( $visit_scores ) );
	}

	/**
	 * @param array $items Numbers or result arrays.
	 * @return array
	 */
	private static function extract_scores( $items ) {
		$scores = array();
		foreach ( (array) $items as $item ) {
			if ( is_array( $item ) ) {
				$item = isset( $item['headline'] ) ? $item['headline'] : ( isset( $item['score'] ) ? $item['score'] : null );
			}
			$scores[] = self::num( $item, false );
		}
		return $scores;
	}

	/**
	 * Score one person review.
	 *
	 * Input (all scores normalised 0-10, null/absent = unknown):
	 *   review_type: 'food'|'drink_only'
	 *   dish_type: 'full_english'|'avocado_toast'|'other'|''
	 *   dish: template array (see the file header and tests fixtures)
	 *   drink: array( 'ordered' => bool, 'quality' =>, 'presentation' => )
	 *   service: array( 'helpfulness' =>, 'attitude' =>,
	 *                   'speed' => array( stage => score|null ),
	 *                   'menu' => array( 'ordering_process' =>, 'clarity' =>,
	 *                                    'visibility' =>, 'condition' =>, 'flexibility' => ) )
	 *   comfort: array( 'atmosphere' =>, 'noise_raw' => 1-5, 'first_impression' =>,
	 *                   'disruption_free' =>, 'table_basics' => )
	 *   value: array( 'dish' =>, 'overall' => )  ('drink' alias for 'dish')
	 *   issues: array( 'food' => codes, 'service' => codes )
	 *   minimum_dish_weight_percent: optional, default 50
	 *   service_missing_reason: optional string
	 *
	 * @param array      $input  Review input.
	 * @param array|null $config Method config.
	 * @return array headline, breakfast, dish, dishes, drink, service,
	 *               comfort, value, penalties, verdict, serious,
	 *               completeness (0-1), dish_completeness (0-1|null),
	 *               breakdown, warnings. Scores unrounded or null.
	 */
	public static function calculate_person( $input, $config = null ) {
		$input  = is_array( $input ) ? $input : array();
		$config = self::resolve_config( $config );
		$type   = isset( $input['review_type'] ) && 'drink_only' === $input['review_type'] ? 'drink_only' : 'food';

		if ( 'drink_only' === $type ) {
			return self::finish( $input, $config, $type, null, null, array(), array(), array() );
		}

		$dish_type = self::dish_type( isset( $input['dish_type'] ) ? $input['dish_type'] : '' );
		$warnings  = array();
		$dishes    = array();
		$dish      = null;
		$dish_comp = null;
		$detail    = array();
		if ( '' === $dish_type ) {
			$warnings[] = 'dish_missing';
		} else {
			$result     = self::dish( $dish_type, isset( $input['dish'] ) && is_array( $input['dish'] ) ? $input['dish'] : array(), $config );
			$dish       = $result['score'];
			$dish_comp  = $result['completeness'];
			$detail     = $result['breakdown'];
			$warnings   = array_merge( $warnings, $result['warnings'] );
			$dishes[]   = array(
				'dish_type'    => $dish_type,
				'score'        => $dish,
				'completeness' => $dish_comp,
			);
		}
		return self::finish( $input, $config, $type, $dish, $dish_comp, $dishes, $detail, $warnings );
	}

	/**
	 * Score one legacy joint visit, counted once.
	 *
	 * Like calculate_person(), except 'dishes' is a list of
	 * array( 'dish_type' =>, 'dish' => template ) and 'value' is
	 * array( 'dishes' => array( scores ), 'overall' => ). Breakfast is
	 * the mean of the available dish scores at the main-dish weight plus
	 * the shared drink; value is the mean of the dish values at the dish
	 * weight plus overall. An unavailable dish is listed with a null
	 * score and excluded, never penalised. The headline gate uses the
	 * mean completeness of the scored dishes. Inputs must already be
	 * normalised 0-10; historic encodings are the importer's job.
	 *
	 * @param array      $input  Legacy visit input.
	 * @param array|null $config Method config.
	 * @return array Same shape as calculate_person(); 'dish' is the mean
	 *               of the scored dishes and 'dishes' lists each one.
	 */
	public static function calculate_legacy( $input, $config = null ) {
		$input    = is_array( $input ) ? $input : array();
		$config   = self::resolve_config( $config );
		$warnings = array();
		$dishes   = array();
		$detail   = array();
		$scored   = array();
		$complete = array();

		foreach ( ( isset( $input['dishes'] ) && is_array( $input['dishes'] ) ? $input['dishes'] : array() ) as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$dish_type = self::dish_type( isset( $entry['dish_type'] ) ? $entry['dish_type'] : '' );
			if ( '' === $dish_type ) {
				$warnings[] = 'unknown_dish_type';
				continue;
			}
			$result    = self::dish( $dish_type, isset( $entry['dish'] ) && is_array( $entry['dish'] ) ? $entry['dish'] : array(), $config );
			$warnings  = array_merge( $warnings, $result['warnings'] );
			$dishes[]  = array(
				'dish_type'    => $dish_type,
				'score'        => $result['score'],
				'completeness' => $result['completeness'],
			);
			$detail[]  = array( 'dish_type' => $dish_type, 'breakdown' => $result['breakdown'] );
			if ( null !== $result['score'] ) {
				$scored[]   = $result['score'];
				$complete[] = $result['completeness'];
			}
		}
		if ( ! $scored ) {
			$warnings[] = 'no_scored_dishes';
		}
		return self::finish( $input, $config, 'legacy', self::mean( $scored ), self::mean( $complete ), $dishes, $detail, $warnings );
	}

	/**
	 * @param string $type Raw dish type.
	 * @return string 'full_english'|'avocado_toast'|'other'|''
	 */
	private static function dish_type( $type ) {
		$type = strtolower( trim( (string) $type ) );
		if ( 'avocado' === $type ) {
			return 'avocado_toast';
		}
		if ( 'generic' === $type || 'other_dish' === $type ) {
			return 'other';
		}
		return in_array( $type, array( 'full_english', 'avocado_toast', 'other' ), true ) ? $type : '';
	}

	/**
	 * Shared tail of person and legacy scoring: drink, service, comfort,
	 * value, penalties, breakfast, headline, verdict, completeness.
	 *
	 * @param array      $input     Original input.
	 * @param array      $config    Resolved config.
	 * @param string     $type      'food'|'drink_only'|'legacy'.
	 * @param float|null $dish      Dish (or mean dish) score.
	 * @param float|null $dish_comp Dish completeness 0-1.
	 * @param array      $dishes    Dish list for the result.
	 * @param array      $detail    Dish breakdown.
	 * @param array      $warnings  Warnings so far.
	 * @return array
	 */
	private static function finish( $input, $config, $type, $dish, $dish_comp, $dishes, $detail, $warnings ) {
		$drink   = self::drink_module( isset( $input['drink'] ) && is_array( $input['drink'] ) ? $input['drink'] : array(), $config );
		$service = self::service_module( isset( $input['service'] ) && is_array( $input['service'] ) ? $input['service'] : array(), $config );
		$comfort = self::comfort_module( isset( $input['comfort'] ) && is_array( $input['comfort'] ) ? $input['comfort'] : array(), $config );
		$value   = self::value_module( isset( $input['value'] ) && is_array( $input['value'] ) ? $input['value'] : array(), $config );
		$penalty = self::penalties( isset( $input['issues'] ) ? $input['issues'] : array(), $config );
		$floor   = isset( $config['issue_penalties']['score_floor'] ) ? (float) $config['issue_penalties']['score_floor'] : 0.0;

		$warnings = array_merge( $warnings, $drink['warnings'], $comfort['warnings'], $penalty['warnings'] );
		if ( 'drink_only' !== $type && null === $drink['score'] && empty( $drink['not_ordered'] ) && ! in_array( 'drink_unscored', $warnings, true ) ) {
			$warnings[] = 'drink_missing';
		}
		if ( null === $service['score'] && empty( $input['service_missing_reason'] ) ) {
			$warnings[] = 'service_missing';
		}
		if ( null === $comfort['score'] ) {
			$warnings[] = 'comfort_missing';
		}
		if ( null === $value['score'] ) {
			$warnings[] = 'value_missing';
		}

		$service_score = null === $service['score'] ? null : max( $floor, $service['score'] - $penalty['service'] );

		$breakfast        = null;
		$breakfast_before = null;
		$headline         = null;
		$minimum          = isset( $input['minimum_dish_weight_percent'] ) && is_numeric( $input['minimum_dish_weight_percent'] )
			? (float) $input['minimum_dish_weight_percent']
			: ( isset( $config['minimum_dish_weight_percent'] ) && is_numeric( $config['minimum_dish_weight_percent'] ) ? (float) $config['minimum_dish_weight_percent'] : 50.0 );

		if ( 'drink_only' !== $type && null !== $dish ) {
			// A drink on its own is never breakfast, even in a food review.
			$breakfast_before = self::weighted(
				array( 'main_dish' => $dish, 'drink' => $drink['score'] ),
				$config['breakfast']
			);
			$breakfast = null === $breakfast_before ? null : max( $floor, $breakfast_before - $penalty['food'] );
			if ( null === $dish_comp || $dish_comp * 100 + 1e-9 < $minimum ) {
				$warnings[] = 'dish_below_minimum_weight';
			} else {
				$headline = self::weighted(
					array(
						'breakfast' => $breakfast,
						'service'   => $service_score,
						'comfort'   => $comfort['score'],
						'value'     => $value['score'],
					),
					$config['headline']
				);
			}
		}

		// Completeness: headline-weighted evidence share, 0-1.
		$breakfast_comp = 0.0;
		if ( 'drink_only' === $type ) {
			$breakfast_comp = $drink['completeness'];
		} elseif ( null !== $dish_comp ) {
			$weights        = $config['breakfast'];
			$total          = (float) $weights['main_dish'] + (float) $weights['drink'];
			$breakfast_comp = $total > 0
				? ( $dish_comp * (float) $weights['main_dish'] + $drink['completeness'] * (float) $weights['drink'] ) / $total
				: $dish_comp;
		}
		$module_comp = array(
			'breakfast' => $breakfast_comp,
			'service'   => $service['completeness'],
			'comfort'   => $comfort['completeness'],
			'value'     => $value['completeness'],
		);
		$weight_total = 0.0;
		$weighted_comp = 0.0;
		foreach ( $module_comp as $module => $share ) {
			$weight = isset( $config['headline'][ $module ] ) ? (float) $config['headline'][ $module ] : 0.0;
			if ( $weight > 0 ) {
				$weighted_comp += $share * $weight;
				$weight_total  += $weight;
			}
		}

		return array(
			'headline'          => $headline,
			'breakfast'         => $breakfast,
			'dish'              => $dish,
			'dishes'            => $dishes,
			'drink'             => $drink['score'],
			'service'           => $service_score,
			'comfort'           => $comfort['score'],
			'value'             => $value['score'],
			'penalties'         => array( 'food' => $penalty['food'], 'service' => $penalty['service'] ),
			'verdict'           => self::verdict( $headline, $config ),
			'serious'           => $penalty['serious'],
			'completeness'      => $weight_total > 0 ? $weighted_comp / $weight_total : 0.0,
			'dish_completeness' => $dish_comp,
			'breakdown'         => array(
				'method_label'                => isset( $config['label'] ) ? $config['label'] : '',
				'review_type'                 => $type,
				'headline_weights'            => $config['headline'],
				'minimum_dish_weight_percent' => $minimum,
				'dish'                        => $detail,
				'drink'                       => $drink['breakdown'],
				'breakfast_before_penalty'    => $breakfast_before,
				'service'                     => $service['breakdown'],
				'service_before_penalty'      => $service['score'],
				'comfort'                     => $comfort['breakdown'],
				'value'                       => $value['breakdown'],
				'penalties_raw'               => $penalty['raw'],
				'issue_codes'                 => $penalty['codes'],
				'completeness'                => $module_comp + array( 'dish' => $dish_comp, 'drink' => $drink['completeness'] ),
			),
			'warnings'          => array_values( array_unique( $warnings ) ),
		);
	}

	/**
	 * Capped issue penalties. Duplicates count once, unknown codes are
	 * ignored with a warning, and the raw (uncapped) totals are kept for
	 * the breakdown.
	 *
	 * @param mixed $issues Issue input.
	 * @param array $config Resolved config.
	 * @return array
	 */
	private static function penalties( $issues, $config ) {
		$groups   = self::penalty_groups();
		$result   = array( 'food' => 0.0, 'service' => 0.0, 'raw' => array( 'food' => 0.0, 'service' => 0.0 ), 'codes' => array( 'food' => array(), 'service' => array() ), 'serious' => false, 'warnings' => array() );
		foreach ( self::issue_lists( $issues ) as $group => $list ) {
			$seen = array();
			foreach ( $list as $code ) {
				$code = strtoupper( trim( (string) $code ) );
				if ( '' === $code || 'NONE' === $code || isset( $seen[ $code ] ) ) {
					continue;
				}
				$seen[ $code ] = true;
				if ( ! isset( $groups[ $group ][ $code ] ) ) {
					$result['warnings'][] = 'unknown_issue_code:' . $code;
					continue;
				}
				$tariff = $groups[ $group ][ $code ];
				$result['raw'][ $group ] += isset( $config['issue_penalties'][ $group ][ $tariff ] ) ? (float) $config['issue_penalties'][ $group ][ $tariff ] : 0.0;
				$result['codes'][ $group ][] = $code;
			}
			$cap = isset( $config['issue_penalties'][ $group ]['cap'] ) ? (float) $config['issue_penalties'][ $group ]['cap'] : $result['raw'][ $group ];
			$result[ $group ] = min( $cap, $result['raw'][ $group ] );
		}
		$result['serious'] = self::has_serious( $result['codes'] );
		return $result;
	}

	/**
	 * One dish template.
	 *
	 * @param string $type   Dish type.
	 * @param array  $dish   Template input.
	 * @param array  $config Resolved config.
	 * @return array score, completeness, breakdown, warnings.
	 */
	private static function dish( $type, $dish, $config ) {
		if ( 'full_english' === $type ) {
			return self::full_english( $dish, $config );
		}
		if ( 'avocado_toast' === $type ) {
			$availability = isset( $dish['availability'] ) ? strtolower( trim( (string) $dish['availability'] ) ) : 'unknown';
			if ( 'not_available' === $availability || 'not_ordered' === $availability ) {
				return array(
					'score'        => null,
					'completeness' => 0.0,
					'breakdown'    => array( 'availability' => $availability ),
					'warnings'     => array( 'not_available' === $availability ? 'dish_not_available' : 'dish_not_ordered' ),
				);
			}
			$result = self::weighted_template( $dish, $config['avocado_toast'] );
			$result['breakdown']['availability'] = $availability;
			if ( 'ordered' !== $availability ) {
				// Ratings present but availability unrecorded: score what
				// was eaten, and say so.
				$result['warnings'][] = 'dish_availability_unknown';
			}
			return $result;
		}
		return self::weighted_template( $dish, $config['other_dish'] );
	}

	/**
	 * A flat weighted template (avocado, other): missing elements
	 * re-normalise, completeness is the present share of template weight.
	 *
	 * @param array $dish    Template input.
	 * @param array $weights Template weights.
	 * @return array
	 */
	private static function weighted_template( $dish, $weights ) {
		$values  = array();
		$present = 0.0;
		$total   = 0.0;
		foreach ( $weights as $key => $weight ) {
			$values[ $key ] = isset( $dish[ $key ] ) ? self::num( $dish[ $key ] ) : null;
			$total         += (float) $weight;
			if ( null !== $values[ $key ] ) {
				$present += (float) $weight;
			}
		}
		return array(
			'score'        => self::weighted( $values, $weights ),
			'completeness' => $total > 0 ? $present / $total : 0.0,
			'breakdown'    => array( 'elements' => $values, 'weights' => $weights ),
			'warnings'     => array(),
		);
	}

	/**
	 * Full English: component quality, benchmark coverage, toast and table.
	 *
	 * @param array $dish   Template input.
	 * @param array $config Resolved config.
	 * @return array
	 */
	private static function full_english( $dish, $config ) {
		$fe         = $config['full_english'];
		$core       = array_values( (array) $fe['core_components'] );
		$components = isset( $dish['components'] ) && is_array( $dish['components'] ) ? $dish['components'] : array();

		$states  = array();
		$scored  = array();
		foreach ( $components as $code => $component ) {
			$component = is_array( $component ) ? $component : array();
			$state     = isset( $component['state'] ) ? strtolower( trim( (string) $component['state'] ) ) : 'unknown';
			if ( ! in_array( $state, array( 'served', 'not_offered', 'sold_out', 'declined', 'swapped', 'unknown' ), true ) ) {
				$state = 'unknown';
			}
			$score = isset( $component['score'] ) ? self::num( $component['score'] ) : null;
			$states[ $code ] = array( 'state' => $state, 'score' => $score );
			if ( ( 'served' === $state || 'swapped' === $state ) && null !== $score ) {
				$scored[ $code ] = $score;
			}
		}
		foreach ( $core as $code ) {
			if ( ! isset( $states[ $code ] ) ) {
				$states[ $code ] = array( 'state' => 'unknown', 'score' => null );
			}
		}

		$quality  = self::mean( array_values( $scored ) );
		$covered  = 0;
		$eligible = 0;
		$known    = 0;
		$scorable = 0;
		$core_scored = 0;
		foreach ( $core as $code ) {
			$state = $states[ $code ]['state'];
			if ( 'unknown' !== $state ) {
				$known++;
			}
			if ( 'served' === $state || 'swapped' === $state ) {
				$covered++;
				$eligible++;
				$scorable++;
				if ( isset( $scored[ $code ] ) ) {
					$core_scored++;
				}
			} elseif ( 'not_offered' === $state || 'sold_out' === $state ) {
				$eligible++;
			} elseif ( 'unknown' === $state ) {
				$scorable++;
			}
			// Declined: known evidence, excluded from quality and coverage.
		}
		$coverage = $eligible > 0 ? $covered / $eligible * 10 : null;

		// Toast and table. Toast 0 is a real score; condiments yes/no only.
		$table      = isset( $dish['toast_table'] ) && is_array( $dish['toast_table'] ) ? $dish['toast_table'] : array();
		$condiments = isset( $table['condiments'] ) && is_array( $table['condiments'] ) ? $table['condiments'] : array();
		$groups     = array();
		$group_comp = array();
		foreach ( array( 'core', 'extras' ) as $group ) {
			$codes = array_values( (array) $fe['condiments'][ $group ] );
			$yes   = 0;
			$no    = 0;
			foreach ( $codes as $code ) {
				$answer = isset( $condiments[ $code ] ) ? $condiments[ $code ] : 'unknown';
				if ( true === $answer ) {
					$answer = 'yes';
				} elseif ( false === $answer ) {
					$answer = 'no';
				}
				$answer = strtolower( trim( (string) $answer ) );
				if ( 'yes' === $answer ) {
					$yes++;
				} elseif ( 'no' === $answer ) {
					$no++;
				}
			}
			$groups[ $group ]     = ( $yes + $no ) > 0 ? $yes / ( $yes + $no ) * 10 : null;
			$group_comp[ $group ] = $codes ? ( $yes + $no ) / count( $codes ) : 0.0;
		}
		$condiment_weights = array( 'core' => $fe['condiments']['core_weight'], 'extras' => $fe['condiments']['extras_weight'] );
		$condiment_score   = self::weighted( $groups, $condiment_weights );
		$condiment_total   = (float) $condiment_weights['core'] + (float) $condiment_weights['extras'];
		$condiment_comp    = $condiment_total > 0
			? ( $group_comp['core'] * (float) $condiment_weights['core'] + $group_comp['extras'] * (float) $condiment_weights['extras'] ) / $condiment_total
			: 0.0;

		$parts = array(
			'toast'      => isset( $table['toast'] ) ? self::num( $table['toast'] ) : null,
			'butter'     => isset( $table['butter'] ) ? self::num( $table['butter'] ) : null,
			'condiments' => $condiment_score,
		);
		$toast_table = self::weighted( $parts, $fe['toast_table_parts'] );
		$part_total  = array_sum( array_map( 'floatval', (array) $fe['toast_table_parts'] ) );
		$table_comp  = 0.0;
		if ( $part_total > 0 ) {
			$table_comp = (
				( null !== $parts['toast'] ? (float) $fe['toast_table_parts']['toast'] : 0.0 )
				+ ( null !== $parts['butter'] ? (float) $fe['toast_table_parts']['butter'] : 0.0 )
				+ $condiment_comp * (float) $fe['toast_table_parts']['condiments']
			) / $part_total;
		}

		$weights = array(
			'component_quality' => $fe['component_quality'],
			'coverage'          => $fe['coverage'],
			'toast_table'       => $fe['toast_table'],
		);
		$score = self::weighted(
			array( 'component_quality' => $quality, 'coverage' => $coverage, 'toast_table' => $toast_table ),
			$weights
		);

		// Completeness by template weight: quality credited for scored
		// core components over those that could have been scored (served,
		// swapped or unknown), coverage for known states, toast and table
		// for its recorded parts.
		$total        = array_sum( array_map( 'floatval', $weights ) );
		$completeness = 0.0;
		if ( $total > 0 ) {
			$completeness = (
				( $scorable > 0 ? $core_scored / $scorable : 0.0 ) * (float) $weights['component_quality']
				+ ( $core ? $known / count( $core ) : 0.0 ) * (float) $weights['coverage']
				+ $table_comp * (float) $weights['toast_table']
			) / $total;
		}

		return array(
			'score'        => $score,
			'completeness' => $completeness,
			'breakdown'    => array(
				'component_quality' => $quality,
				'coverage'          => $coverage,
				'covered'           => $covered,
				'coverage_eligible' => $eligible,
				'components'        => $states,
				'toast_table'       => $toast_table,
				'toast_table_parts' => $parts,
				'condiments'        => $groups,
				'weights'           => $weights,
			),
			'warnings'     => array(),
		);
	}

	/**
	 * Drink: quality and presentation. Not ordered is complete evidence
	 * with no score; ordered but unrated is a warning, not a zero.
	 *
	 * @param array $drink  Drink input.
	 * @param array $config Resolved config.
	 * @return array
	 */
	private static function drink_module( $drink, $config ) {
		$ordered = isset( $drink['ordered'] ) ? $drink['ordered'] : null;
		if ( false === $ordered || 'not_ordered' === $ordered || 'no' === $ordered ) {
			return array( 'score' => null, 'completeness' => 1.0, 'not_ordered' => true, 'breakdown' => array( 'ordered' => false ), 'warnings' => array() );
		}
		$values = array(
			'quality'      => isset( $drink['quality'] ) ? self::num( $drink['quality'] ) : null,
			'presentation' => isset( $drink['presentation'] ) ? self::num( $drink['presentation'] ) : null,
		);
		$score    = self::weighted( $values, $config['drink'] );
		$warnings = array();
		if ( null === $score && ( true === $ordered || 'ordered' === $ordered || 'yes' === $ordered ) ) {
			$warnings[] = 'drink_unscored';
		}
		return array(
			'score'        => $score,
			'completeness' => self::present_share( $values, $config['drink'] ),
			'not_ordered'  => false,
			'breakdown'    => array( 'ordered' => $ordered, 'elements' => $values, 'weights' => $config['drink'] ),
			'warnings'     => $warnings,
		);
	}

	/**
	 * Service before penalty: staff mean, speed mean over the stages that
	 * apply, menu and ordering weighted; missing parts re-normalise.
	 *
	 * @param array $service Service input.
	 * @param array $config  Resolved config.
	 * @return array
	 */
	private static function service_module( $service, $config ) {
		$staff_values = array(
			'helpfulness' => isset( $service['helpfulness'] ) ? self::num( $service['helpfulness'] ) : null,
			'attitude'    => isset( $service['attitude'] ) ? self::num( $service['attitude'] ) : null,
		);
		$stages = array();
		foreach ( ( isset( $service['speed'] ) && is_array( $service['speed'] ) ? $service['speed'] : array() ) as $stage => $score ) {
			$stages[ $stage ] = self::num( $score );
		}
		$menu_input = isset( $service['menu'] ) && is_array( $service['menu'] ) ? $service['menu']
			: ( isset( $service['menu_ordering'] ) && is_array( $service['menu_ordering'] ) ? $service['menu_ordering'] : array() );
		$menu_values = array();
		foreach ( $config['service']['menu_ordering_parts'] as $key => $weight ) {
			$menu_values[ $key ] = isset( $menu_input[ $key ] ) ? self::num( $menu_input[ $key ] ) : null;
		}

		$parts = array(
			'staff'         => self::mean( array_values( $staff_values ) ),
			'speed'         => self::mean( array_values( $stages ) ),
			'menu_ordering' => self::weighted( $menu_values, $config['service']['menu_ordering_parts'] ),
		);
		$weights = array(
			'staff'         => $config['service']['staff'],
			'speed'         => $config['service']['speed'],
			'menu_ordering' => $config['service']['menu_ordering'],
		);

		$staff_present = 0;
		foreach ( $staff_values as $value ) {
			$staff_present += null !== $value ? 1 : 0;
		}
		$speed_present = 0;
		foreach ( $stages as $value ) {
			$speed_present += null !== $value ? 1 : 0;
		}
		$shares = array(
			'staff'         => $staff_present / 2,
			'speed'         => $stages ? $speed_present / count( $stages ) : 0.0,
			'menu_ordering' => self::present_share( $menu_values, $config['service']['menu_ordering_parts'] ),
		);

		return array(
			'score'        => self::weighted( $parts, $weights ),
			'completeness' => self::share_of( $shares, $weights ),
			'breakdown'    => array(
				'staff'         => $parts['staff'],
				'staff_values'  => $staff_values,
				'speed'         => $parts['speed'],
				'speed_stages'  => $stages,
				'menu_ordering' => $parts['menu_ordering'],
				'menu_values'   => $menu_values,
				'weights'       => $weights,
			),
		);
	}

	/**
	 * Venue comfort. Noise arrives raw (1 quiet to 5 very noisy) and is
	 * converted for comfort only; the raw value stays in the breakdown.
	 * A direct 'noise_comfort' score is accepted when no raw value exists.
	 *
	 * @param array $comfort Comfort input.
	 * @param array $config  Resolved config.
	 * @return array
	 */
	private static function comfort_module( $comfort, $config ) {
		$warnings = array();
		$noise    = null;
		$raw      = isset( $comfort['noise_raw'] ) ? $comfort['noise_raw'] : null;
		if ( null !== $raw && '' !== $raw ) {
			$conversion = (array) $config['comfort']['noise_conversion'];
			$key        = is_numeric( $raw ) && (float) $raw == (int) $raw ? (int) $raw : null;
			if ( null !== $key && isset( $conversion[ $key ] ) ) {
				$noise = (float) $conversion[ $key ];
			} elseif ( null !== $key && isset( $conversion[ (string) $key ] ) ) {
				$noise = (float) $conversion[ (string) $key ];
			} else {
				$warnings[] = 'noise_raw_invalid';
			}
		} elseif ( isset( $comfort['noise_comfort'] ) ) {
			$noise = self::num( $comfort['noise_comfort'] );
		}

		$table_basics = isset( $comfort['table_basics'] ) ? $comfort['table_basics'] : null;
		if ( is_bool( $table_basics ) ) {
			$table_basics = $table_basics ? 10 : 0;
		}
		$values = array(
			'atmosphere'       => isset( $comfort['atmosphere'] ) ? self::num( $comfort['atmosphere'] ) : null,
			'noise_comfort'    => $noise,
			'first_impression' => isset( $comfort['first_impression'] ) ? self::num( $comfort['first_impression'] ) : null,
			'disruption_free'  => isset( $comfort['disruption_free'] ) ? self::num( $comfort['disruption_free'] ) : null,
			'table_basics'     => self::num( $table_basics ),
		);
		$weights = array();
		foreach ( array_keys( $values ) as $key ) {
			$weights[ $key ] = $config['comfort'][ $key ];
		}
		return array(
			'score'        => self::weighted( $values, $weights ),
			'completeness' => self::present_share( $values, $weights ),
			'breakdown'    => array( 'elements' => $values, 'noise_raw' => $raw, 'weights' => $weights ),
			'warnings'     => $warnings,
		);
	}

	/**
	 * Value: dish value (or the mean of legacy dish values) plus overall.
	 *
	 * @param array $value  Value input.
	 * @param array $config Resolved config.
	 * @return array
	 */
	private static function value_module( $value, $config ) {
		$dish = null;
		if ( isset( $value['dishes'] ) && is_array( $value['dishes'] ) ) {
			$dish_values = array();
			foreach ( $value['dishes'] as $dish_value ) {
				$dish_values[] = self::num( $dish_value );
			}
			$dish = self::mean( $dish_values );
		} elseif ( isset( $value['dish'] ) ) {
			$dish = self::num( $value['dish'] );
		} elseif ( isset( $value['drink'] ) ) {
			$dish = self::num( $value['drink'] );
		}
		$values = array(
			'dish'    => $dish,
			'overall' => isset( $value['overall'] ) ? self::num( $value['overall'] ) : null,
		);
		return array(
			'score'        => self::weighted( $values, $config['value'] ),
			'completeness' => self::present_share( $values, $config['value'] ),
			'breakdown'    => array( 'elements' => $values, 'weights' => $config['value'] ),
		);
	}

	/**
	 * Present share of a weighted template, 0-1.
	 *
	 * @param array $values  Values by key.
	 * @param array $weights Weights by key.
	 * @return float
	 */
	private static function present_share( $values, $weights ) {
		$shares = array();
		foreach ( $weights as $key => $weight ) {
			$shares[ $key ] = isset( $values[ $key ] ) && null !== $values[ $key ] ? 1.0 : 0.0;
		}
		return self::share_of( $shares, $weights );
	}

	/**
	 * Weighted share where missing shares count as 0, unlike weighted().
	 *
	 * @param array $shares  Shares 0-1 by key.
	 * @param array $weights Weights by key.
	 * @return float
	 */
	private static function share_of( $shares, $weights ) {
		$total = 0.0;
		$sum   = 0.0;
		foreach ( $weights as $key => $weight ) {
			$weight = (float) $weight;
			if ( $weight <= 0 ) {
				continue;
			}
			$total += $weight;
			$sum   += ( isset( $shares[ $key ] ) ? (float) $shares[ $key ] : 0.0 ) * $weight;
		}
		return $total > 0 ? $sum / $total : 0.0;
	}
}
