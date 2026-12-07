<?php
/**
 * The site stays private (DSP-45), through the plugin's Private site setting (DSP-213, Dispatch\PrivateSite): it sends every
 * visitor to the login, refuses the REST API without credentials, keeps the site out of search engines and keeps the
 * doors a private tracker doesn't use closed. Each check here was broken on purpose to show it catches the opening.
 *
 * Not here: the response headers sent on send_headers (X-Robots-Tag and the rest). PHP's command line keeps no
 * headers to read back, so they are checked live (DEPLOY.md); the same noindex is in every page's head, tested below.
 */
class Test_Lockdown extends Dispatch_TestCase {

	public function set_up() {
		parent::set_up();
		// Per request in WordPress: a failed key login in an earlier test leaves it set, and its refusal would come first.
		global $wp_rest_application_password_status, $wp_rest_auth_cookie;
		$wp_rest_application_password_status = null;
		$wp_rest_auth_cookie                 = null;
	}

	public function tear_down() {
		remove_all_filters( 'wp_redirect' );
		remove_all_filters( 'wp_doing_ajax' );
		delete_option( Dispatch\PrivateSite::OPTION );
		parent::tear_down();
	}

	/** Where template_redirect sends this visit, or null when the page is shown. */
	private function redirect_from( string $url ): ?string {
		$this->go_to( $url );
		$sent = null;
		add_filter( 'wp_redirect', function ( $to ) use ( &$sent ) {
			$sent = $to;
			throw new RuntimeException( 'redirected' ); // where WordPress would exit
		} );
		try {
			do_action( 'template_redirect' );
		} catch ( RuntimeException $e ) {
			// stopped where WordPress would exit
		}
		remove_all_filters( 'wp_redirect' );
		return $sent;
	}

