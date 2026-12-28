<?php
/** Per-occurrence ownership of fields shared with the source calendar. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Edits {
	const META = LibreEvents_Storage::EXTRA . 'field_modes';
	const DATES = array( LibreEvents_Storage::META . 'start_local', LibreEvents_Storage::META . 'end_local', LibreEvents_Storage::META . 'start_ts', LibreEvents_Storage::META . 'end_ts', LibreEvents_Storage::META . 'tz', LibreEvents_Storage::META . 'all_day' );
	const TERMS = array( LibreEvents_Storage::VENUE, LibreEvents_Storage::ORGANIZER, LibreEvents_Storage::CATEGORY );

	public static function init() {
		// Gutenberg can save the post, terms and details in separate requests.
		add_action( 'post_updated', array( __CLASS__, 'post_changed' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'meta_changed' ), 10, 3 );
		add_action( 'added_term_relationship', array( __CLASS__, 'terms_changed' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( __CLASS__, 'terms_changed' ), 10, 3 );
	}

	public static function modes( $id ) {
		$modes = get_post_meta( $id, self::META, true );
		return is_array( $modes ) ? $modes : array();
	}

	private static function protect( $id, $field ) {
		if ( LibreEvents_Calendar_Importer::writing( $id ) || LibreEvents_Storage::EVENT !== get_post_type( $id ) || ! get_post_meta( $id, LibreEvents_Storage::META . 'hash', true ) ) {
			return;
		}
		$modes = self::modes( $id );
		if ( 'local' !== ( $modes[ $field ] ?? '' ) ) {
			$modes[ $field ] = 'local';
			update_post_meta( $id, self::META, $modes );
		}
	}

	public static function post_changed( $id, $after, $before ) {
		if ( LibreEvents_Storage::EVENT !== $after->post_type ) {
			return;
		}
		foreach ( array( 'post_title', 'post_content' ) as $field ) {
			if ( $after->$field !== $before->$field ) {
				self::protect( $id, $field );
			}
		}
	}

	public static function meta_changed( $meta_id, $id, $key ) {
		if ( in_array( $key, self::DATES, true ) ) {
			self::protect( $id, 'dates' );
		} elseif ( LibreEvents_Storage::META . 'url' === $key ) {
			self::protect( $id, 'url' );
		}
	}

	public static function terms_changed( $id, $term_ids, $taxonomy ) {
		if ( in_array( $taxonomy, self::TERMS, true ) ) {
			self::protect( $id, $taxonomy );
		}
	}

	/** Keep form submissions from undoing edits saved separately by the block editor. */
	public static function save_choices( $id, array $before, array $after ) {
		$modes = self::modes( $id );
		foreach ( self::labels() as $field => $label ) {
			if ( isset( $before[ $field ] ) === isset( $after[ $field ] ) ) {
				continue;
			}
			if ( isset( $after[ $field ] ) ) {
				$modes[ $field ] = 'local';
			} elseif ( 'local' === ( $modes[ $field ] ?? '' ) ) {
				$modes[ $field ] = 'restore';
			}
		}
		update_post_meta( $id, self::META, $modes );
	}

	public static function labels() {
		$labels = array(
			'dates'        => __( 'Dates and times', 'libreevents-calendar' ),
			'post_title'   => __( 'Title', 'libreevents-calendar' ),
			'post_content' => __( 'Description', 'libreevents-calendar' ),
			'url'          => __( 'Website', 'libreevents-calendar' ),
			LibreEvents_Storage::VENUE     => __( 'Venue', 'libreevents-calendar' ),
			LibreEvents_Storage::ORGANIZER => __( 'Organizer', 'libreevents-calendar' ),
			LibreEvents_Storage::CATEGORY => __( 'Categories', 'libreevents-calendar' ),
		);
		foreach ( self::TERMS as $taxonomy ) {
			if ( ! current_user_can( get_taxonomy( $taxonomy )->cap->assign_terms ) ) {
				unset( $labels[ $taxonomy ] );
			}
		}
		return $labels;
	}
}
