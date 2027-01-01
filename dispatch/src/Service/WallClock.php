<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

use Dispatch\Db;

/**
 * A finished story's wall clock, from its first claim to its close, split into the time it was being built or reviewed
 * and the time it waited (DSP-128). Derived from the story's status history, its review stretches and its test runs
 * every time, with nothing stored, so every story reads the same way however old it is:
 *
 *   waiting for review   in Review until a reviewer opened a review of it (check_out on a story in Review), or, with
 *                        no review opened, the whole time in Review
 *   review               in Review from that review's opening until it left Review
 *   blocked              in Blocked, waiting on the owner, a question or another story
 *   waiting on tests     out of Active (paused, sent back) while one of its own test runs had its agent waiting on it:
 *                        the run's time during which that agent had no Active or review stretch anywhere (DSP-130)
 *   build                every other moment from the first claim to the close: working, paused, sent back and reworked;
 *                        out of Active, the time its agent spent in Active or review stretches on other stories counts
 *                        for those stories, not this one (time closed before a reopen counts as none of these)
 *
 * minutes is build, review and waiting on tests: the time the work itself took, its own tests included, the review queue
 * and Blocked left out. A test run's whole length is its test time (TestRuns), added to nothing.
 *
 * Times here are whole seconds since the epoch; an interval is [from, to], and a list of them is kept sorted and
 * disjoint (union), so overlapping time counts once.
 */
final class WallClock {

	/** Up to this many agents, busy() reads each on its own; past it, read_busy() reads them all at once. */
	const ONE_BY_ONE = 5;

	/** The wall clock of each finished story among $story_ids that has one: story id => split, in whole minutes. */
	public static function of( array $story_ids ): array {
		$ids = self::ids( $story_ids );
		if ( ! $ids ) {
			return array();
		}
		$in      = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$stories = Db::rows( "SELECT id, first_claimed_at, closed_at FROM {stories} WHERE id IN ($in) AND first_claimed_at IS NOT NULL AND closed_at IS NOT NULL AND untimed = 0", ...$ids );
		if ( ! $stories ) {
			return array();
		}
		$moves = array();
		foreach ( self::status_rows( $ids ) as $h ) {
			$moves[ (int) $h['object_id'] ][] = array( self::time( $h['created_at'] ), (string) $h['new_value'], self::who( $h['user_id'], $h['agent'] ) );
		}
		$opened = array();
		foreach ( Db::rows( "SELECT story_id, opened_at FROM {reviews} WHERE story_id IN ($in) ORDER BY opened_at", ...$ids ) as $r ) {
			$opened[ (int) $r['story_id'] ][] = self::time( $r['opened_at'] );
		}
		$busy  = array(); // each agent's Active and review stretches, read once
		$whos  = array();
		foreach ( $moves as $list ) {
			foreach ( $list as [ , $status, $who ] ) {
				if ( 'active' === $status ) {
					$whos[ $who ] = $who;
				}
			}
		}
		self::read_busy( array_values( $whos ), $busy );
		$waits = TestRuns::waiting( $ids, $busy );
		$out   = array();
		foreach ( $stories as $s ) {
			$id        = (int) $s['id'];
			$from      = self::time( $s['first_claimed_at'] );
			$to        = self::time( $s['closed_at'] );
			$elsewhere = array();
			$reviewing = array();
			foreach ( $moves[ $id ] ?? array() as [ , $status, $who ] ) {
				if ( 'active' === $status && ! isset( $elsewhere[ $who ] ) ) {
					$other             = array_filter( self::busy( $who, $busy ), fn( $b ) => $b[2] !== $id && $b[1] > $from && $b[0] < $to ); // split() looks no further than the story's own span
					$elsewhere[ $who ] = self::union( array_map( fn( $b ) => array( $b[0], $b[1] ), $other ) );
					$reviewing[ $who ] = self::union( array_map( fn( $b ) => array( $b[0], $b[1] ), array_filter( $other, fn( $b ) => 'review' === ( $b[3] ?? '' ) ) ) );
				}
			}
			$out[ $id ] = self::split( $from, $to, $moves[ $id ] ?? array(), $opened[ $id ] ?? array(), $waits[ $id ] ?? array(), $elsewhere, $reviewing );
		}
		return $out;
	}

