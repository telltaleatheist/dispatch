<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

/**
 * Lists of stories as agents get them (DSP-181, DSP-186, DSP-188): a row per story with its key and title, and only the
 * fields asked for; PAGE at a time, with how many there are and the offset of the next page, so an agent reads the next
 * page only when it needs it, or narrows with query. list_stories and every lane of the briefing use them.
 */
final class Rows {

	/** The fields a row can be asked for (fields), beside its key and title. held_by is the agent holding it. */
	const FIELDS = array( 'status', 'type', 'points', 'parent', 'held_by', 'assigned_to', 'needs_owner', 'waits_on', 'areas', 'known' );

	/** Rows a page gives unless the call asks for another number, and the most one call gives (DSP-190). */
	const PAGE = 10;
	const MAX  = 500;

	/** What a page says when the call asked for more than MAX. */
	const MOST = 'A call gives 500 at most: page on with offset (next_offset), or narrow with query.';

	/**
	 * A story as one row: its key and title, its status when the list spans several ($status), and each of $fields
	 * (FIELDS) asked for, null or empty when it has none. A list with fields: [] is titles to pick from; get_story
	 * gives one whole.
	 */
	public static function row( array $story, array $fields = array(), bool $status = false ): array {
		$row = array( 'key' => $story['key'], 'title' => $story['title'] ) + ( $status ? array( 'status' => $story['status'] ) : array() );
		foreach ( array_intersect( self::FIELDS, $fields ) as $f ) {
			$row[ $f ] = 'held_by' === $f ? ( $story['claim']['agent'] ?? null ) : ( $story[ $f ] ?? ( in_array( $f, array( 'waits_on', 'areas' ), true ) ? array() : null ) );
		}
		return $row;
	}

	/** The rows of a page of stories: whole with full: true, else row() with the call's fields. */
	public static function rows( array $stories, array $in, bool $status ): array {
		if ( ! empty( $in['full'] ) ) {
			return $stories;
		}
		$fields = array_map( 'strval', (array) ( $in['fields'] ?? array() ) );
		return array_map( fn( $s ) => self::row( $s, $fields, $status ), $stories );
	}

	/**
	 * One lane of a list (DSP-188): its first PAGE stories as rows (with $fields), and when there are more, how many in all and where
	 * the rest is, as [rows, more or null].
	 */
	public static function lane( array $stories, bool $status, string $rest, array $fields = array() ): array {
		$rows = array_map( fn( $s ) => self::row( $s, $fields, $status ), array_slice( $stories, 0, self::PAGE ) );
		return array( $rows, count( $stories ) > self::PAGE ? array( 'count' => count( $stories ), 'rest' => $rest ) : null );
	}

	/** [limit, offset] from a call's input: PAGE unless it says, MAX at most. */
	public static function limits( array $in ): array {
		return array( max( 1, min( self::MAX, isset( $in['limit'] ) ? (int) $in['limit'] : self::PAGE ) ), max( 0, (int) ( $in['offset'] ?? 0 ) ) );
	}

	/**
	 * One page under $name: its rows, total (how many in all) and next_offset while more are left; most, when the call
	 * ($in) asked for more than MAX.
	 */
	public static function page( string $name, array $rows, int $total, int $offset, array $in = array() ): array {
		$next = $offset + count( $rows );
		return array( $name => array_values( $rows ), 'total' => $total ) + ( $next < $total ? array( 'next_offset' => $next ) : array() )
			+ ( (int) ( $in['limit'] ?? 0 ) > self::MAX ? array( 'most' => self::MOST ) : array() );
	}

	/**
	 * A question for the owner as a row (DSP-190): its id, story, question and recommendation; once closed, its status,
	 * answer and when. get_briefing's questions and only: questions give these.
	 */
	public static function question( array $q ): array {
		$row = array_intersect_key( $q, array_flip( array( 'id', 'story', 'question', 'recommendation' ) ) );
		return 'open' === $q['status'] ? $row : $row + array_intersect_key( $q, array_flip( array( 'status', 'answer', 'answered_at' ) ) );
	}

	/**
	 * A query as SQL on a story's title and body: every word (two letters or more) in one or the other, as
	 * [conditions, values] on the stories table as s; none for an empty query.
	 */
	public static function words( string $query ): array {
		$where = array();
		$args  = array();
		foreach ( preg_split( '/\s+/u', trim( $query ) ) ?: array() as $w ) {
			if ( mb_strlen( $w ) < 2 ) {
				continue;
			}
			$like    = '%' . addcslashes( $w, '\\%_' ) . '%';
			$where[] = '( s.title LIKE %s OR s.body LIKE %s )';
			array_push( $args, $like, $like );
		}
		return array( $where, $args );
	}
}
