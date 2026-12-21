<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;
use Dispatch\Schema;

/**
 * Records (DSP-248, replacing Experiments, DSP-233): the things a project tracks rather than builds, like a library's
 * items or a trainer's runs. The project names their type ("Item", "Run") and sets their statuses, in order; each
 * record is numbered per project (R1, R2), has a title, a status, the project's fields (RecordFields), files and photos
 * (Attachments), and notes that are only added to, each entry dated and signed, so nothing is written over. A record
 * may sit under another (a set over its volumes, a base run over its variants), be linked to others either way round,
 * and be under an epic. Never clocked: no estimate, queue or check-out.
 */
final class Records {

	const TITLE_MAX    = 200;
	const NOTE_MAX     = 20000;
	const TYPE_MAX     = 40;
	const STATUS_MAX   = 60;
	const STATUSES_MAX = 20;
	/** A project's statuses until it sets its own. */
	const DEFAULT_STATUSES = array( 'Open', 'Done' );
	const LIST_LIMIT       = 50;
	const LIST_MAX         = 500;
	/** What a record's own columns are called in where and sort. */
	const OWN = array( 'status', 'title', 'parent', 'number', 'updated', 'created' );

	/** The project's name for a record: "Item", "Run"; "Record" until it sets one. */
	public static function type( array $project ): string {
		return '' !== (string) ( $project['record_type'] ?? '' ) ? $project['record_type'] : 'Record';
	}

	/** The type's plural, for headings: Items, Runs, Records, Entries. */
	public static function plural( array $project ): string {
		$t = self::type( $project );
		return preg_match( '/[^aeiou]y$/i', $t ) ? substr( $t, 0, -1 ) . 'ies' : ( preg_match( '/(s|x|z|ch|sh)$/i', $t ) ? $t . 'es' : $t . 's' );
	}

	/** The project's statuses, in order: its own, or DEFAULT_STATUSES. */
	public static function statuses( array $project ): array {
		$set = json_decode( (string) ( $project['record_statuses'] ?? '' ), true );
		return is_array( $set ) && $set ? $set : self::DEFAULT_STATUSES;
	}

	/** The record tool: adds (title), changes (id and what changes), reads (id) or lists (neither), by what it's given. */
	public static function tool( Actor $actor, array $in ): array {
		$project = (string) ( $in['project'] ?? '' );
		$id      = self::number( $in['id'] ?? 0 );
		// link: "R3,R7" or a list of them; "-R3" unlinks.
		$links        = is_array( $in['link'] ?? null ) ? $in['link'] : explode( ',', (string) ( $in['link'] ?? '' ) );
		$links        = array_values( array_filter( array_map( fn( $l ) => trim( (string) $l ), $links ), 'strlen' ) );
		$in['link']   = array_values( array_filter( $links, fn( $l ) => ! str_starts_with( $l, '-' ) ) );
		$in['unlink'] = array_values( array_map( fn( $l ) => ltrim( $l, '-' ), array_filter( $links, fn( $l ) => str_starts_with( $l, '-' ) ) ) );
		$changes      = array_filter( array_intersect_key( $in, array_flip( array( 'title', 'status', 'note', 'parent', 'link', 'unlink', 'epic', 'fields', 'file' ) ) ), fn( $v ) => array() !== $v && '' !== $v );
		if ( ! $id ) {
			return isset( $in['title'] ) ? self::add( $actor, $project, $in ) : self::list( $actor, $project, $in );
		}
		return $changes ? self::change( $actor, $project, $id, $changes ) : self::get( $actor, $project, $id );
	}

