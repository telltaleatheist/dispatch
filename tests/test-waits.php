<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Estimates;
use Dispatch\Service\Links;
use Dispatch\Service\Projects;
use Dispatch\Service\Queue;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;
use Dispatch\Service\Entries;

/**
 * A story that waits on another can't be started until that one is finished (DSP-27): blocked_by links in the links
 * table DSP-38 made. check_out refuses it, naming the blocker; check_out_next and the briefing's next_up skip it;
 * finishing the blocker frees it with a timeline note; loops are refused; the story page and card show it.
 */
class Test_Waits extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'dispatch lead' );
		$this->dev  = new Actor( $this->lead->user_id, 'dispatch dev 1' );
		Projects::create( $this->lead, 'DSP', 'Dispatch' );
		foreach ( array( 'Groundwork', 'Built on it', 'Another', 'Fourth' ) as $i => $t ) {
			Stories::add( $this->lead, 'DSP', $t );
			Estimates::triage( $this->lead, 'DSP-' . ( $i + 1 ), 'story', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
		}
	}

	private function finish( string $key ): void {
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Did it.' );
		Workflow::move( $this->dev, $key, 'review' );
		Workflow::move( $this->lead, $key, 'done', 'Checked.' );
	}

	public function test_a_story_that_waits_can_t_be_checked_out_until_its_blocker_is_finished() {
		$out = Links::link( $this->lead, 'DSP-2', 'blocked_by', 'dsp-1' );
		$this->assertSame( array( array( 'key' => 'DSP-1', 'title' => 'Groundwork', 'status' => 'ready', 'open' => true ) ), $out['blocked_by'] );
		$e = $this->refused( 'waits', fn() => Workflow::check_out( $this->dev, 'DSP-2' ) );
		$this->assertStringContainsString( 'DSP-2 waits on DSP-1 (Groundwork, Ready)', $e->getMessage() );
		$this->assertSame( 'ready', Stories::get( $this->lead, 'DSP-2' )['status'] );

		$this->finish( 'DSP-1' );
		$notes = array_column( array_filter( Stories::get( $this->lead, 'DSP-2' )['timeline'], fn( $x ) => 'link' === $x['kind'] ), 'body' );
		$this->assertSame( 'DSP-1 is finished: nothing blocks this now, so it can be started.', end( $notes ) );
		$this->assertSame( 'active', Workflow::check_out( $this->dev, 'DSP-2' )['status'] );
	}

	public function test_won_t_do_finishes_a_blocker_too_and_one_still_open_is_named() {
		Links::link( $this->lead, 'DSP-3', 'blocked_by', 'DSP-1' );
		Links::link( $this->lead, 'DSP-3', 'blocked_by', 'DSP-2' );
		Workflow::move( $this->lead, 'DSP-1', 'wontdo', 'Not needed.' );
		$notes = array_column( array_filter( Stories::get( $this->lead, 'DSP-3' )['timeline'], fn( $x ) => 'link' === $x['kind'] ), 'body' );
		$this->assertSame( 'DSP-1 is finished: this still waits on DSP-2.', end( $notes ) );
		$this->refused( 'waits', fn() => Workflow::check_out( $this->dev, 'DSP-3' ) );
		Workflow::complete_untimed( $this->lead, 'DSP-2', 'Done by hand.' );
		$notes = array_column( array_filter( Stories::get( $this->lead, 'DSP-3' )['timeline'], fn( $x ) => 'link' === $x['kind'] ), 'body' );
		$this->assertSame( 'DSP-2 is finished: nothing blocks this now, so it can be started.', end( $notes ) );
		$this->assertSame( 'active', Workflow::check_out( $this->dev, 'DSP-3' )['status'], 'Done outside Dispatch frees it too.' );
	}

	public function test_check_out_next_and_next_up_skip_a_story_that_waits() {
		Links::link( $this->lead, 'DSP-1', 'blocked_by', 'DSP-4' );
		Links::link( $this->lead, 'DSP-2', 'blocked_by', 'DSP-4' );
		$brief = Briefing::get( $this->dev, 'DSP' );
		$this->assertSame( array( 'DSP-3', 'DSP-4' ), array_column( $brief['next_up'], 'key' ) );
		$this->assertSame( 'DSP-3', Queue::check_out_next( $this->dev, 'DSP' )['key'], 'The top of the queue waits: the next one that can start.' );
		$this->assertSame( array( 'DSP-4' ), array_column( Queue::queue( $this->lead, 'DSP' ), 'waits_on', 'key' )['DSP-1'] );

		$other = new Actor( $this->lead->user_id, 'dispatch dev 2' );
		$this->assertSame( 'DSP-4', Queue::check_out_next( $other, 'DSP' )['key'] );
		$e = $this->refused( 'nothing_ready', fn() => Queue::check_out_next( new Actor( $this->lead->user_id, 'dispatch dev 3' ), 'DSP' ) );
		$this->assertStringContainsString( '2 Ready stories wait on stories not finished yet.', $e->getMessage() );
	}

	public function test_a_loop_is_refused_and_itself_too() {
		Links::link( $this->lead, 'DSP-2', 'blocked_by', 'DSP-1' );
		Links::link( $this->lead, 'DSP-3', 'blocked_by', 'DSP-2' );
		$e = $this->refused( 'loop', fn() => Links::link( $this->lead, 'DSP-1', 'blocked_by', 'DSP-3' ) );
		$this->assertSame( 'DSP-3 already waits on DSP-1 (DSP-3 waits on DSP-2 waits on DSP-1), so DSP-1 can\'t wait on it: that would be a loop.', $e->getMessage() );
		$this->refused( 'invalid', fn() => Links::link( $this->lead, 'DSP-1', 'blocked_by', 'DSP-1' ) );
		$this->refused( 'invalid', fn() => Links::link( $this->lead, 'DSP-1', 'blocked_by', 'not a key' ) );
		$this->refused( 'not_found', fn() => Links::link( $this->lead, 'DSP-1', 'blocked_by', 'DSP-99' ) );
	}

	public function test_it_can_be_taken_off_and_the_owner_can_override() {
		Links::link( $this->lead, 'DSP-2', 'blocked_by', 'DSP-1', 'Needs the table.' );
		Links::link( $this->lead, 'DSP-2', 'blocked_by', 'DSP-1' ); // twice: kept once
		$this->assertCount( 1, Stories::get( $this->lead, 'DSP-2' )['blocked_by'] );
		$this->assertSame( array( 'DSP-2' ), Stories::get( $this->lead, 'DSP-1' )['blocks'] );
		$this->assertSame( array(), Stories::get( $this->lead, 'DSP-2' )['links'], 'Not one of its work links.' );
		$this->assertSame( 'active', Workflow::check_out( $this->lead, 'DSP-2', true, 'Starting the parts that don\'t need it.' )['status'], 'The owner can start it anyway, with a note.' );
		Links::link( $this->lead, 'DSP-2', 'blocked_by', 'DSP-1', 'Done another way.', true );
		$this->assertSame( array(), Stories::get( $this->lead, 'DSP-2' )['blocked_by'] );
		$this->refused( 'not_found', fn() => Links::link( $this->lead, 'DSP-2', 'blocked_by', 'DSP-1', '', true ) );
		$notes = array_column( array_filter( Stories::get( $this->lead, 'DSP-2' )['timeline'], fn( $x ) => 'link' === $x['kind'] ), 'body' );
		$this->assertSame( array( 'Waits on DSP-1 (Groundwork): it can\'t be started until that one is finished. Needs the table.', 'No longer waits on DSP-1. Done another way.' ), array_values( $notes ) );
	}

	public function test_the_link_tool_the_story_page_and_the_card_show_it() {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch lead';
		$out = wp_get_ability( Abilities::ability_name( 'link' ) )->execute( array( 'key' => 'DSP-2', 'kind' => 'blocked_by', 'target' => 'DSP-1' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( 'DSP-1', $out['blocked_by'][0]['key'] );

		$this->set_permalink_structure( '/%postname%/' );
		foreach ( array( '/s/DSP-2/' => esc_html( 'It can\'t be started until that one is finished.' ), '/p/DSP/?view=all' => 'waits on DSP-1</span>' ) as $path => $want ) {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			$html = ob_get_clean();
			$this->assertStringContainsString( $want, $html, $path );
		}
		$this->go_to( home_url( '/s/DSP-1/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$this->assertStringContainsString( 'Waiting on this: <a href="' . esc_url( home_url( '/s/DSP-2/' ) ) . '">DSP-2</a>', ob_get_clean() );
	}
}
