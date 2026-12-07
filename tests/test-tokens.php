<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Tokens;
use Dispatch\Service\Workflow;

/**
 * Tokens per story (owner, 2026-11-30): measured by the hook at each check-in, never guessed; stretches add up.
 */
class Test_Tokens extends Dispatch_TestCase {

	private Actor $dev1;
	private Actor $dev2;

	public function set_up() {
		parent::set_up();
		Projects::create( $this->owner(), 'SHOP', 'Web Shop' );
		$this->dev1 = $this->member( 'app dev 1' );
		$this->dev2 = new Actor( $this->dev1->user_id, 'app dev 2' );
		foreach ( array( 1, 2 ) as $i ) {
			Stories::add( $this->dev1, 'SHOP', "Story $i" );
			Estimates::triage( $this->dev1, "SHOP-$i", 'task', 'b', '3', 'high', 'Small.', 'SHOP-0' );
		}
	}

	private function used( int $n ): array {
		return array( 'input' => $n, 'output' => 10 * $n, 'cache_read' => 100 * $n, 'cache_write' => 5 * $n );
	}

	public function test_each_check_in_records_once_and_stretches_add_up() {
		$this->assertNull( Stories::get( $this->dev1, 'SHOP-1' )['tokens'], 'Not measured is null, never a guess.' );
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ) ), 'Still checked out.' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'Lunch.' );
		Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ), 'claude-opus-5-5' );
		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ) ), 'Twice for one check-in.' );

		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'done', 'Fixed.' );
		$out = Tokens::record( $this->dev1, 'SHOP-1', $this->used( 2 ), 'claude-opus-5-5,claude-haiku-5-5', true );
		$this->assertSame( array( 'input' => 3, 'output' => 30, 'cache_read' => 300, 'cache_write' => 15, 'stretches' => 2,
			'models' => array( 'claude-opus-5-5', 'claude-haiku-5-5' ), 'uncertain' => true, 'dispatch' => null, 'busy_minutes' => null, 'busy_stretches' => 0 ), $out['tokens'] );
		$this->assertSame( $out['tokens'], Stories::get( $this->dev1, 'SHOP-1' )['tokens'] );
	}

	public function test_only_the_agent_who_checked_it_in_records() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'hand_back', 'Not mine.' );
		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->dev2, 'SHOP-1', $this->used( 1 ) ) );
		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->dev1, 'SHOP-2', $this->used( 1 ) ) );
		Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ) );
	}

	public function test_an_older_check_in_cannot_be_filled_in_after_a_newer_one() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'One.' );
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'Two.' );
		Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ) );
		$this->refused( 'nothing_to_record', fn() => Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ) ), 'The first stretch was never sent; it stays unmeasured.' );
	}

	public function test_numbers_must_be_whole_and_not_negative() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'n' );
		foreach ( array( -1, '1.5', 'lots', Tokens::MAX + 1 ) as $bad ) {
			$this->refused( 'invalid', fn() => Tokens::record( $this->dev1, 'SHOP-1', array( 'output' => $bad ) + $this->used( 1 ) ) );
		}
		$this->assertSame( 7, Tokens::record( $this->dev1, 'SHOP-1', array( 'input' => '7' ) + $this->used( 1 ) )['tokens']['input'] );
	}

	public function test_the_hook_call_is_rest_only_not_an_agent_tool() {
		$this->assertArrayNotHasKey( 'record_tokens', Abilities::tools(), 'Agents never report tokens themselves.' );
		$this->assertNotNull( wp_get_ability( Abilities::ability_name( 'record_tokens' ) ) );
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'n' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		wp_set_current_user( $this->dev1->user_id );
		$out = wp_get_ability( Abilities::ability_name( 'record_tokens' ) )->execute( array( 'key' => 'SHOP-1', 'models' => 'claude-opus-5-5' ) + $this->used( 4 ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( 40, $out['tokens']['output'] );
	}

	public function test_busy_time_adds_up_per_story_beside_working_time() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'Lunch.' );
		Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ) ); // an older hook: not measured
		$this->assertNull( Stories::get( $this->dev1, 'SHOP-1' )['busy_minutes'], 'Never measured: null, not 0.' );

		foreach ( array( 1500, 1210 ) as $busy ) {
			Workflow::check_out( $this->dev1, 'SHOP-1' );
			Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'n' );
			$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
			wp_set_current_user( $this->dev1->user_id );
			$out = wp_get_ability( Abilities::ability_name( 'record_tokens' ) )->execute( array( 'key' => 'SHOP-1', 'busy_seconds' => $busy ) + $this->used( 1 ) );
			unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
			$this->assertNotWPError( $out );
		}
		$story = Stories::get( $this->dev1, 'SHOP-1' );
		$this->assertSame( 45, $story['busy_minutes'], '2,710 seconds over two stretches.' );
		$this->assertSame( array( 3, 2 ), array( $story['tokens']['stretches'], $story['tokens']['busy_stretches'] ) );
		$this->assertArrayHasKey( 'working_minutes', $story, 'Working time stays as it is, beside it.' );
		$this->refused( 'invalid', fn() => Tokens::record( $this->dev1, 'SHOP-1', $this->used( 1 ), '', false, null, '', -5 ) );

		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/s/SHOP-1/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( '<tr><th>Busy</th><td>45m (some stretches not measured)</td></tr>', $html );
	}

	/** Check SHOP-$n out and in as $who, and record a stretch with Dispatch's share. */
	private function stretch( Actor $who, int $n, ?int $dispatch, string $session ): array {
		Workflow::check_out( $who, "SHOP-$n" );
		Workflow::check_in( $who, "SHOP-$n", 'hand_back', 'n' );
		return Tokens::record( $who, "SHOP-$n", $this->used( 1 ), '', false, $dispatch, $session );
	}

	public function test_dispatch_s_share_adds_up_on_the_story_and_stays_null_when_never_counted() {
		$this->stretch( $this->dev1, 1, null, 's1' );
		$this->assertNull( Stories::get( $this->dev1, 'SHOP-1' )['tokens']['dispatch'], 'An old hook that counted nothing is not a share of 0.' );
		$this->assertNull( Tokens::dispatch_cost( $this->project_id() ) );
		$this->stretch( $this->dev1, 1, 1200, 's1' );
		$this->assertSame( 1500, $this->stretch( $this->dev1, 1, 300, 's2' )['tokens']['dispatch'] );
		$this->refused( 'invalid', fn() => $this->stretch( $this->dev1, 2, -5, 's1' ) );
	}

	public function test_the_project_cost_averages_per_stretch_and_per_story_against_the_budget() {
		$this->stretch( $this->dev1, 1, 3000, 'sess-a' );
		$this->stretch( $this->dev1, 2, 1000, 'sess-a' );   // the same session, another story: another stretch
		$this->stretch( $this->dev2, 1, 2000, 'sess-b' );
		$this->stretch( $this->dev2, 2, null, 'sess-c' );   // not counted: left out of both averages
		$this->assertSame( array( 'per_stretch' => 2000, 'per_story' => 3000, 'budget' => 5000, 'over_budget' => false, 'stretches' => 3, 'stretches_over_budget' => 0, 'stories' => 2, 'estimate' => true ),
			Tokens::dispatch_cost( $this->project_id() ) );
		$this->stretch( $this->dev2, 2, 14000, 'sess-b' );
		$cost = Tokens::dispatch_cost( $this->project_id() );
		$this->assertSame( array( 5000, 10000, false, 1 ), array( $cost['per_stretch'], $cost['per_story'], $cost['over_budget'], $cost['stretches_over_budget'] ), 'At the budget is not over it; the one big stretch is.' );
		$this->stretch( $this->dev2, 2, 5004, 'sess-b' );
		$this->assertTrue( Tokens::dispatch_cost( $this->project_id() )['over_budget'] );
		$cost = Tokens::dispatch_cost( $this->project_id() );
		$this->assertSame( $cost, \Dispatch\Service\Briefing::get( $this->dev1, 'SHOP' )['dispatch_cost'] );
	}

	public function test_one_standing_session_through_many_stories_is_many_stretches() {
		foreach ( array( 1 => 4000, 2 => 5000 ) as $n => $dispatch ) { // 5,000 is at the budget, not over it
			$this->stretch( $this->dev1, $n, 4000, 'f3fd5334' );
			$this->stretch( $this->dev1, $n, $dispatch, 'f3fd5334' );
		}
		$cost = Tokens::dispatch_cost( $this->project_id() );
		$this->assertSame( array( 4250, 8500, false, 4, 0 ), array( $cost['per_stretch'], $cost['per_story'], $cost['over_budget'], $cost['stretches'], $cost['stretches_over_budget'] ), 'Not 17,000 for one session.' );
	}

	public function test_the_hook_call_carries_the_share_and_the_session() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'n' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		wp_set_current_user( $this->dev1->user_id );
		wp_get_ability( Abilities::ability_name( 'record_tokens' ) )->execute( array( 'key' => 'SHOP-1', 'dispatch' => 4321, 'session' => 'f3fd5334-d56e' ) + $this->used( 1 ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( 4321, Tokens::dispatch_cost( $this->project_id() )['per_stretch'] );
		$this->assertSame( 'f3fd5334-d56e', \Dispatch\Db::value( 'SELECT session FROM {tokens}' ) );
	}

	public function test_the_1_hour_cache_writes_are_kept_apart_and_null_when_not_told() {
		$row = function ( string $key, array $extra ) {
			Workflow::check_out( $this->dev1, $key );
			Workflow::check_in( $this->dev1, $key, 'pause', 'n' );
			$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
			wp_set_current_user( $this->dev1->user_id );
			$r = wp_get_ability( Abilities::ability_name( 'record_tokens' ) )->execute( array( 'key' => $key ) + $extra + $this->used( 1 ) );
			unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
			$this->assertIsArray( $r, wp_json_encode( $r ) );
			return \Dispatch\Db::value( 'SELECT cache_write_1h FROM {tokens} ORDER BY id DESC LIMIT 1' );
		};
		$this->assertSame( '4', $row( 'SHOP-1', array( 'cache_write_1h' => 4 ) ) );
		$this->assertNull( $row( 'SHOP-2', array() ), 'Not told: null, priced as 5-minute writes.' );
		$this->assertSame( '5', $row( 'SHOP-1', array( 'cache_write_1h' => 99 ) ), 'Never more than the writes.' );
		$this->refused( 'invalid', fn() => Tokens::record( $this->dev1, 'SHOP-2', $this->used( 1 ) + array( 'cache_write_1h' => -1 ) ) );
	}

	private function project_id(): int {
		return (int) \Dispatch\Db::value( "SELECT id FROM {projects} WHERE pkey = 'SHOP'" );
	}
}
