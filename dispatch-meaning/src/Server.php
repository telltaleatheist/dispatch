<?php
namespace DispatchMeaning;
defined( 'ABSPATH' ) || exit;

/**
 * Keeps llama-server running as the site's own user, with no root and no service manager, and fills Dispatch's
 * dispatch_embed slot with it.
 *
 * It listens on 127.0.0.1 only, on a free port (Host::PORTS), at the lowest priority with two threads. It is started
 * through a shell in the background, in a session of its own, so it outlives the request that started it. The job
 * (every 5 minutes) asks it /health and starts it again when it doesn't answer: after a reboot, a crash, or the host
 * killing it. A page load never starts it. A lock keeps two starts from overlapping. Deactivating stops it.
 */
final class Server {

	/** Where it runs: array( 'pid', 'port', 'started' ). */
	const OPTION = 'dispatch_meaning_server';
	/** Why the latest start failed, for the page; cleared by one that works. */
	const FAILED = 'dispatch_meaning_server_failed';
	const LOCK   = 'dispatch_meaning_starting';
	const JOB    = 'dispatch_meaning_watch';
	const EVERY  = 'dispatch_meaning_five_minutes';

	/** Seconds a fresh start has to load the model before the job counts it as dead. */
	const LOADING = 120;

	/** The model's name and numbers per vector, as Dispatch's slot asks. */
	const MODEL = 'nomic-embed-text-v1.5';
	const DIMS  = 768;

