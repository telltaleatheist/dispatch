<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Links;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Blocked always names what it waits on (DSP-189): other stories, a question for the owner or a download. A move to
 * Blocked with none is refused; when the last thing it waits on closes, it goes back by itself to where it was; a
 * finished one goes from Blocked to Done by the owner or lead; list_stories(waits_on: none) finds the ones to sort.
 */
class Test_Blocked extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		$this->dev  = $this->member( 'app dev 1' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		for ( $n = 1; $n <= 6; $n++ ) {
			Stories::add( $this->lead, 'SHOP', "Story $n" );
			Estimates::triage( $this->lead, "SHOP-$n", 'task', 'Done when done.', '2', 'high', 'Small.', 'SHOP-0' );
		}
	}

	private function status( string $key ): string {
		return Stories::get( $this->lead, $key )['status'];
	}

	private function last_line( string $key ): string {
		return end( Stories::get( $this->lead, $key, true )['timeline'] )['body'];
	}

	public function test_a_move_to_blocked_must_name_what_it_waits_on() {
		foreach ( array( '', 'Waits on the art team.' ) as $note ) {
			try {
				Workflow::move( $this->dev, 'SHOP-1', 'blocked', $note );
				$this->fail( 'A move to Blocked naming nothing goes through.' );
			} catch ( \Dispatch\Error $e ) {
				$this->assertSame( 'waits_on_nothing', $e->slug );
				$this->assertStringContainsString( 'leave it where it is (Inbox or Ready)', $e->getMessage() );
			}
		}
		$this->assertSame( 'ready', $this->status( 'SHOP-1' ), 'Refused: nothing changed.' );

		$s = Workflow::move( $this->dev, 'SHOP-1', 'blocked', '', false, array( 'SHOP-2', 'SHOP-3' ) );
		$this->assertSame( 'blocked', $s['status'] );
		$this->assertSame( array( 'SHOP-2', 'SHOP-3' ), array_column( Links::blockers( (int) Stories::row( $this->lead, 'SHOP-1' )['id'] ), 'key' ) );
		$this->assertStringContainsString( 'Waits on SHOP-2, SHOP-3.', $this->last_line( 'SHOP-1' ), 'The waits are its reason when no note is given.' );

		Questions::ask( $this->dev, 'SHOP-4', 'Which palette?' );
		$this->assertSame( 'blocked', Workflow::move( $this->dev, 'SHOP-4', 'blocked', 'Waits on the owner.' )['status'], 'An open question for the owner is something named.' );

		$this->assertSame( 'blocked', Workflow::move( $this->lead, 'SHOP-5', 'blocked', 'Parked by the owner.', true )['status'], 'The owner can override, with a reason.' );
	}

	public function test_it_goes_back_by_itself_when_the_last_story_it_waits_on_is_finished() {
		Workflow::move( $this->dev, 'SHOP-1', 'blocked', '', false, array( 'SHOP-2', 'SHOP-3' ) );
		Workflow::move( $this->lead, 'SHOP-2', 'wontdo', 'Not needed.' );
		$this->assertSame( 'blocked', $this->status( 'SHOP-1' ), 'It still waits on SHOP-3.' );
		Workflow::check_out( $this->dev, 'SHOP-3' );
		Entries::log_work( $this->dev, 'SHOP-3', 'Built.' );
		Workflow::check_in( $this->dev, 'SHOP-3', 'done', 'Built.' );
		Workflow::move( $this->lead, 'SHOP-3', 'done', 'Checked.' );
		$this->assertSame( 'ready', $this->status( 'SHOP-1' ), 'Back to Ready, where it was.' );
		$this->assertStringContainsString( 'SHOP-3 is finished. Nothing it waited on is open now, so it went back by itself: Blocked to Ready.', $this->last_line( 'SHOP-1' ) );
	}

	public function test_it_goes_back_to_review_or_paused_for_its_holder() {
		Workflow::check_out( $this->dev, 'SHOP-1' );
		Entries::log_work( $this->dev, 'SHOP-1', 'Built.' );
		Workflow::check_in( $this->dev, 'SHOP-1', 'done', 'Built.' );
		Workflow::move( $this->lead, 'SHOP-1', 'blocked', '', false, array( 'SHOP-2' ) );
		Workflow::check_out( $this->dev, 'SHOP-3' );
		Workflow::move( $this->dev, 'SHOP-3', 'blocked', '', false, array( 'SHOP-2' ) );
		Workflow::move( $this->lead, 'SHOP-2', 'wontdo', 'Not needed.' );
		$this->assertSame( 'review', $this->status( 'SHOP-1' ), 'From Review, back to Review.' );
		$back = Stories::get( $this->lead, 'SHOP-3' );
		$this->assertSame( array( 'paused', 'app dev 1' ), array( $back['status'], $back['claim']['agent'] ), 'From Active, Paused and still its holder\'s.' );
	}

	public function test_it_goes_back_when_its_question_is_answered_or_its_download_comes() {
		$q = Questions::ask( $this->dev, 'SHOP-1', 'Which palette?' );
		Workflow::move( $this->dev, 'SHOP-1', 'blocked', 'Waits on the owner.' );
		Questions::answer( $this->lead, (int) $q['id'], 'The warm one.' );
		$this->assertSame( 'ready', $this->status( 'SHOP-1' ) );
		$this->assertStringContainsString( "Q{$q['id']} was answered.", $this->last_line( 'SHOP-1' ) );

		$d = Questions::ask( $this->dev, 'SHOP-2', 'The model for the stool.', '', array( 'url' => 'https://example.org/stool', 'what' => 'The stool model' ) );
		Workflow::move( $this->dev, 'SHOP-2', 'blocked', '' );
		$this->assertSame( array( 'download Q' . $d['id'] ), Briefing::get( $this->lead, 'SHOP', true )['blocked'][0]['waits_on'] );
		Questions::answer( $this->lead, (int) $d['id'], 'Downloads/stool.glb', 'downloaded' );
		$this->assertSame( 'ready', $this->status( 'SHOP-2' ) );

		Workflow::move( $this->dev, 'SHOP-3', 'blocked', '', false, array( 'SHOP-4' ) );
		Links::link( $this->dev, 'SHOP-3', 'blocked_by', 'SHOP-4', '', true );
		$this->assertSame( 'ready', $this->status( 'SHOP-3' ), 'Taken off what it waited on: back too.' );
	}

	public function test_a_finished_blocked_story_goes_to_done_by_the_owner_or_lead() {
		Workflow::move( $this->dev, 'SHOP-1', 'blocked', '', false, array( 'SHOP-2' ) );
		$this->expectExceptionMessageMatches( '/owner or lead/' );
		try {
			Workflow::move( $this->dev, 'SHOP-1', 'done', 'It was done anyway.' );
		} finally {
			$s = Workflow::move( $this->lead, 'SHOP-1', 'done', 'Finished while it waited: the fix landed with SHOP-2\'s branch.' );
			$this->assertSame( 'done', $s['status'] );
			$this->assertNotNull( $s['closed_at'] );
		}
	}

	public function test_list_stories_finds_the_blocked_ones_waiting_on_nothing_and_the_briefing_shows_waits() {
		Workflow::move( $this->dev, 'SHOP-1', 'blocked', '', false, array( 'SHOP-2' ) );
		Questions::ask( $this->dev, 'SHOP-3', 'Which palette?' );
		Workflow::move( $this->dev, 'SHOP-3', 'blocked', 'Asked.' );
		foreach ( array( 4, 5 ) as $n ) { // blocked before DSP-189, with only a comment saying why
			Db::update( 'stories', array( 'status' => 'blocked' ), array( 'id' => Stories::row( $this->lead, "SHOP-$n" )['id'] ) );
		}
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( 'list_stories' ) )->execute( array( 'project' => 'SHOP', 'waits_on' => 'none' ) );
		$lane = wp_get_ability( Abilities::ability_name( 'get_briefing' ) )->execute( array( 'project' => 'SHOP', 'full' => true ) )['blocked'];
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( array( 'SHOP-4', 'SHOP-5' ), array_column( $out['stories'], 'key' ) );
		$this->assertSame( 2, $out['total'] );
		$waits = array_column( $lane, 'waits_on', 'key' );
		$this->assertSame( array( 'SHOP-2' ), $waits['SHOP-1'] );
		$this->assertStringStartsWith( 'question Q', $waits['SHOP-3'][0] );
		$this->assertSame( array(), $waits['SHOP-4'], 'Nothing named: empty, to sort.' );
	}
}
