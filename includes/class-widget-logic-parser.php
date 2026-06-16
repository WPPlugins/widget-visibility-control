<?php
/**
 * Widget Logic Parser - Safe translator from Widget Logic PHP snippets to structured rules.
 *
 * Widget Logic stored visibility conditions as PHP expression strings that
 * were evaluated with eval() (5.x) or against a whitelist (6.x+). This parser
 * never executes PHP. It tokenizes the expression, builds a tiny AST limited
 * to function calls, boolean literals, `!`, `&&` and `||`, and translates
 * recognised patterns into the structured rule format used by
 * AyudaWP_WVC_Data_Manager.
 *
 * @package ayudawp/widget-visibility-control
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Parse Widget Logic snippets into structured visibility rules.
 *
 * @since 1.3.0
 */
class AyudaWP_WVC_Widget_Logic_Parser {

	/**
	 * Public entry point.
	 *
	 * @param string $logic Raw Widget Logic expression as stored in the database.
	 * @return array {
	 *     @type string $status     One of 'ok', 'unsupported', 'empty', 'always_show', 'always_hide'.
	 *     @type string $action     'show' or 'hide'. Only meaningful when status is 'ok' or 'always_hide'.
	 *     @type string $match_all  '0' for OR, '1' for AND. Only meaningful when status is 'ok'.
	 *     @type array  $rules      Array of rules for save_conditions().
	 *     @type string $reason     Human-readable reason when status is not 'ok'.
	 *     @type string $original   Echoed input (after light normalization) for UI display.
	 * }
	 */
	public static function parse( $logic ) {
		$result = array(
			'status'    => 'unsupported',
			'action'    => 'show',
			'match_all' => '0',
			'rules'     => array(),
			'reason'    => '',
			'original'  => is_string( $logic ) ? $logic : '',
		);

		if ( ! is_string( $logic ) ) {
			$result['reason'] = __( 'Logic is not a string.', 'widget-visibility-control' );
			return $result;
		}

		$normalized = self::normalize_input( $logic );

		if ( '' === $normalized ) {
			$result['status'] = 'always_show';
			return $result;
		}

		// Boolean / integer literals — treat as always_show / always_hide.
		$lower = strtolower( $normalized );
		if ( in_array( $lower, array( 'true', '1' ), true ) ) {
			$result['status'] = 'always_show';
			return $result;
		}
		if ( in_array( $lower, array( 'false', '0' ), true ) ) {
			$result['status']    = 'always_hide';
			$result['action']    = 'hide';
			$result['rules']     = array(
				array(
					'major'        => 'always',
					'minor'        => '',
					'has_children' => '',
				),
			);
			$result['match_all'] = '0';
			return $result;
		}

		try {
			$tokens = self::tokenize( $normalized );
			$pos    = 0;
			$ast    = self::parse_expr( $tokens, $pos );

			if ( $pos < count( $tokens ) ) {
				$result['reason'] = sprintf(
					/* translators: %s: unexpected token value. */
					__( 'Unexpected token after expression: %s', 'widget-visibility-control' ),
					$tokens[ $pos ]['value']
				);
				return $result;
			}

			$resolved = self::ast_to_rules( $ast );

			if ( 'ok' !== $resolved['status'] ) {
				$result['status'] = $resolved['status'];
				$result['reason'] = $resolved['reason'];
				return $result;
			}

			$result['status']    = 'ok';
			$result['action']    = $resolved['action'];
			$result['match_all'] = $resolved['match_all'];
			$result['rules']     = $resolved['rules'];
			return $result;
		} catch ( Exception $e ) {
			$result['reason'] = $e->getMessage();
			return $result;
		}
	}

