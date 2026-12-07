<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Calibration;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/** A re-scope: the work changed after it started, recorded apart from the first estimate, and calibration uses it (DSP-133). */
class Test_Rescope extends Dispatch_TestCase {

	private Actor $omar;
	private int $pid;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'app lead' );
		Projects::create( $this->omar, 'MC', 'Mail campaigns' );
		$this->pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'MC'" );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function call( string $tool, array $in, Actor $as ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
	}

	private function page( string $path ): string {
		wp_set_current_user( $this->omar->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( $path ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	public function test_the_holder_or_lead_records_a_re_scope_each_from_the_size_it_had_and_the_first_estimate_stays() {
		$key = Stories::add( $this->omar, 'MC', 'Port the mission scripts' )['key'];
		Estimates::triage( $this->omar, $key, 'task', 'Done when they run.', '8', 'medium', 'About 120 functions.', 'MC-0' );
		$dev = $this->member( 'app dev 2' );
		$e   = $this->call( 'edit_story', array( 'key' => $key, 'points' => '13', 'reason' => 'More.', 'rescope' => true ), $this->omar );
		$this->assertWPError( $e, 'Not started: a new estimate, not a re-scope.' );
		$this->assertStringContainsString( 'give it a new estimate instead', $e->get_error_message() );

		Workflow::check_out( $dev, $key );
		$e = $this->call( 'edit_story', array( 'key' => $key, 'points' => '13', 'confidence' => 'high', 'reason' => 'Bigger.' ), $dev );
		$this->assertStringContainsString( 're-scope it: rescope: true', $e->get_error_message(), 'A plain new estimate is still refused, and says what to do.' );
		$this->refused( 'forbidden', fn() => Estimates::rescope( $this->member( 'app dev 3' ), $key, '13', 'Bigger.' ) );
		$this->refused( 'invalid', fn() => Estimates::rescope( $dev, $key, '8', 'Same.' ) );
		$this->refused( 'invalid', fn() => Estimates::rescope( $dev, $key, '12', 'Not on the scale.' ) );

		$this->call( 'edit_story', array( 'key' => $key, 'points' => '13', 'reason' => 'About 200 functions, not 120.', 'rescope' => true ), $dev );
		$s = Stories::get( $this->omar, $key );
		$this->assertSame( array( 8, 'medium', 'About 120 functions.', array( 'from' => 8, 'to' => 13, 'reason' => 'About 200 functions, not 120.' ) ), array( $s['points'], $s['confidence'], $s['estimate_reason'], $s['rescoped'] ) );

		$this->call( 'edit_story', array( 'key' => $key, 'points' => '21', 'reason' => 'About 330 functions.', 'rescope' => true ), $this->omar );
		$s = Stories::get( $this->omar, $key );
		$this->assertSame( array( 8, array( 'from' => 13, 'to' => 21, 'reason' => 'About 330 functions.' ) ), array( $s['points'], $s['rescoped'] ), 'The latest, from the size it had then.' );
		$bodies = array_column( Db::rows( "SELECT body FROM {entries} WHERE story_id = %d AND kind = 'estimate' ORDER BY id", (int) Stories::row( $this->omar, $key )['id'] ), 'body' );
		$this->assertSame( array( 'Re-scoped 8 to 13: About 200 functions, not 120.', 'Re-scoped 13 to 21: About 330 functions. (first estimated at 8)' ), array_slice( $bodies, -2 ) );
		$last = array_slice( array_filter( History::for_object( 'story', (int) Stories::row( $this->omar, $key )['id'] ), fn( $h ) => 'rescoped_points' === $h['field'] ), -1 )[0];
		$this->assertSame( array( '13', '21', 'app lead' ), array( $last['old_value'], $last['new_value'], $last['agent'] ) );

		$this->assertStringContainsString( '<th>Re-scoped</th><td>re-scoped 13 to 21: About 330 functions.</td>', $this->page( "/s/$key/" ) );
	}

	public function test_an_epic_has_nothing_to_re_scope() {
		$this->refused( 'invalid', fn() => Estimates::rescope( $this->omar, 'MC-0', '5', 'No.' ) );
	}

	/** A finished, timed story of $points (re-scoped to $to) that took $minutes. */
	private function done( int $points, int $minutes, ?int $to = null ): string {
		$key = Stories::add( $this->omar, 'MC', "Took $minutes" )['key'];
		Db::update( 'stories', array( 'status' => 'done', 'points' => $points, 'rescoped_points' => $to, 'rescope_reason' => $to ? 'It grew.' : null, 'first_claimed_at' => '2026-12-01 10:00:00', 'closed_at' => '2026-12-01 12:00:00', 'active_seconds' => $minutes * 60 ), array( 'project_id' => $this->pid, 'number' => (int) explode( '-', $key )[1] ) );
		return $key;
	}

	public function test_calibration_counts_a_re_scoped_story_at_its_new_size_and_tells_it_apart_from_a_mis_estimate() {
		foreach ( array( 50, 55, 60, 65, 70 ) as $m ) {
			$this->done( 3, $m );
		}
		foreach ( array( 100, 110, 120, 130, 140 ) as $m ) {
			$this->done( 8, $m );
		}
		$grew = $this->done( 3, 125, 8 );
		$this->assertNull( Calibration::get( $this->omar, 'MC' )['misestimated'], 'Under 15 timed: no figures, no judgment.' );
		foreach ( array( 300, 310, 320 ) as $m ) {
			$this->done( 13, $m );
		}
		$this->done( 3, 200 );
		$this->done( 3, 20 );

		$c = Calibration::get( $this->omar, 'MC' );
		$this->assertSame( 16, $c['timed'] );
		$row = array_column( $c['stories'], null, 'key' )[ $grew ];
		$this->assertSame( array( 8, 3, true ), array( $row['points'], $row['estimated'], $row['rescoped'] ) );
		$eight = array_column( $c['sizes'], null, 'points' )[8];
		$this->assertSame( array( 6, 123 ), array( $eight['timed'], $eight['median_minutes'] ), 'Counted with the 8s: its 125 minutes is in their median.' );
		$this->assertSame( 2, $c['misestimated'], 'The 200 and the 20 against the other 3s; the re-scoped one isn\'t a mis-estimate.' );
		$this->assertSame( 1, $c['rescoped'] );
		$id = (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $this->pid, (int) explode( '-', $grew )[1] );
		Db::insert( 'tokens', array( 'project_id' => $this->pid, 'story_id' => $id, 'kind' => 'dev', 'agent' => 'app dev 1', 'input' => 800, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0, 'history_id' => 1, 'created_at' => Db::now() ) );
		$this->assertSame( 100, Calibration::get( $this->omar, 'MC' )['tokens']['by_type'][0]['per_point'], 'Tokens per point at its new size: 800 over 8, not 3.' );
		$this->assertStringContainsString( '1 re-scoped (counted at their new size); 2 mis-estimated (under half or over twice their size&#039;s typical time).', $this->page( '/p/MC/calibration/' ) );
		$this->assertStringContainsString( 're-scoped from 3', $this->page( '/p/MC/calibration/' ) );
	}

	public function test_a_story_is_judged_against_its_size_without_itself_and_by_the_curve_when_its_size_has_too_few() {
		$timed = array();
		foreach ( array( 10, 10, 10, 10, 10 ) as $m ) {
			$timed[] = array( 'points' => 1, 'minutes' => $m, 'rescoped' => false );
		}
		$timed[] = array( 'points' => 1, 'minutes' => 21, 'rescoped' => false );
		$this->assertSame( 1, Calibration::misestimated( $timed ), 'Over twice the other 1s\' 10: with itself in, the median would still be 10.' );
		$timed[5]['rescoped'] = true;
		$this->assertSame( 0, Calibration::misestimated( $timed ), 'A re-scoped story is never a mis-estimate.' );
		$split = array_map( fn( $m ) => array( 'points' => 1, 'minutes' => $m, 'rescoped' => false ), array( 10, 10, 10, 24, 24, 24 ) );
		$this->assertSame( 6, Calibration::misestimated( $split ), 'Each against the other five: a 10 against 24, a 24 against 10. With itself in, the bar would be 17 and none would be.' );

		$curve = array(
			array( 'points' => 1, 'minutes' => 10, 'rescoped' => false ),
			array( 'points' => 1, 'minutes' => 10, 'rescoped' => false ),
			array( 'points' => 2, 'minutes' => 20, 'rescoped' => false ),
			array( 'points' => 2, 'minutes' => 20, 'rescoped' => false ),
			array( 'points' => 4, 'minutes' => 200, 'rescoped' => false ),
		);
		$this->assertSame( 0, Calibration::misestimated( array_slice( $curve, 0, 4 ) ), 'On the curve the others make.' );
		$this->assertSame( 1, Calibration::misestimated( $curve ), 'Ten times the curve the others make at 4 points.' );
	}
}
