<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Docs;
use Dispatch\Service\Estimates;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * The session briefing (DSP-105): what the Dispatch hook puts into every session in a project's repo, under a budget,
 * and how a repo is matched to its project.
 */
class Test_Session_Briefing extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		$this->dev  = new Actor( $this->member()->user_id, 'app dev 1' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop', '', false );
		for ( $i = 1; $i <= 3; $i++ ) {
			Stories::add( $this->lead, 'SHOP', "Story $i" );
			Estimates::triage( $this->lead, "SHOP-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'SHOP-0' );
		}
	}

	private function hook_call( Actor $as, array $input ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		$out = wp_get_ability( Abilities::ability_name( 'session_briefing' ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		return $out;
	}

	public function test_a_git_remote_is_kept_in_one_form() {
		foreach ( array( 'git@github.com:Owner/Repo.git', 'https://user@github.com/owner/repo', 'ssh://git@github.com:22/owner/repo/', 'github.com/owner/repo', 'owner/repo', 'git@github-repo:owner/repo.git' ) as $remote ) {
			$this->assertSame( 'owner/repo', Projects::clean_repo( $remote ), $remote );
		}
		$p = Projects::update( $this->lead, 'SHOP', array( 'repo' => 'git@github.com:Omar/shop-re.git' ) );
		$this->assertSame( 'omar/shop-re', $p['repo'] );
		$this->assertSame( 'SHOP', Projects::by_repo( $this->dev, 'https://github.com/omar/shop-re.git' ) );
		$this->assertNull( Projects::by_repo( $this->dev, 'https://github.com/omar/other' ) );
		$this->assertNull( Projects::by_repo( $this->dev, '' ) );
	}

	public function test_a_repo_is_matched_whatever_host_alias_a_machine_uses_but_not_across_owners() {
		Projects::update( $this->lead, 'SHOP', array( 'repo' => 'git@github-bookshop:octocat/bookshop.git' ) );
		$this->assertSame( 'SHOP', Projects::by_repo( $this->dev, 'git@github-bookshop:octocat/bookshop.git' ), 'The Mac, through its SSH alias.' );
		$this->assertSame( 'SHOP', Projects::by_repo( $this->dev, 'https://github.com/octocat/bookshop.git' ), 'The PC, through github.com.' );
		$this->assertSame( 'SHOP', Projects::by_repo( $this->dev, 'git@github.com:octocat/bookshop.git' ) );
		$this->assertNull( Projects::by_repo( $this->dev, 'git@github.com:someone-else/bookshop.git' ), 'Another owner\'s repo of the same name is another repo.' );
		Projects::create( $this->lead, 'OTH', 'Their Bookshop', '', false );
		Projects::update( $this->lead, 'OTH', array( 'repo' => 'https://github.com/someone-else/bookshop' ) );
		$this->assertSame( 'OTH', Projects::by_repo( $this->dev, 'git@github-bookshop:someone-else/bookshop.git' ) );
		$this->assertSame( 'SHOP', Projects::by_repo( $this->dev, 'git@github-bookshop:octocat/bookshop.git' ) );
	}

	public function test_a_private_project_s_repo_is_found_only_by_its_people() {
		Projects::create( $this->lead, 'SEC', 'Secret', '', true );
		Projects::update( $this->lead, 'SEC', array( 'repo' => 'github.com/omar/secret' ) );
		$this->assertSame( 'SEC', Projects::by_repo( $this->lead, 'github.com/omar/secret' ) );
		$this->assertNull( Projects::by_repo( $this->dev, 'github.com/omar/secret' ), 'Someone not on a private project learns nothing of it.' );
	}

	public function test_the_briefing_says_who_you_are_what_is_next_and_only_titles() {
		Docs::update( $this->lead, 'SHOP', 'rules', "# How SHOP is worked\n\n- Tests gate every commit.\n- The lead deploys." );
		Notes::add( $this->lead, 'SHOP', 'Deploys need a green suite', 'A long body that the session briefing leaves out.', array( Notes::DECISION ) );
		Notes::add( $this->lead, 'SHOP', 'The PC is reached over the tailnet', 'Another body left out.' );
		Workflow::assign( $this->lead, 'SHOP-2', 'app dev 1', 'Yours.' );
		Workflow::check_out( $this->lead, 'SHOP-3' );

		$text = Briefing::session( $this->dev, 'SHOP' );
		$this->assertStringStartsWith( sprintf( \Dispatch\Service\CoreMemory::HEADING, 'SHOP' ) . "\n1. " . \Dispatch\Service\CoreMemory::FIRST . "\nDispatch: SHOP (Web Shop). You are app dev 1.", $text, 'The core memory leads (DSP-168).' );
		$this->assertStringContainsString( 'get_briefing("SHOP") has the rest', $text );
		$this->assertStringContainsString( 'Next step: SHOP-2', $text, 'The next step points to the assigned story.' );
		$this->assertStringContainsString( 'Yours: SHOP-2 Story 2 (ready), assigned to you.', $text );
		$this->assertStringContainsString( 'Rules, the start (get_doc "rules" for all): - Tests gate every commit. - The lead deploys.', $text );
		$this->assertStringContainsString( "Who's on what: app lead: SHOP-3 Story 3 (active).", $text );
		$this->assertMatchesRegularExpression( '/Decisions \(get_doc with note for one\): #\d+ Deploys need a green suite\./', $text );
		$this->assertMatchesRegularExpression( '/Notes \(get_doc with note for one\): #\d+ The PC is reached over the tailnet\./', $text );
		$this->assertStringNotContainsString( 'body', $text, 'Titles only, never the bodies.' );
	}

	public function test_a_big_project_s_briefing_stays_under_its_budget_cutting_notes_first() {
		Docs::update( $this->lead, 'SHOP', 'rules', str_repeat( 'A rule that matters to every agent here. ', 100 ) );
		for ( $i = 1; $i <= 8; $i++ ) {
			Notes::add( $this->lead, 'SHOP', str_repeat( "A note with a long title, number $i, ", 6 ), 'b' );
			Notes::add( $this->lead, 'SHOP', str_repeat( "A decision with a long title, number $i, ", 6 ), 'b', array( Notes::DECISION ) );
		}
		for ( $i = 4; $i <= 30; $i++ ) {
			Stories::add( $this->lead, 'SHOP', str_repeat( "A story with a long title $i ", 4 ) );
			Estimates::triage( $this->lead, "SHOP-$i", 'task', 'b', '2', 'high', 'Small.', 'SHOP-0' );
			Workflow::check_out( new Actor( $this->lead->user_id, "app dev $i" ), "SHOP-$i" );
		}
		$text = Briefing::session( $this->dev, 'SHOP' );
		$this->assertLessThanOrEqual( Briefing::SESSION_BYTES, strlen( $text ) );
		$this->assertStringContainsString( 'Next step:', $text, 'The head is never cut.' );
		$this->assertStringEndsNotWith( '...', $text, 'Whole items are dropped; nothing is cut off mid-line.' );
		$this->assertStringNotContainsString( 'Notes (get_doc', $text, 'Notes go first.' );
		$this->assertStringContainsString( 'Decisions (get_doc', $text, 'Decisions stay while cutting notes is enough.' );
	}

	public function test_the_hook_call_finds_the_project_by_key_or_by_remote_and_is_rest_only() {
		$this->assertArrayNotHasKey( 'session_briefing', Abilities::tools(), 'Agents call get_briefing; this is for the hook.' );
		Projects::update( $this->lead, 'SHOP', array( 'repo' => 'github.com/omar/shop-re' ) );
		$by_key = $this->hook_call( $this->dev, array( 'project' => 'shop' ) );
		$this->assertSame( 'SHOP', $by_key['project'] );
		$this->assertSame( Briefing::session( $this->dev, 'SHOP' ), $by_key['text'] );
		$this->assertSame( 'SHOP', $this->hook_call( $this->dev, array( 'remote' => 'git@github.com:omar/shop-re.git' ) )['project'] );
		$this->assertSame( array( 'project' => null, 'text' => '' ), $this->hook_call( $this->dev, array( 'remote' => 'git@github.com:omar/elsewhere.git' ) ) );
		$this->assertSame( array( 'project' => null, 'text' => '' ), $this->hook_call( $this->dev, array() ) );
	}
}
