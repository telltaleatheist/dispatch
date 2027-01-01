<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * How long tests take (DSP-120). At each check-in the Dispatch hook reads the stretch's transcript for its token
 * count; it also finds each Bash call that ran one of the project's test commands, times it from the call to its
 * result, and sends the runs with the stretch's tokens. Nothing runs on every Bash call. Each run says whether it was
 * the whole suite or a filtered part (an argument such as --filter or a path), and whether it passed when the test
 * command was the last one in the call, so its exit code is the test's. A run in the background ends after its call
 * does, so the hook reports it on its own once its completion notice is in the transcript, with report() (DSP-130), as
 * a project's own test runner can: from start to end, with its result.
 *
 * Three times are kept apart, never added together (DSP-130): a run's test time is its whole length, recorded and added
 * to nothing; its waiting is the part of it during which its agent had no Active or review stretch on any story, which
 * counts toward the story's wall clock (WallClock); and working time is the clock's, as before.
 */
final class TestRuns {

	/** The commands a project's test runs are known by, when it names none of its own. The hook keeps the same list. */
	const DEFAULTS = array( 'bin/test', 'phpunit', 'vendor/bin/phpunit', 'pytest', 'python -m pytest', 'python3 -m pytest', 'npm test', 'npm run test', 'yarn test', 'cargo test', 'go test', 'ctest' );

	/** Runs kept from one stretch: a stretch with more is cut to its first ones. */
	const MAX_RUNS = 200;

	/** A project's test commands: its own, or DEFAULTS. */
	public static function commands( array $project_row ): array {
		$own = trim( (string) ( $project_row['test_commands'] ?? '' ) );
		return '' === $own ? self::DEFAULTS : explode( "\n", $own );
	}

	/** The commands given, one per line or comma-separated, as stored; '' (the defaults) when none are given. */
	public static function clean_commands( $given ): string {
		$list = is_array( $given ) ? $given : preg_split( '/[\n,]/', (string) $given );
		$out  = array();
		foreach ( $list as $c ) {
			$c = preg_replace( '/\s+/', ' ', trim( (string) $c ) );
			if ( '' === $c ) {
				continue;
			}
			if ( strlen( $c ) > 100 || preg_match( '/[;&|<>`$]/', $c ) ) {
				throw new Error( 'invalid', "\"$c\" isn't a test command: give the command and its fixed words, like bin/test or npm run test, without options, pipes or redirects.", 400 );
			}
			$out[ $c ] = true;
		}
		if ( count( $out ) > 20 ) {
			throw new Error( 'invalid', 'A project has at most 20 test commands.', 400 );
		}
		return implode( "\n", array_keys( $out ) );
	}

	/**
	 * Saves the runs the hook found in a stretch, with the row of its tokens. $runs is a list, or its JSON, of
	 * {command, seconds, whole, passed, at}; passed is null where the call's exit code wasn't the test's.
	 */
	public static function record( Actor $actor, array $story, int $tokens_id, string $kind, $runs ): int {
		if ( is_string( $runs ) ) {
			$runs = '' === trim( $runs ) ? array() : json_decode( $runs, true );
		}
		if ( ! is_array( $runs ) ) {
			throw new Error( 'invalid', 'tests must be a list of test runs.', 400 );
		}
		$saved = 0;
		foreach ( array_slice( $runs, 0, self::MAX_RUNS ) as $r ) {
			if ( ! is_array( $r ) || ! isset( $r['seconds'] ) || ! is_numeric( $r['seconds'] ) || $r['seconds'] < 0 ) {
				throw new Error( 'invalid', 'Each test run needs its seconds, 0 or more.', 400 );
			}
			$at = isset( $r['at'] ) ? strtotime( (string) $r['at'] ) : false;
			Db::insert( 'test_runs', array(
				'project_id' => $story['project_id'],
				'story_id'   => $story['id'],
				'tokens_id'  => $tokens_id,
				'kind'       => $kind,
				'user_id'    => $actor->user_id,
				'agent'      => $actor->agent,
				'command'    => self::command( (string) ( $r['command'] ?? '' ) ),
				'seconds'    => min( (int) round( $r['seconds'] ), 7 * 86400 ),
				'whole'      => ! empty( $r['whole'] ) ? 1 : 0,
				'passed'     => isset( $r['passed'] ) && null !== $r['passed'] ? ( $r['passed'] ? 1 : 0 ) : null,
				'ran_at'     => $at ? gmdate( 'Y-m-d H:i:s', $at ) : Db::now(),
			) );
			++$saved;
		}
		return $saved;
	}

