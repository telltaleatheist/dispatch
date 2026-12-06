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
 * The order work comes in: every open story in a project has a place in its queue (1 is next). New stories join the
 * end; reorder moves stories; check_out with next takes the top Ready story, so a dev can pick up tasks one after another.
 */
final class Queue {

	/**
	 * Puts $keys in this order starting at place $start_at (1 is the top); every other open story keeps its order
	 * around them. Returns the whole open queue.
	 */
	public static function reorder( Actor $actor, string $project_key, array $keys, int $start_at = 1 ): array {
		$actor->must( Roles::WRITE, 'reorder stories' );
		if ( ! $keys ) {
			throw new Error( 'invalid', 'List the story keys in the order they should come, like ["MW3-12", "MW3-9"].', 400 );
		}

		return Db::transaction( function () use ( $actor, $project_key, $keys, $start_at ) {
			$project = Projects::row( $actor, $project_key, true );
			$open    = self::open_rows( (int) $project['id'] );
			$by_key  = array();
			foreach ( $open as $r ) {
				$by_key[ $project['pkey'] . '-' . $r['number'] ] = $r;
			}

			$moving = array();
			foreach ( $keys as $k ) {
				$k = strtoupper( trim( (string) $k ) );
				if ( isset( $moving[ $k ] ) ) {
					throw new Error( 'invalid', "$k is in the list twice.", 400 );
				}
				if ( ! isset( $by_key[ $k ] ) ) {
					$row = Stories::row( $actor, $k ); // throws a plain not-found for keys that don't exist
					throw new Error( 'invalid', (int) $row['project_id'] !== (int) $project['id']
						? "$k is in {$row['pkey']}, not {$project['pkey']}."
						: "$k is closed; only open stories have a place in the queue.", 400 );
				}
				$moving[ $k ] = $by_key[ $k ];
			}

			$rest  = array_values( array_filter( $open, fn( $r ) => ! isset( $moving[ $project['pkey'] . '-' . $r['number'] ] ) ) );
			$at    = max( 0, min( count( $rest ), $start_at - 1 ) );
			$order = array_merge( array_slice( $rest, 0, $at ), array_values( $moving ), array_slice( $rest, $at ) );

			foreach ( $order as $i => $r ) {
				$place = $i + 1;
				if ( (int) $r['sort_order'] !== $place ) {
					Db::update( 'stories', array( 'sort_order' => $place ), array( 'id' => $r['id'] ) );
					History::record( $actor, (int) $project['id'], 'story', (int) $r['id'], array( 'order' => array( null === $r['sort_order'] ? null : (int) $r['sort_order'], $place ) ) );
				}
			}
			return self::queue( $actor, $project['pkey'] );
		} );
	}

	/** The open stories in queue order: key, title, status, place, and the agent it is assigned to (DSP-28). */
	public static function queue( Actor $actor, string $project_key, string $query = '' ): array {
		$actor->must( Roles::READ, 'see stories' );
		$project = Projects::row( $actor, $project_key );
		$rows  = self::open_rows( (int) $project['id'], $query );
		$waits = Links::open_blockers( array_column( $rows, 'id' ) ); // what each still waits on (DSP-27)
		return array_map(
			fn( $r ) => array( 'order' => null === $r['sort_order'] ? null : (int) $r['sort_order'], 'key' => $project['pkey'] . '-' . $r['number'], 'title' => $r['title'], 'status' => $r['status'], 'points' => Estimates::out( $r['points'] ), 'assigned_to' => $r['assigned_agent'] )
				+ ( isset( $waits[ (int) $r['id'] ] ) ? array( 'waits_on' => $waits[ (int) $r['id'] ] ) : array() ),
			$rows
		);
	}

