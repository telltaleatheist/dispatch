<?php
/**
 * Dispatch Meaning Search keeps llama-server running (DSP-202), with a fake llama-server: PHP's own web server,
 * answering /health and /v1/embeddings, started the same way as the real one.
 */

use Dispatch\Service\Meaning;
use DispatchMeaning\Admin;
use DispatchMeaning\Host;
use DispatchMeaning\Installer;
use DispatchMeaning\Server;

class Test_Meaning_Server extends WP_UnitTestCase {

	private string $dir;

	public function set_up() {
		parent::set_up();
		$this->dir = get_temp_dir() . 'dsp-server-' . wp_generate_password( 8, false );
		mkdir( $this->dir . '/llama', 0755, true );
		file_put_contents( $this->dir . '/router.php', <<<'PHP'
<?php
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
header( 'Content-Type: application/json' );
if ( '/health' === $path ) {
	echo '{"status":"ok"}';
	return;
}
if ( '/v1/embeddings' === $path ) {
	$in = json_decode( file_get_contents( 'php://input' ), true )['input'];
	file_put_contents( __DIR__ . '/asked', implode( "\n", $in ) . "\n", FILE_APPEND );
	$data = array();
	foreach ( $in as $i => $t ) {
		$v       = array_fill( 0, 768, 0.0 );
		$v[ $i ] = 2.0;
		$data[]  = array( 'index' => $i, 'embedding' => $v );
	}
	echo json_encode( array( 'data' => array_reverse( $data ) ) );
	return;
}
http_response_code( 404 );
PHP
		);
		$this->fake( 'exec ' . escapeshellarg( PHP_BINARY ) . ' -S 127.0.0.1:$PORT ' . escapeshellarg( $this->dir . '/router.php' ) );
		file_put_contents( $this->dir . '/model.gguf', 'model' );
		update_option( Installer::STATE, array( 'state' => 'installed', 'says' => 'Installed', 'server' => $this->dir . '/llama/llama-server', 'model' => $this->dir . '/model.gguf' ) );
	}

	public function tear_down() {
		Server::stop();
		delete_option( Installer::STATE );
		delete_option( Server::LOCK );
		delete_option( Server::FAILED );
		Installer::remove( $this->dir );
		parent::tear_down();
	}

	/** A llama-server that runs $then once it has read --port. */
	private function fake( string $then ): void {
		file_put_contents( $this->dir . '/llama/llama-server', "#!/bin/sh\nwhile [ \$# -gt 0 ]; do [ \"\$1\" = --port ] && PORT=\$2; shift; done\n$then\n" );
		chmod( $this->dir . '/llama/llama-server', 0755 );
	}

	/** Waits up to 5 seconds for it to answer. */
	private function up(): bool {
		for ( $i = 0; $i < 50; $i++ ) {
			if ( Server::answers() ) {
				return true;
			}
			usleep( 100000 );
		}
		return false;
	}

	private function pid(): int {
		return (int) get_option( Server::OPTION )['pid'];
	}

	private function ps( string $field ): string {
		return trim( Host::run( array( 'ps', '-o', "$field=", '-p', (string) $this->pid() ) )[1] );
	}

	public function test_the_job_starts_it_on_localhost_in_its_own_session_at_low_priority() {
		$this->assertSame( 'started', Server::watch() );
		$this->assertTrue( $this->up() );
		$run = get_option( Server::OPTION );
		$this->assertGreaterThanOrEqual( Host::PORTS[0], $run['port'] );
		$this->assertSame( '19', $this->ps( 'ni' ), 'The lowest priority.' );
		$this->assertSame( (string) $this->pid(), $this->ps( 'sid' ), 'A session of its own, so it outlives the request.' );
		$this->assertSame( 'answers', Server::watch() );
		$this->assertSame( $run, get_option( Server::OPTION ), 'Answering: left alone.' );
	}