	/**
	 * Splits the span from $start to $end by the statuses the story moved through ($moves: [time, new status, who], in
	 * order, who being the agent that made the move) and the times reviews of it were opened. $test_wait: the story's
	 * own test waiting (a union). $elsewhere: for each agent that checked it out, its Active and review stretches on
	 * other stories (a union each). Out of Active, the story belongs to the agent that last checked it out. $reviewing:
	 * for each, its reviews of other stories alone, left out of its Active time too (a card held while reviewing, DSP-228).
	 */
	public static function split( int $start, int $end, array $moves, array $opened, array $test_wait = array(), array $elsewhere = array(), array $reviewing = array() ): array {
		$sec    = array( 'build' => 0, 'review' => 0, 'waiting_on_tests' => 0, 'waiting_for_review' => 0, 'blocked' => 0 );
		$status = 'active'; // claimed: Active from $start
		$since  = $start;
		$holder = '';
		$add    = function ( string $status, int $from, int $to ) use ( &$sec, &$holder, $opened, $test_wait, $elsewhere, $reviewing ) {
			if ( $to <= $from ) {
				return;
			}
			if ( 'blocked' === $status ) {
				$sec['blocked'] += $to - $from;
			} elseif ( 'review' === $status ) {
				$began = null;
				foreach ( $opened as $o ) {
					if ( $o >= $from && $o < $to ) {
						$began = $o;
						break;
					}
				}
				$began                     = $began ?? $to;
				$sec['waiting_for_review'] += $began - $from;
				$sec['review']             += $to - $began;
			} elseif ( 'active' === $status ) { // less the holder's reviews of other stories meanwhile (DSP-228)
				$sec['build'] += self::total( self::minus( array( array( $from, $to ) ), $reviewing[ $holder ] ?? array() ) );
			} elseif ( ! in_array( $status, array( 'done', 'wontdo' ), true ) ) { // closed, then reopened: no one's work
				$span  = array( array( $from, $to ) );
				$tests = self::overlap( $span, $test_wait );
				$rest  = self::minus( $span, $tests );
				$sec['waiting_on_tests'] += self::total( $tests );
				$sec['build']            += self::total( self::minus( $rest, $elsewhere[ $holder ] ?? array() ) );
			}
		};
		foreach ( $moves as $m ) {
			[ $at, $to ] = $m;
			if ( $at > $end ) {
				break;
			}
			if ( $at >= $start ) { // a move at the claim's own moment (paused at once) counts; the claim itself adds nothing
				$add( $status, $since, $at );
				$status = $to;
				$since  = $at;
			}
			if ( 'active' === $to && isset( $m[2] ) ) {
				$holder = $m[2];
			}
		}
		$add( $status, $since, $end );
		$min = array_map( fn( $s ) => (int) round( $s / 60 ), $sec );
		return array(
			'minutes'                    => (int) round( ( $sec['build'] + $sec['review'] + $sec['waiting_on_tests'] ) / 60 ),
			'build_minutes'              => $min['build'],
			'review_minutes'             => $min['review'],
			'waiting_on_tests_minutes'   => $min['waiting_on_tests'],
			'waiting_for_review_minutes' => $min['waiting_for_review'],
			'blocked_minutes'            => $min['blocked'],
		);
	}

	/**
	 * A project's wall clock (DSP-130): every agent's Active and review stretches on its stories and their test waiting,
	 * as one union, so time two agents (or a run and its agent's other work) spent at once counts once. In minutes.
	 */
	public static function project( int $project_id ): int {
		return (int) round( self::total( self::project_intervals( $project_id ) ) / 60 );
	}

	/** The intervals project() adds up, as one union. */
	public static function project_intervals( int $project_id ): array {
		$all = array();
		foreach ( self::spans( self::status_rows( self::ids( array_column( Db::rows( 'SELECT id FROM {stories} WHERE project_id = %d', $project_id ), 'id' ) ) ) ) as $s ) {
			$all[] = array( $s[0], $s[1] );
		}
		foreach ( Db::rows( 'SELECT opened_at, closed_at FROM {reviews} WHERE project_id = %d', $project_id ) as $r ) {
			$all[] = self::review_span( $r );
		}
		$busy = array();
		foreach ( TestRuns::waiting( array_column( Db::rows( "SELECT DISTINCT story_id FROM {test_runs} WHERE project_id = %d AND source <> 'hook'", $project_id ), 'story_id' ), $busy ) as $w ) {
			array_push( $all, ...$w );
		}
		return self::union( $all );
	}

	/**
	 * An agent's Active stretches on every story (from check-out to the story's next move, or now) and its review
	 * stretches (opened to closed, or now): [from, to, story id] each. $memo keeps each agent's, read once a request.
	 */
	public static function busy( string $who, array &$memo ): array {
		if ( isset( $memo[ $who ] ) ) {
			return $memo[ $who ];
		}
		[ $user_id, $agent ] = explode( '|', $who, 2 );
		$out = array();
		$ids = self::ids( array_column( Db::rows( "SELECT DISTINCT object_id FROM {history} WHERE object_type = 'story' AND field = 'status' AND new_value = 'active' AND user_id = %d AND agent = %s", (int) $user_id, $agent ), 'object_id' ) );
		foreach ( self::spans( self::status_rows( $ids ) ) as $s ) {
			if ( $s[3] === $who ) {
				$out[] = array( $s[0], $s[1], $s[2] );
			}
		}
		foreach ( Db::rows( 'SELECT story_id, opened_at, closed_at FROM {reviews} WHERE user_id = %d AND agent = %s', (int) $user_id, $agent ) as $r ) {
			$out[] = array_merge( self::review_span( $r ), array( (int) $r['story_id'], 'review' ) );
		}
		return $memo[ $who ] = $out;
	}

