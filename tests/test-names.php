<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Entries;
use Dispatch\Service\Names;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Names for sessions started with no agent name (DSP-101): "<KEY> dev N", the lowest this person's agents aren't
 * using. A starting point: the hook keeps whatever name the person or the lead gives instead.
 */
class Test_Names extends Dispatch_TestCase {

	private Actor $omar;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'dispatch lead' );
		Projects::create( $this->omar, 'DSP', 'Dispatch' );
		Projects::update( $this->omar, 'DSP', array( 'repo' => 'git@github.com:octocat/dispatch.git' ) );
		delete_option( Names::OPTION );
	}

	public function test_the_lowest_number_not_in_use_is_handed_out() {
		$this->assertSame( 'DSP dev 1', Names::hand_out( $this->omar, 'dsp' ) );
		$this->assertSame( 'DSP dev 2', Names::hand_out( $this->omar, 'DSP' ), 'One handed out is in use.' );
		Stories::add( $this->omar, 'DSP', 'A story' );
		\Dispatch\Service\Estimates::triage( $this->omar, 'DSP-1', 'task', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
		Workflow::check_out( new Actor( $this->omar->user_id, 'dsp DEV 3' ), 'DSP-1' );
		Db::update( 'entries', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 13 * 3600 ) ), array( 'author_agent' => 'dsp DEV 3' ) ); // only the claim says so
		$this->assertSame( 'DSP dev 4', Names::hand_out( $this->omar, 'DSP' ), 'An open claim under a name, any case, keeps it in use.' );

		$all = get_option( Names::OPTION );
		$all[ $this->omar->user_id ]['DSP dev 1'] = gmdate( 'Y-m-d H:i:s', time() - 13 * 3600 );
		update_option( Names::OPTION, $all );
		$this->assertSame( 'DSP dev 1', Names::hand_out( $this->omar, 'DSP' ), 'Handed out over 12 hours ago and unused since: free again.' );

		$all = get_option( Names::OPTION );
		$all[ $this->omar->user_id ] = array();
		update_option( Names::OPTION, $all );
		Entries::comment( new Actor( $this->omar->user_id, 'DSP dev 1' ), 'DSP-1', 'Still here.' );
		$this->assertSame( 'DSP dev 2', Names::hand_out( $this->omar, 'DSP' ), 'Written under in the last 12 hours: in use.' );
		Db::update( 'entries', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 13 * 3600 ) ), array( 'author_agent' => 'DSP dev 1' ) );
		$this->assertSame( 'DSP dev 1', Names::hand_out( $this->omar, 'DSP' ) );
	}

	public function test_each_person_counts_only_their_own() {
		$other = $this->member( 'x' );
		Projects::share( $this->omar, 'DSP', (string) get_userdata( $other->user_id )->user_login );
		Stories::add( $this->omar, 'DSP', 'A story' );
		\Dispatch\Service\Estimates::triage( $this->omar, 'DSP-1', 'task', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
		Workflow::check_out( new Actor( $this->omar->user_id, 'DSP dev 1' ), 'DSP-1' );
		$this->assertSame( 'DSP dev 2', Names::hand_out( $this->omar, 'DSP' ) );
		$this->assertSame( 'DSP dev 1', Names::hand_out( $other, 'DSP' ), 'Another person\'s claims, writing and names don\'t count.' );
	}

	public function test_the_hook_asks_by_repo_and_it_is_not_an_agent_tool() {
		$this->assertArrayNotHasKey( 'agent_name', Abilities::tools() );
		wp_set_current_user( $this->omar->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch hook';
		$run = fn( $in ) => wp_get_ability( Abilities::ability_name( 'agent_name' ) )->execute( $in );
		$this->assertSame( array( 'project' => 'DSP', 'name' => 'DSP dev 1' ), $run( array( 'remote' => 'git@github-alias:octocat/dispatch.git' ) ) );
		$this->assertSame( array( 'project' => null, 'name' => null ), $run( array( 'remote' => 'git@github.com:someone/else.git' ) ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
	}
}
