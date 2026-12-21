<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Roles;
use Dispatch\Workflow as Statuses;

/**
 * Everything an agent needs to get caught up on a project in one call: the vision, what docs there are, the latest
 * notes, who is working on what, what waits for review or for the owner, what comes next, and the caller's own
 * claims. Story bodies and note bodies are left out or cut short; get_story and get_doc (with note) give the whole thing.
 */
final class Briefing {

	const NOTES   = 8;
	const NEXT_UP = 5;
	/** The most bytes a briefing takes unless asked for all of it (DSP-99): it is read at the start of every session. */
	const MAX_BYTES = 8000;
	/**
	 * The lists cut short to fit, a tier at a time: the longest list of the first tier loses its last item until that
	 * tier is empty, then the next tier (DSP-103). What to do next is the briefing's main job, so next_up comes last and
	 * keeps NEXT_UP_KEPT items; before it is touched, a long vision or rules doc is cut to its start. The agent's own
	 * claims and assignments are never cut.
	 */
	const TIERS = array(
		array( 'blocked' ),
		array( 'recent_notes', 'decisions' ),
		array( 'uncertain_time', 'docs', 'paused', 'active' ),
		array( 'open_questions', 'needs_owner', 'review' ),
	);
	/** The next_up items the cap always keeps. */
	const NEXT_UP_KEPT = 3;
	/** How much of a long vision or rules doc the capped briefing keeps. */
	const DOC_START = 1000;
	/** How much of the rules doc the briefing carries before pointing to the rest. */
	const RULES_LENGTH = 3000;
	/** A paused, Review or Blocked story quiet this long with no question to the owner is stuck, waiting on nobody. */
	const STUCK_HOURS = 12;
	/** How many stuck stories the lead is told of at once, the oldest first. */
	const STUCK_SHOWN = 3;
	/** When fewer than this many stories can be checked out ahead of an epic not yet broken down, the lead is reminded. */
	const RUNNING_LOW = 5;

