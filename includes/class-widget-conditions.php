<?php
/**
 * Widget Conditions - Core functionality.
 *
 * @package ayudawp/widget-visibility-control
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Main class for widget visibility conditions.
 *
 * @since 1.0.0
 */
class AyudaWP_Widget_Conditions {

	/**
	 * Tracks if template_redirect has been called.
	 *
	 * @var bool
	 */
	public static $passed_template_redirect = false;

	/**
	 * Key that carries a widget's rules inside its instance while they are
	 * being edited somewhere the widget's id cannot be trusted or nothing may be
	 * stored yet.
	 *
	 * The Customizer only lets a widget update write the widget's own option,
	 * and nothing reaches the database until the changes are published. Rules
	 * therefore travel with the instance, under this key, and are moved to the
	 * plugin's own option on publish. See absorb_pending_conditions().
	 *
	 * Since 1.6.0 the legacy widget block works the same way: see
	 * $widget_id_untrusted. Its rules are put in the instance it receives
	 * (rest_prepare_widget()), edited there, and stored under the real id when
	 * the widget is saved (widget_update()).
	 *
	 * @since 1.5.0
	 */
	const PENDING_KEY = 'ayudawp_wvc_conditions';

	/**
	 * Whether this request edits a widget under an id that is not its own.
	 *
	 * The legacy widget block numbers its forms by position on the page, with
	 * one counter for every widget type (wp-includes/js/dist/widgets.js:546 and
	 * :309 in WordPress 7.1.4), and sends that number to
	 * POST /wp/v2/widget-types/<base>/encode. Core then does
	 * `$widget_object->_set( (int) $request['number'] )`
	 * (class-wp-rest-widget-types-controller.php:484), so during that
	 * request `$widget->id` is `<base>-<position>`. Up to 1.5.1 the rules were
	 * read and stored under it: one widget of another type in between shifted
	 * every widget after it, and editing one overwrote or deleted the rules of
	 * another (recursos/hallazgo-id-falso-widget-heredado-2026-10-22.md).
	 *
	 * The real id does not exist in that request at all, so nothing is read or
	 * stored by id there: the rules travel in the instance, as in the
	 * Customizer. Decided by the route in init(), which says what core code
	 * runs, and never by the values: a check such as "does a widget with that
	 * number exist" fails exactly when the fake number lands on a real widget.
	 *
	 * @since 1.6.0
	 * @var bool
	 */
	private static $widget_id_untrusted = false;

	/**
	 * The devices a widget can be hidden on, in the order they are shown.
	 *
	 * Stored as the list of devices the widget is hidden on, under the
	 * `hide_devices` key of its conditions: no key, or an empty list, is
	 * "shown everywhere", so every widget saved before 1.6.0 keeps working.
	 *
	 * @since 1.6.0
	 */
	const DEVICES = array( 'mobile', 'tablet', 'desktop' );

	/**
	 * Name of the stylesheet handle that hides widgets by screen width.
	 *
	 * @since 1.6.0
	 */
	const DEVICES_STYLE = 'ayudawp-wvc-devices';

	/**
	 * Initialize the widget conditions.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function init() {
		global $pagenow;

		// Rules edited in the Customizer are stored when its changes are published,
		// whatever request does the publishing (the Customizer itself, or a
		// scheduled set of changes going live later).
		add_action( 'customize_save_after', array( __CLASS__, 'absorb_pending_conditions' ) );

		// Front-end filtering is registered before anything else, and depends on
		// nothing but is_admin(): no value a visitor can send may switch it off.
		// Up to 1.4.0 it was registered at the end of this method, below early
		// returns that look at $_GET, $_POST and the request URI, so a request
		// carrying any of those showed every widget whatever its rules said.
		if ( ! is_admin() ) {
			add_filter( 'widget_display_callback', array( __CLASS__, 'filter_widget' ), 10, 3 );
			add_filter( 'sidebars_widgets', array( __CLASS__, 'sidebars_widgets' ) );
			add_action( 'template_redirect', array( __CLASS__, 'template_redirect' ) );

			// Device visibility is decided by the browser, with classes on the
			// widget's wrapper and a few lines of CSS (see device_css()).
			add_filter( 'dynamic_sidebar_params', array( __CLASS__, 'add_device_classes' ) );
			add_action( 'wp_enqueue_scripts', array( __CLASS__, 'maybe_enqueue_device_css' ) );
		}

		// Everything below only decides which editing hooks to add.

		// Jetpack Widget Visibility owns the editing interface when it is active,
		// and then this plugin shows none of its own. Front-end filtering of the
		// rules already stored in our format runs either way, above.
		$jetpack_wv_active = self::jetpack_widget_visibility_active();

		if ( $jetpack_wv_active && is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'jetpack_in_charge_notice' ) );
		}

		// The rules a widget editor receives travel in the widget's instance
		// (see $widget_id_untrusted). Registered above the early returns below:
		// it only fires on responses of the widgets REST route, and without it
		// the legacy widget block would show an empty panel.
		if ( ! $jetpack_wv_active ) {
			add_filter( 'rest_prepare_widget', array( __CLASS__, 'rest_prepare_widget' ), 10, 3 );

			// The same for the Customizer with block widgets, which hands the
			// block its instance through the setting and not through REST.
			add_filter( 'widget_customizer_setting_args', array( __CLASS__, 'customizer_setting_args' ), 10, 2 );
		}

		// Skip legacy widget preview in block editor.
		if ( isset( $_GET['legacy-widget-preview'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence check only: nothing is read from it or saved.
			return;
		}

		// Check if this is a relevant widget action.
		if ( isset( $_POST['action'] ) && ! isset( $_POST['customize_changeset_uuid'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check that only decides which hooks to add.
			$action = sanitize_text_field( wp_unslash( $_POST['action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only compared with literals to decide which hooks to add; core checks the nonce of the save itself in wp_ajax_save_widget(), wp-admin/includes/ajax-actions.php:2398 (WordPress 7.1).
			if ( ! in_array( $action, array( 'save-widget', 'update-widget' ), true ) ) {
				return;
			}
		}

		// Skip widget-types list API calls.
		if ( isset( $_SERVER['REQUEST_URI'] ) && strpos( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '/widget-types?' ) !== false ) {
			return;
		}

		// Only add admin UI if Jetpack Widget Visibility is NOT active.
		if ( ! $jetpack_wv_active ) {
			$add_html_to_form      = false;
			$handle_widget_updates = false;

			// Customizer ALWAYS uses classic widget interface, regardless of block editor setting.
			$is_customizer            = 'customize.php' === $pagenow || is_customize_preview();
			$using_classic_experience = ! wp_use_widgets_block_editor();

			// Classic AJAX saves: `save-widget` comes from the classic widgets screen
			// and `update-widget` from the Customizer. The Customizer cannot be told
			// apart here with is_customize_preview(): it only turns true on
			// `setup_theme`, and this runs earlier, on `plugins_loaded`.
			$ajax_action  = ( 'admin-ajax.php' === $pagenow && isset( $_POST['action'] ) ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- only compared with literals to decide which hooks to add; core checks the nonce in wp_ajax_save_widget() and in WP_Customize_Widgets::wp_ajax_update_widget(), wp-includes/class-wp-customize-widgets.php:1709 (WordPress 7.1).
			$is_ajax_save = in_array( $ajax_action, array( 'save-widget', 'update-widget' ), true );

			// Customizer ALWAYS uses classic interface (fix for block editor active).
			if ( $is_customizer || $is_ajax_save ) {
				$add_html_to_form      = true;
				$handle_widget_updates = true;
			} elseif ( $using_classic_experience && 'widgets.php' === $pagenow ) {
				// Classic Widgets plugin or theme without block editor support.
				$add_html_to_form      = true;
				$handle_widget_updates = true;
			} else {
				$current_url = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';

				// The REST route as the server will match it, also with plain
				// permalinks (`?rest_route=`) and with another REST prefix. Up to
				// 1.5.1 these checks looked for `/wp-json/` in the address, and on
				// those sites a batch save of the block widgets screen hooked
				// nothing (measured 6 Nov 2026).
				$rest_route = self::requested_rest_route();

				if ( 1 === preg_match( '#^/wp/v2/widget-types/[^/]+/encode/?$#', $rest_route ) ) {
					$add_html_to_form      = true;
					$handle_widget_updates = true;

					// The widget number in this request is chosen by the client and
					// is a position on the page, not the widget's own. Nothing is
					// read or stored by id here (see $widget_id_untrusted).
					self::$widget_id_untrusted = true;
				}

				if ( 1 === preg_match( '#^/batch/v1/?$#', $rest_route ) || 1 === preg_match( '/^\/wp\/v2\/sites\/\d+\/batch\/v1/', $current_url ) ) {
					$handle_widget_updates = true;
					$add_html_to_form      = true;
				}

				if ( 1 === preg_match( '#^/wp/v2/widgets(/|$)#', $rest_route ) ) {
					// The legacy widget block asks for the form of a widget that is
					// already saved with GET /wp/v2/widgets/<id>, and only a widget
					// just inserted goes through the encode route above
					// (wp-includes/js/dist/widgets.js:563-580 and :581-596 in
					// WordPress 7.1.3). Reading the form is not saving it, so the
					// panel is added on any method and the save stays on the rest.
					$add_html_to_form = true;

					if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
						$handle_widget_updates = true;
					}
				}
			}

			if ( $add_html_to_form ) {
				add_action( 'in_widget_form', array( __CLASS__, 'widget_conditions_admin' ), 10, 3 );
			}

			if ( $handle_widget_updates ) {
				add_filter( 'widget_update_callback', array( __CLASS__, 'widget_update' ), 10, 4 );
			}

			// Load assets on widgets screen and customizer.
			add_action( 'admin_enqueue_scripts', array( __CLASS__, 'admin_enqueue_scripts' ) );
			add_action( 'sidebar_admin_setup', array( __CLASS__, 'widget_admin_setup' ) );
		}
	}

	/**
	 * Whether Jetpack Widget Visibility is the one in charge of the interface.
	 *
	 * Asked from here by both halves of the editing interface, the classic panel
	 * and the block editor one, so that a site never gets one of them and not
	 * the other. Up to 1.5.0 only the classic panel asked, and the block editor
	 * one registered itself at file load with no check at all: with Jetpack's
	 * module active that left visibility controls on blocks and none on legacy
	 * widgets, which is the shape of a report received on 19 Oct 2026.
	 *
	 * The second branch is a guess kept for compatibility: it reads a class name
	 * without being able to ask whether the module behind it does anything. If
	 * this ever stands aside when it should not, that is the branch to look at.
	 *
	 * @since 1.5.1
	 * @return bool True when Jetpack's module is in charge.
	 */
	public static function jetpack_widget_visibility_active() {
		if ( class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) ) {
			// Jetpack is installed: ask whether the module is really active.
			return (bool) Jetpack::is_module_active( 'widget-visibility' );
		}

