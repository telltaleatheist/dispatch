<?php
namespace DispatchMeaning;
defined( 'ABSPATH' ) || exit;

/**
 * Downloads llama.cpp and the model from their official sources, pinned: llama.cpp's CPU build for this system from
 * ggml-org's GitHub releases at LLAMA_TAG, and nomic-embed-text v1.5 (Q8_0) from nomic-ai's Hugging Face repository at
 * one commit. Each file is checked against its SHA-256 kept here before it is unpacked or run; one that doesn't match
 * is deleted and the install stops, saying so. A file already there with the right checksum isn't downloaded again.
 *
 * The install runs in the background (a scheduled event), since a download can outlast a page load; its state is kept
 * in the STATE option for the settings page.
 */
final class Installer {

	/** The llama.cpp release, and each CPU build's archive: its SHA-256 and size in bytes. */
	const LLAMA_TAG = 'b10216';
	const LLAMA     = array(
		'ubuntu-x64'    => array( 'sha256' => '4edc67163cac10b82fa0f63b813accce40e9f01490b700b49a34b86510ad6afe', 'size' => 16434587 ),
		'ubuntu-arm64'  => array( 'sha256' => 'a66b83e36d2591b2a65a6179a8173db450dad4f3e6238efb40cf837f5ef08b06', 'size' => 13333904 ),
		'macos-x64'     => array( 'sha256' => 'f296d166297768dba4f8dc717b85258f096f545cf4592fc8adf4e68dfa64bc2f', 'size' => 11217032 ),
		'macos-arm64'   => array( 'sha256' => 'd03b61e1ec9a4abb62d63f16f33574a2a4832de1885a7537035476886f8efe50', 'size' => 10938748 ),
		'win-cpu-x64'   => array( 'sha256' => 'ca78df53654be907193f2615f590c51960f0a009c09285d1d1a5efa8b84d69b9', 'size' => 18351738 ),
		'win-cpu-arm64' => array( 'sha256' => 'a74df42dc6bad54ed515d06a406382b60c87464b20715a2f0b713972f40ba4e0', 'size' => 12195531 ),
	);

	/** The model: nomic-ai/nomic-embed-text-v1.5-GGUF at one commit. */
	const MODEL = array(
		'name'   => 'nomic-embed-text-v1.5.Q8_0.gguf',
		'url'    => 'https://huggingface.co/nomic-ai/nomic-embed-text-v1.5-GGUF/resolve/0188c9bf409793f810680a5a431e7b899c46104c/nomic-embed-text-v1.5.Q8_0.gguf',
		'sha256' => '3e24342164b3d94991ba9692fdc0dd08e3fd7362e0aacc396a9a5c54a544c3b7',
		'size'   => 146146432,
	);

	/** The install's state: array( 'state' => running, installed or failed, 'says', 'at', and once installed 'server' and 'model' ). */
	const STATE = 'dispatch_meaning_install';
	const EVENT = 'dispatch_meaning_install_run';

	public static function hook(): void {
		add_action( 'admin_post_dispatch_meaning_install', array( self::class, 'start' ) );
		add_action( self::EVENT, array( self::class, 'run' ) );
	}

	/** What to download for this build: llama.cpp's archive, then the model; each with url, name, sha256 and size. */
	public static function files( string $build ): array {
		$llama = self::LLAMA[ $build ] ?? null;
		if ( ! $llama ) {
			return array();
		}
		$name = sprintf( 'llama-%s-bin-%s.%s', self::LLAMA_TAG, $build, str_starts_with( $build, 'win-' ) ? 'zip' : 'tar.gz' );
		return array(
			'llama' => $llama + array( 'name' => $name, 'url' => 'https://github.com/ggml-org/llama.cpp/releases/download/' . self::LLAMA_TAG . '/' . $name ),
			'model' => self::MODEL,
		);
	}

	/** Install, from the settings page: queues the install and goes back to the page. */
	public static function start(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Only someone who manages the site can install this.', 'dispatch-meaning' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'dispatch_meaning_install' );
		self::queue();
		wp_safe_redirect( admin_url( 'options-general.php?page=' . Admin::SLUG ) );
		exit;
	}

	/** Queues the install (once, however often it is asked). False when this host can't run it. */
	public static function queue(): bool {
		if ( ! Host::ready( Host::checks( Host::facts( Admin::dir() ) ) ) ) {
			self::state( 'failed', __( 'This host can\'t run it: see the checks above.', 'dispatch-meaning' ) );
			return false;
		}
		self::state( 'running', __( 'Installing: downloading llama.cpp and the model. Reload this page to see how it is going.', 'dispatch-meaning' ) );
		wp_schedule_single_event( time(), self::EVENT ); // asked again within 10 minutes, WordPress keeps the one
		spawn_cron();
		return true;
	}

