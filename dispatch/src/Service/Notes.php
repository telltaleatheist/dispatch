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
 * Notes: quick dated records anyone adds at any time ("rotated the GitHub token; the new one lives in ..."). The
 * place for what an agent wants written down but has no other home for. Optionally about one story; tags help
 * search. Notes are kept as written; a correction is a new note, which can replace the old one (DSP-106): the old
 * one stays, marked replaced and linked both ways, still found by search and shown on the notes page, but out of the
 * briefing.
 */
final class Notes {

	/** How many of the closest existing notes and decisions an added one's answer lists, for the agent to spot a clash. */
	const CLOSEST = 3;

	/**
	 * Adds a note (a decision is a note tagged DECISION). $replaces names an earlier note or decision in the same
	 * project that this one replaces. The answer lists the CLOSEST existing notes and decisions by Dispatch's own
	 * search, so the agent can see a clash and put it to the person; nothing is refused for it.
	 */
	public static function add( Actor $actor, string $project_key, string $title, string $body, $tags = '', ?string $story_key = null, ?int $replaces = null ): array {
		$actor->must( Roles::WRITE, 'add notes' );
		$title = trim( preg_replace( '/\s+/u', ' ', $title ) ?? '' );
		$body  = trim( $body );
		if ( '' === $title || mb_strlen( $title ) > 250 ) {
			throw new Error( 'invalid', 'A note needs a title of 1 to 250 characters: one line saying what it is about.', 400 );
		}
		if ( '' === $body ) {
			throw new Error( 'invalid', 'A note needs a body: what to remember.', 400 );
		}
		$tags = self::clean_tags( $tags );

		$note = Db::transaction( function () use ( $actor, $project_key, $title, $body, $tags, $story_key, $replaces ) {
			$project  = Projects::row( $actor, $project_key );
			$old      = $replaces ? self::replaceable( $actor, $project, $replaces ) : null;
			$story_id = null;
			if ( null !== $story_key && '' !== trim( $story_key ) ) {
				$story = Stories::row( $actor, $story_key );
				if ( (int) $story['project_id'] !== (int) $project['id'] ) {
					throw new Error( 'invalid', "{$story['pkey']}-{$story['number']} belongs to {$story['pkey']}, not {$project['pkey']}.", 400 );
				}
				$story_id = (int) $story['id'];
			}
			$id = Db::insert( 'notes', array(
				'project_id'   => $project['id'],
				'story_id'     => $story_id,
				'title'        => $title,
				'body'         => $body,
				'tags'         => $tags,
				'author_user'  => $actor->user_id,
				'author_agent' => $actor->agent,
				'created_at'   => Db::now(),
			) );
			History::record( $actor, (int) $project['id'], 'note', $id, array( 'created' => array( null, $title ) ) );
			if ( $old ) {
				Db::update( 'notes', array( 'replaced_by' => $id ), array( 'id' => $old['id'] ) );
				History::record( $actor, (int) $project['id'], 'note', (int) $old['id'], array( 'replaced_by' => array( null, $id ) ) );
			}
			return self::get( $actor, $id );
		} );
		return $note + array( 'closest' => self::closest( $actor, $note ) );
	}

	/** The note $id may be replaced from $project: it is there, and nothing has replaced it yet. */
	private static function replaceable( Actor $actor, array $project, int $id ): array {
		$old = Db::row( 'SELECT * FROM {notes} WHERE id = %d FOR UPDATE', $id );
		if ( ! $old || (int) $old['project_id'] !== (int) $project['id'] ) {
			throw new Error( 'not_found', "{$project['pkey']} has no note $id to replace.", 404 );
		}
		if ( $old['replaced_by'] ) {
			throw new Error( 'invalid', "Note $id was already replaced by note {$old['replaced_by']}. Replace the newest one: {$old['replaced_by']}, or whatever replaced it (get_doc with note says).", 409 );
		}
		return $old;
	}

	/**
	 * The CLOSEST notes and decisions to $note that are still current, best first, by the project's search on its title
	 * and the start of its body: titles only, for the agent to read with get_doc(note) when one looks like a clash.
	 */
	public static function closest( Actor $actor, array $note ): array {
		$query = $note['title'] . ' ' . Search::snippet( $note['body'], '', 200 );
		$out   = array();
		foreach ( Search::run( $actor, $note['project'], $query, array( 'note' ), 2 * self::CLOSEST + 2, false ) as $hit ) {
			if ( $hit['ref'] === $note['id'] || $hit['ref'] === $note['replaces'] || null !== $hit['replaced_by'] ) {
				continue;
			}
			$out[] = array( 'id' => $hit['ref'], 'title' => $hit['title'], 'decision' => $hit['decision'] );
			if ( count( $out ) === self::CLOSEST ) {
				break;
			}
		}
		return $out;
	}

