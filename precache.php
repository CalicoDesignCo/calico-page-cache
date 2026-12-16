<?php

namespace Calico\PageCache;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const PRECACHE_EVENT = 'calico_page_cache_precache';
const PRECACHE_BATCH = 'calico_page_cache_precache_batch';
const PRECACHE_EDIT = 'calico_page_cache_precache_edit';
const PRECACHE_JOB = 'calico_page_cache_precache_job';
const PRECACHE_REPORT = 'calico_page_cache_precache_report';
const PRECACHE_BATCH_SIZE = 3;
const WATCH = 'calico_page_cache_watch';
const LEASE = 'calico_page_cache_batch_lock';
const EDIT_WARM_DELAY = 20;
const DEFAULT_PRECACHE = array(
	'mode'      => 'off',
	'amount'    => 15,
	'weekday'   => 0,
	'month_day' => 1,
	'time'      => '03:00',
);
const WEEKDAYS = array( 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' );
const PRECACHE_REASONS = array(
	'analytics-miss' => 'Analytics cookies can only reuse an existing public copy.',
	'query-url' => 'The permalink contains a query string. Parameters are hidden.',
	'changed-url' => 'The permalink or eligibility changed before retry.',
	'authorization'                 => 'The request included authorization.',
	'cache-opt-out-or-session'       => 'WordPress opted out of page caching or started a PHP session.',
	'conditional-or-range'          => 'The request asked for a partial or conditional response.',
	'contains-form'                 => 'This page contains a form, and form-page caching is off.',
	'cookies'                       => 'The request included a visitor cookie.',
	'disabled'                      => 'Site-wide caching is off.',
	'excluded'                      => 'Listed under Excluded pages.',
	'incomplete-or-large-html'      => 'The HTML was incomplete or exceeded the 1 MiB cache limit.',
	'method'                        => 'Only full GET requests can be cached.',
	'missing-cache-header'          => 'The page responded, but Calico’s cache header was missing.',
	'noncanonical-url'              => 'The requested URL did not match the canonical permalink.',
	'other-bypass'                  => 'Calico skipped the response for an unrecognized reason.',
	'protected-page'               => 'The page is unpublished or password-protected.',
	'query-string'                 => 'The URL included query parameters.',
	'request-connect'               => 'WordPress could not resolve or connect to the site.',
	'request-failed'                => 'WordPress could not complete the request.',
	'request-timeout'               => 'WordPress timed out waiting for the site.',
	'request-tls'                   => 'WordPress could not establish a secure HTTPS connection.',
	'response-changed'              => 'The response changed during rendering or opted out of caching.',
	'response-cookies'              => 'The response set a cookie that Calico could not safely cache.',
	'response-headers'              => 'The response headers did not allow Calico to reuse the HTML.',
	'signed-in'                     => 'The request was signed in.',
	'storage'                       => 'Calico could not save the HTML.',
	'streamed-response'             => 'The response was sent in chunks instead of as complete HTML.',
	'tracking-protected'            => 'Listed under Tracking protection.',
	'tracking-response'             => 'The response needed fresh tracking data or had a pending tracking event.',
	'unknown-cache-status'          => 'The cache header contained an unrecognized status.',
	'unsupported-cache-environment' => 'Another WordPress page cache is active, or the site uses multisite.',
	'unsupported-view'              => 'Calico does not cache this type of page or view.',
	'unusable-permalink'            => 'The permalink is missing, has query parameters, or is outside this site.',
	'woocommerce'                   => 'WooCommerce cart, checkout, and account views render fresh.',
);

add_action( PRECACHE_EVENT, __NAMESPACE__ . '\\run_scheduled_precache' );
add_action( PRECACHE_BATCH, __NAMESPACE__ . '\\run_precache_batch' );
add_action( WATCH, __NAMESPACE__ . '\\recover_batch' );
add_action( 'admin_init', __NAMESPACE__ . '\\recover_batch' );
add_action( PRECACHE_EDIT, __NAMESPACE__ . '\\warm_edited_page' );
add_action( 'wp_after_insert_post', __NAMESPACE__ . '\\queue_edited_page', 20 );
add_action( 'elementor/editor/after_save', __NAMESPACE__ . '\\queue_edited_page', 20 );
add_action( 'admin_post_calico_page_cache_precache', __NAMESPACE__ . '\\queue_precache_from_admin' );

function sanitize_precache( $input ) {
	$mode = $input['mode'] ?? 'off';
	if ( ! is_string( $mode ) || ! in_array( $mode, array( 'off', 'minutes', 'hours', 'days', 'weekly', 'monthly' ), true ) ) {
		return false;
	}

	$config = DEFAULT_PRECACHE;
	$config['mode'] = $mode;
	if ( isset( UNITS[ $mode ] ) ) {
		$duration = sanitize_duration( array( 'amount' => $input['amount'] ?? '', 'unit' => $mode ) );
		if ( false === $duration ) {
			return false;
		}
		$config['amount'] = $duration['amount'];
	}
	if ( 'weekly' === $mode || 'monthly' === $mode ) {
		$time = $input['time'] ?? '';
		if ( ! is_string( $time ) || ! preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $time ) ) {
			return false;
		}
		$config['time'] = $time;
		$field = 'weekly' === $mode ? 'weekday' : 'month_day';
		$range = 'weekly' === $mode ? array( 'min_range' => 0, 'max_range' => 6 ) : array( 'min_range' => 1, 'max_range' => 30 );
		$day = filter_var( $input[ $field ] ?? null, FILTER_VALIDATE_INT, array( 'options' => $range ) );
		if ( false === $day ) {
			return false;
		}
		$config[ $field ] = $day;
	}
	return $config;
}

