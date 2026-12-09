<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Calibration;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Reviews;
use Dispatch\Service\Stories;
use Dispatch\Service\Tokens;
use Dispatch\Service\Workflow;

/**
 * A story's cost counts its reviews (DSP-119): a review is a stretch an agent opens on a story without taking it,
 * measured beside the dev's work, never required.
 */
class Test_Reviews extends Dispatch_TestCase {

	private Actor $dev;
	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		$this->dev = $this->member( 'app dev 1' );
		foreach ( array( 1, 2, 3 ) as $i ) {
			Stories::add( $this->dev, 'SHOP', "Story $i" );
			Estimates::triage( $this->lead, "SHOP-$i", 1 === $i ? 'bug' : 'task', 'b', '2', 'high', 'Small.', 'SHOP-0' );
		}
		Workflow::check_out( $this->dev, 'SHOP-1' );
	}

	private function used( int $n ): array {
		return array( 'input' => $n, 'output' => 10 * $n, 'cache_read' => 100 * $n, 'cache_write' => 5 * $n );
	}

	/** Moves the open reviews' start two hours back. */
	private function back_date(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'reviews' ) . ' SET opened_at = %s WHERE closed_at IS NULL', gmdate( 'Y-m-d H:i:s', time() - 7200 ) ) );
	}

	private function call( string $tool, array $input ) {
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
	}

	public function test_a_review_opens_on_a_story_another_agent_holds_without_taking_it() {
		$s = Reviews::open( $this->lead, 'SHOP-1' );
		$this->assertSame( array( 'active', 'app dev 1', 'open' ), array( $s['status'], $s['claim']['agent'], $s['reviewing'] ) );
		$story = Stories::get( $this->lead, 'SHOP-1' );
		$this->assertSame( array( 1, 1 ), array( $story['review']['count'], $story['review']['open'] ) );

		$this->refused( 'not_reviewing', fn() => Workflow::check_in( $this->dev, 'SHOP-1', 'review', 'Looks fine.' ) );
		$this->refused( 'note_required', fn() => Workflow::check_in( $this->lead, 'SHOP-1', 'review', ' ' ) );
		$closed = Workflow::check_in( $this->lead, 'SHOP-1', 'review', 'The tests catch it.' );
		$this->assertSame( array( 'active', 'closed', 'SHOP-1' ), array( $closed['status'], $closed['reviewing'], $closed['reviews_closed'][0]['key'] ) );
		$this->assertSame( 0, Stories::get( $this->lead, 'SHOP-1' )['review']['open'] );
		$this->assertSame( 'app dev 1', Stories::get( $this->lead, 'SHOP-1' )['claim']['agent'], 'The dev still holds it.' );
		$this->assertStringContainsString( 'Review: The tests catch it.', Db::value( "SELECT body FROM {entries} WHERE story_id = (SELECT id FROM {stories} WHERE number = 1 AND project_id = (SELECT id FROM {projects} WHERE pkey = 'SHOP')) ORDER BY id DESC LIMIT 1" ) );
	}

	public function test_one_review_at_a_time_and_the_next_work_or_a_move_closes_it() {
		Reviews::open( $this->lead, 'SHOP-1' );
		$second = Reviews::open( $this->lead, 'SHOP-2' );
		$this->assertSame( 'SHOP-1', $second['reviews_closed'][0]['key'], 'Opening another closed the last.' );
		$this->assertSame( array( 0, 1 ), array( Stories::get( $this->lead, 'SHOP-1' )['review']['open'], Stories::get( $this->lead, 'SHOP-2' )['review']['open'] ) );

		Workflow::check_out( $this->lead, 'SHOP-3' );
		$this->assertSame( 0, Stories::get( $this->lead, 'SHOP-2' )['review']['open'], 'Unrelated work does not leak into it.' );

		$other = $this->member( 'app dev 2' );
		Reviews::open( $other, 'SHOP-1' );
		Workflow::check_in( $this->dev, 'SHOP-1', 'done', 'Built.' );
		$this->assertSame( 0, Stories::get( $this->lead, 'SHOP-1' )['review']['open'], 'The story moved: its review closed.' );

		Reviews::open( $other, 'SHOP-2' );
		Workflow::quick_job( $other, 'SHOP', 'A quick fix' );
		$this->assertSame( 0, Stories::get( $this->lead, 'SHOP-2' )['review']['open'], 'A quick job closes it too.' );

		Workflow::check_in( $other, 'SHOP-4', 'pause', 'Later.' );
		Reviews::open( $other, 'SHOP-2' );
		Workflow::check_out( $other, 'SHOP-4' );
		$this->assertSame( 0, Stories::get( $this->lead, 'SHOP-2' )['review']['open'], 'Resuming its own story closes it.' );

		Workflow::check_in( $other, 'SHOP-4', 'pause', 'Later.' );
		Reviews::open( $other, 'SHOP-1' );
		$this->assertSame( 'SHOP-2', \Dispatch\Service\Queue::check_out_next( $other, 'SHOP' )['key'] );
		$this->assertSame( 0, Stories::get( $this->lead, 'SHOP-1' )['review']['open'], 'check_out_next closes it too.' );
	}

	public function test_an_idle_review_stops_counting_thirty_minutes_after_the_reviewer_s_last_activity() {
		Reviews::open( $this->lead, 'SHOP-2' );
		$this->back_date();
		Workflow::check_in( $this->lead, 'SHOP-2', 'review', 'Fine.' ); // the note is the reviewer's activity now
		$this->assertSame( 120, Stories::get( $this->lead, 'SHOP-2' )['review']['minutes'] );

		$other = $this->member( 'app dev 2' ); // nothing of its own on SHOP-3
		Reviews::open( $other, 'SHOP-3' );
		$this->back_date();
		Workflow::check_out( $other, 'SHOP-3' );
		$this->assertSame( 30, Stories::get( $this->lead, 'SHOP-3' )['review']['minutes'], 'Nothing from the reviewer for two hours: 30 minutes count.' );
	}

	public function test_review_tokens_and_time_show_beside_the_dev_s_and_in_the_total() {
		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->lead, 'SHOP-1', $this->used( 2 ), '', false, null, '', null, true ) );
		Workflow::check_in( $this->dev, 'SHOP-1', 'pause', 'Halfway.' );
		Reviews::open( $this->lead, 'SHOP-1' );
		Workflow::check_in( $this->lead, 'SHOP-1', 'review', 'Fine.' );
		$out = Tokens::record( $this->lead, 'SHOP-1', $this->used( 2 ), '', false, null, '', 60, true );
		Tokens::record( $this->dev, 'SHOP-1', $this->used( 1 ) ); // the dev's tokens come after the review's
		$this->assertSame( 2, $out['tokens']['input'] );
		$this->assertSame( array(), Reviews::pending( $this->lead ), 'Its tokens came: nothing left to send.' );
		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->lead, 'SHOP-1', $this->used( 2 ), '', false, null, '', null, true ), 'Once.' );

		$s = Stories::get( $this->dev, 'SHOP-1' );
		$this->assertSame( 1, $s['tokens']['input'], "The dev's tokens stay the dev's." );
		$this->assertSame( 2, $s['review']['tokens']['input'] );
		$this->assertSame( 116 + 232, $s['total']['tokens'] );

		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->dev, 'SHOP-1', $this->used( 1 ) ), "A review's record doesn't open the dev's check-in again." );
	}

	public function test_the_calibration_page_splits_dev_from_review_by_type_and_reviews_never_gate_done() {
		Workflow::check_in( $this->dev, 'SHOP-1', 'done', 'Built.' );
		Tokens::record( $this->dev, 'SHOP-1', $this->used( 10 ) );
		Reviews::open( $this->lead, 'SHOP-1' );
		Workflow::check_in( $this->lead, 'SHOP-1', 'review', 'Fine.' );
		Tokens::record( $this->lead, 'SHOP-1', $this->used( 10 ), '', false, null, '', null, true );
		Workflow::move( $this->lead, 'SHOP-1', 'done', 'Checked.' );
		Workflow::check_out( $this->dev, 'SHOP-2' );
		Workflow::check_in( $this->dev, 'SHOP-2', 'done', 'Built.' );
		$this->assertSame( 'done', Workflow::move( $this->lead, 'SHOP-2', 'done', 'No review needed.' )['status'], 'Never required.' );

		$r = array_column( Calibration::get( $this->lead, 'SHOP' )['reviews'], null, 'type' );
		$this->assertSame( array( 1, 1, 1 ), array( $r['bug']['stories'], $r['bug']['reviewed'], $r['bug']['reviews'] ) );
		$this->assertSame( array( 1, 0, 0 ), array( $r['task']['stories'], $r['task']['reviewed'], $r['task']['reviews'] ) );
		$this->assertSame( $r['bug']['dev_tokens_per_point'], $r['bug']['review_tokens_per_point'] );
		$this->assertSame( 0.5, $r['bug']['review_share'] );
		$this->assertNull( $r['task']['review_share'] );
		$dev = Calibration::get( $this->lead, 'SHOP' )['tokens'];
		$this->assertSame( array( 'app dev 1' ), array_column( $dev['by_agent'], 'agent' ), "The dev figures leave the review's tokens out." );
		$this->assertSame( $r['bug']['dev_tokens_per_point'], array_column( $dev['by_type'], 'per_point', 'type' )['bug'] );
	}

	public function test_a_card_held_while_its_holder_reviews_other_stories_leaves_the_reviews_out_of_its_time() { // DSP-228
		global $wpdb;
		$at = fn( int $ago ) => gmdate( 'Y-m-d H:i:s', time() - $ago );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'stories' ) . " SET active_since = %s WHERE status = 'active'", $at( 3 * 3600 ) ) );
		Reviews::open( $this->dev, 'SHOP-2' ); // the holder reviews another story, its own card still Active
		Workflow::check_in( $this->dev, 'SHOP-2', 'review', 'Fine.' );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'reviews' ) . ' SET opened_at = %s, closed_at = %s', $at( 2 * 3600 ), $at( 3600 ) ) );
		Reviews::open( $this->dev, 'SHOP-3' ); // still open at the check-in: counted up to then
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'reviews' ) . ' SET opened_at = %s WHERE closed_at IS NULL', $at( 1800 ) ) );
		Workflow::check_in( $this->dev, 'SHOP-1', 'pause', 'Stopping.' );
		$secs = (int) Db::value( "SELECT active_seconds FROM {stories} WHERE number = 1 AND project_id = (SELECT id FROM {projects} WHERE pkey = 'SHOP')" );
		$this->assertEqualsWithDelta( 3600 + 1800, $secs, 10, 'Three hours held, less an hour and a half reviewing.' );
		$wall = \Dispatch\Service\WallClock::split( 0, 3 * 3600, array( array( 0, 'active', 'a' ) ), array(), array(), array(), array( 'a' => array( array( 3600, 7200 ) ) ) );
		$this->assertSame( 120, $wall['build_minutes'], 'The wall clock leaves the holder\'s reviews out of its build time too.' );
	}

	public function test_the_tools_open_and_close_a_review() {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$open = $this->call( 'check_out', array( 'key' => 'SHOP-1', 'review' => true ) );
		$this->assertSame( array( 'open', 'app dev 1' ), array( $open['reviewing'], $open['claim']['agent'] ) );
		$closed = $this->call( 'check_in', array( 'key' => 'SHOP-1', 'how' => 'review', 'note' => 'Fine.' ) );
		$this->assertSame( 'closed', $closed['reviewing'] );
		$this->assertSame( 'SHOP-1', $closed['reviews_closed'][0]['key'] );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
	}

	public function test_each_closed_review_is_listed_in_one_answer_only() { // DSP-174
		Reviews::open( $this->lead, 'SHOP-1' );
		$second = Reviews::open( $this->lead, 'SHOP-2' );
		$this->assertSame( array( 'SHOP-1' ), array_column( $second['reviews_closed'], 'key' ), 'Listed in the answer of the call that closed it.' );
		Workflow::check_out( $this->lead, 'SHOP-3' );
		$this->assertSame( array( 'SHOP-2' ), array_column( Reviews::pending( $this->lead ), 'key' ), 'The next answer lists only the one closed since.' );
		$this->assertSame( array(), Reviews::pending_for( $this->lead ), 'No tokens came for either, and neither comes back.' );

		// A reviewer whose tokens never come (auto reviews the hook didn't see opened, or no hook at all): check_in and
		// quick_job answers don't grow with every review it ever closed.
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		for ( $i = 0; $i < 5; $i++ ) {
			Stories::get( $this->lead, 'SHOP-1' );
			Reviews::open( $this->lead, 'SHOP-2' );
		}
		$this->call( 'check_in', array( 'key' => 'SHOP-3', 'how' => 'pause', 'note' => 'Later.' ) );
		$job = $this->call( 'quick_job', array( 'project' => 'SHOP', 'title' => 'A quick fix' ) );
		$this->assertLessThanOrEqual( 1, count( $job['reviews_closed'] ?? array() ), 'Only what closed since the last answer.' );
		$again = $this->call( 'check_in', array( 'key' => $job['key'], 'how' => 'pause', 'note' => 'Later.' ) );
		$this->assertArrayNotHasKey( 'reviews_closed', $again, 'Nothing new closed: nothing listed.' );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
	}

	public function test_reviews_closed_before_the_upgrade_count_as_listed() { // DSP-174
		Reviews::open( $this->lead, 'SHOP-1' );
		Reviews::open( $this->lead, 'SHOP-2' );
		$unlist = fn() => Db::update( 'reviews', array( 'listed_at' => null ), array( 'agent' => 'app lead' ) );
		$unlist();
		Reviews::list_those_before( 47 );
		$this->assertSame( array( 'SHOP-1' ), array_column( Reviews::pending( $this->lead ), 'key' ), 'Already at version 47: nothing changes.' );
		$unlist();
		update_option( \Dispatch\Schema::OPTION, 46 );
		Reviews::list_those_before( 47 );
		update_option( \Dispatch\Schema::OPTION, \Dispatch\Schema::VERSION );
		$this->assertSame( array(), Reviews::pending( $this->lead ), 'Upgrading from before: a backlog isn\'t sent once more in one answer.' );
		Workflow::check_out( $this->lead, 'SHOP-3' );
		$this->assertSame( array( 'SHOP-2' ), array_column( Reviews::pending( $this->lead ), 'key' ), 'One closed after it is listed.' );
	}
}
