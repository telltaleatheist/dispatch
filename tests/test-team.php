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
		Projects::create( $this->owner(), 'MW3', 'MechWarrior 3' );
		$this->dev1 = $this->member( 'bt dev 1' );
		$this->dev2 = new Actor( $this->dev1->user_id, 'bt dev 2' );
		for ( $i = 1; $i <= 4; $i++ ) {
			Stories::add( $this->dev1, 'MW3', "Story $i" );
			Estimates::triage( $this->dev1, "MW3-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'MW3-0' );
		}
	}

	/** Sets a story's claim times back, as if it had been held for a while. */
	private function age( string $key, int $held, int $quiet ): void {
		$n = (int) explode( '-', $key )[1];
		Db::update( 'stories', array(
			'claimed_at'       => gmdate( 'Y-m-d H:i:s', time() - $held * 60 ),
			'last_activity_at' => gmdate( 'Y-m-d H:i:s', time() - $quiet * 60 ),
		), array( 'project_id' => Projects::row( $this->dev1, 'MW3' )['id'], 'number' => $n ) );
	}

	public function test_nobody_holds_anything_at_first() {
		$this->assertSame( array(), Team::get( $this->dev1, 'MW3' ) );
	}

	public function test_each_agent_with_what_it_holds_since_when_and_its_last_activity() {
		Workflow::check_out( $this->dev1, 'MW3-1' );
		Workflow::check_in( $this->dev1, 'MW3-1', 'pause', 'Back later.' );
		Workflow::check_out( $this->dev1, 'MW3-2' );
		Workflow::check_out( $this->dev2, 'MW3-3' );
		Workflow::check_in( $this->dev2, 'MW3-3', 'pause', 'Waiting.' );
		Workflow::check_out( $this->dev2, 'MW3-4' );
		Workflow::check_in( $this->dev2, 'MW3-4', 'done', 'Done.' ); // in Review: handed in, not held
		$this->age( 'MW3-1', 300, 2 ); // the paused one was touched last: a comment, say
		$this->age( 'MW3-2', 90, 5 );
		$this->age( 'MW3-3', 60, 0 ); // heard from more lately than dev 1, but nothing checked out

		$team = Team::get( $this->dev1, 'MW3' );
		$this->assertSame( array( 'bt dev 1', 'bt dev 2' ), array_column( $team, 'agent' ), 'The agent with something checked out comes first.' );

		$one = $team[0];
		$this->assertSame( 'MW3-2', $one['working_on'] );
		$this->assertSame( array( 'MW3-2', 'MW3-1' ), array_column( $one['stories'], 'key' ), 'The checked-out story first, then the paused one.' );
		$this->assertSame( array( 'active', 'paused' ), array_column( $one['stories'], 'status' ) );
		$this->assertEqualsWithDelta( 90, $one['held_minutes'], 1, 'Held since the checked-out story was taken.' );
		$this->assertEqualsWithDelta( 2, $one['quiet_minutes'], 1, 'Last heard from on any story it holds.' );
		$this->assertSame( get_userdata( $this->dev1->user_id )->display_name, $one['user'] );

		$two = $team[1];
		$this->assertNull( $two['working_on'], 'All it holds is paused.' );
		$this->assertSame( array( 'MW3-3' ), array_column( $two['stories'], 'key' ), 'A story in Review is handed in, not held.' );
		$this->assertEqualsWithDelta( 0, $two['quiet_minutes'], 1 );
	}

	public function test_the_tool_and_the_briefing_give_the_same_list() {
		Workflow::check_out( $this->dev1, 'MW3-2' );
		$this->assertTrue( Abilities::tools()['get_briefing']['readonly'] );
		$team = Team::get( $this->dev2, 'MW3' );
		wp_set_current_user( $this->dev2->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->dev2->agent;
		$this->assertSame( array( 'team' => $team ), wp_get_ability( Abilities::ability_name( 'get_briefing' ) )->execute( array( 'project' => 'MW3', 'only' => 'team' ) ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( 'MW3-2', $team[0]['working_on'] );
		$this->assertSame( $team, Briefing::get( $this->dev2, 'MW3' )['team'] );
	}

	public function test_the_board_shows_who_is_on_what() {
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( $this->dev1->user_id );
		$page = function () {
			$this->go_to( home_url( '/p/MW3/?view=all' ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$this->assertStringContainsString( 'No agent holds a story here right now.', $page() );

		Workflow::check_out( $this->dev2, 'MW3-3' );
		$this->age( 'MW3-3', 135, 12 );
		$html = $page();
		$this->assertStringContainsString( esc_html( "Who's on what" ), $html );
		$this->assertMatchesRegularExpression( '#<b class="who"[^>]*>bt dev 2</b>\s*<a href="[^"]*/s/MW3-3/"#', $html );
		$this->assertMatchesRegularExpression( '/working\s*· held 2h 1[56]m\s*· last active 1[23]m ago/', $html );
		$this->assertStringNotContainsString( 'No agent holds a story', $html );
	}
}