	/**
	 * The briefing. With $lanes, as the tool sends it (DSP-188): each list in lanes() form, 10 rows of key and title
	 * with the count and where the rest is; without, every list whole, for the board and the session briefing.
	 */
	public static function get( Actor $actor, string $project_key, bool $full = false, bool $lanes = false ): array {
		$actor->must( Roles::READ, 'see projects' );
		$project = Projects::row( $actor, $project_key );
		$key     = $project['pkey'];

		$counts = Statuses::zero_counts();
		// Stories only: an epic's status follows its pieces, so counting it too would show work that isn't there.
		foreach ( Db::rows( "SELECT status, COUNT(*) AS n FROM {stories} WHERE project_id = %d AND type <> 'epic' GROUP BY status", $project['id'] ) as $c ) {
			$counts[ $c['status'] ] = (int) $c['n'];
		}

		$vision = Db::row( "SELECT body, version, updated_at FROM {docs} WHERE project_id = %d AND slug = 'vision'", $project['id'] );
		$rules  = Db::row( "SELECT body, version, updated_at FROM {docs} WHERE project_id = %d AND slug = 'rules'", $project['id'] );
		// Every open story, however many: a list capped at 200 in status order, Ready first, never reached what agents
		// hold on a project with hundreds Ready.
		$open   = Stories::list( $actor, $key, array( 'status' => array( 'active', 'paused', 'review', 'blocked', 'ready' ), 'board' => true ) );
		$mine   = Stories::list( $actor, $key, array( 'mine' => true, 'status' => array( 'active', 'paused', 'review', 'blocked' ), 'board' => true ) );
		$by     = fn( string $status ) => array_values( array_filter( $open, fn( $s ) => $status === $s['status'] ) );

		$briefing = array(
			// The project's Dispatch core memory (DSP-168), first and whole, as numbered lines: never cut by capped().
			'core_memory'  => CoreMemory::lines( (int) $project['id'] ),
			// The test commands are for the hook (session_briefing), not every session's reading.
			'project'      => array_diff_key( Projects::shape( $project ), array( 'test_commands' => true ) ) + array( 'counts' => $counts ),
			'you'          => array( 'user' => Stories::user_name( $actor->user_id ), 'agent' => $actor->agent ),
			'vision'       => $vision
				? array( 'body' => $vision['body'], 'version' => (int) $vision['version'], 'updated_at' => Projects::iso( $vision['updated_at'] ) )
				: null,
			// The project's standing rules come right after the vision, so every agent reads them first (DSP-32).
			'rules'        => $rules ? self::rules( $rules ) : null,
			// The project's anchors doc leads: it is what every estimate is compared with.
			'docs'         => array_map( fn( $d ) => array_intersect_key( $d, array_flip( array( 'slug', 'title', 'version', 'updated_at' ) ) ), self::anchors_first( Docs::list( $actor, $key ) ) ),
			'decisions'    => array_map( fn( $n ) => array(
				'id'      => $n['id'],
				'title'   => $n['title'],
				'excerpt' => Search::snippet( $n['body'], '', 160 ),
				'story'   => $n['story'],
				'by'      => $n['agent'],
				'at'      => $n['at'],
			), Notes::recent( $actor, $key, self::NOTES, Notes::DECISION, null, true ) ),
			'recent_notes' => array_map( fn( $n ) => array(
				'id'      => $n['id'],
				'title'   => $n['title'],
				'excerpt' => Search::snippet( $n['body'], '', 160 ),
				'tags'    => $n['tags'],
				'story'   => $n['story'],
				'by'      => $n['agent'],
				'at'      => $n['at'],
			), Notes::recent( $actor, $key, self::NOTES, null, Notes::DECISION, true ) ),
			// Who's on what (DSP-31): each agent holding a story, how long it has held it and its last activity.
			'team'         => Team::from( $open ),
			// What Dispatch itself costs this project's sessions, against its budget (DSP-100): an estimate, null until
			// a hook has counted it.
			'dispatch_cost' => Tokens::dispatch_cost( (int) $project['id'] ),
			// With the start of what we know about each (DSP-25), so picking one back up starts from the picture.
			'your_claims'  => array_map( fn( $s ) => self::brief( $s ) + self::known_start( (int) $project['id'], $s ), $mine ),
			// Ready stories the owner or lead handed to this agent (DSP-28): they come before its own picks.
			'assigned_to_you' => array_map( array( self::class, 'brief' ), array_values( array_filter( $by( 'ready' ), fn( $s ) => null !== $s['assigned_to'] && ! self::elsewhere( $s, $actor ) ) ) ),
			'active'       => array_map( array( self::class, 'brief' ), $by( 'active' ) ),
			'paused'       => array_map( array( self::class, 'brief' ), $by( 'paused' ) ),
			// Paused automatically after going quiet: their measured time is uncertain.
			'uncertain_time' => array_map( array( self::class, 'brief' ), array_values( array_filter( $open, fn( $s ) => $s['time_uncertain'] ) ) ),
			'review'       => array_map( array( self::class, 'brief' ), $by( 'review' ) ),
			// The stories in Review this agent is named to review (DSP-33): its to do before new work.
			'to_review'    => array_map( array( self::class, 'brief' ), array_values( array_filter( $by( 'review' ), fn( $s ) => null !== $s['assigned_to'] && 0 === strcasecmp( $s['assigned_to'], $actor->agent ) && 0 !== strcasecmp( (string) ( $s['claim']['agent'] ?? '' ), $actor->agent ) ) ) ),
			'blocked'      => array_map( array( self::class, 'brief' ), $by( 'blocked' ) ),
			// Questions waiting on the owner, the longest waiting first.
			'open_questions' => Questions::list( $actor, $key, 'open' ),
			'needs_owner'  => array_map( array( self::class, 'brief' ), Stories::list( $actor, $key, array( 'needs_owner' => true, 'status' => self::NEEDS_OWNER, 'board' => true ) ) ),
			// What check_out with next would take: Ready stories in queue order, not epics (their pieces are the work), those
			// assigned to this agent first and none assigned to another (DSP-28), none waiting on an unfinished story (DSP-27).
			'next_up'      => array_map( array( self::class, 'brief' ), array_slice( self::yours_first( array_values( array_filter( $by( 'ready' ), fn( $s ) => 'epic' !== $s['type'] && ! self::elsewhere( $s, $actor ) && empty( $s['waits_on'] ) ) ) ), 0, self::NEXT_UP ) ),
		);
		// Downloads (DSP-159): how many files wait on the owner, and this agent's own, open or newly downloaded, so the
		// session picks a file up from where the owner put it. Left out when there are none.
		$waiting = Questions::downloads_waiting( (int) $project['id'] );
		if ( $waiting ) {
			$briefing['downloads_waiting'] = $waiting;
		}
		$yours = Questions::yours( $actor, $key );
		if ( $yours ) {
			$briefing['your_downloads'] = $yours;
		}
		// DSP-142: waiting with no one asked, so a lead never reports "done" past them.
		$briefing['stuck'] = self::stuck( (int) $project['id'], $key );
		$briefing['next_epic_to_break_down'] = self::next_epic( (int) $project['id'], $key );
		// Measured size (DSP-131): what is done and left in the project's unit, the rate and the projected finish.
		$measured = Measure::of_project( $project );
		if ( $measured ) {
			$briefing['measured'] = $measured;
		}
		// Records (DSP-253): how many the project has in each status; a tracking project's lead the briefing with them.
		$records = Records::counts( $project );
		if ( $records || (int) $project['tracking'] ) {
			$briefing['records'] = array(
				'type'      => Records::type( $project ),
				'tracking'  => (bool) (int) $project['tracking'],
				'by_status' => $records ?: array_fill_keys( Records::statuses( $project ), 0 ),
				'how'       => 'record(project) lists them (where, sort); record(project, id) reads one; get_guide(section: "record").',
			);
		}
		$missing = self::still_to_set_up( $briefing, $counts );
		if ( $missing ) {
			$briefing['still_to_set_up'] = $missing;
		}
		// Real stories at each size on the one points scale, and how the project's points have run against it (DSP-246).
		$scale = (int) $project['tracking'] && ! $counts['done'] ? null : Scale::line( $actor, (int) $project['id'], $key );
		if ( null !== $scale ) {
			$briefing['references'] = $scale;
		}
		$briefing['next_step'] = self::next_step( $actor, $key, $briefing, $mine, $counts );
		if ( $full ) {
			// The releases not shipped yet (DSP-41), with the stories in each that aren't Done: only in the full briefing.
			$releases = Releases::open( (int) $project['id'] );
			if ( $releases ) {
				$briefing['releases'] = $releases;
			}
			// How long each size really takes (DSP-42), summed up (DSP-182): only: calibration gives it whole.
			$briefing['calibration'] = Calibration::summary( Calibration::get( $actor, $key ) );
			// What the plan's week is worth in tokens (DSP-157), from the newest reading: site-wide, the same in every project.
			$plan = Plan::latest( $actor );
			if ( $plan ) {
				$briefing['plan_week'] = $plan;
			}
		}
		$briefing = $lanes ? self::lanes( $briefing, $key ) : $briefing;
		return $full ? $briefing : self::capped( $briefing );
	}

