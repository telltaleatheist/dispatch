<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Db;
use Dispatch\Schema;

/**
 * Search by meaning (DSP-187). An embedding model turns each story (title, body and what we know), doc, note and idea
 * into numbers, a vector; texts alike in meaning get vectors pointing the same way, so a query finds them without
 * sharing a word with them.
 *
 * Dispatch doesn't run the model. It asks for vectors through the dispatch_embed filter (FILTER), which the sister
 * plugin Dispatch Meaning Search fills, or the built-in filler (server()) when the dispatch_embed_url option names a
 * llama-server of the site owner's own. With nothing filling it, search is by words.
 *
 * Writes never wait on it: the scheduled job (every 5 minutes) embeds whatever changed since it was last embedded,
 * work(). A query costs one embedding, then two passes over the project's vectors: one bit per number first (XOR and a
 * bit count, which PHP does natively: 30,000 in about 0.05 s on a 2-core server), then the closest CANDIDATES at full
 * precision, keeping those at least MIN alike. With the server off or failing, ranked() gives null and the caller
 * goes by words alone, saying so (last).
 */
final class Meaning {

	/** The built-in filler's model and its numbers per vector. */
	const MODEL = 'nomic-embed-text-v1.5';
	const DIMS  = 768;

	/** The most numbers a filler's vectors may have: the bits column holds one bit for each, 96 bytes. */
	const MAX_DIMS = 768;

	/**
	 * The slot: apply_filters( FILTER, null, string[] $texts, string $purpose ), $purpose 'document' (a thing to find)
	 * or 'query' (what someone searches for). A filler that leaves an answer already given alone returns
	 * array( 'model' => its model's name, 'dims' => numbers per vector, 'vectors' => one float[] per text, in order,
	 * each of length 1 ), or a WP_Error (or throws) when it can't. Asked with no texts (and purpose ''), it gives its
	 * model and dims with no vectors, without doing any work: that is how Dispatch tells whether search by meaning is
	 * on. dims is a multiple of 8, MAX_DIMS at most. A new model name embeds everything again.
	 */
	const FILTER = 'dispatch_embed';

	/** The option holding the address of the site owner's own llama-server, like http://127.0.0.1:8095. */
	const OPTION = 'dispatch_embed_url';

	/** The option holding where a site owner gets Dispatch Meaning Search (its releases page); the site sets it. */
	const DOWNLOAD = 'dispatch_meaning_download';

	/**
	 * How alike (cosine, 0 to 1) a match by meaning must be to count. Measured with the real model: a query
	 * and the story it means scored 0.57 to 0.70; unrelated pairs 0.31 to 0.56, and a query about nothing in the
	 * project (a pizza recipe) 0.42 at best.
	 */
	const MIN = 0.55;

	/** How many of the bit pass's closest are compared at full precision. */
	const CANDIDATES = 200;

	/** The start of a text that is embedded: nomic reads 2,048 tokens at most, and the start says the most. */
	const CHARS = 3000;

	/** Texts per request to llama-server, small so a query never waits long behind the job. */
	const BATCH = 8;

	/** Seconds one scheduled run embeds before it stops; the next run carries on. */
	const BUDGET = 120;

	/** The scheduled job. Its name differs from FILTER: WordPress keeps actions and filters in one list. */
	const HOOK = 'dispatch_embed_job';
	const LOCK = 'dispatch_embed_running';

	/** What the job was called before the slot took its name; a site that scheduled it has the event cleared. */
	const OLD_HOOK = 'dispatch_embed';

	/** What an answer says when it went by words alone. */
	const WORDS_ONLY = 'By words only: search by meaning is not running.';

	/** How the latest ranked() went: 'meaning', or 'words' when it couldn't (off or failing); null before any. */
	public static ?string $last = null;

	/** This request's query vectors, so list_stories' page and its count embed the query once. */
	private static array $asked = array();

