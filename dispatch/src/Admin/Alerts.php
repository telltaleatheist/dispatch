<?php
namespace Dispatch\Admin;
defined( 'ABSPATH' ) || exit;

use Dispatch\Error;
use Dispatch\Roles;
use Dispatch\Service\Alerts as Service;

/**
 * The email alerts page (DSP-36), under the Dispatch menu: a person turns alerts on or off and gives the address they
 * go to, and can send themselves a test. Service\Alerts does the gathering and sending; every alert email links here
 * (and names it in its List-Unsubscribe header), so turning them off is one click from any of them.
 */
final class Alerts {

	const SLUG  = 'dispatch-alerts';
	const NONCE = 'dispatch_alerts';

	/** A person can send a test this often, at most. */
	const TEST_SECONDS = 60;

	/** The page's short address, /alerts/ on the site, which leads to it: what an alert's List-Unsubscribe names. */
	const SHORT = 'alerts';

	public static function hook(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 10 );
		add_action( 'parse_request', array( self::class, 'short_link' ), 0 );
	}

	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	public static function short_url(): string {
		return home_url( '/' . self::SHORT . '/' );
	}

	/** A visit to the short address goes on to the page (through the login, for someone logged out). */
	public static function short_link(): void {
		$path = trim( (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH ), '/' );
		$home = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( ltrim( "$home/" . self::SHORT, '/' ) === $path ) {
			wp_safe_redirect( self::url() );
			exit;
		}
	}

	public static function menu(): void {
		add_submenu_page( Home::SLUG, __( 'Email alerts', 'dispatch' ), __( 'Email alerts', 'dispatch' ), Roles::READ, self::SLUG, array( self::class, 'render' ) );
	}

	/** Handles a Save or a Send a test, if one was posted. Returns the notice, [type, text], or null. */
	public static function handle( array $post ): ?array {
		$action = $post['dispatch_action'] ?? '';
		if ( '' === $action ) {
			return null;
		}
		if ( ! current_user_can( Roles::READ ) ) {
			return array( 'error', __( "Your account doesn't have a Dispatch role yet.", 'dispatch' ) );
		}
		if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', self::NONCE ) ) {
			return array( 'error', __( 'This page was open too long; reload it and try again.', 'dispatch' ) );
		}
		$uid = get_current_user_id();
		try {
			if ( 'save' === $action ) {
				$set = Service::save( $uid, ! empty( $post['on'] ), wp_unslash( (string) ( $post['email'] ?? '' ) ) );
				/* translators: %s: an email address */
				return array( 'success', $set['on'] ? sprintf( __( 'Alerts are on. They go to %s.', 'dispatch' ), $set['email'] ) : __( 'Alerts are off: nothing will be emailed.', 'dispatch' ) );
			}
			if ( 'test' === $action ) {
				$set = Service::settings( $uid );
				if ( '' === $set['email'] ) {
					return array( 'error', __( 'Save an address first.', 'dispatch' ) );
				}
				$key = 'dispatch_alert_test_' . $uid;
				if ( get_transient( $key ) ) {
					return array( 'error', __( 'A test went less than a minute ago. Wait a minute, then try again.', 'dispatch' ) );
				}
				set_transient( $key, 1, self::TEST_SECONDS );
				return Service::test_mail( $set['email'] )
					/* translators: %s: an email address */
					? array( 'success', sprintf( __( "Sent a test to %s. If it isn't in your inbox in a few minutes, look in spam.", 'dispatch' ), $set['email'] ) )
					: array( 'error', __( "The server couldn't send the test. Tell the person who runs your Dispatch.", 'dispatch' ) );
			}
		} catch ( Error $e ) {
			return array( 'error', $e->getMessage() );
		}
		return array( 'error', __( 'Unknown action.', 'dispatch' ) );
	}

	public static function render(): void {
		$notice = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? self::handle( $_POST ) : null;
		$user   = wp_get_current_user();
		$set    = Service::settings( $user->ID );
		$email  = '' !== $set['email'] ? $set['email'] : $user->user_email;
		$url    = self::url();
		?>
		<div class="wrap dispatch-home">
			<h1><?php esc_html_e( 'Email alerts', 'dispatch' ); ?></h1>
			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?>"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>
			<section class="panel">
				<p><?php esc_html_e( 'When they\'re on, Dispatch emails you when a question is waiting on you, a story is waiting for your review, or a story you added is closed. Everything from a busy few minutes comes as one email, with a link to each story. They\'re off until you turn them on.', 'dispatch' ); ?></p>
				<form method="post" action="<?php echo esc_url( $url ); ?>">
					<?php wp_nonce_field( self::NONCE ); ?>
					<input type="hidden" name="dispatch_action" value="save">
					<p><label for="dispatch-alert-email"><?php esc_html_e( 'Send alerts to', 'dispatch' ); ?></label><br>
						<input type="email" name="email" id="dispatch-alert-email" class="regular-text" value="<?php echo esc_attr( $email ); ?>" maxlength="200"></p>
					<p><label><input type="checkbox" name="on" value="1" <?php checked( $set['on'] ); ?>> <?php esc_html_e( 'Email me alerts', 'dispatch' ); ?></label></p>
					<?php submit_button( __( 'Save', 'dispatch' ), 'primary', 'submit', false ); ?>
				</form>
				<?php if ( '' !== $set['email'] ) : ?>
					<form method="post" action="<?php echo esc_url( $url ); ?>">
						<?php wp_nonce_field( self::NONCE ); ?>
						<input type="hidden" name="dispatch_action" value="test">
						<p><?php submit_button( __( 'Send me a test email', 'dispatch' ), 'secondary', 'submit', false ); ?></p>
					</form>
				<?php endif; ?>
			</section>
		</div>
		<?php
	}
}
