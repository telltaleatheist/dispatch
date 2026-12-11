<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Roles;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Helpers (DSP-50): a lead's subagents share its connection, so each one names itself with the helper input and is
 * recorded as "<session's name> / <helper>". The lead, under its own name, reviews their work.
 */
class Test_Helpers extends Dispatch_TestCase {

	private int $user;

	public function set_up() {
		parent::set_up();
		Projects::create( $this->owner(), 'DSP', 'Dispatch', '', null, true ); // review by another agent on
		$this->user = self::factory()->user->create( array( 'role' => Roles::OWNER ) );
		wp_set_current_user( $this->user );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch lead';
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	/** Calls a tool the way the MCP server does, as the session "dispatch lead", or as its helper when one is named. */
	private function call( string $tool, array $input, ?string $helper = null ) {
		if ( null !== $helper ) {
			$input['helper'] = $helper;
		}
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
	}

	private function ready_story(): string {
		$s = $this->call( 'add_story', array( 'project' => 'DSP', 'title' => 'Fix the board', 'body' => 'Done when it shows.', 'type' => 'task', 'epic' => 'DSP-0', 'points' => 3, 'confidence' => 'high', 'reason' => 'Small.' ) );
		$this->assertIsArray( $s, is_wp_error( $s ) ? $s->get_error_message() : '' );
		return $s['key'];
	}

	public function test_every_tool_takes_helper() {
		foreach ( array_keys( Abilities::tools() + Abilities::hook_tools() ) as $tool ) {
			$schema = wp_get_ability( Abilities::ability_name( $tool ) )->get_input_schema();
			$this->assertSame( 'string', $schema['properties']['helper']['type'] ?? null, "$tool doesn't take helper." );
			$this->assertNotContains( 'helper', $schema['required'], "$tool requires helper." );
		}
	}

	public function test_a_helper_works_under_the_session_s_name_and_its_own() {
		$s = $this->call( 'add_story', array( 'project' => 'DSP', 'title' => 'From a helper' ), "  dev   1 " );
		$this->assertSame( 'dispatch lead / dev 1', Stories::get( new Actor( $this->user, 'x' ), $s['key'] )['created_by']['agent'] );
		$s = $this->call( 'add_story', array( 'project' => 'DSP', 'title' => 'From the lead' ) );
		$this->assertSame( 'dispatch lead', Stories::get( new Actor( $this->user, 'x' ), $s['key'] )['created_by']['agent'], 'Without helper the call is the session\'s own.' );
	}

	public function test_a_bad_helper_name_is_refused_in_plain_words() {
		foreach ( array( '', '   ', 'dev_1', 'dev/1', 'lead / dev 1', 'dev.1', str_repeat( 'x', 41 ) ) as $bad ) {
			$e = $this->call( 'list_projects', array(), $bad );
			$this->assertWPError( $e, "\"$bad\" was let through." );
			$this->assertSame( 'dispatch_helper_name_invalid', $e->get_error_code(), "\"$bad\": " . $e->get_error_message() );
			$this->assertStringContainsString( '1 to 40 letters, digits, spaces or dashes', $e->get_error_message() );
		}
		$this->assertIsArray( $this->call( 'list_projects', array(), str_repeat( 'x', 40 ) ), '40 letters is a good name.' );
		$this->assertIsArray( $this->call( 'list_projects', array(), 'Dev-2' ) );
	}

	public function test_a_name_too_long_with_its_helper_is_refused() {
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = str_repeat( 'a', 95 );
		$e = $this->call( 'list_projects', array(), 'dev 1' );
		$this->assertWPError( $e );
		$this->assertSame( 'dispatch_agent_name_invalid', $e->get_error_code() );
		$this->assertStringContainsString( 'keep them to 100', $e->get_error_message() );
	}

	public function test_an_unnamed_session_still_cannot_write_as_a_helper() {
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = '${DISPATCH_AGENT}';
		$e = $this->call( 'add_story', array( 'project' => 'DSP', 'title' => 'Sneaky' ), 'dev 1' );
		$this->assertWPError( $e, 'An unnamed session wrote through a helper.' );
		$this->assertSame( 'dispatch_agent_name_required', $e->get_error_code() );
		$this->assertIsArray( $this->call( 'list_projects', array(), 'dev 1' ), 'Reading is still fine.' );
	}

	public function test_the_lead_reviews_its_helper_s_work_but_the_helper_cannot() {
		$key = $this->ready_story();
		$this->assertSame( 'active', $this->call( 'check_out', array( 'key' => $key ), 'dev 1' )['status'] );
		$this->assertSame( 'dispatch lead / dev 1', Stories::get( new Actor( $this->user, 'x' ), $key )['claim']['agent'] );
		$this->assertSame( 'review', $this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Fixed and checked.' ), 'dev 1' )['status'] );

		$e = $this->call( 'move', array( 'key' => $key, 'to' => 'done' ), 'dev 1' );
		$this->assertWPError( $e, 'The helper closed its own work with no note.' );
		$this->assertSame( 'dispatch_note_required', $e->get_error_code(), 'Its own work: a self-review, which needs a note.' );

		$this->tokens( $key, 'dev 1', true ); // read from its subagent transcript (DSP-160)
		$done = $this->call( 'move', array( 'key' => $key, 'to' => 'done' ) );
		$this->assertIsArray( $done, is_wp_error( $done ) ? $done->get_error_message() : '' );
		$this->assertSame( 'done', $done['status'] );
	}

	public function test_a_helper_s_tokens_go_to_its_own_check_in() {
		$key = $this->ready_story();
		$this->call( 'check_out', array( 'key' => $key ), 'dev 1' );
		$this->call( 'check_in', array( 'key' => $key, 'how' => 'pause', 'note' => 'Break.' ), 'dev 1' );
		$used = array( 'key' => $key, 'input' => 1, 'output' => 2, 'cache_read' => 3, 'cache_write' => 4 );
		$this->assertSame( 'dispatch_nothing_to_record', $this->call( 'record_tokens', $used )->get_error_code(), 'The lead has no check-in to fill.' );
		$out = $this->call( 'record_tokens', $used, 'dev 1' );
		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		$this->assertSame( 2, $out['recorded']['output'] );
	}

	/** What the hook sends at a check-in: the stretch's tokens, marked when read from a subagent's own transcript. */
	private function tokens( string $key, string $helper, bool $subagent ): void {
		$out = $this->call( 'record_tokens', array( 'key' => $key, 'input' => 1, 'output' => 2, 'cache_read' => 3, 'cache_write' => 4 ) + ( $subagent ? array( 'subagent' => true ) : array() ), $helper );
		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
	}

	/** A helper's story in Review: checked out and in as done by "dispatch lead / <helper>". */
	private function done_by( string $helper ): string {
		$key = $this->ready_story();
		$this->call( 'check_out', array( 'key' => $key ), $helper );
		$this->assertSame( 'review', $this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Built and tested.' ), $helper )['status'] );
		return $key;
	}

	public function test_a_name_passed_as_agent_that_the_header_overrides_is_refused_with_a_hint() { // DSP-160
		$e = $this->call( 'check_out', array( 'key' => $this->ready_story(), 'agent' => 'mc subagent 1' ) );
		$this->assertWPError( $e, 'A stray agent was recorded as the session.' );
		$this->assertSame( 'dispatch_helper_required', $e->get_error_code() );
		$this->assertStringContainsString( 'passes helper: "mc subagent 1" instead', $e->get_error_message() );
		$this->assertStringContainsString( '"dispatch lead / mc subagent 1"', $e->get_error_message() );
		$this->assertIsArray( $this->call( 'list_projects', array( 'agent' => 'Dispatch  Lead' ) ), 'The session\'s own name, however spaced or cased, is fine.' );
		$this->assertIsArray( $this->call( 'list_projects', array( 'agent' => 'mc subagent 1' ), 'mc 1' ), 'With a helper, agent is ignored as before.' );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertIsArray( $this->call( 'list_projects', array( 'agent' => 'mc subagent 1' ) ), 'No header: agent is the session\'s name (DSP-82).' );
	}

	public function test_the_lead_closing_a_helper_s_story_counts_as_a_review_only_on_subagent_tokens() { // DSP-160
		$key = $this->ready_story();
		$this->call( 'check_out', array( 'key' => $key ), 'mc 1' );
		$this->call( 'check_in', array( 'key' => $key, 'how' => 'pause', 'note' => 'Half way.' ), 'mc 1' );
		$this->tokens( $key, 'mc 1', false ); // a helper's name typed by the session: its tokens came from the session's transcript
		$this->call( 'check_out', array( 'key' => $key ), 'mc 1' );
		$this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Built and tested.' ), 'mc 1' );
		$s = $this->call( 'get_story', array( 'key' => $key ) );
		$this->assertSame( array( 'for' => 'dispatch lead', 'name' => 'mc 1' ), $s['helper'], 'Anyone reading it sees a helper did it, and whose.' );

		$e = $this->call( 'move', array( 'key' => $key, 'to' => 'done' ) );
		$this->assertWPError( $e, 'With no subagent behind it, closing it is a self-review, which needs a note.' );
		$this->assertSame( 'dispatch_note_required', $e->get_error_code() );
		$this->assertStringContainsString( "no tokens of its work were read from a subagent's own transcript", $e->get_error_message() );
		$this->assertWPError( $this->call( 'move', array( 'key' => $key, 'to' => 'done' ), 'mc 2' ), 'A sibling helper too.' );

		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( "/s/$key/" ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$this->assertStringContainsString( '<tr><th>Helper</th><td>Done by helper mc 1, for dispatch lead</td></tr>', ob_get_clean(), 'The story page says it too.' );

		$this->tokens( $key, 'mc 1', true ); // the last stretch, read from its subagent's transcript
		$this->assertSame( 'done', $this->call( 'move', array( 'key' => $key, 'to' => 'done' ) )['status'] );
		$this->assertSame( array( '0', '1' ), array_column( \Dispatch\Db::rows( "SELECT subagent FROM {tokens} WHERE agent = 'dispatch lead / mc 1' ORDER BY id" ), 'subagent' ), 'Its tokens are on its story, the subagent stretch marked.' );
	}

	public function test_a_lead_closing_its_own_through_a_helper_is_still_a_self_review() { // DSP-160
		$key = $this->ready_story();
		$this->call( 'check_out', array( 'key' => $key ) );
		$this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Done.' ) );
		$this->assertSame( 'dispatch_note_required', $this->call( 'move', array( 'key' => $key, 'to' => 'done' ) )->get_error_code() );
		$e = $this->call( 'move', array( 'key' => $key, 'to' => 'done' ), 'reviewer' );
		$this->assertWPError( $e, 'Naming a helper hid a self-review.' );
		$this->assertStringContainsString( 'so this is its own session\'s work', $e->get_error_message() );
		$s = $this->call( 'move', array( 'key' => $key, 'to' => 'done', 'note' => 'Checked the tests.' ), 'reviewer' );
		$this->assertSame( array( 'done', true ), array( $s['status'], $s['self_reviewed'] ) );
	}

	public function test_a_session_checks_in_or_takes_over_what_its_helper_left_paused() { // DSP-239
		$left  = $this->ready_story();
		$taken = $this->ready_story();
		foreach ( array( $left, $taken ) as $key ) {
			$this->call( 'check_out', array( 'key' => $key ), 'haiku builder 8' );
			$this->call( 'check_in', array( 'key' => $key, 'how' => 'pause', 'note' => 'Half way; the subagent ends here.' ), 'haiku builder 8' );
		}

		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'other session';
		$e = $this->call( 'check_in', array( 'key' => $left, 'how' => 'hand_back', 'note' => 'Not mine.' ) );
		$this->assertWPError( $e, 'Another session checked in a helper\'s story.' );
		$this->assertStringContainsString( "can also be checked in or out by its session, dispatch lead. The project's owner can check it in on the website", $e->get_error_message() );

		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch lead';
		$this->assertSame( 'ready', $this->call( 'check_in', array( 'key' => $left, 'how' => 'hand_back', 'note' => 'Its helper is gone; back to Ready.' ) )['status'], 'The session hands back its helper\'s story.' );
		$s = $this->call( 'check_out', array( 'key' => $taken ) );
		$this->assertSame( array( 'active', 'dispatch lead' ), array( $s['status'], $s['claim']['agent'] ), 'The session takes it over.' );
		$this->assertStringContainsString( 'Taken over from its helper dispatch lead / haiku builder 8.', end( $s['timeline'] )['body'] );
	}

	public function test_the_owner_on_the_website_checks_in_a_story_an_agent_left() { // DSP-239
		$key = $this->ready_story();
		$this->call( 'check_out', array( 'key' => $key ), 'haiku builder 9' );
		$this->call( 'check_in', array( 'key' => $key, 'how' => 'pause', 'note' => 'Half way.' ), 'haiku builder 9' );
		$web = new Actor( $this->user, 'web', Actor::FROM_BROWSER );
		$s   = \Dispatch\Service\Workflow::check_in( $web, $key, 'done', 'Finished by hand; the helper is gone.' );
		$this->assertSame( 'review', $s['status'] );
		$member = $this->member( 'someone else' );
		$this->refused( 'claimed', fn() => \Dispatch\Service\Workflow::check_in( new Actor( $member->user_id, 'web', Actor::FROM_BROWSER ), $this->ready_paused(), 'hand_back', 'Not theirs.' ) );
	}

	/** A story a helper checked out and paused. */
	private function ready_paused(): string {
		$key = $this->ready_story();
		$this->call( 'check_out', array( 'key' => $key ), 'haiku builder 10' );
		$this->call( 'check_in', array( 'key' => $key, 'how' => 'pause', 'note' => 'Half way.' ), 'haiku builder 10' );
		return $key;
	}

	public function test_another_session_and_the_owner_close_as_before() { // DSP-160
		$key = $this->done_by( 'mc 1' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch dev 2';
		$this->assertSame( 'done', $this->call( 'move', array( 'key' => $key, 'to' => 'done' ) )['status'], 'Another session needs no subagent tokens.' );
		$key = $this->done_by( 'mc 2' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch lead';
		$this->assertSame( 'done', $this->call( 'move', array( 'key' => $key, 'to' => 'done', 'override' => true, 'note' => 'Omar closes it.' ) )['status'], "The owner's override is unchanged." );
	}
}
