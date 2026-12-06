<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * The Dispatch MCP server, served by WordPress's MCP Adapter plugin at /wp-json/mcp/dispatch. It lists Dispatch's
 * tools by name (get_briefing, check_out, ...) and nothing else: the adapter's own default server, with its generic
 * discover-and-run tools, is turned off.
 */
final class Mcp {

	const INSTRUCTIONS = 'Dispatch is the shared project tracker for a project\'s owner and their agents. Start every session with whoami (who you are, and whether you can write; if you can\'t, restart as it says), then get_briefing for your project: it has the vision, the docs, recent notes, who holds what, and what to do next. Work one story at a time: check_out the story you are best suited to (or next: true for the top of the queue) right when you start, read it with get_story, log_work as you go (specific enough for the next agent to pick it up), and check_in whenever you stop: done the moment it is finished, pause or hand_back otherwise. Only checked-out time counts. Then you move it to done yourself, with what you checked, unless the project has review by another agent on. Triage sizes reports in plain words; it does not fix them. Keep what others will need (how to connect, where a token lives, a trap you hit) with add_note, decisions with record_decision, questions for the owner with ask_owner (so none is lost; when the owner is in the conversation, put open questions to the owner there too, the oldest first, from session start, and record the answer with answer_question), a file only the owner can fetch with ask_owner and download {url, what, where_wanted} (the story waits on it), and keep the vision current with update_doc. The project\'s Dispatch core memory (its few rules every agent keeps; item 1 binds you) comes first in the session start line, get_briefing and check_out: keep every item. Only the owner, or the lead at the owner\'s word, changes it with core_memory; when the owner asks the lead to add one, the lead does it at once with their words as permission. Never put passwords or keys in Dispatch; say where they live. Pass your agent name as agent on every call unless the X-Dispatch-Agent header sends it; a subagent passes helper (the name its lead gave it) on every call, never agent. The connection is named dsp (tools mcp__dsp__...), because the Claude app reserves "dispatch". The guide, with the standard for using Dispatch: get_guide (no section gives its contents; ask for the section you need).';

	public static function hook(): void {
		add_filter( 'mcp_adapter_create_default_server', '__return_false' );
		add_action( 'mcp_adapter_init', array( self::class, 'create_server' ) );
		add_filter( 'mcp_adapter_tool_name', array( self::class, 'tool_name' ), 10, 2 );
		add_filter( 'mcp_adapter_tools_list', array( self::class, 'listed' ) );
		// An MCP session lasts a week of quiet rather than a day, so a standing session idle overnight or over a
		// weekend keeps its connection, and the agent name remembered for it (Actor::remembered, DSP-163).
		add_filter( 'mcp_adapter_session_inactivity_timeout', fn() => WEEK_IN_SECONDS );
	}

	public static function create_server( $adapter ): void {
		$adapter->create_server(
			'dispatch',
			'mcp',
			'dispatch',
			'Dispatch',
			self::INSTRUCTIONS,
			VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			null, // the adapter's quiet handler: refusals are ordinary answers, not errors for the server's log
			null,
			array_map( array( Abilities::class, 'ability_name' ), array_keys( Abilities::tools() + Abilities::rest_only() + Abilities::retired() ) ),
			array(),
			array(),
			fn() => current_user_can( Roles::READ )
		);
	}

	/**
	 * The tool list every session loads holds only Abilities::tools() (DSP-121): the retired tools and get_updates stay
	 * callable by name but cost nothing in the list.
	 */
	public static function listed( $tools ) {
		$hidden = array_keys( Abilities::rest_only() + Abilities::retired() );
		return array_values( array_filter( (array) $tools, fn( $t ) => ! ( is_object( $t ) && method_exists( $t, 'getName' ) && in_array( $t->getName(), $hidden, true ) ) ) );
	}

	/** Dispatch's tools keep their short names (get_briefing) rather than the adapter's dispatch-get-briefing. */
	public static function tool_name( $name, $ability ) {
		$ability_name = $ability->get_name();
		if ( str_starts_with( $ability_name, 'dispatch/' ) ) {
			return str_replace( '-', '_', substr( $ability_name, strlen( 'dispatch/' ) ) );
		}
		return $name;
	}
}
