<?php
/**
 * Plugin Name: Calico Page Cache
 * Description: Site-wide HTML caching for eligible public content, with exclusions by page name.
 * Version: 0.9.1
 * Plugin URI: https://github.com/CalicoDesignCo/calico-page-cache
 * Update URI: https://github.com/CalicoDesignCo/calico-page-cache
 * Requires at least: 6.5
 * Requires PHP: 7.4
 * Author: Calico
 * License: GPL-2.0-or-later
 * Text Domain: calico-page-cache
 */

namespace Calico\PageCache;

use FacebookPixelPlugin\Core\FacebookParamBuilder;
use FacebookPixelPlugin\Core\FacebookPluginConfig;
use FacebookPixelPlugin\Core\FacebookServerSideEvent;
use FacebookPixelPlugin\Core\FacebookSignalState;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const SETTINGS = 'calico_page_cache_settings';
const GENERATION = 'calico_page_cache_generation';
const CACHE_KEY_PREFIX = 'calico_page_cache_v2_';
const MAX_BYTES = 1048576;
const UNITS = array( 'minutes' => 60, 'hours' => 3600, 'days' => 86400 );
const DEFAULT_DURATION = array( 'amount' => 1, 'unit' => 'minutes' );

require_once __DIR__ . '/runtime.php';
require_once __DIR__ . '/operations.php';
require_once __DIR__ . '/precache.php';
require_once __DIR__ . '/cache-cleanup.php';
require_once __DIR__ . '/updater.php';

Updater::register( __FILE__ );

add_action( 'template_redirect', __NAMESPACE__ . '\\serve_page', PHP_INT_MAX );
add_action( 'admin_init', __NAMESPACE__ . '\\register_settings' );
add_action( 'admin_init', __NAMESPACE__ . '\\redirect_legacy_settings' );
add_action( 'admin_menu', __NAMESPACE__ . '\\add_settings_page' );
add_action( 'admin_bar_menu', __NAMESPACE__ . '\\add_toolbar_item', 90 );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\toolbar_styles' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\settings_styles' );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\toolbar_styles' );
add_action( 'admin_post_calico_page_cache_clear', __NAMESPACE__ . '\\clear_from_admin' );
add_action( 'wp_after_insert_post', __NAMESPACE__ . '\\clear_cache', 10, 0 );
add_action( 'deleted_post', __NAMESPACE__ . '\\clear_cache', 10, 0 );
add_action( 'wp_update_nav_menu', __NAMESPACE__ . '\\clear_cache', 10, 0 );
add_action( 'customize_save_after', __NAMESPACE__ . '\\clear_cache', 10, 0 );
add_action( 'elementor/editor/after_save', __NAMESPACE__ . '\\clear_cache', 10, 0 );
add_action( 'switch_theme', __NAMESPACE__ . '\\clear_cache', 10, 0 );
add_action( 'add_option_' . SETTINGS, __NAMESPACE__ . '\\initialize_settings', 10, 0 );
add_action( 'update_option_' . SETTINGS, __NAMESPACE__ . '\\settings_changed', 10, 2 );
add_action( 'update_option_timezone_string', __NAMESPACE__ . '\\refresh_calendar_schedule', 10, 0 );
add_action( 'update_option_gmt_offset', __NAMESPACE__ . '\\refresh_calendar_schedule', 10, 0 );
register_activation_hook( __FILE__, __NAMESPACE__ . '\\activate_plugin_settings' );
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\\deactivate_plugin' );
register_uninstall_hook( __FILE__, __NAMESPACE__ . '\\uninstall' );

function settings() {
	$config = get_option( SETTINGS, array() );
	if ( isset( $config['exclusions'] ) ) {
		return $config + array( 'early' => false, 'early_pages' => array(), 'tracking_pages' => array(), 'analytics_hits' => false, 'timeout' => 8, 'cache_forms' => true, 'precache' => DEFAULT_PRECACHE, 'warm_on_edit' => true );
	}

	// An enabled 0.1 configuration applied only to specific pages.
	return array(
		'enabled'    => false,
		'global'     => $config['global'] ?? DEFAULT_DURATION,
		'pages'      => array_filter( $config['pages'] ?? array(), static function ( $row ) {
			return isset( $row['duration'] );
		} ),
		'exclusions' => array(),
		'tracking_pages' => array(),
		'early' => false,
		'early_pages' => array(),
		'analytics_hits' => false,
		'timeout' => 8,
		'cache_forms' => true,
		'precache'   => DEFAULT_PRECACHE,
		'warm_on_edit' => true,
	);
}

function has_other_page_cache() {
	return defined( 'WP_CACHE' ) && WP_CACHE && is_file( early_file() ) && ! own_reader();
}

function cache_key( $page_id, $device ) {
	return CACHE_KEY_PREFIX . $page_id . '_' . $device;
}

function clear_cache() {
	update_option( GENERATION, wp_generate_uuid4(), true );
}

function activate_plugin_settings() {
	// Older installs may have been activated without ever saving the settings.
	if ( null === get_option( SETTINGS, null ) && ! get_option( GENERATION ) ) {
		$defaults = settings();
		$defaults['enabled'] = true;
		$defaults['analytics_hits'] = true;
		$defaults['global'] = array( 'amount' => 7, 'unit' => 'days' );
		$defaults['precache'] = array( 'mode' => 'days', 'amount' => 1 ) + DEFAULT_PRECACHE;
		if ( add_option( SETTINGS, $defaults, '', true ) ) {
			// The add_option hook initializes the generation and schedules pre-caching.
			return;
		}
	}
	initialize_settings();
}

function initialize_settings() {
	clear_cache();
	sync_precache_schedule();
}