	/**
	 * Trim whitespace, strip PHP wrappers, trailing semicolons and a leading return.
	 *
	 * @param string $logic Raw input.
	 * @return string Normalized input ready to tokenize.
	 */
	private static function normalize_input( $logic ) {
		$out = trim( $logic );

		// Strip PHP open/close tags if present.
		$out = preg_replace( '/^<\?(php)?/i', '', $out );
		$out = preg_replace( '/\?>\s*$/', '', $out );
		$out = trim( $out );

		// Strip trailing semicolons.
		$out = rtrim( $out, "; \t\n\r\0\x0B" );
		$out = trim( $out );

		// Strip a single leading `return`.
		if ( preg_match( '/^return\s+(.*)$/is', $out, $m ) ) {
			$out = trim( $m[1] );
			$out = rtrim( $out, "; \t\n\r\0\x0B" );
			$out = trim( $out );
		}

		return $out;
	}

	/**
	 * Tokenize an expression. Returns a list of tokens.
	 *
	 * Each token is array('type' => string, 'value' => string).
	 * Token types: IDENT, NUMBER, STRING, AND, OR, NOT, LPAREN, RPAREN, COMMA, TRUE, FALSE.
	 *
	 * @param string $input Normalized expression.
	 * @return array
	 * @throws Exception When an unrecognised character appears.
	 */
	private static function tokenize( $input ) {
		$tokens = array();
		$len    = strlen( $input );
		$i      = 0;

		while ( $i < $len ) {
			$ch = $input[ $i ];

			if ( ctype_space( $ch ) ) {
				$i++;
				continue;
			}

			if ( '&' === $ch && $i + 1 < $len && '&' === $input[ $i + 1 ] ) {
				$tokens[] = array(
					'type'  => 'AND',
					'value' => '&&',
				);
				$i       += 2;
				continue;
			}

			if ( '|' === $ch && $i + 1 < $len && '|' === $input[ $i + 1 ] ) {
				$tokens[] = array(
					'type'  => 'OR',
					'value' => '||',
				);
				$i       += 2;
				continue;
			}

			if ( '!' === $ch ) {
				if ( $i + 1 < $len && '=' === $input[ $i + 1 ] ) {
					throw new Exception( esc_html__( 'Comparison operators are not supported.', 'widget-visibility-control' ) );
				}
				$tokens[] = array(
					'type'  => 'NOT',
					'value' => '!',
				);
				$i++;
				continue;
			}

			if ( '(' === $ch ) {
				$tokens[] = array(
					'type'  => 'LPAREN',
					'value' => '(',
				);
				$i++;
				continue;
			}

			if ( ')' === $ch ) {
				$tokens[] = array(
					'type'  => 'RPAREN',
					'value' => ')',
				);
				$i++;
				continue;
			}

			if ( ',' === $ch ) {
				$tokens[] = array(
					'type'  => 'COMMA',
					'value' => ',',
				);
				$i++;
				continue;
			}

			// Strings.
			if ( '"' === $ch || "'" === $ch ) {
				$quote = $ch;
				$j     = $i + 1;
				$buf   = '';
				while ( $j < $len ) {
					$cj = $input[ $j ];
					if ( '\\' === $cj && $j + 1 < $len ) {
						$buf .= $input[ $j + 1 ];
						$j   += 2;
						continue;
					}
					if ( $cj === $quote ) {
						break;
					}
					$buf .= $cj;
					$j++;
				}
				if ( $j >= $len || $input[ $j ] !== $quote ) {
					throw new Exception( esc_html__( 'Unterminated string literal.', 'widget-visibility-control' ) );
				}
				$tokens[] = array(
					'type'  => 'STRING',
					'value' => $buf,
				);
				$i        = $j + 1;
				continue;
			}

			// Numbers (positive integers; signed handled by NOT/operators in parser).
			if ( ctype_digit( $ch ) ) {
				$j = $i;
				while ( $j < $len && ctype_digit( $input[ $j ] ) ) {
					$j++;
				}
				$tokens[] = array(
					'type'  => 'NUMBER',
					'value' => substr( $input, $i, $j - $i ),
				);
				$i        = $j;
				continue;
			}

			// Identifiers.
			if ( ctype_alpha( $ch ) || '_' === $ch ) {
				$j = $i;
				while ( $j < $len && ( ctype_alnum( $input[ $j ] ) || '_' === $input[ $j ] ) ) {
					$j++;
				}
				$word  = substr( $input, $i, $j - $i );
				$lower = strtolower( $word );
				if ( 'true' === $lower ) {
					$tokens[] = array(
						'type'  => 'TRUE',
						'value' => 'true',
					);
				} elseif ( 'false' === $lower ) {
					$tokens[] = array(
						'type'  => 'FALSE',
						'value' => 'false',
					);
				} else {
					$tokens[] = array(
						'type'  => 'IDENT',
						'value' => $word,
					);
				}
				$i = $j;
				continue;
			}

			throw new Exception(
				esc_html(
					sprintf(
						/* translators: %s: unrecognised character in the Widget Logic expression. */
						__( 'Unrecognised character: %s', 'widget-visibility-control' ),
						$ch
					)
				)
			);
		}

		return $tokens;
	}