	public static function get( Actor $actor, int $id ): array {
		$actor->must( Roles::READ, 'read notes' );
		$row = Db::row( 'SELECT n.*, p.pkey, p.private, p.created_by_user, p.id AS pid FROM {notes} n JOIN {projects} p ON p.id = n.project_id WHERE n.id = %d', $id );
		// A note in a project the actor can't see is no note to them (DSP-59).
		if ( ! $row || ! Projects::can_see( $actor, array( 'id' => $row['pid'], 'private' => $row['private'], 'created_by_user' => $row['created_by_user'] ) ) ) {
			throw new Error( 'not_found', "There's no note $id.", 404 );
		}
		return self::shape( $row );
	}

	/** The tag that makes a note a decision (record_decision adds it). */
	const DECISION = 'decision';

	/**
	 * The newest notes in a project. With $tag, only notes carrying that tag; with $without, none carrying it. With
	 * $current, none that another has replaced (the briefing's view).
	 */
	public static function recent( Actor $actor, string $project_key, int $limit = 10, ?string $tag = null, ?string $without = null, bool $current = false ): array {
		$actor->must( Roles::READ, 'read notes' );
		$project = Projects::row( $actor, $project_key );
		$limit   = max( 1, min( 100, $limit ) );
		$where   = 'n.project_id = %d' . ( $current ? ' AND n.replaced_by IS NULL' : '' );
		$args    = array( $project['id'] );
		global $wpdb;
		// Tags are stored as "deploy, github"; wrapping in ", " matches a whole tag only.
		foreach ( array( 'LIKE' => $tag, 'NOT LIKE' => $without ) as $op => $t ) {
			if ( null !== $t ) {
				$where .= " AND CONCAT(', ', n.tags, ', ') $op %s";
				$args[] = '%, ' . $wpdb->esc_like( strtolower( $t ) ) . ', %';
			}
		}
		return array_map( array( self::class, 'shape' ), Db::rows( "SELECT n.*, p.pkey FROM {notes} n JOIN {projects} p ON p.id = n.project_id WHERE $where ORDER BY n.created_at DESC, n.id DESC LIMIT $limit", ...$args ) );
	}

	public static function shape( array $n ): array {
		$story = $n['story_id'] ? Db::value( 'SELECT number FROM {stories} WHERE id = %d', $n['story_id'] ) : null;
		return array(
			'id'      => (int) $n['id'],
			'project' => $n['pkey'],
			'story'   => $story ? $n['pkey'] . '-' . $story : null,
			'title'   => $n['title'],
			'body'    => $n['body'],
			'tags'    => '' === $n['tags'] ? array() : explode( ', ', $n['tags'] ),
			'user'    => Stories::user_name( (int) $n['author_user'] ),
			'agent'   => $n['author_agent'],
			'at'      => Projects::iso( $n['created_at'] ),
			// The newer note that replaces this one, and the older one this replaces (DSP-106); null when none.
			'replaced_by' => $n['replaced_by'] ? (int) $n['replaced_by'] : null,
			'replaces'    => ( $r = Db::value( 'SELECT id FROM {notes} WHERE replaced_by = %d', $n['id'] ) ) ? (int) $r : null,
		);
	}

	/** "Deploy, GitHub token,deploy" or a list becomes "deploy, github token". */
	public static function clean_tags( $tags ): string {
		$list = is_array( $tags ) ? $tags : explode( ',', (string) $tags );
		$out  = array();
		foreach ( $list as $t ) {
			$t = trim( preg_replace( '/\s+/u', ' ', mb_strtolower( (string) $t ) ) ?? '' );
			if ( '' !== $t ) {
				$out[ $t ] = $t;
			}
		}
		$joined = implode( ', ', $out );
		if ( mb_strlen( $joined ) > 250 ) {
			throw new Error( 'invalid', 'Too many tags: keep them under 250 characters together.', 400 );
		}
		return $joined;
	}
}
