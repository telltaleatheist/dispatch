<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\History;
use Dispatch\Roles;
use Dispatch\Workflow;

/**
 * Stories: adding them (one line is enough, they land in Inbox), reading one with everything needed to pick it up,
 * and listing a project's.
 */
final class Stories {

	const TYPES = array( 'story', 'bug', 'task', 'epic', 'chore', 'overhead' );
	/** How many levels of epics may sit inside one another (a game's hunt, its areas, ...), to keep the board readable. */
	const EPIC_LEVELS = 3;

	/** The most stories one call to list_stories gives; offset reaches the rest. */
	const LIST_CAP = 1000;

	/**
	 * Adds a story to a project's Inbox and returns it. The key (APP-142) comes from the project's counter. With
	 * $parent (an epic's key), the story is one of that epic's pieces.
	 */
	public static function add( Actor $actor, string $project_key, string $title, string $body = '', string $type = 'story', ?string $parent = null ): array {
		$actor->must( Roles::WRITE, 'add stories' );
		$title = self::clean_title( $title );
		$type  = self::clean_type( $type );

		return Db::transaction( function () use ( $actor, $project_key, $title, $body, $type, $parent ) {
			// The lock holds until the transaction ends, so two agents adding at once take turns for the number.
			$project   = Projects::row( $actor, $project_key, true );
			$parent_id = null;
			if ( null !== $parent && '' !== trim( $parent ) ) {
				$parent_id = self::epic_for( $actor, $parent, (int) $project['id'], $type );
			}
			$number  = max(
				(int) $project['next_number'],
				1 + (int) Db::value( 'SELECT MAX(number) FROM {stories} WHERE project_id = %d', $project['id'] )
			);
			$now = Db::now();
			$id  = Db::insert( 'stories', array(
				'project_id'       => $project['id'],
				'number'           => $number,
				'type'             => $type,
				'title'            => $title,
				'body'             => $body,
				'parent_id'        => $parent_id,
				'status'           => 'inbox',
				'sort_order'       => Queue::end_of( (int) $project['id'] ),
				'created_by_user'  => $actor->user_id,
				'created_by_agent' => $actor->agent,
				'created_at'       => $now,
				'updated_at'       => $now,
			) );
			Db::update( 'projects', array( 'next_number' => $number + 1 ), array( 'id' => $project['id'] ) );
			History::record( $actor, (int) $project['id'], 'story', $id, array(
				'created' => array( null, $project['pkey'] . '-' . $number ),
				'title'   => array( null, $title ),
				'type'    => array( null, $type ),
				'parent'  => array( null, $parent_id ? strtoupper( trim( $parent ) ) : null ),
			) );
			Epics::settle( $actor, $parent_id, $project['pkey'] . "-$number was added to it" ); // DSP-141: a finished epic opens again
			return self::shape( self::row_by_id( $id ) );
		} );
	}

	/** How many of the latest timeline entries the tools that start work show (DSP-99, DSP-179). */
	const RECENT = 5;

	/**
	 * One story with everything needed to pick it up cold: the story itself, what we know about it (DSP-25), and its
	 * timeline (work logs, comments, reviews, moves), oldest first. An epic also lists its pieces and their total
	 * points. With $full false, the timeline is cut (see cut_timeline); the tools that change a story return it whole.
	 */
	public static function get( Actor $actor, string $key, bool $full = true ): array {
		$actor->must( Roles::READ, 'see stories' );
		$row   = self::row( $actor, $key );
		$story = self::shape( $row );
		if ( 'epic' === $row['type'] ) {
			$story += self::pieces( $row );
		}
		$story['links']    = Links::of( (int) $row['id'] ); // its commits, PRs and test results (DSP-38)
		$story['blocked_by'] = Links::blockers( (int) $row['id'] ); // what it waits on, and what waits on it (DSP-27)
		$files = Attachments::of( (int) $row['id'], $story['key'] ); // its screenshots and logs (DSP-43), only when it has some
		if ( $files ) {
			$story['attachments'] = $files;
		}
		$story['blocks']     = Links::waiting( (int) $row['id'] );
		$downloads = Questions::for_story( $actor, (int) $row['id'] ); // the files it asked the owner for (DSP-159), when it has some
		if ( $downloads ) {
			$story['downloads'] = $downloads;
		}
		// A finished story's wall clock, split into the work and the waits (DSP-128); null until it is closed.
		$story['wall_clock'] = WallClock::of( array( (int) $row['id'] ) )[ (int) $row['id'] ] ?? null;
		$story['timeline'] = Entries::timeline( (int) $row['id'] );
		return $full ? $story + array( 'timeline_count' => count( $story['timeline'] ) ) : self::latest( $story, self::READ_ENTRIES, self::READ_BYTES );
	}

	/**
	 * What a brief answer keeps of a story (DSP-102): what the caller goes on with. The project is in the key, and the
	 * caller knows the type; needs_owner and time_uncertain come only when true (DSP-178).
	 */
	const BRIEF = array( 'key', 'title', 'status', 'points', 'parent', 'claim', 'assigned_to', 'working_minutes', 'needs_owner', 'time_uncertain' );

	/**
	 * The short answer of a tool that changed a story (DSP-102): where the story stands and what just happened, not its
	 * body and timeline, which the agent already has or can get with get_story. Anything else passes through unchanged.
	 */
	public static function brief( array $story ): array {
		if ( ! isset( $story['key'], $story['status'] ) || ! array_key_exists( 'estimate_reason', $story ) ) {
			return $story; // not a story
		}
		$out = array_intersect_key( $story, array_flip( self::BRIEF ) );
		// What the hook reads to measure reviews (DSP-119): kept whole, never trimmed.
		$out += array_intersect_key( $story, array_flip( array( 'reviewing', 'reviews_closed' ) ) );
		if ( $out['claim'] ) {
			$out['claim'] = array( 'agent' => $out['claim']['agent'], 'since' => $out['claim']['since'] );
		}
		foreach ( array( 'needs_owner', 'time_uncertain' ) as $quiet ) {
			if ( empty( $out[ $quiet ] ) ) {
				unset( $out[ $quiet ] );
			}
		}
		if ( ! empty( $story['self_reviewed'] ) ) {
			$out['self_reviewed'] = true;
		}
		$last = empty( $story['timeline'] ) ? null : end( $story['timeline'] );
		if ( $last ) {
			// A move, a review or an estimate says what happened in a line; a log or comment is the caller's own words.
			$out['happened'] = in_array( $last['kind'], array( 'status', 'estimate', 'review', 'known' ), true )
				? Search::snippet( $last['body'], '', 200 )
				: ( array( 'work' => 'Work logged.', 'comment' => 'Comment added.', 'edit' => 'Story rewritten.' )[ $last['kind'] ] ?? 'Added to the timeline.' );
		}
		return $out;
	}

