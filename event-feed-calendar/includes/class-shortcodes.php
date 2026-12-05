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
	}

	/**
	 * [event_calendar month="2026-12" cat="slug" venue="slug"]
	 *
	 * @param array $atts
	 * @return string
	 */
	public static function calendar( $atts ) {
		$atts = shortcode_atts( array(
			'month' => '',
			'cat'   => '',
			'venue' => '',
		), $atts, 'event_calendar' );

		$settings = EFC_Plugin::settings();
		$ym = sanitize_text_field( $atts['month'] );
		if ( '' === $ym ) {
			$ym = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m' );
		}

		$base = get_permalink();
		if ( ! $base ) {
			$base = get_post_type_archive_link( EFC_Post_Types::PTYPE );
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
	public static function list( $atts ) {
		$atts = shortcode_atts( array(
			'limit' => 10,
			'days'  => 60,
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
			'per_page' => (int) $atts['limit'],
			'cat'      => $atts['cat'],
			'venue'    => $atts['venue'],
			'base_url' => $base,
		) );

		ob_start();
		EFC_Calendar::list_markup( $data );
		return ob_get_clean();
	}
}
