<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * A project of any size (DSP-149): the board, an epic's board and Team get every card, a board costs a handful of
 * queries however many cards there are, Done and Won't do draw their newest 50 with "Show 50 more", and list_stories
 * pages through them all.
 */
class Test_Large_Project extends Dispatch_TestCase {

	const SIZE = 30000;

	private Actor $omar;
	private int $pid;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$id         = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'display_name' => 'Omar' ) );
		wp_set_current_user( $id );
		$this->omar = new Actor( $id, 'big lead' );
		Projects::create( $this->omar, 'BIG', 'A big project' );
		$this->pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'BIG'" );
	}

	public function tear_down() {
		$_GET = array();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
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

	/** Cards straight into the table, epics first and the rest a thousand to a query: [number => [type, status, parent number]]. */
	private function seed( array $cards ): void {
		global $wpdb;
		$table = \Dispatch\Schema::table( 'stories' );
		$body  = str_repeat( 'What the card is about, as a lead writes it. ', 55 ); // about 2.5 KB, as on devbox
		$ids   = array_map( 'intval', array_column( Db::rows( "SELECT number, id FROM {stories} WHERE project_id = %d AND type = 'epic'", $this->pid ), 'id', 'number' ) );
		$at    = strtotime( '2026-01-01 00:00:00' );
		$epics  = array_filter( $cards, fn( $c ) => 'epic' === $c[0] );
		$chunks = array_merge( array_chunk( $epics, 1, true ), array_chunk( array_diff_key( $cards, $epics ), 1000, true ) ); // an epic before what is in it
		foreach ( $chunks as $chunk ) {
			$values = array();
			foreach ( $chunk as $n => [ $type, $status, $parent ] ) {
				$closed   = in_array( $status, array( 'done', 'wontdo' ), true ) ? "'" . gmdate( 'Y-m-d H:i:s', $at + $n * 60 ) . "'" : 'NULL';
				$values[] = $wpdb->prepare( '(%d, %d, %s, %s, %s, %s, %s, %s, %s, ', $this->pid, $n, $type, "Card $n", $body, $status, 'epic' === $type ? null : '3', '', '' )
					. ( $parent ? (int) $ids[ $parent ] : 'NULL' ) . ", '2026-01-01 00:00:00', '2026-01-01 00:00:00', $closed)";
			}
			$wpdb->query( "INSERT INTO $table (project_id, number, type, title, body, status, points, areas, estimate_reason, parent_id, created_at, updated_at, closed_at) VALUES " . implode( ',', $values ) );
			foreach ( Db::rows( 'SELECT id, number FROM {stories} WHERE project_id = %d AND type = %s', $this->pid, 'epic' ) as $r ) {
				$ids[ (int) $r['number'] ] = (int) $r['id'];
			}
		}
		Db::update( 'projects', array( 'next_number' => max( array_keys( $cards ) ) + 1 ), array( 'id' => $this->pid ) );
	}

	private function id( int $number ): int {
		return (int) Db::value( 'SELECT id FROM {stories} WHERE project_id = %d AND number = %d', $this->pid, $number );
	}

	public function test_a_list_shapes_each_card_as_one_at_a_time_would_in_a_few_queries_however_many() {
		global $wpdb;
		$this->seed( array(
			1 => array( 'epic', 'ready', null ), 2 => array( 'epic', 'ready', 1 ), 3 => array( 'story', 'ready', 2 ),
			4 => array( 'bug', 'done', 1 ), 5 => array( 'story', 'wontdo', 2 ), 6 => array( 'story', 'review', null ),
			7 => array( 'story', 'wontdo', 1 ),
		) );
		$now = Db::now();
		$tok = fn( int $n, string $kind, int $input, string $models ) => Db::insert( 'tokens', array( 'project_id' => $this->pid, 'story_id' => $this->id( $n ), 'history_id' => wp_rand(), 'user_id' => $this->omar->user_id, 'agent' => 'big dev 1', 'input' => $input, 'output' => 10, 'cache_read' => 5, 'cache_write' => 1, 'kind' => $kind, 'models' => $models, 'busy_seconds' => 600, 'created_at' => $now ) );
		$tok( 3, 'dev', 100, 'opus' );
		$tok( 3, 'dev', 50, 'sonnet' );
		$tok( 4, 'dev', 70, '' );
		$tok( 4, 'review', 30, 'opus' );
		Db::insert( 'reviews', array( 'project_id' => $this->pid, 'story_id' => $this->id( 4 ), 'user_id' => $this->omar->user_id, 'agent' => 'big lead', 'opened_at' => $now, 'closed_at' => $now, 'seconds' => 300 ) );
		Db::insert( 'reviews', array( 'project_id' => $this->pid, 'story_id' => $this->id( 6 ), 'user_id' => $this->omar->user_id, 'agent' => 'big lead', 'opened_at' => $now, 'seconds' => 0 ) );
		foreach ( array( array( 3, 'dev', 1, 1, '2026-01-02 10:00:00' ), array( 3, 'dev', 1, 1, '2026-01-02 11:00:00' ), array( 4, 'review', 0, 1, '2026-01-02 12:00:00' ) ) as [ $n, $kind, $whole, $passed, $ran ] ) {
			Db::insert( 'test_runs', array( 'project_id' => $this->pid, 'story_id' => $this->id( $n ), 'tokens_id' => 1, 'kind' => $kind, 'user_id' => $this->omar->user_id, 'agent' => 'big dev 1', 'command' => "bin/test $ran", 'seconds' => 240, 'whole' => $whole, 'passed' => $passed, 'ran_at' => $ran, 'ended_at' => $ran, 'source' => 'tool' ) );
		}
		Db::update( 'stories', array( 'rescoped_points' => '5', 'rescope_reason' => 'Grew.' ), array( 'id' => $this->id( 3 ) ) );
		foreach ( array( '2', '3' ) as $old ) { // re-scoped twice: from the latest
			Db::insert( 'history', array( 'project_id' => $this->pid, 'object_type' => 'story', 'object_id' => $this->id( 3 ), 'field' => 'rescoped_points', 'old_value' => $old, 'new_value' => '5', 'user_id' => $this->omar->user_id, 'agent' => 'big lead', 'created_at' => $now ) );
		}

		$rows = Db::rows( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.project_id = %d AND s.number > 0 ORDER BY s.number', $this->pid );
		$one  = array_map( array( Stories::class, 'shape' ), $rows );
		$before = $wpdb->num_queries;
		$all    = Stories::shape_all( $rows );
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before, 'A few queries for the whole list.' );
		$this->assertEquals( $one, $all, 'Each card as shape() gives it alone.' );
		$this->assertSame( array( 'pieces_points' => 6, 'pieces_unsized' => 0, 'pieces_count' => 2, 'broken_down' => true ), array_intersect_key( $all[0], array_flip( array( 'pieces_points', 'pieces_unsized', 'pieces_count', 'broken_down' ) ) ), 'BIG-1: BIG-4, and BIG-3 through BIG-2, not the dropped BIG-5 and BIG-7; two pieces of its own, BIG-7 dropped.' );
		$this->assertSame( array( 'from' => 3, 'to' => 5, 'reason' => 'Grew.' ), $all[2]['rescoped'] );
		$this->assertSame( array( 'opus', 'sonnet' ), $all[2]['tokens']['models'] );
		$this->assertSame( 'bin/test 2026-01-02 11:00:00', $all[2]['tests']['whole_passed']['command'], 'The latest whole run that passed.' );
		$this->assertSame( array( 1, 1 ), array( $all[3]['review']['count'], $all[5]['review']['open'] ) );
		$this->assertSame( array( 70, 30 ), array( $all[3]['tokens']['input'], $all[3]['review']['tokens']['input'] ), 'The dev\'s tokens and the reviewer\'s, apart.' );

		for ( $n = 8; $n <= 207; $n++ ) { // 200 more cards cost no more queries
			$more[ $n ] = array( 'story', 'done', 1 );
		}
		$this->seed( $more );
		$before = $wpdb->num_queries;
		Stories::shape_all( Db::rows( 'SELECT s.*, p.pkey FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.project_id = %d', $this->pid ) );
		$this->assertLessThanOrEqual( 15, $wpdb->num_queries - $before );
	}

	public function test_thirty_thousand_cards_all_count_load_fast_and_page() {
		global $wpdb;
		$cards = array();
		for ( $n = 1; $n <= 30; $n++ ) {
			$cards[ $n ] = array( 'epic', 30 === $n ? 'done' : 'ready', null ); // a finished epic is a whole card too
		}
		for ( $n = 31; $n <= self::SIZE; $n++ ) {
			$status      = $n <= 430 ? 'ready' : ( $n <= 530 ? 'inbox' : ( $n <= 1000 ? 'wontdo' : 'done' ) );
			$cards[ $n ] = array( 0 === $n % 7 ? 'bug' : 'story', $status, 'inbox' === $status ? null : $n % 30 + 1 );
		}
		$this->seed( $cards );
		$done   = self::SIZE - 1000; // 29,000 stories
		$closed = $done + 1;         // and the finished epic: the Done column

		$memory = memory_get_usage();
		memory_reset_peak_usage();
		$before = $wpdb->num_queries;
		$start  = microtime( true );
		$d      = DispatchTheme\screen( 'board', array( 'project' => 'BIG', 'view' => 'all' ) );
		$this->assertLessThan( 128 << 20, memory_get_peak_usage() - $memory, 'Well inside WordPress\'s 256 MB: no story bodies, finished cards light.' );
		$this->assertLessThan( 2.0, microtime( true ) - $start, 'The flat board in under 2 seconds.' );
		$this->assertLessThan( 100, $wpdb->num_queries - $before, 'The same few queries whatever the size (the briefing\'s included), not several a card.' );
		$this->assertSame( self::SIZE + 1, array_sum( array_map( 'count', $d['columns'] ) ), 'Every card, and the standing epic.' );
		$this->assertCount( $closed, $d['columns']['done'], 'Its stories and the finished epic.' );
		$this->assertContains( 'BIG-30', array_column( $d['columns']['done'], 'key' ) );
		$this->assertSame( 'Card ' . self::SIZE, $d['columns']['done'][0]['title'], 'Newest closed first.' );

		$start = microtime( true );
		$html  = $this->page( '/p/BIG/?view=all' );
		$this->assertLessThan( 2.0, microtime( true ) - $start, 'The page drawn in under 2 seconds.' );
		$this->assertStringContainsString( 'Show 50 more (' . number_format( $closed - 50 ) . ' left)', $html );
		$this->assertStringContainsString( 'Show 50 more (420 left)', $html, "Won't do: 470, 50 drawn." );
		$this->assertStringContainsString( 'data-key="BIG-' . ( self::SIZE - 49 ) . '"', $html );
		$this->assertStringNotContainsString( 'data-key="BIG-' . ( self::SIZE - 50 ) . '"', $html, 'Only the newest 50 Done drawn.' );
		preg_match( '/<section class="column s-ready".*?<\/section>/s', $html, $ready );
		$this->assertSame( 400 + 30, substr_count( $ready[0], 'class="card ' ), 'Ready draws all of its 400 stories and 30 epics.' );

		$more = $this->page( '/p/BIG/?view=all&more=done&from=50' );
		$this->assertStringNotContainsString( '<html', $more, 'Only the cards.' );
		$this->assertSame( 50, substr_count( $more, 'class="card ' ) );
		$this->assertStringContainsString( 'data-key="BIG-' . ( self::SIZE - 50 ) . '"', $more, 'The next ones, newest first.' );
		$this->assertStringContainsString( 'from=100', $more );
		$this->assertStringContainsString( 'Show 50 more (' . number_format( $closed - 100 ) . ' left)', $more );
		$last = $this->page( '/p/BIG/?view=all&more=done&from=' . ( $closed - 10 ) );
		$this->assertSame( array( 10, false ), array( substr_count( $last, 'class="card ' ), str_contains( $last, 'Show ' ) ), 'The last page: no button after it.' );

		$start = microtime( true );
		$e     = DispatchTheme\screen( 'board', array( 'project' => 'BIG', 'view' => 'epics' ) );
		$this->assertLessThan( 2.0, microtime( true ) - $start, 'The board of epics in under 2 seconds.' );
		$tallied = array_sum( array_map( fn( $c ) => array_sum( array_map( fn( $x ) => $x['tally']['n'], $c ) ), $e['epic_columns'] ) );
		$this->assertSame( array( 31, self::SIZE - 30 - 470 ), array( $e['epic_count'], $e['story_count'] ), 'Every epic, and every story but the dropped.' );
		$this->assertSame( 400 + $done, $tallied, 'Every story in an epic counts in its tally, but the dropped (Won\'t do) and the Inbox, which is in none.' );

		$start = microtime( true );
		$html  = $this->page( '/p/BIG/e/1/' );
		$this->assertLessThan( 2.0, microtime( true ) - $start, 'An epic\'s board in under 2 seconds.' );
		$under = count( array_filter( $cards, fn( $c ) => 1 === $c[2] && 'done' === $c[1] ) );
		$this->assertStringContainsString( 'Show 50 more (' . number_format( $under - 50 ) . ' left)', $html );
		$more = $this->page( '/p/BIG/e/1/?more=done&from=50' );
		$this->assertSame( 50, substr_count( $more, 'class="card ' ) );

		$team = \Dispatch\Service\Team::get( $this->omar, 'BIG' );
		$this->assertSame( array(), $team, 'Team reads every card too (none held here).' );

		wp_set_current_user( $this->omar->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->omar->agent;
		$list = fn( array $in ) => wp_get_ability( Abilities::ability_name( 'list_stories' ) )->execute( array( 'project' => 'BIG' ) + $in );
		$first = $list( array() );
		$this->assertSame( array( 10, self::SIZE + 1, 10 ), array( count( $first['stories'] ), $first['total'], $first['next_offset'] ), 'Ten a call (DSP-186), with the total and where to go on.' );
		$many = $list( array( 'limit' => 5000 ) );
		$this->assertSame( array( 500, 500, \Dispatch\Service\Rows::MOST ), array( count( $many['stories'] ), $many['next_offset'], $many['most'] ), 'Any size asked, 500 at most a call (DSP-190), saying so and where to go on.' );
		$last = $list( array( 'limit' => 50, 'offset' => 29980 ) );
		$this->assertSame( array( 21, false ), array( count( $last['stories'] ), isset( $last['next_offset'] ) ), 'The last page.' );
		$keys = array();
		for ( $offset = 0; $offset < self::SIZE + 1; $offset += 1000 ) { // the service pages 1,000 at a time for the site
			array_push( $keys, ...array_column( Stories::list( $this->omar, 'BIG', array( 'limit' => 1000, 'offset' => $offset ) ), 'key' ) );
		}
		$this->assertSame( array( self::SIZE + 1, self::SIZE + 1 ), array( count( $keys ), count( array_unique( $keys ) ) ), 'Paging reaches every card, each once.' );
		$closed = $list( array( 'status' => array( 'wontdo' ), 'limit' => 50 ) );
		$this->assertSame( array( 470, 50 ), array( $closed['total'], $closed['next_offset'] ), 'The total follows the filters.' );
	}
}