	/**
	 * Checks out the top Ready story in the queue (not an epic): one assigned to this agent first (DSP-28), never one
	 * assigned to another. Two agents asking at once get different stories: the row is locked
	 * with SKIP LOCKED, so the second takes the next one instead of waiting.
	 */
	public static function check_out_next( Actor $actor, string $project_key, string $area = '' ): array {
		$actor->must( Roles::WRITE, 'check out stories' );

		return Db::transaction( function () use ( $actor, $project_key, $area ) {
			$project = Projects::row( $actor, $project_key );
			$area    = '' === trim( $area ) ? '' : Projects::known_areas( $project, $area )[0]; // only this area (DSP-26)
			$next    = Db::row(
				// Not one that waits on an unfinished story (DSP-27).
				"SELECT s.number FROM {stories} s WHERE s.project_id = %d AND s.status = 'ready' AND s.type <> 'epic' AND ( s.assigned_agent IS NULL OR s.assigned_agent = %s )
				AND NOT EXISTS ( SELECT 1 FROM {links} l JOIN {stories} b ON b.id = l.target_story_id WHERE l.story_id = s.id AND l.kind = 'blocked_by' AND b.status NOT IN ('done','wontdo') )
				AND " . Questions::NO_OPEN_DOWNLOAD . "
				AND ( %s = '' OR FIND_IN_SET(%s, s.areas) )
				ORDER BY s.assigned_agent IS NULL, s.sort_order IS NULL, s.sort_order, s.number LIMIT 1 FOR UPDATE SKIP LOCKED",
				$project['id'],
				$actor->agent,
				$area,
				$area
			);
			if ( ! $next && '' !== $area ) {
				throw new Error( 'nothing_ready', "Nothing in {$project['pkey']}'s area $area is Ready for you. Leave out area for the rest of the queue.", 404 );
			}
			if ( ! $next ) {
				$inbox  = (int) Db::value( "SELECT COUNT(*) FROM {stories} WHERE project_id = %d AND status = 'inbox'", $project['id'] );
				$tail   = $inbox ? " $inbox " . ( 1 === $inbox ? 'story waits' : 'stories wait' ) . ' in Inbox for triage.' : ' The Inbox is empty too.';
				$theirs = (int) Db::value( "SELECT COUNT(*) FROM {stories} WHERE project_id = %d AND status = 'ready' AND type <> 'epic' AND assigned_agent IS NOT NULL", $project['id'] );
				$head   = $theirs ? "Nothing is Ready for you in {$project['pkey']}: $theirs Ready " . ( 1 === $theirs ? 'story is' : 'stories are' ) . ' assigned to other agents.' : "Nothing is Ready in {$project['pkey']}.";
				$waits  = (int) Db::value( "SELECT COUNT(DISTINCT s.id) FROM {stories} s JOIN {links} l ON l.story_id = s.id AND l.kind = 'blocked_by' JOIN {stories} b ON b.id = l.target_story_id WHERE s.project_id = %d AND s.status = 'ready' AND b.status NOT IN ('done','wontdo')", $project['id'] );
				$head  .= $waits ? " $waits Ready " . ( 1 === $waits ? 'story waits' : 'stories wait' ) . ' on stories not finished yet.' : '';
				$fetch  = (int) Db::value( "SELECT COUNT(DISTINCT s.id) FROM {stories} s WHERE s.project_id = %d AND s.status = 'ready' AND NOT " . Questions::NO_OPEN_DOWNLOAD, $project['id'] );
				$head  .= $fetch ? " $fetch Ready " . ( 1 === $fetch ? 'story waits' : 'stories wait' ) . ' on a download from the owner.' : '';
				throw new Error( 'nothing_ready', "$head$tail", 404 );
			}
			return Workflow::claim( $actor, $project['pkey'] . '-' . $next['number'] );
		} );
	}

	/** The place a new story takes: the end of its project's queue. */
	public static function end_of( int $project_id ): int {
		return 1 + (int) Db::value( "SELECT MAX(sort_order) FROM {stories} WHERE project_id = %d AND status NOT IN ('done','wontdo')", $project_id );
	}

	/** The open stories in queue order; with a query, only those with its words in title or body (DSP-186). */
	private static function open_rows( int $project_id, string $query = '' ): array {
		[ $words, $values ] = Rows::words( $query );
		return Db::rows( "SELECT s.id, s.number, s.title, s.status, s.points, s.sort_order, s.assigned_agent FROM {stories} s WHERE project_id = %d AND status NOT IN ('done','wontdo')" . ( $words ? ' AND ' . implode( ' AND ', $words ) : '' ) . ' ORDER BY sort_order IS NULL, sort_order, number', $project_id, ...$values );
	}
}
