<?php
/**
 * Dispatch Meaning Search's host checks (DSP-200), with faked hosts: whether PHP may start programs, an official
 * llama.cpp build, a folder it can write and run from, free memory and a free local port.
 */

use DispatchMeaning\Admin;
use DispatchMeaning\Host;

class Test_Meaning_Host extends WP_UnitTestCase {

	private array $dirs = array();

	public function tear_down() {
		foreach ( $this->dirs as $d ) {
			array_map( 'unlink', glob( "$d/*" ) ?: array() );
			@rmdir( $d );
		}
		parent::tear_down();
	}

	/** A host where every check passes, with $changes. */
	private function host( array $changes = array() ): array {
		return $changes + array(
			'starts'   => 'proc_open',
			'os'       => 'Linux',
			'arch'     => 'x86_64',
			'libc'     => 'glibc 2.36',
			'dir'      => '/home/site/private/dispatch-meaning',
			'made'     => true,
			'writable' => true,
			'runs'     => true,
			'free_mb'  => 5000,
			'port'     => 8095,
		);
	}

	private function fails( array $changes ): array {
		$checks = Host::checks( $this->host( $changes ) );
		return array_keys( array_filter( $checks, fn( $c ) => false === $c['ok'] ) );
	}

	public function test_a_good_host_passes_every_check_and_may_install() {
		$checks = Host::checks( $this->host() );
		$this->assertSame( array( 'programs', 'build', 'folder', 'memory', 'port' ), array_keys( $checks ) );
		$this->assertSame( array( true, true, true, true, true ), array_column( $checks, 'ok' ) );
		$this->assertTrue( Host::ready( $checks ) );
		$this->assertSame( 'llama.cpp has an official build for this system: ubuntu-x64, glibc 2.36.', $checks['build']['says'] );
		$this->assertSame( 'Port 8095 on this machine is free for it to listen on.', $checks['port']['says'] );
		$this->assertTrue( Host::checks( $this->host( array( 'starts' => 'exec' ) ) )['programs']['ok'], 'exec alone is enough.' );
	}

	public function test_each_thing_a_host_lacks_fails_its_own_check_and_says_why() {
		$this->assertSame( array( 'programs' ), $this->fails( array( 'starts' => null ) ) );
		$this->assertStringContainsString( 'disable_functions', Host::checks( $this->host( array( 'starts' => null ) ) )['programs']['says'] );
		$this->assertSame( array( 'build' ), $this->fails( array( 'arch' => 'riscv64' ) ) );
		$this->assertSame( 'llama.cpp has no official build for Linux on riscv64.', Host::checks( $this->host( array( 'arch' => 'riscv64' ) ) )['build']['says'] );
		$this->assertSame( array( 'build' ), $this->fails( array( 'os' => 'BSD', 'arch' => 'amd64' ) ) );
		$this->assertSame( array( 'build' ), $this->fails( array( 'libc' => 'musl' ) ), 'Alpine.' );
		$this->assertStringContainsString( 'musl', Host::checks( $this->host( array( 'libc' => 'musl' ) ) )['build']['says'] );
		$this->assertSame( array( 'folder' ), $this->fails( array( 'writable' => false, 'runs' => null ) ) );
		$this->assertSame( 'The site can\'t write to /home/site/private/dispatch-meaning.', Host::checks( $this->host( array( 'writable' => false ) ) )['folder']['says'] );
		$this->assertSame( array( 'folder' ), $this->fails( array( 'runs' => false ) ) );
		$this->assertStringContainsString( 'noexec', Host::checks( $this->host( array( 'runs' => false ) ) )['folder']['says'] );
		$this->assertSame( array( 'memory' ), $this->fails( array( 'free_mb' => 299 ) ) );
		$this->assertSame( '299 MB of memory is free; it needs about 300 MB.', Host::checks( $this->host( array( 'free_mb' => 299 ) ) )['memory']['says'] );
		$this->assertSame( array(), $this->fails( array( 'free_mb' => 300 ) ) );
		$this->assertSame( array( 'port' ), $this->fails( array( 'port' => null ) ) );
		$this->assertFalse( Host::ready( Host::checks( $this->host( array( 'port' => null ) ) ) ) );
	}

	public function test_what_it_couldnt_tell_is_said_but_doesnt_stop_it() {
		$checks = Host::checks( $this->host( array( 'os' => 'Windows', 'arch' => 'AMD64', 'libc' => null, 'free_mb' => null ) ) );
		$this->assertNull( $checks['memory']['ok'] );
		$this->assertSame( 'Couldn\'t tell how much memory is free. It needs about 300 MB.', $checks['memory']['says'] );
		$this->assertTrue( $checks['build']['ok'], 'Windows has no C library to check.' );
		$this->assertTrue( Host::ready( $checks ) );
		$no = Host::checks( $this->host( array( 'starts' => null, 'libc' => null, 'runs' => null ) ) );
		$this->assertSame( array( false, null, null ), array( $no['programs']['ok'], $no['build']['ok'], $no['folder']['ok'] ), 'Without programs, only that one fails.' );
		$this->assertFalse( Host::ready( $no ) );
	}

