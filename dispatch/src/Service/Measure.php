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
 * Measured size (DSP-131): how much work a story really was, in a unit the project sets beside points, such as KB of
 * original code ported or functions. The owner or lead sets the unit, a line on how it is counted and, when it is
 * known, the total (like the original program's code size). An agent gives a story's size when it checks it in done,
 * and the owner or lead can set or correct it later. Points are unchanged; this sits beside them.
 *
 * From the finished stories' sizes and the project's wall clock (WallClock::project: every agent's work and waits on
 * tests, time spent at once counted once) come the rate per wall-clock hour, and with a total, what is left, a
 * burndown and a projected finish: the size left at the pace so far (size done per calendar day since the work began),
 * with a range from the slower and faster weeks (the 25th and 75th percentiles of the last WEEKS full weeks).
 */
final class Measure {

	/** A size or total can't plausibly be more than this; a bigger number is a mistake. */
	const MAX = 1000000000;
	/** Full weeks, counted back from now, that the finish date's range is drawn from. */
	const WEEKS = 8;

	/** The project's unit, how it is counted and its total; null when it sets no unit. */
	public static function settings( array $project_row ): ?array {
		$unit = trim( (string) ( $project_row['size_unit'] ?? '' ) );
		if ( '' === $unit ) {
			return null;
		}
		return array(
			'unit'  => $unit,
			'how'   => (string) ( $project_row['size_how'] ?? '' ),
			'total' => null === ( $project_row['size_total'] ?? null ) ? null : self::number( $project_row['size_total'] ),
		);
	}

	/** The fields update_project takes for it (the owner's and lead's), cleaned as they are stored. */
	public static function clean_fields( Actor $actor, array $fields ): array {
		$actor->must( Roles::MANAGE, "set a project's measured size" );
		if ( isset( $fields['size_unit'] ) ) {
			$fields['size_unit'] = preg_replace( '/\s+/', ' ', trim( (string) $fields['size_unit'] ) );
			if ( strlen( $fields['size_unit'] ) > 40 ) {
				throw new Error( 'invalid', 'A size unit is a few words, like "KB ported" or "functions": 40 characters at most.', 400 );
			}
		}
		if ( isset( $fields['size_how'] ) ) {
			$fields['size_how'] = trim( (string) $fields['size_how'] );
			if ( strlen( $fields['size_how'] ) > 300 ) {
				throw new Error( 'invalid', 'How the size is counted is a line: 300 characters at most.', 400 );
			}
		}
		if ( array_key_exists( 'size_total', $fields ) ) {
			$total                = self::clean( $fields['size_total'], 'size_total' );
			$fields['size_total'] = null === $total ? null : sprintf( '%.2f', $total );
		}
		return $fields;
	}

	/** A size as given: a number, 0 or more; null for none ("" or null). */
	public static function clean( $given, string $field = 'size' ): ?float {
		if ( null === $given || ( is_string( $given ) && '' === trim( $given ) ) ) {
			return null;
		}
		if ( ! is_numeric( $given ) || $given < 0 || $given > self::MAX ) {
			throw new Error( 'invalid', "$field is a number, 0 or more, in the project's size unit.", 400 );
		}
		return round( (float) $given, 2 );
	}

	/** Refuses a size for a story whose project sets no unit, before anything moves. */
	public static function check( Actor $actor, string $key, $size ): void {
		self::clean( $size );
		$row = Stories::row( $actor, $key );
		if ( ! self::settings( Db::row( 'SELECT * FROM {projects} WHERE id = %d', $row['project_id'] ) ) ) {
			throw new Error( 'invalid', "{$row['pkey']} has no measured-size unit, so a story's size has nothing to count in: the owner or lead sets one with update_project size_unit.", 400 );
		}
	}

	/**
	 * Sets a story's measured size ("" or null takes it off). $at_check_in: given by the agent checking it in done;
	 * otherwise it is the owner's or lead's to set or correct.
	 */
	public static function record( Actor $actor, string $key, $size, string $note = '', bool $at_check_in = false ): void {
		if ( ! $at_check_in ) {
			$actor->must( Roles::MANAGE, "set or correct a story's measured size" );
		}
		self::check( $actor, $key, $size );
		$size = self::clean( $size );
		Db::transaction( function () use ( $actor, $key, $size, $note ) {
			$row = Stories::row( $actor, $key, true );
			$new = null === $size ? null : sprintf( '%.2f', $size );
			if ( $row['measured_size'] === $new ) {
				return;
			}
			Db::update( 'stories', array( 'measured_size' => $new, 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
			History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], array( 'measured_size' => array( $row['measured_size'], $new ) ), false, $note );
		} );
	}

	/**
	 * Where a project with a unit stands: what is done (the sizes of its Done stories), what is left of the total, the
	 * rate per wall-clock hour, the pace per calendar day, the projected finish with its range, and the burndown (what
	 * was left after each finished story). Null without a unit. $now is for tests.
	 */
	public static function of_project( array $project_row, ?int $now = null ): ?array {
		$set = self::settings( $project_row );
		if ( ! $set ) {
			return null;
		}
		$now      = $now ?? time();
		$finished = Db::rows( "SELECT measured_size, closed_at FROM {stories} WHERE project_id = %d AND status = 'done' AND measured_size IS NOT NULL AND closed_at <= %s ORDER BY closed_at, id", $project_row['id'], gmdate( 'Y-m-d H:i:s', $now ) );
		$done     = array_sum( array_map( fn( $r ) => (float) $r['measured_size'], $finished ) );
		$worked   = WallClock::project_intervals( (int) $project_row['id'] );
		$hours    = WallClock::total( $worked ) / 3600;
		$began    = $worked[0][0] ?? null;
		$days     = null === $began ? 0 : max( 1, ( $now - $began ) / 86400 );
		$per_day  = $done > 0 && $days ? $done / $days : null;
		$left     = null === $set['total'] ? null : max( 0, $set['total'] - $done );

		$finish = null;
		if ( null !== $left && $per_day ) {
			$weekly = array();
			for ( $w = 0; $w < self::WEEKS; $w++ ) {
				$to   = $now - $w * 7 * 86400;
				$from = $to - 7 * 86400;
				if ( $from < $began ) {
					break;
				}
				$weekly[] = array_sum( array_map( fn( $r ) => (float) $r['measured_size'], array_filter( $finished, fn( $r ) => ( $t = WallClock::time( $r['closed_at'] ) ) > $from && $t <= $to ) ) ) / 7;
			}
			$when = fn( ?float $rate ) => $rate > 0 ? gmdate( 'Y-m-d', (int) round( $now + $left / $rate * 86400 ) ) : null;
			$wide = count( $weekly ) >= 2;
			$finish = array(
				'date'     => $when( $per_day ),
				// The range from the slower and faster weeks; none until there are two full weeks of work, and no latest
				// date while a quarter of the weeks finished nothing.
				'earliest' => $wide ? $when( self::percentile( $weekly, 75 ) ) : null,
				'latest'   => $wide ? $when( self::percentile( $weekly, 25 ) ) : null,
				'weeks'    => count( $weekly ),
			);
		}

		$burndown = array();
		if ( null !== $set['total'] && null !== $began ) {
			$burndown[] = array( 'at' => Projects::iso( gmdate( 'Y-m-d H:i:s', $began ) ), 'left' => $set['total'] );
			$sum        = 0.0;
			foreach ( $finished as $r ) {
				$sum       += (float) $r['measured_size'];
				$burndown[] = array( 'at' => Projects::iso( $r['closed_at'] ), 'left' => self::number( max( 0, $set['total'] - $sum ) ) );
			}
		}

		return $set + array(
			'done'          => self::number( $done ),
			'left'          => null === $left ? null : self::number( $left ),
			'stories'       => count( $finished ),
			'wall_hours'    => round( $hours, 1 ),
			'rate_per_hour' => $hours > 0 && $done > 0 ? round( $done / $hours, 2 ) : null,
			'per_day'       => null === $per_day ? null : round( $per_day, 2 ),
			'finish'        => $finish,
			'burndown'      => $burndown,
		);
	}

	/** The $pct percentile of $values, between neighbors. */
	private static function percentile( array $values, int $pct ): float {
		sort( $values );
		$at  = ( count( $values ) - 1 ) * $pct / 100;
		$low = (int) floor( $at );
		return $values[ $low ] + ( $values[ (int) ceil( $at ) ] - $values[ $low ] ) * ( $at - $low );
	}

	/** A stored size as a number: whole when it is whole. */
	public static function number( $v ) {
		$f = round( (float) $v, 2 );
		return floor( $f ) === $f ? (int) $f : $f;
	}
}
