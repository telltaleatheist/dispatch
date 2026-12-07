<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Team;
use Dispatch\Service\Workflow;

/**
 * Who's on what (DSP-31): each agent holding a story, since when, and its last activity; get_team, the briefing's
 * team and the strip on the board.
 */
class Test_Team extends Dispatch_TestCase {

	private Actor $dev1;
	private Actor $dev2;

	public function set_up() {
		parent::set_up();
		Projects::create( $this->owner(), 'SHOP', 'Web Shop' );
		$this->dev1 = $this->member( 'app dev 1' );
		$this->dev2 = new Actor( $this->dev1->user_id, 'app dev 2' );
		for ( $i = 1; $i <= 4; $i++ ) {
			Stories::add( $this->dev1, 'SHOP', "Story $i" );
			Estimates::triage( $this->dev1, "SHOP-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'SHOP-0' );
		}
	}

	/** Sets a story's claim times back, as if it had been held for a while. */
	private function age( string $key, int $held, int $quiet ): void {
		$n = (int) explode( '-', $key )[1];
		Db::update( 'stories', array(
			'claimed_at'       => gmdate( 'Y-m-d H:i:s', time() - $held * 60 ),
			'last_activity_at' => gmdate( 'Y-m-d H:i:s', time() - $quiet * 60 ),
		), array( 'project_id' => Projects::row( $this->dev1, 'SHOP' )['id'], 'number' => $n ) );
	}

	public function test_nobody_holds_anything_at_first() {
		$this->assertSame( array(), Team::get( $this->dev1, 'SHOP' ) );
	}

	public function test_each_agent_with_what_it_holds_since_when_and_its_last_activity() {
		Workflow::check_out( $this->dev1, 'SHOP-1' );
		Workflow::check_in( $this->dev1, 'SHOP-1', 'pause', 'Back later.' );
		Workflow::check_out( $this->dev1, 'SHOP-2' );
		Workflow::check_out( $this->dev2, 'SHOP-3' );
		Workflow::check_in( $this->dev2, 'SHOP-3', 'pause', 'Waiting.' );
		Workflow::check_out( $this->dev2, 'SHOP-4' );
		Workflow::check_in( $this->dev2, 'SHOP-4', 'done', 'Done.' ); // in Review: handed in, not held
		$this->age( 'SHOP-1', 300, 2 ); // the paused one was touched last: a comment, say
		$this->age( 'SHOP-2', 90, 5 );
		$this->age( 'SHOP-3', 60, 0 ); // heard from more lately than dev 1, but nothing checked out

		$team = Team::get( $this->dev1, 'SHOP' );
		$this->assertSame( array( 'app dev 1', 'app dev 2' ), array_column( $team, 'agent' ), 'The agent with something checked out comes first.' );

		$one = $team[0];
		$this->assertSame( 'SHOP-2', $one['working_on'] );
		$this->assertSame( array( 'SHOP-2', 'SHOP-1' ), array_column( $one['stories'], 'key' ), 'The checked-out story first, then the paused one.' );
		$this->assertSame( array( 'active', 'paused' ), array_column( $one['stories'], 'status' ) );
		$this->assertEqualsWithDelta( 90, $one['held_minutes'], 1, 'Held since the checked-out story was taken.' );
		$this->assertEqualsWithDelta( 2, $one['quiet_minutes'], 1, 'Last heard from on any story it holds.' );
		$this->assertSame( get_userdata( $this->dev1->user_id )->display_name, $one['user'] );

		$two = $team[1];
		$this->assertNull( $two['working_on'], 'All it holds is paused.' );
		$this->assertSame( array( 'SHOP-3' ), array_column( $two['stories'], 'key' ), 'A story in Review is handed in, not held.' );
		$this->assertEqualsWithDelta( 0, $two['quiet_minutes'], 1 );
	}

	public function test_the_tool_and_the_briefing_give_the_same_list() {
		Workflow::check_out( $this->dev1, 'SHOP-2' );
		$this->assertTrue( Abilities::tools()['get_briefing']['readonly'] );
		$team = Team::get( $this->dev2, 'SHOP' );
		wp_set_current_user( $this->dev2->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->dev2->agent;
		$this->assertSame( array( 'team' => $team ), wp_get_ability( Abilities::ability_name( 'get_briefing' ) )->execute( array( 'project' => 'SHOP', 'only' => 'team' ) ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( 'SHOP-2', $team[0]['working_on'] );
		$this->assertSame( $team, Briefing::get( $this->dev2, 'SHOP' )['team'] );
	}

	public function test_the_board_shows_a_card_per_agent_working_or_paused_with_what_it_holds() {
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( $this->dev1->user_id );
		$page = function () {
			$this->go_to( home_url( '/p/SHOP/?view=all' ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$this->assertStringContainsString( 'No agent holds a story here right now.', $page() );

		Workflow::check_out( $this->dev2, 'SHOP-3' );
		$this->age( 'SHOP-3', 135, 1 );
		$hold = function ( string $key, string $agent, string $status, int $quiet ): void {
			Db::update( 'stories', array(
				'status'           => $status,
				'claimed_by_user'  => $this->dev1->user_id,
				'claimed_by_agent' => $agent,
			), array( 'project_id' => Projects::row( $this->dev1, 'SHOP' )['id'], 'number' => (int) explode( '-', $key )[1] ) );
			$this->age( $key, $quiet + 30, $quiet );
		};
		$hold( 'SHOP-1', 'app dev 1', 'paused', 106 ); // an hour and 46 minutes ago: amber
		$hold( 'SHOP-2', 'app dev 1', 'paused', 200 );
		$hold( 'SHOP-4', 'app dev 3', 'blocked', 18 * 60 ); // 18 hours: grey, and holding 12
		for ( $i = 5; $i <= 15; $i++ ) {
			Stories::add( $this->dev1, 'SHOP', "Story $i" );
			$hold( "SHOP-$i", 'app dev 3', 'paused', 20 * 60 );
		}
		$html = $page();
		$this->assertStringContainsString( esc_html( "Who's working" ), $html );
		$this->assertStringNotContainsString( esc_html( "Who's on what" ), $html );
		preg_match_all( '#<div class="agent">.*?<div class="holds">\s*(.*?)\s*</div>#s', $html, $cards );
		$this->assertCount( 3, $cards[0], 'A card per agent, the one working first.' );
		[ $working, $paused, $cold ] = $cards[0];

		$this->assertStringContainsString( '<span class="dot live" aria-hidden="true"></span><b class="name display"', $working );
		$this->assertMatchesRegularExpression( '#>app dev 2</b><span class="state">working, 2h 1[56]m</span>#', $working );
		$this->assertMatchesRegularExpression( '#<a class="key" href="[^"]*/s/SHOP-3/">SHOP-3</a> Story 3#', $working );
		$this->assertSame( 'Holds only this one', $cards[1][0] );

		$this->assertStringContainsString( '<span class="dot idle"', $paused, 'Stopped under a few hours ago.' );
		$this->assertMatchesRegularExpression( '#>app dev 1</b><span class="state">paused 1h 4[67]m ago</span>#', $paused );
		$this->assertMatchesRegularExpression( '#>SHOP-1</a> Story 1#', $paused, 'The one it touched last.' );
		$this->assertSame( 'Also holds 1 more', $cards[1][1] );

		$this->assertStringContainsString( '<span class="dot cold"', $cold );
		$this->assertMatchesRegularExpression( '#>app dev 3</b><span class="state">blocked 18h ago</span>#', $cold );
		$this->assertSame( 'Also holds <span class="heavy">11 more</span>, which keeps them from anyone else', $cards[1][2], 'Red over 10.' );
		$this->assertStringNotContainsString( 'No agent holds a story', $html );
	}
}
