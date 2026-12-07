<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * A story that turns out too big is broken into pieces in one step (DSP-30): retype to epic with pieces makes it an
 * epic and adds each piece under it, triaged into Ready, or changes nothing at all.
 */
class Test_Split extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		Projects::update( $this->lead, 'APP', array( 'areas' => 'SHOP, launcher' ) );
		Stories::add( $this->lead, 'APP', 'The whole mech loader' );
		Estimates::triage( $this->lead, 'APP-1', 'story', 'Load every mech.', '21', 'low', 'Big and unknown.', 'APP-0' );
	}

	private function retype( array $in ) {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( 'edit_story' ) )->execute( $in + array( 'key' => 'APP-1', 'type' => 'epic', 'note' => 'Too big for one story.' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		return $out;
	}

	private function unchanged(): void {
		$s = Stories::get( $this->lead, 'APP-1' );
		$this->assertSame( array( 'story', 21 ), array( $s['type'], $s['points'] ), 'The story is as it was.' );
		$this->assertSame( array( 'APP-0', 'APP-1' ), array_column( Stories::list( $this->lead, 'APP' ), 'key' ), 'No piece was added.' );
	}

	public function test_a_story_becomes_an_epic_with_its_pieces_ready_in_one_step() {
		$out = $this->retype( array( 'pieces' => wp_json_encode( array(
			array( 'title' => 'Read the mech files', 'points' => 3, 'confidence' => 'medium', 'reason' => 'Like the loader fix.', 'body' => 'Every .mw file reads.', 'areas' => 'SHOP' ),
			array( 'title' => 'Show them in the launcher', 'points' => '5', 'confidence' => 'low', 'reason' => 'New screen.' ),
		) ) ) );
		$this->assertNotWPError( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		$epic = Stories::get( $this->lead, 'APP-1' );
		$this->assertSame( array( 'epic', null ), array( $epic['type'], $epic['points'] ) );
		$a = Stories::get( $this->lead, 'APP-2' );
		$b = Stories::get( $this->lead, 'APP-3' );
		$this->assertSame( array( 'ready', 'APP-1', 3, 'medium', 'Every .mw file reads.', array( 'SHOP' ) ), array( $a['status'], $a['parent'], $a['points'], $a['confidence'], $a['body'], $a['areas'] ) );
		$this->assertSame( array( 'ready', 'APP-1', 5 ), array( $b['status'], $b['parent'], $b['points'] ) );
		$this->assertStringContainsString( 'A piece of APP-1', $b['body'], 'No body given: one that points to the epic.' );
		$this->assertContains( 'Split into 2 pieces: APP-2, APP-3.', array_column( $epic['timeline'], 'body' ) );
	}

	public function test_a_bad_piece_leaves_nothing_behind() {
		$good = array( 'title' => 'Fine', 'points' => 3, 'confidence' => 'high', 'reason' => 'Small.' );
		foreach ( array(
			'over 34'      => array( array( 'title' => 'Huge', 'points' => 55, 'confidence' => 'low', 'reason' => 'All of it.' ) ),
			'no points'    => array( array( 'title' => 'Unsized', 'confidence' => 'low', 'reason' => 'x' ) ),
			'no title'     => array( array( 'points' => 3, 'confidence' => 'low', 'reason' => 'x' ) ),
			'wrong area'   => array( $good + array( 'areas' => 'kit' ) ),
			'bad JSON'     => '[{"title": "Fine",',
			'none'         => array(),
		) as $what => $pieces ) {
			$in  = is_string( $pieces ) ? $pieces : wp_json_encode( array_merge( array( $good ), $pieces ) );
			$out = $this->retype( array( 'pieces' => 'none' === $what ? '[]' : $in ) );
			$this->assertWPError( $out, $what );
			$this->unchanged();
		}
		$this->assertSame( 'Piece 1 (Unsized) needs points: each piece is sized. Nothing was changed.', $this->retype( array( 'pieces' => wp_json_encode( array( array( 'title' => 'Unsized', 'confidence' => 'low', 'reason' => 'x' ) ) ) ) )->get_error_message() );
		$this->assertSame( 'Piece 1 needs a title. Nothing was changed.', $this->retype( array( 'pieces' => '[{"points":3}]' ) )->get_error_message() );
		$this->assertStringContainsString( 'Piece 2 (Huge)', $this->retype( array( 'pieces' => wp_json_encode( array( $good, array( 'title' => 'Huge', 'points' => 55, 'confidence' => 'low', 'reason' => 'x' ) ) ) ) )->get_error_message(), 'It says which piece.' );
	}

	public function test_started_or_closed_stories_and_non_owners_are_refused() {
		$pieces = wp_json_encode( array( array( 'title' => 'Fine', 'points' => 3, 'confidence' => 'high', 'reason' => 'Small.' ) ) );
		$this->refused( 'forbidden', fn() => Stories::split( $this->member(), 'APP-1', $pieces, 'Too big.' ) );
		$this->unchanged();

		$dev = new Actor( $this->lead->user_id, 'app dev 1' );
		Workflow::check_out( $dev, 'APP-1' );
		$this->assertSame( 'dispatch_started', $this->retype( array( 'pieces' => $pieces ) )->get_error_code() );
		$this->unchanged();

		Stories::add( $this->lead, 'APP', 'Closed' ); // APP-2
		Workflow::move( $this->lead, 'APP-2', 'wontdo', 'Not needed.' );
		$this->refused( 'wrong_status', fn() => Stories::split( $this->lead, 'APP-2', $pieces, 'Too big.' ) );
		$this->assertCount( 3, Stories::list( $this->lead, 'APP' ) );
	}
}
