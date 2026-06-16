<?php
/**
 * AyudaWP Promo Banner — cross-promotion strip for AyudaWP plugins and services.
 *
 * Single-file, plugin-scoped copy of the canonical AyudaWP promo banner pattern
 * (see ayudawp-promo-banner-catalog.md at the family root). This plugin is not
 * part of the Native SEO Suite, so it does NOT use the shared NSEO core — the
 * banner lives entirely inside the plugin with a unique class name to avoid
 * collisions with sibling plugins that ship their own banner.
 *
 * Catalog entries are ordered alphabetically by slug so the array_rand()
 * rotation is reviewable. The host plugin and the renderer are responsible for
 * loading Thickbox (`add_thickbox()`) before the banner is rendered, since the
 * "Install" buttons rely on the modal that ships with Thickbox.
 *
 * @package ayudawp/widget-visibility-control
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin-scoped promo banner.
 *
 * @since 1.3.0
 */
class AyudaWP_WVC_Promo_Banner {

	/**
	 * Current plugin slug to exclude from rotation.
	 *
	 * @var string
	 */
	private $current_plugin_slug;

	/**
	 * CSS class prefix used on the rendered markup.
	 *
	 * @var string
	 */
	private $css_prefix;

	/**
	 * Constructor.
	 *
	 * @param string $current_plugin_slug WordPress.org slug of the host plugin.
	 * @param string $css_prefix          CSS class prefix used on rendered elements.
	 */
	public function __construct( $current_plugin_slug, $css_prefix ) {
		$this->current_plugin_slug = $current_plugin_slug;
		$this->css_prefix          = $css_prefix;
	}

