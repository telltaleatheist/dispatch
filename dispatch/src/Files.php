<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

use Dispatch\Service\Attachments;

/**
 * Attachments over REST (DSP-43), for agents that send a file with curl rather than in a tool call:
 *   POST /wp-json/dispatch/v1/attachments   multipart: key, body (what it shows), file
 *   POST /wp-json/dispatch/v1/attachments   multipart: project, record (R12), file or files[] (DSP-251: several)
 *   GET  /wp-json/dispatch/v1/attachments/ID   (thumb=1: a record photo's thumbnail)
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
				'key'     => array( 'type' => 'string' ),
				'body'    => array( 'type' => 'string' ),
				'project' => array( 'type' => 'string' ),
				'record'  => array( 'type' => 'string' ),
			),
			'callback'            => array( self::class, 'upload' ),
		) );
		register_rest_route( 'dispatch/v1', '/attachments/(?P<id>\d+)', array(
			'methods'             => 'GET',
			'permission_callback' => fn() => current_user_can( Roles::READ ),
			'callback'            => array( self::class, 'download' ),
		) );
	}

	/** Keeps the uploaded file on the story, with the comment; or the files on the record (DSP-251). */
	public static function upload( \WP_REST_Request $request ) {
		try {
			if ( '' !== trim( (string) $request['record'] ) ) {
				return self::to_record( $request );
			}
			if ( '' === trim( (string) $request['key'] ) || '' === trim( (string) $request['body'] ) ) {
				throw new Error( 'invalid', 'Send key and body (what the file shows) with a story\'s file, or project and record with a record\'s.', 400 );
			}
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

	/** A record's files (DSP-251): file, or several as files[]; each checked as it arrives, kept in the order sent. */
	private static function to_record( \WP_REST_Request $request ): array {
		$actor  = Actor::current();
		$record = Service\Records::row( Service\Projects::row( $actor, (string) $request['project'] ), Service\Records::number( $request['record'] ) );
		$params = $request->get_file_params();
		$files  = array();
		foreach ( array( 'file', 'files' ) as $field ) {
			$f = $params[ $field ] ?? null;
			if ( is_array( $f ) && is_array( $f['name'] ?? null ) ) { // files[]: PHP's arrays by property
				foreach ( array_keys( $f['name'] ) as $i ) {
					$files[] = array( 'name' => $f['name'][ $i ], 'tmp_name' => $f['tmp_name'][ $i ], 'error' => $f['error'][ $i ] );
				}
			} elseif ( is_array( $f ) && isset( $f['error'] ) ) {
				$files[] = $f;
			}
		}
		if ( ! $files ) {
			throw new Error( 'invalid', 'Send each file as the multipart field "file", or several as "files[]" (curl -F "files[]=@1.jpg" -F "files[]=@2.jpg").', 400 );
		}
		$kept = array();
		foreach ( $files as $f ) {
			if ( in_array( (int) $f['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) ) {
				throw new Error( 'too_big', "{$f['name']} is bigger than this server takes in one request." . ( $kept ? ' Kept before it: ' . implode( ', ', array_column( $kept, 'name' ) ) . '.' : '' ), 413 );
			}
			if ( UPLOAD_ERR_OK !== (int) $f['error'] || ! is_readable( (string) $f['tmp_name'] ) ) {
				throw new Error( 'invalid', "{$f['name']} didn't arrive whole; send it again." . ( $kept ? ' Kept before it: ' . implode( ', ', array_column( $kept, 'name' ) ) . '.' : '' ), 400 );
			}
			$kept[] = Attachments::add_to_record( $actor, $record, (string) $f['name'], (string) file_get_contents( $f['tmp_name'] ) );
		}
		$ref = 'R' . $record['number'];
		return array( 'record' => $ref, 'attachments' => $kept, 'happened' => 'Kept ' . ( 1 === count( $kept ) ? $kept[0]['name'] : count( $kept ) . ' files' ) . " on $ref." );
	}

	/** Sends the file, or a refusal. */
	public static function download( \WP_REST_Request $request ) {
		try {
			Attachments::send( Actor::current(), (int) $request['id'], ! empty( $request['thumb'] ) );
		} catch ( Error $e ) {
			return new \WP_Error( 'dispatch_' . $e->slug, $e->getMessage(), array( 'status' => $e->status ) );
		}
	}
}
