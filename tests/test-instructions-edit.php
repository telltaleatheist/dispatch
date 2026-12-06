<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Installer;
use Dispatch\Service\Projects;

/**
 * A project's CLAUDE.md is the owner's (DSP-171): the hook asks the person before an agent's Write or Edit of one in
 * a repo that is a Dispatch project's, finding the project with repo_project; the skill and the guide say a lesson
 * goes to Dispatch instead.
 */
class Test_Instructions_Edit extends Dispatch_TestCase {

	private function hook( Actor $a, array $input ) {
		wp_set_current_user( $a->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $a->agent;
		$out = wp_get_ability( Abilities::ability_name( 'repo_project' ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out );
		return $out;
	}

	public function test_the_hook_finds_a_repos_project_by_its_remote_or_key_and_it_is_not_an_agent_tool() {
		$omar = $this->owner( 'dispatch lead' );
		Projects::create( $omar, 'DSP', 'Dispatch' );
		Projects::update( $omar, 'DSP', array( 'repo' => 'git@github.com:octocat/dispatch.git' ) );
		$this->assertArrayNotHasKey( 'repo_project', Abilities::tools() );
		$this->assertSame( array( 'project' => 'DSP' ), $this->hook( $omar, array( 'remote' => 'https://github.com/octocat/dispatch.git' ) ) );
		$this->assertSame( array( 'project' => 'DSP' ), $this->hook( $omar, array( 'project' => 'dsp' ) ) );
		$this->assertSame( array( 'project' => null ), $this->hook( $omar, array( 'remote' => 'git@github.com:someone/else.git' ) ) );
	}

	public function test_the_skill_and_the_guide_say_lessons_go_to_dispatch_and_claude_md_is_the_owners() {
		$skill = Installer::payload( 'SKILL.md' );
		$this->assertStringContainsString( '**A lesson you want kept** goes to Dispatch', $skill );
		$this->assertStringContainsString( 'an edit to a Dispatch project\'s CLAUDE.md asks the person first, even in auto mode', $skill );
		$guide = preg_replace( '/\s+/', ' ', \Dispatch\Guide::markdown() );
		$this->assertStringContainsString( 'never into the project\'s CLAUDE.md: it and the Dispatch core memory change only when the owner asks', $guide );
	}
}
