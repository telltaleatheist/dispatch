<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\History;
use Dispatch\Roles;
use Dispatch\Time;
use Dispatch\Workflow as Statuses;

/**
 * Checking out and in, and moves: the workflow rules.
 *
 * Agents check a story out while they work on it and check it in when they stop (owner, 2026-11-30). Only the time
 * a story is checked out (Active) counts as working time, so the measured time the forecasts rest on stays clean.
 *
 *   Inbox -> Ready      triage (Estimates::triage), not move
 *   Ready -> Active     check_out: the story is held by the agent's user and name, and its clock runs; one story
 *                       checked out per agent
 *   Active -> Review    check_in done (or move), by the holder, after logging work since the claim
 *   Active -> Paused    check_in pause: still the holder's, clock stopped; check_out resumes it
 *   Active/Paused -> Ready   check_in hand_back, with a note: anyone can take it
 *   Review -> Done      by the holder, with a note saying what it checked, and the story is marked self-reviewed;
 *                       or, where the project has review by another agent on (DSP-127), only by a different agent
 *   Review -> Paused    sent back, with a note; the holder checks it out again to rework it
 *   open -> Blocked     with the reason; Blocked -> Ready (claim let go), or check_out by the holder
 *   open -> Won't do    with the reason
 *   Done/Won't do -> Ready   reopened, with a note
 *   A story checked out with no activity for STALE_HOURS is paused automatically, its time counted only up to the
 *   last activity and marked uncertain.
 *
 * The owner can pass override with a note to get past any refused rule; the history marks it.
 */
final class Workflow {

	const MOVES = array(
		'inbox'   => array( 'blocked', 'wontdo' ),
		'ready'   => array( 'blocked', 'wontdo' ),
		'active'  => array( 'review', 'paused', 'blocked', 'wontdo' ),
		'paused'  => array( 'review', 'blocked', 'wontdo' ),
		'review'  => array( 'done', 'paused', 'blocked', 'wontdo' ),
		'blocked' => array( 'ready', 'done', 'wontdo' ), // to Done: the owner or lead, for finished work (DSP-189)
		'done'    => array( 'ready' ),
		'wontdo'  => array( 'ready' ),
	);

	/** Hours without activity before a checked-out story is paused automatically (the brief's default). */
	const STALE_HOURS = 4;

	/** How a story is checked in. */
	const CHECK_IN = array( 'done', 'pause', 'hand_back' );

	/**
	 * Check out: starts work and its clock. A Ready story is claimed; one you paused (or that is Blocked or was sent
	 * back from Review) is resumed. A story you already have checked out is left as it is.
	 */
	public static function check_out( Actor $actor, string $key, bool $override = false, string $note = '' ): array {
		$actor->must( Roles::WRITE, 'check out stories' );
		Reviews::close_mine( $actor, 'next work' ); // DSP-119: an open review stops at the agent's next piece of work
		if ( 'ready' === Stories::row( $actor, $key )['status'] ) {
			return self::claim( $actor, $key, $override, $note );
		}
		self::check_override( $actor, $override, $note, $key );

		return Db::transaction( function () use ( $actor, $key, $override, $note ) {
			$row  = Stories::row( $actor, $key, true );
			$name = self::key( $row );
			if ( 'ready' === $row['status'] ) { // taken back to Ready since the look above
				return self::claim( $actor, $key, $override, $note );
			}
			if ( 'active' === $row['status'] && self::holds( $actor, $row ) ) {
				return Stories::get( $actor, $key );
			}
			if ( $row['claimed_by_agent'] && ! self::acts_for( $actor, $row ) && in_array( $row['status'], array( 'active', 'paused', 'blocked', 'review' ), true ) ) {
				self::refuse( $override, 'claimed', "$name is held by " . self::holder( $row ) . '.' . self::who_else( $row ) );
			}
			if ( ! in_array( $row['status'], array( 'paused', 'blocked' ), true ) ) {
				$why = 'inbox' === $row['status'] ? "$name is still in Inbox: triage it first." : "$name is in " . Statuses::LABELS[ $row['status'] ] . '; only Ready stories, or your own Paused or Blocked ones, can be checked out.';
				throw new Error( 'wrong_status', $why, 409 );
			}
			if ( ! self::acts_for( $actor, $row ) ) {
				self::refuse( $override, 'claimed', "$name is " . ( $row['claimed_by_agent'] ? 'held by ' . self::holder( $row ) . '; only they check it out again' : 'not held by anyone' ) . '.' . self::who_else( $row ) );
			}
			self::one_at_a_time( $actor, $row, $override );
			$from = $row['status'];
			// A session picking up what its helper left (DSP-239) takes the story over: it is the session's from here.
			$takes = ! self::holds( $actor, $row ) && self::acts_for( $actor, $row ) ? array( 'claimed_by_agent' => $actor->agent ) : array();
			self::save( $actor, $row, array( 'status' => 'active', 'last_activity_at' => Db::now() ) + $takes, $override, $note );
			Entries::write( $actor, (int) $row['id'], 'status', 'Checked out again: ' . Statuses::LABELS[ $from ] . ' to Active.' . ( $takes ? " Taken over from its helper {$row['claimed_by_agent']}." : '' ) . self::suffix( $note ) );
			return Stories::get( $actor, $key );
		} );
	}

	/** The reason a quick job's estimate gives. */
	const QUICK_REASON = 'A quick job, started with quick_job: a small ask from the person in the conversation.';

