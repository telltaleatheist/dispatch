<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Workflow as Statuses;

/**
 * An epic follows its pieces (DSP-141): it moves to Done by itself once every piece is Done or Won't do (at least one
 * Done), and back to Ready when a piece is added, moved in or reopened. The project's standing epic ("Bug fixes and
 * small things") is never finished, and an epic with no pieces is left alone. Recorded by the agent whose change did
 * it, in the same transaction, and passed up to the epic's own epic.
 */
final class Epics {

	const CLOSED = array( 'done', 'wontdo' );

	/**
	 * Brings epic $epic_id in line with its pieces after one of them changed; $why says what reopened it, when it did
	 * (like "MC-5 was added to it").
	 */
	public static function settle( Actor $actor, ?int $epic_id, string $why = '' ): void {
		if ( ! $epic_id ) {
			return;
		}
		$epic = Db::row( 'SELECT s.*, p.pkey, p.standing_epic_id FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.id = %d', $epic_id );
		if ( ! $epic || 'epic' !== $epic['type'] || (int) $epic['standing_epic_id'] === (int) $epic['id'] ) {
			return;
		}
		$n = Db::row( "SELECT COUNT(*) pieces, SUM(status = 'done') done, SUM(status IN ('done', 'wontdo')) closed FROM {stories} WHERE parent_id = %d", $epic_id );
		$finished = (int) $n['closed'] === (int) $n['pieces'] && (int) $n['done'] > 0; // one done: it has pieces
		$key      = $epic['pkey'] . '-' . $epic['number'];
		if ( $finished && ! in_array( $epic['status'], self::CLOSED, true ) ) {
			self::move( $actor, $epic, 'done', 'All its stories are done: ' . Statuses::LABELS[ $epic['status'] ] . ' to Done.' );
			self::settle( $actor, $epic['parent_id'] ? (int) $epic['parent_id'] : null );
		} elseif ( ! $finished && 'done' === $epic['status'] && (int) $n['pieces'] > 0 ) {
			self::move( $actor, $epic, 'ready', 'Back to Ready: ' . ( '' !== $why ? $why : 'one of its stories is open again' ) . '.' );
			self::settle( $actor, $epic['parent_id'] ? (int) $epic['parent_id'] : null, "$key went back to Ready" );
		}
	}

	private static function move( Actor $actor, array $epic, string $to, string $line ): void {
		$closed = 'done' === $to ? Db::now() : null;
		Db::update( 'stories', array( 'status' => $to, 'closed_at' => $closed, 'updated_at' => Db::now() ), array( 'id' => $epic['id'] ) );
		History::record( $actor, (int) $epic['project_id'], 'story', (int) $epic['id'], array( 'status' => array( $epic['status'], $to ), 'closed_at' => array( $epic['closed_at'], $closed ) ) );
		Entries::write( $actor, (int) $epic['id'], 'status', $line );
	}

	/** A piece's status went from $from to $to: its epic follows when the piece closed or opened again. */
	public static function piece_moved( Actor $actor, array $piece, string $from, string $to ): void {
		$was = in_array( $from, self::CLOSED, true );
		$is  = in_array( $to, self::CLOSED, true );
		if ( $was !== $is && $piece['parent_id'] ) {
			$key = ( $piece['pkey'] ?? Db::value( 'SELECT pkey FROM {projects} WHERE id = %d', $piece['project_id'] ) ) . '-' . $piece['number'];
			self::settle( $actor, (int) $piece['parent_id'], "$key was reopened" );
		}
	}

	/** Every epic already complete moves to Done, once, on the schema upgrade (version 36). */
	public static function sweep(): void {
		$actor = new Actor( 0, 'Dispatch' );
		foreach ( Db::rows( "SELECT id FROM {stories} WHERE type = 'epic' AND status NOT IN ('done', 'wontdo') ORDER BY id" ) as $e ) {
			self::settle( $actor, (int) $e['id'] );
		}
	}
}
