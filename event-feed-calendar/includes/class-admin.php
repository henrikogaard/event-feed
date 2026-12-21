<?php
/**
 * Admin layer: settings page ("Feeds & Import"), feed actions, the event
 * meta box, admin list columns and the one-time migrator from
 * The Events Calendar.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Event_Feed_Calendar_Admin {

	const SLUG = 'efc-settings';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'import_notice' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_save_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate_batch' ) );

		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_ef_event', array( __CLASS__, 'save_meta_box' ), 10, 2 );

		add_filter( 'manage_ef_event_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_ef_event_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_filter( 'manage_edit-ef_event_sortable_columns', array( __CLASS__, 'sortable_columns' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'admin_sort' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'month_filter_dropdown' ) );

		add_action( 'admin_post_efc_run_now', array( __CLASS__, 'action_run_now' ) );
		add_action( 'admin_post_efc_test_feed', array( __CLASS__, 'action_test_feed' ) );
		add_action( 'admin_post_efc_upload_file', array( __CLASS__, 'action_upload_file' ) );
		add_action( 'admin_post_efc_clear_log', array( __CLASS__, 'action_clear_log' ) );
	}

	public static function import_problem( $last, $interval ) {
		return empty( $last['ok'] ) || ( $last['t'] ?? 0 ) < time() - max( 3600, 2 * $interval );
	}

	public static function import_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && ( Event_Feed_Calendar_Post_Types::PTYPE === $screen->post_type || 'ef_event_page_' . self::SLUG === $screen->id )
			&& ! Event_Feed_Calendar_Plugin::supports_scraping() && count( Event_Feed_Calendar_Plugin::get_feeds( true ) ) > count( Event_Feed_Calendar_Plugin::get_feeds() ) ) {
			printf( '<div class="notice notice-warning"><p><a href="%s">%s</a></p></div>', esc_url( self::page_url() ),
				esc_html__( 'This edition imports ICS only. Website and Facebook sources are paused. Saved sources and existing events are preserved.', 'event-feed-calendar' ) );
		}
		$state = get_option( Event_Feed_Calendar_Importer::OPT_STATE, array() );
		$interval = Event_Feed_Calendar_Plugin::settings()['interval'];
		foreach ( Event_Feed_Calendar_Plugin::get_feeds() as $feed ) {
			$last = $state[ $feed['id'] ]['last'] ?? array();
			$due = wp_next_scheduled( Event_Feed_Calendar_Plugin::CRON );
			if ( ! $last && $due && $due > time() - 900 ) {
				continue;
			}
			if ( self::import_problem( $last, $interval ) ) {
				printf( '<div class="notice notice-warning"><p><a href="%s">%s</a></p></div>', esc_url( self::page_url() ),
					esc_html__( 'Calendar import failed or is overdue. Check source status.', 'event-feed-calendar' ) );
				break;
			}
		}
	}

	public static function page_url() {
		return admin_url( 'edit.php?post_type=ef_event&page=' . self::SLUG );
	}

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=ef_event',
			__( 'Feeds & Import', 'event-feed-calendar' ),
			__( 'Feeds & Import', 'event-feed-calendar' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Save the settings form (posted from our page).
	 */
	public static function maybe_save_settings() {
		if ( ! isset( $_POST['efc_save_settings'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to manage these settings.' );
		}
		check_admin_referer( 'efc_settings', '_efc_nonce' );

		$old = Event_Feed_Calendar_Plugin::settings();
		$in = $_POST;
		$settings = array(
			'feeds_raw'        => trim( wp_strip_all_tags( wp_unslash( $in['efc_feeds'] ?? '' ) ) ),
			'post_status'      => in_array( isset( $in['efc_post_status'] ) ? $in['efc_post_status'] : '', array( 'publish', 'draft', 'pending' ), true ) ? $in['efc_post_status'] : 'publish',
			'removal'          => in_array( isset( $in['efc_removal'] ) ? $in['efc_removal'] : '', array( 'leave', 'draft', 'trash' ), true ) ? $in['efc_removal'] : 'draft',
			'backfill_days'    => max( 0, min( 365, (int) ( isset( $in['efc_backfill'] ) ? $in['efc_backfill'] : 30 ) ) ),
			'horizon_months'   => max( 1, min( 36, (int) ( isset( $in['efc_horizon'] ) ? $in['efc_horizon'] : 12 ) ) ),
			'category_default' => sanitize_text_field( wp_unslash( isset( $in['efc_category_default'] ) ? $in['efc_category_default'] : '' ) ),
			'week_start'       => isset( $in['efc_week_start'] ) && '0' === $in['efc_week_start'] ? 0 : 1,
			'email_alerts'     => empty( $in['efc_email_alerts'] ) ? '' : ( $old['email_alerts'] ?: wp_generate_uuid4() ),
			'filters'          => sanitize_textarea_field( wp_unslash( $in['efc_filters'] ?? '' ) ),
			'notice_art'       => empty( $in['efc_notice_art'] ) ? '' : 'diving',
			'disable_rsvp'     => ! empty( $in['efc_disable_rsvp'] ),
			'enable_conditions' => ! empty( $in['efc_enable_conditions'] ),
			'notice_title'     => sanitize_text_field( wp_unslash( $in['efc_notice_title'] ?? '' ) ),
			'notice_times'     => sanitize_textarea_field( wp_unslash( $in['efc_notice_times'] ?? '' ) ),
			'notice_text'      => wp_kses_post( wp_unslash( $in['efc_notice_text'] ?? '' ) ),
			'notice_filter'    => sanitize_key( $in['efc_notice_filter'] ?? '' ),
			'hide_categories'  => ! empty( $in['efc_hide_categories'] ),
			'image_hosts'      => sanitize_text_field( wp_unslash( $in['efc_image_hosts'] ?? '' ) ),
			'archive_view'     => isset( $in['efc_archive_view'] ) && 'list' === $in['efc_archive_view'] ? 'list' : 'grid',
			'list_per_page'    => max( 5, min( 200, (int) ( isset( $in['efc_list_per_page'] ) ? $in['efc_list_per_page'] : 25 ) ) ),
			'events_slug'      => sanitize_title( wp_unslash( $in['efc_events_slug'] ?? '' ) ) ?: 'events',
			'single_slug'      => sanitize_title( wp_unslash( $in['efc_single_slug'] ?? '' ) ),
		);
		$allowed = array( 900, 1800, 3600, 21600, 43200, 86400 );
		$interval = (int) ( isset( $in['efc_interval'] ) ? $in['efc_interval'] : 3600 );
		$settings['interval'] = in_array( $interval, $allowed, true ) ? $interval : 3600;

		if ( ! empty( $in['efc_schedule'] ) ) {
			$record = self::tec_source( absint( $in['efc_schedule'] ) );
			if ( $record ) {
				$settings['feeds_raw'] = trim( $settings['feeds_raw'] . "\n" . $record );
			}
		}
		update_option( Event_Feed_Calendar_Plugin::OPT_SETTINGS, $settings );
		if ( $settings['events_slug'] !== $old['events_slug'] || $settings['single_slug'] !== $old['single_slug'] ) {
			// Rebuild on the next request, after init registers the new slugs.
			delete_option( 'rewrite_rules' );
		}
		Event_Feed_Calendar_Plugin::reschedule();

		/* translators: %d: Number of active sources. */
		$msg = sprintf( __( 'Settings saved. Active sources: %d.', 'event-feed-calendar' ), count( Event_Feed_Calendar_Plugin::get_feeds() ) );
		foreach ( preg_split( '/\r\n|\r|\n/', $settings['feeds_raw'] ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && '#' !== $line[0] && ! Event_Feed_Calendar_Plugin::parse_source_line( $line ) ) {
				$msg .= ' ' . __( 'Some lines were not recognized. Check the source format.', 'event-feed-calendar' );
				break;
			}
		}
		set_transient( 'efc_notice', array( 'msg' => $msg, 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Event meta box.
	 */
	public static function add_meta_box() {
		add_meta_box(
			'efc_event_details',
			__( 'Event details', 'event-feed-calendar' ),
			array( __CLASS__, 'render_meta_box' ),
			Event_Feed_Calendar_Post_Types::PTYPE,
			'normal',
			'high'
		);
	}

	public static function render_meta_box( $post ) {
		wp_nonce_field( 'efc_event_details', '_efc_nonce' );
		$s   = (string) get_post_meta( $post->ID, '_ef_start_local', true );
		$e   = (string) get_post_meta( $post->ID, '_ef_end_local', true );
		$allday = '1' === get_post_meta( $post->ID, '_ef_all_day', true );
		$url = (string) get_post_meta( $post->ID, '_ef_url', true );
		$sd = $s ? substr( $s, 0, 10 ) : '';
		$st = $s && ! $allday ? substr( $s, 11, 5 ) : '';
		$ed = $e ? substr( $e, 0, 10 ) : '';
		$et = $e && ! $allday ? substr( $e, 11, 5 ) : '';
		$site_tz = get_post_meta( $post->ID, '_ef_tz', true ) ?: wp_timezone()->getName();
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="efc_sd"><?php esc_html_e( 'Start date', 'event-feed-calendar' ); ?></label></th>
				<td>
					<input type="text" id="efc_sd" name="efc_sd" value="<?php echo esc_attr( $sd ); ?>" placeholder="YYYY-MM-DD" class="medium-text" />
					<input type="text" name="efc_st" value="<?php echo esc_attr( $st ); ?>" placeholder="HH:MM" class="small-text" />
					<span class="description"><?php esc_html_e( 'Timezone:', 'event-feed-calendar' ); ?> <?php echo esc_html( $site_tz ); ?></span>
				</td>
			</tr>
			<tr>
				<th><label for="efc_ed"><?php esc_html_e( 'End date', 'event-feed-calendar' ); ?></label></th>
				<td>
					<input type="text" id="efc_ed" name="efc_ed" value="<?php echo esc_attr( $ed ); ?>" placeholder="YYYY-MM-DD" class="medium-text" />
					<input type="text" name="efc_et" value="<?php echo esc_attr( $et ); ?>" placeholder="HH:MM" class="small-text" />
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'All-day', 'event-feed-calendar' ); ?></th>
				<td><label><input type="checkbox" name="efc_allday" <?php checked( $allday ); ?> /> <?php esc_html_e( 'All-day event (times ignored)', 'event-feed-calendar' ); ?></label></td>
			</tr>
			<tr>
				<th><label for="efc_url"><?php esc_html_e( 'Event website', 'event-feed-calendar' ); ?></label></th>
				<td><input type="url" id="efc_url" name="efc_url" value="<?php echo esc_attr( $url ); ?>" class="regular-text" /></td>
			</tr>
			<?php if ( current_user_can( 'edit_post', $post->ID ) && get_post_meta( $post->ID, '_ef_hash', true ) ) :
				$modes = Event_Feed_Calendar_Edits::modes( $post->ID );
				$legend = __( 'Keep local values', 'event-feed-calendar' ); ?>
				<tr>
					<th scope="row"><?php echo esc_html( $legend ); ?></th>
					<td><fieldset>
						<legend class="screen-reader-text"><?php echo esc_html( $legend ); ?></legend>
						<p class="description"><?php esc_html_e( 'Editing a field protects it automatically. Uncheck it and save to use the source value on the next import. Cancellations still apply.', 'event-feed-calendar' ); ?></p>
						<div style="display:flex;flex-wrap:wrap;gap:8px 20px;margin-top:10px">
							<?php foreach ( Event_Feed_Calendar_Edits::labels() as $field => $label ) :
								$mode = $modes[ $field ] ?? ''; ?>
								<?php if ( 'local' === $mode ) : ?>
									<input type="hidden" name="efc_kept[<?php echo esc_attr( $field ); ?>]" value="1">
								<?php endif; ?>
								<label>
									<input type="checkbox" name="efc_keep[<?php echo esc_attr( $field ); ?>]" value="1" <?php checked( 'local', $mode ); ?>>
									<?php echo esc_html( $label ); ?>
									<?php if ( 'restore' === $mode ) : ?><em><?php esc_html_e( '(restores on next import)', 'event-feed-calendar' ); ?></em><?php endif; ?>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset></td>
				</tr>
			<?php endif; ?>
			<?php if ( current_user_can( 'edit_post', $post->ID ) && Event_Feed_Calendar_Hub::can_enable_waitlist( $post->ID ) ) : ?>
				<tr>
					<th scope="row"><label for="efc_waitlist"><?php esc_html_e( 'Waiting list', 'event-feed-calendar' ); ?></label></th>
					<td>
						<input type="hidden" name="efc_waitlist" value="0">
						<label><input type="checkbox" id="efc_waitlist" name="efc_waitlist" value="1" <?php checked( '1', get_post_meta( $post->ID, '_efc_waitlist', true ) ); ?>>
							<?php esc_html_e( 'Replace regular RSVPs with a waiting list for this event.', 'event-feed-calendar' ); ?></label>
						<p class="description"><?php esc_html_e( 'FULLBOOKET at the end of the title closes regular RSVPs. Only this checkbox opens a waiting list. Nobody is promoted automatically.', 'event-feed-calendar' ); ?></p>
					</td>
				</tr>
			<?php endif; ?>
			<tr>
				<th><label for="efc_point"><?php esc_html_e( 'Meeting point (latitude, longitude)', 'event-feed-calendar' ); ?></label></th>
				<td><input id="efc_point" name="efc_point" value="<?php echo esc_attr( get_post_meta( $post->ID, '_efc_point', true ) ); ?>" placeholder="60.1234, 5.1234" class="regular-text"></td>
			</tr>
			<tr>
				<th><label for="efc_gallery"><?php esc_html_e( 'Photos after the event (image IDs)', 'event-feed-calendar' ); ?></label></th>
				<td><input id="efc_gallery" name="efc_gallery" value="<?php echo esc_attr( get_post_meta( $post->ID, '_efc_gallery', true ) ); ?>" class="regular-text">
				<?php if ( current_user_can( 'upload_files' ) ) :
					wp_enqueue_media();
					wp_enqueue_script( 'efc-gallery', plugins_url( 'assets/gallery.js', EVENT_FEED_CALENDAR_PLUGIN_FILE ), array( 'media-editor' ), filemtime( EVENT_FEED_CALENDAR_PATH . 'assets/gallery.js' ), true ); ?>
					<button type="button" class="button" id="efc-photos"><?php esc_html_e( 'Select photos', 'event-feed-calendar' ); ?></button>
				<?php endif; ?></td>
			</tr>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<?php foreach ( array( 'rsvp' => __( 'Confirmed attendees', 'event-feed-calendar' ), 'waitlist' => __( 'Waiting list', 'event-feed-calendar' ) ) as $mode => $label ) :
					$people = Event_Feed_Calendar_Hub::guests( $post->ID, 'waitlist' === $mode ); ?>
					<tr><th scope="row"><?php echo esc_html( $label . ' (' . count( $people ) . ')' ); ?></th>
					<td><?php echo esc_html( implode( ', ', $people ) ?: '—' ); ?></td></tr>
				<?php endforeach; ?>
			<?php endif; ?>
			<tr>
				<th><label for="efc_credit"><?php esc_html_e( 'Public credit', 'event-feed-calendar' ); ?></label></th>
				<td><input id="efc_credit" name="efc_credit" class="regular-text" value="<?php echo esc_attr( get_post_meta( $post->ID, '_ef_credit_override', true ) ); ?>">
				<p class="description"><?php esc_html_e( 'Leave blank for imported credits. Enter a dash to hide them. A featured image overrides the imported cover.', 'event-feed-calendar' ); ?></p></td>
			</tr>
		</table>
		<p class="description"><?php esc_html_e( 'Dates use the timezone shown above. All-day events cover whole days.', 'event-feed-calendar' ); ?></p>
		<?php
	}

	/**
	 * Save event details and changes to field ownership.
	 */
	public static function save_meta_box( $post_id, $post ) {
		if ( ! isset( $_POST['_efc_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_efc_nonce'] ) ), 'efc_event_details' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['efc_point'] ) ) {
			$input = sanitize_text_field( wp_unslash( $_POST['efc_point'] ) );
			$point = Event_Feed_Calendar_Hub::coordinates( $input );
			if ( $point || '' === $input ) update_post_meta( $post_id, '_efc_point', $point ? implode( ',', $point ) : '' );
		}
		if ( isset( $_POST['efc_gallery'] ) && current_user_can( 'upload_files' ) ) {
			$ids = array_filter( wp_parse_id_list( wp_unslash( $_POST['efc_gallery'] ) ), static function ( $id ) {
				return $id && wp_attachment_is_image( $id ) && current_user_can( 'read_post', $id );
			} );
			update_post_meta( $post_id, '_efc_gallery', implode( ',', $ids ) );
		}
		if ( isset( $_POST['efc_credit'] ) ) {
			update_post_meta( $post_id, '_ef_credit_override', sanitize_text_field( wp_unslash( $_POST['efc_credit'] ) ) );
		}
		$sd = isset( $_POST['efc_sd'] ) ? sanitize_text_field( wp_unslash( $_POST['efc_sd'] ) ) : '';
		$st = isset( $_POST['efc_st'] ) ? sanitize_text_field( wp_unslash( $_POST['efc_st'] ) ) : '';
		$ed = isset( $_POST['efc_ed'] ) ? sanitize_text_field( wp_unslash( $_POST['efc_ed'] ) ) : '';
		$et = isset( $_POST['efc_et'] ) ? sanitize_text_field( wp_unslash( $_POST['efc_et'] ) ) : '';
		$allday = ! empty( $_POST['efc_allday'] );
		$url = isset( $_POST['efc_url'] ) ? esc_url_raw( wp_unslash( $_POST['efc_url'] ) ) : '';

		$site_tz = wp_timezone();
		$tzid = $allday ? '' : (string) get_post_meta( $post_id, '_ef_tz', true );
		if ( $tzid ) {
			try {
				$site_tz = new DateTimeZone( $tzid );
			} catch ( Exception $ex ) {
				$tzid = '';
			}
		}
		if ( $allday ) {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sd ) ) {
				return;
			}
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ed ) || $ed < $sd ) {
				$ed = $sd;
			}
			$start_local = $sd . ' 00:00:00';
			$end_local   = $ed . ' 23:59:59';
		} else {
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $sd ) || ! preg_match( '/^\d{2}:\d{2}$/', $st ) ) {
				return;
			}
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ed ) || $ed < $sd ) {
				$ed = $sd;
			}
			if ( ! preg_match( '/^\d{2}:\d{2}$/', $et ) || ( $ed === $sd && $et < $st ) ) {
				$et = $st;
			}
			$start_local = "$sd $st:00";
			$end_local   = "$ed $et:00";
		}

		// The form only shows minutes. A save of another field must not round
		// imported seconds or select a different instant during the DST fold.
		if ( substr( $start_local, 0, 16 ) !== substr( (string) get_post_meta( $post_id, '_ef_start_local', true ), 0, 16 )
			|| substr( $end_local, 0, 16 ) !== substr( (string) get_post_meta( $post_id, '_ef_end_local', true ), 0, 16 )
			|| $allday !== ( '1' === get_post_meta( $post_id, '_ef_all_day', true ) ) ) {
			$s = new DateTimeImmutable( $start_local, $site_tz );
			$e = new DateTimeImmutable( $end_local, $site_tz );
			update_post_meta( $post_id, '_ef_start_local', $start_local );
			update_post_meta( $post_id, '_ef_end_local', $end_local );
			update_post_meta( $post_id, '_ef_start_ts', $s->getTimestamp() );
			update_post_meta( $post_id, '_ef_end_ts', $e->getTimestamp() );
			update_post_meta( $post_id, '_ef_tz', $tzid );
			update_post_meta( $post_id, '_ef_all_day', $allday ? '1' : '0' );
		}
		if ( isset( $_POST['efc_url'] ) ) update_post_meta( $post_id, '_ef_url', $url );
		if ( ( isset( $_POST['efc_kept'] ) || isset( $_POST['efc_keep'] ) ) && get_post_meta( $post_id, '_ef_hash', true ) ) {
			$before = isset( $_POST['efc_kept'] ) ? map_deep( wp_unslash( (array) $_POST['efc_kept'] ), 'sanitize_text_field' ) : array();
			$after = isset( $_POST['efc_keep'] ) ? map_deep( wp_unslash( (array) $_POST['efc_keep'] ), 'sanitize_text_field' ) : array();
			Event_Feed_Calendar_Edits::save_choices( $post_id, $before, $after );
		}
		// Use the saved URL so adding a Facebook link in this very edit takes precedence.
		if ( isset( $_POST['efc_waitlist'] ) ) {
			$enabled = '1' === sanitize_text_field( wp_unslash( $_POST['efc_waitlist'] ) ) && Event_Feed_Calendar_Hub::can_enable_waitlist( $post_id );
			update_post_meta( $post_id, '_efc_waitlist', $enabled ? '1' : '0' );
		}
	}

	/**
	 * Admin list columns.
	 */
	public static function columns( $cols ) {
		$new = array();
		foreach ( $cols as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['efc_start'] = __( 'Starts', 'event-feed-calendar' );
				$new['efc_end'] = __( 'Ends', 'event-feed-calendar' );
				$new['efc_allday'] = __( 'All-day', 'event-feed-calendar' );
				$new['efc_source'] = __( 'Source', 'event-feed-calendar' );
			}
		}
		if ( empty( $new['taxonomy-ef_event_cat'] ) ) {
			$new['taxonomy-ef_event_cat'] = __( 'Categories', 'event-feed-calendar' );
		}
		$new['taxonomy-ef_venue'] = __( 'Venue', 'event-feed-calendar' );
		return $new;
	}

	public static function column_content( $column, $post_id ) {
		if ( 'efc_start' === $column ) {
			$s = (string) get_post_meta( $post_id, '_ef_start_local', true );
			echo $s ? esc_html( Event_Feed_Calendar::format_dt( $s, (string) get_post_meta( $post_id, '_ef_tz', true ), 'Y-m-d H:i' ) ) : '&mdash;';
		} elseif ( 'efc_end' === $column ) {
			$e = (string) get_post_meta( $post_id, '_ef_end_local', true );
			echo $e ? esc_html( Event_Feed_Calendar::format_dt( $e, (string) get_post_meta( $post_id, '_ef_tz', true ), 'Y-m-d H:i' ) ) : '&mdash;';
		} elseif ( 'efc_allday' === $column ) {
			echo '1' === get_post_meta( $post_id, '_ef_all_day', true ) ? '&#10003;' : '';
		} elseif ( 'efc_source' === $column ) {
			$feed = (string) get_post_meta( $post_id, '_ef_feed', true );
			if ( '' === $feed ) {
				esc_html_e( 'Manual', 'event-feed-calendar' );
			} elseif ( 'manual' === $feed ) {
				esc_html_e( 'ICS file', 'event-feed-calendar' );
			} else {
				esc_html_e( 'ICS feed', 'event-feed-calendar' );
			}
		}
	}

	public static function sortable_columns( $cols ) {
		$cols['efc_start'] = 'efc_start';
		$cols['efc_end'] = 'efc_end';
		return $cols;
	}

	public static function admin_sort( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( 'ef_event' !== $query->get( 'post_type' ) ) {
			return;
		}
		$orderby = $query->get( 'orderby' );
		if ( 'efc_start' === $orderby ) {
			$query->set( 'meta_key', '_ef_start_ts' );
			$query->set( 'orderby', 'meta_value_num' );
		} elseif ( 'efc_end' === $orderby ) {
			$query->set( 'meta_key', '_ef_end_ts' );
			$query->set( 'orderby', 'meta_value_num' );
		}

		// Month filter dropdown (events that start in the chosen month).
		$month = Event_Feed_Calendar::query_text( 'efc_month' );
		if ( '' !== $month && preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			$tz = wp_timezone();
			$first = new DateTimeImmutable( $month . '-01 00:00:00', $tz );
			$end = $first->modify( '+1 month' );
			$meta_query = (array) $query->get( 'meta_query' );
			$meta_query[] = array(
				'key'     => '_ef_start_ts',
				'value'   => array( $first->getTimestamp(), $end->getTimestamp() - 1 ),
				'compare' => 'BETWEEN',
				'type'    => 'NUMERIC',
			);
			$query->set( 'meta_query', $meta_query );
		}
	}

	/**
	 * Month dropdown on the events list screen.
	 *
	 * @param string $post_type
	 */
	public static function month_filter_dropdown( $post_type ) {
		if ( Event_Feed_Calendar_Post_Types::PTYPE !== $post_type ) {
			return;
		}
		$current = Event_Feed_Calendar::query_text( 'efc_month' );
		$now = new DateTimeImmutable( 'now', wp_timezone() );
		echo '<select name="efc_month" id="filter-by-efc-month">';
		echo '<option value="">' . esc_html__( 'All months', 'event-feed-calendar' ) . '</option>';
		for ( $i = -12; $i <= 12; $i++ ) {
			$cursor = $now->modify( $i . ' months' );
			$ym = $cursor->format( 'Y-m' );
			printf(
				'<option value="%1$s"%2$s>%3$s</option>',
				esc_attr( $ym ),
				selected( $current, $ym, false ),
				esc_html( wp_date( 'F Y', $cursor->getTimestamp() ) )
			);
		}
		echo '</select>';
	}

	public static function action_run_now() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to run imports.' );
		}
		check_admin_referer( 'efc_action' );

		if ( get_transient( Event_Feed_Calendar_Plugin::LOCK ) ) {
			set_transient( 'efc_notice', array( 'msg' => 'An import is already running; try again in a few minutes.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		set_transient( Event_Feed_Calendar_Plugin::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		try {
			$results = Event_Feed_Calendar_Importer::run_feeds( true );
		} catch ( Exception $e ) {
			$message = __( 'The manual import failed.', 'event-feed-calendar' );
			Event_Feed_Calendar_Importer::log( $message, 'error' );
			$results = array();
			set_transient( 'efc_notice', array( 'msg' => $message, 'type' => 'error' ), 120 );
		} finally {
			delete_transient( Event_Feed_Calendar_Plugin::LOCK );
		}

		if ( ! empty( $results ) ) {
			set_transient( 'event_feed_calendar_run_results', $results, 300 );
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	private static function tec_source( $id ) {
		$record = get_post( $id );
		if ( ! $record || 'tribe-ea-record' !== $record->post_type || 'tribe-ea-schedule' !== $record->post_status
			|| ! in_array( $record->post_mime_type, array( 'ea/ical', 'ea/gcal' ), true ) ) {
			return '';
		}
		$url = get_post_meta( $id, '_tribe_aggregator_source', true );
		return is_string( $url ) && preg_match( '#^(https?|webcal)://[^\s]+$#iD', $url ) ? $url : '';
	}

	public static function action_test_feed() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to test sources.' );
		}
		check_admin_referer( 'efc_action' );

		$raw = isset( $_POST['efc_test_url'] ) ? wp_strip_all_tags( wp_unslash( $_POST['efc_test_url'] ) ) : '';
		if ( ! empty( $_POST['efc_schedule'] ) ) {
			$raw = self::tec_source( absint( $_POST['efc_schedule'] ) );
		}
		$feed = Event_Feed_Calendar_Plugin::parse_source_line( $raw );
		if ( null === $feed ) {
			set_transient( 'efc_notice', array( 'msg' => 'Enter a valid source line (same syntax as the sources box).', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$warnings = array();
		$source = Event_Feed_Calendar_Importer::source_occurrences( $feed, $warnings, true );
		if ( null !== $source['error'] ) {
			set_transient( 'efc_test_result', array( 'ok' => 0, 'error' => $source['error'], 'body' => '' ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$sample = array();
		foreach ( array_slice( $source['occurrences'], 0, 12 ) as $occ ) {
			$sample[] = sprintf(
				'%s - %s (%s)',
				$occ['start']->format( 'Y-m-d H:i' ),
				'' !== $occ['summary'] ? $occ['summary'] : '(untitled)',
				$occ['cancelled'] ? 'cancelled' : ( $occ['all_day'] ? 'all-day' : 'timed' )
			);
		}
		set_transient( 'efc_test_result', array(
			'ok'            => 1,
			'calendar_name' => $source['calendar_name'],
			'total'         => count( $source['occurrences'] ),
			'truncated'     => $source['truncated'],
			'warnings'      => array_slice( $warnings, 0, 10 ),
			'sample'        => $sample,
		), 300 );

		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_upload_file() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to import files.' );
		}
		check_admin_referer( 'efc_action' );

		if ( ! isset( $_FILES['efc_file']['error'] ) || UPLOAD_ERR_OK !== $_FILES['efc_file']['error'] ) {
			set_transient( 'efc_notice', array( 'msg' => 'No file was uploaded.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		// PHP supplies the temporary path. Read only this request's actual upload.
		$tmp = isset( $_FILES['efc_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['efc_file']['tmp_name'] ) ) : '';
		if ( ! is_uploaded_file( $tmp ) ) {
			wp_die( esc_html__( 'Invalid calendar upload.', 'event-feed-calendar' ) );
		}
		if ( filesize( $tmp ) > 2 * MB_IN_BYTES ) {
			set_transient( 'efc_notice', array( 'msg' => 'The file is larger than 2 MB.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$ext = strtolower( (string) pathinfo( sanitize_file_name( wp_unslash( $_FILES['efc_file']['name'] ?? '' ) ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'ics', 'ical', 'txt' ), true ) ) {
			set_transient( 'efc_notice', array( 'msg' => 'Please upload an .ics file.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$body = (string) file_get_contents( $tmp );
		if ( '' === trim( $body ) ) {
			set_transient( 'efc_notice', array( 'msg' => 'The file is empty.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$category = sanitize_text_field( wp_unslash( isset( $_POST['efc_upload_category'] ) ? $_POST['efc_upload_category'] : '' ) );
		$summary = Event_Feed_Calendar_Importer::import_content( $body, 'manual', $category, Event_Feed_Calendar_Plugin::settings(), false );

		set_transient( 'efc_notice', array(
			'msg'  => sprintf(
				'File import: %1$d events found - %2$d created, %3$d updated, %4$d unchanged.',
				$summary['total'],
				$summary['created'],
				$summary['updated'],
				$summary['skipped']
			),
			'type' => $summary['ok'] ? 'success' : 'error',
		), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function action_clear_log() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do that.' );
		}
		check_admin_referer( 'efc_action' );
		update_option( Event_Feed_Calendar_Importer::OPT_LOG, array() );
		set_transient( 'efc_notice', array( 'msg' => 'Log cleared.', 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * One batch of the The Events Calendar migration (runs via nonce'd GET
	 * link so each batch is a separate request - no timeout risk).
	 */
	public static function maybe_migrate_batch() {
		if ( ! isset( $_GET['page'], $_GET['efc_migrate'] ) || self::SLUG !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to run the migration.' );
		}
		check_admin_referer( 'efc_migrate' );

		if ( ! post_type_exists( 'tribe_events' ) ) {
			set_transient( 'efc_notice', array( 'msg' => 'The Events Calendar is not active - nothing to migrate.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$offset = isset( $_GET['efcoffset'] ) ? max( 0, (int) $_GET['efcoffset'] ) : 0;
		$ids = get_posts( array(
			'post_type'      => 'tribe_events',
			'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
			'posts_per_page' => 50,
			'offset'         => $offset,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'update_post_meta_cache' => true,
		) );

		if ( empty( $ids ) ) {
			$migrated = get_option( 'efc_tec_migrated', array() );
			set_transient( 'efc_notice', array( 'msg' => 'Migration complete: ' . count( array_filter( (array) $migrated ) ) . ' events copied, ' . count( array_keys( (array) $migrated, 0, true ) ) . ' skipped.', 'type' => 'success' ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		foreach ( $ids as $tec_id ) {
			self::migrate_one( (int) $tec_id );
		}

		$next = add_query_arg(
			array(
				'page'        => self::SLUG,
				'efc_migrate' => 1,
				'efcoffset'   => $offset + 50,
			),
			admin_url( 'edit.php?post_type=ef_event' )
		);
		wp_safe_redirect( add_query_arg( '_wpnonce', wp_create_nonce( 'efc_migrate' ), $next ) );
		exit;
	}

	/**
	 * Copy one tribe_events post into an ef_event post.
	 *
	 * @param int $tec_id
	 */
	private static function migrate_one( $tec_id ) {
		$migrated = get_option( 'efc_tec_migrated', array() );
		if ( ! is_array( $migrated ) ) {
			$migrated = array();
		}
		if ( ! empty( $migrated[ $tec_id ] ) && get_post( $migrated[ $tec_id ] ) ) {
			return;
		}

		$post = get_post( $tec_id );
		if ( ! $post || 'tribe_events' !== $post->post_type ) {
			$migrated[ $tec_id ] = 0;
			update_option( 'efc_tec_migrated', $migrated );
			return;
		}

		$s  = (string) get_post_meta( $tec_id, '_EventStartDate', true );
		$e  = (string) get_post_meta( $tec_id, '_EventEndDate', true );
		$tzid = (string) get_post_meta( $tec_id, '_EventTimezone', true );
		$allday = 'yes' === (string) get_post_meta( $tec_id, '_EventAllDay', true );
		if ( '' === $s ) {
			$migrated[ $tec_id ] = 0;
			update_option( 'efc_tec_migrated', $migrated );
			return;
		}

		$site_tz = wp_timezone();
		try {
			$evtz = '' !== $tzid ? new DateTimeZone( $tzid ) : $site_tz;
		} catch ( Exception $ex ) {
			$evtz = $site_tz;
		}

		if ( $allday ) {
			$sd = substr( $s, 0, 10 );
			$ed = $e ? substr( $e, 0, 10 ) : $sd;
			if ( $ed < $sd ) {
				$ed = $sd;
			}
			$start_local = $sd . ' 00:00:00';
			$end_local   = $ed . ' 23:59:59';
			$start_ts = ( new DateTimeImmutable( $start_local, $site_tz ) )->getTimestamp();
			$end_ts   = ( new DateTimeImmutable( $end_local, $site_tz ) )->getTimestamp();
			$meta_tz  = '';
		} else {
			$end_local = $e ? $e : $s;
			$sd = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $s, $evtz );
			$ed2 = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $end_local, $evtz );
			if ( ! $sd ) {
				$migrated[ $tec_id ] = 0;
				update_option( 'efc_tec_migrated', $migrated );
				return;
			}
			$start_local = $s;
			$end_local   = $end_local;
			$start_ts = $sd->getTimestamp();
			$end_ts   = $ed2 ? $ed2->getTimestamp() : $start_ts;
			$meta_tz  = ( $evtz->getName() !== $site_tz->getName() ) ? $evtz->getName() : '';
		}

		$new_id = wp_insert_post( wp_slash( array(
			'post_type'    => Event_Feed_Calendar_Post_Types::PTYPE,
			'post_status'  => $post->post_status,
			'post_password' => $post->post_password,
			'post_name'    => $post->post_name,
			'post_date'    => $post->post_date,
			'post_date_gmt' => $post->post_date_gmt,
			'comment_status' => $post->comment_status,
			'post_title'   => $post->post_title,
			'post_content' => $post->post_content,
			'post_excerpt' => $post->post_excerpt,
			'post_author'  => (int) $post->post_author,
		) ), true );
		if ( is_wp_error( $new_id ) || ! $new_id ) {
			$migrated[ $tec_id ] = 0;
			update_option( 'efc_tec_migrated', $migrated );
			return;
		}

		update_post_meta( $new_id, '_ef_start_local', $start_local );
		update_post_meta( $new_id, '_ef_end_local', $end_local );
		update_post_meta( $new_id, '_ef_start_ts', $start_ts );
		update_post_meta( $new_id, '_ef_end_ts', $end_ts );
		update_post_meta( $new_id, '_ef_tz', $meta_tz );
		update_post_meta( $new_id, '_ef_all_day', $allday ? '1' : '0' );
		update_post_meta( $new_id, '_ef_url', (string) get_post_meta( $tec_id, '_EventURL', true ) );
		update_post_meta( $new_id, '_ef_migrated_from', $tec_id );
		if ( get_post_thumbnail_id( $tec_id ) ) {
			set_post_thumbnail( $new_id, get_post_thumbnail_id( $tec_id ) );
		}
		$uid = get_post_meta( $tec_id, '_uid', true );
		$source = get_post_meta( $tec_id, '_tribe_aggregator_source', true );
		$feed = is_string( $source ) ? Event_Feed_Calendar_Plugin::parse_source_line( $source ) : null;
		if ( $uid && $feed ) {
			update_post_meta( $new_id, '_ef_series', $uid );
			update_post_meta( $new_id, '_ef_feed', $feed['id'] );
			update_post_meta( $new_id, '_ef_key', $feed['id'] . '|' . $uid . '@' . $start_ts );
		}

		$venue_id = (int) get_post_meta( $tec_id, '_EventVenueID', true );
		if ( $venue_id ) {
			$venue = get_post( $venue_id );
			if ( $venue ) {
				$term = Event_Feed_Calendar_Importer::find_or_create_term( 'ef_venue', $venue->post_title, array(
					'address' => (string) get_post_meta( $venue_id, '_VenueAddress', true ),
				) );
				if ( $term ) {
					wp_set_object_terms( $new_id, array( (int) $term->term_id ), 'ef_venue', false );
				}
			}
		}
		$org_id = (int) get_post_meta( $tec_id, '_EventOrganizerID', true );
		if ( $org_id ) {
			$org = get_post( $org_id );
			if ( $org ) {
				$term = Event_Feed_Calendar_Importer::find_or_create_term( 'ef_organizer', $org->post_title, array(
					'email' => (string) get_post_meta( $org_id, '_OrganizerEmail', true ),
				) );
				if ( $term ) {
					wp_set_object_terms( $new_id, array( (int) $term->term_id ), 'ef_organizer', false );
				}
			}
		}
		$cats = wp_get_post_terms( $tec_id, 'tribe_events_cat' );
		if ( $cats && ! is_wp_error( $cats ) ) {
			foreach ( $cats as $cat ) {
				$term = Event_Feed_Calendar_Importer::find_or_create_term( 'ef_event_cat', $cat->name, array() );
				if ( $term ) {
					wp_set_object_terms( $new_id, array( (int) $term->term_id ), 'ef_event_cat', true );
				}
			}
		}

		$migrated[ $tec_id ] = (int) $new_id;
		update_option( 'efc_tec_migrated', $migrated );
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to manage these settings.' );
		}
		$settings = Event_Feed_Calendar_Plugin::settings();
		$feeds    = Event_Feed_Calendar_Plugin::get_feeds();
		$schedules = array();
		$records = get_posts( array(
			'post_type' => 'tribe-ea-record', 'post_status' => 'tribe-ea-schedule', 'numberposts' => -1,
		) );
		foreach ( $records as $record ) {
			$url = self::tec_source( $record->ID );
			if ( $url && false === strpos( $settings['feeds_raw'], $url ) ) {
				$schedules[ $record->ID ] = get_post_meta( $record->ID, '_tribe_aggregator_source_name', true ) ?: 'iCalendar #' . $record->ID;
			}
		}

		$notice = get_transient( 'efc_notice' );
		if ( $notice ) {
			delete_transient( 'efc_notice' );
			$type = ( isset( $notice['type'] ) && 'error' === $notice['type'] ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . '</p></div>';
		}

		$test_mail = Event_Feed_Calendar::query_text( 'efc_test_mail' );
		if ( 'accepted' === $test_mail ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'WordPress accepted the test email. Check your inbox and spam folder.', 'event-feed-calendar' ) . '</p></div>';
		} elseif ( 'failed' === $test_mail ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'WordPress could not send the test email.', 'event-feed-calendar' ) . '</p></div>';
		}

		self::render_run_results();
		self::render_test_result();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Feeds & Import', 'event-feed-calendar' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Automatic import from ICS feeds (including Google Calendar) into your event calendar.', 'event-feed-calendar' ); ?></p>

			<h2 class="title"><?php esc_html_e( 'Settings', 'event-feed-calendar' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'efc_settings', '_efc_nonce' ); ?>
				<input type="hidden" name="efc_save_settings" value="1" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="efc_feeds"><?php esc_html_e( 'Sources', 'event-feed-calendar' ); ?></label></th>
						<td>
							<?php if ( $schedules ) : ?>
								<select name="efc_schedule" aria-label="The Events Calendar source">
									<option value="">Optionally copy a scheduled iCalendar source on save</option>
									<?php foreach ( $schedules as $id => $label ) : ?>
										<option value="<?php echo (int) $id; ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php endif; ?>
							<textarea id="efc_feeds" name="efc_feeds" rows="7" class="large-text code" placeholder="https://example.org/events.ics&#10;Concerts :: https://example.org/concerts.ics"><?php echo esc_textarea( $settings['feeds_raw'] ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'One source per line. Lines starting with # are ignored. Optional category prefix: "Category :: source".', 'event-feed-calendar' ); ?><br />
								<?php esc_html_e( 'Enter a direct ICS link. Saving schedules requests from your server to the listed hosts. Keep private feed links confidential.', 'event-feed-calendar' ); ?>
								<?php if ( Event_Feed_Calendar_Plugin::supports_scraping() ) : ?>
									<br><?php esc_html_e( 'For permitted public pages, prefix the URL with fb for Facebook or html for websites. Website sources support JSON-LD or a trailing JSON object with CSS selectors.', 'event-feed-calendar' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_interval"><?php esc_html_e( 'Import interval', 'event-feed-calendar' ); ?></label></th>
						<td>
							<select id="efc_interval" name="efc_interval">
								<?php
								$intervals = array(
									900    => __( 'Every 15 minutes', 'event-feed-calendar' ),
									1800   => __( 'Every 30 minutes', 'event-feed-calendar' ),
									3600   => __( 'Hourly', 'event-feed-calendar' ),
									21600  => __( 'Every 6 hours', 'event-feed-calendar' ),
									43200  => __( 'Every 12 hours', 'event-feed-calendar' ),
									86400  => __( 'Daily', 'event-feed-calendar' ),
								);
								foreach ( $intervals as $value => $label ) :
									?>
									<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( (int) $settings['interval'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Runs via WP-Cron, so it needs site traffic or a real cron job (see README).', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_category_default"><?php esc_html_e( 'Default category', 'event-feed-calendar' ); ?></label></th>
						<td>
							<input type="text" id="efc_category_default" name="efc_category_default" class="regular-text" value="<?php echo esc_attr( $settings['category_default'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Used for feeds without their own category and without a calendar name.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_post_status"><?php esc_html_e( 'Post status', 'event-feed-calendar' ); ?></label></th>
						<td>
							<select id="efc_post_status" name="efc_post_status">
								<option value="publish" <?php selected( $settings['post_status'], 'publish' ); ?>><?php esc_html_e( 'Published', 'event-feed-calendar' ); ?></option>
								<option value="draft" <?php selected( $settings['post_status'], 'draft' ); ?>><?php esc_html_e( 'Draft', 'event-feed-calendar' ); ?></option>
								<option value="pending" <?php selected( $settings['post_status'], 'pending' ); ?>><?php esc_html_e( 'Pending review', 'event-feed-calendar' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Status for newly imported events. Updating never changes the status you set manually.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_removal"><?php esc_html_e( 'Event leaves the feed', 'event-feed-calendar' ); ?></label></th>
						<td>
							<select id="efc_removal" name="efc_removal">
								<option value="draft" <?php selected( $settings['removal'], 'draft' ); ?>><?php esc_html_e( 'Set to draft (recommended)', 'event-feed-calendar' ); ?></option>
								<option value="trash" <?php selected( $settings['removal'], 'trash' ); ?>><?php esc_html_e( 'Move to trash', 'event-feed-calendar' ); ?></option>
								<option value="leave" <?php selected( $settings['removal'], 'leave' ); ?>><?php esc_html_e( 'Leave untouched', 'event-feed-calendar' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Explicit cancellations apply immediately. Past events stay published if missing. Future events must be missing from two complete, nonempty imports.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Import window', 'event-feed-calendar' ); ?></th>
						<td>
							<input type="number" min="0" max="365" name="efc_backfill" value="<?php echo esc_attr( (string) (int) $settings['backfill_days'] ); ?>" class="small-text" /> <?php esc_html_e( 'days back', 'event-feed-calendar' ); ?>
							&nbsp;&nbsp;
							<input type="number" min="1" max="36" name="efc_horizon" value="<?php echo esc_attr( (string) (int) $settings['horizon_months'] ); ?>" class="small-text" /> <?php esc_html_e( 'months ahead', 'event-feed-calendar' ); ?>
							<p class="description"><?php esc_html_e( 'Occurrences outside this window are neither imported nor removed.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_week_start"><?php esc_html_e( 'Week starts on', 'event-feed-calendar' ); ?></label></th>
						<td>
							<select id="efc_week_start" name="efc_week_start">
								<option value="1" <?php selected( (int) $settings['week_start'], 1 ); ?>><?php esc_html_e( 'Monday', 'event-feed-calendar' ); ?></option>
								<option value="0" <?php selected( (int) $settings['week_start'], 0 ); ?>><?php esc_html_e( 'Sunday', 'event-feed-calendar' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Forecasts', 'event-feed-calendar' ); ?></th>
						<td>
							<label><input type="checkbox" name="efc_enable_conditions" value="1" <?php checked( $settings['enable_conditions'] ); ?>> <?php esc_html_e( 'Enable weather and tide forecasts', 'event-feed-calendar' ); ?></label><br>
							<p class="description"><?php esc_html_e( 'For eligible events, your server sends coordinates and the site URL to MET Norway and Kartverket. Tide requests include the event date.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email alerts', 'event-feed-calendar' ); ?></th>
						<td>
							<label><input type="checkbox" name="efc_disable_rsvp" value="1" <?php checked( $settings['disable_rsvp'] ); ?>> <?php esc_html_e( 'Disable RSVPs and waiting lists', 'event-feed-calendar' ); ?></label><br>
							<p class="description"><?php esc_html_e( 'Enable a waiting list in the editor for an event created here. Imported and migrated events cannot use waiting lists. Facebook events use the organizer’s own registration.', 'event-feed-calendar' ); ?></p>
							<label><input type="checkbox" id="efc_email_alerts" name="efc_email_alerts" value="1" <?php checked( (bool) $settings['email_alerts'] ); ?>>
								<?php esc_html_e( 'Enable public signup and email delivery for new events', 'event-feed-calendar' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only confirmed subscribers receive alerts. Turning this off stops signups and delivery. Existing subscriptions are retained.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_filters"><?php esc_html_e( 'Activity filters', 'event-feed-calendar' ); ?></label></th>
						<td>
							<textarea class="large-text" id="efc_filters" name="efc_filters" rows="5" placeholder="walks | Walking | hike, walk"><?php echo esc_textarea( $settings['filters'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line. Use key | label | comma-separated title keywords or category names.', 'event-feed-calendar' ); ?></p>
							<label><input type="checkbox" id="efc_hide_categories" name="efc_hide_categories" value="1" <?php checked( $settings['hide_categories'] ); ?>> <?php esc_html_e( 'Hide category badges on cards', 'event-feed-calendar' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Regular activities', 'event-feed-calendar' ); ?></th>
						<td>
							<label><input type="checkbox" name="efc_notice_art" value="1" <?php checked( 'diving', $settings['notice_art'] ); ?>> <?php esc_html_e( 'Show a diving illustration', 'event-feed-calendar' ); ?></label><br>
							<label for="efc_notice_title"><?php esc_html_e( 'Heading (leave empty to hide)', 'event-feed-calendar' ); ?></label>
							<input class="widefat" id="efc_notice_title" name="efc_notice_title" value="<?php echo esc_attr( $settings['notice_title'] ); ?>">
							<label for="efc_notice_times"><?php esc_html_e( 'Schedule, one label | time per line', 'event-feed-calendar' ); ?></label>
							<textarea class="large-text" id="efc_notice_times" name="efc_notice_times" rows="3"><?php echo esc_textarea( $settings['notice_times'] ); ?></textarea>
							<label for="efc_notice_text"><?php esc_html_e( 'Details and links (basic HTML allowed)', 'event-feed-calendar' ); ?></label>
							<textarea class="large-text" id="efc_notice_text" name="efc_notice_text" rows="3"><?php echo esc_textarea( $settings['notice_text'] ); ?></textarea>
							<label for="efc_notice_filter"><?php esc_html_e( 'Also show for filter key', 'event-feed-calendar' ); ?></label>
							<input id="efc_notice_filter" name="efc_notice_filter" value="<?php echo esc_attr( $settings['notice_filter'] ); ?>">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_image_hosts"><?php esc_html_e( 'Local cover imports', 'event-feed-calendar' ); ?></label></th>
						<td>
							<input class="widefat" id="efc_image_hosts" name="efc_image_hosts" value="<?php echo esc_attr( $settings['image_hosts'] ); ?>">
							<p class="description"><?php esc_html_e( 'Enter comma-separated domains only for images you can republish. Leave empty to disable copying to the Media Library. Visitors may load images directly from remote hosts when no local cover is available.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_archive_view"><?php esc_html_e( 'Calendar page view', 'event-feed-calendar' ); ?></label></th>
						<td>
							<select id="efc_archive_view" name="efc_archive_view">
								<option value="grid" <?php selected( $settings['archive_view'], 'grid' ); ?>><?php esc_html_e( 'Month grid', 'event-feed-calendar' ); ?></option>
								<option value="list" <?php selected( $settings['archive_view'], 'list' ); ?>><?php esc_html_e( 'Upcoming list', 'event-feed-calendar' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_list_per_page"><?php esc_html_e( 'Events per page (list)', 'event-feed-calendar' ); ?></label></th>
						<td><input type="number" min="5" max="200" id="efc_list_per_page" name="efc_list_per_page" value="<?php echo esc_attr( (string) (int) $settings['list_per_page'] ); ?>" class="small-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="efc_events_slug"><?php esc_html_e( 'Events URL slug', 'event-feed-calendar' ); ?></label></th>
						<td>
							<input type="text" id="efc_events_slug" name="efc_events_slug" value="<?php echo esc_attr( $settings['events_slug'] ); ?>" class="regular-text" />
							<br /><label for="efc_single_slug">Single event slug (optional)</label>
							<input id="efc_single_slug" name="efc_single_slug" value="<?php echo esc_attr( $settings['single_slug'] ); ?>" class="regular-text" /><br />
							<code><?php echo esc_html( home_url( '/' . $settings['events_slug'] . '/' ) ); ?></code>
							<p class="description"><?php esc_html_e( 'Changing this flushes permalinks. Must not collide with other plugins.', 'event-feed-calendar' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'event-feed-calendar' ) ); ?>
			</form>

			<h2 class="title"><?php esc_html_e( 'Actions', 'event-feed-calendar' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Test email alerts', 'event-feed-calendar' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efc_test_alert" />
							<?php wp_nonce_field( 'efc_test_alert', '_efc_test_nonce' ); ?>
							<button type="submit" class="button button-secondary" id="efc-test-alert"><?php esc_html_e( 'Send me a test email', 'event-feed-calendar' ); ?></button>
							<p class="description"><?php
								/* translators: %s: Administrator email address. */
								printf( esc_html__( 'Sends one sample to %s without changing subscriptions or alert settings.', 'event-feed-calendar' ), esc_html( wp_get_current_user()->user_email ) ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Run import now', 'event-feed-calendar' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
							<input type="hidden" name="action" value="efc_run_now" />
							<?php wp_nonce_field( 'efc_action' ); ?>
							<button type="submit" class="button button-secondary"><?php esc_html_e( 'Run now', 'event-feed-calendar' ); ?></button>
						</form>
						<p class="description"><?php esc_html_e( 'Imports all feeds once, without waiting for the schedule.', 'event-feed-calendar' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="efc_test_url"><?php esc_html_e( 'Test a source', 'event-feed-calendar' ); ?></label></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efc_test_feed" />
							<?php wp_nonce_field( 'efc_action' ); ?>
							<?php if ( $schedules ) : ?>
								<select name="efc_schedule" aria-label="The Events Calendar source">
									<option value="">Test a pasted URL or select an existing schedule</option>
									<?php foreach ( $schedules as $id => $label ) : ?>
										<option value="<?php echo (int) $id; ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php endif; ?>
							<input type="text" id="efc_test_url" name="efc_test_url" class="large-text" placeholder="https://example.org/events.ics" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Test (imports nothing)', 'event-feed-calendar' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'Your server contacts this source once to preview events without saving them.', 'event-feed-calendar' ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="efc_upload_category"><?php esc_html_e( 'Import an .ics file', 'event-feed-calendar' ); ?></label></th>
					<td>
						<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="efc_upload_file" />
							<?php wp_nonce_field( 'efc_action' ); ?>
							<input type="file" id="efc_file" name="efc_file" accept=".ics,.ical,text/calendar" />
							<input type="text" id="efc_upload_category" name="efc_upload_category" placeholder="<?php esc_attr_e( 'Category (optional)', 'event-feed-calendar' ); ?>" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Import file', 'event-feed-calendar' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'One-time import. Uploading an updated copy of the same file updates existing events; it never removes events missing from the file.', 'event-feed-calendar' ); ?></p>
						</form>
					</td>
				</tr>
				<?php if ( post_type_exists( 'tribe_events' ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Migrate from The Events Calendar', 'event-feed-calendar' ); ?></th>
						<td>
							<?php $migrated_count = count( array_filter( (array) get_option( 'efc_tec_migrated', array() ) ) ); ?>
							<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => self::SLUG, 'efc_migrate' => 1, 'efcoffset' => 0 ), admin_url( 'edit.php?post_type=ef_event' ) ), 'efc_migrate' ) ); ?>">
								<?php $migrated_count ? esc_html_e( 'Continue migration', 'event-feed-calendar' ) : esc_html_e( 'Copy events now', 'event-feed-calendar' ); ?>
							</a>
							<?php if ( $migrated_count ) : ?>
								<p class="description"><?php
									/* translators: %d: Number of events copied. */
									echo esc_html( sprintf( _n( '%d event copied so far.', '%d events copied so far.', $migrated_count, 'event-feed-calendar' ), $migrated_count ) ); ?></p>
							<?php endif; ?>
							<p class="description">
								<?php esc_html_e( 'Copies events, venues, organizers and categories into this calendar. Nothing in The Events Calendar is modified or deleted. Runs in batches of 50.', 'event-feed-calendar' ); ?><br />
								<?php esc_html_e( 'Limitation: recurring series built with The Events Calendar\'s own recurrence editor migrate as single events on their first occurrence. Re-import those calendars from ICS instead.', 'event-feed-calendar' ); ?>
							</p>
						</td>
					</tr>
				<?php endif; ?>
			</table>

			<?php self::render_feed_status( $feeds ); ?>
			<?php self::render_log(); ?>
		</div>
		<?php
	}

	private static function render_feed_status( array $feeds ) {
		$state = get_option( Event_Feed_Calendar_Importer::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$next = wp_next_scheduled( Event_Feed_Calendar_Plugin::CRON );
		?>
		<h2 class="title"><?php esc_html_e( 'Source status', 'event-feed-calendar' ); ?></h2>
		<?php if ( ! $feeds ) : ?>
			<p><?php esc_html_e( 'No active sources.', 'event-feed-calendar' ); ?></p>
		<?php else : ?>
			<?php $type_labels = array( 'ics' => 'ICS', 'fb' => 'Facebook', 'html' => 'Website' ); ?>
			<table class="widefat striped" style="max-width:900px;">
				<thead>
					<tr><th><?php esc_html_e( 'Source', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Type', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Category', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Last run', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Result', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Counts', 'event-feed-calendar' ); ?></th></tr>
				</thead>
				<tbody>
					<?php foreach ( $feeds as $feed ) :
						$last = isset( $state[ $feed['id'] ]['last'] ) ? $state[ $feed['id'] ]['last'] : array();
						$counts = '';
						if ( $last ) {
							$counts = sprintf(
								'%1$d found / %2$d new / %3$d updated / %4$d removed',
								isset( $last['total'] ) ? (int) $last['total'] : 0,
								isset( $last['created'] ) ? (int) $last['created'] : 0,
								isset( $last['updated'] ) ? (int) $last['updated'] : 0,
								isset( $last['removed'] ) ? (int) $last['removed'] : 0
							);
						}
						?>
						<tr>
							<td><code style="word-break:break-all;"><?php echo esc_html( Event_Feed_Calendar_Importer::source_label( $feed ) ); ?></code></td>
							<td><?php echo esc_html( isset( $type_labels[ $feed['type'] ] ) ? $type_labels[ $feed['type'] ] : $feed['type'] ); ?></td>
							<td><?php echo esc_html( '' !== $feed['category'] ? $feed['category'] : '-' ); ?></td>
							<td><?php echo ! empty( $last['t'] ) ? esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $last['t'] ), 'Y-m-d H:i' ) ) : 'never'; ?></td>
							<td>
								<?php if ( ! $last ) : ?>
									&mdash;
								<?php elseif ( empty( $last['ok'] ) ) : ?>
									<span style="color:#b32d2e;"><?php echo esc_html( sprintf( 'Error: %s', isset( $last['error'] ) ? $last['error'] : 'unknown' ) ); ?></span>
								<?php else : ?>
									<span style="color:#00735c;">OK</span>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( $counts ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<p class="description">
			<?php if ( $next ) : ?>
				<?php echo esc_html( sprintf( 'Next scheduled import: %s', get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $next ), 'Y-m-d H:i' ) ) ); ?>
			<?php else : ?>
				<?php esc_html_e( 'No import scheduled (no feeds saved yet).', 'event-feed-calendar' ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	private static function render_run_results() {
		$results = get_transient( 'event_feed_calendar_run_results' );
		if ( ! $results ) {
			return;
		}
		delete_transient( 'event_feed_calendar_run_results' );
		?>
		<div class="card" style="max-width:900px;">
			<h2 class="title"><?php esc_html_e( 'Last import run', 'event-feed-calendar' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Feed', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Found', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Created', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Updated', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Unchanged', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Removed', 'event-feed-calendar' ); ?></th><th><?php esc_html_e( 'Errors', 'event-feed-calendar' ); ?></th></tr></thead>
				<tbody>
					<?php foreach ( $results as $r ) :
						$s = isset( $r['summary'] ) ? $r['summary'] : array();
						$error = ! empty( $s['error'] ) ? $s['error'] : ( ! empty( $s['errors'] ) ? $s['errors'] . ' event write errors' : '' );
						?>
						<tr>
							<td><code style="word-break:break-all;"><?php echo esc_html( $r['label'] ); ?></code></td>
							<td><?php echo esc_html( isset( $s['total'] ) ? (int) $s['total'] : '-' ); ?></td>
							<td><?php echo esc_html( isset( $s['created'] ) ? (int) $s['created'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['updated'] ) ? (int) $s['updated'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['skipped'] ) ? (int) $s['skipped'] : 0 ); ?></td>
							<td><?php echo esc_html( isset( $s['removed'] ) ? (int) $s['removed'] : 0 ); ?></td>
							<td><?php echo $error ? '<span style="color:#b32d2e;">' . esc_html( $error ) . '</span>' : '-'; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	private static function render_test_result() {
		$t = get_transient( 'efc_test_result' );
		if ( ! $t ) {
			return;
		}
		delete_transient( 'efc_test_result' );
		?>
		<div class="card" style="max-width:900px;">
			<h2 class="title"><?php esc_html_e( 'Feed test', 'event-feed-calendar' ); ?></h2>
			<?php if ( empty( $t['ok'] ) ) : ?>
				<p style="color:#b32d2e;"><strong><?php esc_html_e( 'Failed:', 'event-feed-calendar' ); ?></strong> <?php echo esc_html( isset( $t['error'] ) ? $t['error'] : 'unknown error' ); ?></p>
				<?php if ( ! empty( $t['body'] ) ) : ?>
					<pre style="white-space:pre-wrap;overflow-wrap:anywhere;"><?php echo esc_html( (string) $t['body'] ); ?></pre>
				<?php endif; ?>
			<?php else : ?>
				<p>
					<strong><?php esc_html_e( 'OK.', 'event-feed-calendar' ); ?></strong>
					<?php
					/* translators: %d: Number of occurrences in the import window. */
					echo esc_html( sprintf( _n( '%d occurrence in the import window', '%d occurrences in the import window', (int) $t['total'], 'event-feed-calendar' ), (int) $t['total'] ) );
					echo $t['calendar_name'] ? esc_html( ' ' . sprintf( 'from calendar "%s"', $t['calendar_name'] ) ) : '';
					echo ! empty( $t['truncated'] ) ? ' ' . esc_html( '(list truncated)' ) : '';
					?>
				</p>
				<?php if ( ! empty( $t['warnings'] ) ) : ?>
					<ul style="list-style:disc;margin-left:18px;">
						<?php foreach ( $t['warnings'] as $w ) : ?>
							<li style="color:#8a6d1a;"><?php echo esc_html( $w ); ?></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				<?php if ( ! empty( $t['sample'] ) ) : ?>
					<ul style="list-style:disc;margin-left:18px;">
						<?php foreach ( $t['sample'] as $row ) : ?>
							<li><code><?php echo esc_html( $row ); ?></code></li>
						<?php endforeach; ?>
					</ul>
					<p class="description"><?php esc_html_e( 'First 12 occurrences only. Save the feed, then use "Run now" to import.', 'event-feed-calendar' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_log() {
		$log = get_option( Event_Feed_Calendar_Importer::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log = array_slice( array_reverse( $log ), 0, 40 );
		?>
		<h2 class="title"><?php esc_html_e( 'Log', 'event-feed-calendar' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="efc_clear_log" />
			<?php wp_nonce_field( 'efc_action' ); ?>
			<p><button type="submit" class="button-link" style="color:#b32d2e;"><?php esc_html_e( 'Clear log', 'event-feed-calendar' ); ?></button></p>
		</form>
		<?php if ( ! $log ) : ?>
			<p><?php esc_html_e( 'No log entries yet.', 'event-feed-calendar' ); ?></p>
		<?php else : ?>
			<table class="widefat striped" style="max-width:900px;">
				<tbody>
					<?php foreach ( $log as $entry ) :
						$color = 'error' === $entry['level'] ? '#b32d2e' : ( 'warning' === $entry['level'] ? '#8a6d1a' : '' );
						?>
						<tr>
							<td style="white-space:nowrap;"><?php echo esc_html( get_date_from_gmt( gmdate( 'Y-m-d H:i:s', (int) $entry['t'] ), 'Y-m-d H:i' ) ); ?></td>
							<td style="color:<?php echo esc_attr( $color ); ?>;"><?php echo esc_html( $entry['msg'] ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		<?php endif; ?>
		<?php
	}
}
