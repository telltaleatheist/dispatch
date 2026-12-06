<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

/**
 * Agent keys: one ready-to-use key per set of agents, like an API key. Under the hood each is a WordPress
 * application password (hashed by WordPress, revocable, last use recorded), tagged with Dispatch's app id so
 * Dispatch lists only its own. The key an agent sends is base64 of "user:password", the value that goes after
 * "Authorization: Basic". It is shown once, when made, and never stored readable.
 */
final class AgentKeys {

	/** Marks the application passwords Dispatch made. */
	const APP_ID = '8692c8f1-60ce-417f-9ed1-3f673a181b48';

	/**
	 * Makes a key for $user_id and returns it with its record: ['key' => ..., 'uuid' => ..., 'name' => ...]. The name is
	 * also the agent name of a session that sends none (DSP-55).
	 */
	public static function generate( int $user_id, string $name ): array {
		$name = self::clean_name( $user_id, $name );
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			throw new Error( 'not_found', 'That user no longer exists.', 404 );
		}
		// Slashed, because WordPress saves the key's record with update_user_meta, which takes slashes out: so a name
		// like "back\slash" is stored as written (DSP-56).
		$made = \WP_Application_Passwords::create_new_application_password( $user_id, array( 'name' => wp_slash( $name ), 'app_id' => self::APP_ID ) );
		if ( is_wp_error( $made ) ) {
			throw new Error( 'database', "WordPress couldn't make the key: " . $made->get_error_message(), 500 );
		}
		[ $password, $item ] = $made;
		return array(
			'key'  => base64_encode( $user->user_login . ':' . $password ),
			'uuid' => $item['uuid'],
			'name' => $name,
		);
	}

	/** The user's Dispatch keys, newest first: name, uuid, created and last used (Unix times or null). */
	public static function list( int $user_id ): array {
		$keys = array_values( array_filter(
			\WP_Application_Passwords::get_user_application_passwords( $user_id ),
			fn( $p ) => self::APP_ID === ( $p['app_id'] ?? '' )
		) );
		usort( $keys, fn( $a, $b ) => $b['created'] <=> $a['created'] );
		return array_map( fn( $p ) => array(
			'uuid'      => $p['uuid'],
			'name'      => $p['name'],
			'created'   => (int) $p['created'],
			'last_used' => $p['last_used'] ? (int) $p['last_used'] : null,
		), $keys );
	}

	/**
	 * Renames one of the user's Dispatch keys, with WordPress's own update for application passwords (DSP-73). Agents
	 * that send no name of their own go by the new name from their next call; the stories' history keeps the name
	 * they had then.
	 */
	public static function rename( int $user_id, string $uuid, string $name ): string {
		$mine = array_column( self::list( $user_id ), 'name', 'uuid' );
		if ( ! isset( $mine[ $uuid ] ) ) {
			throw new Error( 'not_found', 'There is no such Dispatch key on your account; it may have been revoked.', 404 );
		}
		$name = self::clean_name( $user_id, $name, $uuid );
		if ( $name === $mine[ $uuid ] ) {
			return $name;
		}
		// Slashed for update_user_meta, as in generate().
		$done = \WP_Application_Passwords::update_application_password( $user_id, $uuid, array( 'name' => wp_slash( $name ) ) );
		if ( is_wp_error( $done ) ) {
			throw new Error( 'database', "WordPress couldn't rename the key: " . $done->get_error_message(), 500 );
		}
		return $name;
	}

	/** A key's name, cleaned and checked: not empty, at most 100 characters, and not another of the user's keys' names. */
	private static function clean_name( int $user_id, string $name, string $except_uuid = '' ): string {
		$name = trim( sanitize_text_field( $name ) );
		if ( '' === $name ) {
			throw new Error( 'invalid', 'Name the key after the computer it\'s for, like "Sarah\'s laptop": agents that don\'t give their own name go by it.', 400 );
		}
		if ( mb_strlen( $name ) > 100 ) {
			throw new Error( 'invalid', 'Keep the key name to 100 characters.', 400 );
		}
		foreach ( self::list( $user_id ) as $k ) {
			if ( $k['uuid'] !== $except_uuid && 0 === strcasecmp( $k['name'], $name ) ) {
				throw new Error( 'invalid', "You already have a key named \"$name\". Pick another name, or revoke that one first.", 409 );
			}
		}
		return $name;
	}

	/** Revokes one of the user's Dispatch keys. Agents using it are refused from the next call. */
	public static function revoke( int $user_id, string $uuid ): void {
		$mine = array_column( self::list( $user_id ), 'name', 'uuid' );
		if ( ! isset( $mine[ $uuid ] ) ) {
			throw new Error( 'not_found', 'There is no such Dispatch key on your account; it may already be revoked.', 404 );
		}
		$done = \WP_Application_Passwords::delete_application_password( $user_id, $uuid );
		if ( is_wp_error( $done ) ) {
			throw new Error( 'database', "WordPress couldn't revoke the key: " . $done->get_error_message(), 500 );
		}
	}
}
