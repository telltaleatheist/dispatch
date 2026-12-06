<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * The skill and the hook keep themselves up to date (DSP-122). Each computer's Dispatch hook asks, at session start
 * and at most once an hour, for the current client files: GET dispatch/v1/client lists each file with its SHA-256
 * and size, and GET dispatch/v1/client/<name> sends one. Both answer only a logged-in key, like the installers. The
 * hook downloads a file only when its own copy differs, checks the download against the listed SHA-256, writes it
 * beside the old copy and renames it into place; a failed or mismatched download changes nothing.
 *
 * The files are the ones the installers carry (installers/.payload/), so an installer and an update put the same
 * bytes on a computer.
 *
 * Each of the hook's calls says what it runs in the X-Dispatch-Client header: the version (VERSION's answer) when
 * every local file matches it, else "behind", with "; failed" when its last update didn't go through. A call to one
 * of the hook's own abilities without the header comes from a hook older than this, which can't update itself.
 *
 * Installing or updating from a terminal (DSP-124): GET dispatch/v1/setup/sh and dispatch/v1/setup/cmd send the
 * setup script for Mac and Linux, and the plain one for Windows, to a logged-in key, so an agent that has
 * DISPATCH_KEY but no browser login fetches it and runs it with --quiet (quiet on Windows), which asks nothing.
 * SETUP_LINES are the lines for it, shown on the home page and in the skill's connecting.md.
 * Each key's latest is kept in the user's meta (META), and the Dispatch home shows a banner naming the computers
 * (their keys) that are behind and can't catch up by themselves.
 */
final class Client {

	/** The client files, by name: where each goes on a computer (the skill's folder or the hooks folder). */
	const FILES = array(
		'SKILL.md'           => 'skill',
		'lead.md'            => 'skill',
		'devs.md'            => 'skill',
		'one-agent.md'       => 'skill',
		'onboarding.md'      => 'skill',
		'connecting.md'      => 'skill',
		'tools.md'           => 'skill',
		'watch.md'           => 'skill',
		'points.md'          => 'skill',
		'dispatch-watch'     => 'skill',
		'dispatch-tokens.py' => 'hook',
	);

	/** The setup scripts a key fetches, by the name in the address: the Installer platform each is. */
	const SETUP = array( 'sh' => 'linux', 'cmd' => 'windows-script' );

	/** The header each hook call carries. */
	const HEADER = 'X-Dispatch-Client';

	/** Each key's latest client report, in the user's meta: app password uuid => ['client', 'failed', 'at']. */
	const META = 'dispatch_clients';

	/** A report older than this is left out of the banner: the computer may be gone. */
	const STALE_DAYS = 30;

