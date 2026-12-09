<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * Experiments (DSP-233): what was tried and what came of it, for anything (a training tweak, a page variant, a
 * prompt), kept to look at together afterwards. Each is a title and running notes under an epic of the project,
 * numbered per project (E1, E2), and never clocked: no estimate, status, queue or check-out. Notes are only added to,
 * each entry dated and signed, so a result is never written over. An experiment may sit under another (a category is
 * an experiment with others under it) and be linked to others, either way round.
 */
final class Experiments {

	const TITLE_MAX = 200;
	const NOTE_MAX  = 20000;

	/** The experiment tool: adds, changes, reads or lists, by what it is given. */
	public static function tool( Actor $actor, array $in ): array {
		$project = (string) ( $in['project'] ?? '' );
		$id      = self::number( $in['id'] ?? 0 );
		// link: "E3,E7" or a list of them; "-E3" unlinks.
		$links        = is_array( $in['link'] ?? null ) ? $in['link'] : explode( ',', (string) ( $in['link'] ?? '' ) );
		$links        = array_values( array_filter( array_map( fn( $l ) => trim( (string) $l ), $links ), 'strlen' ) );
		$in['link']   = array_values( array_filter( $links, fn( $l ) => ! str_starts_with( $l, '-' ) ) );
		$in['unlink'] = array_values( array_map( fn( $l ) => ltrim( $l, '-' ), array_filter( $links, fn( $l ) => str_starts_with( $l, '-' ) ) ) );
		$changes      = array_filter( array_intersect_key( $in, array_flip( array( 'title', 'note', 'parent', 'link', 'unlink', 'epic' ) ) ), fn( $v ) => array() !== $v );
		if ( ! $id ) {
			return isset( $in['title'] ) ? self::add( $actor, $project, (string) ( $in['epic'] ?? '' ), (string) $in['title'], (string) ( $in['note'] ?? '' ), self::number( $in['parent'] ?? 0 ), $in['link'] )
				: self::list( $actor, $project, (string) ( $in['epic'] ?? '' ), ! empty( $in['full'] ) );
		}
		return $changes ? self::change( $actor, $project, $id, $changes ) : self::get( $actor, $project, $id );
	}

	/** Adds an experiment under an epic (or under the parent's epic), with its first note and links if given. */
	public static function add( Actor $actor, string $project_key, string $epic_key, string $title, string $note = '', int $parent = 0, array $links = array() ): array {
		$actor->must( Roles::WRITE, 'record experiments' );
		$title = self::title( $title );
		return Db::transaction( function () use ( $actor, $project_key, $epic_key, $title, $note, $parent, $links ) {
			$project = Projects::row( $actor, $project_key, true );
			$above   = $parent ? self::row( (int) $project['id'], $parent ) : null;
			$epic    = '' !== trim( $epic_key ) ? self::epic( $actor, $project, $epic_key ) : ( $above ? (int) $above['epic_id'] : 0 );
			if ( ! $epic ) {
				throw new Error( 'invalid', 'An experiment goes under an epic: give epic (its key), or a parent experiment.', 400 );
			}
			$number = 1 + (int) Db::value( 'SELECT MAX(number) FROM {experiments} WHERE project_id = %d', $project['id'] );
			$now    = Db::now();
			$id     = Db::insert( 'experiments', array(
				'project_id'       => (int) $project['id'],
				'number'           => $number,
				'epic_id'          => $epic,
				'parent_id'        => $above ? (int) $above['id'] : 0,
				'title'            => $title,
				'notes'            => '' === trim( $note ) ? '' : self::entry( $actor, $note ),
				'created_by_user'  => $actor->user_id,
				'created_by_agent' => $actor->agent,
				'created_at'       => $now,
				'updated_at'       => $now,
			) );
			foreach ( $links as $other ) {
				self::link( $id, self::row( (int) $project['id'], self::number( $other ) ) );
			}
			return self::shape( Db::row( 'SELECT * FROM {experiments} WHERE id = %d', $id ), true );
		} );
	}