function next_precache_at( $schedule, $now, $timezone ) {
	$mode = $schedule['mode'];
	if ( isset( UNITS[ $mode ] ) ) {
		return $now + $schedule['amount'] * UNITS[ $mode ];
	}
	if ( 'off' === $mode ) {
		return 0;
	}

	$date = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $timezone );
	list( $hour, $minute ) = array_map( 'intval', explode( ':', $schedule['time'] ) );
	if ( 'weekly' === $mode ) {
		$days_ahead = ( $schedule['weekday'] - (int) $date->format( 'w' ) + 7 ) % 7;
		$next = $date->modify( '+' . $days_ahead . ' days' )->setTime( $hour, $minute );
		return ( $next->getTimestamp() > $now ? $next : $next->modify( '+7 days' )->setTime( $hour, $minute ) )->getTimestamp();
	}

	$day = $schedule['month_day'];
	$month = $date->modify( 'first day of this month' )->setTime( $hour, $minute );
	do {
		if ( $day <= (int) $month->format( 't' ) ) {
			$next = $month->setDate( (int) $month->format( 'Y' ), (int) $month->format( 'n' ), $day )->setTime( $hour, $minute );
			if ( $next->getTimestamp() > $now ) {
				return $next->getTimestamp();
			}
		}
		$month = $month->modify( 'first day of next month' );
	} while ( true );
}

function precache_available( $config ) {
	return $config['enabled'] && ! is_multisite() && ! has_other_page_cache();
}

function sync_precache_schedule( $reset = false ) {
	$config = settings();
	if ( ! precache_available( $config ) ) {
		stop_precache();
		return;
	}
	if ( $reset || 'off' === $config['precache']['mode'] ) {
		wp_clear_scheduled_hook( PRECACHE_EVENT );
	}
	if ( ! wp_next_scheduled( PRECACHE_EVENT ) ) {
		$next = next_precache_at( $config['precache'], time(), wp_timezone() );
		if ( $next ) {
			wp_schedule_single_event( $next, PRECACHE_EVENT );
		}
	}
}

function refresh_calendar_schedule() {
	if ( in_array( settings()['precache']['mode'], array( 'weekly', 'monthly' ), true ) ) {
		sync_precache_schedule( true );
	}
}

function stop_precache() {
	wp_clear_scheduled_hook( WATCH );
	delete_option( LEASE );
	wp_clear_scheduled_hook( PRECACHE_EVENT );
	wp_clear_scheduled_hook( PRECACHE_BATCH );
	wp_unschedule_hook( PRECACHE_EDIT );
	delete_option( PRECACHE_JOB );
}

function edited_page_url( $page_id ) {
	$config = settings();
	if ( ! $config['warm_on_edit'] || ! precache_available( $config )
		|| ! $page_id || page_exclusion_reason( $config, $page_id ) ) {
		return '';
	}

	$post = get_post( $page_id );
	if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password
		|| ! is_cacheable_post_type( $post->post_type ) ) {
		return '';
	}

	$url = get_permalink( $post );
	return can_precache_url( $url ) ? $url : '';
}

