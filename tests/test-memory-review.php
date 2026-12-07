<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Memory;
use Dispatch\Service\Projects;

/**
 * Reviewing a project's memories on the website (DSP-170, DSP-173): those not yet reviewed first, newest first, then
 * the reviewed ones, reviewed longest ago first; Keep marks one reviewed; Strike takes it out of the MEMORY.md the hook
 * writes for every agent on the project and keeps an agent's copy from coming back there, with an Undo; the waiting
 * count is on the board's header; the project's owner, or its lead, reviews them, and nobody else.
 */
class Test_Memory_Review extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $mac;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'dispatch lead' );
		$this->mac  = new Actor( $this->omar->user_id, 'dispatch dev 1' );
		Projects::create( $this->omar, 'DSP', 'Dispatch' );
		Projects::create( $this->omar, 'SHOP', 'Web Shop' );
	}

	/** Sets a memory's times, so the order doesn't hang on the clock's second. */
	private function times( int $id, array $times ): void {
		Db::update( 'memories', $times, array( 'id' => $id ) );
	}

	private function save( string $name, string $text, string $project = 'DSP', string $body = '' ): int {
		return Memory::save( $this->mac, $project, 'preference', $name, $text, $body )['id'];
	}

	public function test_not_yet_reviewed_come_first_newest_first_then_the_reviewed_reviewed_longest_ago_first() {
		$a = $this->save( 'a', 'Oldest, waiting.' );
		$b = $this->save( 'b', 'Newest, waiting.' );
		$c = $this->save( 'c', 'Kept last.' );
		$e = $this->save( 'e', 'Kept first.' );
		$this->times( $a, array( 'updated_at' => '2026-12-01 10:00:00' ) );
		$this->times( $b, array( 'updated_at' => '2026-12-03 10:00:00' ) );
		Memory::keep( $this->omar, $c );
		Memory::keep( $this->omar, $e );
		$this->times( $c, array( 'reviewed_at' => '2026-12-05 10:00:00', 'updated_at' => '2026-12-04 10:00:00' ) );
		$this->times( $e, array( 'reviewed_at' => '2026-12-02 10:00:00', 'updated_at' => '2026-11-01 10:00:00' ) );

		$r = Memory::review( $this->omar, 'DSP' );
		$this->assertSame( array( $b, $a ), array_column( $r['waiting'], 'id' ), 'Newest first.' );
		$this->assertSame( array( $e, $c ), array_column( $r['reviewed'], 'id' ), 'Reviewed longest ago first.' );
		$this->assertSame( 2, $r['count'] );
		$this->assertSame( array( 'DSP', 'Dispatch', true ), array( $r['project'], $r['name'], $r['can_review'] ) );
		$this->assertSame( 'dispatch dev 1', $r['waiting'][0]['by'], 'Who wrote it.' );

		$this->save( 'm', 'SHOP only.', 'SHOP' );
		$this->assertNotContains( 'm', array_column( Memory::review( $this->omar, 'DSP' )['waiting'], 'name' ), 'One project: its own only.' );
		$this->assertSame( array( 'm' ), array_column( array_merge( ...array_values( array_intersect_key( Memory::review( $this->omar, 'SHOP' ), array( 'waiting' => 1, 'reviewed' => 1 ) ) ) ), 'name' ), 'Nothing of another project\'s.' );
		$this->assertSame( array( array( 'DSP', 4, 2 ), array( 'SHOP', 1, 1 ) ), array_map( fn( $p ) => array( $p['project'], $p['count'], $p['waiting'] ), Memory::projects( $this->omar ) ) );
	}

	public function test_keep_leaves_the_top_and_a_change_to_what_it_says_brings_it_back() {
		$id = $this->save( 'tests', 'Gate on the exit code.' );
		$this->assertSame( 1, Memory::waiting( $this->omar, 'DSP' ) );
		$kept = Memory::keep( $this->omar, $id );
		$this->assertNotNull( $kept['reviewed_at'] );
		$this->assertSame( 0, Memory::waiting( $this->omar, 'DSP' ) );
		$this->assertSame( array( $id ), array_column( Memory::review( $this->omar, 'DSP' )['reviewed'], 'id' ) );
		$this->assertStringContainsString( 'Gate on the exit code.', Memory::file_text( $this->mac, 'DSP' ), 'Kept: still in MEMORY.md.' );

		Memory::save( $this->mac, 'DSP', 'preference', 'tests', 'Gate on the exit code.', '' );
		$this->assertSame( 0, Memory::waiting( $this->omar, 'DSP' ), 'Saved unchanged: still reviewed.' );
		Memory::save( new Actor( $this->member()->user_id, 'their dev' ), 'DSP', 'preference', 'tests', 'Gate on the exit code, always.', '' );
		$this->assertSame( 1, Memory::waiting( $this->omar, 'DSP' ), 'What it says changed, by anyone\'s agent: to review again.' );
	}

	public function test_strike_takes_it_out_of_memory_md_and_an_agents_copy_never_comes_back_until_undone() {
		$id   = $this->save( 'clutter', 'Something nobody needs.', 'DSP', "Something nobody needs.\n\nAt length." );
		$keep = $this->save( 'useful', 'Something useful.' );
		$this->times( $keep, array( 'updated_at' => '2026-12-01 10:00:00' ) );
		$this->assertStringContainsString( 'Something nobody needs.', Memory::file_text( $this->mac, 'DSP' ) );
		$this->assertContains( 'm' . $id . '.md', array_column( Memory::files( $this->mac, 'DSP' ), 'file' ) );

		$this->assertSame( array( 'struck' => $id ), Memory::strike( $this->omar, $id ) );
		$text = Memory::file_text( $this->mac, 'DSP' );
		$this->assertStringNotContainsString( 'Something nobody needs.', $text, 'Gone from the MEMORY.md the hook writes.' );
		$this->assertStringContainsString( 'Something useful.', $text );
		$this->assertNotContains( 'm' . $id . '.md', array_column( Memory::files( $this->mac, 'DSP' ), 'file' ), 'Its file is no longer sent.' );
		$this->assertSame( 1, Memory::waiting( $this->omar, 'DSP' ) );

		// The old file is still on disk (the hook deletes none): an agent writing it again is told, and nothing is kept.
		$topic = "---\nname: clutter\ndescription: Something nobody needs.\ntype: feedback\n---\n\nAgain.\n";
		$done  = Memory::filed( $this->mac, 'DSP', 'm' . $id . '.md', $topic )['done'];
		$this->assertStringContainsString( "m$id clutter was struck from DSP's memories on", $done[0] );
		$other = new Actor( $this->member()->user_id, 'their dev' );
		$this->assertStringContainsString( 'so it is not kept again', Memory::filed( $other, 'DSP', 'clutter.md', $topic )['done'][0], 'Blocked for every agent on the project, whoever\'s session.' );
		$done = Memory::filed( $this->mac, 'DSP', 'MEMORY.md', $text . "- clutter: Something nobody needs.\n" )['done'];
		$this->assertStringContainsString( 'so it is not kept again', $done[0], 'Nor as a new line in MEMORY.md.' );
		$this->assertSame( array( $keep ), array_column( Memory::all( $this->mac, 'DSP' ), 'id' ) );
		$this->assertCount( 1, Memory::filed( $this->mac, 'SHOP', 'clutter.md', $topic )['done'], 'Another project\'s own clutter is its own.' );
		$this->assertContains( 'clutter', array_column( Memory::all( $this->mac, 'SHOP' ), 'name' ) );

		$r = Memory::review( $this->omar, 'DSP' );
		$this->assertSame( array( $id, $keep ), array_column( $r['waiting'], 'id' ), 'Struck just now: still in its place, for its Undo.' );
		$this->assertNotNull( $r['waiting'][0]['struck_at'] );
		$this->assertSame( 1, $r['count'], 'Not counted.' );

		Memory::unstrike( $this->omar, $id );
		$this->assertStringContainsString( 'Something nobody needs.', Memory::file_text( $this->mac, 'DSP' ), 'Undo: back in MEMORY.md.' );
		$this->assertSame( 2, Memory::waiting( $this->omar, 'DSP' ) );
		$this->assertNull( Memory::review( $this->omar, 'DSP' )['waiting'][0]['struck_at'] );

		Memory::strike( $this->omar, $id );
		$this->times( $id, array( 'struck_at' => gmdate( 'Y-m-d H:i:s', time() - ( Memory::UNDO_MINUTES + 1 ) * 60 ) ) );
		$this->assertSame( array( $keep ), array_column( Memory::review( $this->omar, 'DSP' )['waiting'], 'id' ), 'Past the Undo\'s minutes, gone from the page.' );
	}

	public function test_a_deleted_line_asks_the_owner_and_stays_until_struck() { // DSP-175
		$other = new Actor( $this->member()->user_id, 'their dev' );
		$tabs  = $this->save( 'tabs', 'Tabs in PHP.' );
		$new   = $this->save( 'new', 'Newest, waiting.' );
		$this->times( $tabs, array( 'updated_at' => '2026-12-01 10:00:00' ) );
		Memory::keep( $this->omar, $tabs );
		$text = Memory::file_text( $other, 'DSP' );
		$gone = preg_replace( '/^- m' . $tabs . ' · tabs: .*\n/mu', '', $text );
		$this->assertNotSame( $text, $gone );

		$out = Memory::filed( $other, 'DSP', 'MEMORY.md', $gone );
		$this->assertSame( array( "m$tabs tabs: the owner is asked to remove it; it stays in MEMORY.md until they strike it on DSP's Memories page." ), $out['done'] );
		$this->assertSame( $text, $out['text'], 'Written back with its line: nothing is forgotten.' );
		$this->assertSame( $text, Memory::file_text( $this->mac, 'DSP' ), 'Still in every agent\'s MEMORY.md.' );
		$r = Memory::review( $this->omar, 'DSP' );
		$this->assertSame( array( $tabs, $new ), array_column( $r['waiting'], 'id' ), 'Back to the top of the page, even above a newer one, though it was kept.' );
		$this->assertSame( 'their dev', $r['waiting'][0]['removal']['by'] );
		$this->assertSame( 2, Memory::waiting( $this->omar, 'DSP' ) );
		$this->assertSame( array( "m$tabs tabs: its removal is already asked; it stays in MEMORY.md until they strike it on DSP's Memories page." ), Memory::filed( $this->mac, 'DSP', 'MEMORY.md', $gone )['done'], 'Asked again: once is enough.' );
		$this->assertSame( 'their dev', Memory::review( $this->omar, 'DSP' )['waiting'][0]['removal']['by'], 'Still the first ask.' );

		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( int $user ): string {
			wp_set_current_user( $user );
			$this->go_to( home_url( '/memory/?project=DSP' ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$html = $page( $this->omar->user_id );
		$this->assertMatchesRegularExpression( '#<article class="panel mr-box mr-asked" id="m' . $tabs . '">\s*<p class="mr-ask"><b>their dev asked to remove this</b> [^<]*\. Strike it to remove it for every agent, or keep it\.</p>#', $html, 'The ask shows plainly, first in its box.' );
		$this->assertStringContainsString( 'data-tool="strike_memory" data-fixed="' . esc_attr( wp_json_encode( array( 'id' => $tabs ) ) ) . '"', $html );
		$this->assertStringContainsString( 'It stays until the owner strikes it.', $page( $other->user_id ) );

		Memory::keep( $this->omar, $tabs );
		$this->assertNull( array_column( Memory::all( $this->omar, 'DSP' ), 'removal', 'id' )[ $tabs ], 'Kept: the ask is turned down.' );
		$this->assertSame( 1, Memory::waiting( $this->omar, 'DSP' ) );
		Memory::filed( $other, 'DSP', 'MEMORY.md', $gone );
		Memory::strike( $this->omar, $tabs );
		$this->assertStringNotContainsString( '· tabs: ', Memory::file_text( $other, 'DSP' ), 'Struck: gone from every agent\'s MEMORY.md.' );
	}

	public function test_undo_is_only_for_a_struck_one() {
		$id = $this->save( 'tabs', 'Tabs in PHP.' );
		Memory::strike( $this->omar, $id );
		$this->times( $id, array( 'struck_at' => null ) ); // forgotten but not struck, as an older Dispatch left an agent's deleted line
		$this->expectException( \Dispatch\Error::class );
		Memory::unstrike( $this->omar, $id );
	}

	public function test_undo_refuses_when_one_with_its_name_is_back() {
		$id = $this->save( 'tabs', 'Tabs in PHP.' );
		$this->times( $id, array( 'forgotten_at' => Db::now() ) ); // forgotten as an older Dispatch did when an agent deleted its line
		$new = $this->save( 'tabs', 'Spaces now.' ); // written again before it was struck, as an older Dispatch allowed
		$this->times( $id, array( 'struck_at' => Db::now() ) );
		try {
			Memory::unstrike( $this->omar, $id );
			$this->fail( 'Undo beside a newer one with the same name.' );
		} catch ( \Dispatch\Error $e ) {
			$this->assertStringContainsString( "m$new has the same name there now", $e->getMessage() );
		}
	}

	public function test_only_the_owner_or_the_lead_reviews_them_and_everyone_on_the_project_sees_the_same() {
		$theirs = new Actor( $this->member()->user_id, 'their dev' );
		$mine   = $this->save( 'mine', 'Mine.' );
		$id     = Memory::save( $theirs, 'DSP', 'preference', 'theirs', 'Theirs.', '' )['id'];
		$this->assertSame( array( 'theirs', 'mine' ), array_column( Memory::review( $theirs, 'DSP' )['waiting'], 'name' ), 'One list for the project, whoever wrote each.' );
		$this->assertSame( Memory::review( $this->omar, 'DSP' )['waiting'], Memory::review( $theirs, 'DSP' )['waiting'] );
		$this->assertSame( 2, Memory::waiting( $theirs, 'DSP' ) );
		$this->assertFalse( Memory::review( $theirs, 'DSP' )['can_review'] );
		foreach ( array( 'keep', 'strike' ) as $do ) {
			$this->assertStringContainsString( 'Only DSP\'s owner, or its lead at the owner\'s word, reviews its memories.', $this->refused( 'forbidden', fn() => Memory::$do( $theirs, $id ) )->getMessage(), "$do: not the owner, even on their own." );
		}
		Memory::strike( $this->omar, $mine );
		$this->refused( 'forbidden', fn() => Memory::unstrike( $theirs, $mine ) );

		$this->refused( 'forbidden', fn() => Memory::keep( new Actor( $this->omar->user_id, 'dispatch dev 1 / helper' ), $id ) ); // never a helper, even with no lead
		Projects::update( $this->omar, 'DSP', array( 'lead' => 'dispatch lead' ) );
		$this->assertFalse( Memory::review( $this->mac, 'DSP' )['can_review'], 'With a lead, the owner\'s other agents don\'t.' );
		$this->refused( 'forbidden', fn() => Memory::keep( $this->mac, $id ) );
		$this->refused( 'forbidden', fn() => Memory::keep( new Actor( $this->omar->user_id, 'dispatch lead / helper' ), $id ) );
		$this->assertNotNull( Memory::keep( $this->omar, $id )['reviewed_at'], 'The lead does.' );
		$this->assertTrue( Memory::review( new Actor( $this->omar->user_id, 'web', Actor::FROM_BROWSER ), 'DSP' )['can_review'], 'The owner on the page does.' );
		$this->assertSame( 0, Memory::waiting( $theirs, 'DSP' ) );

		Projects::update( $this->omar, 'SHOP', array( 'private' => true ) );
		$hidden = $this->save( 'hidden', 'Hidden.', 'SHOP' );
		$this->refused( 'not_found', fn() => Memory::review( $theirs, 'SHOP' ) );
		$this->assertStringContainsString( "There is no memory m$hidden in a project you see.", $this->refused( 'not_found', fn() => Memory::keep( $theirs, $hidden ) )->getMessage(), 'Not even that it exists.' );
	}

	public function test_the_page_shows_big_boxes_in_order_with_keep_strike_and_undo_and_the_board_the_count() {
		$old = $this->save( 'old', 'An older one waiting.' );
		$new = $this->save( 'new', 'A newer one waiting.' );
		$gone = $this->save( 'gone', 'One just struck.' );
		$this->times( $old, array( 'updated_at' => '2026-12-01 10:00:00' ) );
		$this->times( $gone, array( 'updated_at' => '2026-11-01 10:00:00' ) );
		$kept = $this->save( 'kept', 'One kept.' );
		Memory::keep( $this->omar, $kept );
		Memory::strike( $this->omar, $gone );

		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( $this->omar->user_id );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$html = $page( '/memory/?project=DSP' );
		$this->assertStringContainsString( 'Dispatch memories <small>2 to review</small>', $html );
		$order = array_map( fn( $t ) => strpos( $html, $t ), array( 'A newer one waiting.', 'An older one waiting.', 'One just struck.', 'Reviewed', 'One kept.' ) );
		$sorted = $order;
		sort( $sorted );
		$this->assertSame( $sorted, $order, 'Waiting newest first, then the reviewed.' );
		$this->assertStringContainsString( 'class="mr-text">A newer one waiting.</p>', $html, 'The text in large type.' );
		$this->assertStringContainsString( 'written by dispatch dev 1', $html );
		$fixed = fn( int $id ) => esc_attr( wp_json_encode( array( 'id' => $id ) ) );
		$this->assertStringContainsString( 'data-tool="keep_memory" data-fixed="' . $fixed( $new ) . '"', $html );
		$this->assertStringContainsString( 'data-tool="strike_memory" data-fixed="' . $fixed( $new ) . '"', $html );
		$this->assertStringNotContainsString( 'data-tool="keep_memory" data-fixed="' . $fixed( $kept ) . '"', $html, 'Kept already.' );
		$this->assertStringContainsString( '<s>One just struck.</s>', $html );
		$this->assertStringContainsString( 'data-tool="unstrike_memory" data-fixed="' . $fixed( $gone ) . '"', $html );
		$this->assertStringNotContainsString( 'everywhere', $html );
		$this->assertStringNotContainsString( 'One kept.', $page( '/memory/?project=SHOP' ), 'Not another project\'s.' );

		wp_set_current_user( $this->member()->user_id );
		$theirs = $page( '/memory/?project=DSP' );
		$this->assertStringContainsString( 'A newer one waiting.', $theirs, 'Another person sees the same memories.' );
		$this->assertStringContainsString( esc_html( 'The project\'s owner reviews them.' ), $theirs );
		$this->assertStringNotContainsString( 'data-tool="keep_memory"', $theirs, 'Without Keep or Strike.' );
		$this->assertStringNotContainsString( 'data-tool="strike_memory"', $theirs );
		$this->assertStringNotContainsString( 'data-tool="unstrike_memory"', $theirs );
		wp_set_current_user( $this->omar->user_id );

		$board = $page( '/p/DSP/' );
		$button = fn( string $label ) => '#>Core memory · \d+</a>\s*<a class="button small ideasbutton downloadsbutton memorybutton" href="' . preg_quote( esc_url( home_url( '/memory/?project=DSP' ) ), '#' ) . '">' . $label . '</a>#';
		$this->assertMatchesRegularExpression( $button( 'Memories · 2 to review' ), $board, 'Right after Core memory, with the count.' );
		Memory::keep( $this->omar, $new );
		Memory::keep( $this->omar, $old );
		$board = $page( '/p/DSP/' );
		$this->assertMatchesRegularExpression( $button( 'Memories' ), $board, 'None waiting: still there, right after Core memory, without a count.' );
		$this->assertStringNotContainsString( 'to review</a>', $board );
	}

	public function test_the_page_calls_are_not_agent_tools() {
		foreach ( array( 'keep_memory', 'strike_memory', 'unstrike_memory' ) as $tool ) {
			$this->assertArrayNotHasKey( $tool, Abilities::tools(), "$tool is for the page." );
		}
		$id = $this->save( 'x', 'Something.' );
		wp_set_current_user( $this->mac->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->mac->agent;
		foreach ( array( 'keep_memory', 'strike_memory', 'unstrike_memory' ) as $tool ) {
			$this->assertNotWPError( wp_get_ability( Abilities::ability_name( $tool ) )->execute( array( 'id' => $id ) ), $tool );
		}
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotNull( Memory::all( $this->mac, 'DSP' )[0]['reviewed_at'] );
	}

	public function test_who_wrote_each_one_already_there_comes_from_its_history() {
		$id = $this->save( 'x', 'Something.' );
		Memory::save( new Actor( $this->omar->user_id, 'pc dev' ), 'DSP', 'preference', 'x', 'Something else.', '' );
		$lone = $this->save( 'y', 'No history.' );
		Db::update( 'memories', array( 'created_by_agent' => '' ), array( 'user_id' => $this->omar->user_id ) );
		global $wpdb;
		$wpdb->delete( \Dispatch\Schema::table( 'history' ), array( 'object_type' => 'memory', 'object_id' => $lone ) );
		Memory::fill_writers();
		$by = array_column( Memory::all( $this->mac, 'DSP' ), 'by', 'id' );
		$this->assertSame( 'dispatch dev 1', $by[ $id ], 'Its writer, not who changed it last.' );
		$this->assertSame( 'dispatch dev 1', $by[ $lone ], 'No history: who changed it last.' );
	}
}
