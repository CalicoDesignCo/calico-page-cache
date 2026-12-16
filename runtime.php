<?php
namespace Calico\PageCache;

use FacebookPixelPlugin\Core\FacebookParamBuilder;
use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\Core\FacebookServerSideEvent;
use FacebookPixelPlugin\Core\FacebookSignalState;

defined( 'ABSPATH' ) || exit;

const META_FILE = 'official-facebook-pixel/facebook-for-wordpress.php';
const EARLY_ENGINE = 'calico-page-cache/calico-page-cache.php';

function meta_state() {
	$active = get_option( 'active_plugins', array() );
	if ( ! in_array( META_FILE, $active, true ) ) {
		return 'absent';
	}
	if ( ! defined( FacebookPluginConfig::class . '::PLUGIN_VERSION' )
		|| '5.2.2' !== FacebookPluginConfig::PLUGIN_VERSION
		|| ! is_callable( array( FacebookSignalState::class, 'is_held' ) )
		|| ! is_callable( array( FacebookParamBuilder::class, 'get_fbp' ) )
		|| ! is_callable( array( FacebookServerSideEvent::class, 'get_instance' ) )
		|| ! method_exists( FacebookServerSideEvent::class, 'get_num_tracked_events' ) ) {
		return 'unsupported';
	}
	return 'supported';
}

function meta_response_safe() {
	try {
		$events = FacebookServerSideEvent::get_instance();
		return ! FacebookSignalState::is_held() && is_callable( array( $events, 'get_num_tracked_events' ) )
			&& ! $events->get_num_tracked_events();
	} catch ( \Throwable $error ) {
		return false;
	}
}

// Fixed, non-autoloaded counters. No visitor identifiers, cookie values or URLs.
function count_result( $status, $early = false ) {
	global $wpdb;
	if ( ! isset( $wpdb->options ) || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' )
		|| 0 === strpos( $_SERVER['HTTP_USER_AGENT'] ?? '', 'Calico Page Cache' )
		|| 'BYPASS; signed-in' === $status ) {
		return;
	}
	$bucket = $early ? 'early' : ( in_array( $status, array( 'HIT', 'MISS' ), true ) ? strtolower( $status ) : 'bypass' );
	$name = 'calico_page_cache_stat_' . $bucket;
	// Increment at the database to avoid losing concurrent hits.
	$changed = $wpdb->query( $wpdb->prepare(
		"UPDATE {$wpdb->options} SET option_value = CAST(option_value AS UNSIGNED) + 1 WHERE option_name = %s", $name
	) );
	if ( 0 === $changed ) {
		if ( ! add_option( $name, 1, '', false ) ) {
			$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = option_value + 1 WHERE option_name = %s", $name ) );
		}
	}
}

function early_file() {
	return WP_CONTENT_DIR . '/advanced-cache.php';
}

function own_reader() {
	$file = early_file();
	return ! is_link( $file ) && is_file( $file ) && is_readable( $file )
		&& hash_file( 'sha256', __DIR__ . '/reader.php' ) === hash_file( 'sha256', $file );
}

function early_request() {
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! empty( $_GET ) || ! empty( $_POST )
		|| ! empty( $_COOKIE ) || ! empty( $_SERVER['QUERY_STRING'] ) || session_status() === PHP_SESSION_ACTIVE
		|| ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || is_multisite() || is_admin()
		|| ( defined( 'DOING_CRON' ) && DOING_CRON ) || ( defined( 'WP_CLI' ) && WP_CLI )
		|| ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) || ( defined( 'WP_SANDBOX_SCRAPING' ) && WP_SANDBOX_SCRAPING )
		|| 200 !== http_response_code() || headers_sent() || ob_get_length() ) {
		return false;
	}
	foreach ( array( 'HTTP_COOKIE', 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW',
		'PHP_AUTH_DIGEST', 'REMOTE_USER', 'HTTP_RANGE', 'HTTP_IF_MATCH', 'HTTP_IF_NONE_MATCH', 'HTTP_IF_RANGE',
		'HTTP_IF_MODIFIED_SINCE', 'HTTP_IF_UNMODIFIED_SINCE', 'HTTP_X_HTTP_METHOD_OVERRIDE', 'HTTP_X_REQUESTED_WITH' ) as $key ) {
		if ( '' !== (string) ( $_SERVER[ $key ] ?? '' ) ) {
			return false;
		}
	}
	$uri = $_SERVER['REQUEST_URI'] ?? '';
	return ! empty( $_SERVER['HTTP_HOST'] ) && preg_match( '~^/[a-zA-Z0-9/_-]*$~D', $uri )
		&& ! preg_match( '~^/(wp-admin|wp-json|wp-content|wp-includes)(/|$)~i', $uri );
}