	/** How many timeline entries get_story shows by default, and about how many bytes they take at most (DSP-180). */
	const READ_ENTRIES = 10;
	const READ_BYTES   = 3000;

	/** How much of a timeline entry a trimmed timeline shows (DSP-179), and of the latest note, where things stand (DSP-216). */
	const START_ENTRY = 500;
	const NOTE_CHARS  = 4000;

	/**
	 * A story with only the timeline entries worth reading, as get_story gives it (DSP-99, DSP-180) and the tools that
	 * start work (DSP-179). The last $most entries, and when what we know was written (DSP-25), only those since its
	 * latest version, which sums up the rest. The latest note (the newest entry that isn't a status line: where things
	 * stand) is always among them, even when status lines came after it, cut to NOTE_CHARS characters; every other
	 * entry is cut to START_ENTRY characters, and the person's name beside the agent's is left out. With $bytes, the oldest are left out
	 * too until the entries besides the latest note fit in about that many bytes, always keeping the newest.
	 * timeline_count and timeline_cut say what was left out.
	 */
	public static function latest( array $story, int $most, int $bytes = 0 ): array {
		$timeline = $story['timeline'] ?? null;
		if ( ! is_array( $timeline ) ) {
			return $story;
		}
		$count = count( $timeline );
		$since = null; // the latest "what we know" entry: what came before it is summed up there
		$note  = null;
		foreach ( $timeline as $i => $e ) {
			$since = 'known' === $e['kind'] ? $i : $since;
			$note  = 'status' === $e['kind'] ? $note : $i;
		}
		$from  = max( (int) $since, $count - $most );
		$shown = array();
		if ( null !== $note && $note < $from && $note >= (int) $since ) {
			$shown[ $note ] = $timeline[ $note ];
		}
		$shown += array_slice( $timeline, $from, null, true );
		foreach ( $shown as $i => $e ) {
			unset( $e['user'] );
			$most_chars = $i === $note ? self::NOTE_CHARS : self::START_ENTRY;
			if ( mb_strlen( $e['body'] ) > $most_chars ) {
				$e['body'] = mb_substr( $e['body'], 0, $most_chars ) . '… (get_story(key, full: true) has the rest)';
			}
			$shown[ $i ] = $e;
		}
		while ( $bytes && count( $shown ) > 1 && strlen( wp_json_encode( array_values( array_diff_key( $shown, array( $note => 1 ) ) ) ) ) > $bytes ) {
			$drop = array_key_first( $shown ) === $note ? array_keys( $shown )[1] : array_key_first( $shown );
			if ( $drop === array_key_last( $shown ) ) {
				break; // the latest note and the newest entry stay
			}
			unset( $shown[ $drop ] );
		}
		$out = array_merge( $story, array( 'timeline' => array_values( $shown ), 'timeline_count' => $count ) );
		unset( $out['timeline_cut'] );
		if ( count( $shown ) < $count ) {
			$out['timeline_cut'] = null !== $since && array_key_first( $shown ) >= $since && count( $shown ) === $count - $since
				? sprintf( '%d of %d timeline entries, since what we know was last saved (version %d), which sums up the rest. get_story(key, full: true) gives them all.', count( $shown ), $count, $story['known_version'] )
				: sprintf( 'The latest %d of %d timeline entries. get_story(key, full: true) gives them all.', count( $shown ), $count );
		}
		return $out;
	}

	/** What a start answer leaves out of a story: its time, tokens and bookkeeping, which nobody starts work from. */
	const START_DROP = array( 'project', 'busy_minutes', 'elapsed_minutes', 'order', 'tokens', 'review', 'tests', 'total', 'wall_clock', 'measured_size', 'hindsight', 'untimed', 'low_bound', 'sized_after', 'self_reviewed', 'created_by', 'created_at', 'updated_at', 'closed_at', 'known_at' );

	/**
	 * A story as an agent starts work on it (DSP-179): what it is (known, body, estimate), who holds it, what it links
	 * to and waits on, and its last RECENT timeline entries (latest). Empty lists and false flags are left out. Whatever
	 * else the answer carries (the core memory, reviews_closed) stays. Enough to begin without calling get_story.
	 */
	public static function start( array $story ): array {
		if ( ! isset( $story['key'], $story['status'] ) || ! array_key_exists( 'estimate_reason', $story ) ) {
			return $story; // not a story
		}
		$out = array_diff_key( self::latest( $story, self::RECENT ), array_flip( self::START_DROP ) );
		foreach ( $out as $k => $v ) {
			if ( in_array( $k, array( 'known', 'helper', 'rescoped', 'parent_title', 'assigned_to', 'claim' ), true ) ? null === $v : ( false === $v || array() === $v ) ) {
				unset( $out[ $k ] );
			}
		}
		if ( null === ( $out['known'] ?? null ) ) {
			unset( $out['known_version'] );
		}
		if ( isset( $out['claim'] ) ) {
			$out['claim'] = array( 'agent' => $out['claim']['agent'], 'since' => $out['claim']['since'] );
		}
		return $out;
	}

	/**
	 * Changes a story's type, with a note (owner and lead). Into an epic: its points, confidence and reason are cleared,
	 * since an epic's size is its pieces' total, and it keeps its place in the queue to be broken down later. Out of an
	 * epic: only when nothing is under it, and a Ready one goes back to Inbox to be sized. Refused once work has
	 * started, since that time belongs to what the story was.
	 */
	/** At most this many pieces in one split (DSP-30). */
	const MAX_PIECES = 20;

