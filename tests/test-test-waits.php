<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Schema;
use Dispatch\Service\Calibration;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\TestRuns;
use Dispatch\Service\WallClock;
use Dispatch\Service\Workflow;

/** Test runs as intervals, reported or run in the background, with test time and the time waited on them apart (DSP-130). */
class Test_Test_Waits extends Dispatch_TestCase {

	const H = 3600;

	private Actor $omar;
	private Actor $dev;
	private Actor $lead;
	private int $t0;
	private int $dated = 0;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'web' );
		$this->dev  = new Actor( $this->omar->user_id, 'app dev 1' );
		$this->lead = new Actor( $this->omar->user_id, 'app lead' );
		Projects::create( $this->omar, 'MC', 'Mail campaigns', '', null, true );
		$this->t0    = strtotime( gmdate( 'Y-m-d 09:00:00', time() - 3 * 86400 ) . ' UTC' );
		$this->dated = (int) Db::value( 'SELECT MAX(id) FROM {history}' );
	}

	/** Dates every history row written since the last call at $t: the moves just made happened then. */
	private function dated_at( int $t ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'history' ) . ' SET created_at = %s WHERE id > %d', gmdate( 'Y-m-d H:i:s', $t ), $this->dated ) );
		$this->dated = (int) Db::value( 'SELECT MAX(id) FROM {history}' );
	}

	private function story( string $title ): string {
		$key = Stories::add( $this->lead, 'MC', $title )['key'];
		Estimates::triage( $this->lead, $key, 'task', 'Done when it works.', '3', 'high', 'Small.', 'MC-0' );
		$this->dated_at( $this->t0 - self::H );
		return $key;
	}

	/** The story's first claim and close, as the dated history has them. */
	private function closed( string $key, int $claimed, int $closed ): void {
		$id = (int) Stories::row( self::sees_all(), $key )['id'];
		Db::update( 'stories', array( 'first_claimed_at' => gmdate( 'Y-m-d H:i:s', $claimed ), 'closed_at' => gmdate( 'Y-m-d H:i:s', $closed ) ), array( 'id' => $id ) );
	}

	private function finish( Actor $dev, string $key, int $t ): void {
		Entries::log_work( $dev, $key, 'Done.' );
		Workflow::check_in( $dev, $key, 'done', 'Tested.' );
		Workflow::move( $this->lead, $key, 'done', 'Checked.' );
		$this->dated_at( $t );
	}

	private function iso( int $t ): string {
		return gmdate( 'Y-m-d\TH:i:s\Z', $t );
	}

	public function test_the_worked_example_a_sweep_for_a_while_the_dev_works_on_b() {
		$t0 = $this->t0;
		$a  = $this->story( 'Sweep the campaigns' );
		$b  = $this->story( 'Fix the salvage screen' );
		Workflow::check_out( $this->dev, $a );
		$this->dated_at( $t0 );
		// A 4.8h sweep for A, started at t0, reported by the project's runner.
		TestRuns::report( $this->dev, array( 'started_at' => $this->iso( $t0 ), 'ended_at' => $this->iso( $t0 + 4.8 * self::H ), 'passed' => 'passed', 'command' => 'python3 tools/test_ledger.py run', 'whole' => true ) );
		Workflow::check_in( $this->dev, $a, 'pause', 'The sweep runs.' );
		Workflow::check_out( $this->dev, $b );
		$this->dated_at( $t0 );
		$this->finish( $this->dev, $b, $t0 + 4 * self::H );            // 4h on B
		Workflow::check_out( $this->dev, $a );
		$this->dated_at( $t0 + 4.8 * self::H );
		$this->finish( $this->dev, $a, $t0 + 4.8 * self::H );          // the sweep passed: A is done
		$this->closed( $a, $t0, $t0 + 4.8 * self::H );
		$this->closed( $b, $t0, $t0 + 4 * self::H );

		$tests = Stories::get( $this->omar, $a )['tests'];
		$this->assertSame( array( 1, 288, 48 ), array( $tests['runs'], $tests['minutes'], $tests['waiting_minutes'] ), 'A: 4.8h of test time, 0.8h of it waiting.' );
		$this->assertSame( array( 'minutes' => 48, 'build_minutes' => 0, 'review_minutes' => 0, 'waiting_on_tests_minutes' => 48, 'waiting_for_review_minutes' => 0, 'blocked_minutes' => 0 ), Stories::get( $this->omar, $a )['wall_clock'], 'The 4h on B are not A\'s.' );
		$this->assertSame( 240, Stories::get( $this->omar, $b )['wall_clock']['build_minutes'], 'B: 4h of work.' );
		$this->assertSame( 288, Calibration::get( $this->omar, 'MC' )['wall_clock']['minutes'], 'The project: 4.8h.' );
		$this->assertSame( '48m, including 48m waiting on tests', \DispatchTheme\wall_line( Stories::get( $this->omar, $a )['wall_clock'] ) );

		$size = array_values( array_filter( Calibration::get( $this->omar, 'MC' )['sizes'], fn( $z ) => 3 === $z['points'] ) )[0];
		$this->assertSame( array( 'stories' => 2, 'median_minutes' => 144, 'average_minutes' => 144 ), $size['wall'], 'Calibration: A\'s wait on its own tests counts, its test time doesn\'t.' );
	}

	public function test_two_agents_at_once_count_once_and_a_run_waits_only_while_its_agent_has_nothing_on() {
		$t0   = $this->t0;
		$dev2 = new Actor( $this->omar->user_id, 'app dev 2' );
		$c    = $this->story( 'Fix the mech lab' );
		$d    = $this->story( 'Fix the star map' );
		Workflow::check_out( $this->dev, $c );
		$this->dated_at( $t0 );
		Workflow::check_out( $dev2, $d );
		$this->dated_at( $t0 + self::H );
		// dev 1 runs C's tests from 1h to 4h, works on C until 2h, then waits: 2h of waiting, 3h of test time.
		TestRuns::report( $this->dev, array( 'key' => $c, 'started_at' => $this->iso( $t0 + self::H ), 'seconds' => 3 * self::H, 'id' => 'run-7' ) );
		Workflow::check_in( $this->dev, $c, 'pause', 'Tests running.' );
		$this->dated_at( $t0 + 2 * self::H );
		$this->finish( $dev2, $d, $t0 + 3 * self::H );
		Workflow::check_out( $this->dev, $c );
		$this->dated_at( $t0 + 4 * self::H );
		$this->finish( $this->dev, $c, $t0 + 4.5 * self::H );
		$this->closed( $c, $t0, $t0 + 4.5 * self::H );

		$this->assertSame( array( 180, 120 ), array( Stories::get( $this->omar, $c )['tests']['minutes'], Stories::get( $this->omar, $c )['tests']['waiting_minutes'] ) );
		$this->assertSame( array( 'minutes' => 270, 'build_minutes' => 150, 'review_minutes' => 0, 'waiting_on_tests_minutes' => 120, 'waiting_for_review_minutes' => 0, 'blocked_minutes' => 0 ), Stories::get( $this->omar, $c )['wall_clock'] );
		$this->assertSame( 270, WallClock::project( (int) Stories::row( self::sees_all(), $c )['project_id'] ), 'Both agents from 0 to 4.5h: the overlap counts once.' );
	}

	public function test_a_paused_span_splits_three_ways() {
		$m     = 60;
		$moves = array( array( 0, 'active', '1|dev' ), array( 100 * $m, 'paused', '1|dev' ), array( 1000 * $m, 'active', '1|dev' ), array( 1100 * $m, 'review', '1|dev' ), array( 1100 * $m, 'done', '1|lead' ) );
		$w     = WallClock::split( 0, 1100 * $m, $moves, array(), array( array( 600 * $m, 900 * $m ) ), array( '1|dev' => array( array( 200 * $m, 500 * $m ) ) ) );
		// Paused from 100 to 1000: 300 on another story, 300 waiting on tests, 300 still this story's, beside 200 Active.
		$this->assertSame( array( 'minutes' => 800, 'build_minutes' => 500, 'review_minutes' => 0, 'waiting_on_tests_minutes' => 300, 'waiting_for_review_minutes' => 0, 'blocked_minutes' => 0 ), $w );
		$other = WallClock::split( 0, 1100 * $m, $moves, array(), array(), array( '2|dev' => array( array( 200 * $m, 500 * $m ) ) ) );
		$this->assertSame( 1100, $other['build_minutes'], 'Another agent\'s work doesn\'t take time from this story.' );
		$paused_at_claim = WallClock::split( 0, 300 * $m, array( array( 0, 'active', '1|dev' ), array( 0, 'paused', '1|dev' ), array( 300 * $m, 'done', '1|lead' ) ), array(), array( array( 0, 100 * $m ) ) );
		$this->assertSame( array( 200, 100 ), array( $paused_at_claim['build_minutes'], $paused_at_claim['waiting_on_tests_minutes'] ), 'Paused the moment it was claimed.' );
	}

	/** Past a few agents their stretches come from one read of the history, the same as each agent's own (DSP-257). */
	public function test_many_agents_are_read_at_once_and_the_same() {
		global $wpdb;
		$whos = array();
		for ( $i = 1; $i <= WallClock::ONE_BY_ONE + 3; $i++ ) {
			$dev = new Actor( $this->omar->user_id, "dev $i" );
			$key = $this->story( "Story $i" );
			Workflow::check_out( $dev, $key );
			if ( $i % 2 ) {
				$this->finish( $dev, $key, time() + 60 * $i );
			}
			$whos[] = WallClock::who( $dev->user_id, "dev $i" );
		}
		$whos[] = WallClock::who( 1, 'never worked' );
		$each   = array();
		foreach ( $whos as $who ) {
			WallClock::busy( $who, $each );
		}
		$all    = array();
		$before = $wpdb->num_queries;
		WallClock::read_busy( $whos, $all );
		$this->assertSame( 3, $wpdb->num_queries - $before, 'The stories, their history and the reviews: no query per agent.' );
		$this->assertNotEmpty( $all[ $whos[0] ] );
		$this->assertEquals( $each, $all );
		foreach ( $whos as $who ) {
			WallClock::busy( $who, $all );
		}
		$this->assertSame( 3, $wpdb->num_queries - $before, 'busy() asks for nothing read already.' );
	}

	public function test_union_minus_and_overlap() {
		$this->assertSame( array( array( 0, 30 ), array( 40, 50 ) ), WallClock::union( array( array( 40, 50 ), array( 0, 10 ), array( 5, 30 ), array( 30, 30 ) ) ) );
		$this->assertSame( array( array( 0, 10 ), array( 20, 25 ), array( 35, 40 ) ), WallClock::minus( array( array( 0, 40 ) ), array( array( 10, 20 ), array( 25, 35 ) ) ) );
		$this->assertSame( array(), WallClock::minus( array( array( 10, 20 ) ), array( array( 0, 30 ) ) ) );
		$this->assertSame( array( array( 10, 20 ), array( 25, 30 ) ), WallClock::overlap( array( array( 0, 30 ) ), array( array( 10, 20 ), array( 25, 40 ) ) ) );
		$this->assertSame( 15, WallClock::total( array( array( 0, 10 ), array( 20, 25 ) ) ) );
	}

	public function test_a_reported_run_defaults_to_the_checked_out_story_and_is_kept_once() {
		$key = $this->story( 'Fix the briefing' );
		$e   = $this->refused( 'invalid', fn() => TestRuns::report( $this->dev, array( 'started_at' => $this->iso( time() - 60 ), 'seconds' => 30 ) ) );
		$this->assertStringContainsString( 'app dev 1 has none checked out or in review', $e->getMessage() );
		Workflow::check_out( $this->dev, $key );
		$r = TestRuns::report( $this->dev, array( 'started_at' => $this->iso( time() - 600 ), 'ended_at' => $this->iso( time() - 60 ), 'passed' => 'failed', 'id' => 'sweep 12', 'command' => 'SECRET=x python3 tools/test_ledger.py run' ) );
		$this->assertSame( array( $key, true, 'Recorded a test run of 9m on ' . $key . '.' ), array( $r['story'], $r['recorded'], $r['happened'] ) );
		$this->assertFalse( TestRuns::report( $this->dev, array( 'key' => $key, 'started_at' => $this->iso( time() - 600 ), 'seconds' => 540, 'id' => 'sweep 12' ) )['recorded'], 'The same id twice is one run.' );
		$row = Db::row( 'SELECT * FROM {test_runs} WHERE ref = %s', 'sweep12' );
		$this->assertSame( array( '540', '0', 'report', 'dev', 'python3 tools/test_ledger.py run', '0' ), array( $row['seconds'], $row['passed'], $row['source'], $row['kind'], $row['command'], $row['tokens_id'] ) );
		$this->assertSame( 1, (int) Db::value( 'SELECT COUNT(*) FROM {test_runs}' ) );

		$this->refused( 'invalid', fn() => TestRuns::report( $this->dev, array( 'started_at' => $this->iso( time() - 60 ) ) ) );
		$this->refused( 'invalid', fn() => TestRuns::report( $this->dev, array( 'ended_at' => $this->iso( time() - 60 ) ) ) );
		$this->refused( 'invalid', fn() => TestRuns::report( $this->dev, array( 'started_at' => $this->iso( time() - 60 ), 'ended_at' => $this->iso( time() - 120 ) ) ) );
		$this->refused( 'invalid', fn() => TestRuns::report( $this->dev, array( 'started_at' => $this->iso( time() ), 'ended_at' => $this->iso( time() + 3600 ) ) ) );
		$this->refused( 'invalid', fn() => TestRuns::report( $this->dev, array( 'started_at' => 'soon', 'seconds' => 5 ) ) );
		$this->refused( 'invalid', fn() => TestRuns::report( $this->dev, array( 'started_at' => $this->iso( time() - 60 ), 'seconds' => 5, 'source' => 'hook' ) ) );
	}

	public function test_a_reported_and_a_background_run_show_on_the_story_page_as_test_time() {
		$key = $this->story( 'Fix the hangar' );
		Workflow::check_out( $this->dev, $key );
		$this->dated_at( time() - self::H ); // checked out through both runs: no waiting
		$call = fn( array $in ) => wp_get_ability( \Dispatch\Abilities::ability_name( 'report_test_run' ) )->execute( $in );
		wp_set_current_user( $this->omar->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		$r = $call( array( 'started_at' => $this->iso( time() - 3000 ), 'seconds' => 1200, 'passed' => true, 'whole' => true, 'command' => 'python3 tools/test_ledger.py run' ) );
		$this->assertIsArray( $r, is_wp_error( $r ) ? $r->get_error_message() : '' );
		$r = $call( array( 'key' => $key, 'started_at' => $this->iso( time() - 1200 ), 'ended_at' => $this->iso( time() - 600 ), 'passed' => false, 'source' => 'background', 'id' => 'toolu_01abc', 'command' => 'bin/test' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertTrue( $r['recorded'] );
		$this->assertSame( array( 'report', 'background' ), array_column( Db::rows( 'SELECT source FROM {test_runs} ORDER BY id' ), 'source' ) );

		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( "/s/$key/" ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$page = ob_get_clean();
		$this->assertMatchesRegularExpression( '#<th>Tests</th><td>2 runs, 30m; whole suite passed [^<]* by app dev 1 \(dev, 20m\)</td>#', $page );
	}

	public function test_a_run_during_a_review_is_a_review_run() {
		$key = $this->story( 'Fix the radar' );
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Done.' );
		Workflow::check_in( $this->dev, $key, 'done', 'Tested.' );
		\Dispatch\Service\Reviews::open( $this->lead, $key );
		TestRuns::report( $this->lead, array( 'started_at' => $this->iso( time() - 120 ), 'seconds' => 60 ) );
		$this->assertSame( 'review', Db::value( 'SELECT kind FROM {test_runs}' ) );
	}

	public function test_the_test_line_names_the_wait() {
		$t = array( 'runs' => 1, 'minutes' => 288, 'dev' => array( 'runs' => 1, 'minutes' => 288 ), 'review' => array( 'runs' => 0, 'minutes' => 0 ), 'whole_runs' => 0, 'whole_passed' => null, 'waiting_minutes' => 48 );
		$this->assertSame( '1 run, 4h 48m, 48m of it waiting with nothing else on; filtered runs only', \DispatchTheme\test_line( $t ) );
	}
}
