<?php
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Docs;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * The briefing: one call to get caught up on a project.
 */
class Test_Briefing extends Dispatch_TestCase {

	private Actor $dev1;
	private Actor $dev2;

	public function set_up() {
		parent::set_up();
		Projects::create( $this->owner(), 'SHOP', 'Web Shop', 'The rebuild of Web Shop.', null, true ); // review by another agent on
		$this->dev1 = $this->member( 'app dev 1' );
		$this->dev2 = new Actor( $this->dev1->user_id, 'app dev 2' );
		for ( $i = 1; $i <= 8; $i++ ) {
			Stories::add( $this->dev1, 'SHOP', "Story $i" );
		}
		for ( $i = 1; $i <= 7; $i++ ) {
			Estimates::triage( $this->dev1, "SHOP-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'SHOP-0' );
		}
	}

	private function work( Actor $who, string $key, string $to ): void {
		Workflow::check_out( $who, $key );
		if ( 'active' !== $to ) {
			Entries::log_work( $who, $key, 'Did it.' );
			Workflow::move( $who, $key, $to, 'blocked' === $to ? 'Waiting on SHOP-7.' : '', false, 'blocked' === $to ? array( 'SHOP-7' ) : array() );
		}
	}

	public function test_a_new_project_says_to_write_the_vision() {
		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertNull( $b['vision'] );
		$this->assertSame( 'The rebuild of Web Shop.', $b['project']['description'] );
		$this->assertSame( array( 'user' => get_userdata( $this->dev1->user_id )->display_name, 'agent' => 'app dev 1' ), $b['you'] );
		$this->assertStringContainsString( 'Next in the queue is SHOP-1', $b['next_step'] );
		$this->assertStringContainsString( 'no vision doc yet', $b['next_step'] );
	}

	public function test_a_new_project_is_told_which_bring_in_steps_are_still_missing() {
		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertSame( array( 'vision', 'rules', 'decisions', 'anchors' ), array_keys( $b['still_to_set_up'] ) );
		$this->assertStringContainsString( 'Step 3 of "Bringing a project in"', $b['still_to_set_up']['rules'] );
		$this->assertStringContainsString( 'Points table until some are done', $b['still_to_set_up']['anchors'], 'With nothing finished, size against the guide.' );
		$this->assertStringContainsString( 'Still to set up: a rules doc, recorded decisions and an anchors doc', $b['next_step'] );
		$this->assertSame( 1, substr_count( $b['next_step'], 'Still to set up' ), 'Said once.' );

		Docs::update( $this->dev1, 'SHOP', 'vision', 'Vision.' );
		Docs::update( $this->dev1, 'SHOP', 'rules', 'Rules.' );
		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertSame( array( 'decisions', 'anchors' ), array_keys( $b['still_to_set_up'] ) );
		$this->assertStringContainsString( 'Still to set up: recorded decisions and an anchors doc', $b['next_step'] );
		$this->assertStringNotContainsString( 'rules doc', $b['next_step'] );

		Notes::add( $this->dev1, 'SHOP', 'Deploys need the owner', 'Only the owner deploys.', array( Notes::DECISION ) );
		$this->work( $this->dev1, 'SHOP-1', 'review' );
		Workflow::move( $this->dev2, 'SHOP-1', 'done' );
		$b = Briefing::get( $this->dev2, 'SHOP' );
		$this->assertSame( array( 'anchors' ), array_keys( $b['still_to_set_up'] ) );
		$this->assertStringNotContainsString( 'Points table', $b['still_to_set_up']['anchors'], 'Finished stories can be the anchors.' );

		Docs::update( $this->dev1, 'SHOP', 'anchors', 'Anchors.' );
		$b = Briefing::get( $this->dev2, 'SHOP' );
		$this->assertArrayNotHasKey( 'still_to_set_up', $b, 'Nothing when the project is set up.' );
		$this->assertStringNotContainsString( 'Still to set up', $b['next_step'] );
	}

	public function test_it_has_the_vision_docs_and_latest_notes() {
		Docs::update( $this->dev1, 'SHOP', 'vision', 'A faithful rebuild that runs on modern Windows.', '', 'Vision' );
		Docs::update( $this->dev1, 'SHOP', 'deploy', 'How to ship.' );
		for ( $i = 1; $i <= 10; $i++ ) {
			Notes::add( $this->dev1, 'SHOP', "Note $i", str_repeat( 'word ', 100 ), 'misc' );
		}
		$b = Briefing::get( $this->dev2, 'SHOP' );
		$this->assertSame( 'A faithful rebuild that runs on modern Windows.', $b['vision']['body'] );
		$this->assertSame( array( 'vision', 'deploy' ), array_column( $b['docs'], 'slug' ) );
		$this->assertArrayNotHasKey( 'body', $b['docs'][0] );
		$this->assertCount( Briefing::NOTES, $b['recent_notes'] );
		$this->assertSame( 'Note 10', $b['recent_notes'][0]['title'] );
		$this->assertLessThanOrEqual( 163, mb_strlen( $b['recent_notes'][0]['excerpt'] ), 'Note bodies are cut short.' );
		$this->assertSame( 'app dev 1', $b['recent_notes'][0]['by'] );
		$this->assertStringNotContainsString( 'vision', $b['next_step'] );
	}

	public function test_it_shows_who_is_on_what_and_what_comes_next() {
		$this->work( $this->dev1, 'SHOP-1', 'review' );
		$this->work( $this->dev2, 'SHOP-2', 'blocked' );
		$this->work( $this->dev2, 'SHOP-3', 'active' );
		Queue::reorder( $this->dev1, 'SHOP', array( 'SHOP-7', 'SHOP-5' ) );

		$b = Briefing::get( $this->dev2, 'SHOP' );
		$this->assertSame( array( 'SHOP-3' ), array_column( $b['active'], 'key' ) );
		$this->assertSame( 'app dev 2', $b['active'][0]['claim']['agent'] );
		$this->assertSame( array( 'SHOP-1' ), array_column( $b['review'], 'key' ) );
		$this->assertSame( array( 'SHOP-2' ), array_column( $b['blocked'], 'key' ) );
		$this->assertSame( array( 'SHOP-3', 'SHOP-2' ), array_column( $b['your_claims'], 'key' ), 'Your claims are yours only.' );
		$this->assertSame( array( 'SHOP-7', 'SHOP-5', 'SHOP-4', 'SHOP-6' ), array_column( $b['next_up'], 'key' ), 'Next up is Ready only, in queue order.' );
		$this->assertSame( 2, $b['next_up'][0]['points'] );
		$this->assertSame( array( 'inbox' => 1, 'ready' => 4, 'active' => 1, 'paused' => 0, 'review' => 1, 'done' => 0, 'blocked' => 1, 'wontdo' => 0 ), $b['project']['counts'], 'Stories only: the standing epic SHOP-0 is not Ready work.' );
		$this->assertStringStartsWith( 'You have SHOP-3 (', $b['next_step'] );
	}

	public function test_the_next_step_follows_the_workflow() {
		$this->work( $this->dev1, 'SHOP-1', 'review' );
		$this->assertStringStartsWith( 'Next in the queue is SHOP-2', Briefing::get( $this->dev1, 'SHOP' )['next_step'], "An author doesn't review their own story." );
		$this->assertStringStartsWith( 'SHOP-1 waits for review', Briefing::get( $this->dev2, 'SHOP' )['next_step'] );

		Workflow::move( $this->dev2, 'SHOP-1', 'done', 'Checked.' );
		for ( $i = 2; $i <= 7; $i++ ) {
			Workflow::move( $this->owner(), "SHOP-$i", 'wontdo', 'Not needed.' );
		}
		$this->assertStringStartsWith( 'Nothing is Ready. 1 story waits in Inbox', Briefing::get( $this->dev2, 'SHOP' )['next_step'] );
	}

	public function test_with_review_off_the_next_step_is_to_review_your_own_work() {
		$this->work( $this->dev1, 'SHOP-1', 'review' );
		$this->work( $this->dev2, 'SHOP-2', 'review' );
		Projects::update( $this->owner(), 'SHOP', array( 'review' => false ) );
		$next = Briefing::get( $this->dev1, 'SHOP' )['next_step'];
		$this->assertStringStartsWith( 'Your SHOP-1 (Story 1) waits in Review. Agents close their own work in this project', $next, 'Your own first, before another agent\'s.' );
		$this->assertStringContainsString( 'with a note saying what you checked', $next );
	}

	public function test_it_flags_what_needs_the_owner_and_a_capable_login_is_needed() {
		global $wpdb;
		$wpdb->update( \Dispatch\Schema::table( 'stories' ), array( 'needs_owner' => 1 ), array( 'id' => Stories::row( self::sees_all(), 'SHOP-4' )['id'] ) );
		$this->assertSame( array( 'SHOP-4' ), array_column( Briefing::get( $this->dev1, 'SHOP' )['needs_owner'], 'key' ) );
		$this->refused( 'forbidden', fn() => Briefing::get( new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' ), 'SHOP' ) );
	}

	public function test_the_anchors_doc_comes_first_among_the_docs() {
		foreach ( array( 'about', 'anchors', 'rules' ) as $slug ) { // 'about' sorts before 'anchors'
			\Dispatch\Service\Docs::update( $this->dev1, 'SHOP', $slug, ucfirst( $slug ), 'Body.' );
		}
		$this->assertSame( array( 'anchors', 'rules', 'about' ), array_column( Briefing::get( $this->dev1, 'SHOP' )['docs'], 'slug' ) );
	}

	public function test_the_rules_come_right_after_the_vision() {
		$this->assertNull( Briefing::get( $this->dev1, 'SHOP' )['rules'], 'No rules doc, nothing to show.' );
		Docs::update( $this->dev1, 'SHOP', 'vision', 'What it is for.' );
		Docs::update( $this->dev1, 'SHOP', 'rules', 'Run the tests before every commit.' );
		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertSame( 'Run the tests before every commit.', $b['rules']['body'] );
		$this->assertArrayNotHasKey( 'rest', $b['rules'] );
		$keys = array_keys( $b );
		$this->assertSame( array_search( 'vision', $keys, true ) + 1, array_search( 'rules', $keys, true ), 'Rules right after the vision.' );

		Docs::update( $this->dev1, 'SHOP', 'rules', str_repeat( 'Never push on a red suite. ', 200 ), 'Longer.' );
		$rules = Briefing::get( $this->dev1, 'SHOP' )['rules'];
		$this->assertLessThanOrEqual( Briefing::RULES_LENGTH + 3, mb_strlen( $rules['body'] ), 'A long rules doc is cut to its start.' );
		$this->assertStringStartsWith( 'Never push on a red suite.', $rules['body'] );
		$this->assertStringContainsString( 'get_doc (slug "rules")', $rules['rest'] );
	}

	/**
	 * The briefing stays under its size (DSP-99): the longest lists lose their last items first, left_out says how
	 * many each lost, and full: true gives it all. The agent's own claims are never cut.
	 */
	public function test_a_big_briefing_is_capped_and_says_what_it_left_out() {
		for ( $i = 9; $i <= 60; $i++ ) {
			Stories::add( $this->dev1, 'SHOP', "A story with a long enough title to take some room in the briefing, number $i" );
			Estimates::triage( $this->dev1, "SHOP-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'SHOP-0' );
		}
		for ( $i = 9; $i <= 40; $i++ ) {
			$this->work( $this->dev2, "SHOP-$i", 'review' );
		}
		$this->work( $this->dev1, 'SHOP-1', 'active' );

		$full = Briefing::get( $this->dev1, 'SHOP', true );
		$this->assertGreaterThan( Briefing::MAX_BYTES, strlen( wp_json_encode( $full ) ), 'The test needs a briefing over the cap.' );
		$this->assertArrayNotHasKey( 'left_out', $full );

		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertLessThanOrEqual( Briefing::MAX_BYTES, strlen( wp_json_encode( $b ) ) );
		$this->assertArrayHasKey( 'left_out', $b );
		$this->assertGreaterThan( 0, $b['left_out']['counts']['review'], 'The longest list should be cut first.' );
		foreach ( $b['left_out']['counts'] as $list => $n ) {
			$this->assertSame( count( $full[ $list ] ) - $n, count( $b[ $list ] ), "left_out should count what $list lost." );
		}
		$this->assertStringContainsString( 'full: true', $b['left_out']['note'] );
		$this->assertSame( $full['your_claims'], $b['your_claims'], 'Your own claims are never cut.' );
		$this->assertSame( $full['next_step'], $b['next_step'] );
	}

	/**
	 * What to do next is the briefing's main job (DSP-103): notes and decisions go first, then the other lists, then a
	 * long vision or rules doc is cut to its start, and next_up keeps at least NEXT_UP_KEPT items.
	 */
	public function test_the_cap_cuts_the_what_next_list_last() {
		Docs::update( $this->dev1, 'SHOP', 'vision', str_repeat( 'Where the project is going, and why it matters. ', 170 ) );
		Docs::update( $this->dev1, 'SHOP', 'rules', str_repeat( 'How the project is worked, one rule at a time. ', 55 ) );
		for ( $i = 1; $i <= 8; $i++ ) {
			Notes::add( $this->dev1, 'SHOP', "A note worth knowing, number $i", str_repeat( 'What was learned. ', 20 ) );
			Notes::add( $this->dev1, 'SHOP', "A decision, number $i", str_repeat( 'What was decided and why. ', 20 ), array( Notes::DECISION ) );
		}
		for ( $i = 1; $i <= 4; $i++ ) {
			$this->work( $this->dev2, "SHOP-$i", 'review' );
		}

		$full = Briefing::get( $this->dev1, 'SHOP', true );
		$this->assertGreaterThan( Briefing::MAX_BYTES, strlen( wp_json_encode( $full ) ), 'The test needs a briefing over the cap.' );
		$this->assertGreaterThanOrEqual( Briefing::NEXT_UP_KEPT, count( $full['next_up'] ) );
		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertLessThanOrEqual( Briefing::MAX_BYTES, strlen( wp_json_encode( $b ) ) );
		$this->assertSame( $full['next_up'], $b['next_up'], 'next_up lost items while other parts could still be cut.' );
		$this->assertSame( array(), $b['recent_notes'], 'Notes go first.' );
		$this->assertSame( array(), $b['decisions'], 'Decisions go first.' );
		$this->assertSame( array( 'vision' ), $b['left_out']['shortened'], 'Only as much is cut as it takes.' );
		$this->assertLessThanOrEqual( Briefing::DOC_START + 3, mb_strlen( $b['vision']['body'] ) );
		$this->assertStringContainsString( 'get_doc (slug "vision")', $b['vision']['rest'] );
		$this->assertSame( $full['rules'], $b['rules'] );
	}

	public function test_a_long_doc_is_kept_whole_when_the_lists_make_room() {
		Docs::update( $this->dev1, 'SHOP', 'vision', str_repeat( 'Where the project is going. ', 180 ) );
		for ( $i = 1; $i <= 8; $i++ ) {
			Notes::add( $this->dev1, 'SHOP', "A note worth knowing, number $i", str_repeat( 'What was learned. ', 40 ) );
			Notes::add( $this->dev1, 'SHOP', "A decision, number $i", str_repeat( 'What was decided and why. ', 20 ), array( Notes::DECISION ) );
		}
		$full = Briefing::get( $this->dev1, 'SHOP', true );
		$this->assertGreaterThan( Briefing::MAX_BYTES, strlen( wp_json_encode( $full ) ), 'The test needs a briefing over the cap.' );
		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertSame( $full['vision'], $b['vision'], 'The vision was cut while notes could still go.' );
		$this->assertArrayNotHasKey( 'shortened', $b['left_out'] );
		$this->assertGreaterThan( 0, $b['left_out']['counts']['recent_notes'] );
		$this->assertSame( $full['next_up'], $b['next_up'] );
	}

	public function test_next_up_keeps_its_first_items_even_over_the_cap() {
		$lead = new Actor( $this->owner()->user_id, 'app lead' );
		for ( $i = 9; $i <= 60; $i++ ) {
			Stories::add( $this->dev1, 'SHOP', "A story with a long enough title to take some room in the briefing, number $i" );
			Estimates::triage( $this->dev1, "SHOP-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'SHOP-0' );
			Workflow::assign( $lead, "SHOP-$i", 'app dev 1', 'Yours.' ); // assigned_to_you is never cut
		}
		$b = Briefing::get( $this->dev1, 'SHOP' );
		$this->assertGreaterThan( Briefing::MAX_BYTES, strlen( wp_json_encode( $b ) ), 'The test needs a briefing that cannot fit.' );
		$this->assertCount( Briefing::NEXT_UP_KEPT, $b['next_up'] );
		$this->assertSame( Briefing::NEXT_UP - Briefing::NEXT_UP_KEPT, $b['left_out']['counts']['next_up'] );
	}
}
