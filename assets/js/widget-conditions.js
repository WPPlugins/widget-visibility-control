/**
 * Widget Visibility Control - Classic Widgets
 *
 * @package ayudawp/widget-visibility-control
 */

/* global jQuery, isRtl, ayudawp_wvc_parent_pages, ayudawp_wvc_conditions_data */

( function( $ ) {
	'use strict';

	/**
	 * Decode HTML entities.
	 */
	function decodeEntities( str ) {
		if ( typeof str !== 'string' ) {
			return str;
		}
		var textarea = document.createElement( 'textarea' );
		textarea.innerHTML = str;
		return textarea.value;
	}

	/**
	 * Build minor condition options based on major selection.
	 */
	function buildMinorConditions( $condition ) {
		var $select = $condition.find( '.conditions-rule-minor' );
		var major = $condition.attr( 'data-rule-major' ) || $condition.data( 'rule-major' ) || '';
		var minor = $condition.attr( 'data-rule-minor' ) || $condition.data( 'rule-minor' ) || '';
		var hasChildren = $condition.attr( 'data-rule-has-children' ) || $condition.data( 'rule-has-children' ) || '';

		// Clear existing options.
		$select.empty();

		if ( ! major || 'post_type' === major ) {
			$select.prop( 'disabled', true );
			return;
		}

		// Check if we have data for this major type.
		if ( typeof ayudawp_wvc_conditions_data === 'undefined' || ! ayudawp_wvc_conditions_data[ major ] ) {
			$select.prop( 'disabled', true );
			return;
		}

		var majorData = ayudawp_wvc_conditions_data[ major ];
		var i, j, key, val, subkey, subval, $optgroup;

		for ( i = 0; i < majorData.length; i++ ) {
			key = majorData[ i ][ 0 ];
			val = majorData[ i ][ 1 ];

			if ( Array.isArray( val ) ) {
				// This is an optgroup.
				$optgroup = $( '<optgroup>' ).attr( 'label', decodeEntities( key ) );

				for ( j = 0; j < val.length; j++ ) {
					subkey = val[ j ][ 0 ];
					subval = val[ j ][ 1 ];
					$optgroup.append(
						$( '<option>' )
							.val( subkey )
							.text( decodeEntities( subval.replace( /&nbsp;/g, '\u00A0' ) ) )
					);
				}

				$select.append( $optgroup );
			} else {
				// Regular option.
				$select.append(
					$( '<option>' )
						.val( key )
						.text( decodeEntities( val.replace( /&nbsp;/g, '\u00A0' ) ) )
				);
			}
		}

		$select.prop( 'disabled', false );

		// Set selected value if we have one.
		if ( minor ) {
			$select.val( minor );
		}

		// Handle "has children" checkbox visibility.
		var $hasChildrenSpan = $condition.find( '.conditions-rule-has-children' );
		if ( 'page' === major && typeof ayudawp_wvc_parent_pages !== 'undefined' ) {
			var selectedMinor = $select.val();
			if ( selectedMinor && selectedMinor in ayudawp_wvc_parent_pages ) {
				$hasChildrenSpan.show();
				if ( hasChildren ) {
					$hasChildrenSpan.find( 'input[type="checkbox"]' ).prop( 'checked', true );
				}
			} else {
				$hasChildrenSpan.hide().find( 'input[type="checkbox"]' ).prop( 'checked', false );
			}
		} else {
			$hasChildrenSpan.hide().find( 'input[type="checkbox"]' ).prop( 'checked', false );
		}
	}

	/**
	 * Initialize conditions for a widget.
	 */
	function initWidgetConditions( $widget ) {
		$widget.find( '.condition' ).each( function() {
			var $condition = $( this );
			var major = $condition.attr( 'data-rule-major' );

			if ( major ) {
				buildMinorConditions( $condition );
			}
		} );
	}

	/**
	 * Reset rule indexes for proper form submission.
	 */
	function resetRuleIndexes( $conditions ) {
		var index = 0;
		$conditions.find( 'span.conditions-rule-has-children input[type="checkbox"]' ).each( function() {
			$( this ).attr( 'name', $( this ).attr( 'name' ).replace( /\[\d+\]/, '[' + index + ']' ) );
			index++;
		} );
	}

	/**
	 * Adjust widget margins when visibility panel is open (classic widgets screen only).
	 */
	function setWidgetMargin( $widget ) {
		// Skip in customizer and block editor.
		if ( $( 'body' ).hasClass( 'wp-customizer' ) || $( 'body' ).hasClass( 'block-editor-page' ) ) {
			return;
		}

		if ( ! $widget.hasClass( 'widget' ) ) {
			return;
		}

		var currentWidth, extra;

		if ( $widget.hasClass( 'expanded' ) ) {
			if ( $widget.attr( 'style' ) ) {
				$widget.data( 'original-style', $widget.attr( 'style' ) );
			}

			currentWidth = $widget.width();

			if ( currentWidth < 400 ) {
				extra = 400 - currentWidth;
				if ( typeof isRtl !== 'undefined' && isRtl ) {
					$widget.css( { position: 'relative', right: '-' + extra + 'px', width: '400px' } );
				} else {
					$widget.css( { position: 'relative', left: '-' + extra + 'px', width: '400px' } );
				}
			}
		} else if ( $widget.data( 'original-style' ) ) {
			$widget.attr( 'style', $widget.data( 'original-style' ) ).data( 'original-style', null );
		} else {
			$widget.removeAttr( 'style' );
		}
	}

	/**
	 * Move the visibility button to the correct position.
	 */
	function moveWidgetVisibilityButton( $widget ) {
		var $button = $widget.find( 'a.display-options' ).first();
		var $target = $widget.find( 'input.widget-control-save' );

		if ( 0 === $button.length ) {
			return;
		}

		if ( 0 === $target.length ) {
			$target = $widget.find( 'div.widget-conditional' );
		}

		if ( $target.length ) {
			$button.insertBefore( $target );
			$button.parent().removeClass( 'widget-control-noform' );
		}
	}

	// Use document for all event delegation to work in all contexts.

	// Toggle visibility panel.
	$( document ).on( 'click', 'a.display-options', function( e ) {
		e.preventDefault();

		var $button = $( this );
		var $widget = $button.closest( '.widget, .wp-block-legacy-widget__edit-form' );
		var $conditional = $widget.find( 'div.widget-conditional' );

		$conditional.toggleClass( 'widget-conditional-hide' );
		$button.toggleClass( 'active' );

		if ( $widget.hasClass( 'widget' ) ) {
			$widget.toggleClass( 'expanded' );
			setWidgetMargin( $widget );
		}

		// Set hidden field value.
		if ( $button.hasClass( 'active' ) ) {
			$widget.find( 'input[name="widget-conditions-visible"]' ).val( '1' );
			// Initialize conditions when panel is opened.
			initWidgetConditions( $widget );
		} else {
			$widget.find( 'input[name="widget-conditions-visible"]' ).val( '0' );
		}
	} );

	// Major condition change.
	$( document ).on( 'change', 'select.conditions-rule-major', function() {
		var $major = $( this );
		var $condition = $major.closest( '.condition' );
		var majorVal = $major.val();

		// Update data attribute.
		$condition.attr( 'data-rule-major', majorVal );
		$condition.attr( 'data-rule-minor', '' );

		if ( majorVal ) {
			buildMinorConditions( $condition );
		} else {
			var $minor = $condition.find( 'select.conditions-rule-minor' );
			$minor.empty().prop( 'disabled', true );
			$condition.find( '.conditions-rule-has-children' ).hide()
				.find( 'input[type="checkbox"]' ).prop( 'checked', false );
		}
	} );

	// Minor condition change.
	$( document ).on( 'change', 'select.conditions-rule-minor', function() {
		var $minor = $( this );
		var $condition = $minor.closest( '.condition' );
		var minorVal = $minor.val();
		var majorVal = $condition.attr( 'data-rule-major' );

		// Update data attribute.
		$condition.attr( 'data-rule-minor', minorVal );

		// Show/hide "has children" based on selection.
		var $hasChildrenSpan = $condition.find( '.conditions-rule-has-children' );
		if ( 'page' === majorVal && typeof ayudawp_wvc_parent_pages !== 'undefined' && minorVal in ayudawp_wvc_parent_pages ) {
			$hasChildrenSpan.show();
		} else {
			$hasChildrenSpan.hide().find( 'input[type="checkbox"]' ).prop( 'checked', false );
		}
	} );

	// Add new condition.
	$( document ).on( 'click', 'a.add-condition', function( e ) {
		e.preventDefault();

		var $condition = $( this ).closest( 'div.condition' );
		var $clone = $condition.clone();

		// Reset the cloned condition.
		$clone
			.attr( 'data-rule-major', '' )
			.attr( 'data-rule-minor', '' )
			.attr( 'data-rule-has-children', '' );

		$clone.find( 'select.conditions-rule-major' ).val( '' );
		$clone.find( 'select.conditions-rule-minor' ).empty().prop( 'disabled', true );
		$clone.find( '.conditions-rule-has-children' ).hide()
			.find( 'input[type="checkbox"]' ).prop( 'checked', false );

		$clone.insertAfter( $condition );

		resetRuleIndexes( $condition.closest( '.conditions' ) );
	} );

	// Delete condition.
	$( document ).on( 'click', 'a.delete-condition', function( e ) {
		e.preventDefault();

		var $condition = $( this ).closest( 'div.condition' );
		var $conditions = $condition.closest( '.conditions' );
		var $widget = $condition.closest( '.widget, .wp-block-legacy-widget__edit-form' );

		// If this is the only condition, reset it instead of removing.
		if ( $condition.is( ':first-child' ) && $condition.is( ':last-child' ) ) {
			$condition.find( 'select.conditions-rule-major' ).val( '' ).trigger( 'change' );
			// Close the visibility panel.
			$widget.find( 'a.display-options' ).trigger( 'click' );
		} else {
			$condition.remove();
		}

		resetRuleIndexes( $conditions );
	} );

	// Match all toggle.
	$( document ).on( 'change', 'input.conditions-match-all', function() {
		var $conditional = $( this ).closest( '.widget-conditional' );
		$conditional.toggleClass( 'conjunction' ).toggleClass( 'intersection' );
	} );

	// Widget top click (classic widgets screen).
	$( document ).on( 'click', 'div.widget-top', function() {
		var $widget = $( this ).closest( 'div.widget' );
		var $button = $widget.find( 'a.display-options' );

		if ( $button.hasClass( 'active' ) ) {
			$button.attr( 'opened', 'true' );
		}

		if ( $button.attr( 'opened' ) ) {
			$button.removeAttr( 'opened' );
			$widget.toggleClass( 'expanded' );
			setWidgetMargin( $widget );
		}
	} );

	// Initialize on page load.
	$( function() {
		// Move visibility buttons in classic widgets.
		$( '.widget' ).each( function() {
			moveWidgetVisibilityButton( $( this ) );
		} );
	} );

	// Handle newly added widgets.
	$( document ).on( 'widget-added', function( e, $widget ) {
		moveWidgetVisibilityButton( $widget );
	} );

	// Rebuild after widget update/sync.
	$( document ).on( 'widget-updated widget-synced', function( e, $widget ) {
		initWidgetConditions( $widget );
	} );

	// Schedule action change - show/hide date fields.
	$( document ).on( 'change', 'select.schedule-action-select', function() {
		var $select = $( this );
		var $scheduleSection = $select.closest( '.conditions-schedule' );
		var $scheduleDates = $scheduleSection.find( '.schedule-dates' );

		if ( '' === $select.val() ) {
			$scheduleDates.hide();
		} else {
			$scheduleDates.show();
		}
	} );

	/**
	 * Apply no end date checkbox state to To row.
	 */
	function applyNoEndDateState( $checkbox ) {
		var $widget = $checkbox.closest( '.widget, .wp-block-legacy-widget__edit-form, .widget-conditional' );
		var $toRow = $widget.find( '.schedule-row-to' );
		var $toSelects = $toRow.find( 'select' );

		if ( $checkbox.is( ':checked' ) ) {
			$toRow.addClass( 'schedule-row-disabled' );
			$toSelects.prop( 'disabled', true );
		} else {
			$toRow.removeClass( 'schedule-row-disabled' );
			$toSelects.prop( 'disabled', false );
		}
	}

	// No end date checkbox - toggle To row disabled state.
	$( document ).on( 'change', 'input.schedule-no-end-checkbox', function() {
		applyNoEndDateState( $( this ) );
	} );

	// Initialize no end date checkbox state on page load.
	$( function() {
		$( 'input.schedule-no-end-checkbox' ).each( function() {
			applyNoEndDateState( $( this ) );
		} );
	} );

	// Re-initialize after widget added/updated.
	$( document ).on( 'widget-added widget-updated widget-synced', function( e, $widget ) {
		$widget.find( 'input.schedule-no-end-checkbox' ).each( function() {
			applyNoEndDateState( $( this ) );
		} );
	} );

}( jQuery ) );
