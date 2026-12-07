<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * The tools that change a story answer briefly (DSP-102): sending the whole story back on every call was most of what
 * Dispatch cost a session (DSP-100's readback). Starting work still brings the body and the latest timeline entries.
 */
class Test_Brief_Answers extends Dispatch_TestCase {

	/** A brief answer stays under this many bytes as JSON, however long the story's body and timeline grow. */
	const BRIEF_BUDGET = 700;

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		$this->dev  = new Actor( $this->member()->user_id, 'app dev 1' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		$long = str_repeat( 'A long brief with every fact the work needs. ', 60 );
		foreach ( array( 1, 2 ) as $n ) {
			Stories::add( $this->lead, 'SHOP', "Story $n" );
			Estimates::triage( $this->lead, "SHOP-$n", 'task', $long, '3', 'high', 'Small.', 'SHOP-0' );
		}
		Stories::add( $this->lead, 'SHOP', 'In the inbox' ); // SHOP-3
		Workflow::check_out( $this->dev, 'SHOP-1' );
		for ( $i = 0; $i < 12; $i++ ) {
			Entries::log_work( $this->dev, 'SHOP-1', "Step $i: " . str_repeat( 'what changed and what is left. ', 20 ) );
		}
	}

	private function call( Actor $as, string $tool, array $input ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, "$tool failed" );
		return $out;
	}

	private function assert_brief( array $out, string $status, string $happened, string $tool ) {
		$bytes = strlen( wp_json_encode( $out ) );
		$this->assertLessThanOrEqual( self::BRIEF_BUDGET, $bytes, "$tool answered with $bytes bytes." );
		$this->assertArrayNotHasKey( 'body', $out, "$tool sent the body back." );
		$this->assertArrayNotHasKey( 'timeline', $out, "$tool sent the timeline back." );
		$this->assertSame( $status, $out['status'], $tool );
		$this->assertStringContainsString( $happened, $out['happened'], $tool );
	}

	public function test_the_tools_that_change_a_story_answer_briefly() {
		$logged = $this->call( $this->dev, 'log_work', array( 'key' => 'SHOP-1', 'body' => str_repeat( 'Did it. ', 100 ) ) );
		$this->assert_brief( $logged, 'active', 'Work logged.', 'log_work' );
		$this->assertArrayNotHasKey( 'remember', $logged, 'Only check_in reminds.' );
		$this->assert_brief( $this->call( $this->dev, 'comment', array( 'key' => 'SHOP-1', 'body' => 'A question.' ) ), 'active', 'Comment added.', 'comment' );
		$out = $this->call( $this->dev, 'check_in', array( 'key' => 'SHOP-1', 'how' => 'done', 'note' => str_repeat( 'Where it stands. ', 50 ) ) );
		$this->assert_brief( $out, 'review', 'Active to Review', 'check_in' );
		$this->assertSame( array( 'SHOP-1', 'app dev 1' ), array( $out['key'], $out['claim']['agent'] ), 'The hook reads the key and status; the claim says who holds it.' );
		// Each check-in asks once whether the person said anything not yet filed (DSP-104); nothing else does.
		$this->assertSame( Abilities::REMEMBER, $out['remember'] );
		$this->assertLessThanOrEqual( 40, strlen( Abilities::REMEMBER ) / 3.8, 'The reminder costs a few dozen tokens at most.' );
		$this->assert_brief( $this->call( $this->lead, 'move', array( 'key' => 'SHOP-1', 'to' => 'done' ) ), 'done', 'Review to Done', 'move' );
		$this->assert_brief( $this->call( $this->lead, 'edit_story', array( 'key' => 'SHOP-2', 'points' => '5', 'confidence' => 'low', 'reason' => 'Bigger.' ) ), 'ready', '5 points', 'edit_story' );
		$this->assert_brief( $this->call( $this->lead, 'assign', array( 'key' => 'SHOP-2', 'to' => 'app dev 1', 'note' => 'Yours.' ) ), 'ready', 'Assigned', 'assign' );
		$this->assert_brief( $this->call( $this->lead, 'triage', array( 'key' => 'SHOP-3', 'type' => 'task', 'body' => str_repeat( 'b ', 500 ), 'points' => '2', 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'SHOP-0' ) ), 'ready', '', 'triage' );
		$this->assert_brief( $this->call( $this->lead, 'edit_story', array( 'key' => 'SHOP-3', 'body' => str_repeat( 'c ', 500 ), 'note' => 'Plainer.' ) ), 'ready', '', 'edit_story' );
		$added = $this->call( $this->lead, 'add_story', array( 'project' => 'SHOP', 'title' => 'New', 'body' => str_repeat( 'd ', 500 ) ) );
		$this->assertSame( array( 'SHOP-4', 'inbox' ), array( $added['key'], $added['status'] ) );
		$this->assertArrayNotHasKey( 'body', $added );
	}

	public function test_check_out_brings_the_body_and_the_latest_timeline() {
		Workflow::check_in( $this->dev, 'SHOP-1', 'pause', 'Lunch.' );
		$out = $this->call( $this->dev, 'check_out', array( 'key' => 'SHOP-1' ) );
		$this->assertSame( 'active', $out['status'] );
		$this->assertStringContainsString( 'A long brief', $out['body'], 'The agent needs the brief to start.' );
		$this->assertCount( Stories::RECENT, $out['timeline'] );
		$this->assertSame( 'Checked out again: Paused to Active.', end( $out['timeline'] )['body'] );
		$this->assertGreaterThan( Stories::RECENT, $out['timeline_count'] );
		$this->assertStringContainsString( 'full: true', $out['timeline_cut'] );
		$this->assertCount( $out['timeline_count'], $this->call( $this->dev, 'get_story', array( 'key' => 'SHOP-1', 'full' => true ) )['timeline'], 'get_story still gives it all.' );
	}

	public function test_check_out_sends_the_story_once_bounded_however_long_its_timeline() { // DSP-179
		for ( $i = 0; $i < 30; $i++ ) {
			Entries::log_work( $this->dev, 'SHOP-1', "More $i: " . str_repeat( 'a long report of what changed. ', 60 ) ); // about 1.9 KB each
		}
		Workflow::check_in( $this->dev, 'SHOP-1', 'pause', str_repeat( 'Where it stands, in full. ', 40 ) );
		$story = Stories::get( $this->dev, 'SHOP-1', true );
		$out   = $this->call( $this->dev, 'check_out', array( 'key' => 'SHOP-1' ) );
		$size  = strlen( wp_json_encode( $out ) );
		$body  = strlen( wp_json_encode( $out['body'] ) );
		$this->assertLessThan( $body + 4500, $size, "check_out is $size bytes: the body ($body) and a bounded rest." );
		$this->assertLessThan( strlen( wp_json_encode( $story ) ) * 0.2, $size, 'Well under the whole story.' );

		// Everything an agent begins from is there, so it never calls get_story after.
		$this->assertSame( array( 'SHOP-1', 'Story 1', 'active', 3, 'SHOP-0', 'Bug fixes and small things', 'high', 'Small.' ), array( $out['key'], $out['title'], $out['status'], $out['points'], $out['parent'], $out['parent_title'], $out['confidence'], $out['estimate_reason'] ) );
		$this->assertSame( $story['body'], $out['body'], 'The body whole.' );
		$this->assertSame( array( 'agent' => 'app dev 1' ), array_diff_key( $out['claim'], array( 'since' => 1 ) ) );
		$this->assertArrayHasKey( 'core_memory', $out );
		$this->assertCount( Stories::RECENT, $out['timeline'] );
		$this->assertSame( $story['timeline_count'] + 1, $out['timeline_count'] );
		$notes = array_column( $out['timeline'], 'body' );
		$this->assertContains( trim( str_repeat( 'Where it stands, in full. ', 40 ) ), array_map( 'trim', $notes ), 'The latest note, where things stand, whole.' );
		$this->assertStringEndsWith( '… (get_story(key, full: true) has the rest)', $out['timeline'][0]['body'], 'An earlier entry is cut short.' );
		$this->assertSame( 'Checked out again: Paused to Active.', end( $out['timeline'] )['body'], 'The latest whole.' );
		$this->assertSame( array( 'kind', 'body', 'agent', 'at' ), array_keys( $out['timeline'][0] ), 'The agent\'s name says who; not the person\'s too.' );

		// What nobody starts work from is left out: time and tokens, bookkeeping, empty lists and false flags.
		foreach ( array( 'project', 'tokens', 'review', 'tests', 'total', 'wall_clock', 'created_by', 'created_at', 'updated_at', 'links', 'blocked_by', 'blocks', 'areas', 'needs_owner', 'time_uncertain', 'self_reviewed', 'known', 'known_version', 'helper', 'rescoped' ) as $gone ) {
			$this->assertArrayNotHasKey( $gone, $out, "check_out sends no $gone here." );
		}
		\Dispatch\Service\Knowledge::update( $this->lead, 'SHOP-2', 'The cause is the cache.' );
		\Dispatch\Service\Links::link( $this->lead, 'SHOP-2', 'url', 'https://example.org/report' );
		Workflow::check_in( $this->dev, 'SHOP-1', 'pause', 'Switching.' );
		$two = $this->call( $this->dev, 'check_out', array( 'key' => 'SHOP-2' ) );
		$this->assertSame( 'The cause is the cache.', $two['known'], 'What we know comes when there is some.' );
		$this->assertSame( 'https://example.org/report', $two['links'][0]['target'], 'And its links.' );
	}

	public function test_a_very_long_latest_note_is_cut_so_check_out_stays_small() { // DSP-216
		Workflow::check_in( $this->dev, 'SHOP-1', 'pause', 'Waiting for the review.' );
		Entries::comment( $this->lead, 'SHOP-1', str_repeat( 'An earlier review, point by point. ', 350 ) ); // about 12 KB
		$review = trim( 'Review: ' . str_repeat( 'a finding, with the file, the line and what to change. ', 450 ) ); // about 25 KB, the latest note
		Entries::comment( $this->lead, 'SHOP-1', $review );
		$out  = $this->call( $this->dev, 'check_out', array( 'key' => 'SHOP-1' ) );
		$size = strlen( wp_json_encode( $out ) );
		$this->assertLessThan( 12000, $size, "check_out is $size bytes." );
		$note = array_values( array_filter( array_column( $out['timeline'], 'body' ), fn( $b ) => str_starts_with( $b, 'Review: ' ) ) );
		$this->assertSame( array( mb_substr( $review, 0, Stories::NOTE_CHARS ) . '… (get_story(key, full: true) has the rest)' ), $note, 'Its first part, and where the rest is.' );
		$this->assertLessThan( 12000, strlen( wp_json_encode( $this->call( $this->dev, 'get_story', array( 'key' => 'SHOP-1' ) ) ) ), 'get_story too.' );
		$full = $this->call( $this->dev, 'get_story', array( 'key' => 'SHOP-1', 'full' => true ) );
		$this->assertContains( $review, array_column( $full['timeline'], 'body' ), 'full: true has it whole.' );
	}

	public function test_get_story_sends_a_bounded_timeline_on_a_story_with_200_entries_and_full_all_of_it() { // DSP-180
		for ( $i = 0; $i < 190; $i++ ) {
			Entries::log_work( $this->dev, 'SHOP-1', "Log $i: " . str_repeat( 'what changed and what is left. ', 30 ) );
		}
		$stands = trim( str_repeat( 'Where it stands, every fact the next one needs. ', 60 ) ); // about 2.9 KB, kept whole
		Entries::log_work( $this->dev, 'SHOP-1', $stands );
		$id = (int) Stories::row( $this->dev, 'SHOP-1' )['id'];
		for ( $i = 0; $i < 12; $i++ ) { // twelve status lines after it: the note is older than the last ten
			Entries::write( $this->dev, $id, 'status', "Moved $i." );
		}
		$all = Stories::get( $this->dev, 'SHOP-1', true );
		$this->assertGreaterThanOrEqual( 200, $all['timeline_count'] );

		$out  = $this->call( $this->dev, 'get_story', array( 'key' => 'SHOP-1' ) );
		$tl   = strlen( wp_json_encode( $out['timeline'] ) );
		$this->assertLessThan( Stories::READ_BYTES + strlen( $stands ) + 200, $tl, "The timeline is $tl bytes." );
		$this->assertLessThan( 10000, strlen( wp_json_encode( $out ) ), 'The whole answer, bounded.' );
		$this->assertSame( $all['timeline_count'], $out['timeline_count'] );
		$this->assertStringContainsString( 'full: true', $out['timeline_cut'] );
		$this->assertContains( $stands, array_column( $out['timeline'], 'body' ), 'The latest note, whole, though status lines came after it.' );
		$this->assertSame( array_column( array_slice( $all['timeline'], -Stories::READ_ENTRIES ), 'body' ), array_slice( array_column( $out['timeline'], 'body' ), 1 ), 'Then the latest ten, newest last.' );
		$this->assertSame( array( 'kind', 'body', 'agent', 'at' ), array_keys( $out['timeline'][0] ) );
		$this->assertSame( $all['body'], $out['body'], 'The rest of the story as before.' );

		$full = $this->call( $this->dev, 'get_story', array( 'key' => 'SHOP-1', 'full' => true ) );
		$this->assertSame( $all['timeline'], $full['timeline'], 'full: true unchanged: every entry, whole.' );
		$this->assertArrayNotHasKey( 'timeline_cut', $full );
	}

	public function test_get_story_cuts_a_long_earlier_entry_short() {
		Entries::log_work( $this->dev, 'SHOP-1', 'Short and last.' );
		$out   = $this->call( $this->dev, 'get_story', array( 'key' => 'SHOP-1' ) );
		$bodies = array_column( $out['timeline'], 'body' );
		$this->assertSame( 'Short and last.', end( $bodies ) );
		$this->assertStringEndsWith( '… (get_story(key, full: true) has the rest)', $bodies[ count( $bodies ) - 2 ], 'An earlier long log, cut.' );
		$this->assertLessThan( Stories::READ_ENTRIES, count( $bodies ), 'Ten cut logs are still too many bytes: the oldest are left out.' );
		$this->assertLessThanOrEqual( Stories::READ_BYTES, strlen( wp_json_encode( array_slice( $out['timeline'], 0, -1 ) ) ) );
		$this->assertGreaterThan( Stories::READ_BYTES - 700, strlen( wp_json_encode( $out['timeline'] ) ), 'But no more than needed.' );
	}

	public function test_a_story_s_answer_was_measured_before_and_after() {
		$whole = strlen( wp_json_encode( Stories::get( $this->dev, 'SHOP-1' ) ) );
		$brief = strlen( wp_json_encode( $this->call( $this->dev, 'log_work', array( 'key' => 'SHOP-1', 'body' => 'One more.' ) ) ) );
		$this->assertGreaterThan( 10 * $brief, $whole, "Whole story $whole bytes, brief answer $brief." );
	}
}
