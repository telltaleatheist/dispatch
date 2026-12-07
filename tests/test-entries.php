<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Work logs and comments: the timeline, actuals adding up, and the claim kept fresh.
 */
class Test_Entries extends Dispatch_TestCase {

	private Actor $owner;
	private Actor $dev1;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner();
		$this->dev1  = $this->member( 'app dev 1' );
		Projects::create( $this->owner, 'SHOP', 'Web Shop' );
		Stories::add( $this->owner, 'SHOP', 'Lancemate stands still' );
		Estimates::triage( $this->dev1, 'SHOP-1', 'bug', 'Done when it moves.', '3', 'medium', 'One timer.' );
	}

	public function test_work_goes_on_the_timeline_and_unlocks_review() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$s = Entries::log_work( $this->dev1, 'SHOP-1', "Found the stall in ai_timer().\nChecked: c3m2 twice, lancemate moves at once." );
		$last = end( $s['timeline'] );
		$this->assertSame( array( 'work', 'app dev 1' ), array( $last['kind'], $last['agent'] ) );
		$this->assertStringContainsString( 'ai_timer', $last['body'] );
		$this->assertSame( 'review', Workflow::move( $this->dev1, 'SHOP-1', 'review' )['status'] );
	}

	public function test_work_logs_take_no_reported_numbers() {
		$this->assertArrayNotHasKey( 'actual_tokens', Entries::log_work( $this->dev1, 'SHOP-1', 'First go.' ) );
		$this->assertArrayNotHasKey( 'tokens', wp_get_ability( \Dispatch\Abilities::ability_name( 'log_work' ) )->get_input_schema()['properties'], 'Tokens are measured, never reported.' );
	}

	public function test_logging_keeps_the_claimers_claim_fresh_but_not_someone_elses() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$old = gmdate( 'Y-m-d H:i:s', time() - 7200 );
		Db::update( 'stories', array( 'last_activity_at' => $old ), array( 'number' => 1 ) );

		Entries::comment( new Actor( $this->dev1->user_id, 'app dev 2' ), 'SHOP-1', 'Looks like the lance-order timer.' );
		$this->assertSame( $old, Stories::row( self::sees_all(), 'SHOP-1' )['last_activity_at'], "Another agent's comment refreshed the claim." );

		Entries::log_work( $this->dev1, 'SHOP-1', 'Still on it.' );
		$this->assertGreaterThan( $old, Stories::row( self::sees_all(), 'SHOP-1' )['last_activity_at'] );
	}

	public function test_empty_words_are_refused_and_closed_stories_take_comments_not_work() {
		$this->refused( 'invalid', fn() => Entries::log_work( $this->dev1, 'SHOP-1', '  ' ) );
		$this->refused( 'invalid', fn() => Entries::comment( $this->dev1, 'SHOP-1', '' ) );
		Workflow::move( $this->owner, 'SHOP-1', 'wontdo', 'Not a bug.' );
		$this->assertStringContainsString( 'Reopen it', $this->refused( 'wrong_status', fn() => Entries::log_work( $this->dev1, 'SHOP-1', 'More.' ) )->getMessage() );
		$timeline = Entries::comment( $this->dev1, 'SHOP-1', 'Agreed.' )['timeline'];
		$this->assertSame( 'comment', end( $timeline )['kind'] );
	}
}