function settings_changed( $previous, $current ) {
	$cache_settings = array( 'enabled', 'global', 'pages', 'exclusions', 'tracking_pages', 'early', 'early_pages', 'cache_forms' );
	if ( ! empty( $previous['early'] ) && empty( $current['early'] ) ) {
		remove_reader();
	}
	foreach ( $cache_settings as $key ) {
		if ( ( $previous[ $key ] ?? null ) !== ( $current[ $key ] ?? null ) ) {
			clear_cache();
			break;
		}
	}
	if ( ( $previous['enabled'] ?? false ) !== ( $current['enabled'] ?? false )
		|| ( $previous['precache'] ?? DEFAULT_PRECACHE ) !== ( $current['precache'] ?? DEFAULT_PRECACHE ) ) {
		sync_precache_schedule( true );
	}
	if ( ( $previous['warm_on_edit'] ?? true ) && ! ( $current['warm_on_edit'] ?? true ) ) {
		wp_unschedule_hook( PRECACHE_EDIT );
	}
	prune_legacy_entries( $previous );
}

function prune_legacy_entries( $previous ) {
	if ( ! isset( $previous['exclusions'] ) ) {
		foreach ( array_keys( $previous['pages'] ?? array() ) as $page_id ) {
			delete_transient( 'calico_page_cache_v1_' . $page_id . '_desktop' );
			delete_transient( 'calico_page_cache_v1_' . $page_id . '_mobile' );
		}
	}
}

function deactivate_plugin() {
	remove_reader();
	clear_cache();
	stop_precache();
	stop_cache_cleanup();
}

function uninstall() {
	remove_reader();
	foreach ( array( 'hit', 'miss', 'early', 'bypass' ) as $counter ) {
		delete_option( 'calico_page_cache_stat_' . $counter );
	}
	stop_precache();
	stop_cache_cleanup();
	delete_site_transient( Updater::CACHE );
	delete_option( PRECACHE_REPORT );
	prune_legacy_entries( get_option( SETTINGS, array() ) );
	delete_option( SETTINGS );
	delete_option( GENERATION );
}

function mark_response( $status ) {
	global $calico_cache_outcome;
	if ( ! isset( $calico_cache_outcome ) ) {
		register_shutdown_function( static function () {
			count_result( $GLOBALS['calico_cache_outcome'] );
		} );
	}
	$calico_cache_outcome = $status;
	if ( ! headers_sent() ) {
		header( 'X-Calico-Page-Cache: ' . $status );
	}
}

function is_cacheable_post_type( $type ) {
	$object = get_post_type_object( $type );
	return $object && $object->public && is_post_type_viewable( $object )
		&& ! in_array( $type, array( 'attachment', 'product', 'elementor_library' ), true );
}

function request_url() {
	return ( is_ssl() ? 'https://' : 'http://' ) . strtolower( $_SERVER['HTTP_HOST'] ?? '' )
		. ( $_SERVER['REQUEST_URI'] ?? '' );
}

function page_exclusion_reason( $config, $page_id ) {
	if ( in_array( $page_id, $config['tracking_pages'], true ) ) {
		return 'tracking-protected';
	}
	return in_array( $page_id, $config['exclusions'], true ) ? 'excluded' : '';
}

function content_bypass_reason( $config, $page_id ) {
	if ( ! $config['enabled'] ) {
		return 'disabled';
	}
	if ( is_multisite() || has_other_page_cache() ) {
		return 'unsupported-cache-environment';
	}
	if ( is_preview() || is_customize_preview() || is_embed() || is_feed() || is_trackback() || is_paged() || is_404() ) {
		return 'unsupported-view';
	}
	$exclusion = page_exclusion_reason( $config, $page_id );
	if ( $exclusion ) {
		return $exclusion;
	}
	if ( ! is_home() && ( ! is_singular() || ! is_cacheable_post_type( get_post_type( $page_id ) ) ) ) {
		return 'unsupported-view';
	}
	if ( $page_id && ( 'publish' !== get_post_status( $page_id ) || '' !== get_post_field( 'post_password', $page_id, 'raw' ) ) ) {
		return 'protected-page';
	}
	if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() || is_wc_endpoint_url() ) ) {
		return 'woocommerce';
	}
	if ( ! empty( $_GET ) || false !== strpos( $_SERVER['REQUEST_URI'] ?? '', '?' ) ) {
		return 'query-string';
	}

	$canonical = $page_id ? get_permalink( $page_id ) : home_url( '/' );
	$parts = wp_parse_url( $canonical );
	$host = strtolower( $parts['host'] ?? '' );
	if ( isset( $parts['port'] ) ) {
		$host .= ':' . $parts['port'];
	}
	if ( ! $host || isset( $parts['query'] )
		|| request_url() !== ( $parts['scheme'] ?? '' ) . '://' . $host . ( $parts['path'] ?? '/' ) ) {
		return 'noncanonical-url';
	}

	return '';
}

// Inspect both representations. PHP normalizes dots, spaces and array keys.
function analytics_only_request() {
	$raw = $_SERVER['HTTP_COOKIE'] ?? '';
	if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > 8192 || empty( $_COOKIE ) ) {
		return false;
	}
	$seen = array();
	foreach ( explode( ';', $raw ) as $pair ) {
		if ( ! preg_match( '/\A[ \t]*(_ga(?:_[A-Za-z0-9]{1,32})?|_gid|_fbp|_fbc|_gcl_au)=([A-Za-z0-9._$%~-]{1,1024})\z/', $pair, $m ) ) {
			return false;
		}
		$key = $m[1];
		if ( isset( $seen[ $key ] ) || ( $_COOKIE[ $key ] ?? null ) !== rawurldecode( $m[2] ) ) {
			return false;
		}
		$seen[ $key ] = true;
	}
	return count( $seen ) === count( $_COOKIE );
}

