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
 * A project's kept-current pages: the vision, the architecture, the rules, how to connect to the server, anything.
 * Each has a slug (vision, connect-to-the-site). Every save is kept as a version, with who saved it and a note.
 */
final class Docs {

	/** The doc, current or an older version. */
	public static function get( Actor $actor, string $project_key, string $slug, ?int $version = null ): array {
		$actor->must( Roles::READ, 'read docs' );
		$project = Projects::row( $actor, $project_key );
		$doc     = self::row( (int) $project['id'], self::clean_slug( $slug ), $project['pkey'] );
		if ( null === $version || (int) $doc['version'] === $version ) {
			return self::shape( $doc, $project['pkey'] );
		}
		$old = Db::row( 'SELECT * FROM {doc_versions} WHERE doc_id = %d AND version = %d', $doc['id'], $version );
		if ( ! $old ) {
			throw new Error( 'not_found', "{$project['pkey']} {$doc['slug']} has versions 1 to {$doc['version']}; there's no version $version.", 404 );
		}
		return self::shape( array( 'version' => $old['version'], 'title' => $old['title'], 'body' => $old['body'], 'updated_by_user' => $old['updated_by_user'], 'updated_by_agent' => $old['updated_by_agent'], 'updated_at' => $old['created_at'], 'slug' => $doc['slug'] ), $project['pkey'] );
	}

	/**
	 * Creates the doc or saves a new version of it. $note says what changed (needed once the doc exists). A save that
	 * changes nothing makes no new version.
	 */
	public static function update( Actor $actor, string $project_key, string $slug, string $body, string $note = '', ?string $title = null ): array {
		$actor->must( Roles::WRITE, 'write docs' );
		$slug  = self::clean_slug( $slug );
		$body  = trim( $body );
		$note  = trim( $note );
		if ( '' === $body ) {
			throw new Error( 'invalid', "A doc needs a body. To retire $slug, say so in it.", 400 );
		}

		return Db::transaction( function () use ( $actor, $project_key, $slug, $body, $note, $title ) {
			$project = Projects::row( $actor, $project_key, true );
			$doc     = Db::row( 'SELECT * FROM {docs} WHERE project_id = %d AND slug = %s FOR UPDATE', $project['id'], $slug );
			$title   = self::clean_title( $title ?? ( $doc['title'] ?? self::title_from_slug( $slug ) ) );
			$now     = Db::now();

			if ( ! $doc ) {
				$id = Db::insert( 'docs', array(
					'project_id'       => $project['id'],
					'slug'             => $slug,
					'title'            => $title,
					'body'             => $body,
					'version'          => 1,
					'updated_by_user'  => $actor->user_id,
					'updated_by_agent' => $actor->agent,
					'created_at'       => $now,
					'updated_at'       => $now,
				) );
				self::keep_version( $actor, $id, 1, $title, $body, '' === $note ? 'Created.' : $note, $now );
				History::record( $actor, (int) $project['id'], 'doc', $id, array( 'created' => array( null, $slug ) ), false, $note ?: null );
				return self::get( $actor, $project['pkey'], $slug );
			}
			if ( $doc['body'] === $body && $doc['title'] === $title ) {
				return self::shape( $doc, $project['pkey'] );
			}
			if ( '' === $note ) {
				throw new Error( 'note_required', "Say what changed in {$project['pkey']} $slug (a short note for its history).", 400 );
			}
			$version = (int) $doc['version'] + 1;
			Db::update( 'docs', array( 'title' => $title, 'body' => $body, 'version' => $version, 'updated_by_user' => $actor->user_id, 'updated_by_agent' => $actor->agent, 'updated_at' => $now ), array( 'id' => $doc['id'] ) );
			self::keep_version( $actor, (int) $doc['id'], $version, $title, $body, $note, $now );
			History::record( $actor, (int) $project['id'], 'doc', (int) $doc['id'], array( 'version' => array( (int) $doc['version'], $version ) ), false, $note );
			return self::get( $actor, $project['pkey'], $slug );
		} );
	}

	/** How much of the review checklist comes back with a check-in. */
	const CHECKLIST_LENGTH = 3000;

