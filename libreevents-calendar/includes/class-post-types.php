<?php
/**
 * Registers the LibreEvents Calendar post type and taxonomies.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Post_Types {

	const PTYPE = LibreEvents_Storage::EVENT;

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 5 );
	}

	public static function register() {
		$settings = LibreEvents_Calendar_Plugin::settings();
		$slug = ! empty( $settings['events_slug'] ) ? $settings['events_slug'] : 'events';

		register_post_type( self::PTYPE, array(
			'labels' => array(
				'name'               => __( 'Events', 'libreevents-calendar' ),
				'singular_name'     => __( 'Event', 'libreevents-calendar' ),
				'menu_name'         => __( 'Events', 'libreevents-calendar' ),
				'add_new_item'      => __( 'Add Event', 'libreevents-calendar' ),
				'edit_item'         => __( 'Edit Event', 'libreevents-calendar' ),
				'new_item'          => __( 'New Event', 'libreevents-calendar' ),
				'view_item'         => __( 'View Event', 'libreevents-calendar' ),
				'search_items'      => __( 'Search Events', 'libreevents-calendar' ),
				'not_found'         => __( 'No events found.', 'libreevents-calendar' ),
			),
			'public'        => true,
			'has_archive'   => $slug,
			'menu_position' => 20,
			'menu_icon'     => 'dashicons-calendar-alt',
			'supports'      => array( 'title', 'editor', 'excerpt', 'thumbnail', 'custom-fields', 'comments' ),
			'rewrite'       => array( 'slug' => $settings['single_slug'] ?: $slug, 'with_front' => false ),
			'show_in_rest'  => true,
		) );

		// Preserve the Norwegian archive links used by The Events Calendar.
		if ( 'nb_NO' === get_locale() && $settings['single_slug'] && $settings['single_slug'] !== $slug ) {
			add_rewrite_tag( '%libreevents_legacy_view%', '([^/]+)' );
			add_rewrite_rule( '^' . preg_quote( $slug, '#' ) . '/(liste|maned|i-dag)/?$', 'index.php?post_type=' . LibreEvents_Storage::EVENT . '&libreevents_legacy_view=$matches[1]', 'top' );
		}

		register_taxonomy( LibreEvents_Storage::CATEGORY, self::PTYPE, array(
			'labels' => array(
				'name'          => __( 'Event Categories', 'libreevents-calendar' ),
				'singular_name' => __( 'Event Category', 'libreevents-calendar' ),
				'menu_name'     => __( 'Event Categories', 'libreevents-calendar' ),
			),
			'hierarchical'  => true,
			'public'        => true,
			'rewrite'       => array( 'slug' => 'event-categories', 'with_front' => false ),
			'show_in_rest'  => true,
		) );

		register_taxonomy( LibreEvents_Storage::VENUE, self::PTYPE, array(
			'labels' => array(
				'name'          => __( 'Venues', 'libreevents-calendar' ),
				'singular_name' => __( 'Venue', 'libreevents-calendar' ),
				'menu_name'     => __( 'Venues', 'libreevents-calendar' ),
			),
			'hierarchical' => false,
			'public'       => true,
			'rewrite'      => array( 'slug' => 'venues', 'with_front' => false ),
			'show_in_rest' => true,
		) );

		register_taxonomy( LibreEvents_Storage::ORGANIZER, self::PTYPE, array(
			'labels' => array(
				'name'          => __( 'Organizers', 'libreevents-calendar' ),
				'singular_name' => __( 'Organizer', 'libreevents-calendar' ),
				'menu_name'     => __( 'Organizers', 'libreevents-calendar' ),
			),
			'hierarchical' => false,
			'public'       => true,
			'rewrite'      => array( 'slug' => 'organizers', 'with_front' => false ),
			'show_in_rest' => true,
		) );
	}

	/**
	 * Ensure all post types exist (used during activation before init hooks).
	 */
	public static function register_all() {
		if ( ! post_type_exists( self::PTYPE ) ) {
			self::register();
		}
	}
}
