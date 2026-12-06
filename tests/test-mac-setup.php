<?php
use Dispatch\Installer;

/**
 * The Mac installer (DSP-58): the Dispatch Setup app runs the Mac and Linux script with --dialog, so every question
 * is a macOS dialog (osascript) and no Terminal window opens. Here the script the app carries runs in a real POSIX
 * shell, told it is on a Mac by a stand-in uname, with stand-ins for osascript (answering from a list, and noting
 * each dialog), xcode-select, curl and claude.
 */
class Test_Mac_Setup extends Dispatch_TestCase {

	const GOOD  = 'R09PRA==';
	const WRONG = 'V1JPTkc=';

	private string $home;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_owner' ) ) );
		$this->home = get_temp_dir() . 'dispatch-mac-test-' . wp_generate_password( 8, false );
		mkdir( "$this->home/bin", 0700, true );
		mkdir( "$this->home/tmp", 0700 );
		file_put_contents( "$this->home/setup.sh", Installer::steps( Installer::values(), 'mac' ) );
		$good = self::GOOD;
		$this->tool( 'curl', <<<SH
#!/bin/sh
h=\$(cat)
case "\$h" in
'Authorization: Basic $good') printf '%s\\n%s' '{"user":"sarah","agent":"Sarah'"'"'s Mac","name_from":"key","can_write":true}' 200 ;;
*) printf '%s\\n%s' '{"code":"rest_not_logged_in"}' 401 ;;
esac
SH
		);
		$this->tool( 'uname', "#!/bin/sh\necho Darwin\n" );
		// Apple's developer tools are in unless a test takes them out; --install is noted.
		$this->tool( 'xcode-select', "#!/bin/sh\necho \"\$*\" >> \"\$HOME/xcode-select-args\"\n[ \"\$1\" = -p ] && [ ! -f \"\$HOME/no-dev-tools\" ] && echo /Library/Developer/CommandLineTools\n[ \"\$1\" = -p ] && [ -f \"\$HOME/no-dev-tools\" ] && exit 2\nexit 0\n" );
		// Each dialog: its text and buttons, after a line "===". A question takes the next line of $HOME/answers
		// (CANCEL is the Cancel button); a message with only OK takes none.
		$this->tool( 'osascript', <<<'SH'
#!/bin/sh
script=''
while [ "${1:-}" = -e ]; do script="$script$2
"; shift 2; done
{ echo ===; printf '%s\n' "$@"; } >> "$HOME/dialogs"
printf '%s\n' "$@" >> "$HOME/osascript-args"
case "$script" in *'buttons {"OK"}'*) exit 0 ;; esac
a=$(head -n 1 "$HOME/answers" 2>/dev/null || true)
tail -n +2 "$HOME/answers" > "$HOME/answers.tmp" 2>/dev/null && mv "$HOME/answers.tmp" "$HOME/answers"
[ "$a" = CANCEL ] && { echo 'execution error: User canceled. (-128)' >&2; exit 1; }
printf '%s\n' "$a"
SH
		);
		// Not Claude Code (the server has a real one on the PATH): only the desktop app, so ~/.claude.json is edited.
		$this->tool( 'claude', "#!/bin/sh\nexit 127\n" );
	}

	public function tear_down() {
		exec( 'rm -rf ' . escapeshellarg( $this->home ) );
		parent::tear_down();
	}

	private function tool( string $name, string $body ): void {
		file_put_contents( "$this->home/bin/$name", $body );
		chmod( "$this->home/bin/$name", 0700 );
	}

	/** Runs the script as the app does (--dialog, nothing on standard input), answering $answers. Returns [code, output, dialogs]. */
	private function run_app( array $answers ): array {
		file_put_contents( "$this->home/answers", $answers ? implode( "\n", $answers ) . "\n" : '' );
		@unlink( "$this->home/dialogs" );
		$proc = proc_open(
			array( '/bin/sh', "$this->home/setup.sh", '--dialog' ),
			array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes,
			$this->home,
			array( 'HOME' => $this->home, 'PATH' => "$this->home/bin:/usr/bin:/bin", 'TMPDIR' => "$this->home/tmp/" )
		);
		$out     = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		$code    = proc_close( $proc );
		$dialogs = is_file( "$this->home/dialogs" ) ? explode( "===\n", substr( file_get_contents( "$this->home/dialogs" ), 4 ) ) : array();
		$log     = (string) @file_get_contents( "$this->home/tmp/dispatch-setup-" . posix_getuid() . '.log' );
		foreach ( array( self::GOOD, self::WRONG ) as $key ) {
			$this->assertStringNotContainsString( $key, $out . $log . implode( '', $dialogs ) . (string) @file_get_contents( "$this->home/osascript-args" ), 'A key was shown, logged or put on a command line.' );
		}
		$this->assertSame( '', $out, 'The app printed something: with --dialog it all goes to the log.' );
		return array( $code, $log, $dialogs );
	}

	/** Every file under the home but the stand-ins' own, with its contents: for "nothing changed". */
	private function snapshot(): array {
		$all = array();
		$it  = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->home, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $f ) {
			$rel = substr( $f->getPathname(), strlen( $this->home ) + 1 );
			if ( ! preg_match( '#^(tmp/|bin/|answers|dialogs|osascript-args|xcode-select-args|no-dev-tools|setup\.sh$)#', $rel ) ) {
				$all[ $rel ] = file_get_contents( $f->getPathname() );
			}
		}
		ksort( $all );
		return $all;
	}

	public function test_it_asks_in_dialogs_lets_you_try_again_then_repairs_and_removes() {
		$cfg = "$this->home/.config/dispatch";
		[ $code, $log, $d ] = $this->run_app( array( 'not a key!', self::WRONG, ' ' . self::GOOD . ' ' ) );
		$this->assertSame( 0, $code, $log );
		$this->assertCount( 4, $d, implode( "\n---\n", $d ) );
		$this->assertStringStartsWith( "Paste your Dispatch key. Make one on your Dispatch home and press Copy there:\n" . admin_url( 'admin.php?page=dispatch' ), $d[0] );
		$this->assertStringStartsWith( "That doesn't look like a Dispatch key", $d[1] );
		$this->assertStringStartsWith( "Dispatch didn't accept that key.", $d[2], 'A wrong key was not turned away in plain words.' );
		$this->assertStringContainsString( 'Paste the key again:', $d[2] );
		$this->assertStringStartsWith( "Ready. Dispatch knows this computer as \"Sarah's Mac\" (your login: sarah).", $d[3] );
		$this->assertStringContainsString( 'say hello in its Code tab', $d[3] );
		$this->assertStringContainsString( 'open Dispatch Setup again', $d[3] );
		$this->assertStringContainsString( 'Dispatch setup for this Mac account', $log );
		$this->assertStringContainsString( 'Step 6 of 6', $log );

		$this->assertSame( self::GOOD . "\n", file_get_contents( "$cfg/key" ) );
		$this->assertSame( '600', substr( sprintf( '%o', fileperms( "$cfg/key" ) ), -3 ) );
		$this->assertFileExists( "$cfg/mac-setup" );
		$this->assertFileExists( "$cfg/setup.sh", 'No copy was kept for repairing.' );
		$server = json_decode( file_get_contents( "$this->home/.claude.json" ), true )['mcpServers']['dsp'];
		$this->assertSame( rest_url( 'mcp/dispatch' ), $server['url'] );
		$this->assertSame( "sh '$cfg/mcp-headers'", $server['headersHelper'] );
		exec( 'env -i HOME=' . escapeshellarg( $this->home ) . ' PATH=/usr/bin:/bin ' . $server['headersHelper'], $h );
		$this->assertSame( array( 'Authorization' => 'Basic ' . self::GOOD ), json_decode( implode( '', $h ), true ) );
		// The token hook runs Python by its full path: the Claude app's PATH may find only Apple's stand-in.
		$hook = json_decode( file_get_contents( "$this->home/.claude/settings.json" ), true )['hooks']['PostToolUse'][0]['hooks'][0]['command'];
		$this->assertMatchesRegularExpression( "#^'/[^']*python3' '" . preg_quote( "$this->home/.claude/hooks/dispatch-tokens.py", '#' ) . "'$#", $hook );
		$this->assertFileExists( "$this->home/.claude/skills/dispatch/SKILL.md" );
		$this->assertStringNotContainsString( '--install', (string) @file_get_contents( "$this->home/xcode-select-args" ) );

		// Opened again: repair or take it off. Cancel changes nothing.
		$before = $this->snapshot();
		[ $code, , $d ] = $this->run_app( array( 'Cancel' ) );
		$this->assertSame( 0, $code );
		$this->assertCount( 1, $d );
		$this->assertStringStartsWith( 'Dispatch is already set up on this Mac account. Repair it, or take Dispatch off?', $d[0] );
		$this->assertStringEndsWith( "Cancel\nTake Dispatch off\nRepair\n", $d[0] );
		$this->assertSame( $before, $this->snapshot() );

		// Repair, keeping the key: nothing asked for it, and it comes out the same.
		[ $code, $log, $d ] = $this->run_app( array( 'Repair', 'Keep it' ) );
		$this->assertSame( 0, $code, $log );
		$this->assertCount( 3, $d );
		$this->assertStringContainsString( "There's a Dispatch key saved here that works", $d[1] );
		$this->assertStringStartsWith( 'Ready.', $d[2] );
		// Besides the time it was set up, only a dated copy of Claude Code's settings is new (kept before changing them).
		$after = array_filter( $this->snapshot(), fn( $f ) => ! str_starts_with( $f, '.claude.json.before-dispatch-setup-' ), ARRAY_FILTER_USE_KEY );
		unset( $before['.config/dispatch/mac-setup'], $after['.config/dispatch/mac-setup'] );
		$this->assertSame( $before, $after );

		// Take it off.
		[ $code, $log, $d ] = $this->run_app( array( 'Take Dispatch off' ) );
		$this->assertSame( 0, $code, $log );
		$this->assertCount( 2, $d );
		$this->assertStringStartsWith( 'Dispatch is off this Mac account.', $d[1] );
		$this->assertStringContainsString( "revoke \"Sarah's Mac\"", $d[1] );
		$this->assertFileDoesNotExist( "$cfg/key" );
		$this->assertFileDoesNotExist( "$this->home/.claude.json" );
		$this->assertFileDoesNotExist( "$this->home/.claude/settings.json" );
		$this->assertFileDoesNotExist( "$this->home/.claude/skills/dispatch/SKILL.md" );
	}

	public function test_cancel_or_a_read_only_key_saves_nothing_and_says_why() {
		[ $code, , $d ] = $this->run_app( array( 'CANCEL' ) );
		$this->assertSame( 1, $code );
		$this->assertCount( 2, $d );
		$this->assertStringStartsWith( 'No key, so nothing was changed.', $d[1] );
		$this->assertStringEndsWith( "\ncaution\n", $d[1], 'What went wrong is not shown as a warning.' );
		$this->assertSame( array(), $this->snapshot(), 'Something was saved without a key.' );
	}

	public function test_without_python_it_offers_apples_developer_tools_and_carries_on() {
		touch( "$this->home/no-dev-tools" );
		$this->tool( 'python3', "#!/bin/sh\nexit 1\n" );
		[ $code, $log, $d ] = $this->run_app( array( 'Install them', self::GOOD ) );
		$this->assertSame( 0, $code, $log );
		$this->assertCount( 3, $d );
		$this->assertStringStartsWith( "Python 3 isn't on this Mac yet.", $d[0] );
		$this->assertStringEndsWith( "Not now\nInstall them\n", $d[0] );
		$this->assertStringContainsString( '--install', file_get_contents( "$this->home/xcode-select-args" ), "Apple's installer wasn't opened." );
		$this->assertStringContainsString( "Tokens won't be counted until Python 3 is installed", $d[2] );
		// Without Python the server still goes in (written whole, as nothing had a settings file), and no hook.
		$this->assertSame( rest_url( 'mcp/dispatch' ), json_decode( file_get_contents( "$this->home/.claude.json" ), true )['mcpServers']['dsp']['url'] );
		$this->assertFileDoesNotExist( "$this->home/.claude/settings.json" );
	}
}
