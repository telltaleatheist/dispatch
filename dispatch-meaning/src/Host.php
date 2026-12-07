<?php
namespace DispatchMeaning;
defined( 'ABSPATH' ) || exit;

/**
 * Whether this host can run llama-server for Dispatch: PHP may start programs, the system has an official llama.cpp
 * build, there is a folder it can write and run programs from, enough free memory, and a free local port.
 *
 * facts() looks at the host; checks() turns facts into a pass or fail for each, in plain words, so the tests can hand
 * it any host they like. Hosts often keep PHP away from /proc and /lib (open_basedir) while letting the programs it
 * starts read them, so what PHP can't read itself it asks a program for.
 */
final class Host {

	/** About what llama-server and the model take, in MB. */
	const NEED_MB = 300;

	/** The local ports llama-server may listen on: the first free one. */
	const PORTS = array( 8095, 8114 );

	/** The official llama.cpp CPU builds, by system and processor: the part of the release file's name that differs. */
	const BUILDS = array(
		'Linux'   => array( 'x64' => 'ubuntu-x64', 'arm64' => 'ubuntu-arm64' ),
		'Darwin'  => array( 'x64' => 'macos-x64', 'arm64' => 'macos-arm64' ),
		'Windows' => array( 'x64' => 'win-cpu-x64', 'arm64' => 'win-cpu-arm64' ),
	);

	/** What this host is like, for checks(). $dir is the folder llama.cpp and the model would go in. */
	public static function facts( string $dir ): array {
		$starts = self::starter();
		$facts  = array(
			'starts'  => $starts,
			'os'      => PHP_OS_FAMILY,
			'arch'    => php_uname( 'm' ),
			'libc'    => 'Linux' === PHP_OS_FAMILY && $starts ? self::libc() : null,
			'dir'     => $dir,
			'made'    => is_dir( $dir ) || @mkdir( $dir, 0755, true ), // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a host that refuses is a fact, not an error
			'runs'    => null,
			'free_mb' => self::free_mb(),
			'port'    => self::free_port(),
		);
		$facts['writable'] = $facts['made'] && is_writable( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $facts['writable'] && $starts ) {
			$facts['runs'] = self::runs_from( $dir );
		}
		return $facts;
	}

