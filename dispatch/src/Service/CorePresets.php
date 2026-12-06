<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\History;

/**
 * Core memory presets (DSP-169): named lists of Dispatch core memory items, like "Testing" or "Decompiling", kept once
 * per owner and copied into any of their projects. A preset belongs to the person who owns the project it is reached
 * through (the project's maker), so every project of theirs shares the same presets and nobody else's sees them.
 *
 * Adding a preset to a project copies its items onto the end of the project's core memory, skipping any the project
 * already has word for word; the copies are the project's own from then on, and only remember the preset they came from
 * (core_memory.preset_id) for the page. The presets marked for new projects are copied into each new project its owner
 * makes, after item 1, in the order the owner set (for_new_order).
 *
 * Reached through the core_memory tool with preset: the same rule on who may change it (CoreMemory::must_change) and
 * the same permission, each change kept in the history (object_type core_preset) against the project it came through.
 */
final class CorePresets {

	/** What the core_memory tool's do may be for a preset itself; add, edit, remove and move work on its items. */
	const DOES     = array( 'new_preset', 'rename_preset', 'delete_preset', 'add_preset', 'for_new', 'not_for_new' );
	const NAME_MAX = 100;

	/** The owner's presets, in the order they were made: name, how many items, and their place for new projects. */
	public static function summary( int $owner ): array {
		$out = array();
		foreach ( Db::rows( 'SELECT p.name, p.for_new_order, COUNT(i.id) AS items FROM {core_presets} p LEFT JOIN {core_preset_items} i ON i.preset_id = p.id WHERE p.owner_user = %d GROUP BY p.id ORDER BY p.id', $owner ) as $r ) {
			$out[] = array( 'name' => $r['name'], 'items' => (int) $r['items'] ) + ( null !== $r['for_new_order'] ? array( 'for_new' => (int) $r['for_new_order'] ) : array() );
		}
		return $out;
	}

	/**
	 * The Presets page, reached through a project: every preset of its owner with its items, and the latest changes with
	 * their permission. Only the owner sees it (and their sessions read it), so whoever sees it on the website may
	 * change it.
	 */
	public static function page( Actor $actor, string $project_key ): array {
		$project = Projects::row( $actor, $project_key );
		self::must_see( $actor, $project );
		$owner   = (int) $project['created_by_user'];
		$presets = array_map( fn( $p ) => self::shaped( $p )['preset'], Db::rows( 'SELECT * FROM {core_presets} WHERE owner_user = %d ORDER BY id', $owner ) );
		$history = array_map( fn( $r ) => array(
			'what'       => match ( $r['field'] ) {
				'created'       => 'Made the preset ' . $r['new_value'],
				'name'          => 'Renamed ' . $r['old_value'] . ' to ' . $r['new_value'],
				'deleted'       => 'Deleted the preset ' . $r['old_value'],
				'for_new'       => null === $r['new_value'] ? 'Stopped copying a preset into new projects' : 'Marked a preset for new projects, number ' . $r['new_value'],
				'item_added'    => 'Added "' . $r['new_value'] . '"',
				'item_text'     => 'Reworded "' . $r['old_value'] . '" to "' . $r['new_value'] . '"',
				'item_removed'  => 'Removed "' . $r['old_value'] . '"',
				'item_position' => 'Moved item ' . $r['old_value'] . ' to ' . $r['new_value'],
				default         => $r['field'],
			} . ( isset( $r['preset'] ) && ! in_array( $r['field'], array( 'created', 'name', 'deleted' ), true ) ? ' (' . $r['preset'] . ')' : '' ),
			'permission' => (string) $r['note'],
			'by'         => array( 'user' => Stories::user_name( (int) $r['user_id'] ), 'agent' => $r['agent'] ),
			'at'         => Projects::iso( $r['created_at'] ),
		), Db::rows(
			"SELECT h.field, h.old_value, h.new_value, h.agent, h.user_id, h.note, h.created_at, p.name AS preset FROM {history} h JOIN {projects} pr ON pr.id = h.project_id LEFT JOIN {core_presets} p ON p.id = h.object_id
			WHERE h.object_type = 'core_preset' AND pr.created_by_user = %d ORDER BY h.id DESC LIMIT %d",
			$owner,
			CoreMemory::HISTORY_SHOWN
		) );
		return array( 'project' => $project['pkey'], 'presets' => $presets, 'history' => $history );
	}

	/** One preset with its items, for the project's owner and their sessions only. */
	public static function read( Actor $actor, array $project, string $name ): array {
		self::must_see( $actor, $project );
		return self::shaped( self::find( (int) $project['created_by_user'], $name ) );
	}