function queue_edited_page( $page_id ) {
	if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
		return;
	}
	$page_id = (int) $page_id;
	$args = array( $page_id );
	if ( edited_page_url( $page_id ) && ! wp_next_scheduled( PRECACHE_EDIT, $args ) ) {
		wp_schedule_single_event( time() + EDIT_WARM_DELAY, PRECACHE_EDIT, $args );
	}
}

function warm_edited_page( $page_id ) {
	$url = edited_page_url( (int) $page_id );
	if ( $url ) {
		precache_visit( $url, false );
		precache_visit( $url, true );
	}
}

function enqueue_precache( $delay = 0 ) {
	if ( ! precache_available( settings() ) ) {
		return false;
	}
	if ( ! wp_next_scheduled( WATCH ) ) {
		wp_schedule_single_event( time() + 150, WATCH );
	}
	if ( wp_next_scheduled( PRECACHE_BATCH ) ) {
		return true;
	}
	return wp_schedule_single_event( time() + $delay, PRECACHE_BATCH );
}

function run_scheduled_precache() {
	sync_precache_schedule();
	if ( 'off' !== settings()['precache']['mode'] ) {
		enqueue_precache();
	}
}

function queue_precache_from_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( 'You do not have permission to pre-cache this site.', '', array( 'response' => 403 ) );
	}
	check_admin_referer( PRECACHE_EVENT );
	$job = get_option( PRECACHE_JOB );
	if ( ! empty( $job['paused'] ) ) {
		unset( $job['paused'], $job['recoveries'] );
		update_option( PRECACHE_JOB, $job, false );
	}
	$status = get_option( LEASE ) > time() || enqueue_precache() ? 'queued' : 'unavailable';
	wp_safe_redirect( add_query_arg( 'calico_precache', $status, settings_url( 'report' ) ) );
	exit;
}

function precache_post_ids( $cursor, $count = false ) {
	global $wpdb;

	$types = array_filter( get_post_types( array( 'public' => true ) ), __NAMESPACE__ . '\\is_cacheable_post_type' );
	if ( ! $types ) {
		return $count ? 0 : array();
	}
	$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
	if ( $count ) {
		return (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->posts} WHERE ID <> %d AND post_type IN ($placeholders) AND post_status='publish' AND post_password=''",
			array_merge( array( $cursor ), array_values( $types ) )
		) );
	}
	$sql = "SELECT ID FROM {$wpdb->posts}
		WHERE ID > %d AND post_type IN ($placeholders) AND post_status = 'publish' AND post_password = ''
		ORDER BY ID ASC LIMIT %d";
	return array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
		$sql,
		array_merge( array( $cursor ), array_values( $types ), array( PRECACHE_BATCH_SIZE + 1 ) )
	) ) );
}

function can_precache_url( $url ) {
	$parts = wp_parse_url( $url );
	$home = wp_parse_url( home_url( '/' ) );
	if ( ! isset( $parts['scheme'], $parts['host'], $home['host'] ) || ! in_array( $parts['scheme'], array( 'http', 'https' ), true )
		|| isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['query'] ) || isset( $parts['fragment'] ) ) {
		return false;
	}
	return $parts['scheme'] === $home['scheme'] && 0 === strcasecmp( $parts['host'], $home['host'] )
		&& ( $parts['port'] ?? null ) === ( $home['port'] ?? null )
		&& 0 === strpos( $parts['path'] ?? '/', $home['path'] ?? '/' );
}

