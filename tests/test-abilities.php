<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Every operation as a WordPress ability, and the Dispatch MCP server that offers them as tools.
 */
class Test_Abilities extends Dispatch_TestCase {

	public function set_up() {
		parent::set_up();
		Projects::create( $this->owner(), 'SHOP', 'Web Shop' );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	/** Logs in as a new user with $role, the way a request would arrive, naming the agent if given. */
	private function as( string $role, ?string $agent = null ): int {
		$id = self::factory()->user->create( array( 'role' => $role ) );
		wp_set_current_user( $id );
		if ( null !== $agent ) {
			$_SERVER['HTTP_X_DISPATCH_AGENT'] = $agent;
		}
		return $id;
	}

	private function run_ability( string $tool, array $input = array() ) {
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
	}

	public function test_every_tool_is_an_ability_in_the_dispatch_category() {
		$names = array_keys( Abilities::tools() );
		foreach ( array( 'get_briefing', 'add_story', 'triage', 'check_out', 'check_in', 'move', 'log_work', 'reorder', 'update_doc', 'add_note', 'search' ) as $must ) {
			$this->assertContains( $must, $names );
		}
		foreach ( $names as $tool ) {
			$ability = wp_get_ability( Abilities::ability_name( $tool ) );
			$this->assertNotNull( $ability, "$tool is not registered." );
			$this->assertSame( 'dispatch', $ability->get_category() );
			$this->assertTrue( $ability->get_meta()['show_in_rest'] );
		}
		$this->assertTrue( wp_get_ability( 'dispatch/get-story' )->get_meta()['annotations']['readonly'] );
		$this->assertFalse( wp_get_ability( 'dispatch/add-story' )->get_meta()['annotations']['readonly'] );
	}

	public function test_an_ability_acts_as_the_named_agent() {
		$this->as( 'dispatch_member', 'app dev 1' );
		$story = $this->run_ability( 'add_story', array( 'project' => 'SHOP', 'title' => 'Lancemate AI stalls' ) );
		$this->assertSame( 'SHOP-1', $story['key'] );
		$this->assertSame( 'app dev 1', Stories::get( new Actor( get_current_user_id(), 'x' ), 'SHOP-1' )['created_by']['agent'] );
		$this->assertSame( 3, $this->run_ability( 'triage', array( 'key' => 'SHOP-1', 'type' => 'bug', 'body' => 'Done when it moves.', 'points' => 3, 'confidence' => 'medium', 'reason' => 'One timer.' ) )['points'] + 0, 'Points may come as a number.' );
	}

	public function test_a_refusal_comes_back_as_a_wp_error_with_the_plain_message() {
		$this->as( 'dispatch_member', 'app dev 1' );
		$e = $this->run_ability( 'get_story', array( 'key' => 'SHOP-9' ) );
		$this->assertWPError( $e );
		$this->assertSame( 'dispatch_not_found', $e->get_error_code() );
		$this->assertStringContainsString( 'SHOP-9', $e->get_error_message() );
		$this->assertSame( 404, $e->get_error_data()['status'] );
	}

	public function test_update_project_sets_one_agent_for_the_owner_only() {
		$this->as( 'dispatch_member', 'app dev 1' );
		$this->assertSame( 'dispatch_forbidden', $this->run_ability( 'update_project', array( 'project' => 'SHOP', 'one_agent' => true ) )->get_error_code() );
		$this->assertSame( 'New words.', $this->run_ability( 'update_project', array( 'project' => 'SHOP', 'description' => 'New words.' ) )['description'] );
		$this->as( 'dispatch_owner', 'dispatch lead' );
		$this->assertTrue( $this->run_ability( 'update_project', array( 'project' => 'SHOP', 'one_agent' => true ) )['one_agent'] );
		$this->assertFalse( $this->run_ability( 'update_project', array( 'project' => 'SHOP', 'one_agent' => false ) )['one_agent'] );
		$this->assertFalse( $this->run_ability( 'update_project', array( 'project' => 'SHOP', 'review' => false ) )['review'] );
		$this->assertTrue( $this->run_ability( 'update_project', array( 'project' => 'NEW', 'create' => true, 'name' => 'New', 'review' => true ) )['review'] );
		$this->assertFalse( $this->run_ability( 'update_project', array( 'project' => 'NEW2', 'create' => true, 'name' => 'New 2' ) )['review'] );
	}

	public function test_input_is_checked_against_the_schema() {
		$this->as( 'dispatch_member', 'app dev 1' );
		$this->assertWPError( $this->run_ability( 'add_story', array( 'project' => 'SHOP' ) ), 'A missing title was let through.' );
		$this->assertWPError( $this->run_ability( 'add_story', array( 'project' => 'SHOP', 'title' => 'x', 'colour' => 'red' ) ), 'An unknown field was let through.' );
	}

	public function test_without_a_dispatch_role_it_is_refused_and_a_bad_agent_name_is_explained() {
		$this->as( 'subscriber', 'someone' );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'list_projects' )->get_error_code() );
		wp_set_current_user( 0 );
		$this->assertSame( 'ability_invalid_permissions', $this->run_ability( 'list_projects' )->get_error_code() );