	/**
	 * Each kind's table, the text embedded (as SQL) and when it last changed. Every change to a story, what we know
	 * included, moves its updated_at (Entries::write); a note never changes once written.
	 */
	private const SOURCES = array(
		'story' => array( '{stories}', "CONCAT_WS('\n', x.title, x.body, x.known)", 'x.updated_at' ),
		'doc'   => array( '{docs}', "CONCAT_WS('\n', x.title, x.body)", 'x.updated_at' ),
		'note'  => array( '{notes}', "CONCAT_WS('\n', x.title, x.body, x.tags)", 'x.created_at' ),
		'idea'  => array( '{ideas}', "CONCAT_WS('\n', x.title, x.body, x.grp, x.note)", 'x.updated_at' ),
	);

	public static function hook(): void {
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_filter( self::FILTER, array( self::class, 'server' ), 20, 3 ); // after a sister plugin's, which wins
		add_action( 'admin_init', array( self::class, 'setting' ) );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'dispatch embed', array( self::class, 'cli' ) );
		}
		add_action( 'init', array( self::class, 'schedule' ) );
	}

	/** Puts the job on the schedule, and takes off the one under its old name. */
	public static function schedule(): void {
		if ( wp_next_scheduled( self::OLD_HOOK ) ) {
			wp_clear_scheduled_hook( self::OLD_HOOK );
		}
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_event( time() + 60, Alerts::INTERVAL, self::HOOK );
		}
	}

	/** Forgets this request's query vectors and how the last ranking went (each test starts clean). */
	public static function reset(): void {
		self::$asked = array();
		self::$last  = null;
	}

	public static function url(): string {
		return rtrim( (string) get_option( self::OPTION, '' ), '/' );
	}

	/** What fills the slot: array( 'model', 'dims' ), or null when nothing does (search is by words). */
	public static function filler(): ?array {
		try {
			$got = apply_filters( self::FILTER, null, array(), '' );
		} catch ( \Throwable $e ) {
			return null;
		}
		if ( ! is_array( $got ) || ! is_string( $got['model'] ?? null ) || '' === $got['model'] || ! self::fits( $got['dims'] ?? null ) ) {
			return null;
		}
		return array( 'model' => $got['model'], 'dims' => (int) $got['dims'] );
	}

	private static function fits( $dims ): bool {
		return is_int( $dims ) && $dims > 0 && 0 === $dims % 8 && $dims <= self::MAX_DIMS;
	}

	public static function on(): bool {
		return null !== self::filler();
	}

	/** The model the slot's filler uses now; what is embedded by another is embedded again. */
	public static function model(): string {
		return self::filler()['model'] ?? self::MODEL;
	}

	/** The scheduled run: work() unless another run is still at it. */
	public static function run(): void {
		if ( ! self::on() || get_transient( self::LOCK ) ) {
			return;
		}
		set_transient( self::LOCK, 1, self::BUDGET + 60 );
		try {
			self::work();
		} catch ( \Throwable $e ) {
			error_log( 'Dispatch search by meaning: ' . $e->getMessage() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		} finally {
			delete_transient( self::LOCK );
		}
	}

	/**
	 * Embeds what is new or changed, kind by kind in id order, until none is left or $budget seconds pass. A text
	 * whose hash matches what was embedded is only marked as seen. Throws when the filler can't do any of them, so a
	 * run stops rather than marking everything as failed. Gives how many it embedded.
	 */
	public static function work( float $budget = self::BUDGET ): int {
		if ( ! self::on() ) {
			return 0;
		}
		$until = microtime( true ) + $budget;
		$done  = 0;
		$model = self::model();
		foreach ( self::SOURCES as $kind => [ $table, $text, $changed ] ) {
			$after = 0;
			while ( microtime( true ) < $until ) {
				// >=: a change in the same second as the last embedding is still caught, and the hash then says whether
				// the text really changed. The id cursor keeps one run from coming back to what it just marked.
				$rows = Db::rows(
					"SELECT x.id, x.project_id, $text AS text, e.hash, e.model FROM $table x
					LEFT JOIN {embeddings} e ON e.kind = %s AND e.object_id = x.id
					WHERE x.id > %d AND ( e.object_id IS NULL OR e.model <> %s OR $changed >= e.embedded_at ) ORDER BY x.id LIMIT %d",
					$kind,
					$after,
					$model,
					self::BATCH
				);
				if ( ! $rows ) {
					break;
				}
				$after = (int) end( $rows )['id'];
				$todo  = array();
				foreach ( $rows as $r ) {
					$r['new'] = md5( (string) $r['text'] );
					if ( $r['new'] === $r['hash'] && $model === $r['model'] ) {
						Db::update( 'embeddings', array( 'embedded_at' => Db::now() ), array( 'kind' => $kind, 'object_id' => $r['id'] ) );
					} else {
						$todo[] = $r;
					}
				}
				$done += self::embed_rows( $kind, $todo, $model );
			}
		}
		return $done;
	}

	/** Embeds and keeps these rows; one the filler refuses alone is kept with no vector, until its text changes. */
	private static function embed_rows( string $kind, array $rows, string $model ): int {
		if ( ! $rows ) {
			return 0;
		}
		$texts = array_map( fn( $r ) => mb_substr( (string) $r['text'], 0, self::CHARS ), $rows );
		try {
			$vecs = self::embed( $texts );
		} catch ( \Throwable $e ) {
			// One at a time, to find the one it refused. When it refuses every one, it is down: stop the run.
			$vecs = array();
			foreach ( $texts as $i => $t ) {
				try {
					$vecs[ $i ] = self::embed( array( $t ) )[0];
				} catch ( \Throwable $one ) {
					$vecs[ $i ] = null;
				}
			}
			if ( ! array_filter( $vecs ) ) {
				throw $e;
			}
		}
		foreach ( $rows as $i => $r ) {
			self::store( $kind, (int) $r['id'], (int) $r['project_id'], $model, $r['new'], $vecs[ $i ] ?? null );
		}
		return count( array_filter( $vecs ) );
	}

	private static function store( string $kind, int $id, int $project_id, string $model, string $hash, ?array $vec ): void {
		global $wpdb;
		$table = Schema::table( 'embeddings' );
		if ( $vec ) {
			$wpdb->query(
				$wpdb->prepare(
					'REPLACE INTO %i (kind, object_id, project_id, model, hash, bits, vec, embedded_at) VALUES (%s, %d, %d, %s, %s, UNHEX(%s), UNHEX(%s), %s)',
					$table, $kind, $id, $project_id, $model, $hash, bin2hex( self::bits( $vec ) ), bin2hex( pack( 'g*', ...$vec ) ), Db::now()
				)
			);
			return;
		}
		$wpdb->query(
			$wpdb->prepare(
				'REPLACE INTO %i (kind, object_id, project_id, model, hash, bits, vec, embedded_at) VALUES (%s, %d, %d, %s, %s, NULL, NULL, %s)',
				$table, $kind, $id, $project_id, $model, $hash, Db::now()
			)
		);
	}

	/**
	 * Vectors for these texts, each scaled to length 1, from whatever fills the slot. $purpose is 'document' or
	 * 'query'. Throws when nothing fills it or the filler fails.
	 */
	public static function embed( array $texts, string $purpose = 'document' ): array {
		$texts = array_values( $texts );
		$got   = apply_filters( self::FILTER, null, $texts, $purpose );
		if ( is_wp_error( $got ) ) {
			throw new \RuntimeException( $got->get_error_message() );
		}
		if ( ! is_array( $got ) ) {
			throw new \RuntimeException( 'Search by meaning is off.' );
		}
		$dims = $got['dims'] ?? null;
		$vecs = $got['vectors'] ?? null;
		if ( ! self::fits( $dims ) || ! is_array( $vecs ) ) {
			throw new \RuntimeException( self::FILTER . ' gave no model dims and vectors.' );
		}
		if ( count( $vecs ) !== count( $texts ) ) {
			throw new \RuntimeException( self::FILTER . ' gave ' . count( $vecs ) . ' vectors for ' . count( $texts ) . ' texts.' );
		}
		return array_map( function ( $v ) use ( $dims ) {
			if ( ! is_array( $v ) || $dims !== count( $v ) ) {
				throw new \RuntimeException( 'A vector is not ' . $dims . ' numbers.' );
			}
			$len = sqrt( array_sum( array_map( fn( $x ) => $x * $x, $v ) ) ) ?: 1.0;
			return array_map( fn( $x ) => (float) $x / $len, array_values( $v ) );
		}, array_values( $vecs ) );
	}

	/**
	 * The built-in filler: the site owner's own llama-server at the dispatch_embed_url address, running nomic-embed-text
	 * v1.5, through its OpenAI-style /v1/embeddings. nomic wants each text to say what it is for. A query waits 3
	 * seconds at most; a batch from the job, 60. Leaves an answer already given alone, and does nothing with no address.
	 */
	public static function server( $result, array $texts, string $purpose ) {
		if ( null !== $result || '' === self::url() ) {
			return $result;
		}
		$out = array( 'model' => self::MODEL, 'dims' => self::DIMS, 'vectors' => array() );
		if ( ! $texts ) {
			return $out;
		}
		$res = wp_remote_post( self::url() . '/v1/embeddings', array(
			'timeout' => 'query' === $purpose ? 3 : 60,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'input' => array_map( fn( $t ) => "search_$purpose: $t", array_values( $texts ) ), 'model' => self::MODEL ) ),
		) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) || ! is_array( $data['data'] ?? null ) ) {
			return new \WP_Error( 'dispatch_embed_server', 'llama-server answered ' . wp_remote_retrieve_response_code( $res ) );
		}
		usort( $data['data'], fn( $a, $b ) => ( $a['index'] ?? 0 ) <=> ( $b['index'] ?? 0 ) );
		$out['vectors'] = array_column( $data['data'], 'embedding' );
		return $out;
	}

	/** One bit per number, set when it is above 0: 96 bytes for 768. */
	public static function bits( array $vec ): string {
		$out = '';
		for ( $i = 0, $n = count( $vec ); $i < $n; $i += 8 ) {
			$byte = 0;
			for ( $j = 0; $j < 8; $j++ ) {
				$byte = ( $byte << 1 ) | ( $vec[ $i + $j ] > 0 ? 1 : 0 );
			}
			$out .= chr( $byte );
		}
		return $out;
	}

	/**
	 * The project's things of these kinds closest in meaning to the query, best first: each [kind, id, score], at
	 * least MIN alike, $most at most. null when search by meaning is off or its filler fails (last says words).
	 */
	public static function ranked( int $project_id, string $query, array $kinds, int $most ): ?array {
		self::$last = 'words';
		$query      = trim( $query );
		$filler     = self::filler();
		if ( ! $filler || '' === $query || ! $kinds ) {
			return null;
		}
		$model = $filler['model'];
		$key   = md5( $model . "\n" . $query );
		if ( ! isset( self::$asked[ $key ] ) ) {
			try {
				self::$asked[ $key ] = self::embed( array( mb_substr( $query, 0, self::CHARS ) ), 'query' )[0];
			} catch ( \Throwable $e ) {
				return null;
			}
		}
		$q = self::$asked[ $key ];
		self::$last = 'meaning';

		// The bit pass: how many bits differ from the query's, by XOR, then each byte's bit count by a byte-for-byte
		// translation table and count_chars.
		static $from = '', $to = '';
		if ( '' === $from ) {
			for ( $b = 0; $b < 256; $b++ ) {
				$from .= chr( $b );
				$to   .= chr( substr_count( decbin( $b ), '1' ) );
			}
		}
		$qbits = self::bits( $q );
		$in    = implode( ',', array_fill( 0, count( $kinds ), '%s' ) );
		$apart = array();
		foreach ( Db::rows( "SELECT kind, object_id, bits FROM {embeddings} WHERE project_id = %d AND kind IN ($in) AND model = %s AND bits IS NOT NULL", $project_id, ...array_merge( $kinds, array( $model ) ) ) as $r ) {
			$d = 0;
			foreach ( count_chars( strtr( $qbits ^ $r['bits'], $from, $to ), 1 ) as $bits => $n ) {
				$d += $bits * $n;
			}
			$apart[ $r['kind'] . ':' . $r['object_id'] ] = $d;
		}
		asort( $apart );
		$near = array();
		foreach ( array_keys( array_slice( $apart, 0, self::CANDIDATES, true ) ) as $k ) {
			[ $kind, $id ]         = explode( ':', $k );
			$near[ $kind ][]       = (int) $id;
		}

		// The full pass: the cosine (both are length 1, so the dot product) of each candidate.
		$scored = array();
		foreach ( $near as $kind => $ids ) {
			foreach ( Db::rows( "SELECT object_id, vec FROM {embeddings} WHERE kind = %s AND object_id IN (" . implode( ',', $ids ) . ')', $kind ) as $r ) {
				if ( null === $r['vec'] ) {
					continue;
				}
				$v = unpack( 'g*', $r['vec'] );
				$s = 0.0;
				$i = 0;
				foreach ( $v as $x ) {
					$s += $x * $q[ $i++ ];
				}
				if ( $s >= self::MIN ) {
					$scored[] = array( 'kind' => $kind, 'id' => (int) $r['object_id'], 'score' => $s );
				}
			}
		}
		usort( $scored, fn( $a, $b ) => $b['score'] <=> $a['score'] );
		return array_slice( $scored, 0, $most );
	}

	/**
	 * wp dispatch embed: embeds everything waiting now, however long it takes (the first fill of a site), then says
	 * how long it took and how far along each kind is. --status only says how far along.
	 */
	public static function cli( array $args, array $assoc ): void {
		if ( empty( $assoc['status'] ) ) {
			if ( ! self::on() ) {
				\WP_CLI::error( 'Search by meaning is off: install Dispatch Meaning Search, or set the ' . self::OPTION . ' option to your llama-server\'s address.' );
			}
			$t = microtime( true );
			$n = self::work( 86400 );
			\WP_CLI::log( sprintf( 'Embedded %d in %.1f s.', $n, microtime( true ) - $t ) );
		}
		foreach ( self::progress() as $kind => $p ) {
			\WP_CLI::log( sprintf( '%-5s %d of %d embedded, %d refused', $kind, $p['embedded'], $p['total'], $p['refused'] ) );
		}
	}

	/** Search by meaning's line under Settings → General, for whoever manages the site's options (DSP-199). */
	public static function setting(): void {
		add_settings_field( 'dispatch_meaning', __( 'Search by meaning', 'dispatch' ), static function () {
			echo self::status_line(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built escaped
		}, 'general' );
	}

	/** Whether search by meaning is on, through which model and how far along; when off, where to get it. */
	public static function status_line(): string {
		$filler = self::filler();
		if ( ! $filler ) {
			$where = (string) get_option( self::DOWNLOAD, '' );
			$get   = esc_html__( 'Download Dispatch Meaning Search to search by meaning', 'dispatch' );
			return sprintf(
				'<p>%1$s %2$s</p><p class="description">%3$s</p>',
				esc_html__( 'Off: search goes by words.', 'dispatch' ),
				'' === $where ? $get . '.' : '<a href="' . esc_url( $where ) . '">' . $get . '</a>',
				/* translators: %s: the option's name */
				esc_html( sprintf( __( 'Or, with an embedding server of your own running nomic-embed-text v1.5, set the %s option to its address.', 'dispatch' ), self::OPTION ) )
			);
		}
		$all = array( 'embedded' => 0, 'total' => 0 );
		foreach ( self::progress() as $p ) {
			$all['embedded'] += $p['embedded'];
			$all['total']    += $p['total'];
		}
		return '<p>' . esc_html(
			sprintf(
				/* translators: 1: the embedding model's name, 2: how many stories, docs, notes and ideas are embedded, 3: how many there are */
				__( 'On, with %1$s: %2$s of %3$s stories, docs, notes and ideas embedded so far.', 'dispatch' ),
				$filler['model'],
				number_format_i18n( $all['embedded'] ),
				number_format_i18n( $all['total'] )
			)
		) . '</p>';
	}

	/** How far along: what is embedded, waiting or refused, for a project or all. */
	public static function progress( ?int $project_id = null ): array {
		$out   = array();
		$model = self::model();
		foreach ( self::SOURCES as $kind => [ $table ] ) {
			$where = null === $project_id ? '' : ' WHERE x.project_id = ' . (int) $project_id;
			$r     = Db::row( "SELECT COUNT(*) AS total, SUM(e.bits IS NOT NULL AND e.model = %s) AS embedded, SUM(e.object_id IS NOT NULL AND e.bits IS NULL) AS refused FROM $table x LEFT JOIN {embeddings} e ON e.kind = %s AND e.object_id = x.id$where", $model, $kind );
			$out[ $kind ] = array_map( 'intval', $r );
		}
		return $out;
	}
}