	/**
	 * Recursive-descent parser entry point. Returns AST node.
	 *
	 * @param array $tokens Token list.
	 * @param int   $pos    Current position (by reference).
	 * @return array AST node.
	 */
	private static function parse_expr( $tokens, &$pos ) {
		return self::parse_or( $tokens, $pos );
	}

	/**
	 * OR expressions.
	 *
	 * @param array $tokens Token list.
	 * @param int   $pos    Current position (by reference).
	 * @return array AST node.
	 */
	private static function parse_or( $tokens, &$pos ) {
		$left = self::parse_and( $tokens, $pos );

		if ( $pos >= count( $tokens ) || 'OR' !== $tokens[ $pos ]['type'] ) {
			return $left;
		}

		$children = array( $left );
		while ( $pos < count( $tokens ) && 'OR' === $tokens[ $pos ]['type'] ) {
			$pos++;
			$children[] = self::parse_and( $tokens, $pos );
		}

		return array(
			'type'     => 'or',
			'children' => $children,
		);
	}

	/**
	 * AND expressions.
	 *
	 * @param array $tokens Token list.
	 * @param int   $pos    Current position (by reference).
	 * @return array AST node.
	 */
	private static function parse_and( $tokens, &$pos ) {
		$left = self::parse_unary( $tokens, $pos );

		if ( $pos >= count( $tokens ) || 'AND' !== $tokens[ $pos ]['type'] ) {
			return $left;
		}

		$children = array( $left );
		while ( $pos < count( $tokens ) && 'AND' === $tokens[ $pos ]['type'] ) {
			$pos++;
			$children[] = self::parse_unary( $tokens, $pos );
		}

		return array(
			'type'     => 'and',
			'children' => $children,
		);
	}

	/**
	 * Unary `!` prefix.
	 *
	 * @param array $tokens Token list.
	 * @param int   $pos    Current position (by reference).
	 * @return array AST node.
	 */
	private static function parse_unary( $tokens, &$pos ) {
		if ( $pos < count( $tokens ) && 'NOT' === $tokens[ $pos ]['type'] ) {
			$pos++;
			return array(
				'type'  => 'not',
				'child' => self::parse_unary( $tokens, $pos ),
			);
		}
		return self::parse_primary( $tokens, $pos );
	}

