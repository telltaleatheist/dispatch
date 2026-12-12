<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * Assets (DSP-243): a project's downloads (DSP-159), the files agents need the owner to fetch, sorted into folders the
 * owner makes, so a long list stays workable. Folders are one level, named once per project; a download not in one is
 * Unfiled (folder 0). The owner moves several at once, and marks several Downloaded or Won't get with one answer.
 * Agents still ask with ask_owner and download, and never see folders: these actions are the website's (rest_only).
 */
final class Assets {

	const NAME_MAX = 60;

	/** The Assets page: the folders, by name, and every download with its folder. */
	public static function page( Actor $actor, string $project_key ): array {
		$assets  = Questions::list( $actor, $project_key, 'all', null, 'download' );
		$project = Projects::row( $actor, $project_key );
		$placed  = array();
		foreach ( Db::rows( "SELECT id, folder_id FROM {questions} WHERE project_id = %d AND kind = 'download'", $project['id'] ) as $r ) {
			$placed[ (int) $r['id'] ] = (int) $r['folder_id'];
		}
		$folders = self::folders( (int) $project['id'] );
		$known   = array_column( $folders, 'id' );
		foreach ( $assets as &$a ) {
			$f           = $placed[ $a['id'] ] ?? 0;
			$a['folder'] = in_array( $f, $known, true ) ? $f : 0;
		}
		unset( $a );
		return array( 'folders' => $folders, 'assets' => $assets );
	}

	/**
	 * The asset_folder action: makes a folder (name), renames one (folder and name) or deletes one (folder and
	 * delete), whose assets go back to Unfiled.
	 */
	public static function folder( Actor $actor, array $in ): array {
		$project = self::owned( $actor, (string) ( $in['project'] ?? '' ), 'sort its assets into folders' );
		$id      = (int) ( $in['folder'] ?? 0 );
		if ( ! $id ) {
			$name = self::name( (int) $project['id'], (string) ( $in['name'] ?? '' ) );
			$id   = Db::insert( 'asset_folders', array( 'project_id' => (int) $project['id'], 'name' => $name, 'created_by_user' => $actor->user_id, 'created_at' => Db::now() ) );
			return array( 'folder' => array( 'id' => $id, 'name' => $name ), 'happened' => "Made the folder $name." );
		}
		$row = self::folder_row( (int) $project['id'], $id );
		if ( ! empty( $in['delete'] ) ) {
			return Db::transaction( function () use ( $project, $row ) {
				$n = (int) Db::value( 'SELECT COUNT(*) FROM {questions} WHERE project_id = %d AND folder_id = %d', $project['id'], $row['id'] );
				Db::update( 'questions', array( 'folder_id' => 0 ), array( 'project_id' => (int) $project['id'], 'folder_id' => (int) $row['id'] ) );
				Db::delete( 'asset_folders', array( 'id' => (int) $row['id'] ) );
				return array( 'deleted' => (int) $row['id'], 'happened' => "Deleted the folder {$row['name']}" . ( $n ? '; ' . self::count( $n ) . ' went back to Unfiled.' : '.' ) );
			} );
		}
		$name = self::name( (int) $project['id'], (string) ( $in['name'] ?? '' ), (int) $row['id'] );
		Db::update( 'asset_folders', array( 'name' => $name ), array( 'id' => (int) $row['id'] ) );
		return array( 'folder' => array( 'id' => (int) $row['id'], 'name' => $name ), 'happened' => "Renamed the folder {$row['name']} to $name." );
	}

	/** Moves assets (their Q numbers) into a folder, or with folder 0 back to Unfiled. */
	public static function move( Actor $actor, string $project_key, array $ids, int $folder ): array {
		$project = self::owned( $actor, $project_key, 'sort its assets into folders' );
		$ids     = self::ids( (int) $project['id'], $project_key, $ids );
		$name    = $folder ? self::folder_row( (int) $project['id'], $folder )['name'] : 'Unfiled';
		Db::transaction( function () use ( $ids, $folder ) {
			foreach ( $ids as $id ) {
				Db::update( 'questions', array( 'folder_id' => $folder ), array( 'id' => $id ) );
			}
		} );
		return array( 'moved' => $ids, 'folder' => $folder, 'happened' => 'Moved ' . self::count( count( $ids ) ) . " to $name." );
	}