	/**
	 * The lists of stories as a lane each (DSP-188), and whether each spans several statuses: its first Rows::PAGE as
	 * rows of key and title (with the status where it spans several), never the whole list. The agent's own stories
	 * (your_claims, assigned_to_you) stay as they are, with what it needs to act.
	 */
	const LANES = array( 'active' => false, 'paused' => false, 'review' => false, 'blocked' => false, 'to_review' => false, 'uncertain_time' => true, 'needs_owner' => true, 'next_up' => false );

	/** The statuses of the stories waiting on the owner that the briefing lists. */
	const NEEDS_OWNER = array( 'inbox', 'ready', 'active', 'review', 'blocked' );

	/** How many of an agent's held stories the briefing's team shows; get_briefing with only: team gives them all. */
	const TEAM_STORIES = 3;

	/**
	 * A briefing's lists as lanes (DSP-188): LANES, the open questions and the team, each cut to its first Rows::PAGE.
	 * more says, for each list that had more, how many in all and where the rest is.
	 */
	public static function lanes( array $b, string $key ): array {
		$more = array();
		foreach ( self::LANES as $lane => $several ) {
			$rest = in_array( $lane, array( 'active', 'paused', 'review', 'blocked', 'needs_owner' ), true )
				? "get_briefing(project: \"$key\", only: \"$lane\", offset: 10), or list_stories with query to find one"
				: ( 'to_review' === $lane ? "list_stories(project: \"$key\", status: review, fields: [assigned_to])" : 'The board shows them all, marked.' );
			// A Blocked story says what it waits on (DSP-189).
			[ $b[ $lane ], $more[ $lane ] ] = Rows::lane( $b[ $lane ], $several, $rest, 'blocked' === $lane ? array( 'waits_on' ) : array() );
		}
		$asked = $b['open_questions'];
		$b['open_questions'] = array_map( array( Rows::class, 'question' ), array_slice( $asked, 0, Rows::PAGE ) );
		$more['open_questions'] = count( $asked ) > Rows::PAGE ? array( 'count' => count( $asked ), 'rest' => "get_briefing(project: \"$key\", only: \"questions\", offset: 10)" ) : null;
		$cut = false;
		foreach ( $b['team'] as $i => $t ) {
			$b['team'][ $i ]['holds']   = count( $t['stories'] );
			$b['team'][ $i ]['stories'] = array_map( fn( $s ) => array_intersect_key( $s, array_flip( array( 'key', 'title', 'status' ) ) ), array_slice( $t['stories'], 0, self::TEAM_STORIES ) );
			$cut = $cut || count( $t['stories'] ) > self::TEAM_STORIES;
		}
		$more['team'] = $cut ? array( 'count' => array_sum( array_column( $b['team'], 'holds' ) ), 'rest' => "get_briefing(project: \"$key\", only: \"team\") gives every story each agent holds." ) : null;
		$more = array_filter( $more );
		if ( $more ) {
			$b['more'] = $more;
		}
		return $b;
	}