	/**
	 * One change to the owner's presets, inside CoreMemory::change's transaction, after its checks on who and
	 * permission. With an item's do (add, edit, remove, move) it works on the preset's items as CoreMemory does on a
	 * project's.
	 */
	public static function change( Actor $actor, array $project, array $in, string $do, string $name, string $permission ): array {
		if ( '' === $name ) {
			throw new Error( 'invalid', "$do needs preset: the preset's name.", 400 );
		}
		$owner = (int) $project['created_by_user'];
		$pid   = (int) $project['id'];
		$now   = Db::now();
		$who   = array( 'changed_by_user' => $actor->user_id, 'changed_by_agent' => $actor->agent, 'changed_at' => $now );
		$log   = fn( int $id, array $changes ) => History::record( $actor, $pid, 'core_preset', $id, $changes, false, $permission );

		if ( 'new_preset' === $do ) {
			$name = self::clean_name( $name );
			if ( self::find( $owner, $name, false ) ) {
				throw new Error( 'core_preset_exists', "There's already a preset called $name. Nothing was changed.", 409 );
			}
			$id = Db::insert( 'core_presets', array( 'owner_user' => $owner, 'name' => $name, 'created_by_user' => $actor->user_id, 'created_by_agent' => $actor->agent, 'created_at' => $now ) + $who );
			$log( $id, array( 'created' => array( null, $name ) ) );
			return self::shaped( self::find( $owner, $name ) ) + array( 'did' => "Made the preset $name." );
		}

		$preset = self::find( $owner, $name );
		$id     = (int) $preset['id'];
		$name   = $preset['name'];
		switch ( $do ) {
			case 'rename_preset':
				$new  = self::clean_name( (string) ( $in['text'] ?? '' ) );
				$same = self::find( $owner, $new, false );
				if ( $same && (int) $same['id'] !== $id ) {
					throw new Error( 'core_preset_exists', "There's already a preset called $new. Nothing was changed.", 409 );
				}
				Db::update( 'core_presets', array( 'name' => $new ) + $who, array( 'id' => $id ) );
				$log( $id, array( 'name' => array( $name, $new ) ) );
				return self::shaped( self::find( $owner, $new ) ) + array( 'did' => "Renamed the preset $name to $new." );
			case 'delete_preset':
				Db::delete( 'core_preset_items', array( 'preset_id' => $id ) );
				Db::delete( 'core_presets', array( 'id' => $id ) );
				self::close_new_order( $owner );
				$log( $id, array( 'deleted' => array( $name, null ) ) );
				return array( 'presets' => self::summary( $owner ), 'did' => "Deleted the preset $name. Projects it was added to keep their copies." );
			case 'add_preset':
				$out = self::copy_into( $actor, $pid, $preset, $permission );
				return CoreMemory::shaped( $project ) + array( 'did' => $out );
			case 'for_new':
			case 'not_for_new':
				$marked = Db::rows( 'SELECT id FROM {core_presets} WHERE owner_user = %d AND for_new_order IS NOT NULL AND id <> %d ORDER BY for_new_order', $owner, $id );
				$order  = array_map( fn( $r ) => (int) $r['id'], $marked );
				$was    = null === $preset['for_new_order'] ? null : (int) $preset['for_new_order'];
				if ( 'for_new' === $do ) {
					$to = isset( $in['to'] ) && '' !== $in['to'] ? (int) $in['to'] : count( $order ) + 1;
					if ( $to < 1 || $to > count( $order ) + 1 ) {
						throw new Error( 'invalid', 'to is its place among the presets for new projects: 1 to ' . ( count( $order ) + 1 ) . '.', 400 );
					}
					array_splice( $order, $to - 1, 0, array( $id ) );
				}
				Db::update( 'core_presets', array( 'for_new_order' => null ), array( 'id' => $id ) );
				foreach ( $order as $i => $other ) {
					Db::update( 'core_presets', array( 'for_new_order' => $i + 1 ), array( 'id' => $other ) );
				}
				$now_at = 'for_new' === $do ? array_search( $id, $order, true ) + 1 : null;
				$log( $id, array( 'for_new' => array( $was, $now_at ) ) );
				return self::shaped( self::find( $owner, $name ) ) + array( 'presets' => self::summary( $owner ), 'did' => 'for_new' === $do ? "$name is copied into every new project, number $now_at of " . count( $order ) . '.' : "$name is no longer copied into new projects." );
		}

		// The preset's items: add, edit, remove and move, as on a project's core memory, without a fixed item 1.
		$items = self::items( $id );
		$count = count( $items );
		$n     = (int) ( $in['n'] ?? 0 );
		$to    = isset( $in['to'] ) && '' !== $in['to'] ? (int) $in['to'] : null;
		$top   = $count + ( 'add' === $do ? 1 : 0 );
		if ( 'add' !== $do && ( $n < 1 || $n > $count ) ) {
			throw new Error( 'invalid', "$do needs n, an item's number in $name: 1 to $count.", 400 );
		}
		if ( null !== $to && ( $to < 1 || $to > $top ) ) {
			throw new Error( 'invalid', "to is the place it goes in $name: 1 to $top.", 400 );
		}
		$touch = fn() => Db::update( 'core_presets', $who, array( 'id' => $id ) );
		switch ( $do ) {
			case 'add':
				if ( $count >= CoreMemory::MAX_ITEMS ) {
					throw new Error( 'core_memory_full', "The preset $name has " . CoreMemory::MAX_ITEMS . ' items, the most it holds. Nothing was changed.', 400 );
				}
				$text = self::clean_item( (string) ( $in['text'] ?? '' ), $items );
				$at   = $to ?? $count + 1;
				CoreMemory::shift( $id, $at, 1, 'core_preset_items', 'preset_id' );
				Db::insert( 'core_preset_items', array( 'preset_id' => $id, 'position' => $at, 'text' => $text, 'created_by_user' => $actor->user_id, 'created_by_agent' => $actor->agent, 'created_at' => $now ) + $who );
				$log( $id, array( 'item_added' => array( null, $text ) ) );
				$did = "Added item $at to $name.";
				break;
			case 'edit':
				$row  = $items[ $n - 1 ];
				$text = self::clean_item( (string) ( $in['text'] ?? '' ), $items, (int) $row['id'] );
				Db::update( 'core_preset_items', array( 'text' => $text ) + $who, array( 'id' => $row['id'] ) );
				$log( $id, array( 'item_text' => array( $row['text'], $text ) ) );
				$did = "Reworded item $n of $name.";
				break;
			case 'remove':
				$row = $items[ $n - 1 ];
				Db::delete( 'core_preset_items', array( 'id' => $row['id'] ) );
				CoreMemory::shift( $id, $n + 1, -1, 'core_preset_items', 'preset_id' );
				$log( $id, array( 'item_removed' => array( $row['text'], null ) ) );
				$did = "Removed item $n from $name.";
				break;
			default: // move
				if ( null === $to || $to > $count ) {
					throw new Error( 'invalid', "move needs to, the place item $n goes in $name: 1 to $count.", 400 );
				}
				$row = $items[ $n - 1 ];
				if ( $to !== $n ) {
					Db::update( 'core_preset_items', array( 'position' => 0 ), array( 'id' => $row['id'] ) );
					CoreMemory::shift( $id, $n + 1, -1, 'core_preset_items', 'preset_id' );
					CoreMemory::shift( $id, $to, 1, 'core_preset_items', 'preset_id' );
					Db::update( 'core_preset_items', array( 'position' => $to ) + $who, array( 'id' => $row['id'] ) );
					$log( $id, array( 'item_position' => array( $n, $to ) ) );
				}
				$did = "Moved item $n of $name to $to.";
		}
		$touch();
		return self::shaped( self::find( $owner, $name ) ) + array( 'did' => $did );
	}

