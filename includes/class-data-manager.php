<?php
/**
 * Data Manager - Handles storage and retrieval of visibility conditions.
 *
 * @package ayudawp/widget-visibility-control
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Manages widget visibility data independently from Jetpack.
 *
 * Data structure in option 'ayudawp_wvc_conditions':
 * array(
 *     'categories-2' => array(
 *         'action'    => 'show',
 *         'rules'     => array(...),
 *         'match_all' => '0'
 *     ),
 *     'text-3' => array(...),
 * )
 *
 * @since 1.0.0
 */
class AyudaWP_WVC_Data_Manager {

	/**
	 * Cache for conditions data.
	 *
	 * @var array|null
	 */
	private static $conditions_cache = null;

	/**
	 * Get all stored conditions.
	 *
	 * @since 1.0.0
	 * @return array All widget visibility conditions.
	 */
	public static function get_all_conditions() {
		if ( null === self::$conditions_cache ) {
			self::$conditions_cache = get_option( AYUDAWP_WVC_CONDITIONS_OPTION, array() );
		}
		return self::$conditions_cache;
	}

	/**
	 * Get conditions for a specific widget.
	 *
	 * @since 1.0.0
	 * @param string $widget_id Widget ID (e.g., 'categories-2').
	 * @return array|null Conditions array or null if not set.
	 */
	public static function get_conditions( $widget_id ) {
		$all_conditions = self::get_all_conditions();
		return isset( $all_conditions[ $widget_id ] ) ? $all_conditions[ $widget_id ] : null;
	}

	/**
	 * Save conditions for a specific widget.
	 *
	 * @since 1.0.0
	 * @param string $widget_id  Widget ID (e.g., 'categories-2').
	 * @param array  $conditions Conditions array.
	 * @return bool True on success, false on failure.
	 */
	public static function save_conditions( $widget_id, $conditions ) {
		$all_conditions = self::get_all_conditions();

		$has_rules    = ! empty( $conditions['rules'] );
		$has_schedule = ! empty( $conditions['schedule']['action'] );

		if ( ! empty( $conditions ) && ( $has_rules || $has_schedule ) ) {
			$all_conditions[ $widget_id ] = $conditions;
		} else {
			unset( $all_conditions[ $widget_id ] );
		}

		self::$conditions_cache = $all_conditions;
		return update_option( AYUDAWP_WVC_CONDITIONS_OPTION, $all_conditions );
	}

	/**
	 * Delete conditions for a specific widget.
	 *
	 * @since 1.0.0
	 * @param string $widget_id Widget ID.
	 * @return bool True on success, false on failure.
	 */
	public static function delete_conditions( $widget_id ) {
		$all_conditions = self::get_all_conditions();

		if ( isset( $all_conditions[ $widget_id ] ) ) {
			unset( $all_conditions[ $widget_id ] );
			self::$conditions_cache = $all_conditions;
			return update_option( AYUDAWP_WVC_CONDITIONS_OPTION, $all_conditions );
		}

		return true;
	}

	/**
	 * Clear all stored conditions.
	 *
	 * @since 1.0.0
	 * @return bool True on success.
	 */
	public static function clear_all_conditions() {
		self::$conditions_cache = array();
		return update_option( AYUDAWP_WVC_CONDITIONS_OPTION, array() );
	}

	/**
	 * Clear the conditions cache.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function clear_cache() {
		self::$conditions_cache = null;
	}

	/**
	 * Get count of widgets with conditions.
	 *
	 * @since 1.0.0
	 * @return int Number of widgets with visibility conditions.
	 */
	public static function get_conditions_count() {
		$all_conditions = self::get_all_conditions();
		return count( $all_conditions );
	}

	/**
	 * Migrate conditions from legacy (Jetpack) format.
	 *
	 * Reads existing widget options and extracts any 'conditions' data,
	 * storing it in our own option.
	 *
	 * @since 1.0.0
	 * @return array Migration results with counts.
	 */
	public static function migrate_from_legacy() {
		global $wpdb;

		$migrated   = 0;
		$conditions = array();

		// Get all widget options - direct query needed for bulk migration.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wvc_db_results = $wpdb->get_results(
			"SELECT option_name, option_value 
			FROM {$wpdb->options} 
			WHERE option_name LIKE 'widget_%'"
		);

		foreach ( $wvc_db_results as $wvc_row ) {
			// Skip non-widget options.
			if ( strpos( $wvc_row->option_name, 'widget_' ) !== 0 ) {
				continue;
			}

			$wvc_instances = maybe_unserialize( $wvc_row->option_value );

			if ( ! is_array( $wvc_instances ) ) {
				continue;
			}

			// Extract the widget base ID (remove 'widget_' prefix).
			$wvc_base_id = substr( $wvc_row->option_name, 7 );

			foreach ( $wvc_instances as $instance_id => $instance ) {
				// Skip non-numeric keys (like '_multiwidget').
				if ( ! is_numeric( $instance_id ) ) {
					continue;
				}

				// Ensure instance is an array (can be object in some cases).
				if ( is_object( $instance ) ) {
					$instance = (array) $instance;
				}

				if ( ! is_array( $instance ) ) {
					continue;
				}

				if ( isset( $instance['conditions'] ) && ! empty( $instance['conditions']['rules'] ) ) {
					$wvc_full_id = $wvc_base_id . '-' . $instance_id;
					$conditions[ $wvc_full_id ] = $instance['conditions'];
					$migrated++;
				}
			}
		}