	/**
	 * The briefing under MAX_BYTES (DSP-99): the lists lose their last items a tier at a time (TIERS), then a long vision
	 * or rules doc is cut to its start, then next_up down to NEXT_UP_KEPT (DSP-103). left_out says how many each list
	 * lost, which docs were cut and where to find it all. next_step was worked out from the whole lists.
	 */
	public static function capped( array $b ): array {
		$left  = array();
		$short = array();
		$held  = 0;
		// What the briefing says it left out, as it stands so far: the room it needs is kept free while cutting.
		$said = function () use ( &$left, &$short, &$held ) {
			return $left || $short || $held ? array_filter( array(
				'counts'       => $left,
				'held_stories' => $held, // the held stories Who's on what lost; every agent is still there
				'shortened'    => $short,
				'note'         => 'The briefing is kept short, so these lists lost their last items (the counts), Who\'s on what lost some agents\' last held stories (held_stories) but kept every agent, and these docs are cut to their start (shortened). get_briefing(project, full: true) gives every part; list_stories, get_briefing with only (a lane, questions, downloads or team), search and get_doc give each part.',
			) ) : null;
		};
		// The core memory is never cut, so it is outside the budget: everything else fits MAX_BYTES as before.
		$over = function () use ( &$b, $said ) {
			$note = $said();
			return strlen( (string) wp_json_encode( array_diff_key( $b, array( 'core_memory' => true ) ) ) ) + ( $note ? strlen( (string) wp_json_encode( $note ) ) + 12 : 0 ) > self::MAX_BYTES;
		};
		$trim = function ( array $lists, int $keep ) use ( &$b, &$left, $over ) {
			while ( $over() ) {
				$longest = null;
				$most    = 0;
				foreach ( $lists as $k ) {
					$n = empty( $b[ $k ] ) || count( $b[ $k ] ) <= $keep ? 0 : strlen( (string) wp_json_encode( $b[ $k ] ) );
					if ( $n > $most ) {
						$most    = $n;
						$longest = $k;
					}
				}
				if ( null === $longest ) {
					return;
				}
				array_pop( $b[ $longest ] );
				$left[ $longest ] = ( $left[ $longest ] ?? 0 ) + 1;
			}
		};
		foreach ( self::TIERS as $tier ) {
			$trim( $tier, 0 );
		}
		foreach ( array( 'vision', 'rules' ) as $doc ) {
			if ( $over() && ! empty( $b[ $doc ]['body'] ) && mb_strlen( $b[ $doc ]['body'] ) > self::DOC_START ) {
				$b[ $doc ]['body'] = rtrim( mb_substr( $b[ $doc ]['body'], 0, self::DOC_START ) ) . '...';
				$b[ $doc ]['rest'] = "This is the start of the $doc doc. Read all of it with get_doc (slug \"$doc\").";
				$short[]           = $doc;
			}
		}
		$trim( array( 'next_up' ), self::NEXT_UP_KEPT );
		// Who's on what is never in a tier: every agent stays, and only as a last resort does the agent holding the most
		// lose its last held stories, down to the one it is on.
		while ( $over() ) {
			$most = null;
			foreach ( $b['team'] as $i => $t ) {
				if ( count( $t['stories'] ) > 1 && ( null === $most || count( $t['stories'] ) > count( $b['team'][ $most ]['stories'] ) ) ) {
					$most = $i;
				}
			}
			if ( null === $most ) {
				break;
			}
			array_pop( $b['team'][ $most ]['stories'] );
			++$held;
		}
		if ( $said() ) {
			$b['left_out'] = $said();
		}
		return $b;
	}

	/**
	 * The session briefing (DSP-105): what the Dispatch hook puts into every session in a project's repo at start,
	 * resume, clear and after compaction, as plain lines under SESSION_BYTES (about 1,700 tokens; Claude Code takes up
	 * to 10,000 characters from a hook). It leads with the project's Dispatch core memory, whole and never cut (DSP-168);
	 * then who the agent is, its next step, its own and assigned stories, the start of the rules, who's on what, and the
	 * titles (never the bodies) of the latest decisions and notes. When it is too long, the rest is cut, never the core
	 * memory: notes first, then decisions, then the team, in what SESSION_BYTES leaves after it (REST_MIN at least).
	 */
	const SESSION_BYTES = 6000;
	const REST_MIN      = 1500;

