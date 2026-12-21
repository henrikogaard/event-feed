<?php
/**
 * Shortcodes: [event_calendar] and [event_list].
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EFC_Shortcodes {

	public static function init() {
		add_shortcode( 'event_calendar', array( __CLASS__, 'calendar' ) );
		add_shortcode( 'event_list', array( __CLASS__, 'list' ) );
		if ( ! shortcode_exists( 'eventlist' ) ) {
			add_shortcode( 'eventlist', array( __CLASS__, 'list' ) );
		}
	}

	/**
	 * [event_calendar month="2026-12" cat="slug" venue="slug"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function calendar( $atts ) {
		EFC_Calendar::enqueue_styles();
		$atts = shortcode_atts( array(
			'month' => '',
			'cat'   => '',
			'venue' => '',
		), $atts, 'event_calendar' );

		$ym = EFC_Calendar::query_text( 'efm', $atts['month'] );
		if ( '' === $ym ) {
			$ym = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' );
		}

		$base = get_permalink();
		if ( ! $base ) {
			$base = get_post_type_archive_link( EFC_Post_Types::PTYPE );
		}

		$day = EFC_Calendar::query_text( 'efday' );
		if ( EFC_Calendar::day_range_ts( $day ) ) {
			$data = EFC_Calendar::list_data( array(
				'mode' => 'day', 'ymd' => $day, 'cat' => $atts['cat'], 'venue' => $atts['venue'],
				'page' => absint( EFC_Calendar::query_text( 'efp', 1 ) ),
			) );
			ob_start();
			EFC_Calendar::list_markup( $data );
			printf( '<a href="%s">%s</a>', esc_url( add_query_arg( 'efm', substr( $day, 0, 7 ), $base ) ), esc_html__( 'Back to calendar', 'event-feed-calendar' ) );
			return ob_get_clean();
		}
		$data = EFC_Calendar::month_data( $ym, array(
			'cat'      => $atts['cat'],
			'venue'    => $atts['venue'],
			'base_url' => $base,
		) );
		if ( null === $data ) {
			return '<div class="efc-error">Invalid month.</div>';
		}

		ob_start();
		EFC_Calendar::grid_markup( $data );
		return ob_get_clean();
	}

	/**
	 * [event_list limit="10" days="60" cat="slug" venue="slug" mode="upcoming"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function list( $atts, $content = null, $tag = 'event_list' ) {
		EFC_Calendar::enqueue_styles();
		$atts = shortcode_atts( array(
			'limit' => 10,
			'days'  => 'eventlist' === $tag ? 365 : 60,
			'cat'   => '',
			'venue' => '',
			'mode'  => 'upcoming',
		), $atts, 'event_list' );

		$base = get_permalink();
		if ( ! $base ) {
			$base = get_post_type_archive_link( EFC_Post_Types::PTYPE );
		}

		$data = EFC_Calendar::list_data( array(
			'mode'     => 'upcoming' === $atts['mode'] ? 'upcoming' : 'month',
			'ym'       => ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' ),
			'days'     => (int) $atts['days'],
			'show_recent' => 'eventlist' === $tag,
			'page'     => absint( EFC_Calendar::query_text( 'efp', 1 ) ),
			'per_page' => max( 1, (int) trim( $atts['limit'], '»«“”″' ) ),
			'cat'      => $atts['cat'],
			'venue'    => $atts['venue'],
			'base_url' => $base,
		) );

		ob_start();
		EFC_Calendar::list_markup( $data );
		return ob_get_clean();
	}
}
