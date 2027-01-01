<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Calibration;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * The full briefing sums calibration up (DSP-182): the headline figures and how estimates miss, not every timed story
 * and every table; get_briefing with only: calibration gives it whole.
 */
class Test_Briefing_Calibration extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		$pid   = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'APP'" );
		$sizes = array( 1, 2, 3, 5, 8 );
		for ( $n = 0; $n < 150; $n++ ) { // a long history: 150 finished stories, timed, sized again in hindsight
			$p   = $sizes[ $n % 5 ];
			$s   = Stories::add( $this->lead, 'APP', "Finished story number $n, with a title of a usual length for one", '', 0 === $n % 3 ? 'bug' : 'story' );
			Db::update( 'stories', array( 'status' => 'done', 'points' => $p, 'hindsight_points' => $sizes[ ( $n + 1 ) % 5 ], 'first_claimed_at' => '2026-11-01 10:00:00', 'closed_at' => '2026-11-02 12:00:00', 'active_seconds' => ( 20 + 7 * $n % 90 ) * 60 * $p ), array( 'project_id' => $pid, 'number' => (int) explode( '-', $s['key'] )[1] ) );
		}
	}

	private function briefing( array $in ): array {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( 'get_briefing' ) )->execute( array( 'project' => 'APP' ) + $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		return $out;
	}

	public function test_the_full_briefing_sums_calibration_and_only_calibration_gives_it_whole() {
		$whole = Calibration::get( $this->lead, 'APP' );
		$this->assertSame( 150, $whole['timed'] );

		$full = $this->briefing( array( 'full' => true ) );
		$size = strlen( wp_json_encode( $full ) );
		$this->assertLessThan( 12000, $size, "The full briefing is $size bytes." );
		$cal = $full['calibration'];
		$this->assertSame( array( 'timed', 'note', 'sizes', 'bias', 'forecast', 'rescoped', 'misestimated', 'waiting', 'whole' ), array_keys( $cal ) );
		$this->assertSame( $whole['sizes'], $cal['sizes'], 'The headline figures, as they are.' );
		$this->assertSame( array( 'stories', 'overall', 'by_type', 'by_epic', 'lines' ), array_keys( $cal['bias'] ) );
		$this->assertSame( $whole['bias']['by_type'], $cal['bias']['by_type'] );
		$this->assertNotEmpty( $cal['bias']['lines'] );
		$this->assertStringContainsString( 'only: calibration', $cal['whole'] );

		$only = $this->briefing( array( 'only' => 'calibration' ) );
		$this->assertSame( array( 'calibration' ), array_keys( $only ) );
		$this->assertSame( wp_json_encode( $whole ), wp_json_encode( $only['calibration'] ), 'only: calibration gives all of it.' );
		$this->assertCount( 150, $only['calibration']['stories'] );
	}

	/** One that was slow to work out is kept for an hour and given to the next session; a quick one never is (DSP-257). */
	public function test_a_slow_summary_is_kept_and_a_quick_one_is_not() {
		$kept = Calibration::kept_as( (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'APP'" ) );
		$this->assertSame( 150, $this->briefing( array( 'full' => true ) )['calibration']['timed'] );
		$this->assertFalse( get_transient( $kept ) );
		set_transient( $kept, array( 'timed' => 7 ), HOUR_IN_SECONDS );
		$this->assertSame( 7, $this->briefing( array( 'full' => true ) )['calibration']['timed'] );
		$this->assertSame( 150, $this->briefing( array( 'only' => 'calibration' ) )['calibration']['timed'], 'Asked for whole, it is worked out.' );
		$this->expectException( \Dispatch\Error::class );
		Calibration::for_briefing( $this->lead, 'NOPE' );
	}
}
