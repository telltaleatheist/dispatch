<?php
use Dispatch\Actor;
use Dispatch\Abilities;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Checking out and in (owner, 2026-11-30): only the time a story is checked out counts as working time, so the
 * measured time the forecasts rest on stays clean.
 */
class Test_Check_In_Out extends Dispatch_TestCase {

	private Actor $owner;
	private Actor $dev1;
	private Actor $dev2;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner( 'web' );
		$this->dev1  = $this->member( 'app dev 1' );
		$this->dev2  = new Actor( $this->dev1->user_id, 'app dev 2' );
		Projects::create( $this->owner, 'SHOP', 'Web Shop' );
		foreach ( array( 1, 2, 3 ) as $i ) {
			Stories::add( $this->owner, 'SHOP', "Story $i" );
			Estimates::triage( $this->dev1, "SHOP-$i", 'task', 'Done when it works.', '2', 'high', 'Small.', 'SHOP-0' );
		}
	}

	private function row( string $key ): array {
		return Stories::row( self::sees_all(), $key );
	}

	/** Shifts a story's clock and last activity back by $seconds. */
	private function age( string $key, int $clock, int $activity ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'stories' ) . ' SET active_since = active_since - INTERVAL %d SECOND, last_activity_at = last_activity_at - INTERVAL %d SECOND WHERE id = %d', $clock, $activity, $this->row( $key )['id'] ) );
	}

	public function test_pause_keeps_it_yours_with_the_clock_stopped_and_check_out_resumes() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->age( 'SHOP-1', 3600, 0 );
		$s = Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'Waiting on the owner about the save format.' );
		$this->assertSame( array( 'paused', 'app dev 1' ), array( $s['status'], $s['claim']['agent'] ) );
		$this->assertNull( $this->row( 'SHOP-1' )['active_since'], 'Paused, the clock should stop.' );
		$this->assertSame( 60, $s['working_minutes'] );

		$this->assertSame( 'active', Workflow::check_out( $this->dev1, 'SHOP-2' )['status'], 'A paused story should not count against one at a time.' );
		$this->refused( 'claimed', fn() => Workflow::check_out( $this->dev2, 'SHOP-1' ) );
		$this->refused( 'one_claim', fn() => Workflow::check_out( $this->dev1, 'SHOP-1' ), 'Resuming should still mean one checked out at a time.' );
		Workflow::check_in( $this->dev1, 'SHOP-2', 'pause', 'Later.' );
		$s = Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->assertSame( 'active', $s['status'] );
		$this->assertSame( 'Checked out again: Paused to Active.', end( $s['timeline'] )['body'] );
	}

	public function test_done_goes_to_review_with_the_note_as_its_work_log() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$s = Workflow::check_in( $this->dev1, 'SHOP-1', 'done', 'Fixed the timer; the c3m4 save loads.' );
		$this->assertSame( 'review', $s['status'] );
		$this->assertSame( array( 'work', 'status' ), array_slice( array_column( $s['timeline'], 'kind' ), -2 ) );
		$this->refused( 'not_checked_out', fn() => Workflow::check_in( $this->dev1, 'SHOP-2', 'done', 'Never started.' ) );
	}

	public function test_check_in_needs_a_note_a_kind_and_the_holder() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->refused( 'note_required', fn() => Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', '  ' ) );
		$this->assertStringContainsString( 'hand_back', $this->refused( 'invalid', fn() => Workflow::check_in( $this->dev1, 'SHOP-1', 'later', 'n' ) )->getMessage() );
		$this->refused( 'claimed', fn() => Workflow::check_in( $this->dev2, 'SHOP-1', 'pause', 'n' ) );
		$this->refused( 'not_checked_out', fn() => Workflow::check_in( $this->dev1, 'SHOP-3', 'pause', 'n' ) );
		$s = Workflow::check_in( $this->owner, 'SHOP-1', 'hand back', 'The agent went away.', true );
		$this->assertSame( array( 'ready', null ), array( $s['status'], $s['claim'] ) );
	}

	public function test_hand_back_from_paused_frees_it_for_anyone() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'Stopping for the night.' );
		$s = Workflow::check_in( $this->dev1, 'SHOP-1', 'hand_back', 'Dropping to one dev: the cause is in ai.c, not fixed.' );
		$this->assertSame( 'ready', $s['status'] );
		$this->assertSame( 'app dev 2', Workflow::check_out( $this->dev2, 'SHOP-1' )['claim']['agent'] );
	}

	public function test_a_quiet_story_pauses_itself_counting_time_only_to_the_last_activity() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->age( 'SHOP-1', 6 * 3600, 5 * 3600 ); // checked out 6 hours ago, last active 5 hours ago
		Workflow::check_out( $this->dev2, 'SHOP-2' );
		$this->age( 'SHOP-2', 3 * 3600, 3 * 3600 ); // quiet for 3 hours: not yet

		$this->assertSame( 1, Workflow::pause_stale() );
		$s = Stories::get( $this->dev1, 'SHOP-1' );
		$this->assertSame( array( 'paused', true, 60 ), array( $s['status'], $s['time_uncertain'], $s['working_minutes'] ) );
		$this->assertStringStartsWith( 'Paused automatically: no activity since', end( $s['timeline'] )['body'] );
		$this->assertSame( 'active', $this->row( 'SHOP-2' )['status'] );
		$this->assertSame( array( 'SHOP-1' ), array_column( Briefing::get( $this->dev1, 'SHOP' )['uncertain_time'], 'key' ) );
		$this->assertStringContainsString( 'paused automatically', Briefing::get( $this->dev1, 'SHOP' )['next_step'] );
		$this->assertSame( 0, Workflow::pause_stale(), 'Pausing twice.' );
	}

	public function test_sent_back_from_review_waits_for_the_holder() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'done', 'Done.' );
		$s = Workflow::move( $this->dev2, 'SHOP-1', 'active', 'The c3m5 save still fails.' );
		$this->assertSame( array( 'paused', 'app dev 1' ), array( $s['status'], $s['claim']['agent'] ) );
		$this->assertStringStartsWith( 'Sent back: Review to Paused, until app dev 1 checks it out again.', end( $s['timeline'] )['body'] );
		$this->assertSame( 'active', Workflow::check_out( $this->dev1, 'SHOP-1' )['status'] );
	}

	public function test_blocked_resumes_by_check_out_for_its_holder_only() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::move( $this->dev1, 'SHOP-1', 'blocked', 'Waits on SHOP-2.', false, array( 'SHOP-2' ) );
		$this->refused( 'claimed', fn() => Workflow::check_out( $this->dev2, 'SHOP-1' ) );
		$this->assertSame( 'active', Workflow::check_out( $this->dev1, 'SHOP-1' )['status'] );

		Workflow::move( $this->dev1, 'SHOP-2', 'blocked', 'Waits on SHOP-3.', false, array( 'SHOP-3' ) ); // blocked before anyone took it
		$this->assertStringContainsString( 'not held by anyone', $this->refused( 'claimed', fn() => Workflow::check_out( $this->dev2, 'SHOP-2' ) )->getMessage() );
	}

	public function test_points_stay_once_work_has_started() {
		Estimates::estimate( $this->dev1, 'SHOP-1', '3', 'medium', 'Bigger than it looked.' );
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'hand_back', 'Not mine after all.' );
		$e = $this->refused( 'started', fn() => Estimates::estimate( $this->dev1, 'SHOP-1', '8', 'low', 'Much bigger.' ) );
		$this->assertStringContainsString( 'its points stay as they were', $e->getMessage() );
		$this->assertSame( 3, Stories::get( $this->dev1, 'SHOP-1' )['points'] );
	}

	public function test_the_tools() {
		$names = array_keys( Abilities::tools() );
		foreach ( array( 'check_out', 'check_in' ) as $n ) {
			$this->assertContains( $n, $names );
		}
		foreach ( array( 'claim', 'release', 'claim_next', 'check_out_next' ) as $n ) {
			$this->assertNotContains( $n, $names );
		}
		$this->assertSame( array( 'done', 'pause', 'hand_back', 'review' ), wp_get_ability( Abilities::ability_name( 'check_in' ) )->get_input_schema()['properties']['how']['enum'] );
	}

	public function test_done_outside_dispatch_closes_with_no_time() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->refused( 'forbidden', fn() => Workflow::complete_untimed( $this->dev1, 'SHOP-2', 'Merged before Dispatch.' ) );
		$this->refused( 'note_required', fn() => Workflow::complete_untimed( $this->owner, 'SHOP-2', ' ' ) );
		$s = Workflow::complete_untimed( $this->owner, 'SHOP-1', 'Merged in the trial repo on Nov 28; the campaign test passed.' );
		$this->assertSame( array( 'done', true, null, null, null ), array( $s['status'], $s['untimed'], $s['working_minutes'], $s['elapsed_minutes'], $s['claim'] ) );
		$this->assertStringStartsWith( 'Done outside Dispatch: Active to Done.', end( $s['timeline'] )['body'] );
		$this->refused( 'wrong_status', fn() => Workflow::complete_untimed( $this->owner, 'SHOP-1', 'Again.' ) );
		$this->assertSame( 'active', Workflow::check_out( $this->dev1, 'SHOP-2' )['status'], 'The closed story no longer counts as checked out.' );
	}
}
