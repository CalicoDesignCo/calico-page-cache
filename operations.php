<?php
namespace Calico\PageCache;
defined( 'ABSPATH' ) || exit;

add_filter( 'site_status_page_cache_supported_cache_headers', __NAMESPACE__ . '\\health_headers' );
add_action( 'wp_ajax_calico_cache_page', __NAMESPACE__ . '\\page_tool' );
add_action( 'wp_ajax_calico_cache_progress', __NAMESPACE__ . '\\progress_response' );
add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\load_tools' );
add_action( 'update_option_active_plugins', __NAMESPACE__ . '\\clear_cache', 10, 0 );
add_action( 'upgrader_process_complete', __NAMESPACE__ . '\\clear_cache', 10, 0 );

function health_headers( $headers ) {
	$headers['x-calico-page-cache'] = static function ( $value ) {
		return in_array( strtoupper( trim( (string) $value ) ), array( 'HIT', 'MISS' ), true );
	};
	return $headers;
}

function load_tools( $hook ) {
	if ( 'toplevel_page_calico-page-cache' === $hook && current_user_can( 'manage_options' ) ) {
		wp_enqueue_script( 'calico-cache-tools', plugins_url( 'tools.js', __FILE__ ), array(), '0.9.1', true );
	}
}

function remove_reader() {
	if ( own_reader() ) {
		wp_delete_file( early_file() );
	}
}

function install_reader() {
	if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'install_plugins' )
		|| ! wp_is_file_mod_allowed( 'calico_cache_reader' ) || is_multisite()
		|| plugin_basename( __DIR__ . '/calico-page-cache.php' ) !== EARLY_ENGINE
		|| ! defined( 'WP_CACHE' ) || ! WP_CACHE ) {
		add_settings_error( SETTINGS, 'calico_early_config', 'Early delivery requires WP_CACHE enabled, plugin installation permission and the standard plugin folder on a single site. No configuration file was changed.' );
		return false;
	}
	if ( own_reader() ) {
		return true;
	}
	// Exclusive creation. Never replace another page-cache owner.
	$file = early_file();
	if ( ! file_exists( $file ) && ! is_link( $file ) && wp_is_writable( WP_CONTENT_DIR ) ) {
		$bytes = file_get_contents( __DIR__ . '/reader.php' );
		$handle = $bytes ? @fopen( $file, 'xb' ) : false;
		if ( $handle ) {
			$written = fwrite( $handle, $bytes );
			fclose( $handle );
			clearstatcache( true, $file );
			if ( strlen( $bytes ) === $written && own_reader() ) {
				return true;
			}
			if ( ! is_link( $file ) && file_get_contents( $file ) === substr( $bytes, 0, (int) $written ) ) {
				wp_delete_file( $file );
			}
		}
	}
	add_settings_error( SETTINGS, 'calico_reader_conflict', 'Early delivery could not be installed. Check for an existing advanced-cache.php or a read-only content directory.' );
	return false;
}

function render_meta_status() {
	$status = meta_state();
	if ( 'supported' === $status ) {
		echo '<p><strong>Meta Pixel compatibility is automatic.</strong> Version 5.2.2 can set a fresh _fbp browser cookie. Early delivery is suspended while the official Meta plugin is active.</p>';
	} elseif ( 'unsupported' === $status ) {
		echo '<div class="notice notice-warning inline"><p>Meta Pixel is active but its version or tracking methods are unsupported. The cookie exception and early delivery are disabled. Only version 5.2.2 is supported.</p></div>';
	}
}

function conversion_candidate( $value ) {
	return (bool) preg_match( '/\b(thank[\s_-]*you|thanks|confirmation|success|order[\s_-]*received|booking[\s_-]*confirmed|payment[\s_-]*complete)\b/i', str_replace( '_', ' ', $value ) );
}

