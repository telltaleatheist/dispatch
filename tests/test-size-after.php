<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Calibration;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * A first size for a closed card that never had one (DSP-152): WWK brought in about 1,880 finished cards with no
 * points, so its progress by points read 4%. The project's owner or lead can size them after; calibration and the
 * forecasts leave those out, and a closed card that was sized keeps its estimate.
 */
class Test_Size_After extends Dispatch_TestCase {

	private Actor $coordinator; // Veronica's agent: she made WWK
	private Actor $sam;         // another Dispatch user, who can see WWK

	public function set_up() {
		parent::set_up();
		$this->coordinator = $this->member( 'Coordinator' );
		$this->sam         = $this->member( 'sam dev' );
		Projects::create( $this->coordinator, 'WWK', 'Woodwork', '', false );
		Projects::create( $this->owner( 'dispatch lead' ), 'BT', 'BattleTech', '', false );
		foreach ( array( 'WWK', 'BT' ) as $p ) {
			foreach ( array( 1, 2, 3 ) as $i ) {
				Stories::add( $this->coordinator, $p, "Story $i" );
			}
		}
	}

	/** $key finished outside Dispatch, with no points: as a project brought in already done. */
	private function brought_in( string $key ): void {
		Workflow::complete_untimed( $this->owner( 'dispatch lead' ), $key, 'Finished before Dispatch.' );
		$this->assertNull( Stories::get( $this->coordinator, $key )['points'] );
	}

	public function test_the_owner_or_lead_gives_a_never_sized_closed_card_its_first_size() {
		$this->brought_in( 'WWK-1' );
		$s = Estimates::estimate( $this->coordinator, 'WWK-1', '5', 'medium', 'Like the shelf fix.' );
		$this->assertSame( array( 'done', 5, true ), array( $s['status'], $s['points'], $s['sized_after'] ), 'Sized, still closed, and marked sized after.' );
		$this->assertStringContainsString( 'Sized after it closed', $s['timeline'][ count( $s['timeline'] ) - 1 ]['body'] );
		$changed = Db::rows( "SELECT field, new_value FROM {history} WHERE object_type = 'story' AND object_id = %d AND field IN ('points', 'sized_after') ORDER BY field", Stories::row( $this->coordinator, 'WWK-1' )['id'] );
		$this->assertSame( array( array( 'points', '5' ), array( 'sized_after', '1' ) ), array_map( fn( $r ) => array( $r['field'], $r['new_value'] ), $changed ), 'The history says it was sized after.' );

		$this->brought_in( 'WWK-2' );
		$this->assertSame( 3, Estimates::estimate( $this->owner( 'dispatch lead' ), 'WWK-2', '3', 'high', 'r' )['points'], 'The site owner can too.' );
		$this->assertFalse( Stories::get( $this->coordinator, 'WWK-3' )['sized_after'], 'An open story is not sized after.' );
	}

	public function test_a_closed_card_that_was_sized_keeps_its_estimate() {
		Estimates::triage( $this->coordinator, 'WWK-1', 'story', 'Done when done.', '2', 'high', 'Small.', 'WWK-0' );
		Workflow::complete_untimed( $this->coordinator, 'WWK-1', 'Done by hand.' );
		$this->brought_in( 'WWK-2' );
		Estimates::estimate( $this->coordinator, 'WWK-2', '5', 'medium', 'r' );
		foreach ( array( 'WWK-1', 'WWK-2' ) as $key ) {
			$e = $this->refused( 'wrong_status', fn() => Estimates::estimate( $this->coordinator, $key, '8', 'high', 'r' ) );
			$this->assertStringContainsString( 'its estimate stays as it was', $e->getMessage() );
		}
		$this->assertSame( array( 2, 5 ), array( Stories::get( $this->sam, 'WWK-1' )['points'], Stories::get( $this->sam, 'WWK-2' )['points'] ) );
	}

	public function test_nobody_else_sizes_a_closed_card() {
		$this->brought_in( 'WWK-1' );
		$this->brought_in( 'BT-1' );
		$this->refused( 'forbidden', fn() => Estimates::estimate( $this->sam, 'WWK-1', '5', 'medium', 'r' ) );
		$this->refused( 'forbidden', fn() => Estimates::estimate( $this->coordinator, 'BT-1', '5', 'medium', 'r' ) );
		$this->refused( 'invalid', fn() => Estimates::estimate( $this->coordinator, 'WWK-0', '5', 'medium', 'r' ) ); // the standing epic
		$this->assertNull( Stories::get( $this->sam, 'WWK-1' )['points'], 'Nothing changed.' );
	}

	public function test_calibration_leaves_a_card_sized_after_out() {
		// Two cards finished in Dispatch with an hour of measured work: one sized before, one never.
		foreach ( array( 'WWK-1' => '3', 'WWK-2' => null ) as $key => $points ) {
			Db::update( 'stories', array(
				'status'           => 'done',
				'points'           => $points,
				'first_claimed_at' => gmdate( 'Y-m-d H:i:s', time() - 7200 ),
				'closed_at'        => Db::now(),
				'active_seconds'   => 3600,
			), array( 'id' => Stories::row( $this->coordinator, $key )['id'] ) );
		}
		Estimates::estimate( $this->coordinator, 'WWK-2', '3', 'medium', 'Sized after.' );
		$this->assertSame( array( 'WWK-1' ), array_column( Calibration::get( $this->coordinator, 'WWK' )['stories'], 'key' ), 'Only the card sized before the work.' );
	}
}