	/**
	 * Changes one: a note is added to its notes (dated and signed), title renames it, parent moves it under another (0
	 * for none), epic moves it to another epic, link and unlink add and remove links (experiment numbers).
	 */
	public static function change( Actor $actor, string $project_key, int $number, array $in ): array {
		$actor->must( Roles::WRITE, 'record experiments' );
		return Db::transaction( function () use ( $actor, $project_key, $number, $in ) {
			$project = Projects::row( $actor, $project_key, true );
			$row     = self::row( (int) $project['id'], $number );
			$set     = array();
			if ( isset( $in['title'] ) ) {
				$set['title'] = self::title( (string) $in['title'] );
			}
			if ( isset( $in['note'] ) && '' !== trim( (string) $in['note'] ) ) {
				$set['notes'] = ( '' === $row['notes'] ? '' : $row['notes'] . "\n\n" ) . self::entry( $actor, (string) $in['note'] );
			}
			if ( isset( $in['epic'] ) && '' !== trim( (string) $in['epic'] ) ) {
				$set['epic_id'] = self::epic( $actor, $project, (string) $in['epic'] );
			}
			if ( isset( $in['parent'] ) ) {
				$set['parent_id'] = self::number( $in['parent'] ) ? self::parent_for( $row, self::row( (int) $project['id'], self::number( $in['parent'] ) ) ) : 0;
			}
			foreach ( (array) ( $in['link'] ?? array() ) as $other ) {
				self::link( (int) $row['id'], self::row( (int) $project['id'], self::number( $other ) ) );
			}
			foreach ( (array) ( $in['unlink'] ?? array() ) as $other ) {
				$o = self::row( (int) $project['id'], self::number( $other ) );
				Db::delete( 'experiment_links', array( 'a_id' => min( (int) $row['id'], (int) $o['id'] ), 'b_id' => max( (int) $row['id'], (int) $o['id'] ) ) );
			}
			Db::update( 'experiments', $set + array( 'updated_at' => Db::now() ), array( 'id' => (int) $row['id'] ) );
			return self::shape( Db::row( 'SELECT * FROM {experiments} WHERE id = %d', $row['id'] ), true );
		} );
	}

	/** One experiment, whole: its notes, its epic, what it sits under, what sits under it and what it links to. */
	public static function get( Actor $actor, string $project_key, int $number ): array {
		$actor->must( Roles::READ, 'read experiments' );
		$project = Projects::row( $actor, $project_key );
		return self::shape( self::row( (int) $project['id'], $number ), true );
	}

	/**
	 * A project's experiments (or one epic's), in tree order: each category followed by what sits under it, newest
	 * first at each level. Without $full, each has its last entry instead of every note.
	 */
	public static function list( Actor $actor, string $project_key, string $epic_key = '', bool $full = false ): array {
		$actor->must( Roles::READ, 'read experiments' );
		$project = Projects::row( $actor, $project_key );
		$epic    = '' !== trim( $epic_key ) ? self::epic( $actor, $project, $epic_key ) : 0;
		$rows    = Db::rows( 'SELECT * FROM {experiments} WHERE project_id = %d' . ( $epic ? ' AND epic_id = %d' : '' ) . ' ORDER BY updated_at DESC, id DESC', ...( $epic ? array( $project['id'], $epic ) : array( $project['id'] ) ) );
		$kids    = array();
		$ids     = array_column( $rows, 'id' );
		foreach ( $rows as $r ) {
			$up            = in_array( $r['parent_id'], $ids, false ) ? (int) $r['parent_id'] : 0; // a parent outside this list: shown at the top
			$kids[ $up ][] = $r;
		}
		$out  = array();
		$walk = function ( int $id, int $depth ) use ( &$walk, &$out, $kids, $full ) {
			foreach ( $kids[ $id ] ?? array() as $r ) {
				$out[] = self::shape( $r, $full ) + array( 'depth' => $depth );
				$walk( (int) $r['id'], $depth + 1 );
			}
		};
		$walk( 0, 0 );
		return array( 'experiments' => $out, 'total' => count( $out ) );
	}

	/** The project's open epics, for the website's form: key and title, in board order. */
	public static function epics( Actor $actor, string $project_key ): array {
		$project = Projects::row( $actor, $project_key );
		return array_map( fn( $r ) => array( 'key' => $project['pkey'] . '-' . $r['number'], 'title' => $r['title'] ), Db::rows(
			"SELECT number, title FROM {stories} WHERE project_id = %d AND type = 'epic' AND status NOT IN ('done', 'wontdo') ORDER BY sort_order IS NULL, sort_order, number", $project['id']
		) );
	}

	/** "E12", 12 or "12": the number. */
	private static function number( $id ): int {
		return (int) ltrim( trim( (string) $id ), 'Ee' );
	}

