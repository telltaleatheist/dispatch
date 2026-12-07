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
		$this->lead = $this->owner( 'app lead' );
		$this->dev  = new Actor( $this->lead->user_id, 'app dev 1' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		Projects::update( $this->lead, 'APP', array( 'areas' => 'SHOP, launcher' ) );
		$ready = function ( string $title, string $areas = '' ) {
			$s = Stories::add( $this->lead, 'APP', $title );
			Stories::set_areas( $this->lead, $s['key'], $areas );
			Estimates::triage( $this->lead, $s['key'], 'story', 'Done when done.', '3', 'high', 'Small.', 'APP-0' );
			return $s['key'];
		};
		$ready( 'Top of the queue', 'SHOP' );            // APP-1
		$ready( 'Waits on APP-1', 'launcher' );           // APP-2
		$ready( 'For app dev 2' );                        // APP-3
		$ready( 'For me', 'launcher' );                  // APP-4
		$ready( 'Being worked' );                        // APP-5
		Stories::add( $this->lead, 'APP', 'Still in the Inbox' ); // APP-6
		Links::link( $this->lead, 'APP-2', 'blocked_by', 'APP-1' );
		Workflow::assign( $this->lead, 'APP-3', 'app dev 2', 'Knows it.' );
		Workflow::assign( $this->lead, 'APP-4', 'app dev 1', 'Knows it.' );
		Workflow::check_out( new Actor( $this->lead->user_id, 'app dev 3' ), 'APP-5' );
		Knowledge::update( $this->lead, 'APP-1', str_repeat( 'The cause is in the mech loader. ', 20 ), 'Found it.' );
	}

	private function startable( array $in = array() ): array {
		wp_set_current_user( $this->dev->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		$out = wp_get_ability( Abilities::ability_name( 'list_stories' ) )->execute( array( 'project' => 'APP', 'startable' => true ) + $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out );
		return $out['stories'];
	}

	public function test_only_what_the_agent_can_start_now_assigned_to_it_first() {
		$list = $this->startable( array( 'fields' => array( 'areas', 'points', 'known' ) ) ); // DSP-188: rows are key and title unless asked
		$this->assertSame( array( 'APP-4', 'APP-1' ), array_column( $list, 'key' ), 'Not the epic, the waiting one, another\'s, the active one or the Inbox one.' );
		$this->assertSame( array( 'SHOP' ), $list[1]['areas'] );
		$this->assertSame( 3, $list[1]['points'] );
		$this->assertStringStartsWith( 'The cause is in the mech loader.', $list[1]['known'] );
		$this->assertLessThanOrEqual( 310, mb_strlen( $list[1]['known'] ), 'Only the start of it.' );
		$this->assertNull( $list[0]['known'], 'Nothing known yet: none given.' );
		$this->assertSame( $list[0]['key'], Workflow::check_out( $this->dev, $list[0]['key'] )['key'], 'Each one can be checked out.' );
	}

	public function test_an_area_and_a_finished_blocker() {
		$this->assertSame( array( 'APP-4' ), array_column( $this->startable( array( 'area' => 'launcher' ) ), 'key' ) );
		Workflow::move( $this->lead, 'APP-1', 'wontdo', 'Not needed.' );
		$this->assertSame( array( 'APP-4', 'APP-2' ), array_column( $this->startable(), 'key' ), 'Its blocker finished, it can start.' );
		$this->assertSame( array( 'APP-2', 'APP-3', 'APP-4' ), array_values( array_diff( array_column( Stories::list( $this->lead, 'APP', array( 'status' => array( 'ready' ) ) ), 'key' ), array( 'APP-0' ) ) ), 'Without startable the list is as before.' );
	}
}
