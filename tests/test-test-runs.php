<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Calibration;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Reviews;
use Dispatch\Service\Stories;
use Dispatch\Service\TestRuns;
use Dispatch\Service\Tokens;
use Dispatch\Service\Workflow;

/**
 * How long tests take (DSP-120): the hook sends each stretch's test runs with its tokens, and the story and the
 * calibration page show them, dev and review apart.
 */
class Test_Test_Runs extends Dispatch_TestCase {

	private Actor $dev;
	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		$this->dev = $this->member( 'app dev 1' );
		Stories::add( $this->dev, 'SHOP', 'A fix' );
		Estimates::triage( $this->lead, 'SHOP-1', 'bug', 'b', '2', 'high', 'Small.', 'SHOP-0' );
		Workflow::check_out( $this->dev, 'SHOP-1' );
		Workflow::check_in( $this->dev, 'SHOP-1', 'done', 'Built.' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function used(): array {
		return array( 'input' => '1', 'output' => '1', 'cache_read' => '1', 'cache_write' => '1' );
	}

	/** The hook's call, as it sends it. */
	private function send( Actor $as, array $tests, bool $review = false ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		$in = $this->used() + array( 'key' => 'SHOP-1', 'tests' => wp_json_encode( $tests ) ) + ( $review ? array( 'review' => true ) : array() );
		return wp_get_ability( Abilities::ability_name( 'record_tokens' ) )->execute( $in );
	}

	public function test_a_stretch_s_test_runs_are_kept_and_the_story_shows_them_dev_and_review_apart() {
		$this->assertNull( Stories::get( $this->lead, 'SHOP-1' )['tests'], 'None measured: null, never a guess.' );
		$out = $this->send( $this->dev, array(
			array( 'command' => 'bin/test --filter Test_A', 'seconds' => 30, 'whole' => false, 'passed' => false, 'at' => '2026-12-01T10:00:00Z' ),
			array( 'command' => 'API_TOKEN=s3cret bin/test', 'seconds' => 600, 'whole' => true, 'passed' => true, 'at' => '2026-12-01T10:20:00Z' ),
			array( 'command' => 'bin/test', 'seconds' => 590, 'whole' => true, 'passed' => null, 'at' => '2026-12-01T11:00:00Z' ),
		) );
		$this->assertNotWPError( $out );
		$this->assertSame( 3, $out['test_runs'] );
		$t = Stories::get( $this->lead, 'SHOP-1' )['tests'];
		$this->assertSame( array( 3, 20, 2 ), array( $t['runs'], $t['minutes'], $t['whole_runs'] ) );
		$this->assertSame( array( 'runs' => 3, 'minutes' => 20 ), $t['dev'] );
		$this->assertSame( array( 'runs' => 0, 'minutes' => 0 ), $t['review'] );
		$this->assertSame( array( '2026-12-01T10:20:00Z', 'app dev 1', 'dev', 'bin/test', 10 ), array_values( $t['whole_passed'] ), 'The last whole suite known to pass; a run whose outcome is unknown is not one. The variable set before it is gone.' );
		$this->assertStringNotContainsString( 's3cret', wp_json_encode( \Dispatch\Db::rows( 'SELECT * FROM {test_runs}' ) ) );

		Reviews::open( $this->lead, 'SHOP-1' );
		Workflow::check_in( $this->lead, 'SHOP-1', 'review', 'Ran the suite.' );
		$this->assertNotWPError( $this->send( $this->lead, array( array( 'command' => 'bin/test', 'seconds' => 590, 'whole' => true, 'passed' => true, 'at' => '2026-12-01T12:00:00Z' ) ), true ) );
		$t = Stories::get( $this->lead, 'SHOP-1' )['tests'];
		$this->assertSame( array( 'runs' => 1, 'minutes' => 10 ), $t['review'] );
		$this->assertSame( array( 'app lead', 'review' ), array( $t['whole_passed']['agent'], $t['whole_passed']['kind'] ) );
		$this->assertSame( '4 runs, 30m (dev 3, 20m; review 1, 10m); whole suite passed ' . DispatchTheme\when( '2026-12-01T12:00:00Z' ) . ' by app lead (review, 10m)', DispatchTheme\test_line( $t ) );
	}

	public function test_bad_runs_are_refused_with_the_tokens() {
		$this->assertWPError( $this->send( $this->dev, array( array( 'command' => 'bin/test', 'seconds' => -1 ) ) ) );
		$this->assertWPError( $this->send( $this->dev, array( 'not' => 'a list' ) ) );
		$this->assertWPError( wp_get_ability( Abilities::ability_name( 'record_tokens' ) )->execute( $this->used() + array( 'key' => 'SHOP-1', 'tests' => '[{"seconds": 1' ) ), 'Not JSON.' );
		$this->assertNull( Stories::get( $this->lead, 'SHOP-1' )['tokens'], 'Nothing kept: the tokens wait for a good call.' );
		$this->assertNotWPError( $this->send( $this->dev, array() ) );
		$this->assertNull( Stories::get( $this->lead, 'SHOP-1' )['tests'] );
	}

	public function test_a_project_names_its_test_commands_and_the_hook_gets_them_at_session_start() {
		$this->assertSame( TestRuns::DEFAULTS, Projects::get( $this->lead, 'SHOP' )['test_commands'] );
		Projects::update( $this->dev, 'SHOP', array( 'test_commands' => 'make check, ./run-tests.sh,make check' ) );
		$this->assertSame( array( 'make check', './run-tests.sh' ), Projects::get( $this->lead, 'SHOP' )['test_commands'] );
		wp_set_current_user( $this->dev->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->dev->agent;
		$this->assertSame( array( 'make check', './run-tests.sh' ), wp_get_ability( Abilities::ability_name( 'session_briefing' ) )->execute( array( 'project' => 'SHOP' ) )['test_commands'] );
		$this->assertNotWPError( wp_get_ability( Abilities::ability_name( 'update_project' ) )->execute( array( 'project' => 'SHOP', 'test_commands' => '' ) ) );
		$this->assertSame( TestRuns::DEFAULTS, Projects::get( $this->lead, 'SHOP' )['test_commands'], '"" is the usual ones again.' );
		$this->refused( 'invalid', fn() => Projects::update( $this->dev, 'SHOP', array( 'test_commands' => 'bin/test | tail' ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->dev, 'SHOP', array( 'test_commands' => 'x; rm -rf /' ) ) );
	}

	public function test_the_hook_knows_the_same_usual_commands() {
		preg_match( '/^DEFAULT_TEST_COMMANDS = \((.*?)\)  #/ms', \Dispatch\Installer::payload( 'dispatch-tokens.py' ), $m );
		preg_match_all( '/"([^"]+)"/', $m[1] ?? '', $hook );
		$this->assertSame( TestRuns::DEFAULTS, $hook[1] );
	}

	public function test_the_calibration_page_shows_test_time_by_type() {
		$this->send( $this->dev, array( array( 'command' => 'bin/test', 'seconds' => 1200, 'whole' => true, 'passed' => true ) ) );
		$this->assertSame( array(), Calibration::get( $this->lead, 'SHOP' )['tests'], 'Only finished stories.' );
		Workflow::move( $this->lead, 'SHOP-1', 'done', 'Checked.' );
		$row = Calibration::get( $this->lead, 'SHOP' )['tests'][0];
		$this->assertSame( array( 'bug', 1, 1, 1.0, 1, 10.0, 0.0 ), array( $row['type'], $row['stories'], $row['tested'], $row['runs_per_story'], $row['whole_runs'], $row['test_minutes_per_point'], $row['review_test_minutes_per_point'] ) );
	}
}
