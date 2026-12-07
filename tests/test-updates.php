<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Docs;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;
use Dispatch\Service\Updates;
use Dispatch\Service\Workflow;

/**
 * The events feed (DSP-23): what changed in a project, from a cursor, with nothing missed or repeated.
 */
class Test_Updates extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $lead;
	private Actor $dev;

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
		parent::tear_down();
	}

	private function story( string $title, string $project = 'APP' ): string {
		$s = Stories::add( $this->lead, $project, $title );
		Estimates::triage( $this->lead, $s['key'], 'task', 'Done when it works.', '3', 'high', 'Small.', "$project-0" );
		return $s['key'];
	}

	private function kinds( array $feed ): array {
		return array_map( fn( $e ) => $e['kind'] . ( $e['story'] ? ' ' . $e['story'] : '' ), $feed['events'] );
	}

	public function test_a_story_s_whole_life_in_order_with_no_echoes() {
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		$key   = $this->story( 'Fix the save screen' );
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Found it: the slot index is off by one.' );
		$q = Questions::ask( $this->dev, $key, 'Keep old saves?', 'Yes.' );
		Questions::answer( $this->omar, $q['id'], 'Yes, keep them.' );
		Entries::comment( $this->lead, $key, 'Check the autosave too.' );
		Workflow::check_in( $this->dev, $key, 'done', 'Fixed and tested on both saves.' );
		Workflow::move( $this->lead, $key, 'paused', 'The autosave still shows slot 0.' );
		Workflow::check_out( $this->dev, $key );
		Workflow::check_in( $this->dev, $key, 'done', 'Autosave fixed too.' );
		Workflow::move( $this->lead, $key, 'done', 'Looks right.' );

		$feed = Updates::get( $this->lead, 'APP', $start );
		$this->assertSame( array(
			'added APP-1', 'triaged APP-1', 'checked_out APP-1', 'work_logged APP-1', 'question_asked APP-1', 'question_answered APP-1',
			'comment APP-1', 'ready_for_review APP-1', 'sent_back APP-1', 'checked_out APP-1', 'ready_for_review APP-1', 'done APP-1',
		), $this->kinds( $feed ) );
		$by = $feed['events'];
		$this->assertSame( array( 'review', 'paused', 'The autosave still shows slot 0.', 'example app lead' ), array( $by[8]['from'], $by[8]['to'], $by[8]['text'], $by[8]['by']['agent'] ) );
		$this->assertSame( array( 'Fixed and tested on both saves.', 'Fix the save screen' ), array( $by[7]['text'], $by[7]['title'] ) );
		$this->assertSame( array( 'Q' . $q['id'], 'Yes, keep them.' ), array( $by[5]['subject'], $by[5]['text'] ) );
		$this->assertSame( 'Found it: the slot index is off by one.', $by[3]['text'] );
		$this->assertFalse( $feed['more'] );
		$this->assertGreaterThanOrEqual( end( $by )['id'], $feed['cursor'] );
	}

	public function test_a_rewrite_is_one_story_edited_event_with_what_changed_and_the_note() {
		$key   = $this->story( 'Fix the save screen' );
		$other = Stories::add( $this->dev, 'APP', 'Sound cuts out' )['key'];
		Estimates::triage( $this->lead, $other, 'bug', 'Done when the sound stays on.', '2', 'high', 'Small.', 'APP-0' );
		$made = $this->kinds( Updates::get( $this->lead, 'APP', 0 ) );
		$this->assertNotContains( "story_edited $key", $made, 'Making and triaging a story is no rewrite.' );
		$this->assertNotContains( "story_edited $other", $made, 'Triage by someone else is no rewrite either.' );
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		Stories::edit( $this->lead, $key, 'Fix the save and load screens', 'Done when both work.', 'Load was broken the same way.' );
		Stories::edit( $this->lead, $key, null, 'Done when both work, autosave too.', 'Autosave too.' );
		Stories::edit( $this->lead, $key, 'Fix the save and load screens', 'Done when both work, autosave too.', 'Nothing changed.' );
		$feed = Updates::get( $this->lead, 'APP', $start );
		$this->assertSame( array( "story_edited $key", "story_edited $key" ), $this->kinds( $feed ), 'One event per edit, none for an edit that changed nothing.' );
		[ $both, $body ] = $feed['events'];
		$this->assertSame( array( 'title and body', 'Fix the save screen', 'Fix the save and load screens', 'Load was broken the same way.', 'example app lead' ),
			array( $both['subject'], $both['from'], $both['to'], $both['text'], $both['by']['agent'] ) );
		$this->assertSame( array( 'body', null, null, 'Autosave too.' ), array( $body['subject'], $body['from'], $body['to'], $body['text'] ) );
		$this->assertSame( array( "story_edited $key" ), $this->kinds( Updates::get( $this->lead, 'APP', $start, array( 'story_edited' ), null, null, 1 ) ) );
	}

	public function test_paging_by_the_cursor_misses_nothing_and_repeats_nothing() {
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		for ( $i = 1; $i <= 4; $i++ ) {
			$key = $this->story( "Story $i" );
			Entries::comment( $this->lead, $key, "Note $i" );
		}
		$all = array_column( Updates::get( $this->lead, 'APP', $start )['events'], 'id' );
		$this->assertCount( 12, $all );

		$seen   = array();
		$cursor = $start;
		$calls  = 0;
		do {
			$page   = Updates::get( $this->lead, 'APP', $cursor, array(), null, null, 5 );
			$seen   = array_merge( $seen, array_column( $page['events'], 'id' ) );
			$cursor = $page['cursor'];
			$calls++;
		} while ( $page['more'] && $calls < 10 );
		$this->assertSame( $all, $seen );
		$this->assertSame( 3, $calls );

		$this->assertSame( array(), Updates::get( $this->lead, 'APP', $cursor )['events'], 'Nothing new yet.' );
		Entries::comment( $this->dev, 'APP-2', 'Late news.' );
		$this->assertSame( array( 'comment APP-2' ), $this->kinds( Updates::get( $this->lead, 'APP', $cursor ) ) );
	}

	public function test_the_cursor_moves_past_rows_that_are_not_events() {
		$this->story( 'A' );
		$this->story( 'B' );
		$cursor = Updates::get( $this->lead, 'APP', 0 )['cursor'];
		Queue::reorder( $this->lead, 'APP', array( 'APP-2', 'APP-1' ) );   // history rows, but not events
		$next = Updates::get( $this->lead, 'APP', $cursor );
		$this->assertSame( array(), $next['events'] );
		$this->assertGreaterThan( $cursor, $next['cursor'], 'The cursor must pass the reorder rows, or a watcher reads them forever.' );
		$this->assertSame( $next['cursor'], Updates::get( $this->lead, 'APP', $next['cursor'] )['cursor'] );
	}

	public function test_a_write_too_fresh_to_be_settled_waits_for_the_next_call() {
		$cursor = Updates::get( $this->lead, 'APP' )['cursor'];
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$this->story( 'Fresh' );
		$this->assertSame( array(), Updates::get( $this->lead, 'APP', $cursor )['events'] );
		$this->assertSame( $cursor, Updates::get( $this->lead, 'APP', $cursor )['cursor'], 'The cursor must not pass an unsettled row.' );
		global $wpdb;
		$wpdb->query( 'UPDATE ' . \Dispatch\Schema::table( 'history' ) . ' SET created_at = created_at - INTERVAL 10 SECOND' );
		$this->assertSame( array( 'added APP-1', 'triaged APP-1' ), $this->kinds( Updates::get( $this->lead, 'APP', $cursor ) ) );
	}

	public function test_filters_and_other_projects() {
		$start = Updates::get( $this->lead, 'APP' )['cursor'];
		$one   = $this->story( 'One' );
		$two   = $this->story( 'Two' );
		$this->story( 'Elsewhere', 'PM' );
		Workflow::check_out( $this->dev, $one );
		Questions::ask( $this->dev, $one, 'Which save?' );
		Entries::comment( $this->lead, $two, 'Later.' );
		Notes::add( $this->lead, 'APP', 'Saves stay JSON', 'Decided with Omar.', array( Notes::DECISION ) );
		Notes::add( $this->dev, 'APP', 'How to connect', 'ssh devbox.' );
		Docs::update( $this->lead, 'APP', 'vision', 'The rebuilds.' );

		$this->assertSame( array( 'added APP-1', 'triaged APP-1', 'added APP-2', 'triaged APP-2', 'checked_out APP-1', 'question_asked APP-1', 'comment APP-2', 'decision_recorded', 'note_added', 'doc_updated' ),
			$this->kinds( Updates::get( $this->lead, 'APP', $start ) ), 'PM\'s story must not appear in APP\'s feed.' );
		$this->assertSame( array( 'checked_out APP-1', 'question_asked APP-1', 'note_added' ), $this->kinds( Updates::get( $this->lead, 'APP', $start, array(), 'app dev 1' ) ) );
		$this->assertSame( array( 'added APP-1', 'triaged APP-1', 'checked_out APP-1', 'question_asked APP-1' ), $this->kinds( Updates::get( $this->lead, 'APP', $start, array(), null, 'app-1' ) ) );
		$this->assertSame( array( 'checked_out APP-1', 'comment APP-2' ), $this->kinds( Updates::get( $this->lead, 'APP', $start, array( 'Checked_Out', 'comment' ) ) ) );
		$this->refused( 'invalid', fn() => Updates::get( $this->lead, 'APP', $start, array( 'exploded' ) ) );
		$this->refused( 'invalid', fn() => Updates::get( $this->lead, 'APP', $start, array(), null, 'PM-1' ) );
		$this->refused( 'invalid', fn() => Updates::get( $this->lead, 'APP', -1 ) );
		$this->refused( 'not_found', fn() => Updates::get( $this->lead, 'NOPE' ) );
	}

	public function test_without_a_cursor_the_latest_events_oldest_first() {
		for ( $i = 1; $i <= 3; $i++ ) {
			$this->story( "Story $i" );
		}
		$feed = Updates::get( $this->lead, 'APP', null, array(), null, null, 3 );
		$this->assertSame( array( 'triaged APP-2', 'added APP-3', 'triaged APP-3' ), $this->kinds( $feed ) );
		$this->assertGreaterThanOrEqual( end( $feed['events'] )['id'], $feed['cursor'] );
		$this->assertSame( array(), Updates::get( $this->lead, 'APP', $feed['cursor'] )['events'] );
	}

	public function test_what_each_move_means() {
		$cases = array(
			array( 'inbox', 'ready', 'triaged' ), array( 'ready', 'active', 'checked_out' ), array( 'paused', 'active', 'checked_out' ),
			array( 'active', 'paused', 'paused' ), array( 'review', 'paused', 'sent_back' ), array( 'active', 'review', 'ready_for_review' ),
			array( 'active', 'ready', 'handed_back' ), array( 'blocked', 'ready', 'unblocked' ), array( 'done', 'ready', 'reopened' ),
			array( 'wontdo', 'ready', 'reopened' ), array( 'review', 'done', 'done' ), array( 'ready', 'blocked', 'blocked' ), array( 'ready', 'wontdo', 'wont_do' ),
		);
		foreach ( $cases as [ $from, $to, $kind ] ) {
			$this->assertSame( $kind, Updates::move_kind( $from, $to ), "$from to $to" );
		}
	}

	public function test_a_list_input_given_as_a_word_is_taken_as_a_list() {
		$this->story( 'One' );
		$this->story( 'Two' );
		Workflow::check_out( $this->dev, 'APP-1' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'example app lead';
		wp_set_current_user( $this->lead->user_id );
		$run   = fn( $tool, $in ) => wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
		$one   = $run( 'get_updates', array( 'project' => 'APP', 'since' => 0, 'kinds' => 'checked_out' ) );
		$two   = $run( 'get_updates', array( 'project' => 'APP', 'since' => 0, 'kinds' => 'added, checked_out' ) );
		$ready = $run( 'list_stories', array( 'project' => 'APP', 'status' => 'ready' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( array( 'checked_out APP-1' ), $this->kinds( $one ) );
		$this->assertSame( array( 'added APP-0', 'added APP-1', 'added APP-2', 'checked_out APP-1' ), $this->kinds( $two ) ); // APP-0, the standing epic, came with the project
		$this->assertSame( array( 'APP-0', 'APP-2' ), array_column( $ready['stories'], 'key' ) );
	}

	public function test_the_tool() {
		$this->assertArrayHasKey( 'get_updates', Abilities::rest_only() );
		$this->assertArrayNotHasKey( 'get_updates', Abilities::tools(), 'Out of the tool list every session loads (DSP-121).' );
		$this->story( 'Over the tool' );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'example app lead';
		wp_set_current_user( $this->lead->user_id );
		$out = wp_get_ability( Abilities::ability_name( 'get_updates' ) )->execute( array( 'project' => 'APP', 'since' => 0, 'kinds' => array( 'added' ) ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( array( 'added APP-0', 'added APP-1' ), $this->kinds( $out ) );
	}
}
