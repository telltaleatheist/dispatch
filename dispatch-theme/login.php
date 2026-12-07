<?php
/**
 * The login page in Dispatch's look (DSP-74): the same screen serves logging in, "Lost your password?", setting a new
 * password and "Check your email". Only WordPress's own login hooks, so logging in itself, the cookies and the
 * Private site's redirect here are unchanged. The rules for it are in style.css, under "the login page".
 *
 * wp-login.php loads the active theme's functions.php, which loads this file.
 */

namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;


add_action( 'login_enqueue_scripts', __NAMESPACE__ . '\\login_assets' );
add_filter( 'login_headerurl', fn() => home_url( '/' ) );            // the heading leads to Dispatch, not wordpress.org
add_filter( 'login_headertext', fn() => 'Dispatch' );                 // in place of "Powered by WordPress"
add_filter( 'login_message', __NAMESPACE__ . '\\login_message' );
add_filter( 'login_title', __NAMESPACE__ . '\\login_title', 10, 2 );
add_filter( 'login_display_language_dropdown', '__return_false' );   // one language here

/** The site's stylesheet, after WordPress's own login styles so its rules win. */
function login_assets(): void {
	wp_enqueue_style( 'dispatch', get_stylesheet_uri(), array( 'login' ), asset_version( '/style.css' ) );
}

/** The line saying what Dispatch is, above whatever the screen says (the lost-password screen has its own message). */
function login_message( $message ): string {
	// The line under the heading, for someone who has never seen Dispatch.
	return '<p class="dispatch-tagline">' . esc_html__( 'The project tracker for you and your AI agents.', 'dispatch-theme' ) . "</p>\n" . (string) $message;
}

/** "Log In – Dispatch" in the tab, where WordPress says "Log In ‹ Dispatch — WordPress". */
function login_title( $whole, $title ): string {
	return $title ? $title . ' &ndash; Dispatch' : 'Dispatch';
}
