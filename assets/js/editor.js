/**
 * Widget Visibility Control - Block Editor
 *
 * @package ayudawp/widget-visibility-control
 */

/* global wp, ayudawp_wvc_conditions_data */

( function() {
	'use strict';

	// Verify all required dependencies are available.
	if ( typeof wp === 'undefined' ||
		typeof wp.element === 'undefined' ||
		typeof wp.blockEditor === 'undefined' ||
		typeof wp.components === 'undefined' ||
		typeof wp.compose === 'undefined' ||
		typeof wp.data === 'undefined' ||
		typeof wp.hooks === 'undefined' ||
		typeof wp.i18n === 'undefined' ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useCallback = wp.element.useCallback;
	var useMemo = wp.element.useMemo;
	var InspectorAdvancedControls = wp.blockEditor.InspectorAdvancedControls;
	var SelectControl = wp.components.SelectControl;
	var Button = wp.components.Button;
	var ToggleControl = wp.components.ToggleControl;
	var BaseControl = wp.components.BaseControl;
	var createHigherOrderComponent = wp.compose.createHigherOrderComponent;
	var useSelect = wp.data.useSelect;
	var addFilter = wp.hooks.addFilter;
	var __ = wp.i18n.__;
	var _x = wp.i18n._x;

	var htmlUnescapes = {
		'&amp;': '&',
		'&lt;': '<',
		'&gt;': '>',
		'&quot;': '"',
		'&#39;': "'",
		'&nbsp;': '\u00A0'
	};

	function unescape( str ) {
		if ( typeof str !== 'string' ) {
			return str;
		}
		return str.replace( /&(?:amp|lt|gt|quot|#39|nbsp);/g, function( match ) {
			return htmlUnescapes[ match ];
		} );
	}

	function blockHasVisibilitySettings( name ) {
		var disallowed = [ 'core/legacy-widget', 'core/widget-area' ];
		return disallowed.indexOf( name ) === -1;
	}

	function addVisibilityAttribute( settings, name ) {
		if ( blockHasVisibilitySettings( name ) && typeof settings.attributes !== 'undefined' ) {
			settings.attributes = Object.assign( {}, settings.attributes, {
				conditions: {
					type: 'object',
					default: {}
				}
			} );
		}
		return settings;
	}

	addFilter( 'blocks.registerBlockType', 'widget-visibility-control/visibility', addVisibilityAttribute );

	function buildOptions( options, level ) {
		level = level || 0;
		var result = [];
		var i, key, val;

		for ( i = 0; i < options.length; i++ ) {
			key = options[ i ][ 0 ];
			val = options[ i ][ 1 ];

			if ( Array.isArray( val ) ) {
				result.push( {
					label: unescape( '\u00A0'.repeat( level * 3 ) + key ),
					value: key,
					disabled: true
				} );
				result = result.concat( buildOptions( val, level + 1 ) );
			} else {
				result.push( {
					label: unescape( '\u00A0'.repeat( level * 3 ) + val ),
					value: key
				} );
			}
		}

		return result;
	}

	function VisibilityRule( props ) {
		var rule = props.rule;
		var onDelete = props.onDelete;
		var setMajor = props.setMajor;
		var setMinor = props.setMinor;

		var majorOptions = [
			{ label: __( '-- Select --', 'widget-visibility-control' ), value: '' },
			{ label: __( 'Category', 'widget-visibility-control' ), value: 'category' },
			{ label: __( 'Author', 'widget-visibility-control' ), value: 'author' },
			{ label: __( 'User', 'widget-visibility-control' ), value: 'loggedin' },
			{ label: __( 'Role', 'widget-visibility-control' ), value: 'role' },
			{ label: __( 'Tag', 'widget-visibility-control' ), value: 'tag' },
			{ label: __( 'Date', 'widget-visibility-control' ), value: 'date' },
			{ label: __( 'Page', 'widget-visibility-control' ), value: 'page' }
		];

		if ( ayudawp_wvc_conditions_data.taxonomy && ayudawp_wvc_conditions_data.taxonomy.length > 1 ) {
			majorOptions.push( { label: __( 'Taxonomy', 'widget-visibility-control' ), value: 'taxonomy' } );
		}

		var minorOptions = [];
		if ( rule.major && ayudawp_wvc_conditions_data[ rule.major ] ) {
			minorOptions = buildOptions( ayudawp_wvc_conditions_data[ rule.major ] );
		}

		return el( 'div', { className: 'wvc-rule' },
			el( 'div', { className: 'wvc-rule-major' },
				el( 'span', { className: 'wvc-if' },
					_x( 'If', 'Condition: If [Page] is [Front page]', 'widget-visibility-control' )
				),
				el( 'div', { className: 'wvc-select' },
					el( SelectControl, {
						label: __( 'Major Rule', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: rule.major || '',
						options: majorOptions,
						onChange: setMajor,
						__nextHasNoMarginBottom: true
					} )
				)
			),
			rule.major && el( 'div', { className: 'wvc-rule-minor' },
				el( 'span', { className: 'wvc-is' },
					_x( 'is', 'Condition: If [Page] is [Front page]', 'widget-visibility-control' )
				),
				el( 'div', { className: 'wvc-select' },
					el( SelectControl, {
						label: __( 'Minor Rule', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: rule.minor || '',
						options: minorOptions,
						onChange: setMinor,
						__nextHasNoMarginBottom: true
					} )
				)
			),
			el( 'div', { className: 'wvc-delete-rule' },
				el( Button, {
					onClick: onDelete,
					isSmall: true,
					variant: 'secondary'
				}, _x( 'Remove', 'Remove visibility rule', 'widget-visibility-control' ) )
			)
		);
	}

	function getDefaultConditions( conditions ) {
		return Object.assign( {
			action: 'show',
			rules: [],
			match_all: '0',
			schedule: {
				enabled: false,
				action: '',
				from: '',
				to: '',
				no_end_date: false
			}
		}, conditions );
	}

	/**
	 * Get default schedule object.
	 */
	function getDefaultSchedule( schedule ) {
		return Object.assign( {
			enabled: false,
			action: '',
			from: '',
			to: '',
			no_end_date: false
		}, schedule || {} );
	}

	/**
	 * Parse a date string into components.
	 */
	function parseScheduleDate( dateString ) {
		var now = new Date();
		var defaults = {
			year: now.getFullYear(),
			month: now.getMonth() + 1,
			day: now.getDate(),
			hour: 0,
			minute: 0
		};

		if ( ! dateString ) {
			return defaults;
		}

		var parts = dateString.match( /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})$/ );
		if ( ! parts ) {
			return defaults;
		}

		return {
			year: parseInt( parts[ 1 ], 10 ),
			month: parseInt( parts[ 2 ], 10 ),
			day: parseInt( parts[ 3 ], 10 ),
			hour: parseInt( parts[ 4 ], 10 ),
			minute: parseInt( parts[ 5 ], 10 )
		};
	}

	/**
	 * Build date string from components.
	 */
	function buildDateString( year, month, day, hour, minute ) {
		var pad = function( n ) { return n < 10 ? '0' + n : '' + n; };
		return year + '-' + pad( month ) + '-' + pad( day ) + ' ' + pad( hour ) + ':' + pad( minute );
	}

	/**
	 * Generate year options.
	 */
	function getYearOptions() {
		var options = [];
		var currentYear = new Date().getFullYear();
		for ( var y = currentYear; y <= currentYear + 5; y++ ) {
			options.push( { label: '' + y, value: y } );
		}
		return options;
	}

	/**
	 * Generate month options.
	 */
	function getMonthOptions() {
		var months = [
			__( 'Jan', 'widget-visibility-control' ),
			__( 'Feb', 'widget-visibility-control' ),
			__( 'Mar', 'widget-visibility-control' ),
			__( 'Apr', 'widget-visibility-control' ),
			__( 'May', 'widget-visibility-control' ),
			__( 'Jun', 'widget-visibility-control' ),
			__( 'Jul', 'widget-visibility-control' ),
			__( 'Aug', 'widget-visibility-control' ),
			__( 'Sep', 'widget-visibility-control' ),
			__( 'Oct', 'widget-visibility-control' ),
			__( 'Nov', 'widget-visibility-control' ),
			__( 'Dec', 'widget-visibility-control' )
		];
		return months.map( function( name, i ) {
			return { label: name, value: i + 1 };
		} );
	}

	/**
	 * Generate day options.
	 */
	function getDayOptions() {
		var options = [];
		for ( var d = 1; d <= 31; d++ ) {
			options.push( { label: '' + d, value: d } );
		}
		return options;
	}

	/**
	 * Generate hour options.
	 */
	function getHourOptions() {
		var options = [];
		for ( var h = 0; h <= 23; h++ ) {
			options.push( { label: h < 10 ? '0' + h : '' + h, value: h } );
		}
		return options;
	}

	/**
	 * Generate minute options (every 5 minutes).
	 */
	function getMinuteOptions() {
		var options = [];
		for ( var m = 0; m <= 59; m += 5 ) {
			options.push( { label: m < 10 ? '0' + m : '' + m, value: m } );
		}
		return options;
	}

	/**
	 * Schedule Controls Component.
	 */
	function ScheduleControls( props ) {
		var schedule = props.schedule;
		var onChange = props.onChange;

		var fromParts = parseScheduleDate( schedule.from );
		var toParts = parseScheduleDate( schedule.to );
		var noEndDate = schedule.no_end_date || false;

		var updateSchedule = function( key, value ) {
			var newSchedule = Object.assign( {}, getDefaultSchedule( schedule ) );
			newSchedule[ key ] = value;
			if ( key === 'action' && value ) {
				newSchedule.enabled = true;
			} else if ( key === 'action' && ! value ) {
				newSchedule.enabled = false;
			}
			onChange( newSchedule );
		};

		var updateFromDate = function( key, value ) {
			var parts = Object.assign( {}, fromParts );
			parts[ key ] = parseInt( value, 10 );
			var newFrom = buildDateString( parts.year, parts.month, parts.day, parts.hour, parts.minute );
			updateSchedule( 'from', newFrom );
		};

		var updateToDate = function( key, value ) {
			var parts = Object.assign( {}, toParts );
			parts[ key ] = parseInt( value, 10 );
			var newTo = buildDateString( parts.year, parts.month, parts.day, parts.hour, parts.minute );
			updateSchedule( 'to', newTo );
		};

		var toggleNoEndDate = function( checked ) {
			updateSchedule( 'no_end_date', checked );
		};

		return el( 'div', { className: 'wvc-schedule' },
			el( 'div', { className: 'wvc-schedule-header' },
				__( 'Time Schedule', 'widget-visibility-control' )
			),
			el( SelectControl, {
				className: 'wvc-schedule-action',
				label: __( 'Schedule Action', 'widget-visibility-control' ),
				hideLabelFromVision: true,
				value: schedule.action || '',
				options: [
					{ label: __( '-- No schedule --', 'widget-visibility-control' ), value: '' },
					{ label: __( 'Show only during period', 'widget-visibility-control' ), value: 'show' },
					{ label: __( 'Hide during period', 'widget-visibility-control' ), value: 'hide' }
				],
				onChange: function( value ) { updateSchedule( 'action', value ); },
				__nextHasNoMarginBottom: true
			} ),
			schedule.action && el( 'div', { className: 'wvc-schedule-dates' },
				el( 'div', { className: 'wvc-schedule-row' },
					el( 'span', { className: 'wvc-schedule-label' }, __( 'From:', 'widget-visibility-control' ) ),
					el( SelectControl, {
						className: 'wvc-schedule-day',
						label: __( 'Day', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: fromParts.day,
						options: getDayOptions(),
						onChange: function( v ) { updateFromDate( 'day', v ); },
						__nextHasNoMarginBottom: true
					} ),
					el( SelectControl, {
						className: 'wvc-schedule-month',
						label: __( 'Month', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: fromParts.month,
						options: getMonthOptions(),
						onChange: function( v ) { updateFromDate( 'month', v ); },
						__nextHasNoMarginBottom: true
					} ),
					el( SelectControl, {
						className: 'wvc-schedule-year',
						label: __( 'Year', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: fromParts.year,
						options: getYearOptions(),
						onChange: function( v ) { updateFromDate( 'year', v ); },
						__nextHasNoMarginBottom: true
					} ),
					el( 'span', { className: 'wvc-schedule-at' }, '@' ),
					el( SelectControl, {
						className: 'wvc-schedule-hour',
						label: __( 'Hour', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: fromParts.hour,
						options: getHourOptions(),
						onChange: function( v ) { updateFromDate( 'hour', v ); },
						__nextHasNoMarginBottom: true
					} ),
					el( 'span', { className: 'wvc-schedule-colon' }, ':' ),
					el( SelectControl, {
						className: 'wvc-schedule-minute',
						label: __( 'Minute', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: fromParts.minute,
						options: getMinuteOptions(),
						onChange: function( v ) { updateFromDate( 'minute', v ); },
						__nextHasNoMarginBottom: true
					} )
				),
				el( 'div', { className: 'wvc-schedule-row wvc-schedule-row-to' + ( noEndDate ? ' wvc-schedule-row-disabled' : '' ) },
					el( 'span', { className: 'wvc-schedule-label' }, __( 'To:', 'widget-visibility-control' ) ),
					el( SelectControl, {
						className: 'wvc-schedule-day',
						label: __( 'Day', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: toParts.day,
						options: getDayOptions(),
						onChange: function( v ) { updateToDate( 'day', v ); },
						disabled: noEndDate,
						__nextHasNoMarginBottom: true
					} ),
					el( SelectControl, {
						className: 'wvc-schedule-month',
						label: __( 'Month', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: toParts.month,
						options: getMonthOptions(),
						onChange: function( v ) { updateToDate( 'month', v ); },
						disabled: noEndDate,
						__nextHasNoMarginBottom: true
					} ),
					el( SelectControl, {
						className: 'wvc-schedule-year',
						label: __( 'Year', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: toParts.year,
						options: getYearOptions(),
						onChange: function( v ) { updateToDate( 'year', v ); },
						disabled: noEndDate,
						__nextHasNoMarginBottom: true
					} ),
					el( 'span', { className: 'wvc-schedule-at' }, '@' ),
					el( SelectControl, {
						className: 'wvc-schedule-hour',
						label: __( 'Hour', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: toParts.hour,
						options: getHourOptions(),
						onChange: function( v ) { updateToDate( 'hour', v ); },
						disabled: noEndDate,
						__nextHasNoMarginBottom: true
					} ),
					el( 'span', { className: 'wvc-schedule-colon' }, ':' ),
					el( SelectControl, {
						className: 'wvc-schedule-minute',
						label: __( 'Minute', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: toParts.minute,
						options: getMinuteOptions(),
						onChange: function( v ) { updateToDate( 'minute', v ); },
						disabled: noEndDate,
						__nextHasNoMarginBottom: true
					} )
				),
				el( 'div', { className: 'wvc-schedule-no-end-date' },
					el( 'label', { className: 'wvc-schedule-no-end-label' },
						el( 'input', {
							type: 'checkbox',
							checked: noEndDate,
							onChange: function( e ) { toggleNoEndDate( e.target.checked ); }
						} ),
						__( 'No end date', 'widget-visibility-control' )
					)
				)
			)
		);
	}

	var visibilityControls = createHigherOrderComponent( function( BlockEdit ) {
		return function( props ) {
			var clientId = props.clientId;
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var isSelected = props.isSelected;
			var name = props.name;

			var conditions = useMemo( function() {
				return attributes.conditions || {};
			}, [ attributes ] );

			var rules = useMemo( function() {
				return conditions.rules || [];
			}, [ conditions ] );

			var schedule = useMemo( function() {
				return getDefaultSchedule( conditions.schedule );
			}, [ conditions ] );

			var isTopLevelWidgetBlock = useSelect( function( select ) {
				var blockEditor = select( 'core/block-editor' );
				var parents = blockEditor.getBlockParents( clientId, true );
				var parentBlock = parents && parents.length ? blockEditor.getBlock( parents[ 0 ] ) : null;
				return ! parentBlock || ( parentBlock && parentBlock.name === 'core/widget-area' );
			}, [ clientId ] );

			var toggleMatchAll = useCallback( function() {
				setAttributes( {
					conditions: Object.assign( {}, getDefaultConditions( conditions ), {
						match_all: conditions.match_all === '0' ? '1' : '0'
					} )
				} );
			}, [ setAttributes, conditions ] );

			var setAction = useCallback( function( value ) {
				setAttributes( {
					conditions: Object.assign( {}, getDefaultConditions( conditions ), {
						action: value
					} )
				} );
			}, [ setAttributes, conditions ] );

			var addNewRule = useCallback( function() {
				setAttributes( {
					conditions: Object.assign( {}, getDefaultConditions( conditions ), {
						rules: rules.concat( [ { major: '', minor: '' } ] )
					} )
				} );
			}, [ rules, setAttributes, conditions ] );

			var deleteRule = useCallback( function( index ) {
				setAttributes( {
					conditions: Object.assign( {}, getDefaultConditions( conditions ), {
						rules: rules.slice( 0, index ).concat( rules.slice( index + 1 ) )
					} )
				} );
			}, [ rules, setAttributes, conditions ] );

			var setMajor = useCallback( function( index, majorValue ) {
				var minorValue = '';
				if ( majorValue && ayudawp_wvc_conditions_data[ majorValue ] && ayudawp_wvc_conditions_data[ majorValue ].length > 0 ) {
					minorValue = ayudawp_wvc_conditions_data[ majorValue ][ 0 ][ 0 ];
				}

				setAttributes( {
					conditions: Object.assign( {}, getDefaultConditions( conditions ), {
						rules: rules.slice( 0, index ).concat( [
							Object.assign( {}, rules[ index ], { major: majorValue, minor: minorValue } )
						] ).concat( rules.slice( index + 1 ) )
					} )
				} );
			}, [ rules, setAttributes, conditions ] );

			var setMinor = useCallback( function( index, value ) {
				setAttributes( {
					conditions: Object.assign( {}, getDefaultConditions( conditions ), {
						rules: rules.slice( 0, index ).concat( [
							Object.assign( {}, rules[ index ], { minor: value } )
						] ).concat( rules.slice( index + 1 ) )
					} )
				} );
			}, [ rules, setAttributes, conditions ] );

			var setSchedule = useCallback( function( newSchedule ) {
				setAttributes( {
					conditions: Object.assign( {}, getDefaultConditions( conditions ), {
						schedule: newSchedule
					} )
				} );
			}, [ setAttributes, conditions ] );

			var mainRender = null;

			if ( rules.length === 0 ) {
				mainRender = el( BaseControl, {
					id: 'wvc-wrapper',
					className: 'wvc-wrapper',
					label: __( 'Visibility', 'widget-visibility-control' ),
					help: __( 'No visibility rules yet. Add a rule to control when this block is shown.', 'widget-visibility-control' ),
					__nextHasNoMarginBottom: true
				},
					el( Button, {
						variant: 'secondary',
						onClick: addNewRule,
						className: 'wvc-add-new-rule'
					}, __( 'Add new rule', 'widget-visibility-control' ) ),
					el( ScheduleControls, {
						schedule: schedule,
						onChange: setSchedule
					} )
				);
			} else {
				var rulesElements = rules.map( function( rule, i ) {
					return el( VisibilityRule, {
						key: i,
						rule: rule,
						onDelete: function() { deleteRule( i ); },
						setMajor: function( value ) { setMajor( i, value ); },
						setMinor: function( value ) { setMinor( i, value ); }
					} );
				} );

				mainRender = el( BaseControl, {
					className: 'wvc-wrapper',
					id: 'wvc-wrapper',
					label: __( 'Visibility', 'widget-visibility-control' ),
					__nextHasNoMarginBottom: true
				},
					el( SelectControl, {
						className: 'wvc-show-hide',
						label: __( 'Action', 'widget-visibility-control' ),
						hideLabelFromVision: true,
						value: attributes.conditions ? attributes.conditions.action : 'show',
						options: [
							{ label: __( 'Show this block', 'widget-visibility-control' ), value: 'show' },
							{ label: __( 'Hide this block', 'widget-visibility-control' ), value: 'hide' }
						],
						onChange: setAction,
						__nextHasNoMarginBottom: true
					} ),
					rulesElements,
					rules.length > 1 && el( ToggleControl, {
						className: 'wvc-match-all',
						label: __( 'Match all rules', 'widget-visibility-control' ),
						checked: conditions.match_all === '1',
						onChange: toggleMatchAll,
						__nextHasNoMarginBottom: true
					} ),
					el( Button, {
						variant: 'secondary',
						onClick: addNewRule
					}, __( 'Add new rule', 'widget-visibility-control' ) ),
					el( ScheduleControls, {
						schedule: schedule,
						onChange: setSchedule
					} )
				);
			}

			return el( Fragment, {},
				el( BlockEdit, props ),
				isSelected && isTopLevelWidgetBlock && blockHasVisibilitySettings( name ) &&
					el( InspectorAdvancedControls, {}, mainRender ),
				isSelected && ! isTopLevelWidgetBlock && blockHasVisibilitySettings( name ) &&
					el( InspectorAdvancedControls, {},
						el( BaseControl, {
							id: 'wvc-wrapper',
							className: 'wvc-wrapper',
							label: __( 'Visibility', 'widget-visibility-control' ),
							help: __( 'Select the top level block to apply visibility rules.', 'widget-visibility-control' ),
							__nextHasNoMarginBottom: true
						} )
					)
			);
		};
	}, 'visibilityControls' );

	addFilter( 'editor.BlockEdit', 'widget-visibility-control/visibility', visibilityControls );

}() );
