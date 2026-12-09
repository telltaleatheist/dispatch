<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * The Private site setting (DSP-213), under Settings → General: while it is on (the default, and what a site that never
 * saved it gets), every page needs a login, the REST API and admin-ajax.php answer nothing without credentials, and
 * the site is kept out of search engines. Whatever the setting, the doors a tracker doesn't use stay closed (XML-RPC,
 * pingbacks, comments), a failed login doesn't say which half was wrong, and WordPress's version isn't announced.
 */
final class PrivateSite {

	const OPTION = 'dispatch_private_site';

	/** Whether the site is private: on unless the setting was saved off. */
	public static function on(): bool {
		return '0' !== (string) get_option( self::OPTION, '1' );
	}

	public static function hook(): void {
		add_action( 'admin_init', array( self::class, 'setting' ) );

		// Every page needs a login. wp-login.php never reaches template_redirect, so it stays open; so does wp-admin,
		// which has its own check.
		add_action( 'template_redirect', static function () {
			if ( self::on() && ! is_user_logged_in() ) {
				nocache_headers();
				auth_redirect();
			}
		}, 0 );

		// admin-ajax.php: nothing for visitors.
		add_action( 'admin_init', static function () {
			if ( self::on() && wp_doing_ajax() && ! is_user_logged_in() ) {
				wp_die( esc_html__( 'Log in first.', 'dispatch' ), esc_html__( 'Login required', 'dispatch' ), array( 'response' => 403 ) );
			}
		}, 0 );

		// The REST API answers nothing without credentials. Runs after WordPress's own cookie check (priority 100),
		// which signs out cookie callers that sent no nonce, so only real credentials get through: an application
		// password or a logged-in browser with a nonce.
		add_filter( 'rest_authentication_errors', static function ( $result ) {
			if ( is_wp_error( $result ) || ! self::on() || is_user_logged_in() ) {
				return $result;
			}
			return new \WP_Error( 'dispatch_login_required', __( 'Dispatch needs credentials: send your user name and application password (HTTP Basic) with every call.', 'dispatch' ), array( 'status' => 401 ) );
		}, 101 );

		// Kept out of search engines: noindex in every page's head and in every response's headers, no sitemaps.
		add_filter( 'wp_robots', static function ( $robots ) {
			return self::on() ? array( 'noindex' => true, 'nofollow' => true, 'noarchive' => true ) + $robots : $robots;
		} );
		add_filter( 'wp_sitemaps_enabled', static fn( $on ) => self::on() ? false : $on );
		add_action( 'send_headers', static function () {
			if ( headers_sent() ) { // as core does: nothing to add once output has begun (it never has, on a real page)
				return;
			}
			if ( self::on() ) {
				header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet' );
				header( 'X-Dispatch-Private: 1' ); // what bin/check-site reads to see the setting is what keeps it private
			}
			header( 'X-Content-Type-Options: nosniff' );
			header( 'X-Frame-Options: SAMEORIGIN' );
			header( 'Referrer-Policy: same-origin' );
			header( 'Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()' );
		} );
		add_action( 'login_init', static function () {
			if ( self::on() ) {
				header( 'X-Robots-Tag: noindex, nofollow, noarchive, nosnippet' );
			}
		} );

		// XML-RPC and pingbacks off.
		add_filter( 'xmlrpc_enabled', '__return_false' );
		add_filter( 'pings_open', '__return_false', 99 );
		add_filter( 'wp_headers', static function ( $h ) {
			unset( $h['X-Pingback'] );
			return $h;
		} );

		// Comments off: Dispatch keeps its own timeline.
		add_filter( 'comments_open', '__return_false', 99 );
		add_filter( 'comments_array', '__return_empty_array', 99 );
		add_action( 'admin_menu', static fn() => remove_menu_page( 'edit-comments.php' ) );

		// A failed login says the same thing whether the user name or the password was wrong. A reset link that has
		// expired or was used already says so (DSP-76): WordPress sends it to the lost-password screen with
		// ?error=expiredkey or invalidkey, and the person needs to know to ask for a new one.
		add_filter( 'login_errors', static function () {
			$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- which login screen this is
			$error  = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
			if ( in_array( $action, array( 'lostpassword', 'retrievepassword' ), true ) && in_array( $error, array( 'invalidkey', 'expiredkey' ), true ) ) {
				/* translators: %s: the address of the lost-password form */
				return sprintf( __( 'This reset link has expired or was already used. <a href="%s">Ask for a new one.</a>', 'dispatch' ), esc_url( wp_lostpassword_url() ) );
			}
			return esc_html__( 'Those details are not right.', 'dispatch' );
		} );

		// Version and discovery noise.
		remove_action( 'wp_head', 'wp_generator' );
		remove_action( 'wp_head', 'rsd_link' );
		remove_action( 'wp_head', 'wlwmanifest_link' );
		remove_action( 'wp_head', 'rest_output_link_wp_head' );
		remove_action( 'template_redirect', 'rest_output_link_header', 11 );
		add_filter( 'the_generator', '__return_empty_string' );
	}

	/** The checkbox under Settings → General, for whoever manages the site's options; and who sees shared projects (DSP-230). */
	public static function setting(): void {
		register_setting( 'general', Service\Projects::SHARED_WITH, array(
			'type'              => 'string',
			'default'           => 'friends',
			'sanitize_callback' => static fn( $v ) => 'everyone' === $v ? 'everyone' : 'friends',
			'show_in_rest'      => false,
		) );
		add_settings_field( Service\Projects::SHARED_WITH, __( 'Shared projects', 'dispatch' ), static function () {
			$everyone = Service\Projects::shared_with_everyone();
			printf(
				'<label><input type="radio" name="%1$s" value="friends"%2$s> %3$s</label><br><label><input type="radio" name="%1$s" value="everyone"%4$s> %5$s</label><p class="description">%6$s</p>',
				esc_attr( Service\Projects::SHARED_WITH ),
				checked( ! $everyone, true, false ),
				esc_html__( 'Seen by the people on them and their maker\'s friends (read only)', 'dispatch' ),
				checked( $everyone, true, false ),
				esc_html__( 'Seen by everyone with a Dispatch account, who can work on them', 'dispatch' ),
				esc_html__( 'Private projects are seen only by the people on them either way. People become friends on the Projects page.', 'dispatch' )
			);
		}, 'general' );
		register_setting( 'general', self::OPTION, array(
			'type'              => 'string',
			'default'           => '1',
			'sanitize_callback' => static fn( $v ) => $v ? '1' : '0', // an unticked box sends nothing: off
			'show_in_rest'      => false,
		) );
		add_settings_field( self::OPTION, __( 'Private site', 'dispatch' ), static function () {
			printf(
				'<label><input type="checkbox" name="%1$s" value="1"%2$s> %3$s</label><p class="description">%4$s</p>',
				esc_attr( self::OPTION ),
				checked( self::on(), true, false ),
				esc_html__( 'Only people who log in can see anything', 'dispatch' ),
				esc_html__( 'Every page asks for a login, the REST API answers nothing without credentials, and search engines are asked to stay away. Leave it on unless the tracker is meant to be public.', 'dispatch' )
			);
		}, 'general' );
	}
}
