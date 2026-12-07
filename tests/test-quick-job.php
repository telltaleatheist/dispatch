<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Roles;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Quick jobs (DSP-89): a quick ask from the person in the conversation, added, triaged at 1 point and checked out in
 * one call, or nothing saved at all.
 */
class Test_Quick_Job extends Dispatch_TestCase {

	private Actor $owner;
	private Actor $dev1;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner( 'web' );
		$this->dev1  = $this->member( 'app dev 1' );
		Projects::create( $this->owner, 'SHOP', 'Web Shop', '', false );
		Stories::add( $this->owner, 'SHOP', 'The campaign plays through', 'An epic.', 'epic' );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	/** How many stories SHOP has, epics included. */
	private function stories(): int {
		return count( Stories::list( self::sees_all(), 'SHOP' ) );
	}

	public function test_it_adds_triages_and_checks_out_in_one_call() {
		$s = Workflow::quick_job( $this->dev1, 'SHOP', 'Rename the save folder' );
		$this->assertSame( array( 'SHOP-2', 'active', 1, 'high', 'SHOP-0', 'app dev 1', 'Rename the save folder' ), array( $s['key'], $s['status'], $s['points'], $s['confidence'], $s['parent'], $s['claim']['agent'], $s['body'] ) );
		$this->assertSame( 'story', $s['type'] );
		$this->assertSame( Workflow::QUICK_REASON, $s['estimate_reason'] );
		$this->assertSame( 'Checked out: Ready to Active.', end( $s['timeline'] )['body'] );

		Workflow::check_in( $this->dev1, 'SHOP-2', 'done', 'Renamed.' );
		$s = Workflow::quick_job( $this->dev1, 'SHOP', 'Fix the intro music', 'shop-1', 'Omar: "the intro music cuts off."' );
		$this->assertSame( array( 'SHOP-3', 'SHOP-1', 'Omar: "the intro music cuts off."' ), array( $s['key'], $s['parent'], $s['body'] ) );
	}

	public function test_a_refusal_saves_nothing() {
		Workflow::quick_job( $this->dev1, 'SHOP', 'First job' );
		$before = $this->stories();
		$e      = $this->refused( 'one_claim', fn() => Workflow::quick_job( $this->dev1, 'SHOP', 'Second job' ) );
		$this->assertStringContainsString( 'already have SHOP-2 checked out', $e->getMessage() );
		$this->assertSame( $before, $this->stories(), 'A quick job refused at check out left its story behind.' );

		$this->refused( 'not_found', fn() => Workflow::quick_job( $this->member( 'other' ), 'SHOP', 'Job', 'SHOP-99' ) );
		$this->assertSame( $before, $this->stories(), 'A quick job with no such epic left a story behind.' );

		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $reader )->add_cap( Roles::READ );
		$this->refused( 'forbidden', fn() => Workflow::quick_job( new Actor( $reader, 'reader' ), 'SHOP', 'Job' ) );
		$this->assertSame( $before, $this->stories(), 'A read-only key added a story.' );
	}

	public function test_the_tool() {
		$ability = wp_get_ability( Abilities::ability_name( 'quick_job' ) );
		$this->assertNotNull( $ability, 'quick_job is not registered.' );
		$this->assertFalse( $ability->get_meta()['annotations']['readonly'] );
		$this->assertSame( array( 'project', 'title' ), $ability->get_input_schema()['required'] );

		wp_set_current_user( $this->dev1->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		$s = $ability->execute( array( 'project' => 'SHOP', 'title' => 'Through the tool', 'helper' => 'dev 2' ) );
		$this->assertSame( array( 'active', 'app dev 1 / dev 2', 'SHOP-0' ), array( $s['status'], $s['claim']['agent'], $s['parent'] ) );
	}
}
