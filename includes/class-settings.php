<?php
/**
 * Settings Page - Plugin configuration and data management.
 *
 * @package ayudawp/widget-visibility-control
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Handles the plugin settings page.
 *
 * @since 1.0.0
 */
class AyudaWP_WVC_Settings {

	/**
	 * Initialize settings.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_scripts' ) );
		add_action( 'wp_ajax_ayudawp_wvc_clean_legacy', array( __CLASS__, 'ajax_clean_legacy' ) );
		add_action( 'wp_ajax_ayudawp_wvc_remigrate', array( __CLASS__, 'ajax_remigrate' ) );
	}

	/**
	 * Add settings page to admin menu.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function add_settings_page() {
		add_theme_page(
			__( 'Widget Visibility Control', 'widget-visibility-control' ),
			__( 'Widget Visibility', 'widget-visibility-control' ),
			'manage_options',
			'widget-visibility-control',
			array( __CLASS__, 'render_settings_page' )
		);
	}

	/**
	 * Register plugin settings.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function register_settings() {
		register_setting(
			'ayudawp_wvc_settings',
			AYUDAWP_WVC_SETTINGS_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_settings' ),
			)
		);
	}

	/**
	 * Sanitize settings.
	 *
	 * @since 1.0.0
	 * @param array $input Settings input.
	 * @return array Sanitized settings.
	 */
	public static function sanitize_settings( $input ) {
		$sanitized = array();
		$sanitized['keep_legacy_data'] = ! empty( $input['keep_legacy_data'] );
		return $sanitized;
	}

