<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Calibration;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Calibration (DSP-42): how long each size really takes, from finished stories' times. Busy time where every stretch
 * measured it; untimed stories left out; uncertain times and low bounds listed but kept out of the figures; a size's
 * median and 85th percentile only from 5 timed stories, and none under 15 in all.
 */
class Test_Calibration extends Dispatch_TestCase {

	private Actor $lead;
	private int $pid;
	private int $stretch = 0;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		$this->pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'APP'" );
	}

	/** A finished story of $points that took $minutes of working time; $set changes its row, $busy adds stretches. */
	private function done( int $points, int $minutes, array $set = array(), array $busy = array() ): string {
		$s  = Stories::add( $this->lead, 'APP', "Took $minutes", '', $set['type'] ?? 'story' );
		$id = (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $this->pid, (int) explode( '-', $s['key'] )[1] );
		unset( $set['type'] );
		Db::update( 'stories', $set + array( 'status' => 'done', 'points' => $points, 'first_claimed_at' => '2026-12-01 10:00:00', 'closed_at' => '2026-12-01 12:00:00', 'active_seconds' => $minutes * 60 ), array( 'id' => $id ) );
		foreach ( $busy as $b ) {
			Db::insert( 'tokens', array( 'project_id' => $this->pid, 'story_id' => $id, 'agent' => 'app dev 1', 'busy_seconds' => $b, 'history_id' => ++$this->stretch, 'created_at' => Db::now() ) );
		}
		return $s['key'];
	}

	public function test_under_fifteen_timed_stories_it_is_the_list_alone() {
		$this->done( 2, 30 );
		$this->done( 2, 40, array( 'time_uncertain' => 1 ) );
		$this->done( 3, 50, array( 'untimed' => 1 ) );
		$this->done( 3, 70, array( 'type' => 'epic' ) );
		Stories::add( $this->lead, 'APP', 'Not finished' );
		$c = Calibration::get( $this->lead, 'APP' );
		$this->assertSame( 1, $c['timed'] );
		$this->assertSame( 'Only 1 timed story so far: too few for figures (they start at 15), so this is the list alone.', $c['note'] );
		$this->assertSame( array( array( 'points' => 2, 'timed' => 1, 'left_out' => 1, 'median_minutes' => null, 'p85_minutes' => null, 'fitted' => null, 'wall' => array( 'stories' => 2, 'median_minutes' => 120, 'average_minutes' => 120 ) ) ), $c['sizes'], 'Wall clock counts the uncertain time too: the calendar is right however the work was timed.' );
		$this->assertNull( $c['curve'], 'No curve under 15 either.' );
		$this->assertSame( array( array( 30, null ), array( 40, 'uncertain' ) ), array_map( fn( $s ) => array( $s['minutes'], $s['left_out'] ), $c['stories'] ), 'Untimed, epics and unfinished stories are left out.' );
	}

	public function test_a_size_shows_its_median_and_85th_percentile_from_five_timed_stories() {
		foreach ( array( 10, 20, 30, 40, 50, 100 ) as $m ) {
			$this->done( 2, $m );
		}
		foreach ( array( 60, 70, 80, 90 ) as $m ) {
			$this->done( 3, $m );
		}
		foreach ( array( 100, 110, 120, 130, 140 ) as $m ) {
			$this->done( 5, $m );
		}
		$low = $this->done( 5, 5, array( 'low_bound' => 1 ) );
		$this->done( 5, 6, array( 'time_uncertain' => 1 ) );
		$c = Calibration::get( $this->lead, 'APP' );
		$this->assertSame( 15, $c['timed'] );
		$this->assertStringStartsWith( 'Median and 85th percentile per size', $c['note'] );
		$this->assertSame( array(
			array( 'points' => 2, 'timed' => 6, 'left_out' => 0, 'median_minutes' => 35, 'p85_minutes' => 63, 'fitted' => null ),
			array( 'points' => 3, 'timed' => 4, 'left_out' => 0, 'median_minutes' => null, 'p85_minutes' => null, 'fitted' => Calibration::from_curve( $c['curve'], 3 ) ),
			array( 'points' => 5, 'timed' => 5, 'left_out' => 2, 'median_minutes' => 120, 'p85_minutes' => 134, 'fitted' => null ),
		), array_map( fn( $z ) => array_diff_key( $z, array( 'wall' => 0 ) ), $c['sizes'] ), 'The low bound and the uncertain time are counted, not in the figures.' );
		$this->assertSame( array( 6, 4, 7 ), array_map( fn( $z ) => $z['wall']['stories'], $c['sizes'] ), 'Wall clock from every finished story of the size.' );
		$this->assertSame( 'low bound', array_column( $c['stories'], 'left_out', 'key' )[ $low ] );
	}

	public function test_busy_time_is_used_where_every_stretch_measured_it() {
		$all  = $this->done( 2, 90, array(), array( 1200, 600 ) );
		$part = $this->done( 2, 80, array(), array( 1200, null ) );
		$none = $this->done( 2, 70 );
		$by   = array_column( Calibration::get( $this->lead, 'APP' )['stories'], null, 'key' );
		$this->assertSame( array( 30, 'busy' ), array( $by[ $all ]['minutes'], $by[ $all ]['measure'] ) );
		$this->assertSame( array( 80, 'working' ), array( $by[ $part ]['minutes'], $by[ $part ]['measure'] ), 'Partly measured: the working time.' );
		$this->assertSame( array( 70, 'working' ), array( $by[ $none ]['minutes'], $by[ $none ]['measure'] ) );
	}

	public function test_percentiles() {
		$this->assertSame( 3, Calibration::percentile( array( 5, 1, 3 ), 50 ) );
		$this->assertSame( 25, Calibration::percentile( array( 10, 40, 20, 30 ), 50 ), 'The middle two\'s mean.' );
		$this->assertSame( 7, Calibration::percentile( array( 7 ), 85 ) );
		$this->assertSame( 44, Calibration::percentile( array( 10, 20, 30, 40, 50 ), 85 ), 'Between the two nearest ranks.' );
	}

	public function test_the_owner_or_lead_marks_a_time_a_low_bound() {
		$k = $this->done( 13, 36 );
		$this->refused( 'forbidden', fn() => Calibration::mark_low_bound( $this->member(), $k, true, 'Read first.' ) );
		$this->refused( 'note_required', fn() => Calibration::mark_low_bound( $this->lead, $k, true, ' ' ) );
		$open = $this->done( 2, 20, array( 'status' => 'review', 'closed_at' => null ) ); // timed, but not Done
		$this->refused( 'wrong_status', fn() => Calibration::mark_low_bound( $this->lead, $open, true, 'Read first.' ) );
		$this->refused( 'wrong_status', fn() => Calibration::mark_low_bound( $this->lead, $this->done( 2, 5, array( 'untimed' => 1 ) ), true, 'Read first.' ) );

		$s = Calibration::mark_low_bound( $this->lead, $k, true, '20 to 40 minutes of reading before the check-out.' );
		$this->assertTrue( $s['low_bound'] );
		$this->assertSame( 'Its time is a low bound: left out of the calibration figures. 20 to 40 minutes of reading before the check-out.', end( $s['timeline'] )['body'] );
		$this->assertSame( 'low bound', Calibration::get( $this->lead, 'APP' )['stories'][0]['left_out'] );
		$this->assertFalse( Calibration::mark_low_bound( $this->lead, $k, false, '' )['low_bound'] );
		$this->assertNull( Calibration::get( $this->lead, 'APP' )['stories'][0]['left_out'] );
	}

	public function test_the_page_the_story_page_and_the_full_briefing() {
		$k = $this->done( 3, 45 );
		$this->assertSame( 1, Briefing::get( $this->lead, 'APP', true )['calibration']['timed'] );
		$this->assertArrayNotHasKey( 'calibration', Briefing::get( $this->lead, 'APP' ), 'Only the full briefing.' );

		wp_set_current_user( $this->lead->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$html = $page( '/p/APP/calibration/' );
		$this->assertStringContainsString( 'Only 1 timed story so far', $html );
		$this->assertStringContainsString( 'Took 45', $html );
		$this->assertStringContainsString( 'Mark its time a low bound', $page( "/s/$k/" ) );

		$this->go_to( home_url( "/s/$k/" ) );
		$to = DispatchTheme\post_redirect( 'story', '', array( '_wpnonce' => wp_create_nonce( "dispatch_low_bound_$k" ), 'dispatch_form' => 'low_bound', 'low' => 'yes', 'note' => 'Read first.' ) );
		$this->assertStringContainsString( 'low_bound_done=', $to );
		$this->assertTrue( Stories::get( $this->lead, $k )['low_bound'] );
		$story = $page( "/s/$k/" );
		$this->assertStringContainsString( '(a low bound: the clock missed some work)', $story );
		$this->assertStringContainsString( 'Not a low bound after all', $story );
		$this->assertStringContainsString( 'low bound, left out', $page( '/p/APP/calibration/' ) );
		$this->go_to( home_url( "/s/$k/" ) );
		$this->assertStringContainsString( 'low_bound_error=', DispatchTheme\post_redirect( 'story', '', array( '_wpnonce' => 'stale', 'dispatch_form' => 'low_bound', 'low' => 'no' ) ) );
	}
}
