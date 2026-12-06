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
 * A project's Dispatch core memory (DSP-167): the few rules an agent must never forget, kept in order, numbered from 1.
 * Called "Dispatch core memory" everywhere agents read it, so it isn't taken for Claude Code's own memory files (those
 * are Memory, DSP-87). Item 1 is FIRST on every project: it stays first and can't be reworded, moved or removed.
 *
 * Only the project's owner (on the website, or a session of theirs when no lead is named) or its lead changes it,
 * never a helper, and every change carries the owner's words that asked for it (permission), kept as the note on its
 * history row. Past AIM items the answer says so; only MAX_ITEMS refuses.
 *
 * Each row keeps preset_id, empty for now: the preset an item was copied from (DSP-169), only for the page to show.
 */
final class CoreMemory {

	const FIRST     = "Only edit the Dispatch core memories or presets with the user's explicit permission";
	const MAX_ITEMS = 100;
	const MAX_CHARS = 200;
	const AIM       = 10;
	/** The owner's words that asked for a change: a sentence or two, not an essay. */
	const PERMISSION_MAX = 1000;
	const DOES           = array( 'add', 'edit', 'remove', 'move' );
	/** How many changes the page lists. */
	const HISTORY_SHOWN = 30;

	/**
	 * The project's core memory, item 1 first, for anyone who can see the project; for its owner and their sessions,
	 * also the owner's presets (DSP-169), by name. With $preset, that preset's items instead.
	 */
	public static function list( Actor $actor, string $project_key, string $preset = '' ): array {
		$actor->must( Roles::READ, 'see projects' );
		$project = Projects::row( $actor, $project_key );
		if ( '' !== trim( $preset ) ) {
			return CorePresets::read( $actor, $project, $preset );
		}
		$presets = Projects::owns( $actor, (int) $project['id'] ) ? CorePresets::summary( (int) $project['created_by_user'] ) : array();
		return self::shaped( $project ) + ( $presets ? array( 'presets' => $presets ) : array() );
	}

