<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

use Dispatch\Actor;
use Dispatch\Db;

/**
 * One proportional points scale for every project (DSP-246, decision 825). Each size is about that many 1s of work, and
 * since every project's agents work at the same pace, a point is the same work everywhere: measured, about
 * MINUTES_PER_POINT minutes of agent working time. Sizing still compares with stories, never minutes: the minutes only
 * pick the reference stories for each size (finished stories whose measured work puts them there), say how far a
 * project's points have run from the scale, and what a finished story's work measured.
 */
final class Scale {

	/** About how many minutes of agent working time a point has been: a 1 took about this in every project (2026-12-15). */
	const MINUTES_PER_POINT = 3;
	/** Reference stories named per size. */
	const PER_SIZE = 2;
	/** Within this factor either way, a project's points match the scale. */
	const CLOSE = 1.25;
	/** Timed stories a project needs before the briefing says how its points have run against the scale. */
	const DRIFT_MIN = 15;

	/** The size a story's measured work puts it at: the nearest on the scale, on the logarithms; null under a minute. */
	public static function measured( int $minutes ): ?int {
		if ( $minutes < 1 ) {
			return null;
		}
		$x    = log( $minutes / self::MINUTES_PER_POINT );
		$best = null;
		foreach ( array_map( 'intval', Estimates::POINTS ) as $p ) {
			if ( null === $best || abs( log( $p ) - $x ) < abs( log( $best ) - $x ) ) {
				$best = $p;
			}
		}
		return $best;
	}

	/**
	 * Every finished, timed story the actor can see, with its measured minutes (busy time where every stretch measured
	 * it, else working time), in one query. Left out like calibration leaves them out: untimed, sized after, uncertain
	 * or a low bound.
	 */
	private static function timed( Actor $actor ): array {
		$rows = Db::rows(
			"SELECT s.id, s.project_id, p.pkey, p.private, p.created_by_user, s.number, s.title, COALESCE(s.rescoped_points, s.points) points, s.active_seconds,
				COUNT(t.id) stretches, COUNT(t.busy_seconds) busy_n, SUM(t.busy_seconds) busy
			FROM {stories} s JOIN {projects} p ON p.id = s.project_id LEFT JOIN {tokens} t ON t.story_id = s.id AND t.kind = 'dev'
			WHERE s.status = 'done' AND s.type NOT IN ('epic', 'overhead') AND s.points IS NOT NULL AND s.untimed = 0 AND s.first_claimed_at IS NOT NULL
				AND s.sized_after = 0 AND s.time_uncertain = 0 AND s.low_bound = 0
			GROUP BY s.id"
		);
		$seen = array();
		$out  = array();
		foreach ( $rows as $r ) {
			$pid = (int) $r['project_id'];
			$seen[ $pid ] ??= Projects::can_see( $actor, array( 'id' => $pid, 'private' => $r['private'], 'created_by_user' => $r['created_by_user'] ) );
			$busy    = (int) $r['stretches'] > 0 && (int) $r['busy_n'] === (int) $r['stretches'];
			$minutes = (int) round( ( $busy ? (int) $r['busy'] : (int) $r['active_seconds'] ) / 60 );
			if ( $seen[ $pid ] && $minutes > 0 ) {
				$out[] = array( 'project_id' => $pid, 'key' => "{$r['pkey']}-{$r['number']}", 'title' => $r['title'], 'points' => (int) $r['points'], 'minutes' => $minutes );
			}
		}
		return $out;
	}

	/**
	 * Reference stories per size, keyed by points: up to PER_SIZE finished stories whose measured work puts them at that
	 * size, nearest its middle, the project's own first and then other projects the actor can see ($own_only: the
	 * project's alone, for its anchors doc). Each: key, title, minutes.
	 */
	public static function references( Actor $actor, int $project_id, bool $own_only = false ): array {
		$by = array();
		foreach ( self::timed( $actor ) as $s ) {
			$own = $s['project_id'] === $project_id;
			if ( $own_only && ! $own ) {
				continue;
			}
			$size = self::measured( $s['minutes'] );
			// The project's own come first; within each, the nearest the size's middle, then the lower key.
			$by[ $size ][] = $s + array( 'rank' => array( $own ? 0 : 1, abs( log( $s['minutes'] / ( $size * self::MINUTES_PER_POINT ) ) ), $s['key'] ) );
		}
		$out = array();
		foreach ( array_map( 'intval', Estimates::POINTS ) as $p ) {
			if ( empty( $by[ $p ] ) ) {
				continue;
			}
			usort( $by[ $p ], fn( $a, $b ) => $a['rank'][0] <=> $b['rank'][0] ?: ( $a['rank'][1] <=> $b['rank'][1] ?: strnatcmp( $a['rank'][2], $b['rank'][2] ) ) );
			$out[ $p ] = array_map( fn( $s ) => array( 'key' => $s['key'], 'title' => $s['title'], 'minutes' => $s['minutes'] ), array_slice( $by[ $p ], 0, self::PER_SIZE ) );
		}
		return $out;
	}

