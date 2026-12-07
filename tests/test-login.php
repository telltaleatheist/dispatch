<?php
/**
 * The login page in Dispatch's look (DSP-74), through WordPress's own login hooks: dispatch-theme/login.php, and the
 * login rules at the end of dispatch-theme/style.css.
 */
class Test_Login extends Dispatch_TestCase {

	public function set_up() {
		parent::set_up();
		$GLOBALS['wp_styles'] = null; // a fresh style queue, as on a real request
		wp_set_current_user( 0 );     // the login page is for visitors
	}

	public function tear_down() {
		$GLOBALS['wp_styles'] = null;
		$_GET                 = array();
		$_REQUEST             = array();
		parent::tear_down();
	}

	/** The login page's head and heading, as wp-login.php's login_header() prints them through the same hooks. */
	private function login_header(): string {
		wp_enqueue_style( 'login' );
		do_action( 'login_enqueue_scripts' );
		ob_start();
		do_action( 'login_head' );
		$head = ob_get_clean();
		$url  = apply_filters( 'login_headerurl', __( 'https://wordpress.org/' ) );
		$text = apply_filters( 'login_headertext', __( 'Powered by WordPress' ) );
		return $head . '<h1 role="presentation" class="wp-login-logo"><a href="' . esc_url( $url ) . '">' . $text . "</a></h1>\n"
			. apply_filters( 'login_message', '' );
	}

	/** One rule's declarations from style.css, by its exact selector (after a rule or a comment). */
	private function rule( string $selector ): string {
		$css = file_get_contents( get_template_directory() . '/style.css' );
		$this->assertSame( 1, preg_match( '/(?:^|[}\/])\s*' . preg_quote( $selector, '/' ) . '\s*\{([^}]*)\}/', $css, $m ), "style.css has no rule for $selector." );
		return preg_replace( '/\s+/', ' ', $m[1] );
	}

	public function test_the_login_page_carries_the_dispatch_stylesheet_after_wordpress_own() {
		$html = $this->login_header();
		$this->assertStringContainsString( "id='dispatch-css'", $html, 'The login page has no Dispatch stylesheet.' );
		$this->assertStringContainsString( get_stylesheet_uri(), $html );
		$core = strpos( $html, 'load-styles.php' );
		$core = false === $core ? strpos( $html, "id='login-css'" ) : $core;
		$this->assertNotFalse( $core, "WordPress's login styles are missing." );
		$this->assertGreaterThan( $core, strpos( $html, "id='dispatch-css'" ), "Dispatch's styles come before WordPress's, so WordPress's win." );
		$this->assertContains( 'login', wp_styles()->registered['dispatch']->deps, "Dispatch's styles don't wait for WordPress's, whatever order they're queued in." );
		$this->assertStringContainsString( 'noindex', $html, 'The login page lost its noindex.' );
		// The heading's font is served from the theme, like the stylesheet, which the Private site leaves alone.
		$this->assertStringContainsString( 'url("assets/font/saira-condensed-bold.ttf")', file_get_contents( get_template_directory() . '/style.css' ) );
		$this->assertFileExists( get_template_directory() . '/assets/font/saira-condensed-bold.ttf' );
	}

	public function test_the_heading_is_dispatch_linking_home_not_the_wordpress_logo() {
		$html = $this->login_header();
		$this->assertStringContainsString( '<a href="' . esc_url( home_url( '/' ) ) . '">Dispatch</a></h1>', $html );
		$this->assertStringNotContainsString( 'wordpress.org', $html, 'The heading still links to wordpress.org.' );
		$this->assertStringNotContainsString( 'Powered by WordPress', $html );
		// WordPress draws its logo as the link's background and pushes the words off screen; the stylesheet undoes both.
		$logo = $this->rule( '.login h1.wp-login-logo a' );
		$this->assertStringContainsString( 'background: none', $logo, 'The WordPress logo still shows behind the heading.' );
		$this->assertStringContainsString( 'text-indent: 0', $logo, 'The word Dispatch is pushed off screen.' );
		$this->assertStringContainsString( 'Saira Condensed', $logo );
	}

	public function test_a_line_says_what_dispatch_is_above_what_the_screen_says() {
		$this->assertStringContainsString( 'The project tracker for you and your AI agents.', $this->login_header() );
		$notice = '<div class="notice notice-info message"><p>Please enter your username or email address.</p></div>';
		$out    = apply_filters( 'login_message', $notice );
		$this->assertStringEndsWith( $notice, $out, "The lost-password screen's own message was lost." );
		$this->assertStringStartsWith( '<p class="dispatch-tagline">', $out );
	}

	public function test_the_tab_says_dispatch_and_the_extras_are_gone_but_lost_password_stays() {
		$this->assertSame( 'Log In &ndash; Dispatch', apply_filters( 'login_title', 'Log In &lsaquo; Dispatch &#8212; WordPress', 'Log In' ) );
		$this->assertFalse( apply_filters( 'login_display_language_dropdown', true ), 'The language switcher shows.' );
		$this->assertStringContainsString( 'display: none', $this->rule( '.login #backtoblog' ) );
		$this->assertStringNotContainsString( 'display: none', $this->rule( '.login #nav' ), '"Lost your password?" is hidden.' );
		// The messages and the error box are on the dark panel, not WordPress's white.
		$this->assertStringContainsString( 'background: var(--panel)', $this->rule( '.login .message, .login .notice, .login .success' ) );
		$this->assertStringContainsString( 'border-left-color: var(--red)', $this->rule( '.login .notice-error, .login #login_error' ) );
	}

	public function test_a_visitor_is_still_sent_to_the_login_page() {
		$this->go_to( home_url( '/' ) );
		$sent = null;
		add_filter( 'wp_redirect', function ( $to ) use ( &$sent ) {
			$sent = $to;
			throw new RuntimeException( 'redirected' );
		} );
		try {
			do_action( 'template_redirect' );
		} catch ( RuntimeException $e ) {
			// stopped where WordPress would exit
		}
		$this->assertNotNull( $sent, 'A visitor was not sent anywhere.' );
		$this->assertStringStartsWith( wp_login_url(), $sent );
	}

	/** DSP-76: a reset link that expired or was used says so, with the way to a new one; a failed login stays generic. */
	public function test_an_expired_reset_link_says_so_and_a_failed_login_does_not_say_why() {
		$wp_message = '<strong>Error:</strong> Your password reset link has expired. Please request a new link below.';
		foreach ( array( 'expiredkey', 'invalidkey' ) as $error ) {
			$_GET     = array( 'action' => 'lostpassword', 'error' => $error );
			$_REQUEST = $_GET;
			$this->assertSame( 'This reset link has expired or was already used. <a href="' . esc_url( wp_lostpassword_url() ) . '">Ask for a new one.</a>', apply_filters( 'login_errors', $wp_message ), "$error reads as wrong details." );
		}
		$_GET     = array( 'action' => 'login', 'error' => 'expiredkey' );
		$_REQUEST = $_GET;
		$this->assertSame( 'Those details are not right.', apply_filters( 'login_errors', 'Unknown username.' ), 'Only the lost-password screen speaks of reset links.' );
		$_GET     = array();
		$_REQUEST = array();
		$this->assertSame( 'Those details are not right.', apply_filters( 'login_errors', '<strong>Error:</strong> The password you entered for the username <strong>omar</strong> is incorrect.' ), 'A failed login says why.' );
	}
}