	public static function session( Actor $actor, string $project_key ): string {
		return self::session_text( self::get( $actor, $project_key, true ) );
	}

	/** The session briefing's text from a whole briefing (get with full: true). */
	public static function session_text( array $b ): string {
		$key  = $b['project']['key'];
		$line = fn( array $s ) => "{$s['key']} {$s['title']} ({$s['status']})";
		$head = array(
			"Dispatch: {$key} ({$b['project']['name']}). You are {$b['you']['agent']}. This short briefing was put in by the Dispatch hook; get_briefing(\"{$key}\") has the rest, so call it only for more.",
			'Next step: ' . $b['next_step'],
		);
		$size = $b['project']['measured_size'] ?? null;
		if ( $size ) { // DSP-131: every agent sizes its finished story in the project's unit
			$head[] = "Measured size: in {$size['unit']}" . ( '' !== $size['how'] ? ', counted as: ' . rtrim( $size['how'], '. ' ) : '' ) . '. Give it as size on check_in done.';
		}
		if ( $b['stuck'] && self::leads( $b ) ) {
			$head[] = self::stuck_line( $b['stuck'] );
		}
		$asked = $b['open_questions'];
		if ( $asked ) { // DSP-143: the board keeps them so none is lost; the owner answers them in the conversation
			$oldest = $asked[0]; // open ones come oldest first
			$head[] = 'Questions waiting on the owner: ' . count( $asked ) . " (oldest Q{$oldest['id']} on {$oldest['story']}). When the owner is here, put them to the owner in chat, the oldest first (the question prompt where there is one), and record each answer with answer_question, saying it was given in chat; never answer one yourself.";
		}
		if ( ! empty( $b['downloads_waiting'] ) ) { // DSP-159: the owner fetches them on the Assets page (DSP-243)
			$head[] = "Downloads waiting on the owner: {$b['downloads_waiting']}, on the project's Assets page (/p/$key/assets/); get_briefing with only: downloads lists them.";
		}
		foreach ( $b['your_downloads']['downloaded'] ?? array() as $d ) {
			$head[] = "Downloaded for you (Q{$d['id']}): {$d['what']}, put at {$d['answer']}" . ( $d['note'] ? " ({$d['note']})" : '' ) . '.';
		}
		$mine = array_merge( array_map( $line, $b['your_claims'] ), array_map( fn( $s ) => $line( $s ) . ', assigned to you', $b['assigned_to_you'] ) );
		if ( $mine ) {
			$head[] = 'Yours: ' . implode( '; ', $mine ) . '.';
		}
		if ( $b['rules'] ) {
			$rules  = preg_replace( '/^#[^\n]*\n/', '', ltrim( $b['rules']['body'] ) );
			$head[] = 'Rules, the start (get_doc "rules" for all): ' . Search::snippet( $rules, '', 400 );
		}
		$lists = array(
			'team'      => array( "Who's on what", array_map( fn( $t ) => $t['agent'] . ': ' . implode( ', ', array_map( $line, $t['stories'] ) ), $b['team'] ) ),
			'decisions' => array( 'Decisions (get_doc with note for one)', array_map( fn( $n ) => "#{$n['id']} {$n['title']}", $b['decisions'] ) ),
			'notes'     => array( 'Notes (get_doc with note for one)', array_map( fn( $n ) => "#{$n['id']} {$n['title']}", $b['recent_notes'] ) ),
		);
		$text = function () use ( $head, &$lists ) {
			$out = $head;
			foreach ( $lists as $l ) {
				if ( $l[1] ) {
					$out[] = $l[0] . ': ' . implode( '; ', $l[1] ) . '.';
				}
			}
			return implode( "\n", $out );
		};
		$core   = $b['core_memory'] ? sprintf( CoreMemory::HEADING, $key ) . "\n" . implode( "\n", $b['core_memory'] ) . "\n" : '';
		$budget = max( self::SESSION_BYTES - strlen( $core ), self::REST_MIN );
		foreach ( array( 'notes', 'decisions', 'team' ) as $cut ) {
			while ( strlen( $text() ) > $budget && $lists[ $cut ][1] ) {
				array_pop( $lists[ $cut ][1] );
			}
		}
		$out = $text();
		return $core . ( strlen( $out ) > $budget ? mb_strcut( $out, 0, $budget - 3 ) . '...' : $out );
	}

