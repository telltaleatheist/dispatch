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
 * A project's releases (DSP-41): the finished stories that went out together, like a daily 6 PM release. A
 * story goes in one with a release link (link(key, release, NAME), DSP-38), so a release is its name and the stories
 * linked to it; it is open until the owner or lead marks it shipped on the releases page, which says so on each of its
 * stories. Its notes are drafted from the stories' titles, grouped by type, until someone edits them.
 * The releases table only keeps what the links can't: when it shipped, and notes someone wrote.
 */
final class Releases {

	/** The longest release notes kept. */
	const NOTES_LENGTH = 20000;

	/** The notes' headings, by story type, in the order they come. */
	const HEADINGS = array(
		'story' => 'New',
		'epic'  => 'New',
		'bug'   => 'Fixed',
		'task'  => 'Other changes',
		'chore' => 'Other changes',
	);

	/** The project's releases, the open ones first (by name), then the shipped ones, the latest first. */
	public static function list( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'see releases' );
		$project = Projects::row( $actor, $project_key );
		$names   = array_column( Db::rows( "SELECT DISTINCT target FROM {links} WHERE project_id = %d AND kind = 'release'", $project['id'] ), 'target' );
		$out     = array_map( fn( $n ) => self::shape( $project, $n ), $names );
		usort( $out, fn( $a, $b ) => array( null !== $a['shipped_at'], (string) $b['shipped_at'], $a['name'] ) <=> array( null !== $b['shipped_at'], (string) $a['shipped_at'], $b['name'] ) );
		return $out;
	}

	/** One release, or not_found when no story is in it. */
	public static function get( Actor $actor, string $project_key, string $name ): array {
		$actor->must( Roles::READ, 'see releases' );
		$project = Projects::row( $actor, $project_key );
		$name    = self::name( $project, $name );
		return self::shape( $project, $name );
	}

	/** The keys of the stories in a release, for the board's filter; not_found when no story is in it. */
	public static function keys( Actor $actor, string $project_key, string $name ): array {
		return array_column( self::get( $actor, $project_key, $name )['stories'], 'key' );
	}

	/**
	 * The open releases with their stories' keys, for the full briefing: what is waiting to go out, and which of it
	 * isn't Done yet.
	 */
	public static function open( int $project_id ): array {
		$project = Db::row( 'SELECT id, pkey FROM {projects} WHERE id = %d', $project_id );
		$out     = array();
		foreach ( array_column( Db::rows( "SELECT DISTINCT target FROM {links} WHERE project_id = %d AND kind = 'release' ORDER BY target", $project_id ), 'target' ) as $n ) {
			$r = self::shape( $project, $n, false );
			if ( null === $r['shipped_at'] ) {
				$out[] = array(
					'name'     => $r['name'],
					'stories'  => array_column( $r['stories'], 'key' ),
					'not_done' => array_column( array_filter( $r['stories'], fn( $s ) => 'done' !== $s['status'] ), 'key' ),
				);
			}
		}
		return $out;
	}

	/**
	 * Marks a release shipped (the owner or lead): every story in it must be Done. Each story's timeline says it
	 * shipped. Returns the release.
	 */
	public static function ship( Actor $actor, string $project_key, string $name ): array {
		$actor->must( Roles::MANAGE, 'ship releases' );
		return Db::transaction( function () use ( $actor, $project_key, $name ) {
			$project = Projects::row( $actor, $project_key, true );
			$name    = self::name( $project, $name );
			$r       = self::shape( $project, $name );
			if ( null !== $r['shipped_at'] ) {
				throw new Error( 'shipped', "$name shipped already, on " . substr( $r['shipped_at'], 0, 10 ) . '.', 409 );
			}
			$open = array_column( array_filter( $r['stories'], fn( $s ) => 'done' !== $s['status'] ), 'key' );
			if ( $open ) {
				throw new Error( 'not_done', "Only Done stories ship: $name has " . implode( ', ', $open ) . ' too. Finish them, or take them out of it (link with remove).', 409 );
			}
			$now = Db::now();
			$id  = self::save( $project, $name, array( 'shipped_at' => $now, 'shipped_by_user' => $actor->user_id, 'shipped_by_agent' => mb_substr( $actor->agent, 0, 100 ) ) );
			History::record( $actor, (int) $project['id'], 'release', $id, array( 'shipped' => array( null, $name ) ) );
			foreach ( $r['stories'] as $s ) {
				Entries::write( $actor, (int) $s['id'], 'link', "Shipped in $name." );
			}
			return self::shape( $project, $name );
		} );
	}

	/** Sets a release's notes (the owner or lead); empty notes go back to the draft from its stories. */
	public static function set_notes( Actor $actor, string $project_key, string $name, string $notes ): array {
		$actor->must( Roles::MANAGE, 'edit release notes' );
		$notes = trim( str_replace( "\r\n", "\n", $notes ) );
		if ( mb_strlen( $notes ) > self::NOTES_LENGTH ) {
			throw new Error( 'invalid', 'Release notes are at most ' . self::NOTES_LENGTH . ' characters.', 400 );
		}
		return Db::transaction( function () use ( $actor, $project_key, $name, $notes ) {
			$project = Projects::row( $actor, $project_key, true );
			$name    = self::name( $project, $name );
			$id      = self::save( $project, $name, array( 'notes' => '' === $notes ? null : $notes ) );
			History::record( $actor, (int) $project['id'], 'release', $id, array( 'notes' => array( null, '' === $notes ? 'drafted' : 'edited' ) ) );
			return self::shape( $project, $name );
		} );
	}

	/**
	 * A story is going into or out of release $name (Links::link): refused once the release has shipped, since what
	 * went out can't change. Call inside the link's transaction.
	 */
	public static function can_change( int $project_id, string $name, string $key ): void {
		$shipped = Db::value( 'SELECT shipped_at FROM {releases} WHERE project_id = %d AND name = %s', $project_id, $name );
		if ( $shipped ) {
			throw new Error( 'shipped', "$name shipped on " . substr( (string) $shipped, 0, 10 ) . ", so what is in it stays as it went out: put $key in the next release.", 409 );
		}
	}

	/**
	 * Notes drafted from the stories: their titles under New, Fixed and Other changes, by type. An overhead card (the
	 * lead's coordinating, DSP-184) ships nothing, so it isn't in them.
	 */
	public static function draft( string $name, array $stories ): string {
		$groups = array();
		foreach ( $stories as $s ) {
			if ( 'overhead' === $s['type'] ) {
				continue;
			}
			$groups[ self::HEADINGS[ $s['type'] ] ?? 'Other changes' ][] = "- {$s['title']} ({$s['key']})";
		}
		$out = array( "# $name" );
		foreach ( array_unique( self::HEADINGS ) as $h ) {
			if ( isset( $groups[ $h ] ) ) {
				$out[] = "\n## $h\n\n" . implode( "\n", $groups[ $h ] );
			}
		}
		return implode( "\n", $out ) . "\n";
	}

	/** The release's name as stored (a link's target), or not_found. */
	private static function name( array $project, string $name ): string {
		$name  = trim( $name );
		$found = '' === $name ? null : Db::value( "SELECT target FROM {links} WHERE project_id = %d AND kind = 'release' AND target = %s LIMIT 1", $project['id'], $name );
		if ( null === $found ) {
			throw new Error( 'not_found', "{$project['pkey']} has no release \"$name\": a story goes in one with link(key, release, its name).", 404 );
		}
		return (string) $found;
	}

	/** Updates the release's row, adding it first when it has none. Returns its id. */
	private static function save( array $project, string $name, array $fields ): int {
		$id = (int) Db::value( 'SELECT id FROM {releases} WHERE project_id = %d AND name = %s FOR UPDATE', $project['id'], $name );
		if ( $id ) {
			Db::update( 'releases', $fields + array( 'updated_at' => Db::now() ), array( 'id' => $id ) );
			return $id;
		}
		return (int) Db::insert( 'releases', $fields + array( 'project_id' => (int) $project['id'], 'name' => $name, 'created_at' => Db::now(), 'updated_at' => Db::now() ) );
	}

	private static function shape( array $project, string $name, bool $notes = true ): array {
		$row     = Db::row( 'SELECT * FROM {releases} WHERE project_id = %d AND name = %s', $project['id'], $name );
		$stories = array_map( fn( $s ) => array(
			'id'     => (int) $s['id'],
			'key'    => "{$project['pkey']}-{$s['number']}",
			'title'  => $s['title'],
			'type'   => $s['type'],
			'status' => $s['status'],
		), Db::rows( "SELECT s.id, s.number, s.title, s.type, s.status FROM {links} l JOIN {stories} s ON s.id = l.story_id WHERE l.project_id = %d AND l.kind = 'release' AND l.target = %s ORDER BY s.number", $project['id'], $name ) );
		$out = array(
			'name'       => $name,
			'shipped_at' => $row && $row['shipped_at'] ? Projects::iso( $row['shipped_at'] ) : null,
			'shipped_by' => $row && $row['shipped_at'] ? $row['shipped_by_agent'] : null,
			'stories'    => $stories,
		);
		if ( $notes ) {
			$out['drafted'] = ! $row || null === $row['notes'];
			$out['notes']   = $out['drafted'] ? self::draft( $name, $stories ) : $row['notes'];
		}
		return $out;
	}
}
