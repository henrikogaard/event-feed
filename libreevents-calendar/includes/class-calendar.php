<?php
/**
 * Public calendar layer: queries, display data preparation and markup
 * builders. Templates in templates/ are thin wrappers around these methods,
 * and shortcodes call the same builders so all output stays consistent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar {

	public static function init() {
		add_action( 'parse_request', array( __CLASS__, 'serve_subscription' ), 0 );
		add_action( 'save_post_' . LibreEvents_Storage::EVENT, array( __CLASS__, 'advance_revision' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'template_include', array( __CLASS__, 'template_include' ) );
		add_action( 'admin_post_libreevents_event_ics', array( __CLASS__, 'event_ics' ) );
		add_action( 'admin_post_nopriv_libreevents_event_ics', array( __CLASS__, 'event_ics' ) );
		if ( LIBREEVENTS_LEGACY_EVENTS ) {
			add_action( 'admin_post_efc_event_ics', array( __CLASS__, 'event_ics' ) );
			add_action( 'admin_post_nopriv_efc_event_ics', array( __CLASS__, 'event_ics' ) );
		}
	}

	// Public calendar filters and downloads are read-only, including on cached pages.
	public static function query_text( $key, $default = '' ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- No state changes.
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : $default;
	}

	public static function enqueue() {
		$post = get_post();
		if ( is_singular( LibreEvents_Calendar_Post_Types::PTYPE ) || is_post_type_archive( LibreEvents_Calendar_Post_Types::PTYPE )
			|| is_tax( array( LibreEvents_Storage::CATEGORY, LibreEvents_Storage::VENUE, LibreEvents_Storage::ORGANIZER ) ) || is_active_widget( false, false, LibreEvents_Storage::WIDGET )
			|| ( $post && ( has_shortcode( $post->post_content, 'libreevents_calendar' ) || has_shortcode( $post->post_content, 'libreevents_list' )
				|| ( LIBREEVENTS_LEGACY_EVENTS && ( has_shortcode( $post->post_content, 'event_calendar' ) || has_shortcode( $post->post_content, 'event_list' ) || has_shortcode( $post->post_content, 'eventlist' ) ) ) ) ) ) {
			self::enqueue_styles();
		}
	}

	public static function enqueue_styles() {
		wp_enqueue_style( 'libreevents-calendar', plugins_url( 'assets/calendar.css', LIBREEVENTS_CALENDAR_PLUGIN_FILE ), array(), filemtime( LIBREEVENTS_CALENDAR_PATH . 'assets/calendar.css' ) );
	}

	/**
	 * Route archive/single/tax requests to the plugin templates.
	 *
	 * @param string $template
	 * @return string
	 */
	public static function template_include( $template ) {
		if ( is_singular( LibreEvents_Calendar_Post_Types::PTYPE ) ) {
			return self::locate( 'single-event.php' );
		}
		if ( is_post_type_archive( LibreEvents_Calendar_Post_Types::PTYPE ) || is_tax( array( LibreEvents_Storage::CATEGORY, LibreEvents_Storage::VENUE, LibreEvents_Storage::ORGANIZER ) ) ) {
			return self::locate( 'archive.php' );
		}
		return $template;
	}

	/**
	 * Theme-aware template lookup.
	 *
	 * @param string $template
	 * @return string
	 */
	public static function locate( $template ) {
		$theme = trailingslashit( get_stylesheet_directory() ) . 'libreevents-calendar/' . $template;
		if ( file_exists( $theme ) ) {
			return $theme;
		}
		$theme = trailingslashit( get_stylesheet_directory() ) . 'event-feed-calendar/' . $template;
		if ( LIBREEVENTS_LEGACY_EVENTS && file_exists( $theme ) ) {
			// Only load old symbols when using an existing theme override.
			$legacy = array(
				'Event_Feed_Calendar'            => self::class,
				'Event_Feed_Calendar_Plugin'     => LibreEvents_Calendar_Plugin::class,
				'Event_Feed_Calendar_Post_Types' => LibreEvents_Calendar_Post_Types::class,
				'Event_Feed_Calendar_Hub'        => LibreEvents_Calendar_Hub::class,
				'EFC_Calendar'   => self::class,
				'EFC_Plugin'     => LibreEvents_Calendar_Plugin::class,
				'EFC_Post_Types' => LibreEvents_Calendar_Post_Types::class,
				'EFC_Hub'        => LibreEvents_Calendar_Hub::class,
			);
			foreach ( $legacy as $name => $class ) {
				if ( ! class_exists( $name, false ) ) {
					class_alias( $class, $name );
				}
			}
			$paths = array(
				'EVENT_FEED_CALENDAR_PATH'        => LIBREEVENTS_CALENDAR_PATH,
				'EVENT_FEED_CALENDAR_PLUGIN_FILE' => LIBREEVENTS_CALENDAR_PLUGIN_FILE,
				'EFC_PATH'                        => LIBREEVENTS_CALENDAR_PATH,
				'EFC_PLUGIN_FILE'                 => LIBREEVENTS_CALENDAR_PLUGIN_FILE,
			);
			foreach ( $paths as $name => $path ) {
				if ( ! defined( $name ) ) {
					define( $name, $path );
				}
			}
			if ( 'nb_NO' === determine_locale() && ! is_textdomain_loaded( 'event-feed-calendar' ) ) {
				load_textdomain( 'event-feed-calendar', LIBREEVENTS_CALENDAR_PATH . 'languages/libreevents-calendar-nb_NO.mo' );
			}
			if ( get_query_var( 'libreevents_legacy_view' ) ) {
				set_query_var( 'efc_legacy_view', get_query_var( 'libreevents_legacy_view' ) );
			}
			return $theme;
		}
		return LIBREEVENTS_CALENDAR_PATH . 'templates/' . $template;
	}

	/**
	 * Timestamp bounds of a local month in the site timezone.
	 *
	 * @param string $ym "YYYY-MM".
	 * @return array|null [start_ts, end_ts]
	 */
	public static function month_range_ts( $ym ) {
		if ( ! preg_match( '/^(20\d{2})-(0[1-9]|1[0-2])$/', $ym ) ) {
			return null;
		}
		$tz = wp_timezone();
		$first = new DateTimeImmutable( $ym . '-01 00:00:00', $tz );
		$next  = $first->modify( '+1 month' );
		return array( $first->getTimestamp(), $next->getTimestamp() - 1 );
	}

	/**
	 * Timestamp bounds of a local day in the site timezone.
	 *
	 * @param string $ymd "YYYY-MM-DD".
	 * @return array|null [start_ts, end_ts]
	 */
	public static function day_range_ts( $ymd ) {
		if ( ! is_string( $ymd ) || ! preg_match( '/^(20\d{2})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $ymd, $parts ) || ! checkdate( $parts[2], $parts[3], $parts[1] ) ) {
			return null;
		}
		$tz = wp_timezone();
		$day = new DateTimeImmutable( $ymd . ' 00:00:00', $tz );
		return array( $day->getTimestamp(), $day->modify( '+1 day' )->getTimestamp() - 1 );
	}

	/**
	 * Build a tax_query for category/venue slugs.
	 *
	 * @param string $cat_slug
	 * @param string $venue_slug
	 * @return array
	 */
	private static function tax_query( $cat_slug = '', $venue_slug = '', $organizer = '' ) {
		$q = array();
		if ( $cat_slug ) {
			$q[] = array( 'taxonomy' => LibreEvents_Storage::CATEGORY, 'field' => 'slug', 'terms' => sanitize_title( $cat_slug ) );
		}
		if ( $venue_slug ) {
			$q[] = array( 'taxonomy' => LibreEvents_Storage::VENUE, 'field' => 'slug', 'terms' => sanitize_title( $venue_slug ) );
		}
		if ( $organizer ) {
			$q[] = array( 'taxonomy' => LibreEvents_Storage::ORGANIZER, 'field' => 'slug', 'terms' => sanitize_title( $organizer ) );
		}
		return $q ? array_merge( array( 'relation' => 'AND' ), $q ) : array();
	}

	/**
	 * Events overlapping a timestamp range.
	 *
	 * @param int   $start_ts
	 * @param int   $end_ts
	 * @param array $tax
	 * @param int   $limit
	 * @param int   $offset
	 * @param bool  $future_only
	 * @return int[] Post ids.
	 */
	public static function range_query( $start_ts, $end_ts, array $tax = array(), $limit = 0, $offset = 0, $future_only = false, $search = '', $kind = '' ) {
		$args = array(
			'post_type'              => LibreEvents_Calendar_Post_Types::PTYPE,
			'post_status'            => 'publish',
			'has_password'           => false,
			'posts_per_page'         => $limit > 0 ? (int) $limit : 500,
			'offset'                 => (int) $offset,
			'fields'                 => 'ids',
			'orderby'                => 'meta_value_num',
			'meta_key'               => LibreEvents_Storage::META . 'start_ts',
			'order'                  => 'ASC',
			'no_found_rows'          => false,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => true,
			'meta_query'             => array(
				'relation' => 'AND',
				array( 'key' => LibreEvents_Storage::META . 'start_ts', 'value' => (int) $end_ts, 'compare' => '<=', 'type' => 'NUMERIC' ),
				array( 'key' => LibreEvents_Storage::META . 'end_ts', 'value' => (int) $start_ts, 'compare' => '>=', 'type' => 'NUMERIC' ),
			),
			'suppress_filters'       => false,
		);
		if ( $future_only ) {
			$args['meta_query'][] = array( 'key' => LibreEvents_Storage::META . 'end_ts', 'value' => (int) $start_ts, 'compare' => '>=', 'type' => 'NUMERIC' );
		}
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		if ( $tax ) {
			$args['tax_query'] = $tax;
		}
		self::restrict_kind( $args, $kind );
		$q = new WP_Query( $args );
		return array_map( 'intval', $q->posts );
	}

	public static function matches_kind( $title, $slugs, $filter ) {
		$terms_to_match = array_map( 'sanitize_title', array_merge( array( $filter['label'] ), $filter['words'] ) );
		$pattern = '/(?:' . implode( '|', array_map( static function ( $term ) {
			return preg_quote( $term, '/' );
		}, $filter['words'] ) ) . ')/iu';
		return array_intersect( $terms_to_match, $slugs ) || preg_match( $pattern, $title );
	}

	// Match existing titles and categories without rewriting migrated or imported taxonomy.
	private static function restrict_kind( &$query, $kind ) {
		if ( ! $kind ) {
			return;
		}
		$filter = LibreEvents_Calendar_Plugin::filters()[ $kind ] ?? null;
		if ( ! $filter ) {
			return;
		}
		$posts = get_posts( array(
			'post_type' => LibreEvents_Calendar_Post_Types::PTYPE, 'post_status' => 'publish', 'has_password' => false,
			'numberposts' => -1, 'update_post_meta_cache' => false,
		) );
		$ids = array();
		foreach ( $posts as $post ) {
			$terms = get_the_terms( $post, LibreEvents_Storage::CATEGORY );
			$slugs = is_array( $terms ) ? wp_list_pluck( $terms, 'slug' ) : array();
			if ( self::matches_kind( $post->post_title, $slugs, $filter ) ) {
				$ids[] = $post->ID;
			}
		}
		$query['post__in'] = $ids ?: array( 0 );
	}

	/**
	 * Fully prepared month grid data for templates/shortcodes.
	 *
	 * @param string $ym      "YYYY-MM".
	 * @param array  $args    { cat, venue, base_url }
	 * @return array|null
	 */
	public static function month_data( $ym, array $args = array() ) {
		$settings = LibreEvents_Calendar_Plugin::settings();
		$range = self::month_range_ts( $ym );
		if ( null === $range ) {
			return null;
		}
		$base_url = ! empty( $args['base_url'] ) ? $args['base_url'] : self::archive_url();
		$tax = self::tax_query( isset( $args['cat'] ) ? $args['cat'] : '', $args['venue'] ?? '', $args['organizer'] ?? '' );

		$ids = self::range_query( $range[0], $range[1], $tax, 0, 0, false, $args['search'] ?? '', $args['kind'] ?? '' );
		$events = array();
		foreach ( $ids as $id ) {
			$s = (string) get_post_meta( $id, LibreEvents_Storage::META . 'start_local', true );
			$e = (string) get_post_meta( $id, LibreEvents_Storage::META . 'end_local', true );
			if ( '' === $s ) {
				continue;
			}
			$events[] = array(
				'id'     => $id,
				'title'  => get_the_title( $id ),
				'url'    => get_permalink( $id ),
				's'      => $s,
				'e'      => '' !== $e ? $e : $s,
				'allday' => '1' === get_post_meta( $id, LibreEvents_Storage::META . 'all_day', true ),
				'time'   => '',
			);
		}
		usort( $events, function ( $a, $b ) {
			return strcmp( $a['s'], $b['s'] );
		} );

		$grid = LibreEvents_Calendar_Grid::build_month( $ym, (int) $settings['week_start'], $events );
		if ( null === $grid ) {
			return null;
		}

		// Resolve indices into display items and day links.
		$today = ( new DateTimeImmutable( 'now', wp_timezone() ) )->format( 'Y-m-d' );
		$today_month = substr( $today, 0, 7 );
		foreach ( $grid['weeks'] as &$week ) {
			foreach ( $week as &$cell ) {
				$cell['today'] = ( $cell['ymd'] === $today );
				$cell['day_url'] = add_query_arg( array( 'efview' => 'list', 'efday' => $cell['ymd'] ), $base_url );
				$cell['items'] = array();
				foreach ( array_slice( $cell['events'], 0, 3 ) as $idx ) {
					if ( isset( $events[ $idx ] ) ) {
						$ev = $events[ $idx ];
						$ev['time'] = $ev['allday'] ? '' : self::format_dt( $ev['s'], (string) get_post_meta( $ev['id'], LibreEvents_Storage::META . 'tz', true ), 'H:i' );
						$cell['items'][] = $ev;
					}
				}
				$cell['more'] = count( $cell['events'] ) - 3;
			}
		}
		unset( $week, $cell );

		$title_dt = DateTimeImmutable::createFromFormat( '!Y-m', $ym );
		return array(
			'grid'      => $grid,
			'title'     => wp_date( 'F Y', $title_dt ? $title_dt->getTimestamp() : time() ),
			'prev_url'  => add_query_arg( array( 'efm' => $grid['prev'], 'efview' => 'grid' ), $base_url ),
			'next_url'  => add_query_arg( array( 'efm' => $grid['next'], 'efview' => 'grid' ), $base_url ),
			'today_url' => add_query_arg( array( 'efm' => $today_month, 'efview' => 'grid' ), $base_url ),
			'view'      => 'grid',
		);
	}

	/**
	 * Prepared list data (upcoming, month or single-day lists).
	 *
	 * @param array $args {
	 *   mode: upcoming|month|day, ym, ymd, days, page, per_page, cat, venue, base_url
	 * }
	 * @return array
	 */
	public static function list_data( array $args = array() ) {
		$settings = LibreEvents_Calendar_Plugin::settings();
		$mode     = isset( $args['mode'] ) ? $args['mode'] : 'upcoming';
		$per_page = ! empty( $args['per_page'] ) ? max( 1, (int) $args['per_page'] ) : max( 1, (int) $settings['list_per_page'] );
		$page     = isset( $args['page'] ) ? max( 1, (int) $args['page'] ) : 1;
		$base_url = ! empty( $args['base_url'] ) ? $args['base_url'] : self::archive_url();
		$tax = self::tax_query( isset( $args['cat'] ) ? $args['cat'] : '', $args['venue'] ?? '', $args['organizer'] ?? '' );

		$now = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->getTimestamp();
		$title = '';
		$found = 0;

		if ( 'day' === $mode && ( empty( $args['ymd'] ) || ! self::day_range_ts( $args['ymd'] ) ) ) {
			$mode = 'upcoming';
		}

		if ( 'day' === $mode ) {
			$range = self::day_range_ts( $args['ymd'] );
			$ids = $range ? self::range_query( $range[0], $range[1], $tax, 2000, 0, false, $args['search'] ?? '', $args['kind'] ?? '' ) : array();
			// Precise filter: the event must actually cover this local date.
			$filtered = array();
			foreach ( $ids as $id ) {
				$s = (string) get_post_meta( $id, LibreEvents_Storage::META . 'start_local', true );
				$e = (string) get_post_meta( $id, LibreEvents_Storage::META . 'end_local', true );
				$allday = '1' === get_post_meta( $id, LibreEvents_Storage::META . 'all_day', true );
				if ( LibreEvents_Calendar_Grid::covers_date( $s, $e, $allday, $args['ymd'] ) ) {
					$filtered[] = $id;
				}
			}
			$title = wp_date( 'l j F Y', ( new DateTimeImmutable( $args['ymd'], wp_timezone() ) )->getTimestamp() );
			$ids = $filtered;
			$paginated = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
			$found = count( $ids );
		} elseif ( 'past' === $mode ) {
			$query = array(
				'post_type' => LibreEvents_Calendar_Post_Types::PTYPE, 'post_status' => 'publish', 'has_password' => false,
				'fields' => 'ids', 'posts_per_page' => $per_page, 'paged' => $page,
				'orderby' => array( 'meta_value_num' => 'DESC', 'ID' => 'DESC' ),
				'meta_key' => LibreEvents_Storage::META . 'end_ts', 'meta_compare' => '<', 'meta_value' => $now, 'meta_type' => 'NUMERIC',
				'tax_query' => $tax, 's' => $args['search'] ?? '',
			);
			self::restrict_kind( $query, $args['kind'] ?? '' );
			$past = new WP_Query( $query );
			$paginated = $past->posts;
			$found = $past->found_posts;
			$title = __( 'Past events', 'libreevents-calendar' );
		} elseif ( 'month' === $mode ) {
			$range = self::month_range_ts( isset( $args['ym'] ) ? $args['ym'] : '' );
			$ids = array();
			if ( $range ) {
				$all = self::range_query( $range[0], $range[1], $tax, 2000, 0, false, $args['search'] ?? '', $args['kind'] ?? '' );
				$found = count( $all );
				$ids = array_slice( $all, ( $page - 1 ) * $per_page, $per_page );
				$ym_title = new DateTimeImmutable( $args['ym'] . '-01', wp_timezone() );
				$title = wp_date( 'F Y', $ym_title->getTimestamp() );
			}
			$paginated = $ids;
		} else {
			$days = ! empty( $args['days'] ) ? max( 1, (int) $args['days'] ) : 90;
			$end = $now + $days * 86400;
			$all = self::range_query( $now, $end, $tax, 2000, 0, false, $args['search'] ?? '', $args['kind'] ?? '' );
			$filtered = array();
			foreach ( $all as $id ) {
				if ( (int) get_post_meta( $id, LibreEvents_Storage::META . 'end_ts', true ) >= $now ) {
					$filtered[] = $id;
				}
			}
			$ids = $filtered;
			$paginated = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
			$found = count( $ids );
			$title = __( 'Upcoming events', 'libreevents-calendar' );
			if ( ! $found && ! empty( $args['show_recent'] ) ) {
				$recent = array(
					'post_type' => LibreEvents_Calendar_Post_Types::PTYPE, 'post_status' => 'publish',
					'has_password' => false, 'fields' => 'ids', 'numberposts' => 3, 'order' => 'DESC', 'orderby' => 'meta_value_num',
					'meta_key' => LibreEvents_Storage::META . 'end_ts', 'meta_compare' => '<', 'meta_value' => $now, 'meta_type' => 'NUMERIC',
					'tax_query' => $tax, 's' => $args['search'] ?? '',
				);
				self::restrict_kind( $recent, $args['kind'] ?? '' );
				$paginated = get_posts( $recent );
				if ( $paginated ) {
					$title = __( 'Recent events', 'libreevents-calendar' );
				}
			}
		}

		$rows = array();
		foreach ( $paginated as $id ) {
			$rows[] = self::event_row( $id );
		}

		$pages = (int) ceil( $found / $per_page );
		$pagination = '';
		if ( $pages > 1 ) {
			$pagination = sprintf(
				'<div class="efc-pagination">%s</div>',
			 paginate_links( array(
				'base'      => add_query_arg( 'past' === $mode ? 'efpast' : 'efp', '%#%' ),
				'add_fragment' => 'past' === $mode ? '#efc-past' : '',
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'type'      => 'plain',
				'prev_text' => '&laquo;',
				'next_text' => 'past' === $mode ? __( 'Show more activities', 'libreevents-calendar' ) : '&raquo;',
			 ) )
			);
		}

		return array(
			'mode'       => $mode,
			'title'      => $title,
			'rows'       => $rows,
			'found'      => $found,
			'pagination' => $pagination,
		);
	}

	/**
	 * Display row for one event post.
	 *
	 * @param int $post_id
	 * @return array
	 */
	public static function event_row( $post_id ) {
		$post = get_post( $post_id );
		$s  = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'start_local', true );
		$tz = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'tz', true );
		$details = self::event_details( $post_id );
		$venue = $details['venue']['name'] ?? '';
		return array(
			'photo'  => self::photo( $post_id, 'medium' ),
			'day'    => self::format_dt( $s, $tz, 'j' ),
			'month'  => self::format_dt( $s, $tz, 'M' ),
			'links'  => $details,
			'id'     => $post_id,
			'title'  => $post ? $post->post_title : '',
			'url'    => get_permalink( $post_id ),
			'when'   => $details['when'],
			'brief'  => self::event_date_range_html( $post_id, true ),
			'venue'  => $post && $post->post_title === $venue ? '' : $venue,
			'cats'   => $details['cats'],
			'excerpt' => $post ? get_the_excerpt( $post ) : '',
		);
	}

	/**
	 * Format a stored local datetime with wp_date.
	 *
	 * @param string $local  "Y-m-d H:i:s".
	 * @param string $tz_id  Event timezone id ("" = site).
	 * @param string $format
	 * @return string
	 */
	public static function format_dt( $local, $tz_id, $format ) {
		if ( '' === $local ) {
			return '';
		}
		try {
			$tz = '' !== $tz_id ? new DateTimeZone( $tz_id ) : wp_timezone();
		} catch ( Exception $e ) {
			$tz = wp_timezone();
		}
		$dt = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $local, $tz );
		if ( ! $dt ) {
			return '';
		}
		return wp_date( $format, $dt->getTimestamp(), $tz );
	}

	/**
	 * Human-readable date range for an event.
	 *
	 * @param int $post_id
	 * @return string
	 */
	public static function event_date_range_html( $post_id, $brief = false ) {
		$s  = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'start_local', true );
		$e  = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'end_local', true );
		$tz = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'tz', true );
		$allday = '1' === get_post_meta( $post_id, LibreEvents_Storage::META . 'all_day', true );
		if ( '' === $s ) {
			return '';
		}

		if ( $allday ) {
			$sd = substr( $s, 0, 10 );
			$ed = $e ? substr( $e, 0, 10 ) : $sd;
			$out = self::format_dt( $sd . ' 00:00:00', '', 'j M Y' );
			if ( $ed > $sd ) {
				$out .= ' &ndash; ' . self::format_dt( $ed . ' 00:00:00', '', 'j M Y' );
			}
			return $out;
		}

		$site_tz = wp_timezone();
		$same_day = substr( $s, 0, 10 ) === substr( $e, 0, 10 );
		// Keep the date readable independently of the decorative day/month badge.
		$format = $brief && $same_day ? 'D j M Y · H:i' : 'D j M Y, H:i';
		$out = self::format_dt( $s, $tz, $format );
		if ( $e && $e !== $s ) {
			if ( $same_day ) {
				$out .= ' &ndash; ' . self::format_dt( $e, $tz, 'H:i' );
			} else {
				$out .= ' &ndash; ' . self::format_dt( $e, $tz, 'D j M Y, H:i' );
			}
		}
		if ( '' !== $tz ) {
			try {
				$event_tz = new DateTimeZone( $tz );
				if ( $event_tz->getName() !== $site_tz->getName() ) {
					$out .= ' <span class="efc-tz">(' . esc_html( self::format_dt( $s, $tz, 'T' ) ) . ')</span>';
				}
			} catch ( Exception $ex ) {
			}
		}
		return $out;
	}

	/**
	 * Full display details for a single event.
	 *
	 * @param int $post_id
	 * @return array
	 */
	public static function event_details( $post_id ) {
		$credit = get_post_meta( $post_id, LibreEvents_Storage::META . 'credit_override', true );
		$creator = get_post_meta( $post_id, LibreEvents_Storage::META . 'created_by', true );
		$sharer = get_post_meta( $post_id, LibreEvents_Storage::META . 'shared_by', true );
		$credits = array();
		if ( '' !== $credit ) {
			if ( '-' !== $credit ) {
				$credits[] = $credit;
			}
		} else {
			if ( $creator ) {
				/* translators: %s: event creator. */
				$credits[] = sprintf( __( 'Created by %s', 'libreevents-calendar' ), $creator );
			}
			if ( $sharer ) {
				/* translators: %s: person who shared the event. */
				$credits[] = sprintf( __( 'Shared by %s', 'libreevents-calendar' ), $sharer );
			}
		}
		$details = array(
			'point'     => LibreEvents_Calendar_Hub::point( $post_id ),
			'credits'   => $credits,
			'when'      => self::event_date_range_html( $post_id ),
			'url'       => (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'url', true ),
			'cats'      => '',
			'venue'     => null,
			'organizer' => null,
			'ical_url'  => add_query_arg(
				array( 'action' => 'libreevents_event_ics', 'event' => $post_id ),
				admin_url( 'admin-post.php' )
			),
		);

		$cats = wp_get_post_terms( $post_id, LibreEvents_Storage::CATEGORY );
		if ( $cats && ! is_wp_error( $cats ) ) {
			$links = array();
			foreach ( $cats as $cat ) {
				$links[] = '<a class="efc-chip" href="' . esc_url( get_term_link( $cat ) ) . '">' . esc_html( $cat->name ) . '</a>';
			}
			$details['cats'] = implode( ' ', $links );
		}

		$venue_terms = wp_get_post_terms( $post_id, LibreEvents_Storage::VENUE );
		if ( $venue_terms && ! is_wp_error( $venue_terms ) ) {
			$term = $venue_terms[0];
			$details['venue'] = array(
				'name'    => $term->name,
				'url'     => get_term_link( $term ),
				'address' => (string) get_term_meta( $term->term_id, LibreEvents_Storage::TERM_META . LibreEvents_Storage::VENUE . '_address', true ),
			);
		}

		$org_terms = wp_get_post_terms( $post_id, LibreEvents_Storage::ORGANIZER );
		if ( $org_terms && ! is_wp_error( $org_terms ) ) {
			$term = $org_terms[0];
			$details['organizer'] = array(
				'name'  => $term->name,
				'url'   => get_term_link( $term ),
				'email' => (string) get_term_meta( $term->term_id, LibreEvents_Storage::TERM_META . LibreEvents_Storage::ORGANIZER . '_email', true ),
			);
		}

		$details['facebook']    = LibreEvents_Calendar_Hub::facebook_url( $post_id );
		$details['attribution'] = '';

		/**
		 * Filters the display details used on event cards and single pages.
		 *
		 * @param array $details Includes optional plain-text attribution and category links (cats).
		 * @param int   $post_id Event post ID.
		 */
		if ( LIBREEVENTS_LEGACY_EVENTS ) {
			$details = apply_filters_deprecated( 'event_feed_calendar_event_details', array( $details, (int) $post_id ), '1.5.0', 'libreevents_calendar_event_details' );
		}
		return apply_filters( 'libreevents_calendar_event_details', $details, (int) $post_id );
	}

	/**
	 * Base URL for navigation links (archive or current term/term archive).
	 *
	 * @return string
	 */
	public static function archive_url() {
		if ( is_tax( array( LibreEvents_Storage::CATEGORY, LibreEvents_Storage::VENUE, LibreEvents_Storage::ORGANIZER ) ) ) {
			$term = get_queried_object();
			if ( $term && ! is_wp_error( $term ) ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) ) {
					return $link;
				}
			}
		}
		return get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE );
	}

	/**
	 * Render the month grid markup.
	 *
	 * @param array $data From month_data().
	 */
	public static function grid_markup( array $data ) {
		$grid = $data['grid'];
		?>
		<div class="efc-calendar">
			<div class="efc-nav">
				<a class="efc-prev" href="<?php echo esc_url( $data['prev_url'] ); ?>">&laquo; <?php echo esc_html( wp_date( 'M', ( new DateTimeImmutable( $grid['prev'] . '-01', wp_timezone() ) )->getTimestamp() ) ); ?></a>
				<a class="efc-today" href="<?php echo esc_url( $data['today_url'] ); ?>"><?php esc_html_e( 'Today', 'libreevents-calendar' ); ?></a>
				<span class="efc-month-title"><?php echo esc_html( $data['title'] ); ?></span>
				<a class="efc-next" href="<?php echo esc_url( $data['next_url'] ); ?>"><?php echo esc_html( wp_date( 'M', ( new DateTimeImmutable( $grid['next'] . '-01', wp_timezone() ) )->getTimestamp() ) ); ?> &raquo;</a>
			</div>
			<table class="efc-grid">
				<thead>
					<tr>
						<?php foreach ( $grid['weeks'][0] as $first_day ) : ?>
							<th scope="col"><?php echo esc_html( $GLOBALS['wp_locale']->get_weekday_abbrev( $GLOBALS['wp_locale']->get_weekday( (int) gmdate( 'w', strtotime( $first_day['ymd'] ) ) ) ) ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $grid['weeks'] as $week ) : ?>
						<tr>
							<?php foreach ( $week as $cell ) : ?>
								<td class="efc-day<?php echo $cell['today'] ? ' efc-today' : ''; ?><?php echo $cell['in_month'] ? '' : ' efc-out'; ?>">
									<a class="efc-daynum" href="<?php echo esc_url( $cell['day_url'] ); ?>"><?php echo esc_html( (int) substr( $cell['ymd'], 8, 2 ) ); ?></a>
									<ul class="efc-items">
										<?php foreach ( $cell['items'] as $ev ) : ?>
											<li class="efc-item">
												<a href="<?php echo esc_url( $ev['url'] ); ?>" aria-label="<?php echo esc_attr( trim( $ev['time'] . ' ' . $ev['title'] ) ); ?>">
													<?php if ( $ev['time'] ) : ?>
														<span class="efc-time"><?php echo esc_html( $ev['time'] ); ?></span>
													<?php else : ?>
														<span class="efc-allday">&bull;</span>
													<?php endif; ?>
													<span class="efc-item-title"><?php echo esc_html( $ev['title'] ); ?></span>
												</a>
											</li>
										<?php endforeach; ?>
										<?php if ( $cell['more'] > 0 ) : ?>
											<li class="efc-more"><a href="<?php echo esc_url( $cell['day_url'] ); ?>">+<?php
												/* translators: %d: Number of additional events that day. */
												echo esc_html( sprintf( __( '%d more', 'libreevents-calendar' ), $cell['more'] ) ); ?></a></li>
										<?php endif; ?>
									</ul>
								</td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Render a list of event rows.
	 *
	 * @param array $data From list_data().
	 */
	public static function list_markup( array $data ) {
		require LIBREEVENTS_CALENDAR_PATH . 'templates/list.php';
	}

	public static function photo( $post_id, $size ) {
		$featured = get_the_post_thumbnail_url( $post_id, $size );
		$local = wp_get_attachment_image_url( (int) get_post_meta( $post_id, LibreEvents_Storage::META . 'cover_id', true ), $size );
		return $featured ?: ( $local ?: get_post_meta( $post_id, LibreEvents_Storage::META . 'image', true ) );
	}

	public static function event_links( $details ) {
		foreach ( $details['credits'] as $credit ) {
			echo '<div class="efc-credit">' . esc_html( $credit ) . '</div>';
		}
		echo '<div class="efc-links">';
		if ( $details['venue'] || ! empty( $details['point'] ) ) {
			$venue = $details['venue'];
			$query = ! empty( $details['point'] ) ? implode( ',', $details['point'] ) : ( $venue['address'] ?: $venue['name'] );
			printf( '<a href="%s">%s</a>', esc_url( 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode( $query ) ), esc_html__( 'Show map', 'libreevents-calendar' ) );
		}
		if ( $details['facebook'] ) {
			printf( '<a href="%s" rel="nofollow">%s</a>', esc_url( $details['facebook'] ), esc_html__( 'View on Facebook', 'libreevents-calendar' ) );
		}
		printf( '<a class="efc-ical-link" href="%s">%s</a></div>', esc_url( $details['ical_url'] ), esc_html__( 'Add to calendar', 'libreevents-calendar' ) );
	}

	/**
	 * Render the single event details block.
	 *
	 * @param array $details From event_details().
	 */
	public static function details_markup( array $details ) {
		?>
		<div class="efc-details">
			<?php if ( ! empty( $details['attribution'] ) ) : ?>
				<div class="efc-detail efc-attribution"><?php echo esc_html( $details['attribution'] ); ?></div>
			<?php endif; ?>
			<?php if ( $details['when'] ) : ?>
				<div class="efc-detail efc-when"><strong><?php esc_html_e( 'When', 'libreevents-calendar' ); ?>:</strong> <?php echo wp_kses_post( $details['when'] ); ?></div>
			<?php endif; ?>
			<?php if ( $details['venue'] ) :
				$address = trim( $details['venue']['address'] );
				?>
				<div class="efc-detail efc-venue">
					<strong><?php esc_html_e( 'Venue', 'libreevents-calendar' ); ?>:</strong>
					<a href="<?php echo esc_url( $details['venue']['url'] ); ?>"><?php echo esc_html( $details['venue']['name'] ); ?></a>
					<?php if ( '' !== $address && $address !== trim( $details['venue']['name'] ) ) : ?>
						<span class="efc-address"><?php echo esc_html( $address ); ?></span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $details['organizer'] ) : ?>
				<div class="efc-detail efc-organizer">
					<strong><?php esc_html_e( 'Organizer', 'libreevents-calendar' ); ?>:</strong>
					<a href="<?php echo esc_url( $details['organizer']['url'] ); ?>"><?php echo esc_html( $details['organizer']['name'] ); ?></a>
					<?php if ( $details['organizer']['email'] ) : ?>
						<span class="efc-org-email">&mdash; <a href="mailto:<?php echo esc_attr( $details['organizer']['email'] ); ?>"><?php echo esc_html( $details['organizer']['email'] ); ?></a></span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $details['cats'] ) : ?>
				<div class="efc-detail efc-cats"><strong><?php esc_html_e( 'Categories', 'libreevents-calendar' ); ?>:</strong> <?php echo wp_kses_post( $details['cats'] ); ?></div>
			<?php endif; ?>
			<?php if ( $details['url'] && ! ( $details['facebook'] && LibreEvents_Calendar_Hub::facebook_host( $details['url'] ) ) ) : ?>
				<div class="efc-detail efc-url"><strong><?php esc_html_e( 'Website', 'libreevents-calendar' ); ?>:</strong> <a href="<?php echo esc_url( $details['url'] ); ?>" rel="nofollow"><?php echo esc_html( $details['url'] ); ?></a></div>
			<?php endif; ?>
			<?php self::event_links( $details ); ?>
		</div>
		<?php
	}

	/**
	 * "Add to calendar" download: a single-event .ics file.
	 * Public endpoint for published events only.
	 */
	public static function event_ics() {
		$id = absint( self::query_text( 'event' ) );
		$body = $id ? self::calendar_ics( $id ) : '';
		if ( '' === $body ) {
			wp_die( 'Event not found.', 'LibreEvents Calendar', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="event-' . $id . '.ics"' );
		self::send_ics( $body );
		exit;
	}

	private static function send_ics( $body ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- calendar_ics() escapes RFC 5545 fields. HTML entities would corrupt the text/calendar payload.
		echo $body;
	}

	public static function subscription_url() {
		return get_option( 'permalink_structure' )
			? trailingslashit( get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE ) ) . 'calendar.ics'
			: add_query_arg( 'libreevents_calendar_ics', 1, home_url( '/' ) );
	}

	// Handle the exact archive child path before WordPress resolves a single post or redirects.
	public static function serve_subscription( $wp ) {
		$path = trim( wp_make_link_relative( self::subscription_url() ), '/' );
		$request = wp_parse_url( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) ), PHP_URL_PATH );
		$plain = '1' === self::query_text( 'libreevents_calendar_ics' ) || ( LIBREEVENTS_LEGACY_EVENTS && '1' === self::query_text( 'efc_calendar_ics' ) );
		if ( get_option( 'permalink_structure' ) ? trim( (string) $request, '/' ) !== $path : ! $plain ) {
			return;
		}
		status_header( 200 );
		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: inline; filename="calendar.ics"' );
		if ( 'HEAD' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			self::send_ics( self::calendar_ics() );
		}
		exit;
	}

	public static function advance_revision( $id ) {
		// Two imports can change the same occurrence within one second.
		update_post_meta( $id, LibreEvents_Storage::META . 'revision', max( time(), 1 + (int) get_post_meta( $id, LibreEvents_Storage::META . 'revision', true ) ) );
	}

	// A subscription is a complete snapshot. Withdrawn posts disappear on the next refresh.
	public static function calendar_ics( $id = 0 ) {
		$posts = $id ? array( get_post( $id ) ) : get_posts( array(
			'post_type' => LibreEvents_Calendar_Post_Types::PTYPE, 'post_status' => 'publish', 'has_password' => false,
			'numberposts' => -1, 'orderby' => 'ID', 'order' => 'ASC',
		) );
		$lines = array(
			'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//LibreEvents Calendar//EN', 'CALSCALE:GREGORIAN',
			'X-WR-CALNAME:' . self::ics_escape( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
		);
		foreach ( $posts as $post ) {
			if ( ! $post || LibreEvents_Calendar_Post_Types::PTYPE !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				continue;
			}
			$event = self::event_lines( $post );
			if ( $event ) {
				array_push( $lines, ...$event );
			}
		}
		if ( $id && ! in_array( 'BEGIN:VEVENT', $lines, true ) ) {
			return '';
		}
		$lines[] = 'END:VCALENDAR';
		return implode( "\r\n", array_map( array( __CLASS__, 'ics_fold' ), $lines ) ) . "\r\n";
	}

	private static function event_lines( $post ) {
		$id = $post->ID;
		try {
			$zone = get_post_meta( $id, LibreEvents_Storage::META . 'tz', true );
			$tz = $zone ? new DateTimeZone( $zone ) : wp_timezone();
		} catch ( Exception $ex ) {
			$tz = wp_timezone();
		}
		$start = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', get_post_meta( $id, LibreEvents_Storage::META . 'start_local', true ), $tz );
		$end = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', get_post_meta( $id, LibreEvents_Storage::META . 'end_local', true ), $tz );
		if ( ! $start ) {
			return array();
		}
		$revision = max( (int) get_post_meta( $id, LibreEvents_Storage::META . 'revision', true ), (int) get_post_modified_time( 'U', true, $post ) );
		$stamp = gmdate( 'Ymd\THis\Z', $revision );
		$lines = array(
			'BEGIN:VEVENT',
			'UID:' . md5( home_url( '/' ) . '|' . $id ) . '@' . wp_parse_url( home_url(), PHP_URL_HOST ),
			'SEQUENCE:' . $revision,
			'DTSTAMP:' . $stamp,
			'LAST-MODIFIED:' . $stamp,
		);
		if ( '1' === get_post_meta( $id, LibreEvents_Storage::META . 'all_day', true ) ) {
			$lines[] = 'DTSTART;VALUE=DATE:' . $start->format( 'Ymd' );
			$lines[] = 'DTEND;VALUE=DATE:' . ( $end && $end >= $start ? $end : $start )->modify( '+1 day' )->format( 'Ymd' );
		} else {
			$lines[] = 'DTSTART:' . gmdate( 'Ymd\THis\Z', $start->getTimestamp() );
			if ( $end && $end > $start ) {
				$lines[] = 'DTEND:' . gmdate( 'Ymd\THis\Z', $end->getTimestamp() );
			}
		}
		$terms = get_the_terms( $id, LibreEvents_Storage::VENUE );
		$lines[] = 'SUMMARY:' . self::ics_escape( wp_specialchars_decode( $post->post_title, ENT_QUOTES ) );
		// Link back for full details. Never export raw post content, shortcodes or source settings.
		$url = get_permalink( $post );
		$lines[] = 'URL:' . $url;
		$lines[] = 'DESCRIPTION:' . self::ics_escape( $url );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$lines[] = 'LOCATION:' . self::ics_escape( $terms[0]->name );
		}
		$lines[] = 'END:VEVENT';
		return $lines;
	}

	/**
	 * Escape iCalendar TEXT values (RFC 5545 section 3.3.11).
	 *
	 * @param string $text
	 * @return string
	 */
	private static function ics_escape( $text ) {
		$text = (string) $text;
		$text = str_replace( '\\', '\\\\', $text );
		$text = str_replace( ',', '\\,', $text );
		$text = str_replace( ';', '\\;', $text );
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		$text = str_replace( "\n", '\\n', $text );
		return $text;
	}

	/**
	 * Fold long content lines at 75 octets (RFC 5545 section 3.1),
	 * UTF-8-safe.
	 *
	 * @param string $line
	 * @return string
	 */
	private static function ics_fold( $line ) {
		$line = (string) $line;
		$out = '';
		while ( strlen( $line ) > 75 ) {
			$i = 75;
			while ( ( ord( $line[ $i ] ) & 0xc0 ) === 0x80 ) {
				$i--;
			}
			$out .= substr( $line, 0, $i ) . "\r\n";
			$line = ' ' . substr( $line, $i );
		}
		return $out . $line;
	}

	/**
	 * schema.org Event JSON-LD for a single event page.
	 *
	 * @param int $post_id
	 * @return array|null
	 */
	public static function event_schema( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || LibreEvents_Calendar_Post_Types::PTYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		$s = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'start_local', true );
		if ( '' === $s ) {
			return null;
		}
		$e = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'end_local', true );
		$tzid = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'tz', true );
		$allday = '1' === get_post_meta( $post_id, LibreEvents_Storage::META . 'all_day', true );
		try {
			$tz = '' !== $tzid ? new DateTimeZone( $tzid ) : wp_timezone();
		} catch ( Exception $ex ) {
			$tz = wp_timezone();
		}
		$start = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $s, $tz );
		if ( ! $start ) {
			return null;
		}
		$end = '' !== $e ? DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $e, $tz ) : null;

		$schema = array(
			'@context'    => 'https://schema.org',
			'@type'       => 'Event',
			'name'        => wp_strip_all_tags( $post->post_title ),
			'startDate'   => $allday ? $start->format( 'Y-m-d' ) : $start->format( 'c' ),
			'endDate'     => $allday ? ( $end ? $end->format( 'Y-m-d' ) : $start->format( 'Y-m-d' ) ) : ( $end ? $end->format( 'c' ) : $start->format( 'c' ) ),
			'eventStatus' => 'https://schema.org/EventScheduled',
			'url'         => get_permalink( $post ),
		);
		$description = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $post->post_content ) ) );
		if ( '' !== $description ) {
			$schema['description'] = $description;
		}
		$terms = wp_get_post_terms( $post_id, LibreEvents_Storage::VENUE );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$place = array( '@type' => 'Place', 'name' => $terms[0]->name );
			$address = (string) get_term_meta( $terms[0]->term_id, LibreEvents_Storage::TERM_META . LibreEvents_Storage::VENUE . '_address', true );
			if ( '' !== $address ) {
				$place['address'] = $address;
			}
			$schema['location'] = $place;
		}
		return $schema;
	}
}
