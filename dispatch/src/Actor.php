<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

/**
 * Who is acting: a WordPress user plus an agent name. Keys are per person and shared by that person's agents, so the
 * agent name is what tells "app dev 1" from "app dev 2" in the history and in claims. It's a label, not a security
 * boundary.
 *
 * - A call with an application password (an agent key) names its agent in the X-Dispatch-Agent header. When it sends
 *   no name, an empty one or the unexpanded "${DISPATCH_AGENT}", it goes by the key's own name (DSP-55), so a person
 *   can start Claude Code with plain `claude`. The header is for running several named agents on one key.
 * - A session that can't set the header (the Claude app) passes its name as the `agent` input on every tool call
 *   (DSP-82). It follows the header's rules and cleaning, and a header that sends a name still wins: the header is set
 *   once when the session starts, so it is the more deliberate of the two.
 * - A logged-in browser is the agent "web"; WP-CLI is "wp-cli".
 */
final class Actor {

	const HEADER     = 'X-Dispatch-Agent';
	const MAX_LENGTH = 100;
	/** The longest helper name: what a lead calls a subagent working for it, like "dev 1" (DSP-50). */
	const HELPER_MAX = 40;
	/** The line that starts Claude Code with its own agent name: what a session that has no name restarts with. */
	const RESTART    = 'DISPATCH_AGENT="<your name>" claude';
	/**
	 * What an agent with no name is told. A key's name stands in when a session sends none, so this is rare: a key with
	 * no usable name, or a request that didn't come in with a key.
	 */
	const NO_NAME    = 'Dispatch has no agent name for this session: it sent none, and its key has none to lend it. Start Claude Code with ' . self::RESTART . '.';

	/** Where the agent name came from, as whoami reports it. */
	const FROM_SENT    = 'sent';
	const FROM_INPUT   = 'input';
	/** Passed as `agent` earlier in this MCP session and remembered for it (DSP-163). */
	const FROM_SESSION = 'session';
	const FROM_KEY     = 'key';
	const FROM_BROWSER = 'browser';
	const FROM_CLI     = 'wp-cli';

	/** Set once this call asks to write (must() with more than READ): a friend's project then refuses it (DSP-230). */
	public bool $writing = false;

	public function __construct( public readonly int $user_id, public readonly string $agent, public readonly string $name_from = self::FROM_SENT ) {}

	/**
	 * The actor for the current request. Throws a Dispatch\Error when nobody is logged in or an agent has no name.
	 * A helper (a subagent working for this session) is named after it: "dispatch lead / dev 1".
	 */
	public static function current( ?string $helper = null, ?string $agent = null ): self {
		$actor = self::session( $agent, null !== $helper );
		// A name passed as `agent` that the header overrides (DSP-160): a subagent naming itself. Recorded as the session
		// it would vanish into the session's own work, so it is refused with what to pass instead.
		if ( null === $helper && self::FROM_SENT === $actor->name_from && null !== $agent && '' !== trim( $agent ) && ! str_starts_with( trim( $agent ), '${' )
			&& 0 !== strcasecmp( trim( preg_replace( '/\s+/u', ' ', $agent ) ?? '' ), $actor->agent ) ) {
			$told = mb_substr( trim( $agent ), 0, 60 );
			throw new Error( 'helper_required', "This call names agent \"$told\", but this session is \"{$actor->agent}\" (its " . self::HEADER . ' header), which wins. A subagent working for it passes helper: "' . $told . '" instead (letters, digits, spaces or dashes), and its work is recorded as "' . $actor->agent . ' / ' . $told . '". Otherwise leave agent out.', 400 );
		}
		return null === $helper ? $actor : new self( $actor->user_id, self::with_helper( $actor->agent, $helper ), $actor->name_from );
	}

	/**
	 * The session's own actor, from the login and the X-Dispatch-Agent header. A request made with an agent key that
	 * sends no name (no header, an empty one, or an unexpanded "${...}") goes by the key's name. Only such a request:
	 * a browser or WP-CLI is unchanged. A name given as the `agent` input, when the header sends none, is used before
	 * the key's (DSP-82).
	 */
	private static function session( ?string $agent = null, bool $helper = false ): self {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			throw new Error( 'login_required', 'Dispatch needs credentials: send your user name and application password with every call.', 401 );
		}

