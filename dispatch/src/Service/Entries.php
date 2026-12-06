<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\History;
use Dispatch\Roles;

/**
 * A story's timeline: comments, work logs, reviews, status and estimate changes. log_work and comment are the
 * public ways to add to it; write() is what the other services use.
 */
final class Entries {

	const KINDS = array( 'comment', 'work', 'review', 'status', 'estimate', 'edit', 'known', 'link' );

	/** Adds one entry to a story's timeline and marks the story as touched. Call inside the caller's transaction. */
	public static function write( Actor $actor, int $story_id, string $kind, string $body ): int {
		$now = Db::now();
		$id  = Db::insert( 'entries', array(
			'story_id'     => $story_id,
			'kind'         => $kind,
			'body'         => $body,
			'author_user'  => $actor->user_id,
			'author_agent' => $actor->agent,
			'created_at'   => $now,
		) );
		Db::update( 'stories', array( 'updated_at' => $now ), array( 'id' => $story_id ) );
		Reviews::close_elsewhere( $actor, $story_id ); // DSP-134
		return (int) $id;
	}

	/**
	 * A work log or comment written by an agent or a person: on the timeline, and in the history so the events feed
	 * (Updates) carries it. The lines other services write only echo a move or a question, which are events already.
	 */
	private static function post( Actor $actor, array $row, string $kind, string $body ): void {
		$id = self::write( $actor, (int) $row['id'], $kind, $body );
		History::record( $actor, (int) $row['project_id'], 'entry', $id, array( 'created' => array( null, $kind ) ) );
	}

	/**
	 * Records work on a story: what was done and what was checked. Keeps the claim fresh when the claimer logs.
	 * (Sessions and tokens are no longer reported here: tokens are measured by the hook, never guessed.)
	 */
	public static function log_work( Actor $actor, string $key, string $body ): array {
		$actor->must( Roles::WRITE, 'log work' );
		$body = self::clean_body( $body, 'Say what you did and what you checked.' );

		return Db::transaction( function () use ( $actor, $key, $body ) {
			$row = Stories::row( $actor, $key, true );
			if ( in_array( $row['status'], array( 'done', 'wontdo' ), true ) ) {
				throw new Error( 'wrong_status', "{$row['pkey']}-{$row['number']} is closed. Reopen it (move it to Ready with a reason) to log more work, or add a comment.", 409 );
			}
			self::post( $actor, $row, 'work', $body );
			self::touch_claim( $actor, $row );
			return Stories::get( $actor, $key );
		} );
	}

	/** A comment on a story, open or closed. */
	public static function comment( Actor $actor, string $key, string $body ): array {
		$actor->must( Roles::WRITE, 'comment' );
		$body = self::clean_body( $body, 'A comment needs some words.' );

		return Db::transaction( function () use ( $actor, $key, $body ) {
			$row = Stories::row( $actor, $key, true );
			self::post( $actor, $row, 'comment', $body );
			self::touch_claim( $actor, $row );
			return Stories::get( $actor, $key );
		} );
	}

	private static function touch_claim( Actor $actor, array $row ): void {
		if ( $row['claimed_by_agent'] === $actor->agent && (int) $row['claimed_by_user'] === $actor->user_id && 'active' === $row['status'] ) {
			Db::update( 'stories', array( 'last_activity_at' => Db::now() ), array( 'id' => $row['id'] ) );
		}
	}

	private static function clean_body( string $body, string $ask ): string {
		$body = trim( $body );
		if ( '' === $body ) {
			throw new Error( 'invalid', $ask, 400 );
		}
		return $body;
	}

	public static function timeline( int $story_id ): array {
		return array_map(
			fn( $e ) => array(
				'kind'  => $e['kind'],
				'body'  => $e['body'],
				'user'  => Stories::user_name( (int) $e['author_user'] ),
				'agent' => $e['author_agent'],
				'at'    => Projects::iso( $e['created_at'] ),
			),
			Db::rows( 'SELECT * FROM {entries} WHERE story_id = %d ORDER BY created_at, id', $story_id )
		);
	}
}