	/** The scheduled install. */
	public static function run(): void {
		ignore_user_abort( true );
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- a download can take minutes
		try {
			$build = (string) Host::build( PHP_OS_FAMILY, php_uname( 'm' ) );
			$done  = self::install( Admin::dir(), self::files( $build ) );
			/* translators: 1: llama.cpp's release, like b10216 */
			self::state( 'installed', sprintf( __( 'Installed llama.cpp %1$s and nomic-embed-text v1.5, checked against their checksums.', 'dispatch-meaning' ), self::LLAMA_TAG ), $done );
			Server::watch(); // starts it now rather than at the next check
		} catch ( \Throwable $e ) {
			self::state( 'failed', $e->getMessage() );
		}
	}

	private static function state( string $state, string $says, array $more = array() ): void {
		update_option( self::STATE, array( 'state' => $state, 'says' => $says, 'at' => time() ) + $more, false );
	}

	/**
	 * Downloads, checks and unpacks into $dir. Gives array( 'server' => llama-server's path, 'model' => the model's ).
	 * Throws, saying what went wrong, when a download fails, a checksum doesn't match or the archive won't unpack.
	 */
	public static function install( string $dir, array $files ): array {
		if ( ! $files ) {
			throw new \RuntimeException( __( 'llama.cpp has no official build for this system.', 'dispatch-meaning' ) );
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			/* translators: %s: a folder */
			throw new \RuntimeException( sprintf( __( 'Couldn\'t make the folder %s.', 'dispatch-meaning' ), $dir ) );
		}
		$llama  = $dir . '/llama-' . self::LLAMA_TAG;
		$server = self::server_in( $llama );
		if ( ! $server ) {
			$archive = self::fetch( $files['llama'], $dir );
			self::remove( $llama );
			wp_mkdir_p( $llama );
			$r = Host::run( array( 'tar', '-xf', $archive, '-C', $llama ) );
			wp_delete_file( $archive );
			$server = self::server_in( $llama );
			if ( ! $r || 0 !== $r[0] || ! $server ) {
				self::remove( $llama );
				/* translators: %s: the archive's name */
				throw new \RuntimeException( sprintf( __( '%s didn\'t unpack into a llama-server.', 'dispatch-meaning' ), $files['llama']['name'] ) );
			}
			chmod( $server, 0755 ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
		return array( 'server' => $server, 'model' => self::fetch( $files['model'], $dir ) );
	}

	/** llama-server in the unpacked release (at its top or one folder down), or null. */
	private static function server_in( string $dir ): ?string {
		foreach ( array( '', '/*' ) as $down ) {
			foreach ( array( 'llama-server', 'llama-server.exe' ) as $name ) {
				foreach ( glob( $dir . $down . '/' . $name ) ?: array() as $found ) {
					if ( is_file( $found ) ) {
						return $found;
					}
				}
			}
		}
		return null;
	}

	/**
	 * $file in $dir, downloaded unless it is already there with the right checksum. A download goes to a .part file,
	 * is checked, and only then takes the file's name; one that fails or doesn't match is deleted.
	 */
	public static function fetch( array $file, string $dir ): string {
		$path = $dir . '/' . $file['name'];
		if ( is_file( $path ) && filesize( $path ) === $file['size'] && hash_equals( $file['sha256'], (string) hash_file( 'sha256', $path ) ) ) {
			return $path;
		}
		$part = $path . '.part';
		$res  = wp_remote_get( $file['url'], array( 'stream' => true, 'filename' => $part, 'timeout' => 900, 'redirection' => 10 ) );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		if ( 200 !== $code ) {
			wp_delete_file( $part );
			$why = is_wp_error( $res ) ? $res->get_error_message() : sprintf( 'HTTP %d', $code );
			/* translators: 1: the file's name, 2: its address, 3: what went wrong */
			throw new \RuntimeException( sprintf( __( 'Couldn\'t download %1$s from %2$s: %3$s.', 'dispatch-meaning' ), $file['name'], $file['url'], $why ) );
		}
		$got = is_file( $part ) ? (string) hash_file( 'sha256', $part ) : '';
		if ( ! hash_equals( $file['sha256'], $got ) ) {
			wp_delete_file( $part );
			/* translators: 1: the file's name, 2: the checksum it should have, 3: the one it had */
			throw new \RuntimeException( sprintf( __( '%1$s didn\'t match its checksum, so it was deleted and nothing was installed. Expected SHA-256 %2$s, got %3$s.', 'dispatch-meaning' ), $file['name'], $file['sha256'], $got ? $got : __( 'nothing', 'dispatch-meaning' ) ) );
		}
		rename( $part, $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return $path;
	}

	/** Deletes a folder and what is in it; a link inside is removed, never followed. */
	public static function remove( string $dir ): void {
		if ( is_link( $dir ) || is_file( $dir ) ) {
			wp_delete_file( $dir );
			return;
		}
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) as $name ) {
			if ( '.' !== $name && '..' !== $name ) {
				self::remove( "$dir/$name" );
			}
		}
		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
