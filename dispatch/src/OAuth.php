<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

/**
 * The Claude app signs in to Dispatch (DSP-84), with the MCP sign-in standard: OAuth 2.1 with PKCE, the two discovery
 * documents, and Client ID Metadata Documents for the client's identity.
 *
 *   GET  /.well-known/oauth-protected-resource/wp-json/mcp/dispatch   what guards the MCP server (RFC 9728)
 *   GET  /.well-known/oauth-authorization-server                       where to sign in (RFC 8414)
 *   GET  /oauth/authorize/                                             the consent page (the theme's)
 *   POST /oauth/token                                                  a code or refresh token for tokens
 *   POST /oauth/revoke                                                 ends the connection (RFC 7009)
 *
 * Each connection is a Dispatch key (an application password named by the person), so it is listed on their Dispatch
 * home, its name is the agent name, and revoking it there cuts the app off at its next call. The key's own password is
 * never used or shown: the app holds an access token, which Dispatch stores only as a hash.
 *
 * Only Anthropic's clients may connect: the client's document must be on claude.ai or claude.com, and so must the
 * address the code is sent back to. Anyone else gets an error page, never a code.
 */
final class OAuth {

	/** The hosts a client's document and its return address must be on. */
	const HOSTS = array( 'claude.ai', 'claude.com' );

	const CODE_SECONDS    = 300;
	const ACCESS_SECONDS  = 3600;
	const REFRESH_SECONDS = 2592000; // 30 days

	public static function hook(): void {
		add_action( 'parse_request', array( self::class, 'serve' ), 0 );
		add_filter( 'determine_current_user', array( self::class, 'bearer' ), 30 );
		add_filter( 'rest_post_dispatch', array( self::class, 'challenge' ), 10, 3 );
	}

	/** The MCP server's address, exactly as people paste it. */
	public static function resource(): string {
		return untrailingslashit( rest_url( 'mcp/dispatch' ) );
	}

	public static function issuer(): string {
		return untrailingslashit( home_url() );
	}

	public static function resource_metadata_url(): string {
		return self::issuer() . '/.well-known/oauth-protected-resource' . wp_parse_url( self::resource(), PHP_URL_PATH );
	}

	public static function protected_resource(): array {
		return array(
			'resource'                 => self::resource(),
			'authorization_servers'    => array( self::issuer() ),
			'bearer_methods_supported' => array( 'header' ),
			'resource_name'            => 'Dispatch',
		);
	}

	public static function server_metadata(): array {
		return array(
			'issuer'                                         => self::issuer(),
			'authorization_endpoint'                         => home_url( '/oauth/authorize/' ),
			'token_endpoint'                                 => home_url( '/oauth/token' ),
			'revocation_endpoint'                            => home_url( '/oauth/revoke' ),
			'response_types_supported'                       => array( 'code' ),
			'grant_types_supported'                          => array( 'authorization_code', 'refresh_token' ),
			'code_challenge_methods_supported'               => array( 'S256' ),
			'token_endpoint_auth_methods_supported'          => array( 'none' ),
			'revocation_endpoint_auth_methods_supported'     => array( 'none' ),
			'client_id_metadata_document_supported'          => true,
			'authorization_response_iss_parameter_supported' => true,
			'scopes_supported'                               => array( 'dispatch', 'offline_access' ),
		);
	}

	/** Sends the answer for one of the addresses above and stops, or returns for any other address. */
	public static function serve(): void {
		$path = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
		$a    = self::answer( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ), $path, wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification -- the client proves itself with the code, the verifier or the token
		if ( null === $a ) {
			return;
		}
		status_header( $a[0] );
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Cache-Control: no-store' );
		echo wp_json_encode( $a[1], JSON_UNESCAPED_SLASHES );
		exit;
	}

