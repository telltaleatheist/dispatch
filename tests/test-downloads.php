<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;
use Dispatch\Service\Updates;
use Dispatch\Service\Workflow;

/**
 * Downloads (DSP-159): files only the owner can fetch, asked for with ask_owner's download, kept as questions of kind
 * download. One item per link in a project; the stories asking wait on it (waits_on) until the owner marks it
 * Downloaded, or Won't get; agents list and withdraw them; the owner works through them on the Assets page (DSP-243).
 */
class Test_Downloads extends Dispatch_TestCase {

	const STOOL = 'https://sketchfab.com/3d-models/bar-stool-1234';

	private Actor $veronica; // the owner
	private Actor $dev;
	private Actor $other;    // another session of a member

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->veronica = $this->owner( 'web' );
		$this->dev      = new Actor( $this->veronica->user_id, 'wiki dev 1' );
		$this->other    = $this->member( 'wiki dev 2' );
		Projects::create( $this->veronica, 'WIKI', 'Team Wiki' );
		Projects::share( $this->veronica, 'WIKI', (string) get_userdata( $this->other->user_id )->user_login );
		foreach ( array( 'The bar', 'The stools', 'The lamps' ) as $i => $t ) {
			Stories::add( $this->dev, 'WIKI', $t );
			Estimates::triage( $this->dev, 'WIKI-' . ( $i + 1 ), 'story', 'Done when done.', '2', 'high', 'Small.', 'WIKI-0' );
		}
	}

	private function ask( Actor $who, string $key, string $url = self::STOOL, string $why = 'To model the bar.' ): array {
		return Questions::ask( $who, $key, $why, '', array( 'url' => $url, 'what' => 'The bar stool model', 'where_wanted' => 'assets/models/' ) );
	}

	private function last_comment( string $key ): string {
		$c = array_column( array_filter( Stories::get( $this->veronica, $key )['timeline'], fn( $x ) => 'comment' === $x['kind'] ), 'body' );
		return (string) end( $c );
	}

	public function test_an_agent_asks_for_a_download_and_the_story_waits_on_it() {
		$q = $this->ask( $this->dev, 'WIKI-1' );
		$this->assertSame( array( 'download', 'The bar stool model', self::STOOL, 'assets/models/', 'To model the bar.', 'open', array( 'WIKI-1' ), 'wiki dev 1' ),
			array( $q['kind'], $q['what'], $q['url'], $q['where_wanted'], $q['why'], $q['status'], $q['for'], $q['asked_by']['agent'] ) );
		$s = Stories::get( $this->veronica, 'WIKI-1' );
		$this->assertFalse( $s['needs_owner'], 'A download is a wait, not a question for the owner.' );
		$this->assertSame( array( array( 'id' => $q['id'], 'what' => 'The bar stool model', 'url' => self::STOOL, 'status' => 'open', 'where_wanted' => 'assets/models/', 'answer' => null, 'note' => null, 'answered_at' => null ) ), $s['downloads'] );
		$this->assertStringContainsString( "Download for the owner (Q{$q['id']}): The bar stool model, " . self::STOOL, $this->last_comment( 'WIKI-1' ) );
		$this->assertSame( array( "download Q{$q['id']}" ), Stories::list( $this->veronica, 'WIKI', array( 'numbers' => array( 1 ) ) )[0]['waits_on'] );
		$this->assertSame( array( "download Q{$q['id']}" ), array_column( Queue::queue( $this->veronica, 'WIKI' ), 'waits_on', 'key' )['WIKI-1'] );
		$this->assertSame( array(), Questions::list( $this->veronica, 'WIKI', 'open' ), 'Not among the questions.' );
		$this->assertArrayNotHasKey( 'downloads', Stories::get( $this->veronica, 'WIKI-2' ) );
	}

	public function test_a_story_waiting_on_a_download_can_t_be_started_until_it_is_downloaded() {
		$q = $this->ask( $this->dev, 'WIKI-1' );
		$e = $this->refused( 'waits', fn() => Workflow::check_out( $this->dev, 'WIKI-1' ) );
		$this->assertStringContainsString( "WIKI-1 waits on download Q{$q['id']}", $e->getMessage() );
		$this->assertNotContains( 'WIKI-1', array_column( Stories::list( $this->dev, 'WIKI', array( 'startable' => true ) ), 'key' ) );
		$this->assertNotContains( 'WIKI-1', array_column( Briefing::get( $this->dev, 'WIKI' )['next_up'], 'key' ) );
		$this->assertSame( 'WIKI-2', Queue::check_out_next( $this->dev, 'WIKI' )['key'], 'check_out with next skips it.' );
		Workflow::check_in( $this->dev, 'WIKI-2', 'pause', 'Later.' );

		$this->refused( 'forbidden', fn() => Questions::answer( $this->other, $q['id'], 'Downloads/stool.glb' ) ); // a member, not the owner
		$this->refused( 'invalid', fn() => Questions::answer( $this->veronica, $q['id'], '  ' ) );
		$this->refused( 'invalid', fn() => Questions::answer( $this->veronica, $q['id'], 'Yes.', 'answered' ) );
		$got = Questions::answer( $this->veronica, $q['id'], 'Downloads/stool.glb', 'downloaded', 'The free one.' );
		$this->assertSame( array( 'downloaded', 'Downloads/stool.glb', 'The free one.' ), array( $got['status'], $got['answer'], $got['note'] ) );
		$this->assertSame( "Downloaded (Q{$q['id']}): The bar stool model. Put at: Downloads/stool.glb\nNote: The free one.\nNothing blocks this now, so it can be started.", $this->last_comment( 'WIKI-1' ) );
		$this->assertSame( array(), Stories::list( $this->veronica, 'WIKI', array( 'numbers' => array( 1 ) ) )[0]['waits_on'] );
		Workflow::check_in( $this->dev, 'WIKI-2', 'hand_back', 'Not now.' );
		$this->assertSame( 'active', Workflow::check_out( $this->dev, 'WIKI-1' )['status'], 'Freed.' );
		$this->refused( 'wrong_status', fn() => Questions::answer( $this->veronica, $q['id'], 'Again.' ) );
	}

	public function test_the_same_link_asked_again_is_one_item_for_both_stories() {
		$a = $this->ask( $this->dev, 'WIKI-1' );
		$b = $this->ask( $this->other, 'WIKI-2', self::STOOL, 'For the stools too.' );
		$this->assertSame( array( $a['id'], true, array( 'WIKI-1', 'WIKI-2' ) ), array( $b['id'], $b['joined'], $b['for'] ) );
		$this->assertStringContainsString( "Waiting on a download already asked for (Q{$a['id']})", $this->last_comment( 'WIKI-2' ) );
		$this->assertSame( $a['id'], $this->ask( $this->other, 'WIKI-2' )['id'], 'Asked again from the same story: still one.' );
		$this->assertCount( 1, Questions::list( $this->veronica, 'WIKI', 'all', null, 'download' ) );
		$this->assertSame( array( $a['id'] ), array_column( Questions::list( $this->veronica, 'WIKI', 'all', 'WIKI-2', 'download' ), 'id' ) );
		$this->assertNotSame( $a['id'], $this->ask( $this->dev, 'WIKI-3', 'https://sketchfab.com/3d-models/lamp-9' )['id'], 'Another link is another item.' );

		Questions::answer( $this->veronica, $a['id'], 'Downloads/stool.glb' ); // no outcome: downloaded
		foreach ( array( 'WIKI-1', 'WIKI-2' ) as $key ) {
			$this->assertStringStartsWith( "Downloaded (Q{$a['id']})", $this->last_comment( $key ), "$key is told." );
		}
		$this->assertNotSame( $a['id'], $this->ask( $this->dev, 'WIKI-1' )['id'], 'Once downloaded, asking again is a new item.' );
	}

	public function test_won_t_get_and_withdrawn_close_it_and_say_why() {
		$a = $this->ask( $this->dev, 'WIKI-1' );
		Questions::answer( $this->veronica, $a['id'], 'It costs $80.', 'wont_get' );
		$this->assertSame( "Won't be downloaded (Q{$a['id']}): The bar stool model. Why: It costs \$80.\nNothing blocks this now, so it can be started.", $this->last_comment( 'WIKI-1' ) );

		$b = $this->ask( $this->dev, 'WIKI-2', 'https://sketchfab.com/3d-models/lamp-9' );
		$this->refused( 'invalid', fn() => Questions::answer( $this->dev, $b['id'], '', 'withdrawn' ) );
		$w = Questions::answer( $this->dev, $b['id'], 'Found one in the repo.', 'withdrawn' ); // an agent takes back its own
		$this->assertSame( array( 'withdrawn', 'wiki dev 1' ), array( $w['status'], $w['answered_by']['agent'] ) );
		$this->assertSame( array(), Questions::open_downloads( array( (int) Stories::row( $this->veronica, 'WIKI-2' )['id'] ) ) );

		$q = Questions::ask( $this->dev, 'WIKI-3', 'Oak or pine?' );
		$this->refused( 'invalid', fn() => Questions::answer( $this->veronica, $q['id'], 'Oak.', 'downloaded' ) );
	}

	public function test_only_whole_http_links_are_taken_and_none_is_fetched() {
		$fetched = 0;
		add_filter( 'pre_http_request', function ( $pre ) use ( &$fetched ) {
			++$fetched;
			return $pre;
		} );
		foreach ( array( '', 'ftp://example.com/x', 'javascript:alert(1)', 'sketchfab.com/3d-models/x', 'https://', 'https://exa mple.com/', 'https://example.com/"><script>', 'https://example.com/' . str_repeat( 'a', 2048 ) ) as $bad ) {
			$this->refused( 'invalid', fn() => $this->ask( $this->dev, 'WIKI-1', $bad ) );
		}
		$this->refused( 'invalid', fn() => Questions::ask( $this->dev, 'WIKI-1', 'Why.', '', array( 'url' => self::STOOL ) ) ); // no what
		$this->assertSame( 'http://example.com/a?b=1', $this->ask( $this->dev, 'WIKI-1', ' http://example.com/a?b=1 ' )['url'] );
		$this->assertSame( 0, $fetched, 'The server never fetches the link.' );
	}

	public function test_closing_the_story_withdraws_a_download_no_other_open_story_waits_on() {
		$a = $this->ask( $this->dev, 'WIKI-1' );
		$this->ask( $this->other, 'WIKI-2' );
		$solo = $this->ask( $this->dev, 'WIKI-3', 'https://sketchfab.com/3d-models/lamp-9' );
		Workflow::move( $this->veronica, 'WIKI-1', 'wontdo', 'Dropped.' );
		$this->assertSame( 'open', Questions::get( $this->veronica, $a['id'] )['status'], 'WIKI-2 still waits on it.' );
		Workflow::move( $this->veronica, 'WIKI-3', 'wontdo', 'Dropped.' );
		$this->assertSame( 'withdrawn', Questions::get( $this->veronica, $solo['id'] )['status'] );
	}

	public function test_the_briefing_counts_them_and_gives_each_agent_its_own() {
		$a = $this->ask( $this->dev, 'WIKI-1' );
		$this->ask( $this->other, 'WIKI-2', 'https://sketchfab.com/3d-models/lamp-9' );
		$b = Briefing::get( $this->dev, 'WIKI', true );
		$this->assertSame( 2, $b['downloads_waiting'] );
		$this->assertSame( array( $a['id'] ), array_column( $b['your_downloads']['open'], 'id' ), 'Its own, not the other session\'s.' );
		$this->assertArrayNotHasKey( 'downloaded', $b['your_downloads'] );
		$this->assertStringContainsString( 'Downloads waiting on the owner: 2, on the project\'s Assets page (/p/WIKI/assets/)', Briefing::session_text( $b ) );

		Questions::answer( $this->veronica, $a['id'], 'Downloads/stool.glb', 'downloaded', 'The free one.' );
		$b = Briefing::get( $this->dev, 'WIKI', true );
		$this->assertSame( 1, $b['downloads_waiting'] );
		$this->assertSame( array( array( 'id' => $a['id'], 'what' => 'The bar stool model', 'url' => self::STOOL, 'for' => array( 'WIKI-1' ), 'answer' => 'Downloads/stool.glb', 'note' => 'The free one.' ) ),
			array_map( fn( $d ) => array_diff_key( $d, array( 'answered_at' => 0 ) ), $b['your_downloads']['downloaded'] ) );
		$this->assertStringContainsString( "Downloaded for you (Q{$a['id']}): The bar stool model, put at Downloads/stool.glb (The free one.).", Briefing::session_text( $b ) );
		$this->assertArrayNotHasKey( 'your_downloads', Briefing::get( new Actor( $this->veronica->user_id, 'wiki dev 9' ), 'WIKI', true ) );

		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'questions' ) . ' SET answered_at = answered_at - INTERVAL 8 DAY WHERE id = %d', $a['id'] ) );
		$this->assertArrayNotHasKey( 'your_downloads', Briefing::get( $this->dev, 'WIKI', true ), 'A week on, no longer new.' );
	}

	public function test_the_tools_ask_list_and_mark_downloads() {
		$tools = Abilities::tools();
		$q = $tools['ask_owner']['run']( $this->dev, array( 'key' => 'WIKI-1', 'question' => 'To model the bar.', 'download' => array( 'url' => self::STOOL, 'what' => 'The bar stool model' ) ) );
		$this->assertSame( 'download', $q['kind'] );
		$listed = $tools['get_briefing']['run']( $this->dev, array( 'project' => 'WIKI', 'only' => 'downloads' ) );
		$this->assertSame( array( $q['id'] ), array_column( $listed['downloads'], 'id' ) );
		$this->assertSame( array(), $tools['get_briefing']['run']( $this->dev, array( 'project' => 'WIKI', 'only' => 'questions' ) )['questions'] );
		$done = $tools['answer_question']['run']( $this->veronica, array( 'id' => $q['id'], 'answer' => "Won't pay.", 'outcome' => 'wont_get' ) );
		$this->assertSame( 'wont_get', $done['status'] );
		$lamp = $this->ask( $this->dev, 'WIKI-2', 'https://sketchfab.com/3d-models/lamp-9' );
		$this->assertSame( 'downloaded', $tools['answer_question']['run']( $this->veronica, array( 'id' => $lamp['id'], 'answer' => 'Downloads/lamp.glb' ) )['status'] );

		add_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$kinds = array_column( Updates::get( $this->veronica, 'WIKI', 0, array( 'download_asked', 'downloaded', 'download_closed' ) )['events'], 'kind' );
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$this->assertSame( array( 'download_asked', 'download_closed', 'download_asked', 'downloaded' ), $kinds );
	}

	public function test_the_downloads_page_lists_them_with_links_and_the_board_has_its_button() {
		$a = $this->ask( $this->dev, 'WIKI-1' );
		$b = $this->ask( $this->dev, 'WIKI-2', 'https://sketchfab.com/3d-models/lamp-9?x=1&y=2' );
		Questions::answer( $this->veronica, $b['id'], 'Downloads/lamp.glb' );
		wp_set_current_user( $this->veronica->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$html = $page( '/p/WIKI/downloads/' );
		$this->assertStringContainsString( '1 waiting · 2 in all', $html );
		$this->assertStringContainsString( '<a href="' . self::STOOL . '" target="_blank" rel="noopener noreferrer nofollow">' . self::STOOL . '</a>', $html );
		$this->assertStringContainsString( 'https://sketchfab.com/3d-models/lamp-9?x=1&#038;y=2', $html, 'Escaped.' );
		$this->assertLessThan( strpos( $html, 'lamp-9' ), strpos( $html, 'bar-stool' ), 'The waiting one first.' );
		$this->assertStringContainsString( esc_attr( wp_json_encode( array( 'id' => $a['id'], 'outcome' => 'downloaded' ) ) ), $html, 'The owner can mark it.' );
		$this->assertStringContainsString( esc_attr( wp_json_encode( array( 'id' => $a['id'], 'outcome' => 'wont_get' ) ) ), $html );
		$this->assertStringContainsString( 'Downloads/lamp.glb', $html );

		$board = $page( '/p/WIKI/' );
		$this->assertMatchesRegularExpression( '#class="button small ideasbutton".*?</a>\s*(<\?php.*?\?>\s*)*<a class="button small ideasbutton downloadsbutton" href="' . preg_quote( home_url( '/p/WIKI/assets/' ), '#' ) . '">Assets · 1 waiting</a>#s', $board, 'Beside Ideas, with the count (Assets since DSP-243).' );
		$this->assertStringContainsString( 'waits on download Q' . $a['id'], $page( '/p/WIKI/?view=all' ), 'The card says what it waits on.' );
		$story = $page( '/s/WIKI-2/' );
		$this->assertStringContainsString( 'put at Downloads/lamp.glb', $story );

		wp_set_current_user( $this->other->user_id );
		$this->assertStringNotContainsString( 'outcome', $page( '/p/WIKI/downloads/' ), 'Only the owner marks them.' );
	}
}
