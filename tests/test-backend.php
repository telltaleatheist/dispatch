<?php
use Dispatch\Admin\Access;
use Dispatch\Admin\Home;
use Dispatch\Roles;

/**
 * Logging in takes you to your Dispatch home in the back end (DSP-77): the /login address, where logging in lands,
 * and a Dispatch user's back end kept to Dispatch's pages and their own profile.
 */
class Test_Backend extends Dispatch_TestCase {

	private int $omar;
	private int $sarah;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->omar  = self::factory()->user->create( array( 'role' => Roles::OWNER ) );
		$this->sarah = self::factory()->user->create( array( 'role' => Roles::MEMBER ) );
		add_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
	}

	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'catch_redirect' ) );
		$_GET = array();
		unset( $GLOBALS['menu'], $GLOBALS['submenu'] );
		$GLOBALS['pagenow'] = '';
		parent::tear_down();
	}

	public function catch_redirect( $to ) {
		throw new Dispatch_Test_Redirected( $to );
	}

	/** Where a visit to $path is sent, or null when it isn't. */
	private function visit( string $path ): ?string {
		try {
			$this->go_to( home_url( $path ) );
		} catch ( Dispatch_Test_Redirected $r ) {
			return $r->to;
		}
		return null;
	}

	/** Where an admin screen sends the current user, or null when it opens. */
	private function admin_screen( string $pagenow, string $page = '' ): ?string {
		$GLOBALS['pagenow'] = $pagenow;
		$_GET               = '' === $page ? array() : array( 'page' => $page );
		try {
			Access::refuse();
		} catch ( Dispatch_Test_Redirected $r ) {
			return $r->to;
		}
		return null;
	}

	public function test_slash_login_leads_to_the_login_form_and_carries_where_to_go_next() {
		wp_set_current_user( 0 );
		$this->assertSame( wp_login_url(), $this->visit( '/login/' ) );
		$this->assertSame( wp_login_url(), $this->visit( '/login' ) );
		$story = home_url( '/s/DSP-1/' );
		$this->assertSame( wp_login_url( $story ), $this->visit( '/login/?redirect_to=' . rawurlencode( $story ) ) );
		// Somewhere off the site is dropped, not carried along.
		$this->assertSame( wp_login_url(), $this->visit( '/login/?redirect_to=' . rawurlencode( 'https://elsewhere.example/' ) ) );
		// Only /login itself.
		$this->assertNull( $this->visit( '/loginx/' ) );
		$this->assertNull( $this->visit( '/s/login/' ) );
		// It runs before the Private site's template_redirect, which would send /login to the form with /login as the next stop.
		$this->assertSame( 0, has_action( 'parse_request', array( Access::class, 'login_address' ) ) );
	}

	public function test_slash_login_when_logged_in_goes_home() {
		wp_set_current_user( $this->sarah );
		$this->assertSame( Home::url(), $this->visit( '/login/' ) );
	}

	public function test_logging_in_lands_on_the_dispatch_home_for_every_role() {
		foreach ( array( $this->omar, $this->sarah, self::factory()->user->create( array( 'role' => 'administrator' ) ) ) as $id ) {
			$user = get_userdata( $id );
			// A plain login (wp-login.php asks for wp-admin when nothing was requested).
			$this->assertSame( Home::url(), apply_filters( 'login_redirect', admin_url(), '', $user ), implode( ',', $user->roles ) );
			// What a visit to the site or to wp-admin asks for, through the Private site or auth_redirect.
			foreach ( array( home_url( '/' ), home_url(), admin_url(), admin_url( 'index.php' ), 'wp-admin/', 'https://elsewhere.example/s/DSP-1/' ) as $asked ) {
				$this->assertSame( Home::url(), apply_filters( 'login_redirect', $asked, $asked, $user ), "Asked for $asked" );
			}
		}
		$this->assertSame( admin_url( 'admin.php?page=dispatch' ), Home::url() );
	}

	public function test_a_link_to_a_page_on_the_site_is_honored() {
		$user = get_userdata( $this->sarah );
		foreach ( array( home_url( '/s/DSP-1/' ), home_url( '/p/DSP/?view=all' ), '/s/DSP-1/', admin_url( 'profile.php' ) ) as $asked ) {
			$this->assertSame( $asked, apply_filters( 'login_redirect', $asked, $asked, $user ) );
		}
		// A failed login is left to WordPress.
		$failed = new WP_Error( 'incorrect_password', 'no' );
		$this->assertSame( admin_url(), apply_filters( 'login_redirect', admin_url(), '', $failed ) );
	}

	public function test_a_dispatch_user_is_sent_home_from_every_other_screen() {
		wp_set_current_user( $this->sarah );
		foreach ( array( 'index.php', 'edit.php', 'post-new.php', 'upload.php', 'edit-comments.php', 'tools.php', 'options-general.php', 'about.php', 'users.php' ) as $screen ) {
			$this->assertSame( Home::url(), $this->admin_screen( $screen ), "$screen opened for a Dispatch user." );
		}
		$this->assertSame( Home::url(), $this->admin_screen( 'admin.php', 'some-other-plugin' ) );
		$this->assertSame( Home::url(), $this->admin_screen( 'admin.php', 'dispatchx' ) );
		// What stays open: Dispatch's pages, changing their password, and the two doors pages post to.
		foreach ( array( array( 'admin.php', 'dispatch' ), array( 'admin.php', 'dispatch-keys' ), array( 'profile.php' ), array( 'admin-ajax.php' ), array( 'admin-post.php' ) ) as $open ) {
			$this->assertNull( $this->admin_screen( ...$open ), implode( '?page=', $open ) . ' is refused.' );
		}
		$this->assertSame( 1, has_action( 'admin_init', array( Access::class, 'refuse' ) ) );
		// WordPress refuses a screen the user has no capability for (Posts, Tools) before admin_init.
		$this->assertSame( 1, has_action( 'admin_page_access_denied', array( Access::class, 'refuse' ) ), 'A screen WordPress refuses says "Sorry, you are not allowed" instead of leading home.' );
	}

	public function test_the_owner_keeps_every_screen() {
		foreach ( array( $this->omar, self::factory()->user->create( array( 'role' => 'administrator' ) ) ) as $id ) {
			wp_set_current_user( $id );
			foreach ( array( 'index.php', 'edit.php', 'tools.php', 'users.php', 'options-general.php' ) as $screen ) {
				$this->assertNull( $this->admin_screen( $screen ), "$screen refused for the owner." );
			}
			$this->assertNull( $this->admin_screen( 'admin.php', 'some-other-plugin' ) );
		}
	}

	/** wp-admin's menu as WordPress builds it for a logged-in user, then Dispatch's pages. */
	private function menu(): array {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$GLOBALS['menu']    = array(
			2  => array( 'Dashboard', 'read', 'index.php' ),
			4  => array( '', 'read', 'separator1' ),
			5  => array( 'Posts', 'edit_posts', 'edit.php' ),
			10 => array( 'Media', 'upload_files', 'upload.php' ),
			70 => array( 'Profile', 'read', 'profile.php' ),
			75 => array( 'Tools', 'edit_posts', 'tools.php' ),
		);
		$GLOBALS['submenu'] = array();
		Home::menu();
		Access::trim_menu();
		return array_values( array_map( fn( $i ) => $i[2], $GLOBALS['menu'] ) );
	}

	public function test_a_dispatch_user_sees_only_dispatch_and_their_profile_in_the_menu() {
		wp_set_current_user( $this->sarah );
		$this->assertEqualSets( array( 'dispatch', 'profile.php' ), $this->menu() );
		$this->assertSame( array( 'dispatch' ), array_column( $GLOBALS['submenu']['dispatch'], 2 ) );
		$this->assertSame( 999, has_action( 'admin_menu', array( Access::class, 'trim_menu' ) ), 'The menu is trimmed before other plugins add theirs.' );
	}

	public function test_the_owner_keeps_every_menu() {
		wp_set_current_user( $this->omar );
		$menu = $this->menu();
		$this->assertEqualSets( array( 'index.php', 'separator1', 'edit.php', 'upload.php', 'profile.php', 'tools.php', 'dispatch' ), $menu );
		$home = array_values( array_filter( $GLOBALS['menu'], fn( $i ) => 'dispatch' === $i[2] ) )[0];
		$this->assertSame( 'read', $home[1], 'Someone who can log in may not open their home.' );
	}

	public function test_the_home_leads_to_the_board_the_guide_and_the_password() {
		wp_set_current_user( $this->sarah );
		ob_start();
		Home::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/' ) ) . '"', $html, 'No way to the board.' );
		$this->assertStringContainsString( 'href="' . esc_url( home_url( '/guide/' ) ) . '"', $html );
		$this->assertStringContainsString( 'href="' . esc_url( admin_url( 'profile.php' ) ) . '"', $html, 'No way to change the password.' );
	}
}
