<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * A project's session transcripts (DSP-107), kept only when its owner turns them on (projects.transcripts). The
 * Dispatch hook sends each session's at its end, condensed to what was said, scrubbed of secrets on the machine and
 * gzipped, at most MAX_BYTES. They are kept forever (decision on DSP-107), listed on the project's transcripts page and
 * searched there when someone asks; never put into a session.
 */
final class Transcripts {

	/** The most one transcript may take, gzipped: the hook cuts a longer one to fit, and says so in it. */
	const MAX_BYTES = 2000000;

	/** What the hook's scrubber could not have missed: anything like this left in a transcript refuses it. */
	const LEFT_OVER = '/\bsk-ant-[A-Za-z0-9_-]{12}|\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{16}|\bgithub_pat_[A-Za-z0-9_]{16}|\bxox[abprs]-[A-Za-z0-9-]{8}|\bAKIA[0-9A-Z]{12}|-----BEGIN [A-Z ]*PRIVATE KEY-----\s*[A-Za-z0-9+\/=]{20}/';

	/** Turns keeping the project's transcripts on or off: the owner's call. */
	public static function keep( Actor $actor, string $project_key, bool $on ): array {
		return Projects::update( $actor, $project_key, array( 'transcripts' => $on ) );
	}

	/**
	 * Keeps one session's transcript ($gzipped: the gzipped text), or replaces the one kept for the same session (a
	 * resumed session ends again). Refused when the project doesn't keep transcripts, when it is over MAX_BYTES or
	 * not gzip, and when something in it still looks like a secret.
	 */
	public static function store( Actor $actor, string $project_key, string $session, string $gzipped, array $about = array() ): array {
		$actor->must( Roles::WRITE, 'keep transcripts' );
		$project = Projects::row( $actor, $project_key );
		if ( ! (int) $project['transcripts'] ) {
			throw new Error( 'forbidden', "{$project['pkey']} doesn't keep transcripts: only its owner can turn that on, on its transcripts page.", 403 );
		}
		$session = trim( $session );
		if ( '' === $session || ! preg_match( '/^[A-Za-z0-9._-]{1,64}$/', $session ) ) {
			throw new Error( 'invalid', 'A transcript needs its session id.', 400 );
		}
		if ( strlen( $gzipped ) > self::MAX_BYTES ) {
			throw new Error( 'invalid', 'A transcript is at most ' . self::MAX_BYTES . ' bytes gzipped: cut it to fit, saying so.', 413 );
		}
		$text = @gzdecode( $gzipped ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a bad upload is answered below
		if ( false === $text ) {
			throw new Error( 'invalid', 'A transcript is sent gzipped.', 400 );
		}
		if ( preg_match( self::LEFT_OVER, $text ) ) {
			throw new Error( 'invalid', 'Refused: something in this transcript looks like a secret. Nothing was kept.', 422 );
		}
		$stories = array_slice( array_unique( array_filter( array_map( fn( $k ) => strtoupper( trim( (string) $k ) ), (array) ( $about['stories'] ?? array() ) ), fn( $k ) => (bool) preg_match( '/^[A-Z][A-Z0-9]*-\d+$/', $k ) ) ), 0, 20 );
		$now     = Db::now();
		$fields  = array(
			'user_id'      => $actor->user_id,
			'agent'        => mb_substr( $actor->agent, 0, 100 ),
			'stories'      => mb_substr( implode( ',', $stories ), 0, 255 ),
			'started_at'   => self::when( $about['started_at'] ?? null ),
			'ended_at'     => self::when( $about['ended_at'] ?? null ) ?? $now,
			'bytes'        => strlen( $text ),
			'stored_bytes' => strlen( $gzipped ),
			'cut'          => ! empty( $about['cut'] ) ? 1 : 0,
			'body'         => $gzipped,
			'updated_at'   => $now,
		);
		$id = (int) Db::value( 'SELECT id FROM {transcripts} WHERE project_id = %d AND session = %s', $project['id'], $session );
		if ( $id ) {
			Db::update( 'transcripts', $fields, array( 'id' => $id ) );
		} else {
			$id = Db::insert( 'transcripts', $fields + array( 'project_id' => $project['id'], 'session' => $session, 'created_at' => $now ) );
		}
		return self::shape( Db::row( 'SELECT * FROM {transcripts} WHERE id = %d', $id ) );
	}

	/** The project's transcripts, newest first, without their text, and how much they take in all. */
	public static function list( Actor $actor, string $project_key, int $limit = 200 ): array {
		$project = Projects::row( $actor, $project_key );
		$rows    = Db::rows( 'SELECT id, project_id, user_id, agent, session, stories, started_at, ended_at, bytes, stored_bytes, cut FROM {transcripts} WHERE project_id = %d ORDER BY ended_at DESC, id DESC LIMIT %d', $project['id'], max( 1, $limit ) );
		$total   = Db::row( 'SELECT COUNT(*) AS n, COALESCE(SUM(stored_bytes), 0) AS stored FROM {transcripts} WHERE project_id = %d', $project['id'] );
		return array(
			'on'           => (bool) (int) $project['transcripts'],
			'count'        => (int) $total['n'],
			'stored_bytes' => (int) $total['stored'],
			'transcripts'  => array_map( array( self::class, 'shape' ), $rows ),
		);
	}

	/** One transcript with its text. */
	public static function get( Actor $actor, string $project_key, int $id ): array {
		$project = Projects::row( $actor, $project_key );
		$row     = Db::row( 'SELECT * FROM {transcripts} WHERE id = %d AND project_id = %d', $id, $project['id'] );
		if ( ! $row ) {
			throw new Error( 'not_found', "{$project['pkey']} has no transcript $id.", 404 );
		}
		return self::shape( $row ) + array( 'text' => (string) gzdecode( $row['body'] ) );
	}

	/**
	 * The project's transcripts that mention $words (all of them, any case), newest first, each with the lines that
	 * do. Only when someone asks: it reads them one by one.
	 */
	public static function search( Actor $actor, string $project_key, string $words, int $limit = 20 ): array {
		$project = Projects::row( $actor, $project_key );
		$words   = array_values( array_filter( preg_split( '/\s+/u', mb_strtolower( trim( $words ) ) ) ) );
		if ( ! $words ) {
			return array();
		}
		$hits = array();
		foreach ( Db::rows( 'SELECT id FROM {transcripts} WHERE project_id = %d ORDER BY ended_at DESC, id DESC', $project['id'] ) as $r ) {
			$row  = Db::row( 'SELECT * FROM {transcripts} WHERE id = %d', $r['id'] );
			$text = (string) gzdecode( $row['body'] );
			$low  = mb_strtolower( $text );
			foreach ( $words as $w ) {
				if ( ! str_contains( $low, $w ) ) {
					continue 2;
				}
			}
			$lines = array();
			foreach ( preg_split( '/\R/u', $text ) as $line ) {
				if ( str_contains( mb_strtolower( $line ), $words[0] ) ) {
					$lines[] = mb_substr( $line, 0, 300 );
					if ( count( $lines ) >= 3 ) {
						break;
					}
				}
			}
			$hits[] = self::shape( $row ) + array( 'lines' => $lines );
			if ( count( $hits ) >= $limit ) {
				break;
			}
		}
		return $hits;
	}

	private static function when( $iso ): ?string {
		$t = is_string( $iso ) && '' !== $iso ? strtotime( $iso ) : false;
		return false === $t ? null : gmdate( 'Y-m-d H:i:s', $t );
	}

	private static function shape( array $r ): array {
		return array(
			'id'           => (int) $r['id'],
			'session'      => $r['session'],
			'agent'        => $r['agent'],
			'person'       => (string) Stories::user_name( (int) $r['user_id'] ),
			'stories'      => '' !== $r['stories'] ? explode( ',', $r['stories'] ) : array(),
			'started_at'   => Projects::iso( $r['started_at'] ),
			'ended_at'     => Projects::iso( $r['ended_at'] ),
			'bytes'        => (int) $r['bytes'],
			'stored_bytes' => (int) $r['stored_bytes'],
			'cut'          => (bool) (int) $r['cut'],
		);
	}
}