	public static function hook( string $main ): void {
		add_filter( 'cron_schedules', static function ( $s ) {
			$s[ self::EVERY ] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'Every 5 minutes' );
			return $s;
		} );
		add_action( self::JOB, array( self::class, 'watch' ) );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( self::JOB ) ) {
				wp_schedule_event( time() + 60, self::EVERY, self::JOB );
			}
		} );
		add_filter( 'dispatch_embed', array( self::class, 'fill' ), 10, 3 );
		register_deactivation_hook( $main, array( self::class, 'deactivate' ) );
	}

	public static function deactivate(): void {
		self::stop();
		wp_clear_scheduled_hook( self::JOB );
	}

	/** Where the installed llama-server and model are, or null before an install finished. */
	public static function installed(): ?array {
		$s = get_option( Installer::STATE, array() );
		return 'installed' === ( $s['state'] ?? '' ) && ! empty( $s['server'] ) && ! empty( $s['model'] ) ? $s : null;
	}

	public static function port(): ?int {
		$p = (int) ( get_option( self::OPTION, array() )['port'] ?? 0 );
		return $p ?: null;
	}

	/** Whether it answers on its port: /health says ok (while it loads the model it says 503). */
	public static function answers( ?int $port = null ): bool {
		$port = $port ?? self::port();
		if ( ! $port ) {
			return false;
		}
		$res = wp_remote_get( "http://127.0.0.1:$port/health", array( 'timeout' => 2 ) );
		return ! is_wp_error( $res ) && 200 === wp_remote_retrieve_response_code( $res );
	}

	/** Whether process $pid is still there. */
	public static function alive( int $pid ): bool {
		if ( $pid <= 0 ) {
			return false;
		}
		if ( function_exists( 'posix_kill' ) ) {
			return posix_kill( $pid, 0 );
		}
		$r = Host::run( array( 'kill', '-0', (string) $pid ) );
		return $r && 0 === $r[0];
	}

	/**
	 * The job: when installed and not answering, starts it again, unless a start is still loading the model. Gives
	 * what it did: 'answers', 'loading', 'started', 'busy' (another start holds the lock), 'not installed', or
	 * 'failed: why'.
	 */
	public static function watch(): string {
		if ( ! self::installed() ) {
			return 'not installed';
		}
		if ( self::answers() ) {
			return 'answers';
		}
		$run = get_option( self::OPTION, array() );
		if ( ! empty( $run['pid'] ) && self::alive( (int) $run['pid'] ) && time() - (int) $run['started'] < self::LOADING ) {
			return 'loading';
		}
		try {
			$started = self::start();
		} catch ( \Throwable $e ) {
			update_option( self::FAILED, $e->getMessage(), false );
			return 'failed: ' . $e->getMessage();
		}
		if ( $started ) {
			delete_option( self::FAILED );
		}
		return $started ? 'started' : 'busy';
	}

	/**
	 * Starts llama-server on a free port, stopping one this plugin started before. False when another start holds the
	 * lock. Throws when it isn't installed or can't be started.
	 */
	public static function start(): bool {
		$installed = self::installed();
		if ( ! $installed ) {
			throw new \RuntimeException( __( 'llama.cpp and the model aren\'t installed yet.', 'dispatch-meaning' ) );
		}
		if ( 'Windows' === PHP_OS_FAMILY ) {
			throw new \RuntimeException( __( 'Keeping llama-server running on Windows isn\'t supported yet.', 'dispatch-meaning' ) );
		}
		if ( ! self::lock() ) {
			return false;
		}
		try {
			self::stop();
			$port = Host::free_port();
			if ( ! $port ) {
				/* translators: 1: the first port, 2: the last */
				throw new \RuntimeException( sprintf( __( 'Every local port from %1$s to %2$s is taken.', 'dispatch-meaning' ), Host::PORTS[0], Host::PORTS[1] ) );
			}
			$log = dirname( $installed['model'] ) . '/llama-server.log';
			$r   = Host::run( array( 'sh', '-c', self::line( $installed['server'], $installed['model'], $port, $log ) ) );
			$pid = $r && 0 === $r[0] ? (int) trim( $r[1] ) : 0;
			if ( ! $pid ) {
				/* translators: %s: what the shell said */
				throw new \RuntimeException( sprintf( __( 'llama-server didn\'t start: %s', 'dispatch-meaning' ), $r ? trim( $r[1] ) : __( 'PHP may not start programs.', 'dispatch-meaning' ) ) );
			}
			update_option( self::OPTION, array( 'pid' => $pid, 'port' => $port, 'started' => time() ), false );
			usleep( 500000 ); // one that can't run at all (a missing library, a bad model) stops at once
			if ( ! self::alive( $pid ) ) {
				delete_option( self::OPTION );
				$said = trim( (string) @file_get_contents( $log ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions
				$last = $said ? (string) substr( $said, (int) strrpos( "\n" . $said, "\n" ) ) : '';
				/* translators: %s: the last line it wrote */
				throw new \RuntimeException( sprintf( __( 'llama-server stopped right after it started: %s', 'dispatch-meaning' ), '' !== $last ? $last : __( 'it said nothing.', 'dispatch-meaning' ) ) );
			}
			return true;
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * The shell line that starts it in the background, in a session of its own where setsid is there, with its own
	 * folder for its libraries, and prints its process id. Each argument is quoted for the shell.
	 */
	public static function line( string $server, string $model, int $port, string $log ): string {
		$argv = array(
			'env', 'LD_LIBRARY_PATH=' . dirname( $server ),
			'nice', '-n', '19',
			$server, '-m', $model, '--embedding', '--host', '127.0.0.1', '--port', (string) $port,
			'-c', '2048', '-b', '2048', '-ub', '2048', '-t', '2', '--parallel', '1',
		);
		$cmd = implode( ' ', array_map( 'escapeshellarg', $argv ) );
		return 'S=; command -v setsid >/dev/null 2>&1 && S=setsid; $S nohup ' . $cmd . ' >' . escapeshellarg( $log ) . ' 2>&1 </dev/null & echo $!';
	}

	/** Stops the llama-server this plugin started, if it is running: asks it to stop, then makes it. */
	public static function stop(): void {
		$pid = (int) ( get_option( self::OPTION, array() )['pid'] ?? 0 );
		delete_option( self::OPTION );
		if ( ! self::alive( $pid ) ) {
			return;
		}
		Host::run( array( 'kill', '-TERM', (string) $pid ) );
		for ( $i = 0; $i < 20 && self::alive( $pid ); $i++ ) {
			usleep( 100000 );
		}
		if ( self::alive( $pid ) ) {
			Host::run( array( 'kill', '-KILL', (string) $pid ) );
		}
	}

	/** Takes the start lock: false while another start holds it (one older than a minute has died and is taken over). */
	private static function lock(): bool {
		if ( add_option( self::LOCK, time(), '', false ) ) {
			return true;
		}
		if ( time() - (int) get_option( self::LOCK ) > MINUTE_IN_SECONDS ) {
			update_option( self::LOCK, time(), false );
			return true;
		}
		return false;
	}

	/**
	 * Dispatch's slot (Dispatch\Service\Meaning::FILTER). Once installed it names the model; asked for vectors, it
	 * asks llama-server, adding what nomic wants each text to say it is for. When llama-server doesn't answer, a plain
	 * error says so and when it will be started again.
	 */
	public static function fill( $result, array $texts, string $purpose ) {
		if ( null !== $result || ! self::installed() ) {
			return $result;
		}
		$out = array( 'model' => self::MODEL, 'dims' => self::DIMS, 'vectors' => array() );
		if ( ! $texts ) {
			return $out;
		}
		$port = self::port();
		$down = new \WP_Error( 'dispatch_meaning_down', __( 'Dispatch Meaning Search\'s llama-server isn\'t answering. The check every 5 minutes starts it again.', 'dispatch-meaning' ) );
		if ( ! $port ) {
			return $down;
		}
		$res = wp_remote_post( "http://127.0.0.1:$port/v1/embeddings", array(
			'timeout' => 'query' === $purpose ? 3 : 60,
			'headers' => array( 'Content-Type' => 'application/json' ),
			'body'    => wp_json_encode( array( 'input' => array_map( fn( $t ) => "search_$purpose: $t", array_values( $texts ) ), 'model' => self::MODEL ) ),
		) );
		if ( is_wp_error( $res ) ) {
			return $down;
		}
		$data = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== wp_remote_retrieve_response_code( $res ) || ! is_array( $data['data'] ?? null ) ) {
			/* translators: %s: the HTTP status */
			return new \WP_Error( 'dispatch_meaning_refused', sprintf( __( 'llama-server answered %s.', 'dispatch-meaning' ), wp_remote_retrieve_response_code( $res ) ) );
		}
		usort( $data['data'], fn( $a, $b ) => ( $a['index'] ?? 0 ) <=> ( $b['index'] ?? 0 ) );
		$out['vectors'] = array_column( $data['data'], 'embedding' );
		return $out;
	}

	/** How it is doing, for the page: array( 'answers', 'port', 'pid', 'memory_mb' or null ). */
	public static function status(): array {
		$run = get_option( self::OPTION, array() );
		$pid = (int) ( $run['pid'] ?? 0 );
		$mb  = null;
		if ( $pid && self::alive( $pid ) ) {
			$r  = Host::run( array( 'ps', '-o', 'rss=', '-p', (string) $pid ) );
			$mb = $r && 0 === $r[0] && ctype_digit( trim( $r[1] ) ) ? intdiv( (int) trim( $r[1] ), 1024 ) : null;
		}
		return array( 'answers' => self::answers(), 'port' => self::port(), 'pid' => $pid ?: null, 'memory_mb' => $mb, 'failed' => (string) get_option( self::FAILED, '' ) );
	}
}
