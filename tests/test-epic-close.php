<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Entries;
use Dispatch\Service\Epics;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/** An epic moves to Done by itself when its last piece is done, and back to Ready when a piece opens (DSP-141). */
class Test_Epic_Close extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'mc1 lead' );
		Projects::create( $this->omar, 'MC', 'Mech campaigns' );
		$this->dev = $this->member( 'mc1 dev 1' );
		Stories::add( $this->omar, 'MC', 'The radar', '', 'epic' ); // MC-1
		Estimates::triage( $this->omar, 'MC-1', 'epic', 'All of the radar.', '', '', '' );
	}

	private function piece( string $title, string $epic = 'MC-1' ): string {
		$key = Stories::add( $this->omar, 'MC', $title, '', 'story', $epic )['key'];
		Estimates::triage( $this->omar, $key, 'story', 'Done when it works.', '3', 'high', 'Small.' );
		return $key;
	}

	private function finish( string $key ): void {
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Built.' );
		Workflow::check_in( $this->dev, $key, 'done', 'Built.' );
		Workflow::move( $this->omar, $key, 'done', 'Checked.' );
	}

	private function status( string $key ): string {
		return Stories::get( $this->omar, $key )['status'];
	}

	private function last_line( string $key ): string {
		return (string) Db::value( 'SELECT body FROM {entries} WHERE story_id = %d ORDER BY id DESC LIMIT 1', (int) Stories::row( $this->omar, $key )['id'] );
	}

	public function test_the_epic_closes_with_its_last_piece_and_not_before() {
		$a = $this->piece( 'Port the sweep' );
		$b = $this->piece( 'Port the contacts' );
		$c = $this->piece( 'Port the jammer' );
		$this->finish( $a );
		$this->assertSame( 'ready', $this->status( 'MC-1' ), 'Two still open.' );
		Workflow::move( $this->omar, $c, 'wontdo', 'Cut from the game.' );
		$this->assertSame( 'ready', $this->status( 'MC-1' ), 'One still open.' );
		$this->finish( $b );
		$this->assertSame( 'done', $this->status( 'MC-1' ) );
		$this->assertNotNull( Stories::get( $this->omar, 'MC-1' )['closed_at'] );
		$this->assertSame( 'All its stories are done: Ready to Done.', $this->last_line( 'MC-1' ) );
		$h = Db::row( "SELECT agent, old_value, new_value FROM {history} WHERE object_id = %d AND field = 'status' ORDER BY id DESC LIMIT 1", (int) Stories::row( $this->omar, 'MC-1' )['id'] );
		$this->assertSame( array( 'mc1 lead', 'ready', 'done' ), array( $h['agent'], $h['old_value'], $h['new_value'] ), 'Recorded by the agent whose move finished it.' );
	}

	public function test_only_won_t_do_pieces_or_none_leave_it_open_and_the_standing_epic_never_closes() {
		Stories::add( $this->omar, 'MC', 'The map', '', 'epic' ); // MC-2, no pieces
		Epics::settle( $this->omar, (int) Stories::row( $this->omar, 'MC-2' )['id'] );
		$this->assertSame( 'inbox', $this->status( 'MC-2' ), 'No pieces: left alone.' );
		$x = $this->piece( 'Port the minimap' );
		Workflow::move( $this->omar, $x, 'wontdo', 'Cut.' );
		$this->assertSame( 'ready', $this->status( 'MC-1' ), 'Nothing in it was done.' );
		$bug = Stories::add( $this->omar, 'MC', 'A typo', '', 'bug', 'MC-0' )['key'];
		Estimates::triage( $this->omar, $bug, 'bug', 'Fixed.', '1', 'high', 'Tiny.' );
		$this->finish( $bug );
		$this->assertNotSame( 'done', $this->status( 'MC-0' ), 'The standing epic is never finished.' );

		Stories::add( $this->omar, 'MC', 'The hangar', '', 'epic' ); // MC-5
		$only = $this->piece( 'Port the bays', 'MC-5' );
		$this->finish( $only );
		$this->assertSame( 'done', $this->status( 'MC-5' ) );
		Stories::set_parent( $this->omar, $only, 'MC-0' );
		$this->assertSame( 'done', $this->status( 'MC-5' ), 'Its only piece moved out: no pieces, left alone.' );
	}

	public function test_a_finished_epic_goes_back_to_ready_when_a_piece_is_added_moved_in_or_reopened() {
		$a = $this->piece( 'Port the sweep' );
		$this->finish( $a );
		$this->assertSame( 'done', $this->status( 'MC-1' ) );

		$b = $this->piece( 'Port the range rings' );
		$this->assertSame( array( 'ready', "Back to Ready: $b was added to it." ), array( $this->status( 'MC-1' ), $this->last_line( 'MC-1' ) ) );
		$this->assertNull( Stories::get( $this->omar, 'MC-1' )['closed_at'] );
		$this->finish( $b );
		$this->assertSame( 'done', $this->status( 'MC-1' ) );

		$loose = Stories::add( $this->omar, 'MC', 'A loose end' )['key'];
		Stories::set_parent( $this->omar, $loose, 'MC-1' );
		$this->assertSame( array( 'ready', "Back to Ready: $loose was moved into it." ), array( $this->status( 'MC-1' ), $this->last_line( 'MC-1' ) ) );
		Stories::set_parent( $this->omar, $loose, 'MC-0' );
		$this->assertSame( 'done', $this->status( 'MC-1' ), 'Moved out again: the rest are done.' );

		Workflow::move( $this->omar, $a, 'ready', 'It broke.' );
		$this->assertSame( array( 'ready', "Back to Ready: $a was reopened." ), array( $this->status( 'MC-1' ), $this->last_line( 'MC-1' ) ) );
	}

	public function test_an_epic_inside_an_epic_passes_it_up() {
		Stories::add( $this->omar, 'MC', 'The sensors', '', 'epic', 'MC-1' ); // MC-2
		$a = $this->piece( 'Port the radar dish', 'MC-2' );
		$this->finish( $a );
		$this->assertSame( array( 'done', 'done' ), array( $this->status( 'MC-2' ), $this->status( 'MC-1' ) ) );
		$this->piece( 'Port the sonar', 'MC-2' );
		$this->assertSame( array( 'ready', 'ready' ), array( $this->status( 'MC-2' ), $this->status( 'MC-1' ) ) );
		$this->assertSame( 'Back to Ready: MC-2 went back to Ready.', $this->last_line( 'MC-1' ) );
	}

	public function test_the_upgrade_sweep_closes_the_epics_already_finished() {
		$a = $this->piece( 'Port the sweep' );
		$this->finish( $a );
		// As before DSP-141: finished pieces, the epic still Ready.
		Db::update( 'stories', array( 'status' => 'ready', 'closed_at' => null ), array( 'id' => (int) Stories::row( $this->omar, 'MC-1' )['id'] ) );
		$this->piece( 'Port the contacts' ); // MC-1 has an open piece
		Stories::add( $this->omar, 'MC', 'The map', '', 'epic' );
		$done = Stories::add( $this->omar, 'MC', 'The hangar', '', 'epic' )['key'];
		$h    = $this->piece( 'Port the bays', $done );
		$this->finish( $h );
		Db::update( 'stories', array( 'status' => 'ready', 'closed_at' => null ), array( 'id' => (int) Stories::row( $this->omar, $done )['id'] ) );
		Epics::sweep();
		$this->assertSame( array( 'ready', 'done' ), array( $this->status( 'MC-1' ), $this->status( $done ) ), 'Only the one with every piece closed.' );
		$this->assertSame( 'All its stories are done: Ready to Done.', $this->last_line( $done ) );
		$this->assertSame( 'Dispatch', Db::value( "SELECT agent FROM {history} WHERE object_id = %d AND field = 'status' ORDER BY id DESC LIMIT 1", (int) Stories::row( $this->omar, $done )['id'] ) );
	}
}