	/**
	 * busy() for many agents at once, into $memo: past a few, every agent's stretches come from one read of the status
	 * history and one of the reviews. A project worked by thousands of short-lived helpers otherwise took a query each,
	 * and one full briefing ran for hours (DSP-257).
	 */
	public static function read_busy( array $whos, array &$memo ): void {
		$need = array_diff_key( array_fill_keys( $whos, array() ), $memo );
		if ( count( $need ) <= self::ONE_BY_ONE ) {
			return; // busy() reads each as it is asked for
		}
		$ids = array();
		foreach ( array_chunk( array_keys( $need ), 500 ) as $some ) { // by name alone: another user's agent of the same name only adds a story or two
			$names = array_values( array_unique( array_map( fn( $w ) => explode( '|', $w, 2 )[1], $some ) ) );
			$in    = implode( ',', array_fill( 0, count( $names ), '%s' ) );
			foreach ( Db::rows( "SELECT DISTINCT object_id FROM {history} WHERE object_type = 'story' AND field = 'status' AND agent IN ($in) AND new_value = 'active'", ...$names ) as $r ) {
				$ids[] = $r['object_id'];
			}
		}
		foreach ( self::spans( self::status_rows( self::ids( $ids ) ) ) as $s ) {
			if ( isset( $need[ $s[3] ] ) ) {
				$need[ $s[3] ][] = array( $s[0], $s[1], $s[2] );
			}
		}
		foreach ( Db::rows( 'SELECT story_id, user_id, agent, opened_at, closed_at FROM {reviews}' ) as $r ) {
			$who = self::who( $r['user_id'], $r['agent'] );
			if ( isset( $need[ $who ] ) ) {
				$need[ $who ][] = array_merge( self::review_span( $r ), array( (int) $r['story_id'], 'review' ) );
			}
		}
		$memo += $need;
	}

	/** These stories' status history, each story's in order, a batch of stories at a time so a big project fits in memory. */
	private static function status_rows( array $story_ids ): \Generator {
		foreach ( array_chunk( $story_ids, 500 ) as $ids ) {
			$in = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			yield from Db::rows( "SELECT object_id, new_value, created_at, user_id, agent FROM {history} WHERE object_type = 'story' AND field = 'status' AND object_id IN ($in) ORDER BY id", ...$ids );
		}
	}

	/** The Active stretches in a set of status history rows (in order): [from, to, story id, who checked it out]. */
	private static function spans( iterable $rows ): array {
		$open = array();
		$out  = array();
		foreach ( $rows as $h ) {
			$id = (int) $h['object_id'];
			$at = self::time( $h['created_at'] );
			if ( isset( $open[ $id ] ) ) {
				$out[] = array( $open[ $id ][0], $at, $id, $open[ $id ][1] );
				unset( $open[ $id ] );
			}
			if ( 'active' === $h['new_value'] ) {
				$open[ $id ] = array( $at, self::who( $h['user_id'], $h['agent'] ) );
			}
		}
		foreach ( $open as $id => [ $from, $who ] ) {
			$out[] = array( $from, max( $from, time() ), $id, $who );
		}
		return $out;
	}

	private static function review_span( array $r ): array {
		$from = self::time( $r['opened_at'] );
		return array( $from, $r['closed_at'] ? self::time( $r['closed_at'] ) : max( $from, time() ) );
	}

	/** The agent a row names, as "user id|agent name". */
	public static function who( $user_id, $agent ): string {
		return (int) $user_id . '|' . $agent;
	}

	/** Intervals merged: sorted, overlapping and touching ones joined, empty ones dropped. */
	public static function union( array $intervals ): array {
		$iv = array_values( array_filter( $intervals, fn( $i ) => $i[1] > $i[0] ) );
		usort( $iv, fn( $a, $b ) => $a[0] <=> $b[0] );
		$out = array();
		foreach ( $iv as [ $from, $to ] ) {
			$n = count( $out );
			if ( $n && $from <= $out[ $n - 1 ][1] ) {
				$out[ $n - 1 ][1] = max( $out[ $n - 1 ][1], $to );
			} else {
				$out[] = array( $from, $to );
			}
		}
		return $out;
	}

	/** The parts of $a (a union) that $b (a union) doesn't cover. */
	public static function minus( array $a, array $b ): array {
		$out = array();
		foreach ( $a as [ $from, $to ] ) {
			foreach ( $b as [ $cut_from, $cut_to ] ) {
				if ( $cut_to <= $from || $cut_from >= $to ) {
					continue;
				}
				if ( $cut_from > $from ) {
					$out[] = array( $from, $cut_from );
				}
				$from = max( $from, $cut_to );
				if ( $from >= $to ) {
					break;
				}
			}
			if ( $from < $to ) {
				$out[] = array( $from, $to );
			}
		}
		return $out;
	}

	/** The parts of $a that $b covers too. */
	public static function overlap( array $a, array $b ): array {
		return self::minus( $a, self::minus( $a, $b ) );
	}

	/** Seconds in a union. */
	public static function total( array $intervals ): int {
		return (int) array_sum( array_map( fn( $i ) => $i[1] - $i[0], $intervals ) );
	}

	public static function ids( array $ids ): array {
		return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
	}

	public static function time( string $utc ): int {
		return (int) strtotime( $utc . ' UTC' );
	}
}