	/**
	 * A test run reported on its own (DSP-130), by a project's test runner or by the hook for a run in the background:
	 * key (the caller's checked-out story when left out, or the one it is reviewing), started_at, and ended_at or
	 * seconds (both when the runner timed it itself), passed (true, false, or left out when unknown), command, whole (the
	 * whole suite) and id (the runner's own id for the run: the same id on the same story is recorded once). The run
	 * counts as a review run when the caller has a review of the story open.
	 */
	public static function report( Actor $actor, array $in ): array {
		$actor->must( Roles::WRITE, 'report test runs' );
		$key = trim( (string) ( $in['key'] ?? '' ) );
		if ( '' === $key ) {
			$held = Db::row( "SELECT s.number, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.status = 'active' AND s.claimed_by_user = %d AND s.claimed_by_agent = %s", $actor->user_id, $actor->agent )
				?? Db::row( 'SELECT s.number, p.pkey FROM {reviews} r JOIN {stories} s ON s.id = r.story_id JOIN {projects} p ON p.id = s.project_id WHERE r.user_id = %d AND r.agent = %s AND r.closed_at IS NULL ORDER BY r.id DESC LIMIT 1', $actor->user_id, $actor->agent );
			if ( ! $held ) {
				throw new Error( 'invalid', "Name the story the run was for (key): {$actor->agent} has none checked out or in review.", 400 );
			}
			$key = $held['pkey'] . '-' . $held['number'];
		}
		$start = self::moment( $in['started_at'] ?? null, 'started_at' );
		if ( null === $start ) {
			throw new Error( 'invalid', 'Say when the run started: started_at, like 2026-12-03T14:05:00Z.', 400 );
		}
		$end     = self::moment( $in['ended_at'] ?? null, 'ended_at' );
		$seconds = isset( $in['seconds'] ) && '' !== $in['seconds'] ? $in['seconds'] : null;
		if ( null !== $seconds && ( ! is_numeric( $seconds ) || $seconds < 0 ) ) {
			throw new Error( 'invalid', 'seconds is the run\'s length, 0 or more.', 400 );
		}
		if ( null === $end && null === $seconds ) {
			throw new Error( 'invalid', 'Say when the run ended (ended_at) or how long it took (seconds).', 400 );
		}
		$end     = $end ?? $start + (int) round( $seconds );
		$seconds = null === $seconds ? $end - $start : (int) round( $seconds );
		if ( $end < $start || $seconds > 7 * 86400 || $end - $start > 7 * 86400 ) {
			throw new Error( 'invalid', 'A run ends after it starts, within a week.', 400 );
		}
		if ( $end > time() + 300 ) {
			throw new Error( 'invalid', 'The run ends in the future: send times in UTC.', 400 );
		}
		$source = (string) ( $in['source'] ?? 'report' );
		if ( ! in_array( $source, array( 'report', 'background' ), true ) ) {
			throw new Error( 'invalid', 'source is report or background.', 400 );
		}
		$passed = $in['passed'] ?? null;
		if ( is_string( $passed ) ) {
			$word   = strtolower( trim( $passed ) );
			$passed = in_array( $word, array( 'true', 'pass', 'passed', '1' ), true ) ? true : ( in_array( $word, array( 'false', 'fail', 'failed', '0' ), true ) ? false : null );
		}
		$ref = substr( preg_replace( '/[^A-Za-z0-9_.:-]/', '', (string) ( $in['id'] ?? '' ) ), 0, 64 );

		return Db::transaction( function () use ( $actor, $key, $start, $end, $seconds, $source, $passed, $ref, $in ) {
			$story = Stories::row( $actor, $key, true );
			$name  = $story['pkey'] . '-' . $story['number'];
			if ( '' !== $ref && Db::value( 'SELECT id FROM {test_runs} WHERE story_id = %d AND ref = %s', $story['id'], $ref ) ) {
				return array( 'story' => $name, 'recorded' => false, 'happened' => "The run $ref on $name was already recorded." );
			}
			$review = (bool) Db::value( 'SELECT id FROM {reviews} WHERE story_id = %d AND user_id = %d AND agent = %s AND closed_at IS NULL', $story['id'], $actor->user_id, $actor->agent );
			Db::insert( 'test_runs', array(
				'project_id' => $story['project_id'],
				'story_id'   => $story['id'],
				'tokens_id'  => 0,
				'kind'       => $review ? 'review' : 'dev',
				'user_id'    => $actor->user_id,
				'agent'      => $actor->agent,
				'command'    => self::command( (string) ( $in['command'] ?? '' ) ),
				'seconds'    => $seconds,
				'whole'      => ! empty( $in['whole'] ) ? 1 : 0,
				'passed'     => null === $passed ? null : ( $passed ? 1 : 0 ),
				'ran_at'     => gmdate( 'Y-m-d H:i:s', $start ),
				'ended_at'   => gmdate( 'Y-m-d H:i:s', $end ),
				'source'     => $source,
				'ref'        => $ref,
			) );
			return array( 'story' => $name, 'recorded' => true, 'happened' => 'Recorded a test run of ' . Estimates::time_label( (int) round( $seconds / 60 ) ) . " on $name." );
		} );
	}

