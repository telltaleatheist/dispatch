<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Ideas;
use Dispatch\Service\Projects;

/**
 * Agents change ideas already in the bank (DSP-185), as WIKI's owner asked: "remove the ideas I explicitly didn't pick
 * ... and edit the remaining ideas to give me more information about it". In add_ideas' list, an idea with its
 * number changes the fields given, or remove: why takes it out. Only undecided ideas change; a removed one is kept
 * for the owner or lead to restore from the Ideas page.
 */
class Test_Ideas_Edit extends Dispatch_TestCase {

	private Actor $veronica;     // made WIKI: she sorts its ideas
	private Actor $coordinator;  // an agent of another Dispatch user, who may write but not sort

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->veronica    = $this->member( 'web' );
		$this->coordinator = $this->member( 'Coordinator' );
		Projects::create( $this->veronica, 'WIKI', 'Team Wiki', '', false );
		Ideas::add( $this->coordinator, 'WIKI', array(
			array( 'title' => 'A darts league', 'body' => 'Tuesday nights.', 'group' => 'The bar', 'source' => 'Brainstorm 1' ),
			array( 'title' => 'Happy hour', 'body' => 'Five to seven.', 'group' => 'The bar' ),
			array( 'title' => 'Herb garden', 'body' => 'By the back door.', 'group' => 'Garden' ),
			array( 'title' => 'A jukebox', 'body' => '' ),
		) );
	}

	private function idea( int $n ): array {
		return Ideas::get( $this->veronica, 'WIKI', $n );
	}

	private function page( string $path ): string {
		wp_set_current_user( $this->veronica->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( $path ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	public function test_an_agent_edits_an_undecided_idea_and_the_history_says_who() {
		$out = Ideas::add( $this->coordinator, 'WIKI', array(
			array( 'number' => 1, 'body' => 'Tuesday nights. In play: a mini-game at the bar, best of three, for tips.' ),
			array( 'number' => 2, 'title' => 'Happy hour, five to seven', 'group' => '' ),
		) );
		$this->assertSame( array( 0, array( 1, 2 ) ), array( $out['added'], $out['edited'] ) );
		$this->assertArrayNotHasKey( 'removed', $out );
		$one = $this->idea( 1 );
		$this->assertSame( array( 'A darts league', 'Tuesday nights. In play: a mini-game at the bar, best of three, for tips.', 'The bar', 'Brainstorm 1', 'new' ), array( $one['title'], $one['body'], $one['group'], $one['source'], $one['state'] ), 'Only the fields given change.' );
		$this->assertSame( array( 'Happy hour, five to seven', '' ), array( $this->idea( 2 )['title'], $this->idea( 2 )['group'] ), 'An empty group takes it out of its group.' );

		$h = Db::row( "SELECT h.* FROM {history} h JOIN {ideas} i ON i.id = h.object_id WHERE h.object_type = 'idea' AND i.number = 1 AND h.field = 'body'" );
		$this->assertSame( array( 'Tuesday nights.', 'Coordinator' ), array( $h['old_value'], $h['agent'] ), 'The old text and who changed it.' );

		$this->assertStringContainsString( 'In play: a mini-game at the bar', $this->page( '/p/WIKI/ideas/?list=1' ), 'The Ideas page shows the edited text.' );
		$this->assertSame( array( 'happy hour, FIVE to seven' ), Ideas::add( $this->coordinator, 'WIKI', array( array( 'title' => 'happy hour, FIVE to seven' ) ) )['skipped'], 'Its new title is the one a batch sent again skips.' );
	}

	public function test_a_person_s_choice_stands() {
		Ideas::choose( $this->veronica, 'WIKI', 3, 'later' );
		$e = $this->refused( 'wrong_status', fn() => Ideas::add( $this->coordinator, 'WIKI', array( array( 'number' => 3, 'body' => 'More.' ) ) ) );
		$this->assertSame( 'Idea 1 (number 3) is decided (later): only an undecided idea changes, and a person\'s choice stands. Nothing was changed.', $e->getMessage() );
		$this->refused( 'wrong_status', fn() => Ideas::add( $this->coordinator, 'WIKI', array( array( 'number' => 3, 'remove' => 'Not picked.' ) ) ) );
		$this->assertSame( array( 'By the back door.', 'later' ), array( $this->idea( 3 )['body'], $this->idea( 3 )['state'] ) );
	}

	public function test_one_bad_change_saves_nothing_in_the_call_and_says_which() {
		$batch = fn( array $bad ) => array(
			array( 'title' => 'Pool table' ),
			array( 'number' => 1, 'body' => 'Changed.' ),
			array( 'number' => 4, 'remove' => 'Not picked.' ),
			$bad,
		);
		$cases = array(
			array( 'not_found', array( 'number' => 99, 'body' => 'x' ), 'Idea 4 (number 99): WIKI has no idea 99.' ),
			array( 'invalid', array( 'number' => 2, 'remove' => '' ), 'Idea 4 (number 2): remove takes why' ),
			array( 'invalid', array( 'number' => 2, 'remove' => 'Gone.', 'title' => 'And this' ), 'Idea 4 (number 2): remove takes why' ),
			array( 'invalid', array( 'number' => 2 ), 'Idea 4 (number 2): say what changes' ),
			array( 'invalid', array( 'number' => 1, 'title' => 'Twice' ), 'Idea 4 (number 1): that idea is in the call twice.' ),
			array( 'invalid', array( 'number' => 2, 'title' => 'herb GARDEN' ), 'already has an idea titled "herb GARDEN"' ),
			array( 'invalid', array( 'number' => 2, 'title' => '' ), 'needs a title' ),
		);
		foreach ( $cases as [ $slug, $bad, $says ] ) {
			$e = $this->refused( $slug, fn() => Ideas::add( $this->coordinator, 'WIKI', $batch( $bad ) ) );
			$this->assertStringContainsString( $says, $e->getMessage() );
		}
		$this->assertSame( array( 4, 'Tuesday nights.', 'new' ), array( Ideas::counts( (int) Projects::row( $this->veronica, 'WIKI' )['id'] )['ideas'], $this->idea( 1 )['body'], $this->idea( 4 )['state'] ), 'Nothing in any refused call was saved.' );
		$ok = Ideas::add( $this->coordinator, 'WIKI', $batch( array( 'number' => 2, 'title' => 'Herb garden 2' ) ) );
		$this->assertSame( array( 1, array( 1, 2 ), array( 4 ) ), array( $ok['added'], $ok['edited'], $ok['removed'] ), 'Fixed, the same call does it all.' );
	}

	public function test_five_hundred_changes_in_one_call_through_the_tool() {
		$more = array();
		for ( $i = 5; $i <= 500; $i++ ) {
			$more[] = array( 'title' => "Idea $i" );
		}
		Ideas::add( $this->coordinator, 'WIKI', $more );
		$edits = array();
		for ( $i = 1; $i <= 500; $i++ ) {
			$edits[] = 0 === $i % 2 ? array( 'number' => $i, 'remove' => 'Not picked in the brainstorm.' ) : array( 'number' => $i, 'body' => "How it plays, $i." );
		}
		wp_set_current_user( $this->coordinator->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'Coordinator';
		$out = wp_get_ability( Abilities::ability_name( 'add_ideas' ) )->execute( array( 'project' => 'WIKI', 'ideas' => $edits ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		$this->assertSame( array( 250, 250, 250, 250 ), array( count( $out['edited'] ), count( $out['removed'] ), $out['ideas'], $out['removed_count'] ) );
		$this->assertSame( 'How it plays, 499.', $this->idea( 499 )['body'] );
	}

	public function test_a_removed_idea_leaves_the_counts_and_the_sorter_and_the_owner_restores_it() {
		Ideas::add( $this->coordinator, 'WIKI', array( array( 'number' => 4, 'remove' => 'Veronica didn\'t pick it in the brainstorm.' ) ) );
		$pid = (int) Projects::row( $this->veronica, 'WIKI' )['id'];
		$c   = Ideas::counts( $pid );
		$this->assertSame( array( 3, 3, 1 ), array( $c['ideas'], $c['by_state']['new'], $c['removed_count'] ), 'Out of the counts, kept apart.' );
		$this->assertSame( array( 1, 2, 3 ), array_column( Ideas::list( $this->veronica, 'WIKI' )['list'], 'number' ), 'Not in the list unless asked for.' );
		$gone = Ideas::list( $this->veronica, 'WIKI', '', 'removed' )['list'];
		$this->assertSame( array( array( 4 ), 'removed', 'Veronica didn\'t pick it in the brainstorm.', 'Coordinator' ), array( array_column( $gone, 'number' ), $gone[0]['state'], $gone[0]['note'], $gone[0]['decided_by']['agent'] ) );
		for ( $n = 1; $n <= 3; $n++ ) {
			Ideas::choose( $this->veronica, 'WIKI', $n, 'no' );
		}
		$this->assertNull( Ideas::page( $this->veronica, 'WIKI' )['idea'], 'The sorter never offers it.' );
		$this->refused( 'wrong_status', fn() => Ideas::decide( $this->veronica, 'WIKI', 4, 'yes' ) );

		$html = $this->page( '/p/WIKI/ideas/?list=1&state=removed' );
		$this->assertStringContainsString( '<option value="removed" selected=\'selected\'>Removed (1)</option>', $html );
		$this->assertStringContainsString( 'Removed by Coordinator: Veronica didn&#039;t pick it in the brainstorm.', $html );
		$this->assertStringContainsString( 'value="idea_restore"', $html, 'She can restore it.' );

		$this->refused( 'forbidden', fn() => Ideas::restore( $this->coordinator, 'WIKI', 4 ) );
		$to = DispatchTheme\post_redirect( 'ideas', 'WIKI', array( 'dispatch_form' => 'idea_restore', 'number' => 4, '_wpnonce' => wp_create_nonce( 'dispatch_ideas_WIKI' ) ) );
		$this->assertStringContainsString( 'idea_done=Restored', $to );
		$this->assertSame( array( 'new', null ), array( $this->idea( 4 )['state'], $this->idea( 4 )['note'] ) );
		$this->assertSame( 4, Ideas::page( $this->veronica, 'WIKI' )['idea']['number'], 'Back to sort.' );
		$this->refused( 'wrong_status', fn() => Ideas::restore( $this->veronica, 'WIKI', 4 ) );
	}
}
