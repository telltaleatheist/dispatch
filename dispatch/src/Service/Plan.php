<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * What the subscription plan's week is worth in tokens (DSP-157). Anthropic publishes no token allowance for its
 * plans: the owner reads the plan's usage bar (a percentage of the week) and Dispatch counts tokens, and a reading
 * puts the two side by side. Each reading keeps the bar, the tokens since the weekly reset on every machine on the
 * plan (from bin/plan-window, by model family and kind), and the prices they were weighed with. From those come the
 * figures: weighted dollars and raw tokens per 1% of the week, and the whole week in both. Readings are site-wide,
 * not a project's, and kept for good, so the measurement can be repeated when plans or prices change.
 *
 * That the plan weighs token kinds by API price is an assumption, tested only by the readings themselves; raw tokens
 * alone mislead, since cache reads are most of them.
 */
final class Plan {

	const KINDS = array( 'input', 'output', 'read', 'write_5m', 'write_1h' );

	/**
	 * Records a reading, as the owner (or an agent on the owner's key, passing on their reading). $in: plan (its name,
	 * like "Max, shared"), reset_at (the week's start) and read_at (ISO 8601 UTC), percent (the bar), machines (each
	 * machine's bin/plan-window --json output, as a list or as text: one JSON object per machine), and optional how
	 * and notes. Each machine must have a window from reset_at to read_at, and every machine the same prices.
	 */
	public static function record( Actor $actor, array $in ): array {
		$actor->must( Roles::READ, 'record plan readings' );
		if ( ! $actor->is_owner() ) {
			throw new Error( 'forbidden', 'Only the owner records a plan reading (an agent on their key may pass one on): it is their plan\'s bar.', 403 );
		}
		$row = self::clean( $in );
		$id  = self::insert( $row, $actor->user_id, $actor->agent );
		return self::shape( Db::row( 'SELECT * FROM {plan_readings} WHERE id = %d', $id ) );
	}

	/** Every reading, newest first, with its figures. */
	public static function all( Actor $actor ): array {
		$actor->must( Roles::READ, 'see plan readings' );
		return array_map( array( self::class, 'shape' ), Db::rows( 'SELECT * FROM {plan_readings} ORDER BY read_at DESC, id DESC' ) );
	}

	/** The newest reading's figures in a few lines, for the full briefing; null before the first. */
	public static function latest( Actor $actor ): ?array {
		$actor->must( Roles::READ, 'see plan readings' );
		$row = Db::row( 'SELECT * FROM {plan_readings} ORDER BY read_at DESC, id DESC LIMIT 1' );
		if ( ! $row ) {
			return null;
		}
		$r = self::shape( $row );
		return array_intersect_key( $r, array_flip( array( 'plan', 'read_at', 'percent', 'usd', 'raw', 'per_percent', 'week' ) ) )
			+ array( 'readings' => (int) Db::value( 'SELECT COUNT(*) FROM {plan_readings}' ), 'line' => self::line( $r ) );
	}

	/** "1% of the week is about $30.20 weighted (86.6M raw tokens); a week about $3,024 (8.7B)." */
	public static function line( array $r ): string {
		return sprintf(
			'1%% of the week is about $%s weighted (%s raw tokens); a week about $%s (%s), from the reading of %s at %s%%.',
			number_format( $r['per_percent']['usd'], 2 ),
			self::tokens( $r['per_percent']['raw'] ),
			number_format( $r['week']['usd'] ),
			self::tokens( $r['week']['raw'] ),
			substr( (string) $r['read_at'], 0, 10 ),
			rtrim( rtrim( number_format( $r['percent'], 2 ), '0' ), '.' )
		);
	}

	/** 86600000 -> "86.6M", 8700000000 -> "8.7B". */
	public static function tokens( float $n ): string {
		foreach ( array( 1e9 => 'B', 1e6 => 'M', 1e3 => 'K' ) as $size => $unit ) {
			if ( $n >= $size ) {
				return rtrim( rtrim( number_format( $n / $size, 1 ), '0' ), '.' ) . $unit;
			}
		}
		return (string) (int) $n;
	}

