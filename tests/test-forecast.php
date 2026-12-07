<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Calibration;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Forecasts beyond each size's median (DSP-114): one curve across every size, tokens per point weighed by price, and
 * time spent waiting in Review and on the owner, apart from working time.
 */
class Test_Forecast extends Dispatch_TestCase {

	private Actor $lead;
	private int $pid;
	private int $n = 0;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		$this->pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'APP'" );
	}

	/** A Done story of $points taking $minutes; returns its id. */
	private function done( int $points, int $minutes, string $type = 'story' ): int {
		$key = Stories::add( $this->lead, 'APP', "Took $minutes", '', $type )['key'];
		$id  = (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $this->pid, (int) explode( '-', $key )[1] );
		Db::update( 'stories', array( 'status' => 'done', 'points' => $points, 'first_claimed_at' => '2026-12-01 10:00:00', 'closed_at' => '2026-12-01 12:00:00', 'active_seconds' => $minutes * 60 ), array( 'id' => $id ) );
		return $id;
	}

	private function stretch( int $story, string $agent, array $t ): void {
		Db::insert( 'tokens', $t + array( 'project_id' => $this->pid, 'story_id' => $story, 'agent' => $agent, 'history_id' => ++$this->n, 'created_at' => Db::now() ) );
	}

	public function test_one_curve_across_every_size_gives_a_size_without_its_own_figures_a_range() {
		$c = Calibration::curve( array_map( fn( $p ) => array( 'points' => $p, 'minutes' => (int) round( 10 * $p ** 0.8 ) ), array( 1, 2, 3, 5, 8, 13 ) ) );
		$this->assertEqualsWithDelta( 10, $c['minutes_at_1_point'], 0.3 );
		$this->assertEqualsWithDelta( 0.8, $c['exponent'], 0.01 );
		$this->assertLessThan( 0.02, $c['spread'] );
		$this->assertSame( 6, $c['from'] );
		$this->assertNull( Calibration::curve( array( array( 'points' => 3, 'minutes' => 10 ), array( 'points' => 3, 'minutes' => 20 ) ) ), 'One size: no curve.' );

		$f = Calibration::from_curve( array( 'minutes_at_1_point' => 10.0, 'exponent' => 1.0, 'spread' => 0.5 ), 8 );
		$this->assertSame( array( 'median_minutes' => 80, 'p85_minutes' => (int) round( 80 * exp( 0.518 ) ) ), $f, '85% within: 1.036 spreads up, on the logarithms.' );

		foreach ( array( 10, 12, 14, 16, 18, 20, 22, 24, 26, 28, 30, 32, 34, 36 ) as $m ) {
			$this->done( 2, $m );
		}
		$this->done( 8, 100 );
		$cal = Calibration::get( $this->lead, 'APP' );
		$this->assertNotNull( $cal['curve'] );
		$eight = array_column( $cal['sizes'], null, 'points' )[8];
		$this->assertNull( $eight['median_minutes'] );
		$this->assertSame( Calibration::from_curve( $cal['curve'], 8 ), $eight['fitted'] );
		$this->assertNull( array_column( $cal['sizes'], null, 'points' )[2]['fitted'], 'Its own figures: no curve needed.' );
	}

	public function test_no_curve_under_fifteen_timed_stories() {
		$this->done( 2, 20 );
		$this->done( 5, 60 );
		$cal = Calibration::get( $this->lead, 'APP' );
		$this->assertNull( $cal['curve'], 'The list alone, as for the medians.' );
		$this->assertSame( array( null, null ), array_column( $cal['sizes'], 'fitted' ) );
	}

	public function test_tokens_per_point_weigh_each_kind_by_its_price() {
		$a = $this->done( 2, 30 );
		$this->stretch( $a, 'dev 1', array( 'input' => 100, 'output' => 10, 'cache_read' => 1000, 'cache_write' => 8 ) ); // 100 + 50 + 100 + 10 = 260
		$b = $this->done( 4, 30, 'bug' );
		$this->stretch( $b, 'dev 1', array( 'input' => 300, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0 ) );
		$this->stretch( $b, 'dev 2', array( 'input' => 100, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0 ) );
		$t = Calibration::get( $this->lead, 'APP' )['tokens'];
		$this->assertSame( array( array( 'type' => 'bug', 'stories' => 1, 'per_point' => 100 ), array( 'type' => 'story', 'stories' => 1, 'per_point' => 130 ) ), $t['by_type'] );
		// dev 1: 260 + 300 tokens over 2 + 3 points (three quarters of the bug's tokens); dev 2: 100 over 1 point.
		$this->assertSame( array( array( 'agent' => 'dev 1', 'stories' => 2, 'per_point' => 112 ), array( 'agent' => 'dev 2', 'stories' => 1, 'per_point' => 100 ) ), $t['by_agent'] );
	}

	public function test_1_hour_cache_writes_cost_2_and_untold_ones_are_priced_at_5_minutes_and_counted() {
		$a = $this->done( 1, 30 );
		$this->stretch( $a, 'dev 1', array( 'input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 100, 'cache_write_1h' => 60 ) ); // 40 x 1.25 + 60 x 2 = 170
		$b = $this->done( 1, 30, 'bug' );
		$this->stretch( $b, 'dev 1', array( 'input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 100 ) ); // untold: 125
		$t = Calibration::get( $this->lead, 'APP' )['tokens'];
		$this->assertSame( array( 125, 170 ), array_column( $t['by_type'], 'per_point' ) );
		$this->assertSame( 1, $t['priced_as_5_minute'] );
	}

	public function test_waiting_in_review_and_on_the_owner_is_kept_apart_from_working_time() {
		$s = $this->done( 2, 30 );
		$h = fn( int $id, string $to, string $at ) => Db::insert( 'history', array( 'project_id' => $this->pid, 'object_type' => 'story', 'object_id' => $id, 'field' => 'status', 'old_value' => 'x', 'new_value' => $to, 'user_id' => 0, 'agent' => 'a', 'override' => 0, 'created_at' => $at ) );
		$h( $s, 'review', '2026-12-01 10:00:00' );
		$h( $s, 'paused', '2026-12-01 10:30:00' ); // sent back after 30 minutes
		$h( $s, 'review', '2026-12-01 11:00:00' );
		$h( $s, 'done', '2026-12-01 13:00:00' ); // 120 minutes
		$t = $this->done( 2, 30 );
		$h( $t, 'review', '2026-12-01 09:00:00' ); // still in Review
		$q = fn( string $asked, ?string $answered, string $status ) => Db::insert( 'questions', array( 'project_id' => $this->pid, 'story_id' => $s, 'question' => 'Q?', 'status' => $status, 'asked_by_agent' => 'a', 'asked_at' => $asked, 'answered_at' => $answered ) );
		$q( '2026-12-01 08:00:00', '2026-12-01 09:00:00', 'answered' );
		$q( '2026-12-01 08:00:00', null, 'open' );
		$w = Calibration::get( $this->lead, 'APP' )['waiting'];
		$this->assertSame( array( 'finished' => 2, 'average_minutes' => 75, 'median_minutes' => 75, 'p85_minutes' => 107, 'still_waiting' => 1 ), $w['review'] );
		$this->assertSame( array( 'finished' => 1, 'average_minutes' => 60, 'median_minutes' => 60, 'p85_minutes' => 60, 'still_waiting' => 1 ), $w['owner'] );
	}

	public function test_the_page_shows_the_three() {
		$s = $this->done( 2, 30 );
		$this->stretch( $s, 'dev 1', array( 'input' => 100, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0 ) );
		wp_set_current_user( $this->lead->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/p/APP/calibration/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Waiting, apart from working time', $html );
		$this->assertStringContainsString( 'Tokens per point', $html );
		$this->assertStringContainsString( '<td>dev 1</td><td>1</td><td>50</td>', $html );
		$this->assertArrayHasKey( 'waiting', \Dispatch\Service\Briefing::get( $this->lead, 'APP', true )['calibration'] );
	}
}
