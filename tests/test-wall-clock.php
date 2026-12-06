<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Calibration;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\WallClock;
use Dispatch\Service\Workflow;

/** A finished story's wall clock, with the waits for review and in Blocked apart from the work (DSP-128). */
class Test_Wall_Clock extends Dispatch_TestCase {

	const H = 3600;

	public function test_a_long_wait_in_review_is_left_out_of_the_work() {
		$w = WallClock::split( 0, self::H + 26 * self::H, array( array( 0, 'active' ), array( self::H, 'review' ), array( 27 * self::H, 'done' ) ), array() );
		$this->assertSame( array( 'minutes' => 60, 'build_minutes' => 60, 'review_minutes' => 0, 'waiting_on_tests_minutes' => 0, 'waiting_for_review_minutes' => 26 * 60, 'blocked_minutes' => 0 ), $w );
	}

	public function test_the_review_counts_from_when_a_reviewer_opened_it() {
		$w = WallClock::split( 0, 27 * self::H, array( array( 0, 'active' ), array( self::H, 'review' ), array( 27 * self::H, 'done' ) ), array( 21 * self::H ) );
		$this->assertSame( array( 420, 60, 360, 20 * 60 ), array( $w['minutes'], $w['build_minutes'], $w['review_minutes'], $w['waiting_for_review_minutes'] ) );
		$early = WallClock::split( 0, 27 * self::H, array( array( 0, 'active' ), array( self::H, 'review' ), array( 27 * self::H, 'done' ) ), array( 0 ) );
		$this->assertSame( 26 * 60, $early['waiting_for_review_minutes'], 'A review opened before this stretch in Review doesn\'t start it.' );
	}

	public function test_a_self_closed_story_is_build_time() {
		$direct = WallClock::split( 0, 2 * self::H, array( array( 0, 'active' ), array( 2 * self::H, 'done' ) ), array() );
		$this->assertSame( array( 120, 120, 0 ), array( $direct['minutes'], $direct['build_minutes'], $direct['waiting_for_review_minutes'] ) );
		$via = WallClock::split( 0, 2 * self::H + 60, array( array( 0, 'active' ), array( 2 * self::H, 'review' ), array( 2 * self::H + 60, 'done' ) ), array() );
		$this->assertSame( array( 120, 1 ), array( $via['build_minutes'], $via['waiting_for_review_minutes'] ) );
	}

	public function test_time_blocked_is_a_wait_of_its_own_and_rework_is_build() {
		$moves = array(
			array( 0, 'active' ), array( 600, 'blocked' ), array( 600 + 3 * self::H, 'active' ),
			array( 1200 + 3 * self::H, 'review' ), array( 1500 + 3 * self::H, 'paused' ), // sent back
			array( 1800 + 3 * self::H, 'active' ), array( 2400 + 3 * self::H, 'review' ), array( 2460 + 3 * self::H, 'done' ),
		);
		$w = WallClock::split( 0, 2460 + 3 * self::H, $moves, array() );
		$this->assertSame( array( 'minutes' => 35, 'build_minutes' => 35, 'review_minutes' => 0, 'waiting_on_tests_minutes' => 0, 'waiting_for_review_minutes' => 6, 'blocked_minutes' => 180 ), $w );
	}

	public function test_time_closed_before_a_reopen_is_no_ones() {
		$w = WallClock::split( 0, 50 * self::H, array( array( 0, 'active' ), array( self::H, 'done' ), array( 49 * self::H, 'active' ), array( 50 * self::H, 'done' ) ), array() );
		$this->assertSame( array( 120, 120 ), array( $w['minutes'], $w['build_minutes'] ) );
	}

	/** A 3-point story worked by the dev and closed by the lead, its moves then dated: $build hours of work from $t0, then $wait hours in Review. */
	private function finished( Actor $dev, Actor $lead, string $title, int $t0, int $build, int $wait ): string {
		$key = Stories::add( $lead, 'HCA', $title )['key'];
		Estimates::triage( $lead, $key, 'task', 'Done when it works.', '3', 'high', 'Small.', 'HCA-0' );
		Workflow::check_out( $dev, $key );
		Entries::log_work( $dev, $key, 'Fixed.' );
		Workflow::check_in( $dev, $key, 'done', 'Fixed and tested.' );
		Workflow::move( $lead, $key, 'done', 'Checked.' );
		$id = (int) Stories::row( self::sees_all(), $key )['id'];
		$at = array( 'active' => $t0, 'review' => $t0 + $build * self::H, 'done' => $t0 + ( $build + $wait ) * self::H );
		foreach ( Db::rows( "SELECT id, new_value FROM {history} WHERE object_type = 'story' AND field = 'status' AND object_id = %d", $id ) as $h ) {
			$when = $at[ $h['new_value'] ] ?? $t0 - self::H; // triaged before the work began
			Db::update( 'history', array( 'created_at' => gmdate( 'Y-m-d H:i:s', $when ) ), array( 'id' => $h['id'] ) );
		}
		Db::update( 'stories', array( 'first_claimed_at' => gmdate( 'Y-m-d H:i:s', $t0 ), 'closed_at' => gmdate( 'Y-m-d H:i:s', $at['done'] ) ), array( 'id' => $id ) );
		return $key;
	}

