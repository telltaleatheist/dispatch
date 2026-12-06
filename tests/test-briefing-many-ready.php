<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;

/**
 * The briefing and "Who's on what" see every open story, however many are Ready (DSP-150): a list capped at 200 in
 * status order, Ready first, never reached the stories agents hold.
 */
class Test_Briefing_Many_Ready extends Dispatch_TestCase {

	public function test_held_and_waiting_stories_show_behind_hundreds_ready() {
		$lead = $this->owner( 'ww lead' );
		Projects::create( $lead, 'WW', 'Wide world' );
		$dev = $this->member( 'ww dev 1' );
		$pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'WW'" );
		$now = Db::now();
		for ( $n = 1; $n <= 230; $n++ ) { // more Ready than the old cap, all ahead of the rest in board order
			Db::insert( 'stories', array( 'project_id' => $pid, 'number' => $n, 'type' => 'story', 'title' => "Ready $n", 'body' => '', 'status' => 'ready', 'points' => '2', 'areas' => '', 'sort_order' => $n, 'created_at' => $now, 'updated_at' => $now ) );
		}
		for ( $n = 231; $n <= 650; $n++ ) { // and more than 200 held by one agent, paused, and as many waiting on the owner
			$mine = $n <= 440;
			Db::insert( 'stories', array( 'project_id' => $pid, 'number' => $n, 'type' => 'story', 'title' => "More $n", 'body' => '', 'status' => $mine ? 'paused' : 'inbox', 'areas' => '', 'needs_owner' => $mine ? 0 : 1, 'created_at' => $now, 'updated_at' => $now )
				+ ( $mine ? array( 'claimed_by_user' => $dev->user_id, 'claimed_by_agent' => $dev->agent, 'claimed_at' => $now, 'last_activity_at' => $now, 'first_claimed_at' => $now ) : array() ) );
		}
		Db::update( 'projects', array( 'next_number' => 651 ), array( 'id' => $pid ) );
		$held = Stories::add( $lead, 'WW', 'Held one' )['key'];
		Db::update( 'stories', array( 'status' => 'active', 'claimed_by_user' => $dev->user_id, 'claimed_by_agent' => $dev->agent, 'claimed_at' => $now, 'last_activity_at' => $now, 'first_claimed_at' => $now, 'active_since' => $now ), array( 'id' => Stories::row( $lead, $held )['id'] ) );
		$asks = Stories::add( $lead, 'WW', 'Waits on the owner' )['key'];
		Db::update( 'stories', array( 'status' => 'review' ), array( 'id' => Stories::row( $lead, $asks )['id'] ) );
		Questions::ask( $dev, $asks, 'Blue or red?' );

		$b = Briefing::get( $lead, 'WW', true );
		$this->assertSame( array( 'ww dev 1' ), array_column( $b['team'], 'agent' ), "Who's on what names the agent holding a story." );
		$this->assertSame( array( $held ), array_column( $b['active'], 'key' ) );
		$this->assertSame( array( $asks ), array_column( $b['review'], 'key' ) );
		$this->assertCount( 210, $b['paused'] );
		$this->assertCount( 211, $b['needs_owner'], 'The 210 marked and the one with a question.' );
		$this->assertContains( $asks, array_column( $b['needs_owner'], 'key' ) );
		$this->assertCount( 211, Briefing::get( $dev, 'WW', true )['your_claims'], 'Its holder sees all it holds: the active one and 210 paused.' );
	}

	/** A project with $agents agents, each on one Active story and holding $paused Paused and $held Blocked; $loose Blocked held by nobody; $review in Review. */
	private function crowded( int $agents, int $paused, int $held, int $loose, int $review ): Actor {
		$lead = $this->owner( 'ww lead' );
		Projects::create( $lead, 'WW', 'Wide world' );
		$pid  = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'WW'" );
		$now  = Db::now();
		$n    = 0;
		$add  = function ( string $status, ?Actor $by ) use ( $pid, $now, &$n ) {
			++$n;
			Db::insert( 'stories', array( 'project_id' => $pid, 'number' => $n, 'type' => 'story', 'title' => "A story with a title long enough to take some room in the briefing, as real ones do, number $n", 'body' => '', 'status' => $status, 'points' => '3', 'areas' => '', 'created_at' => $now, 'updated_at' => $now )
				+ ( $by ? array( 'claimed_by_user' => $by->user_id, 'claimed_by_agent' => $by->agent, 'claimed_at' => $now, 'last_activity_at' => $now, 'first_claimed_at' => $now ) : array() ) );
		};
		for ( $a = 1; $a <= $agents; $a++ ) {
			$dev = $this->member( "ww dev $a" );
			$add( 'active', $dev );
			for ( $i = 0; $i < $paused; $i++ ) {
				$add( 'paused', $dev );
			}
			for ( $i = 0; $i < $held; $i++ ) {
				$add( 'blocked', $dev );
			}
		}
		foreach ( array( 'blocked' => $loose, 'review' => $review ) as $status => $count ) {
			for ( $i = 0; $i < $count; $i++ ) {
				$add( $status, null );
			}
		}
		Db::update( 'projects', array( 'next_number' => $n + 1 ), array( 'id' => $pid ) );
		return $lead;
	}

