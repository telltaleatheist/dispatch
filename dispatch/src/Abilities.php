<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Service\Assets;
use Dispatch\Service\Attachments;
use Dispatch\Service\Briefing;
use Dispatch\Service\CoreMemory;
use Dispatch\Service\Docs;
use Dispatch\Service\Entries;
use Dispatch\Service\Knowledge;
use Dispatch\Service\Memory;
use Dispatch\Service\Links;
use Dispatch\Service\Names;
use Dispatch\Service\Transcripts;
use Dispatch\Service\Estimates;
use Dispatch\Service\Ideas;
use Dispatch\Service\Notes;
use Dispatch\Service\Plan;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Questions;
use Dispatch\Service\Search;
use Dispatch\Service\Stories;
use Dispatch\Service\Team;
use Dispatch\Service\TestRuns;
use Dispatch\Service\Tokens;
use Dispatch\Service\Updates;
use Dispatch\Service\Workflow;

/**
 * Every Dispatch operation as a WordPress ability (the Abilities API in core since 6.9). Each one has an input
 * schema, a permission check and a callback that calls the service layer. WordPress serves them over REST, and the
 * MCP Adapter turns them into the MCP tools agents call (Mcp.php). A refusal comes back as a WP_Error carrying the
 * service's plain message.
 */
final class Abilities {

	const CATEGORY = 'dispatch';
	/** The input naming a helper, which every tool takes (helper_input()). */
	const HELPER   = 'helper';
	/** The input naming the agent, for a session that can't send the X-Dispatch-Agent header (agent_input()). */
	const AGENT    = 'agent';

	public static function hook(): void {
		add_action( 'wp_abilities_api_categories_init', array( self::class, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( self::class, 'register' ) );
	}

	public static function register_category(): void {
		wp_register_ability_category( self::CATEGORY, array(
			'label'       => 'Dispatch',
			'description' => 'The project tracker: stories, triage, claims, reviews, docs, notes, search.',
		) );
	}

	public static function register(): void {
		foreach ( self::tools() + self::hook_tools() + self::rest_only() + self::retired() as $tool => $t ) {
			wp_register_ability( self::ability_name( $tool ), array(
				'label'               => $t['label'],
				'description'         => $t['description'],
				'category'            => self::CATEGORY,
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => $t['input'] + array( self::AGENT => self::agent_input(), self::HELPER => self::helper_input() ),
					'required'             => $t['required'],
					'additionalProperties' => ! empty( $t['loose'] ), // a retired tool takes any input, to say what replaced it
					'default'              => array(), // a call with no input at all is an empty one
				),
				'permission_callback' => array( self::class, 'permitted' ),
				'execute_callback'    => fn( $input = null ) => self::run( $t['run'], self::lists( $t['input'], is_array( $input ) ? $input : array() ) ),
				'meta'                => array(
					'show_in_rest' => true,
					'annotations'  => array(
						'readonly'    => $t['readonly'],
						'destructive' => false,
						'idempotent'  => $t['readonly'] || $t['idempotent'],
					),
				),
			) );
		}
	}

	/**
	 * The input every tool takes, added here once rather than tool by tool (DSP-50): the name of the helper (a
	 * subagent) making the call, so the call is recorded as "<session's name> / <helper>".
	 */
	public static function helper_input(): array {
		return array(
			'type'        => 'string',
			'description' => 'Helpers only: the name your lead gave.',
		);
	}

	/**
	 * The other input every tool takes (DSP-82): the agent's own name, for a session that can't set the
	 * X-Dispatch-Agent header, like chat in the Claude app. Same rules as the header; a header that sends a name wins.
	 */
	public static function agent_input(): array {
		return array(
			'type'        => 'string',
			'description' => 'Your agent name, if you send no header.', // the header's name is in the guide
		);
	}

	/**
	 * One page of list_stories: the stories, how many match in all, and next_offset while more are left. A page is
	 * capped (an agent can't hold a whole project); offset reaches every one.
	 */
	private static function stories_page( Actor $actor, array $in ): array {
		[ $limit, $offset ] = Service\Rows::limits( $in );
		if ( ! empty( $in['queue'] ) ) { // the open stories in the order they come next, a page of them
			$queue = Queue::queue( $actor, $in['project'], (string) ( $in['query'] ?? '' ) );
			return Service\Rows::page( 'queue', Service\Rows::rows( array_slice( $queue, $offset, $limit ), $in, true ), count( $queue ), $offset, $in );
		}
		$filters = array_intersect_key( $in, array_flip( array( 'status', 'mine', 'needs_owner', 'startable', 'area', 'query', 'waits_on' ) ) ) + array( 'limit' => $limit, 'offset' => $offset );
		Service\Meaning::$last = null;
		$stories = Stories::list( $actor, $in['project'], $filters );
		$several = 1 !== count( (array) ( $in['status'] ?? array() ) ); // one status: each row's would say it again
		return Service\Rows::page( 'stories', Service\Rows::rows( $stories, $in, $several ), Stories::count( $actor, $in['project'], $filters ), $offset, $in ) + self::by_words();
	}

	/** An answer to a query that went by words alone says so (DSP-187). */
	private static function by_words(): array {
		return 'words' === Service\Meaning::$last ? array( 'by' => Service\Meaning::WORDS_ONLY ) : array();
	}

	/** "get_briefing" becomes the ability "dispatch/get-briefing". */
	public static function ability_name( string $tool ): string {
		return 'dispatch/' . str_replace( '_', '-', $tool );
	}

	/**
	 * Anyone with a Dispatch role. A plain yes or no: WordPress replaces a permission check's own message with a
	 * generic one, so the checks with something to say (a missing agent name, a rule) run in run(), where the
	 * service's plain message reaches the agent.
	 */
	public static function permitted( $input = null ): bool {
		return current_user_can( Roles::READ );
	}

	/**
	 * Inputs that take a list arrive as a list. WordPress's input check accepts a word or a comma-separated string
	 * where a list is expected ("comment", "ready, active") but passes it on unchanged, so it is split here, once for
	 * every tool (DSP-49).
	 */
	public static function lists( array $schema, array $in ): array {
		foreach ( $schema as $name => $def ) {
			if ( ! isset( $in[ $name ] ) || is_array( $in[ $name ] ) || ! in_array( 'array', (array) ( $def['type'] ?? '' ), true ) ) {
				continue;
			}
			$in[ $name ] = is_string( $in[ $name ] ) ? wp_parse_list( $in[ $name ] ) : array( $in[ $name ] );
		}
		return $in;
	}

	/**
	 * Calls the service as the current actor (named after the helper, when one is given); a Dispatch\Error becomes a
	 * WP_Error with the same plain message.
	 */
	public static function run( callable $fn, array $in ) {
		try {
			$helper = isset( $in[ self::HELPER ] ) ? (string) $in[ self::HELPER ] : null;
			$agent  = isset( $in[ self::AGENT ] ) ? (string) $in[ self::AGENT ] : null;
			unset( $in[ self::HELPER ], $in[ self::AGENT ] );
			return $fn( Actor::current( $helper, $agent ), $in );
		} catch ( Error $e ) {
			return $e->to_wp_error();
		}
	}