	private static function title( string $title ): string {
		$title = trim( preg_replace( '/\s+/u', ' ', $title ) ?? '' );
		if ( '' === $title ) {
			throw new Error( 'invalid', 'An experiment needs a title: what was tried, in a line.', 400 );
		}
		return mb_substr( $title, 0, self::TITLE_MAX );
	}

	/** A dated, signed entry for the notes. */
	private static function entry( Actor $actor, string $note ): string {
		$who = Actor::FROM_BROWSER === $actor->name_from ? (string) Stories::user_name( $actor->user_id ) : $actor->agent;
		return '**' . wp_date( 'M j, Y, g:i A' ) . ', ' . $who . ':** ' . mb_substr( trim( $note ), 0, self::NOTE_MAX );
	}

	/** The epic's id, from its key: one of this project's epics. */
	private static function epic( Actor $actor, array $project, string $key ): int {
		$row = Stories::row( $actor, $key );
		if ( (int) $row['project_id'] !== (int) $project['id'] || 'epic' !== $row['type'] ) {
			throw new Error( 'invalid', strtoupper( trim( $key ) ) . " isn't an epic of {$project['pkey']}.", 400 );
		}
		return (int) $row['id'];
	}

	private static function row( int $project_id, int $number ): array {
		$row = $number ? Db::row( 'SELECT * FROM {experiments} WHERE project_id = %d AND number = %d', $project_id, $number ) : null;
		if ( ! $row ) {
			throw new Error( 'not_found', "There's no experiment E$number here.", 404 );
		}
		return $row;
	}

	/** $above's id, once sure $row isn't above it already: an experiment can't sit under itself. */
	private static function parent_for( array $row, array $above ): int {
		for ( $at = $above; $at; $at = (int) $at['parent_id'] ? Db::row( 'SELECT * FROM {experiments} WHERE id = %d', $at['parent_id'] ) : null ) {
			if ( (int) $at['id'] === (int) $row['id'] ) {
				throw new Error( 'invalid', "E{$above['number']} sits under E{$row['number']}: it can't also be above it.", 400 );
			}
		}
		return (int) $above['id'];
	}

	private static function link( int $id, array $other ): void {
		if ( (int) $other['id'] !== $id ) {
			$pair = array( 'a_id' => min( $id, (int) $other['id'] ), 'b_id' => max( $id, (int) $other['id'] ) );
			if ( null === Db::value( 'SELECT a_id FROM {experiment_links} WHERE a_id = %d AND b_id = %d', $pair['a_id'], $pair['b_id'] ) ) {
				Db::insert( 'experiment_links', $pair );
			}
		}
	}

	/** What the tools and pages show. Without $full, the last entry of its notes in place of all of them. */
	private static function shape( array $r, bool $full ): array {
		$id    = (int) $r['id'];
		$num   = fn( $ids ) => $ids ? array_map( fn( $n ) => 'E' . $n, array_column( Db::rows( 'SELECT number FROM {experiments} WHERE id IN (' . implode( ',', array_map( 'intval', $ids ) ) . ') ORDER BY number' ), 'number' ) ) : array();
		$links = array_column( Db::rows( 'SELECT IF(a_id = %d, b_id, a_id) other FROM {experiment_links} WHERE a_id = %d OR b_id = %d', $id, $id, $id ), 'other' );
		$epic  = Db::row( 'SELECT s.number, s.title, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.id = %d', $r['epic_id'] );
		$parts = '' === $r['notes'] ? array() : preg_split( '/\n\n(?=\*\*)/', $r['notes'] );
		return array(
			'id'         => 'E' . $r['number'],
			'title'      => $r['title'],
			'epic'       => $epic ? $epic['pkey'] . '-' . $epic['number'] : null,
			'epic_title' => $epic['title'] ?? null,
			'parent'     => (int) $r['parent_id'] ? ( $num( array( (int) $r['parent_id'] ) )[0] ?? null ) : null,
			'under_it'   => $num( array_column( Db::rows( 'SELECT id FROM {experiments} WHERE parent_id = %d', $id ), 'id' ) ),
			'links'      => $num( $links ),
			'entries'    => count( $parts ),
			'by'         => $r['created_by_agent'],
			'created_at' => Projects::iso( $r['created_at'] ),
			'updated_at' => Projects::iso( $r['updated_at'] ),
		) + ( $full ? array( 'notes' => $r['notes'] ) : array( 'last' => $parts ? end( $parts ) : null ) );
	}
}
