<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Projects;

/**
 * Each person's lists show their own projects (DSP-116): the ones they made or are on, and the shared ones. The owner
 * sees every project but keeps other people's private ones apart, in their own view and with all: true. Who may see
 * what is unchanged.
 */
class Test_Own_Projects extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $vic;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'dispatch lead' );
		$this->vic  = $this->member( 'vic' );
		Projects::create( $this->omar, 'OWN', 'Shared work', '', false );
		Projects::create( $this->omar, 'MINE', 'Omar alone', '', true );
		Projects::create( $this->vic, 'VIC', 'Veronica alone', '', true );
	}

	private function tool( Actor $as, array $in ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		$out = wp_get_ability( Abilities::ability_name( 'list_projects' ) )->execute( $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out );
		return $out;
	}

	public function test_the_owner_lists_their_own_and_keeps_other_people_s_apart() {
		$this->assertSame( array( 'MINE', 'OWN' ), array_column( Projects::list( $this->omar ), 'key' ) );
		$this->assertSame( array( 'VIC' ), array_column( Projects::others( $this->omar ), 'key' ) );
		$this->assertSame( array( 'MINE', 'OWN', 'VIC' ), array_column( Projects::list( $this->omar, true ), 'key' ) );
		$this->assertSame( 'VIC', Projects::get( $this->omar, 'VIC' )['key'], 'Still opens by its key: nothing about who may see what changed.' );

		Projects::share( $this->vic, 'VIC', get_userdata( $this->omar->user_id )->user_login );
		$this->assertSame( array( 'MINE', 'OWN', 'VIC' ), array_column( Projects::list( $this->omar ), 'key' ), 'On its list: his own now.' );
		$this->assertSame( array(), Projects::others( $this->omar ) );
	}

	public function test_a_dispatch_user_lists_their_own_and_the_shared_ones() {
		$this->assertSame( array( 'OWN', 'VIC' ), array_column( Projects::list( $this->vic ), 'key' ) );
		$this->assertSame( array( 'OWN', 'VIC' ), array_column( Projects::list( $this->vic, true ), 'key' ), 'all shows nothing more to someone who can\'t see more.' );
		$this->assertSame( array(), Projects::others( $this->vic ) );
		$this->refused( 'not_found', fn() => Projects::get( $this->vic, 'MINE' ) );
	}

	public function test_list_projects_says_what_it_left_out_and_lists_it_with_all() {
		$out = $this->tool( $this->omar, array() );
		$this->assertSame( array( 'MINE', 'OWN' ), array_column( $out['projects'], 'key' ) );
		$this->assertSame( "Left out: other people's private projects (1). all: true lists them too.", $out['others'] );
		$all = $this->tool( $this->omar, array( 'all' => true ) );
		$this->assertSame( array( 'MINE', 'OWN', 'VIC' ), array_column( $all['projects'], 'key' ) );
		$this->assertArrayNotHasKey( 'others', $all );
		$this->assertArrayNotHasKey( 'others', $this->tool( $this->vic, array() ) );
	}

	public function test_the_home_page_keeps_other_people_s_projects_in_their_own_section() {
		wp_set_current_user( $this->omar->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$apart = strpos( $html, esc_html( 'Other people\'s projects' ) );
		$this->assertNotFalse( $apart );
		$this->assertLessThan( $apart, strpos( $html, 'Omar alone' ) );
		$this->assertGreaterThan( $apart, strpos( $html, 'Veronica alone' ), 'Only in the separate section, never mixed in.' );
		$this->assertSame( 1, substr_count( $html, 'Veronica alone' ) );

		wp_set_current_user( $this->vic->user_id );
		$this->go_to( home_url( '/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$this->assertStringNotContainsString( 'Other people\'s projects', ob_get_clean() );
	}
}
