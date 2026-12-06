<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Error;
use Dispatch\History;
use Dispatch\Roles;

/**
 * Inviting someone to Dispatch (DSP-34): the owner gives an email and a name, and Dispatch makes them a Dispatch user
 * account with a link to set their password. Until the server's mail reaches people (DSP-35), the owner passes the
 * link on: it is shown once, on the page that made it. The link is WordPress's own password link, good for a day;
 * inviting the same person again, before they have set a password, makes a new one.
 */
final class Invites {

	/** The user meta that marks an account made by an invite and not yet taken up. */
	const PENDING = 'dispatch_invite_pending';

	/** Returns ['user' => login, 'name', 'email', 'link', 'again' => whether it was a new link for an earlier invite]. */
	public static function invite( Actor $actor, string $email, string $name ): array {
		$actor->must( Roles::MANAGE, 'invite people' );
		$email = strtolower( sanitize_email( trim( $email ) ) );
		$name  = trim( preg_replace( '/[\x00-\x1f\x7f]+/', '', $name ) );
		if ( '' === $email || ! is_email( $email ) ) {
			throw new Error( 'invalid', 'An invite needs their email address.', 400 );
		}
		if ( '' === $name || mb_strlen( $name ) > 100 ) {
			throw new Error( 'invalid', 'An invite needs their name, as others will see it (100 characters at most).', 400 );
		}
		$user  = get_user_by( 'email', $email );
		$again = (bool) $user;
		if ( $user && ! get_user_meta( $user->ID, self::PENDING, true ) ) {
			throw new Error( 'exists', "$email has an account already ({$user->display_name}).", 409 );
		}
		if ( ! $user ) {
			$id = wp_insert_user( array(
				'user_login'   => self::login_for( $email ),
				'user_email'   => $email,
				'display_name' => $name,
				'nickname'     => $name,
				'first_name'   => $name,
				'user_pass'    => wp_generate_password( 32, true, true ),
				'role'         => Roles::MEMBER,
			) );
			if ( is_wp_error( $id ) ) {
				throw new Error( 'invalid', 'Dispatch couldn\'t make the account: ' . $id->get_error_message(), 400 );
			}
			update_user_meta( $id, self::PENDING, 1 );
			$user = get_userdata( $id );
		}
		$key = get_password_reset_key( $user );
		if ( is_wp_error( $key ) ) {
			throw new Error( 'invalid', 'Dispatch couldn\'t make the link: ' . $key->get_error_message(), 500 );
		}
		History::record( $actor, 0, 'user', $user->ID, array( 'invited' => array( null, $email ) ) );
		return array(
			'user'  => $user->user_login,
			'name'  => $user->display_name,
			'email' => $email,
			'link'  => network_site_url( 'wp-login.php?action=rp&key=' . rawurlencode( $key ) . '&login=' . rawurlencode( $user->user_login ), 'login' ),
			'again' => $again,
		);
	}

	/** Their first password set: the invite is taken up, and can't be sent again. */
	public static function taken_up( $user ): void {
		if ( $user instanceof \WP_User ) {
			delete_user_meta( $user->ID, self::PENDING );
		}
	}

	public static function hook(): void {
		add_action( 'after_password_reset', array( self::class, 'taken_up' ) );
	}

	/** A user name from the email's first part, made unique: sarah, sarah2... */
	private static function login_for( string $email ): string {
		$base = sanitize_user( strtolower( strstr( $email, '@', true ) ), true );
		$base = '' === $base ? 'user' : mb_substr( $base, 0, 50 );
		$try  = $base;
		for ( $n = 2; username_exists( $try ); $n++ ) {
			$try = $base . $n;
		}
		return $try;
	}
}