	/**
	 * One change, from the core_memory tool: do, n, text, to and permission. add puts text at the end (or at place
	 * to); edit rewords item n; remove takes it out; move puts it at place to. Nothing moves above item 1.
	 */
	public static function change( Actor $actor, string $project_key, array $in ): array {
		$actor->must( Roles::WRITE, 'change a project\'s Dispatch core memory' );
		$do     = strtolower( trim( (string) ( $in['do'] ?? '' ) ) );
		$preset = trim( (string) ( $in['preset'] ?? '' ) );
		if ( ! in_array( $do, array_merge( self::DOES, CorePresets::DOES ), true ) ) {
			throw new Error( 'invalid', 'do is ' . implode( ', ', array_merge( self::DOES, CorePresets::DOES ) ) . '; leave it out to list the Dispatch core memory (or, with preset, read that preset).', 400 );
		}
		$web        = Actor::FROM_BROWSER === $actor->name_from;
		$permission = trim( (string) ( $in['permission'] ?? '' ) );
		if ( '' === $permission && $web ) {
			$permission = ( Stories::user_name( $actor->user_id ) ?? 'The owner' ) . ', on the website';
		}

		return Db::transaction( function () use ( $actor, $project_key, $in, $do, $preset, $permission ) {
			$project = Projects::row( $actor, $project_key );
			$pid     = (int) $project['id'];
			Db::value( 'SELECT id FROM {projects} WHERE id = %d FOR UPDATE', $pid ); // one change at a time
			self::must_change( $actor, $project );
			if ( '' === $permission ) {
				throw new Error( 'permission_required', "A change to {$project['pkey']}'s Dispatch core memory needs permission: the owner's words that asked for it, like \"Sam, in chat, " . gmdate( 'Y-m-d' ) . ': add ..." Agents never change it on their own. Nothing was changed.', 400 );
			}
			if ( mb_strlen( $permission ) > self::PERMISSION_MAX ) {
				throw new Error( 'invalid', 'permission is the owner\'s words, ' . self::PERMISSION_MAX . ' characters at most. Nothing was changed.', 400 );
			}
			// A preset's items, or the preset itself (DSP-169): the same rule and permission, its own list.
			if ( '' !== $preset || in_array( $do, CorePresets::DOES, true ) ) {
				return CorePresets::change( $actor, $project, $in, $do, $preset, $permission );
			}
			self::ensure_first( $pid );
			$items = self::rows( $pid );
			$count = count( $items );
			$n     = (int) ( $in['n'] ?? 0 );
			$to    = isset( $in['to'] ) && '' !== $in['to'] ? (int) $in['to'] : null;
			if ( 'add' !== $do ) {
				if ( $n < 1 || $n > $count ) {
					throw new Error( 'invalid', "$do needs n, an item's number: 1 to $count.", 400 );
				}
				if ( 1 === $n ) {
					throw new Error( 'core_memory_fixed', 'Item 1 of the Dispatch core memory is fixed: it can\'t be reworded, moved or removed.', 400 );
				}
			}
			if ( null !== $to && ( $to < 2 || $to > $count + ( 'add' === $do ? 1 : 0 ) ) ) {
				throw new Error( 'invalid', 'to is the place it goes: 2 to ' . ( $count + ( 'add' === $do ? 1 : 0 ) ) . '; item 1 stays first.', 400 );
			}
			$now = Db::now();
			$who = array( 'changed_by_user' => $actor->user_id, 'changed_by_agent' => $actor->agent, 'changed_at' => $now );
			switch ( $do ) {
				case 'add':
					if ( $count >= self::MAX_ITEMS ) {
						throw new Error( 'core_memory_full', "{$project['pkey']}'s Dispatch core memory has " . self::MAX_ITEMS . ' items, the most it holds. Remove or merge some first.', 400 );
					}
					$text = self::clean( (string) ( $in['text'] ?? '' ), $items );
					$at   = $to ?? $count + 1;
					self::shift( $pid, $at, 1 );
					$id = Db::insert( 'core_memory', array(
						'project_id'       => $pid,
						'position'         => $at,
						'text'             => $text,
						'fixed'            => 0,
						'created_by_user'  => $actor->user_id,
						'created_by_agent' => $actor->agent,
						'created_at'       => $now,
					) + $who );
					History::record( $actor, $pid, 'core_memory', $id, array( 'created' => array( null, $text ) ), false, $permission );
					$did = "Added item $at.";
					break;
				case 'edit':
					$row  = $items[ $n - 1 ];
					$text = self::clean( (string) ( $in['text'] ?? '' ), $items, (int) $row['id'] );
					if ( $text === $row['text'] ) {
						return self::shaped( $project ) + array( 'did' => "Item $n already says that; nothing changed." );
					}
					Db::update( 'core_memory', array( 'text' => $text ) + $who, array( 'id' => $row['id'] ) );
					History::record( $actor, $pid, 'core_memory', (int) $row['id'], array( 'text' => array( $row['text'], $text ) ), false, $permission );
					$did = "Reworded item $n.";
					break;
				case 'remove':
					$row = $items[ $n - 1 ];
					Db::delete( 'core_memory', array( 'id' => $row['id'] ) );
					self::shift( $pid, $n + 1, -1 );
					History::record( $actor, $pid, 'core_memory', (int) $row['id'], array( 'removed' => array( $row['text'], null ) ), false, $permission );
					$did = "Removed item $n.";
					break;
				default: // move
					if ( null === $to ) {
						throw new Error( 'invalid', "move needs to, the place item $n goes: 2 to $count.", 400 );
					}
					$row = $items[ $n - 1 ];
					if ( $to !== $n ) {
						// Take it out, close the gap, open one at its new place.
						Db::update( 'core_memory', array( 'position' => 0 ), array( 'id' => $row['id'] ) );
						self::shift( $pid, $n + 1, -1 );
						self::shift( $pid, $to, 1 );
						Db::update( 'core_memory', array( 'position' => $to ) + $who, array( 'id' => $row['id'] ) );
						History::record( $actor, $pid, 'core_memory', (int) $row['id'], array( 'position' => array( $n, $to ) ), false, $permission );
					}
					$did = "Moved item $n to $to.";
			}
			return self::shaped( $project ) + array( 'did' => $did );
		} );
	}