	/**
	 * Canonical AyudaWP plugins catalog (alphabetical by slug).
	 *
	 * @return array
	 */
	private function get_plugins_catalog() {
		return array(
			'ai-content-signals'                                       => array(
				'icon'        => 'dashicons-flag',
				'title'       => __( 'Control AI content usage', 'widget-visibility-control' ),
				'description' => __( 'Cloudflare-endorsed plugin to define how AI systems can use your content: for training, search results, or both.', 'widget-visibility-control' ),
				'button'      => __( 'Install AI Content Signals', 'widget-visibility-control' ),
			),
			'ai-share-summarize'                                       => array(
				'icon'        => 'dashicons-share',
				'title'       => __( 'Boost your AI presence', 'widget-visibility-control' ),
				'description' => __( 'Add social sharing and AI summarize buttons. Help visitors share your content and let AIs learn from your site while getting backlinks.', 'widget-visibility-control' ),
				'button'      => __( 'Install AI Share & Summarize', 'widget-visibility-control' ),
			),
			'anticache'                                                => array(
				'icon'        => 'dashicons-hammer',
				'title'       => __( 'Development toolkit', 'widget-visibility-control' ),
				'description' => __( 'Bypass all caching during development. Auto-detects cache plugins, enables debug mode, and includes maintenance screen.', 'widget-visibility-control' ),
				'button'      => __( 'Install Anti-Cache Kit', 'widget-visibility-control' ),
			),
			'auto-capitalize-names-ayudawp'                            => array(
				'icon'        => 'dashicons-editor-textcolor',
				'title'       => __( 'Fix customer names', 'widget-visibility-control' ),
				'description' => __( 'Auto-capitalize names and addresses in WordPress and WooCommerce. Keep invoices and reports professionally formatted.', 'widget-visibility-control' ),
				'button'      => __( 'Install Auto Capitalize', 'widget-visibility-control' ),
			),
			'core-diet'                                                => array(
				'icon'        => 'dashicons-food',
				'title'       => __( 'Reduce WordPress Fat', 'widget-visibility-control' ),
				'description' => __( 'Put your WordPress on a diet. Disable unnecessary default features to improve performance and reduce bloat.', 'widget-visibility-control' ),
				'button'      => __( 'Install DietPress', 'widget-visibility-control' ),
			),
			'easy-actions-scheduler-cleaner-ayudawp'                   => array(
				'icon'        => 'dashicons-database-remove',
				'title'       => __( 'Clean Action Scheduler', 'widget-visibility-control' ),
				'description' => __( 'Remove millions of completed, failed, and old actions from WooCommerce Action Scheduler. Reduce database size instantly.', 'widget-visibility-control' ),
				'button'      => __( 'Install Scheduler Cleaner', 'widget-visibility-control' ),
			),
			'easy-store-management-ayudawp'                            => array(
				'icon'        => 'dashicons-store',
				'title'       => __( 'Simplify store management', 'widget-visibility-control' ),
				'description' => __( 'Clean up WordPress admin for Store Managers. Hide unnecessary menus, keep only orders, products, and customers, plus quick access shortcuts.', 'widget-visibility-control' ),
				'button'      => __( 'Install Easy Store', 'widget-visibility-control' ),
			),
			'gozer'                                                    => array(
				'icon'        => 'dashicons-admin-network',
				'title'       => __( 'Restrict site access', 'widget-visibility-control' ),
				'description' => __( 'Force visitors to log in before accessing your site with extensive exception controls for pages, posts, and user roles.', 'widget-visibility-control' ),
				'button'      => __( 'Install Gozer', 'widget-visibility-control' ),
			),
			'lightbox-images-for-divi'                                 => array(
				'icon'        => 'dashicons-format-gallery',
				'title'       => __( 'Lightbox for Divi', 'widget-visibility-control' ),
				'description' => __( 'Add native lightbox functionality to Divi theme images. No jQuery, fast loading, fully customizable.', 'widget-visibility-control' ),
				'button'      => __( 'Install Divi Lightbox', 'widget-visibility-control' ),
			),
			'multiple-sale-prices-scheduler'                           => array(
				'icon'        => 'dashicons-calendar-alt',
				'title'       => __( 'Schedule sale prices', 'widget-visibility-control' ),
				'description' => __( 'Set multiple future sale prices for WooCommerce products. Plan promotions in advance with start and end dates.', 'widget-visibility-control' ),
				'button'      => __( 'Install Sale Scheduler', 'widget-visibility-control' ),
			),
			'native-seo-meta-tags'                                     => array(
				'icon'        => 'dashicons-embed-generic',
				'title'       => __( 'Automatic SEO meta tags', 'widget-visibility-control' ),
				'description' => __( 'Title, meta description, Open Graph, Twitter Card and JSON-LD schema from native WordPress fields. No heavy SEO plugin needed.', 'widget-visibility-control' ),
				'button'      => __( 'Install Native SEO Meta Tags', 'widget-visibility-control' ),
			),
			'native-sitemap-customizer'                                => array(
				'icon'        => 'dashicons-embed-generic',
				'title'       => __( 'Customize your sitemap', 'widget-visibility-control' ),
				'description' => __( 'Control WordPress native sitemap: exclude post types, taxonomies, specific posts, and authors. No bloat, just options.', 'widget-visibility-control' ),
				'button'      => __( 'Install Sitemap Customizer', 'widget-visibility-control' ),
			),
			'no-gutenberg'                                             => array(
				'icon'        => 'dashicons-edit-page',
				'title'       => __( 'Back to Classic Editor', 'widget-visibility-control' ),
				'description' => __( 'Completely remove Gutenberg, FSE styles, and block widgets. Restore the classic editing experience with better performance.', 'widget-visibility-control' ),
				'button'      => __( 'Install No Gutenberg', 'widget-visibility-control' ),
			),
			'noindexer'                                                => array(
				'icon'        => 'dashicons-embed-generic',
				'title'       => __( 'Control search indexing', 'widget-visibility-control' ),
				'description' => __( 'Tell search engines what not to index. Apply noindex per post, page, or entire post types with simple override controls.', 'widget-visibility-control' ),
				'button'      => __( 'Install NoIndexer', 'widget-visibility-control' ),
			),
			'periscopio'                                               => array(
				'icon'        => 'dashicons-rss',
				'title'       => __( 'Custom Dashboard News', 'widget-visibility-control' ),
				'description' => __( 'Add your own custom feeds and links to the news and events dashboard widget and replace WordPress default one.', 'widget-visibility-control' ),
				'button'      => __( 'Install Periscope', 'widget-visibility-control' ),
			),
			'post-visibility-control'                                  => array(
				'icon'        => 'dashicons-hidden',
				'title'       => __( 'Control post visibility', 'widget-visibility-control' ),
				'description' => __( 'Hide posts from homepage, archives, feeds, or REST API while keeping them accessible via direct URL.', 'widget-visibility-control' ),
				'button'      => __( 'Install Post Visibility', 'widget-visibility-control' ),
			),
			'scheduled-posts-showcase'                                 => array(
				'icon'        => 'dashicons-clock',
				'title'       => __( 'Show visitors what is coming up next', 'widget-visibility-control' ),
				'description' => __( 'Display your scheduled and future posts on the frontend to gain and retain visits.', 'widget-visibility-control' ),
				'button'      => __( 'Install Scheduled Posts Showcase', 'widget-visibility-control' ),
			),
			'search-replace-text-blocks'                               => array(
				'icon'        => 'dashicons-search',
				'title'       => __( 'Search & replace in blocks', 'widget-visibility-control' ),
				'description' => __( 'Find and replace text across all your Gutenberg blocks. Bulk edit content without touching the database directly.', 'widget-visibility-control' ),
				'button'      => __( 'Install Search Replace Blocks', 'widget-visibility-control' ),
			),
			'seo-read-more-buttons-ayudawp'                            => array(
				'icon'        => 'dashicons-admin-links',
				'title'       => __( 'Better read more links', 'widget-visibility-control' ),
				'description' => __( 'Customize excerpt "read more" links with buttons, custom text, and nofollow option. Improve CTR and SEO.', 'widget-visibility-control' ),
				'button'      => __( 'Install SEO Read More', 'widget-visibility-control' ),
			),
			'show-only-lowest-prices-in-woocommerce-variable-products' => array(
				'icon'        => 'dashicons-tag',
				'title'       => __( 'Cleaner variable prices', 'widget-visibility-control' ),
				'description' => __( 'Display only the lowest price for WooCommerce variable products instead of confusing price ranges.', 'widget-visibility-control' ),
				'button'      => __( 'Install Lowest Price', 'widget-visibility-control' ),
			),
			'vigia'                                                    => array(
				'icon'        => 'dashicons-visibility',
				'title'       => __( 'Monitor AI crawler activity', 'widget-visibility-control' ),
				'description' => __( 'Track which AI bots visit your site, analyze their behavior, and take control with blocking rules and robots.txt management.', 'widget-visibility-control' ),
				'button'      => __( 'Install VigIA', 'widget-visibility-control' ),
			),
			'vigilante'                                                => array(
				'icon'        => 'dashicons-shield',
				'title'       => __( 'Complete WordPress security', 'widget-visibility-control' ),
				'description' => __( 'All-in-one security plugin: firewall, login protection, security headers, 2FA, file integrity monitoring, and activity logging.', 'widget-visibility-control' ),
				'button'      => __( 'Install Vigilante', 'widget-visibility-control' ),
			),
			'widget-visibility-control'                                => array(
				'icon'        => 'dashicons-welcome-widgets-menus',
				'title'       => __( 'Smart widget display', 'widget-visibility-control' ),
				'description' => __( 'Show or hide widgets based on pages, post types, categories, user roles, and more. Works with any theme.', 'widget-visibility-control' ),
				'button'      => __( 'Install Widget Visibility', 'widget-visibility-control' ),
			),
			'wpo-tweaks'                                               => array(
				'icon'        => 'dashicons-performance',
				'title'       => __( 'Speed up your WordPress', 'widget-visibility-control' ),
				'description' => __( 'Comprehensive performance optimizations: critical CSS, lazy loading, cache rules, and 30+ tweaks with zero configuration.', 'widget-visibility-control' ),
				'button'      => __( 'Install Zero Config Performance', 'widget-visibility-control' ),
			),
		);
	}

