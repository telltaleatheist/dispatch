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
 * Tokens used per story (owner, 2026-11-30: "putting in an estimate of how many tokens were used per task"). Agents
 * can't count their own tokens any better than they can tell time, so they are measured, like the clock: the
 * Dispatch hook (clients/claude-code/hooks/dispatch-tokens.py) reads the session's transcript when the agent checks a story in and sends
 * what that checked-out stretch used. One record per check-in; a paused story's stretches add up. A story with no
 * record shows "not measured", never a guess.
 */
final class Tokens {

	const KINDS = array( 'input', 'output', 'cache_read', 'cache_write' );
	/** A stretch can't plausibly use more than this many tokens of one kind; a bigger number is a counting bug. */
	const MAX = 2000000000;

	/** A week: no one stretch is busier than that (DSP-46). */
	const MAX_BUSY = 604800;
	/**
	 * What Dispatch itself may cost a stretch (check-out to check-in), in tokens (DSP-100: Dispatch has to pay
	 * for itself in usage). Its share is an estimate the hook makes from the transcript: its calls and results, the
	 * skill, its tool definitions and instructions.
	 */
	const BUDGET = 5000;

	/**
	 * Records the tokens of the caller's latest check-in on $key that has none yet (a move out of Active by the
	 * caller). $used: input, output, cache_read, cache_write. $models: the models seen, comma-separated.
	 * $uncertain: the stretch spanned more than one session or started outside the hook's sight. $dispatch: Dispatch's
	 * own share of the stretch (DSP-100), null from a hook too old to count it. $session: the session it ended in.
	 * $subagent: the hook read the stretch from a subagent's own transcript (DSP-160), the evidence that the session
	 * that started it closing the story is a review, not a self-review (Workflow::helper_self).
	 */
	public static function record( Actor $actor, string $key, array $used, string $models = '', bool $uncertain = false, $dispatch = null, string $session = '', $busy = null, bool $review = false, $tests = null, bool $subagent = false ): array {
		$actor->must( Roles::WRITE, 'record tokens' );
		$clean = array();
		foreach ( self::KINDS as $k ) {
			$clean[ $k ] = self::whole( $k, $used[ $k ] ?? 0 );
		}
		// The 1-hour part of the cache writes (DSP-117), never more than the writes; null when the hook didn't know it.
		$clean['cache_write_1h'] = isset( $used['cache_write_1h'] ) ? min( self::whole( 'cache_write_1h', $used['cache_write_1h'] ), $clean['cache_write'] ) : null;
		$dispatch = null === $dispatch ? null : self::whole( 'dispatch', $dispatch );
		$busy     = null === $busy ? null : min( self::whole( 'busy_seconds', $busy ), self::MAX_BUSY ); // DSP-46
		$session  = substr( preg_replace( '/[^A-Za-z0-9_.-]/', '', $session ), 0, 64 );
		$models = substr( implode( ',', array_filter( array_map( 'trim', explode( ',', $models ) ) ) ), 0, 250 );

		return Db::transaction( function () use ( $actor, $key, $clean, $models, $uncertain, $dispatch, $session, $busy, $review, $tests, $subagent ) {
			$story = Stories::row( $actor, $key, true );
			$name  = $story['pkey'] . '-' . $story['number'];
			if ( $review ) { // a review stretch (DSP-119), filed against the record of its closing
				$r = Reviews::waiting( $actor, (int) $story['id'] );
				if ( ! $r ) {
					throw new Error( 'nothing_to_record', "No review of yours on $name is waiting for its tokens.", 409 );
				}
				$check_in = array( 'id' => $r['history_id'] );
			} else {
				$check_in = Db::row(
				"SELECT h.id, h.created_at FROM {history} h WHERE h.object_type = 'story' AND h.object_id = %d AND h.field = 'status' AND h.old_value = 'active'
					AND h.agent = %s AND h.user_id = %d AND NOT EXISTS (SELECT 1 FROM {tokens} t WHERE t.history_id = h.id) ORDER BY h.id DESC LIMIT 1",
				$story['id'], $actor->agent, $actor->user_id
			);
				if ( ! $check_in || (int) Db::value( "SELECT COUNT(*) FROM {tokens} WHERE story_id = %d AND history_id > %d AND kind = 'dev'", $story['id'], $check_in['id'] ) ) {
					throw new Error( 'nothing_to_record', "No check-in of yours on $name is waiting for its tokens.", 409 );
				}
			}
			$id = Db::insert( 'tokens', array(
				'project_id'  => $story['project_id'],
				'story_id'    => $story['id'],
				'history_id'  => $check_in['id'],
				'user_id'     => $actor->user_id,
				'agent'       => $actor->agent,
				'input'       => $clean['input'],
				'output'      => $clean['output'],
				'cache_read'  => $clean['cache_read'],
				'cache_write' => $clean['cache_write'],
				'cache_write_1h' => $clean['cache_write_1h'],
				'models'      => $models,
				'uncertain'   => $uncertain ? 1 : 0,
				'dispatch'    => $dispatch,
				'session'     => $session,
				'busy_seconds' => $busy,
				'subagent'    => $subagent ? 1 : 0,
				'kind'        => $review ? 'review' : 'dev',
				'created_at'  => Db::now(),
			) );
			History::record( $actor, (int) $story['project_id'], 'tokens', $id, array( 'measured' => array( null, wp_json_encode( $clean ) ) ) );
			$runs = null === $tests ? 0 : TestRuns::record( $actor, $story, $id, $review ? 'review' : 'dev', $tests ); // DSP-120
			return array( 'story' => $name, 'recorded' => $clean, 'test_runs' => $runs ) + array( 'tokens' => self::totals( (int) $story['id'], $review ? 'review' : 'dev' ) );
		} );
	}

