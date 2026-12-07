<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Entries;
use Dispatch\Service\Ideas;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Yes on an idea (DSP-156): an Inbox story in the epic named by its group (or the standing epic), with the person's
 * note word for word and where the idea came from. No hides it for good. Undoing a Yes takes back its story if nobody
 * has touched it.
 */
class Test_Ideas_Yes extends Dispatch_TestCase {

	private Actor $veronica;
	private Actor $agent; // her agent, on her key

	public function set_up() {
		parent::set_up();
		$this->veronica = $this->member( 'web' );
		wp_update_user( array( 'ID' => $this->veronica->user_id, 'display_name' => 'Veronica' ) );
		$this->agent = new Actor( $this->veronica->user_id, 'Coordinator' );
		Projects::create( $this->agent, 'WIKI', 'Team Wiki', '', false ); // WIKI-0, the standing epic
		Stories::add( $this->agent, 'WIKI', 'The bar', '', 'epic' );       // WIKI-1
		Ideas::add( $this->agent, 'WIKI', array(
			array( 'title' => 'A darts league', 'body' => 'Tuesday nights, teams of four.', 'group' => 'The bar', 'source' => 'The ideas doc, page 3' ),
			array( 'title' => 'Happy hour', 'body' => 'Five to seven.', 'group' => 'the BAR ' ),
			array( 'title' => 'Herb garden', 'body' => 'By the back door.', 'group' => 'Garden', 'source' => 'Veronica' ),
			array( 'title' => 'A jukebox', 'body' => '' ),
		) );
	}

	private function story_of( int $number ): array {
		return Stories::get( $this->agent, Ideas::get( $this->agent, 'WIKI', $number )['story'] );
	}

	public function test_yes_makes_an_inbox_story_in_its_group_s_epic_with_the_note_word_for_word() {
		$note = "Yes!  But only on Tuesdays,\nand ask Sam first: he runs the bar.";
		$idea = Ideas::choose( $this->veronica, 'WIKI', 1, 'yes', $note );
		$this->assertSame( 'WIKI-2', $idea['story'] );
		$s = $this->story_of( 1 );
		$this->assertSame( array( 'A darts league', 'inbox', 'WIKI-1', 'web' ), array( $s['title'], $s['status'], $s['parent'], $s['created_by']['agent'] ) );
		$this->assertStringContainsString( 'Tuesday nights, teams of four.', $s['body'] );
		$this->assertStringContainsString( "Veronica's note, saying yes to it:\n\n$note", $s['body'], 'The note, word for word.' );
		$this->assertStringContainsString( 'From: The ideas doc, page 3, idea 1 on the Ideas page.', $s['body'] );

		Ideas::choose( $this->veronica, 'WIKI', 2, 'yes' );
		$this->assertSame( 'WIKI-1', $this->story_of( 2 )['parent'], 'The group matches the epic ignoring case and spaces.' );
		$this->assertStringNotContainsString( 'note', $this->story_of( 2 )['body'], 'No note, no note line.' );
		Ideas::choose( $this->veronica, 'WIKI', 3, 'yes' );
		$this->assertSame( 'WIKI-0', $this->story_of( 3 )['parent'], 'No epic of that name: the standing epic.' );
		Ideas::decide( $this->agent, 'WIKI', 3, 'yes', 'Again.' );
		$this->assertSame( 3, (int) Db::value( "SELECT COUNT(*) FROM {stories} WHERE type = 'story' AND project_id = %d", Projects::row( $this->agent, 'WIKI' )['id'] ), 'A Yes again makes no second story.' );
	}

	public function test_no_hides_an_idea_for_good() {
		Ideas::choose( $this->veronica, 'WIKI', 1, 'no', 'Too loud.' );
		foreach ( array( '', 'The bar' ) as $group ) {
			Ideas::set_group( $this->veronica, 'WIKI', $group );
			$this->assertNotSame( 1, Ideas::page( $this->veronica, 'WIKI' )['idea']['number'] ?? null );
		}
		foreach ( array( 2, 3, 4 ) as $n ) {
			Ideas::choose( $this->veronica, 'WIKI', $n, 'later' );
		}
		Ideas::set_group( $this->veronica, 'WIKI', '' );
		$this->assertSame( array( 2, 3 ), array( Ideas::page( $this->veronica, 'WIKI' )['idea']['number'], Ideas::page( $this->veronica, 'WIKI' )['left'] ), 'Not offered again, even once only later ones are left.' );
		$this->assertSame( array( 'no', 'Too loud.', null ), array( Ideas::get( $this->agent, 'WIKI', 1 )['state'], Ideas::get( $this->agent, 'WIKI', 1 )['note'], Ideas::get( $this->agent, 'WIKI', 1 )['story'] ), 'Kept, with no story.' );
	}