	/**
	 * The stories paused, in Review or Blocked with nothing on them for STUCK_HOURS and no open question to the owner
	 * (DSP-142): waiting, and no one asked. The oldest first, at most STUCK_SHOWN.
	 */
	private static function stuck( int $project_id, string $key ): array {
		$rows = Db::rows(
			"SELECT s.number, s.title, s.status, s.updated_at FROM {stories} s
			WHERE s.project_id = %d AND s.type <> 'epic' AND s.status IN ('paused', 'review', 'blocked') AND s.updated_at < %s
				AND NOT EXISTS (SELECT 1 FROM {questions} q WHERE q.story_id = s.id AND q.status = 'open')
				AND " . Questions::NO_OPEN_DOWNLOAD . "
			ORDER BY s.updated_at, s.number LIMIT %d",
			$project_id, gmdate( 'Y-m-d H:i:s', time() - self::STUCK_HOURS * HOUR_IN_SECONDS ), self::STUCK_SHOWN
		);
		return array_map( fn( $r ) => array(
			'key'         => "$key-{$r['number']}",
			'title'       => $r['title'],
			'status'      => $r['status'],
			'quiet_hours' => (int) floor( ( time() - strtotime( $r['updated_at'] . ' UTC' ) ) / HOUR_IN_SECONDS ),
		), $rows );
	}

	/** The stuck stories in a line, with what to do about them. */
	private static function stuck_line( array $stuck ): string {
		$labels = array( 'paused' => 'paused', 'review' => 'in Review', 'blocked' => 'Blocked' );
		return 'Stuck, waiting on nobody: ' . implode( '; ', array_map( fn( $s ) => "{$s['key']} {$s['title']} ({$labels[ $s['status'] ]}, quiet {$s['quiet_hours']}h)", $stuck ) )
			. '. If one waits on the owner (a test only they can run, a decision, access), ask_owner saying exactly what to do; otherwise move it on.';
	}

	/** Whether this briefing is for the project's lead: the agent named as its lead, or anyone when none is named. */
	private static function leads( array $b ): bool {
		$lead = (string) ( $b['project']['lead'] ?? '' );
		return '' === $lead || 0 === strcasecmp( $lead, (string) $b['you']['agent'] );
	}

	/** One line on what this agent should do now, in the order the workflow wants things done. */
	private static function next_step( Actor $actor, string $key, array $b, array $mine, array $counts ): string {
		foreach ( $mine as $s ) {
			if ( 'active' === $s['status'] ) {
				return "You have {$s['key']} ({$s['title']}) checked out. Read it with get_story, carry on, and log_work as you go; check_in when you stop.";
			}
		}
		// DSP-142: the lead hears of stories stuck with no one asked, whatever it does next.
		$step = self::next_work( $actor, $key, $b, $mine, $counts );
		return $b['stuck'] && self::leads( $b ) ? $step . ' ' . self::stuck_line( $b['stuck'] ) : $step;
	}