	/**
	 * Enqueue admin scripts for settings page.
	 *
	 * @since 1.0.0
	 * @param string $hook_suffix The current admin page.
	 * @return void
	 */
	public static function enqueue_admin_scripts( $hook_suffix ) {
		if ( 'appearance_page_widget-visibility-control' !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script(
			'ayudawp-wvc-admin-settings',
			AYUDAWP_WVC_PLUGIN_URL . 'assets/js/admin-settings.js',
			array( 'jquery' ),
			AYUDAWP_WVC_VERSION,
			true
		);

		wp_localize_script(
			'ayudawp-wvc-admin-settings',
			'ayudawp_wvc_settings',
			array(
				'clean_nonce'     => wp_create_nonce( 'ayudawp_wvc_clean_legacy' ),
				'remigrate_nonce' => wp_create_nonce( 'ayudawp_wvc_remigrate' ),
				'confirm_clean'   => __( 'Are you sure? This will remove Jetpack format data from all widgets. This action cannot be undone.', 'widget-visibility-control' ),
				'cleaning'        => __( 'Cleaning...', 'widget-visibility-control' ),
				'importing'       => __( 'Importing...', 'widget-visibility-control' ),
				'clean_button'    => __( 'Remove Jetpack format data', 'widget-visibility-control' ),
				'reimport_button' => __( 'Re-import visibility rules', 'widget-visibility-control' ),
			)
		);

		// Inline styles for the settings page.
		$custom_css = '
			.ayudawp-wvc-wrap {
				max-width: 1200px;
			}
			.ayudawp-wvc-row {
				display: flex;
				gap: 20px;
				margin-top: 20px;
			}
			.ayudawp-wvc-row .card {
				flex: 1;
				margin: 0;
				max-width: none;
			}
			.ayudawp-wvc-promo {
				background: linear-gradient(135deg, #1e3a5f 0%, #2c5282 100%);
				color: #fff;
				border: none;
			}
			.ayudawp-wvc-promo h2 {
				color: #fff;
				border-bottom: 1px solid rgba(255,255,255,0.2);
				padding-bottom: 10px;
			}
			.ayudawp-wvc-promo p {
				color: rgba(255,255,255,0.9);
				font-size: 14px;
				line-height: 1.6;
			}
			.ayudawp-wvc-promo ul {
				color: rgba(255,255,255,0.9);
				margin: 15px 0 20px 20px;
			}
			.ayudawp-wvc-promo li {
				margin-bottom: 8px;
			}
			.ayudawp-wvc-promo .button-primary {
				background: #fff;
				color: #1e3a5f;
				border: none;
				font-weight: 600;
				padding: 8px 20px;
				height: auto;
				font-size: 14px;
			}
			.ayudawp-wvc-promo .button-primary:hover {
				background: #f0f0f0;
				color: #1e3a5f;
			}
			@media screen and (max-width: 782px) {
				.ayudawp-wvc-row {
					flex-direction: column;
				}
			}
		';
		wp_add_inline_style( 'common', $custom_css );
	}

	/**
	 * Render the settings page.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$settings         = get_option( AYUDAWP_WVC_SETTINGS_OPTION, array() );
		$conditions_count = AyudaWP_WVC_Data_Manager::get_conditions_count();
		$legacy_count     = AyudaWP_WVC_Data_Manager::count_legacy_conditions();
		$migration_data   = get_option( AYUDAWP_WVC_MIGRATED_OPTION, array() );

		?>
		<div class="wrap ayudawp-wvc-wrap">
			<h1><?php esc_html_e( 'Widget Visibility Control', 'widget-visibility-control' ); ?></h1>

			<!-- First row: Status + Management -->
			<div class="ayudawp-wvc-row">
				<div class="card">
					<h2><?php esc_html_e( 'Data Status', 'widget-visibility-control' ); ?></h2>
					
					<table class="form-table" role="presentation">
						<tr>
							<th scope="row"><?php esc_html_e( 'Widgets with visibility rules', 'widget-visibility-control' ); ?></th>
							<td>
								<strong><?php echo esc_html( $conditions_count ); ?></strong>
								<?php esc_html_e( 'widgets configured', 'widget-visibility-control' ); ?>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php esc_html_e( 'Legacy data (Jetpack format)', 'widget-visibility-control' ); ?></th>
							<td>
								<?php if ( $legacy_count > 0 ) : ?>
									<strong style="color: #dba617;"><?php echo esc_html( $legacy_count ); ?></strong>
									<?php esc_html_e( 'widgets with legacy data', 'widget-visibility-control' ); ?>
									<p class="description">
										<?php esc_html_e( 'Legacy data is stored in the original Jetpack format within each widget.', 'widget-visibility-control' ); ?>
									</p>
								<?php else : ?>
									<span style="color: #00a32a;">&#10003;</span>
									<?php esc_html_e( 'No legacy data found', 'widget-visibility-control' ); ?>
								<?php endif; ?>
							</td>
						</tr>
						<?php if ( ! empty( $migration_data ) ) : ?>
						<tr>
							<th scope="row"><?php esc_html_e( 'Last migration', 'widget-visibility-control' ); ?></th>
							<td>
								<?php
								printf(
									/* translators: 1: version number, 2: date */
									esc_html__( 'Version %1$s on %2$s', 'widget-visibility-control' ),
									esc_html( $migration_data['version'] ?? '1.0.0' ),
									esc_html( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $migration_data['timestamp'] ?? 0 ) )
								);
								?>
							</td>
						</tr>
						<?php endif; ?>
					</table>
				</div>

				<div class="card">
					<h2><?php esc_html_e( 'Data Management', 'widget-visibility-control' ); ?></h2>
					
					<p>
						<button type="button" class="button" id="ayudawp-wvc-clean-legacy" <?php disabled( $legacy_count === 0 ); ?>>
							<?php esc_html_e( 'Remove Jetpack format data', 'widget-visibility-control' ); ?>
						</button>
					</p>
					<p class="description">
						<?php esc_html_e( 'Removes visibility conditions stored in Jetpack format from widgets.', 'widget-visibility-control' ); ?>
					</p>
					<div id="ayudawp-wvc-clean-result" style="margin-top: 10px;"></div>

					<hr style="margin: 20px 0;">

