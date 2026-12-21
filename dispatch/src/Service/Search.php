<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * One search across a project's stories (with what we know about each, DSP-25), docs, notes, ideas (DSP-153) and records (DSP-237, DSP-249), best matches first (scores run from 0 to 1 within each
 * kind, so the best story, doc and note come first, newest leading).
 *
 * Uses MariaDB's full-text indexes (natural language mode). Those skip words under 3 letters and common words
 * ("how", "the"), so when they find nothing, a plain substring search runs instead: every word must appear.
 *
 * With search by meaning on (Meaning, DSP-187), what is closest in meaning joins in, and the two rankings are blended
 * (reciprocal rank fusion): a match both ways comes first, then the words' matches, weighted a little higher so an
 * exact word still leads, then those found by meaning alone. A story's key in the query (like DSP-12) always comes first.
 */
final class Search {

	const KINDS = array( 'story', 'doc', 'note', 'idea', 'record' );

	/** Reciprocal rank fusion: a thing's score is weight / ( K + its place ) in each ranking it is in. */
	const K       = 10;
	const W_WORDS = 1.2;

	/**
	 * @param string[] $kinds   any of story, doc, note, idea, record (experiment: record) (all when empty)
	 * @param bool     $meaning false for words alone, for a caller on a write path (add_note's closest notes)
	 */
	public static function run( Actor $actor, string $project_key, string $query, array $kinds = array(), int $limit = 20, bool $meaning = true ): array {
		$actor->must( Roles::READ, 'search' );
		$query = trim( preg_replace( '/\s+/u', ' ', $query ) ?? '' );
		if ( '' === $query ) {
			throw new Error( 'invalid', 'Search for something: a few words that would appear in what you want.', 400 );
		}
		$kinds = $kinds ? array_values( array_intersect( self::KINDS, array_map( fn( $k ) => 'experiment' === strtolower( $k ) ? 'record' : strtolower( $k ), $kinds ) ) ) : self::KINDS;
		if ( ! $kinds ) {
			throw new Error( 'invalid', 'Search kinds are story, doc, note, idea and record.', 400 );
		}
		$project = Projects::row( $actor, $project_key );
		$limit   = max( 1, min( 100, $limit ) );

		$pid  = (int) $project['id'];
		$hits = self::full_text( $pid, $project['pkey'], $query, $kinds, $limit );
		if ( ! $hits ) {
			$hits = self::substring( $pid, $project['pkey'], $query, $kinds, $limit );
		}
		usort( $hits, fn( $a, $b ) => $b['score'] <=> $a['score'] ?: strcmp( $b['at'] ?? '', $a['at'] ?? '' ) );
		$near = $meaning ? Meaning::ranked( $pid, $query, $kinds, $limit ) : null;
		if ( null !== $near ) {
			$hits = self::blend( $hits, $near, $pid, $project['pkey'] );
		}
		$hits = self::key_first( $hits, $query, $pid, $project['pkey'], $kinds );
		return array_map( function ( $h ) use ( $query ) {
			$h['snippet'] = self::snippet( $h['body'], $query );
			unset( $h['body'], $h['oid'] );
			return $h;
		}, array_slice( $hits, 0, $limit ) );
	}

	/** The words' ranking and the meaning's, as one (reciprocal rank fusion), best first. */
	private static function blend( array $words, array $near, int $pid, string $pkey ): array {
		$rows  = array();
		$score = array();
		foreach ( array_values( $words ) as $i => $h ) {
			$k           = $h['kind'] . ':' . $h['oid'];
			$rows[ $k ]  = $h;
			$score[ $k ] = self::W_WORDS / ( self::K + $i + 1 );
		}
		$missing = array();
		foreach ( $near as $i => $m ) {
			$k           = $m['kind'] . ':' . $m['id'];
			$score[ $k ] = ( $score[ $k ] ?? 0 ) + 1 / ( self::K + $i + 1 );
			if ( ! isset( $rows[ $k ] ) ) {
				$missing[ $m['kind'] ][] = $m['id'];
			}
		}
		foreach ( $missing as $kind => $ids ) {
			foreach ( self::by_ids( $kind, $pid, $ids, $pkey ) as $h ) {
				$rows[ $kind . ':' . $h['oid'] ] = $h;
			}
		}
		$out = array();
		foreach ( $score as $k => $s ) {
			if ( isset( $rows[ $k ] ) ) {
				$out[] = array( 'score' => $s ) + $rows[ $k ];
			}
		}
		usort( $out, fn( $a, $b ) => $b['score'] <=> $a['score'] ?: strcmp( $b['at'] ?? '', $a['at'] ?? '' ) );
		return $out;
	}

