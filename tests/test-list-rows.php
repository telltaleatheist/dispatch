<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * list_stories sends a short row per story (DSP-181): key, title, status, type, points, parent and who holds it, and
 * what says something (assigned, waiting); nothing as long as a body or a reason. full: true gives every row whole.
 */
class Test_List_Rows extends Dispatch_TestCase {

	/** A row stays under this many bytes as JSON, however long the story's body, reason and timeline. */
	const ROW_BUDGET = 400;

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		for ( $n = 1; $n <= 4; $n++ ) {
			Stories::add( $this->lead, 'SHOP', "Story $n with a title of a usual length for a story" );
			Estimates::triage( $this->lead, "SHOP-$n", 'task', str_repeat( 'A long brief with every fact the work needs. ', 80 ), '3', 'high', str_repeat( 'Like the loader fix. ', 20 ), 'SHOP-0' );
		}
		Workflow::check_out( $this->lead, 'SHOP-1' );
		for ( $i = 0; $i < 10; $i++ ) {
			Entries::log_work( $this->lead, 'SHOP-1', str_repeat( 'What changed. ', 50 ) );
		}
	}

	private function list( array $in ): array {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( 'list_stories' ) )->execute( array( 'project' => 'SHOP' ) + $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		return $out;
	}

	public function test_each_row_is_short_and_full_gives_it_whole() {
		$out = $this->list( array() );
		$this->assertSame( 5, $out['total'], 'Four and the standing epic.' );
		foreach ( $out['stories'] as $row ) {
			$this->assertLessThan( self::ROW_BUDGET, strlen( wp_json_encode( $row ) ), wp_json_encode( $row ) );
			foreach ( array( 'body', 'estimate_reason', 'timeline', 'tokens', 'review', 'created_by', 'known_version', 'claim' ) as $gone ) {
				$this->assertArrayNotHasKey( $gone, $row, $row['key'] );
			}
		}
		$one = array_column( $out['stories'], null, 'key' )['SHOP-1'];
		$this->assertSame( array( 'key' => 'SHOP-1', 'title' => 'Story 1 with a title of a usual length for a story', 'status' => 'active' ), $one, 'Key and title, and the status since the list spans several (DSP-188).' );
		$this->assertSame( array( 'key', 'title' ), array_keys( $this->list( array( 'status' => array( 'ready' ) ) )['stories'][0] ), 'One status: not said on each row.' );
		$asked = array_column( $this->list( array( 'fields' => array( 'points', 'parent', 'held_by', 'type' ) ) )['stories'], null, 'key' );
		$this->assertSame( array( 'key' => 'SHOP-1', 'title' => 'Story 1 with a title of a usual length for a story', 'status' => 'active', 'type' => 'task', 'points' => 3, 'parent' => 'SHOP-0', 'held_by' => 'app lead' ), $asked['SHOP-1'], 'fields adds those named.' );
		$this->assertNull( $asked['SHOP-2']['held_by'], 'Held by nobody.' );

		$full = $this->list( array( 'full' => true ) );
		$whole = array_column( $full['stories'], null, 'key' )['SHOP-1'];
		$this->assertStringContainsString( 'A long brief', $whole['body'], 'full: true gives the row whole.' );
		$this->assertArrayHasKey( 'estimate_reason', $whole );
		$this->assertGreaterThan( 5 * strlen( wp_json_encode( $out ) ), strlen( wp_json_encode( $full ) ) );
	}

	public function test_what_says_something_still_comes() {
		Workflow::assign( $this->lead, 'SHOP-2', 'app dev 1', 'Yours.' );
		\Dispatch\Service\Links::link( $this->lead, 'SHOP-3', 'blocked_by', 'SHOP-2' );
		$rows = array_column( $this->list( array( 'fields' => array( 'assigned_to', 'waits_on', 'needs_owner' ) ) )['stories'], null, 'key' );
		$this->assertSame( 'app dev 1', $rows['SHOP-2']['assigned_to'] );
		$this->assertSame( array( 'SHOP-2' ), $rows['SHOP-3']['waits_on'] );
		$this->assertSame( array( null, array(), false ), array( $rows['SHOP-4']['assigned_to'], $rows['SHOP-4']['waits_on'], $rows['SHOP-4']['needs_owner'] ), 'Asked for: there, empty when unset.' );
		$this->assertArrayNotHasKey( 'assigned_to', $this->list( array() )['stories'][0], 'Not asked for: left out.' );
	}

	public function test_ten_at_a_time_with_total_and_next_offset_or_any_size_asked() { // DSP-186
		for ( $n = 5; $n <= 27; $n++ ) {
			Stories::add( $this->lead, 'SHOP', "Inbox story $n", 'Found in the ' . ( 0 === $n % 4 ? 'hangar' : 'mechlab' ) . '.' );
		}
		$first = $this->list( array() );
		$this->assertCount( \Dispatch\Service\Rows::PAGE, $first['stories'] );
		$this->assertSame( array( 28, 10 ), array( $first['total'], $first['next_offset'] ) );
		$third = $this->list( array( 'offset' => 20 ) );
		$this->assertCount( 8, $third['stories'] );
		$this->assertArrayNotHasKey( 'next_offset', $third, 'The last page.' );
		$this->assertCount( 28, $this->list( array( 'limit' => 700 ) )['stories'], 'Any page size an agent asks for.' );

		$inbox = $this->list( array( 'status' => array( 'inbox' ) ) );
		$this->assertSame( array( 23, 10 ), array( $inbox['total'], $inbox['next_offset'] ), 'Every status pages the same.' );

		$hangar = $this->list( array( 'query' => 'HANGAR found' ) );
		$this->assertSame( array( 'SHOP-8', 'SHOP-12', 'SHOP-16', 'SHOP-20', 'SHOP-24' ), array_column( $hangar['stories'], 'key' ), 'Every word, in title or body, any case.' );
		$this->assertSame( 5, $hangar['total'] );
		$this->assertSame( array( 'SHOP-27' ), array_column( $this->list( array( 'query' => 'inbox story 27' ) )['stories'], 'key' ) );
		$this->assertSame( 0, $this->list( array( 'query' => 'n%d' ) )['total'], 'A wildcard is a plain letter: n%d is not "Found".' );

		$queue = $this->list( array( 'queue' => true ) );
		$this->assertCount( 10, $queue['queue'] );
		$this->assertSame( array( 28, 10 ), array( $queue['total'], $queue['next_offset'] ), 'The queue pages too: the open ones.' );
		$all   = \Dispatch\Service\Queue::queue( $this->lead, 'SHOP' );
		$this->assertSame( array_column( array_slice( $all, 10, 10 ), 'key' ), array_column( $this->list( array( 'queue' => true, 'offset' => 10 ) )['queue'], 'key' ), 'The next ten, in queue order.' );
		$this->assertSame( array( 'key', 'title', 'status' ), array_keys( $queue['queue'][0] ) );
		$this->assertSame( array_slice( $all, 0, 10 ), $this->list( array( 'queue' => true, 'full' => true ) )['queue'], 'full: true, the queue\'s own rows.' );
		$this->assertSame( array( 'SHOP-8', 'SHOP-12', 'SHOP-16', 'SHOP-20', 'SHOP-24' ), array_column( $this->list( array( 'queue' => true, 'query' => 'hangar' ) )['queue'], 'key' ) );
	}

	public function test_search_sends_no_score() {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( 'search' ) )->execute( array( 'project' => 'SHOP', 'query' => 'brief' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotEmpty( $out['results'] );
		foreach ( $out['results'] as $hit ) {
			$this->assertArrayNotHasKey( 'score', $hit, 'The order says it.' );
			$this->assertLessThan( self::ROW_BUDGET, strlen( wp_json_encode( $hit ) ) );
		}
	}
}