	/**
	 * Copies the presets marked for new projects into a new project's core memory, after item 1, in the owner's order
	 * (Projects::create). The owner marking them is the permission.
	 */
	public static function for_new_project( Actor $actor, int $project_id, int $owner ): void {
		foreach ( Db::rows( 'SELECT * FROM {core_presets} WHERE owner_user = %d AND for_new_order IS NOT NULL ORDER BY for_new_order', $owner ) as $preset ) {
			self::copy_into( $actor, $project_id, $preset, "The {$preset['name']} preset, marked for new projects" );
		}
	}

	/**
	 * The preset's items onto the end of the project's core memory, skipping any it already has (ignoring case), as
	 * long as they fit under MAX_ITEMS; nothing is copied when they don't. Says what was copied and skipped.
	 */
	private static function copy_into( Actor $actor, int $project_id, array $preset, string $permission ): string {
		CoreMemory::ensure_first( $project_id );
		$have = array_map( fn( $r ) => mb_strtolower( $r['text'] ), CoreMemory::rows( $project_id ) );
		$new  = array();
		foreach ( self::items( (int) $preset['id'] ) as $item ) {
			$lower = mb_strtolower( $item['text'] );
			if ( ! in_array( $lower, $have, true ) ) {
				$have[] = $lower;
				$new[]  = $item['text'];
			}
		}
		$skipped = count( self::items( (int) $preset['id'] ) ) - count( $new );
		$count   = count( CoreMemory::rows( $project_id ) );
		if ( $count + count( $new ) > CoreMemory::MAX_ITEMS ) {
			throw new Error( 'core_memory_full', "The {$preset['name']} preset would add " . count( $new ) . " items to $count, past the " . CoreMemory::MAX_ITEMS . ' a core memory holds. Remove some first. Nothing was copied.', 400 );
		}
		$now = Db::now();
		foreach ( $new as $text ) {
			$id = Db::insert( 'core_memory', array(
				'project_id'       => $project_id,
				'position'         => ++$count,
				'text'             => $text,
				'fixed'            => 0,
				'preset_id'        => (int) $preset['id'],
				'created_by_user'  => $actor->user_id,
				'created_by_agent' => $actor->agent,
				'created_at'       => $now,
				'changed_by_user'  => $actor->user_id,
				'changed_by_agent' => $actor->agent,
				'changed_at'       => $now,
			) );
			History::record( $actor, $project_id, 'core_memory', $id, array( 'copied' => array( $preset['name'], $text ) ), false, $permission );
		}
		return 'Added the ' . $preset['name'] . ' preset: ' . count( $new ) . ' ' . ( 1 === count( $new ) ? 'item' : 'items' ) . ' copied' . ( $skipped ? ", $skipped already there" : '' ) . '.';
	}

