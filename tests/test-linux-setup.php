<?php
use Dispatch\Admin\Home;
use Dispatch\Installer;

/**
 * The Linux installer (DSP-81): one line pasted into a terminal fetches it through a short-lived link (no login) and
 * runs it. It does the whole setup the Windows one does: the key asked for and checked, saved in
 * ~/.config/dispatch/key; the dispatch server in Claude Code, its key from a headers helper reading that file; the
 * skill, dispatch-watch and the token hook. Run again it repairs; --check changes nothing; --remove undoes it.
 * Here it runs in a real POSIX shell (dash on the server) with the real Python 3, and stand-ins for curl and claude.
 */
class Test_Linux_Setup extends Dispatch_TestCase {

	/** Keys the stand-in curl knows. */
	const GOOD  = 'R09PRA==';
	const WRONG = 'V1JPTkc=';

	/** The folder standing in for the account's home. */
	private string $home;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_owner' ) ) );
		$this->home = get_temp_dir() . 'dispatch-linux-test-' . wp_generate_password( 8, false );
		mkdir( "$this->home/bin", 0700, true );
		file_put_contents( "$this->home/setup.sh", Installer::download( 'linux' )['body'] );
		$good = self::GOOD;
		// -o: the setup script a terminal line fetches (DSP-124), sent only for the good key.
		file_put_contents( "$this->home/bin/curl", <<<SH
#!/bin/sh
h=\$(cat)
printf '%s\\n' "\$*" >> "\$HOME/curl-args"
out=''; prev=''
for a in "\$@"; do if [ "\$prev" = -o ]; then out=\$a; fi; prev=\$a; done
if [ -n "\$out" ]; then
	[ "\$h" = 'Authorization: Basic $good' ] || exit 22
	mkdir -p "\$(dirname "\$out")" && cp "\$HOME/setup.sh" "\$out" && exit 0
fi
case "\$h" in
'Authorization: Basic $good') printf '%s\\n%s' '{"user":"sarah","agent":"Sarah'"'"'s laptop","name_from":"key","can_write":true}' 200 ;;
*) printf '%s\\n%s' '{"code":"rest_not_logged_in"}' 401 ;;
esac
SH
		);
		chmod( "$this->home/bin/curl", 0700 );
	}

	public function tear_down() {
		exec( 'rm -rf ' . escapeshellarg( $this->home ) );
		parent::tear_down();
	}

	/** A stand-in claude command: each call's arguments, one per line, then "--", in $HOME/claude-args. */
	private function with_claude(): void {
		file_put_contents( "$this->home/bin/claude", <<<'SH'
#!/bin/sh
for a in "$@"; do printf '%s\n' "$a" >> "$HOME/claude-args"; done
echo -- >> "$HOME/claude-args"
case "$*" in
--version) echo '2.1.0 (Claude Code)' ;;
'mcp get dsp') printf 'dsp:\n  Status: \342\234\223 Connected\n' ;;
esac
SH
		);
		chmod( "$this->home/bin/claude", 0700 );
	}

	/** A claude that isn't Claude Code (the server has a real one on the PATH), so the installer finds none. */
	private function without_claude(): void {
		file_put_contents( "$this->home/bin/claude", "#!/bin/sh\nexit 127\n" );
		chmod( "$this->home/bin/claude", 0700 );
	}

	/** A python3 that isn't Python 3, so the installer finds none. */
	private function without_python(): void {
		file_put_contents( "$this->home/bin/python3", "#!/bin/sh\nexit 1\n" );
		chmod( "$this->home/bin/python3", 0700 );
	}

	/** Runs the installer with $args and $input typed in. Returns [exit code, output]. */
	private function run_setup( string $input, array $args = array(), array $env = array() ): array {
		$proc = proc_open(
			array_merge( array( '/bin/sh', "$this->home/setup.sh" ), $args ),
			array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes,
			$this->home,
			array_merge( array( 'HOME' => $this->home, 'PATH' => "$this->home/bin:/usr/bin:/bin" ), $env )
		);
		fwrite( $pipes[0], $input );
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		$code = proc_close( $proc );
		$this->assertStringNotContainsString( self::GOOD, $out, 'A key was shown.' );
		$this->assertStringNotContainsString( 'Something went wrong', $out );
		return array( $code, $out );
	}

	private function json( string $file ): array {
		$this->assertFileExists( $file );
		return json_decode( file_get_contents( $file ), true, 512, JSON_THROW_ON_ERROR );
	}

	/** Every file under the home, with its contents: for "nothing changed". */
	private function snapshot(): array {
		$all = array();
		$it  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->home, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			if ( ! in_array( $f->getFilename(), array( 'curl-args', 'claude-args' ), true ) ) {
				$all[ substr( $f->getPathname(), strlen( $this->home ) ) ] = file_get_contents( $f->getPathname() );
			}
		}
		ksort( $all );
		return $all;
	}

	/** The headers Claude Code gets from the helper the installer set up. */
	private function helper_says( string $command, array $env = array() ): array {
		exec( 'env -i HOME=' . escapeshellarg( $this->home ) . ' PATH=/usr/bin:/bin ' . implode( ' ', array_map( fn( $k, $v ) => "$k=" . escapeshellarg( $v ), array_keys( $env ), $env ) ) . " $command", $out, $code );
		$this->assertSame( 0, $code );
		return json_decode( implode( "\n", $out ), true, 512, JSON_THROW_ON_ERROR );
	}

	public function test_it_does_the_whole_setup_then_repairs_checks_and_removes() {
		$this->with_claude();
		$cfg = "$this->home/.config/dispatch";
		mkdir( "$this->home/.claude", 0700 );
		$other_hook = array( 'matcher' => 'Bash', 'hooks' => array( array( 'type' => 'command', 'command' => 'echo hi' ) ) );
		file_put_contents( "$this->home/.claude/settings.json", wp_json_encode( array( 'model' => 'opus', 'hooks' => array( 'PostToolUse' => array( $other_hook ) ) ) ) );

		// --check on a computer not set up yet: it says what it would do, asks nothing and changes nothing.
		$before = $this->snapshot();
		[ $code, $out ] = $this->run_setup( '', array( '--check' ) );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( 'Would: ask for your Dispatch key', $out );
		$this->assertSame( $before, $this->snapshot() );
		$this->assertDirectoryDoesNotExist( "$this->home/.config" );

		[ $code, $out ] = $this->run_setup( self::WRONG . "\n" . self::GOOD . "\n" );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( "Dispatch didn't accept that key", $out );
		$this->assertStringContainsString( 'Claude Code connects to Dispatch.', $out );
		$this->assertStringContainsString( 'Ready: open Claude Code', $out );

		// The key, only for this account; the address.
		$this->assertSame( self::GOOD . "\n", file_get_contents( "$cfg/key" ) );
		$this->assertSame( '600', substr( sprintf( '%o', fileperms( "$cfg/key" ) ), -3 ) );
		$this->assertSame( '700', substr( sprintf( '%o', fileperms( $cfg ) ), -3 ) );
		foreach ( file( "$this->home/curl-args", FILE_IGNORE_NEW_LINES ) as $call ) {
			$this->assertStringNotContainsString( self::GOOD, $call, 'The key was on the command line.' );
		}

		// The dispatch server, added for this user with its key from the helper: no key in Claude Code's settings.
		$calls = explode( "--\n", file_get_contents( "$this->home/claude-args" ) );
		$add   = array_values( array_filter( $calls, fn( $c ) => str_starts_with( $c, "mcp\nadd-json\n" ) ) );
		$this->assertCount( 1, $add, 'The server was not added with add-json.' );
		$lines = explode( "\n", trim( $add[0] ) );
		$this->assertSame( array( 'mcp', 'add-json', '--scope', 'user', 'dsp' ), array_slice( $lines, 0, 5 ) );
		$entry  = json_decode( $lines[5], true, 512, JSON_THROW_ON_ERROR );
		$helper = "sh '$cfg/mcp-headers'";
		$this->assertSame(
			array( 'type' => 'http', 'url' => rest_url( 'mcp/dispatch' ), 'headers' => array( 'X-Dispatch-Agent' => '${DISPATCH_AGENT:-}' ), 'headersHelper' => $helper ),
			$entry
		);
		$this->assertStringNotContainsString( self::GOOD, file_get_contents( "$this->home/claude-args" ) );
		// The helper reads the key file (the desktop app has no shell variables); DISPATCH_KEY, when set, comes first.
		$this->assertSame( array( 'Authorization' => 'Basic ' . self::GOOD ), $this->helper_says( $helper ) );
		$this->assertSame( array( 'Authorization' => 'Basic b3RoZXI=' ), $this->helper_says( $helper, array( 'DISPATCH_KEY' => 'b3RoZXI=' ) ) );

		// The skill, dispatch-watch and the token hook, byte for byte; the hook's entry beside the other settings.
		// Every file of the skill (DSP-97): SKILL.md and each reference file it points to.
		preg_match_all( '/`([a-z-]+\.md)`/', Installer::payload( 'SKILL.md' ), $refs );
		$this->assertNotEmpty( $refs[1], 'The skill should point to its reference files.' );
		foreach ( array_merge( array( 'SKILL.md' ), $refs[1] ) as $name ) {
			$this->assertSame( Installer::payload( $name ), (string) @file_get_contents( "$this->home/.claude/skills/dispatch/$name" ), "$name wasn't installed as it is." );
		}
		$this->assertSame( Installer::payload( 'dispatch-watch' ), file_get_contents( "$this->home/.claude/skills/dispatch/dispatch-watch" ) );
		$this->assertTrue( is_executable( "$this->home/.claude/skills/dispatch/dispatch-watch" ) );
		$this->assertSame( Installer::payload( 'dispatch-tokens.py' ), file_get_contents( "$this->home/.claude/hooks/dispatch-tokens.py" ) );
		$settings = $this->json( "$this->home/.claude/settings.json" );
		$run      = array( array( 'type' => 'command', 'command' => "python3 '$this->home/.claude/hooks/dispatch-tokens.py'", 'timeout' => 30 ) );
		$ours     = array( 'matcher' => 'mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit', 'hooks' => $run );
		// Around compaction too (DSP-104): PreCompact, and SessionStart after a compaction.
		$this->assertSame( array( 'model' => 'opus', 'hooks' => array( 'PostToolUse' => array( $other_hook, $ours ), 'PreToolUse' => array( array( 'matcher' => 'mcp__(dsp|dispatch)__.*|Write|Edit', 'hooks' => $run ) ), 'PreCompact' => array( array( 'hooks' => $run ) ),
			'SessionStart' => array( array( 'matcher' => 'startup|resume|clear|compact', 'hooks' => $run ) ), 'SessionEnd' => array( array( 'hooks' => $run ) ) ) ), $settings );
		$this->assertCount( 1, glob( "$this->home/.claude/settings.json.before-dispatch-hook-*" ), 'No copy of the settings was kept first.' );
		$this->assertFileEquals( "$this->home/setup.sh", "$cfg/setup.sh", 'No copy of the installer was kept for repairing.' );

		// Run again, it repairs: the key kept (Enter), nothing doubled.
		[ $code, $out ] = $this->run_setup( "\n" );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( 'already set up for this account: repairing it', $out );
		$this->assertStringContainsString( 'Kept your Dispatch key', $out );
		$this->assertStringContainsString( "Claude Code's settings already have the token hook", $out );
		$this->assertSame( $settings, $this->json( "$this->home/.claude/settings.json" ) );
		$this->assertSame( self::GOOD . "\n", file_get_contents( "$cfg/key" ) );

		// --rest adds Bash to the check-ins' matcher (DSP-47); a repair keeps it; --no-rest takes it out again.
		$matcher = fn() => array_values( array_filter( $this->json( "$this->home/.claude/settings.json" )['hooks']['PostToolUse'], fn( $g ) => $g['hooks'] === $run ) )[0]['matcher'];
		$this->assertSame( 0, $this->run_setup( "\n", array( '--rest' ) )[0] );
		$this->assertSame( 'mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit|Bash', $matcher() );
		$this->assertSame( 0, $this->run_setup( "\n" )[0] );
		$this->assertSame( 'mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit|Bash', $matcher(), 'A repair keeps it.' );
		$this->assertSame( 0, $this->run_setup( "\n", array( '--no-rest' ) )[0] );
		$this->assertSame( $settings, $this->json( "$this->home/.claude/settings.json" ), 'Off again: as it was.' );

		// --check changes nothing and asks nothing.
		$before = $this->snapshot();
		[ $code, $out ] = $this->run_setup( '', array( '--check' ) );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( 'Check finished: nothing was changed.', $out );
		$this->assertSame( $before, $this->snapshot() );

		// --remove undoes it all, and leaves the other settings as they were.
		[ $code, $out ] = $this->run_setup( '', array( '--remove' ) );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( 'Dispatch is off this Linux account.', $out );
		$this->assertStringContainsString( 'revoke "Sarah\'s laptop"', $out );
		// Once before each of the five adds (the setup, the repair and the three --rest rounds), then for good.
		// The server is dsp (the Claude app reserves dispatch, DSP-145); a dispatch one from before goes each time too.
		$this->assertSame( 6, substr_count( file_get_contents( "$this->home/claude-args" ), "mcp\nremove\ndispatch\n--scope\nuser\n--\n" ) );
		$this->assertSame( 6, substr_count( file_get_contents( "$this->home/claude-args" ), "mcp\nremove\ndsp\n--scope\nuser\n--\n" ) );
		$this->assertSame( array( 'model' => 'opus', 'hooks' => array( 'PostToolUse' => array( $other_hook ) ) ), $this->json( "$this->home/.claude/settings.json" ), 'Remove leaves the settings as they were.' );
		$this->assertDirectoryDoesNotExist( $cfg );
		$this->assertDirectoryDoesNotExist( "$this->home/.claude/skills" );
		$this->assertDirectoryDoesNotExist( "$this->home/.claude/hooks" );

		$this->assertSame( 1, $this->run_setup( '', array( 'sideways' ) )[0] );
	}

	/**
	 * With only the desktop app (no claude command), the server goes straight into ~/.claude.json: only Dispatch's
	 * entry changes, the file keeps its permissions, and a file that isn't JSON is left alone.
	 */
	public function test_without_the_claude_command_it_edits_claude_json_safely() {
		$this->without_claude();
		$file  = "$this->home/.claude.json";
		$other = array( 'projects' => array( '/a' => array( 'x' => 1 ), '/A' => array( 'x' => 2 ) ), 'mcpServers' => array( 'other' => array( 'type' => 'stdio', 'command' => 'o' ) ) );
		$before = $other;
		$before['mcpServers']['dispatch'] = array( 'type' => 'http', 'url' => rest_url( 'mcp/dispatch' ), 'headers' => array( 'Authorization' => 'Basic ${DISPATCH_KEY}' ) );
		file_put_contents( $file, wp_json_encode( $before ) ); // set up before DSP-145: the server named dispatch
		chmod( $file, 0600 );
		[ $code, $out ] = $this->run_setup( self::GOOD . "\n" );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( 'restart the Claude app', $out );
		$got = $this->json( $file );
		$this->assertSame( $other['projects'], $got['projects'] );
		$this->assertSame( $other['mcpServers']['other'], $got['mcpServers']['other'] );
		$this->assertSame( rest_url( 'mcp/dispatch' ), $got['mcpServers']['dsp']['url'] );
		$this->assertSame( "sh '$this->home/.config/dispatch/mcp-headers'", $got['mcpServers']['dsp']['headersHelper'] );
		$this->assertArrayNotHasKey( 'dispatch', $got['mcpServers'], 'The old name is replaced, not kept beside.' );
		$this->assertSame( '600', substr( sprintf( '%o', fileperms( $file ) ), -3 ) );
		$this->assertCount( 1, glob( "$file.before-dispatch-setup-*" ) );

		$this->assertFileExists( "$this->home/.claude/settings.json" );
		[ $code, $out ] = $this->run_setup( '', array( '--remove' ) );
		$this->assertSame( 0, $code, $out );
		$this->assertSame( $other, $this->json( $file ) );
		$this->assertFileDoesNotExist( "$this->home/.claude/settings.json", 'The settings file setup made should go when only its empty lists are left.' );

		// Not JSON: left exactly as it was, and said so.
		file_put_contents( $file, '{"mcpServers": {' );
		[ $code, $out ] = $this->run_setup( self::GOOD . "\n" );
		$this->assertSame( 1, $code );
		$this->assertStringContainsString( "isn't valid JSON", $out );
		$this->assertSame( '{"mcpServers": {', file_get_contents( $file ) );
	}

	/** With no claude command and no Python 3, a new ~/.claude.json is still written, and the token hook waits. */
	public function test_without_python_the_server_still_goes_in_and_remove_tidies_up() {
		$this->without_claude();
		$this->without_python();
		[ $code, $out ] = $this->run_setup( self::GOOD . "\n" );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( "Python 3 isn't installed", $out );
		$this->assertStringContainsString( "Tokens won't be counted until Python 3 is installed", $out );
		$this->assertSame( rest_url( 'mcp/dispatch' ), $this->json( "$this->home/.claude.json" )['mcpServers']['dsp']['url'] );
		$this->assertFileDoesNotExist( "$this->home/.claude/settings.json" );
		$this->assertFileDoesNotExist( "$this->home/.claude/hooks/dispatch-tokens.py" );

		// Remove, with Python back: the settings file setup made goes too, now that only an empty list is left.
		unlink( "$this->home/bin/python3" );
		[ $code, $out ] = $this->run_setup( '', array( '--remove' ) );
		$this->assertSame( 0, $code, $out );
		$this->assertFileDoesNotExist( "$this->home/.claude.json" );
		$this->assertSame( array(), glob( "$this->home/.claude.json*" ) );
	}

	/**
	 * The line on the home page fetches the installer through a link that needs no login but only works as Dispatch
	 * made it, for LINK_MINUTES, and only for the Linux installer.
	 */
	/**
	 * Installing or repairing from a terminal, asking nothing (DSP-124): the line on the home page fetches the script
	 * with DISPATCH_KEY (else the key saved here) and runs it with --quiet, which keeps a saved key that works, else
	 * takes DISPATCH_KEY, checked first, and stops with nothing changed when there is neither.
	 */
	public function test_from_a_terminal_it_sets_up_and_repairs_asking_nothing() {
		$this->with_claude();
		$key  = "$this->home/.config/dispatch/key";
		$line = \Dispatch\Client::setup_lines()['sh'];

		[ $code, $out ] = $this->run_setup( '', array( '--quiet' ) );
		$this->assertSame( 1, $code, $out );
		$this->assertStringContainsString( 'No key, so nothing more was changed.', $out );
		$this->assertFileDoesNotExist( $key );

		[ $code, $out ] = $this->run_setup( '', array( '--quiet' ), array( 'DISPATCH_KEY' => self::WRONG ) );
		$this->assertSame( 1, $code, $out );
		$this->assertStringContainsString( "DISPATCH_KEY from the environment didn't work", $out );
		$this->assertFileDoesNotExist( $key );

		// The whole line, as an agent runs it: nothing typed in, the key only in its environment.
		[ $code, $out ] = $this->run_line( $line, array( 'DISPATCH_KEY' => self::GOOD ) );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( 'Using DISPATCH_KEY from the environment.', $out );
		$this->assertStringNotContainsString( 'Paste your key', $out );
		$this->assertSame( self::GOOD . "\n", file_get_contents( $key ) );
		$this->assertFileExists( "$this->home/.claude/skills/dispatch/SKILL.md" );
		$this->assertFileExists( "$this->home/.claude/hooks/dispatch-tokens.py" );
		foreach ( file( "$this->home/curl-args", FILE_IGNORE_NEW_LINES ) as $call ) {
			$this->assertStringNotContainsString( self::GOOD, $call, 'The key was on the command line.' );
		}
		$this->assertStringContainsString( rest_url( 'dispatch/v1/setup/sh' ), file_get_contents( "$this->home/curl-args" ) );

		// Again, with no DISPATCH_KEY: the saved key fetches it, and is kept without asking.
		[ $code, $out ] = $this->run_line( $line, array() );
		$this->assertSame( 0, $code, $out );
		$this->assertStringContainsString( 'already has a Dispatch key that works', $out );
		$this->assertStringNotContainsString( 'Press Enter to keep it', $out );
		$this->assertStringNotContainsString( 'Using DISPATCH_KEY', $out );

		// A saved key that stopped working: DISPATCH_KEY takes its place.
		file_put_contents( $key, self::WRONG . "\n" );
		[ $code, $out ] = $this->run_setup( '', array( '--quiet' ), array( 'DISPATCH_KEY' => self::GOOD ) );
		$this->assertSame( 0, $code, $out );
		$this->assertSame( self::GOOD . "\n", file_get_contents( $key ) );

		[ $code, $out ] = $this->run_setup( '', array( '--quiet', '--dialog' ) );
		$this->assertSame( 1, $code );
	}

	/** Runs a terminal line in sh from the home folder. Returns [exit code, output]. */
	private function run_line( string $line, array $env ): array {
		$proc = proc_open( array( '/bin/sh', '-c', $line ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $this->home,
			array_merge( array( 'HOME' => $this->home, 'PATH' => "$this->home/bin:/usr/bin:/bin" ), $env ) );
		fclose( $pipes[0] );
		$out  = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		$code = proc_close( $proc );
		$this->assertStringNotContainsString( self::GOOD, $out, 'A key was shown.' );
		return array( $code, $out );
	}

	public function test_the_setup_link_works_only_as_made_and_runs_out() {
		$now  = time();
		$link = Home::setup_link( 'linux', $now );
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $q );
		$this->assertSame( array( 'action', 'platform', 'until', 'sig' ), array_keys( $q ) );
		$this->assertSame( Installer::download( 'linux' )['body'], Home::linked_installer( 'linux', $q['until'], $q['sig'], $now )['body'] );
		$this->assertStringNotContainsString( self::GOOD, $link );

		// Signed, and only for the time it was made for.
		$this->refused( 'forbidden', fn() => Home::linked_installer( 'linux', $q['until'], strrev( $q['sig'] ), $now ) );
		$this->refused( 'forbidden', fn() => Home::linked_installer( 'linux', (string) ( $q['until'] + 3600 ), $q['sig'], $now ) );
		$this->refused( 'forbidden', fn() => Home::linked_installer( 'linux', $q['until'], '', $now ) );
		$this->refused( 'forbidden', fn() => Home::linked_installer( 'windows', $q['until'], $q['sig'], $now ) );
		$this->assertStringContainsString( 'run out', $this->refused( 'forbidden', fn() => Home::linked_installer( 'linux', $q['until'], $q['sig'], $now + Home::LINK_MINUTES * 60 + 1 ) )->getMessage() );
		$this->refused( 'invalid', fn() => Home::setup_link( 'windows' ) );

		// Anyone with the link gets it (a terminal has no login); the plain download still needs one.
		$this->assertNotFalse( has_action( 'admin_post_nopriv_dispatch_setup_script', array( Home::class, 'send_linked' ) ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_dispatch_installer' ) );

		// The line: fetch into ~/.config/dispatch/setup.sh, then run it from there.
		$line = Home::setup_line( 'linux', $now );
		$this->assertSame( "curl -fsSL --create-dirs -o ~/.config/dispatch/setup.sh '" . Home::setup_link( 'linux', $now ) . "' && sh ~/.config/dispatch/setup.sh", $line );
		$this->assertStringNotContainsString( "'", Home::setup_link( 'linux', $now ), 'The link would break out of its quotes.' );
	}
}