	/**
	 * Each check for these facts: key => array( 'ok' => true, false, or null when it couldn't tell, 'says' => plain
	 * words ). Only a false keeps the plugin from installing.
	 */
	public static function checks( array $f ): array {
		$out = array();

		$out['programs'] = $f['starts']
			? array( 'ok' => true, 'says' => __( 'PHP may start programs.', 'dispatch-meaning' ) )
			: array( 'ok' => false, 'says' => __( 'PHP may not start programs here: the host has turned off proc_open and exec (disable_functions). Ask the host to allow one of them.', 'dispatch-meaning' ) );

		$build = self::build( $f['os'], $f['arch'] );
		if ( ! $build ) {
			/* translators: 1: the operating system, 2: the processor */
			$out['build'] = array( 'ok' => false, 'says' => sprintf( __( 'llama.cpp has no official build for %1$s on %2$s.', 'dispatch-meaning' ), $f['os'], $f['arch'] ) );
		} elseif ( 'Linux' === $f['os'] && ! str_starts_with( (string) $f['libc'], 'glibc' ) ) {
			$out['build'] = null === $f['libc'] && ! $f['starts']
				? array( 'ok' => null, 'says' => __( 'Couldn\'t tell whether this Linux has the GNU C library that llama.cpp\'s build needs, since PHP may not start programs.', 'dispatch-meaning' ) )
				: array( 'ok' => false, 'says' => __( 'This Linux doesn\'t have the GNU C library (glibc) that llama.cpp\'s official build needs; Alpine and other musl systems can\'t run it.', 'dispatch-meaning' ) );
		} else {
			/* translators: %s: the build's name, like ubuntu-x64 */
			$out['build'] = array( 'ok' => true, 'says' => sprintf( __( 'llama.cpp has an official build for this system: %s.', 'dispatch-meaning' ), $build . ( $f['libc'] ? ', ' . $f['libc'] : '' ) ) );
		}

		if ( ! $f['writable'] ) {
			/* translators: %s: a folder */
			$out['folder'] = array( 'ok' => false, 'says' => sprintf( __( 'The site can\'t write to %s.', 'dispatch-meaning' ), $f['dir'] ) );
		} elseif ( null === $f['runs'] ) {
			/* translators: %s: a folder */
			$out['folder'] = array( 'ok' => null, 'says' => sprintf( __( 'The site can write to %s, but couldn\'t try running a program from it.', 'dispatch-meaning' ), $f['dir'] ) );
		} elseif ( ! $f['runs'] ) {
			/* translators: %s: a folder */
			$out['folder'] = array( 'ok' => false, 'says' => sprintf( __( 'The site can write to %s but not run programs from it: the disk it is on is mounted noexec.', 'dispatch-meaning' ), $f['dir'] ) );
		} else {
			/* translators: %s: a folder */
			$out['folder'] = array( 'ok' => true, 'says' => sprintf( __( 'The site can write to %s and run programs from it.', 'dispatch-meaning' ), $f['dir'] ) );
		}

		if ( null === $f['free_mb'] ) {
			/* translators: %s: megabytes */
			$out['memory'] = array( 'ok' => null, 'says' => sprintf( __( 'Couldn\'t tell how much memory is free. It needs about %s MB.', 'dispatch-meaning' ), number_format_i18n( self::NEED_MB ) ) );
		} else {
			$out['memory'] = array(
				'ok'   => $f['free_mb'] >= self::NEED_MB,
				/* translators: 1: megabytes free, 2: megabytes needed */
				'says' => sprintf( __( '%1$s MB of memory is free; it needs about %2$s MB.', 'dispatch-meaning' ), number_format_i18n( $f['free_mb'] ), number_format_i18n( self::NEED_MB ) ),
			);
		}

		$out['port'] = $f['port']
			/* translators: %s: a port number */
			? array( 'ok' => true, 'says' => sprintf( __( 'Port %s on this machine is free for it to listen on.', 'dispatch-meaning' ), $f['port'] ) )
			/* translators: 1: the first port, 2: the last */
			: array( 'ok' => false, 'says' => sprintf( __( 'Every local port from %1$s to %2$s is taken.', 'dispatch-meaning' ), self::PORTS[0], self::PORTS[1] ) );

		return $out;
	}

	/** Whether every check passed or couldn't tell: the plugin may install. */
	public static function ready( array $checks ): bool {
		return ! in_array( false, array_column( $checks, 'ok' ), true );
	}

	/** The official build's name for this system and processor, or null. */
	public static function build( string $os, string $arch ): ?string {
		$arch = strtolower( $arch );
		$arch = in_array( $arch, array( 'x86_64', 'amd64', 'x64' ), true ) ? 'x64' : ( in_array( $arch, array( 'aarch64', 'arm64' ), true ) ? 'arm64' : $arch );
		return self::BUILDS[ $os ][ $arch ] ?? null;
	}

	/**
	 * How PHP may start a program: 'proc_open', 'exec' when only that is allowed, or null. $disabled is PHP's
	 * disable_functions list (the tests give their own).
	 */
	public static function starter( ?string $disabled = null ): ?string {
		$off = array_map( 'trim', explode( ',', strtolower( $disabled ?? (string) ini_get( 'disable_functions' ) ) ) );
		foreach ( array( 'proc_open', 'exec' ) as $fn ) {
			if ( function_exists( $fn ) && ! in_array( $fn, $off, true ) ) {
				return $fn;
			}
		}
		return null;
	}

