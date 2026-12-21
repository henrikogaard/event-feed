<?php
/** Opt-in event updates, reminders and weekly summaries. */
if ( ! defined( 'ABSPATH' ) ) exit;

final class Event_Feed_Calendar_Bulletins {
	public static function init() {
		add_action( 'wp_loaded', array( __CLASS__, 'schedule' ) );
		add_action( 'efc_hourly', array( __CLASS__, 'tick' ) );
		add_action( 'efc_monday', array( __CLASS__, 'weekly' ) );
		add_action( 'pre_post_update', array( __CLASS__, 'before' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'before' ) );
		add_action( 'efc_check_change', array( __CLASS__, 'changed' ) );
		add_action( 'efc_send_batch', array( __CLASS__, 'batch' ), 10, 2 );
	}

	public static function schedule() {
		if ( ! wp_next_scheduled( 'efc_hourly' ) ) {
			wp_schedule_event( time() + 300, 'hourly', 'efc_hourly' );
		}
		if ( ! wp_next_scheduled( 'efc_monday' ) ) {
			$mon = new DateTimeImmutable( 'monday this week 08:00', wp_timezone() );
			wp_schedule_single_event( ( $mon->getTimestamp() > time() ? $mon : $mon->modify( '+1 week' ) )->getTimestamp(), 'efc_monday' );
		}
	}

	public static function preferences( $kinds, $frequency, $changes, $remind ) {
		return array(
			'kinds' => array_values( array_intersect( array_keys( Event_Feed_Calendar_Plugin::filters() ), $kinds ) ),
			'frequency' => 'weekly' === $frequency ? 'weekly' : 'instant',
			'changes' => $changes, 'remind' => $remind,
		);
	}

	public static function describe( $prefs ) {
		$labels = wp_list_pluck( Event_Feed_Calendar_Plugin::filters(), 'label' );
		return implode( ' · ', array_filter( array(
			'weekly' === $prefs['frequency'] ? __( 'Weekly digest', 'event-feed-calendar' ) : __( 'Each new event', 'event-feed-calendar' ),
			$prefs['kinds'] ? implode( ', ', array_intersect_key( $labels, array_flip( $prefs['kinds'] ) ) ) : __( 'All events', 'event-feed-calendar' ),
			$prefs['changes'] ? __( 'Changes and cancellations', 'event-feed-calendar' ) : '',
			$prefs['remind'] ? __( '24-hour reminders', 'event-feed-calendar' ) : '',
		) ) );
	}

	public static function kinds( $id ) {
		$terms = get_the_terms( $id, 'ef_event_cat' );
		$slugs = is_array( $terms ) ? wp_list_pluck( $terms, 'slug' ) : array();
		$matched = array();
		foreach ( Event_Feed_Calendar_Plugin::filters() as $key => $filter ) {
			if ( Event_Feed_Calendar::matches_kind( get_post_field( 'post_title', $id ), $slugs, $filter ) ) $matched[] = $key;
		}
		return $matched;
	}

	public static function wants( $row, $type, $kinds ) {
		$p = $row['prefs'] ?? array();
		$mode = $p['frequency'] ?? 'instant';
		$yes = in_array( $type, array( 'weekly', 'instant' ), true ) ? $type === $mode : ! empty( $p[ $type ] );
		return $yes && ( empty( $p['kinds'] ) || array_intersect( $p['kinds'], $kinds ) );
	}

	private static function snapshot( $id ) {
		$post = get_post( $id );
		if ( ! $post || 'ef_event' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) return null;
		list( , $body ) = Event_Feed_Calendar_Alerts::event_message( $post );
		return array( 'event' => $id, 'title' => sanitize_text_field( $post->post_title ), 'body' => $body,
			'start' => (int) get_post_meta( $id, '_ef_start_ts', true ), 'end' => (int) get_post_meta( $id, '_ef_end_ts', true ),
			'details' => md5( $post->post_content . wp_json_encode( Event_Feed_Calendar_Hub::point( $id ) ) ), 'kinds' => self::kinds( $id ) );
	}

	// Capture the public version before WordPress or the importer writes new metadata.
	public static function before( $id ) {
		if ( 'ef_event' !== get_post_type( $id ) || ! Event_Feed_Calendar_Plugin::settings()['email_alerts'] ) return;
		$old = self::snapshot( $id );
		$delivery = get_post_meta( $id, '_efc_delivery', true );
		if ( ! $old || $old['start'] <= time() || ( $delivery && empty( $delivery['after'] ) && wp_next_scheduled( Event_Feed_Calendar_Alerts::HOOK, array( $id ) ) ) ) return;
		$key = 'efc_before_' . $id;
		if ( ! get_transient( $key ) ) {
			set_transient( $key, array( $old, Event_Feed_Calendar_Plugin::settings()['email_alerts'], time() ), DAY_IN_SECONDS );
		}
		if ( ! wp_next_scheduled( 'efc_check_change', array( $id ) ) ) {
			wp_schedule_single_event( time() + 90, 'efc_check_change', array( $id ) );
		}
	}