	/**
	 * Breaks a story that turned out too big into pieces in one step (DSP-30): it becomes an epic (edit_story's type, with its
	 * refusals: work started, a closed story, not the owner or lead) and each piece is added under it and triaged into
	 * Ready with its points, confidence and reason. All of it or nothing: a bad piece leaves the story as it was.
	 * $pieces is a list, or a JSON string of one, of {title, points, confidence, reason, body?, areas?}.
	 */
	public static function split( Actor $actor, string $key, $pieces, string $note ): array {
		if ( is_string( $pieces ) ) {
			$pieces = json_decode( $pieces, true );
			if ( ! is_array( $pieces ) ) {
				throw new Error( 'invalid', 'pieces is a JSON list, like [{"title":"...","points":3,"confidence":"medium","reason":"...","body":"..."}]: ' . json_last_error_msg() . '.', 400 );
			}
		}
		$pieces = array_values( (array) $pieces );
		if ( ! $pieces || count( $pieces ) > self::MAX_PIECES ) {
			throw new Error( 'invalid', 'Split a story into 1 to ' . self::MAX_PIECES . ' pieces.', 400 );
		}
		return Db::transaction( function () use ( $actor, $key, $pieces, $note ) {
			$epic = self::retype( $actor, $key, 'epic', $note );
			if ( 'epic' !== $epic['type'] ) {
				throw new Error( 'invalid', "{$epic['key']} couldn't become an epic.", 409 );
			}
			$added = array();
			foreach ( $pieces as $n => $p ) {
				$which = 'Piece ' . ( $n + 1 );
				if ( ! is_array( $p ) || '' === trim( (string) ( $p['title'] ?? '' ) ) ) {
					throw new Error( 'invalid', "$which needs a title. Nothing was changed.", 400 );
				}
				foreach ( array( 'points', 'confidence', 'reason' ) as $f ) {
					if ( '' === trim( (string) ( $p[ $f ] ?? '' ) ) ) {
						throw new Error( 'invalid', "$which ({$p['title']}) needs $f: each piece is sized. Nothing was changed.", 400 );
					}
				}
				try {
					$body  = trim( (string) ( $p['body'] ?? '' ) );
					$story = self::add( $actor, $epic['project'], (string) $p['title'], $body, 'story', $epic['key'] );
					if ( isset( $p['areas'] ) ) {
						self::set_areas( $actor, $story['key'], $p['areas'] );
					}
					Estimates::triage( $actor, $story['key'], 'story', '' !== $body ? $body : "A piece of {$epic['key']} ({$epic['title']}): {$p['title']}. Done means what {$epic['key']} says for this part.", (string) $p['points'], (string) $p['confidence'], (string) $p['reason'], $epic['key'] );
				} catch ( Error $e ) {
					throw new Error( $e->slug, "$which ({$p['title']}): " . $e->getMessage() . ' Nothing was changed.', $e->status );
				}
				$added[] = $story['key'];
			}
			Entries::write( $actor, (int) self::row( $actor, $epic['key'] )['id'], 'estimate', 'Split into ' . count( $added ) . ' pieces: ' . implode( ', ', $added ) . '.' );
			return self::get( $actor, $epic['key'] );
		} );
	}

	public static function retype( Actor $actor, string $key, string $type, string $note ): array {
		$actor->must( Roles::WRITE, 'retype stories' );
		if ( ! Projects::owns( $actor, (int) self::row( $actor, $key )['project_id'] ) ) {
			throw new Error( 'forbidden', 'Only the project\'s owner (or its lead, with the owner\'s key) changes a story\'s type.', 403 );
		}
		$type = self::clean_type( $type );
		$note = trim( $note );
		if ( '' === $note ) {
			throw new Error( 'note_required', 'Say why the type changes.', 400 );
		}
		return Db::transaction( function () use ( $actor, $key, $type, $note ) {
			$row  = self::row( $actor, $key, true );
			$name = $row['pkey'] . '-' . $row['number'];
			if ( $type === $row['type'] ) {
				return self::get( $actor, $key );
			}
			// To or from overhead (DSP-184) only says whose figures its time is in: the lead marks a coordinating card that
			// has been worked on, or closed, as overhead, or takes the mark back.
			$overhead = in_array( 'overhead', array( $type, $row['type'] ), true ) && ! in_array( 'epic', array( $type, $row['type'] ), true );
			if ( $row['first_claimed_at'] && ! $overhead ) {
				throw new Error( 'started', "Work on $name has started, so its type stays: that time belongs to the $row[type] it was. Close it and add a new one instead.", 409 );
			}
			if ( in_array( $row['status'], array( 'done', 'wontdo' ), true ) && ! $overhead ) {
				throw new Error( 'wrong_status', "$name is closed.", 409 );
			}
			$set = array( 'type' => $type );
			$why = '';
			if ( 'epic' === $type ) {
				if ( $row['parent_id'] ) {
					self::check_nesting( (int) $row['parent_id'], 'epic', (int) $row['id'] );
				}
				$set += array( 'points' => null, 'confidence' => null, 'estimate_reason' => null );
				$why  = null === $row['points'] ? '' : " Its points ({$row['points']}) are cleared: an epic's size is its pieces' total.";
			} elseif ( 'epic' === $row['type'] ) {
				if ( (int) Db::value( 'SELECT COUNT(*) FROM {stories} WHERE parent_id = %d', $row['id'] ) ) {
					throw new Error( 'invalid', "$name has stories under it, so it stays an epic. Move them out first.", 400 );
				}
				if ( 'ready' === $row['status'] ) {
					$set['status'] = 'inbox';
					$why           = ' Back to Inbox, to be sized at triage.';
				}
			}
			$changes = array();
			foreach ( $set as $f => $v ) {
				$changes[ $f ] = array( $row[ $f ], $v );
			}
			Db::update( 'stories', $set + array( 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
			History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], $changes, false, $note );
			Entries::write( $actor, (int) $row['id'], 'estimate', "Retyped: $row[type] to $type.$why $note" );
			return self::get( $actor, $key );
		} );
	}

	/**
	 * Rewrites a story's title, body or both (DSP-48), so a story written in shorthand can be made readable by a
	 * person. Anyone who can write may do it, at any status; the old text stays in the history with who changed it
	 * and why, and a line on the timeline says what changed. Null leaves that part as it is; an empty one is refused.
	 */
	public static function edit( Actor $actor, string $key, ?string $title, ?string $body, string $note ): array {
		$actor->must( Roles::WRITE, 'edit stories' );
		if ( null === $title && null === $body ) {
			throw new Error( 'invalid', 'Give a new title, a new body or both; nothing was given to change.', 400 );
		}
		if ( null !== $title ) {
			$title = self::clean_title( $title );
		}
		if ( null !== $body ) {
			$body = trim( $body );
			if ( '' === $body ) {
				throw new Error( 'invalid', 'A story\'s body can\'t be empty: say what it is, what done means and what it is for.', 400 );
			}
		}
		$note = trim( $note );
		if ( '' === $note ) {
			throw new Error( 'note_required', 'Say why it is being rewritten, in a sentence.', 400 );
		}
		return Db::transaction( function () use ( $actor, $key, $title, $body, $note ) {
			$row     = self::row( $actor, $key, true );
			$changes = array();
			if ( null !== $title && $title !== $row['title'] ) {
				$changes['title'] = array( $row['title'], $title );
			}
			if ( null !== $body && $body !== (string) $row['body'] ) {
				$changes['body'] = array( $row['body'], $body );
			}
			if ( ! $changes ) {
				return self::get( $actor, $key );
			}
			Db::update( 'stories', array_map( fn( $c ) => $c[1], $changes ) + array( 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
			History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], $changes, false, $note );
			$what = isset( $changes['title'] ) ? 'the title (it was "' . $row['title'] . '")' : '';
			$what .= isset( $changes['body'] ) ? ( $what ? ' and the body' : 'the body' ) : '';
			Entries::write( $actor, (int) $row['id'], 'edit', "Rewrote $what. The old text is kept in the history. $note" );
			return self::get( $actor, $key );
		} );
	}

