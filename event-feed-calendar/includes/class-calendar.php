<?php
/**
 * Public calendar layer: queries, display data preparation and markup
 * builders. Templates in templates/ are thin wrappers around these methods,
 * and shortcodes call the same builders so all output stays consistent.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class EFC_Calendar {

	public static function init() {
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_filter( 'template_include', array( __CLASS__, 'template_include' ) );
		add_action( 'admin_post_efc_event_ics', array( __CLASS__, 'event_ics' ) );
		add_action( 'admin_post_nopriv_efc_event_ics', array( __CLASS__, 'event_ics' ) );
	}

	public static function enqueue() {
		wp_enqueue_style( 'efc-calendar', plugins_url( 'assets/calendar.css', EFC_PLUGIN_FILE ), array(), filemtime( EFC_PATH . 'assets/calendar.css' ) );
	}

	/**
	 * Route archive/single/tax requests to the plugin templates.
	 *
	 * @param string $template
	 * @return string
	 */
	public static function template_include( $template ) {
		if ( is_singular( EFC_Post_Types::PTYPE ) ) {
			return self::locate( 'single-event.php' );
		}
		if ( is_post_type_archive( EFC_Post_Types::PTYPE ) || is_tax( array( 'ef_event_cat', 'ef_venue', 'ef_organizer' ) ) ) {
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
		$theme = trailingslashit( get_stylesheet_directory() ) . 'event-feed-calendar/' . $template;
		if ( file_exists( $theme ) ) {
			return $theme;
		}
		return EFC_PATH . 'templates/' . $template;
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
			$q[] = array( 'taxonomy' => 'ef_event_cat', 'field' => 'slug', 'terms' => sanitize_title( $cat_slug ) );
		}
		if ( $venue_slug ) {
			$q[] = array( 'taxonomy' => 'ef_venue', 'field' => 'slug', 'terms' => sanitize_title( $venue_slug ) );
		}
		if ( $organizer ) {
			$q[] = array( 'taxonomy' => 'ef_organizer', 'field' => 'slug', 'terms' => sanitize_title( $organizer ) );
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
	public static function range_query( $start_ts, $end_ts, array $tax = array(), $limit = 0, $offset = 0, $future_only = false, $search = '' ) {
		$args = array(
			'post_type'              => EFC_Post_Types::PTYPE,
			'post_status'            => 'publish',
			'posts_per_page'         => $limit > 0 ? (int) $limit : 500,
			'offset'                 => (int) $offset,
			'fields'                 => 'ids',
			'orderby'                => 'meta_value_num',
			'meta_key'               => '_ef_start_ts',
			'order'                  => 'ASC',
			'no_found_rows'          => false,
			'update_post_term_cache' => false,
			'update_post_meta_cache' => true,
			'meta_query'             => array(
				'relation' => 'AND',
				array( 'key' => '_ef_start_ts', 'value' => (int) $end_ts, 'compare' => '<=', 'type' => 'NUMERIC' ),
				array( 'key' => '_ef_end_ts', 'value' => (int) $start_ts, 'compare' => '>=', 'type' => 'NUMERIC' ),
			),
			'suppress_filters'       => false,
		);
		if ( $future_only ) {
			$args['meta_query'][] = array( 'key' => '_ef_end_ts', 'value' => (int) $start_ts, 'compare' => '>=', 'type' => 'NUMERIC' );
		}
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		if ( $tax ) {
			$args['tax_query'] = $tax;
		}
		$q = new WP_Query( $args );
		return array_map( 'intval', $q->posts );
	}

	/**
	 * Fully prepared month grid data for templates/shortcodes.
	 *
	 * @param string $ym      "YYYY-MM".
	 * @param array  $args    { cat, venue, base_url }
	 * @return array|null
	 */
	public static function month_data( $ym, array $args = array() ) {
		$settings = EFC_Plugin::settings();
		$range = self::month_range_ts( $ym );
		if ( null === $range ) {
			return null;
		}
		$base_url = ! empty( $args['base_url'] ) ? $args['base_url'] : self::archive_url();
		$tax = self::tax_query( isset( $args['cat'] ) ? $args['cat'] : '', $args['venue'] ?? '', $args['organizer'] ?? '' );

		$ids = self::range_query( $range[0], $range[1], $tax, 0, 0, false, $args['search'] ?? '' );
		$events = array();
		foreach ( $ids as $id ) {
			$s = (string) get_post_meta( $id, '_ef_start_local', true );
			$e = (string) get_post_meta( $id, '_ef_end_local', true );
			if ( '' === $s ) {
				continue;
			}
			$events[] = array(
				'id'     => $id,
				'title'  => get_the_title( $id ),
				'url'    => get_permalink( $id ),
				's'      => $s,
				'e'      => '' !== $e ? $e : $s,
				'allday' => '1' === get_post_meta( $id, '_ef_all_day', true ),
				'time'   => '',
			);
		}
		usort( $events, function ( $a, $b ) {
			return strcmp( $a['s'], $b['s'] );
		} );

		$grid = EFC_Grid::build_month( $ym, (int) $settings['week_start'], $events );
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
						$ev['time'] = $ev['allday'] ? '' : self::format_dt( $ev['s'], (string) get_post_meta( $ev['id'], '_ef_tz', true ), 'H:i' );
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
		$settings = EFC_Plugin::settings();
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
			$ids = $range ? self::range_query( $range[0], $range[1], $tax, 2000, 0, false, $args['search'] ?? '' ) : array();
			// Precise filter: the event must actually cover this local date.
			$filtered = array();
			foreach ( $ids as $id ) {
				$s = (string) get_post_meta( $id, '_ef_start_local', true );
				$e = (string) get_post_meta( $id, '_ef_end_local', true );
				$allday = '1' === get_post_meta( $id, '_ef_all_day', true );
				if ( EFC_Grid::covers_date( $s, $e, $allday, $args['ymd'] ) ) {
					$filtered[] = $id;
				}
			}
			$title = wp_date( 'l j F Y', ( new DateTimeImmutable( $args['ymd'], wp_timezone() ) )->getTimestamp() );
			$ids = $filtered;
			$paginated = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
			$found = count( $ids );
		} elseif ( 'month' === $mode ) {
			$range = self::month_range_ts( isset( $args['ym'] ) ? $args['ym'] : '' );
			$ids = array();
			if ( $range ) {
				$all = self::range_query( $range[0], $range[1], $tax, 2000, 0, false, $args['search'] ?? '' );
				$found = count( $all );
				$ids = array_slice( $all, ( $page - 1 ) * $per_page, $per_page );
				$ym_title = new DateTimeImmutable( $args['ym'] . '-01', wp_timezone() );
				$title = wp_date( 'F Y', $ym_title->getTimestamp() );
			}
			$paginated = $ids;
		} else {
			$days = ! empty( $args['days'] ) ? max( 1, (int) $args['days'] ) : 90;
			$end = $now + $days * 86400;
			$all = self::range_query( $now, $end, $tax, 2000, 0, false, $args['search'] ?? '' );
			$filtered = array();
			foreach ( $all as $id ) {
				if ( (int) get_post_meta( $id, '_ef_end_ts', true ) >= $now ) {
					$filtered[] = $id;
				}
			}
			$ids = $filtered;
			$paginated = array_slice( $ids, ( $page - 1 ) * $per_page, $per_page );
			$found = count( $ids );
			$title = __( 'Upcoming events', 'event-feed-calendar' );
			if ( ! $found && ! empty( $args['show_recent'] ) ) {
				$recent = array(
					'post_type' => EFC_Post_Types::PTYPE, 'post_status' => 'publish',
					'fields' => 'ids', 'numberposts' => 3, 'order' => 'DESC', 'orderby' => 'meta_value_num',
					'meta_key' => '_ef_end_ts', 'meta_compare' => '<', 'meta_value' => $now, 'meta_type' => 'NUMERIC',
					'tax_query' => $tax, 's' => $args['search'] ?? '',
				);
				$paginated = get_posts( $recent );
				if ( $paginated ) {
					$title = __( 'Recent events', 'event-feed-calendar' );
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
				'base'      => add_query_arg( 'efp', '%#%' ),
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'type'      => 'plain',
				'prev_text' => '&laquo;',
				'next_text' => '&raquo;',
			 ) )
			);
		}

		return array(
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
		$s  = (string) get_post_meta( $post_id, '_ef_start_local', true );
		$e  = (string) get_post_meta( $post_id, '_ef_end_local', true );
		$tz = (string) get_post_meta( $post_id, '_ef_tz', true );
		$allday = '1' === get_post_meta( $post_id, '_ef_all_day', true );

		$cats = wp_get_post_terms( $post_id, 'ef_event_cat' );
		$cat_html = '';
		if ( $cats && ! is_wp_error( $cats ) ) {
			$links = array();
			foreach ( $cats as $cat ) {
				$links[] = '<a class="efc-chip" href="' . esc_url( get_term_link( $cat ) ) . '">' . esc_html( $cat->name ) . '</a>';
			}
			$cat_html = implode( ' ', $links );
		}

		$venue = '';
		$venue_terms = wp_get_post_terms( $post_id, 'ef_venue' );
		if ( $venue_terms && ! is_wp_error( $venue_terms ) ) {
			$venue = $venue_terms[0]->name;
			if ( $post && $post->post_title === $venue ) {
				$venue = '';
			}
		}

		return array(
			'id'     => $post_id,
			'title'  => $post ? $post->post_title : '',
			'url'    => get_permalink( $post_id ),
			'when'   => self::event_date_range_html( $post_id ),
			'venue'  => $venue,
			'cats'   => $cat_html,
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
	public static function event_date_range_html( $post_id ) {
		$s  = (string) get_post_meta( $post_id, '_ef_start_local', true );
		$e  = (string) get_post_meta( $post_id, '_ef_end_local', true );
		$tz = (string) get_post_meta( $post_id, '_ef_tz', true );
		$allday = '1' === get_post_meta( $post_id, '_ef_all_day', true );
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
		$out = self::format_dt( $s, $tz, 'D j M Y, H:i' );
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
		$details = array(
			'when'      => self::event_date_range_html( $post_id ),
			'url'       => (string) get_post_meta( $post_id, '_ef_url', true ),
			'cats'      => '',
			'venue'     => null,
			'organizer' => null,
			'ical_url'  => add_query_arg(
				array( 'action' => 'efc_event_ics', 'event' => $post_id ),
				admin_url( 'admin-post.php' )
			),
		);

		$cats = wp_get_post_terms( $post_id, 'ef_event_cat' );
		if ( $cats && ! is_wp_error( $cats ) ) {
			$links = array();
			foreach ( $cats as $cat ) {
				$links[] = '<a class="efc-chip" href="' . esc_url( get_term_link( $cat ) ) . '">' . esc_html( $cat->name ) . '</a>';
			}
			$details['cats'] = implode( ' ', $links );
		}

		$venue_terms = wp_get_post_terms( $post_id, 'ef_venue' );
		if ( $venue_terms && ! is_wp_error( $venue_terms ) ) {
			$term = $venue_terms[0];
			$details['venue'] = array(
				'name'    => $term->name,
				'url'     => get_term_link( $term ),
				'address' => (string) get_term_meta( $term->term_id, '_ef_ef_venue_address', true ),
			);
		}

		$org_terms = wp_get_post_terms( $post_id, 'ef_organizer' );
		if ( $org_terms && ! is_wp_error( $org_terms ) ) {
			$term = $org_terms[0];
			$details['organizer'] = array(
				'name'  => $term->name,
				'url'   => get_term_link( $term ),
				'email' => (string) get_term_meta( $term->term_id, '_ef_ef_organizer_email', true ),
			);
		}

		return $details;
	}

	/**
	 * Base URL for navigation links (archive or current term/term archive).
	 *
	 * @return string
	 */
	public static function archive_url() {
		if ( is_tax( array( 'ef_event_cat', 'ef_venue', 'ef_organizer' ) ) ) {
			$term = get_queried_object();
			if ( $term && ! is_wp_error( $term ) ) {
				$link = get_term_link( $term );
				if ( ! is_wp_error( $link ) ) {
					return $link;
				}
			}
		}
		return get_post_type_archive_link( EFC_Post_Types::PTYPE );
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
				<a class="efc-today" href="<?php echo esc_url( $data['today_url'] ); ?>"><?php esc_html_e( 'Today', 'event-feed-calendar' ); ?></a>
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
											<li class="efc-more"><a href="<?php echo esc_url( $cell['day_url'] ); ?>">+<?php echo esc_html( sprintf( __( '%d more', 'event-feed-calendar' ), $cell['more'] ) ); ?></a></li>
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
		?>
		<div class="efc-list">
			<?php if ( ! empty( $data['title'] ) ) : ?>
				<h3 class="efc-list-title"><?php echo esc_html( $data['title'] ); ?></h3>
			<?php endif; ?>
			<?php if ( empty( $data['rows'] ) ) : ?>
				<p class="efc-empty"><?php esc_html_e( 'No events found.', 'event-feed-calendar' ); ?></p>
			<?php else : ?>
				<ul>
					<?php foreach ( $data['rows'] as $row ) : ?>
						<li class="efc-row">
							<div class="efc-row-when"><?php echo wp_kses_post( $row['when'] ); ?></div>
							<div class="efc-row-main">
								<a class="efc-row-title" href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['title'] ); ?></a>
								<?php if ( $row['venue'] ) : ?>
									<span class="efc-row-venue">@ <?php echo esc_html( $row['venue'] ); ?></span>
								<?php endif; ?>
								<?php echo wp_kses_post( $row['cats'] ); ?>
								<?php if ( $row['excerpt'] ) : ?>
									<div class="efc-row-excerpt"><?php echo esc_html( wp_trim_words( $row['excerpt'], 20 ) ); ?></div>
								<?php endif; ?>
							</div>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php echo wp_kses_post( $data['pagination'] ); ?>
		</div>
		<?php
	}

	/**
	 * Render the single event details block.
	 *
	 * @param array $details From event_details().
	 */
	public static function details_markup( array $details ) {
		?>
		<div class="efc-details">
			<?php if ( $details['when'] ) : ?>
				<div class="efc-detail efc-when"><strong><?php esc_html_e( 'When', 'event-feed-calendar' ); ?>:</strong> <?php echo wp_kses_post( $details['when'] ); ?></div>
			<?php endif; ?>
			<?php if ( $details['venue'] ) : ?>
				<div class="efc-detail efc-venue">
					<strong><?php esc_html_e( 'Venue', 'event-feed-calendar' ); ?>:</strong>
					<a href="<?php echo esc_url( $details['venue']['url'] ); ?>"><?php echo esc_html( $details['venue']['name'] ); ?></a>
					<?php if ( $details['venue']['address'] ) : ?>
						<span class="efc-address"><?php echo esc_html( $details['venue']['address'] ); ?></span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $details['organizer'] ) : ?>
				<div class="efc-detail efc-organizer">
					<strong><?php esc_html_e( 'Organizer', 'event-feed-calendar' ); ?>:</strong>
					<a href="<?php echo esc_url( $details['organizer']['url'] ); ?>"><?php echo esc_html( $details['organizer']['name'] ); ?></a>
					<?php if ( $details['organizer']['email'] ) : ?>
						<span class="efc-org-email">&mdash; <a href="mailto:<?php echo esc_attr( $details['organizer']['email'] ); ?>"><?php echo esc_html( $details['organizer']['email'] ); ?></a></span>
					<?php endif; ?>
				</div>
			<?php endif; ?>
			<?php if ( $details['cats'] ) : ?>
				<div class="efc-detail efc-cats"><strong><?php esc_html_e( 'Categories', 'event-feed-calendar' ); ?>:</strong> <?php echo wp_kses_post( $details['cats'] ); ?></div>
			<?php endif; ?>
			<?php if ( $details['url'] ) : ?>
				<div class="efc-detail efc-url"><strong><?php esc_html_e( 'Website', 'event-feed-calendar' ); ?>:</strong> <a href="<?php echo esc_url( $details['url'] ); ?>" rel="nofollow"><?php echo esc_html( $details['url'] ); ?></a></div>
			<?php endif; ?>
			<?php if ( ! empty( $details['ical_url'] ) ) : ?>
				<div class="efc-detail efc-ical"><strong><?php esc_html_e( 'Add to calendar', 'event-feed-calendar' ); ?>:</strong> <a class="efc-ical-link" href="<?php echo esc_url( $details['ical_url'] ); ?>"><?php esc_html_e( 'Download .ics', 'event-feed-calendar' ); ?></a></div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * "Add to calendar" download: a single-event .ics file.
	 * Public endpoint for published events only.
	 */
	public static function event_ics() {
		$id = isset( $_GET['event'] ) ? absint( $_GET['event'] ) : 0;
		$post = $id ? get_post( $id ) : null;
		if ( ! $post || EFC_Post_Types::PTYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			wp_die( 'Event not found.', 'Event Feed Calendar', array( 'response' => 404 ) );
		}

		$s = (string) get_post_meta( $post->ID, '_ef_start_local', true );
		$e = (string) get_post_meta( $post->ID, '_ef_end_local', true );
		$tzid = (string) get_post_meta( $post->ID, '_ef_tz', true );
		$allday = '1' === get_post_meta( $post->ID, '_ef_all_day', true );
		if ( '' === $s ) {
			wp_die( 'Event has no schedule.', 'Event Feed Calendar', array( 'response' => 404 ) );
		}
		try {
			$tz = '' !== $tzid ? new DateTimeZone( $tzid ) : wp_timezone();
		} catch ( Exception $ex ) {
			$tz = wp_timezone();
		}
		$start = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $s, $tz );
		$end = '' !== $e ? DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $e, $tz ) : $start;
		if ( ! $start || ! $end ) {
			wp_die( 'Event has no valid schedule.', 'Event Feed Calendar', array( 'response' => 404 ) );
		}

		$venue = '';
		$terms = wp_get_post_terms( $post->ID, 'ef_venue' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$venue = $terms[0]->name;
		}
		$description = preg_replace( '/\s+/', ' ', wp_strip_all_tags( $post->post_content ) );

		if ( $allday ) {
			$dt_start = 'DTSTART;VALUE=DATE:' . $start->format( 'Ymd' );
			$dt_end = 'DTEND;VALUE=DATE:' . $end->modify( '+1 day' )->format( 'Ymd' );
		} else {
			$utc = new DateTimeZone( 'UTC' );
			$dt_start = 'DTSTART:' . $start->setTimezone( $utc )->format( 'Ymd\THis\Z' );
			$dt_end = 'DTEND:' . $end->setTimezone( $utc )->format( 'Ymd\THis\Z' );
		}

		$uid = md5( home_url( '/' ) . '|' . $post->ID . '|' . $start->getTimestamp() );
		$lines = array(
			'BEGIN:VCALENDAR',
			'VERSION:2.0',
			'PRODID:-//Event Feed Calendar//EN',
			'CALSCALE:GREGORIAN',
			'METHOD:PUBLISH',
			'BEGIN:VEVENT',
			'UID:' . $uid,
			$dt_start,
			$dt_end,
			'DTSTAMP:' . gmdate( 'Ymd\THis\Z' ),
			'SUMMARY:' . self::ics_escape( $post->post_title ),
			'DESCRIPTION:' . self::ics_escape( $description ),
			'LOCATION:' . self::ics_escape( $venue ),
			'URL:' . self::ics_escape( get_permalink( $post ) ),
			'END:VEVENT',
			'END:VCALENDAR',
		);

		nocache_headers();
		header( 'Content-Type: text/calendar; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="event-' . $post->ID . '.ics"' );
		echo implode( "\r\n", array_map( array( __CLASS__, 'ics_fold' ), $lines ) );
		exit;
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
		if ( strlen( $line ) <= 74 ) {
			return $line;
		}
		if ( ! function_exists( 'mb_substr' ) || ! function_exists( 'mb_strlen' ) ) {
			return $line;
		}
		$out = '';
		$pos = 0;
		$len = mb_strlen( $line, 'UTF-8' );
		while ( $pos < $len ) {
			$chunk = mb_substr( $line, $pos, 70, 'UTF-8' );
			$pos += 70;
			$out .= ( '' === $out ? '' : "\r\n " ) . $chunk;
		}
		return $out;
	}

	/**
	 * schema.org Event JSON-LD for a single event page.
	 *
	 * @param int $post_id
	 * @return array|null
	 */
	public static function event_schema( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || EFC_Post_Types::PTYPE !== $post->post_type || 'publish' !== $post->post_status ) {
			return null;
		}
		$s = (string) get_post_meta( $post_id, '_ef_start_local', true );
		if ( '' === $s ) {
			return null;
		}
		$e = (string) get_post_meta( $post_id, '_ef_end_local', true );
		$tzid = (string) get_post_meta( $post_id, '_ef_tz', true );
		$allday = '1' === get_post_meta( $post_id, '_ef_all_day', true );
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
		$terms = wp_get_post_terms( $post_id, 'ef_venue' );
		if ( $terms && ! is_wp_error( $terms ) ) {
			$place = array( '@type' => 'Place', 'name' => $terms[0]->name );
			$address = (string) get_term_meta( $terms[0]->term_id, '_ef_ef_venue_address', true );
			if ( '' !== $address ) {
				$place['address'] = $address;
			}
			$schema['location'] = $place;
		}
		return $schema;
	}
}