	/**
	 * Primary: parenthesised expression, function call, or bool literal.
	 *
	 * @param array $tokens Token list.
	 * @param int   $pos    Current position (by reference).
	 * @return array AST node.
	 * @throws Exception On unexpected end of input or invalid call syntax.
	 */
	private static function parse_primary( $tokens, &$pos ) {
		if ( $pos >= count( $tokens ) ) {
			throw new Exception( esc_html__( 'Unexpected end of expression.', 'widget-visibility-control' ) );
		}

		$tok = $tokens[ $pos ];

		if ( 'LPAREN' === $tok['type'] ) {
			$pos++;
			$inner = self::parse_expr( $tokens, $pos );
			if ( $pos >= count( $tokens ) || 'RPAREN' !== $tokens[ $pos ]['type'] ) {
				throw new Exception( esc_html__( 'Missing closing parenthesis.', 'widget-visibility-control' ) );
			}
			$pos++;
			return $inner;
		}

		if ( 'TRUE' === $tok['type'] ) {
			$pos++;
			return array(
				'type'  => 'bool',
				'value' => true,
			);
		}

		if ( 'FALSE' === $tok['type'] ) {
			$pos++;
			return array(
				'type'  => 'bool',
				'value' => false,
			);
		}

		if ( 'IDENT' === $tok['type'] ) {
			$fn = $tok['value'];
			$pos++;
			if ( $pos >= count( $tokens ) || 'LPAREN' !== $tokens[ $pos ]['type'] ) {
				throw new Exception(
					esc_html(
						sprintf(
							/* translators: %s: identifier name that wasn't followed by a function call. */
							__( 'Bare identifier "%s" without call.', 'widget-visibility-control' ),
							$fn
						)
					)
				);
			}
			$pos++;
			$args = array();
			if ( $pos < count( $tokens ) && 'RPAREN' !== $tokens[ $pos ]['type'] ) {
				$args[] = self::parse_arg( $tokens, $pos );
				while ( $pos < count( $tokens ) && 'COMMA' === $tokens[ $pos ]['type'] ) {
					$pos++;
					$args[] = self::parse_arg( $tokens, $pos );
				}
			}
			if ( $pos >= count( $tokens ) || 'RPAREN' !== $tokens[ $pos ]['type'] ) {
				throw new Exception( esc_html__( 'Missing closing parenthesis in function call.', 'widget-visibility-control' ) );
			}
			$pos++;
			return array(
				'type' => 'call',
				'fn'   => $fn,
				'args' => $args,
			);
		}

		throw new Exception(
			esc_html(
				sprintf(
					/* translators: %s: unexpected token value. */
					__( 'Unexpected token: %s', 'widget-visibility-control' ),
					$tok['value']
				)
			)
		);
	}

	/**
	 * Parse a function-call argument: NUMBER, STRING, TRUE or FALSE.
	 *
	 * @param array $tokens Token list.
	 * @param int   $pos    Current position (by reference).
	 * @return array Argument descriptor.
	 * @throws Exception When the argument is not a simple literal.
	 */
	private static function parse_arg( $tokens, &$pos ) {
		if ( $pos >= count( $tokens ) ) {
			throw new Exception( esc_html__( 'Unexpected end of expression in argument.', 'widget-visibility-control' ) );
		}
		$tok = $tokens[ $pos ];
		if ( 'NUMBER' === $tok['type'] ) {
			$pos++;
			return array(
				'type'  => 'number',
				'value' => (int) $tok['value'],
			);
		}
		if ( 'STRING' === $tok['type'] ) {
			$pos++;
			return array(
				'type'  => 'string',
				'value' => $tok['value'],
			);
		}
		if ( 'TRUE' === $tok['type'] ) {
			$pos++;
			return array(
				'type'  => 'bool',
				'value' => true,
			);
		}
		if ( 'FALSE' === $tok['type'] ) {
			$pos++;
			return array(
				'type'  => 'bool',
				'value' => false,
			);
		}

		throw new Exception( esc_html__( 'Only literal numbers, strings, true and false are supported as function arguments.', 'widget-visibility-control' ) );
	}

