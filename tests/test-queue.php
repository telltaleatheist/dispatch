<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * The queue: what comes next. New stories join the end, reorder moves them, check_out_next takes the top Ready one.
 */
class Test_Queue extends Dispatch_TestCase {

	private Actor $owner;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner( 'battletech lead' );
		$this->dev   = $this->member( 'bt dev 1' );
		Projects::create( $this->owner, 'MW3', 'MechWarrior 3' );
		Projects::create( $this->owner, 'PM', "Pirate's Moon" );
		for ( $i = 1; $i <= 5; $i++ ) {
			Stories::add( $this->owner, 'MW3', "Story $i" );
		}
	}

	private function ready( string ...$keys ): void {
		foreach ( $keys as $k ) {
			Estimates::triage( $this->owner, $k, 'task', 'Done when done.', '2', 'high', 'Small.', 'MW3-0' );
		}
	}

	private function keys(): array {
		return array_column( Queue::queue( $this->dev, 'MW3' ), 'key' );
	}

	public function test_new_stories_join_the_end_of_the_queue() {
		// MW3-0, the standing epic made with the project, is first.
		$this->assertSame( array( 1, 2, 3, 4, 5, 6 ), array_column( Queue::queue( $this->dev, 'MW3' ), 'order' ) );
		$this->assertSame( 7, Stories::add( $this->dev, 'MW3', 'Story 6' )['order'] );
		$this->assertSame( 2, Stories::add( $this->dev, 'PM', 'First in PM' )['order'], 'Each project has its own queue (PM-0 is first).' );
	}

	public function test_reorder_puts_the_listed_stories_first_and_keeps_the_rest_in_order() {
		$q = Queue::reorder( $this->dev, 'MW3', array( 'MW3-4', 'mw3-2' ) );
		$this->assertSame( array( 'MW3-4', 'MW3-2', 'MW3-0', 'MW3-1', 'MW3-3', 'MW3-5' ), array_column( $q, 'key' ) );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6 ), array_column( $q, 'order' ) );
	}

	public function test_reorder_can_place_stories_further_down() {
		Queue::reorder( $this->dev, 'MW3', array( 'MW3-1' ), 4 );
		$this->assertSame( array( 'MW3-0', 'MW3-2', 'MW3-3', 'MW3-1', 'MW3-4', 'MW3-5' ), $this->keys() );
		Queue::reorder( $this->dev, 'MW3', array( 'MW3-2' ), 99 );
		$keys = $this->keys();
		$this->assertSame( 'MW3-2', end( $keys ) );
	}

	public function test_reorder_writes_history_for_what_moved() {
		Queue::reorder( $this->dev, 'MW3', array( 'MW3-3' ) );
		$h = array_values( array_filter( History::for_object( 'story', (int) Stories::row( self::sees_all(), 'MW3-3' )['id'] ), fn( $r ) => 'order' === $r['field'] ) );
		$this->assertSame( array( '4', '1', 'bt dev 1' ), array( $h[0]['old_value'], $h[0]['new_value'], $h[0]['agent'] ) );
	}

	public function test_reorder_refuses_what_it_cannot_place() {
		Stories::add( $this->owner, 'PM', 'Elsewhere' );
		$this->ready( 'MW3-5' );
		Workflow::move( $this->owner, 'MW3-5', 'wontdo', 'Dropped.' );
		$this->assertSame( 'PM-1 is in PM, not MW3.', $this->refused( 'invalid', fn() => Queue::reorder( $this->dev, 'MW3', array( 'PM-1' ) ) )->getMessage() );
		$this->assertStringContainsString( 'is closed', $this->refused( 'invalid', fn() => Queue::reorder( $this->dev, 'MW3', array( 'MW3-5' ) ) )->getMessage() );
		$this->assertStringContainsString( 'twice', $this->refused( 'invalid', fn() => Queue::reorder( $this->dev, 'MW3', array( 'MW3-1', 'MW3-1' ) ) )->getMessage() );
		$this->refused( 'not_found', fn() => Queue::reorder( $this->dev, 'MW3', array( 'MW3-99' ) ) );
		$this->refused( 'invalid', fn() => Queue::reorder( $this->dev, 'MW3', array() ) );
		$this->assertSame( array( 'MW3-0', 'MW3-1', 'MW3-2', 'MW3-3', 'MW3-4' ), $this->keys(), 'A refused reorder changed the queue.' );
	}

	public function test_the_board_lists_each_column_in_queue_order() {
		$this->ready( 'MW3-1', 'MW3-2', 'MW3-3' );
		Queue::reorder( $this->dev, 'MW3', array( 'MW3-3', 'MW3-5' ) );
		$this->assertSame( array( 'MW3-5', 'MW3-4', 'MW3-3', 'MW3-0', 'MW3-1', 'MW3-2' ), array_column( Stories::list( $this->dev, 'MW3' ), 'key' ), 'Inbox first (5, 4), then Ready in queue order (3, 0, 1, 2).' );
	}

	public function test_claim_next_takes_the_top_ready_story() {
		$this->ready( 'MW3-2', 'MW3-3' );
		Queue::reorder( $this->dev, 'MW3', array( 'MW3-1', 'MW3-3' ) ); // MW3-1 is first but still in Inbox
		$s = Queue::check_out_next( $this->dev, 'MW3' );
		$this->assertSame( array( 'MW3-3', 'active', 'bt dev 1' ), array( $s['key'], $s['status'], $s['claim']['agent'] ) );

		$this->assertSame( 'MW3-2', Queue::check_out_next( new Actor( $this->dev->user_id, 'bt dev 2' ), 'MW3' )['key'] );
		$e = $this->refused( 'nothing_ready', fn() => Queue::check_out_next( $this->member( 'bt dev 3' ), 'MW3' ) );
		$this->assertSame( 'Nothing is Ready in MW3. 3 stories wait in Inbox for triage.', $e->getMessage() );
	}

	public function test_claim_next_still_holds_one_active_story_per_agent() {
		$this->ready( 'MW3-1', 'MW3-2' );
		Queue::check_out_next( $this->dev, 'MW3' );
		$this->refused( 'one_claim', fn() => Queue::check_out_next( $this->dev, 'MW3' ) );
	}
}
