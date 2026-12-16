<?php
// Calico Page Cache 0.9.0. Installed only with explicit administrator opt-in.
defined( 'ABSPATH' ) || exit;
add_action( 'muplugins_loaded', static function () {
	$file = WP_PLUGIN_DIR . '/calico-page-cache/runtime.php';
	if ( is_readable( $file ) ) {
		require_once $file;
		if ( function_exists( 'Calico\\PageCache\\serve_early' ) ) {
			\Calico\PageCache\serve_early();
		}
	}
}, PHP_INT_MAX );
