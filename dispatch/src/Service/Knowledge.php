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
 * What we know about a story (DSP-25): one summary kept current, the cause, the files and functions, what was tried,
 * the traps, so the next agent reads the picture rather than the whole timeline. Every version is kept, with who
 * saved it and a note; the timeline gets one line per version.
 */
final class Knowledge {

	/**
	 * Saves a new version of what we know. $note says what changed (needed once there is one). A save that changes
	 * nothing makes no version.
	 */
	public static function update( Actor $actor, string $key, string $body, string $note = '' ): array {
		$actor->must( Roles::WRITE, 'write what we know' );
		$body = trim( $body );
		$note = trim( $note );
		if ( '' === $body ) {
			throw new Error( 'invalid', 'Say what is known: the cause, the files and functions, what was tried, the traps.', 400 );
		}

		return Db::transaction( function () use ( $actor, $key, $body, $note ) {
			$row = Stories::row( $actor, $key, true );
			$ref = "{$row['pkey']}-{$row['number']}";
			if ( (string) $row['known'] === $body ) {
				return Stories::get( $actor, $ref );
			}
			$version = (int) $row['known_version'] + 1;
			if ( '' === $note ) {
				if ( $version > 1 ) {
					throw new Error( 'note_required', "Say what changed in what we know about $ref (a short note for its history).", 400 );
				}
				$note = 'First written.';
			}
			$now = Db::now();
			Db::insert( 'known_versions', array(
				'story_id'         => $row['id'],
				'version'          => $version,
				'body'             => $body,
				'note'             => $note,
				'updated_by_user'  => $actor->user_id,
				'updated_by_agent' => $actor->agent,
				'created_at'       => $now,
			) );
			Db::update( 'stories', array( 'known' => $body, 'known_version' => $version, 'known_at' => $now ), array( 'id' => $row['id'] ) );
			$entry = Entries::write( $actor, (int) $row['id'], 'known', "What we know, version $version: $note" );
			History::record( $actor, (int) $row['project_id'], 'entry', $entry, array( 'created' => array( null, 'known' ) ) );
			if ( $row['claimed_by_agent'] === $actor->agent && (int) $row['claimed_by_user'] === $actor->user_id && 'active' === $row['status'] ) {
				Db::update( 'stories', array( 'last_activity_at' => $now ), array( 'id' => $row['id'] ) );
			}
			return Stories::get( $actor, $ref );
		} );
	}

	/** Every version of what we know about a story, newest first, with its text. */
	public static function versions( Actor $actor, string $key ): array {
		$actor->must( Roles::READ, 'see stories' );
		$row = Stories::row( $actor, $key );
		return array_map(
			fn( $v ) => array(
				'version' => (int) $v['version'],
				'body'    => $v['body'],
				'note'    => $v['note'],
				'by'      => array( 'user' => Stories::user_name( (int) $v['updated_by_user'] ), 'agent' => $v['updated_by_agent'] ),
				'at'      => Projects::iso( $v['created_at'] ),
			),
			Db::rows( 'SELECT * FROM {known_versions} WHERE story_id = %d ORDER BY version DESC', $row['id'] )
		);
	}
}