		$header = isset( $_SERVER['HTTP_X_DISPATCH_AGENT'] ) ? wp_unslash( (string) $_SERVER['HTTP_X_DISPATCH_AGENT'] ) : null;
		$sent   = null !== $header && '' !== trim( $header ) && ! str_starts_with( trim( $header ), '${' );
		$given  = null !== $agent && '' !== trim( $agent ) && ! str_starts_with( trim( $agent ), '${' );
		$known  = $sent ? null : self::remembered( $user_id );
		// A helper's call runs on its session's MCP connection: the session's remembered name stands, and the `agent`
		// beside the helper doesn't rename the session.
		if ( null !== $known && ( ! $given || $helper ) ) {
			self::remember( $user_id, $known ); // keeps a long-running session's name from aging out (one write a day)
			return new self( $user_id, $known, self::FROM_SESSION );
		}
		if ( ! $sent && $given ) {
			$name = self::clean_name( $agent );
			self::remember( $user_id, $name );
			return new self( $user_id, $name, self::FROM_INPUT );
		}
		if ( ! $sent && rest_get_authenticated_app_password() ) {
			$key_name = self::key_name( $user_id );
			if ( null !== $key_name ) {
				return new self( $user_id, $key_name, self::FROM_KEY );
			}
			if ( null === $header ) {
				throw new Error( 'agent_name_required', self::NO_NAME . ' (Without Claude Code: send your agent name in the ' . self::HEADER . ' header.)', 400 );
			}
		}
		if ( null !== $header ) {
			return new self( $user_id, self::clean_name( $header ) );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return new self( $user_id, 'wp-cli', self::FROM_CLI );
		}
		return new self( $user_id, 'web', self::FROM_BROWSER );
	}

	/** How long a name is kept for an MCP session that has gone quiet, and how many are kept per person. */
	const REMEMBER_DAYS = 30;
	const REMEMBER_MAX  = 100;
	const REMEMBERED    = 'dispatch_mcp_names';

	/**
	 * The MCP session this request belongs to (its Mcp-Session-Id), or '' outside one. Each Claude Code session has its
	 * own connection, and its subagents share it.
	 */
	public static function mcp_session(): string {
		$id = isset( $_SERVER['HTTP_MCP_SESSION_ID'] ) ? (string) wp_unslash( $_SERVER['HTTP_MCP_SESSION_ID'] ) : '';
		return preg_match( '/^[A-Za-z0-9-]{8,100}$/', $id ) ? $id : '';
	}

	/**
	 * The name this MCP session gave as `agent` before (DSP-163), so a session that can't send the header (the Claude
	 * app) passes it once rather than on every call, and no hook has to add it to each call's input.
	 */
	private static function remembered( int $user_id ): ?string {
		$id = self::mcp_session();
		if ( '' === $id ) {
			return null;
		}
		$all = get_user_meta( $user_id, self::REMEMBERED, true );
		return is_array( $all ) && isset( $all[ $id ]['name'] ) ? (string) $all[ $id ]['name'] : null;
	}

	/** Keeps the name for this MCP session: the latest given wins, and sessions quiet for long are dropped. */
	private static function remember( int $user_id, string $name ): void {
		$id = self::mcp_session();
		if ( '' === $id ) {
			return;
		}
		$all = get_user_meta( $user_id, self::REMEMBERED, true );
		$all = is_array( $all ) ? $all : array();
		$now = time();
		if ( ( $all[ $id ]['name'] ?? null ) === $name && $now - (int) ( $all[ $id ]['at'] ?? 0 ) < DAY_IN_SECONDS ) {
			return; // unchanged, and its time was written today: no write
		}
		$all[ $id ] = array( 'name' => $name, 'at' => $now );
		$all        = array_filter( $all, fn( $r ) => is_array( $r ) && $now - (int) ( $r['at'] ?? 0 ) < self::REMEMBER_DAYS * DAY_IN_SECONDS );
		uasort( $all, fn( $a, $b ) => $b['at'] <=> $a['at'] );
		update_user_meta( $user_id, self::REMEMBERED, array_slice( $all, 0, self::REMEMBER_MAX, true ) );
	}

	/**
	 * The name of the agent key (application password) this request signed in with, cleaned like a sent name, or null
	 * when there is no such key or its name won't do as an agent name.
	 */
	private static function key_name( int $user_id ): ?string {
		$uuid = rest_get_authenticated_app_password();
		$key  = $uuid ? \WP_Application_Passwords::get_user_application_password( $user_id, $uuid ) : null;
		if ( ! $key ) {
			return null;
		}
		try {
			$name = self::clean_name( (string) $key['name'] );
		} catch ( Error $e ) {
			return null;
		}
		return str_starts_with( $name, '${' ) ? null : $name;
	}

	/** Trims and collapses spaces; refuses an empty, overlong or unprintable name with a message saying which. */
	public static function clean_name( string $name ): string {
		$name = trim( preg_replace( '/\s+/u', ' ', $name ) ?? '' );
		if ( '' === $name ) {
			throw new Error( 'agent_name_required', self::NO_NAME . ' (The ' . self::HEADER . ' header is empty.)', 400 );
		}
		if ( mb_strlen( $name ) > self::MAX_LENGTH ) {
			throw new Error( 'agent_name_invalid', 'Your agent name is ' . mb_strlen( $name ) . ' characters long; keep it to ' . self::MAX_LENGTH . '.', 400 );
		}
		if ( preg_match( '/[\p{C}]/u', $name ) ) {
			throw new Error( 'agent_name_invalid', 'Your agent name has control or invisible characters in it; use plain letters, numbers and punctuation.', 400 );
		}
		return $name;
	}

	/**
	 * "<session's name> / <helper>". A helper name is 1 to HELPER_MAX letters, digits, spaces or dashes, so the " / "
	 * between the two can't be faked from inside it. An unnamed session stays unnamed: the result still starts with
	 * "${", so unnamed() is still true and nothing is written.
	 */
	public static function with_helper( string $agent, string $helper ): string {
		$helper = trim( preg_replace( '/\s+/u', ' ', $helper ) ?? '' );
		if ( mb_strlen( $helper ) > self::HELPER_MAX || ! preg_match( '/^[\p{L}\p{N} -]+$/u', $helper ) ) {
			throw new Error( 'helper_name_invalid', 'A helper name is 1 to ' . self::HELPER_MAX . ' letters, digits, spaces or dashes, like "dev 1"; "' . mb_substr( $helper, 0, 60 ) . '" isn\'t one.', 400 );
		}
		$name = $agent . ' / ' . $helper;
		if ( mb_strlen( $name ) > self::MAX_LENGTH ) {
			throw new Error( 'agent_name_invalid', 'Your agent name and helper name together ("' . $name . '") are ' . mb_strlen( $name ) . ' characters long; keep them to ' . self::MAX_LENGTH . '.', 400 );
		}
		return $name;
	}

	public function can( string $cap ): bool {
		return user_can( $this->user_id, $cap );
	}

	/**
	 * A name that is really an unexpanded placeholder: Claude Code sends "${DISPATCH_AGENT}" as it is when the
	 * variable isn't set (the lead, 2026-12-01). Such a session may read, but never write under that name.
	 */
	public function unnamed(): bool {
		return str_starts_with( $this->agent, '${' );
	}

	/** Throws a plain refusal unless this actor has the capability; nothing that writes goes through unnamed. */
	public function must( string $cap, string $to_do ): void {
		if ( Roles::READ !== $cap && $this->unnamed() ) {
			throw new Error( 'agent_name_required', self::NO_NAME, 400 );
		}
		if ( Roles::READ !== $cap ) {
			$this->writing = true;
		}
		if ( ! $this->can( $cap ) ) {
			throw new Error( 'forbidden', "Your account can't $to_do. Ask the owner to make you a Dispatch user (or a Dispatch owner).", 403 );
		}
	}

	/**
	 * Who Dispatch sees, and whether it may write (DSP-52): the key's user, the agent name it goes by (helper
	 * included), where that name came from (sent by the session, or the key's own, DSP-55), and the answer must()
	 * gives a write, so it can't disagree with the tools. When writes are refused it says why, and for a session with
	 * no name the line to restart Claude Code with.
	 */
	public function whoami(): array {
		$user = get_userdata( $this->user_id );
		$out  = array( 'user' => $user ? $user->user_login : '', 'agent' => $this->agent, 'name_from' => $this->name_from, 'can_write' => true );
		// The MCP session this call came on (DSP-163), so a name that isn't remembered can be traced: its first 8
		// characters, whether it is one Dispatch remembers names by, and whether a name is remembered for it.
		$raw = isset( $_SERVER['HTTP_MCP_SESSION_ID'] ) ? (string) wp_unslash( $_SERVER['HTTP_MCP_SESSION_ID'] ) : null;
		if ( null !== $raw ) {
			$out['mcp_session'] = array( 'starts' => substr( $raw, 0, 8 ), 'length' => strlen( $raw ), 'usable' => '' !== self::mcp_session(), 'remembered' => null !== self::remembered( $this->user_id ) );
		}
		try {
			$this->must( Roles::WRITE, 'write in Dispatch' );
		} catch ( Error $e ) {
			$out['can_write'] = false;
			$out['why']       = $e->getMessage();
			if ( $this->unnamed() ) {
				$out['restart'] = self::RESTART;
			}
		}
		return $out;
	}

	public function is_owner(): bool {
		return $this->can( Roles::MANAGE );
	}
}
