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
 * Questions for the owner (owner, 2026-11-30: "attach questions to a task and have them saved in a database that can
 * be listed out"). Each is a row tied to a story: who asked, the question, the asker's recommendation, and once
 * answered, the answer, who answered and when. A story waits on the owner (needs_owner) while it has an open one.
 *
 * A download (DSP-159) is a question of kind download: a file only the owner can fetch (a model behind their login, a
 * purchase), with its link, what it is and where it's wanted; the question says why. The same link asked for again in
 * the project joins the open one, so it is one item for several stories (download_stories). Each of those stories
 * waits on it (waits_on, like a blocked_by link) rather than on the owner, until the owner marks it downloaded (the
 * answer says where it was put) or won't get (the answer says why), or it is withdrawn. The link is only ever shown,
 * never fetched by the server.
 */
final class Questions {

	const STATUSES = array( 'open', 'answered', 'withdrawn', 'downloaded', 'wont_get' );
	/** How each kind can close: the first is what an answer with no outcome means. */
	const OUTCOMES = array(
		'question' => array( 'answered', 'withdrawn' ),
		'download' => array( 'downloaded', 'wont_get', 'withdrawn' ),
	);
	/** The longest link a download keeps. */
	const MAX_URL = 2048;
	/** How long a download marked downloaded stays in its asker's briefing. */
	const NEWLY_DAYS = 7;
	/** SQL: story s waits on no open download (check_out with next, startable). */
	const NO_OPEN_DOWNLOAD = "NOT EXISTS ( SELECT 1 FROM {download_stories} ds JOIN {questions} dq ON dq.id = ds.question_id WHERE ds.story_id = s.id AND dq.status = 'open' )";

	/**
	 * Asks the owner a question about a story, or with $download ({url, what, where_wanted}) asks them to download a
	 * file for it, the question saying why. Returns the question; a download whose link is already open in the project
	 * comes back with joined: true, now for this story too.
	 */
	public static function ask( Actor $actor, string $key, string $question, string $recommendation = '', ?array $download = null ): array {
		$actor->must( Roles::WRITE, 'ask the owner' );
		$question       = trim( $question );
		$recommendation = trim( $recommendation );
		if ( null !== $download ) {
			return self::ask_download( $actor, $key, $question, $download );
		}
		if ( '' === $question ) {
			throw new Error( 'invalid', 'Say what the owner needs to decide or answer.', 400 );
		}

		return Db::transaction( function () use ( $actor, $key, $question, $recommendation ) {
			$story = Stories::row( $actor, $key, true );
			$id    = Db::insert( 'questions', array(
				'project_id'     => $story['project_id'],
				'story_id'       => $story['id'],
				'question'       => $question,
				'recommendation' => $recommendation,
				'status'         => 'open',
				'asked_by_user'  => $actor->user_id,
				'asked_by_agent' => $actor->agent,
				'asked_at'       => Db::now(),
			) );
			History::record( $actor, (int) $story['project_id'], 'question', $id, array( 'asked' => array( null, $question ) ) );
			self::flag( $actor, $story, true );
			Entries::write( $actor, (int) $story['id'], 'comment', "Question for the owner (Q$id): $question" . ( '' === $recommendation ? '' : "\nRecommendation: $recommendation" ) );
			return self::get( $actor, $id );
		} );
	}

	/** A download for the owner (DSP-159): a new one, or this story added to the open one with the same link. */
	private static function ask_download( Actor $actor, string $key, string $why, array $download ): array {
		$url   = self::clean_url( (string) ( $download['url'] ?? '' ) );
		$what  = trim( (string) ( $download['what'] ?? '' ) );
		$where = trim( (string) ( $download['where_wanted'] ?? '' ) );
		if ( '' === $what ) {
			throw new Error( 'invalid', 'Say what the download is (download.what), like "the Sketchfab model of the bar stool".', 400 );
		}
		return Db::transaction( function () use ( $actor, $key, $why, $url, $what, $where ) {
			$story = Stories::row( $actor, $key, true );
			$open  = Db::row( "SELECT id FROM {questions} WHERE project_id = %d AND kind = 'download' AND status = 'open' AND url = %s ORDER BY id LIMIT 1 FOR UPDATE", $story['project_id'], $url );
			if ( $open ) {
				$id = (int) $open['id'];
				if ( Db::value( 'SELECT 1 FROM {download_stories} WHERE question_id = %d AND story_id = %d', $id, $story['id'] ) ) {
					return self::get( $actor, $id ) + array( 'joined' => true );
				}
				Db::insert( 'download_stories', array( 'question_id' => $id, 'story_id' => $story['id'] ) );
				History::record( $actor, (int) $story['project_id'], 'question', $id, array( 'for' => array( null, $story['pkey'] . '-' . $story['number'] ) ) );
				Entries::write( $actor, (int) $story['id'], 'comment', "Waiting on a download already asked for (Q$id): $what, $url" . ( '' === $why ? '' : "\nWhy, for this story: $why" ) );
				return self::get( $actor, $id ) + array( 'joined' => true );
			}
			$id = Db::insert( 'questions', array(
				'project_id'     => $story['project_id'],
				'story_id'       => $story['id'],
				'kind'           => 'download',
				'question'       => $why,
				'recommendation' => '',
				'url'            => $url,
				'what'           => $what,
				'where_wanted'   => $where,
				'status'         => 'open',
				'asked_by_user'  => $actor->user_id,
				'asked_by_agent' => $actor->agent,
				'asked_at'       => Db::now(),
			) );
			Db::insert( 'download_stories', array( 'question_id' => $id, 'story_id' => $story['id'] ) );
			History::record( $actor, (int) $story['project_id'], 'question', $id, array( 'asked' => array( null, "Download: $what" ) ) );
			Entries::write( $actor, (int) $story['id'], 'comment', "Download for the owner (Q$id): $what, $url" . ( '' === $why ? '' : "\nWhy: $why" ) . ( '' === $where ? '' : "\nWanted at: $where" ) . "\nThis story waits on it until it is downloaded." );
			return self::get( $actor, $id );
		} );
	}

	/** A download's link: http or https with a host, no spaces; never fetched, only shown. */
	public static function clean_url( string $url ): string {
		$url  = trim( $url );
		$bits = wp_parse_url( $url );
		if ( '' === $url || strlen( $url ) > self::MAX_URL || preg_match( '/[\s<>"]/', $url ) || ! is_array( $bits )
			|| ! in_array( strtolower( $bits['scheme'] ?? '' ), array( 'http', 'https' ), true ) || '' === ( $bits['host'] ?? '' ) ) {
			throw new Error( 'invalid', 'A download needs its link (download.url): a whole http or https address, like https://sketchfab.com/3d-models/....', 400 );
		}
		return $url;
	}

	/**
	 * Closes a question: the owner's answer by default. $outcome (OUTCOMES) is how: a question is answered or
	 * withdrawn; a download is downloaded ($answer: where it was put), wont_get ($answer: why) or withdrawn. Only the
	 * owner answers, or marks a download; anyone who can write withdraws one that isn't needed any more, saying why.
	 * $note is the owner's optional note on a download. Clears the story's "waiting on the owner" mark once none of its
	 * questions is open; a download frees the stories that waited on it.
	 */
	public static function answer( Actor $actor, int $id, string $answer, string $outcome = '', string $note = '' ): array {
		$actor->must( Roles::WRITE, 'answer questions' );
		$q       = self::get( $actor, $id ); // not_found for a question this actor can't see
		$kind    = $q['kind'] ?? 'question';
		$outcome = strtolower( trim( $outcome ) ) ?: self::OUTCOMES[ $kind ][0];
		if ( ! in_array( $outcome, self::OUTCOMES[ $kind ], true ) ) {
			throw new Error( 'invalid', ( 'download' === $kind ? "Q$id is a download: its outcome is " : "Q$id is a question: its outcome is " ) . implode( ', ', self::OUTCOMES[ $kind ] ) . '.', 400 );
		}
		$project = (int) Db::value( 'SELECT project_id FROM {questions} WHERE id = %d', $id );
		if ( 'withdrawn' !== $outcome && ! Projects::owns( $actor, $project ) ) {
			throw new Error( 'forbidden', 'download' === $kind
				? 'Only the project\'s owner marks a download. To take it back, answer it with outcome withdrawn and why.'
				: 'Only the project\'s owner answers its questions. To add to one, comment on its story.', 403 );
		}
		$answer = trim( $answer );
		if ( '' === $answer ) {
			$need = array( 'answered' => 'An answer needs some words.', 'downloaded' => 'Say where the file was put (answer), like "Downloads/stool.glb".', 'wont_get' => 'Say why it won\'t be downloaded (answer).', 'withdrawn' => 'Say why it is withdrawn (answer).' );
			throw new Error( 'invalid', $need[ $outcome ], 400 );
		}
		return self::close( $actor, $id, $outcome, $answer, true, trim( $note ) );
	}

	/**
	 * Closes the open questions on a story that has just closed, and the open downloads no other open story waits on.
	 */
	public static function withdraw_for_story( Actor $actor, int $story_id ): void {
		foreach ( Db::rows( "SELECT id FROM {questions} WHERE story_id = %d AND status = 'open' AND kind = 'question'", $story_id ) as $q ) {
			self::close( $actor, (int) $q['id'], 'withdrawn', 'The story closed before an answer.', false );
		}
		$downloads = Db::rows(
			"SELECT q.id FROM {download_stories} ds JOIN {questions} q ON q.id = ds.question_id WHERE ds.story_id = %d AND q.status = 'open'
				AND NOT EXISTS ( SELECT 1 FROM {download_stories} o JOIN {stories} os ON os.id = o.story_id WHERE o.question_id = q.id AND o.story_id <> %d AND os.status NOT IN ('done','wontdo') )",
			$story_id, $story_id
		);
		foreach ( $downloads as $q ) {
			self::close( $actor, (int) $q['id'], 'withdrawn', 'Every story it was for closed before it was downloaded.', false );
		}
	}

	/** For a list of stories: the open downloads each waits on, as "download Q12", by story id (waits_on). */
	public static function open_downloads( array $story_ids ): array {
		if ( ! $story_ids ) {
			return array();
		}
		$ids = implode( ',', array_map( 'intval', $story_ids ) );
		$out = array();
		foreach ( Db::rows( "SELECT ds.story_id, q.id FROM {download_stories} ds JOIN {questions} q ON q.id = ds.question_id WHERE ds.story_id IN ($ids) AND q.status = 'open' ORDER BY q.id" ) as $r ) {
			$out[ (int) $r['story_id'] ][] = 'download Q' . $r['id'];
		}
		return $out;
	}

	/** A story's downloads, open or not, oldest first (get_story). */
	public static function for_story( Actor $actor, int $story_id ): array {
		$rows = Db::rows( 'SELECT q.*, p.pkey, s.number, s.title AS story_title FROM {download_stories} ds JOIN {questions} q ON q.id = ds.question_id JOIN {projects} p ON p.id = q.project_id JOIN {stories} s ON s.id = q.story_id WHERE ds.story_id = %d ORDER BY q.id', $story_id );
		$keep = array( 'id', 'what', 'url', 'status', 'where_wanted', 'answer', 'note', 'answered_at' );
		return array_map( fn( $q ) => array_merge( array_flip( $keep ), array_intersect_key( self::shape( $q ), array_flip( $keep ) ) ), $rows );
	}

	/** How many downloads wait on the owner in a project. */
	public static function downloads_waiting( int $project_id ): int {
		return (int) Db::value( "SELECT COUNT(*) FROM {questions} WHERE project_id = %d AND kind = 'download' AND status = 'open'", $project_id );
	}

	/** By project key: how many downloads wait on the owner in each (the Projects page, the board's button). */
	public static function downloads_waiting_for( array $keys ): array {
		$out = array_fill_keys( $keys, 0 );
		if ( ! $keys ) {
			return $out;
		}
		$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		foreach ( Db::rows( "SELECT p.pkey, COUNT(*) AS n FROM {questions} q JOIN {projects} p ON p.id = q.project_id WHERE q.kind = 'download' AND q.status = 'open' AND p.pkey IN ($in) GROUP BY p.pkey", ...$keys ) as $r ) {
			$out[ $r['pkey'] ] = (int) $r['n'];
		}
		return $out;
	}

	/**
	 * The downloads this agent asked for in a project (its briefing): those still open, and those downloaded in the
	 * last NEWLY_DAYS, so the session picks the file up from where the owner put it. Empty lists are left out.
	 */
	public static function yours( Actor $actor, string $project_key ): array {
		$project = Projects::row( $actor, $project_key );
		$rows    = Db::rows(
			"SELECT q.*, p.pkey, s.number, s.title AS story_title FROM {questions} q JOIN {projects} p ON p.id = q.project_id JOIN {stories} s ON s.id = q.story_id
			WHERE q.project_id = %d AND q.kind = 'download' AND q.asked_by_user = %d AND q.asked_by_agent = %s AND ( q.status = 'open' OR ( q.status = 'downloaded' AND q.answered_at > %s ) )
			ORDER BY q.id",
			$project['id'], $actor->user_id, $actor->agent, gmdate( 'Y-m-d H:i:s', time() - self::NEWLY_DAYS * DAY_IN_SECONDS )
		);
		$keep = array( 'id', 'what', 'url', 'for', 'answer', 'note', 'answered_at' );
		$slim = fn( array $q ) => array_merge( array_flip( $keep ), array_intersect_key( $q, array_flip( $keep ) ) );
		$all  = self::with_stories( array_map( array( self::class, 'shape' ), $rows ) );
		return array_filter( array(
			'open'       => array_values( array_map( $slim, array_filter( $all, fn( $q ) => 'open' === $q['status'] ) ) ),
			'downloaded' => array_values( array_map( $slim, array_filter( $all, fn( $q ) => 'downloaded' === $q['status'] ) ) ),
		) );
	}

	/**
	 * Questions in a project: open ones first (oldest first, the longest waiting at the top), then the rest, newest
	 * first. $status: open, answered, withdrawn, downloaded, wont_get or all; $story: one story's key. $kind: question
	 * or download (DSP-159); downloads come newest first, the open ones at the top.
	 */
	public static function list( Actor $actor, string $project_key, string $status = 'all', ?string $story = null, string $kind = 'question' ): array {
		$actor->must( Roles::READ, 'see questions' );
		$project = Projects::row( $actor, $project_key );
		$kind    = 'download' === $kind ? 'download' : 'question';
		$where   = array( 'q.project_id = %d', 'q.kind = %s' );
		$args    = array( $project['id'], $kind );
		$status  = strtolower( trim( $status ) ) ?: 'all';
		if ( 'all' !== $status ) {
			if ( ! in_array( $status, self::STATUSES, true ) ) {
				throw new Error( 'invalid', 'Status is ' . implode( ', ', self::STATUSES ) . ' or all.', 400 );
			}
			$where[] = 'q.status = %s';
			$args[]  = $status;
		}
		if ( null !== $story && '' !== trim( $story ) ) {
			$where[] = 'download' === $kind ? 'EXISTS ( SELECT 1 FROM {download_stories} ds WHERE ds.question_id = q.id AND ds.story_id = %d )' : 'q.story_id = %d';
			$args[]  = Stories::row( $actor, $story )['id'];
		}
		$order = 'download' === $kind
			? "q.status = 'open' DESC, q.asked_at DESC, q.id DESC"
			: "q.status = 'open' DESC, CASE WHEN q.status = 'open' THEN q.asked_at END ASC, CASE WHEN q.status = 'open' THEN q.id END ASC, q.asked_at DESC, q.id DESC";
		$rows = Db::rows( 'SELECT q.*, p.pkey, s.number, s.title AS story_title FROM {questions} q JOIN {projects} p ON p.id = q.project_id JOIN {stories} s ON s.id = q.story_id WHERE ' . implode( ' AND ', $where ) . " ORDER BY $order", ...$args );
		return self::with_stories( array_map( array( self::class, 'shape' ), $rows ) );
	}

	/** Each download's stories (for), in one query. */
	private static function with_stories( array $shaped ): array {
		$ids = array_column( array_filter( $shaped, fn( $q ) => 'download' === ( $q['kind'] ?? '' ) ), 'id' );
		if ( ! $ids ) {
			return $shaped;
		}
		$for = array();
		foreach ( Db::rows( 'SELECT ds.question_id, p.pkey, s.number FROM {download_stories} ds JOIN {stories} s ON s.id = ds.story_id JOIN {projects} p ON p.id = s.project_id WHERE ds.question_id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ') ORDER BY s.number' ) as $r ) {
			$for[ (int) $r['question_id'] ][] = $r['pkey'] . '-' . $r['number'];
		}
		// After the link, before why: what it is, where it is, and what waits on it.
		return array_map( fn( $q ) => isset( $q['url'] ) ? array_slice( $q, 0, 4 ) + array( 'for' => $for[ $q['id'] ] ?? array() ) + $q : $q, $shaped );
	}

	public static function get( Actor $actor, int $id ): array {
		$actor->must( Roles::READ, 'see questions' );
		$q = self::row( $id );
		// A question in a project the actor can't see is no question to them (DSP-59).
		if ( ! Projects::can_see( $actor, array( 'id' => $q['project_id'], 'private' => $q['private'], 'created_by_user' => $q['project_maker'] ) ) ) {
			throw new Error( 'not_found', "There's no question $id.", 404 );
		}
		return self::with_stories( array( self::shape( $q ) ) )[0];
	}

	/**
	 * Stories marked as waiting on the owner before questions were their own records (the needs_owner flag alone) get a
	 * question each, from the last "Question for the owner:" on their timeline. Safe to run again.
	 */
	public static function carry_over_flags(): int {
		$n = 0;
		foreach ( Db::rows( "SELECT s.* FROM {stories} s WHERE s.needs_owner = 1 AND NOT EXISTS (SELECT 1 FROM {questions} q WHERE q.story_id = s.id AND q.status = 'open' AND q.kind = 'question')" ) as $s ) {
			$asked = Db::row( "SELECT body, author_user, author_agent, created_at FROM {entries} WHERE story_id = %d AND kind = 'comment' AND body LIKE 'Question for the owner:%%' ORDER BY id DESC LIMIT 1", $s['id'] );
			$text  = $asked ? trim( substr( $asked['body'], strlen( 'Question for the owner:' ) ) ) : 'This story was marked as waiting on the owner (carried over; the question is on its timeline).';
			Db::insert( 'questions', array(
				'project_id'     => $s['project_id'],
				'story_id'       => $s['id'],
				'question'       => $text,
				'recommendation' => '',
				'status'         => 'open',
				'asked_by_user'  => $asked ? (int) $asked['author_user'] : 0,
				'asked_by_agent' => $asked ? $asked['author_agent'] : 'dispatch',
				'asked_at'       => $asked ? $asked['created_at'] : Db::now(),
			) );
			++$n;
		}
		return $n;
	}

	public static function shape( array $q ): array {
		$out = array(
			'id'             => (int) $q['id'],
			'story'          => $q['pkey'] . '-' . $q['number'],
			'story_title'    => $q['story_title'],
			'question'       => $q['question'],
			'recommendation' => '' === $q['recommendation'] ? null : $q['recommendation'],
			'status'         => $q['status'],
			'asked_by'       => array( 'user' => Stories::user_name( (int) $q['asked_by_user'] ), 'agent' => $q['asked_by_agent'] ),
			'asked_at'       => Projects::iso( $q['asked_at'] ),
			'answer'         => $q['answer'],
			'answered_by'    => $q['answered_at'] ? array( 'user' => Stories::user_name( (int) $q['answered_by_user'] ), 'agent' => $q['answered_by_agent'] ) : null,
			'answered_at'    => Projects::iso( $q['answered_at'] ),
		);
		if ( 'download' !== ( $q['kind'] ?? 'question' ) ) {
			return $out;
		}
		// A download (DSP-159): the question is why it's wanted, the answer where it was put or why not.
		return array( 'id' => $out['id'], 'kind' => 'download', 'what' => $q['what'], 'url' => $q['url'], 'where_wanted' => '' === (string) $q['where_wanted'] ? null : $q['where_wanted'], 'why' => '' === $q['question'] ? null : $q['question'] )
			+ array_diff_key( $out, array( 'question' => 0, 'recommendation' => 0 ) ) + array( 'note' => '' === (string) $q['note'] ? null : $q['note'] );
	}

	private static function row( int $id ): array {
		$q = Db::row( 'SELECT q.*, p.pkey, p.private, p.created_by_user AS project_maker, s.number, s.title AS story_title FROM {questions} q JOIN {projects} p ON p.id = q.project_id JOIN {stories} s ON s.id = q.story_id WHERE q.id = %d', $id );
		if ( ! $q ) {
			throw new Error( 'not_found', "There's no question $id.", 404 );
		}
		return $q;
	}

	private static function close( Actor $actor, int $id, string $status, string $answer, bool $own_transaction = true, string $note = '' ): array {
		$work = function () use ( $actor, $id, $status, $answer, $note ) {
			$q = Db::row( 'SELECT * FROM {questions} WHERE id = %d FOR UPDATE', $id );
			if ( ! $q ) {
				throw new Error( 'not_found', "There's no question $id.", 404 );
			}
			if ( 'open' !== $q['status'] ) {
				throw new Error( 'wrong_status', "Question $id is already $q[status].", 409 );
			}
			Db::update( 'questions', array( 'status' => $status, 'answer' => $answer, 'note' => '' === $note ? null : $note, 'answered_by_user' => $actor->user_id, 'answered_by_agent' => $actor->agent, 'answered_at' => Db::now() ), array( 'id' => $id ) );
			History::record( $actor, (int) $q['project_id'], 'question', $id, array( 'status' => array( 'open', $status ), 'answer' => array( null, $answer ) ) );
			if ( 'download' === $q['kind'] ) {
				self::closed_download( $actor, $q, $status, $answer, $note );
				return self::get( $actor, $id );
			}
			$story = Db::row( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.id = %d', $q['story_id'] );
			if ( 'answered' === $status ) {
				Entries::write( $actor, (int) $story['id'], 'comment', "The owner answered Q$id: $answer" );
			}
			if ( ! (int) Db::value( "SELECT COUNT(*) FROM {questions} WHERE story_id = %d AND status = 'open' AND kind = 'question'", $story['id'] ) ) {
				self::flag( $actor, $story, false );
			}
			Blocked::release( $actor, (int) $story['id'], "Q$id was $status" ); // DSP-189
			return self::get( $actor, $id );
		};
		return $own_transaction ? Db::transaction( $work ) : $work();
	}

	/** Each story the download was for hears how it went, and what it still waits on. */
	private static function closed_download( Actor $actor, array $q, string $status, string $answer, string $note ): void {
		$id   = (int) $q['id'];
		$head = array(
			'downloaded' => "Downloaded (Q$id): {$q['what']}. Put at: $answer" . ( '' === $note ? '' : "\nNote: $note" ),
			'wont_get'   => "Won't be downloaded (Q$id): {$q['what']}. Why: $answer",
			'withdrawn'  => "Download withdrawn (Q$id): {$q['what']}. Why: $answer",
		)[ $status ];
		foreach ( Db::rows( "SELECT ds.story_id FROM {download_stories} ds JOIN {stories} s ON s.id = ds.story_id WHERE ds.question_id = %d AND s.status NOT IN ('done','wontdo')", $id ) as $r ) {
			$still = Links::open_blockers( array( (int) $r['story_id'] ) )[ (int) $r['story_id'] ] ?? array();
			Entries::write( $actor, (int) $r['story_id'], 'comment', "$head\n" . ( $still ? 'This still waits on ' . implode( ', ', $still ) . '.' : 'Nothing blocks this now, so it can be started.' ) );
			Blocked::release( $actor, (int) $r['story_id'], 'Download Q' . $id . ' is ' . str_replace( '_', ' ', $status ) ); // DSP-189
		}
	}

	/** The story's "waiting on the owner" mark, with history when it changes. */
	private static function flag( Actor $actor, array $story, bool $on ): void {
		if ( (bool) $story['needs_owner'] !== $on ) {
			Db::update( 'stories', array( 'needs_owner' => $on ? 1 : 0, 'updated_at' => Db::now() ), array( 'id' => $story['id'] ) );
			History::record( $actor, (int) $story['project_id'], 'story', (int) $story['id'], array( 'needs_owner' => array( $on ? 0 : 1, $on ? 1 : 0 ) ) );
		}
	}
}
