<?php
/**
 * Remove settings and private participation data, including on inactive upgrades
 * whose previously registered uninstall callback used the old class name.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/libreevents-calendar.php';
LibreEvents_Calendar_Plugin::uninstall();