function visitor_bypass_reason( $analytics_hit = false ) {
	if ( is_user_logged_in() ) {
		return 'signed-in';
	}
	if ( ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || session_status() === PHP_SESSION_ACTIVE ) {
		return 'cache-opt-out-or-session';
	}
	if ( 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
		return 'method';
	}
	if ( ! $analytics_hit && ( ! empty( $_SERVER['HTTP_COOKIE'] ) || ! empty( $_COOKIE ) ) ) {
		return 'cookies';
	}
	foreach ( array( 'HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'PHP_AUTH_USER', 'PHP_AUTH_PW', 'PHP_AUTH_DIGEST', 'REMOTE_USER' ) as $field ) {
		if ( '' !== trim( (string) ( $_SERVER[ $field ] ?? '' ) ) ) {
			return 'authorization';
		}
	}
	if ( isset( $_SERVER['HTTP_RANGE'] ) || isset( $_SERVER['HTTP_IF_NONE_MATCH'] )
		|| isset( $_SERVER['HTTP_IF_MODIFIED_SINCE'] ) || isset( $_SERVER['HTTP_IF_MATCH'] )
		|| isset( $_SERVER['HTTP_IF_UNMODIFIED_SINCE'] ) || isset( $_SERVER['HTTP_IF_RANGE'] ) ) {
		return 'conditional-or-range';
	}

	return '';
}

function meta_browser_cookie( $config ) {
	if ( 'supported' !== meta_state() ) {
		return '';
	}
	if ( ! meta_response_safe() ) {
		return false;
	}
	try {
		$value = FacebookParamBuilder::get_fbp();
	} catch ( \Throwable $error ) {
		return false;
	}
	return is_string( $value ) && preg_match( '/^fb\.\d+\.\d+\.\d+(?:\.[A-Za-z0-9_-]+)?$/D', $value ) ? $value : '';
}

/**
 * Require the same response headers before and after rendering. This avoids
 * replaying HTML that depends on headers added by the template.
 */
function response_signature( $meta_cookie, &$reason = null ) {
	if ( headers_sent() || 200 !== http_response_code() ) {
		return null;
	}

	$headers = array( ($_SERVER['HTTP_HOST'] ?? '') . ($_SERVER['REQUEST_URI'] ?? ''), is_ssl() ? 'https' : 'http', meta_state() );
	$is_html = false;
	$sets_meta_cookie = false;
	foreach ( headers_list() as $header ) {
		list( $name, $value ) = explode( ':', $header, 2 );
		$name = strtolower( $name );
		$value = trim( $value );
		if ( 'x-calico-page-cache' === $name ) {
			continue;
		}
		if ( 'set-cookie' === $name && ! $sets_meta_cookie && '' !== $meta_cookie
			&& '_fbp=' . $meta_cookie === explode( ';', $value, 2 )[0] ) {
			$sets_meta_cookie = true;
			// Keep the cookie on this response. Record only its presence for cache comparison.
			$headers[] = 'set-cookie: _fbp';
			continue;
		}
		if ( 'set-cookie' === $name ) {
			$reason = 'response-cookies';
			return null;
		}
		if ( in_array( $name, array( 'location', 'content-length', 'content-encoding', 'content-disposition' ), true ) ) {
			return null;
		}
		if ( 'vary' === $name && 'accept-encoding' !== strtolower( $value ) ) {
			return null;
		}
		if ( 'cache-control' === $name && preg_match( '/(?:^|,)\s*(?:private|no-cache|no-store|(?:s-)?max-age\s*=\s*"?0"?)\s*(?:[,=]|$)/i', $value ) ) {
			return null;
		}
		if ( 'content-type' === $name ) {
			$is_html = 'text/html' === strtolower( trim( explode( ';', $value, 2 )[0] ) );
		}
		$headers[] = $name . ': ' . $value;
	}

	sort( $headers, SORT_STRING );
	return $is_html ? array( 'hash' => hash( 'sha256', implode( "\n", $headers ) ), 'meta_cookie' => $sets_meta_cookie ) : null;
}

function current_device() {
	return wp_is_mobile() ? 'mobile' : 'desktop';
}

function page_ttl( $config, $page_id ) {
	$duration = $config['pages'][ $page_id ]['duration'] ?? $config['global'];
	return $duration['amount'] * UNITS[ $duration['unit'] ];
}

function fresh_entry( $key, $generation, $ttl, $url ) {
	$entry = get_transient( $key );
	if ( $generation && is_array( $entry ) && $generation === $entry['generation'] && $ttl === $entry['ttl']
		&& $url === $entry['url'] && time() < $entry['expires'] ) {
		return $entry;
	}
	return null;
}

function serve_page() {
	$page_id = get_queried_object_id();
	$config = settings();
	$analytics_hit = ! empty( $config['analytics_hits'] ) && analytics_only_request();
	$reason = content_bypass_reason( $config, $page_id ) ?: visitor_bypass_reason( $analytics_hit );
	if ( $reason ) {
		mark_response( 'BYPASS; ' . $reason );
		return;
	}

	$meta_cookie = meta_browser_cookie( $config );
	if ( false === $meta_cookie ) {
		mark_response( 'BYPASS; tracking-response' );
		return;
	}
	$header_reason = null;
	$signature = response_signature( $meta_cookie, $header_reason );
	if ( null === $signature ) {
		mark_response( 'BYPASS; ' . ( $header_reason ?: 'response-headers' ) );
		return;
	}

	$key = cache_key( $page_id, current_device() );
	$ttl = page_ttl( $config, $page_id );
	$url = request_url();
	$generation = get_option( GENERATION, '' );
	$cache_forms = $config['cache_forms'];
	$entry = fresh_entry( $key, $generation, $ttl, $url );
	$refresh_early = ! $analytics_hit && ! empty( $entry['early'] ) && $entry['early']['until'] <= time();
	if ( $entry && ! $refresh_early && $signature['hash'] === $entry['headers'] ) {
		if ( $signature['meta_cookie'] || $analytics_hit ) {
			header( 'Cache-Control: private, no-store' );
		}
		mark_response( 'HIT' );
		echo $entry['html']; // Stored public HTML from the WordPress template.
		exit;
	}

	// Only a cookie-free request may generate a shared entry.
	if ( $analytics_hit ) {
		mark_response( 'BYPASS; analytics-miss' );
		return;
	}
	mark_response( 'MISS' );
	ob_start(
		static function ( $html, $phase ) use ( $page_id, $key, $generation, $signature, $ttl, $url, $cache_forms, $meta_cookie ) {
			if ( PHP_OUTPUT_HANDLER_START !== ( $phase & PHP_OUTPUT_HANDLER_START )
				|| PHP_OUTPUT_HANDLER_FINAL !== ( $phase & PHP_OUTPUT_HANDLER_FINAL )
				|| ( $phase & PHP_OUTPUT_HANDLER_CLEAN ) ) {
				mark_response( 'BYPASS; streamed-response' );
				return $html;
			}

			$last_error = error_get_last();
			$fatal = $last_error && in_array( $last_error['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR ), true );
			$header_reason = null;
			if ( $fatal || $signature !== response_signature( $meta_cookie, $header_reason )
				|| ( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE ) || session_status() === PHP_SESSION_ACTIVE ) {
				mark_response( 'BYPASS; ' . ( $header_reason ?: 'response-changed' ) );
				return $html;
			}
			if ( $signature['meta_cookie'] ) {
				header( 'Cache-Control: private, no-store' );
			}
			if ( 'supported' === meta_state() && ( ! meta_response_safe() || ( '' !== $meta_cookie && false !== strpos( $html, $meta_cookie ) ) ) ) {
				mark_response( 'BYPASS; tracking-response' );
				return $html;
			}
			if ( strlen( $html ) > MAX_BYTES || ! preg_match( '~</html>\s*$~i', $html ) ) {
				mark_response( 'BYPASS; incomplete-or-large-html' );
				return $html;
			}
			if ( ! $cache_forms && preg_match( '~<form(?:\s|>)~i', $html ) ) {
				mark_response( 'BYPASS; contains-form' );
				return $html;
			}

			$saved = set_transient(
				$key,
				array(
					'generation' => $generation,
					'headers'    => $signature['hash'],
					'html'       => $html,
					'early'      => early_headers( $page_id, $html, time() + $ttl ),
					'ttl'        => $ttl,
					'url'        => $url,
					'expires'    => time() + $ttl,
				),
				$ttl
			);
			if ( ! $saved ) {
				mark_response( 'BYPASS; storage' );
			}
			return $html;
		}
	);
}

function register_settings() {
	register_setting( SETTINGS, SETTINGS, array( 'sanitize_callback' => __NAMESPACE__ . '\\sanitize_settings' ) );
}

function sanitize_duration( $input, $optional = false ) {
	$amount = $input['amount'] ?? '';
	if ( $optional && '' === $amount ) {
		return null;
	}
	$unit = $input['unit'] ?? '';
	if ( ! is_string( $unit ) || ! isset( UNITS[ $unit ] ) || ! is_scalar( $amount ) ) {
		return false;
	}
	$amount = filter_var( $amount, FILTER_VALIDATE_INT, array(
		'options' => array( 'min_range' => 1, 'max_range' => intdiv( PHP_INT_MAX - time(), UNITS[ $unit ] ) ),
	) );
	return false === $amount ? false : array( 'amount' => $amount, 'unit' => $unit );
}

function sanitize_settings( $input ) {
	$timeout = filter_var( $input['timeout'] ?? 8, FILTER_VALIDATE_INT );
	if ( false === $timeout || $timeout < 3 || $timeout > 10 ) {
		add_settings_error( SETTINGS, 'calico_invalid_timeout', 'Enter a timeout from 3 to 10 seconds.' );
		return settings();
	}
	$global = sanitize_duration( $input['global'] ?? array() );
	if ( false === $global ) {
		add_settings_error( SETTINGS, 'calico_invalid_global', 'Enter a positive whole number and a unit for the global cache duration.' );
		return settings();
	}
	$precache = sanitize_precache( $input['precache'] ?? DEFAULT_PRECACHE );
	if ( false === $precache ) {
		add_settings_error( SETTINGS, 'calico_invalid_precache', 'Enter a positive interval, or choose a valid calendar day and time for pre-caching.' );
		return settings();
	}

	$page_lists = array();
	foreach ( array( 'exclusions', 'tracking_pages', 'early_pages' ) as $list ) {
		$selected = array();
		foreach ( (array) ( $input[ $list ] ?? array() ) as $raw_id ) {
			if ( '' === $raw_id ) {
				continue;
			}
			$page_id = sanitize_content_id( $raw_id );
			if ( false === $page_id ) {
				add_settings_error( SETTINGS, 'calico_invalid_exclusion', 'Select published content from the page dropdowns. Your previous settings were kept.' );
				return settings();
			}
			$selected[ $page_id ] = $page_id;
		}
		$page_lists[ $list ] = array_values( $selected );
	}

	$pages = array();
	foreach ( (array) ( $input['pages'] ?? array() ) as $row ) {
		$raw_id = $row['id'] ?? '';
		$duration = sanitize_duration( $row['duration'] ?? array(), true );
		if ( null === $duration ) {
			continue;
		}
		$page_id = sanitize_content_id( $raw_id );
		if ( false === $page_id || false === $duration || isset( $pages[ $page_id ] ) ) {
			add_settings_error( SETTINGS, 'calico_invalid_override', 'Select each page only once and enter a positive whole number for its duration. Your previous settings were kept.' );
			return settings();
		}
		$pages[ $page_id ] = array( 'id' => $page_id, 'duration' => $duration );
	}

	return array(
		'enabled'    => ! empty( $input['enabled'] ),
		'global'     => $global,
		'pages'      => $pages,
		'exclusions' => $page_lists['exclusions'],
		'tracking_pages' => $page_lists['tracking_pages'],
		'early'      => ! empty( $input['early'] ) && ! empty( $page_lists['early_pages'] ) && install_reader(),
		'early_pages' => $page_lists['early_pages'],
		'analytics_hits' => ! empty( $input['analytics_hits'] ),
		'timeout' => $timeout,
		'cache_forms' => ! empty( $input['cache_forms'] ),
		'precache'   => $precache,
		'warm_on_edit' => ! empty( $input['warm_on_edit'] ),
	);
}

function sanitize_content_id( $value ) {
	if ( ! is_int( $value ) && ! is_string( $value ) ) {
		return false;
	}
	$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
	if ( 0 === $id ) {
		return 'posts' === get_option( 'show_on_front' ) ? $id : false;
	}
	return $id && 'publish' === get_post_status( $id ) && is_cacheable_post_type( get_post_type( $id ) ) ? $id : false;
}

function cache_icon( $color = 'black' ) {
	$fill = esc_attr( $color );
	return '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
		. '<path fill="' . $fill . '" fill-rule="evenodd" d="M2 3l4.3 3.4c1.5-.4 2.9-.4 4.4 0L15 3v9c0 4.4-2.7 7.5-6.5 7.5S2 16.4 2 12V3zm4.1 9.1a1.1 1.1 0 1 0 0 2.2 1.1 1.1 0 0 0 0-2.2zm5 0a1.1 1.1 0 1 0 0 2.2 1.1 1.1 0 0 0 0-2.2zM7 16l1.6 1.5 1.6-1.5H7z"/>'
		. '<path fill="' . $fill . '" d="M20 4l-5 10h3l-1 7 6-10h-3l1-7z"/></svg>';
}

function add_settings_page() {
	add_menu_page(
		'Calico Page Cache',
		'Calico Page Cache',
		'manage_options',
		'calico-page-cache',
		__NAMESPACE__ . '\\render_settings',
		'data:image/svg+xml;base64,' . base64_encode( cache_icon() )
	);
}

function settings_url( $view = 'settings' ) {
	$url = admin_url( 'admin.php?page=calico-page-cache' );
	return 'report' === $view ? add_query_arg( 'tab', 'report', $url ) : $url;
}

function redirect_legacy_settings() {
	global $pagenow;
	if ( 'options-general.php' === $pagenow && 'calico-page-cache' === ( $_GET['page'] ?? '' )
		&& current_user_can( 'manage_options' ) ) {
		wp_safe_redirect( settings_url() );
		exit;
	}
}

add_action( 'admin_post_calico_clear_current', __NAMESPACE__ . '\\clear_current' );
add_action( 'calico_cache_warm_current', __NAMESPACE__ . '\\warm_current' );
add_action( 'deactivate_' . plugin_basename( __FILE__ ), static function () {
	wp_unschedule_hook( 'calico_cache_warm_current' );
} );

function current_target( $id ) {
	$config = settings();
	if ( false === sanitize_content_id( $id ) || ! precache_available( $config ) || page_exclusion_reason( $config, $id )
		|| ( $id && '' !== get_post_field( 'post_password', $id, 'raw' ) ) ) {
		return '';
	}
	$url = $id ? get_permalink( $id ) : home_url( '/' );
	return $url && can_precache_url( $url ) ? $url : '';
}

function warm_current( $id ) {
	$url = current_target( $id );
	if ( $url ) {
		precache_visit( $url, false );
		precache_visit( $url, true );
	}
}

function purge_and_queue( $id ) {
	if ( ! current_target( $id ) || ! purge_one( $id ) ) {
		return false;
	}
	$args = array( $id );
	return wp_next_scheduled( 'calico_cache_warm_current', $args )
		|| wp_schedule_single_event( time(), 'calico_cache_warm_current', $args );
}

function clear_current() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'Administrator access required.', '', array( 'response' => 403 ) );
	}
	$id = sanitize_content_id( $_GET['page_id'] ?? '' );
	if ( false === $id ) {
		wp_die( 'Invalid page.', '', array( 'response' => 400 ) );
	}
	check_admin_referer( 'calico_clear_current_' . $id );
	if ( ! purge_and_queue( $id ) ) {
		wp_die( 'Could not complete the page clear and pre-cache request. Check page eligibility and WordPress Cron.' );
	}
	wp_safe_redirect( current_target( $id ) ?: settings_url() );
	exit;
}