	/** A time given as ISO 8601 (or anything strtotime reads, taken as UTC), as seconds; null when none was given. */
	private static function moment( $given, string $field ): ?int {
		if ( null === $given || '' === trim( (string) $given ) ) {
			return null;
		}
		$text = trim( (string) $given );
		$t    = is_numeric( $text ) ? (int) $text : strtotime( $text . ( preg_match( '/(Z|[+-]\d\d:?\d\d|UTC)$/i', $text ) ? '' : ' UTC' ) );
		if ( ! $t ) {
			throw new Error( 'invalid', "$field isn't a time: send it like 2026-12-03T14:05:00Z.", 400 );
		}
		return $t;
	}

	/** Only the test command and its arguments; a variable set before it could hold a secret, so it goes. */
	private static function command( string $c ): string {
		return substr( preg_replace( '/^(\s*[A-Za-z_][A-Za-z0-9_]*=\S*\s+)+/', '', $c ), 0, 200 );
	}

	/**
	 * Each story's test waiting (DSP-130): the union of its runs' parts during which the run's agent had no Active or
	 * review stretch on any story. story id => intervals. $busy is WallClock::busy's memo, shared with the caller. Only
	 * background and reported runs can wait: a run the hook found in a stretch held up that stretch, so it is working
	 * time, and its times are the transcript's clock, not Dispatch's.
	 */
	public static function waiting( array $story_ids, array &$busy ): array {
		$ids = WallClock::ids( $story_ids );
		if ( ! $ids ) {
			return array();
		}
		$in  = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$out = array();
		$runs = Db::rows( "SELECT story_id, user_id, agent, ran_at, ended_at, seconds FROM {test_runs} WHERE story_id IN ($in) AND source <> 'hook'", ...$ids );
		WallClock::read_busy( array_values( array_unique( array_map( fn( $r ) => WallClock::who( $r['user_id'], $r['agent'] ), $runs ) ) ), $busy );
		foreach ( $runs as $r ) {
			$from = WallClock::time( $r['ran_at'] );
			$to   = $r['ended_at'] ? WallClock::time( $r['ended_at'] ) : $from + (int) $r['seconds'];
			$own  = WallClock::union( array_map( fn( $b ) => array( $b[0], $b[1] ), WallClock::busy( WallClock::who( $r['user_id'], $r['agent'] ), $busy ) ) );
			$out[ (int) $r['story_id'] ] = array_merge( $out[ (int) $r['story_id'] ] ?? array(), WallClock::minus( array( array( $from, $to ) ), $own ) );
		}
		return array_map( array( WallClock::class, 'union' ), $out );
	}

	/**
	 * A story's test runs: how many and their minutes, by dev and review, and the last whole-suite run that passed
	 * (so a reviewer sees it ran and needn't run it again). Null when the hook found none.
	 */
	public static function of_story( int $story_id ): ?array {
		return self::of_stories( array( $story_id ) )[ $story_id ] ?? null;
	}

