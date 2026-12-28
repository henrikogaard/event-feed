<?php
/**
 * Minimal CSS selector engine on top of DOMDocument/DOMXPath.
 *
 * Pure PHP, no WordPress dependencies - unit tested from the CLI.
 * Supported selector syntax (per comma-separated group):
 *   tag, *                     element
 *   .class                     class token
 *   #id                        id
 *   [attr]                     attribute presence
 *   [attr=v] [attr^=v] [attr$=v] [attr*=v]
 *   A B                        descendant
 *   A > B                      child
 * Combinations like "article.event#top[data-x*=y] > h3 a" work.
 */

final class LibreEvents_Calendar_DOM {

	/**
	 * Query an HTML string or a DOMNode.
	 *
	 * @param string|DOMNode $html_or_node
	 * @param string         $selector
	 * @return DOMElement[] Matched elements (may be empty).
	 */
	public static function query( $html_or_node, $selector ) {
		if ( $html_or_node instanceof DOMNode ) {
			$doc = $html_or_node instanceof DOMDocument ? $html_or_node : $html_or_node->ownerDocument;
			$ctx = $html_or_node;
		} else {
			$doc = self::load( (string) $html_or_node );
			if ( ! $doc ) {
				return array();
			}
			$ctx = $doc;
		}
		if ( ! $doc ) {
			return array();
		}
		$relative = $html_or_node instanceof DOMNode && ! ( $html_or_node instanceof DOMDocument );
		$expr = self::css_to_xpath( $selector, $relative );
		if ( null === $expr ) {
			return array();
		}
		$xpath = new DOMXPath( $doc );
		$ctx_for_query = $relative ? $ctx : null;
		$list = @$xpath->query( $expr, $ctx_for_query );
		$out = array();
		if ( $list instanceof DOMNodeList ) {
			foreach ( $list as $node ) {
				if ( $node instanceof DOMElement ) {
					$out[] = $node;
				}
			}
		}
		return $out;
	}

	/**
	 * Load HTML into a DOMDocument (UTF-8 safe).
	 *
	 * @param string $html
	 * @return DOMDocument|null
	 */
	public static function load( $html ) {
		if ( ! class_exists( 'DOMDocument' ) ) {
			return null;
		}
		$doc = new DOMDocument();
		$flags = 0;
		if ( defined( 'LIBXML_NOWARNING' ) ) {
			$flags |= LIBXML_NOWARNING;
		}
		if ( defined( 'LIBXML_NONET' ) ) {
			// Never resolve network resources while parsing HTML.
			$flags |= LIBXML_NONET;
		}
		$had_errors = null;
		if ( function_exists( 'libxml_use_internal_errors' ) ) {
			$had_errors = libxml_use_internal_errors( true );
		}
		$doc->loadHTML( '<?xml encoding="UTF-8">' . $html, $flags );
		if ( function_exists( 'libxml_clear_errors' ) ) {
			libxml_clear_errors();
		}
		if ( null !== $had_errors && function_exists( 'libxml_use_internal_errors' ) ) {
			// Restore the previous error-handling mode (avoid polluting
			// global libxml state for other plugins).
			libxml_use_internal_errors( $had_errors );
		}
		return $doc;
	}

	/**
	 * Translate a CSS selector to an XPath expression.
	 *
	 * @param string $selector
	 * @param bool   $relative Prefixed with ".//" for context-node queries.
	 * @return string|null
	 */
	public static function css_to_xpath( $selector, $relative = false ) {
		$groups = array();
		foreach ( array_map( 'trim', explode( ',', (string) $selector ) ) as $group ) {
			if ( '' === $group ) {
				continue;
			}
			$parts = preg_split( '/\s*(>)\s*|\s+/', $group, -1, PREG_SPLIT_DELIM_CAPTURE );
			if ( ! is_array( $parts ) || ! $parts ) {
				continue;
			}
			$paths = array();
			$child_next = false;
			$first = true;
			foreach ( $parts as $part ) {
				if ( '' === trim( $part ) ) {
					continue;
				}
				if ( '>' === $part ) {
					$child_next = true;
					continue;
				}
				$segment = self::simple_to_xpath( $part );
				if ( null === $segment ) {
					continue 2;
				}
				if ( $first ) {
					$paths[] = ( $relative ? './/' : '//' ) . $segment;
					$first = false;
				} else {
					$paths[] = ( $child_next ? '/' : '//' ) . $segment;
				}
				$child_next = false;
			}
			if ( $paths ) {
				$groups[] = implode( '', $paths );
			}
		}
		if ( ! $groups ) {
			return null;
		}
		return implode( ' | ', $groups );
	}