function clear_from_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You do not have permission to clear this cache.', 'calico-page-cache' ), '', array( 'response' => 403 ) );
	}
	check_admin_referer( 'calico_page_cache_clear' );
	clear_cache();
	queue_cache_cleanup();
	$settings = settings_url();
	$from_toolbar = isset( $_GET['calico_toolbar'] );
	$destination = $from_toolbar ? wp_get_referer() : false;
	wp_safe_redirect( $destination ?: add_query_arg( 'calico_cache_cleared', '1', $settings ) );
	exit;
}

function add_toolbar_item( $toolbar ) {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$label = 'Calico Cache';
	$href = false;
	$status = '';
	$light = '';
	if ( ! is_admin() ) {
		$config = settings();
		$page_id = get_queried_object_id();
		$eligible = ! content_bypass_reason( $config, $page_id ) && current_target( $page_id );
		if ( $eligible ) {
			$label = 'Clear Current Page';
			$href = wp_nonce_url( admin_url( 'admin-post.php?action=calico_clear_current&page_id=' . $page_id ), 'calico_clear_current_' . $page_id );
		}
		$cached = $eligible && fresh_entry(
			cache_key( $page_id, current_device() ),
			get_option( GENERATION, '' ),
			page_ttl( $config, $page_id ),
			request_url()
		);
		$status = $cached ? 'Cached for signed-out visitors' : 'Not cached for signed-out visitors';
		$color = $cached ? '#4ade80' : '#ff7373';
		$light = '<span class="calico-cache-light" style="background-color:' . $color . '"></span>';
	}

	$description = $label . ( $status ? ' · ' . $status : '' );
	$title = '<span class="calico-cache-mark" aria-hidden="true">' . cache_icon( 'currentColor' ) . $light . '</span>'
		. '<span class="calico-cache-label">' . esc_html( $label ) . '</span>';
	if ( $status ) {
		$title .= '<span class="screen-reader-text"> · ' . esc_html( $status ) . '</span>';
	}
	$toolbar->add_node( array(
		'id'    => 'calico-page-cache-clear',
		'title' => $title,
		'href'  => $href,
		'meta'  => array( 'title' => $description ),
	) );
	$toolbar->add_node( array(
		'id'     => 'calico-page-cache-clear-all',
		'parent' => 'calico-page-cache-clear',
		'title'  => 'Clear All Pages',
		'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=calico_page_cache_clear&calico_toolbar=1' ), 'calico_page_cache_clear' ),
	) );
}