	private static function next_work( Actor $actor, string $key, array $b, array $mine, array $counts ): string {
		// Named to review it (DSP-33): a finished story waits on this agent, before new work.
		if ( $b['to_review'] ) {
			$s = $b['to_review'][0];
			return "{$s['key']} ({$s['title']}) waits for your review: read it with get_story, check it against what done means and the review checklist (the Review section of the rules doc), then move it to Done, or back (move to active, with a note on what's missing).";
		}
		// Handed over by the owner or lead (DSP-28): before a paused story of its own or anything it would pick.
		if ( $b['assigned_to_you'] ) {
			$s = $b['assigned_to_you'][0];
			return "{$s['key']} ({$s['title']}) is assigned to you: check_out {$s['key']} and read it with get_story. Assigned work comes before your own picks.";
		}
		foreach ( $mine as $s ) {
			if ( 'paused' === $s['status'] ) {
				$why = $s['time_uncertain'] ? ' It was paused automatically after going quiet.' : '';
				return "You hold {$s['key']} ({$s['title']}), paused.$why check_out to carry on, or check_in hand_back if someone else should.";
			}
		}
		$hint = null === $b['vision'] ? " There's no vision doc yet: write one with update_doc (slug \"vision\") once you know what the project is for." : '';
		$rest = array_filter( array_keys( $b['still_to_set_up'] ?? array() ), fn( $k ) => 'vision' !== $k );
		if ( $rest ) {
			$names = array( 'rules' => 'a rules doc', 'decisions' => 'recorded decisions', 'anchors' => 'an anchors doc' );
			$list  = array_map( fn( $k ) => $names[ $k ], array_values( $rest ) );
			$last  = array_pop( $list );
			$hint .= ' Still to set up: ' . ( $list ? implode( ', ', $list ) . " and $last" : $last ) . ' (still_to_set_up says which step of the guide\'s "Bringing a project in" covers each).';
		}
		$own    = array_column( $mine, 'key' );
		$theirs = array_values( array_filter( $b['review'], fn( $s ) => ! in_array( $s['key'], $own, true ) && ( null === $s['assigned_to'] || 0 === strcasecmp( $s['assigned_to'], (string) ( $s['claim']['agent'] ?? '' ) ) ) ) ); // not one named for another reviewer (DSP-33)
		// Where agents close their own work, your own story in Review comes first: no one else is waiting to.
		$own_review = array_values( array_filter( $mine, fn( $s ) => 'review' === $s['status'] ) );
		if ( $own_review && ! $b['project']['review'] ) {
			return "Your {$own_review[0]['key']} ({$own_review[0]['title']}) waits in Review. Agents close their own work in this project, so you review it yourself: read it with get_story and check the work against what done means, then move it to Done with a note saying what you checked (it is marked self-reviewed), or back (move to active, with what is missing) to rework it.$hint";
		}
		if ( $theirs ) {
			return "{$theirs[0]['key']} waits for review by someone other than its author: read it with get_story, then move it to Done, or back (move to active, with a note on what's missing).$hint";
		}
		if ( $b['next_up'] ) {
			return "Next in the queue is {$b['next_up'][0]['key']} ({$b['next_up'][0]['title']}). check_out(next: true) takes it, or pick a better fit from the Ready list and check_out that.$hint";
		}
		if ( $counts['inbox'] ) {
			return "Nothing is Ready. {$counts['inbox']} " . ( 1 === $counts['inbox'] ? 'story waits' : 'stories wait' ) . " in Inbox: triage them (type, body, points, confidence, reason) so they can be worked.$hint";
		}
		if ( ! empty( $b['records']['tracking'] ) ) { // DSP-253: a tracking project's work is its records
			$type = strtolower( $b['records']['type'] );
			$by   = array_filter( $b['records']['by_status'] );
			$have = $by ? implode( ', ', array_map( fn( $st, $n ) => "$n $st", array_keys( $by ), $by ) ) : 'none yet';
			$first = array_key_first( $b['records']['by_status'] );
			return "$key tracks {$type}s ($have). record(project: \"$key\", where: \"Status = $first\") lists the ones at the start; record(project, title) adds one; record(project, id, note, fields, status) records what was found.$hint";
		}
		return "Nothing is waiting in $key. Add stories with add_story, or break an epic into pieces.$hint";
	}

	/** Whether a story is assigned to an agent other than this one. */
	private static function elsewhere( array $s, Actor $actor ): bool {
		return null !== $s['assigned_to'] && mb_strtolower( $s['assigned_to'] ) !== mb_strtolower( $actor->agent );
	}

	/** Stories assigned to someone (by now, only this agent) ahead of the rest, each group keeping queue order. */
	private static function yours_first( array $stories ): array {
		return array_merge( array_values( array_filter( $stories, fn( $s ) => null !== $s['assigned_to'] ) ), array_values( array_filter( $stories, fn( $s ) => null === $s['assigned_to'] ) ) );
	}

	/** A story cut down to a line's worth: enough to choose it, not to do it. */
	/** The first KNOWN_START characters of what we know about a story, when there is some. */
	const KNOWN_START = 300;

	private static function known_start( int $project_id, array $s ): array {
		if ( empty( $s['known_version'] ) ) {
			return array();
		}
		$known = (string) Db::value( 'SELECT known FROM {stories} WHERE project_id = %d AND number = %d', $project_id, (int) substr( strrchr( $s['key'], '-' ), 1 ) );
		return array( 'known' => Search::snippet( $known, '', self::KNOWN_START ) );
	}

	private static function brief( array $s ): array {
		return array(
			'key'           => $s['key'],
			'title'         => $s['title'],
			'status'        => $s['status'],
			'type'          => $s['type'],
			'points'        => $s['points'],
			'order'         => $s['order'],
			'parent'        => $s['parent'],
			'assigned_to'   => $s['assigned_to'],
			'claim'         => $s['claim'] ? array( 'agent' => $s['claim']['agent'], 'user' => $s['claim']['user'], 'since' => $s['claim']['since'] ) : null,
			'time_uncertain' => $s['time_uncertain'],
		) + ( empty( $s['waits_on'] ) ? array() : array( 'waits_on' => $s['waits_on'] ) ); // DSP-27
	}