	public function test_the_story_page_and_calibration_read_the_work_with_the_wait_apart() {
		$omar = $this->owner( 'web' );
		$dev  = new Actor( $omar->user_id, 'hca dev 1' );
		$lead = new Actor( $omar->user_id, 'hca lead' );
		Projects::create( $omar, 'HCA', 'Hot car accessories', '', null, true );
		$t0  = strtotime( '2026-12-01 09:00:00 UTC' );
		$key = $this->finished( $dev, $lead, 'Fix the cart', $t0, 2, 24 );     // 2h of work, then a day in Review
		$this->finished( $dev, $lead, 'Fix the menu', $t0, 4, 0 );              // 4h, reviewed at once
		$this->finished( $dev, $lead, 'Fix the footer', $t0, 12, 0 );           // 12h
		$this->assertNull( Stories::get( $omar, Stories::add( $lead, 'HCA', 'Open' )['key'] )['wall_clock'], 'Not closed: no wall clock.' );
		$old = Stories::add( $lead, 'HCA', 'Done by hand' )['key'];
		Estimates::triage( $lead, $old, 'task', 'Done when it works.', '3', 'high', 'Small.', 'HCA-0' );
		Workflow::check_out( $dev, $old );
		Workflow::check_in( $dev, $old, 'pause', 'Finished it by hand.' );
		Workflow::complete_untimed( $lead, $old, 'Shipped outside Dispatch.' );
		$this->assertNull( Stories::get( $omar, $old )['wall_clock'], 'Closed untimed: no wall clock.' );

		$this->assertSame( array( 'minutes' => 120, 'build_minutes' => 120, 'review_minutes' => 0, 'waiting_on_tests_minutes' => 0, 'waiting_for_review_minutes' => 24 * 60, 'blocked_minutes' => 0 ), Stories::get( $omar, $key )['wall_clock'] );
		$this->assertSame( '2h, plus 24h waiting for review', \DispatchTheme\wall_line( Stories::get( $omar, $key )['wall_clock'] ) );

		$cal  = Calibration::get( $omar, 'HCA' );
		$size = array_values( array_filter( $cal['sizes'], fn( $z ) => 3 === $z['points'] ) )[0];
		$this->assertSame( array( 'stories' => 3, 'median_minutes' => 240, 'average_minutes' => 360 ), $size['wall'], 'The day in Review is left out.' );
		$mine = array_values( array_filter( $cal['stories'], fn( $c ) => $key === $c['key'] ) )[0];
		$this->assertSame( array( 120, 24 * 60 ), array( $mine['wall_minutes'], $mine['waited_minutes'] ) );
		$this->assertSame( 8 * 60, $cal['waiting']['review']['average_minutes'], 'A day, and two reviews at once: 8h on average.' );

		wp_set_current_user( $omar->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->assertStringContainsString( '<th>Start to finish</th><td>2h, plus 24h waiting for review</td>', $this->page( "/s/$key/" ) );
		$page = $this->page( '/p/HCA/calibration/' );
		$this->assertMatchesRegularExpression( '#<table class="panel wallclock">.*<tr><td>3</td><td>3</td>\s*<td>4h</td><td>6h</td></tr>#s', $page );
		$this->assertStringContainsString( 'Reviews wait 8h on average before someone moves the story on (3 finished waits).', $page );
	}

	private function page( string $path ): string {
		$this->go_to( home_url( $path ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	public function test_wall_line_names_each_wait() {
		$this->assertNull( \DispatchTheme\wall_line( null ) );
		$this->assertSame( '2h 10m', \DispatchTheme\wall_line( array( 'minutes' => 130, 'waiting_for_review_minutes' => 0, 'blocked_minutes' => 0 ) ) );
		$this->assertSame( '2h 10m, plus 26h waiting for review and 3h blocked', \DispatchTheme\wall_line( array( 'minutes' => 130, 'waiting_for_review_minutes' => 26 * 60, 'blocked_minutes' => 180 ) ) );
	}
}
