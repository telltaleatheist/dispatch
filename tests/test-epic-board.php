<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;

/**
 * The board of epics (DSP-72): /p/KEY/ shows a project's top-level epics in three columns that follow their stories,
 * each epic opens its own board at /p/KEY/e/NUMBER/, ?view=all is the flat board, and stories in no epic share one
 * card that opens /p/KEY/e/none/.
 */
class Test_Epic_Board extends Dispatch_TestCase {

	private int $omar;
	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->omar = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'display_name' => 'Omar' ) );
		wp_set_current_user( $this->omar );
		$this->lead = new Actor( $this->omar, 'example app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop', 'The rebuild.' );           // SHOP-0, the standing epic
		Stories::add( $this->lead, 'SHOP', 'The campaign', "What: the whole campaign plays.\n\nAbout this\nOmar wants to play it end to end. Every mission loads. Saves too.\n\nMore later.", 'epic' ); // SHOP-1
		Stories::add( $this->lead, 'SHOP', 'Save <games>', 'What: saves load.', 'epic', 'SHOP-1' ); // SHOP-2, inside SHOP-1
		Stories::add( $this->lead, 'SHOP', 'Load a save', '', 'story', 'SHOP-2' );              // SHOP-3
		Stories::add( $this->lead, 'SHOP', 'Mission 1 loads', '', 'story', 'SHOP-1' );          // SHOP-4
		Stories::add( $this->lead, 'SHOP', 'Radar', '', 'epic' );                              // SHOP-5, empty
		Stories::add( $this->lead, 'SHOP', 'Old loose story' );                                // SHOP-6, no epic
		Stories::add( $this->lead, 'SHOP', 'Just reported' );                                  // SHOP-7, no epic, Inbox
		foreach ( array( 'SHOP-1', 'SHOP-2', 'SHOP-5' ) as $epic ) {
			$this->put( $epic, 'ready' );
		}
		$this->put( 'SHOP-3', 'ready', 5 );
		$this->put( 'SHOP-4', 'ready', 3 );
		$this->put( 'SHOP-6', 'ready', 2 );
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/** Puts a story straight into a status, with points and a holder: the workflow's rules are tested elsewhere. */
	private function put( string $key, string $status, ?int $points = null, ?string $agent = null ): void {
		Db::update( 'stories', array(
			'status'           => $status,
			'points'           => null === $points ? null : (string) $points,
			'claimed_by_user'  => $agent ? $this->omar : null,
			'claimed_by_agent' => $agent,
			'claimed_at'       => $agent ? Db::now() : null,
			'closed_at'        => 'done' === $status ? Db::now() : null,
		), array( 'id' => Stories::row( self::sees_all(), $key )['id'] ) );
	}

	private function page( string $path ): string {
		$this->go_to( home_url( $path ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	/** One column of a board: the section with this class, up to its end. */
	private function column( string $html, string $class ): string {
		$this->assertMatchesRegularExpression( '#<section class="column ' . $class . '"#', $html, "No $class column." );
		preg_match( '#<section class="column ' . $class . '".*?</section>#s', $html, $m );
		return $m[0];
	}

	/** One group of rows under Where each version stands (DSP-194): from its heading to the next group's. */
	private function group( string $html, string $label ): string {
		foreach ( explode( '<div class="group"', $html ) as $part ) {
			if ( preg_match( '#^[^>]*>' . preg_quote( $label, '#' ) . ' · #', $part ) ) {
				return $part;
			}
		}
		$this->fail( "No $label group." );
	}

	private function story( string $status, $points = 1, ?string $agent = null ): array {
		return array( 'status' => $status, 'points' => $points, 'claim' => $agent ? array( 'agent' => $agent ) : null );
	}

	public function test_an_epic_column_follows_its_stories() {
		$col = fn( array ...$stories ) => DispatchTheme\epic_tally( $stories )['column'];
		$this->assertSame( 'next', $col( $this->story( 'ready' ), $this->story( 'blocked' ), $this->story( 'inbox' ) ), 'Nothing started: Up next.' );
		$this->assertSame( 'progress', $col( $this->story( 'active' ), $this->story( 'ready' ) ), 'One active: In progress.' );
		$this->assertSame( 'progress', $col( $this->story( 'paused' ) ), 'Paused work has started.' );
		$this->assertSame( 'progress', $col( $this->story( 'review' ), $this->story( 'ready' ) ), 'One waiting for review: In progress.' );
		$this->assertSame( 'progress', $col( $this->story( 'done' ), $this->story( 'ready' ) ), 'One done of two: In progress.' );
		$this->assertSame( 'done', $col( $this->story( 'done' ), $this->story( 'done' ) ), 'All done: Done.' );
		$this->assertSame( 'done', $col( $this->story( 'done' ), $this->story( 'wontdo' ) ), "A won't-do story kept the epic from Done." );
		$this->assertSame( 'next', $col(), 'An epic with no stories is Up next.' );
		$this->assertSame( 'next', $col( $this->story( 'wontdo' ) ), "Only won't-do stories: nothing to do yet." );
	}

	public function test_an_epic_totals_its_points_and_who_is_on_it() {
		$t = DispatchTheme\epic_tally( array(
			$this->story( 'done', 5 ),
			$this->story( 'review', 3 ),
			$this->story( 'active', 2, 'dispatch lead / dev 1' ),
			$this->story( 'paused', 1, 'dispatch lead / dev 1' ),
			$this->story( 'blocked', 8 ),
			$this->story( 'ready', 1 ),
			$this->story( 'ready', '?' ),
			$this->story( 'wontdo', 13 ),
		) );
		$this->assertSame( array( 7, 20, 5 ), array( $t['n'], $t['points'], $t['points_done'] ), "Counts, points and points done (won't do left out)." );
		$this->assertSame( array( 'done' => 5, 'review' => 3, 'active' => 3, 'blocked' => 8, 'ready' => 1 ), $t['bar'], 'The bar is weighted by points, done first.' );
		$this->assertSame( array( 'dev 1' ), $t['holders'], 'Who is on it: the helper part of the name, once.' );
		$unsized = DispatchTheme\epic_tally( array( $this->story( 'done', null ), $this->story( 'ready', null ) ) );
		$this->assertSame( array( 'done' => 1, 'review' => 0, 'active' => 0, 'blocked' => 0, 'ready' => 1 ), $unsized['bar'], 'Stories without points still fill the bar.' );
	}

	/** DSP-152: finished cards with no points don't make an epic read nearly empty, and the line says they're there. */
	public function test_unsized_finished_cards_show_the_card_count_beside_the_points() {
		$t = DispatchTheme\epic_tally( array( $this->story( 'done', 3 ), $this->story( 'done', null ), $this->story( 'done', '?' ), $this->story( 'ready', 5 ) ) );
		$this->assertSame( array( 4, 3, 2 ), array( $t['n'], $t['done'], $t['unsized_done'] ) );
		$this->assertSame( array( 'done' => 3, 'review' => 0, 'active' => 0, 'blocked' => 0, 'ready' => 1 ), $t['bar'], 'The bar goes by cards: by points it would read 3 of 8.' );
		$this->assertSame( '2 finished cards have no points', DispatchTheme\unsized_note( $t ) );
		$this->assertSame( '', DispatchTheme\unsized_note( DispatchTheme\epic_tally( array( $this->story( 'done', 3 ), $this->story( 'ready', null ) ) ) ), 'Only finished cards count.' );

		$this->put( 'SHOP-4', 'done' ); // SHOP-1's own story, finished with no points; its sub-epic's 5-point story is still Ready
		$this->assertMatchesRegularExpression( '#data-epx="1".*?<b>50%</b> · 1 of 2 stories done · 0 of 5 points · 1 finished card has no points</span>#s', $this->group( $this->page( '/p/SHOP/' ), 'In progress' ) );
		$this->assertStringContainsString( '1 of 2 cards done · 0 of 5 points · 1 finished card has no points', $this->page( '/p/SHOP/e/1/' ) );
	}

	public function test_the_main_board_puts_epics_in_columns_counting_sub_epics() {
		$this->put( 'SHOP-3', 'active', 5, 'example app lead / dev 2' ); // in SHOP-2, inside SHOP-1
		$html = $this->page( '/p/SHOP/' );
		$this->assertStringContainsString( 'id="versions"', $html );
		$progress = $this->group( $html, 'In progress' );
		$this->assertStringStartsWith( '>In progress · 1</div>', $progress );
		$this->assertStringContainsString( 'data-epx="1"', $progress, 'A sub-epic\'s active story did not move its parent to In progress.' );
		$this->assertStringContainsString( '<b>0%</b> · 0 of 2 stories done · 0 of 8 points · dev 2', $progress, "The parent counts its sub-epic's story, and names who is on it." );
		$this->assertStringContainsString( '<span class="chip active">1 being worked on</span>', $progress );
		$this->assertMatchesRegularExpression( '#<span class="progress"[^>]*><i class="active" style="flex:5"></i><i class="ready" style="flex:3"></i></span>#', $progress, 'One bar, every state.' );
		$this->assertStringNotContainsString( 'data-epx="2"', $html, 'A sub-epic shows on the main board.' );

		$next = $this->group( $html, 'Up next' );
		$this->assertStringStartsWith( '>Up next · 3 · nothing started yet</div>', $next, 'Radar, the standing epic and the loose stories.' );
		$this->assertMatchesRegularExpression( '#data-epx="5".*?<span class="chip none">No stories yet</span>#s', $next, 'An empty epic is not Up next, saying so.' );
		$this->assertMatchesRegularExpression( '#data-epx="0".*?ongoing#s', $next, 'The standing epic is not marked ongoing.' );
		$this->assertStringContainsString( '<a class="ep" href="' . home_url( '/p/SHOP/e/1/' ) . '" data-epx="1"', $html, 'Without the script, a row opens its board.' );

		$this->put( 'SHOP-3', 'done', 5 );
		$this->put( 'SHOP-4', 'done', 3 );
		$done = $this->group( $this->page( '/p/SHOP/' ), 'Done' );
		$this->assertStringContainsString( 'data-epx="1"', $done, 'Every story done, but the epic is not Done.' );
		$this->assertStringContainsString( '<b>100%</b> · 2 of 2 stories done · 8 of 8 points', $done );
		$this->assertStringNotContainsString( 'no points', $done, 'Every finished card is sized: no note.' );
	}

	public function test_an_epic_has_its_own_board_at_its_own_address() {
		$this->go_to( home_url( '/p/shop/e/1/' ) );
		$this->assertSame( array( 'epic', 'SHOP', '1' ), array( DispatchTheme\route()[0], DispatchTheme\route()[1]['project'], DispatchTheme\route()[1]['slug'] ) );

		Stories::add( $this->lead, 'SHOP', 'Not triaged yet', '', 'story', 'SHOP-1' );   // SHOP-8, in the Inbox
		$html = $this->page( '/p/SHOP/e/1/' );
		$this->assertStringContainsString( 'class="epicframe"', $html );
		$this->assertStringContainsString( 'Epic board', $html );
		$this->assertStringContainsString( 'on the main board: Up next', $html );
		$this->assertStringContainsString( '<p class="about">Omar wants to play it end to end. Every mission loads.</p>', $html, 'The About text is not the "About this" part, trimmed.' );
		$this->assertStringContainsString( 'class="columns sboard" data-project="SHOP"', $html, 'The epic board is not ready for drag and drop.' );
		$this->assertStringContainsString( '<dialog id="move-dialog">', $html );
		$ready = $this->column( $html, 's-ready' );
		$place = array_search( 'SHOP-4', array_column( Queue::queue( $this->lead, 'SHOP' ), 'key' ), true ) + 1;
		$this->assertStringContainsString( 'data-key="SHOP-4" data-status="ready" data-place="' . $place . '"', $ready, 'A Ready card lacks its place in the whole queue.' );
		$this->assertStringContainsString( 'data-epic="SHOP-2"', $ready, 'The sub-epic is not an epic card in Ready.' );
		$this->assertMatchesRegularExpression( '#data-key="SHOP-8" data-status="inbox".*?not triaged yet#s', $ready );
		$this->assertStringNotContainsString( 'data-key="SHOP-6"', $html, 'A story from outside the epic is on its board.' );
		$this->assertStringNotContainsString( 'Part of:', $html, 'Every card on an epic board says the same "Part of".' );

		$this->put( 'SHOP-3', 'review', 5 );
		$this->assertStringContainsString( 'data-epic="SHOP-2"', $this->column( $this->page( '/p/SHOP/e/1/' ), 's-active' ), 'A started sub-epic is not in Active.' );
	}

	public function test_an_address_that_is_not_an_epic_of_the_project_is_not_here() {
		$missing = DispatchTheme\screen( 'epic', array( 'project' => 'SHOP', 'slug' => '99' ) );
		$this->assertSame( array( 'error', 404 ), array( $missing['view'], $missing['status'] ) );

		$story = DispatchTheme\screen( 'epic', array( 'project' => 'SHOP', 'slug' => '4' ) );
		$this->assertSame( array( 'error', 404 ), array( $story['view'], $story['status'] ), 'A story that is not an epic got a board.' );
		$this->assertStringContainsString( 'not an epic', $story['message'] );

		Projects::create( $this->lead, 'WIKI', 'Team Wiki' );
		$theirs = Stories::add( $this->lead, 'WIKI', 'Their epic', '', 'epic' );
		Db::update( 'stories', array( 'number' => 50 ), array( 'id' => Stories::row( self::sees_all(), $theirs['key'] )['id'] ) );
		$this->assertSame( 'epic', DispatchTheme\screen( 'epic', array( 'project' => 'WIKI', 'slug' => '50' ) )['view'] );
		$other = DispatchTheme\screen( 'epic', array( 'project' => 'SHOP', 'slug' => '50' ) );
		$this->assertSame( array( 'error', 404 ), array( $other['view'], $other['status'] ), "Another project's epic opened on this one." );
		$this->assertStringContainsString( 'There&#039;s no story SHOP-50', $this->page( '/p/SHOP/e/50/' ) );
	}

	public function test_breadcrumbs_lead_back_up_to_the_project() {
		$html = $this->page( '/p/SHOP/e/2/' );
		$this->assertMatchesRegularExpression(
			'#<nav class="crumbs"[^>]*>\s*<a href="' . preg_quote( home_url( '/' ), '#' ) . '">Projects</a>.*?<a href="' . preg_quote( home_url( '/p/SHOP/' ), '#' ) . '">SHOP Web Shop</a>.*?<a href="' . preg_quote( home_url( '/p/SHOP/e/1/' ), '#' ) . '">The campaign</a>.*?<span class="here">Save &lt;games&gt;</span>\s*</nav>#s',
			$html,
			'The breadcrumbs do not go Projects, the project, the parent epic, this epic.'
		);
		$this->assertStringContainsString( 'in SHOP-1: Up next', $html );
		$this->assertStringContainsString( 'class="back" href="' . home_url( '/p/SHOP/e/1/' ) . '"', $html, 'A sub-epic goes back to its parent.' );

		$top = $this->page( '/p/SHOP/e/1/' );
		$this->assertMatchesRegularExpression( '#SHOP Web Shop</a><span class="sep">›</span>\s*<span class="here">The campaign</span>#', $top );
		$this->assertStringContainsString( 'class="back" href="' . home_url( '/p/SHOP/' ) . '">&larr; Main board', $top );
	}

	public function test_the_list_is_the_default_and_the_switch_to_each_board_is_remembered() {
		$nav = function ( string $html, string $current ): void {
			foreach ( array( 'list' => 'List', 'epics' => 'Epics board', 'all' => 'All stories' ) as $view => $label ) {
				$this->assertStringContainsString( '<a href="' . esc_url( home_url( "/p/SHOP/?view=$view" ) ) . '"' . ( $view === $current ? ' aria-current="page"' : '' ) . ">$label</a>", $html );
			}
		};
		update_user_meta( $this->omar, 'dispatch_board_view', 'epics' ); // chosen before the list existed
		$list = $this->page( '/p/SHOP/' );
		$this->assertStringContainsString( 'id="versions"', $list, 'The board does not open on the list, whatever was chosen before it.' );
		$this->assertStringNotContainsString( 'class="eboard"', $list );
		$this->assertStringNotContainsString( 'class="columns"', $list );
		$nav( $list, 'list' );
		$this->assertStringContainsString( 'name="_wpnonce"', $list, 'The quick add is on the list too.' );

		$epics = $this->page( '/p/SHOP/?view=epics' );
		$this->assertStringContainsString( 'class="eboard"', $epics, 'The kanban board of epics is back behind the switch.' );
		$this->assertStringContainsString( 'data-epic="SHOP-1"', $this->column( $epics, 'c-next' ) );
		$this->assertStringNotContainsString( 'id="versions"', $epics );
		$nav( $epics, 'epics' );
		$this->assertStringContainsString( 'class="eboard"', $this->page( '/p/SHOP/' ), 'The board of epics was not remembered.' );

		$all = $this->page( '/p/SHOP/?view=all' );
		$this->assertStringContainsString( 'class="columns" data-project="SHOP"', $all, 'All stories is not the flat board.' );
		$this->assertStringContainsString( 'draggable="true" data-key="SHOP-7" data-status="inbox"', $all );
		$this->assertStringContainsString( 'class="statustabs"', $all );
		$this->assertStringContainsString( '<dialog id="move-dialog">', $all );
		$this->assertStringNotContainsString( 'id="versions"', $all );
		$nav( $all, 'all' );
		$this->assertStringContainsString( 'class="columns" data-project="SHOP"', $this->page( '/p/SHOP/' ), 'The choice of All stories was not remembered.' );

		$this->page( '/p/SHOP/?view=list' );
		$this->assertStringContainsString( 'id="versions"', $this->page( '/p/SHOP/' ), 'The list was not remembered.' );
	}

	public function test_the_inbox_count_links_to_the_inbox() {
		$html = $this->page( '/p/SHOP/' );
		$this->assertStringContainsString( 'class="inboxlink" href="' . esc_url( home_url( '/p/SHOP/?view=all' ) ) . '#inbox">Inbox <b>1</b>', $html );
		$this->assertStringContainsString( 'data-status="inbox" id="inbox"', $this->page( '/p/SHOP/?view=all' ), 'The link has nowhere to land.' );
	}

	public function test_stories_in_no_epic_share_one_card_and_board() {
		$next = $this->group( $this->page( '/p/SHOP/' ), 'Up next' );
		$this->assertMatchesRegularExpression( '#href="' . preg_quote( home_url( '/p/SHOP/e/none/' ), '#' ) . '" data-epx="none".*?Not in an epic yet.*?<b>0%</b> · 0 of 1 story done#s', $next, 'No row for the stories in no epic, in Up next.' );

		$this->put( 'SHOP-6', 'active', 2, 'example app lead' );
		$this->assertStringContainsString( 'Not in an epic yet', $this->group( $this->page( '/p/SHOP/' ), 'In progress' ), 'The loose row does not follow its stories.' );

		$board = $this->page( '/p/SHOP/e/none/' );
		$this->assertStringContainsString( 'class="epicframe"', $board );
		$this->assertStringContainsString( 'data-key="SHOP-6"', $this->column( $board, 's-active' ) );
		$this->assertStringNotContainsString( 'data-key="SHOP-7"', $board, 'An Inbox story is on the loose board; it belongs to the Inbox.' );
		$this->assertStringNotContainsString( 'data-key="SHOP-4"', $board, "An epic's story is on the loose board." );

		Stories::set_parent( $this->lead, 'SHOP-6', 'SHOP-5' );
		$this->assertStringNotContainsString( 'Not in an epic yet', $this->page( '/p/SHOP/' ), 'A loose card with nothing in it.' );
	}

	public function test_a_row_opens_in_place_to_its_lanes_and_its_board() {
		$this->put( 'SHOP-3', 'active', 5, 'example app lead / dev 2' ); // in SHOP-2, inside SHOP-1
		for ( $i = 8; $i <= 18; $i++ ) { // 11 more in SHOP-1, 9 left Ready: Next up has 10 and shows LANE_CARDS
			Stories::add( $this->lead, 'SHOP', "Mission $i", '', 'story', 'SHOP-1' );
			$this->put( "SHOP-$i", 'ready', 1 );
		}
		$this->put( 'SHOP-8', 'review', 1 );
		$this->put( 'SHOP-9', 'done', 1 );
		$html = $this->page( '/p/SHOP/' );
		$this->assertStringContainsString( 'data-epx="1" aria-expanded="false" aria-controls="epx-1"', $html );
		$this->assertStringContainsString( '<div class="epx" id="epx-1" data-epx-load="/p/SHOP/?epic_part=1" hidden></div>', $html, 'Read when it opens, not with the page; the address keeps the board\'s filters.' );
		$this->assertStringNotContainsString( 'class="lanes"', $html );

		$lanes = $this->page( '/p/SHOP/?epic_part=1' );
		$this->assertStringNotContainsString( '<html', $lanes, 'Only the lanes.' );
		preg_match_all( '#<h4>([^<]*)</h4>#', $lanes, $m );
		$this->assertSame( array( 'Being worked on · 1', 'To check · 1', 'Blocked · 0', 'Next up · 10' ), $m[1], 'Through its sub-epic; done stories left out.' );
		$this->assertStringContainsString( '<a class="lcard" href="' . esc_url( home_url( '/s/SHOP-3/' ) ) . '"><span class="key">SHOP-3</span>Load a save</a>', $lanes );
		$this->assertSame( 1 + 1 + DispatchTheme\LANE_CARDS, substr_count( $lanes, 'class="lcard"' ) );
		$this->assertStringContainsString( 'and 2 more', $lanes );
		$this->assertStringContainsString( '<p class="muted small">None</p>', $lanes );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/p/SHOP/e/1/' ) ) . '">Open this version&#039;s board</a>', $lanes );

		$loose = $this->page( '/p/SHOP/?epic_part=none' );
		$this->assertStringContainsString( '<h4>Next up · 1</h4>', $loose );
		$this->assertStringContainsString( '>SHOP-6</span>Old loose story', $loose );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/p/SHOP/e/none/' ) ) . '"', $loose );

		$this->expectException( Dispatch\Error::class );
		DispatchTheme\epic_lanes( $this->lead, 'SHOP', '4' ); // a story, not an epic
	}

	public function test_open_epics_keep_the_order_people_give_them_and_can_be_moved() { // DSP-226
		$this->put( 'SHOP-5', 'active' ); // an epic's own status, which the board's list sorts by first, mustn't decide its row
		\Dispatch\Service\Queue::reorder( $this->lead, 'SHOP', array( 'SHOP-5' ) ); // Radar to the top of the queue
		$next = $this->group( $this->page( '/p/SHOP/' ), 'Up next' );
		$this->assertLessThan( strpos( $next, 'data-epx="0"' ), strpos( $next, 'data-epx="5"' ), 'Radar was moved above the standing epic.' );
		$this->assertMatchesRegularExpression( '#data-epx="5"[^>]* draggable="true" data-key="SHOP-5" data-place="1" data-group="next"#', $next );
		$this->assertStringContainsString( 'aria-label="Move SHOP-5"', $next );
		$this->assertStringContainsString( 'data-move="top"', $next );
		$this->assertMatchesRegularExpression( '#data-epx="none"[^>]*>#', $next );
		$this->assertDoesNotMatchRegularExpression( '#data-epx="none"[^>]*draggable#', $next, 'The loose stories have no place to move.' );

		Stories::add( $this->lead, 'SHOP', 'Sound', '', 'epic' ); // SHOP-8, at the end of the queue
		$this->put( 'SHOP-8', 'ready' );
		\Dispatch\Service\Queue::reorder( $this->lead, 'SHOP', array( 'SHOP-8' ) );
		$next = $this->group( $this->page( '/p/SHOP/' ), 'Up next' );
		$this->assertLessThan( strpos( $next, 'data-epx="5"' ), strpos( $next, 'data-epx="8"' ), 'The newest place wins.' );

		$this->put( 'SHOP-3', 'done', 5 );
		$this->put( 'SHOP-4', 'done', 3 );
		$this->put( 'SHOP-1', 'done' );
		$this->assertStringNotContainsString( 'draggable', $this->group( $this->page( '/p/SHOP/' ), 'Done' ), 'A finished epic has no place in the queue.' );
	}

	public function test_twelve_rows_show_at_first_and_the_rest_on_ask() {
		for ( $i = 1; $i <= 12; $i++ ) {
			Stories::add( $this->lead, 'SHOP', "Version $i", '', 'epic' ); // 12 more Up next: 16 rows with SHOP-1, SHOP-5, SHOP-0 and the loose one
		}
		$html = $this->page( '/p/SHOP/' );
		$this->assertSame( 16, preg_match_all( '#class="ep( dim)?"#', $html ) );
		$this->assertSame( 4, substr_count( $html, ' hidden data-later>' ), 'The rows after the first 12.' );
		$this->assertStringContainsString( '<span>12 of 16 versions</span><a class="button small" href="/p/SHOP/?epics=all#versions">Show the other 4</a>', $html );
		$all = $this->page( '/p/SHOP/?epics=all' );
		$this->assertStringNotContainsString( 'data-later', $all, 'Without the script, every row.' );
		$this->assertStringNotContainsString( 'Show the other', $all );
	}

	public function test_about_text_is_the_about_part_or_the_first_paragraph_after_what() {
		$this->assertSame( 'One. Two.', DispatchTheme\epic_about( "What: x.\n\nAbout this\nOne. Two. Three.\n\nNext." ) );
		$this->assertSame( 'Saves load. Fast.', DispatchTheme\epic_about( "What: saves load. Fast. Always.\n\n- a list" ) );
		$this->assertSame( 'Read the file (docs/a.html; open it) first.', DispatchTheme\epic_about( "What: Read the file (docs/a.html; open it) first.\n\nMore." ) );
		$this->assertSame( 'Just a line', DispatchTheme\epic_about( 'Just a line' ) );
		$this->assertSame( '', DispatchTheme\epic_about( null ) );
	}
}
