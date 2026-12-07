<?php
use Dispatch\Actor;
use Dispatch\Service\Ideas;
use Dispatch\Service\Projects;
use Dispatch\Stream;

/**
 * The Ideas page (DSP-155): one idea at a time, Yes, Later or No with a note, the place kept on the server between
 * visits and devices, one group if chosen, and the last choice undone.
 */
class Test_Ideas_Page extends Dispatch_TestCase {

	private Actor $veronica; // she made WIKI, sorting from the website
	private Actor $sam;      // another Dispatch user, who can see WIKI

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		add_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$this->veronica = $this->member( 'web' );
		$this->sam      = $this->member( 'sam dev' );
		Projects::create( $this->veronica, 'WIKI', 'Team Wiki', '', false );
		$ideas = array();
		for ( $n = 1; $n <= 8; $n++ ) {
			$ideas[] = array( 'title' => "Idea $n", 'body' => "About idea $n.", 'group' => $n <= 5 ? 'The bar' : 'Conversations', 'source' => 'The ideas doc' );
		}
		Ideas::add( $this->veronica, 'WIKI', $ideas );
	}

	public function tear_down() {
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		parent::tear_down();
	}

	private function shown( ?Actor $who = null ): ?int {
		$idea = Ideas::page( $who ?? $this->veronica, 'WIKI' )['idea'];
		return $idea ? $idea['number'] : null;
	}

	public function test_she_sorts_five_leaves_and_comes_back_where_she_left_off_then_undoes_the_last() {
		$page = Ideas::page( $this->veronica, 'WIKI' );
		$this->assertSame( array( 1, 8, 8, true ), array( $page['idea']['number'], $page['left'], $page['ideas'], $page['can_sort'] ) );
		foreach ( array( 1 => 'yes', 2 => 'later', 3 => 'no', 4 => 'yes', 5 => 'later' ) as $n => $choice ) {
			$this->assertSame( $n, $this->shown(), "Idea $n is next." );
			Ideas::choose( $this->veronica, 'WIKI', $n, $choice, 1 === $n ? 'Start with the bar.' : '' );
		}
		$this->assertSame( 'Start with the bar.', Ideas::get( $this->veronica, 'WIKI', 1 )['note'] );

		$phone = new Actor( $this->veronica->user_id, 'web' ); // another visit, another device: the same person
		$page  = Ideas::page( $phone, 'WIKI' );
		$this->assertSame( array( 6, 5 ), array( $page['idea']['number'], $page['left'] ), 'Where she left off: the new ones, then the two put off.' );
		$this->assertSame( array( 'number' => 5, 'title' => 'Idea 5', 'state' => 'later' ), $page['last'] );

		$back = Ideas::undo( $phone, 'WIKI' );
		$this->assertSame( array( 'new', null, null ), array( $back['state'], $back['decided_by'], $back['decided_at'] ), 'Back to just what it was.' );
		$this->assertSame( array( 5, 5, null ), array( $this->shown(), Ideas::page( $phone, 'WIKI' )['left'], Ideas::page( $phone, 'WIKI' )['last'] ), 'Offered next again.' );
		$this->assertStringContainsString( 'no choice to undo', $this->refused( 'invalid', fn() => Ideas::undo( $phone, 'WIKI' ) )->getMessage() );
	}

	public function test_later_ones_come_back_after_the_new_the_longest_put_off_first() {
		foreach ( range( 1, 8 ) as $n ) {
			Ideas::choose( $this->veronica, 'WIKI', $n, $n <= 3 ? 'later' : 'no' );
		}
		$this->assertSame( 1, $this->shown() );
		Ideas::choose( $this->veronica, 'WIKI', 1, 'later', 'Not yet.' );
		$this->assertSame( 2, $this->shown(), 'Put off again: to the back.' );
		Ideas::choose( $this->veronica, 'WIKI', 1, 'yes' ); // the last of the later ones: 2, 3, then 1
		Ideas::undo( $this->veronica, 'WIKI' );
		$one = Ideas::get( $this->veronica, 'WIKI', 1 );
		$this->assertSame( array( 'later', 'Not yet.' ), array( $one['state'], $one['note'] ), 'Undo puts back the state and note it had.' );
		$this->assertSame( 2, $this->shown(), 'And its place among the later ones: still last.' );
		foreach ( array( 2, 3, 1 ) as $n ) {
			Ideas::choose( $this->veronica, 'WIKI', $n, 'no' );
		}
		$this->assertNull( $this->shown(), 'All sorted.' );
	}

	public function test_one_group_if_chosen_kept_for_the_next_visit() {
		Ideas::set_group( $this->veronica, 'WIKI', 'Conversations' );
		$page = Ideas::page( new Actor( $this->veronica->user_id, 'web' ), 'WIKI' );
		$this->assertSame( array( 'Conversations', 6, 3 ), array( $page['group'], $page['idea']['number'], $page['left'] ) );
		$this->assertSame( array( array( 'name' => 'Conversations', 'left' => 3, 'total' => 3 ), array( 'name' => 'The bar', 'left' => 5, 'total' => 5 ) ), $page['groups'] );
		$this->assertSame( 1, $this->shown( $this->sam ), "Her group is hers: Sam's view is all of them." );
		Ideas::set_group( $this->veronica, 'WIKI', 'Gone' );
		$this->assertSame( array( '', 1 ), array( Ideas::page( $this->veronica, 'WIKI' )['group'], $this->shown() ), 'A group that no longer exists falls back to all.' );
	}

	public function test_only_the_owner_or_lead_sorts_and_undoes() {
		$page = Ideas::page( $this->sam, 'WIKI' );
		$this->assertSame( array( 1, false ), array( $page['idea']['number'], $page['can_sort'] ), 'Others see the ideas.' );
		$this->refused( 'forbidden', fn() => Ideas::choose( $this->sam, 'WIKI', 1, 'yes' ) );
		$this->refused( 'forbidden', fn() => Ideas::undo( $this->sam, 'WIKI' ) );
		$this->refused( 'invalid', fn() => Ideas::choose( $this->veronica, 'WIKI', 1, 'new' ) );
	}

	public function test_her_choices_are_credited_to_her_and_wake_no_watcher_for_people() {
		Ideas::choose( $this->veronica, 'WIKI', 1, 'yes', 'Good one.' );
		$e = \Dispatch\Service\Updates::get( $this->sam, 'WIKI', 0, array( 'idea_decided' ) )['events'];
		$this->assertSame( 'web', $e[0]['by']['agent'] ?? null, "Credited to the person, on the website." );
		$this->assertFalse( Stream::by_people( $e[0] ), 'A choice on an idea woke watchers for people.' );
		$this->assertTrue( Stream::by_people( array( 'kind' => 'added', 'by' => array( 'agent' => 'web' ) ) ), 'A story added on the website still does.' );
	}

	public function test_the_page_and_its_forms() {
		wp_set_current_user( $this->veronica->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$html = $page( '/p/WIKI/ideas/' );
		$this->assertStringContainsString( '<h2>Idea 1</h2>', $html );
		$this->assertStringContainsString( '8 left · 8 in all', $html );
		foreach ( array( 'yes', 'later', 'no' ) as $c ) {
			$this->assertStringContainsString( 'name="choice" value="' . $c . '"', $html );
		}
		$this->assertStringNotContainsString( 'value="idea_undo"', $html, 'Nothing to undo yet.' );
		$this->assertStringContainsString( '>Ideas · 8 to sort</a>', $page( '/p/WIKI/' ), 'The board links to it.' );

		$post = fn( array $p ) => DispatchTheme\post_redirect( 'ideas', 'WIKI', $p + array( '_wpnonce' => wp_create_nonce( 'dispatch_ideas_WIKI' ) ) );
		$to   = $post( array( 'dispatch_form' => 'idea', 'number' => 1, 'choice' => 'yes', 'note' => 'Word for word.' ) );
		$this->assertStringContainsString( 'idea_done=Yes', $to );
		$this->assertSame( array( 'yes', 'Word for word.' ), array( Ideas::get( $this->sam, 'WIKI', 1 )['state'], Ideas::get( $this->sam, 'WIKI', 1 )['note'] ) );
		$html = $page( '/p/WIKI/ideas/' );
		$this->assertStringContainsString( '<h2>Idea 2</h2>', $html );
		$this->assertStringContainsString( 'Yes on &quot;Idea 1&quot;', $html );

		$this->assertStringContainsString( 'idea_done=Undone', $post( array( 'dispatch_form' => 'idea_undo' ) ) );
		$post( array( 'dispatch_form' => 'idea_group', 'group' => 'Conversations' ) );
		$this->assertStringContainsString( '<h2>Idea 6</h2>', $page( '/p/WIKI/ideas/' ) );
		$this->assertStringContainsString( 'idea_error=', DispatchTheme\post_redirect( 'ideas', 'WIKI', array( 'dispatch_form' => 'idea', 'number' => 6, 'choice' => 'yes', '_wpnonce' => 'stale' ) ) );
	}
}
