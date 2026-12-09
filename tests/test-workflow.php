<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Claims and moves: every rule in the workflow, and the owner's override.
 */
class Test_Workflow extends Dispatch_TestCase {

	private Actor $owner;
	private Actor $dev1;
	private Actor $dev2;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner( 'web' );
		$this->dev1  = $this->member( 'app dev 1' );
		$this->dev2  = new Actor( $this->dev1->user_id, 'app dev 2' ); // same person's key, another agent
		Projects::create( $this->owner, 'SHOP', 'Web Shop', '', null, true ); // review by another agent on
		for ( $i = 1; $i <= 3; $i++ ) {
			Stories::add( $this->owner, 'SHOP', "Story $i" );
			Estimates::triage( $this->dev1, "SHOP-$i", 'task', 'Done when it works.', '2', 'high', 'Small.', 'SHOP-0' );
		}
		Stories::add( $this->owner, 'SHOP', 'Still in the inbox' ); // SHOP-4
	}

	private function log_work( Actor $a, string $key ): void {
		Entries::write( $a, (int) Stories::row( self::sees_all(), $key )['id'], 'work', 'Did it; checked it.' );
	}

	private function to_review( string $key = 'SHOP-1' ): void {
		Workflow::check_out( $this->dev1, $key );
		$this->log_work( $this->dev1, $key );
		Workflow::move( $this->dev1, $key, 'review' );
	}

	public function test_claiming_a_ready_story_makes_it_active_and_yours() {
		$s = Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->assertSame( 'active', $s['status'] );
		$this->assertSame( 'app dev 1', $s['claim']['agent'] );
		$this->assertNotNull( $s['claim']['since'] );
		$this->assertSame( 'Checked out: Ready to Active.', end( $s['timeline'] )['body'] );
		$this->assertSame( $s, Workflow::check_out( $this->dev1, 'SHOP-1' ), 'Claiming again changed something.' );
	}

	public function test_a_claimed_story_is_refused_to_others_saying_who_holds_it() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$e = $this->refused( 'claimed', fn() => Workflow::check_out( $this->dev2, 'SHOP-1' ) );
		$this->assertMatchesRegularExpression( '/^SHOP-1 is held by app dev 1 \(.+\) since \d{1,2}:\d\d (AM|PM)\./', $e->getMessage() );
	}

	public function test_inbox_stories_must_be_triaged_before_claiming() {
		$this->assertStringContainsString( 'triage it first', $this->refused( 'wrong_status', fn() => Workflow::check_out( $this->dev1, 'SHOP-4' ) )->getMessage() );
	}

	public function test_one_active_story_per_agent() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$e = $this->refused( 'one_claim', fn() => Workflow::check_out( $this->dev1, 'SHOP-2' ) );
		$this->assertStringContainsString( 'already have SHOP-1 checked out', $e->getMessage() );
		$this->assertSame( 'active', Workflow::check_out( $this->dev2, 'SHOP-2' )['status'], 'Another agent on the same key should be free to claim.' );
		$this->to_review_from_active( 'SHOP-1', $this->dev1 );
		$this->assertSame( 'active', Workflow::check_out( $this->dev1, 'SHOP-3' )['status'], 'Once in Review, the agent is free again.' );
	}

	private function to_review_from_active( string $key, Actor $a ): void {
		$this->log_work( $a, $key );
		Workflow::move( $a, $key, 'review' );
	}

	public function test_release_needs_a_note_and_only_the_claimer_can() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->refused( 'note_required', fn() => Workflow::check_in( $this->dev1, 'SHOP-1', 'hand_back', ' ' ) );
		$this->refused( 'claimed', fn() => Workflow::check_in( $this->dev2, 'SHOP-1', 'hand_back', 'Taking over.' ) );
		$s = Workflow::check_in( $this->dev1, 'SHOP-1', 'hand_back', 'Found the timer in ai.c; not fixed yet.' );
		$this->assertSame( 'ready', $s['status'] );
		$this->assertNull( $s['claim'] );
		$this->assertContains( 'Found the timer in ai.c; not fixed yet.', array_column( array_filter( $s['timeline'], fn( $e ) => 'work' === $e['kind'] ), 'body' ), 'The check-in note is kept as a work log.' );
	}

	public function test_review_needs_the_claimer_and_work_logged_since_the_claim() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->assertStringContainsString( 'Log your work on SHOP-1 first', $this->refused( 'no_work_logged', fn() => Workflow::move( $this->dev1, 'SHOP-1', 'review' ) )->getMessage() );
		$this->log_work( $this->dev1, 'SHOP-1' );
		$this->refused( 'claimed', fn() => Workflow::move( $this->dev2, 'SHOP-1', 'review' ) );
		$this->assertSame( 'review', Workflow::move( $this->dev1, 'SHOP-1', 'review' )['status'] );
	}

	public function test_work_logged_before_an_earlier_claim_does_not_count() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->log_work( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'hand_back', 'Handing on.' );
		// The next claim starts later; the old work entry is before it.
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'entries' ) . " SET created_at = %s WHERE kind = 'work'", gmdate( 'Y-m-d H:i:s', time() - 3600 ) ) );
		Workflow::check_out( $this->dev2, 'SHOP-1' );
		$this->refused( 'no_work_logged', fn() => Workflow::move( $this->dev2, 'SHOP-1', 'review' ) );
	}

	public function test_done_by_another_agent_is_a_review() {
		$this->to_review();
		$s = Workflow::move( $this->dev2, 'SHOP-1', 'done', 'Checked: lancemate moves within a second.' );
		$this->assertSame( 'done', $s['status'] );
		$this->assertNotNull( $s['closed_at'] );
		$this->assertSame( 'app dev 1', $s['claim']['agent'], 'Done keeps who did the work.' );
		$last = end( $s['timeline'] );
		$this->assertSame( array( 'review', 'app dev 2' ), array( $last['kind'], $last['agent'] ) );
		$this->assertFalse( $s['self_reviewed'], 'A review by another agent is not a self-review.' );
	}

	public function test_with_review_on_the_agent_may_still_close_its_own_work_with_a_note_and_it_is_marked() {
		$this->to_review();
		$e = $this->refused( 'note_required', fn() => Workflow::move( $this->dev1, 'SHOP-1', 'done' ) );
		$this->assertStringContainsString( 'review by another agent on, so another agent should check it; you may still close it yourself', $e->getMessage() );
		$s = Workflow::move( $this->dev1, 'SHOP-1', 'done', 'Data only: nothing to review.' );
		$this->assertSame( array( 'done', true ), array( $s['status'], $s['self_reviewed'] ) );
		$this->assertStringContainsString( 'review by another agent on, but no second agent checked it. What was checked: Data only', end( $s['timeline'] )['body'] );
	}

	public function test_with_review_off_the_agent_closes_its_own_work_with_a_note_and_it_is_marked() {
		Projects::update( $this->owner, 'SHOP', array( 'review' => false ) );
		$this->to_review();

		$e = $this->refused( 'note_required', fn() => Workflow::move( $this->dev1, 'SHOP-1', 'done' ) );
		$this->assertStringContainsString( 'say what you checked', $e->getMessage() );
		$this->assertSame( 'review', Stories::get( $this->dev1, 'SHOP-1' )['status'], 'A self-review without a note went through.' );

		$s = Workflow::move( $this->dev1, 'SHOP-1', 'done', 'Ran the tests; the lancemate moves within a second.' );
		$this->assertSame( 'done', $s['status'] );
		$this->assertTrue( $s['self_reviewed'] );
		$last = end( $s['timeline'] );
		$this->assertSame( array( 'review', 'app dev 1' ), array( $last['kind'], $last['agent'] ) );
		$this->assertStringStartsWith( 'Self-reviewed by app dev 1: Review to Done.', $last['body'] );
		$this->assertStringContainsString( 'Ran the tests; the lancemate moves within a second.', $last['body'] );

		$marks = array_values( array_filter( History::for_object( 'story', (int) Stories::row( self::sees_all(), 'SHOP-1' )['id'] ), fn( $h ) => 'self_reviewed' === $h['field'] ) );
		$this->assertCount( 1, $marks, 'The history has no self-reviewed mark.' );
		$this->assertSame( array( '1', 'app dev 1', 'Ran the tests; the lancemate moves within a second.' ), array( $marks[0]['new_value'], $marks[0]['agent'], $marks[0]['note'] ) );

		$reopened = Workflow::move( $this->owner, 'SHOP-1', 'ready', 'The lancemate stalls again on c3m4.' );
		$this->assertFalse( $reopened['self_reviewed'], 'A reopened story kept its old self-review.' );
	}

	public function test_review_off_marks_only_self_reviews_and_leaves_other_projects_alone() {
		Projects::create( $this->owner, 'PM', "Price Monitor" ); // a new project: review off
		$this->to_review();
		Projects::update( $this->owner, 'SHOP', array( 'review' => false ) );
		$s = Workflow::move( $this->dev2, 'SHOP-1', 'done', 'Checked by another agent.' );
		$this->assertFalse( $s['self_reviewed'], 'Another agent reviewed it, but it was marked self-reviewed.' );
		$this->assertStringStartsWith( 'Review to Done.', end( $s['timeline'] )['body'] );
	}

	public function test_a_new_project_s_agent_closes_its_own_work_and_it_counts_for_calibration() {
		Projects::create( $this->owner, 'NEW', 'A new project' );
		$this->assertFalse( Projects::get( $this->owner, 'NEW' )['review'] );
		$key = Stories::add( $this->owner, 'NEW', 'Fix it' )['key'];
		\Dispatch\Service\Estimates::triage( $this->owner, $key, 'task', 'Done when fixed.', '3', 'high', 'Small.', 'NEW-0' );
		Workflow::check_out( $this->dev1, $key );
		Entries::log_work( $this->dev1, $key, 'Fixed it.' );
		Workflow::check_in( $this->dev1, $key, 'done', 'Fixed and tested.' );
		$s = Workflow::move( $this->dev1, $key, 'done', 'Ran the tests.' );
		$this->assertSame( array( 'done', true ), array( $s['status'], $s['self_reviewed'] ) );
		$cal = \Dispatch\Service\Calibration::get( $this->owner, 'NEW' );
		$this->assertSame( array( array( $key, null ) ), array_map( fn( $c ) => array( $c['key'], $c['left_out'] ), $cal['stories'] ), 'A self-closed story counts toward calibration.' );
		$this->assertSame( 1, $cal['timed'] );
	}

	/** Moves the running clock back by $seconds, as if this stretch of work had started earlier; with $first, the first claim too. */
	private function rewind( string $key, int $seconds, bool $first = true ): void {
		global $wpdb;
		$also = $first ? ', first_claimed_at = first_claimed_at - INTERVAL %d SECOND' : '';
		$args = $first ? array( $seconds, $seconds ) : array( $seconds );
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'stories' ) . " SET active_since = active_since - INTERVAL %d SECOND$also WHERE id = %d", ...array_merge( $args, array( Stories::row( self::sees_all(), $key )['id'] ) ) ) );
	}

	public function test_working_time_counts_only_time_in_active_and_done_records_start_to_finish() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->rewind( 'SHOP-1', 2 * 3600 );               // two hours of work
		$this->log_work( $this->dev1, 'SHOP-1' );
		Workflow::move( $this->dev1, 'SHOP-1', 'review' );
		$this->assertSame( 120, Stories::get( $this->dev1, 'SHOP-1' )['working_minutes'] );

		// An hour waiting in Review (not working time), then sent back for 30 more minutes of work.
		Db::update( 'stories', array( 'first_claimed_at' => gmdate( 'Y-m-d H:i:s', time() - 3 * 3600 - 1800 ) ), array( 'id' => Stories::row( self::sees_all(), 'SHOP-1' )['id'] ) );
		Workflow::move( $this->dev2, 'SHOP-1', 'active', 'One more case.' ); // sent back: Paused, no clock
		$this->assertNull( Stories::row( self::sees_all(), 'SHOP-1' )['active_since'], 'Sent back, the clock waits for the holder.' );
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->rewind( 'SHOP-1', 1800, false );
		$this->assertSame( 150, Stories::get( $this->dev1, 'SHOP-1' )['working_minutes'], 'A running stretch in Active should count.' );
		$this->log_work( $this->dev1, 'SHOP-1' );
		Workflow::move( $this->dev1, 'SHOP-1', 'review' );

		$s = Workflow::move( $this->dev2, 'SHOP-1', 'done', 'Checked.' );
		$this->assertSame( 150, $s['working_minutes'] );
		$this->assertSame( 210, $s['elapsed_minutes'], 'Start to finish runs from the first claim to Done.' );
	}

	public function test_releasing_stops_the_clock_and_the_first_claim_is_kept() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->rewind( 'SHOP-1', 600 );
		$first = Stories::row( self::sees_all(), 'SHOP-1' )['first_claimed_at'];
		Workflow::check_in( $this->dev1, 'SHOP-1', 'hand_back', 'Handing on.' );
		$row = Stories::row( self::sees_all(), 'SHOP-1' );
		$this->assertNull( $row['active_since'] );
		// The real clock can tick a second between the rewind and the check-in (DSP-111).
		$this->assertContains( (int) $row['active_seconds'], array( 600, 601 ), 'The 600 seconds in Active count, and only them.' );
		Workflow::check_out( $this->dev2, 'SHOP-1' );
		$this->assertSame( $first, Stories::row( self::sees_all(), 'SHOP-1' )['first_claimed_at'] );
	}

	public function test_sending_back_from_review_needs_a_note() {
		$this->to_review();
		$this->refused( 'note_required', fn() => Workflow::move( $this->dev2, 'SHOP-1', 'active' ) );
		$s = Workflow::move( $this->dev2, 'SHOP-1', 'active', 'Still stalls on c3m4.' );
		$this->assertSame( 'paused', $s['status'] );
		$this->assertSame( 'app dev 1', $s['claim']['agent'], 'Sent back, it stays with the claimer.' );
	}

	public function test_blocked_and_wont_do_need_reasons_and_closed_stories_reopen_with_one() {
		$this->refused( 'waits_on_nothing', fn() => Workflow::move( $this->dev1, 'SHOP-1', 'blocked', 'Waits on SHOP-2.' ), 'A reason alone is not enough (DSP-189).' );
		$this->assertSame( 'blocked', Workflow::move( $this->dev1, 'SHOP-1', 'blocked', '', false, array( 'SHOP-2' ) )['status'] );
		$this->assertSame( 'ready', Workflow::move( $this->dev1, 'SHOP-1', 'ready', 'SHOP-2 landed.' )['status'] );

		$this->refused( 'note_required', fn() => Workflow::move( $this->dev1, 'SHOP-2', "won't do" ) );
		$s = Workflow::move( $this->dev1, 'SHOP-2', "Won't do", 'Duplicate of SHOP-1.' );
		$this->assertSame( 'wontdo', $s['status'] );
		$this->assertNotNull( $s['closed_at'] );
		$this->refused( 'note_required', fn() => Workflow::move( $this->dev1, 'SHOP-2', 'ready' ) );
		$s = Workflow::move( $this->dev1, 'SHOP-2', 'ready', 'Not a duplicate after all.' );
		$this->assertNull( $s['closed_at'] );
	}

	public function test_moves_outside_the_workflow_are_refused_with_the_ones_allowed() {
		$this->assertStringContainsString( 'by triage', $this->refused( 'use_triage', fn() => Workflow::move( $this->dev1, 'SHOP-4', 'ready' ) )->getMessage() );
		$this->assertStringContainsString( 'Check SHOP-1 out to work on it', $this->refused( 'use_check_out', fn() => Workflow::move( $this->dev1, 'SHOP-1', 'active' ) )->getMessage() );
		$e = $this->refused( 'bad_move', fn() => Workflow::move( $this->dev1, 'SHOP-1', 'done' ) );
		$this->assertSame( "SHOP-1 can't go from Ready to Done. From Ready it can go to: Blocked, Won't do. (The owner can override this, with a reason.)", $e->getMessage() );
	}

	public function test_only_the_owner_overrides_with_a_reason_and_the_history_marks_it() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->refused( 'forbidden', fn() => Workflow::move( $this->dev2, 'SHOP-1', 'done', 'Trust me.', true ) );
		$this->refused( 'note_required', fn() => Workflow::move( $this->owner, 'SHOP-1', 'done', '', true ) );

		$s = Workflow::move( $this->owner, 'SHOP-1', 'done', 'Fixed by hand on the server.', true );
		$this->assertSame( 'done', $s['status'] );
		$id   = (int) Stories::row( self::sees_all(), 'SHOP-1' )['id'];
		$move = array_values( array_filter( History::for_object( 'story', $id ), fn( $h ) => 'status' === $h['field'] && 'done' === $h['new_value'] ) )[0];
		$this->assertSame( '1', $move['override'] );
		$this->assertSame( 'Fixed by hand on the server.', $move['note'] );
	}
}
