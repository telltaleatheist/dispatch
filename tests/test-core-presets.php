<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\CoreMemory;
use Dispatch\Service\Projects;

/**
 * Core memory presets (DSP-169): an owner's named lists of core memory items, made and edited through the core_memory
 * tool with preset; added to a project by copying (to the end, duplicates skipped, the project's own afterward); the
 * ones marked for new projects copied into each new project after item 1, in order; owner or lead only, with
 * permission; each owner's apart; and the Presets page.
 */
class Test_Core_Presets extends Dispatch_TestCase {

	private Actor $omar;     // the site's owner, on the website
	private Actor $lead;     // WIKI's lead, one of Omar's sessions
	private Actor $dev;      // another of Omar's sessions
	private Actor $veronica; // a Dispatch user with projects of her own, WIKI shared with her

	const OK = 'Omar, in chat, 2026-12-06: do it';

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->omar     = new Actor( $this->owner()->user_id, 'web', Actor::FROM_BROWSER );
		$this->lead     = new Actor( $this->omar->user_id, 'wiki lead' );
		$this->dev      = new Actor( $this->omar->user_id, 'wiki dev 1' );
		$this->veronica = $this->member( 'vic lead' );
		Projects::create( $this->omar, 'WIKI', 'Team Wiki' );
		Projects::create( $this->omar, 'MW', 'Maps' );
		Projects::share( $this->omar, 'WIKI', (string) get_userdata( $this->veronica->user_id )->user_login );
		Projects::update( $this->omar, 'WIKI', array( 'lead' => 'wiki lead' ) );
	}

	private function cm( Actor $who, array $in, string $project = 'WIKI' ): array {
		return CoreMemory::change( $who, $project, $in + array( 'permission' => self::OK ) );
	}

	private function preset( string $name, array $items, ?Actor $who = null, string $project = 'WIKI' ): void {
		$who = $who ?? $this->lead;
		$this->cm( $who, array( 'do' => 'new_preset', 'preset' => $name ), $project );
		foreach ( $items as $text ) {
			$this->cm( $who, array( 'do' => 'add', 'preset' => $name, 'text' => $text ), $project );
		}
	}

	private function texts( string $project = 'WIKI' ): array {
		$places = array_map( 'intval', array_column( Db::rows( 'SELECT c.position FROM {core_memory} c JOIN {projects} p ON p.id = c.project_id WHERE p.pkey = %s ORDER BY c.position', $project ), 'position' ) );
		$this->assertSame( range( 1, count( $places ) ), $places, 'Places are 1, 2, 3 and on.' );
		return array_column( CoreMemory::list( $this->omar, $project )['core_memory'], 'text' );
	}

	private function items( string $name, string $project = 'WIKI' ): array {
		$p = CoreMemory::list( $this->omar, $project, $name )['preset'];
		$places = array_map( 'intval', array_column( Db::rows( 'SELECT i.position FROM {core_preset_items} i JOIN {core_presets} p ON p.id = i.preset_id WHERE p.name = %s AND p.owner_user = %d ORDER BY i.position', $p['name'], $this->omar->user_id ), 'position' ) );
		$this->assertSame( $places ? range( 1, count( $places ) ) : array(), $places, 'Places are 1, 2, 3 and on.' );
		return array_column( $p['items'], 'text' );
	}

	public function test_a_preset_is_made_and_its_items_added_reworded_moved_and_removed() {
		$out = $this->cm( $this->lead, array( 'do' => 'new_preset', 'preset' => '  Testing ' ) );
		$this->assertSame( array( 'Made the preset Testing.', 'Testing', array(), 0 ), array( $out['did'], $out['preset']['name'], $out['preset']['items'], $out['preset']['count'] ) );
		$this->refused( 'core_preset_exists', fn() => $this->cm( $this->lead, array( 'do' => 'new_preset', 'preset' => 'testing' ) ) );
		$this->refused( 'invalid', fn() => $this->cm( $this->lead, array( 'do' => 'new_preset', 'preset' => str_repeat( 'x', 101 ) ) ) );

		$this->assertSame( 'Added item 1 to Testing.', $this->cm( $this->lead, array( 'do' => 'add', 'preset' => 'testing', 'text' => 'Run the full suite.' ) )['did'] );
		$this->cm( $this->lead, array( 'do' => 'add', 'preset' => 'Testing', 'text' => 'Break-check every new test.' ) );
		$this->cm( $this->lead, array( 'do' => 'add', 'preset' => 'Testing', 'text' => 'Headless in streaming hours.', 'to' => 1 ) );
		$this->assertSame( array( 'Headless in streaming hours.', 'Run the full suite.', 'Break-check every new test.' ), $this->items( 'Testing' ) );
		$this->cm( $this->lead, array( 'do' => 'move', 'preset' => 'Testing', 'n' => 1, 'to' => 3 ) );
		$this->assertSame( array( 'Run the full suite.', 'Break-check every new test.', 'Headless in streaming hours.' ), $this->items( 'Testing' ) );
		$this->cm( $this->lead, array( 'do' => 'move', 'preset' => 'Testing', 'n' => 3, 'to' => 2 ) );
		$this->assertSame( array( 'Run the full suite.', 'Headless in streaming hours.', 'Break-check every new test.' ), $this->items( 'Testing' ) );
		$this->cm( $this->lead, array( 'do' => 'move', 'preset' => 'Testing', 'n' => 2, 'to' => 3 ) );
		$this->cm( $this->lead, array( 'do' => 'edit', 'preset' => 'Testing', 'n' => 1, 'text' => 'Run the whole suite.' ) );
		$this->cm( $this->lead, array( 'do' => 'remove', 'preset' => 'Testing', 'n' => 2 ) );
		$this->assertSame( array( 'Run the whole suite.', 'Headless in streaming hours.' ), $this->items( 'Testing' ) );

		$this->refused( 'core_memory_too_long', fn() => $this->cm( $this->lead, array( 'do' => 'add', 'preset' => 'Testing', 'text' => str_repeat( 'a', 201 ) ) ) );
		$this->refused( 'core_memory_duplicate', fn() => $this->cm( $this->lead, array( 'do' => 'add', 'preset' => 'Testing', 'text' => 'RUN THE WHOLE SUITE.' ) ) );
		$e = $this->refused( 'core_memory_duplicate', fn() => $this->cm( $this->lead, array( 'do' => 'add', 'preset' => 'Testing', 'text' => CoreMemory::FIRST ) ) );
		$this->assertStringContainsString( 'a preset never holds it', $e->getMessage() );
		$e = $this->refused( 'not_found', fn() => $this->cm( $this->lead, array( 'do' => 'add', 'preset' => 'Tsting', 'text' => 'x' ) ) );
		$this->assertStringContainsString( "There's no preset called Tsting. The presets are: Testing.", $e->getMessage() );
		$this->refused( 'invalid', fn() => $this->cm( $this->lead, array( 'do' => 'add_preset' ) ) );

		$this->assertSame( 'Renamed the preset Testing to Tests.', $this->cm( $this->lead, array( 'do' => 'rename_preset', 'preset' => 'Testing', 'text' => 'Tests' ) )['did'] );
		$this->assertSame( array( array( 'name' => 'Tests', 'items' => 2 ) ), CoreMemory::list( $this->lead, 'MW' )['presets'], 'The same presets on every one of the owner\'s projects.' );
		$this->assertSame( array( CoreMemory::FIRST ), $this->texts(), 'Making a preset changes no project.' );
	}

	public function test_adding_a_preset_copies_its_items_to_the_end_skips_duplicates_and_leaves_them_the_projects_own() {
		$this->cm( $this->lead, array( 'do' => 'add', 'text' => 'Run the full suite.' ) );
		$this->preset( 'Testing', array( 'Headless in streaming hours.', 'run the full suite.', 'Break-check every new test.' ) );
		$out = $this->cm( $this->lead, array( 'do' => 'add_preset', 'preset' => 'testing' ) );
		$this->assertSame( 'Added the Testing preset: 2 items copied, 1 already there.', $out['did'] );
		$this->assertSame( array( CoreMemory::FIRST, 'Run the full suite.', 'Headless in streaming hours.', 'Break-check every new test.' ), $this->texts() );
		$this->assertSame( array( null, null, 'Testing', 'Testing' ), array_map( fn( $i ) => $i['from'] ?? null, $out['core_memory'] ) );
		$this->assertSame( 'Added the Testing preset: 0 items copied, 3 already there.', $this->cm( $this->lead, array( 'do' => 'add_preset', 'preset' => 'Testing' ) )['did'], 'Again adds nothing.' );

		// The copies are the project's own: changing the preset changes no project, and the copies change freely.
		$this->cm( $this->lead, array( 'do' => 'edit', 'preset' => 'Testing', 'n' => 1, 'text' => 'Always headless.' ) );
		$this->cm( $this->lead, array( 'do' => 'remove', 'preset' => 'Testing', 'n' => 3 ) );
		$this->assertSame( array( CoreMemory::FIRST, 'Run the full suite.', 'Headless in streaming hours.', 'Break-check every new test.' ), $this->texts() );
		$this->cm( $this->lead, array( 'do' => 'edit', 'n' => 3, 'text' => 'Headless, always.' ) );
		$this->cm( $this->lead, array( 'do' => 'move', 'n' => 4, 'to' => 2 ) );
		$this->assertSame( array( CoreMemory::FIRST, 'Break-check every new test.', 'Run the full suite.', 'Headless, always.' ), $this->texts() );
		$this->assertSame( array( CoreMemory::FIRST ), $this->texts( 'MW' ), 'Only the project it was added to.' );

		$this->assertSame( 'Deleted the preset Testing. Projects it was added to keep their copies.', $this->cm( $this->lead, array( 'do' => 'delete_preset', 'preset' => 'Testing' ) )['did'] );
		$list = CoreMemory::list( $this->omar, 'WIKI' );
		$this->assertSame( array( CoreMemory::FIRST, 'Break-check every new test.', 'Run the full suite.', 'Headless, always.' ), array_column( $list['core_memory'], 'text' ) );
		$this->assertSame( array(), array_filter( array_column( $list['core_memory'], 'from' ) ), 'A deleted preset is no longer named.' );
		$this->assertArrayNotHasKey( 'presets', $list );
		$this->assertSame( 0, (int) Db::value( 'SELECT COUNT(*) FROM {core_preset_items}' ), 'Its items went with it.' );

		$h = CoreMemory::page( $this->omar, 'WIKI' )['history'];
		$this->assertContains( 'Added "Headless in streaming hours." from the Testing preset', array_column( $h, 'what' ) );
	}

	public function test_a_preset_that_wont_fit_under_100_copies_nothing() {
		for ( $i = 2; $i <= 99; $i++ ) {
			$this->cm( $this->lead, array( 'do' => 'add', 'text' => "Rule $i." ) );
		}
		$this->preset( 'Two', array( 'One more.', 'Two more.' ) );
		$e = $this->refused( 'core_memory_full', fn() => $this->cm( $this->lead, array( 'do' => 'add_preset', 'preset' => 'Two' ) ) );
		$this->assertStringContainsString( 'would add 2 items to 99, past the 100', $e->getMessage() );
		$this->assertSame( 99, CoreMemory::list( $this->omar, 'WIKI' )['count'] );
	}

	public function test_preset_changes_need_permission_and_the_owner_or_lead() {
		$e = $this->refused( 'permission_required', fn() => CoreMemory::change( $this->lead, 'WIKI', array( 'do' => 'new_preset', 'preset' => 'Testing' ) ) );
		$this->assertStringContainsString( 'needs permission', $e->getMessage() );
		$this->preset( 'Testing', array( 'Run the full suite.' ) );
		$this->refused( 'permission_required', fn() => CoreMemory::change( $this->lead, 'WIKI', array( 'do' => 'add', 'preset' => 'Testing', 'text' => 'x' ) ) );
		$this->refused( 'permission_required', fn() => CoreMemory::change( $this->lead, 'WIKI', array( 'do' => 'add_preset', 'preset' => 'Testing' ) ) );
		foreach ( array( $this->dev, new Actor( $this->omar->user_id, 'wiki lead / dev 1' ), $this->veronica ) as $who ) {
			foreach ( array( array( 'do' => 'add', 'text' => 'x' ), array( 'do' => 'add_preset' ), array( 'do' => 'for_new' ), array( 'do' => 'delete_preset' ) ) as $c ) {
				$this->refused( 'forbidden', fn() => $this->cm( $who, $c + array( 'preset' => 'Testing' ) ) );
			}
		}
		$this->refused( 'forbidden', fn() => $this->cm( $this->dev, array( 'do' => 'new_preset', 'preset' => 'Other' ) ) );
		$this->assertSame( array( 'Run the full suite.' ), $this->items( 'Testing' ) );
		$this->assertSame( array( CoreMemory::FIRST ), $this->texts() );
		// The owner on the website needs no words of their own: being there is the permission.
		$this->assertSame( 'Added item 2 to Testing.', CoreMemory::change( $this->omar, 'WIKI', array( 'do' => 'add', 'preset' => 'Testing', 'text' => 'Break-check.' ) )['did'] );
	}

	public function test_each_owners_presets_are_their_own() {
		$this->preset( 'Testing', array( 'Omar\'s rule.' ) );
		Projects::create( $this->veronica, 'VIC', 'Veronica\'s' );
		$this->preset( 'Testing', array( 'Veronica\'s rule.' ), $this->veronica, 'VIC' );
		$this->assertSame( array( 'Veronica\'s rule.' ), array_column( CoreMemory::list( $this->veronica, 'VIC', 'Testing' )['preset']['items'], 'text' ) );
		$this->assertSame( array( 'Omar\'s rule.' ), $this->items( 'Testing' ) );
		$e = $this->refused( 'forbidden', fn() => CoreMemory::list( $this->veronica, 'WIKI', 'Testing' ) );
		$this->assertStringContainsString( "Only WIKI's owner and their sessions see its owner's presets.", $e->getMessage() );
		$this->assertArrayNotHasKey( 'presets', CoreMemory::list( $this->veronica, 'WIKI' ), 'She sees WIKI, not Omar\'s presets.' );
		$this->assertSame( array( array( 'name' => 'Testing', 'items' => 1 ) ), CoreMemory::list( $this->veronica, 'VIC' )['presets'] );
		$this->cm( $this->veronica, array( 'do' => 'add_preset', 'preset' => 'Testing' ), 'VIC' );
		$this->assertSame( array( CoreMemory::FIRST, 'Veronica\'s rule.' ), array_column( CoreMemory::list( $this->veronica, 'VIC' )['core_memory'], 'text' ) );
	}

	public function test_presets_marked_for_new_projects_are_copied_into_each_new_one_after_item_1_in_order() {
		$this->preset( 'Testing', array( 'Run the full suite.', 'Headless in streaming hours.' ) );
		$this->preset( 'Docs', array( 'Docs go in docs/.', 'run the full suite.' ) );
		$this->preset( 'Unused', array( 'Never copied.' ) );
		$this->assertSame( 'Testing is copied into every new project, number 1 of 1.', $this->cm( $this->lead, array( 'do' => 'for_new', 'preset' => 'Testing' ) )['did'] );
		$this->assertSame( 'Docs is copied into every new project, number 1 of 2.', $this->cm( $this->lead, array( 'do' => 'for_new', 'preset' => 'Docs', 'to' => 1 ) )['did'] );
		$this->assertEquals( array( 'Docs' => 1, 'Testing' => 2 ), array_column( array_filter( CoreMemory::list( $this->lead, 'WIKI' )['presets'], fn( $p ) => isset( $p['for_new'] ) ), 'for_new', 'name' ) );
		$this->refused( 'invalid', fn() => $this->cm( $this->lead, array( 'do' => 'for_new', 'preset' => 'Unused', 'to' => 4 ) ) );

		Projects::create( $this->omar, 'NEW', 'New one' );
		$this->assertSame( array( CoreMemory::FIRST, 'Docs go in docs/.', 'run the full suite.', 'Headless in streaming hours.' ), $this->texts( 'NEW' ) );
		$this->assertSame( array( null, 'Docs', 'Docs', 'Testing' ), array_map( fn( $i ) => $i['from'] ?? null, CoreMemory::list( $this->omar, 'NEW' )['core_memory'] ) );
		$this->assertSame( array( CoreMemory::FIRST ), $this->texts( 'MW' ), 'Projects already there get nothing.' );
		Projects::create( $this->veronica, 'VIC', 'Veronica\'s' );
		$this->assertSame( array( CoreMemory::FIRST ), array_column( CoreMemory::list( $this->veronica, 'VIC' )['core_memory'], 'text' ), 'Omar\'s presets are his alone.' );

		$fresh = fn() => array_column( array_filter( CoreMemory::list( $this->lead, 'WIKI' )['presets'], fn( $p ) => isset( $p['for_new'] ) ), 'for_new', 'name' );
		$this->cm( $this->lead, array( 'do' => 'for_new', 'preset' => 'Unused' ) );
		$this->cm( $this->lead, array( 'do' => 'delete_preset', 'preset' => 'Docs' ) );
		$this->assertEquals( array( 'Testing' => 1, 'Unused' => 2 ), $fresh(), 'The order closes up after a delete.' );
		$this->assertSame( 'Testing is no longer copied into new projects.', $this->cm( $this->lead, array( 'do' => 'not_for_new', 'preset' => 'Testing' ) )['did'] );
		$this->assertEquals( array( 'Unused' => 1 ), $fresh(), 'And after one is unmarked.' );
		Projects::create( $this->omar, 'NEW2', 'Another' );
		$this->assertSame( array( CoreMemory::FIRST, 'Never copied.' ), $this->texts( 'NEW2' ) );
	}

	/** The core_memory tool: preset reads and changes one; the list names the presets only for the owner's sessions. */
	public function test_the_tool_takes_preset() {
		$tool = function ( Actor $who, array $in ) {
			wp_set_current_user( $who->user_id );
			$_SERVER['HTTP_X_DISPATCH_AGENT'] = $who->agent;
			$out = wp_get_ability( Abilities::ability_name( 'core_memory' ) )->execute( $in );
			unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
			return $out;
		};
		$this->assertSame( 'Made the preset Testing.', $tool( $this->lead, array( 'project' => 'WIKI', 'do' => 'new_preset', 'preset' => 'Testing', 'permission' => self::OK ) )['did'] );
		$tool( $this->lead, array( 'project' => 'WIKI', 'do' => 'add', 'preset' => 'Testing', 'text' => 'Run the full suite.', 'permission' => self::OK ) );
		$this->assertSame( array( 'n' => 1, 'text' => 'Run the full suite.' ), $tool( $this->dev, array( 'project' => 'WIKI', 'preset' => 'Testing' ) )['preset']['items'][0], 'Any of the owner\'s sessions reads it.' );
		$this->assertWPError( $tool( $this->veronica, array( 'project' => 'WIKI', 'preset' => 'Testing' ) ) );
		$this->assertWPError( $tool( $this->dev, array( 'project' => 'WIKI', 'do' => 'add_preset', 'preset' => 'Testing', 'permission' => self::OK ) ) );
		$this->assertSame( 2, $tool( $this->lead, array( 'project' => 'WIKI', 'do' => 'add_preset', 'preset' => 'Testing', 'permission' => self::OK ) )['count'] );
		$this->assertSame( array( array( 'name' => 'Testing', 'items' => 1 ) ), $tool( $this->dev, array( 'project' => 'WIKI' ) )['presets'] );
	}

	public function test_the_presets_page_and_the_add_a_preset_control() {
		$this->preset( 'Testing', array( 'Run the full suite & <check>.' ) );
		$this->cm( $this->lead, array( 'do' => 'for_new', 'preset' => 'Testing' ) );
		$this->cm( $this->lead, array( 'do' => 'add_preset', 'preset' => 'Testing' ) );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$fixed = fn( array $c ) => esc_attr( wp_json_encode( array( 'project' => 'WIKI' ) + $c ) );
		wp_set_current_user( $this->omar->user_id );
		$html = $page( '/p/WIKI/presets/' );
		$this->assertStringContainsString( 'Run the full suite &amp; &lt;check&gt;.', $html );
		$this->assertStringContainsString( 'Copied into every new project, in this order: Testing.', $html );
		foreach ( array( array( 'do' => 'new_preset' ), array( 'preset' => 'Testing', 'do' => 'add' ), array( 'preset' => 'Testing', 'do' => 'edit', 'n' => 1 ), array( 'preset' => 'Testing', 'do' => 'remove', 'n' => 1 ), array( 'preset' => 'Testing', 'do' => 'add_preset' ), array( 'preset' => 'Testing', 'do' => 'not_for_new' ), array( 'preset' => 'Testing', 'do' => 'rename_preset' ), array( 'preset' => 'Testing', 'do' => 'delete_preset' ) ) as $c ) {
			$this->assertStringContainsString( 'data-tool="core_memory" data-fixed="' . $fixed( $c ) . '"', $html, wp_json_encode( $c ) );
		}
		$this->assertStringContainsString( 'Permission: ' . self::OK, $html );

		$core = $page( '/p/WIKI/core-memory/' );
		$this->assertStringContainsString( 'data-tool="core_memory" data-fixed="' . $fixed( array( 'do' => 'add_preset' ) ) . '"', $core );
		$this->assertStringContainsString( '<option value="Testing">Testing · 1 item</option>', $core );
		$this->assertStringContainsString( 'From the Testing preset', $core );
		$this->assertStringContainsString( 'href="' . home_url( '/p/WIKI/presets/' ) . '"', $core );

		wp_set_current_user( $this->veronica->user_id );
		$this->assertStringNotContainsString( 'Run the full suite &amp;', $page( '/p/WIKI/presets/' ), 'Only the owner and their sessions see the presets.' );
		$this->assertStringNotContainsString( 'Add a preset', $page( '/p/WIKI/core-memory/' ) );
	}
}
