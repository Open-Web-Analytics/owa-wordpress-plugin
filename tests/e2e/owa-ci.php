<?php
/*
 * Must-use plugin for CI's throwaway WordPress only.
 *
 * Its OWA is served by php -S over plain http, where the SDK otherwise refuses
 * to send an application password.
 */
add_filter( 'owa_wp_sdk_config', function ( $config ) {
	return $config + [ 'allow_insecure_app_password' => true ];
} );

/*
 * WordPress 7's admin view transitions: in headless Chromium the transition of
 * a form-submit navigation never ends and the tab stops painting.
 */
remove_action( 'admin_enqueue_scripts', 'wp_enqueue_view_transitions_admin_css' );

/*
 * Core's "WordPress X is available!" nag, which every version but the latest
 * shows (the matrix runs older ones): the tests look for the plugin's notices.
 */
add_action( 'admin_init', function () {
	remove_action( 'admin_notices', 'update_nag', 3 );
	remove_action( 'network_admin_notices', 'update_nag', 3 );
} );