function toolbar_styles() {
	if ( ! is_admin_bar_showing() || ! current_user_can( 'manage_options' ) ) {
		return;
	}
	wp_add_inline_style(
		'admin-bar',
		'#wpadminbar .calico-cache-mark { display: inline-flex; position: relative; width: 24px; vertical-align: middle; margin-inline-end: 5px; }
		#wpadminbar .calico-cache-light { position: absolute; bottom: 0; inset-inline-end: 0; width: 7px; height: 7px; border-radius: 50%; box-shadow: 0 0 0 1px #1d2327; }
		@media screen and (max-width: 782px) {
			#wpadminbar li#wp-admin-bar-calico-page-cache-clear { display: block; }
			#wpadminbar #wp-admin-bar-calico-page-cache-clear > a { min-width: 34px; text-align: center; }
			#wpadminbar .calico-cache-mark { margin-inline-end: 0; }
			#wpadminbar .calico-cache-label { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
		}'
	);
}

function duration_fields( $name, $duration, $label, $optional = false ) {
	?>
	<input type="number" class="small-text" name="<?php echo esc_attr( $name ); ?>[amount]" min="1" step="1"
		value="<?php echo esc_attr( $duration['amount'] ?? '' ); ?>" aria-label="<?php echo esc_attr( $label . ' amount' ); ?>"
		<?php if ( $optional ) : ?>placeholder="Global"<?php else : ?>required<?php endif; ?>>
	<select name="<?php echo esc_attr( $name ); ?>[unit]" aria-label="<?php echo esc_attr( $label . ' unit' ); ?>">
		<?php foreach ( array_keys( UNITS ) as $unit ) : ?>
			<option value="<?php echo esc_attr( $unit ); ?>" <?php selected( $duration['unit'] ?? 'minutes', $unit ); ?>><?php echo esc_html( ucfirst( $unit ) ); ?></option>
		<?php endforeach; ?>
	</select>
	<?php
}