	/**
	 * Translate one simple selector ("div.card#x[data-y*=z]") to an XPath
	 * predicate segment.
	 *
	 * @param string $simple
	 * @return string|null
	 */
	private static function simple_to_xpath( $simple ) {
		$simple = trim( $simple );
		if ( '' === $simple || ! preg_match( '/^[a-zA-Z*.\[#]/', $simple ) ) {
			return null;
		}
		if ( ! preg_match_all( '/([a-zA-Z][a-zA-Z0-9_-]*|\*)|\.([a-zA-Z0-9_-]+)|#([a-zA-Z0-9_-]+)|\[([^\]]+)\]/', $simple, $m, PREG_SET_ORDER ) ) {
			return null;
		}
		// Ensure the tokens cover the whole selector (no unsupported syntax).
		$pos = 0;
		$tag = null;
		$preds = array();
		foreach ( $m as $tok ) {
			$at = strpos( $simple, $tok[0], $pos );
			if ( false === $at || $at !== $pos ) {
				return null; // unsupported characters in between
			}
			$pos += strlen( $tok[0] );
			if ( '' !== $tok[1] ) {
				if ( null !== $tag ) {
					return null;
				}
				$tag = $tok[1];
			} elseif ( '' !== $tok[2] ) {
				$preds[] = sprintf( "contains(concat(' ',normalize-space(@class),' '),' %s ')", $tok[2] );
			} elseif ( '' !== $tok[3] ) {
				$preds[] = sprintf( "@id='%s'", $tok[3] );
			} else {
				$attr_pred = self::attr_to_xpath( $tok[4] );
				if ( null === $attr_pred ) {
					return null;
				}
				$preds[] = $attr_pred;
			}
		}
		if ( '' !== substr( $simple, $pos ) ) {
			return null;
		}
		$seg = $tag ? strtolower( $tag ) : '*';
		if ( $preds ) {
			$seg .= '[' . implode( ' and ', $preds ) . ']';
		}
		return $seg;
	}

	/**
	 * @param string $attr e.g. "data-x", "href=/events/", "title^=Foo"
	 * @return string|null
	 */
	private static function attr_to_xpath( $attr ) {
		$attr = trim( $attr );
		if ( '' === $attr ) {
			return null;
		}
		if ( ! preg_match( '/^([-\w]+)\s*([$^*]?=)\s*(.*)$/', $attr, $m ) ) {
			return '@' . preg_replace( '/[^-\w]/', '', $attr );
		}
		$name = $m[1];
		$op = $m[2];
		$value = trim( $m[3] );
		if ( 1 === preg_match( '/^(["\'])(.*)\1$/s', $value, $vm ) ) {
			$value = $vm[2];
		}
		$q = self::xpath_quote( $value );
		switch ( $op ) {
			case '=':
				return sprintf( '@%s=%s', $name, $q );
			case '*=':
				return sprintf( 'contains(@%s,%s)', $name, $q );
			case '^=':
				return sprintf( 'starts-with(@%s,%s)', $name, $q );
			case '$=':
				// XPath 1.0 has no ends-with().
				return sprintf(
					'(substring(@%1$s, string-length(@%1$s) - string-length(%2$s) + 1) = %2$s or @%1$s=%2$s)',
					$name,
					$q
				);
		}
		return null;
	}

	/**
	 * Quote a value for an XPath 1.0 string literal.
	 *
	 * @param string $value
	 * @return string
	 */
	private static function xpath_quote( $value ) {
		$value = str_replace( "'", '', (string) $value );
		return "'" . $value . "'";
	}

	/**
	 * Trimmed text content of a node.
	 *
	 * @param DOMNode $node
	 * @return string
	 */
	public static function text( $node ) {
		if ( ! $node instanceof DOMNode ) {
			return '';
		}
		return trim( preg_replace( '/\s+/', ' ', $node->textContent ) );
	}
}