	/**
	 * Calls for the Dispatch hook, not for agents: REST abilities that the MCP server doesn't list, so an agent never
	 * sees them as tools (it can't count its own tokens, so it never reports them).
	 */
	public static function hook_tools(): array {
		$n     = fn( string $d ) => array( 'type' => array( 'integer', 'string' ), 'description' => $d );
		$where = array(
			'project' => array( 'type' => 'string', 'description' => 'The project key, from the repo\'s .dispatch file.' ),
			'remote'  => array( 'type' => 'string', 'description' => 'The repo\'s git remote, when it has no .dispatch file.' ),
		);
		return array(
			'record_tokens' => array(
				'label'       => 'Record measured tokens',
				'description' => 'Sent by the Dispatch hook after a check-in: the tokens the checked-out stretch used, read from the session transcript.',
				'input'       => array(
					'key'         => array( 'type' => 'string', 'description' => 'The story key.' ),
					'input'       => $n( 'Input tokens.' ),
					'output'      => $n( 'Output tokens.' ),
					'cache_read'  => $n( 'Cache read tokens.' ),
					'cache_write' => $n( 'Cache creation tokens.' ),
					'cache_write_1h' => $n( 'The part of cache_write written to the 1-hour cache; left out when the transcript didn\'t say (DSP-117).' ),
					'models'      => array( 'type' => 'string', 'description' => 'The models seen, comma-separated.' ),
					'uncertain'   => array( 'type' => 'boolean', 'description' => 'The stretch spanned sessions, or began out of the hook\'s sight.' ),
					'dispatch'    => $n( 'Dispatch\'s own share: tokens of its calls, results, skill and tool descriptions (DSP-100).' ),
					'session'     => array( 'type' => 'string', 'description' => 'The session the stretch ended in, to average per session.' ),
					'busy_seconds' => $n( 'The time the agent was busy in the stretch: the transcript\'s gaps under 15 minutes, summed (DSP-46).' ),
					'review'      => array( 'type' => 'boolean', 'description' => 'The stretch was a review, closed as reviews_closed said (DSP-119).' ),
					'tests'       => array( 'type' => 'string', 'description' => 'The test runs in the stretch, as JSON: a list of {command, seconds, whole, passed, at} (DSP-120).' ),
					'subagent'    => array( 'type' => 'boolean', 'description' => 'The stretch was read from a subagent\'s own transcript: a helper\'s work, not the session\'s (DSP-160).' ),
				),
				'required'    => array( 'key', 'input', 'output', 'cache_read', 'cache_write' ),
				'run'         => fn( $a, $in ) => Tokens::record( $a, $in['key'], $in, $in['models'] ?? '', ! empty( $in['uncertain'] ), $in['dispatch'] ?? null, (string) ( $in['session'] ?? '' ), $in['busy_seconds'] ?? null, ! empty( $in['review'] ), $in['tests'] ?? null, ! empty( $in['subagent'] ) ),
				'readonly'    => false,
				'idempotent'  => false,
			),
			'activity' => array(
				'label'       => 'Activity',
				'description' => 'Sent by the Dispatch hook while an agent works (an edit, at most every few minutes; a session\'s end) and as a session starts (start: true): keeps the Active stories the agent holds from going quiet, and at a start resumes their clock and says what it holds (DSP-132).',
				'input'       => array(
					'project' => array( 'type' => 'string', 'description' => 'The project key, from the repo\'s .dispatch file; left out, every project.' ),
					'start'   => array( 'type' => 'boolean', 'description' => 'A session is starting.' ),
				),
				'required'    => array(),
				'run'         => fn( $a, $in ) => Workflow::activity( $a, ! empty( $in['start'] ), (string) ( $in['project'] ?? '' ) ),
				'readonly'    => false,
				'idempotent'  => false,
			),
			// The repo a hook call is about (DSP-105, DSP-87).
			'session_briefing' => array(
				'label'       => 'Session briefing',
				'description' => 'Sent by the Dispatch hook at session start: a short briefing of the project named, or of the one whose repo is this git remote; empty text when there is none (DSP-105).',
				'input'       => array(
					'project' => array( 'type' => 'string', 'description' => 'The project key, from the repo\'s .dispatch file.' ),
					'remote'  => array( 'type' => 'string', 'description' => 'The repo\'s git remote, when it has no .dispatch file.' ),
				),
				'required'    => array(),
				'run'         => function ( $a, $in ) {
					$key = trim( (string) ( $in['project'] ?? '' ) );
					$key = '' !== $key ? $key : Projects::by_repo( $a, (string) ( $in['remote'] ?? '' ) );
					if ( null === $key ) {
						return array( 'project' => null, 'text' => '' );
					}
					// Whether the project keeps transcripts (DSP-107): the hook sends one at session end only when it was on here.
					$p = Projects::get( $a, $key );
					// Its test commands (DSP-120): the hook times the Bash calls that run one.
					return array( 'project' => strtoupper( $key ), 'text' => Briefing::session( $a, $key ), 'transcripts' => $p['transcripts'], 'test_commands' => $p['test_commands'] );
				},
				'readonly'    => true,
				'idempotent'  => true,
			),
			// Before an agent's Write or Edit of a CLAUDE.md (DSP-171): whether its repo is a Dispatch project's.
			'repo_project' => array(
				'label'       => 'Repo\'s project',
				'description' => 'Sent by the Dispatch hook: the project whose repo this is, by its .dispatch key or git remote; null when none.',
				'input'       => $where,
				'required'    => array(),
				'run'         => fn( $a, $in ) => array( 'project' => self::project_of( $a, $in ) ),
				'readonly'    => true,
				'idempotent'  => true,
			),
			'memory_file' => array(
				'label'       => 'Memory file',
				'description' => 'Sent by the Dispatch hook at session start: the MEMORY.md to write into the memory folder of a repo that is a Dispatch project\'s, from the project\'s memories, the same for every agent on it (DSP-87, DSP-173), and the file of each memory it lists, in full (DSP-110); project null and no text when the repo is none.',
				'input'       => $where,
				'required'    => array(),
				'run'         => function ( $a, $in ) {
					$key = self::project_of( $a, $in );
					return null === $key ? array( 'project' => null, 'text' => '' ) : array( 'project' => $key, 'text' => Memory::file_text( $a, $key ), 'files' => Memory::files( $a, $key ) );
				},
				'readonly'    => true,
				'idempotent'  => true,
			),
			'memory_filed' => array(
				'label'       => 'Memory filed',
				'description' => 'Sent by the Dispatch hook after an agent writes in a memory folder: files what it wrote into the project\'s memories, or a project note (DSP-87). Answers what was done and the new MEMORY.md.',
				'input'       => $where + array(
					'file'    => array( 'type' => 'string', 'description' => 'The file\'s name in the memory folder.' ),
					'content' => array( 'type' => 'string', 'description' => 'The file\'s whole text.' ),
					'files'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'The other files in the memory folder.' ),
				),
				'required'    => array( 'file', 'content' ),
				'run'         => function ( $a, $in ) {
					$key = self::project_of( $a, $in );
					if ( null === $key ) {
						return array( 'project' => null, 'done' => array(), 'text' => '' );
					}
					return array( 'project' => $key ) + Memory::filed( $a, $key, (string) $in['file'], (string) $in['content'], (array) ( $in['files'] ?? array() ) );
				},
				'readonly'    => false,
				'idempotent'  => false,
			),
			'transcript_upload' => array(
				'label'       => 'Keep a transcript',
				'description' => 'Sent by the Dispatch hook at session end, only for a project that keeps transcripts (DSP-107): the session\'s transcript, condensed, scrubbed and gzipped.',
				'input'       => $where + array(
					'session'    => array( 'type' => 'string', 'description' => 'The session id.' ),
					'gzip'       => array( 'type' => 'string', 'description' => 'The condensed transcript, gzipped, in base64.' ),
					'stories'    => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'The stories the session worked on.' ),
					'started_at' => array( 'type' => 'string', 'description' => 'When it started.' ),
					'ended_at'   => array( 'type' => 'string', 'description' => 'When it ended.' ),
					'cut'        => array( 'type' => 'boolean', 'description' => 'Cut to fit the size cap.' ),
				),
				'required'    => array( 'session', 'gzip' ),
				'run'         => function ( $a, $in ) {
					$key = self::project_of( $a, $in );
					if ( null === $key ) {
						throw new Error( 'not_found', 'That repo is no Dispatch project\'s.', 404 );
					}
					$gz = base64_decode( (string) $in['gzip'], true );
					if ( false === $gz ) {
						throw new Error( 'invalid', 'gzip is base64.', 400 );
					}
					return Transcripts::store( $a, $key, (string) $in['session'], $gz, $in );
				},
				'readonly'    => false,
				'idempotent'  => true,
			),
			'agent_name' => array(
				'label'       => 'Name a session',
				'description' => 'Sent by the Dispatch hook at the start of a session that has no agent name (DSP-101): hands out "<KEY> dev N", the first this person\'s agents aren\'t using. The person or the lead can rename it.',
				'input'       => $where,
				'required'    => array(),
				'run'         => function ( $a, $in ) {
					$key = self::project_of( $a, $in );
					return array( 'project' => $key, 'name' => null === $key ? null : Names::hand_out( $a, $key ) );
				},
				'readonly'    => false,
				'idempotent'  => false,
			),
			// For a project's transcripts page (DSP-107): the owner turns keeping them on or off.
			'keep_transcripts' => array(
				'label'       => 'Keep transcripts',
				'description' => 'Turns keeping a project\'s session transcripts on or off. The owner\'s call.',
				'input'       => array( 'project' => array( 'type' => 'string', 'description' => 'The project key.' ), 'on' => array( 'type' => 'boolean', 'description' => 'Keep them.' ) ),
				'required'    => array( 'project', 'on' ),
				'run'         => fn( $a, $in ) => Transcripts::keep( $a, (string) $in['project'], ! empty( $in['on'] ) && 'false' !== $in['on'] ),
				'readonly'    => false,
				'idempotent'  => true,
			),
			// Agents change a project's memories through MEMORY.md's lines (DSP-87); a deleted line, or this, asks the owner to remove one (DSP-175).
			'remove_memory' => array(
				'label'       => 'Ask to remove a memory',
				'description' => 'Asks the project\'s owner to remove one of its memories (m<id>): it stays until they strike it on the Memories page.',
				'input'       => array( 'id' => $n( 'The memory\'s number.' ) ),
				'required'    => array( 'id' ),
				'run'         => function ( $a, $in ) {
					return array( 'removal_asked' => (int) $in['id'], 'new' => Memory::ask_remove( $a, (int) $in['id'] ) );
				},
				'readonly'    => false,
				'idempotent'  => false,
			),
			// For the review boxes on a project's Memories page (DSP-170): its owner, or its lead, keeps one, strikes one, or undoes a strike.
			'keep_memory' => array(
				'label'       => 'Keep a memory',
				'description' => 'Marks one of a project\'s memories (m<id>) reviewed and kept. The owner\'s, or the lead\'s at the owner\'s word.',
				'input'       => array( 'id' => $n( 'The memory\'s number.' ) ),
				'required'    => array( 'id' ),
				'run'         => fn( $a, $in ) => Memory::keep( $a, (int) $in['id'] ),
				'readonly'    => false,
				'idempotent'  => false,
			),
			'strike_memory' => array(
				'label'       => 'Strike a memory',
				'description' => 'Strikes one of a project\'s memories (m<id>): it leaves the project\'s MEMORY.md for every agent and is never kept again there from an agent\'s copy.',
				'input'       => array( 'id' => $n( 'The memory\'s number.' ) ),
				'required'    => array( 'id' ),
				'run'         => fn( $a, $in ) => Memory::strike( $a, (int) $in['id'] ),
				'readonly'    => false,
				'idempotent'  => false,
			),
			'unstrike_memory' => array(
				'label'       => 'Undo striking a memory',
				'description' => 'Brings back a struck memory (m<id>), as it was.',
				'input'       => array( 'id' => $n( 'The memory\'s number.' ) ),
				'required'    => array( 'id' ),
				'run'         => fn( $a, $in ) => Memory::unstrike( $a, (int) $in['id'] ),
				'readonly'    => false,
				'idempotent'  => false,
			),
		);
	}

	/** The project a hook call names: by its key (a .dispatch file), else by the repo's git remote; null when none. */
	/**
	 * comment with a file (DSP-43): "name\nbase64" kept on the story with the comment. Returns the story, its files
	 * listed.
	 */
	private static function attach( Actor $a, string $key, string $file, string $body ): array {
		$parts = explode( "\n", ltrim( $file ), 2 );
		$data  = 2 === count( $parts ) ? base64_decode( preg_replace( '/\s+/', '', $parts[1] ), true ) : false;
		if ( false === $data ) {
			throw new Error( 'invalid', 'file is the file\'s name, a newline, then its bytes in base64 (base64 -i FILE).', 400 );
		}
		Attachments::add( $a, $key, $parts[0], $data, $body );
		return Stories::get( $a, $key );
	}

	/** list_projects: your own and the shared ones, saying how many of other people's private ones were left out. */
	private static function projects( Actor $a, bool $all ): array {
		$out    = array( 'projects' => Projects::list( $a, $all ) );
		$others = $all ? 0 : count( Projects::others( $a ) );
		if ( $others ) {
			$out['others'] = "Left out: other people's private projects ($others). all: true lists them too.";
		}
		return $out;
	}

	/**
	 * A write tool's answer without the text the caller just sent (DSP-176): a doc or note is one get_doc or get_note
	 * away, and sending it back cost its size again in the agent's context on every save.
	 */
	private static function without_body( array $out ): array {
		unset( $out['body'] );
		return $out;
	}

	private static function project_of( Actor $a, array $in ): ?string {
		$key = trim( (string) ( $in['project'] ?? '' ) );
		$key = '' !== $key ? Projects::get( $a, $key )['key'] : Projects::by_repo( $a, (string) ( $in['remote'] ?? '' ) );
		return null === $key ? null : strtoupper( $key );
	}

	/** The tools that change a story and answer with a short receipt, not the story (DSP-102). */
	const BRIEF = array( 'add_story', 'triage', 'check_in', 'move', 'log_work', 'comment', 'assign', 'edit_story' );
	/** The line every check_in answer ends with (DSP-104): a few dozen tokens a check-in. */
	const REMEMBER = 'Anything the person said this stretch (a wish, a bug, a decision, an answer) that isn\'t in Dispatch yet? File it now.';

	/** What a check-in done without its change says (DSP-38): a warning, never a refusal. */
	const NO_CHANGE = 'No commit, branch or PR linked: pass commit on check_in, or link it, for the reviewer.';

	/** check_in, then the commit or branch it names linked on the story (DSP-38). */
	private static function checked_in( Actor $a, array $in ): array {
		$given = trim( (string) ( $in['commit'] ?? '' ) );
		if ( '' !== $given ) {
			Links::clean( Links::change_kind( $given ), $given ); // a bad one is refused before the story moves
		}
		$hindsight = $in['hindsight'] ?? null;
		if ( null !== $hindsight && '' !== $hindsight ) { // DSP-138: refused before the story moves
			if ( 'done' !== str_replace( array( ' ', '-' ), '_', strtolower( trim( (string) $in['how'] ) ) ) ) {
				throw new Error( 'invalid', 'hindsight goes with how: done, when you know what the work turned out to be.', 400 );
			}
			Service\Estimates::hindsight_check( $a, $in['key'], $hindsight );
		}
		$size = $in['size'] ?? null;
		if ( null !== $size && '' !== $size ) { // DSP-131: refused before the story moves
			if ( 'done' !== str_replace( array( ' ', '-' ), '_', strtolower( trim( (string) $in['how'] ) ) ) ) {
				throw new Error( 'invalid', 'size goes with how: done, when the work is finished.', 400 );
			}
			Service\Measure::check( $a, $in['key'], $size );
		}
		$story = Workflow::check_in( $a, $in['key'], $in['how'], $in['note'], ! empty( $in['override'] ) );
		if ( null !== $size && '' !== $size ) {
			Service\Measure::record( $a, $in['key'], $size, '', true );
		}
		if ( null !== $hindsight && '' !== $hindsight ) {
			Service\Estimates::hindsight( $a, $in['key'], $hindsight );
		}
		if ( '' !== $given ) {
			Links::link( $a, $in['key'], Links::change_kind( $given ), $given );
		}
		return $story + Service\Reviews::pending_for( $a );
	}

	/**
	 * A check-in done says who reviews it and brings the project's review checklist (DSP-33), so the author checks
	 * the same things before handing it over.
	 */
	private static function review( Actor $a, array $in ): array {
		if ( 'done' !== str_replace( array( ' ', '-' ), '_', strtolower( trim( (string) ( $in['how'] ?? '' ) ) ) ) ) {
			return array();
		}
		$row  = Service\Stories::row( $a, $in['key'] );
		$list = Service\Docs::review_checklist( (int) $row['project_id'] );
		$out  = array( 'reviewer' => $row['assigned_agent'] ?: 'another agent, ideally (the owner or lead names one with assign); closing it yourself is allowed, marked self-reviewed' );
		if ( '' === $list ) {
			return $out;
		}
		// DSP-183: the checklist whole only where another agent reviews, and once per agent in an MCP session; else a line.
		// A call with no session id (DSP-212) is kept by user, agent and project for a stretch (CHECKLIST_STRETCH).
		$review  = ! Db::value( 'SELECT one_agent FROM {projects} WHERE id = %d', $row['project_id'] );
		$session = Actor::mcp_session();
		$seen    = 'dispatch_checklist_' . md5( $a->user_id . "\n" . $a->agent . "\n" . $session . "\n" . $row['project_id'] );
		if ( ! $review || get_transient( $seen ) ) {
			return $out + array( 'review_checklist' => self::CHECKLIST_SEEN );
		}
		set_transient( $seen, 1, '' === $session ? self::CHECKLIST_STRETCH : DAY_IN_SECONDS );
		return $out + array( 'review_checklist' => $list );
	}

	/** What a check-in done says in place of the checklist it doesn't send again (DSP-183). */
	const CHECKLIST_SEEN = 'Check it against the Review section of the rules doc (get_doc rules).';

	/** How long a session with no MCP session id goes before the whole checklist comes again (DSP-212): a stretch. */
	const CHECKLIST_STRETCH = 4 * HOUR_IN_SECONDS;

	/** The warning a check-in done gets when the story has no commit, branch or PR linked (DSP-38). */
	/**
	 * A check-in done with no hindsight asks for it in a line (DSP-138): never required, so an agent that doesn't know of
	 * it still checks in.
	 */
	private static function hindsight_ask( Actor $a, array $in ): array {
		if ( 'done' !== str_replace( array( ' ', '-' ), '_', strtolower( trim( (string) ( $in['how'] ?? '' ) ) ) ) ) {
			return array();
		}
		$row = Service\Stories::row( $a, $in['key'] );
		if ( 'epic' === $row['type'] || null !== $row['hindsight_points'] || null === $row['points'] ) {
			return array();
		}
		$key = "{$row['pkey']}-{$row['number']}";
		// Kept short: every check-in answer has a byte budget (DSP-102); the guide says what hindsight means. DSP-246: what
		// its measured work puts it at on the one scale, to judge against.
		$measured = Service\Scale::of_story( (int) $row['id'] );
		return array( 'hindsight' => "Size in hindsight? edit_story($key, hindsight: N)" . ( null === $measured ? '' : "; its measured work says $measured." ) );
	}

	private static function no_change_warning( Actor $a, array $in ): array {
		$done = 'done' === str_replace( array( ' ', '-' ), '_', strtolower( trim( (string) ( $in['how'] ?? '' ) ) ) );
		return $done && ! Links::has_change( (int) Service\Stories::row( $a, $in['key'] )['id'] ) ? array( 'warning' => self::NO_CHANGE ) : array();
	}
	/** The tools that start work: the story as an agent begins it (Stories::start), so no get_story is needed after. */
	const START = array( 'check_out', 'quick_job' );

	/**
	 * The tools, by MCP name. Lists come back wrapped in an object ({"stories": [...]}), since an MCP tool's
	 * structured result must be an object.
	 */
	/**
	 * The tool list's version (DSP-121): from 2 on, tools and inputs are only ever added, never renamed or removed, but
	 * for one: in 3, experiment became record (DSP-249), when experiments became records.
	 */
	const TOOLS_VERSION = 3;

	/**
	 * The tools folded into others in tools_version 2 (DSP-121), each with the call that does it now. They stay callable
	 * over MCP, out of the tool list, and answer with that call instead of working.
	 */
	const RETIRED = array(
		'check_out_next'   => 'check_out(next: true, project, area)',
		'get_queue'        => 'list_stories(project, queue: true)',
		'list_questions'   => 'get_briefing(project, only: "questions")',
		'get_team'         => 'get_briefing(project, only: "team")',
		'get_note'         => 'get_doc(note: its number)',
		'unassign'         => 'assign(key, to: "", note)',
		'set_epic'         => 'edit_story(key, epic)',
		'retype'           => 'edit_story(key, type, note; pieces to split)',
		'estimate'         => 'edit_story(key, points, confidence, reason)',
		'update_knowledge' => 'edit_story(key, known, note)',
		'complete_untimed' => 'move(key, to: "done", untimed: true, note)',
		'create_project'   => 'update_project(project, create: true, name)',
		'share_project'    => 'update_project(project, share or unshare: the person)',
		'experiment'       => 'record(project, id, title, note, parent, link, epic): experiments are records now, E3 is R3',
	);

	/** The retired tools, each answering with what replaced it. */
	public static function retired(): array {
		$out = array();
		foreach ( self::RETIRED as $old => $new ) {
			$out[ $old ] = array(
				'label'       => "Retired: $old",
				'description' => "Retired: use $new.",
				'input'       => array(),
				'required'    => array(),
				'readonly'    => false,
				'idempotent'  => false,
				'loose'       => true,
				'run'         => function () use ( $old, $new ) {
					throw new Error( 'retired', "$old is retired (tools_version " . self::TOOLS_VERSION . "): use $new. get_guide(section: \"" . strstr( $new, '(', true ) . '") explains it.', 410 );
				},
			);
		}
		return $out;
	}

	/** Abilities served over REST and MCP but left out of the tool list: get_updates, read by watchers and scripts. */
	public static function rest_only(): array {
		$s = fn( string $d ) => array( 'type' => 'string', 'description' => $d );
		$i = fn( string $d ) => array( 'type' => 'integer', 'description' => $d );
		$project = $s( 'Project key, like APP.' );
		$ids     = array( 'type' => 'array', 'items' => array( 'type' => array( 'integer', 'string' ) ), 'description' => 'The assets\' Q numbers.' );
		$t = fn( string $label, string $description, array $input, array $required, callable $run, bool $readonly = false, bool $idempotent = false ) =>
			compact( 'label', 'description', 'input', 'required', 'run', 'readonly', 'idempotent' );
		return array(
			'get_updates'    => $t( 'Get updates', 'What changed in a project, oldest first. Pass back its cursor as since for what came after; when more is true, call again.',
				array( 'project' => $project, 'since' => $i( 'The cursor from your last call (0: from the start).' ), 'kinds' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => Updates::KINDS ), 'description' => 'Only these kinds of event.' ), 'by_agent' => $s( 'Only events by this agent.' ), 'story' => $s( 'Only this story\'s events (its questions and comments included).' ), 'limit' => $i( 'At most this many events (default 50, at most 200).' ) ), array( 'project' ),
				fn( $a, $in ) => Updates::get( $a, $in['project'], isset( $in['since'] ) ? (int) $in['since'] : null, $in['kinds'] ?? array(), $in['by_agent'] ?? null, $in['story'] ?? null, isset( $in['limit'] ) ? (int) $in['limit'] : null ), true ),
			// For a project's test runner, and the hook's background runs (DSP-130): over REST, never a tool, so the tool list stays in budget.
			'report_test_run' => $t( 'Report a test run', 'Records one test run, from start to end, on a story: its test time, and the part of it its agent waited.',
				array(
					'key'        => $s( 'The story; left out, the one you have checked out.' ),
					'started_at' => $s( 'When the run started, ISO 8601 in UTC.' ),
					'ended_at'   => $s( 'When it ended.' ),
					'seconds'    => array( 'type' => array( 'integer', 'number', 'string' ), 'description' => 'How long it ran, when the runner timed it.' ),
					'passed'     => array( 'type' => array( 'boolean', 'string', 'null' ), 'description' => 'Whether it passed; left out when unknown.' ),
					'command'    => $s( 'The test command and its arguments.' ),
					'whole'      => array( 'type' => 'boolean', 'description' => 'It ran the whole suite.' ),
					'id'         => $s( 'The runner\'s own id for the run, so a run sent twice is kept once.' ),
					'source'     => array( 'type' => 'string', 'enum' => array( 'report', 'background' ), 'description' => 'background when the Dispatch hook sends it.' ),
				),
				array( 'started_at' ), fn( $a, $in ) => TestRuns::report( $a, $in ) ),
			// What the plan's week is worth in tokens (DSP-157): the owner's reading of the usage bar, with every machine's count.
			'record_plan_reading' => $t( 'Record a plan reading', 'The owner\'s reading of the plan\'s weekly usage bar, with the tokens every machine on the plan used since the reset.',
				array(
					'plan'     => $s( 'The plan, like "Max $200, shared".' ),
					'reset_at' => $s( 'The week\'s reset, ISO 8601 in UTC.' ),
					'read_at'  => $s( 'When the bar was read.' ),
					'percent'  => array( 'type' => array( 'number', 'string' ), 'description' => 'The bar\'s percentage of the week.' ),
					'machines' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ), 'description' => 'Each machine\'s plan-window --json output.' ),
					'how'      => $s( 'How it was measured.' ),
					'notes'    => $s( 'Anything else worth keeping.' ),
				),
				array( 'plan', 'reset_at', 'read_at', 'percent', 'machines' ), fn( $a, $in ) => Plan::record( $a, $in ) ),
			// The Assets page's folders (DSP-243): the owner's, on the website, never tools, so the tool list stays in budget.
			'asset_folder' => $t( 'Asset folder', 'Makes a folder for a project\'s assets (name), renames one (folder and name) or deletes one (folder and delete; what it held goes back to Unfiled).',
				array( 'project' => $project, 'folder' => $i( 'The folder\'s id.' ), 'name' => $s( 'Its name, like "Game models".' ), 'delete' => array( 'type' => 'boolean', 'description' => 'Delete it.' ) ),
				array( 'project' ), fn( $a, $in ) => Assets::folder( $a, $in ) ),
			'move_assets' => $t( 'Move assets', 'Moves assets (their Q numbers) into a folder, or with folder 0 back to Unfiled.',
				array( 'project' => $project, 'ids' => $ids, 'folder' => $i( 'The folder\'s id; 0 for Unfiled.' ) ),
				array( 'project', 'ids' ), fn( $a, $in ) => Assets::move( $a, $in['project'], $in['ids'], (int) ( $in['folder'] ?? 0 ) ), false, true ),
			'answer_assets' => $t( 'Answer assets', 'Marks several assets at once with one answer: downloaded (answer: where they were put) or wont_get (answer: why). All or none.',
				array( 'project' => $project, 'ids' => $ids, 'outcome' => array( 'type' => 'string', 'enum' => array( 'downloaded', 'wont_get' ) ), 'answer' => $s( 'Where they were put, or why not.' ), 'note' => $s( 'A note for each.' ) ),
				array( 'project', 'ids', 'answer' ), fn( $a, $in ) => Assets::answer( $a, $in['project'], $in['ids'], (string) ( $in['outcome'] ?? '' ), (string) $in['answer'], (string) ( $in['note'] ?? '' ) ) ),
		);
	}

	/** get_briefing, or with only, just its questions or its team. */
	private static function briefing( Actor $a, array $in ): array {
		switch ( $in['only'] ?? '' ) {
			case 'questions': // the open ones, or those of status, a page at a time as rows (DSP-188, DSP-190)
				[ $limit, $offset ] = Service\Rows::limits( $in );
				$asked = Questions::list( $a, $in['project'], (string) ( $in['status'] ?? '' ) ?: 'open' );
				return Service\Rows::page( 'questions', array_map( array( Service\Rows::class, 'question' ), array_slice( $asked, $offset, $limit ) ), count( $asked ), $offset, $in );
			case 'downloads': // DSP-159: the files asked of the owner, open first, newest first
				return array( 'downloads' => Questions::list( $a, $in['project'], 'all', null, 'download' ) );
			case 'team':
				return array( 'team' => Team::get( $a, $in['project'] ) );
			case 'calibration': // DSP-182: the full briefing sends its summary
				return array( 'calibration' => Service\Calibration::get( $a, $in['project'] ) );
			case 'needs_owner': // DSP-188: a lane, a page at a time, as list_stories gives it
				return self::stories_page( $a, array( 'project' => $in['project'], 'needs_owner' => true, 'status' => Briefing::NEEDS_OWNER ) + array_intersect_key( $in, array( 'offset' => 1 ) ) );
			case 'active':
			case 'paused':
			case 'review':
			case 'blocked':
				return self::stories_page( $a, array( 'project' => $in['project'], 'status' => array( $in['only'] ) ) + array_intersect_key( $in, array( 'offset' => 1 ) ) );
		}
		return Briefing::get( $a, $in['project'], ! empty( $in['full'] ), true );
	}

	/** get_doc: a note by its number, or a doc by its slug. */
	private static function doc( Actor $a, array $in ): array {
		if ( isset( $in['note'] ) ) {
			return Notes::get( $a, (int) $in['note'] );
		}
		if ( '' === trim( (string) ( $in['project'] ?? '' ) ) || '' === trim( (string) ( $in['slug'] ?? '' ) ) ) {
			throw new Error( 'invalid', 'Give project and slug for a doc, or note for a note.', 400 );
		}
		return Docs::get( $a, $in['project'], $in['slug'], isset( $in['version'] ) ? (int) $in['version'] : null );
	}

	/** check_out: a review, the top of the queue (next), or the story named; never a story nobody named. */
	private static function checked_out( Actor $a, array $in ): array {
		$key = trim( (string) ( $in['key'] ?? '' ) );
		if ( ! empty( $in['review'] ) && '' !== $key ) {
			return Service\Reviews::open( $a, $key );
		}
		$out = self::claimed( $a, $in, $key );
		// When real work starts, the project's Dispatch core memory comes first in the answer, whole (DSP-168).
		$core = CoreMemory::lines_for( (string) ( $out['project'] ?? '' ) );
		return ( $core ? array( 'core_memory' => $core ) : array() ) + $out;
	}

	/** check_out's story: the top of the queue (next), or the one named. */
	private static function claimed( Actor $a, array $in, string $key ): array {
		if ( ! empty( $in['next'] ) ) {
			if ( '' === trim( (string) ( $in['project'] ?? '' ) ) ) {
				throw new Error( 'invalid', 'next: true takes the top of a project\'s queue: say which project.', 400 );
			}
			return Queue::check_out_next( $a, $in['project'], (string) ( $in['area'] ?? '' ) ) + Service\Reviews::pending_for( $a );
		}
		if ( '' === $key ) {
			throw new Error( 'invalid', 'Name the story with key, or pass next: true with project to take the top of its queue.', 400 );
		}
		return Workflow::check_out( $a, $key, ! empty( $in['override'] ), $in['note'] ?? '' ) + Service\Reviews::pending_for( $a );
	}

	/** move with untimed: a story finished outside Dispatch, closed straight to Done. */
	private static function untimed( Actor $a, array $in ): array {
		if ( 'done' !== strtolower( trim( (string) $in['to'] ) ) ) {
			throw new Error( 'invalid', 'untimed closes a story finished outside Dispatch: pass to: "done".', 400 );
		}
		return Workflow::complete_untimed( $a, $in['key'], $in['note'] ?? '' );
	}

	/**
	 * edit_story: each change given, in one transaction, so a refused one saves nothing: the type (an epic's pieces
	 * split it), the epic, a new estimate, the title and body, then what we know.
	 */
	private static function edited( Actor $a, array $in ): array {
		return Db::transaction( function () use ( $a, $in ) {
			$key  = $in['key'];
			$note = (string) ( $in['note'] ?? '' );
			$did  = false;
			if ( isset( $in['type'] ) ) {
				isset( $in['pieces'] ) && 'epic' === strtolower( trim( $in['type'] ) ) ? Stories::split( $a, $key, $in['pieces'], $note ) : Stories::retype( $a, $key, $in['type'], $note );
				$did = true;
			}
			if ( array_key_exists( 'epic', $in ) ) {
				Stories::set_parent( $a, $key, (string) $in['epic'] );
				$did = true;
			}
			if ( ! empty( $in['rescope'] ) ) {
				Estimates::rescope( $a, $key, (string) ( $in['points'] ?? '' ), (string) ( $in['reason'] ?? '' ) );
				$did = true;
			} elseif ( isset( $in['points'] ) || isset( $in['confidence'] ) || isset( $in['reason'] ) ) {
				Estimates::estimate( $a, $key, (string) ( $in['points'] ?? '' ), (string) ( $in['confidence'] ?? '' ), (string) ( $in['reason'] ?? '' ) );
				$did = true;
			}
			if ( isset( $in['title'] ) || isset( $in['body'] ) ) {
				Stories::edit( $a, $key, $in['title'] ?? null, $in['body'] ?? null, $note );
				$did = true;
			}
			if ( isset( $in['known'] ) ) {
				Knowledge::update( $a, $key, $in['known'], $note );
				$did = true;
			}
			if ( array_key_exists( 'size', $in ) ) {
				Service\Measure::record( $a, $key, $in['size'], $note );
				$did = true;
			}
			if ( array_key_exists( 'hindsight', $in ) ) {
				Service\Estimates::hindsight( $a, $key, $in['hindsight'] );
				$did = true;
			}
			if ( ! $did ) {
				throw new Error( 'invalid', 'Say what to change: title, body, known, type, epic, size, hindsight, or points with confidence and reason.', 400 );
			}
			return Stories::get( $a, $key );
		} );
	}

	/** get_story: reading a story in Review may open a review stretch (DSP-134), said in the answer. */
	private static function read_story( Actor $a, array $story ): array {
		$opened = Service\Reviews::on_read( $a, $story );
		if ( $opened ) {
			$story['review'] = Service\Reviews::of_story( (int) Stories::row( $a, $story['key'] )['id'] );
		}
		return $story + $opened;
	}

	/** update_project: create it, share it with or take a person off, and change the fields given. */
	private static function project_changed( Actor $a, array $in ): array {
		if ( ! empty( $in['create'] ) ) {
			if ( '' === trim( (string) ( $in['name'] ?? '' ) ) ) {
				throw new Error( 'invalid', 'create needs the project\'s name.', 400 );
			}
			return Projects::create( $a, $in['project'], $in['name'], $in['description'] ?? '', isset( $in['private'] ) ? (bool) $in['private'] : null, ! empty( $in['review'] ) );
		}
		$out = null;
		foreach ( array( 'share' => false, 'unshare' => true ) as $field => $stop ) {
			if ( '' !== trim( (string) ( $in[ $field ] ?? '' ) ) ) {
				$out = Projects::share( $a, $in['project'], $in[ $field ], $stop );
			}
		}
		if ( ! empty( $in['records'] ) ) { // DSP-248: the record type, statuses, tracking and fields
			$out = array( 'records' => Service\Records::settings( $a, $in['project'], $in['records'] ) );
		}
		$fields = array_intersect_key( $in, array_flip( array( 'description', 'name', 'status', 'review', 'one_agent', 'private', 'repo', 'github_repos', 'areas', 'lead', 'test_commands', 'size_unit', 'size_how', 'size_total' ) ) );
		return $fields || null === $out ? Projects::update( $a, $in['project'], $fields ) + ( $out ?? array() ) : $out;
	}

	public static function tools(): array {
		$s = fn( string $d ) => array( 'type' => 'string', 'description' => $d );
		$i = fn( string $d ) => array( 'type' => 'integer', 'description' => $d );
		$b = fn( string $d ) => array( 'type' => 'boolean', 'description' => $d );

		$project  = $s( 'Project key, like APP.' );
		$key      = $s( 'Story key, like APP-142.' );
		$size     = array( 'type' => array( 'number', 'string' ), 'description' => 'In the project\'s size unit.' );
		$note     = $s( 'Why, in a sentence.' );
		$override = $b( 'Owner: past a refused rule, with a note.' );
		$body     = $s( 'What happens, what should, and what done means.' );
		$tags     = array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Words to group it.' );
		$points   = array( 'type' => array( 'string', 'integer' ), 'description' => '1, 2, 3, 5, 8, 13, 21 or 34, against the anchors.' );
		$hindsight = array( 'type' => array( 'string', 'integer' ), 'description' => 'Points, knowing what the work was.' );
		$conf     = $s( 'How sure the estimate is: low, medium or high.' );
		$reason   = $s( 'Why this size: which anchor it is like, what is unknown.' );
		$type     = $s( 'Like story, bug, chore or overhead.' );
		$full     = $b( 'true: all of it.' );
		$areas    = $s( 'Its areas, comma-separated.' ); // the parts of a project (DSP-26)
		$area     = $s( 'Only this area.' );

		$t = fn( string $label, string $description, array $input, array $required, callable $run, bool $readonly = false, bool $idempotent = false ) =>
			compact( 'label', 'description', 'input', 'required', 'run', 'readonly', 'idempotent' );

		$tools = array(
			// Reading.
			'whoami'         => $t( 'Who am I', 'Step 0 of every session: who Dispatch sees you as, where the name came from, and whether you can write.',
				array(), array(),
				fn( $a, $in ) => $a->whoami() + array( 'tools_version' => self::TOOLS_VERSION ), true ),
			'get_guide'      => $t( 'Read the guide', 'The reference by section: none gives the contents, section one part (a heading or tool), full: true all.',
				array( 'section' => $s( 'A heading or tool name.' ), 'full' => $full ), array(),
				fn( $a, $in ) => Guide::part( $in['section'] ?? '', ! empty( $in['full'] ) ), true ),
			'get_briefing'   => $t( 'Get the briefing', 'Start here: a project in one call, each list 10 rows and its count. only: one list, paged; full: true adds the rest.',
				array( 'project' => $project, 'full' => $full, 'only' => array( 'type' => 'string', 'enum' => array( 'questions', 'downloads', 'team', 'calibration', 'active', 'paused', 'review', 'blocked', 'needs_owner' ) ), 'offset' => $i( 'With only: next page.' ), 'status' => $s( 'Questions: answered, all.' ) ), array( 'project' ),
				fn( $a, $in ) => self::briefing( $a, $in ), true ),
			'list_projects'  => $t( 'List projects', 'Every project you can see: key, privacy, members, standing epic and story counts.',
				array( 'all' => $b( 'Owner: others\' private ones too.' ) ), array(),
				fn( $a, $in ) => self::projects( $a, ! empty( $in['all'] ) ), true ),
			'list_stories'   => $t( 'List stories', 'A project\'s stories in board order, 10 rows of key and title at a time (fields adds some, full: true all): page with offset or narrow with query. queue: true, in queue order.',
				array( 'project' => $project, 'status' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'inbox, ready, active, review, done, blocked or wontdo.' ), 'mine' => $b( 'Only yours.' ), 'needs_owner' => $b( 'Only those waiting on the owner.' ), 'startable' => $b( 'Only what you can start now.' ), 'area' => $area, 'query' => $s( 'Words in its title or body.' ), 'waits_on' => array( 'type' => 'string', 'enum' => array( 'none' ), 'description' => 'none: Blocked on nothing.' ), 'limit' => $i( 'At most this many (10; 500 the most).' ), 'offset' => $i( 'Skip this many: next_offset from the last call.' ), 'queue' => $b( 'The queue, place 1 next.' ), 'fields' => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => Service\Rows::FIELDS ) ), 'full' => $full ), array( 'project' ),
				fn( $a, $in ) => self::stories_page( $a, $in ), true ),
			'get_story'      => $t( 'Get a story', 'One story to pick up cold: what we know, body, estimate, time, the latest timeline, long entries cut (full: true for all, whole).',
				array( 'key' => $key, 'full' => $full ), array( 'key' ),
				fn( $a, $in ) => self::read_story( $a, Stories::get( $a, $in['key'], ! empty( $in['full'] ) ) ), true ),
			'search'         => $t( 'Search', 'One search across the project\'s stories, docs, notes, ideas and records, best first, with excerpts.',
				array( 'project' => $project, 'query' => $s( 'Words, or what it is about.' ), 'kinds' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Any of story, doc, note, idea, record.' ), 'limit' => $i( 'At most this many.' ) ), array( 'project', 'query' ),
				fn( $a, $in ) => array( 'results' => array_map( fn( $h ) => array_diff_key( $h, array( 'score' => 0 ) ), Search::run( $a, $in['project'], $in['query'], $in['kinds'] ?? array(), (int) ( $in['limit'] ?? 20 ) ) ) ) + self::by_words(), true ),
			'get_doc'        => $t( 'Read a doc or note', 'Reads a project\'s doc by slug (an older one by version), or a note by its number.',
				array( 'project' => $project, 'slug' => $s( 'Like vision or deploy.' ), 'version' => $i( 'An older version.' ), 'note' => $i( 'A note\'s number.' ) ), array(),
				fn( $a, $in ) => self::doc( $a, $in ), true ),

			// Working.
			'check_out'      => $t( 'Check out a story', 'Starts work and its clock: key (Ready, or yours Paused or Blocked), next: true for the queue\'s top, review: true to review. Answers with the story: no get_story after.',
				array( 'key' => $key, 'next' => $b( 'The top of project\'s queue.' ), 'project' => $project, 'area' => $area, 'review' => $b( 'Review it instead.' ), 'override' => $override, 'note' => $note ), array(),
				fn( $a, $in ) => self::checked_out( $a, $in ) ),
			'quick_job'      => $t( 'Start a quick job', 'A quick ask in one call: adds the story, triages it at 1 point and checks it out to you. check_in when done.',
				array( 'project' => $project, 'title' => $s( 'One line.' ), 'epic' => $s( 'Its epic. Default: the standing one.' ), 'body' => $s( 'The person\'s words. Default: the title.' ) ), array( 'project', 'title' ),
				fn( $a, $in ) => Workflow::quick_job( $a, $in['project'], $in['title'], $in['epic'] ?? null, $in['body'] ?? '' ) + Service\Reviews::pending_for( $a ) ),
			'check_in'       => $t( 'Check in a story', 'Stops the clock, with where things stand. how: done (to Review), pause (stays yours), hand_back (to Ready) or review.',
				array( 'key' => $key, 'how' => array( 'type' => 'string', 'enum' => array( 'done', 'pause', 'hand_back', 'review' ) ), 'note' => $s( 'What\'s done, what\'s left, what the next one needs.' ), 'override' => $b( 'Owner: another agent\'s story.' ), 'commit' => $s( 'Its commit or branch.' ), 'size' => $size, 'hindsight' => $hindsight ), array( 'key', 'how', 'note' ),
				fn( $a, $in ) => self::checked_in( $a, $in ) ),
			'log_work'       => $t( 'Log work', 'Records what you did, found and left on a story, specific enough for the next agent to pick it up.',
				array( 'key' => $key, 'body' => $s( 'What you did and found, and what is left.' ) ), array( 'key', 'body' ),
				fn( $a, $in ) => Entries::log_work( $a, $in['key'], $in['body'] ) ),
			'comment'        => $t( 'Comment', 'Adds a comment to a story\'s timeline: a question, an answer, a review remark.',
				array( 'key' => $key, 'body' => $s( 'The comment.' ), 'file' => $s( 'A file to keep with it: its name, a newline, its base64.' ) ), array( 'key', 'body' ),
				fn( $a, $in ) => isset( $in['file'] ) && '' !== $in['file'] ? self::attach( $a, $in['key'], (string) $in['file'], $in['body'] ) : Entries::comment( $a, $in['key'], $in['body'] ) ),
			'link'           => $t( 'Link to its work', 'Links a story to its commit, branch, pr, issue, release, test result or url.',
				array( 'key' => $key, 'kind' => array( 'type' => 'string', 'enum' => array_keys( Links::KINDS ) ), 'target' => $s( 'The hash, name, #number, tag, result or URL.' ), 'note' => $s( 'What it is, if not plain.' ), 'remove' => $b( 'Take it off.' ) ), array( 'key', 'kind', 'target' ),
				fn( $a, $in ) => Links::link( $a, $in['key'], $in['kind'], $in['target'], $in['note'] ?? '', ! empty( $in['remove'] ) ) ),
			'move'           => $t( 'Move a story', 'Moves a story to ready, active, review, done, blocked or wontdo; untimed: true closes work done outside Dispatch.',
				array( 'key' => $key, 'to' => $s( 'ready, active, review, done, blocked or wontdo.' ), 'note' => $note, 'waits_on' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Keys it waits on.' ), 'untimed' => $b( 'Done outside Dispatch.' ), 'override' => $override ), array( 'key', 'to' ),
				fn( $a, $in ) => ! empty( $in['untimed'] ) ? self::untimed( $a, $in ) : Workflow::move( $a, $in['key'], $in['to'], $in['note'] ?? '', ! empty( $in['override'] ), (array) ( $in['waits_on'] ?? array() ) ) ),

			// Shaping stories.
			'add_story'      => $t( 'Add a story', 'Adds a story to the Inbox under its epic; with points, confidence, reason and body it is triaged into Ready.',
				array( 'project' => $project, 'title' => $s( 'One line.' ), 'body' => $body, 'type' => $type, 'epic' => $s( 'Its epic\'s key.' ), 'points' => $points, 'confidence' => $conf, 'reason' => $reason, 'areas' => $areas ), array( 'project', 'title' ),
				fn( $a, $in ) => Db::transaction( function () use ( $a, $in ) {
					if ( isset( $in['points'] ) ) { // triaged in this call: an epic is checked before a key is given out
						Stories::must_have_epic( $a, $in['project'], $in['type'] ?? 'story', $in['epic'] ?? null );
					}
					$story = Stories::add( $a, $in['project'], $in['title'], $in['body'] ?? '', $in['type'] ?? 'story', $in['epic'] ?? null );
					if ( isset( $in['areas'] ) ) {
						Stories::set_areas( $a, $story['key'], $in['areas'] ); // DSP-26
					}
					return isset( $in['points'] ) || ( 'epic' === ( $in['type'] ?? '' ) && isset( $in['reason'] ) )
						? Estimates::triage( $a, $story['key'], $in['type'] ?? 'story', $in['body'] ?? '', (string) ( $in['points'] ?? '' ), $in['confidence'] ?? '', $in['reason'] ?? '' )
						: Stories::get( $a, $story['key'] );
				} ) ),
			'triage'         => $t( 'Triage a story', 'Moves an Inbox story to Ready: type, body (what done means), points, confidence, reason and epic.',
				array( 'key' => $key, 'type' => $type, 'body' => $body, 'points' => $points, 'confidence' => $conf, 'reason' => $reason, 'epic' => $s( 'Its epic\'s key.' ), 'areas' => $areas ), array( 'key', 'type', 'body' ),
				fn( $a, $in ) => Db::transaction( function () use ( $a, $in ) {
					if ( isset( $in['areas'] ) ) {
						Stories::set_areas( $a, $in['key'], $in['areas'] ); // DSP-26
					}
					return Estimates::triage( $a, $in['key'], $in['type'], $in['body'], (string) ( $in['points'] ?? '' ), $in['confidence'] ?? '', $in['reason'] ?? '', $in['epic'] ?? null );
				} ) ),
			'edit_story'     => $t( 'Change a story', 'Changes what is given: title, body, what we know, type (with pieces to split), epic, or a new estimate.',
				array( 'key' => $key, 'title' => $s( 'One line.' ), 'body' => $s( 'The whole new body.' ), 'known' => $s( 'The whole picture now: what we know.' ), 'type' => $type, 'pieces' => $s( 'To split: JSON [{title,points,confidence,reason,body}].' ), 'epic' => $s( 'Its epic\'s key; "" takes it out.' ), 'points' => $points, 'confidence' => $conf, 'reason' => $reason, 'rescope' => $b( 'The work grew: new points, first kept.' ), 'hindsight' => $hindsight, 'size' => $size, 'note' => $s( 'Why, in a sentence.' ) ), array( 'key' ),
				fn( $a, $in ) => self::edited( $a, $in ) ),
			'reorder'        => $t( 'Reorder the queue', 'Puts the listed stories first (or from place start_at), in that order; the rest keep theirs.',
				array( 'project' => $project, 'keys' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ), 'start_at' => $i( 'The first one\'s place (default 1).' ) ), array( 'project', 'keys' ),
				fn( $a, $in ) => array( 'queue' => Queue::reorder( $a, $in['project'], $in['keys'], (int) ( $in['start_at'] ?? 1 ) ) ), false, true ),
			'assign'         => $t( 'Assign a story', 'Owner and lead: hands a Ready story to one agent by its name; to: "" frees it again.',
				array( 'key' => $key, 'to' => $s( 'The agent\'s name, like "app dev 2".' ), 'note' => $s( 'Why, in a sentence.' ) ), array( 'key', 'to', 'note' ),
				fn( $a, $in ) => '' === trim( (string) $in['to'] ) ? Workflow::unassign( $a, $in['key'], $in['note'] ) : Workflow::assign( $a, $in['key'], $in['to'], $in['note'] ), false, true ),

			// Projects.
			'update_project' => $t( 'Change a project', 'Changes the fields given; create: true starts it, share and unshare add or take off a member.',
				array( 'project' => $project, 'create' => $b( 'Start it, with name.' ), 'name' => $s( 'Its name.' ), 'description' => $s( 'What it is.' ), 'status' => $s( 'active, paused or archived.' ), 'review' => $b( 'Another agent reviews work before Done.' ), 'one_agent' => $b( 'Old name: review, reversed.' ), 'private' => $b( 'Only members see it.' ), 'repo' => $s( 'Its git remote.' ), 'areas' => $areas, 'github_repos' => $s( 'GitHub repos it watches: owner/name, comma-separated.' ), 'lead' => $s( 'Its lead agent\'s name.' ), 'test_commands' => $s( 'Its test commands, comma-separated; "" for the usual.' ), 'size_unit' => $s( 'Unit stories are measured in.' ), 'size_how' => $s( 'How to count it.' ), 'size_total' => $size, 'records' => array( 'type' => 'object', 'description' => '{type, statuses, tracking, fields: [{label, type, choices}]}' ), 'share' => $s( 'Add this person: user name or email.' ), 'unshare' => $s( 'Take this person off.' ) ), array( 'project' ),
				fn( $a, $in ) => self::project_changed( $a, $in ), false, true ),

			// The owner, decisions and what's worth knowing.
			'ask_owner'      => $t( 'Ask the owner', 'Puts a question about a story to the owner, with your recommendation; it waits until answered.',
				array( 'key' => $key, 'question' => $s( 'What the owner decides, with the options.' ), 'recommendation' => $s( 'What you recommend, and why.' ), 'download' => array( 'type' => 'object', 'description' => 'To fetch: {url, what, where_wanted}.' ) ), array( 'key', 'question' ),
				fn( $a, $in ) => Questions::ask( $a, $in['key'], $in['question'], $in['recommendation'] ?? '', isset( $in['download'] ) ? (array) $in['download'] : null ) ),
			'answer_question' => $t( 'Answer a question', 'Owner, or the lead passing on the owner\'s words: records the answer on the story\'s timeline.',
				array( 'id' => $i( 'The question\'s number (Q12 is 12).' ), 'answer' => $s( 'The owner\'s words.' ), 'outcome' => array( 'type' => 'string' ), 'note' => array( 'type' => 'string' ) ), array( 'id', 'answer' ),
				fn( $a, $in ) => Questions::answer( $a, (int) $in['id'], $in['answer'], $in['outcome'] ?? '', $in['note'] ?? '' ) ),
			'record_decision' => $t( 'Record a decision', 'A note tagged decision, listed apart in the briefing: what was decided, by whom, and why.',
				array( 'project' => $project, 'title' => $s( 'The decision in one line.' ), 'body' => $s( 'What, by whom, why, and what it rules out.' ), 'key' => $s( 'Its story, if any.' ), 'tags' => $tags, 'replaces' => $i( 'The note it replaces.' ) ), array( 'project', 'title', 'body' ),
				fn( $a, $in ) => self::without_body( Notes::add( $a, $in['project'], $in['title'], $in['body'], array_merge( array( Notes::DECISION ), $in['tags'] ?? array() ), $in['key'] ?? null, isset( $in['replaces'] ) ? (int) $in['replaces'] : null ) ) ),
			'add_note'       => $t( 'Add a note', 'Keeps something worth knowing: how to connect, where a token lives (never the token), a trap.',
				array( 'project' => $project, 'title' => $s( 'One line, as someone would search for it.' ), 'body' => $s( 'No passwords or keys: say where they live.' ), 'tags' => $tags, 'key' => $s( 'Its story, if any.' ), 'replaces' => $i( 'The note it replaces.' ) ), array( 'project', 'title', 'body' ),
				fn( $a, $in ) => self::without_body( Notes::add( $a, $in['project'], $in['title'], $in['body'], $in['tags'] ?? array(), $in['key'] ?? null, isset( $in['replaces'] ) ? (int) $in['replaces'] : null ) ) ),
			// What a project tracks rather than builds, never clocked (DSP-248; experiments until DSP-249).
			'record'         => $t( 'Records', 'Things a project tracks (items, runs), never clocked. title: adds. id and what changes: changes. id: reads. Neither: lists.',
				array( 'project' => $project, 'id' => $s( 'Like R12.' ), 'title' => $s( 'What it is.' ), 'status' => $s( 'One of the project\'s.' ), 'note' => $s( 'Dated, added.' ), 'fields' => array( 'type' => 'object', 'description' => '{label: value}; "" clears.' ), 'parent' => $s( 'Above it; 0: none.' ), 'link' => $s( 'R3,R7; -R3 unlinks.' ), 'epic' => $s( 'Its epic; 0: none.' ), 'file' => $s( 'Name, newline, base64.' ), 'where' => $s( 'Rarity >= R-5; Status = Sold' ), 'sort' => $s( 'Value desc, title' ), 'offset' => $i( 'Next page.' ), 'full' => $full ), array( 'project' ),
				fn( $a, $in ) => Service\Records::tool( $a, $in ) ),
			// A bank of ideas, kept apart from the board (DSP-153).
			'add_ideas'      => $t( 'Add ideas', 'Adds or edits up to 500 ideas in the bank, off the board, to sort.',
				array( 'project' => $project, 'ideas' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ), 'description' => '[{title, body, group, source, number, remove}]' ) ), array( 'project', 'ideas' ),
				fn( $a, $in ) => Ideas::add( $a, $in['project'], $in['ideas'] ), false, true ),
			// The rules every agent on the project keeps (DSP-167); DSP-169's presets join it here.
			'core_memory'    => $t( 'Dispatch core memory', 'A project\'s core memory, the rules every agent keeps, and its owner\'s presets. No do lists it (with preset, reads one); changes are the owner\'s or lead\'s, with permission.',
				array( 'project' => $project, 'do' => array( 'type' => 'string', 'enum' => array_merge( CoreMemory::DOES, Service\CorePresets::DOES ) ), 'n' => $i( 'The item\'s number.' ), 'text' => $s( 'The item: 200 characters or less.' ), 'to' => $i( 'The place it goes.' ), 'permission' => $s( 'The owner\'s words that asked for it.' ), 'preset' => $s( 'A preset\'s name: works on it instead.' ) ), array( 'project' ),
				fn( $a, $in ) => '' === trim( (string) ( $in['do'] ?? '' ) ) ? CoreMemory::list( $a, $in['project'], (string) ( $in['preset'] ?? '' ) ) : CoreMemory::change( $a, $in['project'], $in ) ),
			'update_doc'     => $t( 'Write a doc', 'Creates a doc or saves a new version, with the whole text; the note says what changed. Keep "vision" current.',
				array( 'project' => $project, 'slug' => $s( 'Like vision or deploy.' ), 'body' => $s( 'The whole text (Markdown).' ), 'note' => $s( 'What changed and why.' ), 'title' => $s( 'A title, new or changed.' ) ), array( 'project', 'slug', 'body' ),
				fn( $a, $in ) => self::without_body( Docs::update( $a, $in['project'], $in['slug'], $in['body'], $in['note'] ?? '', $in['title'] ?? null ) ) + array( 'note' => trim( (string) ( $in['note'] ?? '' ) ) ), false, true ),
		);
		// The tools that change a story answer briefly (DSP-102): sending the whole story back on every call was most
		// of what Dispatch cost a session (DSP-100's readback). Starting work still brings the body and the latest
		// timeline entries; get_story gives the rest.
		foreach ( self::BRIEF as $name ) {
			$run                   = $tools[ $name ]['run'];
			$tools[ $name ]['run'] = fn( $a, $in ) => Stories::brief( $run( $a, $in ) );
		}
		// Sizing a story says how estimates like it have missed, when they have by much (DSP-140).
		foreach ( array( 'triage', 'add_story' ) as $name ) {
			$run                   = $tools[ $name ]['run'];
			$tools[ $name ]['run'] = fn( $a, $in ) => ( fn( $out ) => $out + Service\Calibration::hint( $a, $out ) )( $run( $a, $in ) );
		}
		// Each check-in asks once whether anything the person said is still only in the conversation (DSP-104).
		$run                      = $tools['check_in']['run'];
		$tools['check_in']['run'] = fn( $a, $in ) => $run( $a, $in ) + self::no_change_warning( $a, $in ) + self::hindsight_ask( $a, $in ) + self::review( $a, $in ) + array( 'remember' => self::REMEMBER );
		foreach ( self::START as $name ) {
			$run                   = $tools[ $name ]['run'];
			$tools[ $name ]['run'] = fn( $a, $in ) => Stories::start( $run( $a, $in ) );
		}
		return $tools;
	}
}
