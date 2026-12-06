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
 * A project's memories (DSP-87, DSP-173): Claude's memories of how work is done on the project, and of the places and
 * references it uses. Each belongs to one project only, never to a person, and is shared by every agent on it: every
 * member's session on every machine gets the same MEMORY.md, an index of one line per memory under INDEX_BYTES
 * (decision #266). The Dispatch hook writes that index (file_text) and files what agents write in the folder back here
 * (filed). The project's owner, or its lead, reviews them (keep, strike). What is about a person or their machines
 * stays in that person's own ~/.claude/CLAUDE.md, which Dispatch leaves alone. user_id is who wrote each one.
 */
final class Memory {

	/** kind => the heading its lines have in MEMORY.md. */
	const KINDS = array(
		'preference' => 'How work is done on %s',
		'reference'  => 'Machines, places and references',
	);

	/** The first line of a MEMORY.md written by Dispatch: the hook only works on a folder whose MEMORY.md has it. */
	const MARKER = '<!-- dispatch-memory:';

	/** A memory file's type (its frontmatter) => where it goes: a kind of the project's memory, or a project note. */
	const TYPES = array( 'user' => 'preference', 'feedback' => 'preference', 'reference' => 'reference', 'project' => 'note' );

	/** MEMORY.md stays under this many bytes (decision #266): the newest memories first, the rest counted. */
	const INDEX_BYTES = 8000;

	/** How long a struck memory stays on the review page with its Undo (DSP-170), in minutes. */
	const UNDO_MINUTES = 15;

	/** The project's memories, newest first: what MEMORY.md in its repo shows, the same for everyone who sees it. */
	public static function all( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'read a project\'s memories' );
		return array_map( array( self::class, 'shape' ), Db::rows(
			'SELECT m.*, p.pkey FROM {memories} m JOIN {projects} p ON p.id = m.project_id WHERE m.project_id = %d AND m.forgotten_at IS NULL ORDER BY m.updated_at DESC, m.id DESC',
			(int) Projects::row( $actor, $project_key )['id']
		) );
	}

	/**
	 * Saves one of $project_key's memories: a new one, or a change to the one with $id there, or to the current one
	 * with the same name there (an agent rewriting its memory file, whoever wrote it first). A save that changes
	 * nothing changes nothing.
	 */
	public static function save( Actor $actor, string $project_key, string $kind, string $name, string $description, string $body, ?int $id = null, string $file = '' ): array {
		$actor->must( Roles::WRITE, 'keep a project\'s memories' );
		if ( ! isset( self::KINDS[ $kind ] ) ) {
			throw new Error( 'invalid', 'A memory is a preference or a reference.', 400 );
		}
		$name        = mb_substr( trim( preg_replace( '/\s+/u', ' ', $name ) ?? '' ), 0, 100 );
		$description = trim( preg_replace( '/\s+/u', ' ', $description ) ?? '' );
		$body        = trim( $body );
		if ( '' === $description && '' !== $body ) {
			$description = trim( preg_replace( '/\s+/u', ' ', preg_split( '/\n\s*\n/u', $body, 2 )[0] ) ?? '' );
		}
		$description = mb_substr( $description, 0, 250 );
		if ( '' === $name || '' === $description ) {
			throw new Error( 'invalid', 'A memory needs a name and something to remember.', 400 );
		}
		$project    = Projects::row( $actor, $project_key );
		$project_id = (int) $project['id'];
		$key        = $project['pkey'];

		return Db::transaction( function () use ( $actor, $kind, $name, $description, $body, $id, $project_id, $key, $file ) {
			$row = $id
				? Db::row( 'SELECT * FROM {memories} WHERE id = %d AND project_id = %d AND forgotten_at IS NULL FOR UPDATE', $id, $project_id )
				: Db::row( 'SELECT * FROM {memories} WHERE name = %s AND project_id = %d AND forgotten_at IS NULL FOR UPDATE', $name, $project_id );
			if ( $id && ! $row ) {
				throw new Error( 'not_found', "$key has no memory m$id.", 404 );
			}
			if ( ! $row ) {
				self::refuse_struck( $name, $project_id, $key );
			}
			$now    = Db::now();
			$fields = array( 'kind' => $kind, 'name' => $name, 'description' => $description, 'body' => $body );
			if ( '' !== $file ) {
				$fields['file'] = mb_substr( basename( $file ), 0, 255 );
			}
			if ( ! $row ) {
				$new = Db::insert( 'memories', $fields + array( 'user_id' => $actor->user_id, 'project_id' => $project_id, 'created_by_agent' => $actor->agent, 'updated_by_agent' => $actor->agent, 'created_at' => $now, 'updated_at' => $now ) );
				History::record( $actor, $project_id, 'memory', $new, array( 'created' => array( null, $name ) ) );
				return self::one( $new );
			}
			$changes = array();
			foreach ( $fields as $f => $v ) {
				if ( (string) $row[ $f ] !== $v ) {
					$changes[ $f ] = array( $row[ $f ], $v );
				}
			}
			if ( $changes ) {
				// What it says changed, so the owner reviews it again (DSP-170); a new file name alone isn't a change to read.
				$reread = array_diff_key( $changes, array( 'file' => true ) ) ? array( 'reviewed_at' => null ) : array();
				Db::update( 'memories', array_map( fn( $c ) => $c[1], $changes ) + array( 'updated_by_agent' => $actor->agent, 'updated_at' => $now ) + $reread, array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $row['project_id'], 'memory', (int) $row['id'], $changes );
			}
			return self::one( (int) $row['id'] );
		} );
	}

	/**
	 * An agent asks for a memory to be removed (it deleted its line from MEMORY.md, DSP-175): the memory stays, in
	 * MEMORY.md for every agent, marked with who asked and when, and goes back to the top of the project's Memories
	 * page, where the owner (or lead) strikes it or keeps it. Returns false when a removal was already asked.
	 */
	public static function ask_remove( Actor $actor, int $id ): bool {
		$actor->must( Roles::WRITE, 'keep a project\'s memories' );
		$row = self::seen( $actor, $id );
		if ( null !== $row['removal_asked_at'] ) {
			return false;
		}
		Db::update( 'memories', array( 'removal_asked_at' => Db::now(), 'removal_asked_by' => $actor->agent, 'reviewed_at' => null ), array( 'id' => $id ) );
		History::record( $actor, (int) $row['project_id'], 'memory', $id, array( 'removal_asked' => array( null, $row['name'] ) ) );
		return true;
	}

	/**
	 * A memory struck on the review page (DSP-170) is never offered again in its project: an agent writing one with the
	 * same name there (its old file is still on disk, since the hook deletes none) is refused, saying so.
	 */
	private static function refuse_struck( string $name, int $project_id, string $key ): void {
		$struck = Db::row( 'SELECT id, struck_at FROM {memories} WHERE name = %s AND project_id = %d AND struck_at IS NOT NULL ORDER BY id DESC LIMIT 1', $name, $project_id );
		if ( $struck ) {
			throw new Error( 'struck', "m{$struck['id']} $name was struck from $key's memories on " . substr( $struck['struck_at'], 0, 10 ) . ', so it is not kept again. If this is something new, give it another name.', 409 );
		}
	}

	/** Keeps a memory on the review page (DSP-170): marked reviewed now, so it leaves the top of the page; a removal an agent asked for is turned down. */
	public static function keep( Actor $actor, int $id ): array {
		$actor->must( Roles::WRITE, 'review a project\'s memories' );
		$row = self::seen( $actor, $id );
		self::must_review( $actor, $row );
		$now = Db::now();
		Db::update( 'memories', array( 'reviewed_at' => $now, 'removal_asked_at' => null, 'removal_asked_by' => '' ), array( 'id' => $id ) );
		History::record( $actor, (int) $row['project_id'], 'memory', $id, array( 'reviewed' => array( $row['reviewed_at'], $now ) ) );
		return self::one( $id );
	}

	/**
	 * Strikes a memory on the review page (DSP-170): forgotten, so it leaves MEMORY.md on every machine at the next
	 * session start, and marked struck, so an agent's copy of it is never kept again (refuse_struck). Undo: unstrike.
	 */
	public static function strike( Actor $actor, int $id ): array {
		$actor->must( Roles::WRITE, 'review a project\'s memories' );
		$row = self::seen( $actor, $id );
		self::must_review( $actor, $row );
		$now = Db::now();
		Db::update( 'memories', array( 'forgotten_at' => $now, 'struck_at' => $now, 'updated_by_agent' => $actor->agent ), array( 'id' => $id ) );
		History::record( $actor, (int) $row['project_id'], 'memory', $id, array( 'struck' => array( null, $row['name'] ) ) );
		return array( 'struck' => $id );
	}

	/** Undoes a strike: the memory is back as it was, reviewed or not. */
	public static function unstrike( Actor $actor, int $id ): array {
		$actor->must( Roles::WRITE, 'review a project\'s memories' );
		$row = self::seen( $actor, $id, true );
		self::must_review( $actor, $row );
		$same = Db::value( 'SELECT id FROM {memories} WHERE name = %s AND project_id = %d AND forgotten_at IS NULL', $row['name'], $row['project_id'] );
		if ( $same ) {
			throw new Error( 'conflict', "m$same has the same name there now, so m$id can't come back beside it.", 409 );
		}
		Db::update( 'memories', array( 'forgotten_at' => null, 'struck_at' => null ), array( 'id' => $id ) );
		History::record( $actor, (int) $row['project_id'], 'memory', $id, array( 'struck' => array( $row['name'], null ) ) );
		return self::one( $id );
	}

	/**
	 * The review page for $project_key (DSP-170, DSP-173): its memories, those not yet reviewed first, newest first,
	 * then the reviewed ones, reviewed longest ago first; each struck in the last UNDO_MINUTES stays in its place, marked
	 * struck, for its Undo. count is how many wait; can_review says whether this person keeps and strikes them.
	 */
	public static function review( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'read a project\'s memories' );
		$project = Projects::row( $actor, $project_key );
		$since   = gmdate( 'Y-m-d H:i:s', time() - self::UNDO_MINUTES * 60 );
		$rows    = Db::rows( 'SELECT m.*, p.pkey FROM {memories} m JOIN {projects} p ON p.id = m.project_id WHERE m.project_id = %d AND (m.forgotten_at IS NULL OR m.struck_at >= %s)', (int) $project['id'], $since );
		$waiting  = array_values( array_filter( $rows, fn( $r ) => null === $r['reviewed_at'] ) );
		$reviewed = array_values( array_filter( $rows, fn( $r ) => null !== $r['reviewed_at'] ) );
		// Those an agent asked to remove first, the latest ask first (DSP-175); then the rest, newest first.
		usort( $waiting, fn( $a, $b ) => array( null !== $b['removal_asked_at'], (string) $b['removal_asked_at'], $b['updated_at'], (int) $b['id'] ) <=> array( null !== $a['removal_asked_at'], (string) $a['removal_asked_at'], $a['updated_at'], (int) $a['id'] ) );
		usort( $reviewed, fn( $a, $b ) => array( $a['reviewed_at'], (int) $a['id'] ) <=> array( $b['reviewed_at'], (int) $b['id'] ) );
		return array(
			'waiting'    => array_map( array( self::class, 'shape' ), $waiting ),
			'reviewed'   => array_map( array( self::class, 'shape' ), $reviewed ),
			'count'      => count( array_filter( $waiting, fn( $r ) => null === $r['forgotten_at'] ) ),
			'project'    => $project['pkey'],
			'name'       => $project['name'],
			'can_review' => self::can_review( $actor, $project ),
		);
	}

	/**
	 * The projects this person sees, each with how many memories it keeps and how many wait for review: the Memories
	 * page without a project picks one from these.
	 */
	public static function projects( Actor $actor ): array {
		$actor->must( Roles::READ, 'read a project\'s memories' );
		$counts = array();
		foreach ( Db::rows( 'SELECT project_id, COUNT(*) AS n, SUM(reviewed_at IS NULL) AS w FROM {memories} WHERE forgotten_at IS NULL GROUP BY project_id' ) as $c ) {
			$counts[ (int) $c['project_id'] ] = array( (int) $c['n'], (int) $c['w'] );
		}
		$out = array();
		foreach ( Projects::visible_rows( $actor ) as $p ) {
			[ $n, $w ] = $counts[ (int) $p['id'] ] ?? array( 0, 0 );
			$out[]     = array( 'project' => $p['pkey'], 'name' => $p['name'], 'count' => $n, 'waiting' => $w );
		}
		usort( $out, fn( $a, $b ) => $a['project'] <=> $b['project'] );
		return $out;
	}

	/** How many of $project_key's memories wait for review: for its board's header. */
	public static function waiting( Actor $actor, string $project_key ): int {
		$actor->must( Roles::READ, 'read a project\'s memories' );
		return (int) Db::value(
			'SELECT COUNT(*) FROM {memories} WHERE project_id = %d AND forgotten_at IS NULL AND reviewed_at IS NULL',
			(int) Projects::row( $actor, $project_key )['id']
		);
	}

	/** Version 45 (DSP-170): who wrote each memory already there, from its history, else whoever changed it last. */
	public static function fill_writers(): void {
		$rows = Db::rows( "SELECT m.id, m.updated_by_agent, (SELECT h.agent FROM {history} h WHERE h.object_type = 'memory' AND h.object_id = m.id AND h.field = 'created' ORDER BY h.id LIMIT 1) AS wrote FROM {memories} m WHERE m.created_by_agent = ''" );
		foreach ( $rows as $r ) {
			Db::update( 'memories', array( 'created_by_agent' => '' !== (string) $r['wrote'] ? $r['wrote'] : $r['updated_by_agent'] ), array( 'id' => (int) $r['id'] ) );
		}
	}

	/**
	 * The MEMORY.md the hook writes in $project_key's repo: the marker, where the project's knowledge is, then one line
	 * per memory by kind, newest first, "- m<id> · <name> — <description>" (a link to its file when it has one), and
	 * how many were left out to stay under INDEX_BYTES. Every agent on the project, on every machine, gets the same file.
	 */
	public static function file_text( Actor $actor, string $project_key ): string {
		return self::index( $actor, $project_key )[0];
	}

	/** file_text's text, and the ids of the memories it lists. */
	private static function index( Actor $actor, string $project_key ): array {
		$key  = Projects::row( $actor, $project_key )['pkey'];
		$head = array(
			self::MARKER . " written by Dispatch from $key's memories, the same for every agent on $key. Change a line to change it, delete one to ask the owner to remove it; a new line (- name: what to remember) is kept for $key. -->",
			'# Memory',
			'',
			"Everything about this project (its work, decisions and notes) is in Dispatch, project $key: get_briefing and search there. Every memory in full: its Memories page. Something about you or your machines rather than $key belongs in your own ~/.claude/CLAUDE.md.",
		);
		$used  = strlen( implode( "\n", $head ) ) + 200; // room for the headings and the left-out line
		$all   = self::all( $actor, $project_key );
		$names = self::file_names( $all );
		$shown = array();
		$files = array();
		$left  = 0;
		foreach ( $all as $m ) {
			$m['file'] = $names[ $m['id'] ];
			$line      = self::line( $m );
			if ( $used + strlen( $line ) + 1 > self::INDEX_BYTES ) {
				++$left;
				continue;
			}
			$used                          += strlen( $line ) + 1;
			$shown[ $m['kind'] ][ $m['id'] ] = $line;
			if ( '' !== $m['file'] ) {
				$files[ $m['file'] ] = $m;
			}
		}
		$out = $head;
		$ids = array();
		foreach ( self::KINDS as $kind => $heading ) {
			$out[] = '';
			$out[] = '## ' . sprintf( $heading, $key );
			foreach ( $shown[ $kind ] ?? array() as $id => $line ) {
				$out[] = $line;
				$ids[] = $id;
			}
		}
		if ( $left ) {
			$out[] = '';
			$out[] = "$left older " . ( 1 === $left ? 'memory is' : 'memories are' ) . ' left out to keep this short: they are on the Memories page.';
		}
		return array( implode( "\n", $out ) . "\n", $ids, $files );
	}

	/**
	 * The memory files the hook writes beside MEMORY.md (DSP-110), so every machine has each listed memory in full,
	 * not only the one it was written on: [file, text, description, body, updated_at] each. The hook writes one when
	 * it is missing, or older than this and saying something else; it never deletes one.
	 */
	public static function files( Actor $actor, string $project_key ): array {
		$out = array();
		foreach ( self::index( $actor, $project_key )[2] as $file => $m ) {
			$out[] = array( 'file' => $file, 'text' => self::topic_text( $m ), 'description' => $m['description'], 'body' => '' !== $m['body'] ? $m['body'] : $m['description'], 'updated_at' => $m['updated_at'] );
		}
		return $out;
	}

	/** A memory as a memory file: filed back as the same memory when an agent edits it. */
	private static function topic_text( array $m ): string {
		$head = array( '---', 'name: ' . $m['name'], 'description: ' . $m['description'], 'type: ' . ( 'reference' === $m['kind'] ? 'reference' : 'feedback' ), '---' );
		return implode( "\n", $head ) . "\n\n" . ( '' !== $m['body'] ? $m['body'] : $m['description'] ) . "\n";
	}

	/**
	 * id => the file each memory is in: the one it was written in, else m<id>.md when it has more than its line says;
	 * none when its line is all of it. When two have one file name (two names written in one file), the older keeps it
	 * and the newer gets m<id>- before it, so a memory's file never changes name.
	 */
	private static function file_names( array $all ): array {
		usort( $all, fn( $a, $b ) => $a['id'] <=> $b['id'] );
		$names = array();
		foreach ( $all as $m ) {
			$file = '' !== $m['file'] ? $m['file'] : ( '' !== $m['body'] && $m['body'] !== $m['description'] ? "m{$m['id']}.md" : '' );
			$names[ $m['id'] ] = '' !== $file && in_array( $file, $names, true ) ? "m{$m['id']}-$file" : $file;
		}
		return $names;
	}

	private static function line( array $m ): string {
		$label = "m{$m['id']} · {$m['name']}";
		return '- ' . ( '' !== $m['file'] ? "[$label]({$m['file']})" : $label ) . ': ' . $m['description'];
	}

	/**
	 * Files what an agent wrote in a memory folder of $project_key's repo (the hook sends it). MEMORY.md written by
	 * Dispatch is read back line by line: a changed line changes its memory, a deleted one is forgotten, and a new
	 * line without an id is a new memory for this project. One written the old way loses nothing (from_loose). Any
	 * other file is one memory, sorted by its type (TYPES); a project one becomes a note, tagged memory. A decision or
	 * story is never filed on its own: the answer says to file it as one. Returns what was done, a line each, and
	 * the new MEMORY.md.
	 */
	public static function filed( Actor $actor, string $project_key, string $file, string $content, array $files = array() ): array {
		if ( 'MEMORY.md' === basename( $file ) ) {
			// One not written by Dispatch is never read as an edit: it would forget every memory it doesn't list.
			$done = str_starts_with( ltrim( $content ), self::MARKER ) ? self::from_index( $actor, $project_key, $content ) : self::from_loose( $actor, $project_key, $content, $files );
		} else {
			$done = self::from_topic( $actor, $project_key, basename( $file ), $content );
		}
		return array( 'done' => $done, 'text' => self::file_text( $actor, $project_key ) );
	}

	private static function from_topic( Actor $actor, string $project_key, string $file, string $content ): array {
		[ $meta, $body ] = self::frontmatter( $content );
		$name  = $meta['name'] ?? preg_replace( '/\.md$/', '', $file );
		$where = self::TYPES[ $meta['type'] ?? '' ] ?? 'preference';
		if ( 'note' === $where ) {
			$title = '' !== ( $meta['description'] ?? '' ) ? $meta['description'] : $name;
			$note  = Notes::add( $actor, $project_key, mb_substr( $title, 0, 250 ), '' !== $body ? $body : $title, array( 'memory' ) );
			return array( "$file is about the project: filed as note #{$note['id']} in $project_key. If it is a decision or a piece of work, file it as one (record_decision with replaces: {$note['id']}, or add_story)." );
		}
		try {
			$m = self::save( $actor, $project_key, $where, $name, $meta['description'] ?? '', $body, null, $file );
		} catch ( Error $e ) {
			if ( 'struck' !== $e->slug ) {
				throw $e;
			}
			return array( "$file: " . $e->getMessage() );
		}
		return array( "$file: kept as m{$m['id']} ({$where}) in {$m['project']}'s Dispatch memories, the same for every agent on it." );
	}

	/**
	 * A MEMORY.md an agent wrote the old way, over Dispatch's: its pointer lines to files in the folder ($files, each
	 * filed on its own) are dropped, and whatever else it says is kept as one memory for the project, so nothing is
	 * lost when the hook writes Dispatch's MEMORY.md back.
	 */
	private static function from_loose( Actor $actor, string $project_key, string $content, array $files ): array {
		$names = array_map( 'basename', $files );
		$rest  = array();
		foreach ( preg_split( '/\R/u', $content ) as $line ) {
			if ( preg_match( '/^\s*-\s*\[[^\]]*\]\(([^)]+\.md)\)/u', $line, $m ) && in_array( basename( $m[1] ), $names, true ) ) {
				continue;
			}
			if ( '' !== trim( $line ) && ! preg_match( '/^#\s/u', $line ) ) {
				$rest[] = rtrim( $line );
			}
		}
		if ( ! $rest ) {
			return array( 'MEMORY.md only pointed to memory files, each kept on its own: written back by Dispatch.' );
		}
		$m = self::save( $actor, $project_key, 'preference', 'Written in MEMORY.md, ' . substr( Db::now(), 0, 10 ), '', implode( "\n", $rest ) );
		return array( "MEMORY.md is written by Dispatch: what it said beyond pointers to memory files is kept as m{$m['id']}. Next time, write each memory in its own file." );
	}

	private static function from_index( Actor $actor, string $project_key, string $content ): array {
		$listed = self::index( $actor, $project_key )[1];
		$have   = array();
		foreach ( self::all( $actor, $project_key ) as $m ) {
			$have[ $m['id'] ] = $m;
		}
		$done = array();
		$seen = array();
		foreach ( self::lines( $content ) as $l ) {
			$old = null !== $l['id'] ? ( $have[ $l['id'] ] ?? null ) : null;
			if ( null !== $l['id'] && ! $old ) {
				continue; // an id that is not (or no longer) one of this project's: left alone
			}
			if ( $old ) {
				$seen[ $old['id'] ] = true;
				if ( $old['kind'] === $l['kind'] && $old['name'] === $l['name'] && $old['description'] === $l['description'] ) {
					continue;
				}
			}
			try {
				$m = self::save( $actor, $project_key, $l['kind'], $l['name'], $l['description'], $old['body'] ?? '', $old ? (int) $old['id'] : null );
			} catch ( Error $e ) {
				if ( 'struck' !== $e->slug ) {
					throw $e;
				}
				$done[] = $e->getMessage();
				continue;
			}
			$done[] = $old ? "m{$m['id']} {$m['name']}: changed." : "m{$m['id']} {$m['name']}: kept as a new {$m['kind']} for $project_key.";
		}
		// Only a line the file listed can be deleted from it: those left out for length are never asked about. A deleted
		// line forgets nothing: the owner decides, and the line is written back meanwhile (DSP-175).
		foreach ( array_diff( $listed, array_keys( $seen ) ) as $id ) {
			$asked  = self::ask_remove( $actor, $id );
			$done[] = "m$id {$have[ $id ]['name']}: " . ( $asked ? 'the owner is asked to remove it' : 'its removal is already asked' ) . "; it stays in MEMORY.md until they strike it on $project_key's Memories page.";
		}
		return $done;
	}

	/** MEMORY.md's lines: each "- [m<id> · ]name: description" with its kind, from the "## " heading above it. */
	public static function lines( string $content ): array {
		$out  = array();
		$kind = 'preference';
		foreach ( preg_split( '/\R/u', $content ) as $line ) {
			if ( preg_match( '/^##\s+(.*)$/u', $line, $h ) ) {
				$kind = preg_match( '/machine|place|reference/i', $h[1] ) ? 'reference' : 'preference';
			} elseif ( preg_match( '/^\s*-\s+(.*)$/u', $line, $l ) ) {
				$text  = preg_replace( '/^\[(.*?)\]\([^)]*\)/u', '$1', $l[1] ); // a link to the memory's file
				$id    = preg_match( '/^m(\d+)\s*·\s*/u', $text, $i ) ? (int) $i[1] : null;
				$text  = null !== $id ? substr( $text, strlen( $i[0] ) ) : $text;
				$two   = preg_split( '/:\s+/u', $text, 2 );
				$name  = trim( $two[0] );
				$out[] = array( 'id' => $id, 'name' => mb_substr( $name, 0, 100 ), 'description' => trim( preg_replace( '/\s+/u', ' ', $two[1] ?? $name ) ?? '' ), 'kind' => $kind );
			}
		}
		return $out;
	}

	/** A memory file's frontmatter (name, description and type, also under metadata:) and the text after it. */
	public static function frontmatter( string $content ): array {
		$meta = array();
		if ( ! preg_match( '/^---\R(.*?)\R---\R?(.*)$/su', $content, $m ) ) {
			return array( $meta, trim( $content ) );
		}
		foreach ( preg_split( '/\R/u', $m[1] ) as $line ) {
			if ( preg_match( '/^\s*(name|description|type):\s*(.*?)\s*$/u', $line, $kv ) ) {
				$meta[ $kv[1] ] ??= trim( $kv[2], " \"'" );
			}
		}
		return array( $meta, trim( $m[2] ) );
	}

	/**
	 * Memory m$id, kept (or, with $struck, struck), in a project this person sees, with its project's row as project;
	 * not found otherwise, without naming a project they can't see.
	 */
	private static function seen( Actor $actor, int $id, bool $struck = false ): array {
		$row = Db::row( 'SELECT m.*, p.pkey FROM {memories} m JOIN {projects} p ON p.id = m.project_id WHERE m.id = %d AND ' . ( $struck ? 'm.struck_at IS NOT NULL' : 'm.forgotten_at IS NULL' ), $id );
		try {
			$row = $row ? array( 'project' => Projects::row( $actor, $row['pkey'] ) ) + $row : null;
		} catch ( Error $e ) {
			$row = null;
		}
		if ( ! $row ) {
			throw new Error( 'not_found', 'There is no ' . ( $struck ? 'struck ' : '' ) . "memory m$id in a project you see.", 404 );
		}
		return $row;
	}

	/**
	 * Who keeps and strikes a project's memories (DSP-173): its owner (or the site's) on the page, or its lead, at the
	 * owner's word; never a helper.
	 */
	private static function can_review( Actor $actor, array $project ): bool {
		if ( ! Projects::owns( $actor, (int) $project['id'] ) ) {
			return false;
		}
		if ( Actor::FROM_BROWSER === $actor->name_from ) {
			return true;
		}
		$lead = (string) ( $project['lead'] ?? '' );
		return ! str_contains( $actor->agent, ' / ' ) && ( '' === $lead || 0 === strcasecmp( $lead, $actor->agent ) );
	}

	private static function must_review( Actor $actor, array $row ): void {
		if ( ! self::can_review( $actor, $row['project'] ) ) {
			$key = $row['project']['pkey'];
			throw new Error( 'forbidden', "Only $key's owner, or its lead at the owner's word, reviews its memories.", 403 );
		}
	}

	private static function one( int $id ): array {
		return self::shape( Db::row( 'SELECT m.*, p.pkey FROM {memories} m JOIN {projects} p ON p.id = m.project_id WHERE m.id = %d', $id ) );
	}

	private static function shape( array $r ): array {
		return array(
			'id'          => (int) $r['id'],
			'kind'        => $r['kind'],
			'project'     => $r['pkey'],
			'name'        => $r['name'],
			'description' => $r['description'],
			'body'        => $r['body'],
			'file'        => $r['file'],
			'agent'       => $r['updated_by_agent'],
			'by'          => '' !== (string) ( $r['created_by_agent'] ?? '' ) ? $r['created_by_agent'] : $r['updated_by_agent'], // who wrote it
			'created_at'  => Projects::iso( $r['created_at'] ),
			'updated_at'  => Projects::iso( $r['updated_at'] ),
			'reviewed_at' => null === ( $r['reviewed_at'] ?? null ) ? null : Projects::iso( $r['reviewed_at'] ),
			'struck_at'   => null === ( $r['struck_at'] ?? null ) ? null : Projects::iso( $r['struck_at'] ),
			'removal'     => null === ( $r['removal_asked_at'] ?? null ) ? null : array( 'by' => $r['removal_asked_by'], 'at' => Projects::iso( $r['removal_asked_at'] ) ), // an agent asked to remove it
		);
	}
}