	/**
	 * Convert an AST to the structured rules array (or report unsupported).
	 *
	 * @param array $ast Root AST node.
	 * @return array
	 */
	private static function ast_to_rules( $ast ) {
		// Bool literals at the top.
		if ( 'bool' === $ast['type'] ) {
			if ( $ast['value'] ) {
				return array(
					'status' => 'always_show',
					'reason' => '',
				);
			}
			return array(
				'status'    => 'ok',
				'action'    => 'hide',
				'match_all' => '0',
				'rules'     => array(
					array(
						'major'        => 'always',
						'minor'        => '',
						'has_children' => '',
					),
				),
			);
		}

		// Group children depending on root operator.
		if ( 'and' === $ast['type'] || 'or' === $ast['type'] ) {
			$match_all = ( 'and' === $ast['type'] ) ? '1' : '0';
			$leaves    = $ast['children'];

			foreach ( $leaves as $leaf ) {
				if ( 'and' === $leaf['type'] || 'or' === $leaf['type'] ) {
					return array(
						'status' => 'unsupported',
						'reason' => __( 'Mixed AND / OR trees are not supported in phase 1.', 'widget-visibility-control' ),
					);
				}
			}

			$rules = array();
			foreach ( $leaves as $leaf ) {
				$rule = self::leaf_to_rule( $leaf );
				if ( null === $rule ) {
					return array(
						'status' => 'unsupported',
						'reason' => self::describe_unsupported_leaf( $leaf ),
					);
				}
				$rules[] = $rule;
			}

			return array(
				'status'    => 'ok',
				'action'    => 'show',
				'match_all' => $match_all,
				'rules'     => $rules,
			);
		}

		// Single leaf at root.
		$rule = self::leaf_to_rule( $ast );
		if ( null === $rule ) {
			return array(
				'status' => 'unsupported',
				'reason' => self::describe_unsupported_leaf( $ast ),
			);
		}

		return array(
			'status'    => 'ok',
			'action'    => 'show',
			'match_all' => '0',
			'rules'     => array( $rule ),
		);
	}

	/**
	 * Translate a single leaf node (call or `!call`) to a rule, or null if unsupported.
	 *
	 * @param array $node Leaf AST node.
	 * @return array|null
	 */
	private static function leaf_to_rule( $node ) {
		if ( 'not' === $node['type'] ) {
			$child = $node['child'];
			if ( 'call' !== $child['type'] ) {
				return null;
			}
			// Only `!is_user_logged_in()` is accepted.
			if ( 'is_user_logged_in' === $child['fn'] && empty( $child['args'] ) ) {
				return array(
					'major'        => 'loggedin',
					'minor'        => 'loggedout',
					'has_children' => '',
				);
			}
			return null;
		}

		if ( 'call' !== $node['type'] ) {
			return null;
		}

		return self::map_call_to_rule( $node['fn'], $node['args'] );
	}

	/**
	 * Build a human-readable reason for an unsupported leaf.
	 *
	 * @param array $node Leaf AST node.
	 * @return string Reason text.
	 */
	private static function describe_unsupported_leaf( $node ) {
		if ( 'call' === $node['type'] ) {
			return sprintf(
				/* translators: %s: function name. */
				__( 'Function not supported in phase 1: %s', 'widget-visibility-control' ),
				$node['fn'] . '()'
			);
		}
		if ( 'not' === $node['type'] && isset( $node['child']['type'] ) && 'call' === $node['child']['type'] ) {
			return sprintf(
				/* translators: %s: function name being negated. */
				__( 'Negation is only supported for is_user_logged_in. Got: !%s', 'widget-visibility-control' ),
				$node['child']['fn'] . '()'
			);
		}
		return __( 'Expression shape not supported.', 'widget-visibility-control' );
	}

