<?php
use Dispatch\History;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Epics: a lead writes a broad story, then breaks it into pieces of 13 points or fewer that devs pick up.
 */
class Test_Epics extends Dispatch_TestCase {

	private $lead;

	public function set_up() {
		parent::set_up();
		$owner      = $this->owner();
		$this->lead = $this->member( 'example app lead' );
		Projects::create( $owner, 'SHOP', 'Web Shop' );
		Projects::create( $owner, 'PM', "Price Monitor" );
		Stories::add( $this->lead, 'SHOP', 'Campaign save games', '', 'epic' );   // SHOP-1
		Stories::add( $this->lead, 'SHOP', 'A plain story' );                     // SHOP-2
	}

	public function test_pieces_added_under_an_epic_show_on_it_with_their_points() {
		$a = Stories::add( $this->lead, 'SHOP', 'Write the save file', '', 'story', 'shop-1' );
		Stories::add( $this->lead, 'SHOP', 'Load a save', '', 'task', 'SHOP-1' );
		Stories::add( $this->lead, 'SHOP', 'Save slots screen', '', 'story', 'SHOP-1' );
		$this->assertSame( 'SHOP-1', $a['parent'] );

		Estimates::triage( $this->lead, 'SHOP-3', 'story', 'Done when a save writes.', '5', 'medium', 'Known format.' );
		Estimates::triage( $this->lead, 'SHOP-4', 'task', 'Done when it loads.', '8', 'low', 'State restore.' );
		// SHOP-5 stays in Inbox, so it has no points yet.

		$epic = Stories::get( $this->lead, 'SHOP-1' );
		$this->assertEqualsCanonicalizing( array( 'SHOP-3', 'SHOP-4', 'SHOP-5' ), array_column( $epic['pieces'], 'key' ) );
		$this->assertSame( array( 13, 1 ), array( $epic['pieces_points'], $epic['pieces_unsized'] ) );
		$this->assertArrayNotHasKey( 'pieces', Stories::get( $this->lead, 'SHOP-3' ), 'Only epics list pieces.' );
	}

	public function test_only_an_open_epic_in_the_same_project_takes_pieces() {
		$this->assertStringContainsString( 'SHOP-2 is a story, not an epic', $this->refused( 'invalid', fn() => Stories::add( $this->lead, 'SHOP', 'x', '', 'story', 'SHOP-2' ) )->getMessage() );
		$this->assertStringContainsString( 'another project', $this->refused( 'invalid', fn() => Stories::add( $this->lead, 'PM', 'x', '', 'story', 'SHOP-1' ) )->getMessage() );
		$this->refused( 'not_found', fn() => Stories::add( $this->lead, 'SHOP', 'x', '', 'story', 'SHOP-99' ) );
		$this->assertSame( 3, count( Stories::list( $this->lead, 'SHOP' ) ), 'A refused add left a story behind.' ); // SHOP-0 (the standing epic), SHOP-1 and SHOP-2

		Estimates::triage( $this->lead, 'SHOP-1', 'epic', 'All save work.', '', '', '' );
		Workflow::move( $this->owner(), 'SHOP-1', 'wontdo', 'Dropped for now.' );
		$this->assertStringContainsString( 'closed', $this->refused( 'invalid', fn() => Stories::add( $this->lead, 'SHOP', 'x', '', 'story', 'SHOP-1' ) )->getMessage() );
	}

	public function test_a_story_moves_under_an_epic_and_out_again_with_history() {
		$s = Stories::set_parent( $this->lead, 'SHOP-2', 'SHOP-1' );
		$this->assertSame( 'SHOP-1', $s['parent'] );
		$this->assertSame( array( 'SHOP-2' ), array_column( Stories::get( $this->lead, 'SHOP-1' )['pieces'], 'key' ) );
		$this->assertNull( Stories::set_parent( $this->lead, 'SHOP-2', '' )['parent'] );

		$h = array_values( array_filter( History::for_object( 'story', (int) Stories::row( self::sees_all(), 'SHOP-2' )['id'] ), fn( $r ) => 'parent' === $r['field'] ) );
		$this->assertSame( array( array( null, 'SHOP-1' ), array( 'SHOP-1', null ) ), array_map( fn( $r ) => array( $r['old_value'], $r['new_value'] ), $h ) );
	}

