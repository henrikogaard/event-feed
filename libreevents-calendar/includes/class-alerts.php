<?php
/** Confirmed, opt-in alerts for newly published events. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Alerts {
	const PREFIX = 'libreevents_subscriber_';
	const HOOK = 'libreevents_notify';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'privacy_policy' ) );
		add_action( 'admin_post_libreevents_alerts', array( __CLASS__, 'handle' ) );
		add_action( 'admin_post_libreevents_test_alert', array( __CLASS__, 'test_alert' ) );
		add_action( 'admin_post_nopriv_libreevents_alerts', array( __CLASS__, 'handle' ) );
		add_action( 'transition_post_status', array( __CLASS__, 'published' ), 10, 3 );
		add_action( self::HOOK, array( __CLASS__, 'deliver' ) );
	}

	public static function privacy_policy() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) return;
		$content = array(
			'<p class="privacy-policy-tutorial">' . __( 'Keep the paragraphs that apply to your calendar. Add details of your event sources and email provider.', 'libreevents-calendar' ) . '</p>',
			__( 'Events we import may include organizer names, email addresses, photos and venue details. These may appear on public event pages or in calendar feeds. Contact us to request a correction or removal.', 'libreevents-calendar' ),
			__( 'We use your email address to confirm event alerts and RSVPs through our email provider. Unconfirmed requests expire after 24 hours. To limit abuse, we count requests using a hash of your IP address for 15 minutes and a hash of your email address for up to 24 hours.', 'libreevents-calendar' ),
			__( 'We store your confirmed email address, confirmation date and alert preferences until you unsubscribe or an administrator removes your subscription. Site administrators can export the subscriber list. Each alert contains an unsubscribe link.', 'libreevents-calendar' ),
			__( 'RSVPs and waiting lists are separate from email alerts. Site administrators can see your email address on the relevant list. Use the link in your confirmation email to withdraw. Scheduled cleanup removes both lists 30 days after the event.', 'libreevents-calendar' ),
			__( 'When an event uses a cover image from another website, your browser requests the image from that website. The image host receives your IP address and may receive the referring site.', 'libreevents-calendar' ),
			__( 'Opening the event map requests map tiles from OpenStreetMap. Your browser sends your IP address and the map area and may send the referring site. Directions, calendar and sharing links pass the selected venue, calendar or event link to the service you choose.', 'libreevents-calendar' ),
			__( 'For forecasts, our server sends event coordinates and our site URL to MET Norway. For local tides, it also sends the event date range, coordinates and our site URL to Kartverket.', 'libreevents-calendar' ),
		);
		wp_add_privacy_policy_content( 'LibreEvents Calendar', wp_kses_post( wpautop( implode( "\n\n", $content ), false ) ) );
	}

	public static function uninstall() {
		global $wpdb;
		wp_unschedule_hook( self::HOOK );
		delete_option( 'libreevents_alert_key' );
		delete_option( 'libreevents_digest_week' );
		delete_post_meta_by_key( '_libreevents_delivery' );
		foreach ( array( self::PREFIX, 'libreevents_history_', 'libreevents_guest_', 'libreevents_waitlist_', 'libreevents_broadcast_', '_transient_libreevents_before_', 'libreevents_booking_ref_', '_transient_libreevents_booking_', '_transient_libreevents_conditions_', 'libreevents_pending_ref_', '_transient_libreevents_pending_', '_transient_libreevents_cooldown_', '_transient_libreevents_daily_', '_transient_libreevents_rate_' ) as $prefix ) {
			$names = $wpdb->get_col( $wpdb->prepare(
				"SELECT option_name FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like( $prefix ) . '%'
			) );
			foreach ( $names as $name ) {
				if ( 'libreevents_pending_ref_' === $prefix ) {
					self::forget_pending( substr( $name, strlen( $prefix ) ) );
				} elseif ( 'libreevents_booking_ref_' === $prefix ) {
					LibreEvents_Calendar_Hub::forget_booking( substr( $name, strlen( $prefix ) ) );
				} elseif ( 0 === strpos( $prefix, 'libreevents_' ) ) {
					delete_option( $name );
				} else {
					delete_transient( substr( $name, strlen( '_transient_' ) ) );
				}
			}
		}
	}

	private static function generation() {
		return LibreEvents_Calendar_Plugin::settings()['email_alerts'];
	}

	public static function handle() {
		// Signup forms use a nonce. Email actions use their own proofs and work after sign-out.
		$signup = isset( $_POST['_libreevents_signup'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_libreevents_signup'] ) ), 'libreevents_signup' );
		$mode = sanitize_key( wp_unslash( $_POST['libreevents_mode'] ?? '' ) );
		$code = sanitize_text_field( wp_unslash( $_POST['libreevents_code'] ?? '' ) );
		$result = 'invalid';
		if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			if ( in_array( $mode, array( 'attend', 'leave', 'wait', 'unwait' ), true ) ) {
				$result = LibreEvents_Calendar_Hub::respond( $mode, $code );
			} elseif ( 'unsubscribe' === $mode && preg_match( '/^([a-f0-9]{64})\.([a-f0-9]{64})$/D', $code, $m ) ) {
				$key = self::PREFIX . $m[1];
				$row = get_option( $key );
				if ( $row && hash_equals( self::signature( $row ), $m[2] ) && delete_option( $key ) ) {
					self::forget_pending( $m[1] );
					$result = 'removed';
				}
			} elseif ( self::generation() && 'confirm' === $mode && preg_match( '/^([a-f0-9]{64})\.([a-f0-9]{64})$/D', $code, $m ) ) {
				$key = 'libreevents_pending_' . $m[1];
				$row = get_transient( $key );
				if ( $row && hash_equals( $row['proof'], hash( 'sha256', $m[2] ) ) && self::generation() === $row['generation'] ) {
					$name = self::PREFIX . $m[1];
					$existing = get_option( $name );
					if ( ( $row['previous'] ?? '' ) === ( $existing['salt'] ?? '' ) && delete_transient( $key ) ) {
						$record = $existing ?: array( 'email' => $row['email'], 'confirmed' => time(), 'salt' => bin2hex( random_bytes( 32 ) ) );
						$record['prefs'] = $row['prefs'] ?? array();
						update_option( $name, $record, false );
						delete_option( 'libreevents_pending_ref_' . $m[1] );
						$result = 'confirmed';
					}
				}
			} elseif ( $signup && self::generation() && in_array( $mode, array( 'signup', 'rsvp', 'waitlist' ), true )
				&& is_string( $_POST['libreevents_email'] ?? null ) && is_string( $_POST['libreevents_website'] ?? null ) ) {
				// A filled honeypot gets the normal response without queuing mail.
				$result = 'requested';
				if ( '' === $_POST['libreevents_website'] ) {
					$email = sanitize_email( wp_unslash( $_POST['libreevents_email'] ) );
					// Never send a message to a different address after sanitization.
					if ( wp_slash( $email ) !== $_POST['libreevents_email'] ) {
						$email = '';
					}
					if ( 'signup' !== $mode ) {
						$event = filter_var( wp_unslash( $_POST['event'] ?? 0 ), FILTER_VALIDATE_INT );
						$result = self::request_confirmation( $email, null, (int) $event, false, 'waitlist' === $mode );
					} else {
						$prefs = LibreEvents_Calendar_Bulletins::preferences(
							array_map( 'sanitize_key', (array) wp_unslash( $_POST['kinds'] ?? array() ) ),
							sanitize_key( wp_unslash( $_POST['frequency'] ?? '' ) ),
							! empty( $_POST['changes'] ), ! empty( $_POST['remind'] )
						);
						$result = self::request_confirmation( $email, $prefs, null, ! empty( $_POST['libreevents_preferences'] ) );
					}
				}
				if ( 'waitlist' === $mode && 'requested' === $result ) $result = 'waitrequested';
			}
		}
		wp_safe_redirect( add_query_arg( 'libreevents_alert', $result, get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE ) ) . '#efc-alerts', 303 );
		exit;
	}

	private static function signature( $row ) {
		return hash_hmac( 'sha256', $row['email'], $row['salt'] );
	}

	public static function forget_pending( $id ) {
		delete_transient( 'libreevents_pending_' . $id );
		delete_option( 'libreevents_pending_ref_' . $id );
	}

	public static function request_confirmation( $email, $prefs = null, $event = null, $change_preferences = false, $waitlist = false ) {
		$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
		if ( ! self::generation() || strlen( $email ) > 254 || ! is_email( $email ) ) {
			return 'invalid';
		}
		// Keep the subscriber index stable across WordPress salt rotations.
		if ( ! get_option( 'libreevents_alert_key' ) ) {
			add_option( 'libreevents_alert_key', bin2hex( random_bytes( 32 ) ), '', false );
		}
		$id = hash_hmac( 'sha256', $email, get_option( 'libreevents_alert_key' ) );
		$bucket = 'libreevents_rate_' . wp_hash( sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ) );
		$count = (int) get_transient( $bucket );
		$existing = get_option( self::PREFIX . $id );
		if ( null !== $event && LibreEvents_Calendar_Hub::registration_mode( $event ) !== ( $waitlist ? 'waitlist' : 'rsvp' ) ) return 'invalid';
		$cooldown = 'libreevents_cooldown_' . $id . ( $event ? '_' . $event : '' );
		if ( $count >= 5 || get_transient( $cooldown ) || ( ! $event && $existing && ( ! $change_preferences || $prefs === ( $existing['prefs'] ?? array() ) ) ) ) {
			return 'requested';
		}
		// Count across IPs and invitations. Expire each send independently.
		$daily_key = 'libreevents_daily_' . $id;
		$now = time();
		$sent = array_values( array_filter( get_transient( $daily_key ) ?: array(), static function ( $timestamp ) use ( $now ) {
			return $timestamp > $now - DAY_IN_SECONDS;
		} ) );
		if ( count( $sent ) >= 3 || ! set_transient( $cooldown, true, 15 * MINUTE_IN_SECONDS ) ) {
			return 'requested';
		}
		set_transient( $bucket, $count + 1, 15 * MINUTE_IN_SECONDS );
		$code = bin2hex( random_bytes( 32 ) );
		$pending = array( 'email' => $email, 'proof' => hash( 'sha256', $code ), 'generation' => self::generation() );
		if ( $event ) {
			if ( ! LibreEvents_Calendar_Hub::invite( $event, $id, $pending, $code, $waitlist ) ) {
				delete_transient( $cooldown );
				return 'failed';
			}
		} elseif ( ! self::confirmation_mail( $id, $pending, $existing, $prefs, $code ) ) {
			delete_transient( $cooldown );
			return 'failed';
		}
		$sent[] = $now;
		set_transient( $daily_key, $sent, DAY_IN_SECONDS );
		return 'requested';
	}

	private static function confirmation_mail( $id, $pending, $existing, $prefs, $code ) {
		$email = $pending['email'];
		$pending['previous'] = $existing['salt'] ?? '';
		$pending['prefs'] = $prefs;
		$pending['expires'] = time() + DAY_IN_SECONDS;
		if ( ! set_transient( 'libreevents_pending_' . $id, $pending, DAY_IN_SECONDS ) ) {
			return false;
		}
		// External object caches cannot enumerate transients. Index only opaque IDs.
		if ( wp_using_ext_object_cache() ) {
			update_option( 'libreevents_pending_ref_' . $id, $pending['expires'], false );
		}
		$url = get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE ) . '#efc-confirm=' . $id . '.' . $code;
		/* translators: %s: Site name. */
		$subject = sprintf( __( 'Confirm event alerts for %s', 'libreevents-calendar' ), get_bloginfo( 'name' ) );
		$body = __( 'Confirm within 24 hours to receive email about new events. If you did not ask for this, ignore this message.', 'libreevents-calendar' );
		if ( $prefs ) $body .= "\n\n" . LibreEvents_Calendar_Bulletins::describe( $prefs );
		if ( wp_mail( $email, $subject, $body . "\n\n" . $url ) ) return true;
		self::forget_pending( $id );
		return false;
	}

	// Imports save dates after wp_insert_post. Defer eligibility checks until the cron callback.
	public static function published( $new, $old, $post ) {
		if ( LibreEvents_Calendar_Post_Types::PTYPE !== $post->post_type ) {
			return;
		}
		// Older installations have no publication marker. Learn it on the first
		// edit or withdrawal, including feed entries drafted before the upgrade.
		if ( 'publish' === $old || 'publish' === get_post_meta( $post->ID, LibreEvents_Storage::META . 'removed_status', true ) ) {
			add_post_meta( $post->ID, LibreEvents_Storage::EXTRA . 'seen_publication', 1, true );
			return;
		}
		if ( 'publish' !== $new ) {
			return;
		}
		if ( ! add_post_meta( $post->ID, LibreEvents_Storage::EXTRA . 'seen_publication', 1, true ) || ! self::generation() || '' !== $post->post_password ) {
			return;
		}
		global $wpdb;
		$last = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT MAX(option_id) FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like( self::PREFIX ) . '%'
		) );
		if ( ! $last ) {
			return;
		}
		update_post_meta( $post->ID, '_libreevents_delivery', array( 'generation' => self::generation(), 'last' => $last, 'after' => 0 ) );
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK, array( $post->ID ) );
	}

	public static function event_message( $post ) {
		$id = $post->ID;
		$details = LibreEvents_Calendar::event_details( $id );
		$title = sanitize_text_field( wp_specialchars_decode( $post->post_title, ENT_QUOTES ) );
		/* translators: 1: Site name, 2: Event title. */
		$subject = sprintf( __( 'New event at %1$s — %2$s', 'libreevents-calendar' ), get_bloginfo( 'name' ), $title );
		$body = implode( "\n", array_filter( array(
			$title, html_entity_decode( wp_strip_all_tags( $details['when'] ), ENT_QUOTES, 'UTF-8' ),
			$details['venue']['name'] ?? '', get_permalink( $id ),
		) ) );
		return array( $subject, $body );
	}

	public static function test_alert() {
		if ( ! current_user_can( 'manage_options' ) || 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_libreevents_test_nonce'] ?? '' ) ), 'libreevents_test_alert' ) ) {
			wp_die( esc_html__( 'You cannot send this test email.', 'libreevents-calendar' ), '', array( 'response' => 403 ) );
		}

		$events = get_posts( array(
			'post_type'    => LibreEvents_Calendar_Post_Types::PTYPE,
			'post_status'  => 'publish',
			'has_password' => false,
			'numberposts'  => 1,
		) );
		if ( $events ) {
			list( $subject, $body ) = self::event_message( $events[0] );
		} else {
			/* translators: %s: Site name. */
			$subject = sprintf( __( 'Event alerts for %s', 'libreevents-calendar' ), get_bloginfo( 'name' ) );
			$body = get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE );
		}
		$intro = __( 'This is a test of the calendar email alert. No new event or subscription was created.', 'libreevents-calendar' );
		$email = wp_get_current_user()->user_email;
		$accepted = is_email( $email ) && wp_mail( $email, '[TEST] ' . $subject, $intro . "\n\n" . $body );
		wp_safe_redirect( add_query_arg( 'libreevents_test_mail', $accepted ? 'accepted' : 'failed', LibreEvents_Calendar_Admin::page_url() ), 303 );
		exit;
	}

	public static function deliver( $id ) {
		global $wpdb;
		$state = get_post_meta( $id, '_libreevents_delivery', true );
		// Claim this batch once, even if two cron workers receive the same event.
		if ( ! $state || ! delete_post_meta( $id, '_libreevents_delivery', $state ) ) {
			return;
		}
		$post = get_post( $id );
		if ( ! $post || LibreEvents_Calendar_Post_Types::PTYPE !== $post->post_type || 'publish' !== $post->post_status
			|| '' !== $post->post_password || self::generation() !== $state['generation']
			|| get_post_meta( $id, LibreEvents_Storage::META . 'migrated_from', true ) || (int) get_post_meta( $id, LibreEvents_Storage::META . 'start_ts', true ) <= time() ) {
			return;
		}
		$batch = $wpdb->get_results( $wpdb->prepare(
			"SELECT option_id, option_name FROM $wpdb->options WHERE option_name LIKE %s
			 AND option_id > %d AND option_id <= %d ORDER BY option_id LIMIT 20",
			$wpdb->esc_like( self::PREFIX ) . '%', $state['after'], $state['last']
		) );
		list( $subject, $body ) = self::event_message( $post );
		$history = get_option( 'libreevents_history_' . $id, array( 'accepted' => 0, 'failed' => 0, 'last' => 0 ) );
		$kinds = LibreEvents_Calendar_Bulletins::kinds( $id );
		$attempted = false;
		foreach ( $batch as $recipient ) {
			$state['after'] = (int) $recipient->option_id;
			$row = get_option( $recipient->option_name );
			if ( ! $row || ! LibreEvents_Calendar_Bulletins::wants( $row, 'instant', $kinds ) ) {
				continue;
			}
			$key = substr( $recipient->option_name, strlen( self::PREFIX ) );
			$attempted = true;
			if ( ! self::notify( $row, $key, $subject, $body ) ) {
				$history['failed']++;
				LibreEvents_Calendar_Importer::log( 'Event notification failed for event ' . $id, 'warning' );
			} else {
				$history['accepted']++;
				$history['last'] = time();
			}
		}
		if ( $attempted ) {
			$history['attempted'] = time();
			update_option( 'libreevents_history_' . $id, $history, false );
		}
		if ( 20 === count( $batch ) && $state['after'] < $state['last'] ) {
			update_post_meta( $id, '_libreevents_delivery', $state );
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK, array( $id ) );
		}
	}

	public static function notify( $row, $key, $subject, $body ) {
		$link = get_post_type_archive_link( LibreEvents_Calendar_Post_Types::PTYPE ) . '#efc-unsubscribe=' . $key . '.' . self::signature( $row );
		return wp_mail( $row['email'], $subject, $body . "\n\n" . __( 'Unsubscribe', 'libreevents-calendar' ) . "\n" . $link );
	}
}
