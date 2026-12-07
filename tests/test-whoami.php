<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Roles;

/**
 * whoami (DSP-52): step 0 of every session. It says who Dispatch sees (the key's user, the agent name exactly as it
 * arrived, helper included) and whether writes will go through, so a session started wrong finds out at once
 * instead of at its first refused write.
 */
class Test_Whoami extends Dispatch_TestCase {

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'], $_SERVER['HTTP_MCP_SESSION_ID'] );
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		parent::tear_down();
	}

	/** Signs in as a new user with this role, calling over an agent key with this header (null: none sent). */
	private function as( string $role, ?string $header, string $login = 'omar' ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role, 'user_login' => $login ) ) );
		$GLOBALS['wp_rest_application_password_uuid'] = 'test-uuid';
		if ( null !== $header ) {
			$_SERVER['HTTP_X_DISPATCH_AGENT'] = $header;
		}
	}

	private function whoami( ?string $helper = null ) {
		return wp_get_ability( Abilities::ability_name( 'whoami' ) )->execute( null === $helper ? array() : array( 'helper' => $helper ) );
	}

	public function test_a_named_session_and_its_helper_can_write() {
		$this->as( Roles::MEMBER, '  dispatch   lead ' );
		$this->assertSame( array( 'user' => 'omar', 'agent' => 'dispatch lead', 'name_from' => 'sent', 'can_write' => true, 'tools_version' => 2 ), $this->whoami() );
		$this->assertSame( array( 'user' => 'omar', 'agent' => 'dispatch lead / dev 1', 'name_from' => 'sent', 'can_write' => true, 'tools_version' => 2 ), $this->whoami( 'dev 1' ) );
	}

	public function test_an_unexpanded_name_can_t_write_and_is_given_the_restart_line() {
		$this->as( Roles::OWNER, '${DISPATCH_AGENT}' );
		foreach ( array( null => '${DISPATCH_AGENT}', 'dev 1' => '${DISPATCH_AGENT} / dev 1' ) as $helper => $agent ) {
			$me = $this->whoami( '' === $helper ? null : $helper );
			$this->assertIsArray( $me, 'An unnamed session may still ask who it is.' );
			$this->assertSame( $agent, $me['agent'], 'The name is reported exactly as it arrived.' );
			$this->assertFalse( $me['can_write'], "$agent was told it can write." );
			$this->assertSame( 'DISPATCH_AGENT="<your name>" claude', $me['restart'] );
			$this->assertSame( Actor::NO_NAME, $me['why'] );
		}
		$this->assertWPError( wp_get_ability( Abilities::ability_name( 'add_story' ) )->execute( array( 'project' => 'DSP', 'title' => 'x' ) ), 'whoami and the writes disagree.' );
	}

	public function test_an_account_without_write_access_is_told_why_and_given_no_restart_line() {
		$this->as( 'subscriber', 'app dev 1' );
		wp_get_current_user()->add_cap( Roles::READ );
		$me = $this->whoami();
		$this->assertFalse( $me['can_write'] );
		$this->assertStringContainsString( 'Ask the owner to make you a Dispatch user (or a Dispatch owner)', $me['why'] );
		$this->assertArrayNotHasKey( 'restart', $me, 'Restarting does not give an account a role.' );
	}

	public function test_a_missing_or_empty_name_is_refused_with_the_restart_line() {
		$this->as( Roles::MEMBER, null );
		$this->assertStringContainsString( Actor::RESTART, $this->whoami()->get_error_message() );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = '  ';
		$this->assertStringContainsString( Actor::RESTART, $this->whoami()->get_error_message() );
	}

	/** DSP-82: a session that can't set the header (the Claude app) names itself with the agent input on any tool. */
	public function test_a_session_without_the_header_names_itself_with_the_agent_input() {
		$run = fn( string $tool, array $in ) => wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
		$this->as( Roles::MEMBER, null );
		$this->assertSame( array( 'user' => 'omar', 'agent' => 'app dev 2', 'name_from' => 'input', 'can_write' => true, 'tools_version' => 2 ), $run( 'whoami', array( 'agent' => '  app   dev 2 ' ) ), 'Cleaned like the header.' );
		$this->assertSame( 'app dev 2 / dev 1', $run( 'whoami', array( 'agent' => 'app dev 2', 'helper' => 'dev 1' ) )['agent'] );
		$this->assertStringContainsString( 'keep it to', $run( 'whoami', array( 'agent' => str_repeat( 'x', 101 ) ) )->get_error_message(), 'Same rules as the header.' );
		$this->assertStringContainsString( Actor::RESTART, $run( 'whoami', array( 'agent' => '${DISPATCH_AGENT}' ) )->get_error_message(), 'An unexpanded name is no name.' );

		$_SERVER['HTTP_X_DISPATCH_AGENT'] = '${DISPATCH_AGENT}';
		$this->assertSame( 'input', $run( 'whoami', array( 'agent' => 'app dev 2' ) )['name_from'], 'An unexpanded header sends no name, so the input is used.' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch lead';
		$me = $run( 'whoami', array( 'agent' => 'Dispatch lead' ) );
		$this->assertSame( array( 'dispatch lead', 'sent' ), array( $me['agent'], $me['name_from'] ), 'A name sent in the header wins.' );
		$this->assertSame( 'dispatch_helper_required', $run( 'whoami', array( 'agent' => 'app dev 2' ) )->get_error_code(), 'Another name beside it is refused, not dropped (DSP-160).' );

		foreach ( array_keys( \Dispatch\Abilities::tools() ) as $tool ) {
			$this->assertArrayHasKey( 'agent', wp_get_ability( Abilities::ability_name( $tool ) )->get_input_schema()['properties'], "$tool doesn't take agent." );
		}
		$this->assertArrayHasKey( 'by_agent', wp_get_ability( Abilities::ability_name( 'get_updates' ) )->get_input_schema()['properties'], 'get_updates filters by by_agent, so agent is the caller\'s name there too.' );
	}

	public function test_whoami_only_reads_and_the_guide_starts_with_it() {
		$this->assertTrue( wp_get_ability( Abilities::ability_name( 'whoami' ) )->get_meta()['annotations']['readonly'] );
		$this->assertStringContainsString( 'Start every session with `whoami`', \Dispatch\Guide::markdown() );
	}

	/**
	 * DSP-163: a session that can't send the header passes agent once; Dispatch remembers it for that MCP session
	 * (Mcp-Session-Id), so no hook has to add it to every call's input, which auto mode refuses.
	 */
	public function test_a_name_passed_once_is_remembered_for_the_mcp_session() {
		$run = function ( array $in, string $mcp = 'aaaa1111-2222-4333-8444-555566667777' ) {
			$_SERVER['HTTP_MCP_SESSION_ID'] = $mcp;
			return wp_get_ability( Abilities::ability_name( 'whoami' ) )->execute( $in );
		};
		$this->as( Roles::MEMBER, null );
		$this->assertSame( 'agent_name_required', $this->refused_code( $run( array() ) ), 'Nothing passed yet: no name.' );
		$this->assertSame( array( 'app dev 2', 'input' ), $this->who( $run( array( 'agent' => 'app  dev 2' ) ) ) );
		$this->assertSame( array( 'app dev 2', 'session' ), $this->who( $run( array() ) ), 'Remembered: later calls need none.' );
		$this->assertSame( array( 'starts' => 'aaaa1111', 'length' => 36, 'usable' => true, 'remembered' => true ), $run( array() )['mcp_session'], 'whoami shows the MCP session it came on.' );
		$this->assertSame( array( 'app dev 2 / mc 1', 'session' ), $this->who( $run( array( 'helper' => 'mc 1', 'agent' => 'mc 1' ) ) ), "A helper's agent doesn't rename its session." );
		$this->assertSame( array( 'app dev 2', 'session' ), $this->who( $run( array() ) ) );
		$this->assertSame( 'agent_name_required', $this->refused_code( $run( array(), 'bbbb1111-2222-4333-8444-555566667777' ) ), 'Another session has its own.' );
		$this->assertSame( array( 'renamed', 'input' ), $this->who( $run( array( 'agent' => 'renamed' ) ) ), 'A name given later renames it (DSP-101).' );
		$this->assertSame( array( 'renamed', 'session' ), $this->who( $run( array() ) ) );
		$this->assertSame( 'agent_name_required', $this->refused_code( $run( array(), '' ) ), 'Outside an MCP session nothing is remembered.' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$this->assertSame( array( 'app lead', 'sent' ), $this->who( $run( array() ) ), 'A header still wins.' );
	}

	private function who( $out ): array {
		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		return array( $out['agent'], $out['name_from'] );
	}

	private function refused_code( $out ): string {
		$this->assertWPError( $out );
		return substr( $out->get_error_code(), strlen( 'dispatch_' ) );
	}
}
