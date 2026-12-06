<?php
/**
 * Plugin Name: Dispatch lockdown
 * Description: Login for everything, the REST API closed to anyone without credentials, kept out of search engines,
 * and the doors a private tracker doesn't use closed. A must-use plugin, so it can't be switched off from wp-admin
 * and a theme change can never open the site.
 *
 * Source: the Dispatch repo, dispatch/mu-plugins/. Installed by copying it to wp-content/mu-plugins/ (docs/installing.md).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Every page needs a login. wp-login.php never reaches template_redirect, so it stays open; so does wp-admin,
// which has its own check.
add_action( 'template_redirect', function () {
	if ( ! is_user_logged_in() ) {
		nocache_headers();
		auth_redirect();
	}
}, 0 );

// admin-ajax.php: nothing for visitors.
add_action( 'admin_init', function () {
	if ( wp_doing_ajax() && ! is_user_logged_in() ) {
		wp_die( 'Log in first.', 'Login required', array( 'response' => 403 ) );
	}
}, 0 );

// The REST API answers nothing without credentials. Runs after WordPress's own cookie check (priority 100), which
// signs out cookie callers that sent no nonce, so only real credentials get through: an application password or a
// logged-in browser with a nonce.
add_filter( 'rest_authentication_errors', function ( $result ) {
	if ( is_wp_error( $result ) ) {
		return $result;
	}
	if ( ! is_user_logged_in() ) {
		return new WP_Error(
			'dispatch_login_required',
			'Dispatch needs credentials: send your user name and application password (HTTP Basic) with every call.',
			array( 'status' => 401 )
		);
	}
	return $result;
}, 101 );

// Kept out of search engines: noindex in every page's head and in every response's headers, no sitemaps.
add_filter( 'wp_robots', function ( $robots ) {
	$robots['noindex']   = true;
	$robots['nofollow']  = true;
	$robots['noarchive'] = true;
	return $robots;
} );
add_filter( 'wp_sitemaps_enabled', '__return_false' );
add_action( 'send_headers', function () {
	if ( headers_sent() ) { // as core does: nothing to add once output has begun (it never has, on a real page)
		return;
	}
	header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet' );
	header( 'X-Content-Type-Options: nosniff' );
	header( 'X-Frame-Options: SAMEORIGIN' );
	header( 'Referrer-Policy: same-origin' );
	header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()' );
} );
add_action( 'login_init', function () {
	header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet' );
} );

// XML-RPC and pingbacks off.
add_filter( 'xmlrpc_enabled', '__return_false' );
add_filter( 'pings_open', '__return_false', 99 );
add_filter( 'wp_headers', function ( $h ) {
	unset( $h['X-Pingback'] );
	return $h;
} );

// Comments off: Dispatch keeps its own timeline.
add_filter( 'comments_open', '__return_false', 99 );
add_filter( 'comments_array', '__return_empty_array', 99 );
add_action( 'admin_menu', function () {
	remove_menu_page( 'edit-comments.php' );
} );

// A failed login says the same thing whether the user name or the password was wrong. A reset link that has expired
// or was used already says so (DSP-76): WordPress sends it to the lost-password screen with ?error=expiredkey or
// invalidkey, and the person needs to know to ask for a new one.
add_filter( 'login_errors', function () {
	$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
	$error  = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
	if ( in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) && in_array( $error, array( 'invalidkey', 'expiredkey' ), true ) ) {
		return 'This reset link has expired or was already used. <a href="' . esc_url( wp_lostpassword_url() ) . '">Ask for a new one.</a>';
	}
	return 'Those details are not right.';
} );

// Version and discovery noise.
remove_action( 'wp_head', 'wp_generator' );
remove_action( 'wp_head', 'rsd_link' );
remove_action( 'wp_head', 'wlwmanifest_link' );
remove_action( 'wp_head', 'rest_output_link_wp_head' );
remove_action( 'template_redirect', 'rest_output_link_header', 11 );
add_filter( 'the_generator', '__return_empty_string' );
