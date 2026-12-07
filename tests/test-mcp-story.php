<?php
use Dispatch\Service\Projects;

/**
 * A whole story run through the MCP server the way an agent runs it (DSP-44): initialize, tools/list, then tools/call
 * from add to done, as two agents (a lead who adds, triages and reviews, a dev who does the work). Each call is checked
 * against the tool list first, as an agent reads it: the tool is listed, every argument it sends is one the tool's
 * schema names, and every input the schema requires is sent. So a renamed tool or input, or a change in the adapter,
 * fails here, not partway through an agent's work.
 */
class Test_Mcp_Story extends Dispatch_TestCase {

	private int $lead;
	private int $dev;

	public function set_up() {
		parent::set_up();
		$owner      = $this->owner( 'shop lead' );
		$this->lead = $owner->user_id;
		$this->dev  = self::factory()->user->create( array( 'role' => \Dispatch\Roles::MEMBER ) );
		Projects::create( $owner, 'SHOP', 'Web Shop' );
		Projects::share( $owner, 'SHOP', (string) get_userdata( $this->dev )->user_login );
		do_action( 'rest_api_init', rest_get_server() );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	/** One JSON-RPC message over HTTP, as Claude Code sends it: the login, the agent's name header and the session. */
	private function send( string $method, array $params, ?string $session ): array {
		static $id = 0;
		$request = new WP_REST_Request( 'POST', '/mcp/dispatch' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Accept', 'application/json, text/event-stream' );
		if ( $session ) {
			$request->set_header( 'Mcp-Session-Id', $session );
		}
		$message = array( 'jsonrpc' => '2.0', 'method' => $method, 'params' => $params ?: new stdClass() );
		$notice  = str_starts_with( $method, 'notifications/' ); // a notification has no id and gets no answer
		if ( ! $notice ) {
			$message['id'] = ++$id;
		}
		$request->set_body( wp_json_encode( $message ) );
		$r = rest_get_server()->dispatch( $request );
		$this->assertContains( $r->get_status(), $notice ? array( 200, 202 ) : array( 200 ), "$method: " . wp_json_encode( $r->get_data() ) );
		return array( json_decode( wp_json_encode( $r->get_data() ), true ), array_change_key_case( $r->get_headers() ) );
	}

	/** Connects as $user under $agent: initialize, then the tool list, kept by name. */
	private function connect( int $user, string $agent ): array {
		wp_set_current_user( $user );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $agent;
		list( $init, $headers ) = $this->send( 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'claude-code', 'version' => '2' ) ), null );
		$this->assertArrayHasKey( 'tools', $init['result']['capabilities'], 'The server offers tools.' );
		$session = $headers['mcp-session-id'];
		$this->send( 'notifications/initialized', array(), $session );
		$tools = array_column( $this->send( 'tools/list', array(), $session )[0]['result']['tools'], null, 'name' );
		return array( 'session' => $session, 'tools' => $tools, 'user' => $user, 'agent' => $agent );
	}

	/** Calls $tool the way an agent would after reading the tool list; returns its structured result. */
	private function call( array $who, string $tool, array $args ): array {
		wp_set_current_user( $who['user'] );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $who['agent'];
		$this->assertArrayHasKey( $tool, $who['tools'], "$tool isn't in the tool list any more." );
		$schema = $who['tools'][ $tool ]['inputSchema'];
		foreach ( array_keys( $args ) as $arg ) {
			$this->assertArrayHasKey( $arg, $schema['properties'], "$tool no longer takes $arg." );
		}
		foreach ( $schema['required'] ?? array() as $need ) {
			$this->assertArrayHasKey( $need, $args, "$tool now requires $need, which agents don't send." );
		}
		$answer = $this->send( 'tools/call', array( 'name' => $tool, 'arguments' => $args ?: new stdClass() ), $who['session'] )[0];
		$this->assertArrayHasKey( 'result', $answer, "$tool: " . wp_json_encode( $answer ) );
		$result = $answer['result'];
		$this->assertFalse( $result['isError'], "$tool: " . ( $result['content'][0]['text'] ?? '' ) );
		$this->assertSame( $result['structuredContent'], json_decode( $result['content'][0]['text'], true ), "$tool: the text an agent reads is the result." );
		return $result['structuredContent'];
	}

	public function test_a_story_from_add_to_done_through_mcp() {
		$lead = $this->connect( $this->lead, 'shop lead' );
		$dev  = $this->connect( $this->dev, 'shop dev 1' );

		$me = $this->call( $dev, 'whoami', array() );
		$this->assertSame( array( 'shop dev 1', true ), array( $me['agent'], $me['can_write'] ) );
		$this->call( $dev, 'get_briefing', array( 'project' => 'SHOP' ) );

		$key = $this->call( $lead, 'add_story', array( 'project' => 'SHOP', 'title' => 'The radar flickers in the night mission', 'body' => 'Seen in c3m4.' ) )['key'];
		$this->assertSame( 'SHOP-1', $key );
		$s = $this->call( $lead, 'triage', array( 'key' => $key, 'type' => 'bug', 'body' => 'The radar stays steady. Done means: no flicker in c3m4.', 'points' => 2, 'confidence' => 'high', 'reason' => 'One draw call.' ) );
		$this->assertSame( array( 'ready', 2 ), array( $s['status'], $s['points'] ) );

		$s = $this->call( $dev, 'check_out', array( 'key' => $key ) );
		$this->assertSame( array( 'active', 'shop dev 1' ), array( $s['status'], $s['claim']['agent'] ) );
		$s = $this->call( $dev, 'get_story', array( 'key' => $key ) );
		$this->assertStringContainsString( 'Done means', $s['body'] );
		$this->call( $dev, 'log_work', array( 'key' => $key, 'body' => 'Cleared the stencil each frame; checked in c3m4.' ) );
		$this->call( $dev, 'comment', array( 'key' => $key, 'body' => 'Night missions only.' ) );
		$s = $this->call( $dev, 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Fixed and checked.' ) );
		$this->assertSame( 'review', $s['status'] );

		$this->assertContains( $key, array_column( $this->call( $lead, 'list_stories', array( 'project' => 'SHOP', 'status' => array( 'review' ) ) )['stories'], 'key' ) );
		$s = $this->call( $lead, 'move', array( 'key' => $key, 'to' => 'done', 'note' => 'Checked in c3m4.' ) );
		$this->assertSame( 'done', $s['status'] );

		$agents = array_column( $this->call( $lead, 'get_story', array( 'key' => $key ) )['timeline'], 'agent', 'body' );
		$this->assertContains( 'shop dev 1', $agents, 'The work is under the dev\'s name.' );
		$this->assertContains( 'shop lead', $agents, 'The review is under the lead\'s.' );
	}
}