	/** A short briefing over its size cuts Blocked first and keeps Who's on what whole. */
	public function test_the_short_briefing_cuts_blocked_first_and_keeps_who_s_on_what() {
		$lead = $this->crowded( 4, 0, 0, 300, 4 );
		for ( $i = 1; $i <= 3; $i++ ) {
			\Dispatch\Service\Notes::add( $lead, 'WW', "How to reach the build box, part $i", str_repeat( 'Where the key lives and how to connect. ', 8 ) );
		}
		$full = Briefing::get( $lead, 'WW', true );
		$b    = Briefing::get( $lead, 'WW' );
		$this->assertGreaterThan( Briefing::MAX_BYTES, strlen( wp_json_encode( $full ) ), 'The test needs a briefing over the cap.' );
		$this->assertLessThanOrEqual( Briefing::MAX_BYTES, strlen( wp_json_encode( array_diff_key( $b, array( 'core_memory' => 1 ) ) ) ), 'The core memory is outside the budget, never cut (DSP-168).' );
		$this->assertSame( $full['team'], $b['team'], "Who's on what, whole: every agent, each with all it holds." );
		$this->assertCount( 4, $b['team'] );
		$this->assertSame( array( 'blocked' ), array_keys( $b['left_out']['counts'] ), 'Only Blocked had to be cut.' );
		$this->assertSame( array( $full['review'], $full['recent_notes'] ), array( $b['review'], $b['recent_notes'] ), 'Review and the notes are whole: Blocked goes before them.' );
		$this->assertCount( 3, $b['recent_notes'] );
		$this->assertSame( count( $full['blocked'] ) - $b['left_out']['counts']['blocked'], count( $b['blocked'] ) );
	}

	/**
	 * When what the agents hold is itself too long, every agent stays, each with the story it is on, and left_out says
	 * how many held stories went; the board shows the whole team whatever the briefing kept.
	 */
	public function test_every_agent_stays_when_what_they_hold_is_too_long_and_the_board_shows_all() {
		$lead = $this->crowded( 6, 2, 50, 0, 0 );
		$full = Briefing::get( $lead, 'WW', true );
		$b    = Briefing::get( $lead, 'WW' );
		$this->assertLessThanOrEqual( Briefing::MAX_BYTES, strlen( wp_json_encode( array_diff_key( $b, array( 'core_memory' => 1 ) ) ) ), 'The core memory is outside the budget, never cut (DSP-168).' );
		$this->assertSame( array_column( $full['team'], 'agent' ), array_column( $b['team'], 'agent' ), 'Every agent.' );
		foreach ( $b['team'] as $t ) {
			$this->assertSame( 'active', $t['stories'][0]['status'], 'Each keeps the story it is on.' );
		}
		$lost = array_sum( array_map( fn( $t ) => count( $t['stories'] ), $full['team'] ) ) - array_sum( array_map( fn( $t ) => count( $t['stories'] ), $b['team'] ) );
		$this->assertGreaterThan( 0, $lost );
		$this->assertSame( $lost, $b['left_out']['held_stories'], "It says how many held stories Who's on what lost." );

		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( $lead->user_id );
		$d = DispatchTheme\screen( 'board', array( 'project' => 'WW', 'view' => 'all' ) );
		$this->assertSame( $full['team'], $d['brief']['team'], "The board's Who's on what is the whole team." );
	}

	/** The cut keeps room for left_out however long it gets, and an agent never loses the story it is on. */
	public function test_the_cut_leaves_room_for_what_it_says_and_never_empties_an_agent() {
		$item = fn( int $i, int $size ) => array( 'key' => "WW-$i", 'title' => str_repeat( 'x', $size ) );
		$b    = array( 'project' => array( 'key' => 'WW' ) );
		foreach ( array( 'blocked', 'recent_notes', 'decisions', 'uncertain_time', 'docs', 'paused', 'active', 'open_questions', 'needs_owner', 'review' ) as $list ) {
			$b[ $list ] = array_map( fn( $i ) => $item( $i, 300 ), range( 1, 4 ) );
		}
		$b['next_up'] = array();
		$b['team']    = array_map( fn( $a ) => array( 'agent' => "ww dev $a", 'stories' => array( $item( $a, 300 ) + array( 'status' => 'active' ), $item( 100 + $a, 300 ) + array( 'status' => 'paused' ) ) ), range( 1, 6 ) );
		$out = Briefing::capped( $b );
		$this->assertLessThanOrEqual( Briefing::MAX_BYTES, strlen( wp_json_encode( $out ) ), 'Under the cap with every list named in left_out.' );
		$this->assertGreaterThan( 400, strlen( wp_json_encode( $out['left_out'] ) ), 'A left_out longer than a fixed reserve.' );

		$b['team'] = array_map( fn( $t ) => array( 'stories' => array_map( fn( $s ) => array( 'title' => str_repeat( 'x', 1500 ) ) + $s, $t['stories'] ) ) + $t, $b['team'] );
		$out       = Briefing::capped( $b );
		$this->assertSame( array( 1, 1, 1, 1, 1, 1 ), array_map( fn( $t ) => count( $t['stories'] ), $out['team'] ), 'Still over with one story each: each agent keeps the one it is on.' );
		$this->assertSame( 'active', $out['team'][0]['stories'][0]['status'] );
	}
}
