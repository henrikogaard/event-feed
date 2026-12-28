<?php
/**
 * Generic website scraper: turns an HTML page into event occurrences.
 *
 * Two modes:
 *  1. Auto (no "item" config): extracts schema.org Event JSON-LD blocks.
 *     Thousands of event sites emit these for search engines.
 *  2. Custom selectors via a JSON config on the source line:
 *     {"item":".event","title":"h3 a","start":".start@datetime","end":".end",
 *      "location":".loc","description":".desc","link":"a","all_day":true,
 *      "tz":"Europe/Stockholm"}
 *     Selectors support a "@attr" suffix to read an attribute instead of
 *     text (e.g. ".start@datetime" for <time datetime="...">).
 *
 * Pure PHP, no WordPress dependencies - unit tested from the CLI.
 */

final class LibreEvents_Calendar_Scraper {

	/**
	 * Parse an HTML page into event occurrences.
	 *
	 * @param string     $html
	 * @param string     $source_url Base URL for relative links.
	 * @param array      $config     Selector config (empty = JSON-LD mode).
	 * @param array      $opts       { default_tz, now }
	 * @param string[]   $warnings   Written back.
	 * @return array Occurrences in the ICS-parser payload shape.
	 */
	public static function parse( $html, $source_url, array $config = array(), array $opts = array(), array &$warnings = array() ) {
		$default_tz = isset( $opts['default_tz'] ) && $opts['default_tz'] instanceof DateTimeZone ? $opts['default_tz'] : new DateTimeZone( 'UTC' );
		$now = isset( $opts['now'] ) && $opts['now'] instanceof DateTimeImmutable ? $opts['now'] : new DateTimeImmutable( 'now', $default_tz );

		if ( empty( $config['item'] ) ) {
			return self::parse_jsonld( $html, $source_url, $default_tz, $now, $warnings );
		}
		return self::parse_selectors( $html, $source_url, $config, $default_tz, $now, $warnings );
	}

	/**
	 * JSON-LD auto mode.
	 *
	 * @param string           $html
	 * @param string           $source_url
	 * @param DateTimeZone     $default_tz
	 * @param DateTimeImmutable $now
	 * @param string[]         $warnings
	 * @return array
	 */
	private static function parse_jsonld( $html, $source_url, DateTimeZone $default_tz, DateTimeImmutable $now, array &$warnings ) {
		$occurrences = array();
		$series = 'site-' . md5( $source_url );

		if ( ! preg_match_all( '#<script[^>]*type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', (string) $html, $blocks ) ) {
			$warnings[] = 'No JSON-LD blocks found on ' . $source_url . '.';
			return $occurrences;
		}

		$found = array();
		foreach ( $blocks[1] as $block ) {
			$block = trim( html_entity_decode( $block, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' === $block ) {
				continue;
			}
			$decoded = json_decode( $block, true );
			if ( ! is_array( $decoded ) ) {
				$decoded = self::json_repair( $block );
			}
			if ( ! is_array( $decoded ) ) {
				$warnings[] = 'A JSON-LD block on ' . $source_url . ' could not be parsed.';
				continue;
			}
			self::collect_jsonld_events( $decoded, $found );
		}

		foreach ( $found as $ev ) {
			$occ = self::jsonld_to_occurrence( $ev, $series, $default_tz, $warnings );
			if ( null !== $occ ) {
				$occurrences[] = $occ;
			}
		}
		return $occurrences;
	}

	/**
	 * Repair the most common JSON-LD defect: trailing commas.
	 *
	 * @param string $block
	 * @return array|null
	 */
	private static function json_repair( $block ) {
		$clean = preg_replace( '/,\s*([\]}])/', '$1', $block );
		if ( null === $clean || $clean === $block ) {
			return null;
		}
		$decoded = json_decode( $clean, true );
		return is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Recursive walk collecting schema.org Event nodes.
	 *
	 * @param array   $node
	 * @param array   $found
	 * @param int     $depth
	 */
	private static function collect_jsonld_events( $node, array &$found, $depth = 0 ) {
		if ( ! is_array( $node ) || $depth > 20 ) {
			return;
		}
		if ( self::is_jsonld_event( $node ) ) {
			$found[] = $node;
		}
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				self::collect_jsonld_events( $value, $found, $depth + 1 );
			}
		}
	}