					<p>
						<button type="button" class="button" id="ayudawp-wvc-remigrate">
							<?php esc_html_e( 'Re-import visibility rules', 'widget-visibility-control' ); ?>
						</button>
					</p>
					<p class="description">
						<?php esc_html_e( 'Re-reads and imports conditions from widgets (Jetpack format).', 'widget-visibility-control' ); ?>
					</p>
					<div id="ayudawp-wvc-remigrate-result" style="margin-top: 10px;"></div>
				</div>
			</div>

			<!-- Second row: How it works + Promo -->
			<div class="ayudawp-wvc-row">
				<div class="card">
					<h2><?php esc_html_e( 'How it works', 'widget-visibility-control' ); ?></h2>
					<p><?php esc_html_e( 'This plugin stores widget visibility rules in its own database option, separate from the original Jetpack format.', 'widget-visibility-control' ); ?></p>
					<ul style="list-style: disc; margin-left: 20px;">
						<li><?php esc_html_e( 'On first activation, existing rules (from Jetpack) are automatically imported.', 'widget-visibility-control' ); ?></li>
						<li><?php esc_html_e( 'New rules you create are saved in our own format.', 'widget-visibility-control' ); ?></li>
						<li><?php esc_html_e( 'Legacy data remains in widgets until you clean it manually.', 'widget-visibility-control' ); ?></li>
						<li><?php esc_html_e( 'Uninstalling the plugin removes only our data, not the legacy format.', 'widget-visibility-control' ); ?></li>
					</ul>
				</div>

				<div class="card ayudawp-wvc-promo">
					<h2><?php esc_html_e( 'WordPress Maintenance Services', 'widget-visibility-control' ); ?></h2>
					<p><?php esc_html_e( 'Keep your WordPress site secure, fast, and always up to date with our professional maintenance services.', 'widget-visibility-control' ); ?></p>
					<ul style="list-style: disc;">
						<li><?php esc_html_e( 'Security monitoring and malware protection', 'widget-visibility-control' ); ?></li>
						<li><?php esc_html_e( 'Regular backups and updates', 'widget-visibility-control' ); ?></li>
						<li><?php esc_html_e( 'Performance optimization', 'widget-visibility-control' ); ?></li>
						<li><?php esc_html_e( 'Priority technical support', 'widget-visibility-control' ); ?></li>
					</ul>
					<p>
						<a href="https://mantenimiento.ayudawp.com/" target="_blank" rel="noopener" class="button button-primary">
							<?php esc_html_e( 'Learn more', 'widget-visibility-control' ); ?>
						</a>
					</p>
				</div>
			</div>

		</div>
		<?php
	}

	/**
	 * AJAX handler to clean legacy data.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function ajax_clean_legacy() {
		check_ajax_referer( 'ayudawp_wvc_clean_legacy', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'widget-visibility-control' ) ) );
		}

		$result = AyudaWP_WVC_Data_Manager::clean_legacy_data();

		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: %d: number of widgets cleaned */
				_n(
					'Cleaned legacy data from %d widget.',
					'Cleaned legacy data from %d widgets.',
					$result['cleaned'],
					'widget-visibility-control'
				),
				$result['cleaned']
			),
			'cleaned' => $result['cleaned'],
		) );
	}

	/**
	 * AJAX handler to re-migrate data.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function ajax_remigrate() {
		check_ajax_referer( 'ayudawp_wvc_remigrate', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'widget-visibility-control' ) ) );
		}

		$result = AyudaWP_WVC_Data_Manager::migrate_from_legacy();

		update_option( AYUDAWP_WVC_MIGRATED_OPTION, array(
			'version'   => AYUDAWP_WVC_VERSION,
			'timestamp' => time(),
		) );

		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: %d: number of widgets imported */
				_n(
					'Imported visibility rules from %d widget.',
					'Imported visibility rules from %d widgets.',
					$result['migrated'],
					'widget-visibility-control'
				),
				$result['migrated']
			),
			'migrated' => $result['migrated'],
		) );
	}
}
