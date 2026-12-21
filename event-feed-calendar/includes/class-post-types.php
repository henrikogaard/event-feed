<?php
/**
 * Registers the Event Feed Calendar post type and taxonomies.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Event_Feed_Calendar_Post_Types {

	const PTYPE = 'ef_event';

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ), 5 );
	}

	public static function register() {
		$settings = Event_Feed_Calendar_Plugin::settings();
		$slug = ! empty( $settings['events_slug'] ) ? $settings['events_slug'] : 'events';

		register_post_type( self::PTYPE, array(
			'labels' => array(
				'name'               => __( 'Events', 'event-feed-calendar' ),
				'singular_name'     => __( 'Event', 'event-feed-calendar' ),
				'menu_name'         => __( 'Events', 'event-feed-calendar' ),
				'add_new_item'      => __( 'Add Event', 'event-feed-calendar' ),
				'edit_item'         => __( 'Edit Event', 'event-feed-calendar' ),
				'new_item'          => __( 'New Event', 'event-feed-calendar' ),
				'view_item'         => __( 'View Event', 'event-feed-calendar' ),
				'search_items'      => __( 'Search Events', 'event-feed-calendar' ),
				'not_found'         => __( 'No events found.', 'event-feed-calendar' ),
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
			add_rewrite_tag( '%efc_legacy_view%', '([^/]+)' );
			add_rewrite_rule( '^' . preg_quote( $slug, '#' ) . '/(liste|maned|i-dag)/?$', 'index.php?post_type=ef_event&efc_legacy_view=$matches[1]', 'top' );
		}

		register_taxonomy( 'ef_event_cat', self::PTYPE, array(
			'labels' => array(
				'name'          => __( 'Event Categories', 'event-feed-calendar' ),
				'singular_name' => __( 'Event Category', 'event-feed-calendar' ),
				'menu_name'     => __( 'Event Categories', 'event-feed-calendar' ),
			),
			'hierarchical'  => true,
			'public'        => true,
			'rewrite'       => array( 'slug' => 'event-categories', 'with_front' => false ),
			'show_in_rest'  => true,
		) );

		register_taxonomy( 'ef_venue', self::PTYPE, array(
			'labels' => array(
				'name'          => __( 'Venues', 'event-feed-calendar' ),
				'singular_name' => __( 'Venue', 'event-feed-calendar' ),
				'menu_name'     => __( 'Venues', 'event-feed-calendar' ),
			),
			'hierarchical' => false,
			'public'       => true,
			'rewrite'      => array( 'slug' => 'venues', 'with_front' => false ),
			'show_in_rest' => true,
		) );

		register_taxonomy( 'ef_organizer', self::PTYPE, array(
			'labels' => array(
				'name'          => __( 'Organizers', 'event-feed-calendar' ),
				'singular_name' => __( 'Organizer', 'event-feed-calendar' ),
				'menu_name'     => __( 'Organizers', 'event-feed-calendar' ),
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