	/**
	 * AyudaWP services catalog.
	 *
	 * @return array
	 */
	private function get_services_catalog() {
		return array(
			'maintenance' => array(
				'icon'        => 'dashicons-admin-tools',
				'title'       => __( 'Need help with your website?', 'widget-visibility-control' ),
				'description' => __( 'Professional WordPress maintenance: security monitoring, regular backups, performance optimization, and priority support.', 'widget-visibility-control' ),
				'button'      => __( 'Learn more', 'widget-visibility-control' ),
				'url'         => 'https://mantenimiento.ayudawp.com',
			),
			'consultancy' => array(
				'icon'        => 'dashicons-businessman',
				'title'       => __( 'WordPress consultancy', 'widget-visibility-control' ),
				'description' => __( 'One-on-one online sessions to solve your WordPress doubts, get expert advice, and make better decisions for your project.', 'widget-visibility-control' ),
				'button'      => __( 'Book a session', 'widget-visibility-control' ),
				'url'         => 'https://servicios.ayudawp.com/producto/consultoria-online-wordpress/',
			),
			'hacked'      => array(
				'icon'        => 'dashicons-sos',
				'title'       => __( 'Hacked website?', 'widget-visibility-control' ),
				'description' => __( 'Fast recovery service for compromised WordPress sites. We clean malware, fix vulnerabilities, and restore your site security.', 'widget-visibility-control' ),
				'button'      => __( 'Get help now', 'widget-visibility-control' ),
				'url'         => 'https://servicios.ayudawp.com/producto/wordpress-hackeado/',
			),
			'development' => array(
				'icon'        => 'dashicons-editor-code',
				'title'       => __( 'Custom development', 'widget-visibility-control' ),
				'description' => __( 'Need a custom plugin, theme modifications, or specific functionality? We build tailored WordPress solutions for your needs.', 'widget-visibility-control' ),
				'button'      => __( 'Request a quote', 'widget-visibility-control' ),
				'url'         => 'https://servicios.ayudawp.com/producto/desarrollo-wordpress/',
			),
			'hosting'     => array(
				'icon'        => 'dashicons-cloud-saved',
				'title'       => __( 'Hosting built for WordPress', 'widget-visibility-control' ),
				'description' => __( 'Google Cloud servers, automatic geo-located daily backups, and 24/7 expert support. Speed, security, and migration tools included.', 'widget-visibility-control' ),
				'button'      => __( 'Learn more', 'widget-visibility-control' ),
				/* translators: SiteGround affiliate URL. Change this URL in translations to use a localized landing page. */
				'url'         => __( 'https://stgrnd.co/telladowpbox', 'widget-visibility-control' ),
			),
		);
	}

