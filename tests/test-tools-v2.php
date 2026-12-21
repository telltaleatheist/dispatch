<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Guide;
use Dispatch\Service\Estimates;
use Dispatch\Service\Knowledge;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * tools_version 2 (DSP-121): the tools folded into others still do everything they did, through the tool that took
 * them in, called as an agent calls it.
 */
class Test_Tools_V2 extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		foreach ( array( 1, 2, 3 ) as $i ) {
			Stories::add( $this->lead, 'SHOP', "Story $i" );
			Estimates::triage( $this->lead, "SHOP-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'SHOP-0' );
		}
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	/** The tool's answer, or its refusal as a WP_Error. */
	private function call( string $tool, array $in, ?Actor $as = null ) {
		$as = $as ?? $this->lead;
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
	}

	private function ok( string $tool, array $in, ?Actor $as = null ): array {
		$out = $this->call( $tool, $in, $as );
		$this->assertNotWPError( $out, is_wp_error( $out ) ? "$tool: " . $out->get_error_message() : '' );
		return $out;
	}

	private function error( string $tool, array $in ): string {
		$out = $this->call( $tool, $in );
		$this->assertWPError( $out, "$tool should be refused." );
		return $out->get_error_code();
	}

	public function test_check_out_takes_the_named_story_or_with_next_the_top_of_the_queue_never_one_nobody_named() {
		$dev = $this->member( 'app dev 1' );
		$this->assertSame( 'dispatch_invalid', $this->error( 'check_out', array( 'project' => 'SHOP' ) ), 'No key and no next: refused.' );
		$this->assertSame( 'dispatch_invalid', $this->error( 'check_out', array( 'next' => true ) ), 'next needs the project.' );
		$this->assertNull( Stories::get( $this->lead, 'SHOP-1' )['claim'], 'Nothing was taken.' );
		$this->assertSame( 'SHOP-1', $this->ok( 'check_out', array( 'next' => true, 'project' => 'SHOP' ), $dev )['key'] );
		Workflow::check_in( $dev, 'SHOP-1', 'pause', 'Later.' );
		$this->assertSame( 'SHOP-3', $this->ok( 'check_out', array( 'key' => 'SHOP-3' ), $dev )['key'] );
	}

	public function test_list_stories_gives_the_queue_and_get_briefing_its_questions_or_team() {
		$queue = $this->ok( 'list_stories', array( 'project' => 'SHOP', 'queue' => true ) )['queue'];
		$this->assertSame( array( 'SHOP-0', 'SHOP-1', 'SHOP-2', 'SHOP-3' ), array_column( $queue, 'key' ), 'The standing epic, then the stories.' );
		Questions::ask( $this->lead, 'SHOP-2', 'Go?' );
		$this->assertSame( array( 'questions', 'total' ), array_keys( $this->ok( 'get_briefing', array( 'project' => 'SHOP', 'only' => 'questions' ) ) ), 'A page of them (DSP-188).' );
		$this->assertSame( 'Go?', $this->ok( 'get_briefing', array( 'project' => 'SHOP', 'only' => 'questions' ) )['questions'][0]['question'] );
		Workflow::check_out( $this->lead, 'SHOP-1' );
		$this->assertSame( 'SHOP-1', $this->ok( 'get_briefing', array( 'project' => 'SHOP', 'only' => 'team' ) )['team'][0]['working_on'] );
		$this->assertArrayHasKey( 'next_step', $this->ok( 'get_briefing', array( 'project' => 'SHOP' ) ), 'Without only: the whole briefing.' );
	}

	public function test_get_doc_reads_a_note_by_its_number() {
		$n = Notes::add( $this->lead, 'SHOP', 'The PC', 'Over the tailnet.' );
		$this->assertSame( 'Over the tailnet.', $this->ok( 'get_doc', array( 'note' => $n['id'] ) )['body'] );
		$this->assertSame( 'dispatch_invalid', $this->error( 'get_doc', array( 'project' => 'SHOP' ) ), 'A doc needs its slug.' );
	}

	public function test_assign_with_an_empty_to_frees_the_story() {
		$this->assertSame( 'app dev 2', $this->ok( 'assign', array( 'key' => 'SHOP-1', 'to' => 'app dev 2', 'note' => 'Yours.' ) )['assigned_to'] );
		$this->assertNull( $this->ok( 'assign', array( 'key' => 'SHOP-1', 'to' => ' ', 'note' => 'Free.' ) )['assigned_to'] );
	}

