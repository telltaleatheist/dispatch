<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Briefing;
use Dispatch\Service\Calibration;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/** Calibration from hindsight: how estimates miss, and the forecast by hindsight size once there are enough (DSP-139). */
class Test_Hindsight_Calibration extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;
	private int $pid;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		$this->pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'APP'" );
		$this->dev = $this->member( 'app dev 2' );
		Stories::add( $this->lead, 'APP', 'The radar', '', 'epic' ); // APP-1
	}

	/**
	 * A Done story estimated at $points by $by (its points' history), taking $minutes, with $hindsight; $o sets the rest:
	 * type, epic (a story number), rescoped, status, low_bound.
	 */
	private function done( int $points, int $minutes, ?int $hindsight, ?Actor $by = null, array $o = array() ): int {
		$key = Stories::add( $this->lead, 'APP', "Took $minutes" )['key'];
		$id  = (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $this->pid, (int) explode( '-', $key )[1] );
		$epic = isset( $o['epic'] ) ? (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $this->pid, $o['epic'] ) : null;
		Db::update(
			'stories',
			array(
				'status' => $o['status'] ?? 'done', 'type' => $o['type'] ?? 'story', 'parent_id' => $epic, 'points' => $points,
				'rescoped_points' => $o['rescoped'] ?? null, 'hindsight_points' => $hindsight, 'low_bound' => $o['low_bound'] ?? 0,
				'first_claimed_at' => '2026-12-01 10:00:00', 'closed_at' => '2026-12-01 12:00:00', 'active_seconds' => $minutes * 60,
			),
			array( 'id' => $id )
		);
		History::record( $by ?? $this->lead, $this->pid, 'story', $id, array( 'points' => array( null, (string) $points ) ) );
		return $id;
	}

	public function test_bias_per_group_from_three_stories_against_the_re_scoped_size_and_the_agent_that_set_the_points() {
		foreach ( array( 1, 2, 3 ) as $i ) {
			$this->done( 3, 30, 5, $this->lead, array( 'epic' => 1 ) ); // 5/3 each
		}
		$this->done( 2, 20, 1, $this->dev, array( 'type' => 'bug' ) ); // 1/2
		$second = $this->done( 2, 20, 1, $this->lead, array( 'type' => 'bug' ) );
		History::record( $this->dev, $this->pid, 'story', $second, array( 'points' => array( '3', '2' ) ) ); // the dev re-sized it before work
		$this->done( 3, 80, 8, $this->dev, array( 'type' => 'task', 'rescoped' => 8 ) ); // 8/8: the growth is the re-scope's
		$this->done( 3, 30, null, $this->dev ); // no hindsight
		$this->done( 3, 30, 13, $this->dev, array( 'status' => 'review' ) ); // not finished

		$b = Calibration::get( $this->lead, 'APP' )['bias'];
		$this->assertSame( 6, $b['stories'] );
		$this->assertSame( array( 'ratio' => round( exp( ( 3 * log( 5 / 3 ) + 2 * log( 0.5 ) ) / 6 ), 2 ), 'stories' => 6 ), $b['overall'] );
		$this->assertSame(
			array(
				'Estimates were about right (6 stories)',
				'Estimates of stories ran 1.7x low (3 stories)',
				'Estimates in APP-1 ran 1.7x low (3 stories)',
				'app dev 2\'s estimates ran 1.6x high (3 stories)',
				'app lead\'s estimates ran 1.7x low (3 stories)',
			),
			$b['lines'],
			'Bugs (2) and tasks (1) are under 3: not shown; the re-sized bug is the dev\'s; the re-scoped task counts 8/8.'
		);
		$this->assertSame( array( 'name' => 'app dev 2', 'ratio' => 0.63, 'stories' => 3 ), $b['by_estimator'][0] );

		$this->done( 1, 10, 1, $this->dev, array( 'type' => 'bug' ) );
		$this->assertContains( 'Estimates of bugs ran 1.6x high (3 stories)', Calibration::get( $this->lead, 'APP' )['bias']['lines'], 'A third bug: shown.' );

		wp_set_current_user( $this->lead->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/p/APP/calibration/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( '<li>Estimates in APP-1 ran 1.7x low (3 stories)</li>', $html );
		$this->assertStringContainsString( 'By hindsight size', $html );
	}

	public function test_the_forecast_goes_by_hindsight_sizes_from_fifteen_stories_with_hindsight() {
		foreach ( array( 20, 22, 24, 26, 28, 30, 32, 34, 36, 38 ) as $m ) {
			$this->done( 2, $m, 3 );
		}
		foreach ( array( 100, 110, 120, 130 ) as $m ) {
			$this->done( 8, $m, 13 );
		}
		foreach ( array( 50, 50, 50 ) as $m ) {
			$this->done( 5, $m, null );
		}
		$this->done( 8, 200, 13, null, array( 'low_bound' => 1 ) ); // left out of the times

		$cal = Calibration::get( $this->lead, 'APP' );
		$this->assertSame( 14, $cal['by_hindsight']['stories'] );
		$this->assertSame( 'estimate', $cal['forecast']['by'] );
		$this->assertSame( 'Forecast from first estimates: 14 timed stories have hindsight; it goes by hindsight sizes from 15.', $cal['forecast']['note'] );
		$two = array_column( $cal['sizes'], null, 'points' )[2];
		$this->assertSame( array( 'points' => 2, 'median_minutes' => $two['median_minutes'], 'p85_minutes' => $two['p85_minutes'], 'from' => 'size' ), $cal['forecast']['sizes'][0], 'Today\'s figures.' );
		$this->assertSame( array( 2, 5, 8 ), array_column( $cal['forecast']['sizes'], 'points' ) );
		$h = array_column( $cal['by_hindsight']['sizes'], null, 'points' );
		$this->assertSame( array( 10, 29, 35 ), array( $h[3]['timed'], $h[3]['median_minutes'], $h[3]['p85_minutes'] ), 'Beside them, the figures by hindsight size.' );
		$this->assertSame( array( 4, null, null ), array( $h[13]['timed'], $h[13]['median_minutes'], $h[13]['fitted'] ), 'Too few, and no curve under 15.' );

		$this->done( 8, 140, 13 );
		$cal = Calibration::get( $this->lead, 'APP' );
		$this->assertSame( 'hindsight', $cal['forecast']['by'] );
		$this->assertSame( 'Forecast from hindsight sizes: 15 timed stories have hindsight, enough (15) to go by what each size really was.', $cal['forecast']['note'] );
		$this->assertSame(
			array(
				array( 'points' => 3, 'median_minutes' => 29, 'p85_minutes' => 35, 'from' => 'size' ),
				array( 'points' => 13, 'median_minutes' => 120, 'p85_minutes' => Calibration::percentile( array( 100, 110, 120, 130, 140 ), 85 ), 'from' => 'size' ),
			),
			$cal['forecast']['sizes']
		);
		$this->assertSame( $cal['by_hindsight']['curve'], $cal['forecast']['curve'] );
		$this->assertNotNull( $cal['by_hindsight']['curve'] );
		$this->assertSame( 'hindsight', Briefing::get( $this->lead, 'APP', true )['calibration']['forecast']['by'], 'In get_briefing full.' );
	}
}
