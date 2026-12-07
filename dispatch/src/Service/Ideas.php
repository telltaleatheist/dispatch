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
 * A project's bank of ideas (DSP-153): many at once from an agent, then sorted by a person one at a time, yes, later
 * or no. They live in their own table, apart from the stories, so however many there are, none reaches the board,
 * its counts, the queue, the briefing or the forecast. Adding one and each choice write a history row, which is how
 * get_updates hears of them; search finds them with what was decided.
 */
final class Ideas {

	/** new until someone decides; later keeps it to come back to; no hides it but keeps it, so it isn't offered again. */
	const STATES = array( 'new', 'yes', 'later', 'no' );
	/**
	 * Taken out of the bank by an agent, with why (DSP-185): kept, out of the counts, the sorter and the list (unless
	 * asked for), for the owner or lead to restore. Not one of STATES: no one chooses it on the page.
	 */
	const REMOVED = 'removed';
	const WHY_MAX = 1000;
	/** The most ideas one add_ideas call takes: several hundred load in a few calls. */
	const MAX_PER_CALL = 500;
	const TITLE_MAX    = 250;
	const BODY_MAX     = 4000;
	const GROUP_MAX    = 100;
	const SOURCE_MAX   = 250;
	/** How many skipped titles an answer names; skipped_count says how many in all. */
	const SKIPPED_SHOWN = 20;

	/**
	 * Adds ideas to a project. Each is an array of title, and optionally body (a few sentences), group ("The bar") and
	 * source (where it came from); $group and $source fill in for an idea that gives none. Every idea is checked
	 * before any is saved, so a bad one saves nothing and the refusal says which. An idea whose title the project
	 * already has (in any state, ignoring case) is skipped, so sending a batch again after a dropped connection adds
	 * nothing twice.
	 *
	 * An idea with a number changes that one instead (DSP-185): its title, body, group or source (those given), or
	 * remove: why takes it out of the bank. Only an undecided (new) idea changes: a person's yes, later or no stands.
	 * Each change is in the history, with who made it.
	 */
	public static function add( Actor $actor, string $project_key, $ideas, string $group = '', string $source = '' ): array {
		$actor->must( Roles::WRITE, 'add ideas' );
		if ( is_string( $ideas ) ) { // a JSON list, from a caller that sends lists as text
			$ideas = json_decode( $ideas, true );
			if ( ! is_array( $ideas ) ) {
				throw new Error( 'invalid', 'ideas is a list, like [{"title":"...","body":"...","group":"The bar","source":"..."}]: ' . json_last_error_msg() . '.', 400 );
			}
		}
		$ideas = (array) $ideas;
		if ( ! $ideas ) {
			throw new Error( 'invalid', 'Send at least one idea: a list of {title, body, group, source}.', 400 );
		}
		if ( count( $ideas ) > self::MAX_PER_CALL ) {
			throw new Error( 'invalid', 'At most ' . self::MAX_PER_CALL . ' ideas a call; send the rest in another.', 400 );
		}
		$clean   = array();
		$changes = array();
		foreach ( array_values( $ideas ) as $i => $idea ) {
			if ( is_array( $idea ) && isset( $idea['number'] ) ) {
				$changes[ $i + 1 ] = $idea;
				continue;
			}
			$clean[] = self::clean( is_array( $idea ) ? $idea : array( 'title' => (string) $idea ), $i + 1, $group, $source );
		}

		return Db::transaction( function () use ( $actor, $project_key, $clean, $changes ) {
			$project = Projects::row( $actor, $project_key );
			$pid     = (int) $project['id'];
			Db::value( 'SELECT id FROM {projects} WHERE id = %d FOR UPDATE', $pid ); // one numbering at a time
			$seen = array();
			foreach ( Db::rows( 'SELECT title FROM {ideas} WHERE project_id = %d', $pid ) as $r ) {
				$seen[ mb_strtolower( $r['title'] ) ] = true;
			}
			$changed = $changes ? self::change( $actor, $project, $changes, $seen ) : array();
			$next    = (int) Db::value( 'SELECT COALESCE(MAX(number), 0) FROM {ideas} WHERE project_id = %d', $pid );
			$now     = Db::now();
			$added   = array();
			$skipped = array();
			foreach ( $clean as $idea ) {
				$lower = mb_strtolower( $idea['title'] );
				if ( isset( $seen[ $lower ] ) ) {
					$skipped[] = $idea['title'];
					continue;
				}
				$seen[ $lower ] = true;
				$id             = Db::insert( 'ideas', $idea + array(
					'project_id'       => $pid,
					'number'           => ++$next,
					'state'            => 'new',
					'created_by_user'  => $actor->user_id,
					'created_by_agent' => $actor->agent,
					'created_at'       => $now,
					'updated_at'       => $now,
				) );
				History::record( $actor, $pid, 'idea', $id, array( 'created' => array( null, $idea['title'] ) ) );
				$added[] = $next;
			}
			return array(
				'project'       => $project['pkey'],
				'added'         => count( $added ),
				'numbers'       => $added ? array( 'first' => $added[0], 'last' => end( $added ) ) : null,
				'skipped_count' => count( $skipped ),
				'skipped'       => array_slice( $skipped, 0, self::SKIPPED_SHOWN ),
			) + $changed + self::counts( $pid );
		} );
	}

