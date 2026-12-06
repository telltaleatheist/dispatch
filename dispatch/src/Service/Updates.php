<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * The events feed: what changed in a project, in order, from a cursor (DSP-23).
 *
 * Every event is a row of the history table, whose id only ever grows, so the cursor is a plain number: pass back the
 * one you were given and you get exactly what came after it, nothing missed and nothing twice, even after a dropped
 * connection. Only rows older than SETTLE_SECONDS are served, so a write still being committed can't be skipped by a
 * later one that committed first. Comments and work logs reach the feed through the history row log_work and comment
 * write for them; the timeline lines that only echo a move or a question are left out, since the move or the
 * question is already an event.
 */
final class Updates {

	const SETTLE_SECONDS = 3;
	const LIMIT          = 50;
	const MAX_LIMIT      = 200;
	const BATCH          = 500;
	const MAX_SCANNED    = 5000;

	/** Every kind of event, in the order a story usually meets them. */
	const KINDS = array(
		'added', 'triaged', 'assigned', 'unassigned', 'checked_out', 'work_logged', 'comment', 'paused', 'handed_back', 'ready_for_review',
		'sent_back', 'done', 'blocked', 'unblocked', 'wont_do', 'reopened', 'question_asked', 'question_answered',
		'question_withdrawn', 'story_edited', 'doc_updated', 'note_added', 'decision_recorded', 'moved', 'idea_added', 'idea_decided',
		'download_asked', 'downloaded', 'download_closed',
	);

	/**
	 * Another history row written by the same edit_story call as h: the same story, user, second and note. An edit
	 * that rewrites both the title and the body writes a row for each; the feed makes one event of them (DSP-53).
	 */
	const SAME_EDIT = "SELECT 1 FROM {history} e WHERE e.object_type = 'story' AND e.object_id = h.object_id
		AND e.created_at = h.created_at AND e.user_id = h.user_id AND e.note <=> h.note AND e.field = ";

