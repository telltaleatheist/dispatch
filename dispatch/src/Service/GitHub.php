<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Error;

/**
 * Reads GitHub for Dispatch (DSP-37 on): only ever reads, never posts. The key is a fine-grained, read-only GitHub
 * token, put on the server into the option OPTION, which is never autoloaded and never printed back: nothing here returns it, puts it in an error, or logs it.
 * Which repos each project watches is the project's github_repos, set by the owner or lead.
 */
final class GitHub {

	/** The option that holds the key. Not autoloaded: it is read only when Dispatch calls GitHub. */
	const OPTION = 'dispatch_github_token';

	const API = 'https://api.github.com';

	/** Whether a key is stored. */
	public static function has_key(): bool {
		return '' !== self::key();
	}

	private static function key(): string {
		return trim( (string) get_option( self::OPTION, '' ) );
	}

	/**
	 * Keeps the key out of every page load: an option saved with autoload on (wp option add without --autoload=no,
	 * say) is set back to off. Runs on each schema upgrade.
	 */
	public static function keep_out_of_autoload(): void {
		if ( false !== get_option( self::OPTION, false ) && function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::OPTION, false );
		}
	}

	/**
	 * GET $path from the GitHub API with the key, decoded. Refused, with a message that never carries the key, when
	 * no key is stored, GitHub can't be reached, or GitHub answers with an error.
	 */
	public static function get( string $path, array $query = array() ): array {
		return self::fetch( $path, $query )['body'];
	}

	/**
	 * GET $path as get() does, sending $etag as If-None-Match so an unchanged answer costs no rate limit (DSP-39,
	 * DSP-40). Returns array( 'changed' => false ) on 304, else changed, the answer's etag and the decoded body.
	 */
	public static function fetch( string $path, array $query = array(), string $etag = '' ): array {
		$key = self::key();
		if ( '' === $key ) {
			throw new Error( 'not_configured', 'Dispatch has no GitHub key yet: the site owner stores it on the server (decision #280).', 503 );
		}
		$url = self::API . '/' . ltrim( $path, '/' ) . ( $query ? '?' . http_build_query( $query ) : '' );
		$r   = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Authorization'        => 'Bearer ' . $key,
					'Accept'               => 'application/vnd.github+json',
					'X-GitHub-Api-Version' => '2022-11-28',
					'User-Agent'           => 'Dispatch',
				) + ( '' !== $etag ? array( 'If-None-Match' => $etag ) : array() ),
			)
		);
		if ( is_wp_error( $r ) ) {
			throw new Error( 'unreachable', 'GitHub could not be reached: ' . self::without_key( $r->get_error_message(), $key ), 502 );
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		if ( 304 === $code ) {
			return array( 'changed' => false, 'etag' => $etag, 'body' => array() );
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $r ), true );
		if ( $code < 200 || $code >= 300 ) {
			$said = is_array( $body ) && isset( $body['message'] ) ? (string) $body['message'] : '';
			throw new Error( 'github', self::without_key( "GitHub answered $code" . ( '' !== $said ? ": $said" : '' ) . " for /$path.", $key ), 502 );
		}
		return array( 'changed' => true, 'etag' => (string) wp_remote_retrieve_header( $r, 'etag' ), 'body' => is_array( $body ) ? $body : array() );
	}

	/**
	 * Whether the key works, by a read-only call that changes nothing (GET /rate_limit), and what each watched repo of
	 * $repos answers (GET /repos/owner/name). Never the key itself.
	 */
	public static function check( array $repos = array() ): array {
		$out = array( 'key' => self::has_key(), 'works' => false, 'remaining' => null, 'repos' => array() );
		if ( ! $out['key'] ) {
			return $out;
		}
		try {
			$rate             = self::get( 'rate_limit' );
			$out['works']     = true;
			$out['remaining'] = $rate['resources']['core']['remaining'] ?? $rate['rate']['remaining'] ?? null;
		} catch ( Error $e ) {
			$out['error'] = $e->getMessage();
			return $out;
		}
		foreach ( $repos as $repo ) {
			try {
				$r                     = self::get( 'repos/' . $repo );
				$out['repos'][ $repo ] = array( 'readable' => true, 'private' => (bool) ( $r['private'] ?? false ) );
			} catch ( Error $e ) {
				$out['repos'][ $repo ] = array( 'readable' => false, 'error' => $e->getMessage() );
			}
		}
		return $out;
	}

	/** $text with the key taken out, however it is written, in case something echoes it back. */
	private static function without_key( string $text, string $key ): string {
		return '' === $key ? $text : str_replace( array( $key, base64_encode( $key ) ), '[key]', $text );
	}
}
