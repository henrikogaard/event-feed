<?php
/**
 * Shortcodes: [libreevents_calendar] and [libreevents_list].
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Shortcodes {

	public static function init() {
		add_shortcode( 'libreevents_calendar', array( __CLASS__, 'calendar' ) );
		add_shortcode( 'libreevents_list', array( __CLASS__, 'list' ) );
		if ( LIBREEVENTS_LEGACY_EVENTS ) {
			foreach ( array( 'event_calendar' => 'calendar', 'event_list' => 'list', 'eventlist' => 'list' ) as $tag => $method ) {
				if ( ! shortcode_exists( $tag ) ) {
					add_shortcode( $tag, array( __CLASS__, $method ) );
				}
			}
		}
	}

	/**
	 * [libreevents_calendar month="2026-12" cat="slug" venue="slug"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function calendar( $atts ) {
		LibreEvents_Calendar::enqueue_styles();
		$atts = shortcode_atts( array(
			'month' => '',
			'cat'   => '',
			'venue' => '',
		), $atts, 'libreevents_calendar' );

		$ym = LibreEvents_Calendar::query_text( 'efm', $atts['month'] );
		if ( '' === $ym ) {
			$ym = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' );
		}

		$base = get_permalink();
		if ( ! $base ) {
			$base = get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE );
		}

		$day = LibreEvents_Calendar::query_text( 'efday' );
		if ( LibreEvents_Calendar::day_range_ts( $day ) ) {
			$data = LibreEvents_Calendar::list_data( array(
				'mode' => 'day', 'ymd' => $day, 'cat' => $atts['cat'], 'venue' => $atts['venue'],
				'page' => absint( LibreEvents_Calendar::query_text( 'efp', 1 ) ),
			) );
			ob_start();
			LibreEvents_Calendar::list_markup( $data );
			printf( '<a href="%s">%s</a>', esc_url( add_query_arg( 'efm', substr( $day, 0, 7 ), $base ) ), esc_html__( 'Back to calendar', 'libreevents-calendar' ) );
			return ob_get_clean();
		}
		$data = LibreEvents_Calendar::month_data( $ym, array(
			'cat'      => $atts['cat'],
			'venue'    => $atts['venue'],
			'base_url' => $base,
		) );
		if ( null === $data ) {
			return '<div class="efc-error">Invalid month.</div>';
		}

		ob_start();
		LibreEvents_Calendar::grid_markup( $data );
		return ob_get_clean();
	}

	/**
	 * [libreevents_list limit="10" days="60" cat="slug" venue="slug" mode="upcoming"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function list( $atts, $content = null, $tag = 'libreevents_list' ) {
		LibreEvents_Calendar::enqueue_styles();
		$atts = shortcode_atts( array(
			'limit' => 10,
			'days'  => 'eventlist' === $tag ? 365 : 60,
			'cat'   => '',
			'venue' => '',
			'mode'  => 'upcoming',
		), $atts, 'libreevents_list' );

		$base = get_permalink();
		if ( ! $base ) {
			$base = get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE );
		}

		$data = LibreEvents_Calendar::list_data( array(
			'mode'     => 'upcoming' === $atts['mode'] ? 'upcoming' : 'month',
			'ym'       => ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' ),
			'days'     => (int) $atts['days'],
			'show_recent' => 'eventlist' === $tag,
			'page'     => absint( LibreEvents_Calendar::query_text( 'efp', 1 ) ),
			'per_page' => max( 1, (int) trim( $atts['limit'], '»«“”″' ) ),
			'cat'      => $atts['cat'],
			'venue'    => $atts['venue'],
			'base_url' => $base,
		) );

		ob_start();
		LibreEvents_Calendar::list_markup( $data );
		return ob_get_clean();
	}
}
