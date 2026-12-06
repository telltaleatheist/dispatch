<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Reviews;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/** A review counts even when the reviewer forgets to check out: reading a story in Review opens one (DSP-134). */
class Test_Auto_Review extends Dispatch_TestCase {

	private Actor $dev;
	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'mc1 lead' );
		Projects::create( $this->lead, 'MC', 'Mech campaigns' );
		$this->dev = $this->member( 'mc1 dev 1' );
		foreach ( array( 1, 2, 3 ) as $i ) {
			Stories::add( $this->lead, 'MC', "Story $i" );
			Estimates::triage( $this->lead, "MC-$i", 'task', 'b', '2', 'high', 'Small.', 'MC-0' );
		}
		foreach ( array( 1, 2 ) as $i ) {
			Workflow::check_out( $this->dev, "MC-$i" );
			Entries::log_work( $this->dev, "MC-$i", 'Built.' );
			Workflow::check_in( $this->dev, "MC-$i", 'done', 'Built.' );
		}
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function read( Actor $as, string $key ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		return wp_get_ability( Abilities::ability_name( 'get_story' ) )->execute( array( 'key' => $key ) );
	}

	/** Moves the open reviews' start two hours back. */
	private function back_date(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'reviews' ) . ' SET opened_at = %s WHERE closed_at IS NULL', gmdate( 'Y-m-d H:i:s', time() - 7200 ) ) );
	}

	private function reviews(): array {
		return Db::rows( 'SELECT r.agent, s.number, r.closed_at IS NULL open, r.auto, r.seconds FROM {reviews} r JOIN {stories} s ON s.id = r.story_id ORDER BY r.id' );
	}

	public function test_reading_a_story_in_review_opens_a_review_and_moving_it_closes_it_with_its_time_counted() {
		$out = $this->read( $this->lead, 'MC-1' );
		$this->assertSame( array( 'review', 'open', 1, 1 ), array( $out['status'], $out['reviewing'], $out['review']['count'], $out['review']['open'] ) );
		$this->assertStringContainsString( 'Reading MC-1 in Review opened a review for you', $out['review_opened'] );
		$this->assertArrayNotHasKey( 'reviewing', $this->read( $this->lead, 'MC-1' ), 'Read again: the same review goes on.' );
		$this->assertCount( 1, $this->reviews() );
		$h = array_slice( Db::rows( "SELECT new_value, agent FROM {history} WHERE object_type = 'review' ORDER BY id" ), -1 )[0];
		$this->assertSame( array( 'opened by reading', 'mc1 lead' ), array( $h['new_value'], $h['agent'] ) );

		$this->back_date();
		Workflow::move( $this->lead, 'MC-1', 'done', 'The tests catch it.' );
		$r = $this->reviews()[0];
		$this->assertSame( array( '0', '1' ), array( (string) $r['open'], (string) $r['auto'] ) );
		$this->assertEqualsWithDelta( 7200, (int) $r['seconds'], 5, 'From the read to the move.' );
		$this->assertSame( 120, Stories::get( $this->lead, 'MC-1' )['review']['minutes'], 'Shown like any review.' );
		$closed = Reviews::pending( $this->lead );
		$this->assertSame( array( 'MC-1', true ), array( $closed[0]['key'], $closed[0]['auto'] ), 'Listed for the hook, marked auto, so it measures it from the read it noted (DSP-136).' );
		$this->assertEqualsWithDelta( 7200, strtotime( $closed[0]['until'] ) - strtotime( $closed[0]['since'] ), 5 );
		\Dispatch\Service\Tokens::record( $this->lead, 'MC-1', array( 'input' => 10, 'output' => 100, 'cache_read' => 1000, 'cache_write' => 50 ), '', false, null, '', null, true );
		$this->assertSame( 1160, array_sum( array_intersect_key( Stories::get( $this->lead, 'MC-1' )['review']['tokens'], array_flip( array( 'input', 'output', 'cache_read', 'cache_write' ) ) ) ), 'The hook\'s send lands as the review\'s tokens, as any review\'s.' );
		$this->assertSame( array(), Reviews::pending( $this->lead ), 'And it waits no more.' );
		Reviews::open( $this->lead, 'MC-2' );
		$in = Workflow::check_in( $this->lead, 'MC-2', 'review', 'Fine.' );
		$this->assertArrayNotHasKey( 'auto', $in['reviews_closed'][0], 'One opened with check_out isn\'t.' );
	}

	public function test_only_a_reader_who_can_write_didn_t_do_it_and_has_nothing_checked_out_opens_one() {
		$this->assertArrayNotHasKey( 'reviewing', $this->read( $this->dev, 'MC-1' ), 'The agent that did it.' );
		$reader = new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' );
		$this->assertArrayNotHasKey( 'reviewing', Reviews::on_read( $reader, Stories::get( $this->lead, 'MC-1' ) ), 'A reader who can\'t write.' );
		$busy = $this->member( 'mc1 dev 2' );
		Workflow::check_out( $busy, 'MC-3' );
		$this->assertArrayNotHasKey( 'reviewing', $this->read( $busy, 'MC-1' ), 'Busy with its own story.' );
		Workflow::check_in( $busy, 'MC-3', 'pause', 'Waiting.' );
		$this->assertSame( 'open', $this->read( $busy, 'MC-1' )['reviewing'], 'A paused story isn\'t work going on.' );
		$this->assertArrayNotHasKey( 'reviewing', $this->read( $this->lead, 'MC-3' ), 'Not in Review.' );
		$this->assertSame( array( array( 'mc1 dev 2', '1' ) ), array_map( fn( $r ) => array( $r['agent'], (string) $r['number'] ), $this->reviews() ) );
	}

	public function test_an_auto_review_closes_at_the_reader_s_next_work_on_something_else() {
		$rev = $this->member( 'mc1 dev 2' ); // nothing of its own on these stories yet
		$this->read( $rev, 'MC-1' );
		$this->back_date();
		Entries::comment( $rev, 'MC-3', 'An aside.' );
		$r = $this->reviews()[0];
		$this->assertSame( '0', (string) $r['open'], 'Writing on another story closes it.' );
		$this->assertSame( 1800, (int) $r['seconds'], 'Nothing on the story after the read: counted to IDLE at most.' );
		$this->assertSame( 'other work', array_slice( History::for_object( 'review', (int) Db::value( 'SELECT MAX(id) FROM {reviews}' ) ), -1 )[0]['new_value'] );

		$this->read( $rev, 'MC-1' );
		Entries::comment( $rev, 'MC-1', 'Checking the tests.' );
		$this->assertSame( '1', (string) $this->reviews()[1]['open'], 'Writing on the story it reviews keeps it open.' );
		$this->read( $rev, 'MC-2' );
		$this->assertSame( array( array( '1', '0' ), array( '1', '0' ), array( '2', '1' ) ), array_map( fn( $r ) => array( (string) $r['number'], (string) $r['open'] ), $this->reviews() ), 'Reading the next one in Review moves the review to it.' );
		Workflow::check_out( $rev, 'MC-3' );
		$this->assertSame( '0', (string) $this->reviews()[2]['open'], 'Checking out other work closes it, as any review.' );
	}

	public function test_a_review_opened_with_check_out_stays_open_through_writing_elsewhere() {
		Reviews::open( $this->lead, 'MC-1' );
		Entries::comment( $this->lead, 'MC-3', 'An aside.' );
		$this->assertSame( array( '1', '0' ), array( (string) $this->reviews()[0]['open'], (string) $this->reviews()[0]['auto'] ) );
		$this->assertArrayNotHasKey( 'reviewing', $this->read( $this->lead, 'MC-2' ), 'Reading another doesn\'t take it over.' );
	}
}
