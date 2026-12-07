<?php
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Adding stories (keys from the project's counter), reading one, and listing a project's.
 */
class Test_Stories extends Dispatch_TestCase {

	private $owner;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner();
		Projects::create( $this->owner, 'SHOP', 'Web Shop' );
		Projects::create( $this->owner, 'PM', "Price Monitor" );
	}

	public function test_one_line_lands_in_the_inbox_with_the_next_key() {
		$dev = $this->member( 'app dev 1' );
		$a   = Stories::add( $dev, 'shop', '  Lancemate stood   still for a minute on c3m2 ' );
		$b   = Stories::add( $dev, 'SHOP', 'Second one', 'Details.', 'bug' );

		$this->assertSame( 'SHOP-1', $a['key'] );
		$this->assertSame( 'Lancemate stood still for a minute on c3m2', $a['title'] );
		$this->assertSame( 'inbox', $a['status'] );
		$this->assertSame( 'story', $a['type'] );
		$this->assertSame( 'app dev 1', $a['created_by']['agent'] );
		$this->assertNull( $a['points'] );
		$this->assertNull( $a['claim'] );

		$this->assertSame( 'SHOP-2', $b['key'] );
		$this->assertSame( 'bug', $b['type'] );
		$this->assertSame( 'PM-1', Stories::add( $dev, 'PM', 'Numbers are per project' )['key'] );
	}

	public function test_adding_writes_history() {
		Stories::add( $this->member( 'app dev 2' ), 'SHOP', 'Something' );
		$id = (int) Db::value( 'SELECT id FROM {stories} WHERE number = 1' );
		$h  = History::for_object( 'story', $id );
		$this->assertSame( array( 'created', 'title', 'type' ), array_column( $h, 'field' ) );
		$this->assertSame( 'SHOP-1', $h[0]['new_value'] );
		$this->assertSame( 'app dev 2', $h[0]['agent'] );
	}

	public function test_a_counter_left_behind_still_gives_a_free_number() {
		Stories::add( $this->owner, 'SHOP', 'One' );
		Stories::add( $this->owner, 'SHOP', 'Two' );
		// As if the projects table came back from an older backup than the stories table.
		Db::update( 'projects', array( 'next_number' => 1 ), array( 'pkey' => 'SHOP' ) );
		$this->assertSame( 'SHOP-3', Stories::add( $this->owner, 'SHOP', 'Three' )['key'] );
	}

	public function test_bad_input_is_refused_in_plain_words() {
		$dev = $this->member();
		$this->assertStringContainsString( 'needs a title', $this->refused( 'invalid', fn() => Stories::add( $dev, 'SHOP', "   \n " ) )->getMessage() );
		$this->assertStringContainsString( 'put the rest in the body', $this->refused( 'invalid', fn() => Stories::add( $dev, 'SHOP', str_repeat( 'x', 251 ) ) )->getMessage() );
		$this->assertStringContainsString( 'story, bug, task, epic, chore', $this->refused( 'invalid', fn() => Stories::add( $dev, 'SHOP', 'x', '', 'feature' ) )->getMessage() );
		$this->assertStringContainsString( 'Projects: PM, SHOP', $this->refused( 'not_found', fn() => Stories::add( $dev, 'NOPE', 'x' ) )->getMessage() );
		$sub = new \Dispatch\Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' );
		$this->refused( 'forbidden', fn() => Stories::add( $sub, 'SHOP', 'x' ) );
		$this->assertSame( 2, (int) Db::value( 'SELECT COUNT(*) FROM {stories}' ), 'A refused add left a story behind.' ); // the standing epics, SHOP-0 and PM-0
	}

	public function test_get_finds_a_story_by_key_with_its_timeline() {
		Stories::add( $this->owner, 'SHOP', 'One' );
		$id = (int) Db::value( 'SELECT id FROM {stories} WHERE number = 1' );
		Db::insert( 'entries', array( 'story_id' => $id, 'kind' => 'work', 'body' => 'Found the timer.', 'author_user' => $this->owner->user_id, 'author_agent' => 'app dev 1', 'created_at' => Db::now() ) );

		$s = Stories::get( $this->member(), 'shop-1' );
		$this->assertSame( 'SHOP-1', $s['key'] );
		$this->assertCount( 1, $s['timeline'] );
		$this->assertSame( array( 'work', 'Found the timer.', 'app dev 1' ), array( $s['timeline'][0]['kind'], $s['timeline'][0]['body'], $s['timeline'][0]['agent'] ) );

		$this->assertSame( "There's no story SHOP-9.", $this->refused( 'not_found', fn() => Stories::get( $this->owner, 'SHOP-9' ) )->getMessage() );
		$this->assertStringContainsString( "There's no project NOPE", $this->refused( 'not_found', fn() => Stories::get( $this->owner, 'NOPE-1' ) )->getMessage() );
		$this->assertStringContainsString( 'look like APP-142', $this->refused( 'invalid', fn() => Stories::get( $this->owner, '142' ) )->getMessage() );
	}

	public function test_list_filters_and_keeps_board_order() {
		$dev = $this->member( 'app dev 1' );
		foreach ( array( 'One', 'Two', 'Three', 'Four' ) as $t ) {
			Stories::add( $this->owner, 'SHOP', $t );
		}
		Stories::add( $this->owner, 'PM', 'Not in SHOP' );
		$shop = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'SHOP'" );
		Db::update( 'stories', array( 'status' => 'active', 'claimed_by_user' => $dev->user_id, 'claimed_by_agent' => 'app dev 1', 'claimed_at' => Db::now() ), array( 'project_id' => $shop, 'number' => 3 ) );
		Db::update( 'stories', array( 'status' => 'ready', 'needs_owner' => 1 ), array( 'project_id' => $shop, 'number' => 4 ) );

		$this->assertSame( array( 'SHOP-1', 'SHOP-2', 'SHOP-0', 'SHOP-4', 'SHOP-3' ), array_column( Stories::list( $dev, 'SHOP' ), 'key' ), 'Not in board order (Inbox, Ready, Active).' );
		$this->assertSame( array( 'SHOP-1', 'SHOP-2' ), array_column( Stories::list( $dev, 'SHOP', array( 'status' => 'Inbox' ) ), 'key' ) );
		$this->assertSame( array( 'SHOP-0', 'SHOP-4', 'SHOP-3' ), array_column( Stories::list( $dev, 'SHOP', array( 'status' => array( 'ready', 'active' ) ) ), 'key' ) );
		$this->assertSame( array( 'SHOP-3' ), array_column( Stories::list( $dev, 'SHOP', array( 'mine' => true ) ), 'key' ) );
		// Keys are per person, so the case that matters is another agent on the same person's key.
		$same_person_other_agent = new \Dispatch\Actor( $dev->user_id, 'app dev 2' );
		$this->assertSame( array(), Stories::list( $same_person_other_agent, 'SHOP', array( 'mine' => true ) ), "Another agent's claim showed up as mine." );
		$this->assertSame( array( 'SHOP-4' ), array_column( Stories::list( $dev, 'SHOP', array( 'needs_owner' => true ) ), 'key' ) );
		$this->assertStringContainsString( "Won't do", $this->refused( 'invalid', fn() => Stories::list( $dev, 'SHOP', array( 'status' => 'started' ) ) )->getMessage() );

		$claimed = Stories::list( $dev, 'SHOP', array( 'mine' => true ) )[0]['claim'];
		$this->assertSame( 'app dev 1', $claimed['agent'] );
	}

	/** DSP-48: rewriting a story keeps the old text in the history, says so on the timeline, and touches nothing else. */
	public function test_a_story_is_rewritten_with_the_old_text_kept() {
		$lead = $this->member( 'dispatch lead' );
		Stories::add( $this->owner, 'SHOP', 'whoami tool', 'Add whoami. Done means: it answers.' );
		$before = Stories::get( $lead, 'SHOP-1' );

		$s = Stories::edit( $lead, 'SHOP-1', '  Agents can see who   they are ', "Done means: it answers.\n\nAbout this\nSo a session knows it can write.", 'Plain words for Omar.' );
		$this->assertSame( 'Agents can see who they are', $s['title'] );
		$this->assertSame( "Done means: it answers.\n\nAbout this\nSo a session knows it can write.", $s['body'] );
		$this->assertSame( array( $before['status'], $before['points'], $before['order'], $before['type'] ), array( $s['status'], $s['points'], $s['order'], $s['type'] ), 'An edit changed more than the text.' );

		$id = (int) Db::value( 'SELECT id FROM {stories} WHERE number = 1' );
		$h  = array_values( array_filter( History::for_object( 'story', $id ), fn( $r ) => in_array( $r['field'], array( 'title', 'body' ), true ) && null !== $r['old_value'] ) );
		$this->assertSame( array( 'title', 'body' ), array_column( $h, 'field' ) );
		$this->assertSame( array( 'whoami tool', 'Add whoami. Done means: it answers.' ), array_column( $h, 'old_value' ), 'The old text was not kept.' );
		$this->assertSame( array( 'dispatch lead', 'dispatch lead' ), array_column( $h, 'agent' ) );
		$this->assertSame( 'Plain words for Omar.', $h[0]['note'] );

		$line = end( $s['timeline'] );
		$this->assertSame( array( 'edit', 'dispatch lead' ), array( $line['kind'], $line['agent'] ) );
		$this->assertStringContainsString( 'the title (it was "whoami tool") and the body', $line['body'] );

		// Only the body: the title stays; the same text again changes nothing and writes nothing.
		$this->assertSame( 'Agents can see who they are', Stories::edit( $lead, 'SHOP-1', null, 'New body.', 'Shorter.' )['title'] );
		$count = count( History::for_object( 'story', $id ) );
		$lines = count( Stories::get( $lead, 'SHOP-1' )['timeline'] );
		$same  = Stories::edit( $lead, 'SHOP-1', 'Agents can see who they are', 'New body.', 'Again.' );
		$this->assertCount( $count, History::for_object( 'story', $id ), 'An edit that changed nothing was recorded.' );
		$this->assertCount( $lines, $same['timeline'], 'An edit that changed nothing put a line on the timeline.' );
	}

	public function test_a_rewrite_with_nothing_or_an_empty_part_is_refused_in_plain_words() {
		Stories::add( $this->owner, 'SHOP', 'Keep me', 'Body.' );
		$dev = $this->member();
		$this->assertStringContainsString( 'nothing was given', $this->refused( 'invalid', fn() => Stories::edit( $dev, 'SHOP-1', null, null, 'Why.' ) )->getMessage() );
		$this->assertStringContainsString( 'needs a title', $this->refused( 'invalid', fn() => Stories::edit( $dev, 'SHOP-1', '   ', null, 'Why.' ) )->getMessage() );
		$this->assertStringContainsString( "body can't be empty", $this->refused( 'invalid', fn() => Stories::edit( $dev, 'SHOP-1', null, " \n ", 'Why.' ) )->getMessage() );
		$this->refused( 'note_required', fn() => Stories::edit( $dev, 'SHOP-1', 'New', null, ' ' ) );
		$this->refused( 'forbidden', fn() => Stories::edit( new \Dispatch\Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' ), 'SHOP-1', 'New', null, 'Why.' ) );
		$s = Stories::get( $this->owner, 'SHOP-1' );
		$this->assertSame( array( 'Keep me', 'Body.' ), array( $s['title'], $s['body'] ), 'A refused edit changed the story.' );
	}

	/**
	 * get_story shows the latest few timeline entries and how many there are (DSP-99): a long story's whole history
	 * isn't sent each time it is read. full: true gives every entry; the tools that change a story still return it whole.
	 */
	public function test_get_story_shows_the_recent_timeline_unless_asked_for_all() {
		$dev = $this->member( 'app dev 1' );
		Stories::add( $dev, 'SHOP', 'A long story' );
		for ( $i = 1; $i <= 14; $i++ ) {
			\Dispatch\Service\Entries::comment( $dev, 'SHOP-1', "Comment $i." );
		}
		$all = Stories::get( $dev, 'SHOP-1', true );
		$n   = count( $all['timeline'] );
		$this->assertGreaterThan( Stories::READ_ENTRIES, $n );
		$this->assertSame( $n, $all['timeline_count'] );
		$this->assertArrayNotHasKey( 'timeline_cut', $all );

		wp_set_current_user( $dev->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		$short = wp_get_ability( 'dispatch/get-story' )->execute( array( 'key' => 'SHOP-1' ) );
		$full  = wp_get_ability( 'dispatch/get-story' )->execute( array( 'key' => 'SHOP-1', 'full' => true ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertIsArray( $short, is_wp_error( $short ) ? $short->get_error_message() : '' );
		$this->assertCount( Stories::READ_ENTRIES, $short['timeline'], 'get_story should show only the latest entries.' );
		$latest = array_map( fn( $e ) => array_diff_key( $e, array( 'user' => 1 ) ), array_slice( $all['timeline'], -Stories::READ_ENTRIES ) );
		$this->assertSame( $latest, $short['timeline'], 'They should be the latest, oldest first, without the person\'s name.' );
		$this->assertSame( $n, $short['timeline_count'] );
		$this->assertStringContainsString( 'full: true', $short['timeline_cut'] );
		$this->assertSame( $all['timeline'], $full['timeline'] );
		$this->assertLessThan( strlen( wp_json_encode( $full ) ), strlen( wp_json_encode( $short ) ) );
		$this->assertCount( $n + 1, \Dispatch\Service\Entries::comment( $dev, 'SHOP-1', 'One more.' )['timeline'], 'A write returns the story whole, as before.' );
	}
}