	public function test_php_may_start_programs_through_proc_open_or_else_exec() {
		$this->assertSame( 'proc_open', Host::starter( '' ) );
		$this->assertSame( 'exec', Host::starter( 'pcntl_fork,system,passthru,proc_open,popen' ), 'A host that turns off proc_open but not exec.' );
		$this->assertSame( 'exec', Host::starter( 'Proc_Open , popen' ) );
		$this->assertNull( Host::starter( 'proc_open,exec' ) );
	}

	public function test_the_official_builds() {
		$this->assertSame( 'ubuntu-x64', Host::build( 'Linux', 'x86_64' ) );
		$this->assertSame( 'ubuntu-arm64', Host::build( 'Linux', 'aarch64' ) );
		$this->assertSame( 'macos-arm64', Host::build( 'Darwin', 'arm64' ) );
		$this->assertSame( 'macos-x64', Host::build( 'Darwin', 'x86_64' ) );
		$this->assertSame( 'win-cpu-x64', Host::build( 'Windows', 'AMD64' ) );
		$this->assertSame( 'win-cpu-arm64', Host::build( 'Windows', 'ARM64' ) );
		$this->assertNull( Host::build( 'Linux', 'armv7l' ) );
	}

	public function test_free_memory_from_linux_and_macos() {
		$meminfo = "MemTotal:        8000000 kB\nMemFree:          200000 kB\nMemAvailable:    5884312 kB\n";
		$this->assertSame( 5746, Host::from_meminfo( $meminfo, null, null ) );
		$this->assertSame( 5746, Host::from_meminfo( $meminfo, "max\n", "1000\n" ), 'No container limit.' );
		$this->assertSame( 412, Host::from_meminfo( $meminfo, "1073741824\n", "641728512\n" ), 'A container\'s limit, less what it uses.' );
		$this->assertNull( Host::from_meminfo( "MemTotal: 1 kB\n", null, null ), 'A kernel too old to say.' );
		$this->assertNull( Host::from_meminfo( null, null, null ) );
		$vm = "Mach Virtual Memory Statistics: (page size of 16384 bytes)\nPages free:                               10000.\nPages active:                            500000.\nPages inactive:                           20000.\nPages speculative:                         2000.\n";
		$this->assertSame( 500, Host::from_vm_stat( $vm ) );
	}

	public function test_on_the_test_host_it_looks_for_real() {
		$dir          = get_temp_dir() . 'dsp-meaning-' . wp_generate_password( 8, false );
		$this->dirs[] = $dir;
		$f            = Host::facts( $dir );
		$this->assertSame( PHP_OS_FAMILY, $f['os'] );
		$this->assertNotNull( $f['starts'] );
		$this->assertTrue( $f['writable'] );
		$this->assertTrue( $f['runs'], 'A program written into the folder runs from it.' );
		$this->assertSame( array(), glob( "$dir/*" ), 'The program it tried is gone.' );
		$this->assertGreaterThan( 0, $f['free_mb'] );
		$this->assertGreaterThanOrEqual( Host::PORTS[0], $f['port'] );
		$this->assertSame( array( 0, "hi\n" ), Host::run( array( 'echo', 'hi' ), 'proc_open' ) );
		$this->assertSame( array( 0, "it's\n" ), Host::run( array( 'echo', 'it\'s' ), 'exec' ), 'Quoted for the shell.' );
		$this->assertNull( Host::run( array( 'echo' ), 'none' ) );
		foreach ( array( 'proc_open', 'exec' ) as $how ) {
			$this->assertSame( array( 3, "out\nerr\n" ), Host::run( array( 'sh', '-c', 'echo out; echo err >&2; exit 3' ), $how ), "Errors and the exit code too ($how)." );
		}
	}

	public function test_a_taken_port_is_skipped() {
		$first = Host::free_port();
		$taken = stream_socket_server( "tcp://127.0.0.1:$first" );
		$this->assertGreaterThan( $first, Host::free_port() );
		fclose( $taken );
	}

	public function test_the_page_offers_install_only_when_every_check_passes() {
		$ok = Admin::checks_html( Host::checks( $this->host() ) );
		$this->assertSame( 5, substr_count( $ok, 'dashicons-yes-alt' ) );
		$this->assertStringContainsString( 'name="action" value="dispatch_meaning_install"', $ok );
		$this->assertStringContainsString( 'This host can run it.', $ok );
		$bad = Admin::checks_html( Host::checks( $this->host( array( 'runs' => false ) ) ) );
		$this->assertSame( 1, substr_count( $bad, 'dashicons-dismiss' ) );
		$this->assertStringNotContainsString( 'dispatch_meaning_install', $bad );
		$this->assertStringContainsString( 'This host can&#039;t run it, so Dispatch searches by words.', $bad );
		$this->assertStringContainsString( 'dashicons-editor-help', Admin::checks_html( Host::checks( $this->host( array( 'free_mb' => null ) ) ) ) );
	}

	public function test_the_folder_stays_out_of_the_web_root_where_it_can() {
		$this->assertStringEndsWith( '/dispatch-meaning', Admin::dir() );
		add_filter( 'dispatch_meaning_dir', fn() => '/srv/elsewhere' );
		$this->assertSame( '/srv/elsewhere', Admin::dir() );
	}
}