	/**
	 * Adds a record: title, and as given its first note, status (the first by default), fields, parent (whose epic it
	 * takes unless epic is given), epic, links and a file.
	 */
	public static function add( Actor $actor, string $project_key, array $in ): array {
		$actor->must( Roles::WRITE, 'add records' );
		$title = self::title( (string) ( $in['title'] ?? '' ) );
		$id    = Db::transaction( function () use ( $actor, $project_key, $in, $title ) {
			$project = Projects::row( $actor, $project_key, true );
			$pid     = (int) $project['id'];
			$parent  = self::number( $in['parent'] ?? 0 );
			$above   = $parent ? self::row( $project, $parent ) : null;
			$epic    = '' !== trim( (string) ( $in['epic'] ?? '' ) ) ? self::epic( $actor, $project, (string) $in['epic'] ) : ( $above ? (int) $above['epic_id'] : 0 );
			$now     = Db::now();
			$id      = Db::insert( 'records', array(
				'project_id'       => $pid,
				'number'           => 1 + (int) Db::value( 'SELECT MAX(number) FROM {records} WHERE project_id = %d', $pid ),
				'epic_id'          => $epic,
				'parent_id'        => $above ? (int) $above['id'] : 0,
				'title'            => $title,
				'status'           => isset( $in['status'] ) && '' !== trim( (string) $in['status'] ) ? self::status( $project, (string) $in['status'] ) : self::statuses( $project )[0],
				'notes'            => '' === trim( (string) ( $in['note'] ?? '' ) ) ? '' : self::entry( $actor, (string) $in['note'] ),
				'field_text'       => '',
				'created_by_user'  => $actor->user_id,
				'created_by_agent' => $actor->agent,
				'created_at'       => $now,
				'updated_at'       => $now,
			) );
			if ( ! empty( $in['fields'] ) ) {
				Db::update( 'records', array( 'field_text' => RecordFields::set( $id, RecordFields::of( $pid ), $in['fields'] ) ), array( 'id' => $id ) );
			}
			foreach ( (array) ( $in['link'] ?? array() ) as $other ) {
				self::link( $id, self::row( $project, self::number( $other ) ) );
			}
			return $id;
		} );
		$row = Db::row( 'SELECT * FROM {records} WHERE id = %d', $id );
		if ( '' !== trim( (string) ( $in['file'] ?? '' ) ) ) {
			Attachments::add_to_record( $actor, $row, ...self::file( (string) $in['file'] ) );
		}
		return self::shape( $row, true );
	}

	/**
	 * Changes one: a note is added to its notes (dated and signed); title renames it; status moves it; fields sets
	 * values ('' clears one); parent moves it under another (0 for none); epic moves it to an epic ('0' for none); link
	 * and unlink add and remove links; file keeps a file on it (name, a newline, its base64), with note as its caption.
	 */
	public static function change( Actor $actor, string $project_key, int $number, array $in ): array {
		$actor->must( Roles::WRITE, 'change records' );
		$id = Db::transaction( function () use ( $actor, $project_key, $number, $in ) {
			$project = Projects::row( $actor, $project_key, true );
			$row     = self::row( $project, $number );
			$set     = array();
			if ( isset( $in['title'] ) ) {
				$set['title'] = self::title( (string) $in['title'] );
			}
			if ( isset( $in['status'] ) && '' !== trim( (string) $in['status'] ) ) {
				$set['status'] = self::status( $project, (string) $in['status'] );
			}
			if ( isset( $in['note'] ) && '' !== trim( (string) $in['note'] ) ) {
				$set['notes'] = ( '' === $row['notes'] ? '' : $row['notes'] . "\n\n" ) . self::entry( $actor, (string) $in['note'] );
			}
			if ( isset( $in['epic'] ) && '' !== trim( (string) $in['epic'] ) ) {
				$set['epic_id'] = '0' === trim( (string) $in['epic'] ) ? 0 : self::epic( $actor, $project, (string) $in['epic'] );
			}
			if ( isset( $in['parent'] ) ) {
				$set['parent_id'] = self::number( $in['parent'] ) ? self::parent_for( $row, self::row( $project, self::number( $in['parent'] ) ) ) : 0;
			}
			if ( ! empty( $in['fields'] ) ) {
				$set['field_text'] = RecordFields::set( (int) $row['id'], RecordFields::of( (int) $project['id'] ), $in['fields'] );
			}
			foreach ( (array) ( $in['link'] ?? array() ) as $other ) {
				self::link( (int) $row['id'], self::row( $project, self::number( $other ) ) );
			}
			foreach ( (array) ( $in['unlink'] ?? array() ) as $other ) {
				$o = self::row( $project, self::number( $other ) );
				Db::delete( 'record_links', array( 'a_id' => min( (int) $row['id'], (int) $o['id'] ), 'b_id' => max( (int) $row['id'], (int) $o['id'] ) ) );
			}
			Db::update( 'records', $set + array( 'updated_at' => Db::now() ), array( 'id' => (int) $row['id'] ) );
			return (int) $row['id'];
		} );
		$row = Db::row( 'SELECT * FROM {records} WHERE id = %d', $id );
		if ( '' !== trim( (string) ( $in['file'] ?? '' ) ) ) {
			Attachments::add_to_record( $actor, $row, ...self::file( (string) $in['file'] ) );
		}
		return self::shape( $row, true );
	}