	private static function whole( string $k, $v ): int {
		if ( ! ( ( is_int( $v ) && $v >= 0 ) || ( is_string( $v ) && ctype_digit( $v ) ) ) || (int) $v > self::MAX ) {
			throw new Error( 'invalid', "$k must be a whole number of tokens, 0 or more.", 400 );
		}
		return (int) $v;
	}

	/**
	 * What Dispatch itself cost a project (DSP-100), from the stretches whose hook counted it: the average per stretch
	 * and per story, against the budget per stretch, and how many stretches went over it. Measured per stretch, not per
	 * session: a standing session works for days, through many stories. Null when no stretch has counted it yet.
	 */
	public static function dispatch_cost( int $project_id ): ?array {
		$r = Db::row(
			'SELECT SUM(dispatch) total, COUNT(*) stretches, SUM(dispatch > %d) over_budget, COUNT(DISTINCT story_id) stories
				FROM {tokens} WHERE project_id = %d AND dispatch IS NOT NULL',
			self::BUDGET, $project_id
		);
		if ( ! $r || ! (int) $r['stretches'] ) {
			return null;
		}
		$per_stretch = (int) round( $r['total'] / $r['stretches'] );
		return array(
			'per_stretch'           => $per_stretch,
			'per_story'             => (int) round( $r['total'] / $r['stories'] ),
			'budget'                => self::BUDGET,
			'over_budget'           => $per_stretch > self::BUDGET,
			'stretches'             => (int) $r['stretches'],
			'stretches_over_budget' => (int) $r['over_budget'],
			'stories'               => (int) $r['stories'],
			'estimate'              => true,
		);
	}

	/** A story's measured tokens of one kind (dev or review, DSP-119), all stretches added up; null when none were measured. */
	public static function totals( int $story_id, string $kind = 'dev' ): ?array {
		return self::totals_for( array( $story_id ) )[ $kind ][ $story_id ] ?? null;
	}

	/** The totals for many stories in one query, as [kind][story id] => totals; a story with none is left out. */
	public static function totals_for( array $story_ids ): array {
		$out = array( 'dev' => array(), 'review' => array() );
		$ids = implode( ',', array_map( 'intval', $story_ids ) );
		if ( '' === $ids ) {
			return $out;
		}
		foreach ( Db::rows( "SELECT story_id, kind, COUNT(*) n, SUM(input) input, SUM(output) output, SUM(cache_read) cache_read, SUM(cache_write) cache_write, MAX(uncertain) uncertain, GROUP_CONCAT(DISTINCT NULLIF(models, '')) models, SUM(dispatch) dispatch, SUM(busy_seconds) busy, COUNT(busy_seconds) busy_n FROM {tokens} WHERE story_id IN ($ids) GROUP BY story_id, kind" ) as $r ) {
			$out[ $r['kind'] ][ (int) $r['story_id'] ] = self::summed( $r );
		}
		return $out;
	}

	private static function summed( array $r ): array {
		$models = array_values( array_unique( array_filter( explode( ',', (string) $r['models'] ) ) ) );
		return array(
			'input'       => (int) $r['input'],
			'output'      => (int) $r['output'],
			'cache_read'  => (int) $r['cache_read'],
			'cache_write' => (int) $r['cache_write'],
			'stretches'   => (int) $r['n'],
			'models'      => $models,
			'uncertain'   => (bool) $r['uncertain'],
			// Dispatch's own share, estimated by the hook (DSP-100); null when no stretch counted it.
			'dispatch'    => null === $r['dispatch'] ? null : (int) $r['dispatch'],
			// The time the agent was busy (DSP-46): the transcript's gaps under 15 minutes, summed; null when no stretch
			// measured it. busy_stretches says how many did, so a partly measured total can be told apart.
			'busy_minutes'   => (int) $r['busy_n'] ? (int) round( $r['busy'] / 60 ) : null,
			'busy_stretches' => (int) $r['busy_n'],
		);
	}
}