	public static function hook(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'note' ), 10, 3 );
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve' ), 10, 4 );
	}

	public static function route(): void {
		$logged_in = fn() => is_user_logged_in() && current_user_can( Roles::READ );
		register_rest_route( 'dispatch/v1', '/client', array(
			'methods'             => 'GET',
			'callback'            => fn() => rest_ensure_response( self::manifest() ),
			'permission_callback' => $logged_in,
		) );
		register_rest_route( 'dispatch/v1', '/client/(?P<name>[A-Za-z0-9][A-Za-z0-9._-]*)', array(
			'methods'             => 'GET',
			'callback'            => array( self::class, 'send' ),
			'permission_callback' => $logged_in,
		) );
		register_rest_route( 'dispatch/v1', '/setup/(?P<kind>sh|cmd)', array(
			'methods'             => 'GET',
			'callback'            => array( self::class, 'send_setup' ),
			'permission_callback' => $logged_in,
		) );
	}

	/** The current client files: the version (one hash over them all) and each file's SHA-256, size and place. */
	public static function manifest(): array {
		$files = array();
		foreach ( self::FILES as $name => $where ) {
			$body           = Installer::payload( $name );
			$files[ $name ] = array( 'sha256' => hash( 'sha256', $body ), 'bytes' => strlen( $body ), 'where' => $where );
		}
		return array( 'version' => self::version( $files ), 'files' => $files );
	}

	/** One hash over the files' names and hashes, in name order: the hook works it out the same way. */
	public static function version( array $files ): string {
		ksort( $files, SORT_STRING );
		$lines = '';
		foreach ( $files as $name => $f ) {
			$lines .= $name . ' ' . $f['sha256'] . "\n";
		}
		return substr( hash( 'sha256', $lines ), 0, 16 );
	}

	/** One client file, as it is (serve sends its bytes, not JSON), or a refusal for a name that isn't one. */
	public static function send( \WP_REST_Request $request ) {
		$name = (string) $request['name'];
		if ( ! isset( self::FILES[ $name ] ) ) {
			return new \WP_Error( 'dispatch_not_found', "There is no client file $name.", array( 'status' => 404 ) );
		}
		$body = Installer::payload( $name );
		$out  = new \WP_REST_Response( $body, 200 );
		$out->set_headers( array(
			'Content-Type'           => 'application/octet-stream',
			'Cache-Control'          => 'private, no-cache, max-age=0',
			'X-Content-Type-Options' => 'nosniff',
			'X-Dispatch-Sha256'      => hash( 'sha256', $body ),
		) );
		return $out;
	}

	/** The setup script for a terminal (DSP-124): the same file the home page offers, holding no key. */
	public static function send_setup( \WP_REST_Request $request ) {
		$file = Installer::download( self::SETUP[ (string) $request['kind'] ] );
		$out  = new \WP_REST_Response( $file['body'], 200 );
		$out->set_headers( $file['headers'] );
		return $out;
	}

	/**
	 * The lines that install or update Dispatch from a terminal, asking nothing (DSP-124): fetch the setup script
	 * with the key, then run it quietly. The key comes from DISPATCH_KEY (else, on a Mac or Linux, the one setup
	 * saved) and goes to curl on its standard input or into PowerShell's own variable, never onto a command line.
	 */
	public static function setup_lines(): array {
		$sh  = rest_url( 'dispatch/v1/setup/sh' );
		$cmd = rest_url( 'dispatch/v1/setup/cmd' );
		return array(
			'sh'         => "printf 'Authorization: Basic %s\\n' \"\${DISPATCH_KEY:-\$(cat ~/.config/dispatch/key)}\" | curl -fsS -H @- --create-dirs -o ~/.config/dispatch/setup.sh '$sh' && sh ~/.config/dispatch/setup.sh --quiet",
			'powershell' => "\$f = \"\$env:TEMP\\dispatch-setup.cmd\"; Invoke-WebRequest -UseBasicParsing -Headers @{ Authorization = \"Basic \$env:DISPATCH_KEY\" } -OutFile \$f '$cmd'; & \$f repair quiet",
		);
	}

	/** Sends a client file's bytes as they are, where the REST server would send JSON. */
	public static function serve( $served, $result, $request, $server ) {
		if ( $served || ! $result instanceof \WP_REST_Response || ! preg_match( '#^/dispatch/v1/(client|setup)/#', $result->get_matched_route() ) || 200 !== $result->get_status() ) {
			return $served;
		}
		echo $result->get_data(); // phpcs:ignore WordPress.Security.EscapeOutput -- a file sent as bytes, never rendered
		return true;
	}

	/**
	 * Keeps the calling key's client report: from the header when there is one, else "old" when the call is one of
	 * the hook's own abilities (a hook from before DSP-122). Written only when it changed, or once a day.
	 */
	public static function note( $response, $handler, \WP_REST_Request $request ) {
		$uuid = rest_get_authenticated_app_password();
		$user = get_current_user_id();
		if ( ! $uuid || ! $user ) {
			return $response;
		}
		$said = trim( (string) $request->get_header( self::HEADER ) );
		if ( '' === $said ) {
			if ( ! self::from_hook( $request->get_route() ) ) {
				return $response;
			}
			$report = array( 'client' => 'old', 'failed' => false );
		} else {
			$parts  = array_map( 'trim', explode( ';', $said ) );
			$client = preg_match( '/^[a-z0-9]{1,32}$/', $parts[0] ) ? $parts[0] : 'behind';
			$report = array( 'client' => $client, 'failed' => in_array( 'failed', $parts, true ) );
		}
		$all  = get_user_meta( $user, self::META, true );
		$all  = is_array( $all ) ? $all : array();
		$was  = $all[ $uuid ] ?? array();
		$same = ( $was['client'] ?? null ) === $report['client'] && ( $was['failed'] ?? null ) === $report['failed'];
		if ( ! $same || ( $was['at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
			$all[ $uuid ] = $report + array( 'at' => time() );
			update_user_meta( $user, self::META, $all );
		}
		return $response;
	}

	/** The abilities every Dispatch hook calls on its own, old ones included. */
	const HOOK_CALLS = array( 'record_tokens', 'session_briefing', 'memory_file', 'memory_filed', 'transcript_upload', 'agent_name' );

	/** Whether a REST route is one of HOOK_CALLS. */
	private static function from_hook( string $route ): bool {
		foreach ( self::HOOK_CALLS as $tool ) {
			if ( str_contains( $route, '/abilities/' . Abilities::ability_name( $tool ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The user's computers that are behind and can't update themselves: each key (by its name) whose hook is from
	 * before DSP-122, or whose last update failed while it is behind. Reports older than STALE_DAYS and revoked keys
	 * are left out.
	 */
	public static function behind( int $user_id ): array {
		$all = get_user_meta( $user_id, self::META, true );
		if ( ! is_array( $all ) || ! $all ) {
			return array();
		}
		$current = self::manifest()['version'];
		$names   = array();
		foreach ( \WP_Application_Passwords::get_user_application_passwords( $user_id ) as $p ) {
			$r = $all[ $p['uuid'] ] ?? null;
			if ( ! $r || $r['at'] < time() - self::STALE_DAYS * DAY_IN_SECONDS ) {
				continue;
			}
			if ( 'old' === $r['client'] || ( $r['failed'] && $current !== $r['client'] ) ) {
				$names[] = $p['name'];
			}
		}
		return $names;
	}
}