function precache_visit( $url, $mobile ) {
	$response = wp_safe_remote_get( $url, array(
		'timeout'             => max( 3, min( 10, (int) ( settings()['timeout'] ?? 8 ) ) ),
		'redirection'         => 0,
		'limit_response_size' => MAX_BYTES + 4096,
		'user-agent'          => $mobile ? 'Calico Page Cache Pre-cache Mobile' : 'Calico Page Cache Pre-cache',
		'headers'             => array( 'Sec-CH-UA-Mobile' => $mobile ? '?1' : '?0' ),
	) );
	if ( is_wp_error( $response ) ) {
		$message = $response->get_error_message();
		$reason = 'request-failed';
		if ( preg_match( '/\btimed? ?out\b|\bcURL error 28\b/i', $message ) ) {
			$reason = 'request-timeout';
		} elseif ( preg_match( '/\bcURL error (?:5|6|7)\b/i', $message ) ) {
			$reason = 'request-connect';
		} elseif ( preg_match( '/\bcURL error (?:35|51|60|77)\b/i', $message ) ) {
			$reason = 'request-tls';
		}
		return array( 'result' => 'errors', 'reason' => $reason );
	}
	$code = (int) wp_remote_retrieve_response_code( $response );
	if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
		return array( 'result' => 'skips', 'reason' => 'redirect', 'http' => $code );
	}
	if ( 200 !== $code ) {
		return array( 'result' => 'errors', 'reason' => 'http-status', 'http' => $code );
	}

	$status = wp_remote_retrieve_header( $response, 'x-calico-page-cache' );
	if ( 'MISS' === $status || 'HIT' === $status ) {
		return array( 'result' => 'MISS' === $status ? 'warmed' : 'hits', 'early' => 'early' === wp_remote_retrieve_header( $response, 'x-calico-delivery' ) );
	}
	if ( is_string( $status ) && 0 === strpos( $status, 'BYPASS;' ) ) {
		$reason = trim( substr( $status, strlen( 'BYPASS;' ) ) );
		return array(
			'result' => 'storage' === $reason ? 'errors' : 'skips',
			'reason' => isset( PRECACHE_REASONS[ $reason ] ) ? $reason : 'other-bypass',
		);
	}
	return array( 'result' => 'errors', 'reason' => empty( $status ) ? 'missing-cache-header' : 'unknown-cache-status' );
}

function precache_url( $url, $page_id, $config, &$job ) {
	$reason = page_exclusion_reason( $config, $page_id );
	if ( ! $reason && ! can_precache_url( $url ) ) {
		$reason = false !== strpos( (string) $url, '?' ) ? 'query-url' : 'unusable-permalink';
	}
	$issues = array();
	foreach ( array( 'desktop' => false, 'mobile' => true ) as $device => $mobile ) {
		$result = $reason ? array( 'result' => 'skips', 'reason' => $reason ) : precache_visit( $url, $mobile );
		++$job[ $result['result'] ];
		if ( isset( $result['reason'] ) ) {
			$issues[ $device ] = $result;
		}
	}
	if ( $issues ) {
		foreach ( $issues as $issue ) {
			if ( 'request-timeout' === $issue['reason'] ) {
				$job['retry'][] = count( $job['issues'] );
				break;
			}
		}
		// Keep the public permalink without credentials, query parameters or fragments.
		$parts = wp_parse_url( $url );
		$public_url = '';
		if ( isset( $parts['host'], $parts['scheme'] ) && in_array( $parts['scheme'], array( 'http', 'https' ), true ) ) {
			$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
			$public_url = $parts['scheme'] . '://' . $parts['host'] . $port . ( $parts['path'] ?? '/' );
		}
		$job['issues'][] = array( 'id' => $page_id, 'url' => $public_url, 'devices' => $issues );
	}
}

// One URL per retry job, only the devices that timed out. Never follow redirects.
function retry_precache_row( &$job, $config, $home_id ) {
	$index = array_shift( $job['retry'] );
	$row = &$job['issues'][ $index ];
	$id = (int) $row['id'];
	$url = $id === $home_id ? home_url( '/' ) : ( $id ? get_permalink( $id ) : '' );
	$reason = page_exclusion_reason( $config, $id );
	if ( ! $reason && ( ! $url || $url !== $row['url'] || ! can_precache_url( $url )
		|| ( $id && ( 'publish' !== get_post_status( $id ) || '' !== get_post_field( 'post_password', $id, 'raw' ) ) ) ) ) {
		$reason = 'changed-url';
	}
	foreach ( $row['devices'] as $device => $issue ) {
		if ( 'request-timeout' !== $issue['reason'] ) {
			continue;
		}
		$result = $reason ? array( 'result' => 'skips', 'reason' => $reason ) : precache_visit( $url, 'mobile' === $device );
		--$job['errors'];
		++$job[ $result['result'] ];
		if ( ! $reason ) {
			$job['retried'] = ( $job['retried'] ?? 0 ) + 1;
		}
		if ( isset( $result['reason'] ) ) {
			$row['devices'][ $device ] = $result + array( 'retried' => ! $reason );
		} else {
			unset( $row['devices'][ $device ] );
			$job['recovered'] = ( $job['recovered'] ?? 0 ) + 1;
		}
	}
	if ( ! $row['devices'] ) {
		unset( $job['issues'][ $index ] );
	}
}

