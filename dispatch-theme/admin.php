<?php
/**
 * The back end in Dispatch's look (DSP-79), for everyone who opens it: the owner's full admin and a Dispatch user's
 * home and profile alike.
 *
 * - One stylesheet on every back-end page, admin.css, after WordPress's own. Its colors and the heading font come
 *   from the theme's tokens: the @font-face and :root rules at the top of style.css are copied in ahead of it as they
 *   are, so a color changed in style.css changes the back end too.
 * - WordPress's buttons, focus rings and checkboxes follow its --wp-admin-theme-color, set here to the theme's amber.
 *   Everyone gets WordPress's plain "fresh" scheme underneath (the one admin.css is written against), and the color
 *   scheme choice is gone from Profile.
 * - The top bar: Dispatch's name and mark, leading to the board, where WordPress's logo menu and the site's name were;
 *   the account menu says the person's name, without "Howdy".
 * - The footer: no "Thank you for creating with WordPress".
 *
 * What a Dispatch user doesn't see at all (other menus, update nags, other plugins' notices, the version) is the
 * plugin's: Dispatch\Admin\Access.
 *
 * WordPress loads the active theme's functions.php in the back end, which loads this file.
 */

namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

/** The class on the back end's <body> that admin.css's page rules hang from; not on the block editor's screens. */
const ADMIN_CLASS = 'dispatch-admin';

/** The color scheme everyone gets: WordPress's base one, with no stylesheet of its own to undo. */
const ADMIN_SCHEME = 'fresh';

add_action( 'admin_enqueue_scripts', __NAMESPACE__ . '\\admin_assets' );
add_filter( 'admin_body_class', __NAMESPACE__ . '\\admin_body_class' );
add_filter( 'get_user_option_admin_color', fn() => ADMIN_SCHEME );
add_action( 'admin_init', __NAMESPACE__ . '\\no_scheme_picker' );
add_action( 'admin_bar_menu', __NAMESPACE__ . '\\admin_bar_brand', 5 );          // first, after the phone's menu button
add_action( 'admin_bar_menu', __NAMESPACE__ . '\\admin_bar_tidy', PHP_INT_MAX ); // after WordPress adds its own
add_filter( 'admin_footer_text', fn() => '' );

/** admin.css, after WordPress's styles, with the theme's tokens ahead of it. */
function admin_assets(): void {
	wp_enqueue_style( 'dispatch-admin', get_template_directory_uri() . '/admin.css', array( 'colors' ), asset_version( '/admin.css' ) );
	wp_add_inline_style( 'dispatch-admin', admin_tokens() );
}

/**
 * The theme's tokens for the back end: style.css's @font-face and :root rules, word for word (the font's address made
 * absolute, since the back end's pages are elsewhere), and WordPress's own theme color variables set from them.
 */
function admin_tokens(): string {
	$css = (string) file_get_contents( get_template_directory() . '/style.css' );
	preg_match_all( '/(?:@font-face|:root)\s*\{[^}]*\}/', $css, $m );
	$tokens = str_replace( 'url("assets/', 'url("' . get_template_directory_uri() . '/assets/', implode( "\n", $m[0] ) );
	preg_match( '/--accent:\s*(#[0-9a-fA-F]{6})/', $css, $a );
	preg_match( '/--accent2:\s*(#[0-9a-fA-F]{6})/', $css, $b );
	$rgb = fn( $hex ) => implode( ', ', array_map( 'hexdec', str_split( substr( $hex, 1 ), 2 ) ) );
	return $tokens . "\nbody.wp-admin, #wpadminbar {\n"
		. "  --wp-admin-theme-color: var(--accent); --wp-admin-theme-color--rgb: " . $rgb( $a[1] ?? '#e8a531' ) . ";\n"
		. "  --wp-admin-theme-color-darker-10: var(--accent2); --wp-admin-theme-color-darker-10--rgb: " . $rgb( $b[1] ?? '#f5c25e' ) . ";\n"
		. "  --wp-admin-theme-color-darker-20: var(--accent2); --wp-admin-theme-color-darker-20--rgb: " . $rgb( $b[1] ?? '#f5c25e' ) . ";\n}";
}

/** The page rules' hook; the block editor (Dispatch has no posts, but the owner could open one) keeps its own look. */
function admin_body_class( $classes ): string {
	$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
	if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
		return (string) $classes;
	}
	return trim( $classes . ' ' . ADMIN_CLASS );
}

/** Profile offers no color schemes: there is one. */
function no_scheme_picker(): void {
	remove_action( 'admin_color_scheme_picker', 'admin_color_scheme_picker' );
}

/** Dispatch's name and mark at the start of the bar, leading to the board, as on the site's own bar. */
function admin_bar_brand( \WP_Admin_Bar $bar ): void {
	$bar->add_node( array(
		'id'    => 'dispatch-brand',
		'title' => '<span class="ab-icon" aria-hidden="true"></span><span class="ab-label">Dispatch</span>',
		'href'  => home_url( '/' ),
		'meta'  => array( 'title' => __( 'Open the board', 'dispatch-theme' ) ),
	) );
}

/** No WordPress logo menu and no second "Dispatch" (the site's name); the person's name without "Howdy". */
function admin_bar_tidy( \WP_Admin_Bar $bar ): void {
	$bar->remove_node( 'wp-logo' );
	$bar->remove_node( 'site-name' );
	$account = $bar->get_node( 'my-account' );
	if ( $account && false !== strpos( (string) $account->title, '<span class="display-name">' ) ) {
		$meta = (array) $account->meta;
		if ( isset( $meta['menu_title'] ) ) { // what a screen reader hears for the menu
			$meta['menu_title'] = wp_get_current_user()->display_name;
		}
		$bar->add_node( array(
			'id'    => 'my-account',
			'title' => preg_replace( '/^.*?(?=<span class="display-name">)/s', '', (string) $account->title ),
			'meta'  => $meta,
		) );
	}
}