		// The class without the main Jetpack class: assume standalone use. Kept
		// exactly as it was in 1.5.0, down to the `! class_exists( 'Jetpack' )`:
		// this release changes who asks, not what the answer is.
		return class_exists( 'Jetpack_Widget_Conditions' ) && ! class_exists( 'Jetpack' );
	}

	/**
	 * Say on the widgets screen that Jetpack is the one providing the controls.
	 *
	 * Without this the screen just has no controls of ours and nothing explains
	 * why, which is a support thread waiting to happen.
	 *
	 * **It is only seen with the classic widgets screen.** Measured on 23 Oct
	 * 2026: the block-based widgets editor serves the notice in its HTML and its
	 * React app then removes it, so that screen ends with zero `.notice` nodes.
	 * The same happens to the longer notice of AyudaWP_Jetpack_Migrator, which is
	 * part of why nobody noticed the half-disabled interface. Reaching the block
	 * editor needs its own notice store (`core/notices`) and is pending.
	 *
	 * @since 1.5.1
	 * @return void
	 */
	public static function jetpack_in_charge_notice() {
		global $pagenow;

		if ( 'widgets.php' !== $pagenow || ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		// The migrator prints its own, longer explanation while its notice has
		// not been dismissed, and two notices saying the same thing are worse
		// than one. This one is what is left after that dismissal, which is
		// permanent (the `ayudawp_wvc_jetpack_notice_dismissed` option).
		if ( class_exists( 'AyudaWP_Jetpack_Migrator' ) && AyudaWP_Jetpack_Migrator::is_showing_jetpack_notice() ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%s</p></div>',
			esc_html__( 'Widget Visibility Control is standing aside: the visibility controls on this screen are the ones from Jetpack, whose Widget Visibility module is active. Turn that module off to use this plugin instead. Rules already saved keep being applied either way.', 'widget-visibility-control' )
		);
	}

	/**
	 * Mark that template_redirect has passed.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function template_redirect() {
		self::$passed_template_redirect = true;
	}

	/**
	 * Enqueue scripts and styles on admin screens.
	 *
	 * @since 1.0.0
	 * @param string $hook_suffix The current admin page.
	 * @return void
	 */
	public static function admin_enqueue_scripts( $hook_suffix ) {
		// Only load on widgets screen.
		if ( 'widgets.php' !== $hook_suffix ) {
			return;
		}

		// Skip if using block-based widget editor (handled by class-block-editor.php).
		if ( wp_use_widgets_block_editor() ) {
			return;
		}

		// Enqueue dashicons.
		wp_enqueue_style( 'dashicons' );

		wp_enqueue_style(
			'ayudawp-widget-conditions',
			AYUDAWP_WVC_PLUGIN_URL . 'assets/css/widget-conditions.css',
			array( 'dashicons' ),
			AYUDAWP_WVC_VERSION
		);

		wp_enqueue_script(
			'ayudawp-widget-conditions',
			AYUDAWP_WVC_PLUGIN_URL . 'assets/js/widget-conditions.js',
			array( 'jquery' ),
			AYUDAWP_WVC_VERSION,
			true
		);

		$conditions_data = self::get_conditions_data();
		wp_localize_script( 'ayudawp-widget-conditions', 'ayudawp_wvc_conditions_data', $conditions_data );

		$all_parents = self::get_parent_pages();
		wp_localize_script( 'ayudawp-widget-conditions', 'ayudawp_wvc_parent_pages', $all_parents );

		// Parent terms data for "include children" checkbox on taxonomy terms.
		if ( ! empty( $conditions_data['taxonomy_parent_terms'] ) ) {
			wp_localize_script( 'ayudawp-widget-conditions', 'ayudawp_wvc_parent_terms', $conditions_data['taxonomy_parent_terms'] );
		}
	}

	/**
	 * Enqueue admin scripts and styles for classic widgets (Customizer).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function widget_admin_setup() {
		// Enqueue dashicons.
		wp_enqueue_style( 'dashicons' );

		wp_enqueue_style(
			'ayudawp-widget-conditions',
			AYUDAWP_WVC_PLUGIN_URL . 'assets/css/widget-conditions.css',
			array( 'widgets', 'dashicons' ),
			AYUDAWP_WVC_VERSION
		);

		wp_enqueue_script(
			'ayudawp-widget-conditions',
			AYUDAWP_WVC_PLUGIN_URL . 'assets/js/widget-conditions.js',
			array( 'jquery' ),
			AYUDAWP_WVC_VERSION,
			true
		);

		$conditions_data = self::get_conditions_data();
		wp_localize_script( 'ayudawp-widget-conditions', 'ayudawp_wvc_conditions_data', $conditions_data );

		$all_parents = self::get_parent_pages();
		wp_localize_script( 'ayudawp-widget-conditions', 'ayudawp_wvc_parent_pages', $all_parents );

		// Parent terms data for "include children" checkbox on taxonomy terms.
		if ( ! empty( $conditions_data['taxonomy_parent_terms'] ) ) {
			wp_localize_script( 'ayudawp-widget-conditions', 'ayudawp_wvc_parent_terms', $conditions_data['taxonomy_parent_terms'] );
		}
	}

	/**
	 * Get all condition options data.
	 *
	 * @since 1.0.0
	 * @return array Conditions data for JavaScript.
	 */
	public static function get_conditions_data() {
		$data = array();

		// Categories.
		$data['category']   = array();
		$data['category'][] = array( '', __( 'All category pages', 'widget-visibility-control' ) );

		$max_categories = (int) apply_filters( 'ayudawp_wvc_max_categories', 1000 );
		$categories     = get_categories(
			array(
				'number'  => $max_categories,
				'orderby' => 'count',
				'order'   => 'DESC',
			)
		);
		usort( $categories, array( __CLASS__, 'strcasecmp_name' ) );

		foreach ( $categories as $category ) {
			$data['category'][] = array( (string) $category->term_id, $category->name );
		}

		// Logged in/out.
		$data['loggedin']   = array();
		$data['loggedin'][] = array( 'loggedin', __( 'Logged In', 'widget-visibility-control' ) );
		$data['loggedin'][] = array( 'loggedout', __( 'Logged Out', 'widget-visibility-control' ) );

		// Authors.
		$data['author']   = array();
		$data['author'][] = array( '', __( 'All author pages', 'widget-visibility-control' ) );

		$authors = get_users(
			array(
				'orderby'    => 'name',
				'capability' => array( 'edit_posts' ),
				'fields'     => array( 'ID', 'display_name' ),
			)
		);

		foreach ( $authors as $author ) {
			$data['author'][] = array( (string) $author->ID, $author->display_name );
		}

		// Roles.
		$data['role'] = array();
		global $wp_roles;

		foreach ( $wp_roles->roles as $role_key => $role ) {
			$data['role'][] = array( (string) $role_key, $role['name'] );
		}

		// Capabilities, gathered from every registered role.
		$data['capability'] = array();
		$capabilities       = array();

		foreach ( $wp_roles->roles as $role ) {
			if ( empty( $role['capabilities'] ) || ! is_array( $role['capabilities'] ) ) {
				continue;
			}
			foreach ( $role['capabilities'] as $cap => $granted ) {
				// Skip the legacy user levels: they are noise in the dropdown.
				if ( ! $granted || preg_match( '/^level_\d+$/', $cap ) ) {
					continue;
				}
				$capabilities[ $cap ] = true;
			}
		}

		$capabilities = array_keys( $capabilities );
		sort( $capabilities );

		/**
		 * Filters the list of capabilities offered by the Capability rule.
		 *
		 * Useful to trim the list down to the handful of capabilities a site
		 * actually cares about, or to add one that a plugin checks but never
		 * assigns to a role.
		 *
		 * @since 1.4.0
		 *
		 * @param array $capabilities Capability names, alphabetically sorted.
		 */
		$capabilities = apply_filters( 'ayudawp_wvc_capabilities', $capabilities );

		foreach ( (array) $capabilities as $capability ) {
			$capability = (string) $capability;
			if ( '' === $capability ) {
				continue;
			}
			$data['capability'][] = array( $capability, $capability );
		}

		// Tags.
		$data['tag']   = array();
		$data['tag'][] = array( '', __( 'All tag pages', 'widget-visibility-control' ) );

		$max_tags = (int) apply_filters( 'ayudawp_wvc_max_tags', 1000 );
		$tags     = get_tags(
			array(
				'number'  => $max_tags,
				'orderby' => 'count',
				'order'   => 'DESC',
			)
		);

		if ( is_array( $tags ) ) {
			usort( $tags, array( __CLASS__, 'strcasecmp_name' ) );
			foreach ( $tags as $tag ) {
				$data['tag'][] = array( (string) $tag->term_id, $tag->name );
			}
		}

		// Date archives.
		$data['date']   = array();
		$data['date'][] = array( '', __( 'All date archives', 'widget-visibility-control' ) );
		$data['date'][] = array( 'day', __( 'Daily archives', 'widget-visibility-control' ) );
		$data['date'][] = array( 'month', __( 'Monthly archives', 'widget-visibility-control' ) );
		$data['date'][] = array( 'year', __( 'Yearly archives', 'widget-visibility-control' ) );

		// Pages and post types.
		$data['page']   = array();
		$data['page'][] = array( 'front', __( 'Front page', 'widget-visibility-control' ) );
		$data['page'][] = array( 'posts', __( 'Posts page', 'widget-visibility-control' ) );
		$data['page'][] = array( 'archive', __( 'Archive page', 'widget-visibility-control' ) );
		$data['page'][] = array( '404', __( '404 error page', 'widget-visibility-control' ) );
		$data['page'][] = array( 'search', __( 'Search results', 'widget-visibility-control' ) );
		$data['page'][] = array( 'singular', __( 'Any single content', 'widget-visibility-control' ) );
		$data['page'][] = array( 'sticky', __( 'Sticky post', 'widget-visibility-control' ) );
		$data['page'][] = array( 'paged', __( 'Paginated archive (page 2+)', 'widget-visibility-control' ) );

		$post_types                  = get_post_types( array( 'public' => true ), 'objects' );
		$post_types_options          = array();
		$post_type_archives_options  = array();

		foreach ( $post_types as $post_type ) {
			$post_types_options[]         = array( 'post_type-' . $post_type->name, $post_type->labels->singular_name );
			$post_type_archives_options[] = array( 'post_type_archive-' . $post_type->name, $post_type->labels->name );
		}

		$data['page'][] = array( __( 'Post type:', 'widget-visibility-control' ), $post_types_options );
		$data['page'][] = array( __( 'Post type Archives:', 'widget-visibility-control' ), $post_type_archives_options );

		// Static pages.
		$pages              = self::get_pages();
		$dropdown_tree_args = array(
			'depth'                 => 0,
			'child_of'              => 0,
			'selected'              => 0,
			'echo'                  => false,
			'name'                  => 'page_id',
			'id'                    => '',
			'class'                 => '',
			'show_option_none'      => '',
			'show_option_no_change' => '',
			'option_none_value'     => '',
			'value_field'           => 'ID',
		);
		$pages_dropdown     = walk_page_dropdown_tree( $pages, 0, $dropdown_tree_args );
		preg_match_all( '/value=.([0-9]+).[^>]*>([^<]+)</', $pages_dropdown, $page_ids_and_titles, PREG_SET_ORDER );
		$static_pages = array();

		foreach ( $page_ids_and_titles as $page_id_and_title ) {
			$static_pages[] = array( (string) $page_id_and_title[1], $page_id_and_title[2] );
		}

		$data['page'][] = array( __( 'Static page:', 'widget-visibility-control' ), $static_pages );

		// Custom taxonomies.
		$data['taxonomy']   = array();
		$data['taxonomy'][] = array( '', __( 'All taxonomy pages', 'widget-visibility-control' ) );

		// Taxonomy list for the cascading picker (slug => label).
		$data['taxonomy_list'] = array();

		// Terms indexed by taxonomy slug for cascading loading.
		$data['taxonomy_terms'] = array();

		// Terms that have children (for "include children" checkbox).
		$data['taxonomy_parent_terms'] = array();

		$taxonomy_args = apply_filters( 'ayudawp_wvc_taxonomy_args', array( '_builtin' => false ) );
		$taxonomies    = get_taxonomies( $taxonomy_args, 'objects' );
		usort( $taxonomies, array( __CLASS__, 'strcasecmp_name' ) );

		$max_terms = (int) apply_filters( 'ayudawp_wvc_max_taxonomy_terms', 250 );

		foreach ( $taxonomies as $taxonomy ) {
			// Only check hierarchy for hierarchical taxonomies.
			$is_hierarchical = $taxonomy->hierarchical;

			$taxonomy_terms = get_terms(
				array(
					'taxonomy'   => $taxonomy->name,
					'number'     => $max_terms,
					'hide_empty' => false,
				)
			);

			if ( is_wp_error( $taxonomy_terms ) ) {
				continue;
			}

			$terms_options   = array();
			$terms_options[] = array( $taxonomy->name, $taxonomy->labels->all_items );

			foreach ( $taxonomy_terms as $term ) {
				$minor_value     = $taxonomy->name . '_tax_' . $term->term_id;
				$terms_options[] = array( $minor_value, $term->name );

				// Track terms that have children (hierarchical taxonomies only).
				if ( $is_hierarchical && $term->parent > 0 ) {
					$parent_minor = $taxonomy->name . '_tax_' . $term->parent;
					$data['taxonomy_parent_terms'][ $parent_minor ] = true;
				}
			}

			// Flat list for backwards compatibility.
			$data['taxonomy'][] = array( $taxonomy->labels->name . ':', $terms_options );

			// Indexed data for cascading UI.
			$data['taxonomy_list'][]                    = array( $taxonomy->name, $taxonomy->labels->name );
			$data['taxonomy_terms'][ $taxonomy->name ]  = $terms_options;
		}

		// Include parent pages data for "include children" in block editor.
		$data['parent_pages'] = self::get_parent_pages();

		return $data;
	}

	/**
	 * Get pages that have children.
	 *
	 * @since 1.0.0
	 * @return array Array of page IDs that have children.
	 */
	public static function get_parent_pages() {
		$all_pages   = self::get_pages();
		$all_parents = array();

		foreach ( $all_pages as $page ) {
			if ( $page->post_parent ) {
				$all_parents[ (string) $page->post_parent ] = true;
			}
		}

		$front_page_id = get_option( 'page_on_front' );
		if ( isset( $all_parents[ $front_page_id ] ) ) {
			$all_parents['front'] = true;
		}

		return $all_parents;
	}

	/**
	 * Get all published pages (optimized query).
	 *
	 * @since 1.0.0
	 * @return array Array of page objects.
	 */
	public static function get_pages() {
		global $wpdb;

		$last_changed = wp_cache_get_last_changed( 'posts' );
		$cache_key    = "ayudawp_wvc_pages:$last_changed";
		$pages        = wp_cache_get( $cache_key, 'ayudawp_wvc' );

		if ( false === $pages ) {
			// Direct query for performance with caching - faster than get_posts for large sites.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$pages = $wpdb->get_results(
				"SELECT ID, post_parent, post_title, post_status 
				FROM {$wpdb->posts} 
				WHERE post_type = 'page' 
				AND post_status = 'publish' 
				ORDER BY post_title ASC"
			);
			wp_cache_set( $cache_key, $pages, 'ayudawp_wvc' );
		}

		return apply_filters( 'ayudawp_wvc_get_pages', $pages );
	}

	/**
	 * Render the visibility conditions UI in widget form.
	 *
	 * @since 1.0.0
	 * @param WP_Widget $widget   Widget instance.
	 * @param null      $return   Unused.
	 * @param array     $instance Widget settings.
	 * @return void
	 */
	public static function widget_conditions_admin( $widget, $return, $instance ) {
		// The form of a widget that sits in a sidebar registered with
		// `show_in_rest` can be read by anybody through
		// GET /wp/v2/widgets/<id>?context=edit: core's
		// get_item_permissions_check() returns true for that sidebar without
		// asking for any capability
		// (wp-includes/rest-api/endpoints/class-wp-rest-widgets-controller.php:178-186
		// and :199-203 in WordPress 7.1.3). Measured with no session on
		// 21 Oct 2026: HTTP 200 and 14,982 bytes of form. Core already puts the
		// widget's own settings in there, and the rules are not added to it for
		// somebody who could not edit them anyway. Widgets belong to one site,
		// so the per-site capability is the right one on a network too.
		if ( ! current_user_can( 'edit_theme_options' ) ) {
			return;
		}

		// Get widget ID (e.g., 'categories-2').
		$widget_id = $widget->id;

		// Rules carried in the instance come first: they are what the user is
		// editing, in the Customizer or in the legacy widget block.
		$conditions = self::get_pending_conditions( $instance );

		// Then our own storage, but only under an id that is the widget's own.
		// In the legacy widget block the id is a position on the page, and the
		// rules stored under it belong to another widget, or to none.
		if ( null === $conditions && ! self::$widget_id_untrusted && class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			$conditions = AyudaWP_WVC_Data_Manager::get_conditions( $widget_id );
		}

		// Fall back to instance conditions (legacy/Jetpack format).
		if ( null === $conditions && isset( $instance['conditions'] ) ) {
			$conditions = $instance['conditions'];
		}

		// In a shape the form can paint, whatever was read (1.6.1).
		$conditions = self::form_conditions( $conditions );

		$visible_value = '0';
		if ( isset( $_POST['widget-conditions-visible'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- interface state (was the panel open), only echoed back escaped; this form is rendered inside the widget save that core has already verified.
			$visible_value = sanitize_text_field( wp_unslash( $_POST['widget-conditions-visible'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- interface state, see the line above.
		}

		$hide_class = ( empty( $visible_value ) || '0' === $visible_value ) ? 'widget-conditional-hide' : '';

		?>
		<div class="widget-conditional <?php echo esc_attr( $hide_class ); ?>">
			<input type="hidden" name="widget-conditions-visible" value="<?php echo esc_attr( $visible_value ); ?>" />
			<?php if ( ! self::$widget_id_untrusted ) : // That id would be a position on the page: see $widget_id_untrusted. ?>
				<input type="hidden" name="<?php echo esc_attr( $widget->get_field_name( 'conditions[widget_id]' ) ); ?>" value="<?php echo esc_attr( $widget_id ); ?>" />
			<?php endif; ?>

			<?php if ( ! isset( $_POST['widget-conditions-visible'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Missing -- interface state: decides whether to print the Visibility button. ?>
				<a href="#" class="button display-options"><?php esc_html_e( 'Visibility', 'widget-visibility-control' ); ?></a>
			<?php endif; ?>

			<div class="widget-conditional-inner">
				<?php
				// The widget's own rules are the first group, and the extra ones
				// follow, numbered from 0 (1.7.0).
				self::render_form_group( $widget, $conditions, null );
				foreach ( $conditions['groups'] as $group_index => $group ) {
					self::render_form_group( $widget, $group, $group_index );
				}
				?>
				<div class="condition-groups-add">
					<button type="button" class="button add-group"><?php esc_html_e( 'Add rule group', 'widget-visibility-control' ); ?></button>
					<p class="description groups-help"><?php esc_html_e( 'With more than one group, the widget is shown only when all of them allow it.', 'widget-visibility-control' ); ?></p>
				</div>

				<?php
				// Schedule defaults.
				$schedule = isset( $conditions['schedule'] ) ? $conditions['schedule'] : array();
				$schedule = wp_parse_args(
					$schedule,
					array(
						'enabled'     => false,
						'action'      => '',
						'from'        => '',
						'to'          => '',
						'no_end_date' => false,
					)
				);

				// Parse existing dates using WordPress timezone.
				$from_parts = self::parse_schedule_date( $schedule['from'] );
				$to_parts   = self::parse_schedule_date( $schedule['to'] );

				// Get WordPress timezone.
				$timezone_string = wp_timezone_string();
				?>
				<div class="conditions-schedule">
					<div class="schedule-header">
						<?php esc_html_e( 'Time Schedule', 'widget-visibility-control' ); ?>
						<span class="schedule-timezone">(<?php echo esc_html( $timezone_string ); ?>)</span>
					</div>

					<div class="schedule-action">
						<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][action]' ) ); ?>" class="schedule-action-select">
							<option value="" <?php selected( $schedule['action'], '' ); ?>><?php esc_html_e( '-- No schedule --', 'widget-visibility-control' ); ?></option>
							<option value="show" <?php selected( $schedule['action'], 'show' ); ?>><?php esc_html_e( 'Show only during period', 'widget-visibility-control' ); ?></option>
							<option value="hide" <?php selected( $schedule['action'], 'hide' ); ?>><?php esc_html_e( 'Hide during period', 'widget-visibility-control' ); ?></option>
						</select>
					</div>

					<div class="schedule-dates"<?php echo empty( $schedule['action'] ) ? ' style="display: none;"' : ''; ?>>
						<div class="schedule-row">
							<span class="schedule-label"><?php esc_html_e( 'From:', 'widget-visibility-control' ); ?></span>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][from_day]' ) ); ?>" class="schedule-day">
								<?php for ( $d = 1; $d <= 31; $d++ ) : ?>
									<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $from_parts['day'], $d ); ?>><?php echo esc_html( $d ); ?></option>
								<?php endfor; ?>
							</select>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][from_month]' ) ); ?>" class="schedule-month">
								<?php
								global $wp_locale;
								for ( $m = 1; $m <= 12; $m++ ) :
									?>
									<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $from_parts['month'], $m ); ?>><?php echo esc_html( $wp_locale->get_month_abbrev( $wp_locale->get_month( $m ) ) ); ?></option>
								<?php endfor; ?>
							</select>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][from_year]' ) ); ?>" class="schedule-year">
								<?php
								$current_year = (int) wp_date( 'Y' );
								for ( $y = $current_year; $y <= $current_year + 5; $y++ ) :
									?>
									<option value="<?php echo esc_attr( $y ); ?>" <?php selected( $from_parts['year'], $y ); ?>><?php echo esc_html( $y ); ?></option>
								<?php endfor; ?>
							</select>
							<span class="schedule-at">@</span>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][from_hour]' ) ); ?>" class="schedule-hour">
								<?php for ( $h = 0; $h <= 23; $h++ ) : ?>
									<option value="<?php echo esc_attr( $h ); ?>" <?php selected( $from_parts['hour'], $h ); ?>><?php echo esc_html( str_pad( $h, 2, '0', STR_PAD_LEFT ) ); ?></option>
								<?php endfor; ?>
							</select>
							<span class="schedule-colon">:</span>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][from_minute]' ) ); ?>" class="schedule-minute">
								<?php for ( $min = 0; $min <= 59; $min += 5 ) : ?>
									<option value="<?php echo esc_attr( $min ); ?>" <?php selected( $from_parts['minute'], $min ); ?>><?php echo esc_html( str_pad( $min, 2, '0', STR_PAD_LEFT ) ); ?></option>
								<?php endfor; ?>
							</select>
						</div>

						<?php
						$no_end_date = ! empty( $schedule['no_end_date'] );
						$to_disabled = $no_end_date ? ' disabled' : '';
						$to_class    = $no_end_date ? ' schedule-row-disabled' : '';
						?>
						<div class="schedule-row schedule-row-to<?php echo esc_attr( $to_class ); ?>">
							<span class="schedule-label"><?php esc_html_e( 'To:', 'widget-visibility-control' ); ?></span>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][to_day]' ) ); ?>" class="schedule-day"<?php echo esc_attr( $to_disabled ); ?>>
								<?php for ( $d = 1; $d <= 31; $d++ ) : ?>
									<option value="<?php echo esc_attr( $d ); ?>" <?php selected( $to_parts['day'], $d ); ?>><?php echo esc_html( $d ); ?></option>
								<?php endfor; ?>
							</select>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][to_month]' ) ); ?>" class="schedule-month"<?php echo esc_attr( $to_disabled ); ?>>
								<?php for ( $m = 1; $m <= 12; $m++ ) : ?>
									<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $to_parts['month'], $m ); ?>><?php echo esc_html( $wp_locale->get_month_abbrev( $wp_locale->get_month( $m ) ) ); ?></option>
								<?php endfor; ?>
							</select>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][to_year]' ) ); ?>" class="schedule-year"<?php echo esc_attr( $to_disabled ); ?>>
								<?php for ( $y = $current_year; $y <= $current_year + 5; $y++ ) : ?>
									<option value="<?php echo esc_attr( $y ); ?>" <?php selected( $to_parts['year'], $y ); ?>><?php echo esc_html( $y ); ?></option>
								<?php endfor; ?>
							</select>
							<span class="schedule-at">@</span>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][to_hour]' ) ); ?>" class="schedule-hour"<?php echo esc_attr( $to_disabled ); ?>>
								<?php for ( $h = 0; $h <= 23; $h++ ) : ?>
									<option value="<?php echo esc_attr( $h ); ?>" <?php selected( $to_parts['hour'], $h ); ?>><?php echo esc_html( str_pad( $h, 2, '0', STR_PAD_LEFT ) ); ?></option>
								<?php endfor; ?>
							</select>
							<span class="schedule-colon">:</span>
							<select name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][to_minute]' ) ); ?>" class="schedule-minute"<?php echo esc_attr( $to_disabled ); ?>>
								<?php for ( $min = 0; $min <= 59; $min += 5 ) : ?>
									<option value="<?php echo esc_attr( $min ); ?>" <?php selected( $to_parts['minute'], $min ); ?>><?php echo esc_html( str_pad( $min, 2, '0', STR_PAD_LEFT ) ); ?></option>
								<?php endfor; ?>
							</select>
						</div>

						<div class="schedule-no-end-date">
							<label>
								<input type="checkbox" name="<?php echo esc_attr( $widget->get_field_name( 'conditions[schedule][no_end_date]' ) ); ?>" value="1" class="schedule-no-end-checkbox" <?php checked( $no_end_date ); ?> />
								<?php esc_html_e( 'No end date', 'widget-visibility-control' ); ?>
							</label>
						</div>
					</div>
				</div>

				<?php
				$hidden_devices = self::hidden_devices( $conditions );
				$breakpoints    = self::device_breakpoints();
				?>
				<div class="conditions-devices">
					<div class="devices-header"><?php esc_html_e( 'Hide on devices', 'widget-visibility-control' ); ?></div>
					<div class="devices-options">
						<?php foreach ( self::device_labels() as $device => $device_label ) : ?>
							<label class="devices-option">
								<input type="checkbox" name="<?php echo esc_attr( $widget->get_field_name( 'conditions[hide_devices][]' ) ); ?>" value="<?php echo esc_attr( $device ); ?>" <?php checked( in_array( $device, $hidden_devices, true ) ); ?> />
								<?php echo esc_html( $device_label ); ?>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="description devices-help">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: last screen width counted as mobile, such as 480px; 2: last screen width counted as tablet, such as 782px. */
								__( 'By screen width, the same as WordPress: mobile up to %1$s, tablet up to %2$s. The widget is still in the page and only hidden from view, so do not use this for anything private.', 'widget-visibility-control' ),
								$breakpoints['mobile'],
								$breakpoints['tablet']
							)
						);
						?>
					</p>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Print one group of rules of the classic form.
	 *
	 * Each group has its own field names, so the lists that are paired by
	 * position (types and values) never mix the rows of two groups. The first
	 * group keeps the names the form had before there were groups.
	 *
	 * @since 1.7.0
	 * @param WP_Widget $widget Widget the form belongs to.
	 * @param array     $group  Group in the shape form_conditions() gives.
	 * @param int|null  $index  Position among the extra groups, or null for the first group.
	 * @return void
	 */
	private static function render_form_group( $widget, $group, $index ) {
		$base  = ( null === $index ) ? 'conditions' : 'conditions[groups][' . (int) $index . ']';
		$class = ( '1' === $group['match_all'] ) ? 'intersection' : 'conjunction';
		?>
		<div class="condition-group <?php echo esc_attr( $class ); ?>">
			<div class="condition-group-header"<?php echo null === $index ? ' style="display: none;"' : ''; ?>>
				<span class="condition-group-separator"><?php echo esc_html_x( 'and also', 'Between two groups of rules', 'widget-visibility-control' ); ?></span>
				<button type="button" class="button-link button-link-delete delete-group"><?php esc_html_e( 'Remove group', 'widget-visibility-control' ); ?></button>
			</div>

			<div class="condition-top">
				<?php
				$action_select = sprintf(
					'<select name="%s"><option value="show" %s>%s</option><option value="hide" %s>%s</option></select>',
					esc_attr( $widget->get_field_name( $base . '[action]' ) ),
					selected( $group['action'], 'show', false ),
					esc_html_x( 'Show', 'Widget visibility action', 'widget-visibility-control' ),
					selected( $group['action'], 'hide', false ),
					esc_html_x( 'Hide', 'Widget visibility action', 'widget-visibility-control' )
				);

				$allowed_select = array(
					'select' => array( 'name' => array() ),
					'option' => array(
						'value'    => array(),
						'selected' => array(),
					),
				);

				printf(
					/* translators: %s: dropdown select for show/hide action */
					esc_html_x( '%s if:', 'Widget visibility: show/hide dropdown', 'widget-visibility-control' ),
					wp_kses( $action_select, $allowed_select )
				);
				?>
			</div>

			<div class="conditions">
				<?php foreach ( $group['rules'] as $rule_index => $rule ) : ?>
					<?php
					$rule = wp_parse_args(
						$rule,
						array(
							'major'        => '',
							'minor'        => '',
							'has_children' => '',
						)
					);

					// Every rule posts exactly one value, whatever its type: the
					// list, the URL field or an empty placeholder. Rule types and
					// values are paired by position, so a row that posted nothing
					// would shift the values of the rows below it.
					$is_url_rule  = ( 'url' === $rule['major'] );
					$has_no_value = ( '' === $rule['major'] || 'always' === $rule['major'] );
					$minor_name   = $widget->get_field_name( $base . '[rules_minor][]' );
					?>
					<div class="condition" data-rule-major="<?php echo esc_attr( $rule['major'] ); ?>" data-rule-minor="<?php echo esc_attr( $rule['minor'] ); ?>" data-rule-has-children="<?php echo esc_attr( $rule['has_children'] ); ?>">
						<div class="selection alignleft">
							<select class="conditions-rule-major" name="<?php echo esc_attr( $widget->get_field_name( $base . '[rules_major][]' ) ); ?>">
								<option value="" <?php selected( '', $rule['major'] ); ?>><?php echo esc_html_x( '-- Select --', 'Dropdown default option', 'widget-visibility-control' ); ?></option>
								<option value="category" <?php selected( 'category', $rule['major'] ); ?>><?php esc_html_e( 'Category', 'widget-visibility-control' ); ?></option>
								<option value="author" <?php selected( 'author', $rule['major'] ); ?>><?php esc_html_e( 'Author', 'widget-visibility-control' ); ?></option>
								<option value="loggedin" <?php selected( 'loggedin', $rule['major'] ); ?>><?php esc_html_e( 'User', 'widget-visibility-control' ); ?></option>
								<option value="role" <?php selected( 'role', $rule['major'] ); ?>><?php esc_html_e( 'Role', 'widget-visibility-control' ); ?></option>
								<option value="capability" <?php selected( 'capability', $rule['major'] ); ?>><?php esc_html_e( 'Capability', 'widget-visibility-control' ); ?></option>
								<option value="tag" <?php selected( 'tag', $rule['major'] ); ?>><?php esc_html_e( 'Tag', 'widget-visibility-control' ); ?></option>
								<option value="date" <?php selected( 'date', $rule['major'] ); ?>><?php esc_html_e( 'Date', 'widget-visibility-control' ); ?></option>
								<option value="page" <?php selected( 'page', $rule['major'] ); ?>><?php esc_html_e( 'Page', 'widget-visibility-control' ); ?></option>
								<option value="url" <?php selected( 'url', $rule['major'] ); ?>><?php esc_html_e( 'URL', 'widget-visibility-control' ); ?></option>
								<?php if ( get_taxonomies( array( '_builtin' => false ) ) ) : ?>
									<option value="taxonomy" <?php selected( 'taxonomy', $rule['major'] ); ?>><?php esc_html_e( 'Taxonomy', 'widget-visibility-control' ); ?></option>
								<?php endif; ?>
								<option value="always" <?php selected( 'always', $rule['major'] ); ?>><?php esc_html_e( 'Always', 'widget-visibility-control' ); ?></option>
							</select>

							<?php echo esc_html_x( 'is', 'Condition: Page is Front page', 'widget-visibility-control' ); ?>

							<select class="conditions-rule-taxonomy-picker" style="display: none;" disabled>
								<option value=""><?php echo esc_html_x( '-- Select taxonomy --', 'Taxonomy picker default', 'widget-visibility-control' ); ?></option>
							</select>

							<select class="conditions-rule-minor" name="<?php echo esc_attr( $minor_name ); ?>" <?php disabled( $has_no_value || $is_url_rule ); ?><?php echo $is_url_rule ? ' style="display: none;"' : ''; ?>>
								<option value="<?php echo esc_attr( $is_url_rule ? '' : $rule['minor'] ); ?>" selected="selected"></option>
							</select>

							<input type="text" class="conditions-rule-url" name="<?php echo esc_attr( $minor_name ); ?>" value="<?php echo esc_attr( $is_url_rule ? $rule['minor'] : '' ); ?>" placeholder="shop/*" aria-label="<?php esc_attr_e( 'URL or path', 'widget-visibility-control' ); ?>" dir="ltr" autocomplete="off" spellcheck="false" <?php disabled( ! $is_url_rule ); ?><?php echo $is_url_rule ? '' : ' style="display: none;"'; ?> />
							<span class="conditions-rule-url-help description"<?php echo $is_url_rule ? '' : ' style="display: none;"'; ?>><?php esc_html_e( 'Path or full URL. Use * as a wildcard: shop/* matches /shop/ and everything below it.', 'widget-visibility-control' ); ?></span>

							<input type="hidden" class="conditions-rule-empty" name="<?php echo esc_attr( $minor_name ); ?>" value="" <?php disabled( ! $has_no_value ); ?> />

							<span class="conditions-rule-has-children"<?php echo empty( $rule['has_children'] ) ? ' style="display: none;"' : ''; ?>>
								<label>
									<input type="checkbox" name="<?php echo esc_attr( $widget->get_field_name( $base . '[page_children][' . $rule_index . ']' ) ); ?>" value="has" <?php checked( $rule['has_children'], true ); ?> />
									<?php esc_html_e( 'Include children', 'widget-visibility-control' ); ?>
								</label>
							</span>
						</div>

						<div class="condition-control">
							<span class="condition-conjunction"><?php echo esc_html_x( 'or', 'Condition separator', 'widget-visibility-control' ); ?></span>
							<span class="condition-intersection"><?php echo esc_html_x( 'and', 'Condition separator', 'widget-visibility-control' ); ?></span>
							<div class="actions alignright">
								<a href="#" class="delete-condition dashicons dashicons-no"><span class="screen-reader-text"><?php esc_html_e( 'Delete', 'widget-visibility-control' ); ?></span></a>
								<a href="#" class="add-condition dashicons dashicons-plus"><span class="screen-reader-text"><?php esc_html_e( 'Add', 'widget-visibility-control' ); ?></span></a>
							</div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>

			<div class="condition-match">
				<label>
					<input type="checkbox" name="<?php echo esc_attr( $widget->get_field_name( $base . '[match_all]' ) ); ?>" value="1" class="conditions-match-all" <?php checked( $group['match_all'], '1' ); ?> />
					<?php esc_html_e( 'Match all conditions', 'widget-visibility-control' ); ?>
				</label>
			</div>
		</div>
		<?php
	}

	/**
	 * Translated names of the devices, keyed by the stored name.
	 *
	 * @since 1.6.0
	 * @return string[]
	 */
	public static function device_labels() {
		return array(
			'mobile'  => __( 'Mobile', 'widget-visibility-control' ),
			'tablet'  => __( 'Tablet', 'widget-visibility-control' ),
			'desktop' => __( 'Desktop', 'widget-visibility-control' ),
		);
	}

	/**
	 * Parse a schedule date string into components.
	 * Uses WordPress timezone for consistent date handling.
	 *
	 * @since 1.1.0
	 * @param string $date_string Date in 'Y-m-d H:i' format.
	 * @return array Date components with defaults.
	 */
	public static function parse_schedule_date( $date_string ) {
		// Get current time in WordPress timezone for defaults.
		$defaults = array(
			'year'   => (int) wp_date( 'Y' ),
			'month'  => (int) wp_date( 'n' ),
			'day'    => (int) wp_date( 'j' ),
			'hour'   => 0,
			'minute' => 0,
		);

		if ( empty( $date_string ) ) {
			return $defaults;
		}

		// Parse the date string using WordPress timezone.
		try {
			$wp_timezone = wp_timezone();
			$date        = new DateTime( $date_string, $wp_timezone );

			return array(
				'year'   => (int) $date->format( 'Y' ),
				'month'  => (int) $date->format( 'n' ),
				'day'    => (int) $date->format( 'j' ),
				'hour'   => (int) $date->format( 'G' ),
				'minute' => (int) $date->format( 'i' ),
			);
		} catch ( Exception $e ) {
			return $defaults;
		}
	}

	/**
	 * Process widget conditions on save.
	 *
	 * @since 1.0.0
	 * @param array          $instance     Current widget settings.
	 * @param array          $new_instance New settings from form.
	 * @param array          $old_instance Previous settings.
	 * @param WP_Widget|null $widget       The widget being saved, as the filter passes it.
	 * @return array Modified settings.
	 */
	public static function widget_update( $instance, $new_instance, $old_instance, $widget = null ) {
		$fields     = ( isset( $new_instance['conditions'] ) && is_array( $new_instance['conditions'] ) ) ? $new_instance['conditions'] : array();
		$conditions = self::read_form_group( $fields );

		// Whether a form came with this update is told by this field, and only by
		// it: the Customizer also redraws a widget from the value of its setting
		// alone, with no fields at all. See the `'' === $form_widget_id` branch.
		$form_widget_id = isset( $new_instance['conditions']['widget_id'] ) ? sanitize_text_field( $new_instance['conditions']['widget_id'] ) : '';

		// The id the rules are stored under comes from the widget the filter
		// passes, which is the one core is really saving, and falls back to the
		// form only if the filter gave nothing.
		$widget_id = ( $widget instanceof WP_Widget && '' !== (string) $widget->id ) ? (string) $widget->id : $form_widget_id;

		// Extra groups of rules (1.7.0). One with no rules says nothing, so it is
		// not stored. Where rules travel in the instance it is kept while it is
		// being filled in, for the same reason as a URL rule without a pattern
		// (see read_form_group()), and clean_pending_conditions() drops it.
		$keep_unfinished = is_customize_preview() || self::$widget_id_untrusted;
		$groups          = array();
		if ( isset( $fields['groups'] ) && is_array( $fields['groups'] ) ) {
			foreach ( $fields['groups'] as $group_fields ) {
				$group = self::read_form_group( is_array( $group_fields ) ? $group_fields : array() );
				if ( $keep_unfinished || array() !== $group['rules'] ) {
					$groups[] = $group;
				}
			}
		}
		if ( array() !== $groups ) {
			$conditions['groups'] = $groups;
		}
		if ( ! $keep_unfinished ) {
			$conditions = self::promote_first_group( $conditions );
		}

		// Process schedule data.
		$conditions['schedule'] = self::process_schedule_data( $new_instance );

		// Devices to hide on: checkboxes, so a device that is not ticked sends
		// nothing, and no list at all is "shown everywhere". Stored only when it
		// says something.
		$hidden_devices = self::sanitize_hidden_devices( isset( $new_instance['conditions']['hide_devices'] ) ? $new_instance['conditions']['hide_devices'] : array() );
		if ( array() !== $hidden_devices ) {
			$conditions['hide_devices'] = $hidden_devices;
		}

		// Determine what we have. A widget may have only devices to hide on,
		// and that has to be stored like rules or a schedule.
		$has_any = self::has_conditions( $conditions );

		// Two places where nothing is stored here and the rules stay in the
		// instance:
		//
		// - The Customizer, where nothing is saved until the changes are
		//   published and a widget update may only write the widget's own
		//   option: core answers `widget_setting_too_many_options` otherwise
		//   (wp-includes/class-wp-customize-widgets.php:1647).
		//   absorb_pending_conditions() stores them on publish.
		// - The legacy widget block's encode request, where the widget's id is a
		//   position on the page (see $widget_id_untrusted). They are stored
		//   when the block saves the widget, further down in this method.
		$untrusted = self::$widget_id_untrusted;

		if ( is_customize_preview() || $untrusted ) {
			// A widget cancels its own update by returning false, and that stands:
			// writing a key into it would turn it into an instance with nothing
			// but the rules, and core would save that.
			if ( ! is_array( $instance ) ) {
				return $instance;
			}

			// Whether the panel's fields came with this update. In the Customizer
			// that is told by the id field. In the legacy widget block there is
			// no id field, because the id would be a position, so it is told by
			// the panel's own fields, which all live under `conditions`.
			$has_form = $untrusted
				? ( isset( $new_instance['conditions'] ) && is_array( $new_instance['conditions'] ) )
				: ( '' !== $form_widget_id );

			// No form came with this update. "No fields" is not "no rules": the
			// rules the instance carried stay as they were. Where they are:
			//
			// - The Customizer also redraws a widget from the value of its setting
			//   alone (`sanitized_widget_setting`,
			//   wp-includes/class-wp-customize-widgets.php:1601), and then the
			//   instance itself arrives where the fields would be.
			// - The legacy widget block sends the widget's own fields as the new
			//   instance, and the instance it is editing as the old one
			//   (class-wp-rest-widget-types-controller.php:488-512 in 7.1.4).
			if ( ! $has_form ) {
				$carried = self::get_pending_conditions( $untrusted ? $old_instance : $new_instance );

				if ( null === $carried ) {
					unset( $instance[ self::PENDING_KEY ] );
				} else {
					$instance[ self::PENDING_KEY ] = $carried;
				}

				return $instance;
			}

			unset( $instance['conditions'] );

			// What is stored is only asked for by id where the id is the widget's
			// own. In the legacy widget block, the rules the widget had are the
			// ones its instance carried, put there by rest_prepare_widget().
			$has_stored  = ! $untrusted && class_exists( 'AyudaWP_WVC_Data_Manager' ) && null !== AyudaWP_WVC_Data_Manager::get_conditions( $widget_id );
			$had_pending = is_array( $old_instance ) && array_key_exists( self::PENDING_KEY, $old_instance );

			if ( $has_any || array() !== $groups ) {
				$instance[ self::PENDING_KEY ] = $conditions;
			} elseif ( $has_stored || $had_pending ) {
				// An empty set is kept on purpose: it is what says "remove the rules".
				$instance[ self::PENDING_KEY ] = array();
			} else {
				unset( $instance[ self::PENDING_KEY ] );
			}

			return $instance;
		}

		// A widget cancels its own update by returning false, and core then keeps
		// the widget as it was (WP_Widget::update_callback(),
		// wp-includes/class-wp-widget.php:476-480 in 7.1.5). Its rules stay as
		// they were too, as in the Customizer above (1.6.1). Up to 1.6.0 they
		// were stored or removed anyway, by both branches below, and the unset()
		// at the end of this method on that false gave a deprecation notice from
		// PHP 8.1 on.
		if ( ! is_array( $instance ) ) {
			return $instance;
		}

		// The legacy widget block saving a widget: PUT /wp/v2/widgets/<id>, alone
		// or in a batch, sends the instance it edited and none of the panel's
		// fields, and core puts that instance where the fields would be
		// (class-wp-rest-widgets-controller.php:598-603 in 7.1.4). Here the id is
		// the widget's own, taken by core from the URL (:531-535) and set on the
		// widget before this filter runs (WP_Widget::update_callback()), so this
		// is where the rules the instance carried are stored.
		if ( '' === $form_widget_id && '' !== $widget_id && class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			$carried = self::get_pending_conditions( $new_instance );

			if ( null !== $carried ) {
				unset( $instance['conditions'], $instance[ self::PENDING_KEY ] );

				// Rebuilt key by key, as on a Customizer publish: whoever can call
				// the encode route can put anything in an instance and have core
				// sign it, so nothing is copied as it came.
				$carried = self::clean_pending_conditions( $carried );

				AyudaWP_WVC_Data_Manager::clear_cache();

				if ( self::has_conditions( $carried ) ) {
					AyudaWP_WVC_Data_Manager::save_conditions( $widget_id, $carried );
					do_action( 'ayudawp_wvc_conditions_save', $widget_id, $carried );
				} elseif ( null !== AyudaWP_WVC_Data_Manager::get_conditions( $widget_id ) ) {
					AyudaWP_WVC_Data_Manager::delete_conditions( $widget_id );
					do_action( 'ayudawp_wvc_conditions_delete', $widget_id );
				}

				return $instance;
			}
		}

		// Save to our data manager. The gate is the form field, not the id: with
		// no form there is nothing to save and nothing to remove, and the id now
		// comes from the widget object, so it is never empty. Gating on the id
		// deleted the stored rules of a widget whose title was edited through
		// PUT /wp/v2/widgets/<id>, which sends the instance and no panel fields
		// (measured 21 Oct 2026; the cell [sin-panel] of panel-widget-heredado
		// covers it). Up to 1.5.0 the id *was* the form field, so one test did
		// the work of both.
		if ( '' !== $form_widget_id && class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			// Clear cache before saving to ensure fresh data.
			AyudaWP_WVC_Data_Manager::clear_cache();

			if ( $has_any ) {
				AyudaWP_WVC_Data_Manager::save_conditions( $widget_id, $conditions );
			} else {
				AyudaWP_WVC_Data_Manager::delete_conditions( $widget_id );
			}
		}

		// Make sure the instance carries no stale `conditions` from Jetpack-format
		// data. Our own storage in ayudawp_wvc_conditions is authoritative; leaving
		// a copy inside the instance creates a false positive in the Jetpack data
		// detector and a divergent source of truth.
		$had_legacy_conditions = isset( $old_instance['conditions'] );
		unset( $instance['conditions'], $instance[ self::PENDING_KEY ] );

		// Fire actions for extensions based on the actual save outcome.
		if ( $has_any ) {
			$changed = ! $had_legacy_conditions
				|| wp_json_encode( $conditions ) !== wp_json_encode( $old_instance['conditions'] );
			if ( $changed ) {
				do_action( 'ayudawp_wvc_conditions_save', $widget_id, $conditions );
			}
		} elseif ( $had_legacy_conditions ) {
			do_action( 'ayudawp_wvc_conditions_delete', $widget_id );
		}

		return $instance;
	}

	/**
	 * Read one group of rules from the fields of the classic form.
	 *
	 * @since 1.7.0 Taken out of widget_update(), which reads the first group and the extra ones with it.
	 * @param array $fields The group's fields: action, match_all, rules_major, rules_minor and page_children.
	 * @return array Group with `action`, `match_all` and `rules`.
	 */
	private static function read_form_group( $fields ) {
		$group = array(
			'action'    => self::read_action( $fields ),
			'match_all' => ! empty( $fields['match_all'] ) ? '1' : '0',
			'rules'     => array(),
		);

		if ( ! isset( $fields['rules_major'] ) || ! is_array( $fields['rules_major'] ) ) {
			return $group;
		}

		foreach ( $fields['rules_major'] as $index => $major_rule ) {
			$major_rule = sanitize_text_field( $major_rule );
			if ( empty( $major_rule ) ) {
				continue;
			}

			$minor_raw = isset( $fields['rules_minor'][ $index ] ) ? $fields['rules_minor'][ $index ] : '';

			if ( 'url' === $major_rule ) {
				// A URL pattern has its own cleaner: sanitize_text_field() deletes
				// the percent-encoded octets of an address pasted from the browser.
				$minor_rule = self::sanitize_url_pattern( $minor_raw );

				// A URL rule without a pattern says nothing, so it is not stored.
				// Where rules travel in the instance (the Customizer, the legacy
				// widget block) it is kept while it is being typed: every change
				// goes through here, and dropping the rule would make the form
				// come back without it. It is dropped when the rules are stored,
				// by clean_pending_conditions().
				if ( '' === $minor_rule && ! is_customize_preview() && ! self::$widget_id_untrusted ) {
					continue;
				}
			} else {
				$minor_rule = sanitize_text_field( $minor_raw );
			}

			$group['rules'][] = array(
				'major'        => $major_rule,
				'minor'        => $minor_rule,
				'has_children' => isset( $fields['page_children'][ $index ] ),
			);
		}

		return $group;
	}

	/**
	 * What a group of rules does when it matches: `hide`, or `show` for anything else.
	 *
	 * The one place that reads it, so the panel and the evaluator cannot give
	 * two answers. Up to 1.6.1 the panel showed "Show if" for a missing action
	 * and the evaluator ignored the rules.
	 *
	 * @since 1.7.0
	 * @param mixed $group Group of rules, or a whole set of conditions.
	 * @return string `show` or `hide`.
	 */
	public static function read_action( $group ) {
		return ( is_array( $group ) && isset( $group['action'] ) && 'hide' === $group['action'] ) ? 'hide' : 'show';
	}

	/**
	 * Whether a group of rules needs all of them, `1`, or any of them, `0`.
	 *
	 * As text, whatever it was stored as: up to 1.6.1 the panel took the number
	 * 1 for "Match all" and the evaluator did not.
	 *
	 * @since 1.7.0
	 * @param mixed $group Group of rules, or a whole set of conditions.
	 * @return string `0` or `1`.
	 */
	public static function read_match_all( $group ) {
		return ( is_array( $group ) && isset( $group['match_all'] ) && is_scalar( $group['match_all'] ) && '1' === (string) $group['match_all'] ) ? '1' : '0';
	}

	/**
	 * The extra groups of rules a set of conditions has.
	 *
	 * The first group is the set itself (`action`, `match_all` and `rules`),
	 * which is Jetpack's format and the one every version reads. The extra ones
	 * are a list under `groups`, each with those same three keys. A widget is
	 * shown only when every group allows it.
	 *
	 * Only the shape of the list is checked here, because it can come from
	 * block markup. What is inside each group is read with read_action(),
	 * read_match_all() and normalize_rule().
	 *
	 * @since 1.7.0
	 * @param mixed $conditions Conditions, from anywhere.
	 * @return array[] Groups, possibly none, each with an array in `rules`.
	 */
	public static function extra_groups( $conditions ) {
		if ( ! is_array( $conditions ) || ! isset( $conditions['groups'] ) || ! is_array( $conditions['groups'] ) ) {
			return array();
		}

		$groups = array();
		foreach ( $conditions['groups'] as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			if ( ! isset( $group['rules'] ) || ! is_array( $group['rules'] ) ) {
				$group['rules'] = array();
			}
			$groups[] = $group;
		}

		return $groups;
	}

	/**
	 * Put the first extra group in the place of the widget's own rules when it has none.
	 *
	 * Somebody can empty the first group and leave the others. Stored like
	 * this, a set of conditions has extra groups only when it has a first one.
	 *
	 * @since 1.7.0
	 * @param array $conditions Clean conditions, about to be stored.
	 * @return array The same conditions.
	 */
	public static function promote_first_group( $conditions ) {
		if ( ! empty( $conditions['rules'] ) || empty( $conditions['groups'] ) ) {
			return $conditions;
		}

		$first = array_shift( $conditions['groups'] );

		$conditions['action']    = $first['action'];
		$conditions['match_all'] = $first['match_all'];
		$conditions['rules']     = $first['rules'];

		if ( array() === $conditions['groups'] ) {
			unset( $conditions['groups'] );
		}

		return $conditions;
	}

	/**
	 * Process schedule data from form submission.
	 *
	 * @since 1.1.0
	 * @param array $new_instance New settings from form.
	 * @return array Processed schedule data.
	 */
	private static function process_schedule_data( $new_instance ) {
		$schedule = array(
			'enabled'     => false,
			'action'      => '',
			'from'        => '',
			'to'          => '',
			'no_end_date' => false,
		);

		if ( ! isset( $new_instance['conditions']['schedule'] ) ) {
			return $schedule;
		}

		$sched_data = $new_instance['conditions']['schedule'];
		$action     = isset( $sched_data['action'] ) ? sanitize_text_field( $sched_data['action'] ) : '';

		if ( empty( $action ) ) {
			return $schedule;
		}

		$schedule['enabled']     = true;
		$schedule['action']      = $action;
		$schedule['no_end_date'] = ! empty( $sched_data['no_end_date'] );

		// Build from date using WordPress timezone.
		$current_year = (int) wp_date( 'Y' );
		$from_year    = isset( $sched_data['from_year'] ) ? absint( $sched_data['from_year'] ) : $current_year;
		$from_month   = isset( $sched_data['from_month'] ) ? absint( $sched_data['from_month'] ) : 1;
		$from_day     = isset( $sched_data['from_day'] ) ? absint( $sched_data['from_day'] ) : 1;
		$from_hour    = isset( $sched_data['from_hour'] ) ? absint( $sched_data['from_hour'] ) : 0;
		$from_minute  = isset( $sched_data['from_minute'] ) ? absint( $sched_data['from_minute'] ) : 0;

		$schedule['from'] = sprintf(
			'%04d-%02d-%02d %02d:%02d',
			$from_year,
			$from_month,
			$from_day,
			$from_hour,
			$from_minute
		);

		// Build to date (even if no_end_date, store the values for UI restoration).
		$to_year   = isset( $sched_data['to_year'] ) ? absint( $sched_data['to_year'] ) : $current_year;
		$to_month  = isset( $sched_data['to_month'] ) ? absint( $sched_data['to_month'] ) : 1;
		$to_day    = isset( $sched_data['to_day'] ) ? absint( $sched_data['to_day'] ) : 1;
		$to_hour   = isset( $sched_data['to_hour'] ) ? absint( $sched_data['to_hour'] ) : 23;
		$to_minute = isset( $sched_data['to_minute'] ) ? absint( $sched_data['to_minute'] ) : 59;

		$schedule['to'] = sprintf(
			'%04d-%02d-%02d %02d:%02d',
			$to_year,
			$to_month,
			$to_day,
			$to_hour,
			$to_minute
		);

		return $schedule;
	}

	/**
	 * Read the rules a widget instance carries from the Customizer, if any.
	 *
	 * @since 1.5.0
	 * @param mixed $instance Widget instance.
	 * @return array|null The rules (an empty array means "no rules"), or null when the instance carries none.
	 */
	private static function get_pending_conditions( $instance ) {
		if ( ! is_array( $instance ) || ! array_key_exists( self::PENDING_KEY, $instance ) ) {
			return null;
		}

		return is_array( $instance[ self::PENDING_KEY ] ) ? $instance[ self::PENDING_KEY ] : array();
	}

	/**
	 * Give the Customizer's block widgets the stored rules of each widget (1.6.0).
	 *
	 * With block widgets, the Customizer hands the legacy widget block the
	 * instance it builds for the browser, `sanitize_widget_js_instance()`
	 * (wp-includes/class-wp-customize-widgets.php:1516 in 7.1.4), and never
	 * calls the widgets REST route, so rest_prepare_widget() does not see it.
	 * Without this the panel opened empty there, and ticking a box in it
	 * replaced, on publish, rules that nobody had been shown.
	 *
	 * The rules go into the instance under PENDING_KEY just before core
	 * encodes and signs it, so the plugin signs nothing here. From there they
	 * follow the Customizer's own flow: widget_update() keeps them in the
	 * instance, and absorb_pending_conditions() stores them on publish. A
	 * widget whose setting is not changed is not saved, so nothing is written
	 * for opening the Customizer.
	 *
	 * @since 1.6.0
	 * @param array  $args       Setting arguments, as core built them.
	 * @param string $setting_id Setting ID, such as widget_text[3].
	 * @return array The same arguments, with the browser value wrapped for widget instances.
	 */
	public static function customizer_setting_args( $args, $setting_id ) {
		if ( ! is_array( $args ) || empty( $args['sanitize_js_callback'] ) || ! is_callable( $args['sanitize_js_callback'] ) ) {
			return $args;
		}

		if ( 1 !== preg_match( '/^widget_(?P<id_base>.+?)\[(?P<widget_number>\d+)\]$/', (string) $setting_id, $matches ) ) {
			return $args;
		}

		$widget_id = $matches['id_base'] . '-' . $matches['widget_number'];
		$original  = $args['sanitize_js_callback'];

		$args['sanitize_js_callback'] = function ( $value, $setting = null ) use ( $original, $widget_id ) {
			return call_user_func( $original, self::with_stored_conditions( $value, $widget_id ), $setting );
		};

		return $args;
	}

	/**
	 * A widget instance with its stored rules under PENDING_KEY, for the Customizer.
	 *
	 * Left as it is when the Customizer uses classic widgets (its panel reads
	 * the rules by id, which is the widget's own there), when the instance
	 * already carries rules (changes not published yet win), when it is not
	 * an array, for somebody who cannot edit widgets, and when the widget has
	 * no rules.
	 *
	 * @since 1.6.0
	 * @param mixed  $value     The setting value: the widget instance.
	 * @param string $widget_id Widget ID.
	 * @return mixed The instance, with the rules when they apply.
	 */
	private static function with_stored_conditions( $value, $widget_id ) {
		if ( ! is_array( $value ) || ! empty( $value['is_widget_customizer_js_value'] ) || array_key_exists( self::PENDING_KEY, $value ) ) {
			return $value;
		}

		if ( ! wp_use_widgets_block_editor() || ! current_user_can( 'edit_theme_options' ) || ! class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			return $value;
		}

		$conditions = AyudaWP_WVC_Data_Manager::get_conditions( $widget_id );
		if ( ! is_array( $conditions ) ) {
			return $value;
		}

		$value[ self::PENDING_KEY ] = $conditions;

		return $value;
	}

	/**
	 * The REST route this request asks for, read the way the REST server reads it (1.6.0).
	 *
	 * init() runs on `plugins_loaded`, before WordPress parses the request, so
	 * the route is taken here from the address in the two ways core accepts
	 * it: the `rest_route` query argument, which is what plain permalinks use
	 * (rest_api_loaded(), wp-includes/rest-api.php), or the path after the REST
	 * prefix, which a site can change with `rest_url_prefix`. Decoded and in
	 * lower case, because the server matches routes without minding case
	 * (wp-includes/rest-api/class-wp-rest-server.php:1172 in 7.1.4).
	 *
	 * Two cases where it does not see what the server sees: a REST prefix
	 * changed later than `plugins_loaded` (from a theme, or on `init`), and a
	 * `rest_route` sent in the body of a POST, which WP::parse_request() puts
	 * before the address (wp-includes/class-wp.php:319-336). The first gets no
	 * hooks, as before 1.6.0. The second only happens with a request built by
	 * hand by somebody who can edit widgets anyway.
	 *
	 * It only decides which hooks are added. Which widget a save belongs to
	 * never comes from here, and a request that is not recognised gets no
	 * saving hook at all. AyudaWP_Block_Editor::maybe_add_block_attributes()
	 * uses it in the same way, to know the block renderer route (1.6.1).
	 *
	 * @since 1.6.0
	 * @since 1.6.1 Public, for the block editor class.
	 * @return string The route, such as /wp/v2/widgets/text-3, or '' when there is none.
	 */
	public static function requested_rest_route() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}

		// wp_strip_all_tags() and not sanitize_text_field(), which deletes the
		// percent-encoded octets this function has to decode.
		$path  = wp_strip_all_tags( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$query = '';
		$mark  = strpos( $path, '?' );
		if ( false !== $mark ) {
			$query = substr( $path, $mark + 1 );
			$path  = substr( $path, 0, $mark );
		}

		$args = array();
		if ( '' !== $query ) {
			wp_parse_str( $query, $args );
		}

		if ( isset( $args['rest_route'] ) && is_string( $args['rest_route'] ) ) {
			$route = $args['rest_route'];
		} else {
			$prefix = '/' . trim( rest_get_url_prefix(), '/' ) . '/';
			$path   = rawurldecode( $path );
			$at     = stripos( $path, $prefix );
			if ( '/' === $prefix || false === $at ) {
				return '';
			}
			$route = substr( $path, $at + strlen( $prefix ) );
		}

		return strtolower( '/' . ltrim( $route, '/' ) );
	}

	/**
	 * Put a widget's stored rules in the instance the widgets REST route returns.
	 *
	 * The legacy widget block edits a saved widget through the encode route,
	 * where the widget's real id does not exist (see $widget_id_untrusted), so
	 * the rules have to reach it inside the instance it already carries. This is
	 * the one moment the block gets that instance knowing the real id: the
	 * response of GET /wp/v2/widgets (when the editor loads) and of each PUT or
	 * POST (after a save). widget_update() stores them back on the next save.
	 *
	 * Core checks the instance's hash when it comes back
	 * (class-wp-rest-widgets-controller.php:582 and
	 * class-wp-rest-widget-types-controller.php:490 in WordPress 7.1.4), so the
	 * instance is encoded and signed again exactly as core does at :723-725.
	 * It is read again from the widget's settings rather than decoded from the
	 * response, and only when core's hash matches it: what gets signed is
	 * core's instance plus the rules, and nothing else.
	 *
	 * Left untouched:
	 *
	 * - for somebody who cannot edit widgets. Core lets anybody read a widget
	 *   whose sidebar is registered with `show_in_rest`
	 *   (class-wp-rest-widgets-controller.php:178-186 and :199-203), and the
	 *   rules are not added to that, as with the panel itself.
	 * - when the widget has no rules: the panel then starts empty, which is the
	 *   truth, and saving without touching it leaves the stored rules alone.
	 * - when the instance is not an array (core sometimes keeps an object):
	 *   adding a key to it would change what the widget saves. The panel then
	 *   starts empty in the legacy widget block, and saving without touching it
	 *   leaves the stored rules alone.
	 *
	 * @since 1.6.0
	 * @param WP_REST_Response|WP_Error $response The response, as core prepared it.
	 * @param array                     $widget   The registered widget data.
	 * @param WP_REST_Request           $request  The request.
	 * @return WP_REST_Response|WP_Error The same response, with the rules in its instance when they apply.
	 */
	public static function rest_prepare_widget( $response, $widget, $request ) {
		global $wp_widget_factory;

		if ( ! $response instanceof WP_REST_Response || ! current_user_can( 'edit_theme_options' ) || ! class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			return $response;
		}

		$data = $response->get_data();

		if ( ! is_array( $data ) || empty( $data['id'] ) || ! is_string( $data['id'] ) || ! isset( $data['instance']['encoded'] ) || ! is_string( $data['instance']['encoded'] ) ) {
			return $response;
		}

		$conditions = AyudaWP_WVC_Data_Manager::get_conditions( $data['id'] );
		if ( ! is_array( $conditions ) ) {
			return $response;
		}

		$parsed_id = wp_parse_widget_id( $data['id'] );
		if ( ! isset( $parsed_id['number'] ) || ! is_object( $wp_widget_factory ) ) {
			return $response;
		}

		$widget_object = $wp_widget_factory->get_widget_object( $parsed_id['id_base'] );
		if ( ! $widget_object instanceof WP_Widget ) {
			return $response;
		}

		$all_instances = $widget_object->get_settings();
		if ( ! isset( $all_instances[ $parsed_id['number'] ] ) || ! is_array( $all_instances[ $parsed_id['number'] ] ) ) {
			return $response;
		}

		$instance = $all_instances[ $parsed_id['number'] ];

		// What core signed has to be this very instance (:723-725), so the
		// hashes are compared and nothing is decoded.
		if ( ! isset( $data['instance']['hash'] ) || ! is_string( $data['instance']['hash'] ) || ! hash_equals( $data['instance']['hash'], wp_hash( serialize( $instance ) ) ) ) {
			return $response;
		}

		$instance[ self::PENDING_KEY ] = $conditions;

		// Encoded and signed exactly as core does it for this field.
		$payload                     = serialize( $instance );
		$data['instance']['encoded'] = base64_encode( $payload );
		$data['instance']['hash']    = wp_hash( $payload );

		// Only widgets with `show_instance_in_rest` get the instance in the clear,
		// and the block then sends that one back instead: both halves say the same.
		if ( array_key_exists( 'raw', $data['instance'] ) ) {
			$data['instance']['raw'] = $instance;
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Give the rules the classic form paints a shape it can paint (1.6.1).
	 *
	 * Two of the three places the form reads from are inside the widget
	 * instance, and nothing rebuilds them before it reads: the key the
	 * Customizer and the legacy widget block carry (PENDING_KEY), and the
	 * `conditions` of Jetpack's format. Written by hand or by another plugin,
	 * they can hold anything. Up to 1.6.0 a rule that was not an array or a
	 * missing key gave PHP warnings, and an empty string as the list of rules,
	 * or an array as a schedule date, a fatal error.
	 *
	 * What the evaluator ignores is left out (normalize_rule(): a type that is
	 * not text, a value that is not a scalar), so saving the form does not turn
	 * an ignored rule into one that hides the widget. Nothing the user may be
	 * finishing is dropped, though: a row with no type and a URL rule with no
	 * pattern stay, unlike in clean_pending_conditions(). Values are not cleaned
	 * here: every one is escaped where the form prints it.
	 *
	 * @since 1.6.1
	 * @param mixed $conditions Rules as read.
	 * @return array Rules with `action`, `match_all`, at least one row in `rules`, `groups` and `schedule`.
	 */
	private static function form_conditions( $conditions ) {
		$conditions = is_array( $conditions ) ? $conditions : array();

		$form           = self::form_group( $conditions );
		$form['groups'] = array_map( array( __CLASS__, 'form_group' ), self::extra_groups( $conditions ) );

		$schedule         = ( isset( $conditions['schedule'] ) && is_array( $conditions['schedule'] ) ) ? $conditions['schedule'] : array();
		$form['schedule'] = array(
			'enabled'     => ! empty( $schedule['enabled'] ),
			'action'      => ( isset( $schedule['action'] ) && in_array( $schedule['action'], array( 'show', 'hide' ), true ) ) ? $schedule['action'] : '',
			'from'        => ( isset( $schedule['from'] ) && is_string( $schedule['from'] ) ) ? $schedule['from'] : '',
			'to'          => ( isset( $schedule['to'] ) && is_string( $schedule['to'] ) ) ? $schedule['to'] : '',
			'no_end_date' => ! empty( $schedule['no_end_date'] ),
		);

		$hidden_devices = self::hidden_devices( $conditions );
		if ( array() !== $hidden_devices ) {
			$form['hide_devices'] = $hidden_devices;
		}

		return $form;
	}

	/**
	 * One group of rules in a shape the classic form can print.
	 *
	 * @since 1.7.0 Taken out of form_conditions(), where the reasons are.
	 * @param array $group Group as read.
	 * @return array Group with `action`, `match_all` and at least one row in `rules`.
	 */
	private static function form_group( $group ) {
		$form = array(
			'action'    => self::read_action( $group ),
			'match_all' => self::read_match_all( $group ),
			'rules'     => array(),
		);

		if ( isset( $group['rules'] ) && is_array( $group['rules'] ) ) {
			foreach ( $group['rules'] as $rule ) {
				if ( ! is_array( $rule ) || ( isset( $rule['major'] ) && ! is_string( $rule['major'] ) ) || ( isset( $rule['minor'] ) && ! is_scalar( $rule['minor'] ) ) ) {
					continue;
				}

				$form['rules'][] = array(
					'major'        => isset( $rule['major'] ) ? $rule['major'] : '',
					'minor'        => isset( $rule['minor'] ) ? (string) $rule['minor'] : '',
					'has_children' => ! empty( $rule['has_children'] ),
				);
			}
		}

		// The form always has a row to start from.
		if ( array() === $form['rules'] ) {
			$form['rules'][] = array(
				'major'        => '',
				'minor'        => '',
				'has_children' => false,
			);
		}

		return $form;
	}

	/**
	 * Rebuild the rules an instance carried from the Customizer before storing them.
	 *
	 * They normally come from widget_update(), already clean. But the Customizer
	 * also accepts a whole instance as sent by the browser (`raw_instance`, in
	 * WP_Customize_Widgets::sanitize_widget_instance()), and that one never went
	 * through the form. So nothing is copied: every key is built again, and what
	 * is not a usable rule is left out, unfinished URL rules included.
	 *
	 * @since 1.5.0
	 * @param array $conditions Rules as found in the instance.
	 * @return array Clean rules, in the shape widget_update() stores.
	 */
	private static function clean_pending_conditions( $conditions ) {
		$clean  = self::clean_group( $conditions );
		$groups = array();
		foreach ( self::extra_groups( $conditions ) as $group ) {
			$group = self::clean_group( $group );
			if ( array() !== $group['rules'] ) {
				$groups[] = $group;
			}
		}
		if ( array() !== $groups ) {
			$clean['groups'] = $groups;
		}
		$clean = self::promote_first_group( $clean );

		// Same shape process_schedule_data() gives when nothing is scheduled.
		$clean['schedule'] = array(
			'enabled'     => false,
			'action'      => '',
			'from'        => '',
			'to'          => '',
			'no_end_date' => false,
		);

		if ( isset( $conditions['schedule'] ) && is_array( $conditions['schedule'] ) ) {
			$schedule = $conditions['schedule'];
			$action   = ( isset( $schedule['action'] ) && is_string( $schedule['action'] ) ) ? $schedule['action'] : '';

			if ( in_array( $action, array( 'show', 'hide' ), true ) ) {
				$clean['schedule'] = array(
					'enabled'     => true,
					'action'      => $action,
					'from'        => ( isset( $schedule['from'] ) && is_string( $schedule['from'] ) ) ? sanitize_text_field( $schedule['from'] ) : '',
					'to'          => ( isset( $schedule['to'] ) && is_string( $schedule['to'] ) ) ? sanitize_text_field( $schedule['to'] ) : '',
					'no_end_date' => ! empty( $schedule['no_end_date'] ),
				);
			}
		}

		// Devices to hide on, only the known ones (1.6.0).
		$hidden_devices = self::hidden_devices( $conditions );
		if ( array() !== $hidden_devices ) {
			$clean['hide_devices'] = $hidden_devices;
		}

		return $clean;
	}

	/**
	 * Rebuild one group of rules, leaving out what is not a usable rule.
	 *
	 * @since 1.7.0 Taken out of clean_pending_conditions(), where the reasons are.
	 * @param array $group Group as found in the instance.
	 * @return array Group with `action`, `match_all` and `rules`.
	 */
	private static function clean_group( $group ) {
		$clean = array(
			'action'    => self::read_action( $group ),
			'match_all' => self::read_match_all( $group ),
			'rules'     => array(),
		);

		if ( ! isset( $group['rules'] ) || ! is_array( $group['rules'] ) ) {
			return $clean;
		}

		foreach ( $group['rules'] as $rule ) {
			$rule = self::normalize_rule( $rule );
			if ( null === $rule ) {
				continue;
			}

			$major = sanitize_key( $rule['major'] );
			$minor = ( 'url' === $major ) ? self::sanitize_url_pattern( $rule['minor'] ) : sanitize_text_field( $rule['minor'] );

			if ( '' === $major || ( 'url' === $major && '' === $minor ) ) {
				continue;
			}

			$clean['rules'][] = array(
				'major'        => $major,
				'minor'        => $minor,
				'has_children' => ! empty( $rule['has_children'] ),
			);
		}

		return $clean;
	}

	/**
	 * Store the rules edited in the Customizer once its changes are published.
	 *
	 * By then every widget instance has been written to the database with its
	 * rules inside. They are moved to the plugin's own option, which is the one
	 * source of truth, and taken out of the instance.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public static function absorb_pending_conditions() {
		global $wp_widget_factory;

		if ( empty( $wp_widget_factory->widgets ) || ! class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			return;
		}

		$seen = array();

		foreach ( $wp_widget_factory->widgets as $widget ) {
			if ( empty( $widget->id_base ) || empty( $widget->option_name ) || isset( $seen[ $widget->option_name ] ) ) {
				continue;
			}
			$seen[ $widget->option_name ] = true;

			$instances = get_option( $widget->option_name );
			if ( ! is_array( $instances ) ) {
				continue;
			}

			$changed = false;

			foreach ( $instances as $number => $instance ) {
				$conditions = is_numeric( $number ) ? self::get_pending_conditions( $instance ) : null;
				if ( null === $conditions ) {
					continue;
				}

				$widget_id = $widget->id_base . '-' . $number;

				// Rebuilt key by key: what was left unfinished in the Customizer,
				// or did not come from the form at all, is not stored.
				$conditions = self::clean_pending_conditions( $conditions );

				if ( self::has_conditions( $conditions ) ) {
					AyudaWP_WVC_Data_Manager::save_conditions( $widget_id, $conditions );
					do_action( 'ayudawp_wvc_conditions_save', $widget_id, $conditions );
				} elseif ( null !== AyudaWP_WVC_Data_Manager::get_conditions( $widget_id ) ) {
					AyudaWP_WVC_Data_Manager::delete_conditions( $widget_id );
					do_action( 'ayudawp_wvc_conditions_delete', $widget_id );
				}

				unset( $instances[ $number ][ self::PENDING_KEY ] );
				$changed = true;
			}

			if ( $changed ) {
				update_option( $widget->option_name, $instances );
			}
		}
	}

	/**
	 * Filter widgets in sidebars.
	 *
	 * @since 1.0.0
	 * @param array $widget_areas Widget areas and their widgets.
	 * @return array Modified widget areas.
	 */
	public static function sidebars_widgets( $widget_areas ) {
		if ( ! is_array( $widget_areas ) ) {
			return $widget_areas;
		}

		// Rules describe a front-end page, and there is no page to compare with
		// until the main query is ready (the `wp` action). REST requests, WP-CLI
		// and cron never get there. Filtering this list for them hid widgets from
		// whoever was reading it, and core writes back what it reads: saving one
		// widget area from the block-based widgets screen dropped the widgets
		// whose rules were not met from every other area. See
		// WP_REST_Sidebars_Controller::update_item() and
		// wp_assign_widget_to_sidebar(). Whether a widget is printed is still
		// decided by filter_widget(), which runs everywhere.
		if ( ! did_action( 'wp' ) ) {
			return $widget_areas;
		}

		foreach ( $widget_areas as $widget_area => $widgets ) {
			if ( empty( $widgets ) || ! is_array( $widgets ) ) {
				continue;
			}

			if ( 'wp_inactive_widgets' === $widget_area ) {
				continue;
			}

			foreach ( $widgets as $position => $widget_id ) {
				if ( ! preg_match( '/^(.+?)-(\d+)$/', $widget_id, $matches ) ) {
					continue;
				}

				$id_base       = $matches[1];
				$widget_number = (int) $matches[2];
				$conditions    = null;

				// In the Customizer preview, rules not published yet win.
				if ( is_customize_preview() ) {
					$settings = get_option( 'widget_' . $id_base );
					if ( is_array( $settings ) && isset( $settings[ $widget_number ] ) ) {
						$conditions = self::get_pending_conditions( $settings[ $widget_number ] );
					}
				}

				// Then our data manager.
				if ( null === $conditions && class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
					$conditions = AyudaWP_WVC_Data_Manager::get_conditions( $widget_id );
				}

				// Fall back to legacy widget instance if no conditions in our storage.
				if ( null === $conditions ) {
					$settings = get_option( 'widget_' . $id_base );

					if ( isset( $settings[ $widget_number ]['conditions'] ) ) {
						$conditions = $settings[ $widget_number ]['conditions'];
					}
				}

				// Check conditions.
				if ( self::has_conditions( $conditions ) ) {
					if ( ! self::filter_widget_check_conditions( $conditions ) ) {
						unset( $widget_areas[ $widget_area ][ $position ] );
					}
				}
			}
		}

		return $widget_areas;
	}

	/**
	 * Determine if a widget should be displayed.
	 *
	 * This is called by widget_display_callback filter.
	 * We check our storage first, then fall back to instance conditions.
	 * Also handles block widgets by parsing block content for conditions.
	 *
	 * @since 1.0.0
	 * @param array       $instance  Widget instance settings.
	 * @param WP_Widget   $widget    Widget object (optional, passed by filter).
	 * @param array       $args      Widget area args (optional).
	 * @return array|false Widget instance or false to hide.
	 */
	public static function filter_widget( $instance, $widget = null, $args = array() ) {
		$conditions = self::resolve_conditions(
			( $widget && isset( $widget->id ) ) ? (string) $widget->id : '',
			( $widget && isset( $widget->id_base ) ) ? (string) $widget->id_base : '',
			$instance
		);

		// No conditions, show the widget.
		if ( ! self::has_conditions( $conditions ) ) {
			return $instance;
		}

		if ( self::filter_widget_check_conditions( $conditions ) ) {
			return $instance;
		}

		return false;
	}

	/**
	 * Find the conditions that apply to a widget on the front end.
	 *
	 * One order for everything that asks, so that whether a widget is printed
	 * and the device classes on its wrapper never read different rules:
	 *
	 * 1. a block widget: the conditions of its first block;
	 * 2. rules carried in the instance (the Customizer preview);
	 * 3. the plugin's own option, by widget id;
	 * 4. `conditions` inside the instance (Jetpack's format).
	 *
	 * @since 1.6.0 Taken out of filter_widget(), with the same order it had.
	 * @param string $widget_id Widget id, e.g. 'text-3'. Empty when unknown.
	 * @param string $id_base   Widget type, e.g. 'text' or 'block'.
	 * @param mixed  $instance  The widget's instance.
	 * @return mixed The conditions found, or null.
	 */
	private static function resolve_conditions( $widget_id, $id_base, $instance ) {
		$conditions = null;

		// Handle block widgets (WP_Widget_Block).
		if ( 'block' === $id_base && is_array( $instance ) && isset( $instance['content'] ) && is_string( $instance['content'] ) ) {
			// Parse the block content to extract conditions.
			$blocks = parse_blocks( $instance['content'] );
			if ( ! empty( $blocks[0]['attrs']['conditions'] ) ) {
				$conditions = $blocks[0]['attrs']['conditions'];
			}
		}

		// Rules changed in the Customizer and not published yet travel inside the
		// instance, and win over the stored ones: that is the preview.
		if ( null === $conditions ) {
			$conditions = self::get_pending_conditions( $instance );
		}

		// Then our own storage (for classic widgets).
		if ( null === $conditions && '' !== $widget_id && class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			$conditions = AyudaWP_WVC_Data_Manager::get_conditions( $widget_id );
		}

		// Fall back to instance conditions (legacy format).
		if ( null === $conditions && is_array( $instance ) && isset( $instance['conditions'] ) ) {
			$conditions = $instance['conditions'];
		}

		return $conditions;
	}

	/**
	 * Whether a set of conditions says anything at all.
	 *
	 * Rules, in the first group or in an extra one, a schedule, or devices to
	 * hide on. Since 1.6.0 a widget can have only the last, so every place that decides whether to store, import or
	 * evaluate a set of conditions asks this, and not only for rules and
	 * schedule.
	 *
	 * @since 1.6.0
	 * @param mixed $conditions Conditions, from anywhere (block markup included).
	 * @return bool
	 */
	public static function has_conditions( $conditions ) {
		if ( ! is_array( $conditions ) ) {
			return false;
		}

		if ( ! empty( $conditions['rules'] )
			|| ! empty( $conditions['schedule']['action'] )
			|| array() !== self::hidden_devices( $conditions ) ) {
			return true;
		}

		// Extra groups of rules, which may be all there is (1.7.0).
		foreach ( self::extra_groups( $conditions ) as $group ) {
			if ( array() !== $group['rules'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Clean a list of devices to hide on.
	 *
	 * Only the known names, each once, in the order of DEVICES. Anything else
	 * is dropped: the list may come from a form, an imported file or block
	 * markup that nothing validated.
	 *
	 * @since 1.6.0
	 * @param mixed $value Raw list.
	 * @return string[] Clean list, possibly empty.
	 */
	public static function sanitize_hidden_devices( $value ) {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();
		foreach ( self::DEVICES as $device ) {
			if ( in_array( $device, $value, true ) ) {
				$clean[] = $device;
			}
		}

		return $clean;
	}

	/**
	 * The devices a set of conditions hides the widget on.
	 *
	 * @since 1.6.0
	 * @param mixed $conditions Conditions, from anywhere.
	 * @return string[] Clean list, possibly empty.
	 */
	public static function hidden_devices( $conditions ) {
		if ( ! is_array( $conditions ) || ! isset( $conditions['hide_devices'] ) ) {
			return array();
		}

		return self::sanitize_hidden_devices( $conditions['hide_devices'] );
	}

	/**
	 * Screen widths that separate the three devices, as CSS lengths.
	 *
	 * The same ones WordPress uses to hide blocks by device (block visibility,
	 * WordPress 7.0 and later) and to draw its tablet and mobile previews:
	 * mobile up to 480px, tablet up to 782px, desktop above that. Since
	 * WordPress 7.1 a theme can change them in its theme.json
	 * (`settings.viewport`), and then these follow the theme. With any other
	 * widths the tablet preview of the Customizer (720px) and of the editor
	 * (780px) fell on the wrong device.
	 *
	 * Unlike WordPress, a theme that sets only one of the two keeps the
	 * default for the other, so the three checkboxes always mean something.
	 *
	 * @since 1.6.0
	 * @return string[] Array with the keys `mobile` and `tablet`: the last width
	 *                  of each, in px, em or rem.
	 */
	public static function device_breakpoints() {
		$defaults = array(
			'mobile' => '480px',
			'tablet' => '782px',
		);

		$breakpoints = $defaults;
		if ( function_exists( 'wp_get_global_settings' ) && method_exists( 'WP_Theme_JSON', 'get_viewport_media_queries' ) ) {
			$breakpoints = self::clean_breakpoints( wp_get_global_settings( array( 'viewport' ) ), $defaults );
		}

		/**
		 * Filter the screen widths that separate mobile, tablet and desktop.
		 *
		 * Each value is the last width of that device, as a CSS length in px,
		 * em or rem (`'600px'`; a bare number counts as pixels). A value that
		 * is not one of those keeps the one it replaces, and a tablet width
		 * not above the mobile one brings back both.
		 *
		 * @since 1.6.0
		 * @param string[] $breakpoints Array with the keys `mobile` and `tablet`:
		 *                              WordPress's (480px and 782px) or the
		 *                              theme's.
		 */
		$filtered = apply_filters( 'ayudawp_wvc_device_breakpoints', $breakpoints );

		return self::clean_breakpoints( $filtered, $breakpoints );
	}

	/**
	 * Keep the valid breakpoints of a list, the fallback's for the rest.
	 *
	 * @since 1.6.0
	 * @param mixed    $value    Candidate list, with the keys `mobile` and `tablet`.
	 * @param string[] $fallback Valid list to fall back on.
	 * @return string[]
	 */
	private static function clean_breakpoints( $value, $fallback ) {
		if ( ! is_array( $value ) ) {
			return $fallback;
		}

		$clean = $fallback;
		foreach ( array( 'mobile', 'tablet' ) as $device ) {
			if ( ! isset( $value[ $device ] ) ) {
				continue;
			}

			$length = $value[ $device ];
			if ( is_int( $length ) || is_float( $length ) ) {
				$length = $length . 'px';
			}

			if ( is_string( $length ) && null !== self::breakpoint_in_pixels( $length ) ) {
				$clean[ $device ] = trim( $length );
			}
		}

		if ( self::breakpoint_in_pixels( $clean['tablet'] ) <= self::breakpoint_in_pixels( $clean['mobile'] ) ) {
			return $fallback;
		}

		return $clean;
	}

	/**
	 * A breakpoint in pixels, only to compare two of them.
	 *
	 * Accepts what WordPress accepts in `settings.viewport`: a positive number
	 * in px, em or rem, and nothing else, because the value goes into the CSS
	 * as it is. em and rem count as 16px, as WordPress does.
	 *
	 * @since 1.6.0
	 * @param string $length CSS length.
	 * @return float|null Pixels, or null when it is not a length that is accepted.
	 */
	private static function breakpoint_in_pixels( $length ) {
		if ( ! is_string( $length ) || 1 !== preg_match( '/^(\d+|\d*\.\d+)(px|em|rem)$/', trim( $length ), $m ) ) {
			return null;
		}

		$pixels = 'px' === $m[2] ? (float) $m[1] : (float) $m[1] * 16;

		return $pixels > 0 ? $pixels : null;
	}

	/**
	 * The CSS that hides widgets by screen width.
	 *
	 * The same media queries WordPress writes for its own block visibility,
	 * so a widget and a block hidden on the same device hide at the same
	 * widths. The widths come from breakpoint_in_pixels(), which only lets
	 * through a number and a unit, so nothing in here needs escaping.
	 *
	 * @since 1.6.0
	 * @return string
	 */
	public static function device_css() {
		$b = self::device_breakpoints();

		return sprintf(
			'@media (width <= %1$s){.ayudawp-wvc-hide-mobile{display:none!important}}'
			. '@media (%1$s < width <= %2$s){.ayudawp-wvc-hide-tablet{display:none!important}}'
			. '@media (width > %2$s){.ayudawp-wvc-hide-desktop{display:none!important}}',
			$b['mobile'],
			$b['tablet']
		);
	}

	/**
	 * The classes that hide a widget on the given devices.
	 *
	 * @since 1.6.0
	 * @param string[] $devices Clean list of devices.
	 * @return string[]
	 */
	public static function device_classes( $devices ) {
		$classes = array();
		foreach ( self::sanitize_hidden_devices( $devices ) as $device ) {
			$classes[] = 'ayudawp-wvc-hide-' . $device;
		}
		return $classes;
	}

	/**
	 * Add classes to the first tag of a piece of HTML.
	 *
	 * @since 1.6.0
	 * @param string   $html    HTML, possibly an unclosed opening tag such as a
	 *                          sidebar's `before_widget`.
	 * @param string[] $classes Classes to add.
	 * @return string|null The HTML with the classes, or null when it has no tag.
	 */
	public static function add_classes_to_first_tag( $html, $classes ) {
		if ( ! is_string( $html ) || '' === $html || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return null;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag() ) {
			return null;
		}

		foreach ( $classes as $class ) {
			$processor->add_class( $class );
		}

		return $processor->get_updated_html();
	}

	/**
	 * Put the device classes on a widget's wrapper.
	 *
	 * Runs on `dynamic_sidebar_params`, before the widget is printed, so it
	 * reaches the wrapper the theme draws around every widget, block widgets
	 * included: hiding only what is inside would leave the wrapper, with its
	 * margins and borders, on the screen. A theme with no wrapper at all gets a
	 * `<div>` around the widget instead.
	 *
	 * Whether the widget is printed at all is still decided by filter_widget(),
	 * which hides it outright when it is hidden on every device.
	 *
	 * @since 1.6.0
	 * @param array $params The parameters dynamic_sidebar() passes to the widget.
	 * @return array
	 */
	public static function add_device_classes( $params ) {
		global $wp_registered_widgets;

		if ( ! is_array( $params ) || ! isset( $params[0] ) || ! is_array( $params[0] ) || empty( $params[0]['widget_id'] ) || ! is_string( $params[0]['widget_id'] ) ) {
			return $params;
		}

		$widget_id = $params[0]['widget_id'];
		$object    = null;
		$instance  = null;

		if ( isset( $wp_registered_widgets[ $widget_id ]['callback'] ) && is_array( $wp_registered_widgets[ $widget_id ]['callback'] ) && isset( $wp_registered_widgets[ $widget_id ]['callback'][0] ) && $wp_registered_widgets[ $widget_id ]['callback'][0] instanceof WP_Widget ) {
			$object = $wp_registered_widgets[ $widget_id ]['callback'][0];
			$number = isset( $wp_registered_widgets[ $widget_id ]['params'][0]['number'] ) ? $wp_registered_widgets[ $widget_id ]['params'][0]['number'] : null;

			if ( null !== $number ) {
				$all_instances = $object->get_settings();
				$instance      = isset( $all_instances[ $number ] ) ? $all_instances[ $number ] : null;
			}
		}

		$classes = self::device_classes( self::hidden_devices( self::resolve_conditions( $widget_id, $object ? (string) $object->id_base : '', $instance ) ) );
		if ( empty( $classes ) ) {
			return $params;
		}

		$before  = isset( $params[0]['before_widget'] ) ? $params[0]['before_widget'] : '';
		$updated = self::add_classes_to_first_tag( $before, $classes );

		if ( null === $updated ) {
			$params[0]['before_widget'] = '<div class="' . esc_attr( implode( ' ', $classes ) ) . '">' . $before;
			$params[0]['after_widget']  = ( isset( $params[0]['after_widget'] ) ? $params[0]['after_widget'] : '' ) . '</div>';
		} else {
			$params[0]['before_widget'] = $updated;
		}

		self::enqueue_device_css();

		return $params;
	}

	/**
	 * Load the device CSS in the page's head when some widget needs it.
	 *
	 * Checked against what is stored, before anything is rendered, so the CSS
	 * arrives before the widgets and a hidden one is never seen for an instant.
	 * Anything this misses (a Customizer preview, a block whose markup was
	 * written by hand) still gets it from add_device_classes(), late, in the
	 * footer.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public static function maybe_enqueue_device_css() {
		// In the Customizer preview a changed widget is drawn again on its own,
		// through AJAX, with no new <head>. If the page came without this CSS,
		// the first device ticked there hid nothing until the changes were
		// published, so the preview always carries it.
		$needed = is_customize_preview();

		if ( ! $needed && class_exists( 'AyudaWP_WVC_Data_Manager' ) ) {
			foreach ( AyudaWP_WVC_Data_Manager::get_all_conditions() as $conditions ) {
				if ( array() !== self::hidden_devices( $conditions ) ) {
					$needed = true;
					break;
				}
			}
		}

		// Block widgets keep their rules in the block markup. The attribute is
		// written as JSON there, so a non-empty list always looks like this.
		if ( ! $needed ) {
			$blocks = get_option( 'widget_block' );
			if ( is_array( $blocks ) ) {
				foreach ( $blocks as $block ) {
					if ( is_array( $block ) && isset( $block['content'] ) && is_string( $block['content'] ) && false !== strpos( $block['content'], '"hide_devices":["' ) ) {
						$needed = true;
						break;
					}
				}
			}
		}

		if ( $needed ) {
			self::enqueue_device_css();
		}
	}

	/**
	 * Enqueue the device CSS, once.
	 *
	 * Inline, with no file behind it: it is a few hundred bytes and a request
	 * of its own would cost more than it weighs.
	 *
	 * @since 1.6.0
	 * @return void
	 */
	public static function enqueue_device_css() {
		if ( wp_style_is( self::DEVICES_STYLE, 'enqueued' ) ) {
			return;
		}

		if ( ! wp_style_is( self::DEVICES_STYLE, 'registered' ) ) {
			wp_register_style( self::DEVICES_STYLE, false, array(), AYUDAWP_WVC_VERSION );
			wp_add_inline_style( self::DEVICES_STYLE, self::device_css() );
		}

		wp_enqueue_style( self::DEVICES_STYLE );
	}

	/**
	 * Check if widget conditions are met.
	 *
	 * @since 1.0.0
	 * @param array $conditions Widget visibility conditions.
	 * @return bool True if widget should be shown.
	 */
	public static function filter_widget_check_conditions( $conditions ) {
		// Hidden on every device: there is nothing left for the browser to
		// decide, so it is not sent at all. Any other device setting is applied
		// with CSS (add_device_classes()) and does not change the answer here.
		if ( count( self::hidden_devices( $conditions ) ) === count( self::DEVICES ) ) {
			return false;
		}

		// First check schedule - if schedule says hide, hide regardless of other rules.
		$schedule_result = self::evaluate_schedule( $conditions );
		if ( false === $schedule_result ) {
			return false;
		}

		// The widget's own rules, and then every extra group (1.7.0): the first
		// one that does not allow it settles the matter.
		if ( ! self::group_allows( $conditions ) ) {
			return false;
		}

		foreach ( self::extra_groups( $conditions ) as $group ) {
			if ( ! self::group_allows( $group ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a group of rules lets the widget be shown.
	 *
	 * A group with nothing to evaluate does not object.
	 *
	 * @since 1.7.0 Taken out of filter_widget_check_conditions().
	 * @param mixed $group Group of rules, or a whole set of conditions for its first group.
	 * @return bool True if the group allows the widget.
	 */
	private static function group_allows( $group ) {
		if ( ! is_array( $group ) || empty( $group['rules'] ) || ! is_array( $group['rules'] ) ) {
			return true;
		}

		// Rules can come from block markup, which nothing validated on the way
		// in. Whatever is not a usable rule is left out, as if it was not there.
		$rules = array();
		foreach ( $group['rules'] as $rule ) {
			$rule = self::normalize_rule( $rule );
			if ( null !== $rule ) {
				$rules[] = $rule;
			}
		}

		if ( empty( $rules ) ) {
			return true;
		}

		// Cache for visibility rules only (not schedule - schedule is time-based and shouldn't be cached).
		static $condition_result_cache = array();

		$match_all        = '1' === self::read_match_all( $group );
		$condition_result = false;

		foreach ( $rules as $rule ) {
			// The key is built from the three fields the evaluation reads, not from
			// the encoded rule: wp_json_encode() returns false for anything it
			// cannot encode, and two such rules would then share one key. Each
			// value goes behind its length so no pair of them can run together
			// into the same string. normalize_rule() guarantees both are strings.
			$condition_key = strlen( $rule['major'] ) . ':' . $rule['major']
				. '|' . strlen( $rule['minor'] ) . ':' . $rule['minor']
				. '|' . ( empty( $rule['has_children'] ) ? '0' : '1' );

			if ( isset( $condition_result_cache[ $condition_key ] ) ) {
				$condition_result = $condition_result_cache[ $condition_key ];
			} else {
				$condition_result = self::evaluate_rule( $rule );

				if ( $condition_result || self::$passed_template_redirect ) {
					$condition_result_cache[ $condition_key ] = $condition_result;
				}
			}

			// One miss settles "all of them", and one match settles "any of them".
			if ( $match_all !== (bool) $condition_result ) {
				break;
			}
		}

		return ( 'hide' === self::read_action( $group ) ) ? ! $condition_result : (bool) $condition_result;
	}

	/**
	 * Check the shape of a stored rule before it is evaluated.
	 *
	 * @since 1.5.0
	 * @param mixed $rule Rule as stored.
	 * @return array|null The rule with a string value, or null when it cannot be used.
	 */
	private static function normalize_rule( $rule ) {
		if ( ! is_array( $rule ) || ! isset( $rule['major'] ) || ! is_string( $rule['major'] ) ) {
			return null;
		}

		$minor = isset( $rule['minor'] ) ? $rule['minor'] : '';
		if ( ! is_scalar( $minor ) ) {
			return null;
		}

		$rule['minor'] = (string) $minor;

		// A row where no type was chosen is unfinished. The classic form never
		// stored one, but the block editor keeps it in the block as soon as
		// "Add new rule" is clicked, and up to 1.6.1 it hid the block (1.7.0).
		if ( '' === trim( $rule['major'] ) ) {
			return null;
		}

		// A URL rule whose pattern is still empty is unfinished, not a rule that
		// never matches: left in, it would hide a widget set to "show if".
		if ( 'url' === $rule['major'] && '' === trim( $rule['minor'] ) ) {
			return null;
		}

		return $rule;
	}

	/**
	 * Whether a capability is one that core only answers about a given object.
	 *
	 * `current_user_can( 'edit_post' )` with no object makes map_meta_cap() warn
	 * through _doing_it_wrong() and return `do_not_allow`
	 * (wp-includes/capabilities.php, one branch per capability; measured on
	 * WordPress 7.1.3). The rule has no object to offer, so the answer was
	 * already false for every capability listed here and the only thing this
	 * changes is that the notice is gone.
	 *
	 * The list is explicit on purpose. It holds the capabilities of core that
	 * read `$args[0]` AND answer false without it: `remove_user` reads it too
	 * but answers true for an administrator, so it is not here.
	 *
	 * The Capability dropdown only ever offers capabilities declared by a role,
	 * which are primitive, so one of these can only arrive from block markup,
	 * from imported data or through the `ayudawp_wvc_capabilities` filter.
	 *
	 * @since 1.5.1
	 * @param string $capability Capability name.
	 * @return bool True if core needs an object to answer about it.
	 */
	private static function capability_needs_object( $capability ) {
		$needs_object = array(
			'add_comment_meta',
			'add_post_meta',
			'add_term_meta',
			'add_user_meta',
			'assign_term',
			'delete_comment_meta',
			'delete_page',
			'delete_post',
			'delete_post_meta',
			'delete_term',
			'delete_term_meta',
			'delete_user_meta',
			'edit_comment',
			'edit_comment_meta',
			'edit_page',
			'edit_post',
			'edit_post_meta',
			'edit_term',
			'edit_term_meta',
			'edit_user_meta',
			'publish_post',
			'read_page',
			'read_post',
		);

		return in_array( (string) $capability, $needs_object, true );
	}

	/**
	 * Evaluate schedule conditions.
	 * Always evaluates fresh (no caching) since time changes constantly.
	 *
	 * @since 1.1.0
	 * @param array $conditions Widget visibility conditions.
	 * @return bool True if widget should be shown based on schedule, false to hide.
	 */
	private static function evaluate_schedule( $conditions ) {
		// No schedule configured.
		if ( empty( $conditions['schedule'] ) || empty( $conditions['schedule']['action'] ) ) {
			return true;
		}

		$schedule = $conditions['schedule'];
		if ( ! is_array( $schedule ) ) {
			return true;
		}

		// The dates go straight into DateTime, which only takes strings.
		$action      = $schedule['action'];
		$from        = ( isset( $schedule['from'] ) && is_string( $schedule['from'] ) ) ? $schedule['from'] : '';
		$to          = ( isset( $schedule['to'] ) && is_string( $schedule['to'] ) ) ? $schedule['to'] : '';
		$no_end_date = ! empty( $schedule['no_end_date'] );

		// Need at least from date.
		if ( empty( $from ) ) {
			return true;
		}

		// Need to date unless no_end_date is set.
		if ( ! $no_end_date && empty( $to ) ) {
			return true;
		}

		// Get current time in WordPress timezone.
		$wp_timezone  = wp_timezone();
		$current_time = new DateTime( 'now', $wp_timezone );

		// Parse from date.
		try {
			$from_time = new DateTime( $from, $wp_timezone );
		} catch ( Exception $e ) {
			// Invalid date, don't restrict.
			return true;
		}

		// Determine if within period.
		if ( $no_end_date ) {
			// No end date: only check if current time is after from.
			$is_within_period = ( $current_time >= $from_time );
		} else {
			// With end date: check if current time is between from and to.
			try {
				$to_time = new DateTime( $to, $wp_timezone );
			} catch ( Exception $e ) {
				return true;
			}
			$is_within_period = ( $current_time >= $from_time && $current_time <= $to_time );
		}

		// Apply schedule action.
		if ( 'show' === $action ) {
			// Show only during period - if not within period, hide.
			return $is_within_period;
		} elseif ( 'hide' === $action ) {
			// Hide during period - if within period, hide.
			return ! $is_within_period;
		}

		return true;
	}

	/**
	 * Evaluate a single visibility rule.
	 *
	 * @since 1.0.0
	 * @param array $rule Visibility rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_rule( $rule ) {
		$result = false;

		switch ( $rule['major'] ) {
			case 'category':
				$result = self::evaluate_category_rule( $rule );
				break;

			case 'loggedin':
				$result = is_user_logged_in();
				if ( 'loggedin' !== $rule['minor'] ) {
					$result = ! $result;
				}
				break;

			case 'author':
				$result = self::evaluate_author_rule( $rule );
				break;

			case 'role':
				if ( is_user_logged_in() ) {
					$current_user = wp_get_current_user();
					$result       = in_array( $rule['minor'], $current_user->roles, true );
				}
				break;

			case 'capability':
				$result = ! empty( $rule['minor'] )
					&& ! self::capability_needs_object( $rule['minor'] )
					&& current_user_can( $rule['minor'] );
				break;

			case 'tag':
				$result = self::evaluate_tag_rule( $rule );
				break;

			case 'date':
				$result = self::evaluate_date_rule( $rule );
				break;

			case 'page':
				$result = self::evaluate_page_rule( $rule );
				break;

			case 'url':
				$result = self::evaluate_url_rule( $rule );
				break;

			case 'taxonomy':
				$result = self::evaluate_taxonomy_rule( $rule );
				break;

			case 'always':
				$result = true;
				break;
		}

		return $result;
	}

	/**
	 * Evaluate category rule.
	 *
	 * @since 1.0.0
	 * @param array $rule Rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_category_rule( $rule ) {
		if ( empty( $rule['minor'] ) ) {
			return is_category();
		}

		$term_id = self::maybe_get_split_term( $rule['minor'], 'category' );

		if ( is_category( $term_id ) ) {
			return true;
		}

		if ( is_singular() && has_category( $term_id ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Evaluate author rule.
	 *
	 * @since 1.0.0
	 * @param array $rule Rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_author_rule( $rule ) {
		if ( empty( $rule['minor'] ) ) {
			return is_author();
		}

		if ( is_author( $rule['minor'] ) ) {
			return true;
		}

		if ( is_singular() && (int) get_the_author_meta( 'ID' ) === (int) $rule['minor'] ) {
			return true;
		}

		return false;
	}

	/**
	 * Evaluate tag rule.
	 *
	 * @since 1.0.0
	 * @param array $rule Rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_tag_rule( $rule ) {
		if ( empty( $rule['minor'] ) ) {
			return is_tag();
		}

		$term_id = self::maybe_get_split_term( $rule['minor'], 'post_tag' );

		if ( is_tag( $term_id ) ) {
			return true;
		}

		if ( is_singular() && has_tag( $term_id ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Evaluate date rule.
	 *
	 * @since 1.0.0
	 * @param array $rule Rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_date_rule( $rule ) {
		if ( empty( $rule['minor'] ) ) {
			return is_date();
		}

		switch ( $rule['minor'] ) {
			case 'day':
				return is_day();
			case 'month':
				return is_month();
			case 'year':
				return is_year();
		}

		return false;
	}

	/**
	 * Evaluate page rule.
	 *
	 * @since 1.0.0
	 * @param array $rule Rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_page_rule( $rule ) {
		switch ( $rule['minor'] ) {
			case 'front':
				if ( is_front_page() ) {
					return true;
				}
				if ( ! empty( $rule['has_children'] ) && is_page() ) {
					return self::is_child_of( get_the_ID(), get_option( 'page_on_front' ) );
				}
				return false;

			case 'posts':
				return is_home();

			case 'archive':
				return is_archive();

			case '404':
				return is_404();

			case 'search':
				return is_search();

			case 'singular':
				return is_singular();

			case 'sticky':
				return is_singular() && is_sticky( get_queried_object_id() );

			case 'paged':
				return is_paged();

			default:
				if ( strpos( $rule['minor'], 'post_type-' ) === 0 ) {
					return is_singular( substr( $rule['minor'], 10 ) );
				}

				if ( strpos( $rule['minor'], 'post_type_archive-' ) === 0 ) {
					return is_post_type_archive( substr( $rule['minor'], 18 ) );
				}

				if ( is_numeric( $rule['minor'] ) ) {
					if ( is_page( $rule['minor'] ) ) {
						return true;
					}
					if ( ! empty( $rule['has_children'] ) && is_page() ) {
						return self::is_child_of( get_the_ID(), $rule['minor'] );
					}
				}

				return false;
		}
	}

	/**
	 * Maximum length of a stored URL pattern, in characters.
	 *
	 * @since 1.5.0
	 */
	const MAX_URL_PATTERN_LENGTH = 500;

	/**
	 * Evaluate URL rule.
	 *
	 * @since 1.5.0
	 * @param array $rule Rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_url_rule( $rule ) {
		// The address is read as the browser sent it: sanitize_text_field() would
		// delete its percent-encoded octets (accents, other alphabets).
		$request_uri = ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) )
			? wp_strip_all_tags( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';

		return self::url_rule_matches( $rule['minor'], $request_uri, self::get_home_path() );
	}

	/**
	 * Path of the site home URL, for sites installed in a subdirectory.
	 *
	 * @since 1.5.0
	 * @return string Path without slashes at the ends, empty for a site at the domain root.
	 */
	public static function get_home_path() {
		return trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
	}

	/**
	 * Clean a URL pattern before it is stored.
	 *
	 * The pattern is kept as typed. Decoding, lower-casing and slashes are dealt
	 * with when the rule is evaluated, by normalize_url_pattern().
	 *
	 * @since 1.5.0
	 * @param mixed $pattern Pattern as typed or imported.
	 * @return string Clean pattern, empty when there is nothing usable.
	 */
	public static function sanitize_url_pattern( $pattern ) {
		if ( ! is_string( $pattern ) ) {
			return '';
		}

		$pattern = wp_check_invalid_utf8( $pattern, true );
		$pattern = wp_strip_all_tags( $pattern, true );
		$pattern = trim( (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $pattern ) );

		if ( mb_strlen( $pattern ) > self::MAX_URL_PATTERN_LENGTH ) {
			$pattern = mb_substr( $pattern, 0, self::MAX_URL_PATTERN_LENGTH );
		}

		return $pattern;
	}

	/**
	 * Tell whether a URL pattern matches a request.
	 *
	 * Depends on nothing but its arguments, so it can be checked outside
	 * WordPress: see recursos/release-checks/permanentes/.
	 *
	 * @since 1.5.0
	 * @param mixed  $pattern     Pattern as stored.
	 * @param string $request_uri Request URI, as in $_SERVER['REQUEST_URI'].
	 * @param string $home_path   Path of the site home URL, see get_home_path().
	 * @return bool True if the pattern matches.
	 */
	public static function url_rule_matches( $pattern, $request_uri, $home_path = '' ) {
		$pattern = self::normalize_url_pattern( $pattern, $home_path );
		if ( null === $pattern ) {
			return false;
		}

		$subject = self::url_subject( $request_uri, $home_path );

		// A pattern with a `?` needs both halves to match. Nothing after the `?`
		// asks for no query string at all (`/?` is the home page with nothing
		// added); anything after it asks for a query string, and one that matches.
		if ( null !== $pattern['query'] ) {
			if ( ! self::url_glob( $pattern['path'], $subject['path'] ) ) {
				return false;
			}

			if ( '' === $pattern['query'] ) {
				return '' === $subject['query'];
			}

			return '' !== $subject['query'] && self::url_glob( $pattern['query'], $subject['query'] );
		}

		if ( self::url_glob( $pattern['path'], $subject['path'] ) ) {
			return true;
		}

		if ( '' === $subject['query'] ) {
			return false;
		}

		// Without a `?`, the pattern is also tried on the whole address, so that
		// *utm_source=news* finds its text wherever it is. The slashes are
		// collapsed here as they were in the pattern.
		$address = $subject['path'] . '?' . preg_replace( '~/{2,}~', '/', $subject['query'] );

		return self::url_glob( $pattern['whole'], $address );
	}

	/**
	 * Reduce a URL pattern to the form it is compared in.
	 *
	 * The path always starts and ends with a slash unless a wildcard sits at
	 * that end, which is what makes `shop`, `/shop` and `/shop/` the same rule
	 * and lets `shop/*` cover /shop/ and everything below it.
	 *
	 * @since 1.5.0
	 * @param mixed  $pattern   Pattern as stored.
	 * @param string $home_path Path of the site home URL, see get_home_path().
	 * @return array|null Array with `path`, `whole` (the same pattern without the closing slash, for the whole address) and `query` (null when the pattern has no `?`), or null for an empty pattern.
	 */
	public static function normalize_url_pattern( $pattern, $home_path = '' ) {
		if ( ! is_string( $pattern ) ) {
			return null;
		}

		$pattern = trim( $pattern );
		if ( '' === $pattern ) {
			return null;
		}

		// A full address pasted from the browser: keep what follows the host.
		$pattern = (string) preg_replace( '~^[a-z][a-z0-9+.\-]*://[^/?#]*~i', '', $pattern );

		// The fragment never reaches the server.
		$pattern = substr( $pattern, 0, strcspn( $pattern, '#' ) );

		$query = null;
		$cut   = strpos( $pattern, '?' );
		if ( false !== $cut ) {
			$query   = self::url_fold( (string) substr( $pattern, $cut + 1 ) );
			$pattern = (string) substr( $pattern, 0, $cut );
		}

		$path      = self::url_fold( $pattern );
		$home_path = trim( self::url_fold( (string) $home_path ), '/' );

		if ( '' === $path ) {
			// `?utm_source=*` on its own means any page carrying that query string.
			$path = ( null !== $query ) ? '*' : '/';
		} elseif ( '' !== $home_path ) {
			// Subdirectory installs: accept the path as the address bar shows it.
			$bare = ltrim( $path, '/' );
			if ( $bare === $home_path || 0 === strpos( $bare, $home_path . '/' ) ) {
				$path = '/' . ltrim( (string) substr( $bare, strlen( $home_path ) ), '/' );
			}
		}

		if ( '*' !== $path[0] && '/' !== $path[0] ) {
			$path = '/' . $path;
		}

		$path  = (string) preg_replace( '~/{2,}~', '/', $path );
		$path  = (string) preg_replace( '/\*{2,}/', '*', $path );
		$whole = $path;

		$last = substr( $path, -1 );
		if ( '*' !== $last && '/' !== $last ) {
			$path .= '/';
		}

		return array(
			'path'  => $path,
			'whole' => $whole,
			'query' => $query,
		);
	}

	/**
	 * Reduce a request URI to the form URL patterns are compared with.
	 *
	 * @since 1.5.0
	 * @param mixed  $request_uri Request URI, as in $_SERVER['REQUEST_URI'].
	 * @param string $home_path   Path of the site home URL, see get_home_path().
	 * @return array Array with `path` (always inside slashes) and `query` (empty when there is none).
	 */
	public static function url_subject( $request_uri, $home_path = '' ) {
		$request_uri = is_string( $request_uri ) ? $request_uri : '';

		// Some proxies forward the absolute URL.
		$request_uri = (string) preg_replace( '~^[a-z][a-z0-9+.\-]*://[^/?#]*~i', '', $request_uri );
		$request_uri = substr( $request_uri, 0, strcspn( $request_uri, '#' ) );

		$query = '';
		$cut   = strpos( $request_uri, '?' );
		if ( false !== $cut ) {
			$query       = self::url_fold( substr( $request_uri, $cut + 1 ) );
			$request_uri = substr( $request_uri, 0, $cut );
		}

		$path      = trim( self::url_fold( $request_uri ), '/' );
		$home_path = trim( self::url_fold( (string) $home_path ), '/' );

		if ( '' !== $home_path ) {
			if ( $path === $home_path ) {
				$path = '';
			} elseif ( 0 === strpos( $path, $home_path . '/' ) ) {
				$path = (string) substr( $path, strlen( $home_path ) + 1 );
			}
		}

		$path = trim( (string) preg_replace( '~/{2,}~', '/', $path ), '/' );

		return array(
			'path'  => ( '' === $path ) ? '/' : '/' . $path . '/',
			'query' => $query,
		);
	}

	/**
	 * Decode a piece of URL and fold its case so both sides compare alike.
	 *
	 * Case folding rather than lower-casing: since PHP 8.3 mb_strtolower()
	 * picks the final form of the Greek sigma by context, and the same word
	 * would come out differently in a pattern and in an address.
	 *
	 * @since 1.5.0
	 * @param string $value Piece of URL.
	 * @return string
	 */
	private static function url_fold( $value ) {
		$value = rawurldecode( $value );

		if ( function_exists( 'mb_convert_case' ) && defined( 'MB_CASE_FOLD' ) ) {
			return mb_convert_case( $value, MB_CASE_FOLD, 'UTF-8' );
		}

		return strtolower( $value );
	}

	/**
	 * Match a string against a pattern where `*` stands for any run of characters.
	 *
	 * Done by hand and not with a regular expression: the subject is whatever
	 * address a visitor requests, and this way a pattern with many wildcards
	 * costs a few string searches instead of backtracking.
	 *
	 * @since 1.5.0
	 * @param string $pattern Pattern, already normalized.
	 * @param string $subject String to test.
	 * @return bool
	 */
	private static function url_glob( $pattern, $subject ) {
		if ( false === strpos( $pattern, '*' ) ) {
			return $pattern === $subject;
		}

		$parts = explode( '*', $pattern );
		$first = array_shift( $parts );
		$last  = array_pop( $parts );

		// What comes before the first wildcard has to open the subject...
		$offset = strlen( $first );
		if ( 0 !== strncmp( $subject, $first, $offset ) ) {
			return false;
		}

		// ...what comes after the last one has to close it, without overlapping...
		$end = strlen( $subject ) - strlen( $last );
		if ( $end < $offset || ( '' !== $last && substr( $subject, $end ) !== $last ) ) {
			return false;
		}

		// ...and the pieces in between have to appear in order in what is left.
		foreach ( $parts as $part ) {
			if ( '' === $part ) {
				continue;
			}

			$found = strpos( $subject, $part, $offset );
			if ( false === $found || $found + strlen( $part ) > $end ) {
				return false;
			}

			$offset = $found + strlen( $part );
		}

		return true;
	}

	/**
	 * Evaluate taxonomy rule.
	 *
	 * @since 1.0.0
	 * @param array $rule Rule to evaluate.
	 * @return bool True if rule matches.
	 */
	private static function evaluate_taxonomy_rule( $rule ) {
		if ( empty( $rule['minor'] ) ) {
			if ( is_archive() && ( is_tag() || is_category() || is_tax() ) ) {
				return true;
			}
			if ( is_singular() ) {
				return ! empty( get_post_taxonomies() );
			}
			return false;
		}

		$term = explode( '_tax_', $rule['minor'] );

		if ( ! isset( $term[1] ) || empty( $term[1] ) ) {
			if ( is_tax( $term[0] ) ) {
				return true;
			}
			if ( is_singular() && in_array( $term[0], get_post_taxonomies(), true ) ) {
				return true;
			}
			return false;
		}

		$taxonomy_name = $term[0];
		$term_id       = self::maybe_get_split_term( $term[1], $taxonomy_name );

		if ( is_tax( $taxonomy_name, $term_id ) ) {
			return true;
		}

		if ( is_singular() && has_term( $term_id, $taxonomy_name ) ) {
			return true;
		}

		// Include child terms when "include children" is checked.
		if ( ! empty( $rule['has_children'] ) && taxonomy_exists( $taxonomy_name ) && is_taxonomy_hierarchical( $taxonomy_name ) ) {
			$child_term_ids = get_term_children( $term_id, $taxonomy_name );

			if ( ! is_wp_error( $child_term_ids ) && ! empty( $child_term_ids ) ) {
				// Check if we're on a taxonomy archive of a child term.
				if ( is_tax( $taxonomy_name ) ) {
					$queried = get_queried_object();
					if ( $queried && isset( $queried->term_id ) && in_array( (int) $queried->term_id, $child_term_ids, true ) ) {
						return true;
					}
				}

				// Check if a singular post has any child term.
				if ( is_singular() ) {
					foreach ( $child_term_ids as $child_id ) {
						if ( has_term( $child_id, $taxonomy_name ) ) {
							return true;
						}
					}
				}
			}
		}

		return false;
	}

	/**
	 * Check if a page is a child of another page.
	 *
	 * @since 1.0.0
	 * @param int $page_id   Page ID to check.
	 * @param int $parent_id Potential parent ID.
	 * @return bool True if page_id is child of parent_id.
	 */
	private static function is_child_of( $page_id, $parent_id ) {
		$ancestors = get_post_ancestors( $page_id );
		return in_array( (int) $parent_id, $ancestors, true );
	}

	/**
	 * Handle split terms (WordPress 4.2+).
	 *
	 * @since 1.0.0
	 * @param int    $old_term_id Old term ID.
	 * @param string $taxonomy    Taxonomy name.
	 * @return int Current term ID.
	 */
	public static function maybe_get_split_term( $old_term_id, $taxonomy ) {
		if ( 'tag' === $taxonomy ) {
			$taxonomy = 'post_tag';
		}

		$new_term_id = wp_get_split_term( $old_term_id, $taxonomy );

		return $new_term_id ? $new_term_id : $old_term_id;
	}

	/**
	 * Compare term names for sorting.
	 *
	 * @since 1.0.0
	 * @param object $a Term object.
	 * @param object $b Term object.
	 * @return int Comparison result.
	 */
	public static function strcasecmp_name( $a, $b ) {
		return strcasecmp( $a->name, $b->name );
	}
}
