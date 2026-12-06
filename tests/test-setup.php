<?php
use Dispatch\Admin\Home;
use Dispatch\AgentKeys;
use Dispatch\Installer;

/**
 * The installers (DSP-56, DSP-57, DSP-78, DSP-80): the same file for everyone, served behind the login from the
 * Dispatch home, holding the site's address and the files it installs and no key. Each asks for the key when it runs
 * and checks it with Dispatch (whoami) before saving it. On Windows the download is a setup wizard built with NSIS
 * (bin/build-installer); here a stand-in program and manifest play the build.
 */
class Test_Setup extends Dispatch_TestCase {

	private int $omar;

	/** Where the stand-in build is. */
	private string $build;

	/** Keys the fake curl knows: base64 of GOOD, READ and WRONG. */
	const GOOD  = 'R09PRA==';
	const READ  = 'UkVBRA==';
	const WRONG = 'V1JPTkc=';

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->omar = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'user_login' => 'omar', 'display_name' => 'Omar' ) );
		wp_set_current_user( $this->omar );
		$this->build = get_temp_dir() . 'dispatch-build-' . wp_generate_password( 8, false );
		mkdir( $this->build, 0700 );
		add_filter( 'dispatch_installer_build_dir', fn() => $this->build );
		$this->make_build();
		$this->make_build( array(), "PK\x03\x04 a stand-in Mac app", 'mac' );
	}

	public function tear_down() {
		exec( 'rm -rf ' . escapeshellarg( $this->build ) );
		parent::tear_down();
	}

	/**
	 * A stand-in for what bin/build-installer leaves: the program and its manifest, built for this site from the steps
	 * the server fills in now (the Mac app notarized), with $change made to the manifest. Returns the program's bytes.
	 */
	private function make_build( array $change = array(), string $bytes = "MZ\x90\x00 a stand-in installer", string $platform = 'windows' ): string {
		$file = $this->build . '/' . Installer::PLATFORMS[ $platform ]['built'];
		file_put_contents( $file, $bytes );
		$values   = Installer::values();
		$manifest = array_merge(
			array(
				'file'         => Installer::filename( $platform ),
				'sha256'       => hash( 'sha256', $bytes ),
				'site'         => $values['SITE'],
				'mcp_url'      => $values['MCP_URL'],
				'steps_sha256' => hash( 'sha256', Installer::steps( $values, $platform ) ),
			),
			'mac' === $platform ? array( 'notarized' => true ) : array(),
			$change
		);
		file_put_contents( "$file.manifest", wp_json_encode( $manifest ) );
		return $bytes;
	}

	/** Every saved application password on the site, for "nothing was made". */
	private function all_keys(): int {
		global $wpdb;
		$n = 0;
		foreach ( $wpdb->get_col( "SELECT user_id FROM $wpdb->usermeta WHERE meta_key = '_application_passwords'" ) as $uid ) {
			$n += count( WP_Application_Passwords::get_user_application_passwords( (int) $uid ) );
		}
		return $n;
	}

	public function test_the_downloads_hold_no_key_and_are_the_same_for_everyone() {
		$sarah = self::factory()->user->create( array( 'role' => 'dispatch_member', 'user_login' => 'sarah' ) );
		$keys  = array( AgentKeys::generate( $this->omar, 'Desk' ), AgentKeys::generate( $sarah, "Sarah's laptop" ) );
		$before = $this->all_keys();
		foreach ( array_keys( Installer::PLATFORMS ) as $platform ) {
			wp_set_current_user( $this->omar );
			$omars = Home::installer( $platform );
			wp_set_current_user( $sarah );
			$sarahs = Home::installer( $platform );
			$this->assertSame( $omars, $sarahs, "The $platform file differs from one person to another." );

			$body = $omars['body'];
			foreach ( $keys as $made ) {
				[ $login, $password ] = explode( ':', base64_decode( $made['key'] ), 2 );
				foreach ( array( $made['key'], $password, str_replace( ' ', '', $password ) ) as $secret ) {
					$this->assertStringNotContainsString( $secret, $body, "A key reached the $platform file." );
				}
			}
			$this->assertStringNotContainsString( "Sarah's laptop", $body, 'A computer name reached the file.' );
			$this->assertSame( 'dispatch-setup.' . Installer::PLATFORMS[ $platform ]['ext'], $omars['filename'] );
			if ( isset( Installer::PLATFORMS[ $platform ]['built'] ) ) {
				// The program as it was built, byte for byte: what goes in it is checked where it's built (below).
				$this->assertSame( file_get_contents( $this->build . '/' . Installer::PLATFORMS[ $platform ]['built'] ), $body );
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( "/^(?:DISPATCH_KEY=|\\\$DispatchKey = )'[^']/m", $body, "The $platform file sets a key." );
			$this->assertStringNotContainsString( '{{', $body );
			$this->assertStringContainsString( untrailingslashit( home_url() ), $body, "The $platform file doesn't know the site." );
			$this->assertStringContainsString( rest_url( 'mcp/dispatch' ), $body );
		}
		$this->assertSame( $before, $this->all_keys(), 'A download made a key.' );
	}

	public function test_only_someone_logged_in_with_a_dispatch_role_gets_one() {
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->refused( 'unauthorized', fn() => Home::installer( 'windows' ) )->status );
		$this->assertSame( 401, $this->refused( 'unauthorized', fn() => Home::installer( 'windows-script' ) )->status );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->refused( 'forbidden', fn() => Home::installer( 'windows' ) )->status );
		$this->assertSame( 403, $this->refused( 'forbidden', fn() => Home::installer( 'windows-script' ) )->status );
		wp_set_current_user( $this->omar );
		$this->refused( 'invalid', fn() => Home::installer( 'amiga' ) );
		// admin-post.php sends it to someone logged in only: there is no handler for visitors.
		$this->assertNotFalse( has_action( 'admin_post_dispatch_installer', array( Home::class, 'send_installer' ) ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_dispatch_installer' ), 'Visitors can download the installer.' );
		$this->assertSame( admin_url( 'admin-post.php?action=dispatch_installer&platform=mac' ), Home::download_url( 'mac' ) );
	}

	public function test_the_download_is_an_attachment() {
		$exe = Home::installer( 'windows' );
		$this->assertSame( 'attachment; filename="dispatch-setup.exe"', $exe['headers']['Content-Disposition'] );
		$this->assertSame( (string) strlen( $exe['body'] ), $exe['headers']['Content-Length'] );
		$this->assertSame( 'application/octet-stream', $exe['headers']['Content-Type'] );

		$file = Home::installer( 'windows-script' );
		$h    = $file['headers'];
		$this->assertSame( 'attachment; filename="dispatch-setup.cmd"', $h['Content-Disposition'] );
		$this->assertStringContainsString( 'private', $h['Cache-Control'] );
		$this->assertSame( 'application/octet-stream', $h['Content-Type'] );
		$this->assertSame( (string) strlen( $file['body'] ), $h['Content-Length'] );
		$this->assertStringNotContainsString( "\n", str_replace( "\r\n", '', $file['body'] ), 'A Windows file has a bare line ending.' );
		$this->assertStringStartsWith( '@echo off', $file['body'], 'The guard line reached the file.' );
	}

	/**
	 * The Windows installer is sent only as it was built for this site, from the steps this server fills in now
	 * (DSP-80): a program changed since, one built for another site or MCP address, one built from other steps (an
	 * older plugin), or no build at all is refused, never sent.
	 */
	public function test_the_windows_installer_is_sent_only_as_built_for_this_site_and_these_steps() {
		$bytes = $this->make_build();
		$this->assertSame( $bytes, Installer::download( 'windows' )['body'] );

		$cases = array(
			'sha256'       => array( 'sha256' => hash( 'sha256', 'something else' ) ),
			'site'         => array( 'site' => 'https://another.example' ),
			'mcp_url'      => array( 'mcp_url' => 'https://another.example/wp-json/mcp/dispatch' ),
			'steps_sha256' => array( 'steps_sha256' => hash( 'sha256', Installer::steps( array( 'SITE' => 'https://another.example', 'MCP_URL' => 'x' ) ) ) ),
		);
		foreach ( $cases as $field => $change ) {
			$this->make_build( $change );
			$e = $this->refused( 'database', fn() => Installer::download( 'windows' ) );
			$this->assertSame( 500, $e->status );
			$this->assertStringContainsString( "out of date ($field)", $e->getMessage() );
		}
		// The program changed after the manifest was written.
		$this->make_build();
		file_put_contents( "$this->build/windows-installer", 'MZ tampered' );
		$this->assertStringContainsString( '(sha256)', $this->refused( 'database', fn() => Installer::download( 'windows' ) )->getMessage() );
		// A field missing from the manifest.
		$this->make_build();
		$m = json_decode( file_get_contents( "$this->build/windows-installer.manifest" ), true );
		unset( $m['steps_sha256'] );
		file_put_contents( "$this->build/windows-installer.manifest", wp_json_encode( $m ) );
		$this->refused( 'database', fn() => Installer::download( 'windows' ) );
		// Not built.
		unlink( "$this->build/windows-installer" );
		$this->assertStringContainsString( "hasn't been built", $this->refused( 'database', fn() => Installer::download( 'windows' ) )->getMessage() );
		// The built folder is served by nobody: it starts with a dot, and neither name ends in an extension nginx serves.
		$this->assertStringEndsWith( '/installers/.build', remove_all_filters( 'dispatch_installer_build_dir' ) ? Installer::build_dir() : '' );
		$this->assertDoesNotMatchRegularExpression( '/\.\w+$/', Installer::PLATFORMS['windows']['built'] );
	}

	/**
	 * The Mac app (DSP-58) is sent only as built for this site from the script this server fills in now, and only
	 * notarized: a test build (signed ad hoc), a stale or tampered one, or none at all is refused, never sent. The script
	 * it runs is the Linux download, byte for byte, so the two never drift apart.
	 */
	public function test_the_mac_app_is_sent_only_notarized_and_built_for_this_site_and_this_script() {
		$bytes = $this->make_build( array(), "PK\x03\x04 the app", 'mac' );
		$sent  = Installer::download( 'mac' );
		$this->assertSame( $bytes, $sent['body'] );
		$this->assertSame( 'attachment; filename="dispatch-setup.zip"', $sent['headers']['Content-Disposition'] );
		$this->assertSame( Installer::download( 'linux' )['body'], Installer::steps( Installer::values(), 'mac' ) );

		$cases = array(
			'sha256'       => array( 'sha256' => hash( 'sha256', 'something else' ) ),
			'site'         => array( 'site' => 'https://another.example' ),
			'mcp_url'      => array( 'mcp_url' => 'https://another.example/wp-json/mcp/dispatch' ),
			'steps_sha256' => array( 'steps_sha256' => hash( 'sha256', Installer::steps( array( 'SITE' => 'https://another.example', 'MCP_URL' => 'x' ), 'mac' ) ) ),
			'notarized'    => array( 'notarized' => false ),
		);
		foreach ( $cases as $field => $change ) {
			$this->make_build( $change, $bytes, 'mac' );
			$e = $this->refused( 'database', fn() => Installer::download( 'mac' ) );
			$this->assertSame( 500, $e->status );
			$this->assertStringContainsString( 'notarized' === $field ? "isn't notarized" : "out of date ($field)", $e->getMessage() );
		}
		// The Windows steps are no stand-in for the Mac script.
		$this->make_build( array( 'steps_sha256' => hash( 'sha256', Installer::steps( Installer::values() ) ) ), $bytes, 'mac' );
		$this->refused( 'database', fn() => Installer::download( 'mac' ) );
		// No notarized field at all: a build from before it was checked.
		$this->make_build( array(), $bytes, 'mac' );
		$m = json_decode( file_get_contents( "$this->build/mac-installer.manifest" ), true );
		unset( $m['notarized'] );
		file_put_contents( "$this->build/mac-installer.manifest", wp_json_encode( $m ) );
		$this->refused( 'database', fn() => Installer::download( 'mac' ) );
		unlink( "$this->build/mac-installer" );
		$this->assertStringContainsString( "hasn't been built", $this->refused( 'database', fn() => Installer::download( 'mac' ) )->getMessage() );
		$this->assertDoesNotMatchRegularExpression( '/\.\w+$/', Installer::PLATFORMS['mac']['built'] );
		$this->refused( 'invalid', fn() => Installer::steps( Installer::values(), 'linux' ) );
	}

	/** The installer and the plain script run the very same steps: the installer's are the plain script's second part. */
	public function test_the_installer_and_the_plain_script_run_the_same_steps() {
		$steps = Installer::steps( Installer::values() );
		$this->assertSame( "\r\n" . $steps, $this->windows_ps() );
		$this->assertStringNotContainsString( '{{', $steps );
		$this->assertStringNotContainsString( "\n", str_replace( "\r\n", '', $steps ), 'The steps have a bare line ending.' );
		$this->assertStringContainsString( "\$DispatchSite = '" . untrailingslashit( home_url() ) . "'\r\n", $steps );
		$this->assertStringContainsString( "\$DispatchKey = ''\r\n", $steps );
	}

	/**
	 * The steps the installer runs hidden: nothing asks a question when the installer runs them, the key it hands
	 * over is read and its file deleted before anything else happens, and every change to the account goes through
	 * a place a sandbox can stand in for, so a test run never touches the real account.
	 */
	public function test_the_steps_ask_nothing_for_the_installer_and_can_be_sandboxed() {
		$ps = Installer::steps( Installer::values() );
		// Four questions, each asked only when the plain script runs them, never in the installer's mode.
		$this->assertSame( 4, substr_count( $ps, 'Read-Host' ) );
		$this->assertSame( 1, substr_count( $ps, '$got = Ask-Key' ) );
		// Nor in a quiet run (DSP-124): the installer's /S and the plain script's quiet.
		$this->assertMatchesRegularExpression( "/if \\(-not \\\$Mode -and \\\$already -and -not \\\$Gui -and -not \\\$Quiet\\) \\{(?:(?!\\r\\n\\t\\}).)*Read-Host 'Your choice'/s", $ps );
		$this->assertMatchesRegularExpression( "/\\} elseif \\(\\\$Gui -or \\\$Quiet\\) \\{[^{}]*\\{[^{}]*\\}[^{}]*\\{[^{}]*\\}\\r\\n\\t\\t\\} else \\{\\r\\n\\t\\t\\t\\\$answer = \\(Read-Host '  Install Python 3 now\\?/", $ps );
		$this->assertMatchesRegularExpression( "/if \\(-not \\\$Check -and -not \\\$Quiet\\) \\{\\r\\n\\t+\\\$answer = \\(Read-Host '  Press Enter to keep it/", $ps );
		$quiet = strpos( $ps, "if (-not \$DispatchKey -and \$Quiet -and -not \$Check) {" );
		$this->assertNotFalse( $quiet );
		$this->assertLessThan( strpos( $ps, '$got = Ask-Key' ), $quiet, 'A quiet run takes DISPATCH_KEY before it could ask.' );
		$this->assertStringContainsString( '$k = Test-PastedKey $EnvKey', substr( $ps, $quiet, 600 ), "The environment's key is used unchecked." );
		$gui   = strpos( $ps, "\tif (\$Gui) {\r\n\t\t# The installer's key page took the key" );
		$plain = strpos( $ps, "\t} else {\r\n\t\tif (\$oldKey) {", $gui );
		$this->assertNotFalse( $gui );
		$this->assertNotFalse( $plain );
		$this->assertGreaterThan( $plain, strpos( $ps, "Read-Host '  Press Enter to keep it" ) );
		$this->assertGreaterThan( $plain, strpos( $ps, '$got = Ask-Key' ) );
		$this->assertStringNotContainsString( 'Read-Host', substr( $ps, $gui, $plain - $gui ) );
		$this->assertStringContainsString( "if (\$Gui) {\r\n\t\t# The installer's key page took the key", $ps );
		$this->assertStringContainsString( "} elseif (\$Gui -or \$Quiet) {\r\n\t\t\tif (\"\$env:DISPATCH_SETUP_PYTHON\" -eq 'yes')", $ps );
		// The key file: read, then deleted in the same breath, before the first step.
		$this->assertStringContainsString( 'try { $k = [IO.File]::ReadAllText($f) } catch { } finally { Remove-Item -LiteralPath $f -Force', $ps );
		$this->assertLessThan( strpos( $ps, "Step 'Step 1 of 6" ), strpos( $ps, "if (\$Gui) { \$PastedKey = Read-KeyFile }" ) );
		// The account's variables only through Get-UserVar and Set-UserVar, and its files only under $UserHome.
		$this->assertSame( 2, preg_match_all( "/\\[Environment\\]::\\w+EnvironmentVariable\\([^)]*'User'\\)/", $ps ), 'The account\'s variables are changed outside Get-UserVar and Set-UserVar.' );
		$this->assertSame( 1, preg_match_all( '/\$HOME\b/i', $ps ), 'A path is made from $HOME, which the sandbox does not move.' );
		$this->assertStringContainsString( '$UserHome = if ($env:USERPROFILE) { $env:USERPROFILE } else { $HOME }', $ps );
		$this->assertStringContainsString( "Remove-Item Env:CLAUDE_CONFIG_DIR", $ps );
		$this->assertStringContainsString( "if (\$Sandbox) { Note 'In the sandbox: winget is not run.'; return \$null }", $ps );
	}

	/** The installer's source, as bin/build-installer builds it. */
	private function nsis(): string {
		$file = dirname( __DIR__ ) . '/clients/claude-code/windows/dispatch-setup.nsi';
		$this->assertFileExists( $file, 'bin/test did not bring the installer\'s source.' );
		return file_get_contents( $file );
	}

	/**
	 * What bin/build-installer builds the installer from (it runs on the Mac; makensis isn't on the server): a wizard
	 * for this account only, no window from anything it runs, the key never on a command line, registered where
	 * Settings > Apps finds it, and a sandbox the uninstaller can't leave.
	 */
	public function test_the_installer_is_built_from_a_safe_source() {
		$nsi  = $this->nsis();
		$code = implode( "\n", array_filter( explode( "\n", $nsi ), fn( $l ) => ! preg_match( '/^\s*;/', $l ) ) );
		$this->assertStringContainsString( "RequestExecutionLevel user\n", $code );
		$this->assertStringContainsString( "Unicode true\n", $code );
		$this->assertStringNotContainsString( 'HKLM', $code, 'It writes for every account.' );
		// /S asks nothing (DSP-124): the steps run quiet, falling back to DISPATCH_KEY; every run starts with quiet cleared.
		$this->assertMatchesRegularExpression( '/\$\{If\} \$\{Silent\}\n\t\t!insertmacro SetEnv DISPATCH_SETUP_QUIET 1\n/', $code );
		$this->assertMatchesRegularExpression( '/Function \$\{un\}Prepare\n(?:(?!FunctionEnd).)*!insertmacro ClearEnv DISPATCH_SETUP_QUIET\n(?:(?!FunctionEnd).)*FunctionEnd/s', $code );
		// Programs run only through nsExec, which shows no window; the only ExecShell opens the home page.
		$this->assertDoesNotMatchRegularExpression( '/^\s*(Exec|ExecWait)\s/m', $code, 'A program runs in a window.' );
		$this->assertSame( array( '	ExecShell "open" "${HOME_PAGE}"' ), array_values( preg_grep( '/ExecShell/', explode( "\n", $code ) ) ) );
		preg_match_all( '/nsExec::\w+[^\n]*/', $code, $runs );
		$this->assertNotEmpty( $runs[0] );
		foreach ( $runs[0] as $run ) {
			$this->assertStringNotContainsString( '$Key', $run, "The key is on a command line: $run" );
			if ( str_contains( $run, 'PowerShell' ) ) {
				$this->assertStringContainsString( '-NonInteractive -ExecutionPolicy Bypass -File "$PLUGINSDIR\dispatch-setup.ps1"', $run );
			}
		}
		// The key reaches the steps only through a file in a folder only its owner can open, and is forgotten after.
		$this->assertSame( 1, substr_count( $code, 'FileWrite $R0 $Key' ) );
		$write = substr( $code, strpos( $code, 'Function WriteKeyFile' ), 900 );
		$private = strpos( $write, "nsExec::Exec '\"\$SYSDIR\\icacls.exe\" \"\$PLUGINSDIR\\k\" /inheritance:r /grant:r *S-1-3-4:(OI)(CI)F'" );
		$this->assertNotFalse( $private, 'The key folder is not made private (inherited permissions removed, only its owner allowed).' );
		$this->assertLessThan( strpos( $write, 'FileWrite' ), $private );
		$this->assertStringContainsString( "\${If} \$R0 != 0\n\t\tSetErrors\n\t\tReturn", $write, 'The key is written even when the folder could not be made private.' );
		$this->assertSame( 2, substr_count( $code, "Call ForgetKeyFile\n\t\tStrCpy \$Key \"\"" ), 'The installer keeps the key after setting up.' );
		$this->assertSame( 1, substr_count( $code, "Call RunSteps\n\tCall ForgetKeyFile\n\tEnableWindow" ), 'The key page keeps the key file after the check.' );
		// Next on the key page goes on only when Dispatch took the key.
		$leave = substr( $code, strpos( $code, 'Function KeyPageLeave' ), 1600 );
		$this->assertStringContainsString( "StrCpy \$0 \"look\"", $leave );
		$this->assertStringContainsString( "\${If} \$KeyOk != \"ok\"\n\t\t\${NSD_SetText} \$KeyMsg \$ResultText\n\t\tAbort", $leave );
		$this->assertStringContainsString( '${NSD_CreatePassword}', $code );
		// Settings > Apps, per user, and the Start menu's Repair; the uninstaller undoes the setup with "remove".
		$this->assertStringContainsString( '!define UNINSTALL_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\DispatchSetup"', $code );
		$this->assertStringContainsString( 'WriteRegStr HKCU "${UNINSTALL_KEY}" "UninstallString"', $code );
		$this->assertStringContainsString( '!define SHORTCUT "Repair Dispatch setup.lnk"', $code );
		$this->assertStringContainsString( "StrCpy \$0 \"remove\"\n\tStrCpy \$1 \"log\"\n\tCall un.RunSteps", $code );
		// A sandbox run's uninstaller stays in its sandbox, and the sandbox's home is where the steps look.
		$this->assertStringContainsString( 'WriteINIStr "$INSTDIR\sandbox.ini" "sandbox" "dir" $Sandbox', $code );
		$this->assertStringContainsString( 'ReadINIStr $Sandbox "$INSTDIR\sandbox.ini" "sandbox" "dir"', $code );
		$this->assertStringContainsString( '!insertmacro SetEnv USERPROFILE $HomeDir', $code );
		// The site comes from the build; there's no key and no address written into the source.
		$this->assertDoesNotMatchRegularExpression( '#https?://(?!127\.0\.0\.1)[a-z]#', $code );
		$this->assertStringNotContainsString( 'siteuser', $nsi );
	}

	/**
	 * bin/build-installer: the site goes in only as a plain address, the steps come from Installer::steps(), and the
	 * manifest carries every field Installer::built() checks. Run here up to where it needs makensis.
	 */
	public function test_the_build_takes_only_a_plain_site_and_writes_what_the_server_checks() {
		$script = dirname( __DIR__ ) . '/bin/build-installer';
		$this->assertFileExists( $script, 'bin/test did not bring bin/build-installer.' );
		$bad = array( 'https://x.example"; calc', "https://x.example'", 'https://x.example/$(id)', 'http://x.example', 'ftp://x.example', 'https://x example', '' );
		foreach ( $bad as $site ) {
			exec( 'bash ' . escapeshellarg( $script ) . ' windows ' . escapeshellarg( $site ) . ' 2>&1', $out, $code );
			$this->assertSame( 2, $code, "The build took \"$site\": " . implode( ' ', $out ) );
			$out = array();
		}
		// A test build is for this computer's own stand-in only.
		exec( 'bash ' . escapeshellarg( $script ) . ' windows https://x.example /tmp/somewhere 2>&1', $out, $code );
		$this->assertSame( 2, $code );
		$text = file_get_contents( $script );
		$this->assertStringContainsString( 'Dispatch\Installer::steps( array( "SITE" => $argv[2], "MCP_URL" => $argv[3] ) )', $text );
		$this->assertStringContainsString( 'Dispatch\Installer::steps( array( "SITE" => $argv[2], "MCP_URL" => $argv[3] ), "mac" )', $text );
		foreach ( $bad as $site ) {
			exec( 'bash ' . escapeshellarg( $script ) . ' mac ' . escapeshellarg( $site ) . ' 2>&1', $out, $code );
			$this->assertSame( 2, $code, "The Mac build took \"$site\": " . implode( ' ', $out ) );
			$out = array();
		}
		// The Mac app: signed with the hardened runtime, notarized, stapled and checked before it's kept; its manifest
		// says so, and a test build (signed ad hoc) says it isn't.
		foreach ( array( '--options runtime --timestamp --sign "$DISPATCH_SIGN_IDENTITY"', 'xcrun notarytool submit', '--keychain-profile "$DISPATCH_NOTARY_PROFILE" --wait', 'xcrun stapler staple', 'xcrun stapler validate', 'spctl -a -t exec', '"notarized"     => "true" === $argv[6]', 'codesign --force --sign - "$APP"', '"source_sha256" => $argv[5]' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
		$this->assertMatchesRegularExpression( '/NOTARIZED=false\n\tif \[ -n "\$TEST_OUT" \]; then\n\t\tcodesign --force --sign - "\$APP"\n\telse\n(?:\t\t[^\n]*\n)+\t\tNOTARIZED=true\n\tfi/', $text );
		$this->assertStringContainsString( 'makensis -V2 -WX', $text );
		foreach ( array( 'sha256', 'site', 'mcp_url', 'steps_sha256' ) as $field ) {
			$this->assertMatchesRegularExpression( '/"' . $field . '"\s+=>/', $text, "The manifest lacks $field, which the server checks." );
		}
		$this->assertStringContainsString( '"sha256"       => hash_file( "sha256", $argv[1] )', $text );
		$this->assertStringContainsString( 'echo hash( "sha256", $steps );', $text );
		$this->assertStringContainsString( 'OUT="${TEST_OUT:-dispatch/installers/.build}"', $text );
	}

	/**
	 * Runs a Mac or Linux installer in a real POSIX shell, with $input typed in, and a stand-in curl that answers
	 * whoami for the keys above. Returns [exit code, output, the folder it ran in].
	 */
	private function run_shell( string $platform, string $input ): array {
		$dir = get_temp_dir() . 'dispatch-setup-test-' . wp_generate_password( 8, false );
		mkdir( "$dir/bin", 0700, true );
		file_put_contents( "$dir/setup.sh", Installer::download( $platform )['body'] );
		$good = self::GOOD;
		$read = self::READ;
		file_put_contents( "$dir/bin/curl", <<<SH
#!/bin/sh
h=\$(cat)
printf '%s\\n' "\$*" >> "\$HOME/curl-args"
case "\$h" in
'Authorization: Basic $good') printf '%s\\n%s' '{"user":"sarah","agent":"Sarah'"'"'s laptop","name_from":"key","can_write":true}' 200 ;;
'Authorization: Basic $read') printf '%s\\n%s' '{"user":"viewer","agent":"Viewer PC","name_from":"key","can_write":false}' 200 ;;
*) printf '%s\\n%s' '{"code":"rest_not_logged_in"}' 401 ;;
esac
SH
		);
		chmod( "$dir/bin/curl", 0700 );
		// Not Claude Code (the server has a real one on the PATH): the Linux installer goes on without it.
		file_put_contents( "$dir/bin/claude", "#!/bin/sh\nexit 127\n" );
		chmod( "$dir/bin/claude", 0700 );
		$proc = proc_open( array( '/bin/sh', "$dir/setup.sh" ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $dir, array( 'HOME' => $dir, 'PATH' => "$dir/bin:/usr/bin:/bin" ) );
		fwrite( $pipes[0], $input );
		fclose( $pipes[0] );
		$out = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
		return array( proc_close( $proc ), $out, $dir );
	}

	public function test_the_shell_installers_ask_for_the_key_check_it_and_let_you_try_again() {
		foreach ( array( 'linux' ) as $platform ) {
			[ $code, $out, $dir ] = $this->run_shell( $platform, "not a key!\n" . self::WRONG . "\n " . self::GOOD . " \n" );
			$this->assertSame( 0, $code, "The $platform installer failed: $out" );
			$this->assertStringContainsString( "doesn't look like a Dispatch key", $out );
			$this->assertStringContainsString( "Dispatch didn't accept that key", $out, 'A wrong key was not turned away in plain words.' );
			$this->assertStringContainsString( admin_url( 'admin.php?page=dispatch' ), $out, 'It does not say where to make a key.' );
			$this->assertStringContainsString( 'Dispatch knows this computer as "Sarah\'s laptop" (your login: sarah).', $out );
			$this->assertSame( self::GOOD . "\n", file_get_contents( "$dir/.config/dispatch/key" ), 'The checked key was not the one saved.' );
			$this->assertSame( '600', substr( sprintf( '%o', fileperms( "$dir/.config/dispatch/key" ) ), -3 ) );
			$this->assertSame( untrailingslashit( home_url() ) . "\n", file_get_contents( "$dir/.config/dispatch/site" ) );
			foreach ( array( self::GOOD, self::WRONG ) as $key ) {
				$this->assertStringNotContainsString( $key, $out, 'A key was shown.' );
			}
			// A whoami call for each key (the wrong one and the good one; Linux checks the saved one again at the end),
			// the key never on curl's command line.
			$calls = file( "$dir/curl-args", FILE_IGNORE_NEW_LINES );
			$this->assertCount( 'linux' === $platform ? 3 : 2, $calls, "The $platform installer didn't check each key with Dispatch." );
			foreach ( $calls as $call ) {
				$this->assertStringContainsString( rest_url( 'wp-abilities/v1/abilities/dispatch/whoami/run' ), $call );
				$this->assertStringNotContainsString( self::GOOD, $call, 'The key was on the command line.' );
				$this->assertStringNotContainsString( self::WRONG, $call, 'The key was on the command line.' );
			}
			exec( 'rm -rf ' . escapeshellarg( $dir ) );
		}
	}

	public function test_the_shell_installers_save_nothing_without_a_key_dispatch_takes() {
		foreach ( array( 'linux' ) as $platform ) {
			foreach ( array( "\n", '', self::WRONG . "\n" ) as $input ) {
				[ $code, $out, $dir ] = $this->run_shell( $platform, $input );
				$this->assertSame( 1, $code, "The $platform installer carried on with no key: $out" );
				$this->assertStringContainsString( 'No key, so nothing was changed.', $out );
				$this->assertFileDoesNotExist( "$dir/.config/dispatch/key" );
				exec( 'rm -rf ' . escapeshellarg( $dir ) );
			}
			[ $code, $out, $dir ] = $this->run_shell( $platform, self::READ . "\n" );
			$this->assertSame( 1, $code );
			$this->assertStringContainsString( "Your Dispatch login (viewer) can't change anything in Dispatch.", $out );
			$this->assertFileDoesNotExist( "$dir/.config/dispatch/key", 'A key that can only read was saved.' );
			exec( 'rm -rf ' . escapeshellarg( $dir ) );
		}
	}

	/**
	 * Reads a PowerShell single-quoted string the way PowerShell's tokenizer does: a quote character followed by
	 * another is one quote; a lone one ends the string. Returns [the text, whatever follows the string].
	 */
	private function read_ps_string( string $s ): array {
		$chars = mb_str_split( $s );
		$q     = array( "'", "\u{2018}", "\u{2019}", "\u{201A}", "\u{201B}" ); // PowerShell's single quotes, written out here
		$this->assertContains( $chars[0], $q, 'The value is not in single quotes.' );
		$text = '';
		for ( $i = 1, $n = count( $chars ); $i < $n; $i++ ) {
			if ( in_array( $chars[ $i ], $q, true ) ) {
				if ( $i + 1 < $n && in_array( $chars[ $i + 1 ], $q, true ) ) {
					$text .= $chars[ ++$i ];
					continue;
				}
				return array( $text, implode( '', array_slice( $chars, $i + 1 ) ) );
			}
			$text .= $chars[ $i ];
		}
		$this->fail( 'The string never ends.' );
	}

	/** Values that would break a careless installer stay inside their quotes, in PowerShell and in sh. */
	public function test_awkward_values_stay_inside_their_quotes() {
		$awkward = array(
			"Sarah's laptop",
			'O\'Brien\'s "big" PC',
			'$(touch PWNED) ${HOME} `touch PWNED2` $HOME',
			'back\\slash %PATH% !x! & | ; ^ end',
			"curly \u{2019}quote\u{2018} \u{201A}low\u{201B} ''",
			"ends with a quote'",
		);
		foreach ( $awkward as $value ) {
			[ $text, $rest ] = $this->read_ps_string( Installer::ps_quote( $value ) );
			$this->assertSame( array( $value, '' ), array( $text, $rest ), "The value broke out of its PowerShell quotes: \"$value\"." );
			exec( '/bin/sh -c ' . escapeshellarg( 'printf %s ' . Installer::sh_quote( $value ) ), $out );
			$this->assertSame( $value, implode( "\n", $out ), "The value broke out of its shell quotes: \"$value\"." );
			$out = array();
		}
	}

	public function test_control_characters_never_reach_a_file() {
		$filled = Installer::fill( "A={{SITE}}\n", 'linux', array( 'SITE' => "two\nlines\x00" ) );
		$this->assertSame( "A='twolines'\n", $filled );
		$this->refused( 'database', fn() => Installer::fill( "A={{NOPE}}\n", 'linux', array() ) );
		// The key is no longer something a template can ask for.
		$this->refused( 'database', fn() => Installer::fill( "A={{KEY}}\n", 'linux', array( 'KEY' => 'secret' ) ) );
		$this->refused( 'invalid', fn() => Installer::template( 'amiga' ) );
	}

	public function test_the_templates_are_never_served_and_fill_completely() {
		$files = array( Installer::STEPS );
		foreach ( Installer::PLATFORMS as $platform => $p ) {
			if ( isset( $p['built'] ) ) {
				$this->refused( 'invalid', fn() => Installer::template( $platform ) );
				$files[] = $p['steps'];
				continue;
			}
			$files  = array_merge( $files, (array) $p['template'] );
			$filled = Installer::fill( Installer::template( $platform ), $platform, array_fill_keys( Installer::FIELDS, 'x' ) );
			$this->assertStringNotContainsString( '{{', $filled );
			foreach ( Installer::FIELDS as $field ) {
				$this->assertStringContainsString( '{{' . $field . '}}', Installer::template( $platform ), "The $platform template doesn't use $field." );
			}
		}
		foreach ( array_unique( $files ) as $name ) {
			$file = \Dispatch\DIR . '/installers/' . $name;
			$text = file_get_contents( $file );
			$this->assertStringStartsWith( Installer::GUARD, $text, "$file has no guard line." );
			$this->assertStringNotContainsString( '<?', substr( $text, strlen( Installer::GUARD ) ), "$file has PHP past its guard." );
			exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $file ), $out, $code );
			$this->assertSame( array( array(), 0 ), array( $out, $code ), "$file prints something when requested directly." );
		}
	}

	/** The Windows steps, filled in: the plain script's PowerShell part. */
	private function windows_ps(): string {
		return explode( '##POWERSHELL##', Installer::download( 'windows-script' )['body'], 2 )[1];
	}

	/**
	 * The Windows installer carries the skill and the token hook inside it (DSP-57), byte for byte, as base64 in
	 * PowerShell strings, so it is one file that works offline.
	 */
	public function test_the_windows_installer_carries_the_skill_and_the_hook() {
		$ps   = $this->windows_ps();
		$want = array(
			'SKILL.md'            => "---\nname: dispatch\n",
			'dispatch-watch'      => '#!/usr/bin/env python3',
			'dispatch-tokens.py'  => 'def endpoint():',
		);
		// The hook's settings entry is written by the steps themselves now (DSP-91), the one install-settings.py writes.
		$this->assertStringNotContainsString( "'install-settings.py'", $ps );
		$this->assertStringContainsString( "matcher = 'mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit'", $ps );
		$this->assertStringContainsString( "matcher = 'mcp__(dsp|dispatch)__.*|Write|Edit'", $ps, 'Before Write and Edit too: a project\'s CLAUDE.md asks first (DSP-171).' );
		foreach ( $want as $name => $marker ) {
			$this->assertSame( 1, preg_match( "/^\\t'" . preg_quote( $name, '/' ) . "' += '([A-Za-z0-9+\\/=]+)'\\r\$/m", $ps, $m ), "The installer doesn't carry $name." );
			$bytes = base64_decode( $m[1], true );
			$this->assertSame( Installer::payload( $name ), $bytes, "$name changed on the way into the file." );
			$this->assertStringContainsString( $marker, $bytes, "$name is not the file it should be." );
		}
		// The skill is a short SKILL.md that points to reference files beside it (DSP-97): each one is carried too,
		// and installed and removed with the rest.
		preg_match_all( '/`([a-z-]+\.md)`/', Installer::payload( 'SKILL.md' ), $refs );
		$this->assertNotEmpty( $refs[1], 'The skill should point to its reference files.' );
		$this->assertSame( 1, preg_match( "/^\\\$SkillFiles = @\\(([^)]*)\\)\r\$/m", $ps, $list ), 'The steps should list the skill\'s files.' );
		foreach ( array_merge( array( 'SKILL.md' ), $refs[1] ) as $name ) {
			$this->assertSame( 1, preg_match( "/^\\t'" . preg_quote( $name, '/' ) . "' += '([A-Za-z0-9+\\/=]+)'\\r\$/m", $ps, $m ), "The installer doesn't carry $name." );
			$this->assertSame( Installer::payload( $name ), base64_decode( $m[1], true ), "$name changed on the way into the file." );
			$this->assertStringContainsString( "'$name'", $list[1], "The steps don't install $name." );
		}
		$this->assertStringContainsString( 'foreach ($name in ($SkillFiles + \'dispatch-watch\'))', $ps );
		// Each payload file is the repo's own (a link to skills/, hooks/ or bin/), sent as a file by bin/test and bin/deploy.
		foreach ( array_keys( $want ) as $name ) {
			$this->assertFileExists( \Dispatch\DIR . "/installers/.payload/$name" );
		}
		$this->assertStringContainsString( 'Require all denied', file_get_contents( \Dispatch\DIR . '/installers/.payload/.htaccess' ), 'The payload folder may be served.' );
	}

	/**
	 * Someone with only the Claude app's Code tab has no claude command (DSP-91): the steps go on, write the dispatch
	 * server into ~/.claude.json themselves (and take it out on remove), never with ConvertFrom-Json (Windows PowerShell
	 * 5.1 refuses a file with keys differing only in case, which Claude Code writes) or Python, and end by saying to
	 * restart the Claude app. How they edit the files is tested on Windows by tests/windows/settings-files.ps1.
	 */
	public function test_the_windows_steps_work_without_the_claude_command() {
		$ps = $this->windows_ps();
		$this->assertStringNotContainsString( "'noclaude'", $ps, 'The steps still stop without the claude command.' );
		$this->assertStringNotContainsString( 'irm https://claude.ai/install.ps1', $ps );
		// Step 4: the claude command when it's there, else the file itself.
		$step4 = substr( $ps, strpos( $ps, "Step 'Step 4 of 6" ), 3000 );
		$this->assertMatchesRegularExpression( "/\\t\\tif \\(\\\$claude\\) \\{\\r\\n\\t\\t\\tRun-Native \\\$claude\\.Path @\\('mcp', 'remove'.*?\\} else \\{\\r\\n[^\\r]*\\r\\n\\t\\t\\t\\\$done = Set-DispatchServer \\\$false\\r\\n/s", $step4 );
		// Remove: the same, and the token hook out without Python.
		$remove = substr( $ps, strpos( $ps, 'function Do-Remove' ), 1800 );
		$this->assertStringContainsString( "if ((Set-DispatchServer \$true) -eq 'removed')", $remove );
		$this->assertStringContainsString( "if ((Set-TokenHook '' \$true) -eq 'removed')", $remove );
		$this->assertStringNotContainsString( 'Find-Python', $remove );
		// Check mode reads the address without Python; the finish says to restart the app.
		$this->assertStringContainsString( "\t\t\$have = Read-McpUrl\r\n", $ps );
		$this->assertStringContainsString( '"Ready: restart the Claude app (quit it fully, not just its window, then open it again),`n"', $ps );
		$this->assertMatchesRegularExpression( "/if \\(-not \\\$claude\\) \\{\\r\\n\\t\\t\\\$ready = \"Ready: restart the Claude app/", $ps );
		// Claude Code's files are never parsed with ConvertFrom-Json, and never handed to Python to write.
		$this->assertSame( 2, preg_match_all( '/^[^#\r\n]*ConvertFrom-Json/m', $ps ), 'ConvertFrom-Json reads something besides the sandbox\'s variables and the state file.' );
		$this->assertStringContainsString( 'Get-Content -LiteralPath $SandboxEnv -Raw -Encoding UTF8 | ConvertFrom-Json', $ps );
		$this->assertStringContainsString( 'Get-Content -LiteralPath $StateFile -Raw -Encoding UTF8 | ConvertFrom-Json', $ps );
		$this->assertStringNotContainsString( 'json.load', $ps );
		// Written beside the file, then swapped in, after checking the new text is still JSON.
		$write = substr( $ps, strpos( $ps, 'function Write-SettingsFile' ), 1400 );
		$this->assertStringContainsString( 'if (-not (Read-Json $Text)) { throw', $write );
		$this->assertStringContainsString( '[IO.File]::Replace($tmp, $Path, [NullString]::Value)', $write );
		// The Windows tests find the functions between these two lines.
		$this->assertLessThan( strpos( $ps, '# Calls whoami with a key' ), strpos( $ps, "# Claude Code's two settings files" ) );
		$this->assertFileExists( __DIR__ . '/windows/settings-files.ps1' );
		// The installer asks about Python even when there's no claude command.
		$python = substr( $this->nsis(), strpos( $this->nsis(), 'Function PythonPage' ), 300 );
		$this->assertStringNotContainsString( '$Claude', $python );
	}

	/** Only a plain file name in the payload folder: a template can't reach anything else on the server. */
	public function test_the_payload_is_only_the_payload_folder() {
		foreach ( array( '../windows.cmd.php', '../../src/Installer.php', '/etc/passwd', '.htaccess', '', 'nope.md' ) as $name ) {
			$this->refused( 'database', fn() => Installer::payload( $name ) );
			$this->refused( 'database', fn() => Installer::fill( "A={{FILE:$name}}\n", 'linux', array() ) );
		}
		$this->assertSame( "A='" . base64_encode( Installer::payload( 'SKILL.md' ) ) . "'\n", Installer::fill( "A={{FILE:SKILL.md}}\n", 'linux', array() ) );
	}

	/** A value that looks like a placeholder stays as written: values are filled in one pass and never read again. */
	public function test_a_value_that_looks_like_a_placeholder_stays_as_written() {
		$value = '{{MCP_URL}} {{FILE:SKILL.md}} {{NOPE}}';
		$this->assertSame( "A='$value' B='u'\n", Installer::fill( "A={{SITE}} B={{MCP_URL}}\n", 'linux', array( 'SITE' => $value, 'MCP_URL' => 'u' ) ) );
	}

	/**
	 * The Windows installer asks for the key, checks it with whoami before saving it, lets the person try again, and
	 * never shows it (read from the script: it runs on Windows).
	 */
	public function test_the_windows_installer_asks_for_the_key_and_checks_it_before_saving() {
		$ps = $this->windows_ps();
		$this->assertStringContainsString( "\$DispatchKey = ''\r\n", $ps, 'The file starts with a key in it.' );
		// Asked for with the typing hidden, checked with Dispatch, asked again until Dispatch takes one.
		$ask = substr( $ps, strpos( $ps, 'function Ask-Key' ), 2000 );
		$this->assertStringContainsString( "Read-Host '  Your key' -AsSecureString", $ask );
		$this->assertStringContainsString( 'while ($true)', $ask, 'A wrong key is not asked for again.' );
		$this->assertStringContainsString( '$k = Test-PastedKey $typed', $ask );
		$this->assertStringContainsString( 'if ($k.Ok) { return @{ Key = $typed;', $ask, 'A key is taken without Dispatch accepting it.' );
		$this->assertStringContainsString( "Dispatch didn't accept that key.", $ps );
		$this->assertStringContainsString( "-Uri (\$RestRoot + 'wp-abilities/v1/abilities/dispatch/whoami/run') -Headers @{ Authorization = \"Basic \$Key\" }", $ps );
		$pasted = substr( $ps, strpos( $ps, 'function Test-PastedKey' ), 400 );
		$this->assertStringContainsString( 'return (Check-Key $Typed)', $pasted );
		// The pasted key is checked before it is saved: asked for in the window, or taken from the installer's page.
		$asked = strpos( $ps, '$got = Ask-Key' );
		$taken = strpos( $ps, '$k = Test-PastedKey $PastedKey' );
		$saved = strpos( $ps, "Set-UserVar 'DISPATCH_KEY' \$DispatchKey" );
		$this->assertNotFalse( $asked );
		$this->assertNotFalse( $taken );
		$this->assertSame( 1, substr_count( $ps, "Set-UserVar 'DISPATCH_KEY' \$DispatchKey" ), 'The key is saved in more than one place.' );
		$this->assertLessThan( $saved, $asked, 'The key is saved before it is asked for.' );
		$this->assertLessThan( $saved, $taken, "The installer's key is saved before it is checked." );
		$this->assertStringContainsString( 'if (-not $k.Ok) { Stop-Setup "Not ready yet. $($k.Text)" 1 \'badkey\' }', $ps );
		$this->assertStringContainsString( "if (-not \$got) { Stop-Setup \"No key, so nothing more was changed.", $ps );
		// The key is never written out: no line that prints something mentions a variable holding it.
		foreach ( preg_split( '/\r\n/', $ps ) as $line ) {
			$this->assertDoesNotMatchRegularExpression( '/\b(Write-Host|Write-Output|Say|Ok|Note|Warn|Would|Stop-Setup|Add-Result|Write-Result)\b[^;{}]*\$(DispatchKey|oldKey|typed|Typed|Key\b|got\.Key|secure|PastedKey|EnvKey|saved|k\b(?!\.))/', $line, "The key could be shown: $line" );
		}
		// The dispatch server, at user scope, with the key and the name read from the environment.
		$this->assertStringContainsString( "'mcp', 'add', '--transport', 'http', '--scope', 'user', 'dsp', \$DispatchMcpUrl,", $ps );
		$this->assertStringContainsString( "'--header', 'Authorization: Basic \${DISPATCH_KEY}', '--header', 'X-Dispatch-Agent: \${DISPATCH_AGENT:-}'", $ps );
		$this->assertStringContainsString( '[Net.SecurityProtocolType]::Tls12', $ps );
		$this->assertStringContainsString( '"Ready: open Claude Code (or the Claude app\'s Code tab) and say hello.`n"', $ps );
		// The command-prompt part hands the mode over, pauses only for a double-click, and never runs in the
		// installer's no-questions mode (a variable left in the environment can't make it skip a question).
		$cmd = explode( '##POWERSHELL##', Installer::download( 'windows-script' )['body'], 2 )[0];
		// Its words in any order: the mode, rest or no-rest (DSP-47), quiet (DSP-124).
		$this->assertStringContainsString( "if /i \"%~1\"==\"quiet\" (set \"DISPATCH_SETUP_QUIET=1\") else if /i \"%~1\"==\"rest\" (set \"DISPATCH_SETUP_REST=rest\") else if /i \"%~1\"==\"no-rest\" (set \"DISPATCH_SETUP_REST=no-rest\") else set \"DISPATCH_SETUP_MODE=%~1\"\r\nshift\r\ngoto words\r\n", $cmd );
		$this->assertStringContainsString( "if not defined DISPATCH_SETUP_MODE if not defined DISPATCH_SETUP_QUIET pause\r\n", $cmd );
		$this->assertStringContainsString( "for %%v in (GUI KEYFILE PYTHON RESULT LOG MODE REST QUIET) do set \"DISPATCH_SETUP_%%v=\"\r\n", $cmd );
	}

	public function test_the_platform_comes_from_the_browser() {
		$cases = array(
			'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36' => 'windows',
			'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15' => 'mac',
			'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0' => 'linux',
			'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148 Safari/604.1' => '',
			'Mozilla/5.0 (Linux; Android 14) Chrome/131.0 Mobile Safari/537.36' => '',
		);
		foreach ( $cases as $ua => $want ) {
			$this->assertSame( $want, Installer::platform_from_agent( $ua ), $ua );
		}
	}
}
