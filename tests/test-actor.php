<?php
use Dispatch\Actor;
use Dispatch\Error;
use Dispatch\Roles;

/**
 * Roles and capabilities, and who an actor is: the user plus the agent name.
 */
class Test_Actor extends WP_UnitTestCase {

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		parent::tear_down();
	}

	private function refusal( callable $fn ): Error {
		try {
			$fn();
		} catch ( Error $e ) {
			return $e;
		}
		$this->fail( 'Expected a Dispatch\Error, got none.' );
	}

	public function test_the_roles_have_their_capabilities() {
		$owner  = get_role( Roles::OWNER );
		$member = get_role( Roles::MEMBER );
		$this->assertNotNull( $owner );
		$this->assertNotNull( $member );
		foreach ( array( Roles::READ, Roles::WRITE, Roles::MANAGE ) as $cap ) {
			$this->assertTrue( $owner->has_cap( $cap ), "The owner role lacks $cap." );
			$this->assertTrue( get_role( 'administrator' )->has_cap( $cap ), "Administrators lack $cap." );
		}
		$this->assertTrue( $member->has_cap( Roles::WRITE ) );
		$this->assertFalse( $member->has_cap( Roles::MANAGE ), 'A member must not be able to override the rules.' );
	}

	public function test_an_install_takes_away_a_capability_the_role_should_not_have() {
		get_role( Roles::MEMBER )->add_cap( Roles::MANAGE );
		get_role( Roles::MEMBER )->add_cap( 'some_old_capability' );
		Roles::install();
		$this->assertFalse( get_role( Roles::MEMBER )->has_cap( Roles::MANAGE ) );
		$this->assertFalse( get_role( Roles::MEMBER )->has_cap( 'some_old_capability' ) );
		$this->assertTrue( get_role( Roles::MEMBER )->has_cap( Roles::WRITE ) );
	}

	public function test_nobody_logged_in_is_refused() {
		wp_set_current_user( 0 );
		$e = $this->refusal( fn() => Actor::current() );
		$this->assertSame( 'login_required', $e->slug );
		$this->assertSame( 401, $e->status );
	}

	public function test_a_browser_is_the_agent_web() {
		$id = self::factory()->user->create( array( 'role' => Roles::MEMBER ) );
		wp_set_current_user( $id );
		$a = Actor::current();
		$this->assertSame( $id, $a->user_id );
		$this->assertSame( 'web', $a->agent );
	}

	public function test_an_agent_names_itself_in_the_header() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
		$GLOBALS['wp_rest_application_password_uuid'] = 'test-uuid';
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = "  app   dev 1 \t";
		$this->assertSame( 'app dev 1', Actor::current()->agent );
	}

	public function test_an_application_password_without_a_name_is_refused_with_how_to_fix_it() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
		$GLOBALS['wp_rest_application_password_uuid'] = 'test-uuid';
		$e = $this->refusal( fn() => Actor::current() );
		$this->assertSame( 'agent_name_required', $e->slug );
		$this->assertStringContainsString( 'X-Dispatch-Agent', $e->getMessage() );
	}

	public function test_bad_agent_names_are_refused() {
		$this->assertSame( 'agent_name_required', $this->refusal( fn() => Actor::clean_name( "   " ) )->slug );
		$this->assertSame( 'agent_name_invalid', $this->refusal( fn() => Actor::clean_name( str_repeat( 'x', 101 ) ) )->slug );
		$this->assertSame( 'agent_name_invalid', $this->refusal( fn() => Actor::clean_name( "app\u{200B}dev" ) )->slug );
		$this->assertSame( str_repeat( 'x', 100 ), Actor::clean_name( str_repeat( 'x', 100 ) ) );
	}

	public function test_must_refuses_in_plain_words_without_the_capability() {
		$sub = new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'app dev 1' );
		$e   = $this->refusal( fn() => $sub->must( Roles::WRITE, 'add stories' ) );
		$this->assertSame( 403, $e->status );
		$this->assertStringContainsString( "can't add stories", $e->getMessage() );

		$owner = new Actor( self::factory()->user->create( array( 'role' => Roles::OWNER ) ), 'web' );
		$owner->must( Roles::MANAGE, 'override the rules' );
		$this->assertTrue( $owner->is_owner() );
		$this->assertFalse( ( new Actor( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ), 'x' ) )->is_owner() );
	}

	public function test_an_error_becomes_a_wp_error_with_its_status() {
		$w = ( new Error( 'forbidden', 'No.', 403 ) )->to_wp_error();
		$this->assertSame( 'dispatch_forbidden', $w->get_error_code() );
		$this->assertSame( 'No.', $w->get_error_message() );
		$this->assertSame( 403, $w->get_error_data()['status'] );
	}

	public function test_an_unexpanded_agent_name_may_read_but_never_write() {
		$owner = new Actor( self::factory()->user->create( array( 'role' => Roles::OWNER ) ), 'web' );
		\Dispatch\Service\Projects::create( $owner, 'SHOP', 'Web Shop' );
		\Dispatch\Service\Stories::add( $owner, 'SHOP', 'Save games' );
		\Dispatch\Service\Estimates::triage( $owner, 'SHOP-1', 'task', 'Done when it loads.', '3', 'high', 'Small.', 'SHOP-0' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ) );
		$GLOBALS['wp_rest_application_password_uuid'] = 'test-uuid';
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = '${DISPATCH_AGENT}';
		$run = fn( string $tool, array $in ) => wp_get_ability( \Dispatch\Abilities::ability_name( $tool ) )->execute( $in );

		$this->assertIsArray( $run( 'get_briefing', array( 'project' => 'SHOP' ) ), 'Reading is allowed.' );
		foreach ( array( array( 'check_out', array( 'key' => 'SHOP-1' ) ), array( 'add_story', array( 'project' => 'SHOP', 'title' => 'x' ) ), array( 'comment', array( 'key' => 'SHOP-1', 'body' => 'hi' ) ) ) as [ $tool, $in ] ) {
			$out = $run( $tool, $in );
			$this->assertInstanceOf( WP_Error::class, $out, "$tool should be refused." );
			$this->assertSame( Actor::NO_NAME, $out->get_error_message() );
		}
		$this->assertSame( 'ready', \Dispatch\Service\Stories::row( new \Dispatch\Actor( 1, 'test' ), 'SHOP-1' )['status'], 'Nothing was checked out under the placeholder.' );
	}
}