	/**
	 * Who may change it: the project's owner (Projects::owns: its maker or the site's owner) on the website; or, among
	 * their sessions, the project's lead when one is named, any of them when none is. A helper never; anyone else never.
	 */
	public static function must_change( Actor $actor, array $project ): void {
		$key = $project['pkey'];
		if ( ! Projects::owns( $actor, (int) $project['id'] ) ) {
			throw new Error( 'forbidden', "Only $key's owner or its lead changes its Dispatch core memory.", 403 );
		}
		if ( Actor::FROM_BROWSER === $actor->name_from ) {
			return;
		}
		if ( str_contains( $actor->agent, ' / ' ) ) {
			throw new Error( 'forbidden', "A helper never changes $key's Dispatch core memory; ask your lead, who asks the owner.", 403 );
		}
		$lead = (string) ( $project['lead'] ?? '' );
		if ( '' !== $lead && 0 !== strcasecmp( $lead, $actor->agent ) ) {
			throw new Error( 'forbidden', "Only $key's owner or its lead ($lead) changes its Dispatch core memory; ask the lead.", 403 );
		}
	}

	/**
	 * The core memory as numbered lines, "1. Only edit ...", item 1 first, whole and never cut (DSP-168): what an agent
	 * is shown when it gets its bearings (the start line, get_briefing, check_out). Small on the wire: no who or when.
	 */
	public static function lines( int $project_id ): array {
		return array_map( fn( $r, $i ) => ( $i + 1 ) . '. ' . $r['text'], $rows = self::rows( $project_id ), array_keys( $rows ) );
	}

	/** The same lines by the project's key, for an answer about one of its stories; none for a project not found. */
	public static function lines_for( string $project_key ): array {
		$pid = Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', $project_key );
		return null === $pid ? array() : self::lines( (int) $pid );
	}

	/** What the start line says before the lines (DSP-168): what it is, that item 1 binds, and who changes it. */
	const HEADING = 'Dispatch core memory for %s (the rules every agent here keeps; item 1 binds you; only the owner, or the lead at the owner\'s word, changes it with core_memory):';

	/** Whether the actor may change it, for the page. */
	public static function can_change( Actor $actor, array $project ): bool {
		try {
			self::must_change( $actor, $project );
			return $actor->can( Roles::WRITE );
		} catch ( Error $e ) {
			return false;
		}
	}

	/** Item 1, on a project that hasn't got it: first, with everything else one place down. Safe to run again. */
	public static function ensure_first( int $project_id ): void {
		if ( Db::value( 'SELECT id FROM {core_memory} WHERE project_id = %d AND fixed = 1', $project_id ) ) {
			return;
		}
		self::shift( $project_id, 1, 1 );
		$now = Db::now();
		Db::insert( 'core_memory', array(
			'project_id'       => $project_id,
			'position'         => 1,
			'text'             => self::FIRST,
			'fixed'            => 1,
			'created_by_user'  => 0,
			'created_by_agent' => 'Dispatch',
			'created_at'       => $now,
			'changed_by_user'  => 0,
			'changed_by_agent' => 'Dispatch',
			'changed_at'       => $now,
		) );
	}

	/** Schema version 43: item 1 on every project already there. */
	public static function seed(): void {
		foreach ( Db::rows( 'SELECT id FROM {projects} ORDER BY id' ) as $p ) {
			self::ensure_first( (int) $p['id'] );
		}
	}