		if ( ! empty( $conditions ) ) {
			update_option( AYUDAWP_WVC_CONDITIONS_OPTION, $conditions );
			self::$conditions_cache = $conditions;
		}

		return array(
			'migrated' => $migrated,
			'total'    => count( $conditions ),
		);
	}

	/**
	 * Clean legacy (Jetpack) conditions from widget options.
	 *
	 * Removes the 'conditions' key from all widget instances,
	 * leaving our own storage as the only source.
	 *
	 * @since 1.0.0
	 * @return array Cleanup results with counts.
	 */
	public static function clean_legacy_data() {
		global $wpdb;

		$cleaned = 0;

		// Get all widget options - direct query needed for bulk cleanup.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wvc_db_results = $wpdb->get_results(
			"SELECT option_name, option_value 
			FROM {$wpdb->options} 
			WHERE option_name LIKE 'widget_%'"
		);

		foreach ( $wvc_db_results as $wvc_row ) {
			if ( strpos( $wvc_row->option_name, 'widget_' ) !== 0 ) {
				continue;
			}

			$wvc_instances = maybe_unserialize( $wvc_row->option_value );

			if ( ! is_array( $wvc_instances ) ) {
				continue;
			}

			$modified = false;

			foreach ( $wvc_instances as $instance_id => $instance ) {
				if ( ! is_numeric( $instance_id ) ) {
					continue;
				}

				// Ensure instance is an array (can be object in some cases).
				if ( is_object( $instance ) ) {
					$instance = (array) $instance;
					$wvc_instances[ $instance_id ] = $instance;
					$modified = true;
				}

				if ( ! is_array( $instance ) ) {
					continue;
				}

				if ( isset( $instance['conditions'] ) ) {
					unset( $wvc_instances[ $instance_id ]['conditions'] );
					$modified = true;
					$cleaned++;
				}
			}

			if ( $modified ) {
				update_option( $wvc_row->option_name, $wvc_instances );
			}
		}

		return array(
			'cleaned' => $cleaned,
		);
	}

	/**
	 * Count widgets with legacy conditions.
	 *
	 * @since 1.0.0
	 * @return int Number of widget instances with legacy conditions.
	 */
	public static function count_legacy_conditions() {
		global $wpdb;

		$count = 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wvc_db_results = $wpdb->get_results(
			"SELECT option_value 
			FROM {$wpdb->options} 
			WHERE option_name LIKE 'widget_%'"
		);

		foreach ( $wvc_db_results as $wvc_row ) {
			$wvc_instances = maybe_unserialize( $wvc_row->option_value );

			if ( ! is_array( $wvc_instances ) ) {
				continue;
			}

			foreach ( $wvc_instances as $instance_id => $instance ) {
				if ( ! is_numeric( $instance_id ) ) {
					continue;
				}

				// Ensure instance is an array (can be object in some cases).
				if ( is_object( $instance ) ) {
					$instance = (array) $instance;
				}

				if ( ! is_array( $instance ) ) {
					continue;
				}

				if ( isset( $instance['conditions'] ) && ! empty( $instance['conditions']['rules'] ) ) {
					$count++;
				}
			}
		}

		return $count;
	}

	/**
	 * Sync a widget's conditions from our storage back to legacy format.
	 *
	 * This allows Jetpack to read conditions set by our plugin if needed.
	 *
	 * @since 1.0.0
	 * @param string $widget_id  Widget ID.
	 * @param array  $conditions Conditions to sync.
	 * @return bool True on success.
	 */
	public static function sync_to_legacy( $widget_id, $conditions ) {
		// Parse widget ID (e.g., 'categories-2' -> base='categories', num=2).
		if ( ! preg_match( '/^(.+)-(\d+)$/', $widget_id, $matches ) ) {
			return false;
		}

		$wvc_base_id   = $matches[1];
		$instance_id   = (int) $matches[2];
		$wvc_opt_name  = 'widget_' . $wvc_base_id;

		$wvc_instances = get_option( $wvc_opt_name, array() );

		if ( ! is_array( $wvc_instances ) || ! isset( $wvc_instances[ $instance_id ] ) ) {
			return false;
		}

		$has_rules    = ! empty( $conditions['rules'] );
		$has_schedule = ! empty( $conditions['schedule']['action'] );

		if ( ! empty( $conditions ) && ( $has_rules || $has_schedule ) ) {
			$wvc_instances[ $instance_id ]['conditions'] = $conditions;
		} else {
			unset( $wvc_instances[ $instance_id ]['conditions'] );
		}

		return update_option( $wvc_opt_name, $wvc_instances );
	}

	/**
	 * Delete all plugin data (for uninstall).
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function delete_all_plugin_data() {
		delete_option( AYUDAWP_WVC_CONDITIONS_OPTION );
		delete_option( AYUDAWP_WVC_SETTINGS_OPTION );
		delete_option( AYUDAWP_WVC_MIGRATED_OPTION );
		delete_option( 'ayudawp_wvc_jetpack_notice_dismissed' );
	}
}