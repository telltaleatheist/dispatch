<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Roles;
use Dispatch\Service\Briefing;
use Dispatch\Service\Docs;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Questions;
use Dispatch\Service\Search;
use Dispatch\Service\Stories;
use Dispatch\Service\Updates;
use Dispatch\Service\Workflow;
use Dispatch\Stream;

/**
 * Private projects (DSP-59): a private project is seen only by its members and the owner, through every tool, page,
 * search and feed; a shared one by everyone. Members make projects (private to them by default) and share them. A
 * new Dispatch user gets one private project of their own to start in, once.
 */
class Test_Private_Projects extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $ann;
	private Actor $bea;
	private int $question;
	private int $note;

	public function set_up() {
		parent::set_up();
		add_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$this->omar = $this->owner( 'web' );
		$this->ann  = $this->member( 'ann agent' );
		$this->bea  = $this->member( 'bea agent' );

		Projects::create( $this->omar, 'SH', 'Shared work' );
		$s = Stories::add( $this->omar, 'SH', 'Paint the shared fence' );
		Estimates::triage( $this->omar, $s['key'], 'task', 'Done when painted.', '2', 'high', 'Small.', 'SH-0' );

		// Ann's own project, with something in every place a leak could come from.
		Projects::create( $this->ann, 'ANN', "Ann's garden" );
		$s = Stories::add( $this->ann, 'ANN', 'Plant the secret roses' );
		Estimates::triage( $this->ann, $s['key'], 'task', 'Done when the roses are planted.', '3', 'high', 'Small.', 'ANN-0' );
		Entries::comment( $this->ann, 'ANN-1', 'Roses by the gate.' );
		Docs::update( $this->ann, 'ANN', 'vision', 'A garden of secret roses.' );
		$this->note     = Notes::add( $this->ann, 'ANN', 'Rose supplier', 'The secret roses come from the market.', 'roses', 'ANN-1' )['id'];
		Notes::add( $this->ann, 'ANN', 'Roses, not tulips', 'Ann decided on secret roses.', array( Notes::DECISION ), 'ANN-1' );
		$this->question = Questions::ask( $this->ann, 'ANN-1', 'Red secret roses or white?' )['id'];
	}

	public function tear_down() {
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		Stream::release_slot();
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Runs $fn, expecting the not-found an unknown project gets: "There's no project KEY." and then only the keys the
	 * caller can see, so the private project's key appears only where the caller named it.
	 */
	private function hidden( callable $fn, string $what, string $key = 'ANN' ): void {
		$e = $this->refused( 'not_found', $fn );
		$this->assertStringStartsWith( "There's no project $key.", $e->getMessage(), "$what got another refusal." );
		$this->assertStringNotContainsString( $key, substr( $e->getMessage(), strlen( "There's no project $key." ) ), "$what names the private project." );
	}

	public function test_a_member_does_not_see_another_members_private_project_in_the_list_or_by_its_key() {
		$this->assertSame( array( 'SH' ), array_column( Projects::list( $this->bea ), 'key' ) );
		$this->assertSame( array( 'ANN', 'SH' ), array_column( Projects::list( $this->ann ), 'key' ) );
		$this->assertSame( array( 'ANN', 'SH' ), array_column( Projects::list( $this->omar, true ), 'key' ), 'The owner sees everything (DSP-116: with all; Ann\'s private project is apart by default).' );
		$this->assertSame( array( 'SH' ), array_column( Projects::list( $this->omar ), 'key' ) );

		// The refusal is the one a key that doesn't exist gets, and lists only what Bea can see.
		$unknown = $this->refused( 'not_found', fn() => Projects::get( $this->bea, 'ZZZ' ) )->getMessage();
		$private = $this->refused( 'not_found', fn() => Projects::get( $this->bea, 'ANN' ) )->getMessage();
		$this->assertSame( str_replace( 'ZZZ', 'ANN', $unknown ), $private );
		$this->assertSame( "There's no project ANN. Projects: SH.", $private );
	}

	public function test_every_tool_refuses_the_private_project_to_another_member() {
		$bea = $this->bea;
		$this->hidden( fn() => Briefing::get( $bea, 'ANN' ), 'get_briefing' );
		$this->hidden( fn() => Stories::list( $bea, 'ANN' ), 'list_stories' );
		$this->hidden( fn() => Stories::get( $bea, 'ANN-1' ), 'get_story' );
		$this->hidden( fn() => Stories::get( $bea, 'ANN-0' ), 'get_story on the standing epic' );
		$this->hidden( fn() => Search::run( $bea, 'ANN', 'secret roses' ), 'search' );
		$this->hidden( fn() => Updates::get( $bea, 'ANN' ), 'get_updates' );
		$this->hidden( fn() => Updates::get( $bea, 'SH', null, array(), null, 'ANN-1' ), 'get_updates with a story key' );
		$this->hidden( fn() => Questions::list( $bea, 'ANN' ), 'list_questions' );
		$this->hidden( fn() => Questions::list( $bea, 'SH', 'all', 'ANN-1' ), 'list_questions with a story key' );
		$this->refused( 'not_found', fn() => Questions::get( $bea, $this->question ) );
		$this->hidden( fn() => Docs::list( $bea, 'ANN' ), 'docs' );
		$this->hidden( fn() => Docs::get( $bea, 'ANN', 'vision' ), 'get_doc' );
		$this->hidden( fn() => Notes::recent( $bea, 'ANN' ), 'notes' );
		$this->refused( 'not_found', fn() => Notes::get( $bea, $this->note ) );
		$this->hidden( fn() => Queue::queue( $bea, 'ANN' ), 'get_queue' );
		$this->hidden( fn() => \Dispatch\Service\Team::get( $bea, 'ANN' ), 'get_team' );
		// Nor can she write there, or hang her own note on its story.
		$this->hidden( fn() => Entries::comment( $bea, 'ANN-1', 'Hello?' ), 'comment' );
		$this->hidden( fn() => Workflow::check_out( $bea, 'ANN-1' ), 'check_out' );
		$this->hidden( fn() => Queue::check_out_next( $bea, 'ANN' ), 'check_out_next' );
		$this->hidden( fn() => Stories::add( $bea, 'ANN', 'Sneak in' ), 'add_story' );
		$this->hidden( fn() => Notes::add( $bea, 'SH', 'About roses', 'x', '', 'ANN-1' ), 'add_note on its story' );
		$this->hidden( fn() => Projects::update( $bea, 'ANN', array( 'description' => 'Mine now.' ) ), 'update_project' );

		// Searching what she can see finds nothing of Ann's.
		$this->assertSame( array(), Search::run( $bea, 'SH', 'secret roses' ) );
	}

	public function test_the_owner_and_the_member_see_everything_in_the_private_project() {
		foreach ( array( $this->omar, $this->ann ) as $who ) {
			$b = Briefing::get( $who, 'ANN' );
			$this->assertSame( 'A garden of secret roses.', $b['vision']['body'] );
			$this->assertSame( 'Roses, not tulips', $b['decisions'][0]['title'] );
			$this->assertSame( 'Plant the secret roses', Stories::get( $who, 'ANN-1' )['title'] );
			$this->assertNotEmpty( Search::run( $who, 'ANN', 'secret roses' ) );
			$this->assertNotEmpty( Updates::get( $who, 'ANN' )['events'] );
			$this->assertSame( 'Red secret roses or white?', Questions::get( $who, $this->question )['question'] );
			$this->assertSame( 'Rose supplier', Notes::get( $who, $this->note )['title'] );
		}
	}

	public function test_a_shared_project_is_seen_by_every_member() {
		foreach ( array( $this->ann, $this->bea, $this->omar ) as $who ) {
			$this->assertSame( 'Paint the shared fence', Stories::get( $who, 'SH-1' )['title'] );
			$this->assertFalse( Projects::get( $who, 'SH' )['private'] );
		}
	}

	public function test_the_stream_refuses_the_private_project() {
		$clock = 0.0;
		$q     = function ( Actor $who ) use ( &$clock ) {
			return Stream::run( $who, array( 'project' => 'ANN' ), 0, fn( $f ) => null, fn( $s ) => null, function () use ( &$clock ) {
				return $clock += 30; // each look at the clock is 30 seconds on, so the hold ends at once
			} );
		};
		$this->hidden( fn() => $q( $this->bea ), 'the stream' );
		$this->assertGreaterThan( 0, $q( $this->ann ) );

		wp_set_current_user( $this->bea->user_id );
		$request = new WP_REST_Request( 'GET', '/dispatch/v1/stream' );
		$request->set_query_params( array( 'project' => 'ANN' ) );
		$r = rest_get_server()->dispatch( $request );
		$this->assertSame( 404, $r->get_status() );
		$this->assertStringStartsWith( "There's no project ANN.", $r->get_data()['message'] );
	}

	public function test_the_list_projects_tool_shows_a_member_only_what_they_see() {
		wp_set_current_user( $this->bea->user_id );
		$request = new WP_REST_Request( 'GET', '/wp-abilities/v1/abilities/dispatch/list-projects/run' );
		$request->set_header( 'X-Dispatch-Agent', 'bea agent' );
		$r = rest_get_server()->dispatch( $request );
		$this->assertSame( 200, $r->get_status(), wp_json_encode( $r->get_data() ) );
		$this->assertSame( array( 'SH' ), array_column( $r->get_data()['projects'], 'key' ) );
	}

	public function test_the_pages_do_not_show_the_private_project_to_another_member() {
		wp_set_current_user( $this->bea->user_id );
		$screens = array(
			'board'          => array( 'board', array( 'project' => 'ANN', 'view' => '' ) ),
			'flat board'     => array( 'board', array( 'project' => 'ANN', 'view' => 'all' ) ),
			'epic board'     => array( 'epic', array( 'project' => 'ANN', 'slug' => '0' ) ),
			'loose stories'  => array( 'epic', array( 'project' => 'ANN', 'slug' => 'none' ) ),
			'story page'     => array( 'story', array( 'key' => 'ANN-1' ) ),
			'docs'           => array( 'docs', array( 'project' => 'ANN' ) ),
			'doc'            => array( 'doc', array( 'project' => 'ANN', 'slug' => 'vision' ) ),
			'notes'          => array( 'notes', array( 'project' => 'ANN' ) ),
			'questions'      => array( 'questions', array( 'project' => 'ANN' ) ),
		);
		foreach ( $screens as $what => [ $view, $args ] ) {
			$d = DispatchTheme\screen( $view, $args );
			$this->assertSame( array( 'error', 404 ), array( $d['view'], $d['status'] ?? null ), "The $what page showed Bea Ann's project." );
			$this->assertStringNotContainsString( 'roses', wp_json_encode( $d ) );
		}
		$projects = DispatchTheme\screen( 'projects', array() );
		$this->assertSame( array( 'SH' ), array_column( $projects['projects'], 'key' ) );

		// The same pages open for Ann and for the owner.
		foreach ( array( $this->ann->user_id, $this->omar->user_id ) as $who ) {
			wp_set_current_user( $who );
			foreach ( $screens as $what => [ $view, $args ] ) {
				$this->assertNotSame( 'error', DispatchTheme\screen( $view, $args )['view'], "The $what page didn't open for someone who can see it." );
			}
		}
	}

	public function test_a_member_makes_a_project_that_is_private_to_them_and_the_owner_makes_shared_ones() {
		$p = Projects::get( $this->ann, 'ANN' );
		$this->assertTrue( $p['private'] );
		$this->assertSame( array( Stories::user_name( $this->ann->user_id ) ), $p['members'] );
		$this->assertSame( 'ANN-0', $p['standing_epic'] );
		$this->assertFalse( Projects::get( $this->omar, 'SH' )['private'] );

		$this->assertTrue( Projects::create( $this->omar, 'OWN', 'The owner, privately', '', true )['private'] );
		$this->hidden( fn() => Projects::get( $this->ann, 'OWN' ), 'a private project of the owner', 'OWN' );
		$this->assertFalse( Projects::create( $this->bea, 'BEA', 'Bea, in the open', '', false )['private'] );
		$this->assertSame( 'BEA', Projects::get( $this->ann, 'BEA' )['key'] );

		// A subscriber still can't.
		$sub = new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' );
		$this->refused( 'forbidden', fn() => Projects::create( $sub, 'SUB', 'Nope' ) );
	}

	public function test_sharing_adds_a_member_who_then_sees_it_and_taking_them_off_hides_it_again() {
		$bea = get_userdata( $this->bea->user_id );
		$p   = Projects::share( $this->ann, 'ANN', $bea->user_login );
		$this->assertContains( $bea->display_name, $p['members'] );
		$this->assertSame( array( 'ANN', 'SH' ), array_column( Projects::list( $this->bea ), 'key' ) );
		$this->assertSame( 'Plant the secret roses', Stories::get( $this->bea, 'ANN-1' )['title'] );
		$this->assertNotEmpty( Search::run( $this->bea, 'ANN', 'secret roses' ) );

		// Bea sees it now, but it's Ann's to share; the owner may too.
		$cat = $this->member( 'cat agent' );
		$this->refused( 'forbidden', fn() => Projects::share( $this->bea, 'ANN', get_userdata( $cat->user_id )->user_email ) );
		Projects::share( $this->omar, 'ANN', get_userdata( $cat->user_id )->user_email );
		$this->assertSame( 'ANN', Projects::get( $cat, 'ANN' )['key'] );

		Projects::share( $this->ann, 'ANN', $bea->user_login, true );
		$this->hidden( fn() => Stories::get( $this->bea, 'ANN-1' ), 'get_story after unsharing' );
		$this->refused( 'invalid', fn() => Projects::share( $this->omar, 'ANN', get_userdata( $this->ann->user_id )->user_login, true ) );
		$this->refused( 'not_found', fn() => Projects::share( $this->ann, 'ANN', 'nobody-by-that-name' ) );
	}

	public function test_its_maker_can_make_a_private_project_shared_and_back() {
		$this->refused( 'forbidden', fn() => Projects::update( $this->bea, 'SH', array( 'private' => true ) ) );
		Projects::update( $this->ann, 'ANN', array( 'private' => false ) );
		$this->assertSame( 'ANN-1', Stories::get( $this->bea, 'ANN-1' )['key'] );
		Projects::update( $this->ann, 'ANN', array( 'private' => true, 'name' => 'Ann, alone' ) );
		$this->hidden( fn() => Stories::get( $this->bea, 'ANN-1' ), 'get_story once private again' );
		$this->assertSame( 'Ann, alone', Projects::get( $this->ann, 'ANN' )['name'] );
		$this->refused( 'forbidden', fn() => Projects::update( $this->ann, 'SH', array( 'name' => 'Not hers' ) ) );
	}

	/** A person as wp-admin makes one, with starting projects on (the suite turns them off everywhere else). */
	private function person( string $name, string $role = Roles::MEMBER ): int {
		add_filter( 'dispatch_starting_projects', '__return_true', 20 );
		return self::factory()->user->create( array( 'role' => $role, 'display_name' => $name ) );
	}

	private function projects_made_by( int $user_id ): array {
		return Db::rows( 'SELECT * FROM {projects} WHERE created_by_user = %d', $user_id );
	}

	public function test_a_new_dispatch_user_gets_one_private_starting_project() {
		$sarah = $this->person( 'Sarah Mosley' );
		$made  = $this->projects_made_by( $sarah );
		$this->assertCount( 1, $made );
		$key = $made[0]['pkey'];
		$this->assertSame( 'SARA', $key );

		$her = new Actor( $sarah, 'her agent' );
		$p   = Projects::get( $her, $key );
		$this->assertSame( array( "Sarah Mosley's projects", true, array( 'Sarah Mosley' ), "$key-0" ), array( $p['name'], $p['private'], $p['members'], $p['standing_epic'] ) );
		$this->assertStringContainsString( "Sarah Mosley's own space", Docs::get( $her, $key, 'vision' )['body'] );
		$this->assertContains( $key, array_column( Projects::list( $her ), 'key' ) );
		$this->hidden( fn() => Projects::get( $this->bea, 'SARA' ), 'the starting project', 'SARA' );

		// Changing her role, and back, doesn't make a second.
		$user = get_userdata( $sarah );
		$user->set_role( 'subscriber' );
		$user->set_role( Roles::MEMBER );
		wp_update_user( array( 'ID' => $sarah, 'display_name' => 'Sarah M' ) );
		$this->assertCount( 1, $this->projects_made_by( $sarah ) );

		// Another Sarah gets her own key, and neither sees the other's.
		$other = $this->person( 'Sarah Smith' );
		$theirs = $this->projects_made_by( $other );
		$this->assertCount( 1, $theirs );
		$this->assertSame( 'SARB', $theirs[0]['pkey'] );
		$this->hidden( fn() => Projects::get( $her, 'SARB' ), "another person's starting project", 'SARB' );
	}

	public function test_a_person_made_a_dispatch_user_later_gets_one_and_an_owner_none() {
		$later = $this->person( 'Al', 'subscriber' );
		$this->assertCount( 0, $this->projects_made_by( $later ) );
		get_userdata( $later )->set_role( Roles::MEMBER );
		$made = $this->projects_made_by( $later );
		$this->assertCount( 1, $made );
		$this->assertSame( 'AL', $made[0]['pkey'] );

		$this->assertCount( 0, $this->projects_made_by( $this->person( 'Owner Two', Roles::OWNER ) ) );
	}
}
