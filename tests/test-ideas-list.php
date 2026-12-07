<?php
use Dispatch\Actor;
use Dispatch\Service\Ideas;
use Dispatch\Service\Projects;

/**
 * The Ideas link is always on the board, and the Ideas page lists every idea to read (DSP-161), filtered by group and
 * state, each Yes linked to its story; the one-at-a-time sorter stays the default.
 */
class Test_Ideas_List extends Dispatch_TestCase {

	private Actor $veronica;

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->veronica = $this->member( 'web' );
		Projects::create( $this->veronica, 'WIKI', 'Team Wiki', '', false );
		Projects::create( $this->veronica, 'EMP', 'Empty', '', false );
		Ideas::add( $this->veronica, 'WIKI', array(
			array( 'title' => 'A darts league', 'body' => 'Tuesday nights.', 'group' => 'The bar', 'source' => 'The ideas doc' ),
			array( 'title' => 'Happy hour', 'body' => 'Five to seven.', 'group' => 'The bar' ),
			array( 'title' => 'Herb garden', 'body' => 'By the back door.', 'group' => 'Garden' ),
			array( 'title' => 'A jukebox', 'body' => '' ),
		) );
		Ideas::choose( $this->veronica, 'WIKI', 1, 'yes', 'Ask Sam first.' );
		Ideas::choose( $this->veronica, 'WIKI', 2, 'no', 'Too loud.' );
		Ideas::choose( $this->veronica, 'WIKI', 3, 'later' );
		wp_set_current_user( $this->veronica->user_id );
		$this->set_permalink_structure( '/%postname%/' );
	}

	private function page( string $path ): string {
		$this->go_to( home_url( $path ) );
		$_GET = array();
		parse_str( (string) wp_parse_url( $path, PHP_URL_QUERY ), $_GET );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	private function numbers( string $group = '', string $state = '' ): array {
		return array_column( Ideas::list( $this->veronica, 'WIKI', $group, $state )['list'], 'number' );
	}

	public function test_every_board_links_to_its_ideas_with_or_without_any() {
		$button = fn( string $key, string $text ) => '<a class="button small ideasbutton" href="' . home_url( "/p/$key/ideas/" ) . '">' . $text . '</a>';
		$board  = $this->page( '/p/WIKI/' );
		$this->assertStringContainsString( $button( 'WIKI', 'Ideas · 2 to sort' ), $board, 'New and put off: 2 to sort, as a button.' );
		$this->assertMatchesRegularExpression( '#<div class="titlerow">\s*<h1 class="display">Team Wiki .*?</h1>\s*(<\?php.*?\?>)?\s*<a class="button small ideasbutton"#s', $board, 'Beside the title, not down in the muted line.' );
		$empty = $this->page( '/p/EMP/' );
		$this->assertStringContainsString( $button( 'EMP', 'Ideas' ), $empty, 'An empty bank still has its button.' );
		$this->assertDoesNotMatchRegularExpression( '#ideasbutton"[^>]*>Ideas · #', $empty, 'No count on the button.' );
		$this->assertStringContainsString( 'Ideas get here when an agent adds them with add_ideas', $this->page( '/p/EMP/ideas/' ) );
		$this->assertStringContainsString( 'Ideas get here when an agent adds them with add_ideas', $this->page( '/p/EMP/ideas/?list=1' ) );
	}

	public function test_the_list_filters_by_group_and_state() {
		$this->assertSame( array( 1, 2, 3, 4 ), $this->numbers() );
		$this->assertSame( array( 1, 2 ), $this->numbers( 'The bar' ) );
		$this->assertSame( array( 4 ), $this->numbers( Ideas::NO_GROUP ), 'The ideas with no group.' );
		$this->assertSame( array( 1 ), $this->numbers( '', 'yes' ) );
		$this->assertSame( array( 2 ), $this->numbers( 'The bar', 'no' ), 'Both at once.' );
		$this->assertSame( array(), $this->numbers( 'Garden', 'yes' ) );
		$this->assertSame( array( 1, 2, 3, 4 ), $this->numbers( 'Gone', 'maybe' ), 'Unknown filters fall back to all.' );
		$one = Ideas::list( $this->veronica, 'WIKI', '', 'yes' )['list'][0];
		$this->assertSame( array( 'yes', 'Ask Sam first.', 'WIKI-1' ), array( $one['state'], $one['note'], $one['story'] ) );
	}

	public function test_the_list_view_shows_each_idea_with_its_story_and_the_sorter_stays_the_default() {
		$sorter = $this->page( '/p/WIKI/ideas/' );
		$this->assertStringContainsString( '<h2>A jukebox</h2>', $sorter, 'One idea at a time: the new one first.' );
		$this->assertStringNotContainsString( '<h2>Happy hour</h2>', $sorter );
		$this->assertStringContainsString( '<b>Sort one at a time</b>', $sorter, 'The sorter is the default.' );
		$this->assertStringContainsString( '?list=1">All as a list</a>', $sorter );

		$html = $this->page( '/p/WIKI/ideas/?list=1&group=The+bar' );
		$this->assertStringContainsString( '<b>All as a list</b>', $html );
		$this->assertStringContainsString( '>Sort one at a time</a>', $html );
		$this->assertStringContainsString( '<h2>A darts league</h2>', $html );
		$this->assertStringContainsString( '<h2>Happy hour</h2>', $html );
		$this->assertStringNotContainsString( '<h2>Herb garden</h2>', $html, 'Filtered to The bar.' );
		$this->assertStringContainsString( '<a class="small" href="' . home_url( '/s/WIKI-1/' ) . '">WIKI-1</a>', $html, 'A Yes links to its story.' );
		$this->assertStringContainsString( 'Note: Too loud.', $html );
		$this->assertStringContainsString( '<option value="The bar" selected=\'selected\'>The bar (2)</option>', $html );
		$this->assertStringContainsString( '<option value="(no group)">No group (1)</option>', $html );
		$this->assertStringContainsString( '<small>2 match · 4 in all</small>', $html, 'How many match the filter.' );
	}

	public function test_the_list_comes_25_at_a_time_with_load_more_and_the_counts_stay_whole() { // DSP-215
		$more = array();
		for ( $n = 5; $n <= 60; $n++ ) {
			$more[] = array( 'title' => "Idea number $n", 'group' => 'Garden' );
		}
		Ideas::add( $this->veronica, 'WIKI', $more );
		$titles = fn( string $html ) => preg_match_all( '#<article class="panel ideaitem">.*?<h2>([^<]*)</h2>#s', $html, $m ) ? $m[1] : array();
		$named  = fn( int $a, int $b ) => array_map( fn( $n ) => "Idea number $n", range( $a, $b ) );

		$html = $this->page( '/p/WIKI/ideas/?list=1' );
		$this->assertSame( array_merge( array( 'A darts league', 'Happy hour', 'Herb garden', 'A jukebox' ), $named( 5, 25 ) ), $titles( $html ), 'The first 25, in number order.' );
		$this->assertStringContainsString( 'Showing 25 of 60', $html );
		$this->assertStringContainsString( '<a class="button quiet" href="' . esc_url( home_url( '/p/WIKI/ideas/?list=1&from=25' ) ) . '">Load 25 more</a>', $html );
		$this->assertMatchesRegularExpression( '#<small>\s*60 in all\s*</small>#', $html, 'With no filter, how many there are; the line under the list says how many are shown.' );
		$this->assertStringContainsString( '>Garden (57)</option>', $html, 'Each filter counts every idea, not the page.' );
		$this->assertStringContainsString( '>Not sorted (57)</option>', $html );

		$rows = $this->page( '/p/WIKI/ideas/?list=1&from=25&ideas_part=rows' );
		$this->assertStringNotContainsString( '<html', $rows, 'Load more gets only the ideas.' );
		$this->assertStringNotContainsString( 'class="crumbs"', $rows );
		$this->assertSame( $named( 26, 50 ), $titles( $rows ) );
		$this->assertStringContainsString( 'Showing 50 of 60', $rows );
		$this->assertStringContainsString( 'Load 10 more', $rows );
		$last = $this->page( '/p/WIKI/ideas/?list=1&from=50&ideas_part=rows' );
		$this->assertSame( $named( 51, 60 ), $titles( $last ) );
		$this->assertStringContainsString( 'Showing 60 of 60', $last );
		$this->assertStringNotContainsString( 'Load ', $last, 'Nothing left to load.' );

		$garden = $this->page( '/p/WIKI/ideas/?list=1&group=Garden&state=new' );
		$this->assertSame( $named( 5, 29 ), $titles( $garden ) );
		$this->assertMatchesRegularExpression( '#<small>\s*56 match · 60 in all\s*</small>#', $garden, 'How many match the filters, not how many are on the page.' );
		$this->assertStringContainsString( esc_url( home_url( '/p/WIKI/ideas/?list=1&group=Garden&state=new&from=25' ) ), $garden, 'Load more keeps the filters.' );
		$this->assertSame( $named( 55, 60 ), $titles( $this->page( '/p/WIKI/ideas/?list=1&group=Garden&state=new&from=50&ideas_part=rows' ) ) );

		$this->assertCount( 50, $titles( $this->page( '/p/WIKI/ideas/?list=1&from=25' ) ), 'Without the script, the page shows every idea up to there.' );
		$page = Ideas::list( $this->veronica, 'WIKI', '', '', 25, 25 );
		$this->assertSame( array( 25, 60, 26 ), array( $page['offset'], $page['total'], $page['list'][0]['number'] ) );
	}

	public function test_the_projects_page_links_each_project_s_ideas() { // DSP-162
		$html = $this->page( '/' );
		$this->assertStringContainsString( '<a class="ideaslink small" href="' . home_url( '/p/WIKI/ideas/' ) . '">Ideas · 2 to sort</a>', $html );
		$this->assertStringContainsString( '<a class="ideaslink small" href="' . home_url( '/p/EMP/ideas/' ) . '">Ideas</a>', $html, 'Shown with no ideas too.' );
		$this->assertStringContainsString( '<a class="key display cover" href="' . home_url( '/p/WIKI/' ) . '">WIKI</a>', $html, 'The card still opens the board.' );
		$this->assertDoesNotMatchRegularExpression( '#<a [^>]*>(?:(?!</a>).)*<a #s', $html, 'No link inside another.' );
		$this->assertSame( array( 'WIKI' => 2, 'EMP' => 0 ), Ideas::left_for( array( 'WIKI', 'EMP' ) ) );
	}
}
