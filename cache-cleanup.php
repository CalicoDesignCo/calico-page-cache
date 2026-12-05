<?php

namespace Calico\PageCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const CLEANUP_EVENT = 'calico_page_cache_cleanup';
const CLEANUP_REQUEST = 'calico_page_cache_cleanup_request';
const CLEANUP_BATCH_SIZE = 30;

add_action( CLEANUP_EVENT, __NAMESPACE__ . '\\cleanup_cache_batch', 10, 2 );

function queue_cache_cleanup() {
	$request = wp_generate_uuid4();
	update_option( CLEANUP_REQUEST, $request, false );
	wp_schedule_single_event( time() + 5, CLEANUP_EVENT, array( $request, '' ) );
}

function stop_cache_cleanup() {
	wp_unschedule_hook( CLEANUP_EVENT );
	delete_option( CLEANUP_REQUEST );
}

function cleanup_cache_batch( $request, $cursor ) {
	global $wpdb;

	// A newer manual clear always starts a fresh sweep from the first key.
	if ( $request !== get_option( CLEANUP_REQUEST ) ) {
		return;
	}

	$prefix = '_transient_' . CACHE_KEY_PREFIX;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT option_name, SUBSTRING(option_value, 1, 96) AS payload_header
		FROM {$wpdb->options}
		WHERE option_name LIKE %s AND option_name > %s
		ORDER BY option_name ASC LIMIT %d",
		$wpdb->esc_like( $prefix ) . '%',
		$cursor,
		CLEANUP_BATCH_SIZE + 1
	) );
	$current_generation = get_option( GENERATION );
	if ( ! $rows || ! $current_generation ) {
		return;
	}

	foreach ( array_slice( $rows, 0, CLEANUP_BATCH_SIZE ) as $row ) {
		$cursor = $row->option_name;
		// Calico stores the generation first, so the scan never loads HTML.
		if ( 0 !== strpos( $cursor, $prefix )
			|| ! preg_match( '/\A[0-9]+_(?:desktop|mobile)\z/', substr( $cursor, strlen( $prefix ) ) )
			|| ! preg_match( '/\Aa:[0-9]+:\{s:10:"generation";s:36:"([a-f0-9-]{36})";/', $row->payload_header, $header )
			|| $current_generation === $header[1] ) {
			continue;
		}
		delete_invalidated_database_copy( $cursor, $header[0], $header[1] );
	}

	if ( count( $rows ) > CLEANUP_BATCH_SIZE && $request === get_option( CLEANUP_REQUEST ) ) {
		wp_schedule_single_event( time() + 1, CLEANUP_EVENT, array( $request, $cursor ) );
	}
}

function delete_invalidated_database_copy( $option_name, $header, $generation ) {
	global $wpdb;

	$timeout = '_transient_timeout_' . substr( $option_name, strlen( '_transient_' ) );
	// Both rows are removed in one write. The header and live generation
	// checks protect a copy refreshed between the scan and this statement.
	$deleted = $wpdb->query( $wpdb->prepare(
		"DELETE body, expiry FROM {$wpdb->options} body
		LEFT JOIN {$wpdb->options} expiry ON expiry.option_name = %s
		INNER JOIN {$wpdb->options} live ON live.option_name = %s
		WHERE body.option_name = %s AND body.option_value LIKE %s AND live.option_value <> %s",
		$timeout,
		GENERATION,
		$option_name,
		$wpdb->esc_like( $header ) . '%',
		$generation
	) );
	if ( $deleted ) {
		wp_cache_delete( $option_name, 'options' );
		wp_cache_delete( $timeout, 'options' );
	}
}
