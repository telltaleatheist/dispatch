<?php
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Ideas;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Search;
use Dispatch\Service\Stories;
use Dispatch\Service\Updates;

/**
 * A project's bank of ideas (DSP-153): WIKI's owner keeps about 890 in a document and wants to sort them in Dispatch
 * without them filling the board. An agent loads them in a few calls; none reaches the board or its counts; get_updates
 * and search see them.
 */
class Test_Ideas extends Dispatch_TestCase {

	private Actor $coordinator; // Veronica's agent: she made WIKI
	private Actor $sam;         // another Dispatch user

	public function set_up() {
		parent::set_up();
		add_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$this->coordinator = $this->member( 'Coordinator' );
		$this->sam         = $this->member( 'sam dev' );
		Projects::create( $this->coordinator, 'WIKI', 'Team Wiki', '', false );
		Stories::add( $this->coordinator, 'WIKI', 'Fix the shelf' );
	}

	public function tear_down() {
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		parent::tear_down();
	}

	/** $n ideas from $from on, in two groups, like the owner's document. */
	private function bank( int $from, int $n ): array {
		$out = array();
		for ( $i = $from; $i < $from + $n; $i++ ) {
			$out[] = array( 'title' => "Idea number $i", 'body' => "Something worth trying, number $i.", 'group' => $i % 2 ? 'The bar' : 'Conversations' );
		}
		return $out;
	}

