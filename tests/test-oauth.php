<?php
use Dispatch\Actor;
use Dispatch\AgentKeys;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\OAuth;

/**
 * The Claude app signs in (DSP-84): discovery, the client's identity from its document on claude.ai, the consent page,
 * codes tied to PKCE, rotating refresh tokens, and the bearer login that revoking the key cuts off.
 */
class Test_OAuth extends Dispatch_TestCase {

	const CLIENT = 'https://claude.ai/oauth/claude-client-metadata';
	const BACK   = 'https://claude.ai/api/mcp/auth_callback';

	private int $sarah;
	private string $verifier;
	/** The client document the mocked claude.ai serves. */
	private array $doc;
	private int $fetched = 0;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->sarah = $this->member( 'x' )->user_id;
		wp_update_user( array( 'ID' => $this->sarah, 'display_name' => 'Sarah' ) );
		$this->verifier = str_repeat( 'v', 50 );
		$this->doc      = array( 'client_id' => self::CLIENT, 'client_name' => 'Claude', 'redirect_uris' => array( self::BACK, 'https://evil.example/cb', 'http://localhost/callback' ) );
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
			$this->fetched++;
			return self::CLIENT === $url ? array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( $this->doc ), 'headers' => array(), 'cookies' => array() ) : new WP_Error( 'http', 'no' );
		}, 10, 3 );
		$GLOBALS['wp_rest_application_password_uuid'] = null;
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REQUEST_URI'], $_GET['rest_route'] );
		$GLOBALS['wp_rest_application_password_uuid'] = null;
		parent::tear_down();
	}

	private function request( array $change = array() ): array {
		return $change + array(
			'response_type'         => 'code',
			'client_id'             => self::CLIENT,
			'redirect_uri'          => self::BACK,
			'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $this->verifier, true ) ), '+/', '-_' ), '=' ),
			'code_challenge_method' => 'S256',
			'state'                 => 'st8',
			'resource'              => OAuth::resource(),
			'scope'                 => '',
		);
	}

	/** Allows the request and returns the code. */
	private function code( string $name = "Sarah's Claude" ): string {
		parse_str( (string) wp_parse_url( OAuth::allow( $this->sarah, $this->request(), $name ), PHP_URL_QUERY ), $q );
		return $q['code'];
	}

	private function post( string $path, array $body ): array {
		return OAuth::answer( 'POST', $path, $body );
	}

	private function tokens( ?string $code = null ): array {
		[ $status, $t ] = $this->post( '/oauth/token', array( 'grant_type' => 'authorization_code', 'code' => $code ?? $this->code(), 'client_id' => self::CLIENT, 'redirect_uri' => self::BACK, 'code_verifier' => $this->verifier, 'resource' => OAuth::resource() ) );
		$this->assertSame( 200, $status, wp_json_encode( $t ) );
		return $t;
	}

	/** Who a call to $path with this bearer token logs in as. */
	private function as_bearer( string $token, string $path = '/wp-json/mcp/dispatch' ): int {
		$_SERVER['HTTP_AUTHORIZATION'] = "Bearer $token";
		$_SERVER['REQUEST_URI']        = $path;
		return (int) OAuth::bearer( 0 );
	}

	private function keys(): array {
		return array_column( AgentKeys::list( $this->sarah ), 'name' );
	}

	public function test_the_discovery_documents_and_the_401_say_where_to_sign_in() {
		$home = untrailingslashit( home_url() );
		[ $s, $pr ] = OAuth::answer( 'GET', '/.well-known/oauth-protected-resource/wp-json/mcp/dispatch', array() );
		$this->assertSame( array( 200, "$home/wp-json/mcp/dispatch", array( $home ) ), array( $s, $pr['resource'], $pr['authorization_servers'] ) );
		[ $s, $as ] = OAuth::answer( 'GET', '/.well-known/oauth-authorization-server', array() );
		$this->assertSame( $home, $as['issuer'] );
		$this->assertTrue( $as['client_id_metadata_document_supported'] );
		$this->assertSame( array( 'none' ), $as['token_endpoint_auth_methods_supported'] );
		$this->assertSame( array( 'S256' ), $as['code_challenge_methods_supported'] );
		$this->assertArrayNotHasKey( 'registration_endpoint', $as, 'Claude uses the client document when there is no registration.' );
		$this->assertNull( OAuth::answer( 'GET', '/oauth/authorize/', array() ), 'The consent page is the theme\'s.' );
		$this->assertSame( 405, OAuth::answer( 'GET', '/oauth/token', array() )[0] );

		$r = OAuth::challenge( new WP_REST_Response( null, 401 ), null, new WP_REST_Request( 'POST', '/mcp/dispatch' ) );
		$this->assertSame( "Bearer resource_metadata=\"$home/.well-known/oauth-protected-resource/wp-json/mcp/dispatch\"", $r->get_headers()['WWW-Authenticate'] );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', OAuth::challenge( new WP_REST_Response( null, 401 ), null, new WP_REST_Request( 'GET', '/wp/v2/users' ) )->get_headers() );
		$this->assertArrayNotHasKey( 'WWW-Authenticate', OAuth::challenge( new WP_REST_Response( null, 200 ), null, new WP_REST_Request( 'POST', '/mcp/dispatch' ) )->get_headers() );
	}

	public function test_only_claude_on_its_own_hosts_may_ask() {
		$c = OAuth::check( $this->request() );
		$this->assertSame( array( self::CLIENT, 'Claude', self::BACK, 'claude.ai' ), array( $c['client_id'], $c['name'], $c['redirect_uri'], $c['host'] ) );
		$before = $this->fetched;
		foreach ( array( 'https://evil.example/client', 'http://claude.ai/oauth/x', 'https://claude.ai.evil.example/x', 'https://claude.ai:8443/x', 'https://u@claude.ai/x' ) as $id ) {
			$this->refused( 'invalid_client', fn() => OAuth::check( $this->request( array( 'client_id' => $id ) ) ) );
		}
		$this->assertSame( $before, $this->fetched, 'Nothing is fetched from another host.' );
		$this->refused( 'invalid_request', fn() => OAuth::check( $this->request( array( 'redirect_uri' => 'https://evil.example/cb' ) ) ) ); // listed, but not on claude.ai
		$this->refused( 'invalid_request', fn() => OAuth::check( $this->request( array( 'redirect_uri' => 'http://localhost/callback' ) ) ) );
		$this->refused( 'invalid_request', fn() => OAuth::check( $this->request( array( 'redirect_uri' => 'https://claude.ai/somewhere/else' ) ) ) ); // on the host, not listed
		$this->refused( 'invalid_request', fn() => OAuth::check( $this->request( array( 'code_challenge_method' => 'plain' ) ) ) );
		$this->refused( 'invalid_request', fn() => OAuth::check( $this->request( array( 'code_challenge' => '' ) ) ) );
		$this->refused( 'invalid_target', fn() => OAuth::check( $this->request( array( 'resource' => 'https://other.example/mcp' ) ) ) );
		$this->doc['client_id'] = 'https://claude.ai/someone-else'; // the document must name itself
		delete_transient( 'dispatch_oauth_client_' . md5( self::CLIENT ) );
		$this->refused( 'invalid_client', fn() => OAuth::check( $this->request() ) );
	}

	public function test_allow_makes_a_named_connection_and_a_code_deny_sends_a_refusal() {
		$to = OAuth::allow( $this->sarah, $this->request(), "Sarah's Claude" );
		$this->assertStringStartsWith( self::BACK . '?code=', $to );
		parse_str( (string) wp_parse_url( $to, PHP_URL_QUERY ), $q );
		$this->assertSame( array( 'st8', untrailingslashit( home_url() ) ), array( $q['state'], $q['iss'] ) );
		$this->assertSame( array( "Sarah's Claude" ), $this->keys(), 'Listed on her Dispatch home like a computer\'s key.' );
		$this->assertSame( "Sarah's Claude 2", OAuth::suggest_name( $this->sarah, 'Claude' ) );
		$row = Db::row( "SELECT * FROM {oauth} WHERE kind = 'code'" );
		$this->assertSame( hash( 'sha256', $q['code'] ), $row['hash'], 'Only the hash is kept.' );
		$this->assertLessThanOrEqual( 600, strtotime( $row['expires_at'] . ' UTC' ) - time(), 'A code lasts 10 minutes at most.' );

		$this->assertSame( self::BACK . '?error=access_denied&state=st8&iss=' . rawurlencode( untrailingslashit( home_url() ) ), OAuth::deny( $this->request() ) );
		$this->refused( 'invalid_request', fn() => OAuth::deny( $this->request( array( 'redirect_uri' => 'https://evil.example/cb' ) ) ) );
		$this->refused( 'forbidden', fn() => OAuth::allow( self::factory()->user->create( array( 'role' => 'subscriber' ) ), $this->request(), 'X' ) );
	}

	public function test_a_code_is_used_once_with_its_verifier_and_gives_an_hour_long_token() {
		$t = $this->tokens();
		$this->assertSame( array( 'Bearer', 3600 ), array( $t['token_type'], $t['expires_in'] ) );
		$this->assertNotEmpty( $t['refresh_token'] );
		$this->assertSame( '0', Db::value( 'SELECT COUNT(*) FROM {oauth} WHERE hash = %s', $t['access_token'] ), 'Never the token itself.' );
		$this->assertLessThanOrEqual( 3600, strtotime( Db::value( "SELECT expires_at FROM {oauth} WHERE kind = 'access'" ) . ' UTC' ) - time() );

		$bad = fn( array $change ) => $this->post( '/oauth/token', $change + array( 'grant_type' => 'authorization_code', 'code' => $this->code( 'C' . wp_rand() ), 'client_id' => self::CLIENT, 'redirect_uri' => self::BACK, 'code_verifier' => $this->verifier ) );
		$this->assertSame( array( 400, 'invalid_grant' ), array( $bad( array( 'code_verifier' => str_repeat( 'w', 50 ) ) )[0], $bad( array( 'code_verifier' => str_repeat( 'w', 50 ) ) )[1]['error'] ) );
		$this->assertSame( 'invalid_grant', $bad( array( 'code_verifier' => '' ) )[1]['error'] );
		$this->assertSame( 'invalid_grant', $bad( array( 'redirect_uri' => 'https://claude.ai/other' ) )[1]['error'] );
		$this->assertSame( 'invalid_grant', $bad( array( 'client_id' => 'https://claude.ai/other' ) )[1]['error'] );
		$this->assertSame( 'invalid_target', $bad( array( 'resource' => 'https://other.example/mcp' ) )[1]['error'] );
		$this->assertSame( 'unsupported_grant_type', $bad( array( 'grant_type' => 'password' ) )[1]['error'] );

		$code = $this->code( 'Late' );
		Db::update( 'oauth', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'hash' => hash( 'sha256', $code ) ) );
		$this->assertSame( 'invalid_grant', $this->post( '/oauth/token', array( 'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLIENT, 'redirect_uri' => self::BACK, 'code_verifier' => $this->verifier ) )[1]['error'] );

		$code  = $this->code( 'Twice' );
		$first = $this->tokens( $code );
		$again = $this->post( '/oauth/token', array( 'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLIENT, 'redirect_uri' => self::BACK, 'code_verifier' => $this->verifier ) );
		$this->assertSame( 'invalid_grant', $again[1]['error'] );
		$this->assertNotContains( 'Twice', $this->keys(), 'A code used twice revokes its connection.' );
		$this->assertSame( 0, $this->as_bearer( $first['access_token'] ) );
	}

	public function test_refresh_tokens_rotate_and_a_reused_one_revokes_the_connection() {
		$t   = $this->tokens();
		$new = $this->post( '/oauth/token', array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'], 'client_id' => self::CLIENT ) );
		$this->assertSame( 200, $new[0] );
		$this->assertNotSame( $t['refresh_token'], $new[1]['refresh_token'] );
		$this->assertSame( $this->sarah, $this->as_bearer( $new[1]['access_token'] ) );

		$old = $this->post( '/oauth/token', array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) );
		$this->assertSame( array( 400, 'invalid_grant' ), array( $old[0], $old[1]['error'] ) );
		$this->assertSame( array(), $this->keys(), 'Reusing a refresh token revokes the connection.' );
		$this->assertSame( 0, $this->as_bearer( $new[1]['access_token'] ) );
		$this->assertSame( 'invalid_grant', $this->post( '/oauth/token', array( 'grant_type' => 'refresh_token', 'refresh_token' => $new[1]['refresh_token'] ) )[1]['error'] );
		$this->assertSame( 'invalid_grant', $this->post( '/oauth/token', array( 'grant_type' => 'refresh_token', 'refresh_token' => 'made-up' ) )[1]['error'] );
	}

	public function test_the_bearer_logs_in_as_the_connection_on_dispatchs_routes_only_until_revoked() {
		$t = $this->tokens();
		$this->assertSame( $this->sarah, $this->as_bearer( $t['access_token'] ) );
		wp_set_current_user( $this->sarah );
		$this->assertSame( "Sarah's Claude", Actor::current()->agent, 'The connection\'s name is the agent name.' );
		$this->assertSame( $this->sarah, $this->as_bearer( $t['access_token'], '/wp-json/dispatch/v1/attachments/3' ) );
		foreach ( array( '/wp-admin/', '/p/DSP/', '/wp-json/wp/v2/users', '/wp-login.php', '/wp-json/mcp/dispatchx' ) as $path ) {
			$this->assertSame( 0, $this->as_bearer( $t['access_token'], $path ), "Not on $path." );
		}
		$this->assertSame( 7, (int) OAuth::bearer( 7 ), 'Someone already logged in stays who they are.' );
		$this->assertSame( 0, $this->as_bearer( 'made-up-token-of-some-length' ) );
		$_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . $t['access_token'];
		$this->assertSame( 0, (int) OAuth::bearer( 0 ) );

		Db::update( 'oauth', array( 'expires_at' => gmdate( 'Y-m-d H:i:s', time() - 1 ) ), array( 'kind' => 'access' ) );
		$this->assertSame( 0, $this->as_bearer( $t['access_token'] ), 'Not after its hour.' );

		$t2 = $this->post( '/oauth/token', array( 'grant_type' => 'refresh_token', 'refresh_token' => $t['refresh_token'] ) )[1];
		$this->assertSame( $this->sarah, $this->as_bearer( $t2['access_token'] ) );
		AgentKeys::revoke( $this->sarah, AgentKeys::list( $this->sarah )[0]['uuid'] );
		$this->assertSame( 0, $this->as_bearer( $t2['access_token'] ), 'Revoke on the Dispatch home cuts it off at once.' );
		$this->assertSame( 'invalid_grant', $this->post( '/oauth/token', array( 'grant_type' => 'refresh_token', 'refresh_token' => $t2['refresh_token'] ) )[1]['error'] );
	}

	public function test_the_app_can_revoke_its_own_connection() {
		$t = $this->tokens();
		$this->assertSame( array( 200, array() ), $this->post( '/oauth/revoke', array( 'token' => $t['refresh_token'] ) ) );
		$this->assertSame( array(), $this->keys() );
		$this->assertSame( 0, $this->as_bearer( $t['access_token'] ) );
		$this->assertSame( array( 200, array() ), $this->post( '/oauth/revoke', array( 'token' => 'unknown' ) ) );
	}

	public function test_the_consent_page_names_the_app_and_its_return_host_and_needs_the_nonce() {
		wp_set_current_user( $this->sarah );
		$_GET = $this->request();
		$this->go_to( add_query_arg( array_map( 'rawurlencode', $this->request() ), home_url( '/oauth/authorize/' ) ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$_GET = array();
		$this->assertStringContainsString( 'Claude wants to use Dispatch as you', $html );
		$this->assertStringContainsString( '<b>claude.ai</b>', $html );
		$this->assertStringContainsString( 'value="Sarah&#039;s Claude"', $html );
		$this->assertStringContainsString( 'name="_wpnonce"', $html );

		$post  = $this->request() + array( 'name' => 'My app', 'choice' => 'allow' );
		$stale = DispatchTheme\authorize( $post + array( '_wpnonce' => 'nope' ) );
		$this->assertStringContainsString( 'oauth_error=', $stale );
		$this->assertSame( array(), $this->keys(), 'Nothing made without the nonce.' );
		$this->assertStringStartsWith( self::BACK . '?error=access_denied', DispatchTheme\authorize( array( 'choice' => 'deny', '_wpnonce' => wp_create_nonce( 'dispatch_oauth' ) ) + $post ) );
		$this->assertStringStartsWith( self::BACK . '?code=', DispatchTheme\authorize( $post + array( '_wpnonce' => wp_create_nonce( 'dispatch_oauth' ) ) ) );
		$this->assertSame( array( 'My app' ), $this->keys() );
		$this->assertStringContainsString( 'oauth_error=', DispatchTheme\authorize( $post + array( '_wpnonce' => wp_create_nonce( 'dispatch_oauth' ) ) ), 'A name she has already: asked again.' );
		$this->assertNull( DispatchTheme\authorize( array( 'redirect_uri' => 'https://evil.example/cb' ) + $post + array( '_wpnonce' => wp_create_nonce( 'dispatch_oauth' ) ) ), 'A bad request sends nobody anywhere.' );
	}
}
