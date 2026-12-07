<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/** Triage says how estimates like the story's have missed, and suggests a size, never changing the estimate (DSP-140). */
class Test_Bias_Hint extends Dispatch_TestCase {

	private Actor $lead;
	private int $pid;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		$this->pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'APP'" );
		Stories::add( $this->lead, 'APP', 'The radar', '', 'epic' ); // APP-1
		Stories::add( $this->lead, 'APP', 'The map', '', 'epic' ); // APP-2
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function call( string $tool, array $in ) {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->lead->agent;
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
	}

	/** $n finished stories of $type estimated $points, $hindsight in hindsight, in epic number $epic. */
	private function finished( int $n, string $type, int $points, int $hindsight, ?int $epic = null ): void {
		for ( $i = 0; $i < $n; $i++ ) {
			$key = Stories::add( $this->lead, 'APP', "Done $i" )['key'];
			$id  = (int) Stories::row( $this->lead, $key )['id'];
			$parent = $epic ? (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $this->pid, $epic ) : null;
			Db::update( 'stories', array( 'status' => 'done', 'type' => $type, 'parent_id' => $parent, 'points' => $points, 'hindsight_points' => $hindsight ), array( 'id' => $id ) );
		}
	}

	private function triage( string $type, string $points, string $epic = '' ): array {
		$key = Stories::add( $this->lead, 'APP', 'New one' )['key'];
		return $this->call( 'triage', array( 'key' => $key, 'type' => $type, 'body' => 'Done when it works.', 'points' => $points, 'confidence' => 'medium', 'reason' => 'Like the last.', 'epic' => '' !== $epic ? $epic : 'APP-0' ) );
	}

	public function test_a_far_miss_is_shown_with_the_nearest_size_and_the_estimate_stays() {
		$this->finished( 3, 'story', 2, 3, 1 ); // APP-1's ran 1.5x low
		$out = $this->triage( 'story', '3', 'APP-1' );
		$this->assertSame( 'Estimates in APP-1 have run 1.5x low (3 stories); 3 in hindsight has tended to be 5.', $out['bias'] );
		$this->assertSame( 3, $out['points'], 'Only a suggestion.' );
		$this->assertStringEndsWith( 'has tended to be 2.', $this->triage( 'story', '1', 'APP-1' )['bias'], '1.5 is as near 1 as 2: the larger.' );
		$this->assertStringEndsWith( 'has tended to be 21.', $this->triage( 'story', '13', 'APP-1' )['bias'], '19.5: 21.' );

		$added = $this->call( 'add_story', array( 'project' => 'APP', 'title' => 'Added', 'epic' => 'APP-1', 'body' => 'b', 'points' => '5', 'confidence' => 'high', 'reason' => 'r' ) );
		$this->assertSame( 'Estimates in APP-1 have run 1.5x low (3 stories); 5 in hindsight has tended to be 8.', $added['bias'], 'add_story with an estimate too.' );
		$this->assertArrayNotHasKey( 'bias', $this->call( 'add_story', array( 'project' => 'APP', 'title' => 'Inbox', 'epic' => 'APP-1' ) ), 'Not sized: nothing.' );
	}

	public function test_the_type_when_the_epic_is_unknown_or_close_and_high_misses_too() {
		$this->finished( 3, 'bug', 2, 1 ); // bugs ran 2x high
		$this->assertSame( 'Estimates of bugs have run 2x high (3 stories); 3 in hindsight has tended to be 2.', $this->triage( 'bug', '3' )['bias'], '1.5: 2, the larger.' );
		$this->assertSame( 'Estimates of bugs have run 2x high (3 stories); 1 has tended to stay 1.', $this->triage( 'bug', '1' )['bias'] );
		$this->finished( 3, 'task', 5, 5, 2 ); // APP-2's were right
		$this->finished( 3, 'bug', 5, 5, 2 ); // bugs still ran 1.4x high
		$this->assertStringStartsWith( 'Estimates of bugs have run', $this->triage( 'bug', '3', 'APP-2' )['bias'], 'APP-2 close: its type speaks.' );
	}

	public function test_nothing_when_unknown_or_small() {
		$this->finished( 2, 'story', 2, 5 ); // two: unknown
		$this->assertArrayNotHasKey( 'bias', $this->triage( 'story', '3' ) );
		$this->finished( 3, 'task', 5, 5 );
		$this->finished( 1, 'task', 8, 13 ); // 1.6^(1/4) = 1.12: small
		$this->assertArrayNotHasKey( 'bias', $this->triage( 'task', '3' ) );
		$epic = $this->call( 'triage', array( 'key' => 'APP-2', 'type' => 'epic', 'body' => 'All of the map.' ) );
		$this->assertArrayNotHasKey( 'bias', $epic, 'An epic is sized by its pieces.' );
	}
}
