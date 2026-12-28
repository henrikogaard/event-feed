<?php
/**
 * Plugin Name: LibreEvents Calendar
 * Description: Publish events, sync iCalendar feeds and import public website and Facebook events.
 * Update URI: https://github.com/henrikogaard/event-feed
 * Version: 1.5.0
 * Author: Henrik Øgård
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: libreevents-calendar
 * Domain Path: /languages
 *
 * Copyright (C) 2026 Henrik Øgård
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LIBREEVENTS_CALENDAR_VERSION', '1.5.0' );
define( 'LIBREEVENTS_CALENDAR_PLUGIN_FILE', __FILE__ );
define( 'LIBREEVENTS_CALENDAR_PATH', plugin_dir_path( __FILE__ ) );

require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-dom.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-dates.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-scraper.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-facebook.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-web-sources.php';
require_once LIBREEVENTS_CALENDAR_PATH . 'includes/class-plugin.php';
