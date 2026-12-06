<?php
use Dispatch\Admin\Home;
use Dispatch\Client;
use Dispatch\Installer;
use Dispatch\Roles;

/**
 * The skill and the hook keep themselves up to date (DSP-122): the site lists and serves the client files to a
 * logged-in key, keeps each key's client report, and the home says when a computer is behind and can't catch up.
 */
class Test_Client extends WP_UnitTestCase {

	private int $user;

	public function set_up() {
		parent::set_up();
		$this->user = self::factory()->user->create( array( 'role' => Roles::MEMBER, 'display_name' => 'Sam' ) );
		do_action( 'rest_api_init' );
	}

	public function tear_down() {
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		parent::tear_down();
	}

	private function get( string $route, array $headers = array() ): WP_REST_Response {
		$r = new WP_REST_Request( 'GET', $route );
		foreach ( $headers as $k => $v ) {
			$r->set_header( $k, $v );
		}
		return rest_do_request( $r );
	}

	/** A key for this user, named after its computer, as the one the request came in on. */
	private function key( string $name ): string {
		[ , $item ] = WP_Application_Passwords::create_new_application_password( $this->user, array( 'name' => $name ) );
		return $item['uuid'];
	}

	private function on_key( string $uuid ): void {
		wp_set_current_user( $this->user );
		$GLOBALS['wp_rest_application_password_uuid'] = $uuid;
	}

	public function test_the_file_list_and_the_files_are_served_only_to_a_logged_in_key() {
		$this->assertSame( 401, $this->get( '/dispatch/v1/client' )->get_status() );
		$this->assertSame( 401, $this->get( '/dispatch/v1/client/SKILL.md' )->get_status() );
		wp_set_current_user( $this->user );
		$list = $this->get( '/dispatch/v1/client' )->get_data();
		$this->assertSame( array_keys( Client::FILES ), array_keys( $list['files'] ) );
		$skill = Installer::payload( 'SKILL.md' );
		$this->assertSame( array( 'sha256' => hash( 'sha256', $skill ), 'bytes' => strlen( $skill ), 'where' => 'skill' ), $list['files']['SKILL.md'] );
		$this->assertSame( 'hook', $list['files']['dispatch-tokens.py']['where'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $list['version'] );

		$file = $this->get( '/dispatch/v1/client/SKILL.md' );
		$this->assertSame( $skill, $file->get_data() );
		$this->assertSame( hash( 'sha256', $skill ), $file->get_headers()['X-Dispatch-Sha256'] );
		$this->assertSame( 404, $this->get( '/dispatch/v1/client/wp-config.php' )->get_status(), 'Only the client files.' );
		$this->assertSame( 404, $this->get( '/dispatch/v1/client/..%2F..%2Fwp-config.php' )->get_status() );
	}

	/** DSP-124: the setup scripts for a terminal, to a logged-in key only, as their bytes. */
	public function test_the_setup_scripts_are_served_only_to_a_logged_in_key() {
		$this->assertSame( 401, $this->get( '/dispatch/v1/setup/sh' )->get_status() );
		$this->assertSame( 401, $this->get( '/dispatch/v1/setup/cmd' )->get_status() );
		wp_set_current_user( $this->user );
		$this->assertSame( Installer::download( 'linux' )['body'], $this->get( '/dispatch/v1/setup/sh' )->get_data() );
		$this->assertSame( Installer::download( 'windows-script' )['body'], $this->get( '/dispatch/v1/setup/cmd' )->get_data() );
		$this->assertSame( 404, $this->get( '/dispatch/v1/setup/exe' )->get_status() );
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $this->get( '/dispatch/v1/setup/sh' ), new WP_REST_Request( 'GET', '/dispatch/v1/setup/sh' ), rest_get_server() );
		$this->assertTrue( $served );
		$this->assertSame( Installer::download( 'linux' )['body'], ob_get_clean(), 'Not JSON.' );
	}