	/**
	 * The project's review checklist (DSP-33): the section of its rules doc under a heading that starts with "Review"
	 * (any level), up to the next heading as high, cut at CHECKLIST_LENGTH. '' when there is no rules doc or no such
	 * section.
	 */
	public static function review_checklist( int $project_id ): string {
		$body = (string) Db::value( "SELECT body FROM {docs} WHERE project_id = %d AND slug = 'rules'", $project_id );
		if ( ! preg_match( '/^(#{1,6})[ \t]+Review\b[^\n]*\n/mi', $body, $m, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}
		$rest = substr( $body, $m[0][1] + strlen( $m[0][0] ) );
		$end  = preg_match( '/^#{1,' . strlen( $m[1][0] ) . '}[ \t]/m', $rest, $n, PREG_OFFSET_CAPTURE ) ? $n[0][1] : strlen( $rest );
		$text = trim( substr( $rest, 0, $end ) );
		return mb_strlen( $text ) > self::CHECKLIST_LENGTH ? mb_substr( $text, 0, self::CHECKLIST_LENGTH ) . '… (the rest is in the rules doc)' : $text;
	}

	/** The project's docs, without bodies, the vision first. */
	public static function list( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'read docs' );
		$project = Projects::row( $actor, $project_key );
		$rows    = Db::rows( "SELECT id, slug, title, version, updated_by_user, updated_by_agent, updated_at FROM {docs} WHERE project_id = %d ORDER BY slug = 'vision' DESC, slug", $project['id'] );
		return array_map( function ( $r ) use ( $project ) {
			$s = self::shape( $r + array( 'body' => '' ), $project['pkey'] );
			unset( $s['body'] );
			return $s;
		}, $rows );
	}

	/** Every version's number, note, who and when, newest first. */
	public static function versions( Actor $actor, string $project_key, string $slug ): array {
		$actor->must( Roles::READ, 'read docs' );
		$project = Projects::row( $actor, $project_key );
		$doc     = self::row( (int) $project['id'], self::clean_slug( $slug ), $project['pkey'] );
		return array_map(
			fn( $v ) => array( 'version' => (int) $v['version'], 'note' => $v['note'], 'user' => Stories::user_name( (int) $v['updated_by_user'] ), 'agent' => $v['updated_by_agent'], 'at' => Projects::iso( $v['created_at'] ) ),
			Db::rows( 'SELECT version, note, updated_by_user, updated_by_agent, created_at FROM {doc_versions} WHERE doc_id = %d ORDER BY version DESC', $doc['id'] )
		);
	}

	private static function keep_version( Actor $actor, int $doc_id, int $version, string $title, string $body, string $note, string $now ): void {
		Db::insert( 'doc_versions', array(
			'doc_id'           => $doc_id,
			'version'          => $version,
			'title'            => $title,
			'body'             => $body,
			'note'             => $note,
			'updated_by_user'  => $actor->user_id,
			'updated_by_agent' => $actor->agent,
			'created_at'       => $now,
		) );
	}

	private static function row( int $project_id, string $slug, string $pkey ): array {
		$doc = Db::row( 'SELECT * FROM {docs} WHERE project_id = %d AND slug = %s', $project_id, $slug );
		if ( ! $doc ) {
			$have = Db::rows( 'SELECT slug FROM {docs} WHERE project_id = %d ORDER BY slug', $project_id );
			$list = $have ? "Docs in $pkey: " . implode( ', ', array_column( $have, 'slug' ) ) . '.' : "$pkey has no docs yet.";
			throw new Error( 'not_found', "There's no doc \"$slug\" in $pkey. $list Write one with update_doc.", 404 );
		}
		return $doc;
	}

	private static function shape( array $d, string $pkey ): array {
		return array(
			'project'    => $pkey,
			'slug'       => $d['slug'],
			'title'      => $d['title'],
			'body'       => $d['body'],
			'version'    => (int) $d['version'],
			'updated_by' => array( 'user' => Stories::user_name( (int) $d['updated_by_user'] ), 'agent' => $d['updated_by_agent'] ),
			'updated_at' => Projects::iso( $d['updated_at'] ),
		);
	}

	/** Lower case letters, digits and hyphens: vision, connect-to-the-site. Spaces and underscores become hyphens. */
	public static function clean_slug( string $slug ): string {
		$s = trim( preg_replace( '/[\s_]+/', '-', strtolower( trim( $slug ) ) ) ?? '', '-' );
		if ( ! preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $s ) || strlen( $s ) > 100 ) {
			throw new Error( 'invalid', "\"$slug\" can't name a doc: use lower-case words joined by hyphens, like vision or connect-to-the-site.", 400 );
		}
		return $s;
	}

	private static function clean_title( string $title ): string {
		$title = trim( $title );
		if ( '' === $title || mb_strlen( $title ) > 250 ) {
			throw new Error( 'invalid', 'A doc title is 1 to 250 characters.', 400 );
		}
		return $title;
	}

	private static function title_from_slug( string $slug ): string {
		return ucfirst( str_replace( '-', ' ', $slug ) );
	}
}