function recover_batch() {
	$job = get_option( PRECACHE_JOB );
	if ( ! $job || ! empty( $job['paused'] ) || ! precache_available( settings() ) ) {
		return;
	}
	if ( ! wp_next_scheduled( PRECACHE_BATCH ) && get_option( LEASE ) <= time()
		&& time() - ( $job['heartbeat'] ?? 0 ) >= 120 ) {
		$job['recoveries'] = ( $job['recoveries'] ?? 0 ) + 1;
		if ( $job['recoveries'] > 3 ) {
			$job['paused'] = true;
		}
		$job['heartbeat'] = time();
		update_option( PRECACHE_JOB, $job, false );
		if ( empty( $job['paused'] ) ) {
			enqueue_precache( 1 );
		}
	}
	if ( empty( $job['paused'] ) && ! wp_next_scheduled( WATCH ) ) {
		wp_schedule_single_event( time() + 150, WATCH );
	}
}

function run_precache_batch() {
	$lock = get_option( LEASE );
	if ( $lock && $lock <= time() ) {
		delete_option( LEASE );
	}
	$until = time() + 90;
	if ( ! add_option( LEASE, $until, '', false ) ) {
		return;
	}
	try {
		process_batch();
	} finally {
		if ( (int) get_option( LEASE ) === $until ) {
			delete_option( LEASE );
		}
	}
}

function process_batch() {
	$config = settings();
	if ( ! precache_available( $config ) ) {
		stop_precache();
		return;
	}

	$started = microtime( true );
	$job = get_option( PRECACHE_JOB );
	if ( ! empty( $job['paused'] ) ) {
		return;
	}
	$home_id = 'page' === get_option( 'show_on_front' ) ? (int) get_option( 'page_on_front' ) : 0;
	if ( ! isset( $job['issues'] ) ) {
		$job = array( 'cursor' => 0, 'warmed' => 0, 'hits' => 0, 'skips' => 0, 'errors' => 0, 'issues' => array(),
			'started' => time(), 'total' => 1 + precache_post_ids( $home_id, true ), 'home_pending' => true );
	}
	$job['heartbeat'] = time();
	update_option( PRECACHE_JOB, $job, false );
	if ( ! wp_next_scheduled( WATCH ) ) {
		wp_schedule_single_event( time() + 150, WATCH );
	}
	if ( ! empty( $job['home_pending'] ) ) {
		precache_url( home_url( '/' ), $home_id, $config, $job );
		unset( $job['home_pending'] );
	}

	if ( ! empty( $job['retry_phase'] ) ) {
		retry_precache_row( $job, $config, $home_id );
	} else {
		$ids = precache_post_ids( $job['cursor'] );
		foreach ( array_slice( $ids, 0, PRECACHE_BATCH_SIZE ) as $id ) {
			// Leave time for both device requests under a typical 30 second limit.
			if ( microtime( true ) - $started >= 5 ) {
				break;
			}
			$job['cursor'] = $id;
			if ( $id !== $home_id ) {
				precache_url( get_permalink( $id ), $id, $config, $job );
			}
		}
		if ( $ids && (int) end( $ids ) > (int) $job['cursor'] ) {
			update_option( PRECACHE_JOB, $job, false );
			enqueue_precache( 1 );
			return;
		}
	}
	if ( ! empty( $job['retry'] ) ) {
		$job['retry_phase'] = true;
		update_option( PRECACHE_JOB, $job, false );
		enqueue_precache( 30 );
		return;
	}

	$job['finished'] = time();
	wp_clear_scheduled_hook( WATCH );
	update_option( PRECACHE_REPORT, $job, false );
	delete_option( PRECACHE_JOB );
}

function precache_admin_notice() {
	$status = $_GET['calico_precache'] ?? '';
	if ( 'queued' === $status ) {
		echo '<div class="notice notice-success is-dismissible"><p>Pre-caching queued. Refresh this screen to see progress.</p></div>';
	} elseif ( 'unavailable' === $status ) {
		echo '<div class="notice notice-warning is-dismissible"><p>Could not queue pre-caching. Check that site-wide caching is enabled and WordPress Cron can schedule events.</p></div>';
	}
}