	public function test_an_epic_with_pieces_stays_an_epic_and_a_piece_cannot_become_one() {
		Stories::add( $this->lead, 'SHOP', 'Piece', '', 'story', 'SHOP-1' );
		$this->assertStringContainsString( 'stays an epic', $this->refused( 'invalid', fn() => Estimates::triage( $this->lead, 'SHOP-1', 'story', 'b', '5', 'low', 'r' ) )->getMessage() );
		$this->assertSame( 'epic', Estimates::triage( $this->lead, 'SHOP-3', 'epic', 'b', '', '', '' )['type'], 'A piece may become an epic: epics nest.' );
	}

	public function test_epics_nest_six_levels_and_totals_count_every_level() {
		$owner = $this->owner();
		Stories::add( $this->lead, 'SHOP', 'SHOP renderer', '', 'epic', 'SHOP-1' );        // SHOP-3, level 2
		Stories::add( $this->lead, 'SHOP', 'Terrain', '', 'epic', 'SHOP-3' );             // SHOP-4, level 3
		foreach ( array( array( 'SHOP-1', '5' ), array( 'SHOP-3', '8' ), array( 'SHOP-4', '13' ), array( 'SHOP-4', '' ), array( 'SHOP-4', '21' ) ) as $i => [ $epic, $pts ] ) {
			$s = Stories::add( $this->lead, 'SHOP', "Piece $i", '', 'task', $epic );
			if ( '' !== $pts ) {
				Estimates::triage( $this->lead, $s['key'], 'task', 'Done when done.', $pts, 'low', 'Like an anchor.' );
			}
		}
		\Dispatch\Service\Workflow::move( $owner, 'SHOP-9', 'wontdo', 'Not needed.' ); // the 21 doesn't count
		$top = Stories::get( $this->lead, 'SHOP-1' );
		$this->assertSame( array( 26, 1, 2 ), array( $top['pieces_points'], $top['pieces_unsized'], $top['pieces_count'] ), 'Totals run through every level.' );
		$this->assertSame( array( 'SHOP-3', 'SHOP-5' ), array_column( $top['pieces'], 'key' ) );
		$this->assertSame( 13, Stories::get( $this->lead, 'SHOP-4' )['pieces_points'] );

		$this->assertStringContainsString( 'inside one of its own pieces', $this->refused( 'invalid', fn() => Stories::set_parent( $this->lead, 'SHOP-1', 'SHOP-4' ) )->getMessage() );
		Stories::add( $this->lead, 'SHOP', 'Hills', '', 'epic', 'SHOP-4' );               // SHOP-10, level 4 (DSP-236)
		Stories::add( $this->lead, 'SHOP', 'Rocks', '', 'epic', 'SHOP-10' );              // SHOP-11, level 5
		Stories::add( $this->lead, 'SHOP', 'Pebbles', '', 'epic', 'SHOP-11' );            // SHOP-12, level 6
		$this->assertStringContainsString( 'at most 6 levels', $this->refused( 'invalid', fn() => Stories::add( $this->lead, 'SHOP', 'Too deep', '', 'epic', 'SHOP-12' ) )->getMessage() );
		$this->assertSame( 'SHOP-13', Stories::add( $this->lead, 'SHOP', 'A story at the bottom', '', 'task', 'SHOP-12' )['key'], 'A story goes under the sixth level.' );
		Stories::add( $this->lead, 'SHOP', 'Other area', '', 'epic' );                    // SHOP-14
		$this->assertStringContainsString( 'at most 6 levels', $this->refused( 'invalid', fn() => Stories::set_parent( $this->lead, 'SHOP-1', 'SHOP-14' ) )->getMessage(), 'Moving a 6-level epic under another makes 7.' );
	}