	/**
	 * The history rows that can be events. Everything else (the order, the claim fields, tokens) is skipped. A title or
	 * body row is a rewrite only with a note: edit_story requires one, while making and triaging a story write none.
	 */
	const RELEVANT = "( ( h.object_type = 'story' AND h.field IN ('created','status') )
		OR ( h.object_type = 'story' AND h.field = 'assigned_agent' )
		OR ( h.object_type = 'story' AND h.field = 'title' AND h.note IS NOT NULL )
		OR ( h.object_type = 'story' AND h.field = 'body' AND h.note IS NOT NULL AND NOT EXISTS ( " . self::SAME_EDIT . "'title' ) )
		OR ( h.object_type = 'question' AND h.field IN ('asked','status') )
		OR ( h.object_type = 'entry' AND h.field = 'created' )
		OR ( h.object_type = 'doc' AND h.field IN ('created','version') )
		OR ( h.object_type = 'note' AND h.field = 'created' )
		OR ( h.object_type = 'idea' AND h.field IN ('created','state') ) )";

	/**
	 * Events after $since, oldest first. With no $since, the latest $limit events (oldest first) and the cursor to go
	 * on from. Filters: kinds (any of KINDS), agent (events by that agent), story (that story's events, its questions
	 * and comments included).
	 */
	public static function get( Actor $actor, string $project_key, ?int $since = null, array $kinds = array(), ?string $agent = null, ?string $story = null, ?int $limit = null ): array {
		$actor->must( Roles::READ, 'see updates' );
		$project = Projects::row( $actor, $project_key );
		$limit   = max( 1, min( self::MAX_LIMIT, $limit ?? self::LIMIT ) );
		$kinds   = array_values( array_unique( array_map( fn( $k ) => strtolower( trim( (string) $k ) ), $kinds ) ) );
		$unknown = array_diff( $kinds, self::KINDS );
		if ( $unknown ) {
			throw new Error( 'invalid', 'Unknown kind ' . implode( ', ', $unknown ) . '. Kinds: ' . implode( ', ', self::KINDS ) . '.', 400 );
		}
		if ( null !== $since && $since < 0 ) {
			throw new Error( 'invalid', 'since is a cursor from an earlier call (0 for the very start).', 400 );
		}
		$story_id = null;
		if ( null !== $story && '' !== trim( $story ) ) {
			$row = Stories::row( $actor, $story );
			if ( (int) $row['project_id'] !== (int) $project['id'] ) {
				throw new Error( 'invalid', strtoupper( trim( $story ) ) . " isn't in {$project['pkey']}.", 400 );
			}
			$story_id = (int) $row['id'];
		}
		$agent   = null === $agent || '' === trim( $agent ) ? null : trim( $agent );
		$settled = gmdate( 'Y-m-d H:i:s', time() - (int) apply_filters( 'dispatch_updates_settle_seconds', self::SETTLE_SECONDS ) );
		$top     = (int) Db::value( 'SELECT COALESCE(MAX(id), 0) FROM {history} WHERE created_at <= %s', $settled );

		$keep = function ( array $e ) use ( $kinds, $story_id ): bool {
			return ( ! $kinds || in_array( $e['kind'], $kinds, true ) ) && ( null === $story_id || $e['story_id'] === $story_id );
		};

		$events  = array();
		$scanned = 0;
		if ( null === $since ) {
			// The latest events, read backwards; the cursor is the newest settled row, so the next call goes on from now.
			$before = $top + 1;
			while ( count( $events ) < $limit && $scanned < self::MAX_SCANNED ) {
				$rows = self::rows( (int) $project['id'], 'h.id < %d', $before, $agent, 'DESC' );
				if ( ! $rows ) {
					break;
				}
				$scanned += count( $rows );
				foreach ( self::events( $rows ) as $e ) {
					if ( $keep( $e ) && count( $events ) < $limit ) {
						$events[] = $e;
					}
				}
				$before = (int) end( $rows )['id'];
			}
			return self::result( $project, array_reverse( $events ), $top, false );
		}

		$after = $since;
		while ( $scanned < self::MAX_SCANNED ) {
			$rows = self::rows( (int) $project['id'], 'h.id > %d', $after, $agent, 'ASC', $top );
			if ( ! $rows ) {
				$after = max( $after, $top ); // nothing left: skip past the rows that aren't events too
				break;
			}
			$scanned += count( $rows );
			foreach ( self::events( $rows ) as $e ) {
				if ( $keep( $e ) ) {
					$events[] = $e;
					if ( count( $events ) === $limit ) {
						return self::result( $project, $events, $e['id'], true );
					}
				}
			}
			$after = (int) end( $rows )['id'];
		}
		return self::result( $project, $events, $after, $scanned >= self::MAX_SCANNED && $after < $top );
	}

	private static function result( array $project, array $events, int $cursor, bool $more ): array {
		return array(
			'project' => $project['pkey'],
			'events'  => array_map( function ( $e ) {
				unset( $e['story_id'], $e['user_id'] );
				return $e;
			}, $events ),
			'cursor'  => $cursor,
			'more'    => $more,
		);
	}

	/**
	 * Every project's events after history row $after, up to the newest settled row, oldest first, with each event's
	 * story_id and user_id; and the cursor to go on from. For the server's own jobs (the email alerts, DSP-36), not for a
	 * caller: it checks no one's access.
	 */
	public static function all_after( int $after ): array {
		$settled = gmdate( 'Y-m-d H:i:s', time() - (int) apply_filters( 'dispatch_updates_settle_seconds', self::SETTLE_SECONDS ) );
		$top     = (int) Db::value( 'SELECT COALESCE(MAX(id), 0) FROM {history} WHERE created_at <= %s', $settled );
		$events  = array();
		$scanned = 0;
		while ( $scanned < self::MAX_SCANNED ) {
			$rows = self::rows( null, 'h.id > %d', $after, null, 'ASC', $top );
			if ( ! $rows ) {
				$after = max( $after, $top );
				break;
			}
			$scanned += count( $rows );
			array_push( $events, ...self::events( $rows ) );
			$after = (int) end( $rows )['id'];
		}
		return array( 'events' => $events, 'cursor' => $after );
	}

	/** One batch of relevant history rows: one project's, or every project's for a null $project_id. */
	private static function rows( ?int $project_id, string $from, int $edge, ?string $agent, string $dir, ?int $top = null ): array {
		$where = null === $project_id ? array( $from, self::RELEVANT ) : array( 'h.project_id = %d', $from, self::RELEVANT );
		$args  = null === $project_id ? array( $edge ) : array( $project_id, $edge );
		if ( null !== $top ) {
			$where[] = 'h.id <= %d';
			$args[]  = $top;
		}
		if ( null !== $agent ) {
			$where[] = 'h.agent = %s';
			$args[]  = $agent;
		}
		return Db::rows( 'SELECT h.* FROM {history} h WHERE ' . implode( ' AND ', $where ) . " ORDER BY h.id $dir LIMIT " . self::BATCH, ...$args );
	}

	/** History rows to events, in the same order; a row whose record is gone is dropped. */
	private static function events( array $rows ): array {
		$ids = array( 'story' => array(), 'question' => array(), 'entry' => array(), 'doc' => array(), 'note' => array(), 'idea' => array() );
		foreach ( $rows as $r ) {
			$ids[ $r['object_type'] ][] = (int) $r['object_id'];
		}
		$entries   = self::by_id( 'entries', $ids['entry'], 'id, story_id, kind, body' );
		$questions = self::by_id( 'questions', $ids['question'], 'id, story_id, question, answer, kind, what' );
		$docs      = self::by_id( 'docs', $ids['doc'], 'id, slug, title' );
		$notes     = self::by_id( 'notes', $ids['note'], 'id, story_id, title, tags' );
		$ideas     = self::by_id( 'ideas', $ids['idea'], 'id, number, title' );
		$story_ids = $ids['story'];
		foreach ( array( $entries, $questions, $notes ) as $set ) {
			foreach ( $set as $x ) {
				if ( $x['story_id'] ) {
					$story_ids[] = (int) $x['story_id'];
				}
			}
		}
		$stories = self::by_id( 'stories', $story_ids, 'id, number, title, (SELECT pkey FROM {projects} p WHERE p.id = project_id) AS pkey' );

		$out = array();
		foreach ( $rows as $r ) {
			$id       = (int) $r['object_id'];
			$story_id = null;
			$text     = $r['note'];
			$from     = null;
			$to       = null;
			$subject  = null;
			$title    = null;
			switch ( $r['object_type'] ) {
				case 'story':
					$story_id = $id;
					if ( 'created' === $r['field'] ) {
						$kind = 'added';
						$text = null;
					} elseif ( 'assigned_agent' === $r['field'] ) {
						// Handed to an agent, or freed (DSP-28): from and to are the agents, the note is the text.
						$kind = null === $r['new_value'] ? 'unassigned' : 'assigned';
						$from = $r['old_value'];
						$to   = $r['new_value'];
					} elseif ( in_array( $r['field'], array( 'title', 'body' ), true ) ) {
						// A rewrite (edit_story): what changed, the old and new title, and the note as its text.
						$kind    = 'story_edited';
						$both    = 'title' === $r['field'] && Db::value( 'SELECT EXISTS ( ' . self::SAME_EDIT . "'body' ) FROM {history} h WHERE h.id = %d", (int) $r['id'] );
						$subject = $both ? 'title and body' : $r['field'];
						if ( 'title' === $r['field'] ) {
							$from = $r['old_value'];
							$to   = $r['new_value'];
						}
					} else {
						$from = $r['old_value'];
						$to   = $r['new_value'];
						$kind = self::move_kind( (string) $from, (string) $to );
					}
					break;
				case 'question':
					$q = $questions[ $id ] ?? null;
					if ( ! $q ) {
						continue 2;
					}
					$story_id = (int) $q['story_id'];
					$subject  = 'Q' . $id;
					if ( 'download' === $q['kind'] ) { // DSP-159: asked, downloaded, or closed without it (won't get, withdrawn)
						$kind = 'asked' === $r['field'] ? 'download_asked' : ( 'downloaded' === $r['new_value'] ? 'downloaded' : 'download_closed' );
						$text = 'download_asked' === $kind ? $q['what'] : $q['what'] . ': ' . $q['answer'];
						break;
					}
					if ( 'asked' === $r['field'] ) {
						$kind = 'question_asked';
						$text = $q['question'];
					} else {
						$kind = 'withdrawn' === $r['new_value'] ? 'question_withdrawn' : 'question_answered';
						$text = 'question_answered' === $kind ? $q['answer'] : $q['question'];
					}
					break;
				case 'entry':
					$en = $entries[ $id ] ?? null;
					if ( ! $en ) {
						continue 2;
					}
					$story_id = (int) $en['story_id'];
					$kind     = 'work' === $en['kind'] ? 'work_logged' : 'comment';
					$text     = $en['body'];
					break;
				case 'doc':
					$d       = $docs[ $id ] ?? null;
					$kind    = 'doc_updated';
					$subject = $d ? $d['slug'] : null;
					$text    = $r['note'] ?: ( $d ? $d['title'] : null );
					break;
				case 'note':
					$n        = $notes[ $id ] ?? null;
					$story_id = $n && $n['story_id'] ? (int) $n['story_id'] : null;
					$kind     = $n && in_array( Notes::DECISION, explode( ', ', $n['tags'] ), true ) ? 'decision_recorded' : 'note_added';
					$text     = $n ? $n['title'] : $r['new_value'];
					$subject  = 'note ' . $id;
					break;
				case 'idea':
					// An idea added, or a choice on it (DSP-153): subject "idea N", the idea's title as title, and for a
					// choice, the states it went from and to, with the person's note as its text.
					$idea    = $ideas[ $id ] ?? null;
					$subject = $idea ? 'idea ' . $idea['number'] : null;
					$title   = $idea ? $idea['title'] : $r['new_value'];
					if ( 'created' === $r['field'] ) {
						$kind = 'idea_added';
						$text = null;
					} else {
						$kind = 'idea_decided';
						$from = $r['old_value'];
						$to   = $r['new_value'];
					}
					break;
				default:
					continue 2;
			}
			$s     = null === $story_id ? null : ( $stories[ $story_id ] ?? null );
			$out[] = array(
				'id'       => (int) $r['id'],
				'at'       => Projects::iso( $r['created_at'] ),
				'kind'     => $kind,
				'story'    => $s ? $s['pkey'] . '-' . $s['number'] : null,
				'title'    => $s ? $s['title'] : $title,
				'subject'  => $subject,
				'from'     => $from,
				'to'       => $to,
				'text'     => null === $text || '' === $text ? null : $text,
				'by'       => array( 'user' => Stories::user_name( (int) $r['user_id'] ), 'agent' => $r['agent'] ),
				'override' => (bool) $r['override'],
				'story_id' => $story_id,
				'user_id'  => (int) $r['user_id'],
			);
		}
		return $out;
	}

	/** What a status change means. */
	public static function move_kind( string $from, string $to ): string {
		switch ( $to ) {
			case 'active':
				return 'checked_out';
			case 'review':
				return 'ready_for_review';
			case 'paused':
				return 'review' === $from ? 'sent_back' : 'paused';
			case 'done':
				return 'done';
			case 'blocked':
				return 'blocked';
			case 'wontdo':
				return 'wont_do';
			case 'ready':
				if ( 'inbox' === $from ) {
					return 'triaged';
				}
				if ( 'blocked' === $from ) {
					return 'unblocked';
				}
				return in_array( $from, array( 'done', 'wontdo' ), true ) ? 'reopened' : 'handed_back';
		}
		return 'moved';
	}

	/** Rows of a table by id, keyed by id. */
	private static function by_id( string $table, array $ids, string $columns ): array {
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out = array();
		foreach ( Db::rows( "SELECT $columns FROM {{$table}} WHERE id IN ($in)", ...$ids ) as $r ) {
			$out[ (int) $r['id'] ] = $r;
		}
		return $out;
	}
}