function render_suggestions( $choices, $config ) {
	$suggestions = array();
	foreach ( $choices as $options ) {
		foreach ( $options as $id => $title ) {
			if ( conversion_candidate( $title ) && ! page_exclusion_reason( $config, $id ) ) {
				$suggestions[ $id ] = $title;
			}
		}
	}
	if ( ! $suggestions ) {
		return;
	}
	echo '<details><summary>Review possible conversion pages (' . count( $suggestions ) . ')</summary><p>Select pages that need fresh tracking events, then save changes.</p>';
	foreach ( $suggestions as $id => $title ) {
		echo '<p><label><input type="checkbox" name="' . esc_attr( SETTINGS ) . '[tracking_pages][]" value="' . (int) $id . '"> Protect ' . esc_html( $title ) . '</label></p>';
	}
	echo '</details>';
}

function render_early_settings( $choices, $config ) {
	$pages = array();
	foreach ( $choices as $group ) {
		foreach ( $group as $id => $label ) {
			if ( $id && 'page' === get_post_type( $id ) && ! conversion_candidate( $label ) ) {
				$pages[ $id ] = $label;
			}
		}
	}
	?>
	<section class="card calico-cache-card" data-calico-page-list>
		<h2>Early delivery <small>Experimental</small></h2>
		<p><?php settings_toggle( 'early', ! empty( $config['early'] ), 'Install the Calico advanced-cache.php reader for selected pages', 'calico-early-help' ); ?></p>
		<p id="calico-early-help">Test on staging first. Only select static public pages without redirects, custom access rules, forms, personalization or PHP tracking. Early hits skip regular plugins and theme code. Exclusions and tracking protection take priority. Revalidated at least every five minutes.</p>
		<p><?php echo esc_html( ! defined( 'WP_CACHE' ) || ! WP_CACHE ? 'WP_CACHE is off. Ask your host to enable it before opting in.' : ( own_reader() ? 'Calico reader installed.' : 'No Calico reader installed.' ) ); ?> Calico never edits wp-config.php or replaces another reader. Uncheck and save to remove the Calico reader.</p>
		<table class="widefat"><tbody>
			<?php foreach ( $config['early_pages'] as $id ) { exclusion_row( array( 'Pages' => $pages ), $id, 'early_pages' ); } ?>
		</tbody></table>
		<template><?php exclusion_row( array( 'Pages' => $pages ), '', 'early_pages' ); ?></template>
		<button class="button" type="button" data-add-page>Add early delivery page</button>
	</section>
	<?php
}