	public function test_an_agent_loads_900_ideas_in_two_calls_and_none_reaches_the_board() {
		$before = array(
			'count'    => Stories::count( $this->coordinator, 'WIKI', array() ),
			'board'    => count( Stories::list( $this->coordinator, 'WIKI', array( 'board' => true ) ) ),
			'queue'    => Queue::queue( $this->coordinator, 'WIKI' ),
			'briefing' => Briefing::get( $this->coordinator, 'WIKI' ),
		);

		$start = microtime( true );
		$one   = Ideas::add( $this->coordinator, 'WIKI', $this->bank( 1, 500 ), '', 'The ideas document' );
		$two   = Ideas::add( $this->coordinator, 'WIKI', $this->bank( 501, 400 ) );
		$this->assertLessThan( 20, microtime( true ) - $start, '900 ideas took too long to add.' );
		$this->assertSame( array( 500, array( 'first' => 1, 'last' => 500 ) ), array( $one['added'], $one['numbers'] ) );
		$this->assertSame( array( 400, array( 'first' => 501, 'last' => 900 ) ), array( $two['added'], $two['numbers'] ) );
		$this->assertSame( 900, $two['ideas'] );
		$this->assertSame( array( 'new' => 900, 'yes' => 0, 'later' => 0, 'no' => 0 ), $two['by_state'] );
		$idea = Ideas::get( $this->sam, 'WIKI', 7 );
		$this->assertSame( array( 'Idea number 7', 'The bar', 'The ideas document', 'new' ), array( $idea['title'], $idea['group'], $idea['source'], $idea['state'] ) );

		$again = Ideas::add( $this->coordinator, 'WIKI', array_merge( $this->bank( 499, 2 ), array( array( 'title' => 'IDEA NUMBER 9' ), array( 'title' => 'A new one' ), array( 'title' => 'a new ONE' ) ) ) );
		$this->assertSame( array( 1, 4 ), array( $again['added'], $again['skipped_count'] ), 'A title already there, in any case, or twice in the call, is skipped.' );
		$this->assertSame( array( 'Idea number 499', 'Idea number 500', 'IDEA NUMBER 9', 'a new ONE' ), $again['skipped'] );

		$after = array(
			'count'    => Stories::count( $this->coordinator, 'WIKI', array() ),
			'board'    => count( Stories::list( $this->coordinator, 'WIKI', array( 'board' => true ) ) ),
			'queue'    => Queue::queue( $this->coordinator, 'WIKI' ),
			'briefing' => Briefing::get( $this->coordinator, 'WIKI' ),
		);
		$this->assertSame( $before, $after, 'Ideas reached the board, its counts, the queue or the briefing.' );

		wp_set_current_user( $this->coordinator->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/p/WIKI/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( 'Team Wiki', $html, 'Not the board.' );
		$this->assertStringNotContainsString( 'Idea number', $html, 'An idea shows on the board.' );
	}

	public function test_a_bad_idea_saves_nothing_and_says_which() {
		$bank = $this->bank( 1, 3 );
		$bank[1]['title'] = ' ';
		$e = $this->refused( 'invalid', fn() => Ideas::add( $this->coordinator, 'WIKI', $bank ) );
		$this->assertStringContainsString( 'Idea 2 needs a title', $e->getMessage() );
		$bank[1] = array( 'title' => 'Long', 'body' => str_repeat( 'x', Ideas::BODY_MAX + 1 ) );
		$this->assertStringContainsString( 'Idea 2 ("Long")', $this->refused( 'invalid', fn() => Ideas::add( $this->coordinator, 'WIKI', $bank ) )->getMessage() );
		$this->refused( 'invalid', fn() => Ideas::add( $this->coordinator, 'WIKI', $this->bank( 1, Ideas::MAX_PER_CALL + 1 ) ) );
		$this->refused( 'invalid', fn() => Ideas::add( $this->coordinator, 'WIKI', array() ) );
		$this->assertSame( 0, Ideas::counts( (int) Projects::row( $this->coordinator, 'WIKI' )['id'] )['ideas'], 'Nothing was added.' );
		$this->assertSame( 2, Ideas::add( $this->coordinator, 'WIKI', '[{"title":"From JSON"},{"title":"Another"}]' )['added'], 'A JSON list as text works too.' );
	}

	public function test_only_the_owner_or_lead_sorts_them() {
		Ideas::add( $this->coordinator, 'WIKI', $this->bank( 1, 2 ) );
		$this->refused( 'forbidden', fn() => Ideas::decide( $this->sam, 'WIKI', 1, 'yes' ) );
		$this->refused( 'invalid', fn() => Ideas::decide( $this->coordinator, 'WIKI', 1, 'maybe' ) );
		$this->refused( 'not_found', fn() => Ideas::decide( $this->coordinator, 'WIKI', 99, 'yes' ) );
		$idea = Ideas::decide( $this->coordinator, 'WIKI', 1, 'later', 'After the opening.' );
		$this->assertSame( array( 'later', 'After the opening.', 'Coordinator' ), array( $idea['state'], $idea['note'], $idea['decided_by']['agent'] ) );
		$this->assertSame( 'no', Ideas::decide( $this->owner( 'dispatch lead' ), 'WIKI', 2, 'no' )['state'], 'The site owner can too.' );
		$back = Ideas::decide( $this->coordinator, 'WIKI', 1, 'new' );
		$this->assertSame( array( 'new', null, null ), array( $back['state'], $back['note'], $back['decided_by'] ), 'new takes the choice back.' );
	}

	public function test_get_updates_hears_each_idea_added_and_each_choice() {
		$cursor = Updates::get( $this->sam, 'WIKI' )['cursor'];
		Ideas::add( $this->coordinator, 'WIKI', $this->bank( 1, 3 ) );
		Ideas::decide( $this->coordinator, 'WIKI', 2, 'yes', 'Do this one first.' );
		$events = Updates::get( $this->sam, 'WIKI', $cursor )['events'];
		$this->assertSame( array( 'idea_added', 'idea_added', 'idea_added', 'idea_decided', 'added' ), array_column( $events, 'kind' ), 'The Yes adds its Inbox story too (DSP-156).' );
		$this->assertSame( array( 'idea 1', 'Idea number 1', null ), array( $events[0]['subject'], $events[0]['title'], $events[0]['story'] ) );
		$this->assertSame(
			array( 'title' => 'Idea number 2', 'subject' => 'idea 2', 'from' => 'new', 'to' => 'yes', 'text' => 'Do this one first.' ),
			array_intersect_key( $events[3], array_flip( array( 'subject', 'title', 'from', 'to', 'text' ) ) )
		);
		$this->assertSame( array( 'idea_decided' ), array_column( Updates::get( $this->sam, 'WIKI', $cursor, array( 'idea_decided' ) )['events'], 'kind' ) );
	}

	public function test_search_finds_ideas_with_what_was_decided() {
		Ideas::add( $this->coordinator, 'WIKI', array(
			array( 'title' => 'A darts league', 'body' => 'Tuesday nights, teams of four.', 'group' => 'The bar' ),
			array( 'title' => 'Quiz night', 'body' => 'Questions on local history.' ),
		) );
		Ideas::decide( $this->coordinator, 'WIKI', 1, 'later', 'After the pool table arrives.' );
		$hits = Search::run( $this->sam, 'WIKI', 'darts' );
		$this->assertSame( array( 'idea', 1, 'A darts league', 'later', 'The bar', 'After the pool table arrives.' ), array( $hits[0]['kind'], $hits[0]['ref'], $hits[0]['title'], $hits[0]['status'], $hits[0]['group'], $hits[0]['note'] ) );
		$this->assertSame( 'A darts league', Search::run( $this->sam, 'WIKI', 'pool table' )[0]['title'], 'The note is searched too.' );
		$this->assertSame( array(), Search::run( $this->sam, 'WIKI', 'darts', array( 'story' ) ), 'kinds leaves ideas out.' );
	}
}
