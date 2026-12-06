<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;
use Dispatch\Service\Updates;
use Dispatch\Service\Workflow;

/**
 * Handing a story to a particular agent (DSP-28): assign and unassign, the check-out rule, check_out_next, the
 * briefing, the timeline, the feed and the card.
 */
class Test_Assign extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev1;
	private Actor $dev2;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'bt lead' );
		Projects::create( $this->lead, 'MW3', 'MechWarrior 3' );
		$this->dev1 = $this->member( 'bt dev 1' );
		$this->dev2 = new Actor( $this->dev1->user_id, 'bt dev 2' );
		for ( $i = 1; $i <= 3; $i++ ) {
			Stories::add( $this->lead, 'MW3', "Story $i" );
			Estimates::triage( $this->lead, "MW3-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'MW3-0' );
		}
		Stories::add( $this->lead, 'MW3', 'Not triaged' ); // MW3-4
	}

	public function test_only_the_owner_or_lead_assigns_with_a_note_and_only_a_ready_story() {
		$this->refused( 'forbidden', fn() => Workflow::assign( $this->dev1, 'MW3-1', 'bt dev 1', 'Mine.' ) );
		$this->refused( 'forbidden', fn() => Workflow::unassign( $this->dev1, 'MW3-1', 'Free it.' ) );
		$this->refused( 'note_required', fn() => Workflow::assign( $this->lead, 'MW3-1', 'bt dev 2', ' ' ) );
		$this->refused( 'invalid', fn() => Workflow::assign( $this->lead, 'MW3-1', '  ', 'Why.' ) );
		$this->refused( 'wrong_status', fn() => Workflow::assign( $this->lead, 'MW3-4', 'bt dev 2', 'Why.' ) );
		$this->refused( 'epic', fn() => Workflow::assign( $this->lead, 'MW3-0', 'bt dev 2', 'Why.' ) );
		$this->assertTrue( Abilities::tools()['assign']['idempotent'] );
		$this->assertSame( array( 'key', 'to', 'note' ), Abilities::tools()['assign']['required'] );
	}

	/** Through the ability, as an agent calls it: the assignee isn't lost to the `agent` input every tool takes. */
	public function test_the_assign_ability_hands_the_story_over() {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'bt lead';
		$s = wp_get_ability( Abilities::ability_name( 'assign' ) )->execute( array( 'key' => 'MW3-1', 'to' => 'bt dev 2', 'note' => 'Yours.' ) );
		$this->assertIsArray( $s, is_wp_error( $s ) ? $s->get_error_message() : '' );
		$this->assertSame( 'bt dev 2', $s['assigned_to'] );
		$s = wp_get_ability( Abilities::ability_name( 'assign' ) )->execute( array( 'key' => 'MW3-1', 'to' => '', 'note' => 'Free.' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNull( $s['assigned_to'] );
	}

	/** run() takes `agent` and `helper` off every call as the caller's own name, so no tool may use them as its own input. */
	public function test_no_tool_uses_the_inputs_every_tool_takes() {
		foreach ( Abilities::tools() as $name => $t ) {
			$this->assertSame( array(), array_intersect( array_keys( $t['input'] ), array( Abilities::AGENT, Abilities::HELPER ) ), "$name has an input that run() takes away." );
		}
	}

	public function test_another_agents_check_out_is_refused_until_it_is_unassigned() {
		$s = Workflow::assign( $this->lead, 'MW3-2', 'bt dev 2', 'Dev 2 knows the save code.' );
		$this->assertSame( 'bt dev 2', $s['assigned_to'] );
		$this->assertSame( 'ready', $s['status'] );
		$this->assertStringContainsString( 'Assigned to bt dev 2: only bt dev 2 checks it out. Dev 2 knows the save code.', end( $s['timeline'] )['body'] );

		$e = $this->refused( 'assigned', fn() => Workflow::check_out( $this->dev1, 'MW3-2' ) );
		$this->assertStringContainsString( 'MW3-2 is assigned to bt dev 2', $e->getMessage() );

		Workflow::unassign( $this->lead, 'MW3-2', 'Dev 2 is busy elsewhere.' );
		$s = Workflow::check_out( $this->dev1, 'MW3-2' );
		$this->assertSame( 'bt dev 1', $s['claim']['agent'] );
		$this->assertNull( $s['assigned_to'] );
		$this->assertContains( 'Unassigned from bt dev 2: anyone may check it out. Dev 2 is busy elsewhere.', array_column( $s['timeline'], 'body' ) );
	}

	public function test_the_assignee_checks_it_out_and_the_owner_can_override() {
		Workflow::assign( $this->lead, 'MW3-1', 'bt dev 2', 'Yours.' );
		$this->assertSame( 'active', Workflow::check_out( new Actor( $this->dev1->user_id, 'BT Dev 2' ), 'MW3-1' )['status'], 'Names compare ignoring case.' );

		Workflow::assign( $this->lead, 'MW3-3', 'bt dev 2', 'Yours too.' );
		$s = Workflow::check_out( $this->owner( 'omar' ), 'MW3-3', true, 'Omar takes it himself.' );
		$this->assertSame( 'active', $s['status'] );
	}

	public function test_check_out_next_gives_assigned_work_first_and_skips_others() {
		Workflow::assign( $this->lead, 'MW3-3', 'bt dev 2', 'Yours.' );
		$this->assertSame( 'MW3-3', Queue::check_out_next( $this->dev2, 'MW3' )['key'], 'Dev 2 gets its own before the top of the queue.' );
		Workflow::check_in( $this->dev2, 'MW3-3', 'hand_back', 'Not today.' );

		Workflow::assign( $this->lead, 'MW3-1', 'bt dev 2', 'Yours.' );
		$this->assertSame( 'MW3-2', Queue::check_out_next( $this->dev1, 'MW3' )['key'], 'Dev 1 skips what is dev 2\'s.' );
		$e = $this->refused( 'nothing_ready', fn() => Queue::check_out_next( new Actor( $this->dev1->user_id, 'bt dev 3' ), 'MW3' ) );
		$this->assertStringContainsString( 'Nothing is Ready for you in MW3: 2 Ready stories are assigned to other agents.', $e->getMessage() );
		$queue = array_column( Queue::queue( $this->lead, 'MW3' ), 'assigned_to', 'key' );
		$this->assertSame( array( 'bt dev 2', null, 'bt dev 2' ), array( $queue['MW3-1'], $queue['MW3-2'], $queue['MW3-3'] ) );
	}

	public function test_assigned_work_leads_the_agents_briefing() {
		Workflow::check_out( $this->dev2, 'MW3-1' );
		Workflow::check_in( $this->dev2, 'MW3-1', 'pause', 'Later.' );
		Workflow::assign( $this->lead, 'MW3-3', 'bt dev 2', 'Yours.' );

		$b = Briefing::get( $this->dev2, 'MW3' );
		$this->assertSame( array( 'MW3-3' ), array_column( $b['assigned_to_you'], 'key' ) );
		$this->assertStringStartsWith( 'MW3-3 (Story 3) is assigned to you: check_out MW3-3', $b['next_step'], 'Before its own paused story.' );
		$this->assertSame( array( 'MW3-3', 'MW3-2' ), array_column( $b['next_up'], 'key' ), 'Before its own picks.' );

		$b = Briefing::get( $this->dev1, 'MW3' );
		$this->assertSame( array(), $b['assigned_to_you'] );
		$this->assertSame( array( 'MW3-2' ), array_column( $b['next_up'], 'key' ), 'Not what is another agent\'s.' );
		$this->assertStringContainsString( 'Next in the queue is MW3-2', $b['next_step'] );
	}

	public function test_the_feed_says_assigned_and_unassigned() {
		add_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$start = Updates::get( $this->lead, 'MW3' )['cursor'];
		Workflow::assign( $this->lead, 'MW3-2', 'bt dev 2', 'Yours.' );
		Workflow::assign( $this->lead, 'MW3-2', 'bt dev 2', 'Again.' ); // no change, no event
		Workflow::unassign( $this->lead, 'MW3-2', 'Free.' );
		$ev = Updates::get( $this->lead, 'MW3', $start )['events'];
		$this->assertSame( array( 'assigned', 'unassigned' ), array_column( $ev, 'kind' ) );
		$this->assertSame( array( null, 'bt dev 2' ), array( $ev[0]['from'], $ev[0]['to'] ) );
		$this->assertSame( 'Yours.', $ev[0]['text'] );
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
	}

	public function test_the_card_and_story_page_say_who_it_is_for() {
		Workflow::assign( $this->lead, 'MW3-2', 'bt lead / dev 2', 'Yours.' );
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( $this->lead->user_id );
		$page = function ( string $path ) {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$this->assertMatchesRegularExpression( '#data-key="MW3-2".*?<span class="flag assigned" title="assigned to bt lead / dev 2: only that agent checks it out">for dev 2</span>#s', $page( '/p/MW3/?view=all' ) );
		$this->assertStringContainsString( '<tr><th>Assigned to</th><td>bt lead / dev 2</td></tr>', $page( '/s/MW3-2/' ) );
	}
}