function render_precache_settings( $config ) {
	$name = SETTINGS . '[precache]';
	$schedule = $config['precache'];
	$frequencies = array(
		'off'     => 'Off',
		'minutes' => 'Every X minutes',
		'hours'   => 'Every X hours',
		'days'    => 'Every X days',
		'weekly'  => 'Weekly',
		'monthly' => 'Monthly',
	);
	?>
	<h2>Pre-cache the site</h2>
	<p><label>Timeout per device in seconds <input type="number" min="3" max="10" step="1" required name="<?php echo esc_attr( SETTINGS ); ?>[timeout]" value="<?php echo (int) ( $config['timeout'] ?? 8 ); ?>"></label></p>
	<p>Whole-site runs retry timed-out devices once in a later batch. Redirects are skipped.</p>
	<p>Pre-caching visits eligible pages in the background for desktop and mobile and follows your exclusion list. It fills missing or expired entries and keeps fresh copies in place.</p>
	<p>
		<?php settings_toggle( 'warm_on_edit', $config['warm_on_edit'], 'Warm the edited page after saving', 'calico-warm-help' ); ?>
	</p>
	<p class="description" id="calico-warm-help">Calico groups quick saves and warms the edited page about 20 seconds after the first save. This also works when the site-wide schedule is off.</p>
	<p>
		<label for="calico-precache-frequency">Schedule</label>
		<select id="calico-precache-frequency" name="<?php echo esc_attr( $name ); ?>[mode]">
			<?php foreach ( $frequencies as $mode => $label ) : ?>
				<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $mode, $schedule['mode'] ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
	</p>
	<p id="calico-precache-interval">
		<label for="calico-precache-amount">Interval (X)</label>
		<input id="calico-precache-amount" type="number" class="small-text" name="<?php echo esc_attr( $name ); ?>[amount]"
			min="1" step="1" value="<?php echo esc_attr( $schedule['amount'] ); ?>">
	</p>
	<p id="calico-precache-weekly">
		<label for="calico-precache-weekday">Day of the week</label>
		<select id="calico-precache-weekday" name="<?php echo esc_attr( $name ); ?>[weekday]">
			<?php foreach ( WEEKDAYS as $day => $label ) : ?>
				<option value="<?php echo esc_attr( $day ); ?>" <?php selected( $day, $schedule['weekday'] ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
	</p>
	<p id="calico-precache-monthly">
		<label for="calico-precache-month-day">Day of the month</label>
		<select id="calico-precache-month-day" name="<?php echo esc_attr( $name ); ?>[month_day]">
			<?php for ( $day = 1; $day <= 30; ++$day ) : ?>
				<option value="<?php echo esc_attr( $day ); ?>" <?php selected( $day, $schedule['month_day'] ); ?>><?php echo esc_html( $day ); ?></option>
			<?php endfor; ?>
		</select>
		<span class="description">Months without the selected day are skipped.</span>
	</p>
	<p id="calico-precache-time">
		<label for="calico-precache-clock">Run at</label>
		<input id="calico-precache-clock" type="time" name="<?php echo esc_attr( $name ); ?>[time]" value="<?php echo esc_attr( $schedule['time'] ); ?>">
		<span class="description"><?php echo esc_html( wp_timezone_string() ); ?></span>
	</p>
	<p class="description">WordPress Cron runs due jobs when the site receives traffic or a server cron calls WordPress. Start times can be delayed on quiet sites.</p>
	<?php
}

function render_precache_controls( $config ) {
	$next = wp_next_scheduled( PRECACHE_EVENT );
	$running = wp_next_scheduled( PRECACHE_BATCH ) || get_option( PRECACHE_JOB );
	$date_format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
	?>
	<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<input type="hidden" name="action" value="calico_page_cache_precache">
		<?php wp_nonce_field( PRECACHE_EVENT ); ?>
		<button type="submit" class="button" <?php disabled( ! precache_available( $config ) ); ?>>Pre-cache Now</button>
	</form>
	<?php if ( $running ) : ?>
		<div id="calico-progress" data-nonce="<?php echo esc_attr( wp_create_nonce( 'calico_cache_progress' ) ); ?>">
			<progress aria-label="Pre-cache completion" max="100"></progress>
			<p role="status"><?php echo esc_html( progress_summary()['label'] ); ?></p>
		</div>
	<?php endif; ?>
	<?php if ( $next ) : ?>
		<p>Next scheduled pre-cache <?php echo esc_html( wp_date( $date_format, $next ) ); ?></p>
	<?php elseif ( precache_available( $config ) && 'off' !== $config['precache']['mode'] ) : ?>
		<p>No next run is scheduled. Check WordPress Cron and save the schedule again.</p>
	<?php endif; ?>
	<?php
}

function render_cache_stats() {
	$report = get_option( PRECACHE_REPORT );
	?>
	<section class="card" style="max-width: none" aria-labelledby="calico-cache-stats-title">
		<h2 class="title" id="calico-cache-stats-title">Cache stats</h2>
		<?php if ( empty( $report['finished'] ) ) : ?>
			<p>Counts will appear here after the first whole-site pre-cache completes.</p>
		<?php else : ?>
			<p class="description">Desktop and mobile results from the last whole-site run on <?php
				echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $report['finished'] ) );
			?>.</p>
			<dl style="display: flex; flex-wrap: wrap; gap: 12px 32px">
				<?php foreach ( array( 'warmed' => 'Newly cached', 'hits' => 'Already cached', 'skips' => 'Skipped', 'errors' => 'Unsuccessful' ) as $key => $label ) : ?>
					<div>
						<dt><?php echo esc_html( $label ); ?></dt>
						<dd style="margin: 2px 0 0; font-size: 22px; font-weight: 600"><?php
							echo esc_html( number_format_i18n( $report[ $key ] ) );
						?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		<?php endif; ?>
	</section>
	<?php
}

