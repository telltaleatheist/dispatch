<?php
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Schema;
use Dispatch\Service\Projects;

/**
 * Projects, the history they write, and that a failed write leaves nothing behind.
 */
class Test_Projects extends Dispatch_TestCase {

	public function test_the_owner_creates_a_project_and_the_history_says_who() {
		$owner = $this->owner( 'battletech lead' );
		$p     = Projects::create( $owner, 'mw3', 'MechWarrior 3', 'Rebuild of MW3.' );

		$this->assertSame( 'MW3', $p['key'] );
		$this->assertSame( 'MechWarrior 3', $p['name'] );
		$this->assertSame( 'active', $p['status'] );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $p['created_at'] );

		$id      = (int) Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', 'MW3' );
		$history = History::for_object( 'project', $id );
		$this->assertSame( array( 'created', 'name', 'description', 'private', 'member', 'standing_epic' ), array_column( $history, 'field' ) );
		$this->assertSame( 'battletech lead', $history[0]['agent'] );
		$this->assertSame( (string) $owner->user_id, $history[0]['user_id'] );
	}

	public function test_a_member_creates_a_project_private_to_them() {
		$p = Projects::create( $this->member(), 'MW3', 'MechWarrior 3' );
		$this->assertTrue( $p['private'], 'A Dispatch user\'s new project is private to them (DSP-59).' );
		$this->refused( 'forbidden', fn() => Projects::create( new \Dispatch\Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' ), 'PM', 'Pirate\'s Moon' ) );
	}

	public function test_project_keys_are_checked_and_used_once() {
		$owner = $this->owner();
		$e     = $this->refused( 'invalid', fn() => Projects::create( $owner, '3MW', 'Bad key' ) );
		$this->assertStringContainsString( 'starting with a letter', $e->getMessage() );
		$this->refused( 'invalid', fn() => Projects::create( $owner, 'M', 'Too short' ) );
		$this->refused( 'invalid', fn() => Projects::create( $owner, 'MW-3', 'Punctuation' ) );

		Projects::create( $owner, 'MW3', 'MechWarrior 3' );
		$e = $this->refused( 'project_exists', fn() => Projects::create( $owner, 'mw3', 'Again' ) );
		$this->assertSame( 409, $e->status );
	}

	public function test_an_unknown_project_names_the_ones_there_are() {
		$owner = $this->owner();
		Projects::create( $owner, 'MW3', 'MechWarrior 3' );
		Projects::create( $owner, 'PM', "Pirate's Moon" );
		$e = $this->refused( 'not_found', fn() => Projects::get( $owner, 'MW4' ) );
		$this->assertSame( "There's no project MW4. Projects: MW3, PM.", $e->getMessage() );
		$this->assertSame( 404, $e->status );
	}

	public function test_list_gives_story_counts_by_status() {
		global $wpdb;
		$owner = $this->owner();
		Projects::create( $owner, 'MW3', 'MechWarrior 3' );
		Projects::create( $owner, 'PM', "Pirate's Moon" );
		$mw3 = (int) Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', 'MW3' );
		foreach ( array( array( 1, 'inbox' ), array( 2, 'inbox' ), array( 3, 'active' ) ) as [ $n, $status ] ) {
			$wpdb->insert( Schema::table( 'stories' ), array( 'project_id' => $mw3, 'number' => $n, 'title' => "S$n", 'body' => '', 'status' => $status, 'created_at' => Db::now(), 'updated_at' => Db::now() ) );
		}
		$list = Projects::list( $this->member() );
		$this->assertSame( array( 'MW3', 'PM' ), array_column( $list, 'key' ) );
		$this->assertSame( array( 'inbox' => 2, 'ready' => 0, 'active' => 1, 'paused' => 0, 'review' => 0, 'done' => 0, 'blocked' => 0, 'wontdo' => 0 ), $list[0]['counts'], 'Stories only, not the standing epic.' );
		$this->assertSame( 0, array_sum( $list[1]['counts'] ), 'A new project has only its standing epic, and epics aren\'t counted.' );
		$this->assertSame( \Dispatch\Workflow::STATUSES, array_keys( $list[1]['counts'] ) );
	}

	public function test_a_member_keeps_the_description_current_but_the_name_is_the_owners() {
		Projects::create( $this->owner(), 'MW3', 'MechWarrior 3', 'Old words.' );
		$dev = $this->member( 'bt dev 2' );

		$p = Projects::update( $dev, 'MW3', array( 'description' => 'New words.' ) );
		$this->assertSame( 'New words.', $p['description'] );
		$id   = (int) Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', 'MW3' );
		$last = array_slice( History::for_object( 'project', $id ), -1 )[0];
		$this->assertSame( array( 'description', 'Old words.', 'New words.', 'bt dev 2' ), array( $last['field'], $last['old_value'], $last['new_value'], $last['agent'] ) );

		$this->refused( 'forbidden', fn() => Projects::update( $dev, 'MW3', array( 'name' => 'MW3 Rebuild' ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $dev, 'MW3', array( 'colour' => 'red' ) ) );
	}

	public function test_only_the_owner_turns_on_review_by_another_agent_and_the_history_says_so() {
		$p = Projects::create( $this->owner(), 'MW3', 'MechWarrior 3' );
		$this->assertSame( array( false, true ), array( $p['review'], $p['one_agent'] ), 'A new project lets its agents close their own work.' );

		$this->refused( 'forbidden', fn() => Projects::update( $this->member( 'bt dev 1' ), 'MW3', array( 'review' => true ) ) );
		$this->assertFalse( Projects::get( $this->member(), 'MW3' )['review'], 'A member turned review on.' );

		$lead = $this->owner( 'battletech lead' );
		$this->assertTrue( Projects::update( $lead, 'MW3', array( 'review' => true ) )['review'] );
		$id   = (int) Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', 'MW3' );
		$last = array_slice( History::for_object( 'project', $id ), -1 )[0];
		$this->assertSame( array( 'one_agent', '1', '0', 'battletech lead' ), array( $last['field'], $last['old_value'], $last['new_value'], $last['agent'] ) );

		$this->assertFalse( Projects::update( $lead, 'MW3', array( 'review' => false ) )['review'] );
		$this->assertTrue( Projects::update( $lead, 'MW3', array( 'one_agent' => false ) )['review'], 'The old name still works, reversed.' );
		$this->assertTrue( Projects::list( $lead )[0]['review'] );
		$this->assertTrue( Projects::create( $lead, 'BT', 'BattleTech', '', null, true )['review'], 'Made with review on.' );
	}

	/** A project's own owner, its maker, turns review on or off for it, and only for it (DSP-151). */
	public function test_a_project_s_maker_turns_its_review_on_and_off_and_no_one_else_s() {
		$veronica = $this->member( 'ww lead' );
		$this->assertTrue( Projects::create( $veronica, 'WW', 'Wide world', '', false, true )['review'], 'Made with review on by its maker.' );
		$this->assertFalse( Projects::update( $veronica, 'WW', array( 'review' => false ) )['review'] );
		$this->assertTrue( Projects::update( $veronica, 'WW', array( 'review' => true ) )['review'], 'Its maker turns it on, as WWK\'s owner asked.' );

		$other = $this->member( 'mc lead' );
		Projects::create( $other, 'MC', 'Mech campaigns', '', false );
		$e = $this->refused( 'forbidden', fn() => Projects::update( $veronica, 'MC', array( 'review' => true ) ) );
		$this->assertStringContainsString( 'Only the person who made MC (or the owner) can turn review by another agent on or off', $e->getMessage() );
		$this->refused( 'forbidden', fn() => Projects::update( $other, 'WW', array( 'one_agent' => true ) ) );
		$this->assertSame( array( true, false ), array( Projects::get( $veronica, 'WW' )['review'], Projects::get( $other, 'MC' )['review'] ), 'Neither changed the other\'s.' );

		$site = $this->owner( 'site owner' );
		$this->assertFalse( Projects::update( $site, 'WW', array( 'review' => false ) )['review'], "The site's owner still can, on any project." );
		$this->assertTrue( Projects::update( $site, 'MC', array( 'review' => true ) )['review'] );
	}

	public function test_an_update_that_changes_nothing_writes_no_history() {
		Projects::create( $this->owner(), 'MW3', 'MechWarrior 3', 'Same.' );
		$id     = (int) Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', 'MW3' );
		$before = count( History::for_object( 'project', $id ) );
		Projects::update( $this->member(), 'MW3', array( 'description' => 'Same.' ) );
		$this->assertCount( $before, History::for_object( 'project', $id ) );
	}

	public function test_if_the_history_cannot_be_written_the_project_is_not_saved_either() {
		// Make every insert into the history table fail.
		add_filter( 'query', function ( $q ) {
			return ( 0 === stripos( ltrim( $q ), 'INSERT' ) && false !== strpos( $q, Schema::table( 'history' ) ) )
				? 'INSERT INTO ' . Schema::table( 'history' ) . ' (no_such_column) VALUES (1)'
				: $q;
		} );
		global $wpdb;
		$wpdb->suppress_errors( true );
		$e = $this->refused( 'database', fn() => Projects::create( $this->owner(), 'MW3', 'MechWarrior 3' ) );
		$wpdb->suppress_errors( false );
		$this->assertStringContainsString( 'Nothing was saved', $e->getMessage() );
		$this->assertNull( Db::value( 'SELECT id FROM {projects} WHERE pkey = %s', 'MW3' ), 'The project was saved without its history.' );
	}
}
