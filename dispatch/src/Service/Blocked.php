<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Workflow as Statuses;

/**
 * Blocked is only for waiting on something named (DSP-189): other stories (blocked_by links), a question for the owner
 * or a download, never a parking place. A story goes to Blocked only while it waits on one of them, and when the last
 * one closes it goes back by itself to where it was before.
 */
final class Blocked {

	/** What a story is moved to Blocked without, the refusal says to do instead. */
	const NONE = 'Name what %s waits on: waits_on with the stories it waits on, or ask_owner first (a question or a download), then move it. Blocked is only for waiting on something named; otherwise leave it where it is (Inbox or Ready) and say why in a comment.';

	/**
	 * How many of a project's Blocked stories wait on the owner (an open question or download), on other stories only,
	 * or on nothing named, which never come back by themselves (DSP-192, the board's "Needs you").
	 */
	public static function split( int $project_id ): array {
		$owner = "( EXISTS ( SELECT 1 FROM {questions} wq WHERE wq.story_id = s.id AND wq.kind = 'question' AND wq.status = 'open' ) OR NOT " . Questions::NO_OPEN_DOWNLOAD . ' )';
		$story = "EXISTS ( SELECT 1 FROM {links} wl JOIN {stories} wb ON wb.id = wl.target_story_id WHERE wl.story_id = s.id AND wl.kind = 'blocked_by' AND wb.status NOT IN ('done','wontdo') )";
		$row   = Db::row( "SELECT COALESCE( SUM( o ), 0 ) owner, COALESCE( SUM( NOT o AND w ), 0 ) story, COALESCE( SUM( NOT o AND NOT w ), 0 ) none FROM ( SELECT $owner o, $story w FROM {stories} s WHERE s.project_id = %d AND s.status = 'blocked' ) b", $project_id );
		return array_map( 'intval', array( 'owner' => $row['owner'], 'story' => $row['story'], 'none' => $row['none'] ) );
	}

	/**
	 * For a list of stories: what each still waits on, by story id: the open stories (keys), downloads ("download
	 * Q12") and questions for the owner ("question Q7").
	 */
	public static function waits( array $story_ids ): array {
		$out = Links::open_blockers( $story_ids );
		if ( $story_ids ) {
			$ids = implode( ',', array_map( 'intval', $story_ids ) );
			foreach ( Db::rows( "SELECT story_id, id FROM {questions} WHERE story_id IN ($ids) AND kind = 'question' AND status = 'open' ORDER BY id" ) as $q ) {
				$out[ (int) $q['story_id'] ][] = 'question Q' . $q['id'];
			}
		}
		return $out;
	}

	/**
	 * Before a story moves to Blocked: links each of $keys as a story it waits on, then refuses (unless the owner
	 * overrides) when it waits on nothing open. Returns what it waits on. Call inside the move's transaction.
	 */
	public static function named( Actor $actor, array $row, array $keys, bool $override ): array {
		$name = "{$row['pkey']}-{$row['number']}";
		foreach ( array_filter( array_map( 'trim', $keys ) ) as $other ) {
			Links::link( $actor, $name, 'blocked_by', $other );
		}
		$waits = self::waits( array( (int) $row['id'] ) )[ (int) $row['id'] ] ?? array();
		if ( ! $waits && ! $override ) {
			throw new Error( 'waits_on_nothing', sprintf( self::NONE, $name ), 409 );
		}
		return $waits;
	}

	/**
	 * $story_id stopped waiting on something ($why): when it is Blocked and nothing it waits on is open now, it goes
	 * back to the status it was blocked from (Active becomes Paused: its holder checks it out again). Call inside the
	 * caller's transaction.
	 */
	public static function release( Actor $actor, int $story_id, string $why ): void {
		$row = Db::row( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.id = %d', $story_id );
		if ( ! $row || 'blocked' !== $row['status'] || ! empty( self::waits( array( $story_id ) )[ $story_id ] ) ) {
			return;
		}
		$from = (string) Db::value( "SELECT old_value FROM {history} WHERE object_type = 'story' AND object_id = %d AND field = 'status' AND new_value = 'blocked' ORDER BY id DESC LIMIT 1", $story_id );
		$to   = 'active' === $from ? 'paused' : ( in_array( $from, array( 'inbox', 'ready', 'paused', 'review' ), true ) ? $from : 'ready' );
		if ( in_array( $to, array( 'paused', 'review' ), true ) && ! $row['claimed_by_agent'] ) {
			$to = 'ready'; // nobody holds it any more: it waits in Ready for whoever takes it
		}
		Workflow::unblock( $actor, $row, $to, "$why. Nothing it waited on is open now, so it went back by itself: Blocked to " . Statuses::LABELS[ $to ] . '.' );
	}
}
