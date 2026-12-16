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
 * How long each size of story really takes (DSP-42), by the method agreed in DSP-21 (docs/second-slice.md, "What a
 * forecast needs"): the finished stories' times, busy time (DSP-46) where every stretch measured it and working time
 * otherwise. Low bounds (marked by the owner or lead) and uncertain times are counted and listed but left out of the
 * figures. A size shows its median and 85th percentile only after MIN_PER_SIZE timed stories, and no size shows any
 * under MIN_IN_ALL in all: then it is the list alone. Untimed stories (done outside Dispatch) have no time and are left
 * out. The fitted curve before a size has enough, tokens priced by kind and waiting time are DSP-114.
 */
final class Calibration {

	/** Timed stories a size needs before its own median and 85th percentile are shown. */
	const MIN_PER_SIZE = 5;
	/** Timed stories the project needs before any figure is shown: under this, the list alone. */
	const MIN_IN_ALL = 15;
	/** Stories a group of hindsight estimates needs before its bias is shown (DSP-139). */
	const BIAS_MIN = 3;
	/** Timed stories with hindsight a project needs before its forecast goes by them (DSP-139). */
	const HINDSIGHT_MIN = 15;
	/** How far an epic's or type's estimates must miss, either way, before triage mentions it (DSP-140). */
	const HINT_AT = 1.3;

	public static function get( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'see calibration' );
		$project = Projects::row( $actor, $project_key );
		[ 'stories' => $stories, 'timed' => $timed, 'enough' => $enough, 'curve' => $curve, 'sizes' => $sizes, 'hindsight' => $hindsight, 'forecast' => $forecast ] = self::figures( (int) $project['id'], $project['pkey'] );
		return array(
			'project' => $project['pkey'],
			'timed'   => count( $timed ),
			'note'    => $enough
				? 'Median and 85th percentile per size, in minutes, from sizes with ' . self::MIN_PER_SIZE . ' or more timed stories. Low bounds and uncertain times are counted (left_out) but not in the figures.'
				: 'Only ' . count( $timed ) . ' timed ' . ( 1 === count( $timed ) ? 'story' : 'stories' ) . ' so far: too few for figures (they start at ' . self::MIN_IN_ALL . '), so this is the list alone.',
			'sizes'   => $sizes,
			// DSP-139: how estimates miss, and the same figures by hindsight size, and which of the two forecasts.
			'bias'         => self::bias( (int) $project['id'], $project['pkey'] ),
			'by_hindsight' => $hindsight,
			'forecast'     => $forecast,
			// DSP-245: finished stories to use as the project's anchors, per size.
			'anchor_picks' => self::anchor_picks( $timed, $forecast ),
			// DSP-133: the work changed (re-scoped) apart from the size judged badly (mis-estimated).
			'rescoped'     => count( array_filter( $stories, fn( $s ) => $s['rescoped'] ) ),
			'misestimated' => $enough ? self::misestimated( $timed ) : null,
			'curve'   => $curve,
			'tokens'  => self::tokens( (int) $project['id'] ),
			'overhead' => self::overhead( (int) $project['id'] ),
			'reviews' => self::reviews( (int) $project['id'] ),
			'tests'   => TestRuns::by_type( (int) $project['id'] ), // DSP-120
			'waiting' => self::waiting( (int) $project['id'] ),
			// DSP-130: every agent's work and waiting intervals on the project, overlap counted once.
			'wall_clock' => array( 'minutes' => WallClock::project( (int) $project['id'] ) ),
			// DSP-131: what is done and left in the project's measured-size unit, the rate, finish and burndown.
			'measured'   => Measure::of_project( $project ),
			'stories' => $stories,
		);
	}

	/**
	 * A project's finished, timed stories and the figures from them: per size by first estimate, the curve, the same by
	 * hindsight size, and the forecast. What get() reports, and what sizing a story is told (times()).
	 */
	private static function figures( int $project_id, string $pkey ): array {
		// A story sized after it closed (sized_after, DSP-152) was never estimated before the work, so its points and time
		// say nothing about how sizes turn out: it is left out here and in every figure below, like one closed untimed.
		$rows    = Db::rows(
			"SELECT s.id, s.number, s.title, s.type, s.points, s.rescoped_points, s.hindsight_points, s.active_seconds, s.time_uncertain, s.low_bound, s.closed_at,
				COUNT(t.id) stretches, COUNT(t.busy_seconds) busy_n, SUM(t.busy_seconds) busy
			FROM {stories} s LEFT JOIN {tokens} t ON t.story_id = s.id AND t.kind = 'dev'
			WHERE s.project_id = %d AND s.status = 'done' AND s.type NOT IN ('epic', 'overhead') AND s.points IS NOT NULL AND s.untimed = 0 AND s.first_claimed_at IS NOT NULL AND s.sized_after = 0
			GROUP BY s.id ORDER BY COALESCE(s.rescoped_points, s.points), s.number",
			$project_id
		);
		$stories = array();
		$wall    = WallClock::of( array_column( $rows, 'id' ) ); // DSP-128
		foreach ( $rows as $r ) {
			$busy      = (int) $r['stretches'] > 0 && (int) $r['busy_n'] === (int) $r['stretches'];
			$left_out  = $r['low_bound'] ? 'low bound' : ( $r['time_uncertain'] ? 'uncertain' : null );
			$stories[] = array(
				'key'      => "$pkey-{$r['number']}",
				'title'    => $r['title'],
				'type'     => $r['type'],
				// At its re-scoped size when the work changed after it started (DSP-133); estimated is the first.
				'points'   => (int) ( $r['rescoped_points'] ?: $r['points'] ),
				'estimated' => (int) $r['points'],
				'rescoped' => null !== $r['rescoped_points'],
				'hindsight' => null === $r['hindsight_points'] ? null : (int) $r['hindsight_points'],
				'minutes'  => (int) round( ( $busy ? (int) $r['busy'] : (int) $r['active_seconds'] ) / 60 ),
				'measure'  => $busy ? 'busy' : 'working',
				'left_out' => $left_out,
				// The wall clock, first claim to close, with the waits (for review, blocked) left out.
				'wall_minutes'   => $wall[ (int) $r['id'] ]['minutes'] ?? null,
				'waited_minutes' => isset( $wall[ (int) $r['id'] ] ) ? $wall[ (int) $r['id'] ]['waiting_for_review_minutes'] + $wall[ (int) $r['id'] ]['blocked_minutes'] : null,
			);
		}
		$timed = array_values( array_filter( $stories, fn( $s ) => null === $s['left_out'] ) );
		$enough = count( $timed ) >= self::MIN_IN_ALL;
		$curve  = $enough ? self::curve( $timed ) : null;
		$sizes  = array();
		foreach ( array_unique( array_column( $stories, 'points' ) ) as $p ) {
			$times = array_column( array_filter( $timed, fn( $s ) => $p === $s['points'] ), 'minutes' );
			// Wall clock from every finished story of the size: its time doesn't depend on how well the work was timed.
			$walls = array_values( array_filter( array_column( array_filter( $stories, fn( $s ) => $p === $s['points'] ), 'wall_minutes' ), 'is_int' ) );
			$shown = $enough && count( $times ) >= self::MIN_PER_SIZE;
			$sizes[] = array(
				'points'         => $p,
				'timed'          => count( $times ),
				'left_out'       => count( array_filter( $stories, fn( $s ) => $p === $s['points'] && null !== $s['left_out'] ) ),
				'median_minutes' => $shown ? self::percentile( $times, 50 ) : null,
				'p85_minutes'    => $shown ? self::percentile( $times, 85 ) : null,
				// DSP-114: from the curve across every size until the size has its own figures.
				'fitted'         => ! $shown && $curve ? self::from_curve( $curve, $p ) : null,
				// DSP-128: first claim to close, waits for review and Blocked left out; the story's own test waiting in (DSP-130).
				'wall'           => $walls ? array(
					'stories'         => count( $walls ),
					'median_minutes'  => self::percentile( $walls, 50 ),
					'average_minutes' => (int) round( array_sum( $walls ) / count( $walls ) ),
				) : null,
			);
		}
		[ $hindsight, $forecast ] = self::by_hindsight( $timed, $sizes, $curve );
		return compact( 'stories', 'timed', 'enough', 'curve', 'sizes', 'hindsight', 'forecast' );
	}

	/**
	 * Working minutes per size, for sizing a story (DSP-245): the project's forecast (by hindsight size once it has
	 * enough), keyed by points, each with its median and 85th percentile. Empty while it has too few timed stories.
	 */
	public static function times( int $project_id, string $pkey ): array {
		$f = self::figures( $project_id, $pkey );
		return $f['enough'] ? array_column( $f['forecast']['sizes'], null, 'points' ) : array();
	}

	/**
	 * The same across the site's projects, for a project with too few timed stories of its own: per size, the median of
	 * the projects' medians and of their 85th percentiles, and how many projects. Kept for an hour.
	 */
	public static function site_times(): array {
		$kept = get_transient( 'dispatch_site_times' );
		if ( is_array( $kept ) ) {
			return $kept;
		}
		$per = array();
		foreach ( Db::rows( 'SELECT id, pkey FROM {projects}' ) as $p ) {
			foreach ( self::times( (int) $p['id'], $p['pkey'] ) as $points => $z ) {
				$per[ $points ][] = $z;
			}
		}
		ksort( $per );
		$out = array();
		foreach ( $per as $points => $list ) {
			$out[ $points ] = array( 'points' => $points, 'median_minutes' => self::percentile( array_column( $list, 'median_minutes' ), 50 ), 'p85_minutes' => self::percentile( array_column( $list, 'p85_minutes' ), 50 ), 'projects' => count( $list ) );
		}
		set_transient( 'dispatch_site_times', $out, HOUR_IN_SECONDS );
		return $out;
	}

	/** The briefing's line on what each size has taken (DSP-245): the project's own, else the site's; null with neither. */
	public static function times_line( int $project_id, string $pkey ): ?string {
		$own  = self::times( $project_id, $pkey );
		$list = $own ?: self::site_times();
		if ( ! $list ) {
			return null;
		}
		ksort( $list );
		$sizes = implode( ', ', array_map( fn( $z ) => "{$z['points']}: {$z['median_minutes']} ({$z['p85_minutes']})", $list ) );
		return ( $own ? "Working minutes per size in $pkey, the median (85th percentile): $sizes."
			: "$pkey has too few timed stories for times of its own; across this site's projects, working minutes per size, the median (85th percentile): $sizes." )
			. ' Size by the anchors, not by time: this is what each size has taken.';
	}

	/** What a story of $points has taken (DSP-245), for triage's answer: the project's own figure, else the site's. */
	private static function time_for( int $project_id, string $pkey, int $points ): ?string {
		$own = self::times( $project_id, $pkey )[ $points ] ?? null;
		if ( $own ) {
			return self::a( $points ) . " $points in $pkey has taken {$own['median_minutes']} min of working time (85% within {$own['p85_minutes']}).";
		}
		$site = self::site_times()[ $points ] ?? null;
		return $site ? self::a( $points ) . " $points has taken {$site['median_minutes']} min of working time across this site's projects (85% within {$site['p85_minutes']}); $pkey has no figure of its own for a $points yet." : null;
	}

	/**
	 * Finished stories to use as the project's anchors (DSP-245): per size, up to two whose estimate held in hindsight,
	 * not re-scoped, timed nearest the size's forecast median.
	 */
	private static function anchor_picks( array $timed, array $forecast ): array {
		$mid = array_column( $forecast['sizes'], 'median_minutes', 'points' );
		$out = array();
		foreach ( array_map( 'intval', Estimates::POINTS ) as $p ) {
			$held = array_values( array_filter( $timed, fn( $s ) => $p === $s['hindsight'] && $p === $s['estimated'] && ! $s['rescoped'] ) );
			if ( ! $held ) {
				continue;
			}
			$m = $mid[ $p ] ?? self::percentile( array_column( $held, 'minutes' ), 50 );
			usort( $held, fn( $a, $b ) => abs( $a['minutes'] - $m ) <=> abs( $b['minutes'] - $m ) ?: strnatcmp( $a['key'], $b['key'] ) );
			foreach ( array_slice( $held, 0, 2 ) as $s ) {
				$out[] = array( 'points' => $p, 'key' => $s['key'], 'title' => $s['title'], 'minutes' => $s['minutes'] );
			}
		}
		return $out;
	}

	/** What calibration's summary keeps (DSP-182): the headline figures, how estimates miss, and the waits. */
	const SUMMARY = array( 'timed', 'note', 'sizes', 'bias', 'forecast', 'rescoped', 'misestimated', 'waiting', 'overhead' );

	/**
	 * Calibration summed up for the full briefing (DSP-182): SUMMARY, with bias's overall, by type and by epic and its
	 * lines, and where the rest is. The whole (every timed story, tokens, reviews, tests, the curve, wall clock and
	 * measured) is get_briefing with only: calibration, and the calibration page.
	 */
	public static function summary( array $whole ): array {
		$out = array_intersect_key( $whole, array_flip( self::SUMMARY ) );
		if ( null === ( $out['overhead'] ?? null ) ) {
			unset( $out['overhead'] ); // no overhead cards: nothing to say
		}
		if ( isset( $out['bias'] ) ) {
			$out['bias'] = array_intersect_key( $out['bias'], array_flip( array( 'stories', 'overall', 'by_type', 'by_epic', 'lines' ) ) );
		}
		return $out + array( 'whole' => 'get_briefing(project, only: calibration) gives all of it: every timed story, by_hindsight, the curve, tokens, reviews, tests and wall_clock.' );
	}

	/**
	 * The timed stories at their hindsight size (DSP-139): per size, how many and their median and 85th percentile
	 * (from MIN_PER_SIZE of them, else from a curve fitted to them all once there are HINDSIGHT_MIN), beside the figures
	 * by first estimate. The forecast for work not started goes by these once there are HINDSIGHT_MIN, since a size
	 * judged knowing the work is a cleaner measure; until then by the first estimates' figures.
	 * @return array{array, array} the figures by hindsight size, and the forecast
	 */
	private static function by_hindsight( array $timed, array $sizes, ?array $curve ): array {
		$hind = array_map( fn( $s ) => array( 'points' => $s['hindsight'] ) + $s, array_values( array_filter( $timed, fn( $s ) => null !== $s['hindsight'] ) ) );
		$enough = count( $hind ) >= self::HINDSIGHT_MIN;
		$h_curve = $enough ? self::curve( $hind ) : null;
		$out     = array();
		$values  = array_unique( array_column( $hind, 'points' ) );
		sort( $values );
		foreach ( $values as $p ) {
			$times = array_column( array_filter( $hind, fn( $s ) => $p === $s['points'] ), 'minutes' );
			$own   = count( $times ) >= self::MIN_PER_SIZE;
			$out[] = array(
				'points'         => $p,
				'timed'          => count( $times ),
				'median_minutes' => $own ? self::percentile( $times, 50 ) : null,
				'p85_minutes'    => $own ? self::percentile( $times, 85 ) : null,
				'fitted'         => ! $own && $h_curve ? self::from_curve( $h_curve, $p ) : null,
			);
		}
		$figures = fn( array $z ) => null !== $z['median_minutes']
			? array( 'points' => $z['points'], 'median_minutes' => $z['median_minutes'], 'p85_minutes' => $z['p85_minutes'], 'from' => 'size' )
			: ( $z['fitted'] ? array( 'points' => $z['points'] ) + $z['fitted'] + array( 'from' => 'curve' ) : null );
		$by       = $enough ? 'hindsight' : 'estimate';
		$forecast = array(
			'by'     => $by,
			'note'   => $enough
				? 'Forecast from hindsight sizes: ' . count( $hind ) . ' timed stories have hindsight, enough (' . self::HINDSIGHT_MIN . ') to go by what each size really was.'
				: 'Forecast from first estimates: ' . count( $hind ) . ' timed ' . ( 1 === count( $hind ) ? 'story has' : 'stories have' ) . ' hindsight; it goes by hindsight sizes from ' . self::HINDSIGHT_MIN . '.',
			'curve'  => $enough ? $h_curve : $curve,
			'sizes'  => array_values( array_filter( array_map( $figures, $enough ? $out : $sizes ) ) ),
		);
		return array( array( 'stories' => count( $hind ), 'sizes' => $out, 'curve' => $h_curve ), $forecast );
	}

	/**
	 * How estimates miss (DSP-139): for finished stories with hindsight, hindsight over the first estimate (the re-scoped
	 * size where there is one, since the work's growth is counted there), as a geometric mean with its count: overall,
	 * by type, by epic and by estimator (the agent that set its points: they can't change once work starts). A group shows from BIAS_MIN stories. Above 1,
	 * the estimates ran low.
	 */
	public static function bias( int $project_id, string $pkey ): array {
		$rows = Db::rows(
			"SELECT s.type, s.points, s.rescoped_points, s.hindsight_points, e.number epic, e.title epic_title,
				(SELECT h.agent FROM {history} h WHERE h.object_type = 'story' AND h.object_id = s.id AND h.field = 'points' ORDER BY h.id DESC LIMIT 1) estimator
			FROM {stories} s LEFT JOIN {stories} e ON e.id = s.parent_id
			WHERE s.project_id = %d AND s.status = 'done' AND s.type NOT IN ('epic', 'overhead') AND s.points REGEXP '^[0-9]+$' AND s.hindsight_points IS NOT NULL AND s.sized_after = 0",
			$project_id
		);
		$ratios = array();
		foreach ( $rows as $r ) {
			$base     = (int) ( $r['rescoped_points'] ?: $r['points'] );
			$ratios[] = $r + array( 'ratio' => (int) $r['hindsight_points'] / max( 1, $base ) );
		}
		$mean  = fn( array $g ) => round( exp( array_sum( array_map( fn( $x ) => log( $x['ratio'] ), $g ) ) / count( $g ) ), 2 );
		$group = function ( string $field, callable $name ) use ( $ratios, $mean ) {
			$by = array();
			foreach ( $ratios as $x ) {
				if ( null !== $x[ $field ] && '' !== (string) $x[ $field ] ) {
					$by[ (string) $x[ $field ] ][] = $x;
				}
			}
			$out = array();
			foreach ( $by as $k => $g ) {
				if ( count( $g ) >= self::BIAS_MIN ) {
					$out[] = array( 'name' => $name( (string) $k, $g ), 'ratio' => $mean( $g ), 'stories' => count( $g ) );
				}
			}
			usort( $out, fn( $a, $b ) => $b['stories'] <=> $a['stories'] ?: strcmp( $a['name'], $b['name'] ) );
			return $out;
		};
		$overall = count( $ratios ) >= self::BIAS_MIN ? array( 'ratio' => $mean( $ratios ), 'stories' => count( $ratios ) ) : null;
		$types   = $group( 'type', fn( $k ) => $k );
		$epics   = $group( 'epic', fn( $k ) => "$pkey-$k" );
		$agents  = $group( 'estimator', fn( $k ) => $k );
		$lines   = array();
		if ( $overall ) {
			$lines[] = self::bias_line( 'Estimates', $overall );
		}
		foreach ( $types as $g ) {
			$lines[] = self::bias_line( 'Estimates of ' . self::plural( $g['name'] ), $g );
		}
		foreach ( $epics as $g ) {
			$lines[] = self::bias_line( "Estimates in {$g['name']}", $g );
		}
		foreach ( $agents as $g ) {
			$lines[] = self::bias_line( "{$g['name']}'s estimates", $g );
		}
		return array( 'stories' => count( $ratios ), 'overall' => $overall, 'by_type' => $types, 'by_epic' => $epics, 'by_estimator' => $agents, 'lines' => $lines );
	}

	private static function plural( string $type ): string {
		return str_ends_with( $type, 'y' ) ? substr( $type, 0, -1 ) . 'ies' : $type . 's';
	}

	/**
	 * What triage and add_story answer with when a story is sized. bias (DSP-140): when the story's epic, else its type,
	 * has estimates that missed by HINT_AT or more either way, how much, and the size on the points scale nearest its
	 * points times that. time (DSP-245): what a story of its size has taken, the project's own figure or else the site's.
	 * split (DSP-245): a 21 or 34 is usually an epic not yet split. Only suggestions: the estimate stays as given.
	 * @param array $story the story as the tool answers (key, type, points, parent)
	 */
	public static function hint( Actor $actor, array $story ): array {
		if ( ! isset( $story['key'], $story['points'] ) ) { // not sized, or an epic: sized by its pieces
			return array();
		}
		$row  = Stories::row( $actor, $story['key'] );
		$story['type'] = $row['type']; // a brief answer leaves it out (DSP-178)
		$p    = (int) $story['points'];
		$out  = array();
		$bias = self::bias( (int) $row['project_id'], $row['pkey'] );
		$far  = fn( ?array $g ) => $g && ( $g['ratio'] >= self::HINT_AT || $g['ratio'] <= 1 / self::HINT_AT );
		$epic = $story['parent'] ? array_column( $bias['by_epic'], null, 'name' )[ $story['parent'] ] ?? null : null;
		$type = array_column( $bias['by_type'], null, 'name' )[ $story['type'] ] ?? null;
		[ $subject, $g ] = $far( $epic ) ? array( "Estimates in {$story['parent']}", $epic ) : ( $far( $type ) ? array( 'Estimates of ' . self::plural( $story['type'] ), $type ) : array( '', null ) );
		if ( $g ) {
			$want = $p * $g['ratio'];
			$near = array_map( 'intval', Estimates::POINTS );
			usort( $near, fn( $a, $b ) => abs( $a - $want ) <=> abs( $b - $want ) ?: $b <=> $a ); // a tie goes to the larger
			$miss = $g['ratio'] > 1 ? round( $g['ratio'], 1 ) . 'x low' : round( 1 / $g['ratio'], 1 ) . 'x high';
			$then = $near[0] === $p ? "$p has tended to stay $p" : "$p in hindsight has tended to be {$near[0]}";
			$out['bias'] = "$subject have run $miss ({$g['stories']} stories); $then.";
		}
		$time = self::time_for( (int) $row['project_id'], $row['pkey'], $p );
		if ( null !== $time ) {
			$out['time'] = $time;
		}
		if ( $p >= self::SPLIT_AT ) {
			$out['split'] = self::a( $p ) . " $p is usually an epic not yet split: once its first pieces are done, the rest has tended to be a 3 to 8 in hindsight. Split it (edit_story with pieces) unless it truly can't be.";
		}
		return $out;
	}

	/** "A 5", "An 8". */
	private static function a( int $points ): string {
		return 8 === $points ? 'An' : 'A';
	}

	/** From this size a story is likely an epic not yet split, and triage says so (DSP-245). */
	const SPLIT_AT = 21;

	/** "Estimates in APP-15 ran 1.6x low (5 stories)": low above 1.05, high below 1/1.05, about right between. */
	private static function bias_line( string $subject, array $g ): string {
		$r    = $g['ratio'];
		$miss = $r >= 1.05 ? 'ran ' . round( $r, 1 ) . 'x low' : ( $r <= 1 / 1.05 ? 'ran ' . round( 1 / $r, 1 ) . 'x high' : 'were about right' );
		return "$subject $miss ({$g['stories']} stories)";
	}

	/** A mis-estimated story took under 1/MISESTIMATED or over MISESTIMATED times its size's typical time. */
	const MISESTIMATED = 2;

	/**
	 * How many timed stories, not re-scoped, took under half or over twice their size's typical time (DSP-133). Typical
	 * is the size's median, or the curve's where the size has too few for its own, from the other timed stories, so one
	 * outlier doesn't set its own bar.
	 */
	public static function misestimated( array $timed ): int {
		$count = 0;
		foreach ( $timed as $i => $story ) {
			if ( $story['rescoped'] || $story['minutes'] <= 0 ) {
				continue;
			}
			$others = $timed;
			unset( $others[ $i ] );
			$same = array_column( array_filter( $others, fn( $o ) => $o['points'] === $story['points'] ), 'minutes' );
			if ( count( $same ) >= self::MIN_PER_SIZE ) {
				$typical = self::percentile( $same, 50 );
			} else {
				$curve   = self::curve( array_values( $others ) );
				$typical = $curve ? self::from_curve( $curve, $story['points'] )['median_minutes'] : 0;
			}
			if ( $typical > 0 && ( $story['minutes'] > $typical * self::MISESTIMATED || $story['minutes'] * self::MISESTIMATED < $typical ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * What each kind of token costs, against an input token: Anthropic's price ratios, the same for every model. A cache
	 * write costs 1.25 for the 5-minute cache and 2 for the 1-hour cache (DSP-117).
	 */
	const WEIGHTS = array( 'input' => 1, 'output' => 5, 'cache_read' => 0.1, 'cache_write' => 1.25, 'cache_write_1h' => 2 );

	/**
	 * One curve across every size (DSP-114): log(minutes) = a + b log(points), fitted by least squares, since task times
	 * have long tails. null with fewer than two sizes. spread is the residuals' standard deviation, on the logarithms.
	 */
	public static function curve( array $timed ): ?array {
		$pts = array_values( array_filter( $timed, fn( $s ) => $s['minutes'] > 0 ) );
		if ( count( array_unique( array_column( $pts, 'points' ) ) ) < 2 ) {
			return null;
		}
		$x  = array_map( fn( $s ) => log( $s['points'] ), $pts );
		$y  = array_map( fn( $s ) => log( $s['minutes'] ), $pts );
		$n  = count( $x );
		$mx = array_sum( $x ) / $n;
		$my = array_sum( $y ) / $n;
		$sxy = 0.0;
		$sxx = 0.0;
		foreach ( $x as $i => $xi ) {
			$sxy += ( $xi - $mx ) * ( $y[ $i ] - $my );
			$sxx += ( $xi - $mx ) ** 2;
		}
		$b   = $sxy / $sxx;
		$a   = $my - $b * $mx;
		$res = 0.0;
		foreach ( $x as $i => $xi ) {
			$res += ( $y[ $i ] - ( $a + $b * $xi ) ) ** 2;
		}
		return array(
			'minutes_at_1_point' => round( exp( $a ), 1 ),
			'exponent'           => round( $b, 3 ),
			'spread'             => round( $n > 2 ? sqrt( $res / ( $n - 2 ) ) : 0.0, 3 ),
			'from'               => $n,
		);
	}

	/** A size's median and 85th percentile from the curve: 85% lies 1.036 spreads above the middle, on the logarithms. */
	public static function from_curve( array $curve, int $points ): array {
		$mid = log( $curve['minutes_at_1_point'] ) + $curve['exponent'] * log( $points );
		return array( 'median_minutes' => (int) round( exp( $mid ) ), 'p85_minutes' => (int) round( exp( $mid + 1.036 * $curve['spread'] ) ) );
	}

	/**
	 * Tokens per point, each kind weighed by its price (WEIGHTS), in input-token equivalents: never the raw total, which
	 * cached reads swamp. By type, and by agent, an agent credited with its share of each story's points by its share of
	 * the story's tokens. From the project's Done stories with points.
	 */
	public static function tokens( int $project_id ): array {
		$rows = Db::rows(
			"SELECT s.id, s.type, COALESCE(s.rescoped_points, s.points) points, t.agent, SUM(t.input) input, SUM(t.output) output, SUM(t.cache_read) cache_read, SUM(t.cache_write) cache_write,
				SUM(COALESCE(t.cache_write_1h, 0)) cache_write_1h, SUM(t.cache_write_1h IS NULL AND t.cache_write > 0) unsplit
			FROM {tokens} t JOIN {stories} s ON s.id = t.story_id
			WHERE s.project_id = %d AND s.status = 'done' AND s.type NOT IN ('epic', 'overhead') AND s.points IS NOT NULL AND t.kind = 'dev' AND s.sized_after = 0
			GROUP BY s.id, t.agent",
			$project_id
		);
		$story   = array();
		$unsplit = 0;
		foreach ( $rows as $r ) {
			// A stretch counted before the hook told the two caches apart has no 1-hour part, so it is priced at 5 minutes.
			$weighted = self::weighed( $r );
			$unsplit += (int) $r['unsplit'];
			$story[ $r['id'] ]['type']           = $r['type'];
			$story[ $r['id'] ]['points']         = (int) $r['points'];
			$story[ $r['id'] ]['agents'][ $r['agent'] ] = ( $story[ $r['id'] ]['agents'][ $r['agent'] ] ?? 0 ) + $weighted;
		}
		$by_type  = array();
		$by_agent = array();
		foreach ( $story as $s ) {
			$total = array_sum( $s['agents'] );
			$by_type[ $s['type'] ]['tokens'] = ( $by_type[ $s['type'] ]['tokens'] ?? 0 ) + $total;
			$by_type[ $s['type'] ]['points'] = ( $by_type[ $s['type'] ]['points'] ?? 0 ) + $s['points'];
			$by_type[ $s['type'] ]['stories'] = ( $by_type[ $s['type'] ]['stories'] ?? 0 ) + 1;
			foreach ( $s['agents'] as $agent => $t ) {
				$by_agent[ $agent ]['tokens'] = ( $by_agent[ $agent ]['tokens'] ?? 0 ) + $t;
				$by_agent[ $agent ]['points'] = ( $by_agent[ $agent ]['points'] ?? 0 ) + ( $total > 0 ? $s['points'] * $t / $total : 0 );
				$by_agent[ $agent ]['stories'] = ( $by_agent[ $agent ]['stories'] ?? 0 ) + 1;
			}
		}
		$per = fn( array $g, string $name, string $key ) => array( $key => $name, 'stories' => $g['stories'], 'per_point' => $g['points'] > 0 ? (int) round( $g['tokens'] / $g['points'] ) : null );
		ksort( $by_type );
		ksort( $by_agent );
		return array(
			'unit'     => 'input-token equivalents per point: input 1, output 5, cache read 0.1, cache write 1.25 (5-minute cache) or 2 (1-hour cache)',
			// Stretches whose cache writes weren't told apart: priced as 5-minute writes, so they may be undercounted.
			'priced_as_5_minute' => $unsplit,
			'by_type'  => array_map( $per, $by_type, array_keys( $by_type ), array_fill( 0, count( $by_type ), 'type' ) ),
			'by_agent' => array_map( $per, $by_agent, array_keys( $by_agent ), array_fill( 0, count( $by_agent ), 'agent' ) ),
		);
	}

	/**
	 * The lead's coordinating kept on overhead cards (DSP-184): reading the sessions' messages, answering the owner,
	 * triaging, reviewing. Shown here, apart, and left out of every figure above, so a day of coordinating on a 1-point
	 * card doesn't make the stories look slower and dearer than they are. Every overhead card, open or closed: how many,
	 * the minutes worked on them and their tokens, weighed like tokens(). null when the project has none.
	 */
	public static function overhead( int $project_id ): ?array {
		$cards = Db::row( "SELECT COUNT(*) n, COALESCE(SUM(active_seconds), 0) secs FROM {stories} WHERE project_id = %d AND type = 'overhead'", $project_id );
		if ( ! (int) $cards['n'] ) {
			return null;
		}
		$t = Db::row(
			"SELECT COALESCE(SUM(t.input), 0) input, COALESCE(SUM(t.output), 0) output, COALESCE(SUM(t.cache_read), 0) cache_read, COALESCE(SUM(t.cache_write), 0) cache_write,
				COALESCE(SUM(COALESCE(t.cache_write_1h, 0)), 0) cache_write_1h
			FROM {tokens} t JOIN {stories} s ON s.id = t.story_id WHERE s.project_id = %d AND s.type = 'overhead'",
			$project_id
		);
		return array(
			'cards'   => (int) $cards['n'],
			'minutes' => (int) round( $cards['secs'] / 60 ),
			'tokens'  => (int) round( self::weighed( $t ) ),
			'note'    => 'The lead\'s coordinating, on overhead cards: kept apart, never in the figures per point or the forecast.',
		);
	}

	/** One stretch's tokens weighed by price (WEIGHTS), in input-token equivalents. */
	private static function weighed( array $r ): float {
		$w = self::WEIGHTS;
		return $r['input'] * $w['input'] + $r['output'] * $w['output'] + $r['cache_read'] * $w['cache_read']
			+ ( $r['cache_write'] - $r['cache_write_1h'] ) * $w['cache_write'] + $r['cache_write_1h'] * $w['cache_write_1h'];
	}

	/**
	 * Reviews beside the dev's work (DSP-119), by story type, from the project's Done stories with points: how many
	 * were reviewed and how often, review minutes per point beside working minutes per point, and review tokens per
	 * point beside the dev's, weighed by price, with review's share of the two. Where reviews pay off, and where they
	 * could be dropped.
	 */
	public static function reviews( int $project_id ): array {
		$stories = Db::rows(
			"SELECT s.id, s.type, COALESCE(s.rescoped_points, s.points) points, s.active_seconds,
				(SELECT COUNT(*) FROM {reviews} r WHERE r.story_id = s.id) reviews,
				(SELECT COALESCE(SUM(r.seconds), 0) FROM {reviews} r WHERE r.story_id = s.id) review_seconds
			FROM {stories} s WHERE s.project_id = %d AND s.status = 'done' AND s.type NOT IN ('epic', 'overhead') AND s.points IS NOT NULL AND s.untimed = 0 AND s.sized_after = 0",
			$project_id
		);
		$tokens = array();
		foreach ( Db::rows(
			"SELECT t.story_id, t.kind, SUM(t.input) input, SUM(t.output) output, SUM(t.cache_read) cache_read, SUM(t.cache_write) cache_write, SUM(COALESCE(t.cache_write_1h, 0)) cache_write_1h
			FROM {tokens} t JOIN {stories} s ON s.id = t.story_id WHERE s.project_id = %d GROUP BY t.story_id, t.kind",
			$project_id
		) as $t ) {
			$tokens[ $t['story_id'] ][ $t['kind'] ] = self::weighed( $t );
		}
		$by = array();
		foreach ( $stories as $s ) {
			$g = &$by[ $s['type'] ];
			$g['stories']        = ( $g['stories'] ?? 0 ) + 1;
			$g['reviewed']       = ( $g['reviewed'] ?? 0 ) + ( $s['reviews'] > 0 ? 1 : 0 );
			$g['reviews']        = ( $g['reviews'] ?? 0 ) + (int) $s['reviews'];
			$g['points']         = ( $g['points'] ?? 0 ) + (int) $s['points'];
			$g['dev_seconds']    = ( $g['dev_seconds'] ?? 0 ) + (int) $s['active_seconds'];
			$g['review_seconds'] = ( $g['review_seconds'] ?? 0 ) + (int) $s['review_seconds'];
			$g['dev_tokens']     = ( $g['dev_tokens'] ?? 0 ) + ( $tokens[ $s['id'] ]['dev'] ?? 0 );
			$g['review_tokens']  = ( $g['review_tokens'] ?? 0 ) + ( $tokens[ $s['id'] ]['review'] ?? 0 );
			unset( $g );
		}
		ksort( $by );
		$per = fn( $v, $points ) => $points > 0 ? (int) round( $v / $points ) : null;
		$out = array();
		foreach ( $by as $type => $g ) {
			$both  = $g['dev_tokens'] + $g['review_tokens'];
			$out[] = array(
				'type'                    => $type,
				'stories'                 => $g['stories'],
				'reviewed'                => $g['reviewed'],
				'reviews'                 => $g['reviews'],
				'dev_minutes_per_point'   => $per( $g['dev_seconds'] / 60, $g['points'] ),
				'review_minutes_per_point' => $per( $g['review_seconds'] / 60, $g['points'] ),
				'dev_tokens_per_point'    => $per( $g['dev_tokens'], $g['points'] ),
				'review_tokens_per_point' => $per( $g['review_tokens'], $g['points'] ),
				'review_share'            => $both > 0 ? round( $g['review_tokens'] / $both, 3 ) : null,
			);
		}
		return $out;
	}

	/**
	 * Time spent waiting, apart from working time (DSP-114), from what the server already keeps: each stint a story sat
	 * in Review until someone moved it on (the status history), and each question until the owner answered it. The
	 * median and 85th percentile in minutes of the finished waits, and how many are still waiting.
	 */
	public static function waiting( int $project_id ): array {
		$review = array();
		$open   = 0;
		$since  = array();
		foreach ( Db::rows( "SELECT h.object_id, h.new_value, h.created_at FROM {history} h JOIN {stories} s ON s.id = h.object_id WHERE h.object_type = 'story' AND h.field = 'status' AND s.project_id = %d ORDER BY h.id", $project_id ) as $h ) {
			$id = (int) $h['object_id'];
			if ( isset( $since[ $id ] ) ) {
				$review[] = (int) round( ( strtotime( $h['created_at'] . ' UTC' ) - strtotime( $since[ $id ] . ' UTC' ) ) / 60 );
				unset( $since[ $id ] );
			}
			if ( 'review' === $h['new_value'] ) {
				$since[ $id ] = $h['created_at'];
			}
		}
		$open    = count( $since );
		$answers = array_map(
			fn( $q ) => (int) round( ( strtotime( $q['answered_at'] . ' UTC' ) - strtotime( $q['asked_at'] . ' UTC' ) ) / 60 ),
			Db::rows( 'SELECT asked_at, answered_at FROM {questions} WHERE project_id = %d AND answered_at IS NOT NULL', $project_id )
		);
		$figures = fn( array $m, int $still ) => array(
			'finished'       => count( $m ),
			'average_minutes' => $m ? (int) round( array_sum( $m ) / count( $m ) ) : null,
			'median_minutes' => $m ? self::percentile( $m, 50 ) : null,
			'p85_minutes'    => $m ? self::percentile( $m, 85 ) : null,
			'still_waiting'  => $still,
		);
		return array(
			'review' => $figures( $review, $open ),
			'owner'  => $figures( $answers, (int) Db::value( "SELECT COUNT(*) FROM {questions} WHERE project_id = %d AND status = 'open'", $project_id ) ),
		);
	}

	/**
	 * The $pct percentile of $values, in whole minutes: the median is the middle value (or the middle two's mean), and
	 * the others interpolate between the two nearest ranks, so a few samples aren't pulled to their largest.
	 */
	public static function percentile( array $values, int $pct ): int {
		sort( $values );
		$at   = ( count( $values ) - 1 ) * $pct / 100;
		$low  = (int) floor( $at );
		$high = (int) ceil( $at );
		return (int) round( $values[ $low ] + ( $values[ $high ] - $values[ $low ] ) * ( $at - $low ) );
	}

	/**
	 * Marks a finished story's time as a low bound, or (false) not (the owner or lead): work happened that the clock
	 * didn't see, such as reading before the check-out. Its time is then counted but left out of the figures. The
	 * timeline says so, with the reason.
	 */
	public static function mark_low_bound( Actor $actor, string $key, bool $low, string $note ): array {
		$actor->must( Roles::MANAGE, 'mark times as low bounds' );
		$note = trim( $note );
		return Db::transaction( function () use ( $actor, $key, $low, $note ) {
			$row  = Stories::row( $actor, $key, true );
			$skey = "{$row['pkey']}-{$row['number']}";
			if ( 'done' !== $row['status'] || $row['untimed'] || ! $row['first_claimed_at'] ) {
				throw new Error( 'wrong_status', "Only a Done story with a measured time can be a low bound; $skey isn't one.", 409 );
			}
			if ( $low && '' === $note ) {
				throw new Error( 'note_required', 'Say what the clock missed (reading before the check-out, say).', 400 );
			}
			if ( (bool) $row['low_bound'] !== $low ) {
				Db::update( 'stories', array( 'low_bound' => $low ? 1 : 0 ), array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], array( 'low_bound' => array( (bool) $row['low_bound'], $low ) ), false, '' === $note ? null : $note );
				Entries::write( $actor, (int) $row['id'], 'estimate', ( $low ? 'Its time is a low bound: left out of the calibration figures.' : 'Its time is no longer a low bound: back in the calibration figures.' ) . ( '' !== $note ? " $note" : '' ) );
			}
			return Stories::get( $actor, $skey );
		} );
	}
}