	/**
	 * add()'s changes to ideas already in the bank, $n => the idea as sent ($n its place in the call, for a refusal).
	 * All are checked before any is saved; a refusal saves nothing in the call. $seen is the project's titles, lower
	 * case, kept current for the ideas added after. Gives edited and removed, each a list of numbers.
	 */
	private static function change( Actor $actor, array $project, array $changes, array &$seen ): array {
		$pid  = (int) $project['id'];
		$plan = array();
		foreach ( $changes as $n => $idea ) {
			$number = (int) $idea['number'];
			$where  = "Idea $n (number $number)";
			if ( isset( $plan[ $number ] ) ) {
				throw new Error( 'invalid', "$where: that idea is in the call twice. Nothing was changed.", 400 );
			}
			$row = Db::row( 'SELECT * FROM {ideas} WHERE project_id = %d AND number = %d FOR UPDATE', $pid, $number );
			if ( ! $row ) {
				throw new Error( 'not_found', "$where: {$project['pkey']} has no idea $number. Nothing was changed.", 404 );
			}
			if ( 'new' !== $row['state'] ) {
				$what = self::REMOVED === $row['state'] ? 'removed' : "decided ({$row['state']})";
				throw new Error( 'wrong_status', "$where is $what: only an undecided idea changes, and a person's choice stands. Nothing was changed.", 409 );
			}
			if ( array_key_exists( 'remove', $idea ) ) {
				$why = trim( preg_replace( '/\s+/u', ' ', is_string( $idea['remove'] ) ? $idea['remove'] : '' ) ?? '' );
				if ( '' === $why || mb_strlen( $why ) > self::WHY_MAX || array_diff( array_keys( $idea ), array( 'number', 'remove' ) ) ) {
					throw new Error( 'invalid', "$where: remove takes why in words (up to " . self::WHY_MAX . ' characters), and nothing else but its number. Nothing was changed.', 400 );
				}
				$plan[ $number ] = array( $row, null, $why );
				continue;
			}
			$given = array_intersect_key( $idea, array_flip( array( 'title', 'body', 'group', 'source' ) ) );
			if ( ! $given ) {
				throw new Error( 'invalid', "$where: say what changes (title, body, group or source), or remove: why. Nothing was changed.", 400 );
			}
			$new = self::clean( $given + array( 'title' => $row['title'], 'body' => $row['body'], 'group' => $row['grp'], 'source' => $row['source'] ), $n, '', '' );
			$old_t = mb_strtolower( $row['title'] );
			$new_t = mb_strtolower( $new['title'] );
			if ( $new_t !== $old_t && isset( $seen[ $new_t ] ) ) {
				throw new Error( 'invalid', "$where: {$project['pkey']} already has an idea titled \"{$new['title']}\". Nothing was changed.", 409 );
			}
			unset( $seen[ $old_t ] );
			$seen[ $new_t ]  = true;
			$plan[ $number ] = array( $row, $new, null );
		}

		$now     = Db::now();
		$edited  = array();
		$removed = array();
		foreach ( $plan as $number => [ $row, $new, $why ] ) {
			if ( null !== $why ) {
				Db::update( 'ideas', array(
					'state'            => self::REMOVED,
					'note'             => $why,
					'decided_by_user'  => $actor->user_id,
					'decided_by_agent' => $actor->agent,
					'decided_at'       => $now,
					'updated_at'       => $now,
				), array( 'id' => $row['id'] ) );
				History::record( $actor, $pid, 'idea', (int) $row['id'], array( 'state' => array( $row['state'], self::REMOVED ) ), false, $why );
				$removed[] = $number;
				continue;
			}
			$diff = array();
			foreach ( array( 'title' => 'title', 'body' => 'body', 'grp' => 'group', 'source' => 'source' ) as $col => $field ) {
				if ( (string) $row[ $col ] !== $new[ $col ] ) {
					$diff[ $field ] = array( $row[ $col ], $new[ $col ] );
				}
			}
			if ( $diff ) {
				Db::update( 'ideas', $new + array( 'updated_at' => $now ), array( 'id' => $row['id'] ) );
				History::record( $actor, $pid, 'idea', (int) $row['id'], $diff );
			}
			$edited[] = $number;
		}
		return ( $edited ? array( 'edited' => $edited ) : array() ) + ( $removed ? array( 'removed' => $removed ) : array() );
	}

