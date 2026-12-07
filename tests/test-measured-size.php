<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Schema;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Measure;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/** Measured size beside points: the project's unit and total, a story's size, the rate, finish date and burndown (DSP-131). */
class Test_Measured_Size extends Dispatch_TestCase {

	const H = 3600;
	const D = 86400;

	private Actor $omar;
	private Actor $dev;
	private int $dated = 0;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'app lead' );
		$this->dev  = new Actor( $this->omar->user_id, 'app dev 1' );
		Projects::create( $this->omar, 'MC', 'Mail campaigns', '', null, true );
		$this->dated = (int) Db::value( 'SELECT MAX(id) FROM {history}' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function unit(): void {
		Projects::update( $this->omar, 'MC', array( 'size_unit' => 'KB ported', 'size_how' => 'Bytes of the original code the ported functions replace, from the map file.', 'size_total' => '1000' ) );
	}

	private function story( string $title ): string {
		$key = Stories::add( $this->omar, 'MC', $title )['key'];
		Estimates::triage( $this->omar, $key, 'task', 'Done when it matches.', '3', 'high', 'Small.', 'MC-0' );
		return $key;
	}

	/** Dates every history row written since the last call at $t. */
	private function dated_at( int $t ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'history' ) . ' SET created_at = %s WHERE id > %d', gmdate( 'Y-m-d H:i:s', $t ), $this->dated ) );
		$this->dated = (int) Db::value( 'SELECT MAX(id) FROM {history}' );
	}

	private function call( string $tool, array $in, Actor $as ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
	}

	public function test_the_owner_or_lead_sets_the_unit_how_it_is_counted_and_the_total() {
		$this->assertNull( Projects::get( $this->omar, 'MC' )['measured_size'], 'Off until a unit is set.' );
		$this->refused( 'forbidden', fn() => Projects::update( $this->member( 'app dev 2' ), 'MC', array( 'size_unit' => 'functions' ) ) );
		$out = $this->call( 'update_project', array( 'project' => 'MC', 'size_unit' => '  KB   ported ', 'size_how' => 'From the map file.', 'size_total' => 1070.5 ), $this->omar );
		$this->assertSame( array( 'unit' => 'KB ported', 'how' => 'From the map file.', 'total' => 1070.5 ), $out['measured_size'] );
		$this->assertSame( array( 'unit' => 'KB ported', 'how' => 'From the map file.', 'total' => null ), Projects::update( $this->omar, 'MC', array( 'size_total' => '' ) )['measured_size'], '"" takes the total off.' );
		$last = array_slice( History::for_object( 'project', (int) Projects::row( $this->omar, 'MC' )['id'] ), -1 )[0];
		$this->assertSame( array( 'size_total', '1070.50', null ), array( $last['field'], $last['old_value'], $last['new_value'] ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->omar, 'MC', array( 'size_total' => '-5' ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->omar, 'MC', array( 'size_total' => 'lots' ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->omar, 'MC', array( 'size_unit' => str_repeat( 'x', 41 ) ) ) );
		$this->assertStringContainsString( 'Measured size: in KB ported, counted as: From the map file. Give it as size on check_in done.', Briefing::session( $this->dev, 'MC' ) );
	}

	public function test_a_check_in_with_a_size_shows_on_the_story_and_the_lead_can_correct_it() {
		$key = $this->story( 'Port the salvage screen' );
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Ported.' );
		$e = $this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Ported.', 'size' => 12 ), $this->dev );
		$this->assertWPError( $e, 'No unit: nothing to count in.' );
		$this->assertStringContainsString( 'MC has no measured-size unit', $e->get_error_message() );
		$this->assertSame( 'active', Stories::get( $this->omar, $key )['status'], 'Refused before the story moved.' );

		$this->unit();
		$this->assertWPError( $this->call( 'check_in', array( 'key' => $key, 'how' => 'pause', 'note' => 'Lunch.', 'size' => 12 ), $this->dev ), 'A size goes with done.' );
		$out = $this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Ported.', 'size' => '12.5' ), $this->dev );
		$this->assertSame( 'review', $out['status'] );
		$this->assertSame( 12.5, Stories::get( $this->omar, $key )['measured_size'] );

		$this->refused( 'forbidden', fn() => Measure::record( $this->member( 'app dev 2' ), $key, 14 ) );
		$this->call( 'edit_story', array( 'key' => $key, 'size' => 14, 'note' => 'The map file counted the data too.' ), $this->omar );
		$this->assertSame( 14, Stories::get( $this->omar, $key )['measured_size'] );
		$last = array_slice( History::for_object( 'story', (int) Stories::row( $this->omar, $key )['id'] ), -1 )[0];
		$this->assertSame( array( 'measured_size', '12.50', '14.00', 'app lead' ), array( $last['field'], $last['old_value'], $last['new_value'], $last['agent'] ) );

		wp_set_current_user( $this->omar->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( "/s/$key/" ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$this->assertStringContainsString( '<th>Measured size</th><td>14 KB ported</td>', ob_get_clean() );
	}

	public function test_the_rate_finish_date_and_burndown_come_from_fixed_intervals() {
		$this->unit();
		$now = strtotime( '2026-11-30 12:00:00 UTC' );
		$t0  = $now - 21 * self::D;
		// Three stories of 10h each, one a week, closing 40, 60 and 20 KB.
		foreach ( array( array( 'Port the radar', $t0, 40 ), array( 'Port the hangar', $now - 13 * self::D, 60 ), array( 'Port the map', $now - 6 * self::D, 20 ) ) as [ $title, $from, $kb ] ) {
			$key = $this->story( $title );
			$this->dated_at( $t0 - self::D );
			Workflow::check_out( $this->dev, $key );
			$this->dated_at( $from );
			Entries::log_work( $this->dev, $key, 'Ported.' );
			Workflow::check_in( $this->dev, $key, 'done', 'Ported.' );
			Workflow::move( $this->omar, $key, 'done', 'Matches.' );
			$this->dated_at( $from + 10 * self::H );
			Db::update( 'stories', array( 'closed_at' => gmdate( 'Y-m-d H:i:s', $from + 10 * self::H ) ), array( 'id' => Stories::row( $this->omar, $key )['id'] ) );
			Measure::record( $this->omar, $key, $kb );
		}
		$m = Measure::of_project( Projects::row( $this->omar, 'MC' ), $now );
		$in = fn( float $days ) => gmdate( 'Y-m-d', (int) round( $now + $days * self::D ) );
		$this->assertSame( array( 120, 880, 3, 30.0, 4.0, 5.71 ), array( $m['done'], $m['left'], $m['stories'], $m['wall_hours'], $m['rate_per_hour'], $m['per_day'] ), '120 KB in 30 wall-clock hours over 21 days.' );
		// 880 KB left at 120 KB per 21 days; the weeks did 20, 60 and 40 KB, so 30 and 50 KB a week are the slow and fast ends.
		$this->assertSame( array( 'date' => $in( 154 ), 'earliest' => $in( 880 * 7 / 50 ), 'latest' => $in( 880 * 7 / 30 ), 'weeks' => 3 ), $m['finish'] );
		$this->assertSame( array( 1000, 960, 900, 880 ), array_column( $m['burndown'], 'left' ) );
		$this->assertSame( gmdate( 'Y-m-d\TH:i:s\Z', $t0 ), $m['burndown'][0]['at'] );
		$this->assertSame( '120 of 1,000 KB ported done, 880 left; 4 KB ported an hour of wall clock. Finish about ' . \DispatchTheme\day( $in( 154 ) ) . ' (' . \DispatchTheme\day( $in( 123.2 ) ) . ' to ' . \DispatchTheme\day( $in( 880 * 7 / 30 ) ) . ').', \DispatchTheme\measured_line( $m ) );
		$this->assertStringContainsString( '<polyline class="done"', \DispatchTheme\burndown_svg( $m ) );

		// Seen just after the second story closed: 100 KB in 8.5 days, one full week of work, and the third not closed yet.
		$then = $now - 13 * self::D + 12 * self::H;
		$this->assertSame( array( 'date' => gmdate( 'Y-m-d', (int) round( $then + 900 * 8.5 / 100 * self::D ) ), 'earliest' => null, 'latest' => null, 'weeks' => 1 ), Measure::of_project( Projects::row( $this->omar, 'MC' ), $then )['finish'], 'Before two full weeks of work: the date alone.' );
	}

	public function test_without_a_total_the_rate_alone_and_without_a_unit_nothing() {
		$this->assertNull( Measure::of_project( Projects::row( $this->omar, 'MC' ) ) );
		$this->assertArrayNotHasKey( 'measured', Briefing::get( $this->omar, 'MC' ) );
		Projects::update( $this->omar, 'MC', array( 'size_unit' => 'functions' ) );
		$m = Measure::of_project( Projects::row( $this->omar, 'MC' ) );
		$this->assertSame( array( 0, null, null, null, array() ), array( $m['done'], $m['left'], $m['rate_per_hour'], $m['finish'], $m['burndown'] ) );
		$this->assertSame( '0 functions done; no rate until a finished story has a size.', \DispatchTheme\measured_line( Briefing::get( $this->omar, 'MC' )['measured'] ) );
	}
}
