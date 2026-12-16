<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Calibration;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Sizing uses real data (DSP-245): the briefing and triage give what each size has taken, the project's own or else
 * the site's; a 21 or 34 is prompted to split; calibration suggests anchors.
 */
class Test_Sizing_Times extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		delete_transient( 'dispatch_site_times' );
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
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

	/** Finished, timed stories in $project estimated $points, $hindsight in hindsight, one per time in minutes. */
	private function finished( string $project, int $points, int $hindsight, array $minutes ): array {
		$keys = array();
		foreach ( $minutes as $m ) {
			$key = Stories::add( $this->lead, $project, "Done in $m" )['key'];
			Db::update( 'stories', array( 'status' => 'done', 'points' => $points, 'hindsight_points' => $hindsight, 'active_seconds' => $m * 60, 'first_claimed_at' => Db::now(), 'closed_at' => Db::now() ), array( 'id' => (int) Stories::row( $this->lead, $key )['id'] ) );
			$keys[ $m ] = $key;
		}
		return $keys;
	}

	/** Fifteen timed stories with hindsight in APP: enough for its own figures, by hindsight size. */
	private function history(): array {
		return array(
			3 => $this->finished( 'APP', 3, 3, array( 6, 8, 10, 12, 14 ) ),
			5 => $this->finished( 'APP', 5, 5, array( 15, 18, 20, 22, 30 ) ),
			8 => $this->finished( 'APP', 8, 8, array( 30, 35, 40, 45, 60 ) ),
		);
	}

	private function triage( string $project, string $points ): array {
		$key = Stories::add( $this->lead, $project, 'New one' )['key'];
		return $this->call( 'triage', array( 'key' => $key, 'type' => 'story', 'body' => 'Done when it works.', 'points' => $points, 'confidence' => 'medium', 'reason' => 'Like the last.', 'epic' => "$project-0" ) );
	}

	public function test_the_briefing_and_triage_give_the_projects_own_times() {
		$this->assertArrayNotHasKey( 'sizes_take', Briefing::get( $this->lead, 'APP' ), 'No timed stories anywhere: nothing to say.' );
		$this->assertArrayNotHasKey( 'time', $this->triage( 'APP', '3' ) );
		$this->history();
		$times = Calibration::times( (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'APP'" ), 'APP' );
		$this->assertSame( array( 3, 5, 8 ), array_keys( $times ) );
		$this->assertSame( 10, $times[3]['median_minutes'] );
		$line = Briefing::get( $this->lead, 'APP' )['sizes_take'];
		$this->assertStringStartsWith( "Working minutes per size in APP, the median (85th percentile): 3: 10 ({$times[3]['p85_minutes']}), 5: 20 ({$times[5]['p85_minutes']}), 8: 40 ({$times[8]['p85_minutes']}).", $line );
		$this->assertStringEndsWith( 'Size by the anchors, not by time: this is what each size has taken.', $line );

		$out = $this->triage( 'APP', '5' );
		$this->assertSame( "A 5 in APP has taken 20 min of working time (85% within {$times[5]['p85_minutes']}).", $out['time'] );
		$this->assertSame( 5, $out['points'], 'Only a suggestion.' );
		$this->assertArrayNotHasKey( 'split', $out );
		$added = $this->call( 'add_story', array( 'project' => 'APP', 'title' => 'Added', 'epic' => 'APP-0', 'body' => 'b', 'points' => '8', 'confidence' => 'high', 'reason' => 'r' ) );
		$this->assertStringStartsWith( 'An 8 in APP has taken 40 min', $added['time'], 'add_story with an estimate too.' );
		$this->assertArrayNotHasKey( 'time', $this->call( 'add_story', array( 'project' => 'APP', 'title' => 'Inbox', 'epic' => 'APP-0' ) ), 'Not sized: nothing.' );
	}

	public function test_a_project_with_too_few_gets_the_sites_times() {
		$this->history();
		Projects::create( $this->lead, 'NEW', 'New project' );
		$this->finished( 'NEW', 3, 3, array( 50 ) ); // one timed story: too few for figures of its own
		$line = Briefing::get( $this->lead, 'NEW' )['sizes_take'];
		$this->assertStringStartsWith( "NEW has too few timed stories for times of its own; across this site's projects, working minutes per size, the median (85th percentile): 3: 10 (", $line );
		$this->assertStringStartsWith( "A 5 has taken 20 min of working time across this site's projects (85% within ", $this->triage( 'NEW', '5' )['time'] );
		$this->assertStringEndsWith( 'NEW has no figure of its own for a 5 yet.', $this->triage( 'NEW', '5' )['time'] );
		$this->assertArrayNotHasKey( 'time', $this->triage( 'NEW', '1' ), 'No project has a 1: nothing.' );
	}

	public function test_a_21_or_34_is_prompted_to_split() {
		foreach ( array( '21', '34' ) as $p ) {
			$out = $this->triage( 'APP', $p );
			$this->assertStringStartsWith( "A $p is usually an epic not yet split", $out['split'] );
			$this->assertSame( (int) $p, $out['points'], 'Only a suggestion.' );
		}
		$this->assertArrayNotHasKey( 'split', $this->triage( 'APP', '13' ) );
	}

	public function test_calibration_suggests_anchors_whose_estimate_held_and_time_is_typical() {
		$h      = $this->history();
		$missed = $this->finished( 'APP', 5, 3, array( 10 ) ); // a 3 at the median, but estimated 5: never an anchor
		$picks  = Calibration::get( $this->lead, 'APP' )['anchor_picks'];
		$three  = array_values( array_filter( $picks, fn( $a ) => 3 === $a['points'] ) );
		$this->assertCount( 2, $three, 'Up to two per size.' );
		$this->assertSame( $h[3][10], $three[0]['key'], 'The one at the median first.' );
		$this->assertContains( $three[1]['key'], array( $h[3][8], $h[3][12] ) );
		$this->assertNotContains( $missed[10], array_column( $picks, 'key' ) );
		$this->assertSame( array( 3, 3, 5, 5, 8, 8 ), array_column( $picks, 'points' ) );
		$this->assertSame( array( 'points', 'key', 'title', 'minutes' ), array_keys( $picks[0] ) );
	}
}