	public function test_the_command_listens_on_localhost_with_its_libraries_and_two_threads() {
		$line = Server::line( "/srv/it's here/llama-server", '/srv/m.gguf', 8097, '/srv/log' );
		$this->assertStringContainsString( "'LD_LIBRARY_PATH=/srv/it'\\''s here' 'nice' '-n' '19' '/srv/it'\\''s here/llama-server' '-m' '/srv/m.gguf' '--embedding' '--host' '127.0.0.1' '--port' '8097'", $line );
		$this->assertStringContainsString( "'-t' '2'", $line );
		$this->assertStringContainsString( "nohup", $line );
		$this->assertStringEndsWith( ">'/srv/log' 2>&1 </dev/null & echo $!", $line );
	}

	public function test_it_fills_dispatchs_slot_and_dispatch_searches_by_meaning_with_it() {
		Server::watch();
		$this->assertTrue( $this->up() );
		remove_all_filters( Meaning::FILTER );
		add_filter( Meaning::FILTER, array( Server::class, 'fill' ), 10, 3 );
		$this->assertSame( array( 'model' => Server::MODEL, 'dims' => Server::DIMS ), Meaning::filler() );
		$vecs = Meaning::embed( array( 'car', 'song' ) );
		$this->assertSame( array( 1.0, 0.0 ), array( $vecs[0][0], $vecs[0][1] ), 'In the order asked, scaled to length 1.' );
		$this->assertSame( array( 0.0, 1.0 ), array( $vecs[1][0], $vecs[1][1] ) );
		Meaning::embed( array( 'car' ), 'query' );
		$this->assertSame( "search_document: car\nsearch_document: song\nsearch_query: car\n", file_get_contents( $this->dir . '/asked' ), 'nomic is told what each text is for.' );
	}

	public function test_killed_it_says_so_plainly_and_comes_back_by_the_next_check() {
		Server::watch();
		$this->assertTrue( $this->up() );
		$first = $this->pid();
		Host::run( array( 'kill', '-KILL', (string) $first ) );
		for ( $i = 0; $i < 20 && Server::alive( $first ); $i++ ) {
			usleep( 50000 );
		}
		$this->assertFalse( Server::answers() );
		$down = Server::fill( null, array( 'car' ), 'query' );
		$this->assertWPError( $down );
		$this->assertSame( 'Dispatch Meaning Search\'s llama-server isn\'t answering. The check every 5 minutes starts it again.', $down->get_error_message() );
		$this->go_to( '/' );
		$this->assertFalse( Server::answers(), 'A page load doesn\'t start it.' );
		$this->assertSame( 'started', Server::watch() );
		$this->assertTrue( $this->up() );
		$this->assertNotSame( $first, $this->pid() );
	}

	public function test_a_start_still_loading_is_given_time_then_replaced() {
		$this->fake( 'exec sleep 300' ); // never answers
		$this->assertSame( 'started', Server::watch() );
		$first = $this->pid();
		$this->assertSame( 'loading', Server::watch() );
		$run            = get_option( Server::OPTION );
		$run['started'] = time() - Server::LOADING - 1;
		update_option( Server::OPTION, $run );
		$this->assertSame( 'started', Server::watch() );
		usleep( 200000 );
		$this->assertFalse( Server::alive( $first ), 'The stuck one is stopped first.' );
		$this->assertTrue( Server::alive( $this->pid() ) );
	}

	public function test_a_lock_keeps_two_starts_from_overlapping() {
		add_option( Server::LOCK, time() );
		$this->assertSame( 'busy', Server::watch() );
		$this->assertFalse( get_option( Server::OPTION ) );
		update_option( Server::LOCK, time() - 61 );
		$this->assertSame( 'started', Server::watch(), 'A start that died holding it is taken over.' );
		$this->assertFalse( get_option( Server::LOCK ), 'Let go after.' );
	}

