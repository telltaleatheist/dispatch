<?php
namespace DispatchMeaning;
defined( 'ABSPATH' ) || exit;

/** Settings → Dispatch Meaning Search: whether this host can run it, check by check, and Install when it can. */
final class Admin {

	const SLUG = 'dispatch-meaning';

	public static function hook(): void {
		add_action( 'admin_menu', static function () {
			add_options_page( __( 'Dispatch Meaning Search', 'dispatch-meaning' ), __( 'Dispatch Meaning Search', 'dispatch-meaning' ), 'manage_options', self::SLUG, array( self::class, 'render' ) );
		} );
	}

	/**
	 * The folder llama.cpp and the model go in, kept out of the web root where the host allows it, so nobody can
	 * download the model from the site: the folder beside the web root that hosts keep private (Hestia's private/,
	 * for one), then beside the web root, then wp-content. The dispatch_meaning_dir filter picks another.
	 */
	public static function dir(): string {
		$root = dirname( rtrim( ABSPATH, '/' ) );
		$dir  = WP_CONTENT_DIR . '/dispatch-meaning';
		foreach ( array( "$root/private", $root ) as $outside ) {
			if ( @is_dir( $outside ) && @is_writable( $outside ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions -- open_basedir may keep PHP out
				$dir = "$outside/dispatch-meaning";
				break;
			}
		}
		return (string) apply_filters( 'dispatch_meaning_dir', $dir );
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Dispatch Meaning Search', 'dispatch-meaning' ) . '</h1>';
		echo self::checks_html( Host::checks( Host::facts( self::dir() ) ), get_option( Installer::STATE, array() ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped
		echo '</div>';
	}

	/**
	 * The checks as a list, and what follows from them: how the install went ($install, Installer::STATE), then Install
	 * when it isn't installed or running and the host can run it, or why search stays by words.
	 */
	public static function checks_html( array $checks, array $install = array() ): string {
		$marks = array(
			'pass'    => array( 'yes-alt', __( 'Passes', 'dispatch-meaning' ), '#00a32a' ),
			'fail'    => array( 'dismiss', __( 'Fails', 'dispatch-meaning' ), '#d63638' ),
			'unknown' => array( 'editor-help', __( 'Couldn\'t tell', 'dispatch-meaning' ), '#996800' ),
		);
		$html = '<p>' . esc_html__( 'Search by meaning runs an embedding model on this server, as the site\'s own user. First, whether this host can:', 'dispatch-meaning' ) . '</p><ul class="dispatch-meaning-checks">';
		foreach ( $checks as $key => $c ) {
			[ $icon, $label, $color ] = $marks[ true === $c['ok'] ? 'pass' : ( false === $c['ok'] ? 'fail' : 'unknown' ) ];
			$html .= sprintf(
				'<li data-check="%1$s"><span class="dashicons dashicons-%2$s" style="color:%3$s" aria-hidden="true"></span> <span class="screen-reader-text">%4$s: </span>%5$s</li>',
				esc_attr( $key ),
				esc_attr( $icon ),
				esc_attr( $color ),
				esc_html( $label ),
				esc_html( $c['says'] )
			);
		}
		$html .= '</ul>';
		$state = $install['state'] ?? '';
		if ( $state ) {
			$html .= sprintf( '<div class="notice notice-%1$s inline"><p>%2$s</p></div>', array( 'installed' => 'success', 'running' => 'info' )[ $state ] ?? 'error', esc_html( $install['says'] ) );
		}
		if ( in_array( $state, array( 'installed', 'running' ), true ) ) {
			return $html;
		}
		if ( ! Host::ready( $checks ) ) {
			return $html . '<p><strong>' . esc_html__( 'This host can\'t run it, so Dispatch searches by words.', 'dispatch-meaning' ) . '</strong> ' . esc_html__( 'Fix what fails above, then come back to this page.', 'dispatch-meaning' ) . '</p>';
		}
		return $html . '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="dispatch_meaning_install">'
			. wp_nonce_field( 'dispatch_meaning_install', '_wpnonce', true, false )
			. '<p>' . esc_html__( 'This host can run it.', 'dispatch-meaning' ) . '</p>'
			. get_submit_button( 'failed' === $state ? __( 'Try again', 'dispatch-meaning' ) : __( 'Install', 'dispatch-meaning' ), 'primary', 'install', false )
			. '</form>';
	}
}