	/**
	 * A quick job (DSP-89): a quick ask from the person in the conversation, added, triaged at 1 point with high
	 * confidence into $epic (or the project's standing epic) and checked out to the caller, in one transaction. The
	 * body records the person's words; it is the title when none is given. Refused as add_story, triage and check_out
	 * are (a read-only key, a story already checked out, an epic that isn't one), and then nothing is saved.
	 */
	public static function quick_job( Actor $actor, string $project, string $title, ?string $epic = null, string $body = '' ): array {
		$actor->must( Roles::WRITE, 'start quick jobs' );
		$body = '' === trim( $body ) ? trim( $title ) : $body;

		return Db::transaction( function () use ( $actor, $project, $title, $epic, $body ) {
			if ( null === $epic || '' === trim( $epic ) ) {
				$row  = Projects::row( $actor, $project );
				$id   = Projects::standing_epic( $actor, (int) $row['id'] );
				$epic = $row['pkey'] . '-' . Db::value( 'SELECT number FROM {stories} WHERE id = %d', $id );
			}
			$story = Stories::add( $actor, $project, $title, $body, 'story', $epic );
			Estimates::triage( $actor, $story['key'], 'story', $body, '1', 'high', self::QUICK_REASON );
			return self::check_out( $actor, $story['key'] );
		} );
	}