	/** [status, body] for a request to one of the addresses, or null when $path isn't one of them. */
	public static function answer( string $method, string $path, array $post ): ?array {
		$base = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
		if ( '' !== $base && str_starts_with( $path, $base . '/' ) ) {
			$path = substr( $path, strlen( $base ) );
		}
		$path = '/' . trim( $path, '/' );
		if ( '/.well-known/oauth-protected-resource' . wp_parse_url( self::resource(), PHP_URL_PATH ) === $path ) {
			return array( 200, self::protected_resource() );
		}
		if ( '/.well-known/oauth-authorization-server' === $path ) {
			return array( 200, self::server_metadata() );
		}
		if ( '/oauth/token' !== $path && '/oauth/revoke' !== $path ) {
			return null;
		}
		if ( 'POST' !== strtoupper( $method ) ) {
			return array( 405, array( 'error' => 'invalid_request', 'error_description' => 'Send a POST.' ) );
		}
		$post = array_map( fn( $v ) => is_string( $v ) ? $v : '', $post );
		try {
			return array( 200, '/oauth/token' === $path ? self::token( $post ) : self::revoke( $post ) );
		} catch ( Error $e ) {
			return array( $e->status, array( 'error' => $e->slug, 'error_description' => $e->getMessage() ) );
		}
	}

