<?php
use Dispatch\Actor;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * The theme: the screens a person uses to watch the agents' work.
 */
class Test_Theme extends Dispatch_TestCase {

	private int $omar;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->omar = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'display_name' => 'Omar' ) );
		wp_set_current_user( $this->omar );
		$owner = new Actor( $this->omar, 'battletech lead' );
		Projects::create( $owner, 'MW3', 'MechWarrior 3', 'The rebuild.' );
		Stories::add( $owner, 'MW3', 'Lancemate AI stalls', 'It stops on c3m2.', 'bug' );     // MW3-1
		Stories::add( $owner, 'MW3', 'Save games' );                                             // MW3-2
		Stories::add( $owner, 'MW3', 'Title <script>alert(1)</script>' );                        // MW3-3
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	/** The whole page for a path, as a browser would get it. */
	private function page( string $path ): string {
		$this->go_to( home_url( $path ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	public function test_the_addresses_lead_to_their_screens() {
		$this->assertSame( 'dispatch-theme', get_template() );
		$cases = array(
			'/'                   => array( 'projects', null ),
			'/p/mw3/'             => array( 'board', 'MW3' ),
			'/p/MW3/notes/'       => array( 'notes', 'MW3' ),
			'/p/MW3/questions/'   => array( 'questions', 'MW3' ),
			'/p/MW3/docs/'        => array( 'docs', 'MW3' ),
			'/p/MW3/docs/vision/' => array( 'doc', 'MW3' ),
			'/p/MW3/e/4/'         => array( 'epic', 'MW3' ),
			'/p/mw3/e/none/'      => array( 'epic', 'MW3' ),
			'/s/mw3-12/'          => array( 'story', null ),
		);
		foreach ( $cases as $path => [ $view, $project ] ) {
			$this->go_to( home_url( $path ) );
			[ $got, $args ] = DispatchTheme\route();
			$this->assertSame( $view, $got, $path );
			if ( $project ) {
				$this->assertSame( $project, $args['project'], $path );
			}
		}
		$this->assertSame( 'MW3-12', DispatchTheme\route()[1]['key'] );
		$this->assertSame( 'vision', ( $this->go_to( home_url( '/p/MW3/docs/vision/' ) ) ?: DispatchTheme\route() )[1]['slug'] );
	}

	public function test_the_board_puts_each_story_in_its_column_newest_done_first() {
		$lead = new Actor( $this->omar, 'battletech lead' );
		$dev  = new Actor( $this->omar, 'bt dev 1' );
		foreach ( array( 'MW3-1', 'MW3-2' ) as $k ) {
			Estimates::triage( $lead, $k, 'task', 'Done when done.', '2', 'high', 'Small.', 'MW3-0' );
			Workflow::check_out( $dev, $k );
			Entries::log_work( $dev, $k, 'Did it.' );
			Workflow::move( $dev, $k, 'review' );
			Workflow::move( $lead, $k, 'done', 'Checked.' );
		}
		\Dispatch\Db::update( 'stories', array( 'closed_at' => '2026-01-01 00:00:00' ), array( 'id' => Stories::row( self::sees_all(), 'MW3-1' )['id'] ) );
		$d = DispatchTheme\screen( 'board', array( 'project' => 'MW3', 'view' => 'all' ) );
		$this->assertSame( array( 'MW3-3' ), array_column( $d['columns']['inbox'], 'key' ) );
		$this->assertSame( array( 'MW3-2', 'MW3-1' ), array_column( $d['columns']['done'], 'key' ) );
		$this->assertSame( array( 'inbox', 'ready', 'active', 'review', 'blocked', 'done', 'wontdo' ), array_keys( $d['columns'] ) );
	}

	public function test_the_board_page_shows_cards_with_words_escaped() {
		$html = $this->page( '/p/MW3/?view=all' );
		$this->assertStringContainsString( 'Lancemate AI stalls', $html );
		$this->assertStringContainsString( home_url( '/s/MW3-1/' ), $html );
		$this->assertStringContainsString( 'Title &lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>alert(1)', $html, 'A story title reached the page as HTML.' );
		$this->assertStringContainsString( 'name="_wpnonce"', $html, 'The quick add has no nonce.' );
	}

	/** The review switch on the board is offered to the project's owner, its maker, and not to others (DSP-151). */
	public function test_the_review_switch_is_offered_to_the_project_s_maker() {
		$maker = self::factory()->user->create( array( 'role' => \Dispatch\Roles::MEMBER ) );
		Projects::create( new Actor( $maker, 'ww lead' ), 'WW', 'Wide world', '', false );
		$other = self::factory()->user->create( array( 'role' => \Dispatch\Roles::MEMBER ) );
		wp_set_current_user( $maker );
		$this->assertStringContainsString( 'Turn on review by another agent</button>', $this->page( '/p/WW/?view=all' ) );
		wp_set_current_user( $other );
		$this->assertStringNotContainsString( 'Turn on review by another agent</button>', $this->page( '/p/WW/?view=all' ) );
		wp_set_current_user( $this->omar );
		$this->assertStringContainsString( 'Turn on review by another agent</button>', $this->page( '/p/WW/?view=all' ), "The site's owner too." );
	}

	public function test_the_story_page_has_the_facts_and_the_timeline() {
		Entries::comment( new Actor( $this->omar, 'bt dev 2' ), 'MW3-1', 'Seen on c3m4 too: https://example.org/log' );
		$html = $this->page( '/s/MW3-1/' );
		$this->assertStringContainsString( 'It stops on c3m2.', $html );
		$this->assertStringContainsString( 'bt dev 2', $html );
		$this->assertStringContainsString( '<a href="https://example.org/log"', $html, 'Addresses in text should be links.' );
		$this->assertStringContainsString( '<th>Added by</th><td>battletech lead', $html );
	}

	public function test_the_story_page_shows_what_we_know_first_with_its_versions() {
		$this->assertStringContainsString( 'Nothing written yet.', $this->page( '/s/MW3-1/' ) );
		$dev = new Actor( $this->omar, 'bt dev 2' );
		\Dispatch\Service\Knowledge::update( $dev, 'MW3-1', 'The AI timer is never reset after a reload.' );
		\Dispatch\Service\Knowledge::update( $dev, 'MW3-1', 'The AI timer is reset only in new_game, not after a reload.', 'Found where it is reset.' );
		$html = $this->page( '/s/MW3-1/' );
		$this->assertLessThan( strpos( $html, 'What it is' ), strpos( $html, 'What we know' ), 'It comes before the body.' );
		$this->assertStringContainsString( 'version 2, bt dev 2', $html );
		$this->assertStringContainsString( 'Found where it is reset.', $html );
		$this->assertStringContainsString( 'reset only in new_game', $html );
		$this->assertStringContainsString( '1 earlier version', $html );
		$this->assertStringContainsString( 'never reset after a reload', $html, 'The older version is kept on the page.' );
		$this->assertStringContainsString( 'data-tool="edit_story"', $html );
		$this->assertMatchesRegularExpression( '/<form data-tool="edit_story"[^>]*>\s*<label>What we know <textarea name="known"/', $html, 'What we know is saved as known, never over the body.' );
	}

	public function test_the_notes_page_marks_a_replaced_decision_and_links_both_ways() {
		$lead = new Actor( $this->omar, 'battletech lead' );
		$old  = \Dispatch\Service\Notes::add( $lead, 'MW3', 'Tabs for indents', 'Use tabs.', 'decision' );
		$new  = \Dispatch\Service\Notes::add( $lead, 'MW3', 'Spaces for indents', 'Use spaces.', 'decision', null, $old['id'] );
		$html = $this->page( '/p/MW3/notes/' );
		$this->assertStringContainsString( 'class="panel note replaced" id="note-' . $old['id'] . '"', $html, 'The old one stays on the page, marked.' );
		$this->assertStringContainsString( 'Replaced by <a href="#note-' . $new['id'] . '">', $html );
		$this->assertStringContainsString( 'Replaces <a href="#note-' . $old['id'] . '">', $html );
	}

	public function test_measured_tokens_read_plainly_and_unmeasured_work_says_so() {
		$s = array( 'tokens' => null, 'working_minutes' => null, 'untimed' => false );
		$this->assertNull( \DispatchTheme\tokens( $s ), 'Before work starts there is nothing to say.' );
		$this->assertSame( 'not measured', \DispatchTheme\tokens( array( 'working_minutes' => 30 ) + $s ) );
		$t = array( 'input' => 812, 'output' => 45210, 'cache_read' => 12345678, 'cache_write' => 230000, 'stretches' => 2, 'models' => array( 'claude-opus-5-5' ), 'uncertain' => true );
		$this->assertSame( '45k output, 812 input, 230k cache written, 12.3M cache read (2 stretches, claude-opus-5-5), uncertain', \DispatchTheme\tokens( array( 'tokens' => $t, 'working_minutes' => 30 ) + $s ) );
	}

	public function test_dispatch_s_share_and_cost_read_plainly() {
		$this->assertNull( \DispatchTheme\dispatch_share( array( 'tokens' => null ) ) );
		$this->assertNull( \DispatchTheme\dispatch_share( array( 'tokens' => array( 'dispatch' => null ) ) ) );
		$this->assertSame( 'about 4,321 tokens (estimated from the transcript)', \DispatchTheme\dispatch_share( array( 'tokens' => array( 'dispatch' => 4321 ) ) ) );
		$this->assertNull( \DispatchTheme\dispatch_cost( null ) );
		$c = array( 'per_stretch' => 6200, 'per_story' => 8100, 'budget' => 5000, 'over_budget' => true, 'stretches' => 1200, 'stretches_over_budget' => 7, 'stories' => 9, 'estimate' => true );
		$this->assertSame( 'Dispatch costs about 6,200 tokens a stretch (budget 5,000; 7 over it) and 8,100 a story, over 1,200 stretches and 9 stories.', \DispatchTheme\dispatch_cost( $c ) );
		$c = array( 'stretches' => 1, 'stretches_over_budget' => 0, 'stories' => 1, 'per_stretch' => 900, 'per_story' => 900 ) + $c;
		$this->assertSame( 'Dispatch costs about 900 tokens a stretch (budget 5,000) and 900 a story, over 1 stretch and 1 story.', \DispatchTheme\dispatch_cost( $c ) );
	}

	public function test_the_story_page_and_the_board_show_what_dispatch_cost() {
		$dev = new Actor( $this->omar, 'bt dev 1' );
		Estimates::triage( $dev, 'MW3-2', 'task', 'b', '3', 'high', 'Small.', 'MW3-0' );
		Workflow::check_out( $dev, 'MW3-2' );
		Workflow::check_in( $dev, 'MW3-2', 'pause', 'n' );
		\Dispatch\Service\Tokens::record( $dev, 'MW3-2', array( 'input' => 1, 'output' => 1, 'cache_read' => 1, 'cache_write' => 1 ), '', false, 2500, 's1' );
		$this->assertStringContainsString( "<th>Dispatch&#039;s share</th><td>about 2,500 tokens", $this->page( '/s/MW3-2/' ) );
		$this->assertStringContainsString( 'Dispatch costs about 2,500 tokens a stretch (budget 5,000) and 2,500 a story, over 1 stretch and 1 story.', $this->page( '/p/mw3/' ) );
	}

	public function test_the_story_and_calibration_pages_show_reviews_beside_the_dev_s_work() {
		$dev    = new Actor( $this->omar, 'bt dev 1' );
		$lead   = new Actor( $this->omar, 'battletech lead' );
		Estimates::triage( $lead, 'MW3-2', 'task', 'b', '2', 'high', 'Small.', 'MW3-0' );
		Workflow::check_out( $dev, 'MW3-2' );
		Workflow::check_in( $dev, 'MW3-2', 'done', 'Built.' );
		\Dispatch\Service\Tokens::record( $dev, 'MW3-2', array( 'input' => 1000, 'output' => 1, 'cache_read' => 1, 'cache_write' => 1 ) );
		$this->assertStringNotContainsString( '<th>Reviews</th>', $this->page( '/s/MW3-2/' ), 'No review: no line.' );
		\Dispatch\Service\Reviews::open( $lead, 'MW3-2' );
		Workflow::check_in( $lead, 'MW3-2', 'review', 'Fine.' );
		\Dispatch\Service\Tokens::record( $lead, 'MW3-2', array( 'input' => 2000, 'output' => 1, 'cache_read' => 1, 'cache_write' => 1 ), '', false, null, '', null, true );
		Workflow::move( $lead, 'MW3-2', 'done', 'Checked.' );
		$page = $this->page( '/s/MW3-2/' );
		$this->assertStringContainsString( '<th>Reviews</th><td>1 review, ', $page );
		$this->assertStringContainsString( 'tokens: 1 output, 2k input', $page );
		$this->assertStringContainsString( '<th>Dev and review</th><td>', $page );
		$this->assertStringContainsString( '3,006 tokens in all', $page );
		$this->assertStringNotContainsString( '<th>Tests</th>', $page, 'No test runs measured: no line.' );
		$cal = $this->page( '/p/mw3/calibration/' );
		$this->assertStringContainsString( 'No finished story has measured test runs yet.', $cal );
		\Dispatch\Service\TestRuns::record( $lead, \Dispatch\Service\Stories::row( $lead, 'MW3-2' ), 1, 'review', array( array( 'command' => 'bin/test <b>', 'seconds' => 120, 'whole' => true, 'passed' => true ) ) );
		$this->assertStringContainsString( '<th>Tests</th><td>1 run, 2m (dev 0, 0m; review 1, 2m); whole suite passed ', $this->page( '/s/MW3-2/' ) );
		$cal = $this->page( '/p/mw3/calibration/' );
		$this->assertStringContainsString( '<h2>Test time</h2>', $cal );
		$this->assertStringContainsString( '<td>0 / 1</td>', $cal );
		$this->assertStringContainsString( 'Reviews beside the work', $cal );
		$this->assertStringContainsString( '<td>task</td>', $cal );
		$this->assertStringContainsString( '<td>1 of 1</td>', $cal );
	}

	public function test_a_missing_story_or_project_says_so_in_plain_words() {
		$d = DispatchTheme\screen( 'story', array( 'key' => 'MW3-99' ) );
		$this->assertSame( array( 'error', 404 ), array( $d['view'], $d['status'] ) );
		$this->assertStringContainsString( 'MW3-99', $d['message'] );
		$this->assertStringContainsString( 'There&#039;s no project NOPE', $this->page( '/p/NOPE/' ) );
	}

	public function test_quick_add_puts_one_line_in_the_inbox_as_web() {
		$r = DispatchTheme\quick_add( 'MW3', array( '_wpnonce' => wp_create_nonce( 'dispatch_add_MW3' ), 'title' => 'Radar flickers', 'type' => 'bug' ) );
		$this->assertSame( array( 'added' => 'MW3-4' ), $r );
		$s = Stories::get( new Actor( $this->omar, 'x' ), 'MW3-4' );
		$this->assertSame( array( 'inbox', 'bug', 'web' ), array( $s['status'], $s['type'], $s['created_by']['agent'] ) );

		$this->assertArrayHasKey( 'error', DispatchTheme\quick_add( 'MW3', array( '_wpnonce' => 'forged', 'title' => 'x' ) ) );
		$this->assertArrayHasKey( 'error', DispatchTheme\quick_add( 'MW3', array( '_wpnonce' => wp_create_nonce( 'dispatch_add_MW3' ), 'title' => '  ' ) ) );
		$this->assertCount( 5, Stories::list( new Actor( $this->omar, 'x' ), 'MW3' ), 'A refused add left a story behind.' ); // MW3-0, the standing epic, and four
	}

	public function test_the_projects_page_lists_projects_with_counts() {
		$html = $this->page( '/' );
		$this->assertStringContainsString( 'MechWarrior 3', $html );
		$this->assertStringContainsString( 'Inbox <b>3</b>', $html );
	}

	/** A call from the screens: the abilities' REST route, as the logged-in person. */
	private function rest( string $tool, array $input, string $method = 'POST' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wp-abilities/v1/abilities/dispatch/' . str_replace( '_', '-', $tool ) . '/run' );
		if ( 'GET' === $method ) {
			$request->set_query_params( array( 'input' => $input ) );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( wp_json_encode( array( 'input' => $input ) ) );
		}
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_screens_change_things_through_the_abilities_as_web() {
		$r = $this->rest( 'triage', array( 'key' => 'MW3-2', 'type' => 'story', 'body' => 'Done when saves load.', 'points' => '5', 'confidence' => 'medium', 'reason' => 'Two formats.', 'epic' => 'MW3-0' ) );
		$this->assertSame( 200, $r->get_status(), wp_json_encode( $r->get_data() ) );
		$this->assertSame( 200, $this->rest( 'check_out', array( 'key' => 'MW3-2' ) )->get_status() );
		$s = Stories::get( new Actor( $this->omar, 'x' ), 'MW3-2' );
		$this->assertSame( array( 'active', 'web' ), array( $s['status'], $s['claim']['agent'] ) );

		$refused = $this->rest( 'move', array( 'key' => 'MW3-2', 'to' => 'review' ) );
		$this->assertSame( 409, $refused->get_status() );
		$this->assertStringContainsString( 'Log your work on MW3-2 first', $refused->get_data()['message'] );

		$story = $this->rest( 'get_story', array( 'key' => 'MW3-1' ), 'GET' );
		$this->assertSame( 'It stops on c3m2.', $story->get_data()['body'] );
	}

	public function test_a_visitor_cannot_use_the_screens_calls() {
		wp_set_current_user( 0 );
		$this->assertContains( $this->rest( 'add_story', array( 'project' => 'MW3', 'title' => 'x' ) )->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertContains( $this->rest( 'add_story', array( 'project' => 'MW3', 'title' => 'x' ) )->get_status(), array( 401, 403 ) );
		$this->assertCount( 4, Stories::list( new Actor( $this->omar, 'x' ), 'MW3' ) ); // MW3-0, the standing epic, and three
	}

	public function test_the_board_is_ready_for_drag_and_drop() {
		$html = $this->page( '/p/MW3/?view=all' );
		$this->assertStringContainsString( 'data-project="MW3"', $html );
		$this->assertStringContainsString( 'draggable="true" data-key="MW3-1" data-status="inbox"', $html );
		$this->assertStringContainsString( 'data-status="wontdo"', $html );
		$this->assertStringContainsString( '<dialog id="move-dialog">', $html );
	}

	public function test_the_script_gets_the_rest_address_a_nonce_and_whether_you_own() {
		DispatchTheme\assets();
		$this->assertTrue( wp_script_is( 'dispatch', 'enqueued' ) );
		$config = implode( '', wp_scripts()->get_data( 'dispatch', 'before' ) );
		$this->assertStringContainsString( '"isOwner":true', $config );
		$this->assertStringContainsString( wp_create_nonce( 'wp_rest' ), $config );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_member' ) ) );
		$this->assertFalse( DispatchTheme\script_config()['isOwner'], 'A member was offered the override.' );
	}

	/** Every form that posts to a tool names only that tool's inputs, so a renamed input can't be left behind. */
	public function test_each_tool_form_sends_only_its_tool_s_inputs() {
		\Dispatch\Service\Questions::ask( $this->member( 'bt lead' ), 'MW3-1', 'Which format?' );
		$checked = 0;
		foreach ( array( '/s/MW3-1/', '/p/MW3/notes/', '/p/MW3/docs/', '/p/MW3/questions/', '/p/mw3/' ) as $path ) {
			preg_match_all( '/<form data-tool="([a-z_]+)"(.*?)<\/form>/s', $this->page( $path ), $forms, PREG_SET_ORDER );
			foreach ( $forms as [ , $tool, $html ] ) {
				$inputs = \Dispatch\Abilities::tools()[ $tool ]['input'] ?? \Dispatch\Abilities::hook_tools()[ $tool ]['input'] ?? null;
				$this->assertNotNull( $inputs, "$path posts to $tool, which isn't a tool." );
				preg_match_all( '/\bname="([a-z_]+)"/', $html, $names );
				foreach ( $names[1] as $name ) {
					$this->assertArrayHasKey( $name, $inputs, "$path's $tool form sends $name, which $tool doesn't take." );
				}
				++$checked;
			}
		}
		$this->assertGreaterThanOrEqual( 6, $checked );
	}

	public function test_new_project_is_for_anyone_who_writes_and_pages_offer_their_forms() {
		$this->assertStringContainsString( 'name="dispatch_form" value="new_project"', $this->page( '/' ) );
		$this->assertStringContainsString( 'data-tool="triage"', $this->page( '/s/MW3-1/' ) );
		$this->assertStringContainsString( 'data-tool="comment"', $this->page( '/s/MW3-1/' ) );
		$this->assertStringContainsString( 'data-tool="add_note"', $this->page( '/p/MW3/notes/' ) );
		$this->assertStringContainsString( 'data-tool="update_doc"', $this->page( '/p/MW3/docs/' ) );
		\Dispatch\Service\Questions::ask( $this->member( 'bt lead' ), 'MW3-1', 'Which <save> format?' );
		$q = $this->page( '/p/MW3/questions/' );
		$this->assertStringContainsString( 'data-tool="answer_question"', $q );
		$this->assertStringContainsString( 'Which &lt;save&gt; format?', $q );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_member' ) ) );
		$this->assertStringContainsString( 'name="dispatch_form" value="new_project"', $this->page( '/' ), 'A Dispatch user makes projects too (DSP-85).' );
		$this->assertStringNotContainsString( 'data-tool="answer_question"', $this->page( '/p/MW3/questions/' ), 'Only the owner answers.' );
	}

	public function test_the_board_says_who_reviews_and_only_the_owner_can_change_it() {
		$html = $this->page( '/p/MW3/' );
		$this->assertStringContainsString( 'Agents close their own work: those stories are marked self-reviewed.', $html, 'A new project.' );
		$this->assertStringContainsString( 'data-tool="update_project"', $html );
		$this->assertStringContainsString( esc_attr( wp_json_encode( array( 'project' => 'MW3', 'review' => true ) ) ), $html );
		$this->assertStringContainsString( 'Turn on review by another agent', $html );

		Projects::update( new Actor( $this->omar, 'battletech lead' ), 'MW3', array( 'review' => true ) );
		$html = $this->page( '/p/MW3/' );
		$this->assertStringContainsString( 'Review by another agent is on', $html );
		$this->assertStringContainsString( esc_attr( wp_json_encode( array( 'project' => 'MW3', 'review' => false ) ) ), $html );
		$this->assertStringContainsString( 'Let agents close their own work', $html );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_member' ) ) );
		$html = $this->page( '/p/MW3/' );
		$this->assertStringContainsString( 'Review by another agent is on', $html );
		$this->assertStringNotContainsString( 'data-tool="update_project"', $html, 'Only the owner changes who reviews.' );
	}

	public function test_a_self_reviewed_story_is_marked_on_its_page_and_its_card() {
		$solo = new Actor( $this->omar, 'solo' );
		Projects::update( $solo, 'MW3', array( 'one_agent' => true ) );
		Estimates::triage( $solo, 'MW3-2', 'task', 'Done when saves load.', '2', 'high', 'Small.', 'MW3-0' );
		Workflow::check_out( $solo, 'MW3-2' );
		Entries::log_work( $solo, 'MW3-2', 'Did it.' );
		Workflow::move( $solo, 'MW3-2', 'review' );
		$this->assertStringNotContainsString( 'self-reviewed', $this->page( '/s/MW3-2/' ) );
		Workflow::move( $solo, 'MW3-2', 'done', 'Loaded three saves.' );

		$html = $this->page( '/s/MW3-2/' );
		$this->assertStringContainsString( 'class="flag selfreviewed"', $html );
		$this->assertStringContainsString( '<th>Reviewed</th><td>Self-reviewed: closed by the agent that did it', $html );
		$this->assertStringContainsString( 'class="flag selfreviewed"', $this->page( '/p/MW3/?view=all' ), 'The card on the board has no mark.' );
		$this->assertStringNotContainsString( 'selfreviewed', $this->page( '/s/MW3-1/' ), 'A story nobody self-reviewed is marked.' );
	}

	public function test_a_story_page_offers_the_moves_that_exist_from_its_status() {
		$this->assertSame( array( array( 'move', 'blocked' ), array( 'move', 'wontdo' ) ), array_map( fn( $m ) => array_slice( $m, 0, 2 ), DispatchTheme\moves_from( array( 'status' => 'inbox' ) ) ) );
		$this->assertSame( array( 'check_out', 'active' ), array_slice( DispatchTheme\moves_from( array( 'status' => 'ready', 'type' => 'story' ) )[0], 0, 2 ) );
		$active = DispatchTheme\moves_from( array( 'status' => 'active', 'type' => 'story' ) );
		$this->assertSame( array( array( 'how' => 'done' ), array( 'how' => 'pause' ), array( 'how' => 'hand_back' ) ), array_column( array_slice( $active, 0, 3 ), 3 ) );
		$this->assertNotContains( 'review', array_column( array_filter( $active, fn( $m ) => 'move' === $m[0] ), 1 ), 'Active to Review is check in, not a move.' );
		$this->assertSame( array(), array_values( array_filter( DispatchTheme\moves_from( array( 'status' => 'ready', 'type' => 'epic' ) ), fn( $m ) => 'check_out' === $m[0] ) ), 'An epic offers no check out.' );
	}

	public function test_phones_get_status_tabs_an_add_button_and_the_open_question_count() {
		$lead = new Actor( $this->omar, 'battletech lead' );
		Estimates::triage( $lead, 'MW3-2', 'task', 'Done when done.', '2', 'high', 'Small.', 'MW3-0' );
		$q1 = \Dispatch\Service\Questions::ask( $lead, 'MW3-1', 'Ship it?' );
		$q2 = \Dispatch\Service\Questions::ask( $lead, 'MW3-2', 'And this?' );
		$html = $this->page( '/p/MW3/?view=all' );
		$this->assertMatchesRegularExpression( '#<button type="button" data-status="inbox">Inbox <b>2</b></button>#', $html );
		$this->assertMatchesRegularExpression( '#<button type="button" data-status="ready">Ready <b>1</b></button>#', $html ); // MW3-2; MW3-0, the standing epic, isn't a story
		$this->assertStringContainsString( 'class="fab button" href="#qa-title"', $html );
		$this->assertStringContainsString( 'id="qa-title"', $html );
		// The open questions are counted on the board's Needs you row, not the top menu (DSP-192).
		$this->assertMatchesRegularExpression( '#data-need="questions"[^>]*>\s*<span class="n">2</span>#', $html );
		$this->assertStringNotContainsString( 'class="badge"', $html );
		\Dispatch\Service\Questions::answer( new Actor( $this->omar, 'web' ), $q1['id'], 'Yes.' );
		\Dispatch\Service\Questions::answer( new Actor( $this->omar, 'web' ), $q2['id'], 'Yes.' );
		$this->assertMatchesRegularExpression( '#data-need="questions"[^>]*>\s*<span class="n">0</span>#', $this->page( '/p/MW3/' ), 'None once nothing is open.' );
	}

	public function test_the_board_counts_stories_only_and_paused_apart() {
		$lead = new Actor( $this->omar, 'battletech lead' );
		$dev  = new Actor( $this->omar, 'bt dev 1' );
		Estimates::triage( $lead, 'MW3-2', 'task', 'Done when done.', '2', 'high', 'Small.', 'MW3-0' );
		Estimates::triage( $lead, 'MW3-1', 'task', 'Done when done.', '2', 'high', 'Small.', 'MW3-0' );
		Workflow::check_out( $dev, 'MW3-1' );
		Workflow::check_in( $dev, 'MW3-1', 'pause', 'Back tomorrow.' );
		$head = $this->page( '/p/MW3/' );
		$this->assertMatchesRegularExpression( '#<span class="count">Ready <b>1</b></span>#', $head, 'MW3-2 only: not the standing epic.' );
		$this->assertMatchesRegularExpression( '#<span class="count">Active <b>0</b></span>#', $head, 'Paused is not Active.' );
		$this->assertMatchesRegularExpression( '#<span class="count">Paused <b>1</b></span>#', $head );
		$flat = $this->page( '/p/MW3/?view=all' );
		$this->assertMatchesRegularExpression( '#data-status="ready">Ready <b>1</b></button>#', $flat );
		$this->assertMatchesRegularExpression( '#data-status="active">Active <b>0 \+ 1 paused</b></button>#', $flat );
		Workflow::check_out( $dev, 'MW3-1' );
		$head = $this->page( '/p/MW3/?view=epics' ); // the board remembers the last view asked for
		$this->assertMatchesRegularExpression( '#<span class="count">Active <b>1</b></span>#', $head );
		$this->assertStringNotContainsString( 'Paused <b>', $head, 'No Paused count when nothing is paused.' );
	}

	public function test_a_long_timeline_opens_on_the_latest_entries() {
		$this->assertStringNotContainsString( 'class="earlier"', $this->page( '/s/MW3-1/' ) );
		for ( $i = 1; $i <= 10; $i++ ) {
			Entries::comment( new Actor( $this->omar, 'bt dev 1' ), 'MW3-1', "Comment number $i." );
		}
		$html = $this->page( '/s/MW3-1/' );
		$this->assertStringContainsString( '<summary>4 earlier entries</summary>', $html );
		$this->assertLessThan( strpos( $html, 'Comment number 5.' ), strpos( $html, '</details>' ), 'The latest six follow the tucked-away ones.' );
		$this->assertGreaterThan( strpos( $html, '<summary>4 earlier' ), strpos( $html, 'Comment number 4.' ) );
	}

	/** DSP-48: a story under an epic says so, with the epic's title, on its card and its page. */
	public function test_a_card_and_a_story_page_show_the_epic_it_is_part_of() {
		$lead = new Actor( $this->omar, 'battletech lead' );
		Stories::add( $lead, 'MW3', 'Live <updates>', '', 'epic' );   // MW3-4
		Stories::set_parent( $lead, 'MW3-2', 'MW3-4' );
		$epic = home_url( '/s/MW3-4/' );

		$board = $this->page( '/p/MW3/?view=all' );
		$this->assertMatchesRegularExpression( '#data-key="MW3-2".*?Part of: <span class="epiclink" data-href="' . preg_quote( $epic, '#' ) . '"[^>]*>Live &lt;updates&gt;</span>.*?</a>#s', $board, 'The card does not name its epic.' );
		$this->assertDoesNotMatchRegularExpression( '#data-key="MW3-1"[^<]*>(?:(?!</a>).)*Part of:#s', $board, 'A story with no epic says it is part of one.' );

		$page = $this->page( '/s/MW3-2/' );
		$this->assertStringContainsString( 'Part of: <a href="' . $epic . '">Live &lt;updates&gt;</a>', $page, 'The story page does not link its epic.' );
		$this->assertStringNotContainsString( 'Part of:', $this->page( '/s/MW3-1/' ) );
	}
}