	/** One record, whole: its fields, notes, files, epic, what it sits under, what sits under it, what it links to. */
	public static function get( Actor $actor, string $project_key, int $number ): array {
		$actor->must( Roles::READ, 'read records' );
		return self::shape( self::row( Projects::row( $actor, $project_key ), $number ), true );
	}

	/**
	 * A project's records, a page at a time ($in: offset, limit), filtered by where ("Rarity >= R-5; Scan status = To
	 * scan": each a field or status, title or parent; =, !=, >=, <=, >, < or ~ for contains; nothing after = for
	 * empty, after != for set), status, parent or epic, and sorted by sort ("Value high desc, title": any field or
	 * status, title, number, updated, created; - before a name or desc after it for highest first; empty values last).
	 * By number unless sorted. Each has its last note, or every note with full.
	 */
	public static function list( Actor $actor, string $project_key, array $in = array() ): array {
		$actor->must( Roles::READ, 'read records' );
		$project = Projects::row( $actor, $project_key );
		$defs    = RecordFields::of( (int) $project['id'] );
		$joins   = array();
		$where   = array( 'r.project_id = %d' );
		$args    = array( (int) $project['id'] );
		$join    = function ( array $f ) use ( &$joins ): string {
			$alias            = 'v' . $f['id'];
			$joins[ $alias ]  = $f['id'];
			return $alias;
		};
		$clauses = preg_split( '/\s*[;\n]\s*/', trim( (string) ( $in['where'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY );
		foreach ( array( 'status', 'parent' ) as $own ) {
			if ( '' !== trim( (string) ( $in[ $own ] ?? '' ) ) ) {
				$clauses[] = "$own = " . trim( (string) $in[ $own ] );
			}
		}
		foreach ( $clauses as $clause ) {
			if ( ! preg_match( '/^(.+?)\s*(>=|<=|!=|=|>|<|~)\s*(.*)$/s', $clause, $m ) ) {
				throw new Error( 'invalid', "\"$clause\": a filter is a field, an operator (= != >= <= > < ~) and a value, like \"Rarity >= R-5\".", 400 );
			}
			[ , $name, $op, $value ] = $m;
			[ $sql, $values ]        = self::condition( $project, $defs, trim( $name ), $op, trim( $value ), $join );
			$where[]                 = $sql;
			array_push( $args, ...$values );
		}
		if ( '' !== trim( (string) ( $in['epic'] ?? '' ) ) ) {
			$where[] = 'r.epic_id = %d';
			$args[]  = self::epic( $actor, $project, (string) $in['epic'] );
		}
		$order = array();
		$oargs = array();
		foreach ( preg_split( '/\s*,\s*/', trim( (string) ( $in['sort'] ?? '' ) ), -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$desc = str_starts_with( $part, '-' ) || (bool) preg_match( '/\s+desc$/i', $part );
			$name = trim( (string) preg_replace( '/\s+(asc|desc)$/i', '', ltrim( $part, '-' ) ) );
			$dir  = $desc ? 'DESC' : 'ASC';
			$own  = self::own( $name );
			if ( 'status' === $own ) {
				$list    = self::statuses( $project );
				$order[] = 'FIELD(r.status, ' . implode( ', ', array_fill( 0, count( $list ), '%s' ) ) . ") $dir";
				array_push( $oargs, ...$list );
			} elseif ( $own ) {
				$order[] = array( 'title' => 'r.title', 'parent' => 'r.parent_id', 'number' => 'r.number', 'updated' => 'r.updated_at', 'created' => 'r.created_at' )[ $own ] . " $dir";
			} else {
				$f       = self::field( $defs, $name );
				$col     = $join( $f ) . ( in_array( $f['type'], array( 'text', 'longtext', 'link' ), true ) ? '.value' : '.num' );
				$order[] = "$col IS NULL, $col $dir";
			}
		}
		$order[] = 'r.number ASC';
		$from    = '{records} r' . implode( '', array_map( fn( $a, $fid ) => " LEFT JOIN {record_values} $a ON $a.record_id = r.id AND $a.field_id = " . (int) $fid, array_keys( $joins ), $joins ) );
		$sql     = implode( ' AND ', $where );
		$limit   = max( 1, min( self::LIST_MAX, (int) ( $in['limit'] ?? self::LIST_LIMIT ) ?: self::LIST_LIMIT ) );
		$offset  = max( 0, (int) ( $in['offset'] ?? 0 ) );
		$total   = (int) Db::value( "SELECT COUNT(*) FROM $from WHERE $sql", ...$args );
		$rows    = Db::rows( "SELECT r.* FROM $from WHERE $sql ORDER BY " . implode( ', ', $order ) . " LIMIT $limit OFFSET $offset", ...$args, ...$oargs );
		$values  = RecordFields::values( array_column( $rows, 'id' ), $defs );
		$thumbs  = $rows ? array_column( Db::rows( "SELECT record_id, MIN(id) id FROM {attachments} WHERE thumb <> '' AND record_id IN (" . implode( ',', array_map( 'intval', array_column( $rows, 'id' ) ) ) . ') GROUP BY record_id' ), 'id', 'record_id' ) : array();
		$full    = ! empty( $in['full'] );
		$out     = array(
			'type'     => self::type( $project ),
			'statuses' => self::statuses( $project ),
			'fields'   => RecordFields::shape( $defs ),
			'records'  => array_map( fn( $r ) => self::shape( $r, $full, $values[ (int) $r['id'] ] ?? array() ) + ( isset( $thumbs[ $r['id'] ] ) ? array( 'thumb' => home_url( '/a/' . (int) $thumbs[ $r['id'] ] . '/?thumb=1' ) ) : array() ), $rows ),
			'total'    => $total,
		);
		return $offset + count( $rows ) < $total ? $out + array( 'next_offset' => $offset + count( $rows ) ) : $out;
	}

	/**
	 * The project's record settings (update_project's records): type, its name for a record; statuses, its list in
	 * order (one in use can't be taken off); tracking, whether records are its front page; fields, RecordFields::define.
	 * Its owner (or the owner's agents) only. Returns the settings.
	 */
	public static function settings( Actor $actor, string $project_key, $in ): array {
		$in = is_string( $in ) ? json_decode( $in, true ) : $in;
		if ( ! is_array( $in ) ) {
			throw new Error( 'invalid', 'records is {type, statuses, tracking, fields}.', 400 );
		}
		$actor->must( Roles::WRITE, "set a project's records" );
		return Db::transaction( function () use ( $actor, $project_key, $in ) {
			$project = Projects::row( $actor, $project_key, true );
			if ( ! Projects::owns( $actor, (int) $project['id'] ) ) {
				throw new Error( 'forbidden', "Only the project's owner sets its records' type, statuses and fields.", 403 );
			}
			$set = array();
			if ( isset( $in['type'] ) ) {
				$type = trim( (string) preg_replace( '/\s+/u', ' ', (string) $in['type'] ) );
				if ( mb_strlen( $type ) > self::TYPE_MAX ) {
					throw new Error( 'invalid', 'A record type is a word or two, like Item or Run.', 400 );
				}
				$set['record_type'] = 'record' === strtolower( $type ) ? '' : $type;
			}
			if ( isset( $in['statuses'] ) ) {
				$list = is_array( $in['statuses'] ) ? $in['statuses'] : preg_split( str_contains( (string) $in['statuses'], "\n" ) ? '/\n/' : '/,/', (string) $in['statuses'] );
				$new  = array();
				foreach ( $list as $s ) {
					$s = trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) );
					if ( '' !== $s && ! in_array( strtolower( $s ), array_map( 'strtolower', $new ), true ) ) {
						$new[] = mb_substr( $s, 0, self::STATUS_MAX );
					}
				}
				if ( ! $new || count( $new ) > self::STATUSES_MAX ) {
					throw new Error( 'invalid', 'statuses is the list in order, 1 to ' . self::STATUSES_MAX . ' of them, like To research, Researched, Sold.', 400 );
				}
				foreach ( Db::rows( 'SELECT status, COUNT(*) n FROM {records} WHERE project_id = %d GROUP BY status', $project['id'] ) as $r ) {
					$kept = array_values( array_filter( $new, fn( $s ) => 0 === strcasecmp( $s, $r['status'] ) ) );
					if ( ! $kept ) {
						throw new Error( 'in_use', "{$r['n']} " . ( 1 === (int) $r['n'] ? 'record is' : 'records are' ) . " {$r['status']}: keep that status, or move them first.", 409 );
					}
					if ( $kept[0] !== $r['status'] ) { // the same status in another case: the records follow
						Db::update( 'records', array( 'status' => $kept[0] ), array( 'project_id' => (int) $project['id'], 'status' => $r['status'] ) );
					}
				}
				$set['record_statuses'] = self::DEFAULT_STATUSES === $new ? '' : wp_json_encode( $new );
			}
			if ( isset( $in['tracking'] ) ) {
				$set['tracking'] = Projects::yes( $in['tracking'] ) ? 1 : 0;
			}
			if ( $set ) {
				Db::update( 'projects', $set + array( 'updated_at' => Db::now() ), array( 'id' => (int) $project['id'] ) );
			}
			if ( isset( $in['fields'] ) ) {
				RecordFields::define( $project, $in['fields'] );
			}
			return self::shape_settings( Db::row( 'SELECT * FROM {projects} WHERE id = %d', $project['id'] ) );
		} );
	}

	/** A project's record settings as the tools show them. */
	public static function shape_settings( array $project ): array {
		return array(
			'type'     => self::type( $project ),
			'statuses' => self::statuses( $project ),
			'tracking' => (bool) (int) ( $project['tracking'] ?? 0 ),
			'fields'   => RecordFields::shape( RecordFields::of( (int) $project['id'] ) ),
		);
	}

	/** How many records the project has in each status, in the statuses' order; empty when it has none. */
	public static function counts( array $project ): array {
		$n   = array_column( Db::rows( 'SELECT status, COUNT(*) n FROM {records} WHERE project_id = %d GROUP BY status', $project['id'] ), 'n', 'status' );
		$out = array();
		foreach ( self::statuses( $project ) as $s ) {
			$out[ $s ] = (int) ( $n[ $s ] ?? 0 );
		}
		return array_sum( $out ) ? $out : array();
	}

	/** The project's open epics, for the website's form: key and title, in board order. */
	public static function epics( Actor $actor, string $project_key ): array {
		$project = Projects::row( $actor, $project_key );
		return array_map( fn( $r ) => array( 'key' => $project['pkey'] . '-' . $r['number'], 'title' => $r['title'] ), Db::rows(
			"SELECT number, title FROM {stories} WHERE project_id = %d AND type = 'epic' AND status NOT IN ('done', 'wontdo') ORDER BY sort_order IS NULL, sort_order, number", $project['id']
		) );
	}

	/**
	 * Schema version 54: each experiment becomes a record (its id, number, epic, parent, notes and links), in its
	 * project's first status, and the experiments tables go. Runs once: a later install finds no experiments table.
	 */
	public static function carry_over_experiments(): void {
		global $wpdb;
		$old = Schema::table( 'experiments' );
		if ( ! self::table_there( $old ) ) {
			return;
		}
		$first = array();
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $old ), ARRAY_A ) as $e ) {
			$pid             = (int) $e['project_id'];
			$first[ $pid ] ??= self::statuses( (array) Db::row( 'SELECT * FROM {projects} WHERE id = %d', $pid ) )[0];
			if ( null === Db::value( 'SELECT id FROM {records} WHERE id = %d', $e['id'] ) ) {
				Db::insert( 'records', array_intersect_key( $e, array_flip( array( 'id', 'project_id', 'number', 'epic_id', 'parent_id', 'title', 'notes', 'created_by_user', 'created_by_agent', 'created_at', 'updated_at' ) ) ) + array( 'status' => $first[ $pid ], 'field_text' => '' ) );
			}
		}
		$links = Schema::table( 'experiment_links' );
		if ( self::table_there( $links ) ) {
			$wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (a_id, b_id) SELECT a_id, b_id FROM %i', Schema::table( 'record_links' ), $links ) );
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $links ) );
		}
		$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $old ) );
	}

	/** Whether a table is there, a temporary one too (the tests'). */
	private static function table_there( string $table ): bool {
		global $wpdb;
		$was = $wpdb->suppress_errors( true );
		$n   = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
		$wpdb->suppress_errors( $was );
		return null !== $n;
	}

	/** "R12", "E12" (an experiment's), "#12", 12 or "12": the number. */
	public static function number( $id ): int {
		return (int) preg_replace( '/^[A-Za-z#]+-?/', '', trim( (string) $id ) );
	}

	/** The record's row, by its number in the project. */
	public static function row( array $project, int $number ): array {
		$row = $number ? Db::row( 'SELECT * FROM {records} WHERE project_id = %d AND number = %d', $project['id'], $number ) : null;
		if ( ! $row ) {
			throw new Error( 'not_found', "There's no " . strtolower( self::type( $project ) ) . " R$number in {$project['pkey']}.", 404 );
		}
		return $row;
	}

	/** A where clause's SQL and values, for a record's own column or a field. */
	private static function condition( array $project, array $defs, string $name, string $op, string $value, callable $join ): array {
		$own = self::own( $name );
		if ( 'status' === $own ) {
			$list = self::statuses( $project );
			$at   = array_search( self::status( $project, $value ), $list, true );
			$pick = array( '=' => fn( $i ) => $i === $at, '!=' => fn( $i ) => $i !== $at, '>=' => fn( $i ) => $i >= $at, '<=' => fn( $i ) => $i <= $at, '>' => fn( $i ) => $i > $at, '<' => fn( $i ) => $i < $at )[ $op ] ?? null;
			if ( ! $pick ) {
				throw new Error( 'invalid', 'Status takes = != >= <= > <, by the statuses\' order: ' . implode( ', ', $list ) . '.', 400 );
			}
			$in = array_values( array_filter( $list, fn( $s, $i ) => $pick( $i ), ARRAY_FILTER_USE_BOTH ) );
			return $in ? array( 'r.status IN (' . implode( ', ', array_fill( 0, count( $in ), '%s' ) ) . ')', $in ) : array( '1 = 0', array() );
		}
		if ( 'title' === $own ) {
			return '~' === $op ? array( 'r.title LIKE %s', array( '%' . $GLOBALS['wpdb']->esc_like( $value ) . '%' ) ) : array( 'r.title ' . ( '!=' === $op ? '<>' : $op ) . ' %s', array( $value ) );
		}
		if ( 'parent' === $own ) {
			if ( ! in_array( $op, array( '=', '!=' ), true ) ) {
				throw new Error( 'invalid', 'Parent takes = or !=, and a record (R3) or nothing for none.', 400 );
			}
			$id = '' === $value || '0' === $value ? 0 : (int) self::row( $project, self::number( $value ) )['id'];
			return array( 'r.parent_id ' . ( '=' === $op ? '=' : '<>' ) . ' %d', array( $id ) );
		}
		if ( $own ) {
			throw new Error( 'invalid', "$name sorts but doesn't filter: filter by a field, status, title or parent.", 400 );
		}
		$f = self::field( $defs, $name );
		$a = $join( $f );
		if ( '' === $value && in_array( $op, array( '=', '!=' ), true ) ) {
			return array( "$a.record_id IS " . ( '=' === $op ? 'NULL' : 'NOT NULL' ), array() );
		}
		if ( '~' === $op ) {
			return array( "$a.value LIKE %s", array( '%' . $GLOBALS['wpdb']->esc_like( $value ) . '%' ) );
		}
		$sql_op = '!=' === $op ? '<>' : $op;
		if ( in_array( $f['type'], array( 'text', 'longtext', 'link' ), true ) ) {
			return array( "( LOWER($a.value) $sql_op LOWER(%s)" . ( '!=' === $op ? " OR $a.value IS NULL )" : ' )' ), array( $value ) );
		}
		$num = RecordFields::clean( $f, $value )[1];
		return array( "( $a.num $sql_op %f" . ( '!=' === $op ? " OR $a.num IS NULL )" : ' )' ), array( $num ) );
	}

	/** A name as one of a record's own columns (OWN), or null for a field. */
	private static function own( string $name ): ?string {
		$n = strtolower( trim( $name ) );
		return in_array( $n, self::OWN, true ) ? $n : null;
	}

	/** The field named, or a refusal listing the project's fields. */
	private static function field( array $defs, string $name ): array {
		$f = RecordFields::find( $defs, $name );
		if ( ! $f ) {
			throw new Error( 'invalid', "There's no field $name. Fields: " . ( $defs ? implode( ', ', array_column( $defs, 'label' ) ) : 'none yet' ) . '; and a record\'s own: ' . implode( ', ', self::OWN ) . '.', 400 );
		}
		return $f;
	}

	/** One of the project's statuses, matched in any case. */
	private static function status( array $project, string $status ): string {
		foreach ( self::statuses( $project ) as $s ) {
			if ( 0 === strcasecmp( $s, trim( $status ) ) ) {
				return $s;
			}
		}
		throw new Error( 'invalid', "$status isn't a status here: " . implode( ', ', self::statuses( $project ) ) . '.', 400 );
	}

	private static function title( string $title ): string {
		$title = trim( preg_replace( '/\s+/u', ' ', $title ) ?? '' );
		if ( '' === $title ) {
			throw new Error( 'invalid', 'A record needs a title: what it is, in a line.', 400 );
		}
		return mb_substr( $title, 0, self::TITLE_MAX );
	}

	/** A dated, signed entry for the notes. */
	private static function entry( Actor $actor, string $note ): string {
		$who = Actor::FROM_BROWSER === $actor->name_from ? (string) Stories::user_name( $actor->user_id ) : $actor->agent;
		return '**' . wp_date( 'M j, Y, g:i A' ) . ', ' . $who . ':** ' . mb_substr( trim( $note ), 0, self::NOTE_MAX );
	}

	/** file: its name, a newline, its bytes in base64. */
	private static function file( string $file ): array {
		$parts = explode( "\n", ltrim( $file ), 2 );
		$data  = 2 === count( $parts ) ? base64_decode( preg_replace( '/\s+/', '', $parts[1] ), true ) : false;
		if ( false === $data ) {
			throw new Error( 'invalid', 'file is the file\'s name, a newline, then its bytes in base64 (base64 -i FILE).', 400 );
		}
		return array( $parts[0], $data );
	}

	/** The epic's id, from its key: one of this project's epics. */
	private static function epic( Actor $actor, array $project, string $key ): int {
		$row = Stories::row( $actor, $key );
		if ( (int) $row['project_id'] !== (int) $project['id'] || 'epic' !== $row['type'] ) {
			throw new Error( 'invalid', strtoupper( trim( $key ) ) . " isn't an epic of {$project['pkey']}.", 400 );
		}
		return (int) $row['id'];
	}

	/** $above's id, once sure $row isn't above it already: a record can't sit under itself. */
	private static function parent_for( array $row, array $above ): int {
		for ( $at = $above; $at; $at = (int) $at['parent_id'] ? Db::row( 'SELECT * FROM {records} WHERE id = %d', $at['parent_id'] ) : null ) {
			if ( (int) $at['id'] === (int) $row['id'] ) {
				throw new Error( 'invalid', "R{$above['number']} sits under R{$row['number']}: it can't also be above it.", 400 );
			}
		}
		return (int) $above['id'];
	}

	private static function link( int $id, array $other ): void {
		if ( (int) $other['id'] !== $id ) {
			$pair = array( 'a_id' => min( $id, (int) $other['id'] ), 'b_id' => max( $id, (int) $other['id'] ) );
			if ( null === Db::value( 'SELECT a_id FROM {record_links} WHERE a_id = %d AND b_id = %d', $pair['a_id'], $pair['b_id'] ) ) {
				Db::insert( 'record_links', $pair );
			}
		}
	}

	/**
	 * What the tools and pages show. In a list ($full false) the last entry of its notes in place of all of them and
	 * a count of its files; whole, every note, its files, its links, and what sits under it with their fields and photos.
	 */
	private static function shape( array $r, bool $full, ?array $values = null ): array {
		$id      = (int) $r['id'];
		$project = Db::row( 'SELECT id, pkey, record_type, record_statuses FROM {projects} WHERE id = %d', $r['project_id'] );
		$defs    = null === $values || $full ? RecordFields::of( (int) $r['project_id'] ) : array();
		$values  = $values ?? RecordFields::values( array( $id ), $defs )[ $id ];
		$parent  = (int) $r['parent_id'] ? Db::value( 'SELECT number FROM {records} WHERE id = %d', $r['parent_id'] ) : null;
		$epic    = (int) $r['epic_id'] ? Db::row( 'SELECT number, title FROM {stories} WHERE id = %d', $r['epic_id'] ) : null;
		$parts   = '' === $r['notes'] ? array() : preg_split( '/\n\n(?=\*\*)/', $r['notes'] );
		$out     = array(
			'id'         => 'R' . $r['number'],
			'title'      => $r['title'],
			'status'     => $r['status'],
			'fields'     => (object) $values,
			'parent'     => null === $parent ? null : 'R' . $parent,
			'epic'       => $epic ? $project['pkey'] . '-' . $epic['number'] : null,
			'entries'    => count( $parts ),
			'by'         => $r['created_by_agent'],
			'created_at' => Projects::iso( $r['created_at'] ),
			'updated_at' => Projects::iso( $r['updated_at'] ),
		);
		if ( ! $full ) {
			$under = (int) Db::value( 'SELECT COUNT(*) FROM {records} WHERE parent_id = %d', $id );
			return $out + array( 'files' => Attachments::count_for_record( $id ) ) + ( $under ? array( 'under_it' => $under ) : array() ) + array( 'last' => $parts ? end( $parts ) : null );
		}
		$kids  = Db::rows( 'SELECT * FROM {records} WHERE parent_id = %d ORDER BY number', $id );
		$kv    = RecordFields::values( array_column( $kids, 'id' ), $defs );
		$links = array_column( Db::rows( 'SELECT IF(a_id = %d, b_id, a_id) other FROM {record_links} WHERE a_id = %d OR b_id = %d', $id, $id, $id ), 'other' );
		return $out + array(
			'type'       => self::type( $project ),
			'epic_title' => $epic['title'] ?? null,
			'links'      => $links ? array_map( fn( $n ) => 'R' . $n, array_column( Db::rows( 'SELECT number FROM {records} WHERE id IN (' . implode( ',', array_map( 'intval', $links ) ) . ') ORDER BY number' ), 'number' ) ) : array(),
			'under_it'   => array_map( fn( $k ) => array( 'id' => 'R' . $k['number'], 'title' => $k['title'], 'status' => $k['status'], 'fields' => (object) ( $kv[ (int) $k['id'] ] ?? array() ), 'photos' => Attachments::photos_for_record( (int) $k['id'], 4 ) ), $kids ),
			'files'      => Attachments::for_record( $id ),
			'notes'      => $r['notes'],
		);
	}
}
