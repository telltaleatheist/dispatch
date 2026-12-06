<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

use Dispatch\Service\Updates;

/**
 * The live stream (DSP-24): the events feed (DSP-23) pushed as Server-Sent Events, so an agent waiting on something
 * hears about it the moment it happens.
 *
 * GET /wp-json/dispatch/v1/stream?project=DSP[&story=DSP-24][&agent=...][&kinds=comment,question_answered][&people=1]
 *
 * Each request holds about HOLD_SECONDS, reading the feed every POLL_SECONDS through Updates::get and its cursor, then
 * ends with the cursor to go on from; the client reconnects with Last-Event-ID (or since) and misses nothing. So no
 * request is long-lived on PHP-FPM, nothing runs beside WordPress, and no database transaction is held while it waits.
 * Each event is one frame: "id: <cursor>", "event: <kind>", "data: <the event as one line of JSON>". people keeps
 * only what people did on the website (agent "web") and answers to questions.
 *
 * Apache sits between nginx and PHP-FPM here, and holds back small writes (mod_ssl gathers up to 8 KB before passing
 * anything on) unless its FastCGI worker has flushpackets set, which is server configuration. So a read of the feed that
 * found events ends with a comment frame of PAD_BYTES after them, and the events go out at once (only the tail of the
 * padding waits, and goes out with the next write). Reads that find nothing send nothing, so a quiet watcher costs
 * next to no bandwidth. With flushpackets set on the server,
 * the dispatch_stream_pad_bytes filter can turn this off (0).
 *
 * Every watcher holds a PHP worker while it waits, so at most MAX_STREAMS run at once (MySQL named locks, which the
 * database lets go of by itself if a request dies); one more is told to try again shortly.
 */
final class Stream {

	const ROUTE        = '/stream';
	const HOLD_SECONDS = 25;
	const POLL_SECONDS = 2;
	const RETRY_MS     = 3000;
	const MAX_STREAMS  = 4;
	/** The padding after each read that found events: more than Apache's 8 KB holding buffer. */
	const PAD_BYTES    = 10240;
	/** The agent name of a person on the website (Actor). */
	const WEB          = 'web';

	/** The named lock this request holds, if any. */
	private static ?string $slot = null;

	public static function hook(): void {
		add_action( 'rest_api_init', array( self::class, 'route' ) );
		add_filter( 'rest_pre_serve_request', array( self::class, 'serve' ), 10, 4 );
	}

	public static function route(): void {
		register_rest_route( 'dispatch/v1', self::ROUTE, array(
			'methods'             => 'GET',
			'permission_callback' => fn() => current_user_can( Roles::READ ),
			'args'                => array(
				'project' => array( 'type' => 'string', 'required' => true ),
				'since'   => array( 'type' => 'integer', 'minimum' => 0 ),
				'story'   => array( 'type' => 'string' ),
				'agent'   => array( 'type' => 'string' ),
				'kinds'   => array( 'type' => array( 'string', 'array' ) ),
				'people'  => array( 'type' => 'boolean', 'default' => false ),
			),
			'callback'            => array( self::class, 'open' ),
		) );
	}

	/**
	 * Checks the request and finds where to start, without streaming anything: a mistake comes back as a plain JSON
	 * error. The answer carries what the stream will serve; serve() then streams it.
	 */
	public static function open( \WP_REST_Request $request ) {
		try {
			$actor = Actor::current();
			$id    = $request->get_header( 'last_event_id' );
			$since = null !== $id && '' !== trim( $id ) ? self::cursor( $id ) : ( null === $request['since'] ? null : (int) $request['since'] );
			$kinds = $request['kinds'] ?? array();
			$q     = array(
				'project' => strtoupper( trim( (string) $request['project'] ) ),
				'story'   => $request['story'] ? (string) $request['story'] : null,
				'agent'   => $request['agent'] ? (string) $request['agent'] : null,
				'kinds'   => array_values( array_filter( array_map( 'trim', is_array( $kinds ) ? $kinds : explode( ',', (string) $kinds ) ) ) ),
				'people'  => (bool) $request['people'],
			);
			// One read of the feed checks the project, story and kinds, and gives the cursor for "from now on".
			$now = Updates::get( $actor, $q['project'], $since, $q['kinds'], $q['agent'], $q['story'], 1 );
			if ( ! self::take_slot() ) {
				$r = new \WP_REST_Response( array(
					'code'    => 'dispatch_busy',
					'message' => 'Too many watchers are connected right now (at most ' . self::max_streams() . '). Try again in 30 seconds.',
					'data'    => array( 'status' => 503 ),
				), 503 );
				$r->header( 'Retry-After', '30' );
				return $r;
			}
		} catch ( Error $e ) {
			return $e->to_wp_error();
		}
		return new \WP_REST_Response( array( 'stream' => $q + array( 'since' => $since ?? $now['cursor'] ) ), 200 );
	}

	/** A Last-Event-ID is a cursor: a whole number from an earlier frame. */
	private static function cursor( string $id ): int {
		$id = trim( $id );
		if ( ! ctype_digit( $id ) ) {
			throw new Error( 'invalid', 'Last-Event-ID is the id of the last event you got (a whole number).', 400 );
		}
		return (int) $id;
	}

