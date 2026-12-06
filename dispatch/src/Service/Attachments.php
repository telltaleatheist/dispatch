<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;
use Dispatch\History;
use Dispatch\Roles;

/**
 * Screenshots and logs on a story (DSP-43), as private as the rest of Dispatch. The files live outside the web root
 * (the site's private folder beside public_html, or DISPATCH_ATTACHMENTS_DIR), named by a random token so a name is
 * never a path, and are only ever sent by Dispatch to someone who can see the story. A file comes in with a comment
 * that says what it is. Nothing is previewed: the story lists each by name and size, and a click fetches it.
 */
final class Attachments {

	/** The largest file kept. */
	const MAX_BYTES = 10485760;
	/** The most files one story keeps. */
	const MAX_PER_STORY = 50;
	/** Images a browser may show as they are; anything else goes as plain text or a download. */
	const IMAGES = array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp' );

	/** Where the files are kept: never inside the web root. */
	public static function dir(): string {
		$dir = defined( 'DISPATCH_ATTACHMENTS_DIR' ) ? (string) DISPATCH_ATTACHMENTS_DIR : dirname( rtrim( ABSPATH, '/' ) ) . '/private/dispatch-attachments';
		$dir = rtrim( (string) apply_filters( 'dispatch_attachments_dir', $dir ), '/' );
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			throw new Error( 'storage', 'Dispatch has nowhere to keep attachments: the folder for them can\'t be made.', 500 );
		}
		$real = realpath( $dir );
		$root = realpath( ABSPATH );
		if ( false === $real || ( false !== $root && str_starts_with( $real . '/', rtrim( $root, '/' ) . '/' ) ) ) {
			throw new Error( 'storage', 'Attachments are never kept inside the web root, where the web server would hand them out.', 500 );
		}
		return $real;
	}

	/**
	 * Keeps a file on a story with a comment saying what it is. $data is the file's bytes. Returns the attachment.
	 */
	public static function add( Actor $actor, string $key, string $name, string $data, string $body ): array {
		$actor->must( Roles::WRITE, 'attach files' );
		$name = self::clean_name( $name );
		$size = strlen( $data );
		if ( 0 === $size ) {
			throw new Error( 'invalid', "$name is empty.", 400 );
		}
		if ( $size > self::MAX_BYTES ) {
			throw new Error( 'too_big', "$name is " . self::size( $size ) . ': a file is ' . self::size( self::MAX_BYTES ) . ' at most. Cut a log to the part that matters.', 413 );
		}
		$body = trim( $body );
		if ( '' === $body ) {
			throw new Error( 'invalid', 'Say what the file shows, in the comment.', 400 );
		}
		$dir = self::dir();
		return Db::transaction( function () use ( $actor, $key, $name, $data, $size, $body, $dir ) {
			$story = Stories::row( $actor, $key, true );
			$skey  = "{$story['pkey']}-{$story['number']}";
			if ( (int) Db::value( 'SELECT COUNT(*) FROM {attachments} WHERE story_id = %d', $story['id'] ) >= self::MAX_PER_STORY ) {
				throw new Error( 'invalid', "$skey has " . self::MAX_PER_STORY . ' files already.', 400 );
			}
			$stored = bin2hex( random_bytes( 16 ) );
			if ( false === file_put_contents( "$dir/$stored", $data ) ) {
				throw new Error( 'storage', "Dispatch couldn't keep $name.", 500 );
			}
			try {
				Entries::comment( $actor, $skey, $body . "\n\nAttached: $name (" . self::size( $size ) . ')' );
				$id    = Db::insert( 'attachments', array(
					'project_id'       => (int) $story['project_id'],
					'story_id'         => (int) $story['id'],
					'name'             => $name,
					'mime'             => self::mime( $data ),
					'bytes'            => $size,
					'sha256'           => hash( 'sha256', $data ),
					'stored'           => $stored,
					'created_by_user'  => $actor->user_id,
					'created_by_agent' => mb_substr( $actor->agent, 0, 100 ),
					'created_at'       => Db::now(),
				) );
				History::record( $actor, (int) $story['project_id'], 'attachment', $id, array( 'created' => array( null, $name ) ) );
			} catch ( \Throwable $e ) {
				wp_delete_file( "$dir/$stored" ); // nothing to keep if the record failed
				throw $e;
			}
			return self::shape( Db::row( 'SELECT * FROM {attachments} WHERE id = %d', $id ), $skey );
		} );
	}

	/** A story's files, oldest first: name, size, type, who and when, and where to fetch it. */
	public static function of( int $story_id, string $key ): array {
		return array_map( fn( $r ) => self::shape( $r, $key ), Db::rows( 'SELECT * FROM {attachments} WHERE story_id = %d ORDER BY id', $story_id ) );
	}

	/**
	 * One file, for sending: [row, path on disk, the type to send it as, whether a browser may show it]. Refused unless
	 * $actor can see its story.
	 */
	public static function open( Actor $actor, int $id ): array {
		$actor->must( Roles::READ, 'see attachments' );
		$row = Db::row( 'SELECT a.*, p.pkey, s.number FROM {attachments} a JOIN {stories} s ON s.id = a.story_id JOIN {projects} p ON p.id = a.project_id WHERE a.id = %d', $id );
		if ( ! $row ) {
			throw new Error( 'not_found', "There's no attachment $id.", 404 );
		}
		Stories::row( $actor, "{$row['pkey']}-{$row['number']}" ); // refused, as not found, for a project they can't see
		$path = self::dir() . '/' . $row['stored'];
		if ( ! is_file( $path ) ) {
			throw new Error( 'not_found', "Attachment $id's file is missing.", 404 );
		}
		$image = in_array( $row['mime'], self::IMAGES, true );
		return array( $row, $path, $image ? $row['mime'] : ( 'text/plain' === $row['mime'] ? 'text/plain; charset=utf-8' : 'application/octet-stream' ), $image || 'text/plain' === $row['mime'] );
	}

	/**
	 * Sends a file and stops. Never run as a page: no script runs from it (the sandbox), the browser keeps the type
	 * it is told (nosniff), and it is kept by this browser only (private), since a file never changes.
	 */
	public static function send( Actor $actor, int $id ): void {
		[ $row, $path, $type, $inline ] = self::open( $actor, $id );
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Length: ' . (int) $row['bytes'] );
		header( 'Content-Disposition: ' . ( $inline ? 'inline' : 'attachment' ) . '; filename="' . str_replace( '"', '', $row['name'] ) . "\"; filename*=UTF-8''" . rawurlencode( $row['name'] ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: sandbox; default-src 'none'; img-src 'self'; style-src 'unsafe-inline'" );
		header( 'Cache-Control: private, max-age=86400, immutable' );
		header_remove( 'Pragma' );
		header_remove( 'Expires' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		exit;
	}

	/** The type a file is, by its bytes, never its name: one of IMAGES, text/plain, or application/octet-stream. */
	public static function mime( string $data ): string {
		$head = substr( $data, 0, 16 );
		$sigs = array( "\x89PNG\r\n\x1a\n" => 'image/png', "\xff\xd8\xff" => 'image/jpeg', 'GIF87a' => 'image/gif', 'GIF89a' => 'image/gif' );
		foreach ( $sigs as $sig => $type ) {
			if ( str_starts_with( $head, $sig ) ) {
				return $type;
			}
		}
		if ( str_starts_with( $head, 'RIFF' ) && 'WEBP' === substr( $head, 8, 4 ) ) {
			return 'image/webp';
		}
		return mb_check_encoding( $data, 'UTF-8' ) && ! preg_match( '/[\x00-\x08\x0e-\x1f]/', $data ) ? 'text/plain' : 'application/octet-stream';
	}

	/** "2.5 MB", "120 KB", "64 bytes". */
	public static function size( int $bytes ): string {
		if ( $bytes >= 1048576 ) {
			return rtrim( rtrim( number_format( $bytes / 1048576, 1 ), '0' ), '.' ) . ' MB';
		}
		return $bytes >= 1024 ? round( $bytes / 1024 ) . ' KB' : "$bytes bytes";
	}

	/** A file name safe to show and send: no path, no control characters, 200 characters at most. */
	private static function clean_name( string $name ): string {
		$name = trim( preg_replace( '/[\x00-\x1f\x7f\/\\\\]+/', '', wp_basename( str_replace( '\\', '/', $name ) ) ) );
		$name = mb_substr( $name, 0, 200 );
		if ( '' === $name || '.' === $name || '..' === $name ) {
			throw new Error( 'invalid', 'A file needs a name.', 400 );
		}
		return $name;
	}

	private static function shape( array $r, string $key ): array {
		return array(
			'id'    => (int) $r['id'],
			'name'  => $r['name'],
			'size'  => self::size( (int) $r['bytes'] ),
			'bytes' => (int) $r['bytes'],
			'type'  => $r['mime'],
			'by'    => $r['created_by_agent'],
			'at'    => Projects::iso( $r['created_at'] ),
			'url'   => home_url( "/a/{$r['id']}/" ),
			'rest'  => rest_url( "dispatch/v1/attachments/{$r['id']}" ),
		);
	}
}
