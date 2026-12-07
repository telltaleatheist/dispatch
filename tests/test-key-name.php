<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\AgentKeys;
use Dispatch\Roles;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * A session that sends no agent name goes by its key's name (DSP-55), so a person can start Claude Code with plain
 * `claude`. "No name" is no header, an empty one, or the unexpanded "${DISPATCH_AGENT}" Claude Code sends when the
 * variable isn't set. A sent name still wins, and only a request made with a key falls back: a browser is unchanged.
 */
class Test_Key_Name extends Dispatch_TestCase {

	private int $user;

	public function set_up() {
		parent::set_up();
		Projects::create( $this->owner(), 'DSP', 'Dispatch' );
		$this->user = self::factory()->user->create( array( 'role' => Roles::OWNER, 'user_login' => 'sarah' ) );
		wp_set_current_user( $this->user );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		parent::tear_down();
	}

	/**
	 * Signs this request in with a key named $name, the way WordPress records it, and sends this header (null: none).
	 * The key is a plain application password, like one made before Dispatch had its own keys.
	 */
	private function with_key( string $name, ?string $header ): void {
		[ , $item ] = \WP_Application_Passwords::create_new_application_password( $this->user, array( 'name' => $name ) );
		$GLOBALS['wp_rest_application_password_uuid'] = $item['uuid'];
		$this->send( $header );
	}

	private function send( ?string $header ): void {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		if ( null !== $header ) {
			$_SERVER['HTTP_X_DISPATCH_AGENT'] = $header;
		}
	}

	private function call( string $tool, array $input = array() ) {
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
	}

	public function test_a_session_that_sends_no_name_goes_by_its_key_s_name_and_can_write() {
		$this->with_key( "Sarah's laptop", null );
		foreach ( array( 'no header' => null, 'an empty one' => '', 'only spaces' => "  \t", 'an unexpanded variable' => '${DISPATCH_AGENT}' ) as $what => $header ) {
			$this->send( $header );
			$this->assertSame( "Sarah's laptop", Actor::current()->agent, "With $what." );
			$this->assertSame(
				array( 'user' => 'sarah', 'agent' => "Sarah's laptop", 'name_from' => 'key', 'can_write' => true, 'tools_version' => 2 ),
				$this->call( 'whoami' ),
				"whoami with $what."
			);
		}
	}

	public function test_a_sent_name_still_wins() {
		$this->with_key( "Sarah's laptop", '  app   dev 2 ' );
		$this->assertSame( array( 'user' => 'sarah', 'agent' => 'app dev 2', 'name_from' => 'sent', 'can_write' => true, 'tools_version' => 2 ), $this->call( 'whoami' ) );
	}

	public function test_the_key_s_name_is_recorded_on_writes_and_a_helper_goes_under_it() {
		$this->with_key( "Sarah's laptop", '${DISPATCH_AGENT}' );
		$s = $this->call( 'add_story', array( 'project' => 'DSP', 'title' => 'Fix the board', 'body' => 'Done when it shows.', 'type' => 'task', 'epic' => 'DSP-0', 'points' => 3, 'confidence' => 'high', 'reason' => 'Small.' ) );
		$this->assertIsArray( $s, is_wp_error( $s ) ? $s->get_error_message() : '' );
		$this->assertSame( "Sarah's laptop", Stories::get( new Actor( $this->user, 'x' ), $s['key'] )['created_by']['agent'] );

		$this->assertSame( 'active', $this->call( 'check_out', array( 'key' => $s['key'], 'helper' => 'dev 1' ) )['status'] );
		$this->assertSame( "Sarah's laptop / dev 1", Stories::get( new Actor( $this->user, 'x' ), $s['key'] )['claim']['agent'] );
		$me = $this->call( 'whoami', array( 'helper' => 'dev 1' ) );
		$this->assertSame( array( "Sarah's laptop / dev 1", 'key' ), array( $me['agent'], $me['name_from'] ) );
	}

	public function test_a_key_made_on_the_agent_keys_page_lends_its_name_too() {
		$made = AgentKeys::generate( $this->user, 'example app agents' );
		$GLOBALS['wp_rest_application_password_uuid'] = $made['uuid'];
		$this->assertSame( 'example app agents', Actor::current()->agent );
	}

	public function test_a_browser_is_unchanged() {
		AgentKeys::generate( $this->user, "Sarah's laptop" );
		$this->assertSame( array( 'user' => 'sarah', 'agent' => 'web', 'name_from' => 'browser', 'can_write' => true, 'tools_version' => 2 ), $this->call( 'whoami' ) );
		$this->send( '${DISPATCH_AGENT}' );
		$this->assertFalse( $this->call( 'whoami' )['can_write'], 'Without a key there is no key name to lend.' );
	}

	public function test_a_renamed_key_s_agents_go_by_the_new_name_and_the_history_keeps_the_old() {
		$made = AgentKeys::generate( $this->user, 'Old laptop' );
		$GLOBALS['wp_rest_application_password_uuid'] = $made['uuid'];
		$this->send( null );
		$s = $this->call( 'add_story', array( 'project' => 'DSP', 'title' => 'Fix the board', 'body' => 'Done when it shows.', 'type' => 'task', 'epic' => 'DSP-0', 'points' => 3, 'confidence' => 'high', 'reason' => 'Small.' ) );

		$this->assertSame( "Sarah's desk", AgentKeys::rename( $this->user, $made['uuid'], "  Sarah's desk " ) );
		$this->assertSame( "Sarah's desk", $this->call( 'whoami' )['agent'], 'The next call goes by the new name.' );
		$story = Stories::get( new Actor( $this->user, 'x' ), $s['key'] );
		$this->assertSame( 'Old laptop', $story['created_by']['agent'], 'The history keeps the name it had then.' );
		$this->assertSame( 'Old laptop', $story['timeline'][0]['agent'] );
	}
}