function render_metrics() {
	global $wpdb;
	$counts = array();
	foreach ( array( 'hit', 'early', 'miss', 'bypass' ) as $key ) {
		$counts[ $key ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", 'calico_page_cache_stat_' . $key ) );
	}
	$hits = $counts['hit'] + $counts['early'];
	$total = $hits + $counts['miss'];
	$rate = $total ? number_format_i18n( 100 * $hits / $total, 1 ) . '%' : '—';
	echo '<section class="card calico-cache-card"><h2>Public cache traffic</h2><dl class="calico-metrics">';
	foreach ( array( 'Hit rate' => $rate, 'Hits' => $hits, 'Early hits included' => $counts['early'], 'Misses' => $counts['miss'], 'Bypasses' => $counts['bypass'] ) as $label => $value ) {
		echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( is_int( $value ) ? number_format_i18n( $value ) : $value ) . '</dd></div>';
	}
	echo '</dl><p class="description">Cumulative GET requests observed by Calico since counters began. Hit rate is hits divided by hits plus misses. Bypasses and Calico pre-cache checks do not count toward the rate.</p></section>';
}

function render_tools( $choices ) {
	?>
	<section class="card calico-cache-card" id="calico-page-tools" data-nonce="<?php echo esc_attr( wp_create_nonce( 'calico_cache_page' ) ); ?>">
		<h2>Check or clear one page</h2>
		<p>Check makes two signed-out requests and can warm an empty cache. Clear removes just the selected page’s desktop and mobile copies.</p>
		<?php content_select( 'calico_page_id', '', $choices ); ?>
		<p><button class="button" type="button" data-operation="check">Check page</button>
		<button class="button" type="button" data-operation="clear">Clear this page</button></p>
		<div role="status" aria-live="polite"></div>
	</section>
	<?php
}

function purge_one( $id ) {
	foreach ( array( 'desktop', 'mobile' ) as $device ) {
		delete_transient( cache_key( $id, $device ) );
		if ( false !== get_transient( cache_key( $id, $device ) ) ) {
			return false;
		}
	}
	return true;
}

function progress_summary() {
	$job = get_option( PRECACHE_JOB );
	if ( ! $job ) {
		$queued = wp_next_scheduled( PRECACHE_BATCH ) || get_option( LEASE ) > time();
		return array( 'label' => $queued ? 'Queued for WordPress Cron.' : 'Run ended. Refresh for the latest results.', 'percent' => $queued ? 0 : 100, 'done' => ! $queued );
	}
	$n = (int) ( ( $job['warmed'] + $job['hits'] + $job['errors'] + $job['skips'] ) / 2 );
	$total = max( $n, $job['total'] ?? 0 );
	$remaining = $total - $n;
	$retry = count( $job['retry'] ?? array() );
	$label = isset( $job['total'] ) ? "$n of $total pages checked · $remaining remaining" : "$n pages checked";
	if ( $retry ) {
		$label .= " · $retry pages awaiting retry";
	}
	if ( ! empty( $job['paused'] ) ) {
		$label .= ' · Paused after repeated stalls. Check Cron and use Pre-cache Now to resume.';
	} elseif ( time() - ( $job['heartbeat'] ?? time() ) >= 120 ) {
		$label .= ' · Waiting for WordPress Cron recovery';
	} elseif ( $n && isset( $job['started'] ) ) {
		$seconds = ( time() - $job['started'] ) * $remaining / $n + $retry * 30;
		$label .= ' · About ' . max( 1, (int) ceil( $seconds / 60 ) ) . ' min left at current pace';
	}
	return array( 'label' => $label, 'percent' => isset( $job['total'] ) ? min( 99, (int) ( 100 * $n / max( 1, $total ) ) ) : 0, 'done' => ! empty( $job['paused'] ) );
}

function progress_response() {
	check_ajax_referer( 'calico_cache_progress' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Administrator access required.', 403 );
	}
	wp_send_json_success( progress_summary() );
}

function page_tool() {
	check_ajax_referer( 'calico_cache_page' );
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_send_json_error( 'Administrator access required.', 403 );
	}
	$id = sanitize_content_id( $_POST['id'] ?? '' );
	if ( false === $id ) {
		wp_send_json_error( 'Choose a published page.', 400 );
	}
	if ( 'clear' === ( $_POST['operation'] ?? '' ) ) {
		if ( ! purge_one( $id ) ) {
			wp_send_json_error( 'Could not clear both copies.', 500 );
		}
		wp_send_json_success( 'Both copies cleared for page #' . $id . '.' );
	}
	$url = $id ? get_permalink( $id ) : home_url( '/' );
	if ( ! $url || ! can_precache_url( $url ) ) {
		wp_send_json_error( 'This permalink is outside the site or includes parameters. Calico skips it.' );
	}
	$config = settings();
	$reason = page_exclusion_reason( $config, $id );
	if ( ! precache_available( $config ) || $reason || ( $id && get_post_field( 'post_password', $id, 'raw' ) ) ) {
		wp_send_json_success( PRECACHE_REASONS[ $reason ] ?? 'Check site-wide caching, drop-in conflicts and password protection.' );
	}
	$lines = array( $url );
	foreach ( array( 'Desktop' => false, 'Mobile' => true ) as $label => $mobile ) {
		$r = precache_visit( $url, $mobile );
		$detail = isset( $r['http'] ) ? 'HTTP ' . $r['http'] : ( PRECACHE_REASONS[ $r['reason'] ?? '' ] ?? '' );
		if ( ! $detail ) {
			$detail = 'hits' === $r['result'] ? ( ! empty( $r['early'] ) ? 'HIT · early' : 'HIT · standard' ) : 'MISS · generated a fresh copy';
		}
		$lines[] = $label . ' — ' . $detail;
	}
	wp_send_json_success( implode( "\n", $lines ) );
}
