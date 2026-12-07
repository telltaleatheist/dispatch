<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Projects;
use Dispatch\Service\Rows;

/**
 * The briefing shows each lane 10 stories at a time (DSP-188): rows of key and title, the lane's count and where the
 * rest is, however many stories it holds; get_briefing with only: <lane> pages through it.
 */
class Test_Briefing_Lanes extends Dispatch_TestCase {

	/** How many stories each lane holds here, as on WIKI. */
	const LANES = array( 'blocked' => 256, 'review' => 100, 'paused' => 78, 'active' => 6, 'ready' => 120 );

	private Actor $lead;
	private int $pid;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'WK', 'A busy project' );
		$this->pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'WK'" );
		global $wpdb;
		$table  = \Dispatch\Schema::table( 'stories' );
		$body   = str_repeat( 'What the story is about, as a lead writes it. ', 50 );
		$values = array();
		$n      = 1; // WK-0 is the standing epic
		foreach ( self::LANES as $status => $count ) {
			for ( $i = 0; $i < $count; $i++, $n++ ) {
				$held     = 'ready' !== $status;
				$values[] = $wpdb->prepare(
					'(%d, %d, %s, %s, %s, %s, %s, %s, %s, %d, %d, %s, %s, %s, %s, %s, %d)',
					$this->pid, $n, 'story', "A $status story number $i with a usual title", $body, $status, '3', '', 'Like the others.',
					$held ? $this->lead->user_id : 0, $n, $held ? 'wk dev ' . ( $n % 6 ) : null, '2026-12-01 10:00:00', '2026-12-01 10:00:00', '2026-12-01 10:00:00', '2026-12-01 10:00:00', 0 === $n % 7 ? 1 : 0
				);
			}
		}
		$wpdb->query( "INSERT INTO $table (project_id, number, type, title, body, status, points, areas, estimate_reason, claimed_by_user, sort_order, claimed_by_agent, claimed_at, last_activity_at, created_at, updated_at, needs_owner) VALUES " . implode( ',', $values ) );
		Db::update( 'projects', array( 'next_number' => $n ), array( 'id' => $this->pid ) );
		for ( $q = 1; $q <= 12; $q++ ) {
			\Dispatch\Service\Questions::ask( $this->lead, "WK-$q", "Question $q for the owner?" );
		}
	}

	private function briefing( array $in ) {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( 'get_briefing' ) )->execute( array( 'project' => 'WK' ) + $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		return $out;
	}

	public function test_the_full_briefing_gives_each_lane_ten_rows_with_its_count() {
		$full = $this->briefing( array( 'full' => true ) );
		$this->assertIsArray( $full, is_wp_error( $full ) ? $full->get_error_message() : '' );
		$size = strlen( wp_json_encode( $full ) );
		$this->assertLessThan( 15000, $size, "The full briefing is $size bytes." );
		$whole = Briefing::get( $this->lead, 'WK', true );
		foreach ( array( 'blocked', 'review', 'paused' ) as $lane ) {
			$this->assertCount( Rows::PAGE, $full[ $lane ], $lane );
			$this->assertSame( 'blocked' === $lane ? array( 'key', 'title', 'waits_on' ) : array( 'key', 'title' ), array_keys( $full[ $lane ][0] ), "$lane: key and title, and what a Blocked one waits on." );
			$this->assertSame( array_column( array_slice( $whole[ $lane ], 0, 10 ), 'key' ), array_column( $full[ $lane ], 'key' ), "$lane: its first ten." );
			$this->assertSame( self::LANES[ $lane ], $full['more'][ $lane ]['count'], "$lane: the count, right." );
			$this->assertStringContainsString( "only: \"$lane\", offset: 10", $full['more'][ $lane ]['rest'] );
		}
		$this->assertCount( 6, $full['active'] );
		$this->assertArrayNotHasKey( 'active', $full['more'], 'Six fit: no more.' );
		$this->assertSame( array( 'key', 'title', 'status' ), array_keys( $full['needs_owner'][0] ), 'A lane of several statuses says each one.' );
		$this->assertSame( count( $whole['needs_owner'] ), $full['more']['needs_owner']['count'] );
		$this->assertCount( 6, $full['team'], 'Every agent.' );
		foreach ( $full['team'] as $t ) {
			$this->assertLessThanOrEqual( Briefing::TEAM_STORIES, count( $t['stories'] ) );
			$held = array_values( array_filter( $whole['team'], fn( $w ) => $w['agent'] === $t['agent'] ) )[0];
			$this->assertSame( count( $held['stories'] ), $t['holds'], 'With how many it holds.' );
		}
		$this->assertSame( array_sum( array_map( fn( $w ) => count( $w['stories'] ), $whole['team'] ) ), $full['more']['team']['count'] );
		$this->assertSame( 256, $full['project']['counts']['blocked'], 'The counts as before.' );
		$this->assertCount( 10, $full['open_questions'] );
		$this->assertSame( 12, $full['more']['open_questions']['count'] );
		$asked = $this->briefing( array( 'only' => 'questions', 'offset' => 10 ) );
		$this->assertSame( array( 2, 12 ), array( count( $asked['questions'] ), $asked['total'] ), 'only: questions pages too.' );

		$short = $this->briefing( array() );
		foreach ( array_keys( Briefing::LANES ) as $lane ) {
			$this->assertLessThanOrEqual( Rows::PAGE, count( $short[ $lane ] ), "The short briefing keeps the 10-row rule: $lane." );
		}
		$this->assertLessThanOrEqual( Briefing::MAX_BYTES + 1500, strlen( wp_json_encode( $short ) ) );
	}

	public function test_only_a_lane_pages_through_it_ten_at_a_time() {
		$first = $this->briefing( array( 'only' => 'blocked' ) );
		$this->assertSame( array( 10, 256, 10 ), array( count( $first['stories'] ), $first['total'], $first['next_offset'] ) );
		$this->assertSame( array( 'key', 'title' ), array_keys( $first['stories'][0] ) );
		$last = $this->briefing( array( 'only' => 'blocked', 'offset' => 250 ) );
		$this->assertSame( array( 6, false ), array( count( $last['stories'] ), isset( $last['next_offset'] ) ) );
		$owner = $this->briefing( array( 'only' => 'needs_owner' ) );
		$this->assertSame( count( Briefing::get( $this->lead, 'WK', true )['needs_owner'] ), $owner['total'] );
		$this->assertSame( array( 'key', 'title', 'status' ), array_keys( $owner['stories'][0] ) );
	}

	public function test_only_questions_sends_the_open_ones_as_rows_and_the_answered_when_asked() { // DSP-190
		$owner = Briefing::get( $this->lead, 'WK', true )['open_questions'];
		foreach ( array_slice( $owner, 0, 5 ) as $q ) {
			\Dispatch\Service\Questions::answer( $this->lead, (int) $q['id'], str_repeat( 'A long answer. ', 40 ) );
		}
		$open = $this->briefing( array( 'only' => 'questions' ) );
		$this->assertSame( array( 7, 7 ), array( count( $open['questions'] ), $open['total'] ), 'The open ones only.' );
		$this->assertSame( array( 'id', 'story', 'question', 'recommendation' ), array_keys( $open['questions'][0] ) );
		$answered = $this->briefing( array( 'only' => 'questions', 'status' => 'answered' ) );
		$this->assertSame( 5, $answered['total'] );
		$this->assertSame( array( 'id', 'story', 'question', 'recommendation', 'status', 'answer', 'answered_at' ), array_keys( $answered['questions'][0] ) );
		$this->assertSame( 12, $this->briefing( array( 'only' => 'questions', 'status' => 'all' ) )['total'] );
		$full = $this->briefing( array( 'full' => true ) );
		$this->assertSame( array( 'id', 'story', 'question', 'recommendation' ), array_keys( $full['open_questions'][0] ), 'The briefing\'s open questions as rows too.' );
	}

	public function test_a_call_gives_500_at_most_and_says_so() { // DSP-190
		$ten = $this->briefing( array( 'only' => 'blocked' ) );
		$this->assertArrayNotHasKey( 'most', $ten );
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( \Dispatch\Abilities::ability_name( 'list_stories' ) )->execute( array( 'project' => 'WK', 'limit' => 700 ) );
		$queue = wp_get_ability( \Dispatch\Abilities::ability_name( 'list_stories' ) )->execute( array( 'project' => 'WK', 'queue' => true, 'limit' => 700 ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( array( 500, 561, 500 ), array( count( $out['stories'] ), $out['total'], $out['next_offset'] ) );
		$this->assertSame( Rows::MOST, $out['most'] );
		$this->assertSame( array( 500, Rows::MOST ), array( count( $queue['queue'] ), $queue['most'] ), 'The queue too.' );
	}

	public function test_the_board_and_the_session_briefing_still_read_every_one() {
		$this->assertCount( 256, Briefing::get( $this->lead, 'WK', true )['blocked'], 'Inside, the lists stay whole.' );
		$this->assertStringContainsString( "Who's on what: wk dev", Briefing::session( $this->lead, 'WK' ) );
	}
}