	/** A story named by its key in the query (like DSP-12) comes first, found or not. */
	private static function key_first( array $hits, string $query, int $pid, string $pkey, array $kinds ): array {
		if ( ! in_array( 'story', $kinds, true ) || ! preg_match_all( '/\b' . preg_quote( $pkey, '/' ) . '-(\d+)\b/i', $query, $m ) ) {
			return $hits;
		}
		$first = array();
		foreach ( array_unique( array_map( 'intval', $m[1] ) ) as $number ) {
			$id = (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $pid, $number );
			if ( ! $id ) {
				continue;
			}
			$hits = array_values( array_filter( $hits, fn( $h ) => ! ( 'story' === $h['kind'] && $id === $h['oid'] ) ) );
			$first[] = self::by_ids( 'story', $pid, array( $id ), $pkey )[0];
		}
		return array_merge( $first, $hits );
	}

	/** Hits for these ids of one kind, as hit() shapes them. */
	private static function by_ids( string $kind, int $pid, array $ids, string $pkey ): array {
		[ $table, , $select ] = self::sources()[ $kind ];
		$rows = Db::rows( "SELECT $select, 0 AS score FROM $table WHERE project_id = %d AND id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ')', $pid );
		return array_map( fn( $r ) => self::hit( $kind, $r, $pkey ), $rows );
	}

	private static function full_text( int $pid, string $pkey, string $q, array $kinds, int $limit ): array {
		$hits = array();
		foreach ( self::sources() as $kind => [ $table, $cols, $select ] ) {
			if ( ! in_array( $kind, $kinds, true ) ) {
				continue;
			}
			// One MATCH per full-text index: a story's title and body, and what we know, are indexed apart.
			$groups = (array) $cols;
			$scores = array_map( fn( $c ) => "IFNULL(MATCH($c) AGAINST (%s IN NATURAL LANGUAGE MODE), 0)", $groups );
			$match  = '(' . implode( ' + ', $scores ) . ')';
			$qs     = array_fill( 0, count( $groups ), $q );
			$rows   = Db::rows( "SELECT $select, $match AS score FROM $table WHERE project_id = %d AND $match > 0 ORDER BY score DESC LIMIT $limit", ...array_merge( $qs, array( $pid ), $qs ) );
			// Each table scores against its own word counts, so raw scores can't be compared across kinds. Scale each
			// kind so its best match is 1: the best story, doc and note stand level, then by date.
			$best = $rows ? max( (float) $rows[0]['score'], 1e-9 ) : 1;
			foreach ( $rows as $r ) {
				$r['score'] = (float) $r['score'] / $best;
				$hits[]     = self::hit( $kind, $r, $pkey );
			}
		}
		return $hits;
	}

	private static function substring( int $pid, string $pkey, string $q, array $kinds, int $limit ): array {
		global $wpdb;
		$words = array_values( array_filter( explode( ' ', mb_strtolower( $q ) ), fn( $w ) => mb_strlen( $w ) >= 2 ) );
		if ( ! $words ) {
			return array();
		}
		$hits = array();
		foreach ( self::sources() as $kind => [ $table, $cols, $select ] ) {
			if ( ! in_array( $kind, $kinds, true ) ) {
				continue;
			}
			$where = array();
			$args  = array( $pid );
			$cols  = implode( ',', (array) $cols );
			foreach ( $words as $w ) {
				$where[] = "LOWER(CONCAT_WS(' ', $cols)) LIKE %s";
				$args[]  = '%' . $wpdb->esc_like( $w ) . '%';
			}
			$rows = Db::rows( "SELECT $select, 0 AS score FROM $table WHERE project_id = %d AND " . implode( ' AND ', $where ) . " LIMIT $limit", ...$args );
			foreach ( $rows as $r ) {
				$hits[] = self::hit( $kind, $r, $pkey );
			}
		}
		return $hits;
	}

	/** kind => [table, indexed columns (a list when they are in more than one index), selected columns] */
	private static function sources(): array {
		return array(
			// What we know comes first in the text a snippet is cut from: it is the story's current picture.
			'story' => array( '{stories}', array( 'title,body', 'known' ), "id AS oid, number AS ref, title, CONCAT_WS('\n', known, body) AS body, status, updated_at AS at" ),
			'doc'   => array( '{docs}', 'title,body', 'id AS oid, slug AS ref, title, body, NULL AS status, updated_at AS at' ),
			'note'  => array( '{notes}', 'title,body,tags', 'id AS oid, id AS ref, title, body, NULL AS status, created_at AS at, replaced_by, tags' ),
			// An idea's status is what was decided (new, yes, later or no), and the person's note leads its text.
			'idea'  => array( '{ideas}', 'title,body,grp,note', "id AS oid, number AS ref, title, CONCAT_WS('\n', note, body) AS body, state AS status, updated_at AS at, grp, note" ),
			// A record says the epic it is under, if any (DSP-237); its fields and notes are its text, the latest last.
			'record' => array( '{records}', 'title,notes,field_text', "id AS oid, number AS ref, title, CONCAT_WS('\n', field_text, notes) AS body, status, updated_at AS at, (SELECT e.number FROM {stories} e WHERE e.id = {records}.epic_id) AS epic_number" ),
		);
	}

	private static function hit( string $kind, array $r, string $pkey ): array {
		// A note says whether it is a decision and whether a newer one replaced it (DSP-106): search still finds it.
		$note = 'note' === $kind ? array(
			'decision'    => in_array( Notes::DECISION, explode( ', ', (string) $r['tags'] ), true ),
			'replaced_by' => $r['replaced_by'] ? (int) $r['replaced_by'] : null,
		) : array();
		// An idea says its group and the note left with the choice on it (DSP-153).
		$idea = 'idea' === $kind ? array( 'group' => $r['grp'], 'note' => $r['note'] ) : array();
		$exp  = 'record' === $kind && null !== $r['epic_number'] ? array( 'epic' => "$pkey-{$r['epic_number']}" ) : array();
		$refs = array(
			'story'      => "$pkey-{$r['ref']}",
			'note'       => (int) $r['ref'],
			'idea'       => (int) $r['ref'],
			'record'     => "R{$r['ref']}",
		);
		return $note + $idea + $exp + array(
			'kind'   => $kind,
			'ref'    => $refs[ $kind ] ?? $r['ref'],
			'title'  => $r['title'],
			'status' => $r['status'],
			'at'     => Projects::iso( $r['at'] ),
			'score'  => round( (float) $r['score'], 4 ),
			'body'   => $r['body'],
			'oid'    => (int) $r['oid'],
		);
	}

	/** About 200 characters of the body around the first query word found, on one line. */
	public static function snippet( string $body, string $query, int $width = 200 ): string {
		$flat = trim( preg_replace( '/\s+/u', ' ', $body ) ?? '' );
		$at   = false;
		foreach ( explode( ' ', $query ) as $w ) {
			if ( mb_strlen( $w ) >= 2 && false !== ( $p = mb_stripos( $flat, $w ) ) ) {
				$at = false === $at ? $p : min( $at, $p );
			}
		}
		$start = false === $at ? 0 : max( 0, $at - (int) ( $width / 3 ) );
		$cut   = mb_substr( $flat, $start, $width );
		return ( $start > 0 ? '...' : '' ) . $cut . ( $start + $width < mb_strlen( $flat ) ? '...' : '' );
	}
}