		$this->as( 'dispatch_member', str_repeat( 'x', 101 ) );
		$e = $this->run_ability( 'list_projects' );
		$this->assertSame( 'dispatch_agent_name_invalid', $e->get_error_code() );
		$this->assertStringContainsString( 'keep it to 100', $e->get_error_message() );
	}

	/** add_ideas over MCP (DSP-153): a list of ideas as objects, in one call. */
	public function test_add_ideas_takes_a_list_over_mcp() {
		$this->as( 'dispatch_member', 'app dev 1' );
		do_action( 'rest_api_init', rest_get_server() );
		$ideas = array( array( 'title' => 'A darts league', 'body' => 'Tuesdays.', 'group' => 'The bar', 'source' => 'The ideas doc' ), array( 'title' => 'Quiz night' ) );
		$out   = $this->body( $this->mcp( 'tools/call', array( 'name' => 'add_ideas', 'arguments' => array( 'project' => 'SHOP', 'ideas' => $ideas ) ), $this->session() ) )['result'];
		$this->assertFalse( $out['isError'], wp_json_encode( $out ) );
		$this->assertSame( array( 2, array( 'first' => 1, 'last' => 2 ) ), array( $out['structuredContent']['added'], $out['structuredContent']['numbers'] ) );
		$this->assertSame( 'The bar', \Dispatch\Service\Ideas::get( new Actor( get_current_user_id(), 'x' ), 'SHOP', 1 )['group'] );
	}

	public function test_lists_come_back_inside_an_object() {
		$this->as( 'dispatch_member', 'app dev 1' );
		$this->assertSame( array( 'projects' ), array_keys( $this->run_ability( 'list_projects' ) ) );
		$this->assertSame( array( 'stories', 'total' ), array_keys( $this->run_ability( 'list_stories', array( 'project' => 'SHOP' ) ) ), 'With how many there are (DSP-149).' );
	}

	/** The most bytes the MCP tool list may take (DSP-98; 58,367 before). */
	const TOOL_LIST_BUDGET = 28600; // tools_version 2 (DSP-121), plus add_ideas (decision #333), core_memory (decision #410), experiment (DSP-233), then record in its place with fields, filters and files, and update_project's records (DSP-249, decision 938): 29 tools

	/** Sends one JSON-RPC message to the Dispatch MCP server the way an HTTP client would. */
	private function mcp( string $method, array $params = array(), ?string $session = null ): WP_REST_Response {
		static $id = 0;
		$request = new WP_REST_Request( 'POST', '/mcp/dispatch' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'Accept', 'application/json, text/event-stream' );
		if ( $session ) {
			$request->set_header( 'Mcp-Session-Id', $session );
		}
		$request->set_body( wp_json_encode( array( 'jsonrpc' => '2.0', 'id' => ++$id, 'method' => $method, 'params' => $params ?: new stdClass() ) ) );
		return rest_get_server()->dispatch( $request );
	}

	/** The response body as plain arrays (the adapter answers with objects). */
	private function body( WP_REST_Response $r ): array {
		return json_decode( wp_json_encode( $r->get_data() ), true );
	}

	private function session(): string {
		$r = $this->mcp( 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'test', 'version' => '1' ) ) );
		$this->assertSame( 200, $r->get_status(), wp_json_encode( $r->get_data() ) );
		$headers = array_change_key_case( $r->get_headers() );
		$this->assertArrayHasKey( 'mcp-session-id', $headers );
		$this->assertStringStartsWith( 'Dispatch is the shared project tracker', $this->body( $r )['result']['instructions'] );
		return $headers['mcp-session-id'];
	}

	public function test_the_mcp_server_lists_the_tools_by_their_short_names() {
		$this->as( 'dispatch_member', 'app dev 1' );
		do_action( 'rest_api_init', rest_get_server() );
		$tools = $this->body( $this->mcp( 'tools/list', array(), $this->session() ) )['result']['tools'];
		$names = array_column( $tools, 'name' );
		sort( $names );
		$expected = array_keys( Abilities::tools() );
		sort( $expected );
		$this->assertSame( $expected, $names );
	}

	/**
	 * Every session with tool search off loads the whole tool list on every request (DSP-98): it stays under a budget,
	 * about 40% under the 58 KB it was, with the inputs every tool takes in one line each. Growing past it means
	 * putting the reasons and fine print in the guide (Guide::MORE) instead.
	 */
	public function test_the_tool_list_stays_within_its_size_budget() {
		$this->as( 'dispatch_member', 'app dev 1' );
		do_action( 'rest_api_init', rest_get_server() );
		$tools = $this->body( $this->mcp( 'tools/list', array(), $this->session() ) )['result']['tools'];
		$bytes = strlen( wp_json_encode( $tools, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
		$this->assertLessThanOrEqual( self::TOOL_LIST_BUDGET, $bytes, "The tool list is $bytes bytes, over its budget of " . self::TOOL_LIST_BUDGET . '.' );
		foreach ( $tools as $t ) {
			foreach ( array( 'helper', 'agent' ) as $input ) {
				$this->assertLessThanOrEqual( 120, strlen( $t['inputSchema']['properties'][ $input ]['description'] ), "{$t['name']}'s $input should say it in one line; the guide explains it." );
			}
			$this->assertLessThanOrEqual( 420, strlen( $t['description'] ), "{$t['name']}'s description is long: move the reasons to Guide::MORE." );
		}
	}

	/**
	 * tools_version 2 (DSP-121): the list holds only Abilities::tools(); each retired name and get_updates stay callable
	 * by name, out of the list, a retired one answering with the call that replaced it.
	 */
	public function test_the_retired_tools_are_out_of_the_list_but_answer_with_their_replacement() {
		$this->as( 'dispatch_member', 'app dev 1' );
		do_action( 'rest_api_init', rest_get_server() );
		$session = $this->session();
		$listed  = array_column( $this->body( $this->mcp( 'tools/list', array(), $session ) )['result']['tools'], 'name' );
		$this->assertSame( array_keys( Abilities::tools() ), $listed );
		$this->assertCount( 29, $listed );
		foreach ( Abilities::RETIRED as $old => $new ) {
			$this->assertNotContains( $old, $listed );
			$out = $this->body( $this->mcp( 'tools/call', array( 'name' => $old, 'arguments' => array( 'key' => 'SHOP-1', 'project' => 'SHOP' ) ), $session ) )['result'];
			$this->assertTrue( $out['isError'], $old );
			$this->assertStringContainsString( "$old is retired (tools_version " . Abilities::TOOLS_VERSION . "): use $new.", $out['content'][0]['text'] );
		}
		$this->assertNotContains( 'get_updates', $listed );
		$updates = $this->body( $this->mcp( 'tools/call', array( 'name' => 'get_updates', 'arguments' => array( 'project' => 'SHOP' ) ), $session ) )['result'];
		$this->assertFalse( $updates['isError'], 'get_updates still works by name.' );
		$this->assertArrayHasKey( 'events', $updates['structuredContent'] );
		$me = $this->body( $this->mcp( 'tools/call', array( 'name' => 'whoami', 'arguments' => new stdClass() ), $session ) )['result']['structuredContent'];
		$this->assertSame( Dispatch\Abilities::TOOLS_VERSION, $me['tools_version'] );
	}

	public function test_a_tool_call_returns_the_result_and_a_refusal_is_an_error_result() {
		$this->as( 'dispatch_member', 'app dev 1' );
		do_action( 'rest_api_init', rest_get_server() );
		$session = $this->session();
		$ok      = $this->body( $this->mcp( 'tools/call', array( 'name' => 'add_story', 'arguments' => array( 'project' => 'SHOP', 'title' => 'From MCP' ) ), $session ) )['result'];
		$this->assertFalse( $ok['isError'] );
		$this->assertSame( 'SHOP-1', $ok['structuredContent']['key'] );

		$bad = $this->body( $this->mcp( 'tools/call', array( 'name' => 'check_out', 'arguments' => array( 'key' => 'SHOP-1' ) ), $session ) )['result'];
		$this->assertTrue( $bad['isError'] );
		$this->assertStringContainsString( 'triage it first', $bad['content'][0]['text'] );
	}

	public function test_the_adapters_default_server_is_off() {
		$this->as( 'administrator' );
		do_action( 'rest_api_init', rest_get_server() );
		$this->assertArrayNotHasKey( '/mcp/mcp-adapter-default-server', rest_get_server()->get_routes() );
		$this->assertArrayHasKey( '/mcp/dispatch', rest_get_server()->get_routes() );
	}

	public function test_the_mcp_server_refuses_a_login_without_a_dispatch_role() {
		$this->as( 'subscriber', 'someone' );
		do_action( 'rest_api_init', rest_get_server() );
		$r = $this->mcp( 'initialize', array( 'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => array( 'name' => 'test', 'version' => '1' ) ) );
		$this->assertContains( $r->get_status(), array( 401, 403 ) );
	}
}
