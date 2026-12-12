<?php
/**
 * Plain WordPress admin: status/help screen and grouped settings.
 * Nothing in admin is styled for the club.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BRC_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
	}

	public static function menu() {
		add_menu_page(
			__( 'Breakfast Review Club', 'breakfast-review-club' ),
			__( 'Breakfast Reviews', 'breakfast-review-club' ),
			'brc_manage',
			'breakfast-review-club',
			array( __CLASS__, 'status_page' ),
			'dashicons-coffee',
			30
		);
		add_submenu_page(
			'breakfast-review-club',
			__( 'Status and help', 'breakfast-review-club' ),
			__( 'Status and help', 'breakfast-review-club' ),
			'brc_manage',
			'breakfast-review-club',
			array( __CLASS__, 'status_page' )
		);
		add_submenu_page(
			'breakfast-review-club',
			__( 'Settings', 'breakfast-review-club' ),
			__( 'Settings', 'breakfast-review-club' ),
			'brc_manage',
			'breakfast-review-club-settings',
			array( __CLASS__, 'settings_page' )
		);
	}

	public static function register_settings() {
		add_filter( 'option_page_capability_brc_settings_group', array( __CLASS__, 'settings_capability' ) );
		register_setting(
			'brc_settings_group',
			BRC_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'BRC_Settings', 'sanitize' ),
				'default'           => BRC_Settings::defaults(),
			)
		);
	}

	/**
	 * Saving settings needs the plugin capability, not a role name.
	 *
	 * @return string
	 */
	public static function settings_capability() {
		return 'brc_manage';
	}

	/**
	 * Status and help: versions, tables, method seed, closed
	 * registration, and what this stage deliberately does not do.
	 */
	public static function status_page() {
		global $wpdb;
		if ( ! current_user_can( 'brc_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'breakfast-review-club' ) );
		}
		$settings = BRC_Settings::get();
		$methods  = BRC_DB::table( 'brc_method_versions' );
		// Table name comes from code, never from input.
		$method = $wpdb->get_row( "SELECT version_label, status FROM $methods WHERE status = 'active' ORDER BY id DESC LIMIT 1", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Breakfast Review Club', 'breakfast-review-club' ); ?></h1>
			<p><?php esc_html_e( 'Phase 1: scoring, venues, review forms, practical facts, moderation, public shortcodes, map, private import and hardening. Registration remains closed.', 'breakfast-review-club' ); ?></p>
			<table class="widefat striped" style="max-width:760px">
				<tbody>
					<tr><th scope="row"><?php esc_html_e( 'Plugin version', 'breakfast-review-club' ); ?></th><td><?php echo esc_html( BRC_VERSION ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Database version', 'breakfast-review-club' ); ?></th><td><?php echo esc_html( (string) get_option( 'brc_db_version', '' ) ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Active method version', 'breakfast-review-club' ); ?></th>
						<td><?php echo $method ? esc_html( $method['version_label'] . ' (' . $method['status'] . ')' ) : esc_html__( 'None found — deactivate and reactivate the plugin.', 'breakfast-review-club' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Public registration', 'breakfast-review-club' ); ?></th>
						<td><?php echo empty( $settings['members']['registration_open'] ) ? esc_html__( 'Closed and enforced. Administrators can still create users.', 'breakfast-review-club' ) : esc_html__( 'Setting is open; WordPress registration is not switched on by this plugin.', 'breakfast-review-club' ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Uninstall', 'breakfast-review-club' ); ?></th>
						<td><?php echo empty( $settings['data']['delete_data_on_uninstall'] ) ? esc_html__( 'Data is kept on uninstall.', 'breakfast-review-club' ) : esc_html__( 'Data will be deleted on uninstall.', 'breakfast-review-club' ); ?></td></tr>
				</tbody>
			</table>
			<h2><?php esc_html_e( 'Tables', 'breakfast-review-club' ); ?></h2>
			<table class="widefat striped" style="max-width:760px">
				<thead><tr><th><?php esc_html_e( 'Table', 'breakfast-review-club' ); ?></th><th><?php esc_html_e( 'Present', 'breakfast-review-club' ); ?></th><th><?php esc_html_e( 'Rows', 'breakfast-review-club' ); ?></th></tr></thead>
				<tbody>
				<?php
				foreach ( BRC_DB::table_names() as $name ) {
					$table = BRC_DB::table( $name );
					$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
					$rows  = $found ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table" ) : 0; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from code.
					echo '<tr><td><code>' . esc_html( $table ) . '</code></td><td>'
						. ( $found ? esc_html__( 'Yes', 'breakfast-review-club' ) : '<strong>' . esc_html__( 'Missing', 'breakfast-review-club' ) . '</strong>' )
						. '</td><td>' . esc_html( (string) $rows ) . '</td></tr>';
				}
				?>
				</tbody>
			</table>
			<h2><?php esc_html_e( 'Help', 'breakfast-review-club' ); ?></h2>
			<p><?php esc_html_e( 'Scores answer "how good was it?"; dated facts answer "will it work for me?". Accessibility and practical facts carry zero headline points, unknown is never zero or no, and a legacy joint visit counts once. Those rules are built in and are not settings.', 'breakfast-review-club' ); ?></p>
			<p><?php esc_html_e( 'Scoring weights live in the versioned method record, not in Settings, so a future change creates a new method version rather than silently rewriting history.', 'breakfast-review-club' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Field definitions: group => label and fields of
	 * key => array( label, type, description ).
	 *
	 * @return array
	 */
	private static function fields() {
		return array(
			'scoring'       => array(
				'label'  => __( 'Scoring', 'breakfast-review-club' ),
				'fields' => array(
					'minimum_dish_weight_percent' => array( __( 'Minimum dish template weight (%)', 'breakfast-review-club' ), 'number', __( 'A food headline needs at least this share of the dish template by weight.', 'breakfast-review-club' ) ),
					'include_single_visit_venues' => array( __( 'Include single-visit venues in rankings', 'breakfast-review-club' ), 'checkbox', __( 'Evidence counts are always shown either way.', 'breakfast-review-club' ) ),
					'stale_evidence_months'       => array( __( 'Stale evidence after (months)', 'breakfast-review-club' ), 'number', __( 'Older evidence is flagged as needing a revisit. No hidden recency decay.', 'breakfast-review-club' ) ),
				),
			),
			'reviews'       => array(
				'label'  => __( 'Reviews', 'breakfast-review-club' ),
				'fields' => array(
					'template_full_english'  => array( __( 'Full English template', 'breakfast-review-club' ), 'checkbox', '' ),
					'template_avocado_toast' => array( __( 'Avocado on toast template', 'breakfast-review-club' ), 'checkbox', '' ),
					'template_other'         => array( __( 'Generic other breakfast template', 'breakfast-review-club' ), 'checkbox', '' ),
					'template_drink_only'    => array( __( 'Drink-only template', 'breakfast-review-club' ), 'checkbox', __( 'Drink-only visits have no breakfast headline.', 'breakfast-review-club' ) ),
					'photo_limit_per_review' => array( __( 'Photos per review', 'breakfast-review-club' ), 'number', '' ),
					'menu_limit_per_visit'   => array( __( 'Menu images per visit', 'breakfast-review-club' ), 'number', '' ),
					'edit_window_days'       => array( __( 'Edit window (days)', 'breakfast-review-club' ), 'number', __( '0 means no time limit. Published edits return to moderation.', 'breakfast-review-club' ) ),
					'repeat_visit_days'      => array( __( 'Minimum repeat-visit interval (days)', 'breakfast-review-club' ), 'number', __( '0 means no minimum.', 'breakfast-review-club' ) ),
				),
			),
			'members'       => array(
				'label'  => __( 'Members', 'breakfast-review-club' ),
				'fields' => array(
					'registration_open'             => array( __( 'Registration open', 'breakfast-review-club' ), 'checkbox', __( 'Off is enforced: no public sign-up route. On does not switch WordPress registration on by itself.', 'breakfast-review-club' ) ),
					'approval_required'             => array( __( 'Manual approval required', 'breakfast-review-club' ), 'checkbox', '' ),
					'collect_demographics'          => array( __( 'Collect date of birth and sex at registration', 'breakfast-review-club' ), 'checkbox', __( 'Private table only, never public. Fields and wording arrive in 0.6.0.', 'breakfast-review-club' ) ),
					'demographic_min_segment'       => array( __( 'Aggregate reporting: minimum reviewers in a segment', 'breakfast-review-club' ), 'number', '' ),
					'demographic_min_venue_reviews' => array( __( 'Aggregate reporting: minimum reviews for a venue breakdown', 'breakfast-review-club' ), 'number', '' ),
					'demographic_purpose' => array( __( 'Demographic purpose wording', 'breakfast-review-club' ), 'text', __( 'Confirm exact wording before registration ever opens.', 'breakfast-review-club' ) ),
					'sex_options' => array( __( 'Sex options (comma separated)', 'breakfast-review-club' ), 'text', '' ),
					'registration_wording' => array( __( 'Closed registration wording', 'breakfast-review-club' ), 'text', '' ),
				),
			),
			'display'       => array(
				'label'  => __( 'Display', 'breakfast-review-club' ),
				'fields' => array(
					'map_provider'    => array( __( 'Map provider', 'breakfast-review-club' ), 'map_provider', __( 'Subject to the tile policy check in 0.8.0.', 'breakfast-review-club' ) ),
					'public_decimals' => array( __( 'Public decimal places', 'breakfast-review-club' ), 'number', __( 'Rankings always use unrounded values.', 'breakfast-review-club' ) ),
					'scope_label'     => array( __( 'Scope label', 'breakfast-review-club' ), 'text', '' ),
					'map_centre_lat'  => array( __( 'Map centre latitude', 'breakfast-review-club' ), 'text', __( 'Optional. Leave blank to fit the pins.', 'breakfast-review-club' ) ),
					'map_centre_lng'  => array( __( 'Map centre longitude', 'breakfast-review-club' ), 'text', '' ),
					'map_tile_url' => array( __( 'Map tile URL', 'breakfast-review-club' ), 'text', __( 'HTTPS template with {z}, {x} and {y}. Respect the provider tile policy.', 'breakfast-review-club' ) ),
					'map_attribution' => array( __( 'Map attribution', 'breakfast-review-club' ), 'text', '' ),
					'social_drafts_enabled' => array( __( 'Prepare social drafts for separate approval', 'breakfast-review-club' ), 'checkbox', __( 'Drafts only. This plugin never posts to social media.', 'breakfast-review-club' ) ),
				),
			),
			'notifications' => array(
				'label'  => __( 'Notifications', 'breakfast-review-club' ),
				'fields' => array(
					'notifications_enabled' => array( __( 'Notifications enabled', 'breakfast-review-club' ), 'checkbox', __( 'Editable templates arrive with moderation in 0.6.0.', 'breakfast-review-club' ) ),
					'admin_email'           => array( __( 'Notification email', 'breakfast-review-club' ), 'email', __( 'Blank means the site admin email.', 'breakfast-review-club' ) ),
				),
			),
			'data'          => array(
				'label'  => __( 'Data', 'breakfast-review-club' ),
				'fields' => array(
					'delete_data_on_uninstall' => array( __( 'Delete all plugin data on uninstall', 'breakfast-review-club' ), 'checkbox', __( 'Off by default: uninstall keeps tables and settings.', 'breakfast-review-club' ) ),
				),
			),
		);
	}

	public static function settings_page() {
		if ( ! current_user_can( 'brc_manage' ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'breakfast-review-club' ) );
		}
		$settings = BRC_Settings::get();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Breakfast Review Club settings', 'breakfast-review-club' ); ?></h1>
			<p><?php esc_html_e( 'Scoring weights are in the versioned method record, not here. Method integrity rules are built in and cannot be toggled.', 'breakfast-review-club' ); ?></p>
			<form method="post" action="options.php">
				<?php settings_fields( 'brc_settings_group' ); ?>
				<?php foreach ( self::fields() as $group => $definition ) : ?>
					<h2><?php echo esc_html( $definition['label'] ); ?></h2>
					<table class="form-table" role="presentation">
						<?php
						foreach ( $definition['fields'] as $key => $field ) {
							$id    = 'brc-' . $group . '-' . $key;
							$name  = BRC_Settings::OPTION . '[' . $group . '][' . $key . ']';
							$value = $settings[ $group ][ $key ];
							echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field[0] ) . '</label></th><td>';
							if ( 'checkbox' === $field[1] ) {
								echo '<input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1" ' . checked( 1, (int) $value, false ) . ' />';
							} elseif ( 'map_provider' === $field[1] ) {
								echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '">';
								foreach ( array(
									'openstreetmap' => __( 'OpenStreetMap-based', 'breakfast-review-club' ),
									'google'        => __( 'Google Maps', 'breakfast-review-club' ),
									'none'          => __( 'No map', 'breakfast-review-club' ),
								) as $option => $label ) {
									echo '<option value="' . esc_attr( $option ) . '" ' . selected( $option, $value, false ) . '>' . esc_html( $label ) . '</option>';
								}
								echo '</select>';
							} elseif ( 'number' === $field[1] ) {
								echo '<input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
							} elseif ( 'email' === $field[1] ) {
								echo '<input type="email" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
							} else {
								echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" />';
							}
							if ( '' !== $field[2] ) {
								echo '<p class="description">' . esc_html( $field[2] ) . '</p>';
							}
							echo '</td></tr>';
						}
						?>
					</table>
				<?php endforeach; ?>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}
}
