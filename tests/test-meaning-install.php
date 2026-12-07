<?php
/**
 * Dispatch Meaning Search's install (DSP-201), from a fake mirror: a good download, one that doesn't match its
 * checksum, one that fails, and what is already there.
 */

use DispatchMeaning\Admin;
use DispatchMeaning\Host;
use DispatchMeaning\Installer;

class Test_Meaning_Install extends WP_UnitTestCase {

	private string $dir;
	private array $files;
	/** What the mirror serves, by address: the bytes, a status code, or a WP_Error. */
	private array $served = array();
	/** The addresses asked for, in order. */
	private array $asked = array();

	public function set_up() {
		parent::set_up();
		$this->dir = get_temp_dir() . 'dsp-install-' . wp_generate_password( 8, false );

		// A release like llama.cpp's: a folder at the top with llama-server in it.
		$src = $this->dir . '-src';
		mkdir( "$src/llama-bTEST", 0755, true );
		file_put_contents( "$src/llama-bTEST/llama-server", "#!/bin/sh\necho fake llama-server\n" );
		chmod( "$src/llama-bTEST/llama-server", 0755 );
		Host::run( array( 'tar', '-czf', "$src.tar.gz", '-C', $src, 'llama-bTEST' ) );
		$archive = file_get_contents( "$src.tar.gz" );
		Installer::remove( $src );
		unlink( "$src.tar.gz" );

		$model       = str_repeat( 'GGUF', 1000 );
		$this->files = array(
			'llama' => array( 'name' => 'llama-bTEST-bin-ubuntu-x64.tar.gz', 'url' => 'https://mirror.test/llama.tar.gz', 'sha256' => hash( 'sha256', $archive ), 'size' => strlen( $archive ) ),
			'model' => array( 'name' => 'model.gguf', 'url' => 'https://mirror.test/model.gguf', 'sha256' => hash( 'sha256', $model ), 'size' => strlen( $model ) ),
		);
		$this->served = array( 'https://mirror.test/llama.tar.gz' => $archive, 'https://mirror.test/model.gguf' => $model );
		$this->asked  = array();
		add_filter( 'pre_http_request', array( $this, 'mirror' ), 10, 3 );
	}

	public function tear_down() {
		Installer::remove( $this->dir );
		delete_option( Installer::STATE );
		wp_clear_scheduled_hook( Installer::EVENT );
		parent::tear_down();
	}

	public function mirror( $pre, $args, $url ) {
		$this->asked[] = $url;
		$got           = $this->served[ $url ] ?? 404;
		if ( is_wp_error( $got ) ) {
			return $got;
		}
		if ( is_string( $got ) && ! empty( $args['stream'] ) ) {
			file_put_contents( $args['filename'], $got );
		} elseif ( ! empty( $args['stream'] ) ) {
			file_put_contents( $args['filename'], 'Not Found' );
		}
		return array( 'response' => array( 'code' => is_int( $got ) ? $got : 200, 'message' => '' ), 'body' => '', 'headers' => array(), 'cookies' => array() );
	}

