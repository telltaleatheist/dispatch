<?php
use Dispatch\Admin\Home;
use Dispatch\Roles;

/**
 * The back end looks like Dispatch, not WordPress (DSP-79): dispatch-theme/admin.php and admin.css for the look, the
 * clutter a Dispatch user doesn't get in Dispatch\Admin\Access.
 */
class Test_Admin_Look extends Dispatch_TestCase {

	private int $omar;   // the site's administrator, as on the live site
	private int $sarah;  // a Dispatch user
	private int $editor; // someone else without the owner's capability, who can write posts: WordPress gives them more

	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_styles'] = null; // a fresh style queue, as on a real request
		$this->omar   = self::factory()->user->create( array( 'role' => 'administrator', 'display_name' => 'Omar' ) );
		$this->sarah  = self::factory()->user->create( array( 'role' => Roles::MEMBER, 'display_name' => 'Sarah' ) );
		$this->editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		set_current_screen( 'users' ); // in the back end
	}

	public function tear_down() {
		$GLOBALS['wp_styles']      = null;
		$GLOBALS['current_screen'] = null;
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tear_down();
	}

	/** The page's <head> styles, as admin-header.php prints them. */
	private function styles(): string {
		do_action( 'admin_enqueue_scripts', 'users.php' );
		ob_start();
		wp_styles()->do_items( 'dispatch-admin' );
		return ob_get_clean();
	}

	/** The top bar as the current user gets it, built and printed the way WordPress does: [its nodes, the HTML]. */
	private function bar( ?callable $more = null ): array {
		require_once ABSPATH . WPINC . '/class-wp-admin-bar.php';
		$bar = new WP_Admin_Bar();
		$bar->initialize();
		$bar->add_menus();
		if ( $more ) {
			add_action( 'admin_bar_menu', $more, 50 );
		}
		do_action_ref_array( 'admin_bar_menu', array( &$bar ) );
		$nodes = $bar->get_nodes(); // before printing, which closes the bar to questions
		ob_start();
		$bar->render();
		return array( $nodes, ob_get_clean() );
	}

	/** The rules for one exact selector in admin.css. */
	private function rule( string $selector ): string {
		$css = file_get_contents( get_template_directory() . '/admin.css' );
		$this->assertSame( 1, preg_match( '/(?:^|[}\/])\s*' . preg_quote( $selector, '/' ) . '\s*\{([^}]*)\}/', $css, $m ), "admin.css has no rule for $selector." );
		return preg_replace( '/\s+/', ' ', $m[1] );
	}

	public function test_every_back_end_page_carries_the_dispatch_stylesheet_built_on_the_theme_tokens() {
		foreach ( array( $this->omar, $this->sarah ) as $id ) {
			wp_set_current_user( $id );
			$GLOBALS['wp_styles'] = null;
			$html = $this->styles();
			$this->assertStringContainsString( "id='dispatch-admin-css'", $html, 'The back end has no Dispatch stylesheet.' );
			$this->assertStringContainsString( get_template_directory_uri() . '/admin.css', $html );
			$this->assertContains( 'colors', wp_styles()->registered['dispatch-admin']->deps, "Dispatch's styles don't come after WordPress's." );
		}
		// The tokens are the theme's own, word for word, so a color changed in style.css changes the back end too.
		$inline = implode( "\n", (array) wp_styles()->get_data( 'dispatch-admin', 'after' ) );
		preg_match( '/:root\s*\{[^}]*\}/', file_get_contents( get_template_directory() . '/style.css' ), $root );
		$this->assertStringContainsString( $root[0], $inline, "The back end's colors aren't the theme's." );
		$this->assertStringContainsString( 'url("' . get_template_directory_uri() . '/assets/font/saira-condensed-bold.ttf")', $inline, "The heading font isn't loaded from the theme." );
		// WordPress's own buttons, focus rings and checkboxes follow the theme's amber.
		$this->assertStringContainsString( '--wp-admin-theme-color: var(--accent); --wp-admin-theme-color--rgb: 232, 165, 49;', $inline );
		// The rules themselves use the tokens: the dark page, the amber button in the heading font, the dark bar.
		$this->assertStringContainsString( 'background: var(--bg)', $this->rule( 'html.wp-toolbar, body.dispatch-admin, .dispatch-admin #wpwrap, .dispatch-admin #wpcontent, .dispatch-admin #wpbody,
.dispatch-admin #wpbody-content' ) );
		$primary = $this->rule( '.dispatch-admin.wp-core-ui .button-primary' );
		$this->assertStringContainsString( 'background: var(--accent)', $primary );
		$this->assertStringContainsString( 'Saira Condensed', $primary );
		$this->assertStringContainsString( 'background: #07080a', $this->rule( '#wpadminbar' ) );
		// Forms and notices stay readable on the dark page.
		$this->assertStringContainsString( 'background-color: var(--code)', $this->rule( '.dispatch-admin input[type=text], .dispatch-admin input[type=password], .dispatch-admin input[type=email],
.dispatch-admin input[type=url], .dispatch-admin input[type=number], .dispatch-admin input[type=search],
.dispatch-admin input[type=tel], .dispatch-admin input[type=date], .dispatch-admin input[type=datetime-local],
.dispatch-admin input[type=time], .dispatch-admin input[type=month], .dispatch-admin input[type=week],
.dispatch-admin input[type=color], .dispatch-admin textarea, .dispatch-admin select, .dispatch-admin.wp-core-ui select' ) );
		$this->assertStringContainsString( 'color: var(--text)', $this->rule( '.dispatch-admin .notice p, .dispatch-admin div.updated p, .dispatch-admin div.error p' ) );
	}

	public function test_the_page_rules_apply_everywhere_but_the_block_editor_and_everyone_gets_the_one_scheme() {
		wp_set_current_user( $this->omar );
		$this->assertContains( 'dispatch-admin', explode( ' ', apply_filters( 'admin_body_class', 'users-php' ) ) );
		$screen = WP_Screen::get( 'post' );
		$screen->is_block_editor( true );
		$GLOBALS['current_screen'] = $screen;
		$this->assertNotContains( 'dispatch-admin', explode( ' ', apply_filters( 'admin_body_class', '' ) ), "The block editor gets the dark page." );

		update_user_meta( $this->omar, 'admin_color', 'ocean' );
		$this->assertSame( 'fresh', get_user_option( 'admin_color', $this->omar ), "Another color scheme fights Dispatch's." );
		add_action( 'admin_color_scheme_picker', 'admin_color_scheme_picker' );
		$this->assertSame( 10, has_action( 'admin_init', 'DispatchTheme\\no_scheme_picker' ) );
		DispatchTheme\no_scheme_picker();
		$this->assertFalse( has_action( 'admin_color_scheme_picker', 'admin_color_scheme_picker' ), 'Profile still offers color schemes.' );
	}

	public function test_the_bar_has_dispatch_and_no_wordpress_logo_or_howdy() {
		foreach ( array( $this->omar, $this->sarah ) as $id ) {
			wp_set_current_user( $id );
			[ $nodes, $html ] = $this->bar();
			$this->assertArrayNotHasKey( 'wp-logo', $nodes, 'The WordPress logo menu is in the bar.' );
			$this->assertStringNotContainsString( 'wordpress.org', $html, 'The bar links to wordpress.org.' );
			$this->assertArrayNotHasKey( 'site-name', $nodes, 'The bar says Dispatch twice.' );
			$this->assertArrayHasKey( 'dispatch-brand', $nodes, 'The bar has no Dispatch.' );
			$brand = $nodes['dispatch-brand'];
			$this->assertSame( home_url( '/' ), $brand->href );
			$this->assertStringContainsString( '<span class="ab-label">Dispatch</span>', $brand->title );
			$this->assertStringContainsString( "id='wp-admin-bar-dispatch-brand'", $html );
			$this->assertStringNotContainsString( 'Howdy', $html, 'The bar says Howdy.' );
			$this->assertStringStartsWith( '<span class="display-name">' . get_userdata( $id )->display_name . '</span>', $nodes['my-account']->title );
			$this->assertArrayHasKey( 'logout', $nodes, 'Log out is gone from the account menu.' );
		}
		// On a phone WordPress hides the bar's items but a few; Dispatch's stays.
		$this->assertStringContainsString( 'display: block', $this->rule( '#wpadminbar li#wp-admin-bar-dispatch-brand' ) );
	}

	public function test_a_dispatch_user_gets_no_wordpress_items_in_the_bar_and_the_owner_keeps_them() {
		$updates = fn( $bar ) => $bar->add_node( array( 'id' => 'updates', 'title' => '1 update' ) );
		wp_set_current_user( $this->omar );
		[ $nodes ] = $this->bar( $updates );
		foreach ( array( 'comments', 'new-content', 'updates' ) as $id ) {
			$this->assertArrayHasKey( $id, $nodes, "The owner lost $id." );
		}
		wp_set_current_user( $this->editor );
		[ $nodes ] = $this->bar( $updates );
		foreach ( Dispatch\Admin\Access::BAR_CLUTTER as $id ) {
			$this->assertArrayNotHasKey( $id, $nodes, "Someone who isn't the owner gets $id in the bar." );
		}
	}

	public function test_no_thank_you_for_creating_with_wordpress_and_the_version_only_for_the_owner() {
		foreach ( array( $this->omar, $this->sarah ) as $id ) {
			wp_set_current_user( $id );
			$this->assertSame( '', apply_filters( 'admin_footer_text', '<span id="footer-thankyou">Thank you for creating with <a href="https://wordpress.org/">WordPress</a>.</span>' ) );
		}
		$this->assertSame( '', apply_filters( 'update_footer', 'Version 7.1.5' ), 'A Dispatch user sees the WordPress version.' );
		wp_set_current_user( $this->omar );
		$this->assertSame( 'Version 7.1.5', apply_filters( 'update_footer', 'Version 7.1.5' ), "The owner lost the version." );
	}

	public function test_a_dispatch_user_gets_no_nags_or_other_plugins_notices_but_their_own_account_ones() {
		$other = function () {
			echo '<div class="notice">Buy our premium plugin!</div>';
		};
		$hooked = function () use ( $other ) {
			add_action( 'admin_notices', 'update_nag', 3 );
			add_action( 'admin_notices', 'default_password_nag' );
			add_action( 'admin_notices', 'new_user_email_admin_notice' );
			add_action( 'admin_notices', $other );
			add_action( 'all_admin_notices', $other );
			ob_start(); // WordPress prints the bar here too
			do_action( 'in_admin_header' );
			ob_end_clean();
		};
		wp_set_current_user( $this->omar );
		$hooked();
		$this->assertSame( 3, has_action( 'admin_notices', 'update_nag' ), "The owner lost the update notice." );
		$this->assertSame( 10, has_action( 'admin_notices', $other ) );
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'all_admin_notices' );

		wp_set_current_user( $this->sarah );
		$hooked();
		$this->assertFalse( has_action( 'admin_notices', 'update_nag' ), 'A Dispatch user gets the update nag.' );
		$this->assertFalse( has_action( 'admin_notices', $other ), "A Dispatch user gets another plugin's notice." );
		$this->assertFalse( has_action( 'all_admin_notices', $other ) );
		$this->assertSame( 10, has_action( 'admin_notices', 'default_password_nag' ), 'The generated-password reminder is gone.' );
		$this->assertSame( 10, has_action( 'admin_notices', 'new_user_email_admin_notice' ), 'The email change notice is gone.' );
	}

	public function test_a_dispatch_user_gets_no_wordpress_help_tab() {
		$help = function () {
			set_current_screen( 'profile' );
			get_current_screen()->add_help_tab( array( 'id' => 'overview', 'title' => 'Overview', 'content' => 'See wordpress.org.' ) );
			ob_start();
			do_action( 'admin_head' );
			ob_end_clean();
			return get_current_screen()->get_help_tabs();
		};
		wp_set_current_user( $this->omar );
		$this->assertNotEmpty( $help() );
		wp_set_current_user( $this->sarah );
		$this->assertSame( array(), $help(), 'A Dispatch user gets WordPress\'s help.' );
	}

	public function test_the_home_uses_the_site_panels_not_wordpress_white_boxes() {
		wp_set_current_user( $this->sarah );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		ob_start();
		Home::render();
		$html = ob_get_clean();
		$this->assertStringContainsString( '<section class="panel" id="download">', $html );
		$this->assertStringContainsString( '<section class="panel" id="computers">', $html );
		$this->assertStringNotContainsString( '<style>', $html, 'The home brings its own WordPress-colored styles.' );
		$this->assertStringContainsString( 'linear-gradient(180deg, var(--panel2), var(--panel))', $this->rule( '.dispatch-home .panel' ) );
		$this->assertStringContainsString( 'border-color: var(--accent)', $this->rule( '.dispatch-home .dispatch-keybox input' ) );
	}
}