function settings_styles( $hook ) {
	if ( 'toplevel_page_calico-page-cache' === $hook ) {
		wp_enqueue_style( 'calico-page-cache-settings', plugins_url( 'admin.css', __FILE__ ), array(), filemtime( __DIR__ . '/admin.css' ) );
	}
}

function settings_toggle( $key, $checked, $label, $description = '' ) {
	?>
	<label class="calico-cache-toggle">
		<input type="checkbox" role="switch" name="<?php echo esc_attr( SETTINGS . '[' . $key . ']' ); ?>" value="1"
			<?php checked( $checked ); ?>
			<?php if ( $description ) : ?>aria-describedby="<?php echo esc_attr( $description ); ?>"<?php endif; ?>>
		<span class="calico-cache-toggle-track" aria-hidden="true"></span>
		<span><?php echo esc_html( $label ); ?></span>
	</label>
	<?php
}

function content_choices() {
	$groups = array();
	if ( 'posts' === get_option( 'show_on_front' ) ) {
		$groups['Homepage'] = array( 0 => 'Homepage (Latest Posts)' );
	}
	$types = get_post_types( array( 'public' => true ), 'objects' );
	$types = array_filter( $types, static function ( $type ) {
		return is_cacheable_post_type( $type->name );
	} );
	$posts = get_posts( array(
		'post_type'              => array_keys( $types ),
		'post_status'            => 'publish',
		'posts_per_page'         => -1,
		'orderby'                => 'title',
		'order'                  => 'ASC',
		'update_post_meta_cache' => false,
		'update_post_term_cache' => false,
	) );
	foreach ( $posts as $post ) {
		$title = $post->post_title ?: '(Untitled)';
		$group = $types[ $post->post_type ]->labels->name;
		$groups[ $group ][ $post->ID ] = $title . ' — ' . $post->post_name;
	}
	return $groups;
}