	private function left(): array {
		$all = array();
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->dir, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
			$all[] = substr( $f->getPathname(), strlen( $this->dir ) + 1 );
		}
		sort( $all );
		return $all;
	}

	public function test_install_downloads_checks_and_unpacks_llama_cpp_and_the_model() {
		$done = Installer::install( $this->dir, $this->files );
		$this->assertSame( $this->dir . '/llama-' . Installer::LLAMA_TAG . '/llama-bTEST/llama-server', $done['server'] );
		$this->assertSame( $this->dir . '/model.gguf', $done['model'] );
		$this->assertSame( array( 0, "fake llama-server\n" ), Host::run( array( $done['server'] ) ), 'It runs.' );
		$this->assertSame( array( 'llama-' . Installer::LLAMA_TAG . '/llama-bTEST/llama-server', 'model.gguf' ), $this->left(), 'The archive is gone once unpacked; nothing half-downloaded is left.' );
		$this->assertSame( array( 'https://mirror.test/llama.tar.gz', 'https://mirror.test/model.gguf' ), $this->asked );
	}

	public function test_a_file_that_doesnt_match_its_checksum_is_deleted_and_nothing_is_unpacked() {
		$this->served['https://mirror.test/llama.tar.gz'] .= 'tampered';
		try {
			Installer::install( $this->dir, $this->files );
			$this->fail( 'It installed a file that doesn\'t match.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringStartsWith( 'llama-bTEST-bin-ubuntu-x64.tar.gz didn\'t match its checksum, so it was deleted and nothing was installed. Expected SHA-256 ' . $this->files['llama']['sha256'] . ', got ', $e->getMessage() );
		}
		$this->assertSame( array(), $this->left(), 'Nothing unpacked, nothing kept.' );
		$this->assertSame( array( 'https://mirror.test/llama.tar.gz' ), $this->asked, 'It stopped there.' );

		$this->served['https://mirror.test/llama.tar.gz'] = substr( $this->served['https://mirror.test/llama.tar.gz'], 0, -8 );
		$this->served['https://mirror.test/model.gguf']   = 'not the model';
		$this->expectExceptionMessage( 'model.gguf didn\'t match its checksum, so it was deleted' );
		try {
			Installer::install( $this->dir, $this->files );
		} finally {
			$this->assertNotContains( 'model.gguf', $this->left() );
			$this->assertNotContains( 'model.gguf.part', $this->left() );
		}
	}

	public function test_a_download_that_fails_says_why_and_leaves_nothing() {
		$this->served['https://mirror.test/llama.tar.gz'] = new WP_Error( 'http_request_failed', 'Operation timed out after 900001 milliseconds' );
		try {
			Installer::install( $this->dir, $this->files );
			$this->fail( 'No error.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'Couldn\'t download llama-bTEST-bin-ubuntu-x64.tar.gz from https://mirror.test/llama.tar.gz: Operation timed out after 900001 milliseconds.', $e->getMessage() );
		}
		unset( $this->served['https://mirror.test/llama.tar.gz'] );
		try {
			Installer::install( $this->dir, $this->files );
			$this->fail( 'No error.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringEndsWith( ': HTTP 404.', $e->getMessage() );
		}
		$this->assertSame( array(), $this->left() );
	}

	public function test_what_is_already_there_with_the_right_checksum_isnt_downloaded_again() {
		Installer::install( $this->dir, $this->files );
		$this->asked = array();
		Installer::install( $this->dir, $this->files );
		$this->assertSame( array(), $this->asked );
		file_put_contents( $this->dir . '/model.gguf', 'changed on disk' );
		Installer::install( $this->dir, $this->files );
		$this->assertSame( array( 'https://mirror.test/model.gguf' ), $this->asked, 'A model that no longer matches is downloaded again.' );
		$this->assertSame( $this->files['model']['sha256'], hash_file( 'sha256', $this->dir . '/model.gguf' ) );
	}

	public function test_the_pins_are_official_sources_for_every_build_with_a_checksum() {
		foreach ( Host::BUILDS as $builds ) {
			foreach ( $builds as $build ) {
				$f = Installer::files( $build );
				$this->assertSame( 'https://github.com/ggml-org/llama.cpp/releases/download/' . Installer::LLAMA_TAG . '/' . $f['llama']['name'], $f['llama']['url'], $build );
				$this->assertMatchesRegularExpression( '/^llama-b\d+-bin-' . preg_quote( $build, '/' ) . '\.(tar\.gz|zip)$/', $f['llama']['name'] );
				$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $f['llama']['sha256'] );
			}
		}
		$this->assertStringEndsWith( '.zip', Installer::files( 'win-cpu-x64' )['llama']['name'] );
		$this->assertMatchesRegularExpression( '#^https://huggingface\.co/nomic-ai/nomic-embed-text-v1\.5-GGUF/resolve/[0-9a-f]{40}/nomic-embed-text-v1\.5\.Q8_0\.gguf$#', Installer::MODEL['url'], 'Pinned to one commit.' );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', Installer::MODEL['sha256'] );
		$this->assertSame( array(), Installer::files( 'riscv' ) );
	}

	public function test_removing_never_follows_a_link_out_of_the_folder() {
		$outside = $this->dir . '-outside';
		mkdir( $outside );
		file_put_contents( "$outside/keep", 'keep me' );
		mkdir( "$this->dir/sub", 0755, true );
		symlink( $outside, "$this->dir/sub/to-a-folder" );
		symlink( "$outside/keep", "$this->dir/to-a-file" );
		Installer::remove( $this->dir );
		$this->assertDirectoryDoesNotExist( $this->dir );
		$this->assertSame( 'keep me', file_get_contents( "$outside/keep" ) );
		Installer::remove( $outside );
	}

	public function test_install_runs_in_the_background_and_says_how_it_went() {
		add_filter( 'dispatch_meaning_dir', fn() => $this->dir );
		$this->assertTrue( Installer::queue() );
		$this->assertSame( 'running', get_option( Installer::STATE )['state'] );
		$this->assertNotFalse( wp_next_scheduled( Installer::EVENT ) );
		$this->assertTrue( Installer::queue(), 'Asked twice while running: still one install.' );
		$this->assertCount( 1, array_filter( _get_cron_array(), fn( $hooks ) => isset( $hooks[ Installer::EVENT ] ) ) );

		Installer::run(); // the real addresses, which the mirror doesn't know: HTTP 404
		$state = get_option( Installer::STATE );
		$this->assertSame( 'failed', $state['state'] );
		$this->assertStringStartsWith( 'Couldn\'t download llama-' . Installer::LLAMA_TAG . '-bin-', $state['says'] );

		$checks = Host::checks( array( 'starts' => 'exec', 'os' => 'Linux', 'arch' => 'x86_64', 'libc' => 'glibc 2.36', 'dir' => $this->dir, 'made' => true, 'writable' => true, 'runs' => true, 'free_mb' => 900, 'port' => 8095 ) );
		$failed = Admin::checks_html( $checks, $state );
		$this->assertStringContainsString( 'notice-error', $failed );
		$this->assertStringContainsString( 'value="Try again"', $failed );
		$running = Admin::checks_html( $checks, array( 'state' => 'running', 'says' => 'Installing' ) );
		$this->assertStringNotContainsString( 'dispatch_meaning_install', $running, 'No second Install while one runs.' );
		$installed = Admin::checks_html( $checks, array( 'state' => 'installed', 'says' => 'Installed' ) );
		$this->assertStringContainsString( 'notice-success', $installed );
		$this->assertStringNotContainsString( 'dispatch_meaning_install', $installed );
	}

	public function test_deleting_the_plugin_removes_what_it_installed() {
		add_filter( 'dispatch_meaning_dir', fn() => $this->dir );
		Installer::install( $this->dir, $this->files );
		update_option( Installer::STATE, array( 'state' => 'installed' ) );
		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'dispatch-meaning/dispatch-meaning.php' );
		}
		include dirname( __DIR__ ) . '/dispatch-meaning/uninstall.php';
		$this->assertDirectoryDoesNotExist( $this->dir );
		$this->assertFalse( get_option( Installer::STATE ) );
	}

	/**
	 * The real thing, on a test host that keeps a cache folder (~/dispatch-dev/meaning-cache): downloads what isn't
	 * there yet from the official sources, checks it, and runs llama-server --version. Run on its own:
	 * --group external-http --filter test_a_real_install.
	 *
	 * @group external-http
	 */
	public function test_a_real_install() {
		$cache = getenv( 'HOME' ) . '/dispatch-dev/meaning-cache';
		if ( ! is_dir( $cache ) ) {
			$this->markTestSkipped( "No $cache on this test host." );
		}
		remove_filter( 'pre_http_request', array( $this, 'mirror' ) );
		$done = Installer::install( $cache, Installer::files( (string) Host::build( PHP_OS_FAMILY, php_uname( 'm' ) ) ) );
		$this->assertSame( Installer::MODEL['sha256'], hash_file( 'sha256', $done['model'] ) );
		$r = Host::run( array( 'env', 'LD_LIBRARY_PATH=' . dirname( $done['server'] ), $done['server'], '--version' ) );
		$this->assertSame( 0, $r[0], $r[1] );
		$this->assertStringContainsString( substr( Installer::LLAMA_TAG, 1 ), $r[1] );
	}
}
