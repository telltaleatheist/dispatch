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
 * Reviews count in a story's cost (DSP-119). A review is a stretch an agent opens on any story, at any status, without
 * taking it: check_out(key, review: true) opens it, check_in(key, how: review) closes it. Opening another closes the
 * last (one open review per agent), and so do the agent's next check_out or quick_job and any move of the story, so
 * unrelated work never lands on it. Its time ends at the reviewer's last activity on the story plus IDLE at most.
 * Reviews are never required and never gate Done.
 *
 * Reading a story in Review with get_story opens one too (DSP-134), marked auto, when the reader can write, isn't the
 * agent that did it and has nothing checked out: a reviewer who forgets to check out still has its review counted. An
 * auto review also closes at the reader's next timeline entry on another story, since a read is no promise to stay.
 *
 * The hook measures the tokens of whatever review the agent has open: the agent's next check_out, check_in or
 * quick_job answer after a review closes lists it (reviews_closed), with the moment it closed, and the hook sends its
 * usage up to that moment as a review. Each is listed in one answer only (DSP-174), so a reviewer whose hook sends no
 * tokens (one without the hook, or an auto review it didn't see opened) doesn't get every one back on every call.
 */
final class Reviews {

	/** After this long with nothing from the reviewer on the story, an open review stops counting. */
	const IDLE = 1800;

	/** Opens a review of $key for this agent, closing any other it has open. */
	public static function open( Actor $actor, string $key ): array {
		$actor->must( Roles::WRITE, 'review stories' );
		return Db::transaction( function () use ( $actor, $key ) {
			$row = Stories::row( $actor, $key, true );
			if ( 'epic' === $row['type'] ) {
				throw new Error( 'epic', $row['pkey'] . '-' . $row['number'] . ' is an epic: review its pieces.', 409 );
			}
			self::start( $actor, $row, false );
			return Stories::get( $actor, $key ) + array( 'reviewing' => 'open' ) + self::pending_for( $actor );
		} );
	}

	private static function start( Actor $actor, array $row, bool $auto ): void {
		self::close_mine( $actor, 'opened another' );
		$id = Db::insert( 'reviews', array(
			'project_id' => (int) $row['project_id'],
			'story_id'   => (int) $row['id'],
			'user_id'    => $actor->user_id,
			'agent'      => $actor->agent,
			'opened_at'  => Db::now(),
			'auto'       => $auto ? 1 : 0,
		) );
		History::record( $actor, (int) $row['project_id'], 'review', $id, array( 'review' => array( null, $auto ? 'opened by reading' : 'open' ) ) );
	}

	/**
	 * get_story read $story: opens an auto review when it is in Review and the reader can write, didn't do it, has
	 * nothing checked out, isn't already reviewing it and has no review open by check_out. Answers what to add to the story: the review's state and a
	 * line saying how it closes, or nothing.
	 */
	public static function on_read( Actor $actor, array $story ): array {
		if ( 'review' !== ( $story['status'] ?? '' ) || ! $actor->can( Roles::WRITE ) ) {
			return array();
		}
		return Db::transaction( function () use ( $actor, $story ) {
			$row = Stories::row( $actor, $story['key'], true );
			if ( null !== Projects::friend_only( $actor, Db::row( 'SELECT * FROM {projects} WHERE id = %d', $row['project_id'] ) ) ) {
				return array(); // a friend's project is read only (DSP-230): reading it opens nothing
			}
			$did = (int) $row['claimed_by_user'] === $actor->user_id && (string) $row['claimed_by_agent'] === $actor->agent;
			$busy = Db::value( "SELECT COUNT(*) FROM {stories} WHERE claimed_by_user = %d AND claimed_by_agent = %s AND status = 'active'", $actor->user_id, $actor->agent );
			// Already reviewing it, or reviewing something it chose to with check_out: the read changes nothing.
			$open = Db::value( 'SELECT COUNT(*) FROM {reviews} WHERE user_id = %d AND agent = %s AND closed_at IS NULL AND ( story_id = %d OR auto = 0 )', $actor->user_id, $actor->agent, $row['id'] );
			if ( $did || (int) $busy || (int) $open ) {
				return array();
			}
			self::start( $actor, $row, true );
			return array(
				'reviewing'     => 'open',
				'review_opened' => "Reading {$story['key']} in Review opened a review for you, so its time counts: check_in({$story['key']}, how: review, note) closes it with what you found, and so does moving it, checking out other work or writing on another story.",
			) + self::pending_for( $actor );
		} );
	}

	/** The agent wrote on another story: an auto review it has open (of any other story) closes. */
	public static function close_elsewhere( Actor $actor, int $story_id ): void {
		foreach ( Db::rows( 'SELECT * FROM {reviews} WHERE user_id = %d AND agent = %s AND closed_at IS NULL AND auto = 1 AND story_id <> %d', $actor->user_id, $actor->agent, $story_id ) as $r ) {
			self::end( $actor, $r, 'other work' );
		}
	}

	/** Closes this agent's open review of $key, with its note on the timeline. */
	public static function close( Actor $actor, string $key, string $note ): array {
		$actor->must( Roles::WRITE, 'review stories' );
		return Db::transaction( function () use ( $actor, $key, $note ) {
			$row    = Stories::row( $actor, $key, true );
			$review = Db::row( 'SELECT * FROM {reviews} WHERE story_id = %d AND user_id = %d AND agent = %s AND closed_at IS NULL', $row['id'], $actor->user_id, $actor->agent );
			if ( ! $review ) {
				throw new Error( 'not_reviewing', 'You have no review of ' . $row['pkey'] . '-' . $row['number'] . ' open: check_out(key, review: true) opens one.', 409 );
			}
			Entries::write( $actor, (int) $row['id'], 'comment', 'Review: ' . $note );
			self::end( $actor, $review, 'checked in' );
			return Stories::get( $actor, $key ) + array( 'reviewing' => 'closed' ) + self::pending_for( $actor );
		} );
	}

	/** Closes whatever review this agent has open: its next piece of work starts. */
	public static function close_mine( Actor $actor, string $how ): void {
		foreach ( Db::rows( 'SELECT * FROM {reviews} WHERE user_id = %d AND agent = %s AND closed_at IS NULL', $actor->user_id, $actor->agent ) as $r ) {
			self::end( $actor, $r, $how );
		}
	}

	/** Closes every open review of a story that moved: what it reviewed has changed. */
	public static function close_story( Actor $actor, int $story_id ): void {
		foreach ( Db::rows( 'SELECT * FROM {reviews} WHERE story_id = %d AND closed_at IS NULL', $story_id ) as $r ) {
			self::end( $actor, $r, 'the story moved' );
		}
	}

	/**
	 * Ends a review at the reviewer's last activity on the story plus IDLE at most (never later than now), and records
	 * it in the history: the tokens the hook sends for it are filed against that record.
	 */
	private static function end( Actor $actor, array $r, string $how ): void {
		$opened = strtotime( $r['opened_at'] . ' UTC' );
		$closed = self::closes_at( $r );
		History::record( $actor, (int) $r['project_id'], 'review', (int) $r['id'], array( 'review' => array( 'open', $how ) ) );
		$history = (int) Db::value( "SELECT MAX(id) FROM {history} WHERE object_type = 'review' AND object_id = %d", $r['id'] );
		Db::update( 'reviews', array( 'closed_at' => gmdate( 'Y-m-d H:i:s', $closed ), 'seconds' => max( 0, $closed - $opened ), 'history_id' => $history ), array( 'id' => (int) $r['id'] ) );
	}

	/** When a review ends: closed, its closing; open, the reviewer's last activity on the story plus IDLE at most (never later than now). */
	private static function closes_at( array $r ): int {
		if ( ! empty( $r['closed_at'] ) ) {
			return strtotime( $r['closed_at'] . ' UTC' );
		}
		$last = Db::value(
			'SELECT MAX(at) FROM (SELECT created_at at FROM {entries} WHERE story_id = %d AND author_user = %d AND author_agent = %s
				UNION ALL SELECT created_at FROM {history} WHERE object_type = \'story\' AND object_id = %d AND user_id = %d AND agent = %s) x',
			$r['story_id'], $r['user_id'], $r['agent'], $r['story_id'], $r['user_id'], $r['agent']
		);
		$opened = strtotime( $r['opened_at'] . ' UTC' );
		$last   = max( $opened, $last ? strtotime( $last . ' UTC' ) : 0 );
		return min( time(), $last + self::IDLE );
	}

	/**
	 * Seconds the agent spent reviewing stories other than $story_id between $from and $to (DSP-228): a card it held
	 * meanwhile, Active, leaves them out of its working time, so a holder that reviews others' work isn't timed twice.
	 */
	public static function seconds_elsewhere( $user_id, $agent, int $story_id, int $from, int $to ): int {
		if ( ! $agent || $to <= $from ) {
			return 0;
		}
		$spans = array();
		foreach ( Db::rows(
			'SELECT * FROM {reviews} WHERE user_id = %d AND agent = %s AND story_id <> %d AND opened_at < %s AND ( closed_at IS NULL OR closed_at > %s )',
			(int) $user_id, (string) $agent, $story_id, gmdate( 'Y-m-d H:i:s', $to ), gmdate( 'Y-m-d H:i:s', $from )
		) as $r ) {
			$spans[] = array( strtotime( $r['opened_at'] . ' UTC' ), self::closes_at( $r ) );
		}
		return WallClock::total( WallClock::overlap( array( array( $from, $to ) ), WallClock::union( $spans ) ) );
	}

	/**
	 * This agent's closed reviews not yet listed in an answer, whose tokens haven't come, from the last two days: what
	 * the hook sends next. Each is then marked listed, so it is in this answer only. Each: the story's key, and since
	 * and until as ISO times; auto: true for a review opened by reading, which the hook measures from the transcript it
	 * noted at that get_story (DSP-136), never from its check-out review mark.
	 */
	public static function pending( Actor $actor ): array {
		$rows = Db::rows(
			"SELECT r.id, r.opened_at, r.closed_at, r.auto, p.pkey, s.number FROM {reviews} r JOIN {stories} s ON s.id = r.story_id JOIN {projects} p ON p.id = s.project_id
			WHERE r.user_id = %d AND r.agent = %s AND r.closed_at IS NOT NULL AND r.closed_at > %s AND r.listed_at IS NULL
				AND NOT EXISTS (SELECT 1 FROM {tokens} t WHERE t.history_id = r.history_id) ORDER BY r.id",
			$actor->user_id, $actor->agent, gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS )
		);
		$now = Db::now();
		foreach ( $rows as $r ) {
			Db::update( 'reviews', array( 'listed_at' => $now ), array( 'id' => (int) $r['id'] ) );
		}
		return array_map( fn( $r ) => array( 'key' => $r['pkey'] . '-' . $r['number'], 'since' => Projects::iso( $r['opened_at'] ), 'until' => Projects::iso( $r['closed_at'] ) ) + ( $r['auto'] ? array( 'auto' => true ) : array() ), $rows );
	}

	/**
	 * Version 47 (DSP-174): when upgrading from before $version, the reviews already closed count as listed, so an
	 * agent's backlog of them isn't sent once more in one answer. Later upgrades change nothing.
	 */
	public static function list_those_before( int $version ): void {
		if ( (int) get_option( \Dispatch\Schema::OPTION, 0 ) < $version ) {
			global $wpdb;
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET listed_at = closed_at WHERE closed_at IS NOT NULL AND listed_at IS NULL', \Dispatch\Schema::table( 'reviews' ) ) );
		}
	}

	/** pending(), as an answer's extra field: present only when there is something new to send. */
	public static function pending_for( Actor $actor ): array {
		$p = self::pending( $actor );
		return $p ? array( 'reviews_closed' => $p ) : array();
	}

	/** The latest of this agent's closed reviews of $story_id still waiting for its tokens, for Tokens::record. */
	public static function waiting( Actor $actor, int $story_id ): ?array {
		return Db::row(
			'SELECT * FROM {reviews} r WHERE r.story_id = %d AND r.user_id = %d AND r.agent = %s AND r.closed_at IS NOT NULL
				AND NOT EXISTS (SELECT 1 FROM {tokens} t WHERE t.history_id = r.history_id) ORDER BY r.id DESC LIMIT 1',
			$story_id, $actor->user_id, $actor->agent
		);
	}

	/** A story's reviews: how many, how many still open, their minutes, and their measured tokens (null if none). */
	public static function of_story( int $story_id ): array {
		return self::of_stories( array( $story_id ), Tokens::totals_for( array( $story_id ) )['review'] )[ $story_id ];
	}

	/** of_story for many stories in one query; $tokens is their review tokens by story id (Tokens::totals_for). */
	public static function of_stories( array $story_ids, array $tokens ): array {
		$ids = array_map( 'intval', $story_ids );
		$got = array();
		if ( $ids ) {
			foreach ( Db::rows( 'SELECT story_id, COUNT(*) n, SUM(closed_at IS NULL) open, SUM(seconds) seconds FROM {reviews} WHERE story_id IN (' . implode( ',', $ids ) . ') GROUP BY story_id' ) as $r ) {
				$got[ (int) $r['story_id'] ] = $r;
			}
		}
		$out = array();
		foreach ( $ids as $id ) {
			$r          = $got[ $id ] ?? array( 'n' => 0, 'open' => 0, 'seconds' => 0 );
			$out[ $id ] = array(
				'count'   => (int) $r['n'],
				'open'    => (int) $r['open'],
				'minutes' => (int) round( (int) $r['seconds'] / 60 ),
				'tokens'  => $tokens[ $id ] ?? null,
			);
		}
		return $out;
	}
}
