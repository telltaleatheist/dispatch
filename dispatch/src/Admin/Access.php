<?php
namespace Dispatch\Admin;
defined( 'ABSPATH' ) || exit;

use Dispatch\Roles;

/**
 * Where logging in takes people, and how much of the back end they see (DSP-77).
 *
 * - /login is the login page (it leads to wp-login.php, which keeps working too, carrying redirect_to along).
 * - After logging in, everyone lands on their Dispatch home, unless they were on their way to a particular page of
 *   the site (a link to a story): that page is honored.
 * - Everyone but the owner (a Dispatch user, or anyone without Dispatch's manage capability) sees only Dispatch's
 *   pages and their own profile in the back end: the other menus are hidden, and typing their address leads home.
 *   admin-ajax.php and admin-post.php keep working, for the pages that use them.
 * - Nor do they see WordPress's clutter (DSP-79): the bar's comments, "New", updates and command search; update nags
 *   and other plugins' notices; the help tabs (WordPress's documentation); the version in the footer. Their own
 *   account notices stay (the generated-password reminder, a pending email change). The look itself is the theme's.
 */
final class Access {

	/** The back-end screens anyone may open, besides Dispatch's own pages. */
	const OPEN_SCREENS = array( 'profile.php', 'admin-ajax.php', 'admin-post.php' );

	/** The top bar's WordPress items a limited user doesn't get. */
	const BAR_CLUTTER = array( 'comments', 'new-content', 'updates', 'command-palette' );

	/** The notices a limited user still gets: about their own account. */
	const OWN_NOTICES = array( 'default_password_nag', 'new_user_email_admin_notice' );

	/** Where notices are printed in the back end. */
	const NOTICE_HOOKS = array( 'admin_notices', 'all_admin_notices', 'user_admin_notices', 'network_admin_notices' );

	public static function hook(): void {
		// Before the Private site's template_redirect sends a visitor to wp-login.php with /login/ as where to go next.
		add_action( 'parse_request', array( self::class, 'login_address' ), 0 );
		add_filter( 'login_redirect', array( self::class, 'after_login' ), 10, 3 );
		add_action( 'admin_init', array( self::class, 'refuse' ), 1 );
		// A screen the user has no capability for is refused by WordPress before admin_init, with "Sorry, you are not
		// allowed": a limited user is sent home from those too.
		add_action( 'admin_page_access_denied', array( self::class, 'refuse' ), 1 );
		add_action( 'admin_menu', array( self::class, 'trim_menu' ), 999 );
		add_action( 'admin_bar_menu', array( self::class, 'trim_bar' ), PHP_INT_MAX );
		// admin-header.php fires in_admin_header just before the notices.
		add_action( 'in_admin_header', array( self::class, 'quiet_notices' ), PHP_INT_MAX );
		add_action( 'admin_head', array( self::class, 'no_help' ) );
		add_filter( 'update_footer', array( self::class, 'footer_version' ), PHP_INT_MAX );
	}

	/** Whether this request's address is /login (under the site's own path), with or without the slash. */
	public static function is_login_address( string $request_uri ): bool {
		$path = trim( (string) wp_parse_url( $request_uri, PHP_URL_PATH ), '/' );
		$home = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		return ( '' === $home ? 'login' : "$home/login" ) === $path;
	}

	/** /login: a visitor goes to the login form, someone logged in goes where they would after logging in. */
	public static function login_address(): void {
		if ( ! self::is_login_address( (string) ( $_SERVER['REQUEST_URI'] ?? '' ) ) ) {
			return;
		}
		$to = isset( $_GET['redirect_to'] ) ? wp_unslash( (string) $_GET['redirect_to'] ) : '';
		$to = (string) wp_validate_redirect( $to, '' );
		nocache_headers();
		wp_safe_redirect( is_user_logged_in() ? self::landing( $to ) : wp_login_url( $to ) );
		exit;
	}

	/** wp-login.php's login_redirect: the Dispatch home, or the page of the site they asked for. */
	public static function after_login( $redirect_to, $requested, $user ) {
		if ( ! $user instanceof \WP_User ) {
			return $redirect_to; // not logged in (yet): WordPress shows the form
		}
		return self::landing( (string) $requested );
	}