	/** A reading checked and totaled, as its table row (without who recorded it). */
	public static function clean( array $in ): array {
		$plan = trim( preg_replace( '/\s+/u', ' ', (string) ( $in['plan'] ?? '' ) ) ?? '' );
		if ( '' === $plan || mb_strlen( $plan ) > 100 ) {
			throw new Error( 'invalid', 'Name the plan, in up to 100 characters (like "Max, shared by two people").', 400 );
		}
		$reset = self::moment( $in['reset_at'] ?? '', 'reset_at' );
		$read  = self::moment( $in['read_at'] ?? '', 'read_at' );
		if ( $read <= $reset || $read - $reset > 7 * DAY_IN_SECONDS ) {
			throw new Error( 'invalid', 'read_at comes after reset_at, within the week it starts.', 400 );
		}
		$percent = is_numeric( $in['percent'] ?? null ) ? (float) $in['percent'] : 0.0;
		if ( $percent <= 0 || $percent > 100 ) {
			throw new Error( 'invalid', 'percent is the plan\'s usage bar: more than 0, at most 100.', 400 );
		}

		$machines = self::machines( $in['machines'] ?? array() );
		$prices   = null;
		$counted  = array();
		$usd      = 0.0;
		$raw      = 0;
		$unpriced = 0;
		foreach ( $machines as $n => $m ) {
			$name = trim( (string) ( $m['machine'] ?? '' ) ) ?: 'machine ' . ( $n + 1 );
			if ( null !== $prices && ( $m['prices'] ?? null ) != $prices ) { // phpcs:ignore Universal.Operators.StrictComparisons -- same prices, in any key order
				throw new Error( 'invalid', "$name was counted with other prices than the rest: count every machine with the same bin/plan-window.", 400 );
			}
			$prices = $m['prices'] ?? null;
			if ( ! is_array( $prices ) || ! $prices ) {
				throw new Error( 'invalid', "$name has no prices: send bin/plan-window --json's whole output.", 400 );
			}
			$w = self::window( $m, $reset, $read, $name );
			$one = array( 'machine' => $name, 'families' => array(), 'unpriced' => array(), 'raw' => 0, 'usd' => 0.0 );
			foreach ( array( 'families', 'unpriced' ) as $part ) {
				foreach ( (array) ( $w[ $part ] ?? array() ) as $fam => $c ) {
					$c      = array_map( 'intval', array_intersect_key( (array) $c, array_flip( array_merge( array( 'calls' ), self::KINDS ) ) ) );
					$tokens = array_sum( array_intersect_key( $c, array_flip( self::KINDS ) ) );
					$price  = 'families' === $part ? ( $prices[ $fam ] ?? null ) : null;
					if ( $price ) {
						// Weighed here from the counts and the prices sent, so the figure never rests on the script's sum.
						$c['usd'] = round( array_sum( array_map( fn( $k ) => (float) ( $price[ $k ] ?? 0 ) * ( $c[ $k ] ?? 0 ), self::KINDS ) ) / 1e6, 2 );
						$one['families'][ $fam ] = $c;
						$one['usd']             += $c['usd'];
					} else {
						$one['unpriced'][ $fam ] = $c;
						$unpriced               += $tokens;
					}
					$one['raw'] += $tokens;
				}
			}
			$one['usd'] = round( $one['usd'], 2 );
			$usd       += $one['usd'];
			$raw       += $one['raw'];
			$counted[]  = $one;
		}
		$text = fn( $k, $max ) => mb_substr( trim( (string) ( $in[ $k ] ?? '' ) ), 0, $max );
		return array(
			'plan'            => $plan,
			'reset_at'        => gmdate( 'Y-m-d H:i:s', $reset ),
			'read_at'         => gmdate( 'Y-m-d H:i:s', $read ),
			'percent'         => round( $percent, 2 ),
			'raw_tokens'      => $raw,
			'unpriced_tokens' => $unpriced,
			'weighted_usd'    => round( $usd, 2 ),
			'detail'          => wp_json_encode( array( 'machines' => $counted, 'prices' => $prices ) ),
			'how'             => $text( 'how', 2000 ),
			'notes'           => $text( 'notes', 4000 ),
		);
	}

