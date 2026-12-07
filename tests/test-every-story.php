<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * The list of every story under the board (DSP-195), as the owner asked: tabs for each status with its count, a
 * search over titles and bodies, full rows, 25 at a time with "Load more" fetching the next page, newest change first.
 */
class Test_Every_Story extends Dispatch_TestCase {

	private Actor $omar;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$id         = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'display_name' => 'Omar' ) );
		wp_set_current_user( $id );
		$this->omar = new Actor( $id, 'web' );
		Projects::create( $this->omar, 'WIKI', 'Team Wiki', '', true );
		$epic = Stories::add( $this->omar, 'WIKI', 'The bar', '', 'epic' )['key']; // WIKI-1
		// 30 in Ready beside the standing epic, each changed a minute after the one before; 2 Done; 1 Blocked about the pump house.
		for ( $i = 1; $i <= 33; $i++ ) {
			$key    = Stories::add( $this->omar, 'WIKI', "Story $i", 33 === $i ? 'Getting water from the pump house.' : 'Plain.' )['key'];
			$status = $i > 30 ? ( 33 === $i ? 'blocked' : 'done' ) : 'ready';
			Db::update( 'stories', array( 'status' => $status, 'points' => 3, 'updated_at' => gmdate( 'Y-m-d H:i:s', time() + 60 * $i ), 'parent_id' => 10 === $i ? Stories::row( $this->omar, $epic )['id'] : null ), array( 'id' => Stories::row( $this->omar, $key )['id'] ) );
		}
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	private function page( string $path ): string {
		$this->go_to( home_url( $path ) );
		$_GET = array();
		parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $_GET );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	/** The story titles in the rows, in order. */
	private function titles( string $html ): array {
		preg_match_all( '#<a class="title" href="[^"]*">([^<]*)</a>#', $html, $m );
		return $m[1];
	}

	public function test_the_board_shows_every_story_with_tabs_newest_change_first_and_a_page_at_a_time() {
		$html = $this->page( '/p/WIKI/' );
		$this->assertStringContainsString( 'id="every"', $html );
		$this->assertMatchesRegularExpression( '#aria-selected="true" href="[^"]*every=ready[^"]*">Ready<b>31</b>#', $html, 'Ready first, with its count (the standing epic too).' );
		$this->assertMatchesRegularExpression( '#>Done<b>2</b>#', $html );
		$this->assertMatchesRegularExpression( '#>Blocked<b>1</b>#', $html );
		$this->assertMatchesRegularExpression( '#>Inbox<b>1</b>#', $html, 'The epic, still in the Inbox.' );
		$every = substr( $html, strpos( $html, 'id="every"' ) );
		$this->assertSame( array_map( fn( $i ) => "Story $i", range( 30, 6 ) ), $this->titles( $every ), 'Newest change first, 25 of them.' );
		$this->assertStringContainsString( 'Showing 25 of 31', $every );
		$this->assertStringContainsString( 'Load 6 more', $every );
		$this->assertStringContainsString( '>The bar</a></span>', $every, 'Its epic under its title.' );
		$this->assertStringContainsString( '<span class="side">3 pt</span>', $every );

		$rows = $this->page( '/p/WIKI/?every=ready&from=25&every_part=rows' );
		$this->assertStringNotContainsString( '<html', $rows, 'Load more gets only the rows.' );
		$this->assertStringNotContainsString( 'id="every"', $rows );
		$this->assertSame( array( 'Story 5', 'Story 4', 'Story 3', 'Story 2', 'Story 1', Projects::STANDING_EPIC ), $this->titles( $rows ) );
		$this->assertStringContainsString( 'Showing 31 of 31', $rows );
		$this->assertStringNotContainsString( 'Load ', $rows, 'Nothing left to load.' );

		\Dispatch\Service\Links::link( $this->omar, 'WIKI-5', 'release', 'v1' );
		$this->assertStringContainsString( 'id="every"', $this->page( '/p/WIKI/?view=all' ) );
		$this->assertStringNotContainsString( 'id="every"', $this->page( '/p/WIKI/?view=all&release=v1' ), 'A board of one release shows only that release.' );

		$whole = $this->page( '/p/WIKI/?every=ready&from=25' );
		$this->assertCount( 31, $this->titles( substr( $whole, strpos( $whole, 'id="every"' ) ) ), 'Without the script, the page draws every row up to there.' );
	}

	public function test_a_tab_and_a_search_fetch_the_section() {
		$done = $this->page( '/p/WIKI/?every=done&every_part=section' );
		$this->assertStringStartsWith( '<section class="every" id="every"', trim( $done ), 'Only the section.' );
		$this->assertSame( array( 'Story 32', 'Story 31' ), $this->titles( $done ) );

		$found = $this->page( '/p/WIKI/?every=ready&q=pump+house&every_part=section' );
		$this->assertMatchesRegularExpression( '#>Ready<b>0</b>#', $found, 'The counts follow the search.' );
		$this->assertMatchesRegularExpression( '#>Blocked<b>1</b>#', $found );
		$this->assertSame( array(), $this->titles( $found ) );
		$this->assertStringContainsString( 'No Ready story matches.', $found );
		$this->assertStringContainsString( 'every=blocked&#038;q=pump%20house', $found, 'The tabs keep the search.' );
		$this->assertSame( array( 'Story 33' ), $this->titles( $this->page( '/p/WIKI/?every=blocked&q=pump+house&every_part=section' ) ), 'Found by its body.' );

		$this->assertSame( array( 'Story 30' ), $this->titles( $this->page( '/p/WIKI/?every=ready&q=Story+30&every_part=section' ) ), 'And by its title.' );
	}

	public function test_someone_who_cannot_see_the_project_gets_no_rows() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_member' ) ) );
		$this->assertSame( array(), $this->titles( $this->page( '/p/WIKI/?every=ready&every_part=rows' ) ) );
	}
}