	/** The project page's Core memory screen: the list, whether this person may change it, and the latest changes. */
	public static function page( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'see projects' );
		$project = Projects::row( $actor, $project_key );
		$can = self::can_change( $actor, $project );
		return self::shaped( $project ) + array(
			'can_change' => $can,
			'history'    => self::history( (int) $project['id'] ),
			'presets'    => $can ? CorePresets::summary( (int) $project['created_by_user'] ) : array(), // for "Add a preset"
		);
	}

	/** The latest changes, newest first, each in words with the permission it carried. */
	public static function history( int $project_id ): array {
		$rows = Db::rows( "SELECT field, old_value, new_value, agent, user_id, note, created_at FROM {history} WHERE project_id = %d AND object_type = 'core_memory' ORDER BY id DESC LIMIT %d", $project_id, self::HISTORY_SHOWN );
		return array_map( fn( $r ) => array(
			'what'       => match ( $r['field'] ) {
				'created'  => 'Added "' . $r['new_value'] . '"',
				'copied'   => 'Added "' . $r['new_value'] . '" from the ' . $r['old_value'] . ' preset',
				'text'     => 'Reworded "' . $r['old_value'] . '" to "' . $r['new_value'] . '"',
				'removed'  => 'Removed "' . $r['old_value'] . '"',
				'position' => 'Moved item ' . $r['old_value'] . ' to ' . $r['new_value'],
				default    => $r['field'],
			},
			'permission' => (string) $r['note'],
			'by'         => array( 'user' => Stories::user_name( (int) $r['user_id'] ), 'agent' => $r['agent'] ),
			'at'         => Projects::iso( $r['created_at'] ),
		), $rows );
	}

	/** The rows, item 1 first. */
	public static function rows( int $project_id ): array {
		return Db::rows( 'SELECT * FROM {core_memory} WHERE project_id = %d ORDER BY position, id', $project_id );
	}

	/**
	 * Moves every item at place $from or after by $by places (one row at a time: at most MAX_ITEMS), in a project's core
	 * memory, or in a preset's items with $table core_preset_items and $parent_col preset_id.
	 */
	public static function shift( int $parent, int $from, int $by, string $table = 'core_memory', string $parent_col = 'project_id' ): void {
		$rows = Db::rows( "SELECT id, position FROM {{$table}} WHERE $parent_col = %d AND position >= %d ORDER BY position " . ( $by > 0 ? 'DESC' : 'ASC' ), $parent, $from );
		foreach ( $rows as $r ) {
			Db::update( $table, array( 'position' => (int) $r['position'] + $by ), array( 'id' => $r['id'] ) );
		}
	}

	/** One line, 1 to MAX_CHARS characters, and not word for word an item already there (ignoring case). */
	public static function clean( string $text, array $items, int $except = 0 ): string {
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) ?? '' );
		if ( '' === $text ) {
			throw new Error( 'invalid', 'Give text: the item, ' . self::MAX_CHARS . ' characters or less. Nothing was changed.', 400 );
		}
		if ( mb_strlen( $text ) > self::MAX_CHARS ) {
			throw new Error( 'core_memory_too_long', 'That item is ' . mb_strlen( $text ) . ' characters; a Dispatch core memory item is ' . self::MAX_CHARS . ' or less. Nothing was changed.', 400 );
		}
		foreach ( $items as $i => $row ) {
			if ( (int) $row['id'] !== $except && 0 === strcasecmp( $row['text'], $text ) ) {
				throw new Error( 'core_memory_duplicate', 'Item ' . ( $i + 1 ) . ' already says that. Nothing was changed.', 409 );
			}
		}
		return $text;
	}

	/**
	 * The answer: every item with its number, and the count against the aim. An item copied from a preset says which
	 * (from), while that preset is still there.
	 */
	public static function shaped( array $project ): array {
		$pid   = (int) $project['id'];
		$items = array();
		$names = array();
		foreach ( Db::rows( 'SELECT DISTINCT p.id, p.name FROM {core_presets} p JOIN {core_memory} c ON c.preset_id = p.id WHERE c.project_id = %d', $pid ) as $p ) {
			$names[ (int) $p['id'] ] = $p['name'];
		}
		foreach ( self::rows( $pid ) as $i => $r ) {
			$from    = $names[ (int) $r['preset_id'] ] ?? null;
			$items[] = array( 'n' => $i + 1, 'text' => $r['text'] ) + ( $r['fixed'] ? array( 'fixed' => true ) : array() ) + ( null !== $from ? array( 'from' => $from ) : array() ) + array(
				'by' => array( 'user' => Stories::user_name( (int) $r['changed_by_user'] ), 'agent' => $r['changed_by_agent'] ),
				'at' => Projects::iso( $r['changed_at'] ),
			);
		}
		$count = count( $items );
		return array( 'project' => $project['pkey'], 'core_memory' => $items, 'count' => $count )
			+ ( $count > self::AIM ? array( 'over_aim' => "$count items in the Dispatch core memory; the aim is " . self::AIM . ' or fewer. Merge or remove some when the owner agrees.' ) : array() );
	}
}