	public function test_one_that_stops_right_away_says_why_on_the_page() {
		$this->fake( 'echo "error while loading shared libraries: libllama.so: cannot open shared object file"; exit 127' );
		$this->assertSame( 'failed: llama-server stopped right after it started: error while loading shared libraries: libllama.so: cannot open shared object file', Server::watch() );
		$this->assertFalse( get_option( Server::OPTION ), 'Nothing to stop or wait for.' );
		$this->assertStringContainsString( 'The last try: llama-server stopped right after it started: error while loading', Admin::server_html( Server::status(), null ) );
		$this->fake( 'exec ' . escapeshellarg( PHP_BINARY ) . ' -S 127.0.0.1:$PORT ' . escapeshellarg( $this->dir . '/router.php' ) );
		$this->assertSame( 'started', Server::watch() );
		$this->assertSame( '', Server::status()['failed'], 'Forgotten once one works.' );
	}

	public function test_deactivating_stops_it() {
		Server::watch();
		$this->assertTrue( $this->up() );
		$pid = $this->pid();
		Server::deactivate();
		$this->assertFalse( Server::alive( $pid ) );
		$this->assertFalse( get_option( Server::OPTION ) );
		$this->assertFalse( wp_next_scheduled( Server::JOB ) );
	}

	public function test_before_an_install_it_does_nothing_and_leaves_the_slot_alone() {
		delete_option( Installer::STATE );
		$this->assertSame( 'not installed', Server::watch() );
		$this->assertNull( Server::fill( null, array(), '' ) );
		$this->assertSame( 'other', Server::fill( 'other', array( 'x' ), 'query' ) );
	}

	public function test_the_page_says_whether_it_is_running_in_how_much_memory_and_how_far_along() {
		Server::watch();
		$this->assertTrue( $this->up() );
		$s = Server::status();
		$this->assertTrue( $s['answers'] );
		$this->assertGreaterThan( 0, $s['memory_mb'] );
		$this->assertSame( 'llama-server is running on 127.0.0.1:8100, using 312 MB of memory.', wp_strip_all_tags( Admin::server_html( array( 'answers' => true, 'port' => 8100, 'pid' => 1, 'memory_mb' => 312 ), null ) ) );
		$this->assertStringContainsString( '3 of 10 stories, docs, notes and ideas are embedded', Admin::server_html( $s, array( 3, 10 ) ) );
		$off = Admin::server_html( array( 'answers' => false, 'port' => null, 'pid' => null, 'memory_mb' => null, 'failed' => '' ), array( 0, 0 ) );
		$this->assertStringContainsString( 'notice-warning', $off );
		$this->assertStringContainsString( 'isn&#039;t running. The check every 5 minutes starts it again', $off );
		$this->assertIsArray( Admin::embedded(), 'Dispatch is there to ask.' );
	}

	/**
	 * The real llama-server and model from the test host's cache (~/dispatch-dev/meaning-cache, test-meaning-install):
	 * it starts, embeds, is killed, and the next check brings it back.
	 *
	 * @group external-http
	 */
	public function test_the_real_llama_server_survives_a_kill() {
		$cache = getenv( 'HOME' ) . '/dispatch-dev/meaning-cache';
		$found = glob( "$cache/llama-" . Installer::LLAMA_TAG . '/*/llama-server' );
		if ( ! $found || ! is_file( "$cache/" . Installer::MODEL['name'] ) ) {
			$this->markTestSkipped( "No install in $cache on this test host." );
		}
		update_option( Installer::STATE, array( 'state' => 'installed', 'says' => '', 'server' => $found[0], 'model' => "$cache/" . Installer::MODEL['name'] ) );
		$wait = function () {
			for ( $i = 0; $i < 120 && ! Server::answers(); $i++ ) {
				usleep( 500000 );
			}
			return Server::answers();
		};
		$this->assertSame( 'started', Server::watch() );
		$this->assertTrue( $wait(), file_get_contents( "$cache/llama-server.log" ) );
		$got = Server::fill( null, array( 'car' ), 'query' );
		$this->assertCount( 768, $got['vectors'][0] );
		Host::run( array( 'kill', '-KILL', (string) $this->pid() ) );
		usleep( 300000 );
		$this->assertWPError( Server::fill( null, array( 'car' ), 'query' ) );
		$this->assertSame( 'started', Server::watch() );
		$this->assertTrue( $wait() );
		$this->assertCount( 768, Server::fill( null, array( 'car' ), 'query' )['vectors'][0] );
	}
}