	/**
	 * Map a function call to a single rule, or null if unsupported.
	 *
	 * @param string $fn   Function name.
	 * @param array  $args Argument descriptors.
	 * @return array|null
	 */
	private static function map_call_to_rule( $fn, $args ) {
		$fn = strtolower( $fn );

		switch ( $fn ) {
			case 'is_home':
				if ( empty( $args ) ) {
					return self::rule( 'page', 'posts' );
				}
				return null;

			case 'is_front_page':
				if ( empty( $args ) ) {
					return self::rule( 'page', 'front' );
				}
				return null;

			case 'is_archive':
				if ( empty( $args ) ) {
					return self::rule( 'page', 'archive' );
				}
				return null;

			case 'is_search':
				if ( empty( $args ) ) {
					return self::rule( 'page', 'search' );
				}
				return null;

			case 'is_404':
				if ( empty( $args ) ) {
					return self::rule( 'page', '404' );
				}
				return null;

			case 'is_date':
				if ( empty( $args ) ) {
					return self::rule( 'date', '' );
				}
				return null;

			case 'is_day':
				if ( empty( $args ) ) {
					return self::rule( 'date', 'day' );
				}
				return null;

			case 'is_month':
				if ( empty( $args ) ) {
					return self::rule( 'date', 'month' );
				}
				return null;

			case 'is_year':
				if ( empty( $args ) ) {
					return self::rule( 'date', 'year' );
				}
				return null;

			case 'is_user_logged_in':
				if ( empty( $args ) ) {
					return self::rule( 'loggedin', 'loggedin' );
				}
				return null;

			case 'is_single':
				if ( empty( $args ) ) {
					return self::rule( 'page', 'post_type-post' );
				}
				return null;

			case 'is_singular':
				if ( 1 === count( $args ) && 'string' === $args[0]['type'] ) {
					$pt = sanitize_key( $args[0]['value'] );
					if ( '' !== $pt ) {
						return self::rule( 'page', 'post_type-' . $pt );
					}
				}
				return null;

			case 'is_post_type_archive':
				if ( 1 === count( $args ) && 'string' === $args[0]['type'] ) {
					$pt = sanitize_key( $args[0]['value'] );
					if ( '' !== $pt ) {
						return self::rule( 'page', 'post_type_archive-' . $pt );
					}
				}
				return null;

			case 'is_page':
				if ( empty( $args ) ) {
					return null;
				}
				if ( 1 === count( $args ) ) {
					$arg = $args[0];
					if ( 'number' === $arg['type'] ) {
						return self::rule( 'page', (string) $arg['value'] );
					}
					if ( 'string' === $arg['type'] ) {
						$id = self::resolve_page_ref( $arg['value'] );
						if ( null !== $id ) {
							return self::rule( 'page', (string) $id );
						}
					}
				}
				return null;

			case 'is_category':
				if ( empty( $args ) ) {
					return self::rule( 'category', '' );
				}
				if ( 1 === count( $args ) ) {
					$arg = $args[0];
					if ( 'number' === $arg['type'] ) {
						return self::rule( 'category', (string) $arg['value'] );
					}
					if ( 'string' === $arg['type'] ) {
						$id = self::resolve_term_ref( $arg['value'], 'category' );
						if ( null !== $id ) {
							return self::rule( 'category', (string) $id );
						}
					}
				}
				return null;

			case 'in_category':
				if ( 1 === count( $args ) ) {
					$arg = $args[0];
					if ( 'number' === $arg['type'] ) {
						return self::rule( 'category', (string) $arg['value'] );
					}
					if ( 'string' === $arg['type'] ) {
						$id = self::resolve_term_ref( $arg['value'], 'category' );
						if ( null !== $id ) {
							return self::rule( 'category', (string) $id );
						}
					}
				}
				return null;

			case 'is_tag':
				if ( empty( $args ) ) {
					return self::rule( 'tag', '' );
				}
				if ( 1 === count( $args ) ) {
					$arg = $args[0];
					if ( 'number' === $arg['type'] ) {
						return self::rule( 'tag', (string) $arg['value'] );
					}
					if ( 'string' === $arg['type'] ) {
						$id = self::resolve_term_ref( $arg['value'], 'post_tag' );
						if ( null !== $id ) {
							return self::rule( 'tag', (string) $id );
						}
					}
				}
				return null;

			case 'has_tag':
				if ( 1 === count( $args ) ) {
					$arg = $args[0];
					if ( 'number' === $arg['type'] ) {
						return self::rule( 'tag', (string) $arg['value'] );
					}
					if ( 'string' === $arg['type'] ) {
						$id = self::resolve_term_ref( $arg['value'], 'post_tag' );
						if ( null !== $id ) {
							return self::rule( 'tag', (string) $id );
						}
					}
				}
				return null;

			case 'is_author':
				if ( empty( $args ) ) {
					return self::rule( 'author', '' );
				}
				if ( 1 === count( $args ) ) {
					$arg = $args[0];
					if ( 'number' === $arg['type'] ) {
						return self::rule( 'author', (string) $arg['value'] );
					}
					if ( 'string' === $arg['type'] ) {
						$id = self::resolve_user_ref( $arg['value'] );
						if ( null !== $id ) {
							return self::rule( 'author', (string) $id );
						}
					}
				}
				return null;

			case 'is_tax':
				if ( empty( $args ) ) {
					return self::rule( 'taxonomy', '' );
				}
				if ( 1 === count( $args ) && 'string' === $args[0]['type'] ) {
					$tax = sanitize_key( $args[0]['value'] );
					if ( '' !== $tax ) {
						return self::rule( 'taxonomy', $tax );
					}
				}
				if ( 2 === count( $args ) && 'string' === $args[0]['type'] ) {
					$tax = sanitize_key( $args[0]['value'] );
					if ( '' === $tax ) {
						return null;
					}
					$term_ref = $args[1];
					$term_id  = null;
					if ( 'number' === $term_ref['type'] ) {
						$term_id = (int) $term_ref['value'];
					} elseif ( 'string' === $term_ref['type'] ) {
						$term_id = self::resolve_term_ref( $term_ref['value'], $tax );
					}
					if ( null !== $term_id ) {
						return self::rule( 'taxonomy', $tax . '_tax_' . $term_id );
					}
				}
				return null;
		}

		return null;
	}