	/**
	 * How the project's points have run against the scale: above 1 they were bigger than the work (a story sized 8 was
	 * less than eight 1s of it), below 1 smaller. From the geometric mean of its timed stories' minutes per point; null
	 * under DRIFT_MIN of them.
	 */
	public static function drift( Actor $actor, int $project_id ): ?float {
		$mine = array_values( array_filter( self::timed( $actor ), fn( $s ) => $s['project_id'] === $project_id ) );
		if ( count( $mine ) < self::DRIFT_MIN ) {
			return null;
		}
		$logs = array_map( fn( $s ) => log( $s['minutes'] / $s['points'] ), $mine );
		return round( self::MINUTES_PER_POINT / exp( array_sum( $logs ) / count( $logs ) ), 2 );
	}

	/** The briefing's line (references): one reference story per size, and how the project's points have run. */
	public static function line( Actor $actor, int $project_id, string $pkey ): ?string {
		$refs = self::references( $actor, $project_id );
		if ( ! $refs ) {
			return null;
		}
		$sizes = implode( ', ', array_map( fn( $p, $list ) => "$p: {$list[0]['key']}", array_keys( $refs ), $refs ) );
		$drift = self::drift( $actor, $project_id );
		$how   = null === $drift ? '' : ( $drift >= self::CLOSE ? " $pkey's points have run about {$drift}x bigger than the work: size smaller."
			: ( $drift <= 1 / self::CLOSE ? " $pkey's points have run about " . round( 1 / $drift, 1 ) . 'x smaller than the work: size bigger.' : " $pkey's points match the scale." ) );
		return "One scale for every project, each size about that many 1s of work. Real stories at each size, by measured work: $sizes.$how get_briefing with only: calibration names more.";
	}

	/** triage's and add_story's like: the reference stories at the size given and either side. */
	public static function like( Actor $actor, int $project_id, int $points ): ?string {
		$refs  = self::references( $actor, $project_id );
		$scale = array_map( 'intval', Estimates::POINTS );
		$at    = array_search( $points, $scale, true );
		if ( false === $at || empty( $refs[ $points ] ) ) {
			return null;
		}
		$name = fn( array $s ) => $s['key'] . ' (' . self::cut( $s['title'] ) . ')';
		$out  = self::a( $points ) . " $points is about $points " . ( 1 === $points ? '1' : '1s' ) . ' of work, like ' . implode( ' and ', array_map( $name, $refs[ $points ] ) ) . '.';
		foreach ( array( $scale[ $at - 1 ] ?? null, $scale[ $at + 1 ] ?? null ) as $p ) {
			if ( null !== $p && ! empty( $refs[ $p ] ) ) {
				$out .= ' ' . self::a( $p ) . " $p: " . $name( $refs[ $p ][0] ) . '.';
			}
		}
		return $out;
	}

	/** The size a story's measured work puts it at, from its own time; null when it has none yet. */
	public static function of_story( int $story_id ): ?int {
		$r = Db::row( "SELECT s.active_seconds, COUNT(t.id) stretches, COUNT(t.busy_seconds) busy_n, SUM(t.busy_seconds) busy FROM {stories} s LEFT JOIN {tokens} t ON t.story_id = s.id AND t.kind = 'dev' WHERE s.id = %d GROUP BY s.id", $story_id );
		if ( ! $r ) {
			return null;
		}
		$busy = (int) $r['stretches'] > 0 && (int) $r['busy_n'] === (int) $r['stretches'];
		return self::measured( (int) round( ( $busy ? (int) $r['busy'] : (int) $r['active_seconds'] ) / 60 ) );
	}

	/** "A 5", "An 8". */
	public static function a( int $points ): string {
		return 8 === $points ? 'An' : 'A';
	}

	private static function cut( string $title ): string {
		return mb_strlen( $title ) > 70 ? rtrim( mb_substr( $title, 0, 69 ) ) . '…' : $title;
	}
}