	/**
	 * Check in: stops the clock, with a note on where things stand (kept as a work log). done sends it to Review;
	 * pause keeps it yours; hand_back returns it to Ready for anyone. The owner can check in another's story with
	 * override (an agent that went away).
	 */
	public static function check_in( Actor $actor, string $key, string $how, string $note, bool $override = false ): array {
		$actor->must( Roles::WRITE, 'check in stories' );
		$how = str_replace( array( ' ', '-' ), '_', strtolower( trim( $how ) ) );
		if ( 'review' === $how ) { // closes the agent's review stretch (DSP-119); the story itself doesn't move
			return Reviews::close( $actor, $key, self::need_note( $note, 'Say what the review found.' ) );
		}
		if ( ! in_array( $how, self::CHECK_IN, true ) ) {
			throw new Error( 'invalid', "Check in as done (finished: it goes to Review), pause (you'll come back to it) or hand_back (someone else should carry on: back to Ready).", 400 );
		}
		$note = self::need_note( $note, "Say where things stand: what's done, what's left, and what the next one to touch it needs to know." );
		if ( $override ) {
			self::check_override( $actor, $override, $note, $key );
		}

		return Db::transaction( function () use ( $actor, $key, $how, $note, $override ) {
			$row  = Stories::row( $actor, $key, true );
			$name = self::key( $row );
			if ( ! in_array( $row['status'], array( 'active', 'paused' ), true ) || ! $row['claimed_by_agent'] ) {
				throw new Error( 'not_checked_out', "$name isn't checked out (it's in " . Statuses::LABELS[ $row['status'] ] . '), so there is nothing to check in.', 409 );
			}
			// The project's owner on the website checks in a story left by an agent that went away (DSP-239), as an
			// override would: no box to tick, and the history marks it.
			$owner_web = Actor::FROM_BROWSER === $actor->name_from && Projects::owns( $actor, (int) $row['project_id'] );
			if ( ! self::acts_for( $actor, $row ) && ! ( ( $override || $owner_web ) && Projects::owns( $actor, (int) $row['project_id'] ) ) ) {
				throw new Error( 'claimed', "$name is held by " . self::holder( $row ) . '; only they check it in.' . self::who_else( $row ), 409 );
			}
			Entries::write( $actor, (int) $row['id'], 'work', $note );
			$from  = $row['status'];
			$other = ! self::acts_for( $actor, $row );
			switch ( $how ) {
				case 'done':
					self::save( $actor, $row, array( 'status' => 'review', 'last_activity_at' => Db::now() ) + self::reviewer( $row ), $other, $note );
					Entries::write( $actor, (int) $row['id'], 'status', 'Checked in, done: ' . Statuses::LABELS[ $from ] . ' to Review.' );
					break;
				case 'pause':
					if ( 'paused' !== $from ) {
						self::save( $actor, $row, array( 'status' => 'paused' ), $other, $note );
						Entries::write( $actor, (int) $row['id'], 'status', 'Checked in, paused: Active to Paused. Still held by ' . $row['claimed_by_agent'] . '.' );
					}
					break;
				case 'hand_back':
					self::save( $actor, $row, self::cleared() + array( 'status' => 'ready' ), $other, $note );
					Entries::write( $actor, (int) $row['id'], 'status', 'Checked in, handed back: ' . Statuses::LABELS[ $from ] . ' to Ready.' );
					break;
			}
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * Closes a story finished outside Dispatch (before the tools existed, or by hand): straight to Done with the note,
	 * no working time recorded, and calibration leaves it out. Owner (and the owner's agents, such as the lead) only.
	 */
	public static function complete_untimed( Actor $actor, string $key, string $note ): array {
		$actor->must( Roles::WRITE, 'close stories' );
		if ( ! Projects::owns( $actor, (int) Stories::row( $actor, $key )['project_id'] ) ) {
			throw new Error( 'forbidden', 'Only the project\'s owner (or its lead, with the owner\'s key) closes a story as done outside Dispatch.', 403 );
		}
		$note = self::need_note( $note, 'Say what was done, where, and how it was checked, since Dispatch has no record of the work.' );

		return Db::transaction( function () use ( $actor, $key, $note ) {
			$row  = Stories::row( $actor, $key, true );
			$name = self::key( $row );
			if ( in_array( $row['status'], array( 'done', 'wontdo' ), true ) ) {
				throw new Error( 'wrong_status', "$name is already closed.", 409 );
			}
			if ( 'epic' === $row['type'] ) {
				throw new Error( 'epic', "$name is an epic: it is done when its pieces are.", 409 );
			}
			$from = $row['status'];
			$set  = self::cleared() + array( 'status' => 'done', 'closed_at' => Db::now(), 'untimed' => 1, 'active_since' => null, 'needs_owner' => 0 );
			$changes = array();
			foreach ( $set as $f => $v ) {
				if ( (string) $row[ $f ] !== (string) $v || ( null === $row[ $f ] ) !== ( null === $v ) ) {
					$changes[ $f ] = array( $row[ $f ], $v );
				}
			}
			Db::update( 'stories', $set + array( 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
			History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], $changes, false, $note );
			Questions::withdraw_for_story( $actor, (int) $row['id'] );
			Epics::piece_moved( $actor, $row, $from, 'done' ); // DSP-141
			Entries::write( $actor, (int) $row['id'], 'review', 'Done outside Dispatch: ' . Statuses::LABELS[ $from ] . ' to Done. ' . $note . ' No working time is recorded, and calibration leaves it out.' );
			Links::finished( $actor, (int) $row['id'], $name );
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * Pauses every story checked out with no activity for STALE_HOURS (hourly, on cron). The working time counts only
	 * up to the last activity, and the story is marked as having an uncertain time.
	 */
	public static function pause_stale(): int {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - self::STALE_HOURS * 3600 );
		$n      = 0;
		foreach ( Db::rows( "SELECT id FROM {stories} WHERE status = 'active' AND last_activity_at < %s", $cutoff ) as $r ) {
			$n += (int) Db::transaction( function () use ( $r, $cutoff ) {
				$row = Db::row( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.id = %d FOR UPDATE', $r['id'] );
				if ( ! $row || 'active' !== $row['status'] || $row['last_activity_at'] >= $cutoff ) {
					return false;
				}
				$actor = new Actor( (int) $row['claimed_by_user'], 'dispatch' );
				$until = max( strtotime( $row['last_activity_at'] . ' UTC' ), strtotime( ( $row['active_since'] ?? $row['last_activity_at'] ) . ' UTC' ) );
				$spent = $row['active_since'] ? self::held( $row, strtotime( $row['active_since'] . ' UTC' ), $until ) : 0;
				$set   = array( 'status' => 'paused', 'active_since' => null, 'active_seconds' => (int) $row['active_seconds'] + $spent, 'time_uncertain' => 1 );
				$changes = array();
				foreach ( $set as $f => $v ) {
					$changes[ $f ] = array( $row[ $f ], $v );
				}
				Db::update( 'stories', $set + array( 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], $changes, false, 'No activity for ' . self::STALE_HOURS . ' hours.' );
				Entries::write( $actor, (int) $row['id'], 'status', 'Paused automatically: no activity since ' . Time::short( $row['last_activity_at'] ) . ' (' . self::STALE_HOURS . ' hours). The working time counts up to that last activity and is marked uncertain. ' . $row['claimed_by_agent'] . ' checks it out again to carry on.' );
				return true;
			} );
		}
		return $n;
	}

	/** A gap longer than this between a held story's last activity and a new session is time nobody worked on it. */
	const RESUME_GAP = 900;

	/**
	 * The agent is working (DSP-132), as the Dispatch hook sees it: an edit, the end of a session, or the start of one.
	 * The clock follows the claim and this activity, not whether the agent remembered to check out again. Every Active
	 * story the agent holds (in $project_key, or every project when '') has its last activity brought up to now, so it
	 * isn't paused as quiet while the work goes on.
	 *
	 * $start: a session is starting. A held Active story whose last activity is more than RESUME_GAP ago had nobody on it
	 * since then: its stretch ends at that last activity and a new one starts now, both written into its history (Active
	 * to Paused at the last activity, back to Active now), so the gap counts as nobody's time, not as uncertain. A held
	 * story that is paused stays paused. Answers the keys of each, and a line for each for the session's briefing.
	 */
	public static function activity( Actor $actor, bool $start = false, string $project_key = '' ): array {
		$actor->must( Roles::WRITE, 'record activity' );
		$rows = Db::rows(
			"SELECT s.id, s.status, p.pkey, s.number FROM {stories} s JOIN {projects} p ON p.id = s.project_id
				WHERE s.claimed_by_user = %d AND s.claimed_by_agent = %s AND s.status IN ('active', 'paused')" . ( '' !== $project_key ? ' AND p.pkey = %s' : '' ) . ' ORDER BY s.number',
			...( '' !== $project_key ? array( $actor->user_id, $actor->agent, strtoupper( trim( $project_key ) ) ) : array( $actor->user_id, $actor->agent ) )
		);
		$out = array( 'resumed' => array(), 'paused' => array(), 'lines' => array() );
		foreach ( $rows as $r ) {
			$key = $r['pkey'] . '-' . $r['number'];
			if ( 'paused' === $r['status'] ) {
				if ( $start ) {
					$out['paused'][] = $key;
					$out['lines'][]  = "You hold $key, paused: its clock is stopped until you check it out again (check_out $key), or check it in done or hand_back if it's finished.";
				}
				continue;
			}
			Db::transaction( function () use ( $actor, $r, $start ) {
				$row = Db::row( 'SELECT * FROM {stories} WHERE id = %d FOR UPDATE', $r['id'] );
				if ( ! $row || 'active' !== $row['status'] ) {
					return;
				}
				$now  = time();
				$last = $row['last_activity_at'] ? strtotime( $row['last_activity_at'] . ' UTC' ) : $now;
				$set  = array( 'last_activity_at' => gmdate( 'Y-m-d H:i:s', $now ) );
				if ( $start && $now - $last > self::RESUME_GAP && $row['active_since'] ) {
					$since                 = strtotime( $row['active_since'] . ' UTC' );
					$set['active_seconds'] = (int) $row['active_seconds'] + self::held( $row, $since, $last );
					$set['active_since']   = gmdate( 'Y-m-d H:i:s', $now );
					foreach ( array( array( 'active', 'paused', $last, 'Its session ended: no activity after this until a new session took it up.' ), array( 'paused', 'active', $now, 'A new session of the agent holding it took it up: the clock resumed.' ) ) as [ $from, $to, $at, $note ] ) {
						Db::insert( 'history', array(
							'project_id'  => $row['project_id'],
							'object_type' => 'story',
							'object_id'   => $row['id'],
							'field'       => 'status',
							'old_value'   => $from,
							'new_value'   => $to,
							'user_id'     => $actor->user_id,
							'agent'       => $actor->agent,
							'override'    => 0,
							'note'        => $note,
							'created_at'  => gmdate( 'Y-m-d H:i:s', max( $since, $at ) ),
						) );
					}
					Entries::write( $actor, (int) $row['id'], 'status', 'Clock resumed in a new session. Nothing happened on it from ' . Time::short( $row['last_activity_at'] ) . ' until then, so that time isn\'t counted.' );
				}
				Db::update( 'stories', $set, array( 'id' => $row['id'] ) );
			} );
			$out['resumed'][] = $key;
			if ( $start ) {
				$out['lines'][] = "You still hold $key; clock resumed. Your work in this session counts toward it: check it in when you stop.";
			}
		}
		return $out;
	}

	/** Ready to Active, held by this actor (check_out on a Ready story). Claiming a story you already hold changes nothing. */
	public static function claim( Actor $actor, string $key, bool $override = false, string $note = '' ): array {
		$actor->must( Roles::WRITE, 'claim stories' );
		Reviews::close_mine( $actor, 'next work' );
		self::check_override( $actor, $override, $note, $key );

		return Db::transaction( function () use ( $actor, $key, $override, $note ) {
			$row  = Stories::row( $actor, $key, true );
			$name = self::key( $row );
			if ( self::holds( $actor, $row ) && 'active' === $row['status'] ) {
				return Stories::get( $actor, $key );
			}
			if ( $row['claimed_by_agent'] && ! self::holds( $actor, $row ) && ! in_array( $row['status'], array( 'done', 'wontdo' ), true ) ) {
				self::refuse( $override, 'claimed', "$name is held by " . self::holder( $row ) . '.' );
			}
			if ( self::assigned_elsewhere( $row, $actor ) ) {
				self::refuse( $override, 'assigned', "$name is assigned to {$row['assigned_agent']}: only that agent checks it out. The owner or lead frees it with assign(to: \"\"); take another story meanwhile." );
			}
			if ( 'epic' === $row['type'] ) {
				self::refuse( $override, 'epic', "$name is an epic: check out one of its pieces instead (check_out with next skips epics)." );
			}
			if ( 'ready' !== $row['status'] ) {
				$why = 'inbox' === $row['status']
					? "$name is still in Inbox: triage it first (a body, points, a confidence and a reason)."
					: "$name is in " . Statuses::LABELS[ $row['status'] ] . '; only Ready stories can be checked out.';
				self::refuse( $override, 'wrong_status', $why );
			}
			// It waits on a story that isn't finished (DSP-27): that one comes first.
			$waits = array_values( array_filter( Links::blockers( (int) $row['id'] ), fn( $b ) => $b['open'] ) );
			if ( $waits ) {
				self::refuse( $override, 'waits', "$name waits on " . implode( ', ', array_map( fn( $b ) => "{$b['key']} ({$b['title']}, " . Statuses::LABELS[ $b['status'] ] . ')', $waits ) ) . ': it can\'t be started until ' . ( 1 === count( $waits ) ? 'that one is' : 'those are' ) . ' finished. Take another story (check_out with next skips it).' );
			}
			// It waits on a download the owner hasn't fetched yet (DSP-159).
			$downloads = Questions::open_downloads( array( (int) $row['id'] ) )[ (int) $row['id'] ] ?? array();
			if ( $downloads ) {
				self::refuse( $override, 'waits', "$name waits on " . implode( ', ', $downloads ) . ': the owner hasn\'t downloaded it yet (the project\'s Downloads page). Take another story (check_out with next skips it).' );
			}
			self::one_at_a_time( $actor, $row, $override );

			$now = Db::now();
			self::save( $actor, $row, array(
				'status'           => 'active',
				'claimed_by_user'  => $actor->user_id,
				'claimed_by_agent' => $actor->agent,
				'claimed_at'       => $now,
				'last_activity_at' => $now,
			), $override, $note );
			Entries::write( $actor, (int) $row['id'], 'status', 'Checked out: ' . Statuses::LABELS[ $row['status'] ] . ' to Active.' . self::suffix( $note ) );
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * Hands a Ready story to one agent by name (DSP-28): it leads that agent's briefing, check_out with next takes it
	 * before anything else, and every other agent's check_out is refused until it is unassigned. The owner's (or the
	 * lead's, with the owner's key), like changing a story's type. The note goes on the timeline.
	 */
	public static function assign( Actor $actor, string $key, string $agent, string $note ): array {
		$actor->must( Roles::WRITE, 'assign stories' );
		if ( ! Projects::owns( $actor, (int) Stories::row( $actor, $key )['project_id'] ) ) {
			throw new Error( 'forbidden', 'Only the project\'s owner (or its lead, with the owner\'s key) hands a story to an agent.', 403 );
		}
		$agent = trim( preg_replace( '/\s+/u', ' ', $agent ) ?? '' );
		if ( '' === $agent || mb_strlen( $agent ) > Actor::MAX_LENGTH || preg_match( '/[\p{C}]/u', $agent ) ) {
			throw new Error( 'invalid', 'Name the agent as Dispatch knows it (whoami, or the board\'s Who\'s on what), like "app dev 2" or "dispatch lead / dev 1": up to ' . Actor::MAX_LENGTH . ' plain characters.', 400 );
		}
		$note = self::need_note( $note, 'Say in a sentence why this agent should take it.' );

		return Db::transaction( function () use ( $actor, $key, $agent, $note ) {
			$row  = Stories::row( $actor, $key, true );
			$name = self::key( $row );
			if ( 'epic' === $row['type'] ) {
				throw new Error( 'epic', "$name is an epic: assign its pieces instead.", 409 );
			}
			if ( 'review' === $row['status'] ) { // names its reviewer (DSP-33)
				if ( null !== $row['assigned_agent'] && 0 === strcmp( $row['assigned_agent'], $agent ) ) {
					return Stories::get( $actor, $key );
				}
				self::set_assignee( $actor, $row, $agent, $note );
				Entries::write( $actor, (int) $row['id'], 'status', "To be reviewed by $agent: only $agent or the owner moves it to Done. $note" );
				return Stories::get( $actor, $key );
			}
			if ( 'ready' !== $row['status'] ) {
				throw new Error( 'wrong_status', "$name is in " . Statuses::LABELS[ $row['status'] ] . '; only a Ready story is handed to an agent, or one in Review to its reviewer.', 409 );
			}
			if ( null !== $row['assigned_agent'] && 0 === strcmp( $row['assigned_agent'], $agent ) ) {
				return Stories::get( $actor, $key );
			}
			$was = $row['assigned_agent'] ? " (it was {$row['assigned_agent']}'s)" : '';
			self::set_assignee( $actor, $row, $agent, $note );
			Entries::write( $actor, (int) $row['id'], 'status', "Assigned to $agent$was: only $agent checks it out. $note" );
			return Stories::get( $actor, $key );
		} );
	}

	/** Takes the assignment off a story, so anyone may check it out again. The note goes on the timeline. */
	public static function unassign( Actor $actor, string $key, string $note ): array {
		$actor->must( Roles::WRITE, 'unassign stories' );
		if ( ! Projects::owns( $actor, (int) Stories::row( $actor, $key )['project_id'] ) ) {
			throw new Error( 'forbidden', 'Only the project\'s owner (or its lead, with the owner\'s key) takes a story off an agent.', 403 );
		}
		$note = self::need_note( $note, 'Say in a sentence why it is freed.' );

		return Db::transaction( function () use ( $actor, $key, $note ) {
			$row = Stories::row( $actor, $key, true );
			if ( null === $row['assigned_agent'] ) {
				return Stories::get( $actor, $key );
			}
			self::set_assignee( $actor, $row, null, $note );
			Entries::write( $actor, (int) $row['id'], 'status', "Unassigned from {$row['assigned_agent']}: anyone may check it out. $note" );
			return Stories::get( $actor, $key );
		} );
	}

	private static function set_assignee( Actor $actor, array $row, ?string $agent, string $note ): void {
		Db::update( 'stories', array( 'assigned_agent' => $agent, 'assigned_at' => $agent ? Db::now() : null, 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
		History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], array( 'assigned_agent' => array( $row['assigned_agent'], $agent ) ), false, $note );
	}

	/**
	 * Who reviews a story checked in done (DSP-33): a reviewer already named (someone other than its author, kept for a
	 * second round after it was sent back), else the agent that handed the story to its author with assign (the
	 * lead, usually), else nobody named, and anyone but the author reviews it.
	 */
	private static function reviewer_for( array $row ): ?string {
		$now    = $row['assigned_agent'];
		$author = (string) $row['claimed_by_agent'];
		if ( null === $now || '' === $now ) {
			return null;
		}
		if ( 0 !== strcasecmp( $now, $author ) ) {
			return $now;
		}
		$by = Db::value( "SELECT agent FROM {history} WHERE object_type = 'story' AND object_id = %d AND field = 'assigned_agent' AND new_value = %s ORDER BY id DESC LIMIT 1", $row['id'], $now );
		return null !== $by && '' !== $by && 0 !== strcasecmp( $by, $author ) ? $by : null;
	}

	/** The fields that name the reviewer of a story going to Review (DSP-33). */
	private static function reviewer( array $row ): array {
		$who = self::reviewer_for( $row );
		return array( 'assigned_agent' => $who, 'assigned_at' => $who ? ( $who === $row['assigned_agent'] ? $row['assigned_at'] : Db::now() ) : null );
	}

	/**
	 * Whether a story in Review is for another agent to review (DSP-33): its named reviewer isn't this actor nor its
	 * author. The owner on the website (not one of their agents) may move it anyway.
	 */
	private static function reviewer_elsewhere( array $row, Actor $actor ): bool {
		$to = (string) ( $row['assigned_agent'] ?? '' );
		if ( '' === $to || 0 === strcasecmp( $to, $actor->agent ) || 0 === strcasecmp( $to, (string) $row['claimed_by_agent'] ) ) {
			return false;
		}
		return ! ( $actor->is_owner() && \Dispatch\Actor::FROM_BROWSER === $actor->name_from );
	}

	/** Whether the story is assigned to an agent other than this one (names compared ignoring case, as MySQL does). */
	public static function assigned_elsewhere( array $row, Actor $actor ): bool {
		$to = (string) ( $row['assigned_agent'] ?? '' );
		return '' !== $to && mb_strtolower( $to ) !== mb_strtolower( $actor->agent );
	}

	/** One story checked out per agent at a time; paused ones don't count. */
	private static function one_at_a_time( Actor $actor, array $row, bool $override ): void {
		$held = Db::value(
			"SELECT CONCAT(p.pkey, '-', s.number) FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.claimed_by_user = %d AND s.claimed_by_agent = %s AND s.status = 'active' AND s.id <> %d LIMIT 1",
			$actor->user_id,
			$actor->agent,
			$row['id']
		);
		if ( $held ) {
			self::refuse( $override, 'one_claim', "You ({$actor->agent}) already have $held checked out. Check it in (done, pause or hand_back) before checking out another." );
		}
	}

	/**
	 * Moves a story to another status, by the rules above. $note is the reason or summary where one is needed (and
	 * the review entry on Review to Done).
	 */
	public static function move( Actor $actor, string $key, string $to, string $note = '', bool $override = false, array $waits_on = array() ): array {
		$actor->must( Roles::WRITE, 'move stories' );
		$to   = Statuses::clean_status( $to );
		$note = trim( $note );
		self::check_override( $actor, $override, $note, $key );

		return Db::transaction( function () use ( $actor, $key, $to, $note, $override, $waits_on ) {
			$row  = Stories::row( $actor, $key, true );
			$name = self::key( $row );
			$from = $row['status'];
			if ( $from === $to && 'blocked' === $to && $waits_on ) { // waits on more now
				Blocked::named( $actor, $row, $waits_on, $override );
				return Stories::get( $actor, $key );
			}
			if ( $from === $to ) {
				return Stories::get( $actor, $key );
			}
			if ( 'ready' === $to && 'inbox' === $from ) {
				throw new Error( 'use_triage', "$name goes from Inbox to Ready by triage: give it a body, points and a reason.", 409 );
			}
			if ( 'review' === $from && 'active' === $to ) {
				$to = 'paused'; // sent back: the holder checks it out again, so the wait doesn't count as work
			}
			if ( 'active' === $to ) {
				throw new Error( 'use_check_out', "Check $name out to work on it (check_out): that makes it yours and starts its clock.", 409 );
			}
			if ( 'ready' === $to && in_array( $from, array( 'active', 'paused' ), true ) ) {
				throw new Error( 'use_check_in', "Check $name in with hand_back to give it back to Ready (check_in), with a note on where it stands.", 409 );
			}
			if ( ! in_array( $to, self::MOVES[ $from ], true ) ) {
				$allowed = array_map( fn( $s ) => Statuses::LABELS[ $s ], self::MOVES[ $from ] );
				self::refuse( $override, 'bad_move', "$name can't go from " . Statuses::LABELS[ $from ] . ' to ' . Statuses::LABELS[ $to ] . '. From ' . Statuses::LABELS[ $from ] . ' it can go to: ' . implode( ', ', $allowed ) . '.' );
			}

			$set = array( 'status' => $to );
			switch ( $to ) {
				case 'review':
					if ( ! self::acts_for( $actor, $row ) ) {
						self::refuse( $override, 'claimed', "$name is " . ( $row['claimed_by_agent'] ? 'held by ' . self::holder( $row ) : 'not held by anyone' ) . '; only its holder checks it in as done.' . self::who_else( $row ) );
					}
					$since  = $row['claimed_at'] ?? $row['created_at'];
					$logged = Db::value( "SELECT COUNT(*) FROM {entries} WHERE story_id = %d AND kind = 'work' AND created_at >= %s", $row['id'], $since );
					if ( ! (int) $logged ) {
						self::refuse( $override, 'no_work_logged', "Log your work on $name first: what you did and what you checked. Then move it to Review (check_in done does both)." );
					}
					$set['last_activity_at'] = Db::now();
					$set += self::reviewer( $row );
					break;

				case 'done':
					if ( 'blocked' === $from ) { // DSP-189: finished while it waited
						if ( ! Projects::owns( $actor, (int) $row['project_id'] ) ) {
							self::refuse( $override, 'owner_only', "Only the project's owner or lead moves $name from Blocked to Done. Move it to Won't do, or back to Ready to finish it." );
						}
						self::need_note( $note, "Say how $name was finished while it waited." );
						$set += self::cleared();
						$set['closed_at'] = Db::now();
						break;
					}
					if ( 'review' === $from && self::reviewer_elsewhere( $row, $actor ) ) {
						self::refuse( $override, 'reviewer', "$name is for {$row['assigned_agent']} to review: only that agent or the owner moves it to Done. The owner or lead names another reviewer with assign." );
					}
					// Closing your own work (or your session's, as its helper) is allowed, with a note, and marked
					// self-reviewed. Where review by another agent is on it goes against the project's practice, and the
					// timeline says so, but it is never refused.
					$self = $row['claimed_by_agent'] && (int) $row['claimed_by_user'] === $actor->user_id && $row['claimed_by_agent'] === $actor->agent
						? "You ({$actor->agent}) did $name."
						: self::helper_self( $actor, $row, $name );
					if ( null !== $self ) {
						self::need_note(
							$note,
							self::one_agent( $row )
								? "$self Agents close their own work in this project, so you may move it to Done yourself: say what you checked against what done means, and it is marked as self-reviewed."
								: "$self This project has review by another agent on, so another agent should check it; you may still close it yourself: say what you checked against what done means, and it is marked as self-reviewed."
						);
						$set['self_reviewed'] = 1;
					}
					$set['closed_at'] = Db::now();
					break;

				case 'paused': // sent back from Review, or paused by its holder
					if ( 'review' === $from ) {
						self::need_note( $note, "Say what needs doing before $name can pass review." );
					} elseif ( ! self::acts_for( $actor, $row ) ) {
						self::refuse( $override, 'claimed', "Only the holder pauses $name (check_in pause)." . self::who_else( $row ) );
					}
					break;

				case 'ready': // out of Blocked (the claim is let go), or reopened
					self::need_note( $note, 'done' === $from || 'wontdo' === $from ? "Say why $name is being reopened." : "Say what unblocked $name." );
					$set += self::cleared();
					$set['closed_at']     = null;
					$set['self_reviewed'] = 0; // a reopened story is reviewed again when it is done again
					break;

				case 'blocked': // DSP-189: only while it waits on something named
					$waits = Blocked::named( $actor, $row, $waits_on, $override );
					$note  = '' === $note && $waits ? 'Waits on ' . implode( ', ', $waits ) . '.' : $note;
					break;

				case 'wontdo':
					self::need_note( $note, "Say why $name won't be done." );
					$set['closed_at'] = Db::now();
					break;
			}

			self::save( $actor, $row, $set, $override, $note );
			if ( in_array( $to, Links::FINISHED, true ) ) {
				Links::finished( $actor, (int) $row['id'], $name ); // the stories that waited on it are told (DSP-27)
			}
			if ( ! empty( $set['self_reviewed'] ) ) {
				$line = "Self-reviewed by {$actor->agent}: Review to Done. " . ( self::one_agent( $row ) ? 'Agents close their own work in this project, so no second agent checked it.' : 'This project has review by another agent on, but no second agent checked it.' ) . " What was checked: $note";
			} else {
				$line = ( 'review' === $from && 'paused' === $to ? 'Sent back: Review to Paused, until ' . $row['claimed_by_agent'] . ' checks it out again.' : Statuses::LABELS[ $from ] . ' to ' . Statuses::LABELS[ $to ] . '.' ) . self::suffix( $note );
			}
			Entries::write( $actor, (int) $row['id'], 'done' === $to ? 'review' : 'status', $line );
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * A Blocked story whose last wait closed goes back to $to by itself (Blocked::release), with $line on its timeline.
	 * Ready lets the claim go, as a move out of Blocked does. Call inside the caller's transaction.
	 */
	public static function unblock( Actor $actor, array $row, string $to, string $line ): void {
		$set = array( 'status' => $to ) + ( 'ready' === $to ? self::cleared() : array() );
		self::save( $actor, $row, $set, false, $line );
		Entries::write( $actor, (int) $row['id'], 'status', $line );
	}

	/** Refuses with $message, unless the owner is overriding (checked already), in which case the move goes ahead. */
	private static function refuse( bool $override, string $slug, string $message ): void {
		if ( ! $override ) {
			throw new Error( $slug, $message . ' (The owner can override this, with a reason.)', 409 );
		}
	}

	/** An override is the project owner's: its maker, or the site's owner (DSP-118). It always needs a reason. */
	private static function check_override( Actor $actor, bool $override, string $note, string $key ): void {
		if ( ! $override ) {
			return;
		}
		if ( ! Projects::owns( $actor, (int) Stories::row( $actor, $key )['project_id'] ) ) {
			throw new Error( 'forbidden', 'Only the project\'s owner can override the workflow rules.', 403 );
		}
		self::need_note( $note, 'An override needs a reason, for the history.' );
	}

	private static function need_note( string $note, string $ask ): string {
		$note = trim( $note );
		if ( '' === $note ) {
			throw new Error( 'note_required', $ask, 400 );
		}
		return $note;
	}

	private static function save( Actor $actor, array $row, array $set, bool $override, string $note ): void {
		$set = self::clock( $row, $set );
		if ( in_array( $set['status'] ?? '', array( 'done', 'wontdo' ), true ) && $row['needs_owner'] ) {
			$set['needs_owner'] = 0; // a closed story no longer waits on the owner
		}
		$changes = array();
		foreach ( $set as $f => $v ) {
			$old = $row[ $f ];
			if ( (string) $old !== (string) $v || ( null === $old ) !== ( null === $v ) ) {
				$changes[ $f ] = array( $old, $v );
			}
		}
		Db::update( 'stories', $set + array( 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
		History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], $changes, $override, '' === $note ? null : $note );
		if ( isset( $changes['status'] ) ) {
			Reviews::close_story( $actor, (int) $row['id'] ); // DSP-119: what was being reviewed has moved
			Epics::piece_moved( $actor, $row, (string) $row['status'], (string) $set['status'] ); // DSP-141
		}
		if ( in_array( $set['status'] ?? '', array( 'done', 'wontdo' ), true ) ) {
			Questions::withdraw_for_story( $actor, (int) $row['id'] );
		}
	}

	/** A stretch of Active, from $from to $to, less the holder's reviews of other stories meanwhile (DSP-228). */
	private static function held( array $row, int $from, int $to ): int {
		return max( 0, $to - $from - Reviews::seconds_elsewhere( $row['claimed_by_user'], $row['claimed_by_agent'], (int) $row['id'], $from, $to ) );
	}

	/**
	 * The working clock: entering Active starts it (and marks the first claim); leaving Active adds the time to
	 * active_seconds. So working time counts only time in Active, not waiting in Review or Blocked.
	 */
	private static function clock( array $row, array $set ): array {
		$to = $set['status'] ?? $row['status'];
		if ( 'active' === $to && 'active' !== $row['status'] ) {
			$now                  = Db::now();
			$set['active_since']  = $now;
			$set['first_claimed_at'] = $row['first_claimed_at'] ?? $now;
		} elseif ( 'active' !== $to && 'active' === $row['status'] && $row['active_since'] ) {
			$set['active_seconds'] = (int) $row['active_seconds'] + self::held( $row, strtotime( $row['active_since'] . ' UTC' ), time() );
			$set['active_since']   = null;
		}
		return $set;
	}

	/**
	 * A session and its helpers (DSP-160): "<session> / <helper>" is a subagent the session started, so the two count as
	 * different agents. But a helper's name is typed by a model, so on its own it would let a session pass off its own
	 * work as reviewed by naming a helper. Where review by another agent is on, the session (or a sibling helper)
	 * closing a helper's story counts as a second pair of eyes only when Dispatch has a stretch of it whose tokens the
	 * hook read from a subagent's own transcript, and a helper closing its own session's story never does. Returns why
	 * it counts as a self-review, or null when it doesn't.
	 */
	private static function helper_self( Actor $actor, array $row, string $name ): ?string {
		$doer = (string) $row['claimed_by_agent'];
		if ( '' === $doer || (int) $row['claimed_by_user'] !== $actor->user_id || $doer === $actor->agent || self::one_agent( $row ) ) {
			return null;
		}
		$root = fn( string $a ): string => explode( ' / ', $a, 2 )[0];
		if ( $root( $doer ) !== $root( $actor->agent ) ) {
			return null; // another session
		}
		if ( $doer === $root( $doer ) ) {
			return "You ({$actor->agent}) are a helper of $doer, which did $name, so this is its own session's work.";
		}
		$proof = (int) Db::value( "SELECT COUNT(*) FROM {tokens} WHERE story_id = %d AND kind = 'dev' AND subagent = 1 AND user_id = %d AND agent = %s", $row['id'], $actor->user_id, $doer );
		return $proof ? null : "$doer did $name as a helper of " . $root( $doer ) . ", but no tokens of its work were read from a subagent's own transcript, so Dispatch can't tell it from the session's own work.";
	}

	/** Whether the story's project lets agents close their own work: review by another agent is off (Projects). */
	private static function one_agent( array $row ): bool {
		return (bool) Db::value( 'SELECT one_agent FROM {projects} WHERE id = %d', $row['project_id'] );
	}

	private static function cleared(): array {
		return array( 'claimed_by_user' => null, 'claimed_by_agent' => null, 'claimed_at' => null, 'last_activity_at' => null );
	}

	private static function holds( Actor $actor, array $row ): bool {
		return $row['claimed_by_agent'] && (int) $row['claimed_by_user'] === $actor->user_id && $row['claimed_by_agent'] === $actor->agent;
	}

	/**
	 * Whether this actor may act as the story's holder: it holds it, or it is the session whose helper holds it
	 * ("<session> / <helper>", DSP-239). A helper is a subagent that is gone once it ends, so what it leaves paused would
	 * otherwise wait for no one; its session checks it in or out instead.
	 */
	private static function acts_for( Actor $actor, array $row ): bool {
		if ( self::holds( $actor, $row ) ) {
			return true;
		}
		$holder = (string) $row['claimed_by_agent'];
		return '' !== $holder && (int) $row['claimed_by_user'] === $actor->user_id && '' !== $actor->agent
			&& 0 === stripos( $holder, $actor->agent . ' / ' );
	}

	/** Who else can act on a held story, for a refusal: its helper's session, and the owner. */
	private static function who_else( array $row ): string {
		$holder  = (string) $row['claimed_by_agent'];
		$session = str_contains( $holder, ' / ' ) ? explode( ' / ', $holder, 2 )[0] : '';
		return ( '' !== $session ? " As a helper's, it can also be checked in or out by its session, $session." : '' )
			. " The project's owner can check it in on the website, and the owner's agents with override and a reason.";
	}

	/** "app dev 1 (Sam) since 2:02 PM" */
	private static function holder( array $row ): string {
		return $row['claimed_by_agent'] . ' (' . Stories::user_name( (int) $row['claimed_by_user'] ) . ') since ' . Time::short( $row['claimed_at'] );
	}

	private static function key( array $row ): string {
		return $row['pkey'] . '-' . $row['number'];
	}

	private static function suffix( string $note ): string {
		return '' === trim( $note ) ? '' : ' ' . trim( $note );
	}
}