	/**
	 * Checks an authorization request and returns the client: ['client_id', 'name', 'redirect_uri', 'host']. A
	 * request that fails here never sends anyone back, since the return address can't be trusted.
	 */
	public static function check( array $q ): array {
		$q = array_map( fn( $v ) => is_string( $v ) ? $v : '', $q );
		if ( 'code' !== ( $q['response_type'] ?? '' ) ) {
			throw new Error( 'invalid_request', 'Dispatch only gives out codes (response_type=code).', 400 );
		}
		$client = self::client( $q['client_id'] ?? '' );
		$back   = $q['redirect_uri'] ?? '';
		if ( ! in_array( $back, $client['redirect_uris'], true ) || ! self::on_our_hosts( $back ) ) {
			throw new Error( 'invalid_request', 'That return address is not one of this app\'s, on claude.ai or claude.com.', 400 );
		}
		if ( 'S256' !== ( $q['code_challenge_method'] ?? '' ) || ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $q['code_challenge'] ?? '' ) ) {
			throw new Error( 'invalid_request', 'Dispatch needs a PKCE code challenge, made with S256.', 400 );
		}
		if ( '' !== ( $q['resource'] ?? '' ) && self::resource() !== $q['resource'] ) {
			throw new Error( 'invalid_target', 'That is not this Dispatch server.', 400 );
		}
		return array( 'client_id' => $client['client_id'], 'name' => $client['name'], 'redirect_uri' => $back, 'host' => (string) wp_parse_url( $back, PHP_URL_HOST ) );
	}

	/**
	 * The person allowed it: makes the connection (a Dispatch key named $name) and a code, and returns where to send
	 * the browser.
	 */
	public static function allow( int $user_id, array $q, string $name ): string {
		if ( ! user_can( $user_id, Roles::WRITE ) ) {
			throw new Error( 'forbidden', 'Only a Dispatch user can connect an app.', 403 );
		}
		$c    = self::check( $q );
		$key  = AgentKeys::generate( $user_id, $name );
		$code = self::random();
		Db::insert( 'oauth', array(
			'kind'         => 'code',
			'hash'         => hash( 'sha256', $code ),
			'user_id'      => $user_id,
			'app_uuid'     => $key['uuid'],
			'client_id'    => $c['client_id'],
			'redirect_uri' => $c['redirect_uri'],
			'challenge'    => (string) $q['code_challenge'],
			'resource'     => self::resource(),
			'expires_at'   => gmdate( 'Y-m-d H:i:s', time() + self::CODE_SECONDS ),
			'created_at'   => Db::now(),
		) );
		return self::back( $c['redirect_uri'], array( 'code' => $code, 'state' => (string) ( $q['state'] ?? '' ), 'iss' => self::issuer() ) );
	}

	/** The request's own words, the ones the consent form carries through. */
	const PARAMS = array( 'response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'resource', 'scope' );

	/** A name for the connection nobody else of theirs has: "Sarah's Claude", then "Sarah's Claude 2"... */
	public static function suggest_name( int $user_id, string $client ): string {
		$user  = get_userdata( $user_id );
		$base  = mb_substr( ( $user ? $user->display_name : 'Your' ) . "'s $client", 0, 90 );
		$taken = array_map( 'strtolower', array_column( AgentKeys::list( $user_id ), 'name' ) );
		$name  = $base;
		for ( $n = 2; in_array( strtolower( $name ), $taken, true ); $n++ ) {
			$name = "$base $n";
		}
		return $name;
	}

	/** The person said no. */
	public static function deny( array $q ): string {
		$c = self::check( $q );
		return self::back( $c['redirect_uri'], array( 'error' => 'access_denied', 'state' => (string) ( $q['state'] ?? '' ), 'iss' => self::issuer() ) );
	}

	/**
	 * The client's identity, from its Client ID Metadata Document: an https address on claude.ai or claude.com, whose
	 * JSON names itself and lists its return addresses. Kept for an hour.
	 */
	public static function client( string $id ): array {
		if ( ! self::on_our_hosts( $id ) ) {
			throw new Error( 'invalid_client', 'Only the Claude app can connect: its client ID is an https address on claude.ai or claude.com.', 400 );
		}
		$cache = 'dispatch_oauth_client_' . md5( $id );
		$doc   = get_transient( $cache );
		if ( ! is_array( $doc ) ) {
			$r = wp_safe_remote_get( $id, array( 'timeout' => 5, 'redirection' => 0, 'limit_response_size' => 16384, 'headers' => array( 'Accept' => 'application/json' ) ) );
			$doc = is_wp_error( $r ) || 200 !== wp_remote_retrieve_response_code( $r ) ? null : json_decode( wp_remote_retrieve_body( $r ), true );
			if ( ! is_array( $doc ) || ( $doc['client_id'] ?? '' ) !== $id || ! is_array( $doc['redirect_uris'] ?? null ) ) {
				throw new Error( 'invalid_client', "Dispatch couldn't read the app's identity at $id.", 400 );
			}
			set_transient( $cache, $doc, HOUR_IN_SECONDS );
		}
		$name = trim( sanitize_text_field( is_string( $doc['client_name'] ?? null ) ? $doc['client_name'] : '' ) );
		return array(
			'client_id'     => $id,
			'name'          => '' === $name ? (string) wp_parse_url( $id, PHP_URL_HOST ) : mb_substr( $name, 0, 60 ),
			'redirect_uris' => array_values( array_filter( $doc['redirect_uris'], 'is_string' ) ),
		);
	}

	/** An https address on claude.ai or claude.com, with no user name, password or port. */
	public static function on_our_hosts( string $url ): bool {
		$u = wp_parse_url( $url );
		return is_array( $u ) && 'https' === ( $u['scheme'] ?? '' ) && in_array( strtolower( $u['host'] ?? '' ), self::HOSTS, true )
			&& ! isset( $u['user'] ) && ! isset( $u['pass'] ) && ! isset( $u['port'] );
	}

	/** The token endpoint: a code for tokens, or a refresh token for new ones. */
	private static function token( array $p ): array {
		$grant = $p['grant_type'] ?? '';
		if ( 'authorization_code' === $grant ) {
			return self::exchange( $p );
		}
		if ( 'refresh_token' === $grant ) {
			return self::refresh( $p );
		}
		throw new Error( 'unsupported_grant_type', 'Dispatch takes authorization_code and refresh_token.', 400 );
	}

	private static function exchange( array $p ): array {
		$row = self::find( 'code', $p['code'] ?? '' );
		if ( ! $row ) {
			throw new Error( 'invalid_grant', 'That code is unknown.', 400 );
		}
		if ( ! self::use_up( $row ) ) {
			self::cut_off( $row );
			throw new Error( 'invalid_grant', 'That code was used already, so the connection is revoked. Connect again.', 400 );
		}
		if ( strtotime( $row['expires_at'] . ' UTC' ) < time() ) {
			throw new Error( 'invalid_grant', 'That code has expired. Connect again.', 400 );
		}
		if ( ( $p['client_id'] ?? '' ) !== $row['client_id'] || ( $p['redirect_uri'] ?? '' ) !== $row['redirect_uri'] ) {
			throw new Error( 'invalid_grant', 'That code was given to another app or return address.', 400 );
		}
		if ( '' !== ( $p['resource'] ?? '' ) && $p['resource'] !== $row['resource'] ) {
			throw new Error( 'invalid_target', 'That is not this Dispatch server.', 400 );
		}
		$verifier = $p['code_verifier'] ?? '';
		if ( ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier ) || ! hash_equals( $row['challenge'], self::b64( hash( 'sha256', $verifier, true ) ) ) ) {
			throw new Error( 'invalid_grant', 'The code verifier does not match the challenge.', 400 );
		}
		return self::issue( $row );
	}

	private static function refresh( array $p ): array {
		$row = self::find( 'refresh', $p['refresh_token'] ?? '' );
		if ( ! $row ) {
			throw new Error( 'invalid_grant', 'That refresh token is unknown or revoked. Connect again.', 400 );
		}
		if ( ! self::use_up( $row ) ) {
			// A refresh token is used once; a second use means someone else has a copy.
			self::cut_off( $row );
			throw new Error( 'invalid_grant', 'That refresh token was used already, so the connection is revoked. Connect again.', 400 );
		}
		if ( strtotime( $row['expires_at'] . ' UTC' ) < time() || ! self::alive( $row ) ) {
			throw new Error( 'invalid_grant', 'That connection has expired or was revoked. Connect again.', 400 );
		}
		if ( '' !== ( $p['client_id'] ?? '' ) && $p['client_id'] !== $row['client_id'] ) {
			throw new Error( 'invalid_grant', 'That refresh token was given to another app.', 400 );
		}
		return self::issue( $row );
	}

	/** Revoking either token ends the whole connection. Unknown tokens are answered the same (RFC 7009). */
	private static function revoke( array $p ): array {
		$token = $p['token'] ?? '';
		$row   = self::find( 'access', $token ) ?? self::find( 'refresh', $token );
		if ( $row ) {
			self::cut_off( $row );
		}
		return array();
	}

	/** A new access token and refresh token for the connection in $row. */
	private static function issue( array $row ): array {
		if ( ! self::alive( $row ) ) {
			throw new Error( 'invalid_grant', 'That connection was revoked. Connect again.', 400 );
		}
		$tokens = array( 'access' => self::random(), 'refresh' => self::random() );
		foreach ( $tokens as $kind => $t ) {
			Db::insert( 'oauth', array(
				'kind'         => $kind,
				'hash'         => hash( 'sha256', $t ),
				'user_id'      => (int) $row['user_id'],
				'app_uuid'     => $row['app_uuid'],
				'client_id'    => $row['client_id'],
				'redirect_uri' => $row['redirect_uri'],
				'resource'     => $row['resource'],
				'expires_at'   => gmdate( 'Y-m-d H:i:s', time() + ( 'access' === $kind ? self::ACCESS_SECONDS : self::REFRESH_SECONDS ) ),
				'created_at'   => Db::now(),
			) );
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', Schema::table( 'oauth' ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) ) );
		return array(
			'access_token'  => $tokens['access'],
			'token_type'    => 'Bearer',
			'expires_in'    => self::ACCESS_SECONDS,
			'refresh_token' => $tokens['refresh'],
			'scope'         => 'dispatch',
		);
	}

	/**
	 * Logs in a request that carries a live access token, on Dispatch's REST and MCP addresses only: never pages,
	 * wp-admin or cookies. The connection's key becomes the request's application password, so its name is the agent
	 * name, as for any key (DSP-55).
	 */
	public static function bearer( $user_id ) {
		if ( $user_id || ! self::on_dispatch_route() ) {
			return $user_id;
		}
		$h = (string) ( $_SERVER['HTTP_AUTHORIZATION'] ?? ( $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '' ) );
		if ( ! preg_match( '/^Bearer ([A-Za-z0-9_-]{20,200})$/i', trim( $h ), $m ) ) {
			return $user_id;
		}
		$row = self::find( 'access', $m[1] );
		if ( ! $row || strtotime( $row['expires_at'] . ' UTC' ) < time() || ! self::alive( $row ) ) {
			return $user_id;
		}
		$GLOBALS['wp_rest_application_password_uuid'] = $row['app_uuid']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- WordPress's own global, set as its application passwords do
		\WP_Application_Passwords::record_application_password_usage( (int) $row['user_id'], $row['app_uuid'] );
		return (int) $row['user_id'];
	}

	/** Whether this request is for Dispatch's MCP server or its own REST routes. */
	public static function on_dispatch_route(): bool {
		$route = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ? $_GET['rest_route'] : null; // phpcs:ignore WordPress.Security.NonceVerification
		if ( null === $route ) {
			$path   = (string) wp_parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
			$prefix = untrailingslashit( (string) wp_parse_url( rest_url(), PHP_URL_PATH ) );
			if ( ! str_starts_with( $path, $prefix . '/' ) ) {
				return false;
			}
			$route = substr( $path, strlen( $prefix ) );
		}
		return 1 === preg_match( '#^/(mcp/dispatch|dispatch/v1)(/|$)#', $route );
	}

	/** A 401 from the MCP server says where to sign in, which is how the Claude app finds out. */
	public static function challenge( $response, $server, $request ) {
		if ( $response instanceof \WP_HTTP_Response && 401 === $response->get_status() && $request instanceof \WP_REST_Request && 1 === preg_match( '#^/mcp/dispatch(/|$)#', $request->get_route() ) ) {
			$response->header( 'WWW-Authenticate', 'Bearer resource_metadata="' . self::resource_metadata_url() . '"' );
		}
		return $response;
	}

	/** Ends a connection: its key and every code and token it has. */
	private static function cut_off( array $row ): void {
		\WP_Application_Passwords::delete_application_password( (int) $row['user_id'], $row['app_uuid'] );
		Db::delete( 'oauth', array( 'app_uuid' => $row['app_uuid'] ) );
	}

	/** Whether the connection's key still exists: revoking it on the Dispatch home ends the connection. */
	private static function alive( array $row ): bool {
		return null !== \WP_Application_Passwords::get_user_application_password( (int) $row['user_id'], $row['app_uuid'] );
	}

	/** Marks a code or refresh token used; false if it already was. */
	private static function use_up( array $row ): bool {
		global $wpdb;
		return 1 === $wpdb->update( Schema::table( 'oauth' ), array( 'used_at' => Db::now() ), array( 'id' => (int) $row['id'], 'used_at' => null ) );
	}

	private static function find( string $kind, string $token ): ?array {
		return '' === $token ? null : Db::row( 'SELECT * FROM {oauth} WHERE kind = %s AND hash = %s', $kind, hash( 'sha256', $token ) );
	}

	private static function random(): string {
		return self::b64( random_bytes( 32 ) );
	}

	private static function b64( string $bytes ): string {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
	}

	/** $to with $args added to its query. */
	private static function back( string $to, array $args ): string {
		return $to . ( str_contains( $to, '?' ) ? '&' : '?' ) . http_build_query( array_filter( $args, fn( $v ) => '' !== $v ), '', '&', PHP_QUERY_RFC3986 );
	}
}