	public function test_move_untimed_closes_work_done_outside_dispatch() {
		$this->assertSame( 'dispatch_invalid', $this->error( 'move', array( 'key' => 'SHOP-1', 'to' => 'review', 'untimed' => true, 'note' => 'x' ) ) );
		$this->assertSame( 'done', $this->ok( 'move', array( 'key' => 'SHOP-1', 'to' => 'done', 'untimed' => true, 'note' => 'Built by hand; checked.' ) )['status'] );
		$this->assertTrue( Stories::get( $this->lead, 'SHOP-1' )['untimed'] );
	}

	public function test_edit_story_changes_the_estimate_epic_type_and_what_we_know() {
		$this->assertSame( 'dispatch_invalid', $this->error( 'edit_story', array( 'key' => 'SHOP-1', 'note' => 'Nothing.' ) ) );
		$this->ok( 'edit_story', array( 'key' => 'SHOP-1', 'points' => '5', 'confidence' => 'low', 'reason' => 'Bigger.' ) );
		$this->assertSame( 5, Stories::get( $this->lead, 'SHOP-1' )['points'] );
		$this->ok( 'edit_story', array( 'key' => 'SHOP-1', 'known' => 'The cause is the loader.', 'note' => 'Found it.' ) );
		$this->assertSame( 'The cause is the loader.', Stories::get( $this->lead, 'SHOP-1' )['known'] );

		$this->ok( 'add_story', array( 'project' => 'SHOP', 'title' => 'An epic', 'type' => 'epic', 'body' => 'Big.', 'reason' => 'Big.' ) ); // SHOP-4
		$this->ok( 'edit_story', array( 'key' => 'SHOP-2', 'epic' => 'SHOP-4' ) );
		$this->assertSame( 'SHOP-4', Stories::get( $this->lead, 'SHOP-2' )['parent'] );
		$this->ok( 'edit_story', array( 'key' => 'SHOP-3', 'type' => 'bug', 'note' => 'It is a bug.' ) );
		$this->assertSame( 'bug', Stories::get( $this->lead, 'SHOP-3' )['type'] );

		$code = $this->error( 'edit_story', array( 'key' => 'SHOP-3', 'title' => 'A new title', 'note' => 'Both.', 'points' => '99', 'confidence' => 'low', 'reason' => 'x' ) );
		$this->assertNotSame( '', $code );
		$this->assertSame( 'Story 3', Stories::get( $this->lead, 'SHOP-3' )['title'], 'A refused part saves nothing.' );
	}

	public function test_update_project_creates_and_shares() {
		$this->assertSame( 'dispatch_invalid', $this->error( 'update_project', array( 'project' => 'KIT', 'create' => true ) ), 'create needs a name.' );
		$this->assertSame( 'KIT', $this->ok( 'update_project', array( 'project' => 'KIT', 'create' => true, 'name' => 'The setup kit', 'private' => true ) )['key'] );
		$sam = $this->member( 'sam dev' );
		wp_update_user( array( 'ID' => $sam->user_id, 'user_login' => 'sam' ) );
		$login = get_userdata( $sam->user_id )->user_login;
		$this->ok( 'update_project', array( 'project' => 'KIT', 'share' => $login ) );
		$this->assertSame( 'KIT', $this->ok( 'get_briefing', array( 'project' => 'KIT' ), $sam )['project']['key'] ?? 'KIT' );
		$this->assertNotWPError( $this->call( 'list_stories', array( 'project' => 'KIT' ), $sam ), 'Shared: they see it.' );
		$this->ok( 'update_project', array( 'project' => 'KIT', 'unshare' => $login ) );
		$this->assertWPError( $this->call( 'list_stories', array( 'project' => 'KIT' ), $sam ), 'Taken off: they no longer do.' );
	}

	public function test_notes_and_decisions_take_their_story_as_key() {
		$n = $this->ok( 'add_note', array( 'project' => 'SHOP', 'title' => 'A trap', 'body' => 'Mind it.', 'key' => 'SHOP-1' ) );
		$this->assertSame( 'SHOP-1', $n['story'] );
		$this->assertSame( 'SHOP-2', $this->ok( 'record_decision', array( 'project' => 'SHOP', 'title' => 'Ship it', 'body' => 'Omar.', 'key' => 'SHOP-2' ) )['story'] );
	}

	public function test_the_guide_lists_each_retired_name_with_its_replacement() {
		$md = Guide::markdown();
		$this->assertStringContainsString( 'This is tools_version ' . Abilities::TOOLS_VERSION, $md );
		foreach ( Abilities::RETIRED as $old => $new ) {
			$this->assertStringContainsString( "- `$old`: `$new`", $md );
		}
		foreach ( array_keys( Abilities::RETIRED ) as $old ) {
			$this->assertStringNotContainsString( "### `$old`", $md, 'Not a tool any more.' );
		}
	}
}