	/**
	 * Puts a story under an epic, or takes it out with $parent null or "". Returns the story.
	 */
	public static function set_parent( Actor $actor, string $key, ?string $parent ): array {
		$actor->must( Roles::WRITE, 'organize stories' );

		return Db::transaction( function () use ( $actor, $key, $parent ) {
			$row       = self::row( $actor, $key, true );
			$parent_id = ( null === $parent || '' === trim( $parent ) ) ? null : self::epic_for( $actor, $parent, (int) $row['project_id'], $row['type'], (int) $row['id'] );
			if ( (int) $row['parent_id'] !== (int) $parent_id ) {
				$old = $row['parent_id'] ? $row['pkey'] . '-' . Db::value( 'SELECT number FROM {stories} WHERE id = %d', $row['parent_id'] ) : null;
				Db::update( 'stories', array( 'parent_id' => $parent_id, 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], array( 'parent' => array( $old, $parent_id ? strtoupper( trim( $parent ) ) : null ) ) );
				// DSP-141: the epic it left may be finished now, and a finished one it joined opens again.
				Epics::settle( $actor, $row['parent_id'] ? (int) $row['parent_id'] : null );
				Epics::settle( $actor, $parent_id, "{$row['pkey']}-{$row['number']} was moved into it" );
			}
			return self::get( $actor, $key );
		} );
	}

	/**
	 * An epic's size from everything under it, through every level: the points of its stories (epics carry none),
	 * how many of them aren't sized yet, and how many direct pieces it has. Won't do pieces don't count.
	 */
	public static function totals( int $epic_id ): array {
		return self::totals_for( array( $epic_id ) )[ $epic_id ];
	}

	/**
	 * totals for many epics, by epic id, in two queries whatever the project's size: each parent's own pieces summed
	 * by the database, then rolled up here through the epics inside it, at every level.
	 */
	public static function totals_for( array $epic_ids ): array {
		$ids = array_map( 'intval', $epic_ids );
		if ( ! $ids ) {
			return array();
		}
		$projects = 'project_id IN (' . implode( ',', array_map( 'intval', array_column( Db::rows( 'SELECT DISTINCT project_id FROM {stories} WHERE id IN (' . implode( ',', $ids ) . ')' ), 'project_id' ) ) ) . ')';
		$own      = array(); // a parent's direct pieces: points, unsized, started or ready (stories only); count (any type)
		foreach ( Db::rows(
			"SELECT parent_id, COALESCE(SUM(CASE WHEN type <> 'epic' AND status <> 'wontdo' AND points REGEXP '^[0-9]+$' THEN points END), 0) AS points,
				SUM(type <> 'epic' AND status <> 'wontdo' AND (points IS NULL OR points = '?')) AS unsized,
				SUM(type <> 'epic' AND status IN ('ready','active','paused','review','blocked')) AS started,
				SUM(status <> 'wontdo') AS count
			FROM {stories} WHERE parent_id IS NOT NULL AND $projects GROUP BY parent_id"
		) as $r ) {
			$own[ (int) $r['parent_id'] ] = array_map( 'intval', $r );
		}
		$inside = array(); // epic id => the epics directly inside it, dropped ones too: their pieces still count
		foreach ( Db::rows( "SELECT id, parent_id FROM {stories} WHERE type = 'epic' AND parent_id IS NOT NULL AND $projects" ) as $r ) {
			$inside[ (int) $r['parent_id'] ][] = (int) $r['id'];
		}
		$out = array();
		foreach ( $ids as $id ) {
			$sum  = array( 'points' => 0, 'unsized' => 0, 'started' => 0 );
			$todo = array( $id );
			$seen = array();
			while ( $todo ) {
				$e = array_pop( $todo );
				if ( isset( $seen[ $e ] ) ) { // a loop in bad data can't walk forever
					continue;
				}
				$seen[ $e ] = true;
				foreach ( $sum as $k => $v ) {
					$sum[ $k ] = $v + ( $own[ $e ][ $k ] ?? 0 );
				}
				array_push( $todo, ...( $inside[ $e ] ?? array() ) );
			}
			$out[ $id ] = array(
				'pieces_points'  => $sum['points'],
				'pieces_unsized' => $sum['unsized'],
				'pieces_count'   => $own[ $id ]['count'] ?? 0,
				'broken_down'    => $sum['started'] > 0,
			);
		}
		return $out;
	}

	/** An epic's direct pieces in queue order, with the totals from every level under it. */
	private static function pieces( array $epic ): array {
		$rows   = Db::rows( "SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.parent_id = %d ORDER BY FIELD(s.status,'" . implode( "','", Workflow::STATUSES ) . "'), s.sort_order IS NULL, s.sort_order, s.number", $epic['id'] );
		return array(
			'pieces' => array_map( fn( $r ) => array( 'key' => $r['pkey'] . '-' . $r['number'], 'title' => $r['title'], 'type' => $r['type'], 'status' => $r['status'], 'points' => Estimates::out( $r['points'] ), 'order' => null === $r['sort_order'] ? null : (int) $r['sort_order'] ), $rows ),
		) + self::totals( (int) $epic['id'] );
	}

	/**
	 * The id of the open epic $key in the same project, for a piece of type $child_type ($child_id when the piece
	 * already exists); refuses anything else in plain words, including a loop or more than EPIC_LEVELS of epics.
	 */
	public static function epic_for( Actor $actor, string $key, int $project_id, string $child_type, ?int $child_id = null ): int {
		$epic = self::row( $actor, $key );
		$name = $epic['pkey'] . '-' . $epic['number'];
		if ( (int) $epic['project_id'] !== $project_id ) {
			throw new Error( 'invalid', "$name is in another project; a story's epic must be in the same project.", 400 );
		}
		if ( 'epic' !== $epic['type'] ) {
			throw new Error( 'invalid', "$name is a {$epic['type']}, not an epic. Stories go under epics; make $name an epic first (triage it as type epic).", 400 );
		}
		// A finished epic takes a new piece and goes back to Ready (DSP-141); one set aside as Won't do doesn't.
		if ( 'wontdo' === $epic['status'] ) {
			throw new Error( 'invalid', "$name is closed; reopen it before adding to it.", 400 );
		}
		self::check_nesting( (int) $epic['id'], $child_type, $child_id );
		return (int) $epic['id'];
	}

