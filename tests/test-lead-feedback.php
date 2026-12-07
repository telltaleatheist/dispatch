<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * What the lead asked for after loading the APP backlog: questions for the owner, decisions apart from notes, a
 * backlog loaded in one call per story, epics sized by their pieces, and points as numbers.
 */
class Test_Lead_Feedback extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'web' );
		$this->lead = $this->member( 'example app lead' );
		Projects::create( $this->omar, 'APP', 'Example App Rebuilds' );
		Stories::add( $this->lead, 'APP', 'Which game ships first?' );   // APP-1
	}

	private function tool( string $name, array $input ) {
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'example app lead';
		wp_set_current_user( $this->lead->user_id );
		$out = wp_get_ability( Abilities::ability_name( $name ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		return $out;
	}

	public function test_decisions_are_listed_apart_from_notes() {
		$this->tool( 'record_decision', array( 'project' => 'APP', 'title' => 'SHOP ships first', 'body' => 'Omar decided, Nov 30.', 'key' => 'APP-1' ) );
		Notes::add( $this->lead, 'APP', 'How to build the kit', 'make kit', 'build' );
		Notes::add( $this->lead, 'APP', 'Decision-like title', 'but not tagged', 'decisions-misc' );

		$b = Briefing::get( $this->lead, 'APP' );
		$this->assertSame( array( 'SHOP ships first' ), array_column( $b['decisions'], 'title' ) );
		$this->assertSame( array( 'Decision-like title', 'How to build the kit' ), array_column( $b['recent_notes'], 'title' ), 'A similar tag is not the decision tag.' );
		$this->assertSame( array( 'decision' ), Notes::get( $this->lead, $b['decisions'][0]['id'] )['tags'] );
	}

	public function test_add_story_with_the_estimate_lands_in_ready_or_saves_nothing() {
		$s = $this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'Find the AI timer', 'body' => 'Done when found.', 'type' => 'task', 'epic' => 'APP-0', 'points' => 5, 'confidence' => 'medium', 'reason' => 'One subsystem.' ) );
		$this->assertSame( array( 'APP-2', 'ready', 5 ), array( $s['key'], $s['status'], $s['points'] ) );

		$bad = $this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'Too big', 'body' => 'b', 'epic' => 'APP-0', 'points' => 55, 'confidence' => 'low', 'reason' => 'r' ) );
		$this->assertWPError( $bad );
		$this->assertSame( 'dispatch_too_big', $bad->get_error_code() );
		$this->assertCount( 3, Stories::list( $this->lead, 'APP' ), 'A refused estimate left a story behind.' ); // APP-0 (the standing epic), APP-1 and APP-2

		$this->assertSame( 'inbox', $this->tool( 'add_story', array( 'project' => 'APP', 'title' => 'Plain report' ) )['status'] );
	}

	public function test_an_epic_is_sized_by_its_pieces_and_is_not_claimed() {
		Stories::add( $this->lead, 'APP', 'Campaign saves', '', 'epic' );                      // APP-2
		$epic = Estimates::triage( $this->lead, 'APP-2', 'epic', 'All the save work.', '', '', '' );
		$this->assertSame( array( 'ready', null ), array( $epic['status'], $epic['points'] ) );
		$this->assertContains( 'An epic, sized by its pieces.', array_column( $epic['timeline'], 'body' ) );

		foreach ( array( array( 'Write a save', '5' ), array( 'Load a save', '8' ), array( 'Slots screen', '' ) ) as [ $title, $pts ] ) {
			$s = Stories::add( $this->lead, 'APP', $title, '', 'story', 'APP-2' );
			if ( '' !== $pts ) { // the slots screen stays in Inbox, unsized
				Estimates::triage( $this->lead, $s['key'], 'story', 'Done when done.', $pts, 'low', 'Guess.' );
			}
		}
		$listed = array_values( array_filter( Stories::list( $this->lead, 'APP' ), fn( $s ) => 'APP-2' === $s['key'] ) )[0];
		$this->assertSame( array( 13, 1, 3 ), array( $listed['pieces_points'], $listed['pieces_unsized'], $listed['pieces_count'] ) );
		ob_start();
		( function ( $s ) { include get_template_directory() . '/templates/card.php'; } )( $listed );
		$card = ob_get_clean();
		$this->assertStringContainsString( '&Sigma;13+</span>', $card, 'The board shows the epic\'s total from its pieces.' );

		$this->assertStringContainsString( 'is an epic', $this->refused( 'epic', fn() => Workflow::check_out( $this->lead, 'APP-2' ) )->getMessage() );
		Queue::reorder( $this->lead, 'APP', array( 'APP-2' ) );
		$this->assertSame( 'APP-3', Queue::check_out_next( $this->lead, 'APP' )['key'], 'check_out_next took the epic.' );
		$this->assertNotContains( 'APP-2', array_column( Briefing::get( new Actor( $this->lead->user_id, 'app dev 9' ), 'APP' )['next_up'], 'key' ) );
		$this->assertStringContainsString( 'Give it points', $this->refused( 'invalid', fn() => Estimates::triage( $this->lead, 'APP-1', 'story', 'b', '', 'low', 'r' ) )->getMessage() );
	}

	public function test_points_are_numbers() {
		Estimates::triage( $this->lead, 'APP-1', 'task', 'b', '21', 'low', 'Big.', 'APP-0' );
		Stories::add( $this->lead, 'APP', 'Two' );
		Estimates::triage( $this->lead, 'APP-2', 'task', 'b', '2', 'high', 'Small.', 'APP-0' );
		$this->assertSame( array( null, 21, 2 ), array_column( Queue::queue( $this->lead, 'APP' ), 'points' ) ); // APP-0, the standing epic, carries none
	}
}
