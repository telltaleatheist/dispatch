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
	/** The most files one record keeps (DSP-251): a book's photos, page by page. */
	const MAX_PER_RECORD = 300;
	/** The largest file a record takes as it arrives (a phone's photo), before a photo is made smaller. */
	const MAX_RECORD_BYTES = 26214400;
	/** A record's photo is kept at most this many pixels on its long edge: enough to read a title page. */
	const PHOTO_EDGE = 3000;
	/** And its thumbnail. */
	const THUMB_EDGE = 400;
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

	/**
	 * Keeps a file on a record (DSP-251), private like a story's. A photo (JPEG, PNG or WebP) is turned upright from
	 * its camera's orientation, made at most PHOTO_EDGE pixels on its long edge, and given a THUMB_EDGE thumbnail.
	 */
	public static function add_to_record( Actor $actor, array $record, string $name, string $data ): array {
		$actor->must( Roles::WRITE, 'attach files' );
		$name = self::clean_name( $name );
		if ( '' === $data ) {
			throw new Error( 'invalid', "$name is empty.", 400 );
		}
		if ( strlen( $data ) > self::MAX_RECORD_BYTES ) {
			throw new Error( 'too_big', "$name is " . self::size( strlen( $data ) ) . ': a file on a record is ' . self::size( self::MAX_RECORD_BYTES ) . ' at most.', 413 );
		}
		$dir   = self::dir();
		$mime  = self::mime( $data );
		$thumb = '';
		if ( in_array( $mime, array( 'image/jpeg', 'image/png', 'image/webp' ), true ) ) {
			[ $data, $thumb ] = self::photo( $dir, $data, $mime );
		}
		$ref = 'R' . $record['number'];
		return Db::transaction( function () use ( $actor, $record, $name, $data, $mime, $thumb, $dir, $ref ) {
			if ( (int) Db::value( 'SELECT COUNT(*) FROM {attachments} WHERE record_id = %d', $record['id'] ) >= self::MAX_PER_RECORD ) {
				throw new Error( 'invalid', "$ref has " . self::MAX_PER_RECORD . ' files already.', 400 );
			}
			$stored = bin2hex( random_bytes( 16 ) );
			if ( false === file_put_contents( "$dir/$stored", $data ) ) {
				throw new Error( 'storage', "Dispatch couldn't keep $name.", 500 );
			}
			try {
				$id = Db::insert( 'attachments', array(
					'project_id'       => (int) $record['project_id'],
					'story_id'         => 0,
					'record_id'        => (int) $record['id'],
					'name'             => $name,
					'mime'             => $mime,
					'bytes'            => strlen( $data ),
					'sha256'           => hash( 'sha256', $data ),
					'stored'           => $stored,
					'thumb'            => $thumb,
					'created_by_user'  => $actor->user_id,
					'created_by_agent' => mb_substr( $actor->agent, 0, 100 ),
					'created_at'       => Db::now(),
				) );
				Db::update( 'records', array( 'updated_at' => Db::now() ), array( 'id' => (int) $record['id'] ) );
				History::record( $actor, (int) $record['project_id'], 'attachment', $id, array( 'created' => array( null, "$ref: $name" ) ) );
			} catch ( \Throwable $e ) {
				wp_delete_file( "$dir/$stored" );
				if ( '' !== $thumb ) {
					wp_delete_file( "$dir/$thumb" );
				}
				throw $e;
			}
			return self::shape( Db::row( 'SELECT * FROM {attachments} WHERE id = %d', $id ), $ref );
		} );
	}

	/** A record's files, oldest first, each as a story's are, with its thumbnail's address if it is a photo. */
	public static function for_record( int $record_id ): array {
		return array_map( fn( $r ) => self::shape( $r, '' ), Db::rows( 'SELECT * FROM {attachments} WHERE record_id = %d ORDER BY id', $record_id ) );
	}

	/** A record's first $n photos: id, name, url and thumbnail. */
	public static function photos_for_record( int $record_id, int $n ): array {
		return array_map( fn( $r ) => array_intersect_key( self::shape( $r, '' ), array_flip( array( 'id', 'name', 'url', 'thumb' ) ) ), Db::rows( "SELECT * FROM {attachments} WHERE record_id = %d AND thumb <> '' ORDER BY id LIMIT %d", $record_id, $n ) );
	}

	/** How many files a record has. */
	public static function count_for_record( int $record_id ): int {
		return (int) Db::value( 'SELECT COUNT(*) FROM {attachments} WHERE record_id = %d', $record_id );
	}

	/**
	 * A photo turned upright, made no bigger than PHOTO_EDGE (and so without the camera's metadata, location and all,
	 * whenever it is redrawn), and its thumbnail kept: [its bytes, the thumbnail's stored name]. A photo the image
	 * library can't read is kept as it came, with no thumbnail.
	 */
	private static function photo( string $dir, string $data, string $mime ): array {
		$ext = array( 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' )[ $mime ];
		require_once ABSPATH . 'wp-admin/includes/file.php'; // wp_tempnam: not loaded on REST or front-end requests
		$tmp = wp_tempnam( "photo.$ext" );
		file_put_contents( $tmp, $data );
		try {
			$ed = wp_get_image_editor( $tmp );
			if ( is_wp_error( $ed ) ) {
				return array( $data, '' );
			}
			$turned = method_exists( $ed, 'maybe_exif_rotate' ) && true === $ed->maybe_exif_rotate();
			$size   = $ed->get_size();
			if ( $turned || max( $size['width'], $size['height'] ) > self::PHOTO_EDGE ) {
				$ed->resize( self::PHOTO_EDGE, self::PHOTO_EDGE, false );
				$ed->set_quality( 85 );
				$saved = $ed->save( "$tmp.out.$ext", $mime );
				if ( ! is_wp_error( $saved ) ) {
					$data = (string) file_get_contents( $saved['path'] );
					wp_delete_file( $saved['path'] );
				}
			}
			$ed->resize( self::THUMB_EDGE, self::THUMB_EDGE, false );
			$ed->set_quality( 80 );
			$thumb = bin2hex( random_bytes( 16 ) );
			$saved = $ed->save( "$tmp.thumb.jpg", 'image/jpeg' );
			if ( is_wp_error( $saved ) || ! rename( $saved['path'], "$dir/$thumb" ) ) {
				return array( $data, '' );
			}
			return array( $data, $thumb );
		} finally {
			wp_delete_file( $tmp );
		}
	}

	/** A story's files, oldest first: name, size, type, who and when, and where to fetch it. */
	public static function of( int $story_id, string $key ): array {
		return array_map( fn( $r ) => self::shape( $r, $key ), Db::rows( 'SELECT * FROM {attachments} WHERE story_id = %d ORDER BY id', $story_id ) );
	}

	/**
	 * One file, for sending: [row, path on disk, the type to send it as, whether a browser may show it]. Refused unless
	 * $actor can see its story.
	 */
	public static function open( Actor $actor, int $id, bool $thumb = false ): array {
		$actor->must( Roles::READ, 'see attachments' );
		$row = Db::row( 'SELECT a.*, p.pkey, s.number FROM {attachments} a LEFT JOIN {stories} s ON s.id = a.story_id JOIN {projects} p ON p.id = a.project_id WHERE a.id = %d', $id );
		if ( ! $row ) {
			throw new Error( 'not_found', "There's no attachment $id.", 404 );
		}
		if ( (int) $row['record_id'] ) { // a record's (DSP-251): refused, as not found, for a project they can't see
			Projects::row( $actor, $row['pkey'] );
		} else {
			Stories::row( $actor, "{$row['pkey']}-{$row['number']}" ); // refused, as not found, for a project they can't see
		}
		if ( $thumb && '' !== $row['thumb'] ) { // its thumbnail, a JPEG
			$row = array( 'stored' => $row['thumb'], 'mime' => 'image/jpeg', 'bytes' => (int) filesize( self::dir() . '/' . $row['thumb'] ), 'name' => 'thumb-' . preg_replace( '/\.\w+$/', '', $row['name'] ) . '.jpg' ) + $row;
		}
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
	public static function send( Actor $actor, int $id, bool $thumb = false ): void {
		[ $row, $path, $type, $inline ] = self::open( $actor, $id, $thumb );
		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'Content-Length: ' . (int) filesize( $path ) );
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
		) + ( '' !== (string) ( $r['thumb'] ?? '' ) ? array( 'thumb' => home_url( "/a/{$r['id']}/?thumb=1" ) ) : array() );
	}
}