function content_select( $name, $selected, $choices ) {
	?>
	<div class="calico-cache-picker">
	<input type="search" class="calico-cache-filter" placeholder="Filter by title or slug" aria-label="Filter published pages and posts" hidden>
	<select name="<?php echo esc_attr( $name ); ?>" aria-label="Published page or post">
		<option value="">Choose by name</option>
		<?php foreach ( $choices as $label => $options ) : ?>
			<optgroup label="<?php echo esc_attr( $label ); ?>">
				<?php foreach ( $options as $id => $title ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id, $selected ); ?>><?php echo esc_html( $title ); ?></option>
				<?php endforeach; ?>
			</optgroup>
		<?php endforeach; ?>
	</select>
	</div>
	<?php
}

function page_row( $choices, $index, $row = array() ) {
	$name = SETTINGS . '[pages][' . $index . ']';
	?>
	<tr>
		<td><?php content_select( $name . '[id]', $row['id'] ?? '', $choices ); ?></td>
		<td><?php duration_fields( $name . '[duration]', $row['duration'] ?? null, 'Page cache duration', true ); ?></td>
		<td><button type="button" class="button-link-delete" data-remove-page>Remove</button></td>
	</tr>
	<?php
}

function exclusion_row( $choices, $page_id = '', $list = 'exclusions' ) {
	?>
	<tr>
		<td><?php content_select( SETTINGS . '[' . $list . '][]', $page_id, $choices ); ?></td>
		<td><button type="button" class="button-link-delete" data-remove-page>Remove</button></td>
	</tr>
	<?php
}

