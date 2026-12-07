<?php
use Dispatch\Admin\Home;
use Dispatch\AgentKeys;
use Dispatch\Installer;
use Dispatch\Roles;
use Dispatch\Schema;

/**
 * Your Dispatch home (DSP-78): download the installer, make a key for each computer (shown once, with Copy), the
 * keys with when each was last used and Revoke, links to the board and the guide; the old setup and Agent keys
 * addresses lead here; new people are Dispatch users.
 */
class Test_Home extends Dispatch_TestCase {

	private int $omar;
	private array $dirs = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		$this->set_permalink_structure( '/%postname%/' );
		$this->omar = self::factory()->user->create( array( 'role' => Roles::OWNER, 'user_login' => 'omar', 'display_name' => 'Omar' ) );
		wp_set_current_user( $this->omar );
	}

	public function tear_down() {
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'], $_SERVER['HTTP_USER_AGENT'] );
		foreach ( $this->dirs as $dir ) {
			exec( 'rm -rf ' . escapeshellarg( $dir ) );
		}
		remove_all_filters( 'dispatch_installer_build_dir' );
		parent::tear_down();
	}

	/** The home page as the current user sees it, answering a POST of $post when given one. */
	private function page( ?array $post = null ): string {
		$_SERVER['REQUEST_METHOD'] = null === $post ? 'GET' : 'POST';
		$_POST                     = $post ?? array();
		ob_start();
		Home::render();
		return ob_get_clean();
	}

	/**
	 * A stand-in for what bin/build-installer leaves, built for this site, in a folder of its own; or, with no
	 * platforms, an empty folder, as on a site installed from the release zip (DSP-214).
	 */
	private function builds( string ...$platforms ): void {
		$dir = get_temp_dir() . 'dispatch-home-build-' . wp_generate_password( 8, false );
		mkdir( $dir, 0700 );
		add_filter( 'dispatch_installer_build_dir', fn() => $dir );
		$values = Installer::values();
		foreach ( $platforms as $platform ) {
			$file  = $dir . '/' . Installer::PLATFORMS[ $platform ]['built'];
			$bytes = "a stand-in $platform installer";
			file_put_contents( $file, $bytes );
			file_put_contents( "$file.manifest", wp_json_encode( array(
				'sha256'       => hash( 'sha256', $bytes ),
				'site'         => $values['SITE'],
				'mcp_url'      => $values['MCP_URL'],
				'steps_sha256' => hash( 'sha256', Installer::steps( $values, $platform ) ),
				'notarized'    => true,
			) ) );
		}
		$this->dirs[] = $dir;
	}

	private function create( string $name, ?string $nonce = null ): string {
		return $this->page( array( 'dispatch_action' => 'generate', 'name' => $name, '_wpnonce' => $nonce ?? wp_create_nonce( 'dispatch_keys' ) ) );
	}

	/** The key shown on a page, or null. */
	private function shown_key( string $html ): ?string {
		return preg_match( '/id="dispatch-new-key" value="([^"]+)"/', $html, $m ) ? $m[1] : null;
	}

	public function test_a_key_is_shown_only_on_the_response_that_made_it() {
		$html = $this->create( "Sarah's laptop" );
		$key  = $this->shown_key( $html );
		$this->assertNotNull( $key, 'The new key is not on the page that made it.' );
		$this->assertSame( 1, substr_count( $html, $key ), 'The key is on the page more than once.' );
		$this->assertStringContainsString( 'Paste this into the installer when it asks.', $html );
		$this->assertStringContainsString( 'id="dispatch-copy"', $html, 'No Copy button.' );
		$this->assertStringContainsString( 'navigator.clipboard.writeText(field.value)', $html );
		$this->assertStringContainsString( "document.execCommand('copy')", $html, 'No fallback when the clipboard is out of reach.' );
		[ $login, $password ] = explode( ':', base64_decode( $key, true ), 2 );
		$this->assertSame( 'omar', $login );
		add_filter( 'application_password_is_api_request', '__return_true' ); // keys are checked on API requests only
		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, $login, $password ), 'The key shown does not log in.' );
		$GLOBALS['wp_rest_application_password_uuid'] = null;

		// Never again: not on the next visit, not after another key is made, nowhere in the database readable.
		$again = $this->page();
		$this->assertNull( $this->shown_key( $again ) );
		$this->assertStringNotContainsString( $key, $again, 'The key was shown a second time.' );
		$this->assertStringContainsString( 'Sarah&#039;s laptop', $again, 'The computer is not listed.' );
		$other = $this->create( 'Office PC' );
		$this->assertStringNotContainsString( $key, $other );
		$this->assertNotSame( $key, $this->shown_key( $other ) );
		global $wpdb;
		$this->assertStringNotContainsString( $password, wp_json_encode( $wpdb->get_results( "SELECT * FROM $wpdb->usermeta", ARRAY_A ) ) );
	}

	public function test_the_new_key_shows_right_under_the_form_that_made_it_with_copy_focused() {
		$html = $this->create( 'Office PC' );
		$form = strpos( $html, 'name="dispatch_action" value="generate"' );
		$box  = strpos( $html, 'id="new-key"' );
		$this->assertNotFalse( $box );
		$this->assertGreaterThan( $form, $box, 'Under the form, not at the top of the page.' );
		$this->assertLessThan( strpos( $html, '<h2>Your computers</h2>' ), $box, 'Before the list of computers.' );
		$this->assertStringContainsString( "document.getElementById('new-key').scrollIntoView({ block: 'center' });", $html );
		$this->assertStringContainsString( 'copy.focus({ preventScroll: true });', $html, 'Copy has the focus.' );
	}

	public function test_a_key_needs_the_nonce_a_name_and_a_dispatch_role() {
		foreach ( array( 'forged', '' ) as $nonce ) {
			$html = $this->create( 'Forged', $nonce );
			$this->assertNull( $this->shown_key( $html ) );
			$this->assertStringContainsString( 'This page was open too long', $html );
		}
		$this->assertNull( $this->shown_key( $this->create( '   ' ) ) );
		$this->assertNull( $this->shown_key( $this->page( array( 'name' => 'no action' ) ) ) );
		$this->assertSame( array(), AgentKeys::list( $this->omar ), 'A refused request made a key.' );

		// Someone without a Dispatch role sees no form, and a post makes nothing.
		$nobody = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $nobody );
		$html = $this->create( 'Sneaky' );
		$this->assertStringContainsString( esc_html( "doesn't have a Dispatch role yet" ), $html );
		$this->assertStringNotContainsString( 'dispatch_action', $html );
		[ $notice ] = Home::handle( array( 'dispatch_action' => 'generate', 'name' => 'Sneaky', '_wpnonce' => wp_create_nonce( 'dispatch_keys' ) ) );
		$this->assertSame( 'error', $notice[0] );
		$this->assertSame( array(), AgentKeys::list( $nobody ) );
	}

	public function test_the_list_shows_each_computer_and_when_it_was_last_used_with_revoke() {
		$desk   = AgentKeys::generate( $this->omar, 'Desk' );
		$laptop = AgentKeys::generate( $this->omar, 'Laptop' );
		WP_Application_Passwords::record_application_password_usage( $this->omar, $desk['uuid'] );
		$used = AgentKeys::list( $this->omar );
		$when = array_column( $used, 'last_used', 'name' )['Desk'];
		$html = $this->page();
		$this->assertStringContainsString( 'Last used ' . esc_html( \Dispatch\Time::short( gmdate( 'Y-m-d H:i:s', $when ) ) ), $html );
		$this->assertStringContainsString( 'Never used', $html );
		$this->assertSame( 2, substr_count( $html, 'name="dispatch_action" value="revoke"' ) );

		$html = $this->page( array( 'dispatch_action' => 'revoke', 'uuid' => $laptop['uuid'], '_wpnonce' => wp_create_nonce( 'dispatch_keys' ) ) );
		$this->assertStringContainsString( 'Revoked.', $html );
		$this->assertSame( array( 'Desk' ), array_column( AgentKeys::list( $this->omar ), 'name' ) );
		[ $login, $password ] = explode( ':', base64_decode( $laptop['key'] ), 2 );
		add_filter( 'application_password_is_api_request', '__return_true' );
		$this->assertWPError( wp_authenticate_application_password( null, $login, $password ), 'A revoked key still logs in.' );
		$GLOBALS['wp_rest_application_password_uuid'] = null;
	}

	public function test_the_download_for_this_computer_comes_first_with_the_others_beside_it() {
		$this->builds( 'windows', 'mac' );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15';
		$html = $this->page();
		$this->assertMatchesRegularExpression( '#class="button button-primary button-hero" href="' . preg_quote( esc_url( Home::download_url( 'mac' ) ), '#' ) . '">Download for Mac</a>#', $html );
		$this->assertStringContainsString( 'href="' . esc_url( Home::download_url( 'windows' ) ) . '">Windows</a>', $html );
		$this->assertStringContainsString( 'href="' . esc_url( Home::download_url( 'linux' ) ) . '">Linux</a>', $html );
		$this->assertStringContainsString( '<details open>', $html );
		// The help for each system, moved here from the old setup page.
		$plain = preg_replace( '/\s+/', ' ', str_replace( array( '<b>', '</b>' ), '"', $html ) );
		$this->assertStringContainsString( '"More info", then "Run anyway"', $plain );
		// The Mac gets the signed app (DSP-58): no Terminal, no "can't be opened" workaround.
		$this->assertStringContainsString( 'double-click "Dispatch Setup"', $plain );
		$this->assertStringContainsString( 'open "Dispatch Setup" again', $plain );
		$this->assertStringNotContainsString( 'dispatch-setup.command', $plain );
		// Windows gets the setup wizard (DSP-80); the plain script is offered once, under "by hand", not as a system.
		$this->assertStringContainsString( 'double-click "dispatch-setup.exe"', $plain );
		$this->assertSame( 1, substr_count( $html, esc_url( Home::download_url( 'windows-script' ) ) ), 'The plain script is not offered just once.' );
		$this->assertMatchesRegularExpression( '#<details class="dispatch-byhand">.*' . preg_quote( esc_url( Home::download_url( 'windows-script' ) ), '#' ) . '">dispatch-setup\.cmd</a>#s', $html );
		$this->assertStringNotContainsString( 'the plain script)</a>', $html, 'The plain script is offered as a system.' );

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) Mobile/15E148 Safari/604.1';
		$html = $this->page();
		$this->assertStringContainsString( 'You seem to be on a phone or tablet.', $html );
		$this->assertStringNotContainsString( 'button-hero', $html );
		foreach ( array( 'windows', 'mac', 'linux' ) as $p ) {
			$this->assertStringContainsString( esc_url( Home::download_url( $p ) ), $html );
		}
	}

	/** DSP-214: a site with no built installers offers what works instead of a download that errors. */
	public function test_with_no_build_windows_gets_the_plain_script_and_a_mac_the_shell_script() {
		$this->builds(); // an empty folder, as from the release zip
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';
		$html  = $this->page();
		$plain = preg_replace( '/\s+/', ' ', str_replace( array( '<b>', '</b>' ), '"', $html ) );
		$this->assertMatchesRegularExpression( '#class="button button-primary button-hero" href="' . preg_quote( esc_url( Home::download_url( 'windows-script' ) ), '#' ) . '">Download for Windows</a>#', $html );
		$this->assertStringContainsString( 'href="' . esc_url( Home::download_url( 'linux' ) ) . '">Mac</a>', $html, 'The Mac link is the shell script.' );
		foreach ( array( 'windows', 'mac' ) as $built ) {
			$this->assertStringNotContainsString( esc_url( Home::download_url( $built ) ) . '"', $html, "A $built download that would error." );
		}
		$this->assertStringContainsString( 'double-click "dispatch-setup.cmd"', $plain );
		$this->assertStringNotContainsString( 'dispatch-setup.exe', $plain );
		$this->assertStringNotContainsString( 'Repair Dispatch setup', $plain, 'No Start menu entry without the wizard.' );
		$this->assertStringContainsString( '<code>dispatch-setup.cmd remove</code>', $html );
		$this->assertStringContainsString( 'Open "Terminal"', $plain );
		$this->assertStringContainsString( 'Type <code>sh ~/Downloads/dispatch-setup.sh</code> and press Return.', $html );
		$this->assertStringNotContainsString( 'Dispatch Setup', $plain, 'No app to open.' );
		$this->assertStringNotContainsString( 'dispatch-setup.exe /S', $html, 'No silent install of an installer the site can\'t send.' );
		foreach ( \Dispatch\Client::setup_lines() as $line ) {
			$this->assertStringContainsString( esc_html( $line ), $html, 'The agent lines need no build.' );
		}

		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/17.0 Safari/605.1.15';
		$this->assertMatchesRegularExpression( '#class="button button-primary button-hero" href="' . preg_quote( esc_url( Home::download_url( 'linux' ) ), '#' ) . '">Download for Mac</a>#', $this->page() );
	}

	/** DSP-214: a build the server would refuse (out of date, or a Mac app not notarized) is not offered either. */
	public function test_a_build_the_server_would_refuse_is_not_offered() {
		$this->builds( 'windows', 'mac' );
		$dir = end( $this->dirs );
		file_put_contents( "$dir/windows-installer", 'changed since it was built' ); // its manifest's sha256 no longer matches
		$manifest = json_decode( file_get_contents( "$dir/mac-installer.manifest" ), true );
		file_put_contents( "$dir/mac-installer.manifest", wp_json_encode( array( 'notarized' => false ) + $manifest ) );
		$this->assertSame( 'windows-script', Installer::offered( 'windows' ) );
		$this->assertSame( 'linux', Installer::offered( 'mac' ) );
		$this->assertSame( 'linux', Installer::offered( 'linux' ) );
		$html = $this->page();
		$this->assertStringNotContainsString( esc_url( Home::download_url( 'windows' ) ) . '"', $html );
		$this->assertStringNotContainsString( esc_url( Home::download_url( 'mac' ) ) . '"', $html );
	}

	/** DSP-124: the lines an agent runs to install or repair from a terminal, asking nothing, holding no key. */
	public function test_the_home_gives_the_terminal_lines_for_an_agent() {
		$this->builds( 'windows', 'mac' );
		$page = $this->page();
		$this->assertStringContainsString( 'From a terminal, asking nothing (for an agent)', $page );
		foreach ( \Dispatch\Client::setup_lines() as $line ) {
			$this->assertStringContainsString( esc_html( $line ), $page );
		}
		$this->assertStringContainsString( 'dispatch-setup.exe /S', $page );
		$lines = \Dispatch\Client::setup_lines();
		$this->assertStringContainsString( "-OutFile \$f '" . rest_url( 'dispatch/v1/setup/cmd' ) . "'; & \$f repair quiet", $lines['powershell'] );
		$this->assertStringEndsWith( "'" . rest_url( 'dispatch/v1/setup/sh' ) . "' && sh ~/.config/dispatch/setup.sh --quiet", $lines['sh'] );
		$this->assertStringStartsWith( "printf 'Authorization: Basic %s\\n' \"\${DISPATCH_KEY:-\$(cat ~/.config/dispatch/key)}\" | curl -fsS -H @- ", $lines['sh'], 'The key goes to curl on its standard input.' );
	}

	public function test_the_home_leads_to_the_board_and_the_guide() {
		$html = $this->page();
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/' ) ) . '">Your projects</a>', $html );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/guide/' ) ) . '">The guide</a>', $html );
		$this->assertStringContainsString( 'Basic ${DISPATCH_KEY}', $html, 'Setting up by hand lost the server settings.' );
	}

	/** The board's side of the site leads back home: the bar, and the projects page for someone with no computer yet. */
	public function test_the_board_leads_home() {
		$front = function () {
			$this->go_to( home_url( '/' ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$home = 'href="' . esc_url( Home::url() ) . '"';
		$html = $front();
		$this->assertStringContainsString( '<a class="setuplink" ' . $home . '>Your home</a>', $html, 'The bar has no way home.' );
		$this->assertStringContainsString( 'Set up this computer first', $html );
		$this->assertStringContainsString( '<a class="button big" ' . $home . '>Set up this computer</a>', $html );
		$this->assertStringNotContainsString( 'dispatch-keys', $html, 'The bar still links to the old Agent keys page.' );
		AgentKeys::generate( $this->omar, 'Desk' );
		$this->assertStringNotContainsString( 'Set up this computer first', $front() );
	}

	/** Thrown in place of a redirect. */
	public function catch_redirect( $to ) {
		throw new Dispatch_Test_Redirected( $to );
	}

	public function test_the_old_setup_page_leads_home_and_makes_nothing() {
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		foreach ( array( 'GET', 'POST' ) as $method ) {
			$_SERVER['REQUEST_METHOD'] = $method;
			$_POST                     = array( 'platform' => 'windows', 'computer' => 'Old habit', '_wpnonce' => wp_create_nonce( 'dispatch_setup' ) );
			$this->go_to( home_url( '/setup/' ) );
			try {
				DispatchTheme\handle_post();
				$this->fail( "/setup/ ($method) stayed put." );
			} catch ( Dispatch_Test_Redirected $r ) {
				$this->assertSame( Home::url(), $r->to );
			}
		}
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$this->assertSame( array(), AgentKeys::list( $this->omar ), 'The old setup page made a key.' );
		$this->assertSame( Home::url(), DispatchTheme\url( 'setup' ) );
	}

	public function test_the_old_agent_keys_address_leads_home() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		foreach ( array( 'menu', 'submenu', '_wp_menu_nopriv', '_wp_submenu_nopriv' ) as $g ) {
			$GLOBALS[ $g ] = array();
		}
		Home::menu();
		$this->assertNotContains( 'dispatch-keys', array_column( $GLOBALS['submenu']['dispatch'], 2 ), 'Agent keys is still a menu item.' );
		// WordPress opens the address (a member gets past its own check), and loading it leads home.
		global $plugin_page, $pagenow;
		[ $plugin_page, $pagenow ] = array( 'dispatch-keys', 'admin.php' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
		$this->assertTrue( user_can_access_admin_page(), 'WordPress refuses the old Agent keys address.' );
		$hook = get_plugin_page_hookname( $plugin_page, get_admin_page_parent() );
		[ $plugin_page, $pagenow ] = array( null, '' );
		$this->assertSame( 10, has_action( "load-$hook", array( Home::class, 'to_home' ) ) );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		try {
			Home::to_home();
			$this->fail( 'The old Agent keys page stayed put.' );
		} catch ( Dispatch_Test_Redirected $r ) {
			$this->assertSame( Home::url() . '#computers', $r->to );
		}
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		unset( $GLOBALS['menu'], $GLOBALS['submenu'], $GLOBALS['_registered_pages'], $GLOBALS['_wp_submenu_nopriv'], $GLOBALS['_wp_menu_nopriv'] );
	}

	public function test_each_computer_can_be_renamed_from_the_page() {
		$desk = AgentKeys::generate( $this->omar, 'Desk' );
		$html = $this->page();
		$this->assertSame( 1, substr_count( $html, 'name="dispatch_action" value="rename"' ) );
		$this->assertStringContainsString( 'changes the name its agents go by from then on', $html );

		$html = $this->page( array( 'dispatch_action' => 'rename', 'uuid' => $desk['uuid'], 'name' => wp_slash( "Omar's desk" ), '_wpnonce' => wp_create_nonce( 'dispatch_keys' ) ) );
		$this->assertStringContainsString( 'Renamed the key to', $html );
		$this->assertSame( array( "Omar's desk" ), array_column( AgentKeys::list( $this->omar ), 'name' ) );

		$html = $this->page( array( 'dispatch_action' => 'rename', 'uuid' => $desk['uuid'], 'name' => '', '_wpnonce' => wp_create_nonce( 'dispatch_keys' ) ) );
		$this->assertStringContainsString( 'Name the key after the computer', $html );
		[ $notice ] = Home::handle( array( 'dispatch_action' => 'rename', 'uuid' => $desk['uuid'], 'name' => 'Sneaky', '_wpnonce' => 'stale' ) );
		$this->assertSame( 'error', $notice[0] );
		$this->assertSame( array( "Omar's desk" ), array_column( AgentKeys::list( $this->omar ), 'name' ) );
	}

	public function test_new_people_are_dispatch_users() {
		$this->assertSame( Roles::MEMBER, get_option( 'default_role' ) );
		$this->assertSame( 'Dispatch user', wp_roles()->roles[ Roles::MEMBER ]['name'] );
		$id = wp_insert_user( array( 'user_login' => 'newperson', 'user_pass' => wp_generate_password(), 'user_email' => 'new@example.org' ) );
		$this->assertSame( array( Roles::MEMBER ), get_userdata( $id )->roles, 'A person added with no role picked is not a Dispatch user.' );

		// The upgrade relabels the role on a site made before, and leaves a default the owner chose alone.
		remove_role( Roles::MEMBER );
		add_role( Roles::MEMBER, 'Dispatch member', array( 'read' => true ) );
		update_option( 'default_role', 'subscriber' );
		update_option( Schema::OPTION, 9 );
		Schema::maybe_upgrade();
		$this->assertSame( 'Dispatch user', get_role( Roles::MEMBER ) ? wp_roles()->role_names[ Roles::MEMBER ] : '' );
		$this->assertSame( Roles::MEMBER, get_option( 'default_role' ) );
		// The upgrade changes tables, which commits MariaDB's open transaction: commit the current state too, so the
		// next test starts from a current database (as Test_Schema does).
		$GLOBALS['wpdb']->query( 'COMMIT' );
		update_option( 'default_role', 'editor' );
		Roles::install();
		$this->assertSame( 'editor', get_option( 'default_role' ), "The owner's choice of default role was replaced." );
	}
}
