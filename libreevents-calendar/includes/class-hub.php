<?php
/** Event participation and place information. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class LibreEvents_Calendar_Hub {
	public static function open( $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post && LibreEvents_Storage::EVENT === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password
			&& (int) get_post_meta( $id, LibreEvents_Storage::META . 'start_ts', true ) > time();
	}

	// Keep the organizer link and the registration decision in sync, including on ICS imports.
	public static function facebook_url( $id ) {
		$source = get_post_meta( $id, LibreEvents_Storage::META . 'url', true ) . ' ' . get_post_field( 'post_content', $id, 'raw' )
			. ' ' . get_post_field( 'post_excerpt', $id, 'raw' );
		if ( preg_match( '~(?:https?:)?//(?:[\w-]+\.)*(?:facebook|fb)\.com/events/(?:[^/\s"\'<>]+/)?(\d+)\b~i', $source, $match ) ) {
			return 'https://www.facebook.com/events/' . $match[1] . '/';
		}
		if ( preg_match( '~(?:https?:)?//(?:[\w-]+\.)*(facebook\.com/share/e/[\w-]+|fb\.me/e/[\w-]+)\b~i', $source, $match ) ) {
			return 'https://' . $match[1] . '/';
		}
		$series = get_post_meta( $id, LibreEvents_Storage::META . 'series', true );
		if ( preg_match( '/^fbev-(\d+)$/i', $series, $match ) || preg_match( '/^e(\d+)@facebook\.com$/i', $series, $match ) ) {
			return 'https://www.facebook.com/events/' . $match[1] . '/';
		}
		return '';
	}

	public static function facebook_host( $url ) {
		return preg_match( '/(?:^|\.)(?:facebook\.com|fb\.com|fb\.me)$/i', (string) wp_parse_url( $url, PHP_URL_HOST ) );
	}

	public static function is_facebook_event( $id ) {
		if ( self::facebook_url( $id ) || self::facebook_host( get_post_meta( $id, LibreEvents_Storage::META . 'url', true ) )
			|| preg_match( '/^fbev-|@facebook\.com$/i', get_post_meta( $id, LibreEvents_Storage::META . 'series', true ) ) ) return true;
		// Some Facebook imports have no public event URL. Never display the private feed address.
		$source = get_post_meta( $id, LibreEvents_Storage::META . 'feed', true );
		if ( $source && 'manual' !== $source ) {
			foreach ( LibreEvents_Calendar_Plugin::get_feeds( true ) as $feed ) {
				if ( $source === $feed['id'] ) return 'fb' === $feed['type'] || self::facebook_host( $feed['url'] );
			}
		}
		return false;
	}

	public static function can_enable_waitlist( $id ) {
		// A manually uploaded ICS file also has a feed ID. Migrated events may have none.
		foreach ( array( LibreEvents_Storage::META . 'feed', LibreEvents_Storage::META . 'key', LibreEvents_Storage::META . 'series', LibreEvents_Storage::META . 'migrated_from', LibreEvents_Storage::META . 'import_point' ) as $key ) {
			if ( metadata_exists( 'post', $id, $key ) ) return false;
		}
		return LibreEvents_Storage::EVENT === get_post_type( $id ) && ! self::is_facebook_event( $id );
	}

	// Recheck availability on submission and confirmation, including links sent before an edit or import.
	public static function registration_mode( $id ) {
		$s = LibreEvents_Calendar_Plugin::settings();
		if ( ! $s['email_alerts'] || $s['disable_rsvp'] || ! self::open( $id ) || self::is_facebook_event( $id ) ) return '';
		if ( '1' === get_post_meta( $id, LibreEvents_Storage::EXTRA . 'waitlist', true ) ) return self::can_enable_waitlist( $id ) ? 'waitlist' : '';
		$title = get_post_field( 'post_title', $id, 'raw' );
		return preg_match( '/(?:^|\s)FULLBOOKET[.!]?\s*$/iu', $title ) && ! preg_match( '/\bikke\s+FULLBOOKET[.!]?\s*$/iu', $title )
			? '' : 'rsvp';
	}

	// Older custom templates use this to offer a regular RSVP.
	public static function can_join( $id ) {
		return 'rsvp' === self::registration_mode( $id );
	}

	public static function invite( $event, $id, $pending, $code, $waitlist = false ) {
		if ( self::registration_mode( $event ) !== ( $waitlist ? 'waitlist' : 'rsvp' ) ) return false;
		$key = $event . '_' . $id;
		if ( get_option( 'libreevents_guest_' . $key ) || ( $waitlist && get_option( 'libreevents_waitlist_' . $key ) ) ) return true;
		// Different keys keep waiting-list proofs separate from every existing attendance link.
		$booking = $waitlist ? 'wait_' . $key : $key;
		$leave = bin2hex( random_bytes( 32 ) );
		$pending['leave'] = hash( 'sha256', $leave );
		if ( ! set_transient( 'libreevents_booking_' . $booking, $pending, DAY_IN_SECONDS ) ) return false;
		// Index opaque IDs so uninstall can remove pending RSVPs from external caches.
		if ( wp_using_ext_object_cache() ) {
			update_option( 'libreevents_booking_ref_' . $booking, time() + DAY_IN_SECONDS, false );
		}
		$base = get_post_type_archive_link( LibreEvents_Storage::EVENT ) . '#efc-';
		$token = '=' . $event . '.' . $id . '.';
		$subject = $waitlist ? __( 'Confirm waiting list signup', 'libreevents-calendar' ) : __( 'Confirm attendance', 'libreevents-calendar' );
		$subject .= ' — ' . sanitize_text_field( get_the_title( $event ) );
		$body = $subject . "\n" . get_permalink( $event ) . "\n\n"
			. ( $waitlist ? __( 'The event is full. Confirming adds you to the waiting list only. It does not reserve a place.', 'libreevents-calendar' ) . "\n" : '' )
			. __( 'Confirm within 24 hours and before the event starts. Ignore this message if you did not request it.', 'libreevents-calendar' )
			. "\n" . $base . ( $waitlist ? 'wait' : 'attend' ) . $token . $code . "\n\n"
			. ( $waitlist ? __( 'Leave the waiting list', 'libreevents-calendar' ) : __( 'Withdraw my RSVP', 'libreevents-calendar' ) )
			. "\n" . $base . ( $waitlist ? 'unwait' : 'leave' ) . $token . $leave;
		if ( wp_mail( $pending['email'], $subject, $body ) ) return true;
		self::forget_booking( $booking );
		return false;
	}

	public static function forget_booking( $key ) {
		$removed = delete_transient( 'libreevents_booking_' . $key );
		delete_option( 'libreevents_booking_ref_' . $key );
		return $removed;
	}

	public static function respond( $mode, $code ) {
		if ( ! preg_match( '/^(\d+)\.([a-f0-9]{64})\.([a-f0-9]{64})$/D', $code, $m ) ) return 'invalid';
		$key = $m[1] . '_' . $m[2];
		$waitlist = 'wait' === $mode || 'unwait' === $mode;
		$record = ( $waitlist ? 'libreevents_waitlist_' : 'libreevents_guest_' ) . $key;
		$proof = hash( 'sha256', $m[3] );
		// Withdrawal works even after an event changes availability or signups close.
		if ( 'leave' === $mode || 'unwait' === $mode ) {
			$row = get_option( $record );
			if ( ! $row || ! hash_equals( $row['leave'], $proof ) || ! delete_option( $record ) ) return 'invalid';
			return $waitlist ? 'unwaited' : 'left';
		}
		if ( 'attend' !== $mode && 'wait' !== $mode ) return 'invalid';
		$booking = $waitlist ? 'wait_' . $key : $key;
		$row = get_transient( 'libreevents_booking_' . $booking );
		if ( ! $row || ! hash_equals( $row['proof'], $proof )
			|| $row['generation'] !== LibreEvents_Calendar_Plugin::settings()['email_alerts']
			|| self::registration_mode( (int) $m[1] ) !== ( $waitlist ? 'waitlist' : 'rsvp' )
			|| get_option( 'libreevents_guest_' . $key ) || ! self::forget_booking( $booking ) ) return 'invalid';
		if ( ! add_option( $record, array( 'email' => $row['email'], 'leave' => $row['leave'] ), '', false ) ) return 'invalid';
		self::forget_booking( $waitlist ? $key : 'wait_' . $key );
		// Reopening alone changes nothing. A new, confirmed RSVP supersedes the waiting entry.
		if ( ! $waitlist ) delete_option( 'libreevents_waitlist_' . $key );
		return $waitlist ? 'waitlisted' : 'attending';
	}

	private static function guest_keys( $prefix, $waitlist = false ) {
		global $wpdb;
		// WordPress assigns option IDs on confirmation, so administrators see the queue in order.
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s ORDER BY option_id",
			$wpdb->esc_like( ( $waitlist ? 'libreevents_waitlist_' : 'libreevents_guest_' ) . $prefix ) . '%' ) );
	}

	public static function guests( $id, $waitlist = false ) {
		return wp_list_pluck( array_map( 'get_option', self::guest_keys( $id . '_', $waitlist ) ), 'email' );
	}

	public static function cleanup() {
		global $wpdb;
		foreach ( array_merge( self::guest_keys( '' ), self::guest_keys( '', true ) ) as $key ) {
			$id = (int) explode( '_', $key )[2];
			$end = get_post_meta( $id, LibreEvents_Storage::META . 'end_ts', true ) ?: get_post_meta( $id, LibreEvents_Storage::META . 'start_ts', true );
			if ( (int) $end < time() - 30 * DAY_IN_SECONDS ) delete_option( $key );
		}
		// Cached requests expire automatically, but their index entries are options.
		$expired = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_name FROM $wpdb->options WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_value < %d",
			$wpdb->esc_like( 'libreevents_pending_ref_' ) . '%', $wpdb->esc_like( 'libreevents_booking_ref_' ) . '%', time()
		) );
		foreach ( $expired as $name ) {
			delete_option( $name );
		}
	}

	public static function coordinates( $value ) {
		$pair = array_map( 'trim', explode( ',', (string) $value ) );
		if ( 2 !== count( $pair ) || ! is_numeric( $pair[0] ) || ! is_numeric( $pair[1] )
			|| abs( $pair[0] ) > 90 || abs( $pair[1] ) > 180 ) return null;
		return array_map( 'floatval', $pair );
	}

	public static function point( $id ) {
		$manual = get_post_meta( $id, LibreEvents_Storage::EXTRA . 'point', true );
		if ( '' !== $manual ) return self::coordinates( $manual );
		if ( metadata_exists( 'post', $id, LibreEvents_Storage::META . 'import_point' ) ) {
			return self::coordinates( get_post_meta( $id, LibreEvents_Storage::META . 'import_point', true ) );
		}
		$venues = get_the_terms( $id, LibreEvents_Storage::VENUE );
		if ( ! is_array( $venues ) || ! $venues ) return null;
		$term = $venues[0]->term_id;
		return self::coordinates( get_term_meta( $term, LibreEvents_Storage::TERM_META . LibreEvents_Storage::VENUE . '_lat', true ) . ',' . get_term_meta( $term, LibreEvents_Storage::TERM_META . LibreEvents_Storage::VENUE . '_lng', true ) );
	}

	public static function map( $rows ) {
		$locations = array();
		foreach ( $rows as $row ) {
			$point = self::point( $row['id'] );
			if ( $point && self::open( $row['id'] ) ) $locations[] = array( 'point' => $point, 'title' => $row['title'], 'url' => $row['url'] );
		}
		if ( ! $locations ) return;
		?>
		<details class="efc-locations">
			<summary><?php esc_html_e( 'Map of events on this page', 'libreevents-calendar' ); ?> · OpenStreetMap</summary>
			<div class="efc-map" data-points="<?php echo esc_attr( wp_json_encode( $locations ) ); ?>"></div>
			<a href="https://www.openstreetmap.org/copyright">© OpenStreetMap contributors</a>
			<ol><?php foreach ( $locations as $place ) : ?>
				<li><a href="<?php echo esc_url( 'https://www.openstreetmap.org/?mlat=' . $place['point'][0] . '&mlon=' . $place['point'][1] ); ?>"><?php echo esc_html( $place['title'] ); ?></a></li>
			<?php endforeach; ?></ol>
		</details>
		<?php
	}

	private static function fetch( $url ) {
		$response = wp_safe_remote_get( $url, array(
			'timeout' => 3, 'limit_response_size' => 524288, 'user-agent' => 'LibreEventsCalendar/' . LIBREEVENTS_CALENDAR_VERSION . ' (' . home_url() . ')',
		) );
		return 200 === wp_remote_retrieve_response_code( $response ) ? wp_remote_retrieve_body( $response ) : '';
	}

	public static function conditions( $id ) {
		// Legacy installations had weather on by default. Require explicit consent on upgrade too.
		if ( empty( LibreEvents_Calendar_Plugin::settings()['enable_conditions'] ) ) return array();
		$point = self::point( $id );
		$start = (int) get_post_meta( $id, LibreEvents_Storage::META . 'start_ts', true );
		if ( ! $point || ! self::open( $id ) || $start > time() + 9 * DAY_IN_SECONDS ) return array();
		$pos = sprintf( 'lat=%.4F&lon=%.4F', $point[0], $point[1] );
		$key = 'libreevents_conditions_' . md5( $pos . $start . wp_timezone_string() . get_locale() );
		$cached = get_transient( $key );
		if ( false !== $cached ) return $cached;
		$lines = array();
		set_transient( $key, array(), MINUTE_IN_SECONDS );
		$weather = json_decode( self::fetch( 'https://api.met.no/weatherapi/locationforecast/2.0/compact?' . $pos ), true );
		$nearest = 3 * HOUR_IN_SECONDS + 1;
		foreach ( $weather['properties']['timeseries'] ?? array() as $sample ) {
			$t = strtotime( $sample['time'] ?? '' );
			$d = $sample['data']['instant']['details'] ?? array();
			if ( ! $t || abs( $t - $start ) >= $nearest || ! isset( $d['air_temperature'], $d['wind_speed'] ) ) continue;
			$nearest = abs( $t - $start );
			$lines['MET Norway'] = wp_date( 'j M H:i', $t ) . ' · ' . (float) $d['air_temperature'] . ' °C · ' . (float) $d['wind_speed'] . ' m/s';
		}
		// Only request Norwegian tidal predictions for locations in the region.
		if ( $point[0] >= 57 && $point[0] <= 72 && $point[1] >= 4 && $point[1] <= 32 ) {
			$day = wp_date( 'Y-m-d', $start );
			$from = new DateTimeImmutable( $day, wp_timezone() );
			$url = 'https://vannstand.kartverket.no/tideapi.php?' . $pos . '&datatype=tab&refcode=cd&lang=nb&interval=10&dst=0&tzone=0&tide_request=locationdata'
				. '&fromtime=' . rawurlencode( gmdate( 'Y-m-d\TH:i', $from->getTimestamp() ) )
				. '&totime=' . rawurlencode( gmdate( 'Y-m-d\TH:i', $from->modify( '+1 day' )->getTimestamp() ) );
			$xml = self::fetch( $url );
			$levels = array();
			if ( $xml && class_exists( 'DOMDocument' ) ) {
				$doc = new DOMDocument();
				if ( $doc->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ) ) {
					foreach ( $doc->getElementsByTagName( 'waterlevel' ) as $level ) {
						$t = strtotime( $level->getAttribute( 'time' ) );
						$flag = $level->getAttribute( 'flag' );
						if ( ! $t || wp_date( 'Y-m-d', $t ) !== $day || ! in_array( $flag, array( 'high', 'low' ), true ) ) continue;
						$levels[] = ( 'high' === $flag ? __( 'High tide', 'libreevents-calendar' ) : __( 'Low tide', 'libreevents-calendar' ) ) . ' ' . wp_date( 'H:i', $t );
					}
				}
			}
			if ( $levels ) $lines['Kartverket'] = wp_date( 'j M', $start ) . ' · ' . implode( ' · ', $levels );
		}
		set_transient( $key, $lines, $lines ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $lines;
	}
}
