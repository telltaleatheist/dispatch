<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Estimates;
use Dispatch\Service\Knowledge;
use Dispatch\Service\Links;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * The stories an agent could start now, to pick its best fit (DSP-29): list_stories(startable) lists the Ready stories
 * it can check out, those assigned to it first, then queue order, with areas, points and the start of what we know.
 * Not an epic, not one assigned to another agent, not one waiting on an unfinished story, not one in another status.
 */
class Test_Startable extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'bt lead' );
		$this->dev  = new Actor( $this->lead->user_id, 'bt dev 1' );
		Projects::create( $this->lead, 'BT', 'BattleTech' );
		Projects::update( $this->lead, 'BT', array( 'areas' => 'MW3, launcher' ) );
		$ready = function ( string $title, string $areas = '' ) {
			$s = Stories::add( $this->lead, 'BT', $title );
			Stories::set_areas( $this->lead, $s['key'], $areas );
			Estimates::triage( $this->lead, $s['key'], 'story', 'Done when done.', '3', 'high', 'Small.', 'BT-0' );
			return $s['key'];
		};
		$ready( 'Top of the queue', 'MW3' );            // BT-1
		$ready( 'Waits on BT-1', 'launcher' );           // BT-2
		$ready( 'For bt dev 2' );                        // BT-3
		$ready( 'For me', 'launcher' );                  // BT-4
		$ready( 'Being worked' );                        // BT-5
		Stories::add( $this->lead, 'BT', 'Still in the Inbox' ); // BT-6
		Links::link( $this->lead, 'BT-2', 'blocked_by', 'BT-1' );
		Workflow::assign( $this->lead, 'BT-3', 'bt dev 2', 'Knows it.' );
		Workflow::assign( $this->lead, 'BT-4', 'bt dev 1', 'Knows it.' );
		Workflow::check_out( new Actor( $this->lead->user_id, 'bt dev 3' ), 'BT-5' );
		Knowledge::update( $this->lead, 'BT-1', str_repeat( 'The cause is in the mech loader. ', 20 ), 'Found it.' );
	}

	private function startable( array $in = array() ): array {
		wp_set_current_user( $this->dev->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'bt dev 1';
		$out = wp_get_ability( Abilities::ability_name( 'list_stories' ) )->execute( array( 'project' => 'BT', 'startable' => true ) + $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out );
		return $out['stories'];
	}

	public function test_only_what_the_agent_can_start_now_assigned_to_it_first() {
		$list = $this->startable( array( 'fields' => array( 'areas', 'points', 'known' ) ) ); // DSP-188: rows are key and title unless asked
		$this->assertSame( array( 'BT-4', 'BT-1' ), array_column( $list, 'key' ), 'Not the epic, the waiting one, another\'s, the active one or the Inbox one.' );
		$this->assertSame( array( 'MW3' ), $list[1]['areas'] );
		$this->assertSame( 3, $list[1]['points'] );
		$this->assertStringStartsWith( 'The cause is in the mech loader.', $list[1]['known'] );
		$this->assertLessThanOrEqual( 310, mb_strlen( $list[1]['known'] ), 'Only the start of it.' );
		$this->assertNull( $list[0]['known'], 'Nothing known yet: none given.' );
		$this->assertSame( $list[0]['key'], Workflow::check_out( $this->dev, $list[0]['key'] )['key'], 'Each one can be checked out.' );
	}

	public function test_an_area_and_a_finished_blocker() {
		$this->assertSame( array( 'BT-4' ), array_column( $this->startable( array( 'area' => 'launcher' ) ), 'key' ) );
		Workflow::move( $this->lead, 'BT-1', 'wontdo', 'Not needed.' );
		$this->assertSame( array( 'BT-4', 'BT-2' ), array_column( $this->startable(), 'key' ), 'Its blocker finished, it can start.' );
		$this->assertSame( array( 'BT-2', 'BT-3', 'BT-4' ), array_values( array_diff( array_column( Stories::list( $this->lead, 'BT', array( 'status' => array( 'ready' ) ) ), 'key' ), array( 'BT-0' ) ) ), 'Without startable the list is as before.' );
	}
}
