<?php
/**
 * Admin layer: settings page ("Feeds & Import"), feed actions, the event
 * meta box, admin list columns and the one-time migrator from
 * The Events Calendar.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class LibreEvents_Calendar_Admin {

	const SLUG = 'libreevents-settings';

	public static function init() {
		add_action( 'admin_notices', array( __CLASS__, 'import_notice' ) );
		add_action( 'admin_menu', array( __CLASS__, 'admin_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_save_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_migrate_batch' ) );

		add_action( 'add_meta_boxes', array( __CLASS__, 'add_meta_box' ) );
		add_action( 'save_post_' . LibreEvents_Storage::EVENT, array( __CLASS__, 'save_meta_box' ), 10, 2 );

		add_filter( 'manage_' . LibreEvents_Storage::EVENT . '_posts_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_' . LibreEvents_Storage::EVENT . '_posts_custom_column', array( __CLASS__, 'column_content' ), 10, 2 );
		add_filter( 'manage_edit-' . LibreEvents_Storage::EVENT . '_sortable_columns', array( __CLASS__, 'sortable_columns' ) );
		add_action( 'pre_get_posts', array( __CLASS__, 'admin_sort' ) );
		add_action( 'restrict_manage_posts', array( __CLASS__, 'month_filter_dropdown' ) );

		add_action( 'admin_post_libreevents_run_now', array( __CLASS__, 'action_run_now' ) );
		add_action( 'admin_post_libreevents_test_feed', array( __CLASS__, 'action_test_feed' ) );
		add_action( 'admin_post_libreevents_upload_file', array( __CLASS__, 'action_upload_file' ) );
		add_action( 'admin_post_libreevents_clear_log', array( __CLASS__, 'action_clear_log' ) );
	}

	public static function import_problem( $last, $interval ) {
		return empty( $last['ok'] ) || ( $last['t'] ?? 0 ) < time() - max( 3600, 2 * $interval );
	}

	public static function import_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && ( LibreEvents_Calendar_Post_Types::PTYPE === $screen->post_type || LibreEvents_Storage::EVENT . '_page_' . self::SLUG === $screen->id )
			&& ! LibreEvents_Calendar_Plugin::supports_scraping() && count( LibreEvents_Calendar_Plugin::get_feeds( true ) ) > count( LibreEvents_Calendar_Plugin::get_feeds() ) ) {
			printf( '<div class="notice notice-warning"><p><a href="%s">%s</a></p></div>', esc_url( self::page_url() ),
				esc_html__( 'This edition imports ICS only. Website and Facebook sources are paused. Saved sources and existing events are preserved.', 'libreevents-calendar' ) );
		}
		$state = get_option( LibreEvents_Calendar_Importer::OPT_STATE, array() );
		$interval = LibreEvents_Calendar_Plugin::settings()['interval'];
		foreach ( LibreEvents_Calendar_Plugin::get_feeds() as $feed ) {
			$last = $state[ $feed['id'] ]['last'] ?? array();
			$due = wp_next_scheduled( LibreEvents_Calendar_Plugin::CRON );
			if ( ! $last && $due && $due > time() - 900 ) {
				continue;
			}
			if ( self::import_problem( $last, $interval ) ) {
				printf( '<div class="notice notice-warning"><p><a href="%s">%s</a></p></div>', esc_url( self::page_url() ),
					esc_html__( 'Calendar import failed or is overdue. Check source status.', 'libreevents-calendar' ) );
				break;
			}
		}
	}

	public static function page_url() {
		return admin_url( 'edit.php?post_type=' . LibreEvents_Storage::EVENT . '&page=' . self::SLUG );
	}

	public static function admin_menu() {
		add_submenu_page(
			'edit.php?post_type=' . LibreEvents_Storage::EVENT,
			__( 'Feeds & Import', 'libreevents-calendar' ),
			__( 'Feeds & Import', 'libreevents-calendar' ),
			'manage_options',
			self::SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Save the settings form (posted from our page).
	 */
	public static function maybe_save_settings() {
		if ( ! isset( $_POST['libreevents_save_settings'] ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to manage these settings.' );
		}
		check_admin_referer( 'libreevents_settings', '_libreevents_nonce' );

		$old = LibreEvents_Calendar_Plugin::settings();
		$in = $_POST;
		$settings = array(
			'feeds_raw'        => trim( wp_strip_all_tags( wp_unslash( $in['libreevents_feeds'] ?? '' ) ) ),
			'post_status'      => in_array( isset( $in['libreevents_post_status'] ) ? $in['libreevents_post_status'] : '', array( 'publish', 'draft', 'pending' ), true ) ? $in['libreevents_post_status'] : 'publish',
			'removal'          => in_array( isset( $in['libreevents_removal'] ) ? $in['libreevents_removal'] : '', array( 'leave', 'draft', 'trash' ), true ) ? $in['libreevents_removal'] : 'draft',
			'backfill_days'    => max( 0, min( 365, (int) ( isset( $in['libreevents_backfill'] ) ? $in['libreevents_backfill'] : 30 ) ) ),
			'horizon_months'   => max( 1, min( 36, (int) ( isset( $in['libreevents_horizon'] ) ? $in['libreevents_horizon'] : 12 ) ) ),
			'category_default' => sanitize_text_field( wp_unslash( isset( $in['libreevents_category_default'] ) ? $in['libreevents_category_default'] : '' ) ),
			'week_start'       => isset( $in['libreevents_week_start'] ) && '0' === $in['libreevents_week_start'] ? 0 : 1,
			'email_alerts'     => empty( $in['libreevents_email_alerts'] ) ? '' : ( $old['email_alerts'] ?: wp_generate_uuid4() ),
			'filters'          => sanitize_textarea_field( wp_unslash( $in['libreevents_filters'] ?? '' ) ),
			'notice_art'       => empty( $in['libreevents_notice_art'] ) ? '' : 'diving',
			'disable_rsvp'     => ! empty( $in['libreevents_disable_rsvp'] ),
			'enable_conditions' => ! empty( $in['libreevents_enable_conditions'] ),
			'notice_title'     => sanitize_text_field( wp_unslash( $in['libreevents_notice_title'] ?? '' ) ),
			'notice_times'     => sanitize_textarea_field( wp_unslash( $in['libreevents_notice_times'] ?? '' ) ),
			'notice_text'      => wp_kses_post( wp_unslash( $in['libreevents_notice_text'] ?? '' ) ),
			'notice_filter'    => sanitize_key( $in['libreevents_notice_filter'] ?? '' ),
			'hide_categories'  => ! empty( $in['libreevents_hide_categories'] ),
			'image_hosts'      => sanitize_text_field( wp_unslash( $in['libreevents_image_hosts'] ?? '' ) ),
			'archive_view'     => isset( $in['libreevents_archive_view'] ) && 'list' === $in['libreevents_archive_view'] ? 'list' : 'grid',
			'list_per_page'    => max( 5, min( 200, (int) ( isset( $in['libreevents_list_per_page'] ) ? $in['libreevents_list_per_page'] : 25 ) ) ),
			'events_slug'      => sanitize_title( wp_unslash( $in['libreevents_events_slug'] ?? '' ) ) ?: 'events',
			'single_slug'      => sanitize_title( wp_unslash( $in['libreevents_single_slug'] ?? '' ) ),
		);
		$allowed = array( 900, 1800, 3600, 21600, 43200, 86400 );
		$interval = (int) ( isset( $in['libreevents_interval'] ) ? $in['libreevents_interval'] : 3600 );
		$settings['interval'] = in_array( $interval, $allowed, true ) ? $interval : 3600;

		if ( ! empty( $in['libreevents_schedule'] ) ) {
			$record = self::tec_source( absint( $in['libreevents_schedule'] ) );
			if ( $record ) {
				$settings['feeds_raw'] = trim( $settings['feeds_raw'] . "\n" . $record );
			}
		}
		update_option( LibreEvents_Calendar_Plugin::OPT_SETTINGS, $settings );
		if ( $settings['events_slug'] !== $old['events_slug'] || $settings['single_slug'] !== $old['single_slug'] ) {
			// Rebuild on the next request, after init registers the new slugs.
			delete_option( 'rewrite_rules' );
		}
		LibreEvents_Calendar_Plugin::reschedule();

		/* translators: %d: Number of active sources. */
		$msg = sprintf( __( 'Settings saved. Active sources: %d.', 'libreevents-calendar' ), count( LibreEvents_Calendar_Plugin::get_feeds() ) );
		foreach ( preg_split( '/\r\n|\r|\n/', $settings['feeds_raw'] ) as $line ) {
			$line = trim( $line );
			if ( '' !== $line && '#' !== $line[0] && ! LibreEvents_Calendar_Plugin::parse_source_line( $line ) ) {
				$msg .= ' ' . __( 'Some lines were not recognized. Check the source format.', 'libreevents-calendar' );
				break;
			}
		}
		set_transient( 'libreevents_notice', array( 'msg' => $msg, 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Event meta box.
	 */
	public static function add_meta_box() {
		add_meta_box(
			'libreevents_event_details',
			__( 'Event details', 'libreevents-calendar' ),
			array( __CLASS__, 'render_meta_box' ),
			LibreEvents_Calendar_Post_Types::PTYPE,
			'normal',
			'high'
		);
	}

	public static function render_meta_box( $post ) {
		wp_nonce_field( 'libreevents_event_details', '_libreevents_nonce' );
		$s   = (string) get_post_meta( $post->ID, LibreEvents_Storage::META . 'start_local', true );
		$e   = (string) get_post_meta( $post->ID, LibreEvents_Storage::META . 'end_local', true );
		$allday = '1' === get_post_meta( $post->ID, LibreEvents_Storage::META . 'all_day', true );
		$url = (string) get_post_meta( $post->ID, LibreEvents_Storage::META . 'url', true );
		$sd = $s ? substr( $s, 0, 10 ) : '';
		$st = $s && ! $allday ? substr( $s, 11, 5 ) : '';
		$ed = $e ? substr( $e, 0, 10 ) : '';
		$et = $e && ! $allday ? substr( $e, 11, 5 ) : '';
		$site_tz = get_post_meta( $post->ID, LibreEvents_Storage::META . 'tz', true ) ?: wp_timezone()->getName();
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th><label for="libreevents_sd"><?php esc_html_e( 'Start date', 'libreevents-calendar' ); ?></label></th>
				<td>
					<input type="text" id="libreevents_sd" name="libreevents_sd" value="<?php echo esc_attr( $sd ); ?>" placeholder="YYYY-MM-DD" class="medium-text" />
					<input type="text" name="libreevents_st" value="<?php echo esc_attr( $st ); ?>" placeholder="HH:MM" class="small-text" />
					<span class="description"><?php esc_html_e( 'Timezone:', 'libreevents-calendar' ); ?> <?php echo esc_html( $site_tz ); ?></span>
				</td>
			</tr>
			<tr>
				<th><label for="libreevents_ed"><?php esc_html_e( 'End date', 'libreevents-calendar' ); ?></label></th>
				<td>
					<input type="text" id="libreevents_ed" name="libreevents_ed" value="<?php echo esc_attr( $ed ); ?>" placeholder="YYYY-MM-DD" class="medium-text" />
					<input type="text" name="libreevents_et" value="<?php echo esc_attr( $et ); ?>" placeholder="HH:MM" class="small-text" />
				</td>
			</tr>
			<tr>
				<th><?php esc_html_e( 'All-day', 'libreevents-calendar' ); ?></th>
				<td><label><input type="checkbox" name="libreevents_allday" <?php checked( $allday ); ?> /> <?php esc_html_e( 'All-day event (times ignored)', 'libreevents-calendar' ); ?></label></td>
			</tr>
			<tr>
				<th><label for="libreevents_url"><?php esc_html_e( 'Event website', 'libreevents-calendar' ); ?></label></th>
				<td><input type="url" id="libreevents_url" name="libreevents_url" value="<?php echo esc_attr( $url ); ?>" class="regular-text" /></td>
			</tr>
			<?php if ( current_user_can( 'edit_post', $post->ID ) && get_post_meta( $post->ID, LibreEvents_Storage::META . 'hash', true ) ) :
				$modes = LibreEvents_Calendar_Edits::modes( $post->ID );
				$legend = __( 'Keep local values', 'libreevents-calendar' ); ?>
				<tr>
					<th scope="row"><?php echo esc_html( $legend ); ?></th>
					<td><fieldset>
						<legend class="screen-reader-text"><?php echo esc_html( $legend ); ?></legend>
						<p class="description"><?php esc_html_e( 'Editing a field protects it automatically. Uncheck it and save to use the source value on the next import. Cancellations still apply.', 'libreevents-calendar' ); ?></p>
						<div style="display:flex;flex-wrap:wrap;gap:8px 20px;margin-top:10px">
							<?php foreach ( LibreEvents_Calendar_Edits::labels() as $field => $label ) :
								$mode = $modes[ $field ] ?? ''; ?>
								<?php if ( 'local' === $mode ) : ?>
									<input type="hidden" name="libreevents_kept[<?php echo esc_attr( $field ); ?>]" value="1">
								<?php endif; ?>
								<label>
									<input type="checkbox" name="libreevents_keep[<?php echo esc_attr( $field ); ?>]" value="1" <?php checked( 'local', $mode ); ?>>
									<?php echo esc_html( $label ); ?>
									<?php if ( 'restore' === $mode ) : ?><em><?php esc_html_e( '(restores on next import)', 'libreevents-calendar' ); ?></em><?php endif; ?>
								</label>
							<?php endforeach; ?>
						</div>
					</fieldset></td>
				</tr>
			<?php endif; ?>
			<?php if ( current_user_can( 'edit_post', $post->ID ) && LibreEvents_Calendar_Hub::can_enable_waitlist( $post->ID ) ) : ?>
				<tr>
					<th scope="row"><label for="libreevents_waitlist"><?php esc_html_e( 'Waiting list', 'libreevents-calendar' ); ?></label></th>
					<td>
						<input type="hidden" name="libreevents_waitlist" value="0">
						<label><input type="checkbox" id="libreevents_waitlist" name="libreevents_waitlist" value="1" <?php checked( '1', get_post_meta( $post->ID, LibreEvents_Storage::EXTRA . 'waitlist', true ) ); ?>>
							<?php esc_html_e( 'Replace regular RSVPs with a waiting list for this event.', 'libreevents-calendar' ); ?></label>
						<p class="description"><?php esc_html_e( 'FULLBOOKET at the end of the title closes regular RSVPs. Only this checkbox opens a waiting list. Nobody is promoted automatically.', 'libreevents-calendar' ); ?></p>
					</td>
				</tr>
			<?php endif; ?>
			<tr>
				<th><label for="libreevents_point"><?php esc_html_e( 'Meeting point (latitude, longitude)', 'libreevents-calendar' ); ?></label></th>
				<td><input id="libreevents_point" name="libreevents_point" value="<?php echo esc_attr( get_post_meta( $post->ID, LibreEvents_Storage::EXTRA . 'point', true ) ); ?>" placeholder="60.1234, 5.1234" class="regular-text"></td>
			</tr>
			<tr>
				<th><label for="libreevents_gallery"><?php esc_html_e( 'Photos after the event (image IDs)', 'libreevents-calendar' ); ?></label></th>
				<td><input id="libreevents_gallery" name="libreevents_gallery" value="<?php echo esc_attr( get_post_meta( $post->ID, LibreEvents_Storage::EXTRA . 'gallery', true ) ); ?>" class="regular-text">
				<?php if ( current_user_can( 'upload_files' ) ) :
					wp_enqueue_media();
					wp_enqueue_script( 'libreevents-gallery', plugins_url( 'assets/gallery.js', LIBREEVENTS_CALENDAR_PLUGIN_FILE ), array( 'media-editor' ), filemtime( LIBREEVENTS_CALENDAR_PATH . 'assets/gallery.js' ), true ); ?>
					<button type="button" class="button" id="efc-photos"><?php esc_html_e( 'Select photos', 'libreevents-calendar' ); ?></button>
				<?php endif; ?></td>
			</tr>
			<?php if ( current_user_can( 'manage_options' ) ) : ?>
				<?php foreach ( array( 'rsvp' => __( 'Confirmed attendees', 'libreevents-calendar' ), 'waitlist' => __( 'Waiting list', 'libreevents-calendar' ) ) as $mode => $label ) :
					$people = LibreEvents_Calendar_Hub::guests( $post->ID, 'waitlist' === $mode ); ?>
					<tr><th scope="row"><?php echo esc_html( $label . ' (' . count( $people ) . ')' ); ?></th>
					<td><?php echo esc_html( implode( ', ', $people ) ?: '—' ); ?></td></tr>
				<?php endforeach; ?>
			<?php endif; ?>
			<tr>
				<th><label for="libreevents_credit"><?php esc_html_e( 'Public credit', 'libreevents-calendar' ); ?></label></th>
				<td><input id="libreevents_credit" name="libreevents_credit" class="regular-text" value="<?php echo esc_attr( get_post_meta( $post->ID, LibreEvents_Storage::META . 'credit_override', true ) ); ?>">
				<p class="description"><?php esc_html_e( 'Leave blank for imported credits. Enter a dash to hide them. A featured image overrides the imported cover.', 'libreevents-calendar' ); ?></p></td>
			</tr>
		</table>
		<p class="description"><?php esc_html_e( 'Dates use the timezone shown above. All-day events cover whole days.', 'libreevents-calendar' ); ?></p>
		<?php
	}

	/**
	 * Save event details and changes to field ownership.
	 */
	public static function save_meta_box( $post_id, $post ) {
		if ( ! isset( $_POST['_libreevents_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_libreevents_nonce'] ) ), 'libreevents_event_details' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['libreevents_point'] ) ) {
			$input = sanitize_text_field( wp_unslash( $_POST['libreevents_point'] ) );
			$point = LibreEvents_Calendar_Hub::coordinates( $input );
			if ( $point || '' === $input ) update_post_meta( $post_id, LibreEvents_Storage::EXTRA . 'point', $point ? implode( ',', $point ) : '' );
		}
		if ( isset( $_POST['libreevents_gallery'] ) && current_user_can( 'upload_files' ) ) {
			$ids = array_filter( wp_parse_id_list( wp_unslash( $_POST['libreevents_gallery'] ) ), static function ( $id ) {
				return $id && wp_attachment_is_image( $id ) && current_user_can( 'read_post', $id );
			} );
			update_post_meta( $post_id, LibreEvents_Storage::EXTRA . 'gallery', implode( ',', $ids ) );
		}
		if ( isset( $_POST['libreevents_credit'] ) ) {
			update_post_meta( $post_id, LibreEvents_Storage::META . 'credit_override', sanitize_text_field( wp_unslash( $_POST['libreevents_credit'] ) ) );
		}
		$sd = isset( $_POST['libreevents_sd'] ) ? sanitize_text_field( wp_unslash( $_POST['libreevents_sd'] ) ) : '';
		$st = isset( $_POST['libreevents_st'] ) ? sanitize_text_field( wp_unslash( $_POST['libreevents_st'] ) ) : '';
		$ed = isset( $_POST['libreevents_ed'] ) ? sanitize_text_field( wp_unslash( $_POST['libreevents_ed'] ) ) : '';
		$et = isset( $_POST['libreevents_et'] ) ? sanitize_text_field( wp_unslash( $_POST['libreevents_et'] ) ) : '';
		$allday = ! empty( $_POST['libreevents_allday'] );
		$url = isset( $_POST['libreevents_url'] ) ? esc_url_raw( wp_unslash( $_POST['libreevents_url'] ) ) : '';

		$site_tz = wp_timezone();
		$tzid = $allday ? '' : (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'tz', true );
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
		if ( substr( $start_local, 0, 16 ) !== substr( (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'start_local', true ), 0, 16 )
			|| substr( $end_local, 0, 16 ) !== substr( (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'end_local', true ), 0, 16 )
			|| $allday !== ( '1' === get_post_meta( $post_id, LibreEvents_Storage::META . 'all_day', true ) ) ) {
			$s = new DateTimeImmutable( $start_local, $site_tz );
			$e = new DateTimeImmutable( $end_local, $site_tz );
			update_post_meta( $post_id, LibreEvents_Storage::META . 'start_local', $start_local );
			update_post_meta( $post_id, LibreEvents_Storage::META . 'end_local', $end_local );
			update_post_meta( $post_id, LibreEvents_Storage::META . 'start_ts', $s->getTimestamp() );
			update_post_meta( $post_id, LibreEvents_Storage::META . 'end_ts', $e->getTimestamp() );
			update_post_meta( $post_id, LibreEvents_Storage::META . 'tz', $tzid );
			update_post_meta( $post_id, LibreEvents_Storage::META . 'all_day', $allday ? '1' : '0' );
		}
		if ( isset( $_POST['libreevents_url'] ) ) update_post_meta( $post_id, LibreEvents_Storage::META . 'url', $url );
		if ( ( isset( $_POST['libreevents_kept'] ) || isset( $_POST['libreevents_keep'] ) ) && get_post_meta( $post_id, LibreEvents_Storage::META . 'hash', true ) ) {
			$before = isset( $_POST['libreevents_kept'] ) ? map_deep( wp_unslash( (array) $_POST['libreevents_kept'] ), 'sanitize_text_field' ) : array();
			$after = isset( $_POST['libreevents_keep'] ) ? map_deep( wp_unslash( (array) $_POST['libreevents_keep'] ), 'sanitize_text_field' ) : array();
			LibreEvents_Calendar_Edits::save_choices( $post_id, $before, $after );
		}
		// Use the saved URL so adding a Facebook link in this very edit takes precedence.
		if ( isset( $_POST['libreevents_waitlist'] ) ) {
			$enabled = '1' === sanitize_text_field( wp_unslash( $_POST['libreevents_waitlist'] ) ) && LibreEvents_Calendar_Hub::can_enable_waitlist( $post_id );
			update_post_meta( $post_id, LibreEvents_Storage::EXTRA . 'waitlist', $enabled ? '1' : '0' );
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
				$new['libreevents_start'] = __( 'Starts', 'libreevents-calendar' );
				$new['libreevents_end'] = __( 'Ends', 'libreevents-calendar' );
				$new['libreevents_allday'] = __( 'All-day', 'libreevents-calendar' );
				$new['libreevents_source'] = __( 'Source', 'libreevents-calendar' );
			}
		}
		if ( empty( $new['taxonomy-' . LibreEvents_Storage::CATEGORY] ) ) {
			$new['taxonomy-' . LibreEvents_Storage::CATEGORY] = __( 'Categories', 'libreevents-calendar' );
		}
		$new['taxonomy-' . LibreEvents_Storage::VENUE] = __( 'Venue', 'libreevents-calendar' );
		return $new;
	}

	public static function column_content( $column, $post_id ) {
		if ( 'libreevents_start' === $column ) {
			$s = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'start_local', true );
			echo $s ? esc_html( LibreEvents_Calendar::format_dt( $s, (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'tz', true ), 'Y-m-d H:i' ) ) : '&mdash;';
		} elseif ( 'libreevents_end' === $column ) {
			$e = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'end_local', true );
			echo $e ? esc_html( LibreEvents_Calendar::format_dt( $e, (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'tz', true ), 'Y-m-d H:i' ) ) : '&mdash;';
		} elseif ( 'libreevents_allday' === $column ) {
			echo '1' === get_post_meta( $post_id, LibreEvents_Storage::META . 'all_day', true ) ? '&#10003;' : '';
		} elseif ( 'libreevents_source' === $column ) {
			$feed = (string) get_post_meta( $post_id, LibreEvents_Storage::META . 'feed', true );
			if ( '' === $feed ) {
				esc_html_e( 'Manual', 'libreevents-calendar' );
			} elseif ( 'manual' === $feed ) {
				esc_html_e( 'ICS file', 'libreevents-calendar' );
			} else {
				esc_html_e( 'ICS feed', 'libreevents-calendar' );
			}
		}
	}

	public static function sortable_columns( $cols ) {
		$cols['libreevents_start'] = 'libreevents_start';
		$cols['libreevents_end'] = 'libreevents_end';
		return $cols;
	}

	public static function admin_sort( $query ) {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( LibreEvents_Storage::EVENT !== $query->get( 'post_type' ) ) {
			return;
		}
		$orderby = $query->get( 'orderby' );
		if ( 'libreevents_start' === $orderby ) {
			$query->set( 'meta_key', LibreEvents_Storage::META . 'start_ts' );
			$query->set( 'orderby', 'meta_value_num' );
		} elseif ( 'libreevents_end' === $orderby ) {
			$query->set( 'meta_key', LibreEvents_Storage::META . 'end_ts' );
			$query->set( 'orderby', 'meta_value_num' );
		}

		// Month filter dropdown (events that start in the chosen month).
		$month = LibreEvents_Calendar::query_text( 'libreevents_month' );
		if ( '' !== $month && preg_match( '/^\d{4}-(0[1-9]|1[0-2])$/', $month ) ) {
			$tz = wp_timezone();
			$first = new DateTimeImmutable( $month . '-01 00:00:00', $tz );
			$end = $first->modify( '+1 month' );
			$meta_query = (array) $query->get( 'meta_query' );
			$meta_query[] = array(
				'key'     => LibreEvents_Storage::META . 'start_ts',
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
		if ( LibreEvents_Calendar_Post_Types::PTYPE !== $post_type ) {
			return;
		}
		$current = LibreEvents_Calendar::query_text( 'libreevents_month' );
		$now = new DateTimeImmutable( 'now', wp_timezone() );
		echo '<select name="libreevents_month" id="filter-by-efc-month">';
		echo '<option value="">' . esc_html__( 'All months', 'libreevents-calendar' ) . '</option>';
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
		check_admin_referer( 'libreevents_action' );

		if ( get_transient( LibreEvents_Calendar_Plugin::LOCK ) ) {
			set_transient( 'libreevents_notice', array( 'msg' => 'An import is already running; try again in a few minutes.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		set_transient( LibreEvents_Calendar_Plugin::LOCK, 1, 15 * MINUTE_IN_SECONDS );
		try {
			$results = LibreEvents_Calendar_Importer::run_feeds( true );
		} catch ( Exception $e ) {
			$message = __( 'The manual import failed.', 'libreevents-calendar' );
			LibreEvents_Calendar_Importer::log( $message, 'error' );
			$results = array();
			set_transient( 'libreevents_notice', array( 'msg' => $message, 'type' => 'error' ), 120 );
		} finally {
			delete_transient( LibreEvents_Calendar_Plugin::LOCK );
		}

		if ( ! empty( $results ) ) {
			set_transient( 'libreevents_calendar_run_results', $results, 300 );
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
		check_admin_referer( 'libreevents_action' );

		$raw = isset( $_POST['libreevents_test_url'] ) ? wp_strip_all_tags( wp_unslash( $_POST['libreevents_test_url'] ) ) : '';
		if ( ! empty( $_POST['libreevents_schedule'] ) ) {
			$raw = self::tec_source( absint( $_POST['libreevents_schedule'] ) );
		}
		$feed = LibreEvents_Calendar_Plugin::parse_source_line( $raw );
		if ( null === $feed ) {
			set_transient( 'libreevents_notice', array( 'msg' => 'Enter a valid source line (same syntax as the sources box).', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$warnings = array();
		$source = LibreEvents_Calendar_Importer::source_occurrences( $feed, $warnings, true );
		if ( null !== $source['error'] ) {
			set_transient( 'libreevents_test_result', array( 'ok' => 0, 'error' => $source['error'], 'body' => '' ), 300 );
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
		set_transient( 'libreevents_test_result', array(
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
		check_admin_referer( 'libreevents_action' );

		if ( ! isset( $_FILES['libreevents_file']['error'] ) || UPLOAD_ERR_OK !== $_FILES['libreevents_file']['error'] ) {
			set_transient( 'libreevents_notice', array( 'msg' => 'No file was uploaded.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		// PHP supplies the temporary path. Read only this request's actual upload.
		$tmp = isset( $_FILES['libreevents_file']['tmp_name'] ) ? sanitize_text_field( wp_unslash( $_FILES['libreevents_file']['tmp_name'] ) ) : '';
		if ( ! is_uploaded_file( $tmp ) ) {
			wp_die( esc_html__( 'Invalid calendar upload.', 'libreevents-calendar' ) );
		}
		if ( filesize( $tmp ) > 2 * MB_IN_BYTES ) {
			set_transient( 'libreevents_notice', array( 'msg' => 'The file is larger than 2 MB.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$ext = strtolower( (string) pathinfo( sanitize_file_name( wp_unslash( $_FILES['libreevents_file']['name'] ?? '' ) ), PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, array( 'ics', 'ical', 'txt' ), true ) ) {
			set_transient( 'libreevents_notice', array( 'msg' => 'Please upload an .ics file.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		$body = (string) file_get_contents( $tmp );
		if ( '' === trim( $body ) ) {
			set_transient( 'libreevents_notice', array( 'msg' => 'The file is empty.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$category = sanitize_text_field( wp_unslash( isset( $_POST['libreevents_upload_category'] ) ? $_POST['libreevents_upload_category'] : '' ) );
		$summary = LibreEvents_Calendar_Importer::import_content( $body, 'manual', $category, LibreEvents_Calendar_Plugin::settings(), false );

		set_transient( 'libreevents_notice', array(
			'msg'  => $summary['error'] ?: sprintf(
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
		check_admin_referer( 'libreevents_action' );
		update_option( LibreEvents_Calendar_Importer::OPT_LOG, array() );
		set_transient( 'libreevents_notice', array( 'msg' => 'Log cleared.', 'type' => 'success' ), 120 );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * One batch of the The Events Calendar migration (runs via nonce'd GET
	 * link so each batch is a separate request - no timeout risk).
	 */
	public static function maybe_migrate_batch() {
		if ( ! isset( $_GET['page'], $_GET['libreevents_migrate'] ) || self::SLUG !== $_GET['page'] ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to run the migration.' );
		}
		check_admin_referer( 'libreevents_migrate' );

		if ( ! post_type_exists( 'tribe_events' ) ) {
			set_transient( 'libreevents_notice', array( 'msg' => 'The Events Calendar is not active - nothing to migrate.', 'type' => 'error' ), 120 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		$offset = isset( $_GET['libreevents_offset'] ) ? max( 0, (int) $_GET['libreevents_offset'] ) : 0;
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
			$migrated = get_option( 'libreevents_tec_migrated', array() );
			set_transient( 'libreevents_notice', array( 'msg' => 'Migration complete: ' . count( array_filter( (array) $migrated ) ) . ' events copied, ' . count( array_keys( (array) $migrated, 0, true ) ) . ' skipped.', 'type' => 'success' ), 300 );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		foreach ( $ids as $tec_id ) {
			self::migrate_one( (int) $tec_id );
		}

		$next = add_query_arg(
			array(
				'page'        => self::SLUG,
				'libreevents_migrate' => 1,
				'libreevents_offset'   => $offset + 50,
			),
			admin_url( 'edit.php?post_type=' . LibreEvents_Storage::EVENT )
		);
		wp_safe_redirect( add_query_arg( '_wpnonce', wp_create_nonce( 'libreevents_migrate' ), $next ) );
		exit;
	}

	/**
	 * Copy one tribe_events post into an event post.
	 *
	 * @param int $tec_id
	 */
	private static function migrate_one( $tec_id ) {
		$migrated = get_option( 'libreevents_tec_migrated', array() );
		if ( ! is_array( $migrated ) ) {
			$migrated = array();
		}
		if ( ! empty( $migrated[ $tec_id ] ) && get_post( $migrated[ $tec_id ] ) ) {
			return;
		}

		$post = get_post( $tec_id );
		if ( ! $post || 'tribe_events' !== $post->post_type ) {
			$migrated[ $tec_id ] = 0;
			update_option( 'libreevents_tec_migrated', $migrated );
			return;
		}

		$s  = (string) get_post_meta( $tec_id, '_EventStartDate', true );
		$e  = (string) get_post_meta( $tec_id, '_EventEndDate', true );
		$tzid = (string) get_post_meta( $tec_id, '_EventTimezone', true );
		$allday = 'yes' === (string) get_post_meta( $tec_id, '_EventAllDay', true );
		if ( '' === $s ) {
			$migrated[ $tec_id ] = 0;
			update_option( 'libreevents_tec_migrated', $migrated );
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
				update_option( 'libreevents_tec_migrated', $migrated );
				return;
			}
			$start_local = $s;
			$end_local   = $end_local;
			$start_ts = $sd->getTimestamp();
			$end_ts   = $ed2 ? $ed2->getTimestamp() : $start_ts;
			$meta_tz  = ( $evtz->getName() !== $site_tz->getName() ) ? $evtz->getName() : '';
		}

		$new_id = wp_insert_post( wp_slash( array(
			'post_type'    => LibreEvents_Calendar_Post_Types::PTYPE,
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
			update_option( 'libreevents_tec_migrated', $migrated );
			return;
		}

		update_post_meta( $new_id, LibreEvents_Storage::META . 'start_local', $start_local );
		update_post_meta( $new_id, LibreEvents_Storage::META . 'end_local', $end_local );
		update_post_meta( $new_id, LibreEvents_Storage::META . 'start_ts', $start_ts );
		update_post_meta( $new_id, LibreEvents_Storage::META . 'end_ts', $end_ts );
		update_post_meta( $new_id, LibreEvents_Storage::META . 'tz', $meta_tz );
		update_post_meta( $new_id, LibreEvents_Storage::META . 'all_day', $allday ? '1' : '0' );
		update_post_meta( $new_id, LibreEvents_Storage::META . 'url', (string) get_post_meta( $tec_id, '_EventURL', true ) );
		update_post_meta( $new_id, LibreEvents_Storage::META . 'migrated_from', $tec_id );
		if ( get_post_thumbnail_id( $tec_id ) ) {
			set_post_thumbnail( $new_id, get_post_thumbnail_id( $tec_id ) );
		}
		$uid = get_post_meta( $tec_id, '_uid', true );
		$source = get_post_meta( $tec_id, '_tribe_aggregator_source', true );
		$feed = is_string( $source ) ? LibreEvents_Calendar_Plugin::parse_source_line( $source ) : null;
		if ( $uid && $feed ) {
			update_post_meta( $new_id, LibreEvents_Storage::META . 'series', $uid );
			update_post_meta( $new_id, LibreEvents_Storage::META . 'feed', $feed['id'] );
			update_post_meta( $new_id, LibreEvents_Storage::META . 'key', $feed['id'] . '|' . $uid . '@' . $start_ts );
		}

		$venue_id = (int) get_post_meta( $tec_id, '_EventVenueID', true );
		if ( $venue_id ) {
			$venue = get_post( $venue_id );
			if ( $venue ) {
				$term = LibreEvents_Calendar_Importer::find_or_create_term( LibreEvents_Storage::VENUE, $venue->post_title, array(
					'address' => (string) get_post_meta( $venue_id, '_VenueAddress', true ),
				) );
				if ( $term ) {
					wp_set_object_terms( $new_id, array( (int) $term->term_id ), LibreEvents_Storage::VENUE, false );
				}
			}
		}
		$org_id = (int) get_post_meta( $tec_id, '_EventOrganizerID', true );
		if ( $org_id ) {
			$org = get_post( $org_id );
			if ( $org ) {
				$term = LibreEvents_Calendar_Importer::find_or_create_term( LibreEvents_Storage::ORGANIZER, $org->post_title, array(
					'email' => (string) get_post_meta( $org_id, '_OrganizerEmail', true ),
				) );
				if ( $term ) {
					wp_set_object_terms( $new_id, array( (int) $term->term_id ), LibreEvents_Storage::ORGANIZER, false );
				}
			}
		}
		$cats = wp_get_post_terms( $tec_id, 'tribe_events_cat' );
		if ( $cats && ! is_wp_error( $cats ) ) {
			foreach ( $cats as $cat ) {
				$term = LibreEvents_Calendar_Importer::find_or_create_term( LibreEvents_Storage::CATEGORY, $cat->name, array() );
				if ( $term ) {
					wp_set_object_terms( $new_id, array( (int) $term->term_id ), LibreEvents_Storage::CATEGORY, true );
				}
			}
		}

		$migrated[ $tec_id ] = (int) $new_id;
		update_option( 'libreevents_tec_migrated', $migrated );
	}

	/**
	 * Render the settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to manage these settings.' );
		}
		$settings = LibreEvents_Calendar_Plugin::settings();
		$feeds    = LibreEvents_Calendar_Plugin::get_feeds();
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

		$notice = get_transient( 'libreevents_notice' );
		if ( $notice ) {
			delete_transient( 'libreevents_notice' );
			$type = ( isset( $notice['type'] ) && 'error' === $notice['type'] ) ? 'notice-error' : 'notice-success';
			echo '<div class="notice ' . esc_attr( $type ) . ' is-dismissible"><p>' . esc_html( $notice['msg'] ) . '</p></div>';
		}

		$test_mail = LibreEvents_Calendar::query_text( 'libreevents_test_mail' );
		if ( 'accepted' === $test_mail ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'WordPress accepted the test email. Check your inbox and spam folder.', 'libreevents-calendar' ) . '</p></div>';
		} elseif ( 'failed' === $test_mail ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'WordPress could not send the test email.', 'libreevents-calendar' ) . '</p></div>';
		}

		self::render_run_results();
		self::render_test_result();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Feeds & Import', 'libreevents-calendar' ); ?></h1>
			<p class="description"><?php esc_html_e( 'Automatic import from ICS feeds (including Google Calendar) into your event calendar.', 'libreevents-calendar' ); ?></p>

			<h2 class="title"><?php esc_html_e( 'Settings', 'libreevents-calendar' ); ?></h2>
			<form method="post">
				<?php wp_nonce_field( 'libreevents_settings', '_libreevents_nonce' ); ?>
				<input type="hidden" name="libreevents_save_settings" value="1" />
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="libreevents_feeds"><?php esc_html_e( 'Sources', 'libreevents-calendar' ); ?></label></th>
						<td>
							<?php if ( $schedules ) : ?>
								<select name="libreevents_schedule" aria-label="The Events Calendar source">
									<option value="">Optionally copy a scheduled iCalendar source on save</option>
									<?php foreach ( $schedules as $id => $label ) : ?>
										<option value="<?php echo (int) $id; ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php endif; ?>
							<textarea id="libreevents_feeds" name="libreevents_feeds" rows="7" class="large-text code" placeholder="https://example.org/events.ics&#10;Concerts :: https://example.org/concerts.ics"><?php echo esc_textarea( $settings['feeds_raw'] ); ?></textarea>
							<p class="description">
								<?php esc_html_e( 'One source per line. Lines starting with # are ignored. Optional category prefix: "Category :: source".', 'libreevents-calendar' ); ?><br />
								<?php esc_html_e( 'Enter a direct ICS link. Saving schedules requests from your server to the listed hosts. Keep private feed links confidential.', 'libreevents-calendar' ); ?>
								<?php if ( LibreEvents_Calendar_Plugin::supports_scraping() ) : ?>
									<br><?php esc_html_e( 'For permitted public pages, prefix the URL with fb for Facebook or html for websites. Website sources support JSON-LD or a trailing JSON object with CSS selectors.', 'libreevents-calendar' ); ?>
								<?php endif; ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_interval"><?php esc_html_e( 'Import interval', 'libreevents-calendar' ); ?></label></th>
						<td>
							<select id="libreevents_interval" name="libreevents_interval">
								<?php
								$intervals = array(
									900    => __( 'Every 15 minutes', 'libreevents-calendar' ),
									1800   => __( 'Every 30 minutes', 'libreevents-calendar' ),
									3600   => __( 'Hourly', 'libreevents-calendar' ),
									21600  => __( 'Every 6 hours', 'libreevents-calendar' ),
									43200  => __( 'Every 12 hours', 'libreevents-calendar' ),
									86400  => __( 'Daily', 'libreevents-calendar' ),
								);
								foreach ( $intervals as $value => $label ) :
									?>
									<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( (int) $settings['interval'], $value ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Runs via WP-Cron, so it needs site traffic or a real cron job (see README).', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_category_default"><?php esc_html_e( 'Default category', 'libreevents-calendar' ); ?></label></th>
						<td>
							<input type="text" id="libreevents_category_default" name="libreevents_category_default" class="regular-text" value="<?php echo esc_attr( $settings['category_default'] ); ?>" />
							<p class="description"><?php esc_html_e( 'Used for feeds without their own category and without a calendar name.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_post_status"><?php esc_html_e( 'Post status', 'libreevents-calendar' ); ?></label></th>
						<td>
							<select id="libreevents_post_status" name="libreevents_post_status">
								<option value="publish" <?php selected( $settings['post_status'], 'publish' ); ?>><?php esc_html_e( 'Published', 'libreevents-calendar' ); ?></option>
								<option value="draft" <?php selected( $settings['post_status'], 'draft' ); ?>><?php esc_html_e( 'Draft', 'libreevents-calendar' ); ?></option>
								<option value="pending" <?php selected( $settings['post_status'], 'pending' ); ?>><?php esc_html_e( 'Pending review', 'libreevents-calendar' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Status for newly imported events. Updating never changes the status you set manually.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_removal"><?php esc_html_e( 'Event leaves the feed', 'libreevents-calendar' ); ?></label></th>
						<td>
							<select id="libreevents_removal" name="libreevents_removal">
								<option value="draft" <?php selected( $settings['removal'], 'draft' ); ?>><?php esc_html_e( 'Set to draft (recommended)', 'libreevents-calendar' ); ?></option>
								<option value="trash" <?php selected( $settings['removal'], 'trash' ); ?>><?php esc_html_e( 'Move to trash', 'libreevents-calendar' ); ?></option>
								<option value="leave" <?php selected( $settings['removal'], 'leave' ); ?>><?php esc_html_e( 'Leave untouched', 'libreevents-calendar' ); ?></option>
							</select>
							<p class="description"><?php esc_html_e( 'Explicit cancellations apply immediately. Past events stay published if missing. Future events must be missing from two complete, nonempty imports.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Import window', 'libreevents-calendar' ); ?></th>
						<td>
							<input type="number" min="0" max="365" name="libreevents_backfill" value="<?php echo esc_attr( (string) (int) $settings['backfill_days'] ); ?>" class="small-text" /> <?php esc_html_e( 'days back', 'libreevents-calendar' ); ?>
							&nbsp;&nbsp;
							<input type="number" min="1" max="36" name="libreevents_horizon" value="<?php echo esc_attr( (string) (int) $settings['horizon_months'] ); ?>" class="small-text" /> <?php esc_html_e( 'months ahead', 'libreevents-calendar' ); ?>
							<p class="description"><?php esc_html_e( 'Occurrences outside this window are neither imported nor removed.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_week_start"><?php esc_html_e( 'Week starts on', 'libreevents-calendar' ); ?></label></th>
						<td>
							<select id="libreevents_week_start" name="libreevents_week_start">
								<option value="1" <?php selected( (int) $settings['week_start'], 1 ); ?>><?php esc_html_e( 'Monday', 'libreevents-calendar' ); ?></option>
								<option value="0" <?php selected( (int) $settings['week_start'], 0 ); ?>><?php esc_html_e( 'Sunday', 'libreevents-calendar' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Forecasts', 'libreevents-calendar' ); ?></th>
						<td>
							<label><input type="checkbox" name="libreevents_enable_conditions" value="1" <?php checked( $settings['enable_conditions'] ); ?>> <?php esc_html_e( 'Enable weather and tide forecasts', 'libreevents-calendar' ); ?></label><br>
							<p class="description"><?php esc_html_e( 'For eligible events, your server sends coordinates and the site URL to MET Norway and Kartverket. Tide requests include the event date.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Email alerts', 'libreevents-calendar' ); ?></th>
						<td>
							<label><input type="checkbox" name="libreevents_disable_rsvp" value="1" <?php checked( $settings['disable_rsvp'] ); ?>> <?php esc_html_e( 'Disable RSVPs and waiting lists', 'libreevents-calendar' ); ?></label><br>
							<p class="description"><?php esc_html_e( 'Enable a waiting list in the editor for an event created here. Imported and migrated events cannot use waiting lists. Facebook events use the organizer’s own registration.', 'libreevents-calendar' ); ?></p>
							<label><input type="checkbox" id="libreevents_email_alerts" name="libreevents_email_alerts" value="1" <?php checked( (bool) $settings['email_alerts'] ); ?>>
								<?php esc_html_e( 'Enable public signup and email delivery for new events', 'libreevents-calendar' ); ?></label>
							<p class="description"><?php esc_html_e( 'Only confirmed subscribers receive alerts. Turning this off stops signups and delivery. Existing subscriptions are retained.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_filters"><?php esc_html_e( 'Activity filters', 'libreevents-calendar' ); ?></label></th>
						<td>
							<textarea class="large-text" id="libreevents_filters" name="libreevents_filters" rows="5" placeholder="walks | Walking | hike, walk"><?php echo esc_textarea( $settings['filters'] ); ?></textarea>
							<p class="description"><?php esc_html_e( 'One per line. Use key | label | comma-separated title keywords or category names.', 'libreevents-calendar' ); ?></p>
							<label><input type="checkbox" id="libreevents_hide_categories" name="libreevents_hide_categories" value="1" <?php checked( $settings['hide_categories'] ); ?>> <?php esc_html_e( 'Hide category badges on cards', 'libreevents-calendar' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Regular activities', 'libreevents-calendar' ); ?></th>
						<td>
							<label><input type="checkbox" name="libreevents_notice_art" value="1" <?php checked( 'diving', $settings['notice_art'] ); ?>> <?php esc_html_e( 'Show a diving illustration', 'libreevents-calendar' ); ?></label><br>
							<label for="libreevents_notice_title"><?php esc_html_e( 'Heading (leave empty to hide)', 'libreevents-calendar' ); ?></label>
							<input class="widefat" id="libreevents_notice_title" name="libreevents_notice_title" value="<?php echo esc_attr( $settings['notice_title'] ); ?>">
							<label for="libreevents_notice_times"><?php esc_html_e( 'Schedule, one label | time per line', 'libreevents-calendar' ); ?></label>
							<textarea class="large-text" id="libreevents_notice_times" name="libreevents_notice_times" rows="3"><?php echo esc_textarea( $settings['notice_times'] ); ?></textarea>
							<label for="libreevents_notice_text"><?php esc_html_e( 'Details and links (basic HTML allowed)', 'libreevents-calendar' ); ?></label>
							<textarea class="large-text" id="libreevents_notice_text" name="libreevents_notice_text" rows="3"><?php echo esc_textarea( $settings['notice_text'] ); ?></textarea>
							<label for="libreevents_notice_filter"><?php esc_html_e( 'Also show for filter key', 'libreevents-calendar' ); ?></label>
							<input id="libreevents_notice_filter" name="libreevents_notice_filter" value="<?php echo esc_attr( $settings['notice_filter'] ); ?>">
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_image_hosts"><?php esc_html_e( 'Local cover imports', 'libreevents-calendar' ); ?></label></th>
						<td>
							<input class="widefat" id="libreevents_image_hosts" name="libreevents_image_hosts" value="<?php echo esc_attr( $settings['image_hosts'] ); ?>">
							<p class="description"><?php esc_html_e( 'Enter comma-separated domains only for images you can republish. Leave empty to disable copying to the Media Library. Visitors may load images directly from remote hosts when no local cover is available.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_archive_view"><?php esc_html_e( 'Calendar page view', 'libreevents-calendar' ); ?></label></th>
						<td>
							<select id="libreevents_archive_view" name="libreevents_archive_view">
								<option value="grid" <?php selected( $settings['archive_view'], 'grid' ); ?>><?php esc_html_e( 'Month grid', 'libreevents-calendar' ); ?></option>
								<option value="list" <?php selected( $settings['archive_view'], 'list' ); ?>><?php esc_html_e( 'Upcoming list', 'libreevents-calendar' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_list_per_page"><?php esc_html_e( 'Events per page (list)', 'libreevents-calendar' ); ?></label></th>
						<td><input type="number" min="5" max="200" id="libreevents_list_per_page" name="libreevents_list_per_page" value="<?php echo esc_attr( (string) (int) $settings['list_per_page'] ); ?>" class="small-text" /></td>
					</tr>
					<tr>
						<th scope="row"><label for="libreevents_events_slug"><?php esc_html_e( 'Events URL slug', 'libreevents-calendar' ); ?></label></th>
						<td>
							<input type="text" id="libreevents_events_slug" name="libreevents_events_slug" value="<?php echo esc_attr( $settings['events_slug'] ); ?>" class="regular-text" />
							<br /><label for="libreevents_single_slug">Single event slug (optional)</label>
							<input id="libreevents_single_slug" name="libreevents_single_slug" value="<?php echo esc_attr( $settings['single_slug'] ); ?>" class="regular-text" /><br />
							<code><?php echo esc_html( home_url( '/' . $settings['events_slug'] . '/' ) ); ?></code>
							<p class="description"><?php esc_html_e( 'Changing this flushes permalinks. Must not collide with other plugins.', 'libreevents-calendar' ); ?></p>
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save settings', 'libreevents-calendar' ) ); ?>
			</form>

			<h2 class="title"><?php esc_html_e( 'Actions', 'libreevents-calendar' ); ?></h2>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Test email alerts', 'libreevents-calendar' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="libreevents_test_alert" />
							<?php wp_nonce_field( 'libreevents_test_alert', '_libreevents_test_nonce' ); ?>
							<button type="submit" class="button button-secondary" id="efc-test-alert"><?php esc_html_e( 'Send me a test email', 'libreevents-calendar' ); ?></button>
							<p class="description"><?php
								/* translators: %s: Administrator email address. */
								printf( esc_html__( 'Sends one sample to %s without changing subscriptions or alert settings.', 'libreevents-calendar' ), esc_html( wp_get_current_user()->user_email ) ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Run import now', 'libreevents-calendar' ); ?></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;">
							<input type="hidden" name="action" value="libreevents_run_now" />
							<?php wp_nonce_field( 'libreevents_action' ); ?>
							<button type="submit" class="button button-secondary"><?php esc_html_e( 'Run now', 'libreevents-calendar' ); ?></button>
						</form>
						<p class="description"><?php esc_html_e( 'Imports all feeds once, without waiting for the schedule.', 'libreevents-calendar' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="libreevents_test_url"><?php esc_html_e( 'Test a source', 'libreevents-calendar' ); ?></label></th>
					<td>
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="libreevents_test_feed" />
							<?php wp_nonce_field( 'libreevents_action' ); ?>
							<?php if ( $schedules ) : ?>
								<select name="libreevents_schedule" aria-label="The Events Calendar source">
									<option value="">Test a pasted URL or select an existing schedule</option>
									<?php foreach ( $schedules as $id => $label ) : ?>
										<option value="<?php echo (int) $id; ?>"><?php echo esc_html( $label ); ?></option>
									<?php endforeach; ?>
								</select>
							<?php endif; ?>
							<input type="text" id="libreevents_test_url" name="libreevents_test_url" class="large-text" placeholder="https://example.org/events.ics" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Test (imports nothing)', 'libreevents-calendar' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'Your server contacts this source once to preview events without saving them.', 'libreevents-calendar' ); ?></p>
						</form>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="libreevents_upload_category"><?php esc_html_e( 'Import an .ics file', 'libreevents-calendar' ); ?></label></th>
					<td>
						<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="libreevents_upload_file" />
							<?php wp_nonce_field( 'libreevents_action' ); ?>
							<input type="file" id="libreevents_file" name="libreevents_file" accept=".ics,.ical,text/calendar" />
							<input type="text" id="libreevents_upload_category" name="libreevents_upload_category" placeholder="<?php esc_attr_e( 'Category (optional)', 'libreevents-calendar' ); ?>" />
							<p><button type="submit" class="button button-secondary"><?php esc_html_e( 'Import file', 'libreevents-calendar' ); ?></button></p>
							<p class="description"><?php esc_html_e( 'One-time import. Uploading an updated copy of the same file updates existing events; it never removes events missing from the file.', 'libreevents-calendar' ); ?></p>
						</form>
					</td>
				</tr>
				<?php if ( post_type_exists( 'tribe_events' ) ) : ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Migrate from The Events Calendar', 'libreevents-calendar' ); ?></th>
						<td>
							<?php $migrated_count = count( array_filter( (array) get_option( 'libreevents_tec_migrated', array() ) ) ); ?>
							<a class="button button-secondary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'page' => self::SLUG, 'libreevents_migrate' => 1, 'libreevents_offset' => 0 ), admin_url( 'edit.php?post_type=' . LibreEvents_Storage::EVENT ) ), 'libreevents_migrate' ) ); ?>">
								<?php $migrated_count ? esc_html_e( 'Continue migration', 'libreevents-calendar' ) : esc_html_e( 'Copy events now', 'libreevents-calendar' ); ?>
							</a>
							<?php if ( $migrated_count ) : ?>
								<p class="description"><?php
									/* translators: %d: Number of events copied. */
									echo esc_html( sprintf( _n( '%d event copied so far.', '%d events copied so far.', $migrated_count, 'libreevents-calendar' ), $migrated_count ) ); ?></p>
							<?php endif; ?>
							<p class="description">
								<?php esc_html_e( 'Copies events, venues, organizers and categories into this calendar. Nothing in The Events Calendar is modified or deleted. Runs in batches of 50.', 'libreevents-calendar' ); ?><br />
								<?php esc_html_e( 'Limitation: recurring series built with The Events Calendar\'s own recurrence editor migrate as single events on their first occurrence. Re-import those calendars from ICS instead.', 'libreevents-calendar' ); ?>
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
		$state = get_option( LibreEvents_Calendar_Importer::OPT_STATE, array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}
		$next = wp_next_scheduled( LibreEvents_Calendar_Plugin::CRON );
		?>
		<h2 class="title"><?php esc_html_e( 'Source status', 'libreevents-calendar' ); ?></h2>
		<?php if ( ! $feeds ) : ?>
			<p><?php esc_html_e( 'No active sources.', 'libreevents-calendar' ); ?></p>
		<?php else : ?>
			<?php $type_labels = array( 'ics' => 'ICS', 'fb' => 'Facebook', 'html' => 'Website' ); ?>
			<table class="widefat striped" style="max-width:900px;">
				<thead>
					<tr><th><?php esc_html_e( 'Source', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Type', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Category', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Last run', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Result', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Counts', 'libreevents-calendar' ); ?></th></tr>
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
							<td><code style="word-break:break-all;"><?php echo esc_html( LibreEvents_Calendar_Importer::source_label( $feed ) ); ?></code></td>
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
				<?php esc_html_e( 'No import scheduled (no feeds saved yet).', 'libreevents-calendar' ); ?>
			<?php endif; ?>
		</p>
		<?php
	}

	private static function render_run_results() {
		$results = get_transient( 'libreevents_calendar_run_results' );
		if ( ! $results ) {
			return;
		}
		delete_transient( 'libreevents_calendar_run_results' );
		?>
		<div class="card" style="max-width:900px;">
			<h2 class="title"><?php esc_html_e( 'Last import run', 'libreevents-calendar' ); ?></h2>
			<table class="widefat striped">
				<thead><tr><th><?php esc_html_e( 'Feed', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Found', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Created', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Updated', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Unchanged', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Removed', 'libreevents-calendar' ); ?></th><th><?php esc_html_e( 'Errors', 'libreevents-calendar' ); ?></th></tr></thead>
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
		$t = get_transient( 'libreevents_test_result' );
		if ( ! $t ) {
			return;
		}
		delete_transient( 'libreevents_test_result' );
		?>
		<div class="card" style="max-width:900px;">
			<h2 class="title"><?php esc_html_e( 'Feed test', 'libreevents-calendar' ); ?></h2>
			<?php if ( empty( $t['ok'] ) ) : ?>
				<p style="color:#b32d2e;"><strong><?php esc_html_e( 'Failed:', 'libreevents-calendar' ); ?></strong> <?php echo esc_html( isset( $t['error'] ) ? $t['error'] : 'unknown error' ); ?></p>
				<?php if ( ! empty( $t['body'] ) ) : ?>
					<pre style="white-space:pre-wrap;overflow-wrap:anywhere;"><?php echo esc_html( (string) $t['body'] ); ?></pre>
				<?php endif; ?>
			<?php else : ?>
				<p>
					<strong><?php esc_html_e( 'OK.', 'libreevents-calendar' ); ?></strong>
					<?php
					/* translators: %d: Number of occurrences in the import window. */
					echo esc_html( sprintf( _n( '%d occurrence in the import window', '%d occurrences in the import window', (int) $t['total'], 'libreevents-calendar' ), (int) $t['total'] ) );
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
					<p class="description"><?php esc_html_e( 'First 12 occurrences only. Save the feed, then use "Run now" to import.', 'libreevents-calendar' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_log() {
		$log = get_option( LibreEvents_Calendar_Importer::OPT_LOG, array() );
		if ( ! is_array( $log ) ) {
			$log = array();
		}
		$log = array_slice( array_reverse( $log ), 0, 40 );
		?>
		<h2 class="title"><?php esc_html_e( 'Log', 'libreevents-calendar' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="libreevents_clear_log" />
			<?php wp_nonce_field( 'libreevents_action' ); ?>
			<p><button type="submit" class="button-link" style="color:#b32d2e;"><?php esc_html_e( 'Clear log', 'libreevents-calendar' ); ?></button></p>
		</form>
		<?php if ( ! $log ) : ?>
			<p><?php esc_html_e( 'No log entries yet.', 'libreevents-calendar' ); ?></p>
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
