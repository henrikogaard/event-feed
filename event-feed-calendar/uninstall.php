<?php
/**
 * Remove settings and private participation data, including on inactive upgrades
 * whose previously registered uninstall callback used the old class name.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/event-feed-calendar.php';
Event_Feed_Calendar_Plugin::uninstall();
