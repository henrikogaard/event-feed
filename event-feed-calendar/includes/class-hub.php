<?php
/** Event participation and place information. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class Event_Feed_Calendar_Hub {
	public static function open( $id ) {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post && 'ef_event' === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password
			&& (int) get_post_meta( $id, '_ef_start_ts', true ) > time();
	}

	public static function can_join( $id ) {
		$s = Event_Feed_Calendar_Plugin::settings();
		return $s['email_alerts'] && ! $s['disable_rsvp'] && self::open( $id );
	}

	public static function invite( $event, $id, $pending, $code ) {
		$key = $event . '_' . $id;
		$transient = 'efc_booking_' . $key;
		if ( get_option( 'efc_guest_' . $key ) ) return true;
		$leave = bin2hex( random_bytes( 32 ) );
		$pending['leave'] = hash( 'sha256', $leave );
		if ( ! set_transient( $transient, $pending, DAY_IN_SECONDS ) ) return false;
		// Index opaque IDs so uninstall can remove pending RSVPs from external caches.
		if ( wp_using_ext_object_cache() ) {
			update_option( 'efc_booking_ref_' . $key, time() + DAY_IN_SECONDS, false );
		}
		$base = get_post_type_archive_link( 'ef_event' ) . '#efc-';
		$token = '=' . $event . '.' . $id . '.';
		$subject = __( 'Confirm attendance', 'event-feed-calendar' ) . ' — ' . sanitize_text_field( get_the_title( $event ) );
		$body = $subject . "\n" . get_permalink( $event ) . "\n\n"
			. __( 'Confirm within 24 hours and before the event starts. Ignore this message if you did not request it.', 'event-feed-calendar' )
			. "\n" . $base . 'attend' . $token . $code . "\n\n" . __( 'Withdraw my RSVP', 'event-feed-calendar' )
			. "\n" . $base . 'leave' . $token . $leave;
		if ( wp_mail( $pending['email'], $subject, $body ) ) return true;
		self::forget_booking( $key );
		return false;
	}

	public static function forget_booking( $key ) {
		$removed = delete_transient( 'efc_booking_' . $key );
		delete_option( 'efc_booking_ref_' . $key );
		return $removed;
	}

	public static function respond( $mode, $code ) {
		if ( ! preg_match( '/^(\d+)\.([a-f0-9]{64})\.([a-f0-9]{64})$/D', $code, $m ) ) return 'invalid';
		$key = $m[1] . '_' . $m[2];
		$guest = 'efc_guest_' . $key;
		$proof = hash( 'sha256', $m[3] );
		if ( 'leave' === $mode ) {
			$row = get_option( $guest );
			return $row && hash_equals( $row['leave'], $proof ) && delete_option( $guest ) ? 'left' : 'invalid';
		}
		$booking = 'efc_booking_' . $key;
		$row = get_transient( $booking );
		if ( ! $row || ! self::can_join( (int) $m[1] ) || $row['generation'] !== Event_Feed_Calendar_Plugin::settings()['email_alerts']
			|| ! hash_equals( $row['proof'], $proof ) || ! self::forget_booking( $key ) ) return 'invalid';
		return add_option( $guest, array( 'email' => $row['email'], 'leave' => $row['leave'] ), '', false ) ? 'attending' : 'invalid';
	}

	private static function guest_keys( $prefix ) {
		global $wpdb;
		return $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s",
			$wpdb->esc_like( 'efc_guest_' . $prefix ) . '%' ) );
	}

	public static function guests( $id ) {
		return wp_list_pluck( array_map( 'get_option', self::guest_keys( $id . '_' ) ), 'email' );
	}

	public static function cleanup() {
		global $wpdb;
		foreach ( self::guest_keys( '' ) as $key ) {
			$id = (int) explode( '_', $key )[2];
			$end = get_post_meta( $id, '_ef_end_ts', true ) ?: get_post_meta( $id, '_ef_start_ts', true );
			if ( (int) $end < time() - 30 * DAY_IN_SECONDS ) delete_option( $key );
		}
		// Cached requests expire automatically, but their index entries are options.
		$expired = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_name FROM $wpdb->options WHERE (option_name LIKE %s OR option_name LIKE %s) AND option_value < %d",
			$wpdb->esc_like( 'efc_pending_ref_' ) . '%', $wpdb->esc_like( 'efc_booking_ref_' ) . '%', time()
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
		$manual = get_post_meta( $id, '_efc_point', true );
		if ( '' !== $manual ) return self::coordinates( $manual );
		if ( metadata_exists( 'post', $id, '_ef_import_point' ) ) {
			return self::coordinates( get_post_meta( $id, '_ef_import_point', true ) );
		}
		$venues = get_the_terms( $id, 'ef_venue' );
		if ( ! is_array( $venues ) || ! $venues ) return null;
		$term = $venues[0]->term_id;
		return self::coordinates( get_term_meta( $term, '_ef_ef_venue_lat', true ) . ',' . get_term_meta( $term, '_ef_ef_venue_lng', true ) );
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
			<summary><?php esc_html_e( 'Map of events on this page', 'event-feed-calendar' ); ?> · OpenStreetMap</summary>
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
			'timeout' => 3, 'limit_response_size' => 524288, 'user-agent' => 'EventFeedCalendar/' . EVENT_FEED_CALENDAR_VERSION . ' (' . home_url() . ')',
		) );
		return 200 === wp_remote_retrieve_response_code( $response ) ? wp_remote_retrieve_body( $response ) : '';
	}

	public static function conditions( $id ) {
		// Legacy installations had weather on by default. Require explicit consent on upgrade too.
		if ( empty( Event_Feed_Calendar_Plugin::settings()['enable_conditions'] ) ) return array();
		$point = self::point( $id );
		$start = (int) get_post_meta( $id, '_ef_start_ts', true );
		if ( ! $point || ! self::open( $id ) || $start > time() + 9 * DAY_IN_SECONDS ) return array();
		$pos = sprintf( 'lat=%.4F&lon=%.4F', $point[0], $point[1] );
		$key = 'efc_conditions_' . md5( $pos . $start . wp_timezone_string() . get_locale() );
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
						$levels[] = ( 'high' === $flag ? __( 'High tide', 'event-feed-calendar' ) : __( 'Low tide', 'event-feed-calendar' ) ) . ' ' . wp_date( 'H:i', $t );
					}
				}
			}
			if ( $levels ) $lines['Kartverket'] = wp_date( 'j M', $start ) . ' · ' . implode( ' · ', $levels );
		}
		set_transient( $key, $lines, $lines ? HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
		return $lines;
	}
}
