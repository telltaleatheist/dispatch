<?php
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Links;
use Dispatch\Service\Projects;
use Dispatch\Service\Releases;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Releases (DSP-41): a release link puts a story in a release; the releases page lists each with its stories and
 * notes drafted from their titles, and the owner or lead edits the notes and ships it once every story is Done. A
 * shipped release keeps what went out. The board shows one release; the full briefing lists the open ones.
 */
class Test_Releases extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'bt lead' );
		$this->dev  = new Actor( $this->lead->user_id, 'bt dev 1' );
		Projects::create( $this->lead, 'BT', 'BattleTech' );
		foreach ( array( array( 'Mechs walk on slopes', 'story' ), array( 'Launcher no longer crashes on start', 'bug' ), array( 'Tidy the build script', 'chore' ), array( 'Not in it', 'story' ) ) as $i => [ $t, $type ] ) {
			Stories::add( $this->lead, 'BT', $t, '', $type );
			Estimates::triage( $this->lead, 'BT-' . ( $i + 1 ), $type, 'Done when done.', '2', 'high', 'Small.', 'BT-0' );
		}
		foreach ( array( 'BT-1', 'BT-2', 'BT-3' ) as $k ) {
			Links::link( $this->lead, $k, 'release', '2026-12-02' );
		}
	}

	private function finish( string $key ): void {
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Did it.' );
		Workflow::move( $this->dev, $key, 'review' );
		Workflow::move( $this->lead, $key, 'done', 'Checked.' );
	}

	public function test_a_release_is_its_stories_with_notes_drafted_from_their_titles() {
		$r = Releases::get( $this->lead, 'BT', '2026-12-02' );
		$this->assertSame( array( 'BT-1', 'BT-2', 'BT-3' ), array_column( $r['stories'], 'key' ) );
		$this->assertNull( $r['shipped_at'] );
		$this->assertTrue( $r['drafted'] );
		$this->assertSame( "# 2026-12-02\n\n## New\n\n- Mechs walk on slopes (BT-1)\n\n## Fixed\n\n- Launcher no longer crashes on start (BT-2)\n\n## Other changes\n\n- Tidy the build script (BT-3)\n", $r['notes'] );
		$this->assertSame( array( 'BT-1', 'BT-2', 'BT-3' ), Releases::keys( $this->lead, 'BT', '2026-12-02' ) );
		$e = $this->refused( 'not_found', fn() => Releases::get( $this->lead, 'BT', 'v9' ) );
		$this->assertSame( 'BT has no release "v9": a story goes in one with link(key, release, its name).', $e->getMessage() );

		Links::link( $this->lead, 'BT-4', 'release', 'v1.0' );
		$this->assertSame( array( '2026-12-02', 'v1.0' ), array_column( Releases::list( $this->lead, 'BT' ), 'name' ), 'Both open, by name.' );
	}

	public function test_notes_can_be_edited_and_go_back_to_the_draft_when_emptied() {
		$r = Releases::set_notes( $this->lead, 'BT', '2026-12-02', "Walking on slopes.\r\nNo more crash." );
		$this->assertSame( array( false, "Walking on slopes.\nNo more crash." ), array( $r['drafted'], $r['notes'] ) );
		Links::link( $this->lead, 'BT-4', 'release', '2026-12-02' );
		$this->assertSame( "Walking on slopes.\nNo more crash.", Releases::get( $this->lead, 'BT', '2026-12-02' )['notes'], 'Written notes stay as written.' );
		$r = Releases::set_notes( $this->lead, 'BT', '2026-12-02', '  ' );
		$this->assertTrue( $r['drafted'] );
		$this->assertStringContainsString( '- Not in it (BT-4)', $r['notes'] );
		$this->refused( 'forbidden', fn() => Releases::set_notes( $this->member(), 'BT', '2026-12-02', 'Mine.' ) );
		$this->refused( 'invalid', fn() => Releases::set_notes( $this->lead, 'BT', '2026-12-02', str_repeat( 'x', 20001 ) ) );
		$this->refused( 'not_found', fn() => Releases::set_notes( $this->lead, 'BT', 'v9', 'Notes.' ) );
	}

	public function test_only_a_release_of_done_stories_ships_and_then_it_stays_as_it_went_out() {
		$this->refused( 'forbidden', fn() => Releases::ship( $this->member(), 'BT', '2026-12-02' ) );
		$this->finish( 'BT-1' );
		$e = $this->refused( 'not_done', fn() => Releases::ship( $this->lead, 'BT', '2026-12-02' ) );
		$this->assertSame( 'Only Done stories ship: 2026-12-02 has BT-2, BT-3 too. Finish them, or take them out of it (link with remove).', $e->getMessage() );
		$this->assertNull( Releases::get( $this->lead, 'BT', '2026-12-02' )['shipped_at'], 'Nothing changed.' );

		$this->finish( 'BT-2' );
		Links::link( $this->lead, 'BT-3', 'release', '2026-12-02', '', true );
		$r = Releases::ship( $this->lead, 'BT', '2026-12-02' );
		$this->assertNotNull( $r['shipped_at'] );
		$this->assertSame( array( 'bt lead', array( 'BT-1', 'BT-2' ) ), array( $r['shipped_by'], array_column( $r['stories'], 'key' ) ) );
		foreach ( array( 'BT-1', 'BT-2' ) as $k ) {
			$this->assertSame( 'Shipped in 2026-12-02.', end( Stories::get( $this->lead, $k, true )['timeline'] )['body'] );
		}
		$this->assertNotSame( 'Shipped in 2026-12-02.', end( Stories::get( $this->lead, 'BT-3', true )['timeline'] )['body'], 'Taken out before: not shipped.' );

		$this->refused( 'shipped', fn() => Releases::ship( $this->lead, 'BT', '2026-12-02' ) );
		$e = $this->refused( 'shipped', fn() => Links::link( $this->lead, 'BT-3', 'release', '2026-12-02' ) );
		$this->assertStringEndsWith( 'so what is in it stays as it went out: put BT-3 in the next release.', $e->getMessage() );
		$this->refused( 'shipped', fn() => Links::link( $this->lead, 'BT-1', 'release', '2026-12-02', '', true ) );
		Links::link( $this->lead, 'BT-1', 'release', '2026-12-02', 'The day\'s slot.' );
		$this->assertSame( 'The day\'s slot.', Stories::get( $this->lead, 'BT-1' )['links'][0]['note'], 'Its note can still change.' );
		Links::link( $this->lead, 'BT-3', 'release', '2026-12-03' );
		$this->assertSame( array( '2026-12-03', '2026-12-02' ), array_column( Releases::list( $this->lead, 'BT' ), 'name' ), 'The open one first, then the shipped ones.' );
	}

	public function test_the_full_briefing_lists_the_open_releases() {
		$this->finish( 'BT-1' );
		$b = Briefing::get( $this->lead, 'BT', true );
		$this->assertSame( array( array( 'name' => '2026-12-02', 'stories' => array( 'BT-1', 'BT-2', 'BT-3' ), 'not_done' => array( 'BT-2', 'BT-3' ) ) ), $b['releases'] );
		$this->assertArrayNotHasKey( 'releases', Briefing::get( $this->lead, 'BT' ), 'Only the full briefing.' );
		$this->finish( 'BT-2' );
		$this->finish( 'BT-3' );
		Releases::ship( $this->lead, 'BT', '2026-12-02' );
		$this->assertArrayNotHasKey( 'releases', Briefing::get( $this->lead, 'BT', true ), 'Shipped: not open.' );
	}

	public function test_the_releases_page_ships_and_the_board_shows_one_release() {
		wp_set_current_user( $this->lead->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$html = $page( '/p/BT/releases/' );
		$this->assertStringContainsString( '<h2>2026-12-02', $html );
		$this->assertStringContainsString( 'Launcher no longer crashes on start', $html );
		$this->assertStringContainsString( '## Fixed', $html, 'The drafted notes, to edit.' );
		$this->assertStringContainsString( 'disabled title="Only Done stories ship"', $html );
		$this->assertStringContainsString( '/p/BT/?release=2026-12-02', $html );

		$post = fn( array $p ) => DispatchTheme\post_redirect( 'releases', 'BT', $p + array( '_wpnonce' => wp_create_nonce( 'dispatch_release_BT' ), 'dispatch_form' => 'release', 'name' => '2026-12-02' ) );
		$this->assertStringContainsString( 'release_error=' . rawurlencode( 'Only Done stories ship' ), $post( array( 'do' => 'ship' ) ) );
		$this->assertStringContainsString( 'release_done=', $post( array( 'do' => 'notes', 'notes' => 'Edited.' ) ) );
		$this->assertSame( 'Edited.', Releases::get( $this->lead, 'BT', '2026-12-02' )['notes'] );
		foreach ( array( 'BT-1', 'BT-2', 'BT-3' ) as $k ) {
			$this->finish( $k );
		}
		$to = $post( array( 'do' => 'ship' ) );
		$this->assertStringContainsString( 'release_done=' . rawurlencode( '2026-12-02 is shipped: 3 stories went out.' ), $to );
		$this->assertStringContainsString( '/p/BT/releases/', $to );
		$this->assertStringContainsString( 'release_error=', DispatchTheme\post_redirect( 'releases', 'BT', array( '_wpnonce' => 'stale', 'dispatch_form' => 'release', 'name' => '2026-12-02', 'do' => 'ship' ) ) );
		$this->assertStringContainsString( 'shipped', $page( '/p/BT/releases/' ) );

		$one = $page( '/p/BT/?view=all&release=2026-12-02' );
		$this->assertStringContainsString( 'Mechs walk on slopes', $one );
		$this->assertStringNotContainsString( 'Not in it', $one );
		$this->assertStringContainsString( 'Not in it', $page( '/p/BT/?view=all' ) );
		$this->assertStringContainsString( 'Not here', $page( '/p/BT/?view=all&release=v9' ) );
	}
}
