<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\CoreMemory;
use Dispatch\Service\Projects;

/**
 * A project's Dispatch core memory (DSP-167): item 1, the permission rule, on every project and fixed first; up to
 * 100 items of 200 characters, with the aim of 10 said past it; changed with the core_memory tool only by the owner
 * or the project's lead, never a helper, each change with the owner's words as permission; and its page.
 */
class Test_Core_Memory extends Dispatch_TestCase {

	private Actor $omar;  // the owner, on the website
	private Actor $lead;  // the project's lead, one of Omar's sessions
	private Actor $dev;   // another of Omar's sessions
	private Actor $other; // a member the project is shared with

	const OK = 'Omar, in chat, 2026-12-05: add it';

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->omar  = new Actor( $this->owner()->user_id, 'web', Actor::FROM_BROWSER );
		$this->lead  = new Actor( $this->omar->user_id, 'wiki lead' );
		$this->dev   = new Actor( $this->omar->user_id, 'wiki dev 1' );
		$this->other = $this->member( 'wiki dev 2' );
		Projects::create( $this->omar, 'WIKI', 'Team Wiki' );
		Projects::share( $this->omar, 'WIKI', (string) get_userdata( $this->other->user_id )->user_login );
		Projects::update( $this->omar, 'WIKI', array( 'lead' => 'wiki lead' ) );
	}

	private function change( Actor $who, array $change ): array {
		return CoreMemory::change( $who, 'WIKI', $change + array( 'permission' => self::OK ) );
	}

	/** The items' texts in order; and their places in the table are exactly 1, 2, 3 and on, none shared. */
	private function texts( ?Actor $who = null ): array {
		$places = array_map( 'intval', array_column( Db::rows( "SELECT c.position FROM {core_memory} c JOIN {projects} p ON p.id = c.project_id WHERE p.pkey = 'WIKI' ORDER BY c.position" ), 'position' ) );
		$this->assertNotEmpty( $places, 'Item 1 at least.' );
		$this->assertSame( range( 1, count( $places ) ), $places );
		return array_column( CoreMemory::list( $who ?? $this->other, 'WIKI' )['core_memory'], 'text' );
	}

	/** Runs a tool as a logged-in user sending this agent name, the way an MCP call does. */
	private function tool( Actor $who, string $tool, array $input ) {
		wp_set_current_user( $who->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $who->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		return $out;
	}

	public function test_every_project_has_item_1_first_new_and_old() {
		$this->assertSame( array( CoreMemory::FIRST ), $this->texts(), 'A new project has item 1 at once.' );
		$list = CoreMemory::list( $this->other, 'WIKI' );
		$this->assertSame( array( array( 'n' => 1, 'text' => CoreMemory::FIRST, 'fixed' => true ) ), array_map( fn( $i ) => array_intersect_key( $i, array_flip( array( 'n', 'text', 'fixed' ) ) ), $list['core_memory'] ) );
		$this->assertSame( "Only edit the Dispatch core memories or presets with the user's explicit permission", CoreMemory::FIRST );
		$this->assertSame( 1, $list['count'] );
		$this->assertArrayNotHasKey( 'over_aim', $list );

		// A project from before (schema 43's step): no item 1 yet, and an item already there goes one place down.
		$pid = (int) Db::value( "SELECT id FROM {projects} WHERE pkey = 'WIKI'" );
		$this->change( $this->lead, array( 'do' => 'add', 'text' => 'Tests are headless.' ) );
		Db::delete( 'core_memory', array( 'project_id' => $pid, 'fixed' => 1 ) );
		Db::update( 'core_memory', array( 'position' => 1 ), array( 'project_id' => $pid ) );
		CoreMemory::seed(); // schema 43's step (test-schema runs the upgrade itself)
		CoreMemory::seed(); // twice is the same as once
		$this->assertSame( array( CoreMemory::FIRST, 'Tests are headless.' ), $this->texts() );
		$this->assertSame( 1, (int) Db::value( 'SELECT COUNT(*) FROM {core_memory} WHERE project_id = %d AND fixed = 1', $pid ) );
	}

	public function test_items_are_added_reworded_moved_and_removed_in_order_with_who_and_a_history() {
		$out = $this->change( $this->lead, array( 'do' => 'add', 'text' => "  Docs go in docs/,\n not   comments.  " ) );
		$this->assertSame( 'Added item 2.', $out['did'] );
		$this->assertSame( array( 'n' => 2, 'text' => 'Docs go in docs/, not comments.', 'by' => array( 'user' => get_userdata( $this->omar->user_id )->display_name, 'agent' => 'wiki lead' ) ), array_diff_key( $out['core_memory'][1], array( 'at' => 1 ) ) );
		$this->change( $this->lead, array( 'do' => 'add', 'text' => 'Log discoveries in discoveries.md.' ) );
		$this->change( $this->omar, array( 'do' => 'add', 'text' => 'Tests are headless in streaming hours.', 'to' => 2, 'permission' => '' ) );
		$this->assertSame( array( CoreMemory::FIRST, 'Tests are headless in streaming hours.', 'Docs go in docs/, not comments.', 'Log discoveries in discoveries.md.' ), $this->texts() );

		$this->assertSame( 'Moved item 4 to 2.', $this->change( $this->lead, array( 'do' => 'move', 'n' => 4, 'to' => 2 ) )['did'] );
		$this->assertSame( array( CoreMemory::FIRST, 'Log discoveries in discoveries.md.', 'Tests are headless in streaming hours.', 'Docs go in docs/, not comments.' ), $this->texts() );
		$this->change( $this->lead, array( 'do' => 'move', 'n' => 2, 'to' => 4 ) );
		$this->assertSame( array( CoreMemory::FIRST, 'Tests are headless in streaming hours.', 'Docs go in docs/, not comments.', 'Log discoveries in discoveries.md.' ), $this->texts() );

		$this->assertSame( 'Reworded item 3.', $this->change( $this->lead, array( 'do' => 'edit', 'n' => 3, 'text' => 'Docs go in docs/; comments are for what matters.' ) )['did'] );
		$this->assertSame( 'Removed item 2.', $this->change( $this->lead, array( 'do' => 'remove', 'n' => 2 ) )['did'] );
		$this->assertSame( array( CoreMemory::FIRST, 'Docs go in docs/; comments are for what matters.', 'Log discoveries in discoveries.md.' ), $this->texts() );

		$h = CoreMemory::page( $this->omar, 'WIKI' )['history'];
		$this->assertSame( 'Removed "Tests are headless in streaming hours."', $h[0]['what'] );
		$this->assertSame( self::OK, $h[0]['permission'] );
		$this->assertSame( 'Reworded "Docs go in docs/, not comments." to "Docs go in docs/; comments are for what matters."', $h[1]['what'] );
		$this->assertSame( 'Moved item 2 to 4', $h[2]['what'] );
		$owner_add = array_values( array_filter( $h, fn( $x ) => 'Added "Tests are headless in streaming hours."' === $x['what'] ) )[0];
		$this->assertSame( get_userdata( $this->omar->user_id )->display_name . ', on the website', $owner_add['permission'], 'The owner on the website is the permission.' );
		$this->assertSame( 'web', $owner_add['by']['agent'] );
	}

	public function test_the_limits_200_characters_100_items_and_the_aim_of_10() {
		$this->change( $this->lead, array( 'do' => 'add', 'text' => str_repeat( 'é', 200 ) ) );
		$e = $this->refused( 'core_memory_too_long', fn() => $this->change( $this->lead, array( 'do' => 'add', 'text' => str_repeat( 'a', 201 ) ) ) );
		$this->assertStringContainsString( 'That item is 201 characters; a Dispatch core memory item is 200 or less.', $e->getMessage() );
		$this->refused( 'core_memory_too_long', fn() => $this->change( $this->lead, array( 'do' => 'edit', 'n' => 2, 'text' => str_repeat( 'b', 201 ) ) ) );
		$this->refused( 'invalid', fn() => $this->change( $this->lead, array( 'do' => 'add', 'text' => '   ' ) ) );
		$e = $this->refused( 'core_memory_duplicate', fn() => $this->change( $this->lead, array( 'do' => 'add', 'text' => strtoupper( CoreMemory::FIRST ) ) ) );
		$this->assertStringContainsString( 'Item 1 already says that.', $e->getMessage() );

		for ( $i = 3; $i <= 10; $i++ ) {
			$out = $this->change( $this->lead, array( 'do' => 'add', 'text' => "Rule $i." ) );
		}
		$this->assertSame( 10, $out['count'] );
		$this->assertArrayNotHasKey( 'over_aim', $out, 'Ten is the aim, not past it.' );
		$out = $this->change( $this->lead, array( 'do' => 'add', 'text' => 'Rule 11.' ) );
		$this->assertSame( 11, $out['count'], 'Past 10 is not refused.' );
		$this->assertSame( '11 items in the Dispatch core memory; the aim is 10 or fewer. Merge or remove some when the owner agrees.', $out['over_aim'] );
		for ( $i = 12; $i <= 100; $i++ ) {
			$this->change( $this->lead, array( 'do' => 'add', 'text' => "Rule $i." ) );
		}
		$e = $this->refused( 'core_memory_full', fn() => $this->change( $this->lead, array( 'do' => 'add', 'text' => 'Rule 101.' ) ) );
		$this->assertStringContainsString( 'has 100 items, the most it holds', $e->getMessage() );
		$this->assertSame( 100, CoreMemory::list( $this->other, 'WIKI' )['count'] );
	}

	public function test_item_1_cant_be_reworded_moved_or_removed_and_nothing_goes_above_it() {
		$this->change( $this->lead, array( 'do' => 'add', 'text' => 'Rule 2.' ) );
		foreach ( array( array( 'do' => 'edit', 'n' => 1, 'text' => 'Anything goes.' ), array( 'do' => 'remove', 'n' => 1 ), array( 'do' => 'move', 'n' => 1, 'to' => 2 ) ) as $c ) {
			$e = $this->refused( 'core_memory_fixed', fn() => $this->change( $this->lead, $c ) );
			$this->assertStringContainsString( 'Item 1 of the Dispatch core memory is fixed', $e->getMessage() );
		}
		$this->refused( 'core_memory_fixed', fn() => $this->change( $this->omar, array( 'do' => 'remove', 'n' => 1 ) ) );
		$this->refused( 'invalid', fn() => $this->change( $this->lead, array( 'do' => 'move', 'n' => 2, 'to' => 1 ) ) );
		$this->refused( 'invalid', fn() => $this->change( $this->lead, array( 'do' => 'add', 'text' => 'Rule 0.', 'to' => 1 ) ) );
		$this->refused( 'invalid', fn() => $this->change( $this->lead, array( 'do' => 'remove', 'n' => 3 ) ) );
		$this->assertSame( array( CoreMemory::FIRST, 'Rule 2.' ), $this->texts() );
	}

	public function test_a_change_needs_the_owners_words_as_permission() {
		$e = $this->refused( 'permission_required', fn() => CoreMemory::change( $this->lead, 'WIKI', array( 'do' => 'add', 'text' => 'Rule 2.' ) ) );
		$this->assertStringContainsString( "needs permission: the owner's words that asked for it", $e->getMessage() );
		$this->refused( 'permission_required', fn() => CoreMemory::change( $this->lead, 'WIKI', array( 'do' => 'add', 'text' => 'Rule 2.', 'permission' => '   ' ) ) );
		$this->assertSame( array( CoreMemory::FIRST ), $this->texts() );
	}

	public function test_only_the_owner_or_the_lead_changes_it_never_a_helper_or_anyone_else() {
		$add = array( 'do' => 'add', 'text' => 'Rule 2.' );
		$e   = $this->refused( 'forbidden', fn() => $this->change( $this->dev, $add ) );
		$this->assertStringContainsString( "Only WIKI's owner or its lead (wiki lead) changes its Dispatch core memory", $e->getMessage() );
		$e = $this->refused( 'forbidden', fn() => $this->change( new Actor( $this->omar->user_id, 'wiki lead / dev 1' ), $add ) );
		$this->assertStringContainsString( 'A helper never changes', $e->getMessage() );
		$this->refused( 'forbidden', fn() => $this->change( $this->other, $add ) );
		$this->refused( 'forbidden', fn() => $this->change( new Actor( $this->other->user_id, 'web', Actor::FROM_BROWSER ), $add ) );
		// An agent calling itself "web" is still an agent, not the owner on the website.
		$this->refused( 'forbidden', fn() => $this->change( new Actor( $this->omar->user_id, 'web' ), $add ) );
		$this->assertSame( array( CoreMemory::FIRST ), $this->texts() );

		// With no lead named, the owner's own sessions act as its lead; a helper still never.
		Projects::update( $this->omar, 'WIKI', array( 'lead' => '' ) );
		$this->change( $this->dev, $add );
		$this->refused( 'forbidden', fn() => $this->change( new Actor( $this->omar->user_id, 'wiki dev 1 / scout' ), array( 'do' => 'add', 'text' => 'Rule 3.' ) ) );
		$this->refused( 'forbidden', fn() => $this->change( $this->other, array( 'do' => 'add', 'text' => 'Rule 3.' ) ) );
		$this->assertSame( array( CoreMemory::FIRST, 'Rule 2.' ), $this->texts() );
	}

	/**
	 * Through the core_memory tool: no do lists it for anyone who sees the project; a change keeps the owner-or-lead
	 * rule, though update_project lets any writer change the description.
	 */
	public function test_the_core_memory_tool_lists_for_anyone_and_changes_only_for_the_owner_or_lead() {
		$this->assertIsArray( $this->tool( $this->other, 'update_project', array( 'project' => 'WIKI', 'description' => 'Furniture.' ) ), 'A member may change the description.' );
		$add = array( 'project' => 'WIKI', 'do' => 'add', 'text' => 'Rule 2.', 'permission' => self::OK );
		$out = $this->tool( $this->other, 'core_memory', $add );
		$this->assertWPError( $out );
		$this->assertStringContainsString( "Only WIKI's owner or its lead", $out->get_error_message() );
		$this->assertWPError( $this->tool( new Actor( $this->omar->user_id, 'wiki lead' ), 'core_memory', array( 'helper' => 'dev 1' ) + $add ), 'A helper of the lead.' );
		$this->assertWPError( $this->tool( $this->dev, 'core_memory', $add ) );

		$this->assertSame( 'Added item 2.', $this->tool( $this->lead, 'core_memory', $add )['did'] );
		$out = $this->tool( $this->lead, 'core_memory', array( 'do' => 'move', 'n' => 2, 'to' => 2 ) + $add );
		$this->assertSame( 'Moved item 2 to 2.', $out['did'] );
		$this->assertWPError( $this->tool( $this->lead, 'core_memory', array( 'project' => 'WIKI', 'do' => 'add', 'text' => 'Rule 3.' ) ), 'No permission.' );

		$b = $this->tool( $this->other, 'core_memory', array( 'project' => 'WIKI' ) );
		$this->assertSame( array( 'WIKI', 2, array( CoreMemory::FIRST, 'Rule 2.' ) ), array( $b['project'], $b['count'], array_column( $b['core_memory'], 'text' ) ) );
	}

	public function test_the_page_lists_it_and_lets_only_the_owner_change_it_and_the_board_has_its_button() {
		$this->change( $this->lead, array( 'do' => 'add', 'text' => 'Docs go in docs/ & not <comments>.' ) );
		$this->change( $this->lead, array( 'do' => 'add', 'text' => 'Rule 3.' ) );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		wp_set_current_user( $this->omar->user_id );
		$html = $page( '/p/WIKI/core-memory/' );
		$this->assertStringContainsString( '3 items · aim 10 or fewer', $html );
		$this->assertStringContainsString( esc_html( CoreMemory::FIRST ), $html );
		$this->assertStringContainsString( 'Docs go in docs/ &amp; not &lt;comments&gt;.', $html, 'Escaped.' );
		$this->assertStringContainsString( '<span class="tag">fixed</span>', $html );
		$fixed = fn( array $c ) => esc_attr( wp_json_encode( array( 'project' => 'WIKI' ) + $c ) );
		foreach ( array( array( 'do' => 'add' ), array( 'do' => 'edit', 'n' => 2 ), array( 'do' => 'remove', 'n' => 3 ), array( 'do' => 'move', 'n' => 3, 'to' => 2 ), array( 'do' => 'move', 'n' => 2, 'to' => 3 ) ) as $c ) {
			$this->assertStringContainsString( 'data-tool="core_memory" data-fixed="' . $fixed( $c ) . '"', $html, wp_json_encode( $c ) );
		}
		foreach ( array( array( 'do' => 'edit', 'n' => 1 ), array( 'do' => 'remove', 'n' => 1 ), array( 'do' => 'move', 'n' => 2, 'to' => 1 ) ) as $c ) {
			$this->assertStringNotContainsString( $fixed( $c ), $html, 'Item 1 has no controls.' );
		}
		$this->assertStringContainsString( 'name="text" required maxlength="200"', $html );
		$this->assertStringContainsString( 'Permission: ' . self::OK, $html, 'The changes, with their permission.' );

		$board = $page( '/p/WIKI/' );
		$this->assertStringContainsString( '<a class="button small ideasbutton downloadsbutton" href="' . home_url( '/p/WIKI/core-memory/' ) . '">Core memory · 3</a>', $board );

		wp_set_current_user( $this->other->user_id );
		$html = $page( '/p/WIKI/core-memory/' );
		$this->assertStringContainsString( 'Docs go in docs/', $html, 'Anyone who sees the project reads it.' );
		$this->assertStringNotContainsString( 'data-tool="core_memory"', $html, 'Only the owner changes it.' );
		$this->assertStringContainsString( esc_html( "Only the project's owner and its lead change it." ), $html );
	}
}
