<?php
use Dispatch\AgentKeys;

/**
 * Agent keys: one per computer, like an API key, revocable. Each is a WordPress application password. Making them on
 * the Dispatch home, shown once, is in Test_Home.
 */
class Test_Agent_Keys extends Dispatch_TestCase {

	private int $omar;

	public function set_up() {
		parent::set_up();
		add_filter( 'wp_is_application_passwords_available', '__return_true' );
		add_filter( 'application_password_is_api_request', '__return_true' ); // keys are checked on API requests only
		$this->omar = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'user_login' => 'omar' ) );
		wp_set_current_user( $this->omar );
	}

	public function test_a_key_is_the_ready_to_send_login_for_its_user() {
		$made = AgentKeys::generate( $this->omar, ' example app agents ' );
		$this->assertSame( 'example app agents', $made['name'] );
		[ $login, $password ] = explode( ':', base64_decode( $made['key'], true ), 2 );
		$this->assertSame( 'omar', $login );
		$user = wp_authenticate_application_password( null, $login, $password );
		$this->assertInstanceOf( WP_User::class, $user, 'WordPress should accept the key as a login.' );
		$this->assertSame( $this->omar, $user->ID );
	}

	public function test_only_dispatch_keys_are_listed_without_the_key() {
		WP_Application_Passwords::create_new_application_password( $this->omar, array( 'name' => 'some other app' ) );
		AgentKeys::generate( $this->omar, 'first' );
		$second = AgentKeys::generate( $this->omar, 'second' );
		$list = AgentKeys::list( $this->omar );
		$this->assertEqualsCanonicalizing( array( 'first', 'second' ), array_column( $list, 'name' ) );
		$this->assertArrayNotHasKey( 'key', $list[0], 'A listed key never shows the key itself.' );
		$this->assertNull( $list[0]['last_used'] );
		$this->assertContains( $second['uuid'], array_column( $list, 'uuid' ) );
	}

	public function test_names_are_needed_and_used_once() {
		AgentKeys::generate( $this->omar, 'agents' );
		$this->assertStringContainsString( 'already have a key named', $this->refused( 'invalid', fn() => AgentKeys::generate( $this->omar, 'AGENTS' ) )->getMessage() );
		$this->refused( 'invalid', fn() => AgentKeys::generate( $this->omar, '   ' ) );
	}

	public function test_revoking_stops_the_key_and_only_your_own_can_be_revoked() {
		$made = AgentKeys::generate( $this->omar, 'agents' );
		$other = self::factory()->user->create( array( 'role' => 'dispatch_member' ) );
		$this->refused( 'not_found', fn() => AgentKeys::revoke( $other, $made['uuid'] ) );

		AgentKeys::revoke( $this->omar, $made['uuid'] );
		$this->assertSame( array(), AgentKeys::list( $this->omar ) );
		[ $login, $password ] = explode( ':', base64_decode( $made['key'] ), 2 );
		$this->assertWPError( wp_authenticate_application_password( null, $login, $password ), 'A revoked key still logs in.' );
	}

	public function test_renaming_needs_a_usable_name_and_your_own_key() {
		$desk   = AgentKeys::generate( $this->omar, 'Desk' );
		$laptop = AgentKeys::generate( $this->omar, 'Laptop' );
		$this->assertStringContainsString( 'Name the key', $this->refused( 'invalid', fn() => AgentKeys::rename( $this->omar, $desk['uuid'], '  ' ) )->getMessage() );
		$this->refused( 'invalid', fn() => AgentKeys::rename( $this->omar, $desk['uuid'], str_repeat( 'x', 101 ) ) );
		$this->assertStringContainsString( 'already have a key named', $this->refused( 'invalid', fn() => AgentKeys::rename( $this->omar, $desk['uuid'], 'laptop' ) )->getMessage() );
		$other = self::factory()->user->create( array( 'role' => \Dispatch\Roles::MEMBER ) );
		$this->refused( 'not_found', fn() => AgentKeys::rename( $other, $desk['uuid'], 'Mine now' ) );
		$this->assertEqualsCanonicalizing( array( 'Desk', 'Laptop' ), array_column( AgentKeys::list( $this->omar ), 'name' ), 'Nothing refused changed a name.' );

		$this->assertSame( 'DESK', AgentKeys::rename( $this->omar, $desk['uuid'], 'DESK' ), 'Its own name is no clash.' );
		AgentKeys::rename( $this->omar, $desk['uuid'], 'Back\\slash "desk"' );
		$this->assertEqualsCanonicalizing( array( 'Laptop', 'Back\\slash "desk"' ), array_column( AgentKeys::list( $this->omar ), 'name' ), 'Stored as written.' );
		[ $login, $password ] = explode( ':', base64_decode( $desk['key'] ), 2 );
		add_filter( 'application_password_is_api_request', '__return_true' );
		$this->assertInstanceOf( WP_User::class, wp_authenticate_application_password( null, $login, $password ), 'The renamed key still logs in.' );
		$GLOBALS['wp_rest_application_password_uuid'] = null;
	}
}