	public function test_retype_turns_a_story_into_an_epic_clearing_its_points() {
		$owner = $this->owner( 'example app lead' );
		Estimates::triage( $this->lead, 'SHOP-2', 'story', 'The SHOP bug hunt.', '21', 'low', 'Big.', 'SHOP-0' );
		$this->refused( 'forbidden', fn() => Stories::retype( $this->lead, 'SHOP-2', 'epic', 'Just in time.' ) );
		$this->refused( 'note_required', fn() => Stories::retype( $owner, 'SHOP-2', 'epic', ' ' ) );
		$s = Stories::retype( $owner, 'SHOP-2', 'epic', 'Broken down when the owner is ready.' );
		$this->assertSame( array( 'epic', null, 'ready' ), array( $s['type'], $s['points'], $s['status'] ) );
		$this->assertStringStartsWith( 'Retyped: story to epic. Its points (21) are cleared', end( $s['timeline'] )['body'] );
		$h = array_column( History::for_object( 'story', (int) Stories::row( self::sees_all(), 'SHOP-2' )['id'] ), 'new_value', 'field' );
		$this->assertSame( 'epic', $h['type'] );

		$back = Stories::retype( $owner, 'SHOP-2', 'story', 'Small after all.' );
		$this->assertSame( array( 'story', 'inbox' ), array( $back['type'], $back['status'] ), 'Out of an epic, a Ready one goes back to be sized.' );
		Stories::add( $this->lead, 'SHOP', 'Piece', '', 'story', 'SHOP-1' );
		$this->refused( 'invalid', fn() => Stories::retype( $owner, 'SHOP-1', 'story', 'No.' ) );

		Estimates::triage( $this->lead, 'SHOP-2', 'task', 'b', '3', 'high', 'Small.', 'SHOP-0' );
		\Dispatch\Service\Workflow::check_out( $this->lead, 'SHOP-2' );
		$this->refused( 'started', fn() => Stories::retype( $owner, 'SHOP-2', 'epic', 'Too late.' ) );
	}

	public function test_the_briefing_reminds_the_lead_about_the_next_epic_to_break_down() {
		$owner = $this->owner();
		Estimates::triage( $this->lead, 'SHOP-2', 'task', 'b', '3', 'high', 'Small.', 'SHOP-0' );       // 1 Ready ahead
		\Dispatch\Service\Queue::reorder( $owner, 'SHOP', array( 'SHOP-2', 'SHOP-1' ) );
		$b = \Dispatch\Service\Briefing::get( $this->lead, 'SHOP' );
		$this->assertSame( 'SHOP-1', $b['next_epic_to_break_down']['key'] );
		$this->assertStringContainsString( 'ask the owner whether to start breaking it down (ask_owner on SHOP-1)', $b['next_epic_to_break_down']['reminder'] );
		$this->assertNotContains( 'SHOP-1', array_column( $b['next_up'], 'key' ), 'An epic is never next up to check out.' );

		$piece = Stories::add( $this->lead, 'SHOP', 'First piece', '', 'task', 'SHOP-1' );
		Estimates::triage( $this->lead, $piece['key'], 'task', 'b', '2', 'high', 'Small.' );
		$this->assertNull( \Dispatch\Service\Briefing::get( $this->lead, 'SHOP' )['next_epic_to_break_down'], 'Broken down, it needs no reminder.' );
	}

	public function test_no_reminder_while_plenty_is_ready() {
		$owner = $this->owner();
		for ( $i = 0; $i < 5; $i++ ) {
			$s = Stories::add( $this->lead, 'SHOP', "Ready $i" );
			Estimates::triage( $this->lead, $s['key'], 'task', 'b', '1', 'high', 'Tiny.', 'SHOP-0' );
		}
		\Dispatch\Service\Queue::reorder( $owner, 'SHOP', array( 'SHOP-3', 'SHOP-4', 'SHOP-5', 'SHOP-6', 'SHOP-7', 'SHOP-1' ) );
		$this->assertNull( \Dispatch\Service\Briefing::get( $this->lead, 'SHOP' )['next_epic_to_break_down'] );
	}
}
