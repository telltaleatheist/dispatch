<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\WallClock;
use Dispatch\Service\Workflow;

/** The clock follows the claim and the agent's activity across a restart, not a new check-out (DSP-132). */
class Test_Resume extends Dispatch_TestCase {

	const H = 3600;

	private Actor $omar;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'shop lead' );
		$this->dev  = new Actor( $this->omar->user_id, 'shop dev 1' );
		Projects::create( $this->omar, 'MC', 'Mail campaigns' );
		Projects::create( $this->omar, 'APP', 'Example App' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function story( string $project, string $title ): string {
		$key = Stories::add( $this->omar, $project, $title )['key'];
		Estimates::triage( $this->omar, $key, 'task', 'Done when it works.', '3', 'high', 'Small.', "$project-0" );
		return $key;
	}

	/** The story's clock as if checked out $since seconds ago with its last activity $last seconds ago. */
	private function aged( string $key, int $since, int $last ): int {
		$id = (int) Stories::row( $this->omar, $key )['id'];
		Db::update( 'stories', array( 'active_since' => gmdate( 'Y-m-d H:i:s', time() - $since ), 'first_claimed_at' => gmdate( 'Y-m-d H:i:s', time() - $since ), 'last_activity_at' => gmdate( 'Y-m-d H:i:s', time() - $last ) ), array( 'id' => $id ) );
		Db::update( 'history', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - $since ) ), array( 'object_type' => 'story', 'object_id' => $id ) );
		return $id;
	}

	private function activity( Actor $as, array $in ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		return wp_get_ability( Abilities::ability_name( 'activity' ) )->execute( $in );
	}

	public function test_a_new_session_of_the_same_agent_carries_on_and_its_work_counts_with_no_gap_uncertain() {
		$key = $this->story( 'MC', 'Port the radar' );
		Workflow::check_out( $this->dev, $key );
		// Worked from 6h ago; its session ended 4.5h ago (the hook's last word); a new session starts now.
		$id = $this->aged( $key, 6 * self::H, (int) ( 4.5 * self::H ) );
		$out = $this->activity( $this->dev, array( 'project' => 'MC', 'start' => true ) );
		$this->assertSame( array( array( $key ), array(), array( "You still hold $key; clock resumed. Your work in this session counts toward it: check it in when you stop." ) ), array( $out['resumed'], $out['paused'], $out['lines'] ) );

		$this->assertEqualsWithDelta( time(), strtotime( Stories::row( $this->omar, $key )['active_since'] . ' UTC' ), 5, 'A new stretch starts now.' );
		$this->assertSame( array(), Workflow::activity( $this->dev, false, 'MC' )['lines'], 'Only a session start says so.' );
		$this->assertSame( 0, Workflow::pause_stale(), 'Its activity is now: not quiet.' );
		// An hour of the new session: its stretch began an hour ago.
		Db::update( 'stories', array( 'active_since' => gmdate( 'Y-m-d H:i:s', time() - self::H ) ), array( 'id' => $id ) );
		Db::update( 'history', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - self::H ) ), array( 'id' => (int) Db::value( "SELECT MAX(id) FROM {history} WHERE object_id = %d AND field = 'status'", $id ) ) );
		Entries::log_work( $this->dev, $key, 'Ported.' );
		Workflow::check_in( $this->dev, $key, 'pause', 'Lunch.' );
		$s = Stories::get( $this->omar, $key );
		$this->assertSame( array( 150, false ), array( $s['working_minutes'], $s['time_uncertain'] ), '1.5h before the gap and 1h after it; the 4.5h gap is nobody\'s, and nothing is uncertain.' );

		$moves = array_values( array_filter( History::for_object( 'story', $id ), fn( $h ) => 'status' === $h['field'] ) );
		$pair  = array_slice( $moves, -3, 2 );
		$this->assertSame( array( array( 'active', 'paused', 'shop dev 1' ), array( 'paused', 'active', 'shop dev 1' ) ), array_map( fn( $h ) => array( $h['old_value'], $h['new_value'], $h['agent'] ), $pair ) );
		$this->assertEqualsWithDelta( time() - 4.5 * self::H, strtotime( $pair[0]['created_at'] . ' UTC' ), 5, 'The stretch ended at its last activity.' );
		$this->assertStringContainsString( 'Clock resumed in a new session', implode( "\n", array_column( Db::rows( 'SELECT body FROM {entries} WHERE story_id = %d', $id ), 'body' ) ) );
		$this->assertEqualsWithDelta( 150, WallClock::project( (int) Stories::row( $this->omar, $key )['project_id'] ), 1, 'The project\'s wall clock leaves the gap out too.' );
	}

	public function test_a_short_gap_is_not_split_and_a_paused_story_stays_paused_but_is_named() {
		$active = $this->story( 'MC', 'Port the map' );
		Workflow::check_out( $this->dev, $active );
		$id = $this->aged( $active, 2 * self::H, 10 * 60 );
		$out = Workflow::activity( $this->dev, true, 'MC' );
		$this->assertSame( array( $active ), $out['resumed'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', time() - 2 * self::H ), Stories::row( $this->omar, $active )['active_since'], 'Ten quiet minutes: the stretch goes on.' );
		$this->assertCount( 2, array_filter( History::for_object( 'story', $id ), fn( $h ) => 'status' === $h['field'] ), 'Triaged and checked out: no pause written.' );

		Workflow::check_in( $this->dev, $active, 'pause', 'Waiting on the owner.' );
		$out = Workflow::activity( $this->dev, true, 'MC' );
		$this->assertSame( array( array(), array( $active ) ), array( $out['resumed'], $out['paused'] ) );
		$this->assertStringContainsString( "You hold $active, paused: its clock is stopped until you check it out again", $out['lines'][0] );
		$this->assertSame( 'paused', Stories::row( $this->omar, $active )['status'] );
		$this->assertSame( array(), Workflow::activity( $this->dev, false, 'MC' )['lines'], 'Only a session start says so.' );
	}

	public function test_activity_keeps_a_held_story_from_being_paused_as_quiet_and_touches_only_the_agent_s_own() {
		$mine   = $this->story( 'MC', 'Port the hangar' );
		$other  = $this->story( 'MC', 'Port the shop' );
		$there  = $this->story( 'APP', 'Fix the lance' );
		$dev2   = new Actor( $this->omar->user_id, 'shop dev 2' );
		Workflow::check_out( $this->dev, $mine );
		Workflow::check_out( $dev2, $other );
		$this->aged( $mine, 6 * self::H, 5 * self::H );
		$this->aged( $other, 6 * self::H, 5 * self::H );
		$this->activity( $this->dev, array( 'project' => 'MC' ) );
		$this->assertSame( 1, Workflow::pause_stale(), 'Only the other agent\'s quiet story is paused.' );
		$this->assertSame( array( 'active', 'paused' ), array( Stories::row( $this->omar, $mine )['status'], Stories::row( $this->omar, $other )['status'] ) );

		Workflow::check_in( $this->dev, $mine, 'pause', 'Switching.' );
		Workflow::check_out( $this->dev, $there );
		$this->aged( $there, 6 * self::H, 5 * self::H );
		$this->activity( $this->dev, array( 'project' => 'MC' ) );
		$this->assertSame( 1, Workflow::pause_stale(), 'Another project\'s story isn\'t touched by activity in MC.' );
		Workflow::check_out( $this->dev, $there );
		$this->aged( $there, 6 * self::H, 5 * self::H );
		$this->activity( $this->dev, array() );
		$this->assertSame( 0, Workflow::pause_stale(), 'With no project: every project.' );
	}

	public function test_the_session_briefing_and_the_activity_call_are_the_hook_s_not_tools() {
		$this->assertArrayNotHasKey( 'activity', Abilities::tools() );
		$this->assertArrayHasKey( 'activity', Abilities::hook_tools() );
		$reader = new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' );
		$this->assertWPError( $this->activity( $reader, array( 'start' => true ) ) );
		$this->expectException( \Dispatch\Error::class );
		Workflow::activity( $reader, true );
	}
}
