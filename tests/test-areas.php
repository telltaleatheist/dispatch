<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;

/**
 * A project's areas (DSP-26): the owner or lead lists the parts it is made of, add_story and triage put a story in
 * some, and list_stories, check_out_next and the board show one area; cards show a story's areas.
 */
class Test_Areas extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
	}

	/** Runs a tool as the lead, the way an agent calls it. */
	private function tool( string $name, array $in ) {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( $name ) )->execute( $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		return $out;
	}

	private function areas(): void {
		$this->tool( 'update_project', array( 'project' => 'APP', 'areas' => 'SHOP, PM,launcher , web  trial, shop' ) );
	}

	public function test_the_owner_or_lead_sets_a_project_s_areas() {
		$this->areas();
		$this->assertSame( array( 'SHOP', 'PM', 'launcher', 'web trial' ), Projects::get( $this->lead, 'APP' )['areas'], 'Trimmed, each once whatever its case.' );
		$this->refused( 'forbidden', fn() => Projects::update( $this->member(), 'APP', array( 'areas' => 'site' ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->lead, 'APP', array( 'areas' => str_repeat( 'x', 41 ) ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->lead, 'APP', array( 'areas' => implode( ',', range( 1, 31 ) ) ) ) );
	}

	public function test_add_story_and_triage_put_a_story_in_areas_the_project_has() {
		$this->areas();
		$s = $this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'Launcher crash', 'areas' => 'LAUNCHER,shop' ) );
		$this->assertSame( array( 'launcher', 'SHOP' ), Stories::get( $this->lead, $s['key'] )['areas'], 'In the project\'s own spelling.' );
		$t = $this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'Sized at once', 'body' => 'Done when done.', 'points' => 2, 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'APP-0', 'areas' => 'PM' ) );
		$this->assertSame( array( 'ready', array( 'PM' ) ), array( Stories::get( $this->lead, $t['key'] )['status'], Stories::get( $this->lead, $t['key'] )['areas'] ) );

		Stories::add( $this->lead, 'APP', 'Plain' );
		$this->tool( 'triage', array( 'key' => 'APP-3', 'type' => 'story', 'body' => 'Done when done.', 'points' => 2, 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'APP-0', 'areas' => 'web trial' ) );
		$this->assertSame( array( 'web trial' ), Stories::get( $this->lead, 'APP-3' )['areas'] );

		$e = $this->refused( 'invalid', fn() => Stories::set_areas( $this->lead, 'APP-3', 'kit' ) );
		$this->assertSame( 'APP has no area "kit". Its areas: SHOP, PM, launcher, web trial. The owner or lead adds one with update_project (areas).', $e->getMessage() );
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( 'add_story' ) )->execute( array( 'project' => 'APP', 'title' => 'Bad area', 'areas' => 'kit' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertWPError( $out );
		$this->assertCount( 4, Stories::list( $this->lead, 'APP' ), 'A wrong area adds nothing (three stories and the standing epic).' );
	}

	public function test_list_stories_and_check_out_next_take_one_area() {
		$this->areas();
		foreach ( array( 'One' => 'SHOP', 'Two' => 'launcher', 'Three' => 'launcher,PM', 'Four' => '' ) as $title => $areas ) {
			$this->tool( 'add_story', array( 'project' => 'APP', 'title' => $title, 'body' => 'Done when done.', 'points' => 2, 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'APP-0', 'areas' => $areas ) );
		}
		$this->assertSame( array( 'APP-2', 'APP-3' ), array_column( $this->tool( 'list_stories', array( 'project' => 'APP', 'area' => 'Launcher' ) )['stories'], 'key' ) );
		$this->assertSame( array( 'APP-0', 'APP-1', 'APP-2', 'APP-3', 'APP-4' ), array_column( Stories::list( $this->lead, 'APP' ), 'key' ), 'No area: all of them.' );
		$this->refused( 'invalid', fn() => Stories::list( $this->lead, 'APP', array( 'area' => 'kit' ) ) );

		$this->assertSame( 'APP-2', $this->tool( 'check_out', array( 'next' => true, 'project' => 'APP', 'area' => 'launcher' ) )['key'], 'The top of the queue is APP-1, in SHOP.' );
		$dev = new Actor( $this->lead->user_id, 'app dev 2' );
		$this->assertSame( 'APP-3', Queue::check_out_next( $dev, 'APP', 'launcher' )['key'] );
		$e = $this->refused( 'nothing_ready', fn() => Queue::check_out_next( new Actor( $this->lead->user_id, 'app dev 3' ), 'APP', 'launcher' ) );
		$this->assertSame( 'Nothing in APP\'s area launcher is Ready for you. Leave out area for the rest of the queue.', $e->getMessage() );
		$this->assertSame( 'APP-1', Queue::check_out_next( new Actor( $this->lead->user_id, 'app dev 3' ), 'APP' )['key'] );
	}

	public function test_an_area_open_stories_are_in_can_t_be_taken_away() {
		$this->areas();
		$this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'One', 'areas' => 'PM' ) );
		$e = $this->refused( 'invalid', fn() => Projects::update( $this->lead, 'APP', array( 'areas' => 'SHOP, launcher' ) ) );
		$this->assertSame( 'Open stories are still in the area PM (APP-1): give them other areas first, or keep it.', $e->getMessage() );
		Stories::set_areas( $this->lead, 'APP-1', '' );
		$this->assertSame( array(), Stories::get( $this->lead, 'APP-1' )['areas'] );
		Projects::update( $this->lead, 'APP', array( 'areas' => 'SHOP, launcher' ) );
		$this->assertSame( array( 'SHOP', 'launcher' ), Projects::get( $this->lead, 'APP' )['areas'] );
	}

	public function test_the_board_shows_one_area_and_cards_show_theirs() {
		$this->areas();
		$this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'Launcher crash', 'areas' => 'launcher' ) );
		$this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'Mech walk cycle', 'areas' => 'SHOP' ) );
		wp_set_current_user( $this->lead->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$all = $page( '/p/APP/?view=all' );
		$this->assertStringContainsString( 'Launcher crash', $all );
		$this->assertStringContainsString( 'Mech walk cycle', $all );
		$this->assertStringContainsString( '<span class="area">launcher</span>', $all, 'The card shows its area.' );
		$this->assertStringContainsString( 'view=all&#038;area=web%20trial', $all, 'The filter keeps the view.' );

		$one = $page( '/p/APP/?view=all&area=launcher' );
		$this->assertStringContainsString( 'Launcher crash', $one );
		$this->assertStringNotContainsString( 'Mech walk cycle', substr( $one, strpos( $one, 'class="columns"' ) ), 'The columns show the area; Needs you is the whole project.' );
		$this->assertStringContainsString( 'Not here', $page( '/p/APP/?view=all&area=kit' ) );
		$this->tool( 'triage', array( 'key' => 'APP-1', 'type' => 'story', 'body' => 'Done when done.', 'points' => 2, 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'APP-0' ) );
		$this->tool( 'triage', array( 'key' => 'APP-2', 'type' => 'story', 'body' => 'Done when done.', 'points' => 2, 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'APP-0' ) );
		$epic = $page( '/p/APP/e/0/?area=SHOP' );
		$this->assertStringContainsString( 'Mech walk cycle', $epic, 'An epic\'s board filters too.' );
		$this->assertStringNotContainsString( 'Launcher crash', $epic );
	}
}
