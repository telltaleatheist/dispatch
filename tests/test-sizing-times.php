<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Calibration;
use Dispatch\Service\Projects;
use Dispatch\Service\Scale;
use Dispatch\Service\Stories;

/**
 * One proportional points scale for every project (DSP-246): a story's measured work puts it at a size; reference
 * stories per size, the project's own first, then other projects the asker can see; triage compares with them; the
 * briefing says how a project's points have run; a 34 is prompted to split; a check-in asking for hindsight says what
 * the measured work puts it at.
 */
class Test_Sizing_Times extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function call( Actor $who, string $tool, array $in ) {
		wp_set_current_user( $who->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $who->agent;
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
	}

	/** Finished, timed stories in $project sized $points, one per time in minutes; their keys by minutes. */
	private function finished( Actor $who, string $project, int $points, array $minutes ): array {
		$keys = array();
		foreach ( $minutes as $i => $m ) {
			$key = Stories::add( $who, $project, "Took $m" )['key'];
			Db::update( 'stories', array( 'status' => 'done', 'points' => $points, 'active_seconds' => $m * 60, 'first_claimed_at' => Db::now(), 'closed_at' => Db::now() ), array( 'id' => (int) Stories::row( $who, $key )['id'] ) );
			$keys[ $m ] = $key;
		}
		return $keys;
	}

	private function pid( string $key ): int {
		return (int) Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', $key );
	}

	private function triage( Actor $who, string $project, string $points ): array {
		$key = Stories::add( $who, $project, 'New one' )['key'];
		return $this->call( $who, 'triage', array( 'key' => $key, 'type' => 'story', 'body' => 'Done when it works.', 'points' => $points, 'confidence' => 'medium', 'reason' => 'Like the last.', 'epic' => "$project-0" ) );
	}

	public function test_measured_work_puts_a_story_at_a_size_proportionally() {
		foreach ( array( 3 => 1, 4 => 1, 5 => 2, 6 => 2, 9 => 3, 15 => 5, 24 => 8, 40 => 13, 65 => 21, 100 => 34, 400 => 34 ) as $minutes => $size ) {
			$this->assertSame( $size, Scale::measured( $minutes ), "$minutes min." );
		}
		$this->assertNull( Scale::measured( 0 ) );
	}

	public function test_references_are_the_projects_own_first_then_others_it_can_see_never_others() {
		$own = $this->finished( $this->lead, 'APP', 8, array( 14, 16, 13 ) ); // measured 5s, whatever they were sized
		Projects::create( $this->lead, 'GAME', 'A game port' );
		$game = $this->finished( $this->lead, 'GAME', 3, array( 15, 24 ) );
		$refs = Scale::references( $this->lead, $this->pid( 'APP' ) );
		$this->assertSame( array( $own[16], $own[14] ), array_column( $refs[5], 'key' ), "The project's own, nearest the middle (15) first, up to two." );
		$this->assertSame( array( $game[24] ), array_column( $refs[8], 'key' ), 'Another project fills a size the project lacks.' );
		$this->assertSame( array( 'key', 'title', 'minutes' ), array_keys( $refs[5][0] ) );

		$ann = $this->member( 'ann dev' );
		$bea = $this->member( 'bea dev' );
		Projects::create( $ann, 'ANN', "Ann's" );
		Projects::create( $bea, 'BEA', "Bea's", true ); // private
		$this->finished( $bea, 'BEA', 1, array( 9 ) );
		$this->finished( $ann, 'ANN', 1, array( 3 ) );
		$theirs = Scale::references( $ann, $this->pid( 'ANN' ) );
		$this->assertArrayNotHasKey( 3, $theirs, "Bea's private project's story is never shown to Ann." );
		$this->assertArrayHasKey( 1, $theirs );
		$this->assertSame( array( 1 ), array_keys( Scale::references( $ann, $this->pid( 'ANN' ), true ) ), 'Own only.' );
	}