	/**
	 * Marks several assets at once, with one answer for all: downloaded (where they were put) or wont_get (why). All or
	 * none: one that isn't waiting any more refuses the lot, saying which.
	 */
	public static function answer( Actor $actor, string $project_key, array $ids, string $outcome, string $answer, string $note = '' ): array {
		$project = self::owned( $actor, $project_key, 'mark its downloads' );
		$ids     = self::ids( (int) $project['id'], $project_key, $ids );
		$outcome = strtolower( trim( $outcome ) ) ?: 'downloaded';
		if ( ! in_array( $outcome, array( 'downloaded', 'wont_get' ), true ) ) {
			throw new Error( 'invalid', 'Outcome is downloaded or wont_get.', 400 );
		}
		$closed = Db::rows( "SELECT id, status FROM {questions} WHERE id IN (" . implode( ',', $ids ) . ") AND status <> 'open' ORDER BY id" );
		if ( $closed ) {
			throw new Error( 'wrong_status', implode( ', ', array_map( fn( $r ) => 'Q' . $r['id'] . ' is already ' . str_replace( '_', ' ', $r['status'] ), $closed ) ) . '. Nothing was marked; leave ' . ( 1 === count( $closed ) ? 'it' : 'them' ) . ' out.', 409 );
		}
		Db::transaction( function () use ( $actor, $ids, $outcome, $answer, $note ) {
			foreach ( $ids as $id ) {
				Questions::answer( $actor, $id, $answer, $outcome, $note );
			}
		} );
		return array( 'answered' => $ids, 'status' => $outcome, 'happened' => ( 'downloaded' === $outcome ? 'Marked ' . self::count( count( $ids ) ) . ' downloaded.' : 'Marked ' . self::count( count( $ids ) ) . " won't get." ) );
	}

	/** A project's folders, by name. */
	private static function folders( int $project_id ): array {
		return array_map( fn( $r ) => array( 'id' => (int) $r['id'], 'name' => $r['name'] ), Db::rows( 'SELECT id, name FROM {asset_folders} WHERE project_id = %d ORDER BY name, id', $project_id ) );
	}

	/** The project, when the actor owns it: only the owner (and the owner's agents) sorts and marks its assets. */
	private static function owned( Actor $actor, string $project_key, string $to_do ): array {
		$actor->must( Roles::WRITE, $to_do );
		$project = Projects::row( $actor, $project_key );
		if ( ! Projects::owns( $actor, (int) $project['id'] ) ) {
			throw new Error( 'forbidden', "Only the project's owner can $to_do.", 403 );
		}
		return $project;
	}

	private static function folder_row( int $project_id, int $id ): array {
		$row = Db::row( 'SELECT * FROM {asset_folders} WHERE id = %d AND project_id = %d', $id, $project_id );
		if ( ! $row ) {
			throw new Error( 'not_found', "There's no folder $id in this project.", 404 );
		}
		return $row;
	}

	/** A folder's name, trimmed, and not one the project already has (any case). */
	private static function name( int $project_id, string $name, int $except = 0 ): string {
		$name = trim( preg_replace( '/\s+/', ' ', $name ) );
		if ( '' === $name ) {
			throw new Error( 'invalid', 'A folder needs a name, like "Game models".', 400 );
		}
		if ( mb_strlen( $name ) > self::NAME_MAX ) {
			throw new Error( 'invalid', 'A folder\'s name is at most ' . self::NAME_MAX . ' characters.', 400 );
		}
		if ( 'unfiled' === mb_strtolower( $name ) ) {
			throw new Error( 'invalid', 'Unfiled is where assets in no folder are; name the folder something else.', 400 );
		}
		if ( Db::value( 'SELECT id FROM {asset_folders} WHERE project_id = %d AND LOWER(name) = LOWER(%s) AND id <> %d', $project_id, $name, $except ) ) {
			throw new Error( 'duplicate', "There's already a folder called $name.", 409 );
		}
		return $name;
	}

	/** Q numbers (12 or "Q12") as ids, each a download in this project, once each. */
	private static function ids( int $project_id, string $project_key, array $ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( fn( $i ) => (int) ltrim( trim( (string) $i ), 'Qq' ), $ids ) ) ) );
		if ( ! $ids ) {
			throw new Error( 'invalid', 'Say which assets (ids, their Q numbers).', 400 );
		}
		$found   = array_map( 'intval', array_column( Db::rows( "SELECT id FROM {questions} WHERE project_id = %d AND kind = 'download' AND id IN (" . implode( ',', $ids ) . ')', $project_id ), 'id' ) );
		$missing = array_diff( $ids, $found );
		if ( $missing ) {
			throw new Error( 'not_found', implode( ', ', array_map( fn( $i ) => "Q$i", $missing ) ) . ( 1 === count( $missing ) ? ' is' : ' are' ) . " not an asset of $project_key.", 404 );
		}
		sort( $ids );
		return $ids;
	}

	private static function count( int $n ): string {
		return 1 === $n ? '1 asset' : "$n assets";
	}
}
