<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

use Dispatch\Actor;
use Dispatch\Roles;

/**
 * Who's on what (DSP-31): each agent holding a story in a project (checked out, paused or blocked), the story it is
 * working on, how long it has held it and when it was last heard from. A project the actor can't see is refused as
 * its project is (DSP-59), so this never shows what the viewer couldn't open.
 */
final class Team {

	/** The statuses a story keeps its holder in. Review is left out: the work is handed in. */
	const HELD = array( 'active', 'paused', 'blocked' );

	public static function get( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'see stories' );
		return self::from( Stories::list( $actor, $project_key, array( 'status' => self::HELD, 'board' => true ) ) );
	}

	/**
	 * Groups stories (as Stories::shape gives them) by the agent holding them. Each agent: its name and user, the
	 * story it has checked out (working_on, or null when all it holds is paused or blocked), every story it holds
	 * (the checked-out one first), since when it has held the first of them, its last activity, and the minutes
	 * since each. Agents with something checked out come first, then the most recently active.
	 */
	public static function from( array $stories ): array {
		$now    = time();
		$ago    = fn( ?string $iso ) => $iso ? max( 0, (int) floor( ( $now - strtotime( $iso ) ) / 60 ) ) : null;
		$agents = array();
		foreach ( $stories as $s ) {
			if ( ! in_array( $s['status'], self::HELD, true ) || ! $s['claim'] ) { // a board's finished cards are light, with no claim
				continue;
			}
			$id = $s['claim']['user'] . "\n" . $s['claim']['agent'];
			$agents[ $id ] ??= array( 'agent' => $s['claim']['agent'], 'user' => $s['claim']['user'], 'stories' => array() );
			$agents[ $id ]['stories'][] = array(
				'key'           => $s['key'],
				'title'         => $s['title'],
				'status'        => $s['status'],
				'since'         => $s['claim']['since'],
				'last_activity' => $s['claim']['last_activity'],
			);
		}

		$out = array();
		foreach ( $agents as $a ) {
			usort( $a['stories'], fn( $x, $y ) => ( 'active' !== $x['status'] ) <=> ( 'active' !== $y['status'] ) ?: strcmp( (string) $y['last_activity'], (string) $x['last_activity'] ) );
			$first = $a['stories'][0];
			$last  = max( array_map( fn( $s ) => (string) $s['last_activity'], $a['stories'] ) ) ?: null;
			$out[] = array(
				'agent'         => $a['agent'],
				'user'          => $a['user'],
				'working_on'    => 'active' === $first['status'] ? $first['key'] : null,
				'since'         => $first['since'],
				'held_minutes'  => $ago( $first['since'] ),
				'last_activity' => $last,
				'quiet_minutes' => $ago( $last ),
				'stories'       => $a['stories'],
			);
		}
		usort( $out, fn( $x, $y ) => ( null === $x['working_on'] ) <=> ( null === $y['working_on'] ) ?: strcmp( (string) $y['last_activity'], (string) $x['last_activity'] ) );
		return $out;
	}
}