	/**
	 * Where someone logging in goes: $requested, when it is a page on this site, or else their Dispatch home. The
	 * site's front page and wp-admin's dashboard name no page in particular (they are where a plain visit to the site
	 * or to wp-admin ends up asking for), so they lead home too.
	 */
	public static function landing( string $requested ): string {
		if ( '' === $requested || self::nowhere_in_particular( $requested ) ) {
			return Home::url();
		}
		$requested = (string) wp_validate_redirect( $requested, '' );
		return '' === $requested ? Home::url() : $requested;
	}

	private static function nowhere_in_particular( string $url ): bool {
		if ( '' !== (string) wp_parse_url( $url, PHP_URL_QUERY ) ) {
			return false;
		}
		$path  = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$home  = trim( (string) wp_parse_url( home_url( '/' ), PHP_URL_PATH ), '/' );
		$admin = trim( (string) wp_parse_url( admin_url( '/' ), PHP_URL_PATH ), '/' );
		return in_array( $path, array( $home, $admin, "$admin/index.php", 'wp-admin', 'wp-admin/index.php' ), true );
	}

	/** Whether the current user gets only Dispatch's part of the back end: everyone but the owner. */
	public static function limited(): bool {
		return is_user_logged_in() && ! current_user_can( Roles::MANAGE );
	}

	/** Whether a back-end screen ($pagenow, and ?page= for a plugin's page) is open to everyone. */
	public static function allowed( string $pagenow, string $page = '' ): bool {
		if ( in_array( $pagenow, self::OPEN_SCREENS, true ) ) {
			return true;
		}
		return 'admin.php' === $pagenow && self::is_dispatch_page( $page );
	}

	public static function is_dispatch_page( string $page ): bool {
		return Home::SLUG === $page || 0 === strpos( $page, Home::SLUG . '-' );
	}

	/** Any other screen a limited user opens (by its address) leads to their Dispatch home. */
	public static function refuse(): void {
		if ( ! self::limited() || wp_doing_ajax() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( (string) $_GET['page'] ) ) : '';
		if ( self::allowed( (string) ( $GLOBALS['pagenow'] ?? '' ), $page ) ) {
			return;
		}
		wp_safe_redirect( Home::url() );
		exit;
	}

	/** A limited user's menu: Dispatch and their profile, nothing else. */
	public static function trim_menu(): void {
		if ( ! self::limited() ) {
			return;
		}
		foreach ( (array) ( $GLOBALS['menu'] ?? array() ) as $item ) {
			$slug = (string) ( $item[2] ?? '' );
			if ( Home::SLUG !== $slug && 'profile.php' !== $slug ) {
				remove_menu_page( $slug );
			}
		}
	}

	/** A limited user's bar: their name and Dispatch, without WordPress's comments, New, updates and search. */
	public static function trim_bar( \WP_Admin_Bar $bar ): void {
		if ( ! self::limited() ) {
			return;
		}
		foreach ( self::BAR_CLUTTER as $id ) {
			$bar->remove_node( $id );
		}
	}

	/** A limited user gets no update nags or other plugins' notices, only those about their own account. */
	public static function quiet_notices(): void {
		if ( ! self::limited() ) {
			return;
		}
		global $wp_filter;
		foreach ( self::NOTICE_HOOKS as $hook ) {
			if ( empty( $wp_filter[ $hook ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $cb ) {
					if ( ! in_array( $cb['function'], self::OWN_NOTICES, true ) ) {
						remove_action( $hook, $cb['function'], $priority );
					}
				}
			}
		}
	}

	/** The Help tab is WordPress's documentation, about screens a limited user doesn't have. */
	public static function no_help(): void {
		$screen = self::limited() ? get_current_screen() : null;
		if ( $screen ) {
			$screen->remove_help_tabs();
			$screen->set_help_sidebar( '' );
		}
	}

	/** The WordPress version in the footer is the owner's business. */
	public static function footer_version( $text ) {
		return self::limited() ? '' : $text;
	}
}