	/**
	 * Convenience builder for a rule array.
	 *
	 * @param string $major Rule major.
	 * @param string $minor Rule minor.
	 * @return array
	 */
	private static function rule( $major, $minor ) {
		return array(
			'major'        => $major,
			'minor'        => $minor,
			'has_children' => '',
		);
	}

	/**
	 * Resolve a page reference (slug or title) to its post ID.
	 *
	 * @param string $value Slug or title literal.
	 * @return int|null
	 */
	private static function resolve_page_ref( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return null;
		}
		$page = get_page_by_path( $value );
		if ( $page instanceof WP_Post ) {
			return (int) $page->ID;
		}
		$query = new WP_Query(
			array(
				'post_type'              => 'page',
				'title'                  => $value,
				'post_status'            => 'all',
				'posts_per_page'         => 1,
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
			)
		);
		if ( ! empty( $query->posts ) ) {
			return (int) $query->posts[0]->ID;
		}
		return null;
	}

	/**
	 * Resolve a term reference (slug or name) to its term ID.
	 *
	 * @param string $value    Slug or name literal.
	 * @param string $taxonomy Taxonomy slug.
	 * @return int|null
	 */
	private static function resolve_term_ref( $value, $taxonomy ) {
		$value = (string) $value;
		if ( '' === $value || '' === $taxonomy ) {
			return null;
		}
		$term = get_term_by( 'slug', $value, $taxonomy );
		if ( $term instanceof WP_Term ) {
			return (int) $term->term_id;
		}
		$term = get_term_by( 'name', $value, $taxonomy );
		if ( $term instanceof WP_Term ) {
			return (int) $term->term_id;
		}
		return null;
	}

	/**
	 * Resolve a user reference (slug or login) to a user ID.
	 *
	 * @param string $value Slug or login literal.
	 * @return int|null
	 */
	private static function resolve_user_ref( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return null;
		}
		$user = get_user_by( 'slug', $value );
		if ( $user instanceof WP_User ) {
			return (int) $user->ID;
		}
		$user = get_user_by( 'login', $value );
		if ( $user instanceof WP_User ) {
			return (int) $user->ID;
		}
		return null;
	}
}
