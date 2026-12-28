<?php
/**
 * Website and public Facebook sources, bundled only with the full plugin.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Web_Sources {

	public static function supports( $type ) {
		return in_array( $type, array( 'fb', 'html' ), true );
	}

	/**
	 * Parse a downloaded page. Previews make fewer event detail requests.
	 */
	public static function parse( array $feed, $body, array $opts, $preview ) {
		$warnings = array();
		$result = array(
			'error'         => null,
			'occurrences'   => array(),
			'calendar_name' => null,
			'truncated'     => false,
		);
		if ( 'fb' === $feed['type'] ) {
			$by_key = array();
			foreach ( LibreEvents_Calendar_Facebook::parse( $body, $opts, $warnings ) as $o ) {
				$by_key[ $o['key'] ] = $o;
			}
			$ids = LibreEvents_Calendar_Facebook::extract_event_ids( $body );
			$limit = $preview ? 8 : 40;
			$result['truncated'] = count( $ids ) > $limit;
			$ids = array_slice( $ids, 0, $limit );
			foreach ( $ids as $id ) {
				usleep( 150000 );
				$resp = LibreEvents_Calendar_Importer::fetch( 'https://www.facebook.com/events/' . $id . '/' );
				if ( is_wp_error( $resp ) ) {
					$result['truncated'] = true;
					continue;
				}
				$children = LibreEvents_Calendar_Facebook::parse( (string) wp_remote_retrieve_body( $resp ), $opts, $warnings );
				if ( ! $children ) {
					$result['truncated'] = true;
				}
				foreach ( $children as $o ) {
					$by_key[ $o['key'] ] = $o;
				}
			}
			$result['occurrences'] = array_values( $by_key );
			$result['truncated'] = $result['truncated'] || ! empty( $warnings );
			if ( empty( $result['occurrences'] ) ) {
				$result['error'] = self::facebook_dead_end( $body );
			}
			return $result;
		}

		$config = isset( $feed['config'] ) && is_array( $feed['config'] ) ? $feed['config'] : array();
		$result['occurrences'] = LibreEvents_Calendar_Scraper::parse( $body, $feed['url'], $config, $opts, $warnings );
		$result['truncated'] = ! empty( $warnings );
		if ( empty( $result['occurrences'] ) ) {
			$result['error'] = __( 'No events found. Pages with schema.org JSON-LD are supported automatically. For other pages, add a JSON selector configuration to the source line.', 'libreevents-calendar' );
		}
		return $result;
	}

	/**
	 * Human-readable explanation when a Facebook source yields nothing.
	 *
	 * @param string $body
	 * @return string
	 */
	private static function facebook_dead_end( $body ) {
		$lower = strtolower( (string) $body );
		$wall_markers = array( 'must log in', 'loginpage', 'log into facebook', 'you must be logged in', 'login to continue' );
		foreach ( $wall_markers as $marker ) {
			if ( false !== strpos( $lower, $marker ) ) {
				return __( 'Facebook requires a login to view this page. Use a public iCalendar feed instead.', 'libreevents-calendar' );
			}
		}
		return __( 'No public events found on that Facebook URL.', 'libreevents-calendar' );
	}

}
