<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Error;
use Dispatch\Service\Assets;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;

/**
 * Assets (DSP-243): the downloads, in folders the project's owner makes; several moved, or marked, at once; the page
 * at /p/KEY/assets/ (the old /downloads/ still works), with controls for the owner only, and none of it in the tool list.
 */
class Test_Assets extends Dispatch_TestCase {

	private Actor $veronica; // the owner
	private Actor $dev;
	private Actor $other;    // a member, not the owner

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->veronica = $this->owner( 'web' );
		$this->dev      = new Actor( $this->veronica->user_id, 'wiki dev 1' );
		$this->other    = $this->member( 'wiki dev 2' );
		Projects::create( $this->veronica, 'WIKI', 'Team Wiki' );
		Projects::share( $this->veronica, 'WIKI', (string) get_userdata( $this->other->user_id )->user_login );
		foreach ( array( 'The bar', 'The stools', 'The lamps' ) as $i => $t ) {
			Stories::add( $this->dev, 'WIKI', $t );
			Estimates::triage( $this->dev, 'WIKI-' . ( $i + 1 ), 'story', 'Done when done.', '2', 'high', 'Small.', 'WIKI-0' );
		}
	}

	private function ask( string $key, string $slug, string $what ): int {
		return Questions::ask( $this->dev, $key, 'To model it.', '', array( 'url' => "https://sketchfab.com/3d-models/$slug", 'what' => $what ) )['id'];
	}

	private function placed(): array {
		$out = array();
		foreach ( Assets::page( $this->veronica, 'WIKI' )['assets'] as $a ) {
			$out[ $a['id'] ] = $a['folder'];
		}
		return $out;
	}

	public function test_the_owner_makes_renames_and_deletes_folders_and_what_one_held_goes_back_to_unfiled() {
		$stool = $this->ask( 'WIKI-1', 'stool-1', 'The bar stool' );
		$made  = Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'name' => '  Game   models ' ) );
		$this->assertSame( 'Game models', $made['folder']['name'] );
		$id = $made['folder']['id'];
		$this->assertStringContainsString( 'already a folder called game MODELS', $this->refused( 'duplicate', fn() => Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'name' => 'game MODELS' ) ) )->getMessage() );
		$this->refused( 'invalid', fn() => Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'name' => 'unfiled' ) ) );
		$this->refused( 'invalid', fn() => Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'name' => '' ) ) );
		$this->assertSame( 'Models', Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'folder' => $id, 'name' => 'Models' ) )['folder']['name'] );
		$this->assertSame( 'models', Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'folder' => $id, 'name' => 'models' ) )['folder']['name'], 'Its own name in another case is no clash.' );

		Assets::move( $this->veronica, 'WIKI', array( "Q$stool" ), $id );
		$this->assertSame( $id, $this->placed()[ $stool ] );
		$gone = Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'folder' => $id, 'delete' => true ) );
		$this->assertSame( 'Deleted the folder models; 1 asset went back to Unfiled.', $gone['happened'] );
		$this->assertSame( 0, $this->placed()[ $stool ] );
		$this->assertSame( array(), Assets::page( $this->veronica, 'WIKI' )['folders'] );
	}

	public function test_several_move_at_once_and_only_the_owner_moves_them() {
		$a    = $this->ask( 'WIKI-1', 'stool-1', 'The bar stool' );
		$b    = $this->ask( 'WIKI-2', 'lamp-9', 'The lamp' );
		$c    = $this->ask( 'WIKI-3', 'manual', 'The lamp manual' );
		$docs = Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'name' => 'Documentation' ) )['folder']['id'];
		$this->assertSame( 'Moved 2 assets to Documentation.', Assets::move( $this->veronica, 'WIKI', array( $c, (string) $b, $c ), $docs )['happened'] );
		$this->assertEquals( array( $a => 0, $b => $docs, $c => $docs ), array_intersect_key( $this->placed(), array( $a => 1, $b => 1, $c => 1 ) ) );
		Assets::move( $this->veronica, 'WIKI', array( $b ), 0 );
		$this->assertSame( 0, $this->placed()[ $b ], 'Folder 0 is Unfiled.' );

		$this->assertStringContainsString( "Only the project's owner", $this->refused( 'forbidden', fn() => Assets::move( $this->other, 'WIKI', array( $a ), $docs ) )->getMessage() );
		$this->refused( 'forbidden', fn() => Assets::folder( $this->other, array( 'project' => 'WIKI', 'name' => 'Mine' ) ) );
		$this->refused( 'not_found', fn() => Assets::move( $this->veronica, 'WIKI', array( $a ), $docs + 99 ) );
		Projects::create( $this->veronica, 'SHOP', 'Shop' );
		$this->assertStringContainsString( "Q$a is not an asset of SHOP", $this->refused( 'not_found', fn() => Assets::move( $this->veronica, 'SHOP', array( $a ), 0 ) )->getMessage() );
		$this->assertSame( $docs, $this->placed()[ $c ], 'A refusal moves nothing.' );
	}

	public function test_several_are_marked_with_one_answer_all_or_none() {
		$a = $this->ask( 'WIKI-1', 'stool-1', 'The bar stool' );
		$b = $this->ask( 'WIKI-2', 'lamp-9', 'The lamp' );
		$c = $this->ask( 'WIKI-3', 'manual', 'The lamp manual' );
		Questions::answer( $this->veronica, $c, "Won't pay.", 'wont_get' );
		$this->assertStringContainsString( "Q$c is already wont get", $this->refused( 'wrong_status', fn() => Assets::answer( $this->veronica, 'WIKI', array( $a, $b, $c ), 'downloaded', 'Downloads/models/' ) )->getMessage() );
		$this->assertSame( 'open', Questions::get( $this->veronica, $a )['status'], 'Nothing was marked.' );
		$this->refused( 'forbidden', fn() => Assets::answer( $this->other, 'WIKI', array( $a ), 'downloaded', 'Downloads/' ) );

		$done = Assets::answer( $this->veronica, 'WIKI', array( $a, $b ), 'downloaded', 'Downloads/models/', 'Both GLB.' );
		$this->assertSame( 'Marked 2 assets downloaded.', $done['happened'] );
		foreach ( array( $a => 'WIKI-1', $b => 'WIKI-2' ) as $id => $story ) {
			$q = Questions::get( $this->veronica, $id );
			$this->assertSame( array( 'downloaded', 'Downloads/models/', 'Both GLB.' ), array( $q['status'], $q['answer'], $q['note'] ) );
			$said = array_column( array_filter( Stories::get( $this->veronica, $story )['timeline'], fn( $x ) => 'comment' === $x['kind'] ), 'body' );
			$this->assertStringStartsWith( "Downloaded (Q$id)", (string) end( $said ), 'Each story hears.' );
		}
	}

	public function test_the_folders_are_website_actions_not_tools() {
		$tools = Abilities::tools();
		$rest  = Abilities::rest_only();
		foreach ( array( 'asset_folder', 'move_assets', 'answer_assets' ) as $name ) {
			$this->assertArrayNotHasKey( $name, $tools );
			$this->assertArrayHasKey( $name, $rest );
		}
		$a      = $this->ask( 'WIKI-1', 'stool-1', 'The bar stool' );
		$folder = $rest['asset_folder']['run']( $this->veronica, array( 'project' => 'WIKI', 'name' => 'Game models' ) )['folder']['id'];
		$rest['move_assets']['run']( $this->veronica, Abilities::lists( $rest['move_assets']['input'], array( 'project' => 'WIKI', 'ids' => "Q$a", 'folder' => $folder ) ) );
		$this->assertSame( $folder, $this->placed()[ $a ] );
		$rest['answer_assets']['run']( $this->veronica, array( 'project' => 'WIKI', 'ids' => array( $a ), 'outcome' => 'wont_get', 'answer' => 'Too dear.' ) );
		$this->assertSame( 'wont_get', Questions::get( $this->veronica, $a )['status'] );
	}

	public function test_the_assets_page_shows_folders_with_their_cards_and_controls_for_the_owner_only() {
		$a      = $this->ask( 'WIKI-1', 'stool-1', 'The bar stool' );
		$b      = $this->ask( 'WIKI-2', 'lamp-9', 'The lamp' );
		$folder = Assets::folder( $this->veronica, array( 'project' => 'WIKI', 'name' => 'Game models' ) )['folder']['id'];
		Assets::move( $this->veronica, 'WIKI', array( $b ), $folder );
		wp_set_current_user( $this->veronica->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$html = $page( '/p/WIKI/assets/' );
		$this->assertStringContainsString( '<title>Assets', $html );
		$unfiled = strpos( $html, 'data-folder="0"' );
		$models  = strpos( $html, 'data-folder="' . $folder . '"' );
		$this->assertNotFalse( $unfiled );
		$this->assertGreaterThan( $unfiled, $models, 'Unfiled first.' );
		$this->assertGreaterThan( $models, strpos( $html, 'id="q-' . $b . '"' ), 'The lamp is in Game models.' );
		$this->assertLessThan( $models, strpos( $html, 'id="q-' . $a . '"' ), 'The stool is Unfiled.' );
		$this->assertStringContainsString( '<span class="fname">Game models</span>', $html );
		$this->assertStringContainsString( 'data-waiting="1" data-all="1"', $html );
		$this->assertStringContainsString( 'draggable="true"', $html );
		$this->assertStringContainsString( 'class="pick"', $html );
		$this->assertStringContainsString( 'data-tool="answer_assets"', $html );
		$this->assertStringContainsString( 'class="panel movesheet"', $html );
		$this->assertStringContainsString( '<span class="fname">Game models</span>', $page( '/p/WIKI/downloads/' ), 'The old address is the same page.' );

		$board = $page( '/p/WIKI/' );
		$this->assertStringContainsString( 'href="' . home_url( '/p/WIKI/assets/' ) . '">Assets · 2 waiting</a>', $board );

		wp_set_current_user( $this->other->user_id );
		$theirs = $page( '/p/WIKI/assets/' );
		$this->assertStringContainsString( '<span class="fname">Game models</span>', $theirs, 'Others see the folders.' );
		foreach ( array( 'draggable', 'class="pick"', 'answer_assets', 'movesheet', 'asset_folder', 'outcome' ) as $control ) {
			$this->assertStringNotContainsString( $control, $theirs, "No $control for someone not the owner." );
		}
	}
}
