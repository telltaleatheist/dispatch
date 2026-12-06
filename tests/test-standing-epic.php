<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Schema;
use Dispatch\Service\Briefing;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Every story belongs to an epic (DSP-71): each project has a standing epic, "Bug fixes and small things"; a bug
 * triaged without an epic goes there, anything else without one is refused with the open epics to choose from.
 */
class Test_Standing_Epic extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'web' );
		$this->lead = $this->member( 'battletech lead' );
		Projects::create( $this->omar, 'MW3', 'MechWarrior 3' );
		Stories::add( $this->lead, 'MW3', 'Campaign save games', '', 'epic' ); // MW3-1
		Stories::add( $this->lead, 'MW3', 'Radar flickers' );                  // MW3-2
	}

	private function tool( string $name, array $input ) {
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'battletech lead';
		wp_set_current_user( $this->lead->user_id );
		$out = wp_get_ability( Abilities::ability_name( $name ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		return $out;
	}

	private function count_stories(): int {
		return (int) Db::value( "SELECT COUNT(*) FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE p.pkey = 'MW3'" );
	}

	public function test_a_new_project_comes_with_its_standing_epic_numbered_0() {
		$epic = Stories::get( $this->lead, 'MW3-0' );
		$this->assertSame( array( 'epic', 'ready', Projects::STANDING_EPIC, null, null ), array( $epic['type'], $epic['status'], $epic['title'], $epic['points'], $epic['parent'] ) );
		$this->assertSame( 'MW3-0', Projects::get( $this->lead, 'MW3' )['standing_epic'] );
		$this->assertSame( 'MW3-0', Projects::list( $this->lead )[0]['standing_epic'] );
		$this->assertSame( 'MW3-1', Stories::list( $this->lead, 'MW3', array( 'status' => 'inbox' ) )[0]['key'], "The project's own stories still start at 1." );
		$this->assertSame( 1, (int) Db::value( "SELECT COUNT(*) FROM {stories} WHERE title = %s", Projects::STANDING_EPIC ) );
	}

	public function test_a_bug_triaged_without_an_epic_goes_to_the_standing_epic() {
		$s = Estimates::triage( $this->lead, 'MW3-2', 'bug', 'Done when the radar holds.', '2', 'high', 'Small.' );
		$this->assertSame( array( 'ready', 'MW3-0', Projects::STANDING_EPIC ), array( $s['status'], $s['parent'], $s['parent_title'] ) );
		$this->assertContains( 'Triaged: Inbox to Ready. In MW3-0 (Bug fixes and small things), the standing epic for a bug with no other.', array_column( $s['timeline'], 'body' ) );
		$this->assertSame( array( 'MW3-2' ), array_column( Stories::get( $this->lead, 'MW3-0' )['pieces'], 'key' ) );
	}

	public function test_anything_else_without_an_epic_is_refused_with_the_open_epics() {
		Stories::add( $this->lead, 'MW3', 'Old work', '', 'epic' );          // MW3-3
		Stories::add( $this->lead, 'MW3', 'Renderer', '', 'epic', 'MW3-1' ); // MW3-4
		Workflow::move( $this->omar, 'MW3-3', 'wontdo', 'Not needed.' );
		foreach ( array( 'story', 'task', 'chore' ) as $type ) {
			$e = $this->refused( 'epic_required', fn() => Estimates::triage( $this->lead, 'MW3-2', $type, 'Done when it holds.', '2', 'high', 'Small.' ) );
			$this->assertStringContainsString( 'MW3-2 needs an epic before it can be Ready', $e->getMessage() );
			$this->assertStringContainsString( 'Its open epics: MW3-0 (Bug fixes and small things); MW3-1 (Campaign save games); MW3-4 (Renderer, in MW3-1).', $e->getMessage() );
			$this->assertStringNotContainsString( 'Old work', $e->getMessage(), 'A closed epic was offered.' );
		}
		$this->assertSame( array( 'inbox', null ), array( Stories::get( $this->lead, 'MW3-2' )['status'], Stories::get( $this->lead, 'MW3-2' )['parent'] ), 'A refused triage changed the story.' );
	}

	public function test_triage_takes_the_epic_and_an_epic_needs_none() {
		$s = Estimates::triage( $this->lead, 'MW3-2', 'story', 'Done when it holds.', '3', 'high', 'Small.', 'mw3-1' );
		$this->assertSame( array( 'ready', 'MW3-1' ), array( $s['status'], $s['parent'] ) );
		$this->assertContains( 'Triaged: Inbox to Ready. In MW3-1 (Campaign save games).', array_column( $s['timeline'], 'body' ) );
		$parent = array_values( array_filter( \Dispatch\History::for_object( 'story', (int) Stories::row( self::sees_all(), 'MW3-2' )['id'] ), fn( $h ) => 'parent' === $h['field'] ) );
		$this->assertSame( array( null, 'MW3-1' ), array( $parent[0]['old_value'], $parent[0]['new_value'] ), 'The history says it was put in the epic.' );
		$this->assertSame( 'MW3-1', Estimates::triage( $this->lead, 'MW3-1', 'epic', 'All save work.', '', '', '' )['key'], 'An epic needs no epic.' );
		$this->assertNull( Stories::get( $this->lead, 'MW3-1' )['parent'] );

		$added = Stories::add( $this->lead, 'MW3', 'Load a save', '', 'task', 'MW3-1' );
		$this->assertSame( 'MW3-1', Estimates::triage( $this->lead, $added['key'], 'task', 'Done when it loads.', '5', 'low', 'State.' )['parent'], 'Added under an epic, it stays there.' );
		$bug = Stories::add( $this->lead, 'MW3', 'Save crashes', '', 'bug', 'MW3-1' );
		$this->assertSame( 'MW3-1', Estimates::triage( $this->lead, $bug['key'], 'bug', 'Done when it saves.', '3', 'low', 'Crash.' )['parent'], 'A bug in an epic stays in it.' );
		$loose = Stories::add( $this->lead, 'MW3', 'Loose' );
		$this->assertStringContainsString( 'MW3-2 is a story, not an epic', $this->refused( 'invalid', fn() => Estimates::triage( $this->lead, $loose['key'], 'story', 'b', '3', 'high', 'r', 'MW3-2' ) )->getMessage() );
	}

	public function test_add_story_with_its_estimate_needs_an_epic_too() {
		$before = $this->count_stories();
		$bad    = $this->tool( 'add_story', array( 'project' => 'MW3', 'title' => 'Saves list', 'body' => 'Done when listed.', 'type' => 'story', 'points' => 3, 'confidence' => 'high', 'reason' => 'Small.' ) );
		$this->assertWPError( $bad );
		$this->assertSame( 'dispatch_epic_required', $bad->get_error_code() );
		$this->assertStringContainsString( 'MW3-0 (Bug fixes and small things)', $bad->get_error_message() );
		$this->assertSame( $before, $this->count_stories(), 'A refused add left a story behind.' );

		$ok = $this->tool( 'add_story', array( 'project' => 'MW3', 'title' => 'Saves list', 'body' => 'Done when listed.', 'type' => 'story', 'epic' => 'MW3-1', 'points' => 3, 'confidence' => 'high', 'reason' => 'Small.' ) );
		$this->assertSame( array( 'ready', 'MW3-1' ), array( $ok['status'], $ok['parent'] ) );
		$bug = $this->tool( 'add_story', array( 'project' => 'MW3', 'title' => 'Typo', 'body' => 'Done when spelled right.', 'type' => 'bug', 'points' => 1, 'confidence' => 'high', 'reason' => 'Tiny.' ) );
		$this->assertSame( array( 'ready', 'MW3-0' ), array( $bug['status'], $bug['parent'] ) );
		$epic = $this->tool( 'add_story', array( 'project' => 'MW3', 'title' => 'Multiplayer', 'body' => 'All of it.', 'type' => 'epic', 'reason' => 'Sized by its pieces.' ) );
		$this->assertSame( array( 'ready', null ), array( $epic['status'], $epic['parent'] ), 'An epic needs no epic.' );

		$via = $this->tool( 'triage', array( 'key' => 'MW3-2', 'type' => 'task', 'body' => 'Done when it holds.', 'points' => 2, 'confidence' => 'high', 'reason' => 'Small.', 'epic' => 'MW3-1' ) );
		$this->assertSame( 'MW3-1', $via['parent'], 'The triage tool takes the epic.' );
	}

	public function test_the_briefing_never_asks_to_break_down_the_standing_epic() {
		$this->assertNotSame( 'MW3-0', Briefing::get( $this->lead, 'MW3' )['next_epic_to_break_down']['key'] ?? null );
		Estimates::triage( $this->lead, 'MW3-1', 'epic', 'All save work.', '', '', '' );
		Workflow::move( $this->omar, 'MW3-1', 'wontdo', 'Dropped.' );
		$this->assertNull( Briefing::get( $this->lead, 'MW3' )['next_epic_to_break_down'], 'The empty standing epic was offered for breaking down.' );
	}

	public function test_the_upgrade_gives_each_project_one_and_keeps_one_made_by_hand() {
		global $wpdb;
		$old = fn( string $key, int $next ) => $wpdb->insert( Schema::table( 'projects' ), array( 'pkey' => $key, 'name' => $key, 'description' => '', 'next_number' => $next, 'created_at' => Db::now(), 'updated_at' => Db::now() ) ) ? (int) $wpdb->insert_id : 0;
		$story = fn( int $project, int $n, string $title, string $type, string $status ) => $wpdb->insert( Schema::table( 'stories' ), array( 'project_id' => $project, 'number' => $n, 'type' => $type, 'title' => $title, 'body' => '', 'status' => $status, 'created_at' => Db::now(), 'updated_at' => Db::now() ) );
		$bt  = $old( 'BT', 3 );
		$dsp = $old( 'DSP', 70 );
		$story( $bt, 1, 'Loose and Ready', 'task', 'ready' );
		$story( $bt, 2, 'Bug fixes and small things', 'story', 'ready' ); // not an epic, so not it
		$story( $dsp, 68, 'Bug fixes and small things', 'epic', 'ready' );

		Projects::add_standing_epics();
		Projects::add_standing_epics(); // once only: running it again changes nothing

		$this->assertSame( 'BT-0', Projects::get( $this->lead, 'BT' )['standing_epic'] );
		$this->assertSame( 'DSP-68', Projects::get( $this->lead, 'DSP' )['standing_epic'], 'The epic made by hand is kept.' );
		$this->assertSame( 'MW3-0', Projects::get( $this->lead, 'MW3' )['standing_epic'] );
		foreach ( array( $bt, $dsp ) as $p ) {
			$this->assertSame( 1, (int) Db::value( "SELECT COUNT(*) FROM {stories} WHERE project_id = %d AND type = 'epic' AND title = %s", $p, Projects::STANDING_EPIC ), 'A project got two.' );
		}
		$this->assertSame( array( 'ready', null ), array( Stories::get( $this->lead, 'BT-1' )['status'], Stories::get( $this->lead, 'BT-1' )['parent'] ), 'A Ready story without an epic is left alone.' );
		$this->assertSame( '3', Db::value( 'SELECT next_number FROM {projects} WHERE id = %d', $bt ), 'BT-0 took no number from the counter.' );
		$this->assertSame( 'Dispatch', Stories::get( $this->lead, 'BT-0' )['created_by']['agent'] );

		// The project remembers its standing epic, so a new title doesn't make another.
		Stories::edit( $this->lead, 'BT-0', 'Small fixes', null, 'Shorter.' );
		Projects::add_standing_epics();
		$this->assertSame( 'BT-0', Projects::get( $this->lead, 'BT' )['standing_epic'] );
		$this->assertSame( 0, (int) Db::value( "SELECT COUNT(*) FROM {stories} WHERE project_id = %d AND type = 'epic' AND title = %s", $bt, Projects::STANDING_EPIC ), 'A renamed standing epic was made again.' );

		// When 0 is already taken, it takes the next number instead.
		$taken = $old( 'HCA', 5 );
		$story( $taken, 0, 'Imported zero', 'task', 'inbox' );
		Projects::add_standing_epics();
		$this->assertSame( array( 'HCA-5', '6' ), array( Projects::get( $this->lead, 'HCA' )['standing_epic'], Db::value( 'SELECT next_number FROM {projects} WHERE id = %d', $taken ) ) );
	}

	public function test_add_story_triaged_without_an_epic_is_refused_before_a_key_is_given_out() { // DSP-164
		$before = $this->count_stories();
		$next   = Db::value( "SELECT next_number FROM {projects} WHERE pkey = 'MW3'" );
		$in     = array( 'project' => 'MW3', 'title' => 'Save on exit', 'body' => 'Done when it saves.', 'type' => 'story', 'points' => 2, 'confidence' => 'high', 'reason' => 'Small.' );
		$e      = $this->tool( 'add_story', $in );
		$this->assertWPError( $e );
		$this->assertSame( 'dispatch_epic_required', $e->get_error_code() );
		$this->assertStringContainsString( 'This story needs an epic before it can be Ready', $e->get_error_message() );
		$this->assertStringContainsString( 'Nothing was added: add it again with epic set', $e->get_error_message() );
		$this->assertStringContainsString( 'Its open epics: MW3-0 (Bug fixes and small things); MW3-1 (Campaign save games).', $e->get_error_message() );
		$this->assertDoesNotMatchRegularExpression( '/MW3-[2-9]/', $e->get_error_message(), 'It named a key it never kept.' );
		$this->assertSame( array( $before, $next ), array( $this->count_stories(), Db::value( "SELECT next_number FROM {projects} WHERE pkey = 'MW3'" ) ), 'A story or a gap was left.' );

		$s = $this->tool( 'add_story', $in + array( 'epic' => 'MW3-1' ) );
		$this->assertIsArray( $s, is_wp_error( $s ) ? $s->get_error_message() : '' );
		$this->assertSame( array( 'MW3-3', 'ready', 'MW3-1' ), array( $s['key'], $s['status'], $s['parent'] ), 'With an epic it lands in Ready, the next number, no gap.' );
		$bug = $this->tool( 'add_story', array( 'type' => 'bug' ) + $in );
		$this->assertSame( array( 'ready', 'MW3-0' ), array( $bug['status'], $bug['parent'] ), 'A bug still goes to the standing epic.' );
		$this->assertSame( 'inbox', $this->tool( 'add_story', array( 'project' => 'MW3', 'title' => 'Untriaged' ) )['status'], 'Without points it is only added.' );
	}
}
