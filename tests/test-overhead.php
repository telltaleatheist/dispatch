<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Calibration;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Releases;
use Dispatch\Service\Stories;
use Dispatch\Service\Tokens;
use Dispatch\Service\Workflow;

/**
 * The lead's coordinating on an overhead card (DSP-184), as WIKI's owner asked: "exclude your work from the count ...
 * other than when you are actively working on a card". retype(key, overhead) marks the card; its time and tokens show
 * apart and stay out of calibration's figures and the forecast.
 */
class Test_Overhead extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'Coordinator' );
		Projects::create( $this->lead, 'WIKI', 'Team Wiki' );
	}

	/** A finished 1-point card, $minutes worked and $input tokens recorded on it. */
	private function card( string $title, int $minutes, int $input ): string {
		$key = Stories::add( $this->lead, 'WIKI', $title )['key'];
		Estimates::triage( $this->lead, $key, 'task', 'Done when done.', '1', 'high', 'Small.', 'WIKI-0' );
		Workflow::check_out( $this->lead, $key );
		Workflow::check_in( $this->lead, $key, 'pause', 'Stopping.' );
		Tokens::record( $this->lead, $key, array( 'input' => $input, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0 ) );
		Db::update( 'stories', array( 'status' => 'done', 'closed_at' => Db::now(), 'active_seconds' => $minutes * 60, 'untimed' => 0 ), array( 'id' => Stories::row( $this->lead, $key )['id'] ) );
		return $key;
	}

	public function test_an_overhead_card_shows_apart_and_stays_out_of_the_figures() {
		$this->card( 'Fix the shelf', 30, 10000 );
		$this->card( 'Paint the door', 40, 20000 );
		$sunday = $this->card( 'Coordinating Sunday', 600, 900000 );

		$before = Calibration::get( $this->lead, 'WIKI' );
		$this->assertSame( 3, $before['timed'] );
		$this->assertNull( $before['overhead'] );

		Stories::retype( $this->lead, $sunday, 'overhead', 'The lead\'s coordinating.' );
		$c = Calibration::get( $this->lead, 'WIKI' );
		$this->assertSame( 2, $c['timed'], 'Out of the timed stories, and so of the sizes and forecast.' );
		$this->assertNotContains( $sunday, array_column( $c['stories'], 'key' ) );
		$this->assertSame( array( 'task' ), array_column( $c['tokens']['by_type'], 'type' ) );
		$this->assertSame( 15000, $c['tokens']['by_type'][0]['per_point'], 'Tokens per point from the two stories alone.' );
		$this->assertSame( array( 1, 600, 900000 ), array( $c['overhead']['cards'], $c['overhead']['minutes'], $c['overhead']['tokens'] ), 'Shown apart.' );
		$this->assertArrayHasKey( 'overhead', Calibration::summary( $c ), 'In the briefing\'s summary too.' );
		$this->refused( 'started', fn() => Stories::retype( $this->lead, 'WIKI-1', 'bug', 'Was a bug.' ) );
		Stories::retype( $this->lead, $sunday, 'task', 'Not overhead after all.' );
		$this->assertSame( 3, Calibration::get( $this->lead, 'WIKI' )['timed'], 'Taken back: counted again.' );
		$this->assertStringNotContainsString( 'Coordinating Sunday', Releases::draft( '1.0', array( array( 'type' => 'overhead', 'title' => 'Coordinating Sunday', 'key' => $sunday ), array( 'type' => 'task', 'title' => 'Fix the shelf', 'key' => 'WIKI-1' ) ) ), 'Nothing shipped.' );
	}
}
