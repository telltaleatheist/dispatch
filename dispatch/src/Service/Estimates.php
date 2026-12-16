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
 * Triage (Inbox to Ready: a type, a body saying what "done" means, and an estimate) and estimates.
 *
 * Points are the size of the work (its amount, complexity and uncertainty) on the Fibonacci scale up to 34, judged by
 * comparing it with the anchors in SCALE, never converted to hours. Every story gets one at triage (owner,
 * 2026-11-30). Anything bigger is broken into pieces under an epic, and an epic carries no points of its own: its
 * pieces' total is its size. An unknown gets a best guess with low confidence, or an investigation story of its own.
 * Stories estimated "?" before that rule still read back as "?". Every estimate carries a confidence, a
 * one-line reason. There are no time estimates (owner, 2026-11-30: agents can't judge time). What the work really
 * took is measured instead: Done records the time spent in Active and the time from first claim to Done.
 */
final class Estimates {

	const POINTS      = array( '1', '2', '3', '5', '8', '13', '21', '34' );
	const CONFIDENCES = array( 'low', 'medium', 'high' );
	const MAX_SPLIT   = 34;
	/** Where agents are pointed when sizing: the guide's points section and the project's own anchors doc. */
	const EPIC_POINTS = 'An epic carries no points of its own: its size is its pieces\' total. Triage it with just a body, and give the points to its pieces.';
	const SEE_SCALE   = 'Compare it with the anchors in the points scale (get_guide, "Points") and the project\'s anchors doc.';

	/**
	 * The points scale (docs/points-scale.md, approved by the owner 2026-11-30): for each value, what work of that size
	 * is like, anchors from different kinds of work, and real finished stories of that size with the agent working time
	 * each took (DSP-245, from the projects' calibration on 2026-12-15: estimates that held in hindsight, timed near the
	 * size's middle). The guide's table is built from this.
	 */
	const SCALE = array(
		1  => array( 'Tiny, fully known, easy to undo. The check is a look.', array( 'Fix a typo or a wrong link.', 'Add a DNS record.', 'Reload a service after a config change.', 'Reply to an issue (a draft for the owner to approve).' ),
			array( 'A new key shown under the box that made it, not at the top of the page (a web app): 3 min.', 'A tool naming a key it never kept (a bug in a tracker): 4 min.' ) ),
		2  => array( 'Small and known, one place, one check.', array( 'A missing null check, with its test shown to catch the bug.', 'Bump a build\'s tool or action versions and see the build pass.', 'Rotate a key or password and update the one place that uses it.' ),
			array( 'A project\'s owner refused a setting they should change (a permission bug): 4 min.', 'A model\'s memory as declared corrected to what it really takes (a model server): 4 min.', 'A measurement made under an older engine marked stale: 8 min.' ) ),
		3  => array( 'One clear change, with a real check.', array( 'Fix a bug in one function, with a test comparing old and new behavior.', 'Set up a static site with a custom domain and HTTPS.', 'Change a download page and check it live.', 'Write the how-to for something already done.' ),
			array( 'Triage saying how estimates like the story\'s have missed (a tracker): 8 min.', 'A measuring run that also records speed and a short recall check (a model server): 11 min.', 'A small game screen ported: 17 min.' ) ),
		5  => array( 'Several parts that fit together, mostly known.', array( 'Port or rewrite a self-contained group of functions, with tests.', 'A new option end to end: the setting, the behavior, the screen, the tests.', 'A new website on a subdomain with HTTPS.', 'Email that lands in the inbox, not spam (SPF, DKIM, DMARC).', 'A full reference guide written from scratch.' ),
			array( 'Ideas kept apart from the board, hundreds added in one call (a tracker): 9 min.', 'A model fit check that works within voices, music and images (a model server): 14 min.', 'A new game option end to end, the setting, the behavior, the saved file and the tests: 32 min.', 'One ported module\'s logic re-checked against the original: 32 min.' ) ),
		8  => array( 'A piece that talks to other pieces, or a risky change to something live.', array( 'Port one screen or module that works with the rest of the system.', 'One release of one product end to end (build, sign, publish, check it live).', 'Find and fix a race condition.', 'Move one website to another server.' ),
			array( 'A list of files the owner is asked to fetch, that stories wait on (a tracker): 13 min.', 'A page that climbs until it finds what a machine can run (a model server): 20 min.', 'A ported module that works with the rest, the first part of a pilot\'s decision tree: 61 min.' ) ),
		13 => array( 'A subsystem piece, or a change across two programs or many servers.', array( 'A piece of a subsystem with its own state and timing (like an animation runtime).', 'One feature across two programs (like portable mode in both a launcher and its installer).', 'A major version upgrade (PHP, a framework) on every site, with checks.' ),
			array( 'A ported subsystem piece with its own state: 88 min.' ) ),
		21 => array( 'A whole subsystem or a new platform. Unknowns expected. Usually an epic not yet split.', array( 'A whole family of screens (like a game\'s equipment lab).', 'An existing product on a new platform (like a browser version that runs from disc images).', 'A long reverse-engineering hunt through unfamiliar code (like finding how a whole file format works).' ),
			array( 'None yet: each story estimated 21 so far was a 3 to 8 in hindsight, once earlier stories had done the hard parts.' ) ),
		34 => array( 'The biggest a single story can be: a whole system, end to end. Almost always an epic not yet split.', array( 'A product from "can it be done?" to a full working run (like a browser version through a whole campaign).', 'A whole behavior system ported (like the game\'s AI).' ),
			array( 'None yet: the one story estimated 34 so far was a 5 in hindsight.' ) ),
	);

	/**
	 * Inbox to Ready. Returns the story. Every story but an epic must be in an epic by then (DSP-71): the one it was
	 * added under, or $epic. A bug in none goes to the project's standing epic ("Bug fixes and small things"); anything
	 * else in none is refused, with the project's open epics to choose from.
	 */
	public static function triage( Actor $actor, string $key, string $type, string $body, string $points, string $confidence, string $reason, ?string $epic = null ): array {
		$actor->must( Roles::WRITE, 'triage stories' );
		$type = Stories::clean_type( $type );
		$body = trim( $body );
		if ( '' === $body ) {
			throw new Error( 'invalid', 'Triage needs a body: what happens, how to see it, and what "done" means.', 400 );
		}
		if ( 'epic' === $type ) {
			if ( '' !== trim( $points ) ) {
				throw new Error( 'invalid', self::EPIC_POINTS, 400 );
			}
			// An epic is sized by its pieces; its own confidence and reason are optional.
			$points     = null;
			$confidence = '' === trim( $confidence ) ? null : strtolower( trim( $confidence ) );
			$reason     = '' === trim( $reason ) ? 'Sized by its pieces.' : trim( $reason );
		} else {
			if ( '' === trim( $points ) ) {
				throw new Error( 'invalid', 'Give it points on the Fibonacci scale: 1, 2, 3, 5, 8, 13, 21 or 34, the size of the work, not hours. ' . self::SEE_SCALE . ' (Only an epic goes without; its pieces carry the points.)', 400 );
			}
			[ $points, $confidence, $reason ] = self::clean( $points, $confidence, $reason, $type );
		}

		return Db::transaction( function () use ( $actor, $key, $type, $body, $points, $confidence, $reason, $epic ) {
			$row = Stories::row( $actor, $key, true );
			if ( 'epic' !== $type && (int) Db::value( 'SELECT COUNT(*) FROM {stories} WHERE parent_id = %d', $row['id'] ) ) {
				throw new Error( 'invalid', "{$row['pkey']}-{$row['number']} has stories under it, so it stays an epic.", 400 );
			}
			if ( 'epic' === $type && $row['parent_id'] ) {
				Stories::check_nesting( (int) $row['parent_id'], 'epic', (int) $row['id'] );
			}
			if ( 'inbox' !== $row['status'] ) {
				throw new Error( 'wrong_status', "{$row['pkey']}-{$row['number']} is in " . \Dispatch\Workflow::LABELS[ $row['status'] ] . ', and triage is for Inbox. To change its points, use estimate.', 409 );
			}
			$name      = $row['pkey'] . '-' . $row['number'];
			$parent_id = $row['parent_id'] ? (int) $row['parent_id'] : null;
			if ( null !== $epic && '' !== trim( $epic ) ) {
				$parent_id = Stories::epic_for( $actor, $epic, (int) $row['project_id'], $type, (int) $row['id'] );
			}
			$standing = false;
			if ( 'epic' !== $type && ! $parent_id ) {
				if ( 'bug' !== $type ) {
					throw new Error( 'epic_required', Stories::epic_required( $name, (int) $row['project_id'] ), 400 );
				}
				$standing  = true;
				$parent_id = Projects::standing_epic( $actor, (int) $row['project_id'] );
				$parent_id = Stories::epic_for( $actor, $row['pkey'] . '-' . Db::value( 'SELECT number FROM {stories} WHERE id = %d', $parent_id ), (int) $row['project_id'], $type, (int) $row['id'] );
			}
			$set = array(
				'type'            => $type,
				'body'            => $body,
				'points'          => $points,
				'confidence'      => $confidence,
				'estimate_reason' => $reason,
				'status'          => 'ready',
			);
			self::save( $actor, $row, $set );
			$in = '';
			if ( (int) $row['parent_id'] !== (int) $parent_id ) {
				$epic_row = Db::row( 'SELECT number, title FROM {stories} WHERE id = %d', $parent_id );
				$epic_key = $row['pkey'] . '-' . $epic_row['number'];
				$old      = $row['parent_id'] ? $row['pkey'] . '-' . Db::value( 'SELECT number FROM {stories} WHERE id = %d', $row['parent_id'] ) : null;
				Db::update( 'stories', array( 'parent_id' => $parent_id ), array( 'id' => $row['id'] ) );
				History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], array( 'parent' => array( $old, $epic_key ) ) );
				Epics::settle( $actor, $row['parent_id'] ? (int) $row['parent_id'] : null ); // DSP-141
				Epics::settle( $actor, (int) $parent_id, "{$row['pkey']}-{$row['number']} was moved into it" );
				$in = " In $epic_key ($epic_row[title])" . ( $standing ? ', the standing epic for a bug with no other.' : '.' );
			}
			Entries::write( $actor, (int) $row['id'], 'estimate', self::describe( $points, $confidence, $reason ) );
			Entries::write( $actor, (int) $row['id'], 'status', 'Triaged: Inbox to Ready.' . $in );
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * A new estimate for a story that isn't closed, or a first size for a closed one that never had one. Returns the
	 * story.
	 */
	public static function estimate( Actor $actor, string $key, string $points, string $confidence, string $reason ): array {
		$actor->must( Roles::WRITE, 'estimate stories' );

		return Db::transaction( function () use ( $actor, $key, $points, $confidence, $reason ) {
			$row = Stories::row( $actor, $key, true );
			if ( in_array( $row['status'], array( 'done', 'wontdo' ), true ) ) {
				return self::size_after( $actor, $row, $key, $points, $confidence, $reason );
			}
			if ( 'epic' === $row['type'] ) {
				throw new Error( 'invalid', self::EPIC_POINTS, 400 );
			}
			if ( $row['first_claimed_at'] ) {
				throw new Error( 'started', "Work on {$row['pkey']}-{$row['number']} has started, so its points stay as they were: the difference between its size and the time it really took is what the forecasts learn from. Say in a work log what was missed. If the work itself grew, re-scope it: rescope: true with the new points and a reason.", 409 );
			}
			[ $points, $confidence, $reason ] = self::clean( $points, $confidence, $reason, $row['type'] );
			$set = array( 'points' => $points, 'confidence' => $confidence, 'estimate_reason' => $reason );
			self::save( $actor, $row, $set );
			$was = null === $row['points'] ? 'unestimated' : "{$row['points']} " . ( '?' === $row['points'] ? '' : 'points' );
			Entries::write( $actor, (int) $row['id'], 'estimate', self::describe( $points, $confidence, $reason ) . ' (was ' . trim( $was ) . ')' );
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * A first size for a closed story that never had one (DSP-152), such as the many cards a project brings in already
	 * finished: without it, a project's progress by points leaves them out. Only the project's owner or lead gives it
	 * (Projects::owns). The story is marked sized_after, so calibration and the forecasts leave it out: a size given
	 * after the work proves nothing about estimating. A closed story that was sized keeps its estimate, for comparing
	 * with what it took.
	 */
	private static function size_after( Actor $actor, array $row, string $key, string $points, string $confidence, string $reason ): array {
		$name = "{$row['pkey']}-{$row['number']}";
		if ( null !== $row['points'] && '?' !== $row['points'] ) {
			throw new Error( 'wrong_status', "$name is closed; its estimate stays as it was, for comparing with what it took.", 409 );
		}
		if ( 'epic' === $row['type'] ) {
			throw new Error( 'invalid', self::EPIC_POINTS, 400 );
		}
		if ( ! Projects::owns( $actor, (int) $row['project_id'] ) ) {
			throw new Error( 'forbidden', "$name is closed and was never sized: only the person who made {$row['pkey']} (or the owner) and their agents, the lead among them, give it a first size.", 403 );
		}
		[ $points, $confidence, $reason ] = self::clean( $points, $confidence, $reason, $row['type'] );
		if ( '?' === $points ) {
			throw new Error( 'invalid', "$name is closed, so \"?\" tells nobody anything: give it the size the work was.", 400 );
		}
		self::save( $actor, $row, array( 'points' => $points, 'confidence' => $confidence, 'estimate_reason' => $reason, 'sized_after' => 1 ) );
		Entries::write( $actor, (int) $row['id'], 'estimate', self::describe( $points, $confidence, $reason ) . ' Sized after it closed, so it counts in progress but not in calibration or the forecasts.' );
		return Stories::get( $actor, $key );
	}

	/**
	 * The work itself grew or shrank after it started (DSP-133): the story's size from now on, with a one-line reason.
	 * Its first estimate stays on record, so calibration can tell a size that was judged badly from work that changed;
	 * calibration counts it at this size. It can be re-scoped again, each from the size it has then. The owner or lead
	 * does this, or the agent holding the story.
	 */
	public static function rescope( Actor $actor, string $key, string $points, string $reason ): array {
		$actor->must( Roles::WRITE, 're-scope stories' );

		return Db::transaction( function () use ( $actor, $key, $points, $reason ) {
			$row  = Stories::row( $actor, $key, true );
			$name = "{$row['pkey']}-{$row['number']}";
			$mine = (int) $row['claimed_by_user'] === $actor->user_id && (string) $row['claimed_by_agent'] === $actor->agent;
			if ( ! $mine && ! $actor->can( Roles::MANAGE ) ) {
				throw new Error( 'forbidden', "Only the owner, the lead or the agent holding $name re-scopes it.", 403 );
			}
			if ( 'epic' === $row['type'] ) {
				throw new Error( 'invalid', self::EPIC_POINTS, 400 );
			}
			if ( ! $row['first_claimed_at'] ) {
				throw new Error( 'not_started', "Work on $name hasn't started: give it a new estimate instead (points, confidence and reason, without rescope).", 409 );
			}
			[ $points, , $reason ] = self::clean( $points, 'medium', $reason, $row['type'] );
			$from = (string) ( $row['rescoped_points'] ?? '' ) ?: (string) $row['points'];
			if ( $points === $from ) {
				throw new Error( 'invalid', "$name is already $from points.", 400 );
			}
			$set = array( 'rescoped_points' => $points, 'rescope_reason' => $reason );
			self::save( $actor, $row, $set );
			Entries::write( $actor, (int) $row['id'], 'estimate', "Re-scoped $from to $points: $reason" . ( $from === (string) $row['points'] ? '' : " (first estimated at {$row['points']})" ) );
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * A second estimate at Done (DSP-138): the size the agent would have given knowing what the work turned out to be,
	 * never the time it took. It sits beside the first estimate and any re-scope, changing neither, so calibration can
	 * learn how estimates miss. The agent that did the story gives it (with check_in done, or later), and the owner or
	 * lead can correct it; "" or null takes it off. Returns the story.
	 */
	public static function hindsight( Actor $actor, string $key, $points ): array {
		return Db::transaction( function () use ( $actor, $key, $points ) {
			[ $row, $points ] = self::hindsight_check( $actor, $key, $points );
			$was = null === $row['hindsight_points'] ? null : (string) $row['hindsight_points'];
			if ( $points !== $was ) {
				self::save( $actor, $row, array( 'hindsight_points' => $points ) );
				Entries::write( $actor, (int) $row['id'], 'estimate', null === $points ? 'Hindsight taken off.' : "In hindsight: $points " . ( '1' === $points ? 'point' : 'points' ) . ", knowing what the work turned out to be (estimated {$row['points']})." );
			}
			return Stories::get( $actor, $key );
		} );
	}

	/**
	 * Refuses a hindsight that can't be kept, before anything changes (check_in checks it before the story moves).
	 * @return array{array, ?string} the story's row, and the points ("" and null are none)
	 */
	public static function hindsight_check( Actor $actor, string $key, $points ): array {
		$actor->must( Roles::WRITE, 'give hindsight estimates' );
		$row  = Stories::row( $actor, $key, true );
		$name = "{$row['pkey']}-{$row['number']}";
		$did  = (int) $row['claimed_by_user'] === $actor->user_id && (string) $row['claimed_by_agent'] === $actor->agent;
		if ( ! $did && ! $actor->can( Roles::MANAGE ) ) {
			throw new Error( 'forbidden', "Only the agent that did $name, the owner or the lead gives its hindsight.", 403 );
		}
		if ( 'epic' === $row['type'] ) {
			throw new Error( 'invalid', 'An epic has no points of its own, so no hindsight: give it on its pieces.', 400 );
		}
		if ( ! $row['first_claimed_at'] ) {
			throw new Error( 'not_started', "Work on $name hasn't started: hindsight is the size knowing what the work turned out to be, given when it's done.", 409 );
		}
		$points = null === $points ? null : trim( (string) $points );
		if ( '' === $points || null === $points ) {
			return array( $row, null );
		}
		if ( ! in_array( $points, self::POINTS, true ) ) {
			throw new Error( 'invalid', "Hindsight \"$points\" isn't on the points scale: 1, 2, 3, 5, 8, 13, 21 or 34, the size you'd have given knowing what the work turned out to be.", 400 );
		}
		return array( $row, $points );
	}

	/** @return array{string,string,string} points, confidence, reason */
	public static function clean( string $points, string $confidence, string $reason, string $type ): array {
		$points = trim( $points );
		if ( '?' === $points ) {
			throw new Error( 'invalid', 'Every story gets a number. When the size is unknown, give your best guess with low confidence and say what is unknown, or add an investigation story to find out first. ' . self::SEE_SCALE, 400 );
		}
		if ( preg_match( '/^\d+$/', $points ) && (int) $points > self::MAX_SPLIT ) {
			throw new Error( 'too_big', "$points points is too big for one $type: split it into stories of " . self::MAX_SPLIT . ' or fewer, under an epic (an epic carries no points; its pieces do).', 400 );
		}
		if ( ! in_array( $points, self::POINTS, true ) ) {
			throw new Error( 'invalid', "\"$points\" isn't on the points scale. Use the Fibonacci numbers 1, 2, 3, 5, 8, 13, 21 or 34. " . self::SEE_SCALE, 400 );
		}
		$confidence = strtolower( trim( $confidence ) );
		if ( ! in_array( $confidence, self::CONFIDENCES, true ) ) {
			throw new Error( 'invalid', 'Say how sure the estimate is: low, medium or high.', 400 );
		}
		$reason = trim( preg_replace( '/\s+/u', ' ', $reason ) ?? '' );
		if ( '' === $reason ) {
			throw new Error( 'invalid', 'Give the estimate a one-line reason (what makes it this size).', 400 );
		}
		if ( mb_strlen( $reason ) > 500 ) {
			throw new Error( 'invalid', 'Keep the reason to one line (500 characters); longer thinking belongs in a comment.', 400 );
		}
		return array( $points, $confidence, $reason );
	}

	private static function save( Actor $actor, array $row, array $set ): void {
		$changes = array();
		foreach ( $set as $f => $v ) {
			$changes[ $f ] = array( $row[ $f ], $v );
		}
		Db::update( 'stories', $set + array( 'updated_at' => Db::now() ), array( 'id' => $row['id'] ) );
		History::record( $actor, (int) $row['project_id'], 'story', (int) $row['id'], $changes );
	}

	private static function describe( ?string $points, ?string $confidence, string $reason ): string {
		if ( null === $points ) {
			return 'An epic, sized by its pieces' . ( 'Sized by its pieces.' === $reason ? '.' : ": $reason" );
		}
		$size = '?' === $points ? 'Not sized yet (?)' : "$points " . ( '1' === $points ? 'point' : 'points' );
		return "$size, $confidence confidence: $reason";
	}

	/** Points for callers: a number, "?" when not sized yet, or null when there are none (an epic, an Inbox story). */
	public static function out( ?string $points ) {
		return null === $points || '?' === $points ? $points : (int) $points;
	}

	/** A measured time for people: 45 -> "45m", 120 -> "2h", 90 -> "1h 30m". */
	public static function time_label( int $minutes ): string {
		$h = intdiv( $minutes, 60 );
		$m = $minutes % 60;
		return trim( ( $h ? "{$h}h " : '' ) . ( $m || ! $h ? "{$m}m" : '' ) );
	}
}