function render_precache_report( $config ) {
	$report = get_option( PRECACHE_REPORT );
	render_precache_controls( $config );
	render_cache_stats();
	?>
	<section class="card calico-cache-card" aria-labelledby="calico-cache-issues-title">
		<h2 id="calico-cache-issues-title">Skipped and unsuccessful URLs</h2>
		<?php if ( ! empty( $report['retried'] ) ) : ?>
			<p>Device requests retried: <?php echo (int) $report['retried']; ?>. Recovered: <?php echo (int) ( $report['recovered'] ?? 0 ); ?>.</p>
		<?php endif; ?>
		<p>Each completed manual or scheduled run replaces this report. Desktop and mobile copies are checked separately. Pages warmed after an edit are outside this report.</p>
		<?php if ( ! isset( $report['issues'] ) ) : ?>
			<p>Run <strong>Pre-cache Now</strong> to collect URL details.</p>
		<?php elseif ( ! $report['issues'] ) : ?>
			<p>Every eligible copy was cached or already in the cache.</p>
		<?php else : ?>
			<div class="calico-cache-table">
				<table class="widefat striped">
					<thead><tr><th scope="col">URL</th><th scope="col">Desktop</th><th scope="col">Mobile</th></tr></thead>
					<tbody>
						<?php foreach ( $report['issues'] as $row ) : ?>
							<tr>
								<th scope="row">
									<strong><?php echo esc_html( $row['id'] ? ( get_post_type( $row['id'] ) ?: 'Post' ) . ' #' . (int) $row['id'] : 'Home' ); ?></strong><br>
									<?php if ( $row['url'] ) : ?>
										<a href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['url'] ); ?></a>
									<?php else : ?>
										<?php echo esc_html( get_the_title( $row['id'] ) ?: 'Permalink unavailable' ); ?>
									<?php endif; ?>
								</th>
								<?php foreach ( array( 'desktop', 'mobile' ) as $device ) : ?>
									<td>
										<?php if ( ! isset( $row['devices'][ $device ] ) ) : ?>
											Cached
										<?php else : ?>
											<?php
											$issue = $row['devices'][ $device ];
											$reason = $issue['reason'];
											$description = PRECACHE_REASONS[ $reason ] ?? '';
											if ( 'redirect' === $reason ) {
												$description = sprintf( 'HTTP %d redirect. Check the destination separately.', $issue['http'] );
											} elseif ( 'http-status' === $reason ) {
												$description = sprintf( 'The server returned HTTP %d instead of HTTP 200.', $issue['http'] );
											}
											?>
											<strong><?php echo 'skips' === $issue['result'] ? 'Skipped' : 'Unsuccessful'; ?></strong><br>
											<?php echo esc_html( $description . ( ! empty( $issue['retried'] ) ? ' Retried once.' : '' ) ); ?>
										<?php endif; ?>
									</td>
								<?php endforeach; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		<?php endif; ?>
	</section>
	<?php
}