// wp_is_mobile() is loaded after muplugins_loaded. Require agreement when writing.
function early_device() {
	if ( isset( $_SERVER['HTTP_SEC_CH_UA_MOBILE'] ) ) {
		return '?1' === $_SERVER['HTTP_SEC_CH_UA_MOBILE'] ? 'mobile' : 'desktop';
	}
	return preg_match( '/Mobile|Android|Silk\/|Kindle|BlackBerry|Opera Mini|Opera Mobi/', $_SERVER['HTTP_USER_AGENT'] ?? '' ) ? 'mobile' : 'desktop';
}

function early_url() {
	return ( is_ssl() ? 'https://' : 'http://' ) . strtolower( $_SERVER['HTTP_HOST'] ) . $_SERVER['REQUEST_URI'];
}

function early_allowed( $config, $id ) {
	return ! empty( $config['enabled'] ) && ! empty( $config['early'] ) && $id > 0
		&& in_array( $id, $config['early_pages'] ?? array(), true )
		&& ! in_array( $id, $config['exclusions'] ?? array(), true )
		&& ! in_array( $id, $config['tracking_pages'] ?? array(), true );
}

function early_headers( $id, $html, $expires ) {
	$config = settings();
	if ( ! early_allowed( $config, $id ) || ! defined( 'WP_CACHE' ) || ! WP_CACHE || ! early_request()
		|| ! own_reader() || current_device() !== early_device() || 'absent' !== meta_state()
		|| 'page' !== get_post_type( $id ) || preg_match( '~<form\b|wpnonce|wpApiSettings|wpadminbar|_ajax_nonce~i', $html )
		|| conversion_candidate( get_post_field( 'post_name', $id, 'raw' ) ) ) {
		return array();
	}
	$lines = array();
	foreach ( headers_list() as $line ) {
		if ( preg_match( '/^(X-Calico-Page-Cache|X-Powered-By):/i', $line ) ) {
			continue;
		}
		if ( ! preg_match( '/^(Content-Type|Link|X-Pingback|X-Content-Type-Options|X-Frame-Options|Referrer-Policy|Permissions-Policy|Strict-Transport-Security|Content-Language|X-Robots-Tag):/i', $line )
			|| preg_match( '/[\r\n]/', $line ) ) {
			return array();
		}
		$lines[] = $line;
	}
	if ( ! $lines ) {
		return array();
	}
	$limit = min( $expires, time() + 300 );
	set_transient( 'calico_early_' . hash( 'sha256', early_url() ), $id, max( 1, $expires - time() ) );
	return array( 'until' => $limit, 'headers' => $lines, 'plugins' => get_option( 'active_plugins', array() ) );
}

function serve_early() {
	global $wpdb;
	if ( ! early_request() || ! defined( 'WP_CACHE' ) || ! WP_CACHE || ! own_reader() ) {
		return;
	}
	$plugins = get_option( 'active_plugins', array() );
	$config = get_option( 'calico_page_cache_settings', array() );
	if ( empty( $config['early'] ) || ! in_array( EARLY_ENGINE, $plugins, true ) || in_array( META_FILE, $plugins, true )
		|| ! is_file( WP_PLUGIN_DIR . '/' . EARLY_ENGINE ) || ( defined( 'WP_RECOVERY_MODE_SESSION_ID' ) ) ) {
		return;
	}
	$url = early_url();
	$id = (int) get_transient( 'calico_early_' . hash( 'sha256', $url ) );
	if ( ! early_allowed( $config, $id ) ) {
		return;
	}
	$item = get_transient( 'calico_page_cache_v2_' . $id . '_' . early_device() );
	$proof = $item['early'] ?? array();
	if ( empty( $proof['headers'] ) || $proof['until'] <= time() || $item['expires'] <= time()
		|| $item['url'] !== $url || $plugins !== $proof['plugins'] || empty( $item['generation'] )
		|| get_option( 'calico_page_cache_generation' ) !== $item['generation'] ) {
		return;
	}
	// Confirm the underlying page is still public even after a missed invalidation.
	if ( ! $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE ID=%d AND post_type='page' AND post_status='publish' AND post_password=''", $id ) ) ) {
		return;
	}
	foreach ( headers_list() as $line ) {
		if ( ! preg_match( '/^(X-Powered-By|Content-Type):/i', $line ) ) {
			return;
		}
	}
	foreach ( $proof['headers'] as $line ) {
		header( $line, 0 !== stripos( $line, 'Link:' ) );
	}
	header( 'X-Calico-Page-Cache: HIT' );
	header( 'X-Calico-Delivery: early' );
	count_result( 'HIT', true );
	echo $item['html'];
	exit;
}