	/**
	 * The first epic in the queue that isn't broken down yet (nothing under it is Ready or being worked), once fewer
	 * than RUNNING_LOW stories that can be checked out sit ahead of it. A reminder for the lead to ask the owner,
	 * not a signal to begin: the owner says when an epic is broken down (2026-11-30). The standing epic for bugs and
	 * small things (DSP-71) is never broken down, so it never needs the reminder.
	 */
	private static function next_epic( int $project_id, string $key ): ?array {
		$ahead    = 0;
		$standing = (int) Db::value( 'SELECT standing_epic_id FROM {projects} WHERE id = %d', $project_id );
		$rows     = Db::rows( "SELECT id, number, title, type, status FROM {stories} WHERE project_id = %d AND status IN ('inbox','ready','blocked') ORDER BY sort_order IS NULL, sort_order, number", $project_id );
		$totals   = Stories::totals_for( array_column( array_filter( $rows, fn( $r ) => 'epic' === $r['type'] ), 'id' ) );
		foreach ( $rows as $r ) {
			if ( 'epic' !== $r['type'] ) {
				$ahead += 'ready' === $r['status'] ? 1 : 0;
				continue;
			}
			if ( (int) $r['id'] === $standing || $totals[ (int) $r['id'] ]['broken_down'] ) {
				continue;
			}
			if ( $ahead >= self::RUNNING_LOW ) {
				return null;
			}
			$name = "$key-{$r['number']}";
			return array(
				'key'      => $name,
				'title'    => $r['title'],
				'ready_ahead' => $ahead,
				'reminder' => "Only $ahead " . ( 1 === $ahead ? 'story' : 'stories' ) . " can be checked out ahead of $name ({$r['title']}). Lead: ask the owner whether to start breaking it down (ask_owner on $name), and break it down only on their word.",
			);
		}
		return null;
	}

	/**
	 * What a project still lacks from the guide's "Bringing a project in" (DSP-90), keyed by what is missing, each one
	 * line naming the step that covers it (DSP-94). Empty once the vision, rules and anchors docs exist and a decision
	 * is recorded. The docs are found by their slugs, as the vision always has been: vision, rules, anchors.
	 */
	private static function still_to_set_up( array $b, array $counts ): array {
		$slugs   = array_column( $b['docs'], 'slug' );
		$step    = fn( int $n, string $what ) => "Step $n of \"Bringing a project in\" (get_guide): $what";
		$missing = array();
		if ( null === $b['vision'] ) {
			$missing['vision'] = $step( 2, 'the vision doc, update_doc with slug "vision": what the project is for and its principles.' );
		}
		if ( ! in_array( 'rules', $slugs, true ) ) {
			$missing['rules'] = $step( 3, 'the rules doc, update_doc with slug "rules": the process rules (reviews, tests, deploys, who may do what).' );
		}
		if ( ! $b['decisions'] ) {
			$missing['decisions'] = $step( 4, 'no decisions recorded yet; record each standing permission and gate with record_decision.' );
		}
		// A tracking project (DSP-253) sizes no stories until it has finished some: no anchors asked for till then.
		if ( ! in_array( 'anchors', $slugs, true ) && ! ( ! empty( $b['records']['tracking'] ) && ! $counts['done'] ) ) {
			$missing['anchors'] = $step( 5, 'the anchors doc, update_doc with slug "anchors": 4 to 6 finished pieces of past work, sized after the fact.' )
				. ( $counts['done'] ? '' : ' With no finished stories yet, size against the guide\'s Points table until some are done, then make them the anchors.' );
		}
		return $missing;
	}

	/**
	 * The rules doc for the top of the briefing: its text, or its start and where to read the rest when it is long.
	 */
	private static function rules( array $doc ): array {
		$body = $doc['body'];
		$more = mb_strlen( $body ) > self::RULES_LENGTH;
		return array(
			'body'       => $more ? rtrim( mb_substr( $body, 0, self::RULES_LENGTH ) ) . '...' : $body,
			'version'    => (int) $doc['version'],
			'updated_at' => Projects::iso( $doc['updated_at'] ),
		) + ( $more ? array( 'rest' => 'This is the start of the rules doc. Read all of it with get_doc (slug "rules").' ) : array() );
	}

	/**
	 * The anchors doc first (every estimate is compared with it), then the rules doc, then the rest as they were.
	 */
	private static function anchors_first( array $docs ): array {
		$rank = fn( $d ) => array( 'anchors' => 0, 'rules' => 1 )[ $d['slug'] ] ?? 2;
		usort( $docs, fn( $a, $b ) => $rank( $a ) <=> $rank( $b ) );
		return $docs;
	}
}
