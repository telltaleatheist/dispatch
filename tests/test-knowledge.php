<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Knowledge;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * What we know on each story (DSP-25): one summary kept current, every version kept, read first, and standing in
 * for the timeline it sums up.
 */
class Test_Knowledge extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		$this->dev  = new Actor( $this->member()->user_id, 'app dev 1' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		Stories::add( $this->lead, 'SHOP', 'Mechs walk through walls' );
		Estimates::triage( $this->lead, 'SHOP-1', 'bug', 'Done when no mech passes a wall.', '3', 'high', 'Small.', 'SHOP-0' );
		Workflow::check_out( $this->dev, 'SHOP-1' );
	}

	public function test_every_version_is_kept_with_who_and_why() {
		$this->assertNull( Stories::get( $this->dev, 'SHOP-1' )['known'] );
		Knowledge::update( $this->dev, 'SHOP-1', 'The grid is built before the terrain loads.' );
		$this->assertSame( 'note_required', $this->error_code( fn() => Knowledge::update( $this->dev, 'SHOP-1', 'Also in c3m4.' ) ), 'After the first, say what changed.' );
		$this->assertSame( 'invalid', $this->error_code( fn() => Knowledge::update( $this->dev, 'SHOP-1', '  ' ) ) );
		$story = Knowledge::update( $this->lead, 'SHOP-1', "The grid is built before the terrain loads.\nAlso in c3m4.", 'Seen on c3m4.' );
		Knowledge::update( $this->lead, 'SHOP-1', "The grid is built before the terrain loads.\nAlso in c3m4.", 'The same text again.' );
		$this->assertSame( 2, Stories::get( $this->dev, 'SHOP-1' )['known_version'], 'A save that changes nothing makes no version.' );
		$this->assertSame( "The grid is built before the terrain loads.\nAlso in c3m4.", $story['known'] );

		$versions = Knowledge::versions( $this->dev, 'SHOP-1' );
		$this->assertSame( array( 2, 1 ), array_column( $versions, 'version' ), 'Newest first.' );
		$this->assertSame( 'The grid is built before the terrain loads.', $versions[1]['body'], 'The old text is kept.' );
		$this->assertSame( array( 'First written.', 'app dev 1' ), array( $versions[1]['note'], $versions[1]['by']['agent'] ) );
		$this->assertSame( array( 'Seen on c3m4.', 'app lead' ), array( $versions[0]['note'], $versions[0]['by']['agent'] ) );
		$lines = array_values( array_filter( Stories::get( $this->dev, 'SHOP-1' )['timeline'], fn( $e ) => 'known' === $e['kind'] ) );
		$this->assertSame( array( 'What we know, version 1: First written.', 'What we know, version 2: Seen on c3m4.' ), array_column( $lines, 'body' ), 'The timeline gets a line per version, not the text.' );
	}

	public function test_get_story_reads_what_we_know_first_and_only_the_timeline_since() {
		for ( $i = 1; $i <= 8; $i++ ) {
			Entries::log_work( $this->dev, 'SHOP-1', "Dug into step $i." );
		}
		Knowledge::update( $this->dev, 'SHOP-1', 'The cause is build_cgrid running before the terrain loads.' );
		Entries::log_work( $this->dev, 'SHOP-1', 'Moved build_cgrid after level_init.' );

		$story = Stories::get( $this->dev, 'SHOP-1', false );
		$keys  = array_keys( $story );
		$this->assertLessThan( array_search( 'body', $keys, true ), array_search( 'known', $keys, true ), 'What we know comes before the body.' );
		$this->assertSame( array( 'known', 'work' ), array_column( $story['timeline'], 'kind' ), 'Only what came after what we know was saved.' );
		$this->assertGreaterThan( 10, $story['timeline_count'] );
		$this->assertStringContainsString( 'sums up the rest', $story['timeline_cut'] );
		$this->assertCount( $story['timeline_count'], Stories::get( $this->dev, 'SHOP-1', true )['timeline'], 'full: true still gives it all.' );

		$out = $this->call( 'check_out', array( 'key' => 'SHOP-1' ), 'pause_first' );
		$this->assertSame( 'The cause is build_cgrid running before the terrain loads.', $out['known'], 'Starting work brings it too.' );
		$this->assertSame( 'known', $out['timeline'][0]['kind'], 'From what we know on: the pause and the check-out again follow it.' );
	}

	public function test_the_tool_answers_briefly_and_lists_leave_it_out() {
		$out = $this->call( 'edit_story', array( 'key' => 'SHOP-1', 'known' => str_repeat( 'A long picture. ', 200 ) ) );
		$this->assertArrayNotHasKey( 'known', $out, 'The agent just wrote it.' );
		$this->assertSame( 'What we know, version 1: First written.', $out['happened'] );
		$listed = Stories::list( $this->dev, 'SHOP' );
		$this->assertArrayNotHasKey( 'known', $listed[1] );
		$this->assertSame( 1, $listed[1]['known_version'] );
	}

	public function test_the_briefing_gives_the_start_of_what_we_know_about_your_stories() {
		Knowledge::update( $this->dev, 'SHOP-1', 'The cause is build_cgrid. ' . str_repeat( 'More detail. ', 100 ) );
		$claim = Briefing::get( $this->dev, 'SHOP' )['your_claims'][0];
		$this->assertStringStartsWith( 'The cause is build_cgrid.', $claim['known'] );
		$this->assertLessThanOrEqual( Briefing::KNOWN_START + 3, mb_strlen( $claim['known'] ) );
	}

	private function call( string $tool, array $input, string $how = '' ) {
		if ( 'pause_first' === $how ) {
			Workflow::check_in( $this->dev, 'SHOP-1', 'pause', 'Lunch.' );
		}
		wp_set_current_user( $this->dev->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->dev->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, "$tool failed" );
		return $out;
	}

	private function error_code( callable $f ): ?string {
		try {
			$f();
		} catch ( \Dispatch\Error $e ) {
			return $e->slug;
		}
		return null;
	}
}