	/**
	 * The refusal for a story triaged without an epic (DSP-71): every story belongs to one, so it lists the project's
	 * open epics (key and title, the standing one first) for the agent to pick from in its next call.
	 */
	public static function epic_required( string $name, int $project_id, string $again = 'Triage it again' ): string {
		$standing = (int) Db::value( 'SELECT standing_epic_id FROM {projects} WHERE id = %d', $project_id );
		$rows     = Db::rows(
			"SELECT s.id, s.number, s.title, s.parent_id, p.pkey, ps.number AS parent_number FROM {stories} s JOIN {projects} p ON p.id = s.project_id LEFT JOIN {stories} ps ON ps.id = s.parent_id
			WHERE s.project_id = %d AND s.type = 'epic' AND s.status NOT IN ('done','wontdo') ORDER BY s.id = %d DESC, s.number",
			$project_id,
			$standing
		);
		$list = array_map(
			fn( $r ) => $r['pkey'] . '-' . $r['number'] . ' (' . $r['title'] . ( $r['parent_id'] ? ', in ' . $r['pkey'] . '-' . $r['parent_number'] : '' ) . ')',
			$rows
		);
		$open = $list ? ' Its open epics: ' . implode( '; ', $list ) . '.' : ' The project has no open epics yet.';
		return "$name needs an epic before it can be Ready: every story belongs to one. $again with epic set to the one it is part of.$open"
			. ( $standing ? ' A bug or a small fix that belongs to nothing bigger goes in the standing one, "' . Projects::STANDING_EPIC . '".' : '' )
			. ' If none fits, the lead makes a new epic (add_story with type epic) and uses that.';
	}

	/**
	 * add_story that triages in the same call (DSP-164): a story or task with points and no epic is refused before a
	 * number is taken, so the refusal names no key and the project's numbering has no gap. A bug goes to the standing
	 * epic and an epic needs none, as triage does.
	 */
	public static function must_have_epic( Actor $actor, string $project_key, string $type, ?string $epic ): void {
		if ( in_array( self::clean_type( $type ), array( 'epic', 'bug' ), true ) || ( null !== $epic && '' !== trim( $epic ) ) ) {
			return;
		}
		$project = Projects::row( $actor, $project_key );
		throw new Error( 'epic_required', self::epic_required( 'This story', (int) $project['id'], 'Nothing was added: add it again' ), 400 );
	}

	/** Refuses a loop (an epic inside its own piece) or more than EPIC_LEVELS of epics, one inside another. */
	public static function check_nesting( int $parent_id, string $child_type, ?int $child_id = null ): void {
		$above = 0; // epics from $parent_id up to the top, $parent_id included
		for ( $id = $parent_id; $id; $id = (int) Db::value( 'SELECT parent_id FROM {stories} WHERE id = %d', $id ) ) {
			if ( $child_id && $id === $child_id ) {
				throw new Error( 'invalid', 'That would put an epic inside one of its own pieces.', 400 );
			}
			++$above;
		}
		$below = 0; // levels of epics from the child down, the child included when it is one
		if ( 'epic' === $child_type ) {
			$below = 1;
			if ( $child_id ) {
				$below += (int) Db::value(
					"WITH RECURSIVE t AS (SELECT id, 1 AS level FROM {stories} WHERE parent_id = %d AND type = 'epic' UNION ALL SELECT s.id, t.level + 1 FROM {stories} s JOIN t ON s.parent_id = t.id WHERE s.type = 'epic') SELECT COALESCE(MAX(level), 0) FROM t",
					$child_id
				);
			}
		}
		if ( $above + $below > self::EPIC_LEVELS ) {
			throw new Error( 'invalid', 'Epics go at most ' . self::EPIC_LEVELS . ' levels deep (like a project area, a part of it, and a piece of that), so the board stays readable. Put this under a higher epic.', 400 );
		}
	}

