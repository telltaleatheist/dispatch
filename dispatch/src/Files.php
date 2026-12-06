<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

use Dispatch\Service\Attachments;

/**
 * Attachments over REST (DSP-43), for agents that send a file with curl rather than in a tool call:
 *   POST /wp-json/dispatch/v1/attachments   multipart: key, body (what it shows), file
 *   GET  /wp-json/dispatch/v1/attachments/ID
 * Both need credentials, like every other call; the files are never served by the web server itself.
 */
final class Files {

	public static function hook(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
	}

	public static function route(): void {
		register_rest_route( 'dispatch/v1', '/attachments', array(
			'methods'             => 'POST',
			'permission_callback' => fn() => current_user_can( Roles::WRITE ),
			'args'                => array(
				'key'  => array( 'type' => 'string', 'required' => true ),
				'body' => array( 'type' => 'string', 'required' => true ),
			),
			'callback'            => array( self::class, 'upload' ),
		) );
		register_rest_route( 'dispatch/v1', '/attachments/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'permission_callback' => fn() => current_user_can( Roles::READ ),
			'callback'            => array( self::class, 'download' ),
		) );
	}

	/** Keeps the uploaded file on the story, with the comment. */
	public static function upload( \WP_REST_Request $request ) {
		try {
			$f = $request->get_file_params()['file'] ?? null;
			if ( ! is_array( $f ) || ! isset( $f['error'] ) ) {
				throw new Error( 'invalid', 'Send the file as the multipart field "file" (curl -F file=@shot.png).', 400 );
			}
			if ( in_array( (int) $f['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
				throw new Error( 'too_big', 'The file is bigger than this server takes in one request.', 413 );
			}
			if ( UPLOAD_ERR_OK !== (int) $f['error'] || ! is_readable( (string) $f['tmp_name'] ) ) {
				throw new Error( 'invalid', 'The file didn\'t arrive whole; send it again.', 400 );
			}
			if ( (int) filesize( $f['tmp_name'] ) > Attachments::MAX_BYTES ) {
				throw new Error( 'too_big', 'A file is ' . Attachments::size( Attachments::MAX_BYTES ) . ' at most.', 413 );
			}
			$a = Attachments::add( Actor::current(), (string) $request['key'], (string) $f['name'], (string) file_get_contents( $f['tmp_name'] ), (string) $request['body'] );
			return array( 'key' => strtoupper( trim( (string) $request['key'] ) ), 'attachment' => $a, 'happened' => "Attached {$a['name']} ({$a['size']})." );
		} catch ( Error $e ) {
			return new \WP_Error( 'dispatch_' . $e->slug, $e->getMessage(), array( 'status' => $e->status ) );
		}
	}

	/** Sends the file, or a refusal. */
	public static function download( \WP_REST_Request $request ) {
		try {
			Attachments::send( Actor::current(), (int) $request['id'] );
		} catch ( Error $e ) {
			return new \WP_Error( 'dispatch_' . $e->slug, $e->getMessage(), array( 'status' => $e->status ) );
		}
	}
}