	public function test_triage_compares_with_reference_stories_not_minutes() {
		$three = $this->finished( $this->lead, 'APP', 3, array( 9 ) );
		$five  = $this->finished( $this->lead, 'APP', 5, array( 15, 14 ) );
		$eight = $this->finished( $this->lead, 'APP', 8, array( 24 ) );
		$out   = $this->triage( $this->lead, 'APP', '5' );
		$this->assertSame( "A 5 is about 5 1s of work, like {$five[15]} (Took 15) and {$five[14]} (Took 14). A 3: {$three[9]} (Took 9). An 8: {$eight[24]} (Took 24).", $out['like'] );
		$this->assertSame( 5, $out['points'], 'Only a suggestion.' );
		$this->assertArrayNotHasKey( 'time', $out, 'Stories, not minutes.' );
		$added = $this->call( $this->lead, 'add_story', array( 'project' => 'APP', 'title' => 'Added', 'epic' => 'APP-0', 'body' => 'b', 'points' => '8', 'confidence' => 'high', 'reason' => 'r' ) );
		$this->assertStringStartsWith( "An 8 is about 8 1s of work, like {$eight[24]}", $added['like'], 'add_story with an estimate too.' );
		$this->assertArrayNotHasKey( 'like', $this->triage( $this->lead, 'APP', '13' ), 'No story at 13 anywhere: nothing.' );
	}

	public function test_the_briefing_names_references_and_how_the_projects_points_have_run() {
		$this->assertArrayNotHasKey( 'references', Briefing::get( $this->lead, 'APP' ), 'No timed stories: nothing to say.' );
		$this->finished( $this->lead, 'APP', 8, array_fill( 0, 15, 15 ) ); // sized 8, five 1s of work each: 1.6x big
		$line = Briefing::get( $this->lead, 'APP' )['references'];
		$this->assertStringStartsWith( 'One scale for every project, each size about that many 1s of work. Real stories at each size, by measured work: 5: APP-', $line );
		$this->assertStringContainsString( "APP's points have run about 1.6x bigger than the work: size smaller.", $line );
		$cal = Calibration::get( $this->lead, 'APP' );
		$this->assertSame( 1.6, $cal['scale_drift'] );
		$this->assertSame( array( 5, 5 ), array_column( $cal['anchor_picks'], 'points' ) );

		Projects::create( $this->lead, 'FIT', 'Sized right' );
		$this->finished( $this->lead, 'FIT', 5, array_fill( 0, 15, 15 ) );
		$this->assertStringContainsString( "FIT's points match the scale.", Briefing::get( $this->lead, 'FIT' )['references'] );
		Projects::create( $this->lead, 'LOW', 'Sized small' );
		$this->finished( $this->lead, 'LOW', 2, array_fill( 0, 15, 15 ) );
		$this->assertStringContainsString( "LOW's points have run about 2.5x smaller than the work: size bigger.", Briefing::get( $this->lead, 'LOW' )['references'] );
	}

	public function test_a_34_is_prompted_to_split_and_a_21_is_not() {
		$out = $this->triage( $this->lead, 'APP', '34' );
		$this->assertStringStartsWith( 'A 34 is the most one story can be', $out['split'] );
		$this->assertSame( 34, $out['points'], 'Only a suggestion.' );
		$this->assertArrayNotHasKey( 'split', $this->triage( $this->lead, 'APP', '21' ) );
	}

	public function test_a_check_in_asking_for_hindsight_says_what_the_measured_work_puts_it_at() {
		$key = Stories::add( $this->lead, 'APP', 'Worked on' )['key'];
		\Dispatch\Service\Estimates::triage( $this->lead, $key, 'story', 'Done.', '8', 'high', 'Like the last.', 'APP-0' );
		$this->call( $this->lead, 'check_out', array( 'key' => $key ) );
		Db::update( 'stories', array( 'active_seconds' => 15 * 60 ), array( 'id' => (int) Stories::row( $this->lead, $key )['id'] ) );
		$out = $this->call( $this->lead, 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Done.' ) );
		$this->assertMatchesRegularExpression( "/^Size in hindsight\\? edit_story\\($key, hindsight: N\\); its measured work says \\d+\\.$/", $out['hindsight'] );
	}
}