	public function test_every_page_sends_a_visitor_to_the_login() {
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'post_title' => 'Hello' ) );
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'about' ) );
		foreach ( array( home_url( '/' ), get_permalink( $post ), get_permalink( $page ), home_url( '/?s=secret' ), home_url( '/?feed=rss2' ), home_url( '/no-such-page/' ) ) as $url ) {
			wp_set_current_user( 0 );
			$to = $this->redirect_from( $url );
			$this->assertNotNull( $to, "A visitor saw $url." );
			$this->assertStringStartsWith( wp_login_url(), $to, "$url went somewhere other than the login." );
		}
	}

	public function test_a_logged_in_person_is_not_sent_away_by_the_lockdown() {
		wp_set_current_user( $this->member()->user_id );
		$post = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		$to   = $this->redirect_from( get_permalink( $post ) );
		$this->assertTrue( null === $to || ! str_starts_with( $to, wp_login_url() ), 'A logged-in person was sent to the login.' );
	}

	public function test_the_rest_api_refuses_anyone_without_credentials() {
		wp_set_current_user( 0 );
		$refused = rest_get_server()->check_authentication();
		$this->assertWPError( $refused, 'The REST API let a visitor in.' );
		$this->assertSame( array( 'dispatch_login_required', 401 ), array( $refused->get_error_code(), $refused->get_error_data()['status'] ) );

		// The whole API, through the real request path: the users list, the MCP server and a Dispatch ability.
		foreach ( array( array( 'GET', '/wp/v2/users' ), array( 'POST', '/mcp/dispatch' ), array( 'GET', '/wp-abilities/v1/abilities/dispatch/whoami/run' ) ) as list( $method, $route ) ) {
			$this->assertSame( 401, $this->serve( $method, $route ), "$method $route answered a visitor." );
		}

		$earlier = new WP_Error( 'rest_cookie_invalid_nonce', 'Cookie check failed', array( 'status' => 403 ) );
		$this->assertSame( $earlier, apply_filters( 'rest_authentication_errors', $earlier ), 'An earlier refusal stands.' );

		wp_set_current_user( $this->member()->user_id );
		$this->assertNotWPError( rest_get_server()->check_authentication(), 'Someone logged in was refused.' );
	}

	/**
	 * A browser's login cookie alone isn't credentials: WordPress's cookie check (priority 100) signs out a caller that
	 * sent no nonce, and the lockdown runs after it, so another site can't make a logged-in browser call the API.
	 */
	public function test_a_login_cookie_without_a_nonce_is_refused() {
		global $wp_rest_auth_cookie;
		wp_set_current_user( $this->member()->user_id );
		$wp_rest_auth_cookie = true; // logged in by cookie, as a browser is
		unset( $_REQUEST['_wpnonce'], $_SERVER['HTTP_X_WP_NONCE'] );
		$refused = rest_get_server()->check_authentication();
		$wp_rest_auth_cookie = null;
		$this->assertWPError( $refused, 'A logged-in browser got in without a nonce.' );
		$this->assertSame( 'dispatch_login_required', $refused->get_error_code() );
	}

	/** The status a REST request gets through serve_request, where the authentication check runs. */
	private function serve( string $method, string $route ): int {
		$status = 0;
		$catch  = function ( $served, $result ) use ( &$status ) {
			$status = $result->get_status();
			return true; // served: nothing printed
		};
		add_filter( 'rest_pre_serve_request', $catch, 10, 2 );
		$_SERVER['REQUEST_METHOD'] = $method;
		rest_get_server()->serve_request( $route );
		remove_filter( 'rest_pre_serve_request', $catch, 10 );
		return $status;
	}

	public function test_it_is_kept_out_of_search_engines() {
		$this->go_to( home_url( '/' ) );
		ob_start();
		wp_robots();
		$meta = ob_get_clean();
		foreach ( array( 'noindex', 'nofollow', 'noarchive' ) as $word ) {
			$this->assertStringContainsString( $word, $meta, "The page's head lacks $word." );
		}
		$this->assertFalse( apply_filters( 'wp_sitemaps_enabled', true ), 'Sitemaps are on.' );
		$this->assertFalse( has_action( 'wp_head', 'rest_output_link_wp_head' ), 'Pages point to the REST API.' );
		$this->assertFalse( has_action( 'wp_head', 'wp_generator' ), 'Pages say the WordPress version.' );
		$this->assertSame( '', apply_filters( 'the_generator', '<meta name="generator" content="WordPress" />', 'html' ) );
	}

	public function test_the_doors_a_private_tracker_doesnt_use_are_closed() {
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'comment_status' => 'open', 'ping_status' => 'open' ) );
		$this->assertFalse( apply_filters( 'xmlrpc_enabled', true ), 'XML-RPC is on.' );
		$this->assertFalse( pings_open( $post ), 'Pingbacks are open.' );
		$this->assertFalse( comments_open( $post ), 'Comments are open.' );
		self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_approved' => 1 ) );
		$this->assertSame( array(), apply_filters( 'comments_array', get_comments( array( 'post_id' => $post ) ), $post ), 'Comments are shown.' );
		$this->assertArrayNotHasKey( 'X-Pingback', apply_filters( 'wp_headers', array( 'X-Pingback' => 'http://example.org/xmlrpc.php' ), null ) );
	}

	public function test_admin_ajax_answers_no_visitor() {
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', fn() => function ( $message ) {
			throw new WPDieException( is_string( $message ) ? $message : '' );
		} );
		wp_set_current_user( 0 );
		try {
			do_action( 'admin_init' );
			$this->fail( 'admin-ajax let a visitor through.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( 'Log in first.', $e->getMessage() );
		}
	}

	/** DSP-213: on for a site that never saved the setting, so an install from before it stays private. */
	public function test_a_site_that_never_saved_the_setting_is_private() {
		delete_option( Dispatch\PrivateSite::OPTION );
		$this->assertTrue( Dispatch\PrivateSite::on() );
		update_option( Dispatch\PrivateSite::OPTION, '1' );
		$this->assertTrue( Dispatch\PrivateSite::on() );
	}

	public function test_with_the_setting_off_the_site_is_open_but_the_unused_doors_stay_shut() {
		update_option( Dispatch\PrivateSite::OPTION, '0' );
		$post = self::factory()->post->create( array( 'post_status' => 'publish', 'comment_status' => 'open' ) );
		wp_set_current_user( 0 );
		$this->assertNull( $this->redirect_from( get_permalink( $post ) ), 'A public site still sent a visitor to the login.' );
		$this->assertNotWPError( apply_filters( 'rest_authentication_errors', null ), 'A public site still refused the REST API.' );
		$robots = apply_filters( 'wp_robots', array() );
		$this->assertArrayNotHasKey( 'noindex', $robots, 'A public site still asks search engines away.' );
		$this->assertTrue( apply_filters( 'wp_sitemaps_enabled', true ) );
		$this->assertFalse( apply_filters( 'xmlrpc_enabled', true ), 'XML-RPC opened with the site.' );
		$this->assertFalse( comments_open( $post ), 'Comments opened with the site.' );
		$this->assertSame( 'Those details are not right.', apply_filters( 'login_errors', 'Unknown username.' ) );
	}

	public function test_the_setting_is_a_checkbox_under_settings_general() {
		global $wp_settings_fields;
		Dispatch\PrivateSite::setting(); // on admin_init
		$this->assertArrayHasKey( Dispatch\PrivateSite::OPTION, $wp_settings_fields['general']['default'] );
		$this->assertSame( 'Private site', $wp_settings_fields['general']['default'][ Dispatch\PrivateSite::OPTION ]['title'] );
		ob_start();
		call_user_func( $wp_settings_fields['general']['default'][ Dispatch\PrivateSite::OPTION ]['callback'] );
		$this->assertStringContainsString( 'name="dispatch_private_site" value="1" checked=\'checked\'', ob_get_clean(), 'Ticked by default.' );
		// options.php saves an unticked box as nothing: it must read as off, and a ticked one as on.
		update_option( Dispatch\PrivateSite::OPTION, null );
		$this->assertSame( '0', get_option( Dispatch\PrivateSite::OPTION ) );
		$this->assertFalse( Dispatch\PrivateSite::on() );
		update_option( Dispatch\PrivateSite::OPTION, 'on' );
		$this->assertSame( '1', get_option( Dispatch\PrivateSite::OPTION ) );
	}
}
