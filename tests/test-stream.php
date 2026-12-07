<?php
use Dispatch\Actor;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;
use Dispatch\Service\Updates;
use Dispatch\Service\Workflow;
use Dispatch\Stream;

/**
 * The live stream (DSP-24): the events feed as Server-Sent Events, about 25 seconds a request, resumed by cursor.
 */
class Test_Stream extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $lead;
	private Actor $dev;
	private float $clock = 0.0;
	private array $slept = array();
	private array $frames = array();

	public function set_up() {
		parent::set_up();
		add_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$this->omar = $this->owner( 'web' );
		$this->lead = $this->member( 'example app lead' );
		$this->dev  = $this->member( 'app dev 1' );
		Projects::create( $this->omar, 'APP', 'Example App Rebuilds' );
		Projects::create( $this->omar, 'PM', "Price Monitor" );
	}

	public function tear_down() {
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		Stream::release_slot();
		parent::tear_down();
	}

	private function story( string $title, string $project = 'APP' ): string {
		$s = Stories::add( $this->lead, $project, $title );
		Estimates::triage( $this->lead, $s['key'], 'task', 'Done when it works.', '3', 'high', 'Small.', "$project-0" );
		return $s['key'];
	}

	/** Runs the stream on a fake clock; $between( $nth_sleep ) runs during each wait, as if someone acted then. */
	private function run_stream( array $q, int $cursor, ?callable $between = null, ?callable $gone = null ): int {
		$this->clock  = 1000.0;
		$this->slept  = array();
		$this->frames = array();
		return Stream::run(
			$this->lead,
			$q + array( 'project' => 'APP' ),
			$cursor,
			function ( $f ) {
				$this->frames[] = $f;
			},
			function ( $s ) use ( $between ) {
				$this->slept[] = $s;
				$this->clock  += $s;
				if ( $between ) {
					$between( count( $this->slept ) );
				}
			},
			fn() => $this->clock,
			$gone
		);
	}

	/** The events among the frames, as "<id> <kind> <story>", with each frame's data checked against its id and kind. */
	private function events(): array {
		$out = array();
		foreach ( $this->frames as $f ) {
			if ( ! preg_match( '/^id: (\d+)\nevent: ([a-z_]+)\ndata: (.*)\n\n$/', $f, $m ) || 'cursor' === $m[2] ) {
				continue;
			}
			$e = json_decode( $m[3], true );
			$this->assertSame( array( (int) $m[1], $m[2] ), array( $e['id'], $e['kind'] ) );
			$out[] = $e;
		}
		return $out;
	}

	private function kinds(): array {
		return array_map( fn( $e ) => $e['kind'] . ' ' . $e['story'], $this->events() );
	}

	private function last_frame(): string {
		return end( $this->frames );
	}

	private function get( array $query, array $headers = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/dispatch/v1/stream' );
		$request->set_query_params( $query );
		foreach ( $headers as $k => $v ) {
			$request->set_header( $k, $v );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_a_request_holds_about_25_seconds_reading_the_feed_every_2_then_ends_with_the_cursor() {
		$key   = $this->story( 'Fix the save screen' );
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		$end   = $this->run_stream( array(), $start, function ( $n ) use ( $key ) {
			if ( 3 === $n ) {
				Entries::comment( $this->omar, $key, 'Check the autosave too.' );
			}
			if ( 7 === $n ) {
				Workflow::check_out( $this->dev, $key );
			}
		} );

		$this->assertEqualsWithDelta( 25.0, array_sum( $this->slept ), 0.001, 'The request holds 25 seconds.' );
		$this->assertLessThanOrEqual( 2.0, max( $this->slept ), 'The feed is read at least every 2 seconds.' );
		$this->assertGreaterThanOrEqual( 12, count( $this->slept ) );
		$this->assertSame( "retry: 3000\n\n", $this->frames[0] );
		$this->assertSame( array( 'comment APP-1', 'checked_out APP-1' ), $this->kinds() );
		$this->assertSame( 'Check the autosave too.', $this->events()[0]['text'] );
		$this->assertSame( "id: $end\nevent: cursor\ndata: $end\n\n", $this->last_frame() );
		$this->assertSame( Updates::get( $this->lead, 'APP', $start )['cursor'], $end );
	}

	public function test_a_read_that_found_events_is_padded_past_apache_s_buffer_and_a_quiet_one_sends_nothing() {
		$key   = $this->story( 'Fix the save screen' );
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		$this->run_stream( array(), $start, function ( $n ) use ( $key ) {
			if ( 3 === $n ) {
				Entries::comment( $this->omar, $key, 'Check the autosave too.' );
			}
		} );
		$this->assertCount( 4, $this->frames, 'retry, the comment, its padding, the closing cursor: nothing for the quiet reads' );
		$this->assertStringStartsWith( 'id: ', $this->frames[1] );
		$this->assertMatchesRegularExpression( '/^: +\n\n$/', $this->frames[2] );
		$this->assertSame( Stream::PAD_BYTES + 3, strlen( $this->frames[2] ), 'The whole padding comes after the events, however many there were.' );

		add_filter( 'dispatch_stream_pad_bytes', '__return_zero' );
		$this->run_stream( array(), $start );
		remove_filter( 'dispatch_stream_pad_bytes', '__return_zero' );
		$this->assertCount( 3, $this->frames, 'With the server flushing for us, no padding.' );
	}

	public function test_reconnecting_from_the_last_id_misses_nothing_and_repeats_nothing() {
		$key   = $this->story( 'Fix the save screen' );
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		Entries::comment( $this->omar, $key, 'One.' );
		Entries::comment( $this->omar, $key, 'Two.' );
		$this->run_stream( array(), $start );
		$first = $this->events();
		$this->assertSame( array( 'One.', 'Two.' ), array_column( $first, 'text' ) );

		// The connection dropped right after "One.": Last-Event-ID is its id.
		Entries::comment( $this->omar, $key, 'Three.' );
		$end = $this->run_stream( array(), $first[0]['id'] );
		$this->assertSame( array( 'Two.', 'Three.' ), array_column( $this->events(), 'text' ) );

		// From the closing cursor: nothing again.
		$this->run_stream( array(), $end );
		$this->assertSame( array(), $this->events() );
	}

	public function test_a_burst_bigger_than_one_page_comes_through_whole() {
		$key   = $this->story( 'Fix the save screen' );
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		for ( $i = 1; $i <= Updates::MAX_LIMIT + 5; $i++ ) {
			Entries::comment( $this->dev, $key, "Comment $i." );
		}
		add_filter( 'dispatch_stream_hold_seconds', '__return_zero' );
		$this->run_stream( array(), $start );
		remove_filter( 'dispatch_stream_hold_seconds', '__return_zero' );
		$events = $this->events();
		$this->assertCount( Updates::MAX_LIMIT + 5, $events );
		$this->assertSame( 'Comment ' . ( Updates::MAX_LIMIT + 5 ) . '.', end( $events )['text'] );
	}

	public function test_people_keeps_the_website_and_answers_only() {
		$key   = $this->story( 'Fix the save screen' );
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		Workflow::check_out( $this->dev, $key );
		Entries::comment( $this->dev, $key, 'Starting.' );
		$q = Questions::ask( $this->dev, $key, 'Keep old saves?', 'Yes.' );
		Entries::comment( $this->omar, $key, 'Looks right so far.' );
		Questions::answer( $this->owner( 'omar in a terminal' ), $q['id'], 'Yes, keep them.' ); // an answer counts whoever gives it
		$this->run_stream( array( 'people' => true ), $start );
		$this->assertSame( array( 'comment APP-1', 'question_answered APP-1' ), $this->kinds() );
		$this->assertSame( array( 'Looks right so far.', 'Yes, keep them.' ), array_column( $this->events(), 'text' ) );
	}

	public function test_the_story_kinds_and_agent_filters_reach_the_feed() {
		$a     = $this->story( 'Fix the save screen' );
		$b     = $this->story( 'Fix the load screen' );
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		Entries::comment( $this->omar, $a, 'On A.' );
		Entries::comment( $this->omar, $b, 'On B.' );
		Workflow::check_out( $this->dev, $b );
		Entries::comment( $this->dev, $b, 'Dev on B.' );
		$this->run_stream( array( 'story' => 'APP-2', 'kinds' => array( 'comment' ) ), $start );
		$this->assertSame( array( 'On B.', 'Dev on B.' ), array_column( $this->events(), 'text' ) );
		$this->run_stream( array( 'agent' => 'app dev 1' ), $start );
		$this->assertSame( array( 'checked_out APP-2', 'comment APP-2' ), $this->kinds() );
	}

	public function test_it_stops_waiting_once_the_client_has_gone() {
		$this->story( 'Fix the save screen' );
		$this->run_stream( array(), 0, null, fn() => count( $this->slept ) >= 2 );
		$this->assertCount( 2, $this->slept );
		$this->assertStringContainsString( 'event: cursor', $this->last_frame() );
	}

	public function test_the_route_needs_a_login_and_checks_its_input_before_streaming() {
		wp_set_current_user( 0 );
		$this->assertContains( $this->get( array( 'project' => 'APP' ) )->get_status(), array( 401, 403 ) );

		wp_set_current_user( $this->lead->user_id );
		$this->assertSame( 'dispatch_not_found', $this->get( array( 'project' => 'NOPE' ) )->get_data()['code'] );
		$this->assertSame( 400, $this->get( array( 'project' => 'APP', 'kinds' => 'comment,nonsense' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'project' => 'APP' ), array( 'Last-Event-ID' => 'abc' ) )->get_status() );

		$key = $this->story( 'Fix the save screen' );
		$now = Updates::get( $this->lead, 'APP' )['cursor'];
		$r   = $this->get( array( 'project' => 'app', 'story' => $key, 'kinds' => 'comment, question_answered', 'people' => 'true' ) );
		$this->assertSame( 200, $r->get_status() );
		$this->assertSame( array( 'project' => 'APP', 'story' => $key, 'agent' => null, 'kinds' => array( 'comment', 'question_answered' ), 'people' => true, 'since' => $now ), $r->get_data()['stream'], 'With no cursor it starts from now.' );
		Stream::release_slot();

		$r = $this->get( array( 'project' => 'APP', 'since' => 3 ), array( 'Last-Event-ID' => '7' ) );
		$this->assertSame( 7, $r->get_data()['stream']['since'], 'Last-Event-ID wins over since: it is the newer of the two.' );
		Stream::release_slot();
		$this->assertSame( 3, $this->get( array( 'project' => 'APP', 'since' => 3 ) )->get_data()['stream']['since'] );
	}

	public function test_a_watcher_past_the_limit_is_told_to_try_again() {
		wp_set_current_user( $this->lead->user_id );
		add_filter( 'dispatch_stream_max', fn() => 1 );
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', Stream::slot_name( 1 ) ) ); // another watcher holds the only slot
		$r = $this->get( array( 'project' => 'APP' ) );
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', Stream::slot_name( 1 ) ) );
		$this->assertSame( 503, $r->get_status() );
		$this->assertSame( '30', $r->get_headers()['Retry-After'] );
		$this->assertSame( 200, $this->get( array( 'project' => 'APP' ) )->get_status(), 'Once the slot is free, the next one gets it.' );
		remove_all_filters( 'dispatch_stream_max' );
	}

	public function test_serve_streams_only_the_stream_route() {
		$other = new WP_REST_Request( 'GET', '/dispatch/v1/docs' );
		$this->assertFalse( Stream::serve( false, new WP_REST_Response( array( 'stream' => array() ), 200 ), $other, rest_get_server() ) );
		$mine = new WP_REST_Request( 'GET', '/dispatch/v1/stream' );
		$this->assertFalse( Stream::serve( false, new WP_REST_Response( array( 'code' => 'x' ), 400 ), $mine, rest_get_server() ) );
	}
}