	/**
	 * @param array $node
	 * @return bool
	 */
	private static function is_jsonld_event( array $node ) {
		$types = array();
		if ( isset( $node['@type'] ) ) {
			$types = is_array( $node['@type'] ) ? $node['@type'] : array( $node['@type'] );
		}
		foreach ( $types as $type ) {
			$type = strtolower( trim( (string) $type ) );
			$is_event = false !== strpos( $type, 'event' ) && 'eventvenue' !== $type && 'eventreservation' !== $type && false === strpos( $type, 'reservation' );
			if ( $is_event ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @param array        $ev
	 * @param string       $series
	 * @param DateTimeZone $default_tz
	 * @param string[]     $warnings
	 * @return array|null
	 */
	private static function jsonld_to_occurrence( array $ev, $series, DateTimeZone $default_tz, array &$warnings ) {
		$name = isset( $ev['name'] ) && is_string( $ev['name'] ) ? trim( $ev['name'] ) : '';
		$start_raw = isset( $ev['startDate'] ) ? (string) $ev['startDate'] : '';
		if ( '' === $name || '' === $start_raw ) {
			$warnings[] = 'Skipped a JSON-LD event without name or startDate.';
			return null;
		}

		$start = LibreEvents_Calendar_Dates::parse( $start_raw, $default_tz );
		if ( null === $start ) {
			$warnings[] = 'Could not parse startDate "' . $start_raw . '" for "' . $name . '".';
			return null;
		}

		// ISO strings that carry only an offset: anchor to the default tz
		// so DST-stable display is possible.
		$tz = $start->getTimezone();
		$tzid = $tz->getName();
		if ( preg_match( '/^[+-]/', $tzid ) || 'UTC' === substr( $tzid, 0, 3 ) && false === strpos( $tzid, '/' ) ) {
			$start = $start->setTimezone( $default_tz );
			$tz = $default_tz;
			$tzid = $default_tz->getName();
		}

		$all_day = false === stripos( $start_raw, 't' ) && preg_match( '/^\d{4}-\d{2}-\d{2}$/', trim( $start_raw ) );
		$end_raw = isset( $ev['endDate'] ) ? (string) $ev['endDate'] : '';
		$end = '' !== $end_raw ? LibreEvents_Calendar_Dates::parse( $end_raw, $default_tz ) : null;
		if ( null === $end ) {
			$end = $all_day ? $start->modify( '+1 day' ) : $start;
		}
		if ( $all_day ) {
			$start = $start->setTime( 0, 0, 0 );
			$end_day = $end->setTime( 0, 0, 0 );
			// Date-only values are exclusive ends (schema.org convention).
			$end = $end_day <= $start ? $start->modify( '+1 day' ) : $end_day;
		}

		// Location: {"@type":"Place","name":...,"address":{...}|"..."}
		$image = $ev['image'] ?? '';
		if ( is_array( $image ) ) {
			$image = $image[0] ?? $image;
		}
		if ( is_array( $image ) ) {
			$image = $image['url'] ?? $image['contentUrl'] ?? '';
		}
		$location = '';
		if ( isset( $ev['location'] ) ) {
			$loc = $ev['location'];
			if ( is_string( $loc ) ) {
				$location = $loc;
			} elseif ( is_array( $loc ) ) {
				$parts = array();
				if ( ! empty( $loc['name'] ) ) {
					$parts[] = (string) $loc['name'];
				}
				$addr = array();
				if ( isset( $loc['address'] ) ) {
					if ( is_string( $loc['address'] ) ) {
						$addr = array( $loc['address'] );
					} elseif ( is_array( $loc['address'] ) ) {
						foreach ( array( 'streetAddress', 'addressLocality', 'postalCode', 'addressRegion' ) as $field ) {
							if ( ! empty( $loc['address'][ $field ] ) ) {
								$addr[] = (string) $loc['address'][ $field ];
							}
						}
					}
				}
				$addr_str = trim( implode( ' ', array_filter( $addr ) ) );
				if ( '' !== $addr_str && ! in_array( $addr_str, $parts, true ) ) {
					$parts[] = $addr_str;
				}
				$location = trim( implode( ', ', $parts ) );
			}
		}

		$description = '';
		if ( isset( $ev['description'] ) ) {
			$description = is_array( $ev['description'] ) && isset( $ev['description']['text'] )
				? (string) $ev['description']['text']
				: ( is_string( $ev['description'] ) ? $ev['description'] : '' );
		}
		$url = isset( $ev['url'] ) && is_string( $ev['url'] ) ? trim( $ev['url'] ) : '';

		$uid = 'ld-' . md5( $name . '|' . $start->format( 'Y-m-d H:i' ) );
		return array(
			'series'           => $series,
			'key'              => $uid . '@' . $start->getTimestamp(),
			'key_ts'           => $start->getTimestamp(),
			'cancelled'        => false,
			'standalone'       => true,
			'all_day'          => $all_day,
			'tz'               => $tz,
			'tzid'             => $tzid,
			'start'            => $start,
			'end'              => $end,
			'summary'          => $name,
			'description'      => $description,
			'description_html' => null,
			'location'         => $location,
			'url'              => $url,
			'image'            => is_string( $image ) && 0 === stripos( $image, 'https://' ) ? $image : '',
			'geo'              => null,
			'organizer'        => null,
			'status'           => 'CONFIRMED',
		);
	}

	/**
	 * Custom selector mode.
	 *
	 * @param string           $html
	 * @param string           $source_url
	 * @param array            $config
	 * @param DateTimeZone     $default_tz
	 * @param DateTimeImmutable $now
	 * @param string[]         $warnings
	 * @return array
	 */
	private static function parse_selectors( $html, $source_url, array $config, DateTimeZone $default_tz, DateTimeImmutable $now, array &$warnings ) {
		$occurrences = array();
		$series = 'site-' . md5( $source_url );

		$tz = $default_tz;
		if ( ! empty( $config['tz'] ) ) {
			try {
				$tz = new DateTimeZone( (string) $config['tz'] );
			} catch ( Exception $e ) {
				$warnings[] = 'Unknown timezone "' . (string) $config['tz'] . '" in source config; using the default.';
			}
		}

		$items = LibreEvents_Calendar_DOM::query( $html, (string) $config['item'] );
		if ( empty( $items ) ) {
			$warnings[] = 'No elements matched the "item" selector on ' . $source_url . '.';
			return $occurrences;
		}

		$all_day_mode = ! empty( $config['all_day'] ) && ! is_string( $config['all_day'] );

		foreach ( $items as $item ) {
			$title = self::field( $item, isset( $config['title'] ) ? (string) $config['title'] : '' );
			if ( '' === $title ) {
				$title = LibreEvents_Calendar_DOM::text( $item );
			}
			if ( '' === $title ) {
				continue;
			}

			$start_raw = self::field( $item, isset( $config['start'] ) ? (string) $config['start'] : '' );
			if ( '' === $start_raw ) {
				$warnings[] = 'Skipped "' . $title . '": no start date matched.';
				continue;
			}
			$time_raw = self::field( $item, isset( $config['time'] ) ? (string) $config['time'] : '' );
			if ( '' !== $time_raw ) {
				$start_raw .= ' ' . $time_raw;
			}
			$start = LibreEvents_Calendar_Dates::parse( $start_raw, $tz, $now );
			if ( null === $start ) {
				$warnings[] = 'Could not parse the start "' . $start_raw . '" for "' . $title . '".';
				continue;
			}

			$all_day = $all_day_mode;
			if ( isset( $config['all_day'] ) && is_string( $config['all_day'] ) && '' !== $config['all_day'] ) {
				$all_day = count( LibreEvents_Calendar_DOM::query( $item, $config['all_day'] ) ) > 0;
			}

			$end_raw = self::field( $item, isset( $config['end'] ) ? (string) $config['end'] : '' );
			$end = '' !== $end_raw ? LibreEvents_Calendar_Dates::parse( $end_raw, $tz, $now ) : null;
			if ( $all_day ) {
				$start = $start->setTime( 0, 0, 0 );
				$end_day = ( null === $end ? $start : $end->setTime( 0, 0, 0 ) );
				// All-day ends land on the following midnight (exclusive).
				$end = $end_day <= $start ? $start->modify( '+1 day' ) : $end_day;
			} elseif ( null === $end || $end < $start ) {
				$end = $start;
			}

			$location = self::field( $item, isset( $config['location'] ) ? (string) $config['location'] : '' );
			$description = self::field( $item, isset( $config['description'] ) ? (string) $config['description'] : '' );

			$link = '';
			$link_spec = isset( $config['link'] ) ? (string) $config['link'] : 'a@href';
			$nodes = LibreEvents_Calendar_DOM::query( $item, self::selector_part( $link_spec ) );
			if ( ! empty( $nodes ) ) {
				$href = $nodes[0]->getAttribute( 'href' );
				if ( '' === $href ) {
					$href = LibreEvents_Calendar_DOM::text( $nodes[0] );
				}
				if ( '' !== $href ) {
					$link = self::absolute_url( $href, $source_url );
				}
			}

			$uid = 'ld-' . md5( $title . '|' . $start->format( 'Y-m-d H:i' ) );
			$occurrences[] = array(
				'series'           => $series,
				'key'              => $uid . '@' . $start->getTimestamp(),
				'key_ts'           => $start->getTimestamp(),
				'cancelled'        => false,
				'standalone'       => true,
				'all_day'          => $all_day,
				'tz'               => $tz,
				'tzid'             => $tz->getName(),
				'start'            => $start,
				'end'              => $end,
				'summary'          => $title,
				'description'      => $description,
				'description_html' => null,
				'location'         => $location,
				'url'              => $link,
				'geo'              => null,
				'organizer'        => null,
				'status'           => 'CONFIRMED',
			);
		}
		return $occurrences;
	}

	/**
	 * Read a field from an item node: "selector@attr" or "selector".
	 *
	 * @param DOMElement $item
	 * @param string     $spec
	 * @return string
	 */
	private static function field( $item, $spec ) {
		$spec = trim( (string) $spec );
		if ( '' === $spec ) {
			return '';
		}
		$nodes = LibreEvents_Calendar_DOM::query( $item, self::selector_part( $spec ) );
		if ( empty( $nodes ) ) {
			return '';
		}
		$attr = self::attr_part( $spec );
		if ( '' !== $attr ) {
			$value = trim( $nodes[0]->getAttribute( $attr ) );
			// Fall back to the element text when the attribute is missing.
			return '' !== $value ? $value : LibreEvents_Calendar_DOM::text( $nodes[0] );
		}
		return LibreEvents_Calendar_DOM::text( $nodes[0] );
	}

	/**
	 * @param string $spec
	 * @return string
	 */
	private static function selector_part( $spec ) {
		$at = strrpos( $spec, '@' );
		return false === $at ? $spec : trim( substr( $spec, 0, $at ) );
	}

	/**
	 * @param string $spec
	 * @return string
	 */
	private static function attr_part( $spec ) {
		$at = strrpos( $spec, '@' );
		return false === $at ? '' : trim( substr( $spec, $at + 1 ) );
	}

	/**
	 * Resolve a possibly relative URL against the source page.
	 *
	 * @param string $href
	 * @param string $base
	 * @return string
	 */
	private static function absolute_url( $href, $base ) {
		$href = trim( $href );
		if ( '' === $href ) {
			return '';
		}
		if ( preg_match( '#^(https?:)?//#i', $href ) ) {
			return 0 === strpos( $href, '//' ) ? 'https:' . $href : $href;
		}
		if ( ! preg_match( '#^https?://#i', $base ) ) {
			return $href;
		}
		$parsed = parse_url( $base );
		$origin = $parsed['scheme'] . '://' . $parsed['host'] . ( isset( $parsed['port'] ) ? ':' . $parsed['port'] : '' );
		if ( 0 === strpos( $href, '/' ) ) {
			return $origin . $href;
		}
		$path = isset( $parsed['path'] ) ? preg_replace( '#/[^/]*$#', '/', $parsed['path'] ) : '/';
		return $origin . $path . $href;
	}
}