	public function test_undoing_a_yes_takes_back_an_untouched_story_and_leaves_nothing_behind() {
		$epics  = fn() => Db::rows( "SELECT number, status, updated_at FROM {stories} WHERE type = 'epic' ORDER BY number" );
		$was    = $epics();
		$before = (int) Db::value( 'SELECT COUNT(*) FROM {history}' );
		Ideas::choose( $this->veronica, 'WIKI', 1, 'yes', 'Go.' );
		$id = Stories::row( $this->agent, 'WIKI-2' )['id'];
		$back = Ideas::undo( $this->veronica, 'WIKI' );
		$this->assertSame( array( 'new', null ), array( $back['state'], $back['story'] ) );
		$this->refused( 'not_found', fn() => Stories::row( $this->agent, 'WIKI-2' ) );
		$this->assertSame( '0', Db::value( "SELECT COUNT(*) FROM {history} WHERE object_type = 'story' AND object_id = %d", $id ), "The story's history went with it." );
		$this->assertSame( $was, $epics(), 'The epics are as they were.' );
		$this->assertGreaterThan( $before, (int) Db::value( 'SELECT COUNT(*) FROM {history}' ), "The idea's own record keeps the Yes and the undo." );
		$this->assertSame( 1, Ideas::page( $this->veronica, 'WIKI' )['idea']['number'], 'Offered again.' );
		$this->assertSame( 'WIKI-3', Ideas::choose( $this->veronica, 'WIKI', 1, 'yes' )['story'], 'A Yes again makes a new story; a number is never reused.' );
	}

	public function test_a_yes_whose_story_was_touched_stands() {
		Ideas::choose( $this->veronica, 'WIKI', 1, 'yes' );
		Entries::comment( $this->agent, 'WIKI-2', 'Sizing this tomorrow.' );
		$e = $this->refused( 'wrong_status', fn() => Ideas::undo( $this->veronica, 'WIKI' ) );
		$this->assertStringContainsString( 'WIKI-2, which this Yes made, has been worked on since', $e->getMessage() );
		$this->assertSame( array( 'yes', 'WIKI-2' ), array( Ideas::get( $this->agent, 'WIKI', 1 )['state'], Ideas::get( $this->agent, 'WIKI', 1 )['story'] ) );
		$this->assertSame( 'inbox', Stories::get( $this->agent, 'WIKI-2' )['status'], 'The story stays.' );

		Ideas::choose( $this->veronica, 'WIKI', 2, 'yes' );
		Stories::edit( $this->agent, 'WIKI-3', 'Happy hour, five to seven', null, 'A clearer title.' );
		$this->refused( 'wrong_status', fn() => Ideas::undo( $this->veronica, 'WIKI' ) );
	}

	public function test_undoing_a_yes_into_a_finished_epic_closes_it_again() {
		$piece = Stories::add( $this->agent, 'WIKI', 'The first round', '', 'story', 'WIKI-1' )['key']; // WIKI-2
		Db::update( 'stories', array( 'status' => 'done', 'closed_at' => Db::now() ), array( 'id' => Stories::row( $this->agent, $piece )['id'] ) );
		\Dispatch\Service\Epics::settle( $this->agent, (int) Stories::row( $this->agent, 'WIKI-1' )['id'] );
		$this->assertSame( 'done', Stories::get( $this->agent, 'WIKI-1' )['status'] );
		Ideas::choose( $this->veronica, 'WIKI', 1, 'yes' );
		$this->assertSame( 'ready', Stories::get( $this->agent, 'WIKI-1' )['status'], 'A new piece opens it, as any would.' );
		Ideas::undo( $this->veronica, 'WIKI' );
		$this->assertSame( 'done', Stories::get( $this->agent, 'WIKI-1' )['status'], 'Taken back: done again.' );
	}

	public function test_undoing_a_later_or_no_touches_no_story() {
		Ideas::choose( $this->veronica, 'WIKI', 1, 'yes' );
		Ideas::choose( $this->veronica, 'WIKI', 2, 'no' );
		Ideas::undo( $this->veronica, 'WIKI' );
		$this->assertSame( 'inbox', Stories::get( $this->agent, 'WIKI-2' )['status'], "Undoing the No left idea 1's story alone." );
		$this->assertSame( 'WIKI-2', Ideas::get( $this->agent, 'WIKI', 1 )['story'] );
		Ideas::choose( $this->veronica, 'WIKI', 1, 'later' ); // changed her mind about idea 1 itself
		Ideas::undo( $this->veronica, 'WIKI' );
		$this->assertSame( array( 'yes', 'WIKI-2' ), array( Ideas::get( $this->agent, 'WIKI', 1 )['state'], Ideas::get( $this->agent, 'WIKI', 1 )['story'] ), 'Back to Yes, still with its story.' );
	}
}
