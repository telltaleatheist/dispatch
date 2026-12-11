<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * Friends (DSP-230, decision 611): two people on one site who see each other's shared projects, read only, and whose
 * agents do too. One asks by email on the website; if the address is a Dispatch user's, that person is asked (in a
 * notice on every page, never by email), otherwise nothing happens, and the one asking is told the same either way,
 * so no one learns who has an account. Accepting makes them friends both ways; rejecting drops the request quietly.
 * Either one can end it. Projects::can_see reads friends() for who sees a shared project.
 */
final class Friends {

	/** What the one asking is told, whether or not the address belongs to anyone. */
	const SENT = 'Request sent. If that address belongs to someone on this site, they will see it next time they open Dispatch.';

	/** Friends' user ids, by user id, for this request: visibility asks for them on every project lookup. */
	private static array $memo = array();

	/** Asks the person with this email to be friends, or quietly does nothing; the answer is always SENT. */
	public static function ask( Actor $actor, string $email ): array {
		$actor->must( Roles::READ, 'ask for friends' );
		$email = trim( $email );
		if ( ! is_email( $email ) ) {
			throw new Error( 'invalid', 'That isn\'t an email address.', 400 );
		}
		$user = get_user_by( 'email', $email );
		if ( $user && $user->ID !== $actor->user_id && user_can( $user, Roles::READ ) ) {
			Db::transaction( function () use ( $actor, $user ) {
				$pair = self::pair( $actor->user_id, $user->ID );
				if ( ! $pair ) {
					Db::insert( 'friends', array( 'from_user' => $actor->user_id, 'to_user' => $user->ID, 'status' => 'pending', 'asked_at' => Db::now() ) );
				} elseif ( 'pending' === $pair['status'] && (int) $pair['to_user'] === $actor->user_id ) {
					self::accept( (int) $pair['id'] ); // they had asked first: both want it
				}
			} );
			self::$memo = array();
		}
		return array( 'sent' => true, 'message' => self::SENT );
	}

	/** Accepts ($yes) or rejects a request made to this person. */
	public static function answer( Actor $actor, int $id, bool $yes ): array {
		$actor->must( Roles::READ, 'answer friend requests' );
		$row = Db::row( "SELECT * FROM {friends} WHERE id = %d AND to_user = %d AND status = 'pending'", $id, $actor->user_id );
		if ( ! $row ) {
			throw new Error( 'not_found', 'That request isn\'t waiting for you any more.', 404 );
		}
		$name = Stories::user_name( (int) $row['from_user'] );
		if ( $yes ) {
			self::accept( $id );
		} else {
			Db::delete( 'friends', array( 'id' => $id ) );
		}
		self::$memo = array();
		return array( 'friend' => $name, 'friends' => $yes, 'message' => $yes ? "You and $name are friends: you see each other's shared projects, read only." : "You turned down $name's request." );
	}

	/** Ends a friendship (or a request this person made) with another person, by user id: each stops seeing the other's projects. */
	public static function end( Actor $actor, int $user_id ): array {
		$actor->must( Roles::READ, 'end friendships' );
		$pair = self::pair( $actor->user_id, $user_id );
		if ( ! $pair || ( 'pending' === $pair['status'] && (int) $pair['from_user'] !== $actor->user_id ) ) {
			throw new Error( 'not_found', 'You aren\'t friends with them.', 404 );
		}
		Db::delete( 'friends', array( 'id' => (int) $pair['id'] ) );
		self::$memo = array();
		$name = Stories::user_name( $user_id );
		return array( 'friend' => $name, 'friends' => false, 'message' => "You and $name aren't friends any more." );
	}

	/**
	 * Requests waiting for this person's answer, oldest first: id, who asked (their name and email, so a display name
	 * alone never stands for who it is) and when. The one asked already gave out nothing: the asker typed their address.
	 */
	public static function asked( Actor $actor ): array {
		return array_map(
			fn( $r ) => array( 'id' => (int) $r['id'], 'from' => Stories::user_name( (int) $r['from_user'] ), 'email' => (string) ( get_userdata( (int) $r['from_user'] )->user_email ?? '' ), 'asked_at' => Projects::iso( $r['asked_at'] ) ),
			Db::rows( "SELECT * FROM {friends} WHERE to_user = %d AND status = 'pending' ORDER BY id", $actor->user_id )
		);
	}

	/** This person's friends, by name: user id, name and since when. */
	public static function of( Actor $actor ): array {
		$out = array();
		foreach ( Db::rows( "SELECT * FROM {friends} WHERE status = 'friends' AND ( from_user = %d OR to_user = %d )", $actor->user_id, $actor->user_id ) as $r ) {
			$other = (int) $r['from_user'] === $actor->user_id ? (int) $r['to_user'] : (int) $r['from_user'];
			$out[] = array( 'user_id' => $other, 'name' => Stories::user_name( $other ), 'since' => Projects::iso( $r['answered_at'] ) );
		}
		usort( $out, fn( $a, $b ) => strcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/** The user ids of this user's friends. */
	public static function ids( int $user_id ): array {
		if ( ! isset( self::$memo[ $user_id ] ) ) {
			self::$memo[ $user_id ] = array_map( 'intval', array_column( Db::rows(
				"SELECT IF(from_user = %d, to_user, from_user) friend FROM {friends} WHERE status = 'friends' AND ( from_user = %d OR to_user = %d )",
				$user_id, $user_id, $user_id
			), 'friend' ) );
		}
		return self::$memo[ $user_id ];
	}

	/** Whether two people are friends. */
	public static function are( int $a, int $b ): bool {
		return in_array( $b, self::ids( $a ), true );
	}

	private static function pair( int $a, int $b ): ?array {
		return Db::row( 'SELECT * FROM {friends} WHERE ( from_user = %d AND to_user = %d ) OR ( from_user = %d AND to_user = %d )', $a, $b, $b, $a ) ?: null;
	}

	private static function accept( int $id ): void {
		Db::update( 'friends', array( 'status' => 'friends', 'answered_at' => Db::now() ), array( 'id' => $id ) );
	}
}
