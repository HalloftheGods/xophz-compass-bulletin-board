<?php

/**
 * Fired when the plugin is uninstalled.
 *
 * @link       https://github.com/HalloftheGods/xophz-compass-bulletin-board
 * @since      1.0.0
 *
 * @package    Xophz_Compass_Bulletin_Board
 */

// If uninstall not called from WordPress, then exit.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$timestamp = wp_next_scheduled( 'xophz_bb_discord_sync_cron' );
if ( $timestamp ) {
	wp_unschedule_event( $timestamp, 'xophz_bb_discord_sync_cron' );
}