	/**
	 * A project's stories in board order: by status, then by place in the queue (what comes next), then number.
	 *
	 * @param array $filters status (one or a list), mine (claimed by this actor's user and agent), needs_owner,
	 *                       startable, area, query (words in title or body, Rows::words), waits_on: none (Blocked
	 *                       waiting on nothing named, DSP-189); limit (default 200, at most LIST_CAP) and offset for a page of them;
	 *                       closed_first (newest closed first, for a page of Done); changed_first (the newest change
	 *                       first, for the board's list of every story, DSP-195); numbers (only these); board
	 *                       (every one, no cap, for the boards, Team and the briefing, never from a tool: each
	 *                       finished story light, newest closed first, as closed_cards() gives it, so 30,000 cards
	 *                       load in well under 2 seconds; full() gives a drawn one its whole shape).
	 */
	public static function list( Actor $actor, string $project_key, array $filters = array() ): array {
		[ $where, $args, $startable, $ranked ] = self::filtered( $actor, $project_key, $filters );
		$order = ! empty( $filters['closed_first'] ) ? 's.closed_at DESC, s.number DESC'
			: ( ! empty( $filters['changed_first'] ) ? 's.updated_at DESC, s.number DESC' : null );
		$order = $order ?? ( $startable ? 's.assigned_agent IS NULL, ' : "FIELD(s.status,'" . implode( "','", Workflow::STATUSES ) . "'), " ) . 's.sort_order IS NULL, s.sort_order, s.number';
		if ( $ranked && empty( $filters['board'] ) ) { // a query by meaning and words (DSP-187): the words' matches first, then by meaning
			$order = $ranked[0] . ', ' . $order;
			array_push( $args, ...$ranked[1] );
		}
		$page  = '';
		$board = ! empty( $filters['board'] );
		if ( ! $board ) {
			$limit  = max( 1, min( self::LIST_CAP, (int) ( $filters['limit'] ?? 200 ) ) );
			$offset = max( 0, (int) ( $filters['offset'] ?? 0 ) );
			$page   = " LIMIT $limit OFFSET $offset";
		}

		if ( $board ) {
			$open = self::list_rows( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE ' . implode( ' AND ', $where ) . " AND ( s.status NOT IN ('done','wontdo') OR s.type = 'epic' ) ORDER BY $order", $args, $startable );
			return array_merge( $open, self::closed_cards( $where, $args ) );
		}
		return self::list_rows( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE ' . implode( ' AND ', $where ) . " ORDER BY $order$page", $args, $startable );
	}

	/** The stories this query finds, shaped for a list. */
	private static function list_rows( string $sql, array $args, bool $startable ): array {
		$rows = Db::rows( $sql, ...$args );
		// A list leaves what we know out (get_story has it); known_version says there is some. Each says what it still
		// waits on (DSP-27), so a board card and the briefing can show it.
		$waits  = Links::open_blockers( array_column( $rows, 'id' ) );
		// A Blocked one also names the questions it waits on (DSP-189): Blocked is only for waiting on something named.
		$waits  = Blocked::waits( array_column( array_filter( $rows, fn( $r ) => 'blocked' === $r['status'] ), 'id' ) ) + $waits;
		$shaped = self::shape_all( $rows );

		return array_map( fn( $r, $sh ) => array_diff_key( $sh, array( 'known' => 0, 'known_at' => 0 ) ) + array( 'waits_on' => $waits[ (int) $r['id'] ] ?? array() )
			+ ( $startable && '' !== (string) $r['known'] ? array( 'known' => Search::snippet( (string) $r['known'], '', Briefing::KNOWN_START ) ) : array() ), $rows, $shaped );
	}

	/**
	 * A board's finished stories (Done and Won't do, not epics), newest closed first, each light: what the columns,
	 * counts and epic tallies read (key, type, title, status, points, parent, areas, closed_at) and light: true. Only
	 * a few of thousands are drawn, so the rest never pay for their whole shape; full() gives a drawn one its own.
	 */
	private static function closed_cards( array $where, array $args ): array {
		$rows = Db::rows(
			'SELECT s.number, s.type, s.title, s.status, s.points, s.areas, s.closed_at, p.pkey, ps.number AS parent_number FROM {stories} s JOIN {projects} p ON p.id = s.project_id LEFT JOIN {stories} ps ON ps.id = s.parent_id WHERE '
				. implode( ' AND ', $where ) . " AND s.status IN ('done','wontdo') AND s.type <> 'epic' ORDER BY s.closed_at DESC, s.number DESC",
			...$args
		);
		return array_map( fn( $r ) => array(
			'key'       => $r['pkey'] . '-' . $r['number'],
			'project'   => $r['pkey'],
			'type'      => $r['type'],
			'title'     => $r['title'],
			'status'    => $r['status'],
			'points'    => Estimates::out( $r['points'] ),
			'parent'    => null === $r['parent_number'] ? null : $r['pkey'] . '-' . $r['parent_number'],
			'areas'     => '' === (string) $r['areas'] ? array() : explode( ',', $r['areas'] ),
			'closed_at' => Projects::iso( $r['closed_at'] ),
			'light'     => true,
		), $rows );
	}

	/** These cards in the same order, each light one (closed_cards) in its whole shape, as list() gives it. */
	public static function full( Actor $actor, string $project_key, array $cards ): array {
		$light = array_filter( $cards, fn( $c ) => ! empty( $c['light'] ) );
		if ( ! $light ) {
			return $cards;
		}
		$numbers = array_values( array_map( fn( $c ) => (int) substr( $c['key'], strrpos( $c['key'], '-' ) + 1 ), $light ) );
		$whole   = array_column( self::list( $actor, $project_key, array( 'numbers' => $numbers, 'limit' => count( $numbers ) ) ), null, 'key' );
		return array_map( fn( $c ) => empty( $c['light'] ) ? $c : ( $whole[ $c['key'] ] ?? $c ), $cards );
	}

	/** How many stories list() would give with these filters and no cap, so a page of them can say how many there are. */
	public static function count( Actor $actor, string $project_key, array $filters = array() ): int {
		[ $where, $args ] = self::filtered( $actor, $project_key, $filters );
		return (int) Db::value( 'SELECT COUNT(*) FROM {stories} s WHERE ' . implode( ' AND ', $where ), ...$args );
	}

	/**
	 * How many stories list() would give with these filters, by status (every status, 0 where none), for the board's
	 * tabs of every story (DSP-195): one query, not one a status.
	 */
	public static function count_by_status( Actor $actor, string $project_key, array $filters = array() ): array {
		[ $where, $args ] = self::filtered( $actor, $project_key, $filters );
		$rows = Db::rows( 'SELECT s.status, COUNT(*) n FROM {stories} s WHERE ' . implode( ' AND ', $where ) . ' GROUP BY s.status', ...$args );
		return array_map( 'intval', array_column( $rows, 'n', 'status' ) + array_fill_keys( Workflow::STATUSES, 0 ) );
	}

	/** How many stories a query finds by meaning alone, at most, in list_stories (DSP-187). */
	const BY_MEANING = 100;

	/**
	 * list()'s filters as SQL: [conditions, their values, whether it is the startable list, and for a query searched by
	 * meaning too, [the ORDER BY that ranks it, its values]].
	 */
	private static function filtered( Actor $actor, string $project_key, array $filters ): array {
		$actor->must( Roles::READ, 'see stories' );
		$project = Projects::row( $actor, $project_key );
		$where   = array( 's.project_id = %d' );
		$args    = array( (int) $project['id'] );

		if ( ! empty( $filters['status'] ) ) {
			$statuses = array_map( array( Workflow::class, 'clean_status' ), (array) $filters['status'] );
			$where[]  = 's.status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
			array_push( $args, ...$statuses );
		}
		if ( ! empty( $filters['mine'] ) ) {
			$where[] = 's.claimed_by_user = %d AND s.claimed_by_agent = %s';
			array_push( $args, $actor->user_id, $actor->agent );
		}
		if ( ! empty( $filters['needs_owner'] ) ) {
			$where[] = 's.needs_owner = 1';
		}
		$startable = ! empty( $filters['startable'] );
		if ( $startable ) {
			// What this agent can check out now (DSP-29): Ready, not an epic, not assigned to another agent, waiting on
			// nothing unfinished. Those assigned to it first, then queue order, as check_out with next would take them.
			$where[] = "s.status = 'ready' AND s.type <> 'epic' AND ( s.assigned_agent IS NULL OR s.assigned_agent = %s )
				AND NOT EXISTS ( SELECT 1 FROM {links} l JOIN {stories} b ON b.id = l.target_story_id WHERE l.story_id = s.id AND l.kind = 'blocked_by' AND b.status NOT IN ('done','wontdo') )
				AND " . Questions::NO_OPEN_DOWNLOAD;
			$args[]  = $actor->agent;
		}
		if ( isset( $filters['numbers'] ) ) {
			$where[] = 's.number IN (' . ( implode( ',', array_map( 'intval', (array) $filters['numbers'] ) ) ?: '0' ) . ')';
		}
		if ( isset( $filters['area'] ) && '' !== trim( (string) $filters['area'] ) ) { // DSP-26
			$where[] = 'FIND_IN_SET(%s, s.areas)';
			$args[]  = Projects::known_areas( $project, $filters['area'] )[0];
		}
		if ( 'none' === ( $filters['waits_on'] ?? '' ) ) { // DSP-189: Blocked, waiting on nothing named, to be sorted
			$where[] = "s.status = 'blocked' AND " . Questions::NO_OPEN_DOWNLOAD
				. " AND NOT EXISTS ( SELECT 1 FROM {links} wl JOIN {stories} wb ON wb.id = wl.target_story_id WHERE wl.story_id = s.id AND wl.kind = 'blocked_by' AND wb.status NOT IN ('done','wontdo') )"
				. " AND NOT EXISTS ( SELECT 1 FROM {questions} wq WHERE wq.story_id = s.id AND wq.kind = 'question' AND wq.status = 'open' )";
		}
		[ $words, $values ] = Rows::words( (string) ( $filters['query'] ?? '' ) ); // DSP-186: its words in title or body
		$near = $words ? Meaning::ranked( (int) $project['id'], (string) $filters['query'], array( 'story' ), self::BY_MEANING ) : null;
		if ( $near ) {
			// DSP-187: those with every word, or close in meaning; those with every word first (the closest in meaning
			// leading them), then the rest by meaning.
			$all     = implode( ' AND ', $words );
			$ids     = implode( ',', array_column( $near, 'id' ) );
			$where[] = "( ( $all ) OR s.id IN ($ids) )";
			array_push( $args, ...$values );
			return array( $where, $args, $startable, array( "CASE WHEN $all THEN 0 ELSE 1 END, FIELD(s.id, $ids) = 0, FIELD(s.id, $ids)", $values ) );
		}
		array_push( $where, ...$words );
		array_push( $args, ...$values );
		return array( $where, $args, $startable, null );
	}

	/**
	 * Puts a story in these areas of its project (DSP-26), in place of those it had; an empty list takes it out of all.
	 * Refused: an area the project doesn't list. Recorded in the history. Call inside the caller's transaction or alone.
	 */
	public static function set_areas( Actor $actor, string $key, $areas ): array {
		$actor->must( Roles::WRITE, 'change stories' );
		return Db::transaction( function () use ( $actor, $key, $areas ) {
			$row     = self::row( $actor, $key, true );
			$project = Projects::row( $actor, $row['pkey'] );
			$new     = implode( ',', Projects::known_areas( $project, $areas ) );
			if ( $new !== (string) $row['areas'] ) {
				Db::update( 'stories', array( 'areas' => $new, 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], array( 'areas' => array( $row['areas'], $new ) ) );
			}
			return self::get( $actor, $key );
		} );
	}

	/**
	 * The story's row (with its project's key as pkey); with $lock, held until the transaction ends. A story in a
	 * project the actor can't see is refused as its project is, with the same not-found an unknown key gets (DSP-59),
	 * so a story key alone never reaches a private project.
	 */
	public static function row( Actor $actor, string $key, bool $lock = false ): array {
		$clean = strtoupper( trim( $key ) );
		if ( ! preg_match( '/^([A-Z][A-Z0-9]{1,9})-(\d+)$/', $clean, $m ) ) {
			throw new Error( 'invalid', "\"$key\" isn't a story key: they look like APP-142.", 400 );
		}
		$row = Db::row(
			'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE p.pkey = %s AND s.number = %d' . ( $lock ? ' FOR UPDATE' : '' ),
			$m[1],
			(int) $m[2]
		);
		Projects::row( $actor, $m[1] ); // a missing project, or one the actor can't see, gets its own message
		if ( ! $row ) {
			throw new Error( 'not_found', "There's no story $clean.", 404 );
		}
		return $row;
	}

	private static function row_by_id( int $id ): array {
		return Db::row( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.id = %d', $id );
	}

	/**
	 * What shape() reads from other tables, loaded for a whole list at once by shape_all(), by story id; null outside
	 * one, when shape() asks for one story's.
	 */
	private static ?array $loaded = null;

	/**
	 * Shapes many rows (each a story row with its project's pkey) in a handful of queries whatever their number: the
	 * tokens, reviews, test runs, parents, epic totals and re-scopes are loaded for all of them first.
	 */
	public static function shape_all( array $rows ): array {
		$ids = array_map( 'intval', array_column( $rows, 'id' ) );
		if ( ! $ids ) {
			return array();
		}
		$tokens  = Tokens::totals_for( $ids );
		$parents = array();
		$pids    = array_values( array_unique( array_filter( array_map( 'intval', array_column( $rows, 'parent_id' ) ) ) ) );
		if ( $pids ) {
			foreach ( Db::rows( 'SELECT id, number, title FROM {stories} WHERE id IN (' . implode( ',', $pids ) . ')' ) as $p ) {
				$parents[ (int) $p['id'] ] = $p;
			}
		}
		$rescoped = array_map( 'intval', array_column( array_filter( $rows, fn( $r ) => null !== ( $r['rescoped_points'] ?? null ) ), 'id' ) );
		$from     = array();
		if ( $rescoped ) {
			foreach ( Db::rows( "SELECT object_id, old_value FROM {history} WHERE object_type = 'story' AND object_id IN (" . implode( ',', $rescoped ) . ") AND field = 'rescoped_points' ORDER BY id DESC" ) as $h ) {
				$from[ (int) $h['object_id'] ] ??= $h['old_value'];
			}
		}
		self::$loaded = array(
			'ids'      => array_flip( $ids ),
			'tokens'   => $tokens['dev'],
			'reviews'  => Reviews::of_stories( $ids, $tokens['review'] ),
			'tests'    => TestRuns::of_stories( $ids ),
			'parents'  => $parents,
			'epics'    => self::totals_for( array_map( 'intval', array_column( array_filter( $rows, fn( $r ) => 'epic' === $r['type'] ), 'id' ) ) ),
			'rescoped' => $from,
		);
		try {
			return array_map( array( self::class, 'shape' ), $rows );
		} finally {
			self::$loaded = null;
		}
	}

	public static function shape( array $r ): array {
		$id     = (int) $r['id'];
		$pre    = isset( self::$loaded['ids'][ $id ] ) ? self::$loaded : null;
		$tokens = $pre ? ( $pre['tokens'][ $id ] ?? null ) : Tokens::totals( $id );
		$review = $pre ? $pre['reviews'][ $id ] : Reviews::of_story( $id );
		$claim  = null;
		if ( $r['claimed_by_agent'] ) {
			$claim = array(
				'user'          => self::user_name( (int) $r['claimed_by_user'] ),
				'agent'         => $r['claimed_by_agent'],
				'since'         => Projects::iso( $r['claimed_at'] ),
				'last_activity' => Projects::iso( $r['last_activity_at'] ),
			);
		}
		$parent = $r['parent_id'] ? ( $pre ? ( $pre['parents'][ (int) $r['parent_id'] ] ?? null ) : Db::row( 'SELECT number, title FROM {stories} WHERE id = %d', $r['parent_id'] ) ) : null;
		$epic   = array();
		if ( 'epic' === $r['type'] ) {
			$epic = $pre ? $pre['epics'][ $id ] : self::totals( $id );
		}
		return $epic + array(
			'key'             => $r['pkey'] . '-' . $r['number'],
			'project'         => $r['pkey'],
			'type'            => $r['type'],
			'title'           => $r['title'],
			// What we know (DSP-25): the current picture, read before the body and the timeline; null until written.
			'known'           => '' !== (string) ( $r['known'] ?? '' ) ? $r['known'] : null,
			'known_version'   => (int) ( $r['known_version'] ?? 0 ),
			'known_at'        => Projects::iso( $r['known_at'] ?? null ),
			'body'            => $r['body'],
			'status'          => $r['status'],
			'points'          => Estimates::out( $r['points'] ),
			'confidence'      => $r['confidence'],
			'estimate_reason' => $r['estimate_reason'],
			'working_minutes' => self::working_minutes( $r ),
			// Beside it, the time the agent was actually busy, from its transcripts (DSP-46); null where never measured.
			'busy_minutes'    => $tokens['busy_minutes'] ?? null,
			'elapsed_minutes' => $r['closed_at'] && $r['first_claimed_at'] && ! $r['untimed'] ? (int) round( ( strtotime( $r['closed_at'] . ' UTC' ) - strtotime( $r['first_claimed_at'] . ' UTC' ) ) / 60 ) : null,
			'order'           => null === $r['sort_order'] ? null : (int) $r['sort_order'],
			'parent'          => $parent ? $r['pkey'] . '-' . $parent['number'] : null,
			// The epic's title, so a card or page can say "Part of: Live updates" (DSP-48).
			'parent_title'    => $parent ? $parent['title'] : null,
			'needs_owner'     => (bool) $r['needs_owner'],
			'claim'           => $claim,
			// Its holder is a helper (DSP-160): a subagent working for the session named in "for", as "<for> / <name>".
			'helper'          => $r['claimed_by_agent'] && str_contains( (string) $r['claimed_by_agent'], ' / ' ) ? array_combine( array( 'for', 'name' ), explode( ' / ', (string) $r['claimed_by_agent'], 2 ) ) : null,
			// Handed to this agent by the owner or lead (DSP-28): only it checks the story out until it is unassigned.
			'assigned_to'     => '' !== (string) ( $r['assigned_agent'] ?? '' ) ? $r['assigned_agent'] : null,
			// Paused automatically after going quiet: the working time is counted only up to the last activity.
			'time_uncertain'  => (bool) $r['time_uncertain'],
			// Measured by the Dispatch hook at each check-in; null means not measured (never a guess).
			'tokens'          => $tokens,
			// Its reviews (DSP-119): how many, still open, their minutes and measured tokens, beside the dev's above.
			'review'          => $review,
			// Its test runs (DSP-120), timed by the hook from the transcripts: dev and review, and the last whole suite that passed.
			'tests'           => $pre ? ( $pre['tests'][ $id ] ?? null ) : TestRuns::of_story( $id ),
			// How much work it really was, in the project's measured-size unit (DSP-131); null when not given.
			'measured_size'   => null === ( $r['measured_size'] ?? null ) ? null : Measure::number( $r['measured_size'] ),
			// The work grew or shrank after it started (DSP-133): the latest re-scope, from the size it had then; points
			// stays the first estimate.
			'rescoped'        => null === ( $r['rescoped_points'] ?? null ) ? null : array(
				'from'   => (int) ( ( $pre ? ( $pre['rescoped'][ $id ] ?? null ) : Db::value( "SELECT old_value FROM {history} WHERE object_type = 'story' AND object_id = %d AND field = 'rescoped_points' ORDER BY id DESC LIMIT 1", $id ) ) ?: $r['points'] ),
				'to'     => (int) $r['rescoped_points'],
				'reason' => (string) $r['rescope_reason'],
			),
			// What the agent that did it would have estimated knowing what the work turned out to be (DSP-138).
			'hindsight'       => null === ( $r['hindsight_points'] ?? null ) ? null : (int) $r['hindsight_points'],
			// Dev and review together: working plus review minutes, and every kind of token added up (null: none measured).
			'total'           => array(
				'minutes' => null === self::working_minutes( $r ) && ! $review['minutes'] ? null : (int) self::working_minutes( $r ) + $review['minutes'],
				'tokens'  => $tokens || $review['tokens'] ? array_sum( array_map( fn( $t ) => $t ? $t['input'] + $t['output'] + $t['cache_read'] + $t['cache_write'] : 0, array( $tokens, $review['tokens'] ) ) ) : null,
			),
			// Finished outside Dispatch: no working time, and calibration leaves it out.
			'untimed'         => (bool) $r['untimed'],
			'low_bound'       => (bool) ( $r['low_bound'] ?? false ), // DSP-42: its time is a low bound
			// Given its first size after it closed (DSP-152): it counts in progress, and calibration leaves it out.
			'sized_after'     => (bool) ( $r['sized_after'] ?? false ),
			// Moved to Done by the agent that did it, where agents close their own work: no second agent checked it.
			'self_reviewed'   => (bool) $r['self_reviewed'],
			// The parts of the project it is in (DSP-26), from the project's areas.
			'areas'           => '' === (string) ( $r['areas'] ?? '' ) ? array() : explode( ',', $r['areas'] ),
			'created_by'      => array( 'user' => self::user_name( (int) $r['created_by_user'] ), 'agent' => $r['created_by_agent'] ),
			'created_at'      => Projects::iso( $r['created_at'] ),
			'updated_at'      => Projects::iso( $r['updated_at'] ),
			'closed_at'       => Projects::iso( $r['closed_at'] ),
		);
	}

	/** Minutes spent in Active so far, counting a stretch that is still running. Null until first claimed. */
	public static function working_minutes( array $r ): ?int {
		if ( ! $r['first_claimed_at'] || ! empty( $r['untimed'] ) ) {
			return null;
		}
		$seconds = (int) $r['active_seconds'];
		if ( $r['active_since'] ) {
			$seconds += max( 0, time() - strtotime( $r['active_since'] . ' UTC' ) );
		}
		return (int) round( $seconds / 60 );
	}

	public static function user_name( int $id ): ?string {
		if ( ! $id ) {
			return null;
		}
		$u = get_userdata( $id );
		return $u ? $u->display_name : "user $id";
	}

	public static function clean_title( string $title ): string {
		$title = trim( preg_replace( '/\s+/u', ' ', $title ) ?? '' );
		if ( '' === $title ) {
			throw new Error( 'invalid', 'A story needs a title: one line saying what it is.', 400 );
		}
		if ( mb_strlen( $title ) > 250 ) {
			throw new Error( 'invalid', 'That title is ' . mb_strlen( $title ) . ' characters; keep it to 250 and put the rest in the body.', 400 );
		}
		return $title;
	}

	public static function clean_type( string $type ): string {
		$type = strtolower( trim( $type ) );
		if ( ! in_array( $type, self::TYPES, true ) ) {
			throw new Error( 'invalid', "\"$type\" isn't a story type. Use one of: " . implode( ', ', self::TYPES ) . '.', 400 );
		}
		return $type;
	}
}
