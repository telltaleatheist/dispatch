<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Blocked;
use Dispatch\Service\Links;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;

/**
 * The board's "Needs you" row (DSP-192): tiles for the questions, the ideas to sort, the Inbox, the stories waiting
 * to be checked and the Blocked ones that name nothing, each opening its list in place, as the owner's mockup shows.
 */
class Test_Needs_You extends Dispatch_TestCase {

	private Actor $omar;
	private int $asked;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$id         = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'display_name' => 'Omar' ) );
		wp_set_current_user( $id );
		$this->omar = new Actor( $id, 'web' );
		Projects::create( $this->omar, 'WIKI', 'Team Wiki', '', false );
		$status = function ( string $key, string $to, int $minute = 0, array $more = array() ) {
			Db::update( 'stories', array( 'status' => $to, 'updated_at' => gmdate( 'Y-m-d H:i:s', time() + 60 * $minute ) ) + $more, array( 'id' => Stories::row( $this->omar, $key )['id'] ) );
		};
		Stories::add( $this->omar, 'WIKI', 'Cut the boards' ); // WIKI-1, Ready
		$status( 'WIKI-1', 'ready' );
		Stories::add( $this->omar, 'WIKI', 'Glue the top' ); // WIKI-2, waits on WIKI-1
		Links::link( $this->omar, 'WIKI-2', 'blocked_by', 'WIKI-1' );
		$status( 'WIKI-2', 'blocked', 3 );
		Stories::add( $this->omar, 'WIKI', 'Pick a finish' ); // WIKI-3, waits on a question for the owner
		$this->asked = (int) Questions::ask( $this->omar, 'WIKI-3', 'Oil or wax?', 'Oil: it lasts longer.' )['id'];
		$status( 'WIKI-3', 'blocked', 2 );
		Stories::add( $this->omar, 'WIKI', 'The shed' ); // WIKI-4, blocked with nothing named
		$status( 'WIKI-4', 'blocked', 1 );
		Questions::ask( $this->omar, 'WIKI-1', 'Which saw?' ); // no recommendation
		for ( $i = 5; $i <= 34; $i++ ) { // 30 waiting to be checked, each changed a minute after the one before
			Stories::add( $this->omar, 'WIKI', "Checked $i" );
			$status( "WIKI-$i", 'review', $i, array( 'claimed_by_agent' => 'app dev 1', 'claimed_by_user' => $id, 'claimed_at' => gmdate( 'Y-m-d H:i:s' ) ) );
		}
		Stories::add( $this->omar, 'WIKI', 'Something new' ); // WIKI-35, in the Inbox
		Stories::add( $this->omar, 'WIKI', 'Sand the legs' ); // WIKI-36, waits on WIKI-1 too
		Links::link( $this->omar, 'WIKI-36', 'blocked_by', 'WIKI-1' );
		$status( 'WIKI-36', 'blocked' );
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

	/** The part of the page from one drawer to the next. */
	private function drawer( string $html, string $need ): string {
		$from = strpos( $html, "id=\"need-$need\"" );
		$this->assertNotFalse( $from, "The $need drawer is there." );
		$to = strpos( $html, 'class="drawer"', $from + 10 );
		return substr( $html, $from, false === $to ? strpos( $html, '</section>', $from ) - $from : $to - $from );
	}

	private function tile( string $html, string $need ): string {
		preg_match( '#<a class="need [^"]*" href="[^"]*" data-need="' . $need . '".*?</a>#s', $html, $m );
		return $m[0] ?? '';
	}

	public function test_the_board_starts_with_what_needs_the_owner_and_the_questions_open() {
		$html = $this->page( '/p/WIKI/' );
		$this->assertStringContainsString( 'id="needs"', $html );
		$this->assertLessThan( strpos( $html, 'id="team-h"' ), strpos( $html, 'id="needs"' ), 'Before who\'s working.' );

		$q = $this->tile( $html, 'questions' );
		$this->assertStringContainsString( 'class="need hot"', $q );
		$this->assertStringContainsString( 'aria-expanded="true"', $q, 'Questions open while any wait.' );
		$this->assertStringContainsString( '<span class="n">2</span>', $q );
		$this->assertStringContainsString( 'Agents asked, and are waiting on your answer.', $q );
		$this->assertMatchesRegularExpression( '#<a class="need calm" href="' . preg_quote( home_url( '/p/WIKI/ideas/' ), '#' ) . '">\s*<span class="n">0</span>\s*<span class="t">Ideas to sort</span>#', $html, 'Ideas go to the Ideas page.' );
		$this->assertStringContainsString( '<span class="n">1</span>', $this->tile( $html, 'inbox' ) );
		$review = $this->tile( $html, 'review' );
		$this->assertStringContainsString( 'class="need warn"', $review );
		$this->assertStringContainsString( '<span class="n">30</span>', $review );
		$this->assertStringContainsString( 'Review is off on WIKI, so no agent will check these.', $review );
		$blocked = $this->tile( $html, 'blocked' );
		$this->assertStringContainsString( '<span class="n">1</span>', $blocked, 'Only the one that names nothing.' );
		$this->assertStringContainsString( 'Blocked, no reason', $blocked );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/p/WIKI/?need=blocked' ) ) . '#needs"', $blocked, 'Without the script, a link to the board with it open.' );

		$asked = $this->drawer( $html, 'questions' );
		$this->assertStringStartsWith( 'id="need-questions">', $asked, 'Open.' );
		$this->assertStringContainsString( '2 questions waiting', $asked );
		$this->assertStringContainsString( 'Oil or wax?', $asked );
		$this->assertStringContainsString( '<b>Recommended:</b> Oil: it lasts longer.', $asked );
		$this->assertStringContainsString( 'data-tool="answer_question" data-fixed="' . esc_attr( wp_json_encode( array( 'id' => $this->asked, 'answer' => 'Oil: it lasts longer.' ) ) ) . '"', $asked, 'Take the recommendation answers with it.' );
		$this->assertSame( 1, substr_count( $asked, 'Take the recommendation' ), 'Only where there is one.' );
		$this->assertSame( 2, substr_count( $asked, 'name="answer"' ), 'Each can be answered in the owner\'s own words.' );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/p/WIKI/questions/' ) ) . '"', $asked, 'Every question, answered ones too.' );
		$closed = $this->drawer( $html, 'review' );
		$this->assertStringStartsWith( 'id="need-review" hidden>', $closed );
		$this->assertStringContainsString( '<div class="list" data-needs-load="' . esc_url( home_url( '/p/WIKI/?need=review&needs_part=review' ) . '#needs' ) . '"></div>', $closed, 'A closed list is read when it opens.' );
		$this->assertStringNotContainsString( 'class="li"', $closed );
		preg_match_all( '#<a class="title" href="[^"]*">([^<]*)</a>#', $this->page( '/p/WIKI/?need=review&needs_part=review' ), $m );
		$this->assertCount( 25, $m[1], 'Opening it fetches its first 25.' );
		$this->assertStringNotContainsString( '<a class="display" href="' . esc_url( home_url( '/p/WIKI/questions/' ) ) . '">', $html, 'Questions left the top menu.' );
	}

	public function test_blocked_says_what_each_waits_on_split_three_ways() {
		$this->assertSame( array( 'owner' => 1, 'story' => 2, 'none' => 1 ), Blocked::split( (int) Projects::row( $this->omar, 'WIKI' )['id'] ) );
		$html = $this->page( '/p/WIKI/?need=blocked' );
		$this->assertStringContainsString( 'aria-expanded="true"', $this->tile( $html, 'blocked' ) );
		$this->assertStringStartsWith( 'id="need-questions" hidden>', $this->drawer( $html, 'questions' ) );
		$blocked = $this->drawer( $html, 'blocked' );
		$this->assertStringStartsWith( 'id="need-blocked">', $blocked );
		$this->assertStringContainsString( '4 blocked', $blocked );
		$this->assertStringContainsString( '<b class="ok">2</b> Wait on another story.', $blocked );
		$this->assertStringContainsString( '<b>1</b> Wait on your answer or a download.', $blocked );
		$this->assertStringContainsString( '<b class="why">1</b> Say nothing', $blocked );
		$this->assertMatchesRegularExpression( '#>Glue the top</a>.*?<span class="ok">Waits on WIKI-1</span>#s', $blocked );
		$this->assertMatchesRegularExpression( '#>Pick a finish</a>.*?<span class="ok">Waits on question Q' . $this->asked . '</span>#s', $blocked );
		$this->assertMatchesRegularExpression( '#>The shed</a>.*?<span class="why">Says nothing.</span>#s', $blocked );
	}

	public function test_the_stories_waiting_to_be_checked_come_25_at_a_time_and_review_can_be_turned_on() {
		$html   = $this->page( '/p/WIKI/?need=review' );
		$review = $this->drawer( $html, 'review' );
		preg_match_all( '#<a class="title" href="[^"]*">([^<]*)</a>#', $review, $m );
		$this->assertSame( array_map( fn( $i ) => "Checked $i", range( 34, 10 ) ), $m[1], 'Newest change first, 25 of them.' );
		$this->assertStringContainsString( 'finished by app dev 1', $review );
		$this->assertStringContainsString( 'Showing 25 of 30', $review );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/p/WIKI/?need=review&from=25' ) ) . '#needs">Load 5 more</a>', $review );
		$this->assertStringContainsString( 'data-tool="update_project" data-fixed="' . esc_attr( wp_json_encode( array( 'project' => 'WIKI', 'review' => true ) ) ) . '"', $review, 'Turn review on.' );

		$rows = $this->page( '/p/WIKI/?need=review&from=25&needs_part=review' );
		$this->assertStringNotContainsString( '<html', $rows, 'Load more gets only the rows.' );
		preg_match_all( '#<a class="title" href="[^"]*">([^<]*)</a>#', $rows, $m );
		$this->assertSame( array( 'Checked 9', 'Checked 8', 'Checked 7', 'Checked 6', 'Checked 5' ), $m[1] );
		$this->assertStringContainsString( 'Showing 30 of 30', $rows );
		$this->assertStringNotContainsString( 'Load ', $rows );

		Projects::update( $this->omar, 'WIKI', array( 'review' => true ) );
		$on = $this->page( '/p/WIKI/' );
		$this->assertStringContainsString( 'class="need calm"', $this->tile( $on, 'review' ), 'Someone is coming for these now.' );
		$this->assertStringContainsString( 'Review is on: another agent checks these.', $this->tile( $on, 'review' ) );
		$this->assertStringNotContainsString( 'Turn review on', $on );
	}

	public function test_only_the_owner_answers_and_every_list_says_when_it_is_empty() {
		$vera = $this->member( 'web' );
		wp_set_current_user( $vera->user_id );
		$html  = $this->page( '/p/WIKI/' );
		$asked = $this->drawer( $html, 'questions' );
		$this->assertStringContainsString( esc_html( 'Only the project\'s owner answers these.' ), $asked );
		$this->assertStringNotContainsString( 'answer_question', $asked );
		$this->assertStringContainsString( 'Oil or wax?', $asked, 'Still there to read.' );

		wp_set_current_user( $this->omar->user_id );
		foreach ( Questions::list( $this->omar, 'WIKI', 'open' ) as $q ) {
			Questions::answer( $this->omar, $q['id'], 'Done.' );
		}
		$calm = $this->page( '/p/WIKI/' );
		$this->assertStringContainsString( 'aria-expanded="false"', $this->tile( $calm, 'questions' ), 'Nothing open when no question waits.' );
		$this->assertStringContainsString( 'No agent is waiting on an answer.', $this->tile( $calm, 'questions' ) );
	}
}