	/** Only the project's owner and their sessions see the owner's presets; the rule on changing is CoreMemory's. */
	private static function must_see( Actor $actor, array $project ): void {
		if ( ! Projects::owns( $actor, (int) $project['id'] ) ) {
			throw new Error( 'forbidden', "Only {$project['pkey']}'s owner and their sessions see its owner's presets.", 403 );
		}
	}

	/** The owner's preset by name (ignoring case), or a refusal naming the ones there are; null when !$must. */
	private static function find( int $owner, string $name, bool $must = true ): ?array {
		$row = Db::row( 'SELECT * FROM {core_presets} WHERE owner_user = %d AND LOWER(name) = LOWER(%s)', $owner, trim( preg_replace( '/\s+/u', ' ', $name ) ?? '' ) );
		if ( ! $row && $must ) {
			$names = array_column( self::summary( $owner ), 'name' );
			throw new Error( 'not_found', "There's no preset called $name. " . ( $names ? 'The presets are: ' . implode( ', ', $names ) . '.' : 'There are none yet: make one with do: new_preset.' ), 404 );
		}
		return $row;
	}

	private static function items( int $preset_id ): array {
		return Db::rows( 'SELECT * FROM {core_preset_items} WHERE preset_id = %d ORDER BY position, id', $preset_id );
	}

	/** A preset's name: one line of 1 to NAME_MAX characters. */
	private static function clean_name( string $name ): string {
		$name = trim( preg_replace( '/\s+/u', ' ', $name ) ?? '' );
		if ( '' === $name || mb_strlen( $name ) > self::NAME_MAX ) {
			throw new Error( 'invalid', "A preset's name is 1 to " . self::NAME_MAX . ' characters, like Testing. Nothing was changed.', 400 );
		}
		return $name;
	}

	/** An item, checked as a core memory item is; item 1's rule is never in a preset (it is on every project already). */
	private static function clean_item( string $text, array $items, int $except = 0 ): string {
		$text = CoreMemory::clean( $text, $items, $except );
		if ( 0 === strcasecmp( $text, CoreMemory::FIRST ) ) {
			throw new Error( 'core_memory_duplicate', 'That is item 1 of every project\'s core memory already; a preset never holds it. Nothing was changed.', 409 );
		}
		return $text;
	}

	/** Closes the gaps in the order for new projects after one leaves it. */
	private static function close_new_order( int $owner ): void {
		foreach ( Db::rows( 'SELECT id FROM {core_presets} WHERE owner_user = %d AND for_new_order IS NOT NULL ORDER BY for_new_order', $owner ) as $i => $r ) {
			Db::update( 'core_presets', array( 'for_new_order' => $i + 1 ), array( 'id' => $r['id'] ) );
		}
	}

	private static function shaped( array $preset ): array {
		$items = array();
		foreach ( self::items( (int) $preset['id'] ) as $i => $r ) {
			$items[] = array( 'n' => $i + 1, 'text' => $r['text'] );
		}
		return array(
			'preset' => array( 'name' => $preset['name'], 'items' => $items, 'count' => count( $items ) )
				+ ( null !== $preset['for_new_order'] ? array( 'for_new' => (int) $preset['for_new_order'] ) : array() ),
		);
	}
}