	/**
	 * Puts a removed idea back in the bank to sort (DSP-185): the owner or lead, from the Ideas page's list of removed
	 * ones. The history keeps both the removal and this.
	 */
	public static function restore( Actor $actor, string $project_key, int $number ): array {
		$actor->must( Roles::WRITE, 'sort ideas' );
		return Db::transaction( function () use ( $actor, $project_key, $number ) {
			$project = Projects::row( $actor, $project_key );
			if ( ! Projects::owns( $actor, (int) $project['id'] ) ) {
				throw new Error( 'forbidden', "Only the person who made {$project['pkey']} (or the owner) and their agents restore its ideas.", 403 );
			}
			$row = self::row( (int) $project['id'], $project['pkey'], $number, true );
			if ( self::REMOVED !== $row['state'] ) {
				throw new Error( 'wrong_status', "Idea $number isn't removed.", 409 );
			}
			Db::update( 'ideas', array( 'state' => 'new', 'note' => null, 'decided_by_user' => null, 'decided_by_agent' => '', 'decided_at' => null, 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
			History::record( $actor, (int) $project['id'], 'idea', (int) $row['id'], array( 'state' => array( self::REMOVED, 'new' ) ), false, 'Restored.' );
			return self::get( $actor, $project['pkey'], $number );
		} );
	}

	/** One idea's fields, trimmed and checked; $n is its place in the call, for the refusal. */
	private static function clean( array $idea, int $n, string $group, string $source ): array {
		$line  = fn( $v ) => trim( preg_replace( '/\s+/u', ' ', (string) $v ) ?? '' );
		$title = $line( $idea['title'] ?? '' );
		$body  = trim( (string) ( $idea['body'] ?? '' ) );
		$grp   = $line( $idea['group'] ?? '' ) ?: $line( $group );
		$src   = $line( $idea['source'] ?? '' ) ?: $line( $source );
		$where = "Idea $n" . ( '' === $title ? '' : " (\"$title\")" );
		if ( '' === $title || mb_strlen( $title ) > self::TITLE_MAX ) {
			throw new Error( 'invalid', "$where needs a title of 1 to " . self::TITLE_MAX . ' characters. Nothing was added.', 400 );
		}
		if ( mb_strlen( $body ) > self::BODY_MAX ) {
			throw new Error( 'invalid', "$where: its body is over " . self::BODY_MAX . ' characters; an idea is a few sentences. Nothing was added.', 400 );
		}
		if ( mb_strlen( $grp ) > self::GROUP_MAX || mb_strlen( $src ) > self::SOURCE_MAX ) {
			throw new Error( 'invalid', "$where: a group is at most " . self::GROUP_MAX . ' characters and a source ' . self::SOURCE_MAX . '. Nothing was added.', 400 );
		}
		return array( 'title' => $title, 'body' => $body, 'grp' => $grp, 'source' => $src );
	}

	/**
	 * Records a choice on an idea: yes, later or no (or new, to take a choice back), with an optional note in the
	 * person's words. Only the project's owner or lead decides (Projects::owns): the bank is theirs to sort. A Yes makes
	 * the idea an Inbox story (DSP-156), once: an idea that already has its story keeps it. No keeps the idea, out of
	 * the queue for good.
	 */
	public static function decide( Actor $actor, string $project_key, int $number, string $state, string $note = '' ): array {
		$actor->must( Roles::WRITE, 'sort ideas' );
		$state = strtolower( trim( $state ) );
		if ( ! in_array( $state, self::STATES, true ) ) {
			throw new Error( 'invalid', 'An idea is yes, later or no (new takes a choice back).', 400 );
		}
		$note = trim( $note );
		return Db::transaction( function () use ( $actor, $project_key, $number, $state, $note ) {
			$project = Projects::row( $actor, $project_key );
			if ( ! Projects::owns( $actor, (int) $project['id'] ) ) {
				throw new Error( 'forbidden', "Only the person who made {$project['pkey']} (or the owner) and their agents sort its ideas.", 403 );
			}
			$row = self::row( (int) $project['id'], $project['pkey'], $number, true );
			if ( self::REMOVED === $row['state'] ) {
				throw new Error( 'wrong_status', "Idea $number was removed from the bank: restore it first.", 409 );
			}
			// Later (again, too) goes to the back of the later ones: put_off counts up within the project.
			if ( $row['state'] !== $state || (string) $row['note'] !== $note || 'later' === $state ) {
				$now = Db::now();
				Db::update( 'ideas', array(
					'put_off'          => 'later' === $state ? 1 + (int) Db::value( 'SELECT COALESCE(MAX(put_off), 0) FROM {ideas} WHERE project_id = %d', $project['id'] ) : null,
					'state'            => $state,
					'note'             => '' === $note ? null : $note,
					'decided_by_user'  => 'new' === $state ? null : $actor->user_id,
					'decided_by_agent' => 'new' === $state ? '' : $actor->agent,
					'decided_at'       => 'new' === $state ? null : $now,
					'updated_at'       => $now,
				), array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $project['id'], 'idea', (int) $row['id'], array( 'state' => array( $row['state'], $state ) ), false, '' === $note ? null : $note );
			}
			if ( 'yes' === $state && ! ( $row['story_id'] && Db::value( 'SELECT id FROM {stories} WHERE id = %d', $row['story_id'] ) ) ) {
				self::to_story( $actor, $project, array( 'note' => $note ) + $row );
			}
			return self::get( $actor, $project['pkey'], $number );
		} );
	}

	/**
	 * The Inbox story a Yes makes (DSP-156): the idea's title; its text, the person's note word for word and where the
	 * idea came from as the body; in the epic whose title is the idea's group (ignoring case; an open one first), or the
	 * standing epic when none is. Triage sizes it like any report. The idea keeps the story's id.
	 */
	private static function to_story( Actor $actor, array $project, array $idea ): void {
		$pid  = (int) $project['id'];
		// The tables' collation already ignores case and trailing spaces; LOWER and TRIM keep the match so under any.
		$epic = '' === $idea['grp'] ? null : Db::value(
			"SELECT number FROM {stories} WHERE project_id = %d AND type = 'epic' AND status <> 'wontdo' AND LOWER(TRIM(title)) = LOWER(%s) ORDER BY status = 'done', number LIMIT 1",
			$pid,
			trim( $idea['grp'] )
		);
		$epic = $epic ?? ( $project['standing_epic_id'] ? Db::value( 'SELECT number FROM {stories} WHERE id = %d', $project['standing_epic_id'] ) : null );
		$name = Stories::user_name( $actor->user_id ) ?? $actor->agent;
		$body = array_filter( array(
			$idea['body'],
			'' === (string) $idea['note'] ? null : "$name's note, saying yes to it:\n\n" . $idea['note'],
			'From: ' . ( '' !== $idea['source'] ? $idea['source'] . ', ' : '' ) . "idea {$idea['number']} on the Ideas page.",
		), fn( $part ) => null !== $part && '' !== $part );
		$story = Stories::add( $actor, $project['pkey'], $idea['title'], implode( "\n\n", $body ), 'story', null === $epic ? null : "{$project['pkey']}-$epic" );
		Db::update( 'ideas', array( 'story_id' => Stories::row( $actor, $story['key'] )['id'] ), array( 'id' => $idea['id'] ) );
	}

	/**
	 * Whether nobody has touched the story a Yes made since (DSP-156): still in the Inbox, nothing in its history after
	 * the Yes, and nothing pointing at it (a comment, a note, a question, a link, a file, time or tokens).
	 */
	private static function untouched( int $story_id, int $mark ): bool {
		$story = Db::row( 'SELECT status FROM {stories} WHERE id = %d', $story_id );
		if ( ! $story || 'inbox' !== $story['status'] ) {
			return false;
		}
		if ( Db::value( "SELECT 1 FROM {history} WHERE object_type = 'story' AND object_id = %d AND id > %d LIMIT 1", $story_id, $mark ) ) {
			return false;
		}
		foreach ( array( 'notes', 'questions', 'tokens', 'attachments', 'reviews', 'test_runs', 'known_versions', 'links' ) as $t ) {
			if ( Db::value( "SELECT 1 FROM {{$t}} WHERE story_id = %d LIMIT 1", $story_id ) ) {
				return false;
			}
		}
		return ! Db::value( "SELECT 1 FROM {entries} WHERE story_id = %d LIMIT 1", $story_id )
			&& ! Db::value( 'SELECT 1 FROM {links} WHERE target_story_id = %d LIMIT 1', $story_id )
			&& ! Db::value( 'SELECT 1 FROM {stories} WHERE parent_id = %d LIMIT 1', $story_id );
	}

	/** Takes back the story a Yes made: the story and its own history go, and its epic settles as before it. */
	private static function take_back( Actor $actor, int $story_id ): void {
		$parent = Db::value( 'SELECT parent_id FROM {stories} WHERE id = %d', $story_id );
		Db::delete( 'history', array( 'object_type' => 'story', 'object_id' => $story_id ) );
		Db::delete( 'stories', array( 'id' => $story_id ) );
		Epics::settle( $actor, $parent ? (int) $parent : null );
	}

	/** Where a person's sorting stands, per project: the group they chose, and their last choice, to undo it. */
	const PLACE = 'dispatch_ideas_place';

	/**
	 * The Ideas page (DSP-155): the next idea to sort, in the person's chosen group (all when none), with how many are
	 * left; the groups with what is left in each; the counts by state; and the person's last choice, which can be undone.
	 * New ideas come in number order, then the later ones, the longest put off first, so one put off again goes to the
	 * back. The place lives on the server: what is decided is in the table, the group and the last choice in the
	 * person's own settings, so it is the same on a phone and a computer.
	 */
	public static function page( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'see ideas' );
		$project = Projects::row( $actor, $project_key );
		$pid     = (int) $project['id'];
		$place   = self::place( $actor, $pid );
		$groups  = array_map(
			fn( $r ) => array( 'name' => $r['grp'], 'left' => (int) $r['left_n'], 'total' => (int) $r['n'] ),
			Db::rows( "SELECT grp, COUNT(*) n, SUM(state IN ('new','later')) left_n FROM {ideas} WHERE project_id = %d AND state <> 'removed' GROUP BY grp ORDER BY grp", $pid )
		);
		$group = $place['group'];
		if ( '' !== $group && ! in_array( $group, array_column( $groups, 'name' ), true ) ) {
			$group = ''; // the group is gone: back to all of them
		}
		$in   = '' === $group ? '' : ' AND grp = %s';
		$args = '' === $group ? array( $pid ) : array( $pid, $group );
		$next = Db::row( "SELECT * FROM {ideas} WHERE project_id = %d AND state IN ('new','later')$in ORDER BY state = 'later', put_off, number LIMIT 1", ...$args );
		$left = (int) Db::value( "SELECT COUNT(*) FROM {ideas} WHERE project_id = %d AND state IN ('new','later')$in", ...$args );
		$last = $place['last'];
		if ( $last ) {
			$row  = Db::row( 'SELECT number, title, state FROM {ideas} WHERE project_id = %d AND number = %d', $pid, (int) $last['number'] );
			$last = $row ? array( 'number' => (int) $row['number'], 'title' => $row['title'], 'state' => $row['state'] ) : null;
		}
		return array(
			'project'  => $project['pkey'],
			'group'    => $group,
			'groups'   => $groups,
			'idea'     => $next ? self::shape( $next, $project['pkey'] ) : null,
			'left'     => $left,
			'last'     => $last,
			'can_sort' => Projects::owns( $actor, $pid ),
		) + self::counts( $pid );
	}

	/** A choice from the Ideas page: decide() for the idea shown, kept as the person's last choice so it can be undone. */
	public static function choose( Actor $actor, string $project_key, int $number, string $state, string $note = '' ): array {
		if ( 'new' === strtolower( trim( $state ) ) ) {
			throw new Error( 'invalid', 'Choose yes, later or no; undo takes the last choice back.', 400 );
		}
		return Db::transaction( function () use ( $actor, $project_key, $number, $state, $note ) {
			$project = Projects::row( $actor, $project_key );
			$before  = self::row( (int) $project['id'], $project['pkey'], $number );
			$idea    = self::decide( $actor, $project_key, $number, $state, $note );
			$place   = self::place( $actor, (int) $project['id'] );
			$place['last'] = array_intersect_key( $before, array_flip( array( 'number', 'state', 'note', 'decided_by_user', 'decided_by_agent', 'decided_at', 'put_off' ) ) );
			$made = Db::value( 'SELECT story_id FROM {ideas} WHERE id = %d', $before['id'] );
			if ( $made && (int) $made !== (int) $before['story_id'] ) {
				// The story this Yes made, and the newest history row then: anything after it means someone touched it.
				$place['last']['made'] = array( 'story_id' => (int) $made, 'mark' => (int) Db::value( 'SELECT MAX(id) FROM {history}' ) );
			}
			self::keep( $actor, (int) $project['id'], $place );
			return $idea;
		} );
	}

	/**
	 * Takes the person's last choice back: the idea returns to just what it was before it (its state, note and who
	 * decided when), so it is offered next again. One choice back; then there is nothing left to undo.
	 */
	public static function undo( Actor $actor, string $project_key ): array {
		$actor->must( Roles::WRITE, 'sort ideas' );
		return Db::transaction( function () use ( $actor, $project_key ) {
			$project = Projects::row( $actor, $project_key );
			$pid     = (int) $project['id'];
			if ( ! Projects::owns( $actor, $pid ) ) {
				throw new Error( 'forbidden', "Only the person who made {$project['pkey']} (or the owner) and their agents sort its ideas.", 403 );
			}
			$place = self::place( $actor, $pid );
			$last  = $place['last'];
			if ( ! $last ) {
				throw new Error( 'invalid', 'There is no choice to undo.', 409 );
			}
			$row  = self::row( $pid, $project['pkey'], (int) $last['number'], true );
			$made = $last['made'] ?? null;
			if ( $made ) {
				$skey = $project['pkey'] . '-' . Db::value( 'SELECT number FROM {stories} WHERE id = %d', $made['story_id'] );
				if ( Db::value( 'SELECT id FROM {stories} WHERE id = %d', $made['story_id'] ) && ! self::untouched( (int) $made['story_id'], (int) $made['mark'] ) ) {
					throw new Error( 'wrong_status', "$skey, which this Yes made, has been worked on since, so the Yes stands. Close $skey if it isn't wanted.", 409 );
				}
				self::take_back( $actor, (int) $made['story_id'] );
			}
			Db::update( 'ideas', array(
				'story_id'         => $made ? null : $row['story_id'],
				'state'            => $last['state'],
				'note'             => $last['note'],
				'decided_by_user'  => $last['decided_by_user'],
				'decided_by_agent' => (string) $last['decided_by_agent'],
				'decided_at'       => $last['decided_at'],
				'put_off'          => $last['put_off'] ?? null,
				'updated_at'       => Db::now(),
			), array( 'id' => $row['id'] ) );
			History::record( $actor, $pid, 'idea', (int) $row['id'], array( 'state' => array( $row['state'], $last['state'] ) ), false, 'Undone: the last choice taken back.' );
			$place['last'] = null;
			self::keep( $actor, $pid, $place );
			return self::get( $actor, $project['pkey'], (int) $last['number'] );
		} );
	}

	/** The group the person sorts from now on ("" for all), kept for their next visit. */
	public static function set_group( Actor $actor, string $project_key, string $group ): void {
		$actor->must( Roles::READ, 'see ideas' );
		$project = Projects::row( $actor, $project_key );
		$place   = self::place( $actor, (int) $project['id'] );
		$place['group'] = trim( $group );
		self::keep( $actor, (int) $project['id'], $place );
	}

	/** @return array{group: string, last: ?array} */
	private static function place( Actor $actor, int $project_id ): array {
		$all = get_user_meta( $actor->user_id, self::PLACE, true );
		$one = is_array( $all ) ? ( $all[ $project_id ] ?? array() ) : array();
		return array( 'group' => (string) ( $one['group'] ?? '' ), 'last' => is_array( $one['last'] ?? null ) ? $one['last'] : null );
	}

	private static function keep( Actor $actor, int $project_id, array $place ): void {
		$all                = get_user_meta( $actor->user_id, self::PLACE, true );
		$all                = is_array( $all ) ? $all : array();
		$all[ $project_id ] = $place;
		update_user_meta( $actor->user_id, self::PLACE, $all );
	}

	/** How many ideas a project has, and how many are left to sort (new and later), for the link on its board. */
	public static function summary( Actor $actor, string $project_key ): array {
		$actor->must( Roles::READ, 'see ideas' );
		$c = self::counts( (int) Projects::row( $actor, $project_key )['id'] );
		return array( 'ideas' => $c['ideas'], 'left' => $c['by_state']['new'] + $c['by_state']['later'] );
	}

	/** The list view's filter for ideas with no group, apart from "" (every group). */
	const NO_GROUP = '(no group)';

	/**
	 * Every idea to read (DSP-161), in number order, with the page's groups and counts: one group ("" for all,
	 * NO_GROUP for the ideas with none) and one state ("" for all but the removed; REMOVED for those alone). A filter
	 * that matches nothing known falls back to all, so an old link still shows something. With $limit, only that many
	 * from $offset (DSP-215); total is how many match the filters.
	 */
	public static function list( Actor $actor, string $project_key, string $group = '', string $state = '', int $offset = 0, int $limit = 0 ): array {
		$actor->must( Roles::READ, 'see ideas' );
		$project = Projects::row( $actor, $project_key );
		$pid     = (int) $project['id'];
		$groups  = array_map(
			fn( $r ) => array( 'name' => $r['grp'], 'total' => (int) $r['n'] ),
			Db::rows( "SELECT grp, COUNT(*) n FROM {ideas} WHERE project_id = %d AND state <> 'removed' GROUP BY grp ORDER BY grp", $pid )
		);
		$group = trim( $group );
		$names = array_column( $groups, 'name' );
		// null: every group. A group's own name wins over NO_GROUP; '' is the ideas with no group.
		$grp   = '' !== $group && in_array( $group, $names, true ) ? $group : ( self::NO_GROUP === $group && in_array( '', $names, true ) ? '' : null );
		$state = in_array( strtolower( trim( $state ) ), array_merge( self::STATES, array( self::REMOVED ) ), true ) ? strtolower( trim( $state ) ) : '';
		$where = 'i.project_id = %d' . ( null === $grp ? '' : ' AND i.grp = %s' ) . ( '' === $state ? " AND i.state <> 'removed'" : ' AND i.state = %s' );
		$args  = array_merge( array( $pid ), null === $grp ? array() : array( $grp ), '' === $state ? array() : array( $state ) );
		$offset = max( 0, $offset );
		$page   = $limit > 0 ? sprintf( ' LIMIT %d OFFSET %d', $limit, $offset ) : '';
		$rows   = Db::rows( "SELECT i.*, s.number story_number FROM {ideas} i LEFT JOIN {stories} s ON s.id = i.story_id WHERE $where ORDER BY i.number$page", ...$args );
		$total  = $limit > 0 ? (int) Db::value( "SELECT COUNT(*) FROM {ideas} i WHERE $where", ...$args ) : count( $rows );
		return array(
			'project' => $project['pkey'],
			'group'   => null === $grp ? '' : ( '' === $grp ? self::NO_GROUP : $grp ),
			'state'   => $state,
			'groups'  => $groups,
			'list'    => array_map( fn( $r ) => self::shape( $r, $project['pkey'] ), $rows ),
			'offset'  => $limit > 0 ? $offset : 0,
			'total'   => $total,
		) + self::counts( $pid );
	}

	/**
	 * How many ideas are left to sort (new and later) in each of these projects, by key, for the Projects page
	 * (DSP-162); a project with none is 0. The keys come from a list the person may see, so nothing more is checked.
	 */
	public static function left_for( array $keys ): array {
		$out = array_fill_keys( $keys, 0 );
		if ( ! $keys ) {
			return $out;
		}
		$in = implode( ',', array_fill( 0, count( $keys ), '%s' ) );
		foreach ( Db::rows( "SELECT p.pkey, COUNT(i.id) n FROM {projects} p JOIN {ideas} i ON i.project_id = p.id AND i.state IN ('new','later') WHERE p.pkey IN ($in) GROUP BY p.pkey", ...array_values( $keys ) ) as $r ) {
			$out[ $r['pkey'] ] = (int) $r['n'];
		}
		return $out;
	}

	/** One idea, by its number in the project. */
	public static function get( Actor $actor, string $project_key, int $number ): array {
		$actor->must( Roles::READ, 'see ideas' );
		$project = Projects::row( $actor, $project_key );
		return self::shape( self::row( (int) $project['id'], $project['pkey'], $number ), $project['pkey'] );
	}

	/** How many ideas the project has, in all and by state; removed ones apart, and only when there are some. */
	public static function counts( int $project_id ): array {
		$by      = array_fill_keys( self::STATES, 0 );
		$removed = 0;
		foreach ( Db::rows( 'SELECT state, COUNT(*) n FROM {ideas} WHERE project_id = %d GROUP BY state', $project_id ) as $r ) {
			if ( self::REMOVED === $r['state'] ) {
				$removed = (int) $r['n'];
			} else {
				$by[ $r['state'] ] = (int) $r['n'];
			}
		}
		return array( 'ideas' => array_sum( $by ), 'by_state' => $by ) + ( $removed ? array( 'removed_count' => $removed ) : array() );
	}

	private static function row( int $project_id, string $pkey, int $number, bool $lock = false ): array {
		$row = Db::row( 'SELECT * FROM {ideas} WHERE project_id = %d AND number = %d' . ( $lock ? ' FOR UPDATE' : '' ), $project_id, $number );
		if ( ! $row ) {
			throw new Error( 'not_found', "$pkey has no idea $number.", 404 );
		}
		return $row;
	}

	public static function shape( array $r, string $pkey ): array {
		// The list view joins the story's number in (story_number), rather than a query per idea.
		$story = array_key_exists( 'story_number', $r ) ? $r['story_number'] : ( $r['story_id'] ? Db::value( 'SELECT number FROM {stories} WHERE id = %d', $r['story_id'] ) : null );
		return array(
			'number'     => (int) $r['number'],
			'title'      => $r['title'],
			'body'       => $r['body'],
			'group'      => $r['grp'],
			'source'     => $r['source'],
			'state'      => $r['state'],
			'note'       => $r['note'],
			'decided_by' => null === $r['decided_at'] ? null : array( 'user' => Stories::user_name( (int) $r['decided_by_user'] ), 'agent' => $r['decided_by_agent'] ),
			'decided_at' => Projects::iso( $r['decided_at'] ),
			'story'      => null === $story ? null : "$pkey-$story",
			'added_by'   => array( 'user' => Stories::user_name( (int) $r['created_by_user'] ), 'agent' => $r['created_by_agent'] ),
			'added_at'   => Projects::iso( $r['created_at'] ),
		);
	}
}