	public function test_the_file_is_sent_as_its_bytes() {
		wp_set_current_user( $this->user );
		$server = rest_get_server();
		$file   = $this->get( '/dispatch/v1/client/tools.md' );
		ob_start();
		$served = apply_filters( 'rest_pre_serve_request', false, $file, new WP_REST_Request( 'GET', '/dispatch/v1/client/tools.md' ), $server );
		$this->assertTrue( $served );
		$this->assertSame( Installer::payload( 'tools.md' ), ob_get_clean(), 'Not JSON.' );
		ob_start();
		$this->assertFalse( apply_filters( 'rest_pre_serve_request', false, $this->get( '/dispatch/v1/client' ), new WP_REST_Request( 'GET', '/dispatch/v1/client' ), $server ) );
		ob_end_clean();
	}

	public function test_the_client_files_are_the_ones_the_installers_carry() {
		$carried = array_values( array_diff( scandir( \Dispatch\DIR . '/installers/.payload' ), array( '.', '..', '.htaccess' ) ) );
		sort( $carried );
		$listed = array_keys( Client::FILES );
		sort( $listed );
		$this->assertSame( $carried, $listed );
	}

	public function test_the_version_changes_with_any_file() {
		$files = Client::manifest()['files'];
		$v     = Client::version( $files );
		$this->assertSame( $v, Client::version( array_reverse( $files, true ) ), 'Whatever the order.' );
		$files['tools.md']['sha256'] = str_repeat( '0', 64 );
		$this->assertNotSame( $v, Client::version( $files ) );
	}

	public function test_the_home_says_which_computer_is_behind_and_can_t_update_itself() {
		$mac = $this->key( "Sam's Mac" );
		$pc  = $this->key( "Sam's PC" );
		$this->on_key( $mac );
		$this->get( '/wp-abilities/v1/abilities/dispatch/whoami/run' ); // an agent's own call says nothing
		wp_set_current_user( $this->user );
		$this->assertSame( array(), Client::behind( $this->user ) );
		$this->assertStringNotContainsString( 'A new version is ready', $this->home() );

		$this->on_key( $mac );
		$this->get( '/wp-abilities/v1/abilities/dispatch/session-briefing/run' ); // an old hook: no header
		$this->on_key( $pc );
		$this->get( '/wp-abilities/v1/abilities/dispatch/session-briefing/run', array( Client::HEADER => Client::manifest()['version'] ) );
		$this->assertSame( array( "Sam's Mac" ), Client::behind( $this->user ) );
		$page = $this->home();
		$this->assertStringContainsString( 'A new version is ready.', $page );
		$this->assertStringContainsString( 'Sam&#039;s Mac', $page );
		$this->assertStringNotContainsString( 'Sam&#039;s PC', substr( $page, 0, strpos( $page, '</div>', strpos( $page, 'dispatch-behind' ) ) ) );

		$this->on_key( $pc );
		$this->get( '/wp-abilities/v1/abilities/dispatch/whoami/run', array( Client::HEADER => 'behind' ) );
		$this->assertSame( array( "Sam's Mac" ), Client::behind( $this->user ), 'Behind but able to catch up: no banner for it.' );
		$this->get( '/wp-abilities/v1/abilities/dispatch/whoami/run', array( Client::HEADER => 'behind; failed' ) );
		$this->assertSame( array( "Sam's Mac", "Sam's PC" ), Client::behind( $this->user ) );

		$this->on_key( $mac );
		$this->get( '/wp-abilities/v1/abilities/dispatch/whoami/run', array( Client::HEADER => Client::manifest()['version'] ) );
		WP_Application_Passwords::delete_application_password( $this->user, $pc );
		$this->assertSame( array(), Client::behind( $this->user ), 'Updated, or its key revoked.' );
	}

	public function test_a_report_from_long_ago_is_left_out() {
		$mac = $this->key( "Sam's Mac" );
		update_user_meta( $this->user, Client::META, array( $mac => array( 'client' => 'old', 'failed' => false, 'at' => time() - 31 * DAY_IN_SECONDS ) ) );
		$this->assertSame( array(), Client::behind( $this->user ) );
	}

	private function home(): string {
		wp_set_current_user( $this->user );
		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		ob_start();
		Home::render();
		return ob_get_clean();
	}
}