	/** of_story for many stories in a few queries, by story id; a story with no runs is left out. */
	public static function of_stories( array $story_ids ): array {
		$ids = implode( ',', array_map( 'intval', $story_ids ) );
		if ( '' === $ids ) {
			return array();
		}
		$out = array();
		$sec = array();
		foreach ( Db::rows( "SELECT story_id, kind, COUNT(*) n, SUM(seconds) seconds, SUM(whole) whole FROM {test_runs} WHERE story_id IN ($ids) GROUP BY story_id, kind" ) as $r ) {
			$id          = (int) $r['story_id'];
			$out[ $id ] ??= array( 'runs' => 0, 'minutes' => 0, 'whole_runs' => 0, 'dev' => array( 'runs' => 0, 'minutes' => 0 ), 'review' => array( 'runs' => 0, 'minutes' => 0 ) );
			$out[ $id ][ $r['kind'] ] = array( 'runs' => (int) $r['n'], 'minutes' => (int) round( $r['seconds'] / 60 ) );
			$out[ $id ]['runs']       += (int) $r['n'];
			$out[ $id ]['whole_runs'] += (int) $r['whole'];
			$sec[ $id ]                = ( $sec[ $id ] ?? 0 ) + (int) $r['seconds'];
		}
		if ( ! $out ) {
			return array();
		}
		$busy    = array();
		// The part of that time its agents had nothing else on: what the story waited on its own tests (DSP-130).
		$waiting = self::waiting( array_keys( $out ), $busy );
		$passes  = array();
		$tested  = implode( ',', array_keys( $out ) );
		foreach ( Db::rows( "SELECT story_id, agent, kind, command, seconds, ran_at FROM (SELECT story_id, agent, kind, command, seconds, ran_at, ROW_NUMBER() OVER (PARTITION BY story_id ORDER BY ran_at DESC, id DESC) nth FROM {test_runs} WHERE story_id IN ($tested) AND whole = 1 AND passed = 1) t WHERE nth = 1" ) as $pass ) {
			$passes[ (int) $pass['story_id'] ] = $pass;
		}
		foreach ( $out as $id => &$t ) {
			$t['minutes']         = (int) round( $sec[ $id ] / 60 );
			$t['waiting_minutes'] = (int) round( WallClock::total( $waiting[ $id ] ?? array() ) / 60 );
			$pass                 = $passes[ $id ] ?? null;
			$t['whole_passed']    = $pass ? array(
				'at'      => Projects::iso( $pass['ran_at'] ),
				'agent'   => $pass['agent'],
				'kind'    => $pass['kind'],
				'command' => $pass['command'],
				'minutes' => (int) round( $pass['seconds'] / 60 ),
			) : null;
		}
		unset( $t );
		return $out;
	}

	/**
	 * Test time by story type for the calibration page: of the finished stories with points, how many had test runs
	 * measured, the runs a story, and test minutes a point for dev and review beside the working minutes a point.
	 */
	public static function by_type( int $project_id ): array {
		$rows = Db::rows(
			"SELECT s.type, COUNT(DISTINCT s.id) stories, SUM(s.points) points, SUM(s.active_seconds) active,
				SUM(t.runs) runs, SUM(t.dev) dev, SUM(t.review) review, SUM(t.whole) whole, COUNT(t.story_id) tested
			FROM {stories} s LEFT JOIN (
				SELECT story_id, COUNT(*) runs, SUM(IF(kind = 'dev', seconds, 0)) dev, SUM(IF(kind = 'review', seconds, 0)) review, SUM(whole) whole
				FROM {test_runs} WHERE project_id = %d GROUP BY story_id
			) t ON t.story_id = s.id
			WHERE s.project_id = %d AND s.status = 'done' AND s.type NOT IN ('epic', 'overhead') AND s.points IS NOT NULL AND s.untimed = 0 AND s.sized_after = 0
			GROUP BY s.type ORDER BY s.type",
			$project_id, $project_id
		);
		$per = fn( $v, $points ) => $points > 0 ? round( $v / $points, 1 ) : null;
		$out = array();
		foreach ( $rows as $r ) {
			if ( ! (int) $r['tested'] ) {
				continue;
			}
			$out[] = array(
				'type'                       => $r['type'],
				'stories'                    => (int) $r['stories'],
				'tested'                     => (int) $r['tested'],
				'runs_per_story'             => round( $r['runs'] / $r['tested'], 1 ),
				'whole_runs'                 => (int) $r['whole'],
				'test_minutes_per_point'     => $per( $r['dev'] / 60, (int) $r['points'] ),
				'review_test_minutes_per_point' => $per( $r['review'] / 60, (int) $r['points'] ),
				'working_minutes_per_point'  => $per( $r['active'] / 60, (int) $r['points'] ),
			);
		}
		return $out;
	}
}
