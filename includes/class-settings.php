<?php
/**
 * Settings Page - Plugin configuration, data management and Widget Logic import wizard.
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
	 * @return void
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_scripts' ) );
		add_action( 'wp_ajax_ayudawp_wvc_clean_legacy', array( __CLASS__, 'ajax_clean_legacy' ) );
		add_action( 'wp_ajax_ayudawp_wvc_remigrate', array( __CLASS__, 'ajax_remigrate' ) );
		add_action( 'wp_ajax_ayudawp_wvc_clean_wl', array( __CLASS__, 'ajax_clean_wl' ) );
	}

	/**
	 * Add settings page to admin menu.
	 *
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
	 * @param array $input Settings input.
	 * @return array Sanitized settings.
	 */
	public static function sanitize_settings( $input ) {
		$sanitized                     = array();
		$sanitized['keep_legacy_data'] = ! empty( $input['keep_legacy_data'] );
		return $sanitized;
	}

	/**
	 * Enqueue admin scripts for the settings page.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public static function enqueue_admin_scripts( $hook_suffix ) {
		if ( 'appearance_page_widget-visibility-control' !== $hook_suffix ) {
			return;
		}

		// Thickbox is needed by the promo banner "Install" links.
		add_thickbox();

		wp_enqueue_style(
			'ayudawp-wvc-admin-settings',
			AYUDAWP_WVC_PLUGIN_URL . 'assets/css/admin-settings.css',
			array( 'dashicons' ),
			AYUDAWP_WVC_VERSION
		);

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
				'clean_wl_nonce'  => wp_create_nonce( 'ayudawp_wvc_clean_wl' ),
				'confirm_clean'   => __( 'Are you sure? This will remove Jetpack format data from all widgets. This action cannot be undone.', 'widget-visibility-control' ),
				'confirm_wl'      => __( 'Are you sure? This will remove all Widget Logic data from the database. This action cannot be undone.', 'widget-visibility-control' ),
				'cleaning'        => __( 'Cleaning...', 'widget-visibility-control' ),
				'importing'       => __( 'Importing...', 'widget-visibility-control' ),
				'clean_button'    => __( 'Remove Jetpack format data', 'widget-visibility-control' ),
				'clean_wl_button' => __( 'Remove Widget Logic data', 'widget-visibility-control' ),
				'reimport_button' => __( 'Re-import visibility rules', 'widget-visibility-control' ),
			)
		);

		// Wizard-specific JS only loads when the Import/Export tab is active and there are candidates.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 'import-export' === $tab ) {
			wp_enqueue_script(
				'ayudawp-wvc-admin-wl-import',
				AYUDAWP_WVC_PLUGIN_URL . 'assets/js/admin-wl-import.js',
				array( 'jquery' ),
				AYUDAWP_WVC_VERSION,
				true
			);

			wp_localize_script(
				'ayudawp-wvc-admin-wl-import',
				'ayudawp_wvc_wl_import',
				array(
					'confirm_submit' => __( "You're about to apply the following:\n  %1\$d to import,\n  %2\$d as always visible,\n  %3\$d as always hidden,\n  %4\$d to skip.\nContinue?", 'widget-visibility-control' ),
					'no_decisions'   => __( 'No decisions selected.', 'widget-visibility-control' ),
				)
			);
		}
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'overview'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! in_array( $tab, array( 'overview', 'import-export' ), true ) ) {
			$tab = 'overview';
		}

		$base_url       = admin_url( 'themes.php?page=widget-visibility-control' );
		$overview_url   = $base_url . '&tab=overview';
		$import_url     = $base_url . '&tab=import-export';

		?>
		<div class="wrap ayudawp-wvc-wrap">
			<h1><?php esc_html_e( 'Widget Visibility Control', 'widget-visibility-control' ); ?></h1>

			<nav class="nav-tab-wrapper ayudawp-wvc-tabs" aria-label="<?php esc_attr_e( 'Sections', 'widget-visibility-control' ); ?>">
				<a href="<?php echo esc_url( $overview_url ); ?>" class="nav-tab <?php echo 'overview' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Overview', 'widget-visibility-control' ); ?>
				</a>
				<a href="<?php echo esc_url( $import_url ); ?>" class="nav-tab <?php echo 'import-export' === $tab ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Import / Export', 'widget-visibility-control' ); ?>
				</a>
			</nav>

			<?php
			if ( 'overview' === $tab ) {
				self::render_tab_overview( $import_url );
			} else {
				self::render_tab_import_export();
			}
			?>

			<?php self::render_promo_banner(); ?>
		</div>
		<?php
	}

	/**
	 * Overview tab: data status, "Coming from..." CTAs, how it works.
	 *
	 * @param string $import_url URL of the Import/Export tab.
	 * @return void
	 */
	private static function render_tab_overview( $import_url ) {
		$by_source     = AyudaWP_WVC_Data_Manager::count_conditions_by_source();
		$jetpack_count = AyudaWP_WVC_Data_Manager::count_legacy_conditions();
		$wl_count      = AyudaWP_WVC_Data_Manager::count_widget_logic_candidates();
		$migrations    = AyudaWP_WVC_Data_Manager::get_migrations();
		$date_fmt      = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );

		?>
		<div class="ayudawp-wvc-tab-content">

			<div class="card ayudawp-wvc-card ayudawp-wvc-summary">
				<h2><?php esc_html_e( 'Visibility rules', 'widget-visibility-control' ); ?></h2>

				<div class="ayudawp-wvc-summary-total">
					<span class="ayudawp-wvc-summary-number"><?php echo esc_html( $by_source['total'] ); ?></span>
					<span class="ayudawp-wvc-summary-label">
						<?php
						echo esc_html(
							_n( 'widget with rules', 'widgets with rules', $by_source['total'], 'widget-visibility-control' )
						);
						?>
					</span>
				</div>

				<?php if ( $by_source['total'] > 0 ) : ?>
					<ul class="ayudawp-wvc-summary-breakdown">
						<?php
						$rows = array(
							'widget-logic' => array(
								'label' => __( 'Imported from Widget Logic', 'widget-visibility-control' ),
								'count' => $by_source['widget-logic'],
							),
							'jetpack'      => array(
								'label' => __( 'Imported from Jetpack', 'widget-visibility-control' ),
								'count' => $by_source['jetpack'],
							),
							'manual'       => array(
								'label' => __( 'Created manually', 'widget-visibility-control' ),
								'count' => $by_source['manual'],
							),
						);
						foreach ( $rows as $src_key => $row ) :
							if ( 0 === $row['count'] ) {
								continue;
							}
							$migration_meta = isset( $migrations[ $src_key ] ) ? $migrations[ $src_key ] : null;
							$when           = '';
							if ( $migration_meta && ! empty( $migration_meta['timestamp'] ) ) {
								$when = date_i18n( $date_fmt, (int) $migration_meta['timestamp'] );
							}
							?>
							<li>
								<span class="ayudawp-wvc-summary-source"><?php echo esc_html( $row['label'] ); ?></span>
								<span class="ayudawp-wvc-summary-count"><?php echo esc_html( $row['count'] ); ?></span>
								<?php if ( '' !== $when ) : ?>
									<span class="ayudawp-wvc-summary-meta">&middot; <?php echo esc_html( $when ); ?></span>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="description"><?php esc_html_e( 'No visibility rules yet. Configure them per widget in Appearance > Widgets, or import from another plugin below.', 'widget-visibility-control' ); ?></p>
				<?php endif; ?>

				<?php if ( $jetpack_count > 0 || $wl_count > 0 ) : ?>
					<div class="ayudawp-wvc-summary-pending">
						<h3><?php esc_html_e( 'Pending data', 'widget-visibility-control' ); ?></h3>
						<ul>
							<?php if ( $wl_count > 0 ) : ?>
								<li>
									<span class="dashicons dashicons-warning" aria-hidden="true"></span>
									<strong><?php echo esc_html( $wl_count ); ?></strong>
									<?php esc_html_e( 'widgets with Widget Logic data ready to import', 'widget-visibility-control' ); ?>
									<a href="<?php echo esc_url( $import_url . '#widget-logic' ); ?>" class="button button-small"><?php esc_html_e( 'Review', 'widget-visibility-control' ); ?></a>
								</li>
							<?php endif; ?>
							<?php if ( $jetpack_count > 0 ) : ?>
								<li>
									<span class="dashicons dashicons-warning" aria-hidden="true"></span>
									<strong><?php echo esc_html( $jetpack_count ); ?></strong>
									<?php esc_html_e( 'widgets with Jetpack-format data', 'widget-visibility-control' ); ?>
									<a href="<?php echo esc_url( $import_url . '#jetpack' ); ?>" class="button button-small"><?php esc_html_e( 'Manage', 'widget-visibility-control' ); ?></a>
								</li>
							<?php endif; ?>
						</ul>
					</div>
				<?php endif; ?>
			</div>

			<div class="card ayudawp-wvc-card">
				<h2><?php esc_html_e( 'Coming from another plugin?', 'widget-visibility-control' ); ?></h2>
				<p><?php esc_html_e( 'Bring your existing visibility rules over. Each tool has its own section in Import / Export.', 'widget-visibility-control' ); ?></p>
				<ul class="ayudawp-wvc-cta-list">
					<li>
						<div class="ayudawp-wvc-cta-text">
							<strong><?php esc_html_e( 'Coming from Jetpack?', 'widget-visibility-control' ); ?></strong>
							<span><?php esc_html_e( 'Jetpack rules are imported automatically. Re-run the import or clean the legacy data here.', 'widget-visibility-control' ); ?></span>
						</div>
						<a href="<?php echo esc_url( $import_url . '#jetpack' ); ?>" class="button"><?php esc_html_e( 'Open section', 'widget-visibility-control' ); ?></a>
					</li>
					<li>
						<div class="ayudawp-wvc-cta-text">
							<strong><?php esc_html_e( 'Coming from Widget Logic?', 'widget-visibility-control' ); ?></strong>
							<span><?php esc_html_e( 'Assisted import that translates Widget Logic PHP rules (5.x and 6.x). You decide per widget what to do with code we cannot translate.', 'widget-visibility-control' ); ?></span>
						</div>
						<a href="<?php echo esc_url( $import_url . '#widget-logic' ); ?>" class="button"><?php esc_html_e( 'Open section', 'widget-visibility-control' ); ?></a>
					</li>
					<li>
						<div class="ayudawp-wvc-cta-text">
							<strong><?php esc_html_e( 'Coming from Widget Options?', 'widget-visibility-control' ); ?></strong>
							<span><?php esc_html_e( 'No automatic importer yet. The most common visibility scenarios are supported here — configure them manually.', 'widget-visibility-control' ); ?></span>
						</div>
						<a href="<?php echo esc_url( $import_url . '#widget-options' ); ?>" class="button"><?php esc_html_e( 'Open section', 'widget-visibility-control' ); ?></a>
					</li>
				</ul>
			</div>

			<div class="card ayudawp-wvc-card">
				<h2><?php esc_html_e( 'How it works', 'widget-visibility-control' ); ?></h2>
				<p><?php esc_html_e( 'Your visibility rules are stored independently from Jetpack, Widget Logic, or other plugins. That keeps your data portable and safe from third-party changes.', 'widget-visibility-control' ); ?></p>
				<ul style="list-style: disc; margin-left: 20px;">
					<li><?php esc_html_e( 'Jetpack rules are imported automatically on first activation; you can re-run the import any time.', 'widget-visibility-control' ); ?></li>
					<li><?php esc_html_e( 'Widget Logic rules are imported on demand via the assisted wizard.', 'widget-visibility-control' ); ?></li>
					<li><?php esc_html_e( 'New rules you create live in our own option — original third-party data is preserved.', 'widget-visibility-control' ); ?></li>
					<li><?php esc_html_e( 'Cleanup actions per source let you delete legacy data when you are ready.', 'widget-visibility-control' ); ?></li>
				</ul>
			</div>

		</div>
		<?php
	}

	/**
	 * Import / Export tab: Jetpack section, Widget Logic wizard, Widget Options placeholder, Export placeholder.
	 *
	 * @return void
	 */
	private static function render_tab_import_export() {
		// Success notice after applying a Widget Logic import.
		if ( isset( $_GET['wl_imported'] ) || isset( $_GET['wl_hidden'] ) || isset( $_GET['wl_visible'] ) || isset( $_GET['wl_skipped'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$imported = isset( $_GET['wl_imported'] ) ? absint( wp_unslash( $_GET['wl_imported'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$hidden   = isset( $_GET['wl_hidden'] ) ? absint( wp_unslash( $_GET['wl_hidden'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$visible  = isset( $_GET['wl_visible'] ) ? absint( wp_unslash( $_GET['wl_visible'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$skipped  = isset( $_GET['wl_skipped'] ) ? absint( wp_unslash( $_GET['wl_skipped'] ) ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			?>
			<div class="notice notice-success is-dismissible">
				<p>
					<?php
					printf(
						/* translators: 1: imported count, 2: set-hidden count, 3: set-visible count, 4: skipped count. */
						esc_html__( 'Widget Logic import applied: %1$d imported, %2$d set as always hidden, %3$d as always visible, %4$d skipped.', 'widget-visibility-control' ),
						(int) $imported,
						(int) $hidden,
						(int) $visible,
						(int) $skipped
					);
					?>
				</p>
			</div>
			<?php
		}

		$jetpack_count = AyudaWP_WVC_Data_Manager::count_legacy_conditions();
		$wl_count      = AyudaWP_WVC_Data_Manager::count_widget_logic_candidates();
		$wl_active     = AyudaWP_WVC_Widget_Logic_Migrator::is_widget_logic_active();
		?>
		<div class="ayudawp-wvc-tab-content">

			<div class="card ayudawp-wvc-card" id="jetpack">
				<h2><?php esc_html_e( 'Jetpack', 'widget-visibility-control' ); ?></h2>
				<p><?php esc_html_e( 'Jetpack Widget Visibility uses the same data format as this plugin. Rules are imported automatically on activation; you can re-run the import or remove the legacy data here.', 'widget-visibility-control' ); ?></p>

				<?php if ( 0 === $jetpack_count ) : ?>
					<p class="ayudawp-wvc-last-import">
						<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<?php esc_html_e( 'No Jetpack-format data left in widget instances. Any imported rules now live in this plugin\'s own storage.', 'widget-visibility-control' ); ?>
					</p>
				<?php endif; ?>

				<p>
					<button type="button" class="button" id="ayudawp-wvc-remigrate" <?php disabled( 0 === $jetpack_count ); ?>>
						<?php esc_html_e( 'Re-import visibility rules', 'widget-visibility-control' ); ?>
					</button>
					<button type="button" class="button" id="ayudawp-wvc-clean-legacy" <?php disabled( 0 === $jetpack_count ); ?>>
						<?php esc_html_e( 'Remove Jetpack format data', 'widget-visibility-control' ); ?>
					</button>
				</p>
				<p class="description">
					<?php esc_html_e( 'Re-import re-reads conditions from widgets in Jetpack format. Remove deletes the legacy keys from each widget instance. Both act on the legacy copies only — your imported rules in this plugin are not affected.', 'widget-visibility-control' ); ?>
				</p>
				<div id="ayudawp-wvc-remigrate-result" style="margin-top:10px;"></div>
				<div id="ayudawp-wvc-clean-result" style="margin-top:10px;"></div>
			</div>

			<div class="card ayudawp-wvc-card" id="widget-logic">
				<h2><?php esc_html_e( 'Widget Logic', 'widget-visibility-control' ); ?></h2>

				<?php
				$wl_migrations    = AyudaWP_WVC_Data_Manager::get_migrations();
				$wl_active_counts = AyudaWP_WVC_Data_Manager::count_conditions_by_source();
				if (
					isset( $wl_migrations['widget-logic'] )
					&& $wl_active_counts['widget-logic'] > 0
				) :
					$wl_meta = $wl_migrations['widget-logic'];
					$wl_when = ! empty( $wl_meta['timestamp'] )
						? date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $wl_meta['timestamp'] )
						: '';
					$wl_n    = isset( $wl_meta['count'] ) ? (int) $wl_meta['count'] : 0;
					?>
					<p class="ayudawp-wvc-last-import">
						<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
						<?php
						if ( $wl_n > 0 && '' !== $wl_when ) {
							printf(
								/* translators: 1: number of widgets imported, 2: formatted date and time. */
								esc_html( _n( 'Last import: %1$d widget on %2$s.', 'Last import: %1$d widgets on %2$s.', $wl_n, 'widget-visibility-control' ) ),
								(int) $wl_n,
								esc_html( $wl_when )
							);
						} elseif ( '' !== $wl_when ) {
							printf(
								/* translators: %s: formatted date and time. */
								esc_html__( 'Last import on %s.', 'widget-visibility-control' ),
								esc_html( $wl_when )
							);
						}
						?>
					</p>
					<?php
				endif;
				?>

				<?php if ( $wl_active ) : ?>
					<div class="ayudawp-wvc-inline-notice ayudawp-wvc-inline-notice--info">
						<span class="dashicons dashicons-info" aria-hidden="true"></span>
						<p>
							<strong><?php esc_html_e( 'Widget Logic is currently active.', 'widget-visibility-control' ); ?></strong>
							<?php esc_html_e( 'You can import your rules now or later. Once you disable Widget Logic, Widget Visibility Control will take over automatically.', 'widget-visibility-control' ); ?>
						</p>
					</div>
				<?php endif; ?>

				<?php if ( $wl_count > 0 ) : ?>
					<?php self::render_wl_wizard(); ?>
				<?php else : ?>
					<p><?php esc_html_e( 'No Widget Logic data detected on this site.', 'widget-visibility-control' ); ?></p>
				<?php endif; ?>

				<hr style="margin:20px 0;">

				<p>
					<button type="button" class="button" id="ayudawp-wvc-clean-wl" <?php disabled( 0 === $wl_count ); ?>>
						<?php esc_html_e( 'Remove Widget Logic data', 'widget-visibility-control' ); ?>
					</button>
				</p>
				<p class="description">
					<?php esc_html_e( 'Deletes the global widget_logic option and removes the widget_logic key from every widget instance. Imported rules in our own option are not touched.', 'widget-visibility-control' ); ?>
				</p>
				<div id="ayudawp-wvc-clean-wl-result" style="margin-top:10px;"></div>
			</div>

			<div class="card ayudawp-wvc-card" id="widget-options">
				<h2><?php esc_html_e( 'Widget Options', 'widget-visibility-control' ); ?></h2>
				<p><?php esc_html_e( 'Widget Options stores its visibility data in a format that is very different from Widget Logic and Jetpack. An automatic importer is not available yet.', 'widget-visibility-control' ); ?></p>
				<p><?php esc_html_e( 'If you only used Widget Options for visibility, you can configure equivalent rules here manually — the most common scenarios (pages, post types, taxonomies, user roles, login state) are all supported.', 'widget-visibility-control' ); ?></p>
			</div>

			<div class="card ayudawp-wvc-card" id="export">
				<h2><?php esc_html_e( 'Export', 'widget-visibility-control' ); ?></h2>
				<p><?php esc_html_e( 'Coming soon. Export your widget visibility rules to JSON for backup or migration to another site.', 'widget-visibility-control' ); ?></p>
			</div>

		</div>
		<?php
	}

	/**
	 * Inline Widget Logic import wizard rendered inside the Import/Export tab.
	 *
	 * @return void
	 */
	private static function render_wl_wizard() {
		$candidates = AyudaWP_WVC_Widget_Logic_Migrator::collect_candidates();

		$count_mappable   = 0;
		$count_decide     = 0;
		$count_empty      = 0;
		$count_alwayshide = 0;
		$count_existing   = 0;

		foreach ( $candidates as $c ) {
			$status = $c['parse_result']['status'];
			if ( 'ok' === $status ) {
				$count_mappable++;
			} elseif ( 'unsupported' === $status ) {
				$count_decide++;
			} elseif ( 'always_hide' === $status ) {
				$count_alwayshide++;
			} elseif ( 'empty' === $status || 'always_show' === $status ) {
				$count_empty++;
			}
			if ( ! empty( $c['has_existing_wvc'] ) ) {
				$count_existing++;
			}
		}

		$total      = count( $candidates );
		$action_url = admin_url( 'admin-post.php' );
		?>
		<h3><?php esc_html_e( 'Import from Widget Logic', 'widget-visibility-control' ); ?></h3>
		<p>
			<?php
			printf(
				/* translators: 1: total widgets, 2: mappable count, 3: decide count, 4: empty count, 5: always-hide count. */
				esc_html__( 'Total: %1$d widgets — %2$d mappable · %3$d need a decision · %4$d empty · %5$d marked as always hidden.', 'widget-visibility-control' ),
				(int) $total,
				(int) $count_mappable,
				(int) $count_decide,
				(int) $count_empty,
				(int) $count_alwayshide
			);
			?>
		</p>
		<?php if ( $count_existing > 0 ) : ?>
			<p class="ayudawp-wvc-wl-already-imported">
				<?php
				if ( $count_existing === $total ) {
					esc_html_e( 'You already imported all of these. Re-running the wizard will overwrite the existing rules for any widget you mark as Import.', 'widget-visibility-control' );
				} else {
					printf(
						/* translators: 1: number of widgets already imported, 2: total widgets, 3: pending count. */
						esc_html( _n( '%1$d of %2$d widget is already imported · %3$d pending.', '%1$d of %2$d widgets are already imported · %3$d pending.', $total, 'widget-visibility-control' ) ),
						(int) $count_existing,
						(int) $total,
						(int) ( $total - $count_existing )
					);
				}
				?>
			</p>
		<?php endif; ?>

		<form method="post" action="<?php echo esc_url( $action_url ); ?>" id="ayudawp-wvc-wl-form">
			<input type="hidden" name="action" value="ayudawp_wvc_apply_wl_import" />
			<?php wp_nonce_field( 'ayudawp_wvc_wl_import' ); ?>

			<p class="ayudawp-wvc-wl-shortcuts">
				<button type="button" class="button button-secondary" id="ayudawp-wvc-wl-mark-all-import"><?php esc_html_e( 'Mark mappable as Import', 'widget-visibility-control' ); ?></button>
				<button type="button" class="button button-secondary" id="ayudawp-wvc-wl-mark-all-skip"><?php esc_html_e( 'Mark all as Skip', 'widget-visibility-control' ); ?></button>
			</p>

			<?php
			$groups = array();
			foreach ( $candidates as $c ) {
				$key            = (string) ( $c['sidebar'] ?? '__no_sidebar' );
				$groups[ $key ] = $groups[ $key ] ?? array();
				$groups[ $key ][] = $c;
			}

			$sidebars = $GLOBALS['wp_registered_sidebars'] ?? array();
			?>

			<?php foreach ( $groups as $sidebar_id => $group ) : ?>
				<?php
				$sidebar_label = '__no_sidebar' === $sidebar_id
					? __( 'Inactive / unassigned widgets', 'widget-visibility-control' )
					: ( isset( $sidebars[ $sidebar_id ]['name'] ) ? (string) $sidebars[ $sidebar_id ]['name'] : $sidebar_id );
				?>
				<h4 class="ayudawp-wvc-wl-sidebar"><?php echo esc_html( $sidebar_label ); ?></h4>
				<table class="widefat striped ayudawp-wvc-wl-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Widget', 'widget-visibility-control' ); ?></th>
							<th><?php esc_html_e( 'Widget Logic PHP', 'widget-visibility-control' ); ?></th>
							<th><?php esc_html_e( 'Decision', 'widget-visibility-control' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $group as $c ) : ?>
							<?php self::render_wl_candidate_row( $c ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endforeach; ?>

			<p style="margin-top:20px;">
				<button type="submit" class="button button-primary">
					<?php esc_html_e( 'Apply import', 'widget-visibility-control' ); ?>
				</button>
			</p>
		</form>
		<?php
	}

	/**
	 * Render a single candidate row inside the wizard table.
	 *
	 * @param array $c Candidate data.
	 * @return void
	 */
	private static function render_wl_candidate_row( $c ) {
		$widget_id   = $c['widget_id'];
		$widget_lbl  = $c['widget_label'];
		$logic_raw   = $c['logic_raw'];
		$parse       = $c['parse_result'];
		$status      = $parse['status'];
		$has_existing = ! empty( $c['has_existing_wvc'] );

		$name_attr = sprintf( 'decisions[%s]', $widget_id );
		?>
		<tr class="ayudawp-wvc-wl-row ayudawp-wvc-wl-status-<?php echo esc_attr( $status ); ?>">
			<td class="ayudawp-wvc-wl-widget">
				<code><?php echo esc_html( $widget_id ); ?></code>
				<br>
				<span class="ayudawp-wvc-wl-label"><?php echo esc_html( $widget_lbl ); ?></span>
				<?php if ( 'both' === $c['source'] ) : ?>
					<br><small class="description"><?php esc_html_e( 'Data found in both legacy and per-widget storage', 'widget-visibility-control' ); ?></small>
				<?php endif; ?>
			</td>
			<td class="ayudawp-wvc-wl-logic">
				<pre><?php echo esc_html( $logic_raw ); ?></pre>
			</td>
			<td class="ayudawp-wvc-wl-decision">
				<?php if ( 'ok' === $status ) : ?>
					<span class="ayudawp-wvc-badge ayudawp-wvc-badge-ok"><?php esc_html_e( 'Mappable', 'widget-visibility-control' ); ?></span>
					<div class="ayudawp-wvc-wl-preview">
						<strong><?php esc_html_e( 'Will import as:', 'widget-visibility-control' ); ?></strong>
						<?php echo esc_html( self::describe_rules( $parse ) ); ?>
					</div>
					<?php if ( $has_existing ) : ?>
						<div class="ayudawp-wvc-wl-warn">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<?php esc_html_e( 'This widget already has rules. Importing will overwrite them.', 'widget-visibility-control' ); ?>
						</div>
					<?php endif; ?>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_attr ); ?>" value="import" class="ayudawp-wvc-wl-radio-import" <?php checked( ! $has_existing ); ?> />
						<?php esc_html_e( 'Import', 'widget-visibility-control' ); ?>
					</label>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_attr ); ?>" value="skip" class="ayudawp-wvc-wl-radio-skip" <?php checked( $has_existing ); ?> />
						<?php esc_html_e( 'Skip', 'widget-visibility-control' ); ?>
					</label>
				<?php elseif ( 'unsupported' === $status ) : ?>
					<span class="ayudawp-wvc-badge ayudawp-wvc-badge-decide"><?php esc_html_e( 'Decide', 'widget-visibility-control' ); ?></span>
					<div class="ayudawp-wvc-wl-reason"><?php echo esc_html( $parse['reason'] ); ?></div>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_attr ); ?>" value="visible" class="ayudawp-wvc-wl-radio-visible" />
						<?php esc_html_e( 'Import as always visible', 'widget-visibility-control' ); ?>
					</label>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_attr ); ?>" value="hidden" class="ayudawp-wvc-wl-radio-hidden" />
						<?php esc_html_e( 'Import as always hidden', 'widget-visibility-control' ); ?>
					</label>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_attr ); ?>" value="skip" class="ayudawp-wvc-wl-radio-skip" checked />
						<?php esc_html_e( 'Skip', 'widget-visibility-control' ); ?>
					</label>
				<?php elseif ( 'always_hide' === $status ) : ?>
					<span class="ayudawp-wvc-badge ayudawp-wvc-badge-alwayshide"><?php esc_html_e( 'Always hidden', 'widget-visibility-control' ); ?></span>
					<div class="ayudawp-wvc-wl-preview">
						<?php esc_html_e( 'Logic is "false". Will be imported as always hidden.', 'widget-visibility-control' ); ?>
					</div>
					<?php if ( $has_existing ) : ?>
						<div class="ayudawp-wvc-wl-warn">
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<?php esc_html_e( 'This widget already has rules. Importing will overwrite them.', 'widget-visibility-control' ); ?>
						</div>
					<?php endif; ?>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_attr ); ?>" value="import" class="ayudawp-wvc-wl-radio-import" <?php checked( ! $has_existing ); ?> />
						<?php esc_html_e( 'Import as always hidden', 'widget-visibility-control' ); ?>
					</label>
					<label>
						<input type="radio" name="<?php echo esc_attr( $name_attr ); ?>" value="skip" class="ayudawp-wvc-wl-radio-skip" <?php checked( $has_existing ); ?> />
						<?php esc_html_e( 'Skip', 'widget-visibility-control' ); ?>
					</label>
				<?php else : ?>
					<span class="ayudawp-wvc-badge ayudawp-wvc-badge-empty"><?php esc_html_e( 'Empty', 'widget-visibility-control' ); ?></span>
					<div class="ayudawp-wvc-wl-preview">
						<?php esc_html_e( 'No logic. Widget will remain visible. Nothing to import.', 'widget-visibility-control' ); ?>
					</div>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Build a one-line human description of the parsed rules.
	 *
	 * @param array $parse Parser result.
	 * @return string
	 */
	private static function describe_rules( $parse ) {
		$action_label = 'show' === $parse['action']
			? __( 'Show if', 'widget-visibility-control' )
			: __( 'Hide if', 'widget-visibility-control' );

		$connector_label = '1' === $parse['match_all']
			? __( 'AND', 'widget-visibility-control' )
			: __( 'OR', 'widget-visibility-control' );

		$pieces = array();
		foreach ( $parse['rules'] as $rule ) {
			$pieces[] = self::describe_rule( $rule );
		}

		return $action_label . ': ' . implode( ' ' . $connector_label . ' ', $pieces );
	}

	/**
	 * Build a human label for a single rule.
	 *
	 * @param array $rule Rule descriptor.
	 * @return string
	 */
	private static function describe_rule( $rule ) {
		$major = $rule['major'];
		$minor = $rule['minor'];

		switch ( $major ) {
			case 'always':
				return __( 'always', 'widget-visibility-control' );
			case 'loggedin':
				return 'loggedin' === $minor
					? __( 'user is logged in', 'widget-visibility-control' )
					: __( 'user is logged out', 'widget-visibility-control' );
			case 'category':
				if ( '' === $minor ) {
					return __( 'any category page', 'widget-visibility-control' );
				}
				/* translators: %s: category term ID. */
				return sprintf( __( 'category #%s', 'widget-visibility-control' ), $minor );
			case 'tag':
				if ( '' === $minor ) {
					return __( 'any tag page', 'widget-visibility-control' );
				}
				/* translators: %s: tag term ID. */
				return sprintf( __( 'tag #%s', 'widget-visibility-control' ), $minor );
			case 'author':
				if ( '' === $minor ) {
					return __( 'any author page', 'widget-visibility-control' );
				}
				/* translators: %s: author user ID. */
				return sprintf( __( 'author #%s', 'widget-visibility-control' ), $minor );
			case 'date':
				if ( '' === $minor ) {
					return __( 'any date archive', 'widget-visibility-control' );
				}
				/* translators: %s: archive granularity (year, month, day). */
				return sprintf( __( '%s archive', 'widget-visibility-control' ), $minor );
			case 'page':
				if ( 'front' === $minor ) {
					return __( 'front page', 'widget-visibility-control' );
				}
				if ( 'posts' === $minor ) {
					return __( 'blog index', 'widget-visibility-control' );
				}
				if ( 'archive' === $minor ) {
					return __( 'any archive', 'widget-visibility-control' );
				}
				if ( '404' === $minor ) {
					return __( '404 page', 'widget-visibility-control' );
				}
				if ( 'search' === $minor ) {
					return __( 'search results', 'widget-visibility-control' );
				}
				if ( 0 === strpos( $minor, 'post_type-' ) ) {
					/* translators: %s: post type slug. */
					return sprintf( __( 'post type "%s"', 'widget-visibility-control' ), substr( $minor, 10 ) );
				}
				if ( 0 === strpos( $minor, 'post_type_archive-' ) ) {
					/* translators: %s: post type slug for the archive. */
					return sprintf( __( '"%s" archive', 'widget-visibility-control' ), substr( $minor, 18 ) );
				}
				/* translators: %s: page ID. */
				return sprintf( __( 'page #%s', 'widget-visibility-control' ), $minor );
			case 'taxonomy':
				if ( '' === $minor ) {
					return __( 'any taxonomy', 'widget-visibility-control' );
				}
				/* translators: %s: taxonomy slug or term identifier. */
				return sprintf( __( 'taxonomy "%s"', 'widget-visibility-control' ), $minor );
		}

		return sprintf( '%s = %s', $major, $minor );
	}

	/**
	 * Render the AyudaWP promo banner (horizontal). Replaces the old "Maintenance" card.
	 *
	 * @return void
	 */
	private static function render_promo_banner() {
		if ( ! class_exists( 'AyudaWP_WVC_Promo_Banner', false ) ) {
			return;
		}
		$banner = new AyudaWP_WVC_Promo_Banner( 'widget-visibility-control', 'ayudawp-wvc' );
		$banner->render();
	}

	/**
	 * AJAX: remove Jetpack format data from widget instances.
	 *
	 * @return void
	 */
	public static function ajax_clean_legacy() {
		check_ajax_referer( 'ayudawp_wvc_clean_legacy', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'widget-visibility-control' ) ) );
		}

		$result = AyudaWP_WVC_Data_Manager::clean_legacy_data();

		wp_send_json_success(
			array(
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
			)
		);
	}

	/**
	 * AJAX: re-run the Jetpack migration.
	 *
	 * @return void
	 */
	public static function ajax_remigrate() {
		check_ajax_referer( 'ayudawp_wvc_remigrate', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'widget-visibility-control' ) ) );
		}

		$result = AyudaWP_WVC_Data_Manager::migrate_from_legacy();

		AyudaWP_WVC_Data_Manager::record_migration( 'jetpack', isset( $result['migrated'] ) ? (int) $result['migrated'] : 0 );

		wp_send_json_success(
			array(
				'message'  => sprintf(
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
			)
		);
	}

	/**
	 * AJAX: remove all Widget Logic data from the database.
	 *
	 * @return void
	 */
	public static function ajax_clean_wl() {
		check_ajax_referer( 'ayudawp_wvc_clean_wl', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'widget-visibility-control' ) ) );
		}

		$result = AyudaWP_WVC_Data_Manager::clean_widget_logic_data();

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %d: number of Widget Logic locations cleaned */
					_n(
						'Cleaned Widget Logic data from %d location.',
						'Cleaned Widget Logic data from %d locations.',
						$result['cleaned'],
						'widget-visibility-control'
					),
					$result['cleaned']
				),
				'cleaned' => $result['cleaned'],
			)
		);
	}
}
