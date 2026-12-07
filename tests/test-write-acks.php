<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * The tools that change a story answer with a short acknowledgement (DSP-102, DSP-178): the key, title, status and what
 * happened, and anything new to act on, never the body or the timeline, however long the story is.
 */
class Test_Write_Acks extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		foreach ( array( 1, 2, 3 ) as $i ) {
			Stories::add( $this->lead, 'SHOP', "Story $i", str_repeat( "What done means for story $i, at length. ", 25 ) );
			Estimates::triage( $this->lead, "SHOP-$i", 'task', str_repeat( 'Done when done. ', 60 ), '2', 'high', 'Small.', 'SHOP-0' );
		}
		Workflow::check_out( $this->lead, 'SHOP-1' );
		for ( $i = 0; $i < 40; $i++ ) {
			\Dispatch\Service\Entries::log_work( $this->lead, 'SHOP-1', str_repeat( "Step $i: what changed, what was checked and how, what is left. ", 3 ) );
		}
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function call( string $tool, array $in ) {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->lead->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
		$this->assertNotWPError( $out, "$tool failed" );
		return $out;
	}

	public function test_each_write_tool_answers_under_600_bytes_on_a_story_with_a_long_timeline() {
		$this->assertGreaterThan( 10000, strlen( wp_json_encode( Stories::get( $this->lead, 'SHOP-1', true ) ) ), 'A long story.' );
		$calls = array(
			array( 'log_work', array( 'key' => 'SHOP-1', 'body' => 'More.' ), 'Work logged.' ),
			array( 'comment', array( 'key' => 'SHOP-1', 'body' => 'A remark.' ), 'Comment added.' ),
			array( 'link', array( 'key' => 'SHOP-1', 'kind' => 'url', 'target' => 'https://example.org/x' ), null ),
			array( 'edit_story', array( 'key' => 'SHOP-1', 'title' => 'Story one', 'note' => 'Shorter.' ), 'Story rewritten.' ),
			array( 'assign', array( 'key' => 'SHOP-2', 'to' => 'app dev 1', 'note' => 'Theirs.' ), null ),
			array( 'move', array( 'key' => 'SHOP-3', 'to' => 'blocked', 'note' => 'Waits.', 'waits_on' => array( 'SHOP-2' ) ), null ),
			array( 'check_in', array( 'key' => 'SHOP-1', 'how' => 'pause', 'note' => 'Later.' ), null ),
			array( 'check_out', null, null ), // between the two check-ins; check_out itself is DSP-179's
			array( 'check_in', array( 'key' => 'SHOP-1', 'how' => 'done', 'note' => 'Done.' ), null ),
			array( 'move', array( 'key' => 'SHOP-1', 'to' => 'done', 'note' => 'Reviewed.' ), null ),
			array( 'add_story', array( 'project' => 'SHOP', 'title' => 'New one', 'body' => str_repeat( 'A long brief. ', 100 ) ), null ),
			array( 'triage', array( 'key' => 'SHOP-4', 'type' => 'task', 'body' => str_repeat( 'Done when done. ', 60 ), 'points' => '1', 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'SHOP-0' ), null ),
		);
		foreach ( $calls as [ $tool, $in, $happened ] ) {
			if ( null === $in ) {
				Workflow::check_out( $this->lead, 'SHOP-1' );
				continue;
			}
			$out  = $this->call( $tool, $in );
			$json = wp_json_encode( $out );
			$this->assertLessThan( 600, strlen( $json ), "$tool: $json" );
			foreach ( array( 'body', 'timeline', 'project', 'type', 'estimate_reason' ) as $gone ) {
				$this->assertArrayNotHasKey( $gone, $out, "$tool sends no $gone." );
			}
			if ( 'link' !== $tool ) {
				$this->assertSame( $in['key'] ?? 'SHOP-4', $out['key'], $tool );
				$this->assertArrayHasKey( 'status', $out, "$tool: the hook reads key and status." );
			}
			if ( $happened ) {
				$this->assertSame( $happened, $out['happened'], $tool );
			}
		}
	}

	public function test_what_says_something_still_comes() {
		$out = $this->call( 'assign', array( 'key' => 'SHOP-2', 'to' => 'app dev 1', 'note' => 'Theirs.' ) );
		$this->assertSame( 'app dev 1', $out['assigned_to'], 'Set: it comes.' );
		$this->assertSame( 'SHOP-0', $out['parent'] );
		$this->assertNull( $out['claim'], 'Held by nobody.' );
		$this->assertArrayNotHasKey( 'needs_owner', $out, 'False: left out.' );
		$this->assertArrayNotHasKey( 'time_uncertain', $out );
		$in = $this->call( 'check_in', array( 'key' => 'SHOP-1', 'how' => 'done', 'note' => 'Done.' ) );
		$this->assertSame( array( 'agent' => 'app lead' ), array_diff_key( $in['claim'], array( 'since' => 1 ) ) );
		$this->assertSame( Abilities::NO_CHANGE, $in['warning'], 'A warning to act on still comes.' );
		$this->assertArrayHasKey( 'remember', $in );
	}
}