	/** The machines' outputs: a list of objects, or text holding one JSON object per machine (or a list of them). */
	private static function machines( $given ): array {
		if ( is_string( $given ) ) {
			$text  = trim( $given );
			$whole = json_decode( $text, true );
			if ( is_array( $whole ) ) {
				$given = isset( $whole['windows'] ) ? array( $whole ) : $whole;
			} else {
				$given = array();
				foreach ( preg_split( '/\R+/', $text ) as $line ) {
					$m = '' === trim( $line ) ? null : json_decode( $line, true );
					if ( '' !== trim( $line ) && ! is_array( $m ) ) {
						throw new Error( 'invalid', 'machines is each machine\'s bin/plan-window --json output: one JSON object per line.', 400 );
					}
					if ( $m ) {
						$given[] = $m;
					}
				}
			}
		}
		$given = array_values( array_filter( (array) $given, 'is_array' ) );
		if ( ! $given ) {
			throw new Error( 'invalid', 'A reading needs the tokens of every machine on the plan: each one\'s bin/plan-window --json output.', 400 );
		}
		return $given;
	}

	/** The machine's window from the reset to the reading; refused when it counted another stretch. */
	private static function window( array $m, int $reset, int $read, string $name ): array {
		foreach ( (array) ( $m['windows'] ?? array() ) as $w ) {
			if ( is_array( $w ) && strtotime( (string) ( $w['start'] ?? '' ) ) === $reset && strtotime( (string) ( $w['end'] ?? '' ) ) === $read ) {
				return $w;
			}
		}
		throw new Error( 'invalid', "$name has no count from " . gmdate( 'Y-m-d\TH:i:s\Z', $reset ) . ' to ' . gmdate( 'Y-m-d\TH:i:s\Z', $read ) . ': run bin/plan-window --json with those two times.', 400 );
	}

	private static function moment( $given, string $field ): int {
		$text = trim( (string) $given );
		$t    = '' === $text ? false : strtotime( $text . ( preg_match( '/(Z|[+-]\d\d:?\d\d|UTC)$/i', $text ) ? '' : ' UTC' ) );
		if ( ! $t ) {
			throw new Error( 'invalid', "$field is a time, like 2026-12-04T09:00:00Z.", 400 );
		}
		return $t;
	}

	public static function insert( array $row, int $user_id, string $agent ): int {
		return Db::insert( 'plan_readings', $row + array( 'created_by_user' => $user_id, 'created_by_agent' => $agent, 'created_at' => Db::now() ) );
	}

	public static function shape( array $r ): array {
		$percent = (float) $r['percent'];
		$usd     = (float) $r['weighted_usd'];
		$raw     = (int) $r['raw_tokens'];
		$detail  = json_decode( (string) $r['detail'], true ) ?: array();
		return array(
			'id'              => (int) $r['id'],
			'plan'            => $r['plan'],
			'reset_at'        => Projects::iso( $r['reset_at'] ),
			'read_at'         => Projects::iso( $r['read_at'] ),
			'percent'         => $percent,
			'usd'             => $usd,
			'raw'             => $raw,
			// Tokens of models with no price in the reading: in raw, left out of usd.
			'unpriced_tokens' => (int) $r['unpriced_tokens'],
			'per_percent'     => array( 'usd' => round( $usd / $percent, 2 ), 'raw' => (int) round( $raw / $percent ) ),
			'week'            => array( 'usd' => (int) round( $usd / $percent * 100 ), 'raw' => (int) round( $raw / $percent * 100 ) ),
			'machines'        => $detail['machines'] ?? array(),
			'prices'          => $detail['prices'] ?? null,
			'how'             => $r['how'],
			'notes'           => $r['notes'],
			'by'              => array( 'user' => Stories::user_name( (int) $r['created_by_user'] ), 'agent' => $r['created_by_agent'] ),
		);
	}

}