	/** Streams the answer of open(), in place of WordPress's JSON. Anything else passes through. */
	public static function serve( $served, $result, $request, $server ) {
		if ( $served || ! $request instanceof \WP_REST_Request || 'dispatch/v1' . self::ROUTE !== ltrim( $request->get_route(), '/' )
			|| ! $result instanceof \WP_REST_Response || 200 !== $result->get_status() || ! isset( $result->get_data()['stream'] ) ) {
			return $served;
		}
		$q = $result->get_data()['stream'];
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( self::hold() + 30 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a held event stream outlives the default limit
		}
		@ini_set( 'zlib.output_compression', '0' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, Squiz.PHP.DiscouragedFunctions.Discouraged -- compression would hold events back; may be locked
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/event-stream; charset=utf-8' );
			header( 'Cache-Control: no-cache, no-transform' );
			header( 'X-Accel-Buffering: no' ); // nginx: pass each frame on at once
			header_remove( 'Content-Length' );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}
		$emit = function ( string $frame ): void {
			echo $frame; // phpcs:ignore WordPress.Security.EscapeOutput -- an event stream, not HTML
			flush();
		};
		try {
			self::run( Actor::current(), $q, (int) $q['since'], $emit, fn( $s ) => usleep( (int) round( $s * 1e6 ) ), fn() => microtime( true ), fn() => (bool) connection_aborted() );
		} catch ( Error $e ) {
			$emit( 'event: error' . "\n" . 'data: ' . wp_json_encode( array( 'code' => 'dispatch_' . $e->slug, 'message' => $e->getMessage() ) ) . "\n\n" );
		} finally {
			self::release_slot();
		}
		return true;
	}

	/**
	 * The stream itself: from $cursor, every event that matches, for about hold() seconds, reading the feed every
	 * poll() seconds; then a last frame with the cursor to go on from. Returns that cursor. $sleep, $now and $gone
	 * (the client went away) are passed in so tests can drive the clock.
	 */
	public static function run( Actor $actor, array $q, int $cursor, callable $emit, callable $sleep, callable $now, ?callable $gone = null ): int {
		$end  = $now() + self::hold();
		$poll = max( 0.1, (float) apply_filters( 'dispatch_stream_poll_seconds', self::POLL_SECONDS ) );
		$emit( 'retry: ' . self::RETRY_MS . "\n\n" );
		while ( true ) {
			$sent = 0;
			do {
				$feed = Updates::get( $actor, $q['project'], $cursor, $q['kinds'] ?? array(), $q['agent'] ?? null, $q['story'] ?? null, Updates::MAX_LIMIT );
				foreach ( $feed['events'] as $e ) {
					if ( empty( $q['people'] ) || self::by_people( $e ) ) {
						$frame = self::frame( $e );
						$sent += strlen( $frame );
						$emit( $frame );
					}
				}
				$cursor = (int) $feed['cursor'];
			} while ( $feed['more'] );
			if ( $sent > 0 && self::pad_bytes() > 0 ) {
				$emit( ':' . str_repeat( ' ', self::pad_bytes() ) . "\n\n" ); // pushes the events out past Apache's buffer
			}
			$left = $end - $now();
			if ( $left <= 0 || ( $gone && $gone() ) ) {
				break;
			}
			$sleep( min( $poll, $left ) );
		}
		$emit( "id: $cursor\nevent: cursor\ndata: $cursor\n\n" );
		return $cursor;
	}

	/**
	 * What a person did on the website, or an answer to a question (whoever gave it). Ideas added and sorted are left
	 * out (DSP-155): sorting a bank wakes no watcher once a choice, and agents read the choices in get_updates.
	 */
	public static function by_people( array $e ): bool {
		if ( in_array( $e['kind'] ?? '', array( 'idea_added', 'idea_decided' ), true ) ) {
			return false;
		}
		return self::WEB === ( $e['by']['agent'] ?? null ) || 'question_answered' === $e['kind'];
	}

	/** One event as a frame; its id is a cursor that resumes just after it. */
	public static function frame( array $e ): string {
		return 'id: ' . $e['id'] . "\nevent: " . $e['kind'] . "\ndata: " . wp_json_encode( $e ) . "\n\n";
	}

	public static function hold(): int {
		return max( 0, (int) apply_filters( 'dispatch_stream_hold_seconds', self::HOLD_SECONDS ) );
	}

	public static function pad_bytes(): int {
		return max( 0, (int) apply_filters( 'dispatch_stream_pad_bytes', self::PAD_BYTES ) );
	}

	public static function max_streams(): int {
		return max( 0, (int) apply_filters( 'dispatch_stream_max', self::MAX_STREAMS ) );
	}

	/** Takes one of the max_streams() slots for this request; false when all are taken. */
	public static function take_slot(): bool {
		self::release_slot();
		for ( $i = 1; $i <= self::max_streams(); $i++ ) {
			$name = self::slot_name( $i );
			if ( '1' === Db::value( 'SELECT IS_FREE_LOCK(%s)', $name ) && '1' === Db::value( 'SELECT GET_LOCK(%s, 0)', $name ) ) {
				self::$slot = $name;
				return true;
			}
		}
		return false;
	}

	/** The lock behind slot $i, one set per site. (IS_FREE_LOCK first: MySQL gives a lock its holder again.) */
	public static function slot_name( int $i ): string {
		global $wpdb;
		return 'dispatch_stream_' . substr( md5( DB_NAME . $wpdb->prefix ), 0, 12 ) . '_' . $i;
	}

	public static function release_slot(): void {
		if ( null !== self::$slot ) {
			Db::value( 'SELECT RELEASE_LOCK(%s)', self::$slot );
			self::$slot = null;
		}
	}
}