	public static function changed( $id ) {
		$key = 'efc_before_' . $id;
		$before = get_transient( $key );
		if ( ! $before || ! delete_transient( $key ) ) return;
		list( $old, $generation, $at ) = $before;
		$current = self::snapshot( $id );
		if ( $generation !== Event_Feed_Calendar_Plugin::settings()['email_alerts'] || $current === $old ) return;
		$event = $current ?: $old;
		$event['kinds'] = array_merge( $event['kinds'], $old['kinds'] );
		$event['cancelled'] = ! $current;
		if ( ! $current ) {
			$event['body'] = $old['title'] . "\n" . wp_date( 'j M Y H:i', $old['start'] ) . "\n" . get_post_type_archive_link( 'ef_event' );
		}
		self::send( 'changes', array( $event ), $at );
	}

	public static function tick() {
		Event_Feed_Calendar_Hub::cleanup();
		if ( ! Event_Feed_Calendar_Plugin::settings()['email_alerts'] ) return;
		$now = time();
		foreach ( Event_Feed_Calendar::range_query( $now, $now + DAY_IN_SECONDS ) as $id ) {
			$start = (int) get_post_meta( $id, '_ef_start_ts', true );
			if ( $start <= $now + 22 * HOUR_IN_SECONDS || get_post_meta( $id, '_efc_reminded', true ) == $start ) continue;
			update_post_meta( $id, '_efc_reminded', $start );
			self::send( 'remind', array( self::snapshot( $id ) ), $now );
		}
	}

	public static function weekly() {
		self::schedule();
		if ( ! Event_Feed_Calendar_Plugin::settings()['email_alerts'] ) return;
		$now = time();
		$week = wp_date( 'o-W' );
		if ( get_option( 'efc_digest_week' ) === $week ) return;
		update_option( 'efc_digest_week', $week, false );
		$events = array();
		foreach ( Event_Feed_Calendar::range_query( $now, $now + WEEK_IN_SECONDS ) as $id ) {
			$e = self::snapshot( $id );
			if ( $e && $e['start'] > $now ) $events[] = $e;
		}
		if ( $events ) self::send( 'weekly', $events, $now );
	}

	private static function send( $type, $events, $at ) {
		$key = 'efc_broadcast_' . wp_generate_uuid4();
		$generation = Event_Feed_Calendar_Plugin::settings()['email_alerts'];
		if ( ! $generation || ! $events[0] ) return;
		add_option( $key, compact( 'generation', 'type', 'events', 'at' ), '', false );
		self::batch( $key, 0 );
	}

	public static function batch( $key, $cursor ) {
		global $wpdb;
		$job = get_option( $key );
		if ( ! $job || ( $job['cursor'] ?? 0 ) !== $cursor || ! delete_option( $key ) ) return;
		if ( ! $job['generation'] || $job['generation'] !== Event_Feed_Calendar_Plugin::settings()['email_alerts'] || $job['at'] < time() - DAY_IN_SECONDS ) return;
		$type = $job['type'];
		$events = array();
		foreach ( $job['events'] as $e ) {
			if ( ! empty( $e['cancelled'] ) ) {
				if ( ! self::snapshot( $e['event'] ) ) $events[] = $e;
			} elseif ( ( 'changes' === $type || Event_Feed_Calendar_Hub::open( $e['event'] ) ) && $e['start'] == get_post_meta( $e['event'], '_ef_start_ts', true ) ) {
				$current = self::snapshot( $e['event'] );
				if ( $current ) {
					if ( 'changes' === $type ) $current['kinds'] = $e['kinds'];
					$events[] = $current;
				}
			}
		}
		if ( ! $events ) return;
		$subject = array(
			'weekly' => __( 'This week’s events', 'event-feed-calendar' ),
			'remind' => __( 'Event reminder', 'event-feed-calendar' ),
			'changes' => empty( $events[0]['cancelled'] ) ? __( 'Event updated', 'event-feed-calendar' ) : __( 'Event cancelled or withdrawn', 'event-feed-calendar' ),
		);
		$subject = $subject[ $type ] . ' — ' . ( 'weekly' === $type ? get_bloginfo( 'name' ) : $events[0]['title'] );
		$batch = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_id, option_name FROM $wpdb->options WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id LIMIT 20",
			$wpdb->esc_like( Event_Feed_Calendar_Alerts::PREFIX ) . '%', $cursor
		) );
		foreach ( $batch as $subscriber ) {
			$row = get_option( $subscriber->option_name );
			if ( ! $row || $row['confirmed'] > $job['at'] ) continue;
			$bodies = array();
			foreach ( $events as $event ) {
				if ( self::wants( $row, $type, $event['kinds'] ) ) $bodies[] = $event['body'];
			}
			if ( ! $bodies ) continue;
			$hash = substr( $subscriber->option_name, strlen( Event_Feed_Calendar_Alerts::PREFIX ) );
			if ( ! Event_Feed_Calendar_Alerts::notify( $row, $hash, $subject, implode( "\n\n", $bodies ) ) ) {
				Event_Feed_Calendar_Importer::log( 'Failed to send ' . $type . ' notification', 'warning' );
			}
		}
		if ( count( $batch ) === 20 ) {
			$job['cursor'] = (int) end( $batch )->option_id;
			add_option( $key, $job, '', false );
			wp_schedule_single_event( time() + 60, 'efc_send_batch', array( $key, $job['cursor'] ) );
		}
	}
}