	/**
	 * Pick random plugins excluding the host plugin.
	 *
	 * @param int $count Number of plugins to return.
	 * @return array
	 */
	private function get_random_plugins( $count = 2 ) {
		$plugins = $this->get_plugins_catalog();

		unset( $plugins[ $this->current_plugin_slug ] );

		if ( empty( $plugins ) ) {
			return array();
		}

		$random_keys = array_rand( $plugins, min( $count, count( $plugins ) ) );

		if ( ! is_array( $random_keys ) ) {
			$random_keys = array( $random_keys );
		}

		$result = array();
		foreach ( $random_keys as $key ) {
			$result[ $key ] = $plugins[ $key ];
		}

		return $result;
	}

	/**
	 * Pick a random service.
	 *
	 * @return array
	 */
	private function get_random_service() {
		$services   = $this->get_services_catalog();
		$random_key = array_rand( $services );
		return $services[ $random_key ];
	}

	/**
	 * Render the promo banner (horizontal, 3 columns).
	 *
	 * @return void
	 */
	public function render() {
		$plugins = $this->get_random_plugins( 2 );
		$service = $this->get_random_service();
		$prefix  = $this->css_prefix;
		?>
		<div class="<?php echo esc_attr( $prefix ); ?>-promo-notice">
			<h4><?php esc_html_e( 'Starter kit for your site', 'widget-visibility-control' ); ?></h4>
			<div class="<?php echo esc_attr( $prefix ); ?>-promo-columns">

				<?php foreach ( $plugins as $slug => $plugin ) : ?>
					<div class="<?php echo esc_attr( $prefix ); ?>-promo-column">
						<span class="dashicons <?php echo esc_attr( $plugin['icon'] ); ?>"></span>
						<h5><?php echo esc_html( $plugin['title'] ); ?></h5>
						<p><?php echo esc_html( $plugin['description'] ); ?></p>
						<a href="<?php echo esc_url( admin_url( 'plugin-install.php?tab=plugin-information&plugin=' . $slug . '&TB_iframe=true&width=772&height=618' ) ); ?>" class="button thickbox">
							<?php echo esc_html( $plugin['button'] ); ?>
						</a>
					</div>
				<?php endforeach; ?>

				<div class="<?php echo esc_attr( $prefix ); ?>-promo-column">
					<span class="dashicons <?php echo esc_attr( $service['icon'] ); ?>"></span>
					<h5><?php echo esc_html( $service['title'] ); ?></h5>
					<p><?php echo esc_html( $service['description'] ); ?></p>
					<a href="<?php echo esc_url( $service['url'] ); ?>" target="_blank" rel="noopener noreferrer" class="button button-primary">
						<?php echo esc_html( $service['button'] ); ?>
					</a>
				</div>

			</div>
		</div>
		<?php
	}
}