function render_settings() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$config = settings();
	$view = 'report' === ( $_GET['tab'] ?? '' ) ? 'report' : 'settings';
	?>
	<div class="wrap calico-cache-admin">
		<h1>Calico Page Cache</h1>
		<nav class="nav-tab-wrapper" aria-label="Calico Page Cache">
			<?php foreach ( array( 'settings' => 'Settings', 'report' => 'Pre-cache Report' ) as $tab => $label ) : ?>
				<a href="<?php echo esc_url( settings_url( $tab ) ); ?>" class="nav-tab<?php echo $view === $tab ? ' nav-tab-active' : ''; ?>"
					<?php if ( $view === $tab ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php settings_errors(); ?>
		<?php if ( isset( $_GET['calico_cache_cleared'] ) ) : ?>
			<div class="notice notice-success is-dismissible"><p>Calico page cache cleared.</p></div>
		<?php endif; ?>
		<?php if ( is_multisite() ) : ?>
			<div class="notice notice-warning"><p>This version supports single-site WordPress installations.</p></div>
		<?php elseif ( has_other_page_cache() ) : ?>
			<div class="notice notice-warning"><p>A WordPress page-cache drop-in is active. Calico is bypassing requests.</p></div>
		<?php endif; ?>
		<?php precache_admin_notice(); ?>
		<?php render_metrics(); ?>
		<?php if ( 'report' === $view ) : ?>
			<?php render_precache_report( $config ); ?>
		</div>
			<?php return; ?>
		<?php endif; ?>
		<?php $choices = content_choices(); ?>
		<?php render_tools( $choices ); ?>
		<div class="calico-cache-actions"><?php render_precache_controls( $config ); ?></div>
		<?php render_cache_stats(); ?>
		<form action="options.php" method="post">
			<?php settings_fields( SETTINGS ); ?>
			<section class="card calico-cache-card">
			<h2>Cache behavior</h2>
			<p>Save public page HTML for eligible signed-out visits. Set the default lifetime here.</p>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row">Site-wide caching</th>
					<td><?php settings_toggle( 'enabled', $config['enabled'], 'Enable caching across the site' ); ?></td>
				</tr>
				<tr>
					<th scope="row">Global cache duration</th>
					<td><?php duration_fields( SETTINGS . '[global]', $config['global'], 'Global cache duration' ); ?></td>
				</tr>
				<tr>
					<th scope="row">Pages with forms</th>
					<td>
						<?php settings_toggle( 'cache_forms', $config['cache_forms'], 'Cache pages that contain forms', 'calico-forms-help' ); ?>
						<p class="description" id="calico-forms-help">Turn this off if forms need to be generated on every visit. For a single form that needs fresh tokens, exclude its page below.</p>
					</td>
				</tr>
			</table>
			</section>
			<section class="card calico-cache-card" data-calico-page-list>
				<h2>Excluded pages</h2>
				<p id="calico-cache-exclusion-help">Pick pages whose content changes by visitor or on a schedule, such as a page with a timed promotion. Signed-in visits, checkout and account pages are automatically skipped.</p>
				<table class="widefat striped" aria-describedby="calico-cache-exclusion-help">
					<thead><tr><th scope="col">Page or post</th><th scope="col">Actions</th></tr></thead>
					<tbody>
						<?php foreach ( $config['exclusions'] ?: array( '' ) as $page_id ) : ?>
							<?php exclusion_row( $choices, $page_id ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				<template><?php exclusion_row( $choices ); ?></template>
				<p><button type="button" class="button" data-add-page>Add exclusion</button></p>
			</section>
			<section class="card calico-cache-card" data-calico-page-list>
				<h2>Tracking protection</h2>
				<p>Calico keeps tracking code in cached HTML. Your tracking tools control which pages and events they track.</p>
				<p id="calico-cache-tracking-help">Choose thank-you pages, order confirmations, or other pages where WordPress must run on every visit to send a conversion or generate a unique event ID. Calico renders these pages fresh and skips them during pre-caching and warming after edits.</p>
				<table class="widefat striped" aria-describedby="calico-cache-tracking-help">
					<thead><tr><th scope="col">Pages kept out of the cache for tracking</th><th scope="col">Actions</th></tr></thead>
					<tbody>
						<?php foreach ( $config['tracking_pages'] ?: array( '' ) as $page_id ) : ?>
							<?php exclusion_row( $choices, $page_id, 'tracking_pages' ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				<template><?php exclusion_row( $choices, '', 'tracking_pages' ); ?></template>
				<p><button type="button" class="button" data-add-page>Add tracking-sensitive page</button></p>
				<p>Calico skips URL parameters, including ad-click IDs. Responses that set cookies are skipped except for supported Meta browser cookies.</p>
				<?php render_suggestions( $choices, $config ); ?>
				<p><?php settings_toggle( 'analytics_hits', ! empty( $config['analytics_hits'] ), 'Reuse public pages for analytics-only visits', 'calico-analytics-help' ); ?></p>
				<p id="calico-analytics-help">On for new installs. Only _ga, _ga_*, _gid, _fbp, _fbc and _gcl_au may reuse an existing public copy. Turn this off if content or consent depends on those identifiers.</p>
				<?php render_meta_status(); ?>
			</section>
			<?php render_early_settings( $choices, $config ); ?>
			<section class="card calico-cache-card" data-calico-page-list>
				<h2>Per-page duration overrides</h2>
				<p id="calico-cache-pages-help">Choose a page and enter a duration to override the global setting. Exclusions and tracking protection take priority.</p>
				<table class="widefat striped" aria-describedby="calico-cache-pages-help">
					<thead><tr><th scope="col">Page or post</th><th scope="col">Cache duration</th><th scope="col">Actions</th></tr></thead>
					<tbody>
						<?php foreach ( array_values( $config['pages'] ?: array( array() ) ) as $index => $row ) : ?>
							<?php page_row( $choices, $index, $row ); ?>
						<?php endforeach; ?>
					</tbody>
				</table>
				<template><?php page_row( $choices, '__row__' ); ?></template>
				<p><button type="button" class="button" data-add-page>Add duration override</button></p>
			</section>
			<section class="card calico-cache-card"><?php render_precache_settings( $config ); ?></section>
			<?php submit_button(); ?>
		</form>
		<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
			<input type="hidden" name="action" value="calico_page_cache_clear">
			<?php wp_nonce_field( 'calico_page_cache_clear' ); ?>
			<?php submit_button( 'Clear Calico Cache', 'secondary', 'submit', false ); ?>
		</form>
		<details class="calico-cache-help"><summary>How to check the cache</summary>
		<p>Open a public permalink in a private window and reload it. In your browser’s Network tab, the document’s <code>X-Calico-Page-Cache</code> header should go from <code>MISS</code> to <code>HIT</code> before the duration expires. <code>BYPASS</code> includes a reason.</p>
		<p>While signed in, the toolbar shows a green light when a public copy of the URL is cached for this device and a red light when it isn’t. Reload to refresh the light. <strong>Clear Current Page</strong> clears and queues both device copies. Choose <strong>Clear All Pages</strong> from the dropdown to invalidate the entire cache.</p>
		</details>
	</div>
	<script>
		(() => {
			const frequency = document.getElementById('calico-precache-frequency');
			function updatePrecacheFields() {
				const mode = frequency.value;
				const isCalendar = mode === 'weekly' || mode === 'monthly';
				document.getElementById('calico-precache-interval').hidden = mode === 'off' || isCalendar;
				document.getElementById('calico-precache-weekly').hidden = mode !== 'weekly';
				document.getElementById('calico-precache-monthly').hidden = mode !== 'monthly';
				document.getElementById('calico-precache-time').hidden = !isCalendar;
			}
			frequency.addEventListener('change', updatePrecacheFields);
			updatePrecacheFields();

			function initPicker(picker) {
				const filter = picker.querySelector('input');
				const select = picker.querySelector('select');
				const groups = Array.from(select.querySelectorAll('optgroup'), group => group.cloneNode(true));
				filter.hidden = false;
				filter.addEventListener('input', () => {
					const query = filter.value.trim().toLocaleLowerCase();
					const selected = select.value;
					select.querySelectorAll('optgroup').forEach(group => group.remove());
					for (const original of groups) {
						const group = original.cloneNode(false);
						for (const option of original.children) {
							if (option.value === selected || option.textContent.toLocaleLowerCase().includes(query)) {
								group.append(option.cloneNode(true));
							}
						}
						if (group.children.length) {
							select.append(group);
						}
					}
					select.value = selected;
				});
			}
			document.querySelectorAll('.calico-cache-picker').forEach(initPicker);

			for (const list of document.querySelectorAll('[data-calico-page-list]')) {
				const rows = list.querySelector('tbody');
				const addButton = list.querySelector('[data-add-page]');
				const template = list.querySelector('template');
				let nextIndex = rows.rows.length;

				addButton.addEventListener('click', () => {
					const fragment = template.content.cloneNode(true);
					for (const field of fragment.querySelectorAll('[name]')) {
						field.name = field.name.replace('__row__', nextIndex);
					}
					nextIndex += 1;
					const picker = fragment.querySelector('.calico-cache-picker');
					initPicker(picker);
					rows.append(fragment);
					picker.querySelector('input').focus();
				});

				rows.addEventListener('click', (event) => {
					if (event.target.matches('[data-remove-page]')) {
						event.target.closest('tr').remove();
						addButton.focus();
						addButton.focus();
					}
				});
			}
		})();
	</script>
	<?php
}