	/**
	 * Runs a program (no shell between) and gives array( exit code, what it printed ), or null when PHP may not start
	 * programs. $how picks the way (the tests try both); by default, starter()'s.
	 */
	public static function run( array $argv, ?string $how = null ): ?array {
		$how = $how ?? self::starter();
		if ( 'proc_open' === $how ) {
			$p = @proc_open( $argv, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- a program that isn't there gives null
			if ( ! is_resource( $p ) ) {
				return null;
			}
			$out = stream_get_contents( $pipes[1] );
			fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			return array( proc_close( $p ), (string) $out );
		}
		if ( 'exec' === $how ) {
			$lines = array();
			$code  = 0;
			exec( implode( ' ', array_map( 'escapeshellarg', $argv ) ) . ( 'Windows' === PHP_OS_FAMILY ? ' 2>NUL' : ' 2>/dev/null' ), $lines, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			return array( $code, implode( "\n", $lines ) . ( $lines ? "\n" : '' ) );
		}
		return null;
	}

	/** The C library on Linux: like "glibc 2.36", "musl", or null when it can't tell. */
	public static function libc(): ?string {
		$r = self::run( array( 'getconf', 'GNU_LIBC_VERSION' ) );
		if ( $r && 0 === $r[0] && str_starts_with( trim( $r[1] ), 'glibc' ) ) {
			return trim( $r[1] );
		}
		$r = self::run( array( 'ldd', '--version' ) );
		return $r && str_contains( strtolower( $r[1] ), 'musl' ) ? 'musl' : null;
	}

	/** Whether a program written into $dir runs from there (a disk mounted noexec refuses it). */
	private static function runs_from( string $dir ): bool {
		$win  = 'Windows' === PHP_OS_FAMILY;
		$file = $dir . '/run-check' . ( $win ? '.cmd' : '' );
		file_put_contents( $file, $win ? "@echo ok\r\n" : "#!/bin/sh\necho ok\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		chmod( $file, 0700 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$r = self::run( array( $file ) );
		wp_delete_file( $file );
		return $r && 0 === $r[0] && 'ok' === trim( $r[1] );
	}

	/** Free memory in MB, within any memory limit of the container it runs in; null when it can't tell. */
	public static function free_mb(): ?int {
		if ( 'Linux' === PHP_OS_FAMILY ) {
			return self::from_meminfo( self::read( '/proc/meminfo' ), self::read( '/sys/fs/cgroup/memory.max' ), self::read( '/sys/fs/cgroup/memory.current' ) );
		}
		if ( 'Darwin' === PHP_OS_FAMILY ) {
			$r = self::run( array( 'vm_stat' ) );
			return $r ? self::from_vm_stat( $r[1] ) : null;
		}
		return null;
	}

	/** Linux: MemAvailable, or what is left under the cgroup's limit when that is less. */
	public static function from_meminfo( ?string $meminfo, ?string $max, ?string $current ): ?int {
		if ( null === $meminfo || ! preg_match( '/^MemAvailable:\s+(\d+) kB/m', $meminfo, $m ) ) {
			return null;
		}
		$mb = intdiv( (int) $m[1], 1024 );
		if ( null !== $max && ctype_digit( trim( $max ) ) && null !== $current && ctype_digit( trim( $current ) ) ) {
			$mb = min( $mb, intdiv( max( 0, (int) trim( $max ) - (int) trim( $current ) ), 1048576 ) );
		}
		return $mb;
	}

	/** macOS: free, inactive and speculative pages, which the system hands out as needed. */
	public static function from_vm_stat( string $out ): ?int {
		if ( ! preg_match( '/page size of (\d+) bytes/', $out, $size ) ) {
			return null;
		}
		$pages = 0;
		foreach ( array( 'free', 'inactive', 'speculative' ) as $kind ) {
			if ( preg_match( '/^Pages ' . $kind . ':\s+(\d+)\./m', $out, $m ) ) {
				$pages += (int) $m[1];
			}
		}
		return intdiv( $pages * (int) $size[1], 1048576 );
	}

	/** A file's text: read by PHP, or by cat when open_basedir keeps PHP out; null when neither can. */
	private static function read( string $file ): ?string {
		$text = @file_get_contents( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors,WordPress.WP.AlternativeFunctions -- outside open_basedir, or not there
		if ( false !== $text ) {
			return $text;
		}
		$r = self::run( array( 'cat', $file ) );
		return $r && 0 === $r[0] ? $r[1] : null;
	}

	/** The first local port in PORTS nothing listens on, or null. */
	public static function free_port(): ?int {
		for ( $port = self::PORTS[0]; $port <= self::PORTS[1]; $port++ ) {
			$s = @stream_socket_server( "tcp://127.0.0.1:$port", $errno, $error ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- taken is the answer
			if ( $s ) {
				fclose( $s ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				return $port;
			}
		}
		return null;
	}
}
