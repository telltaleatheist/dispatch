<?php
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * A project's own owner (DSP-115): the person who made it, and their agents on their key, do its owner-or-lead
 * actions and name its lead; nobody else does, on a project they don't own.
 */
class Test_Project_Owner extends Dispatch_TestCase {

	private Actor $coordinator; // Veronica's agent, on her key
	private Actor $sam;         // another Dispatch user, who can see WIKI

	public function set_up() {
		parent::set_up();
		$this->coordinator = $this->member( 'Coordinator' );
		wp_update_user( array( 'ID' => $this->coordinator->user_id, 'display_name' => 'Veronica' ) );
		$this->sam = $this->member( 'sam dev' );
		Projects::create( $this->coordinator, 'WIKI', 'Team Wiki', '', false );
		Projects::create( $this->owner( 'dispatch lead' ), 'APP', 'Example App', '', false );
		foreach ( array( 'WIKI', 'APP' ) as $p ) {
			foreach ( array( 1, 2 ) as $i ) {
				Stories::add( $this->coordinator, $p, "Story $i" );
			}
		}
		Estimates::triage( $this->owner( 'dispatch lead' ), 'APP-1', 'story', 'Done when done.', '2', 'high', 'Small.', 'APP-0' );
	}

	public function test_her_agent_does_the_owner_or_lead_actions_in_her_own_project() {
		Estimates::triage( $this->coordinator, 'WIKI-1', 'story', 'Done when done.', '2', 'high', 'Small.', 'WIKI-0' );
		$this->assertSame( 'bug', Stories::retype( $this->coordinator, 'WIKI-2', 'bug', 'It is a bug.' )['type'] );
		$this->assertSame( 'wiki dev', Workflow::assign( $this->coordinator, 'WIKI-1', 'wiki dev', 'Yours.' )['assigned_to'] );
		$this->assertNull( Workflow::unassign( $this->coordinator, 'WIKI-1', 'Free again.' )['assigned_to'] );
		$this->assertSame( 'done', Workflow::complete_untimed( $this->coordinator, 'WIKI-1', 'Built before Dispatch; checked by hand.' )['status'] );
		$this->assertSame( 'done', Workflow::complete_untimed( $this->owner( 'dispatch lead' ), 'WIKI-2', 'The site owner still can.' )['status'] );
	}

	public function test_nobody_does_them_on_a_project_they_do_not_own() {
		Estimates::triage( $this->coordinator, 'WIKI-1', 'story', 'Done when done.', '2', 'high', 'Small.', 'WIKI-0' );
		foreach ( array( array( $this->sam, 'WIKI' ), array( $this->coordinator, 'APP' ) ) as [ $who, $p ] ) {
			$e = $this->refused( 'forbidden', fn() => Stories::retype( $who, "$p-2", 'bug', 'x' ) );
			$this->assertStringContainsString( "project's owner", $e->getMessage() );
			$this->refused( 'forbidden', fn() => Workflow::assign( $who, "$p-1", 'x', 'x' ) );
			$this->refused( 'forbidden', fn() => Workflow::unassign( $who, "$p-1", 'x' ) );
			$this->refused( 'forbidden', fn() => Workflow::complete_untimed( $who, "$p-1", 'x' ) );
		}
		$this->assertSame( 'story', Stories::get( $this->sam, 'WIKI-2' )['type'], 'Nothing changed.' );
	}

	/** A question on $key, asked by an agent; returns its number. */
	private function question( string $key ): int {
		return (int) \Dispatch\Service\Questions::ask( $this->sam, $key, 'Which way?' )['id'];
	}

	public function test_she_answers_her_own_project_s_questions_and_nobody_else_s() {
		$wiki = $this->question( 'WIKI-2' );
		$app  = $this->question( 'APP-2' );
		$e   = $this->refused( 'forbidden', fn() => \Dispatch\Service\Questions::answer( $this->sam, $wiki, 'Mine.' ) );
		$this->assertStringContainsString( "project's owner", $e->getMessage() );
		$this->refused( 'forbidden', fn() => \Dispatch\Service\Questions::answer( $this->coordinator, $app, 'Not hers.' ) );
		$this->assertSame( 'answered', \Dispatch\Service\Questions::answer( $this->coordinator, $wiki, 'This way.' )['status'] );
		$this->assertSame( 'answered', \Dispatch\Service\Questions::answer( $this->owner( 'dispatch lead' ), $app, 'The site owner, anywhere.' )['status'] );
		$this->refused( 'not_found', fn() => \Dispatch\Service\Questions::answer( $this->sam, 999, 'x' ) );
	}

	public function test_she_overrides_on_her_own_project_with_her_note_recorded() {
		Estimates::triage( $this->coordinator, 'WIKI-1', 'story', 'Done when done.', '2', 'high', 'Small.', 'WIKI-0' );
		Workflow::check_out( $this->sam, 'WIKI-1' );
		$this->refused( 'forbidden', fn() => Workflow::check_in( $this->sam, 'WIKI-1', 'hand_back', 'x', true ) ); // sam can't override, even on his own hold
		$this->refused( 'claimed', fn() => Workflow::check_in( $this->coordinator, 'WIKI-1', 'hand_back', 'Freeing it.' ) );
		$this->assertSame( 'ready', Workflow::check_in( $this->coordinator, 'WIKI-1', 'hand_back', 'Sam is away; freeing it.', true )['status'] );
		$h = \Dispatch\Db::row( "SELECT agent, override, note FROM {history} WHERE field = 'status' AND new_value = 'ready' ORDER BY id DESC LIMIT 1" );
		$this->assertSame( array( 'Coordinator', '1', 'Sam is away; freeing it.' ), array( $h['agent'], $h['override'], $h['note'] ) );
		$this->refused( 'note_required', fn() => Workflow::move( $this->coordinator, 'WIKI-2', 'wontdo', '', true ) );
		$this->refused( 'forbidden', fn() => Workflow::move( $this->coordinator, 'APP-1', 'done', 'Not hers.', true ) );
		$this->refused( 'forbidden', fn() => Workflow::move( $this->sam, 'WIKI-2', 'done', 'Not his.', true ) );
		$this->assertSame( 'blocked', Workflow::move( $this->owner( 'dispatch lead' ), 'WIKI-1', 'blocked', 'The site owner, anywhere.', true )['status'] );
	}

	public function test_her_project_names_its_lead_and_the_briefing_says_who_it_is() {
		$this->assertSame( array( '', 'Veronica' ), array( Projects::get( $this->sam, 'WIKI' )['lead'], Projects::get( $this->sam, 'WIKI' )['owner'] ) );
		$this->assertSame( 'Coordinator', Projects::update( $this->coordinator, 'WIKI', array( 'lead' => '  Coordinator ' ) )['lead'] );
		$this->assertSame( 'Coordinator', Briefing::get( $this->sam, 'WIKI' )['project']['lead'] );
		$this->refused( 'forbidden', fn() => Projects::update( $this->sam, 'WIKI', array( 'lead' => 'sam dev' ) ) );
		$this->refused( 'forbidden', fn() => Projects::update( $this->coordinator, 'APP', array( 'lead' => 'Coordinator' ) ) );
		$this->assertSame( 'Coordinator', Projects::get( $this->sam, 'WIKI' )['lead'] );
		$this->refused( 'agent_name_invalid', fn() => Projects::update( $this->coordinator, 'WIKI', array( 'lead' => str_repeat( 'x', 101 ) ) ) );
		$this->assertSame( '', Projects::update( $this->coordinator, 'WIKI', array( 'lead' => '' ) )['lead'], 'Empty: no lead.' );
	}
}
