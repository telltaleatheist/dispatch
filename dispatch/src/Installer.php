<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

/**
 * The installers a person downloads from their Dispatch home (DSP-78): one file per system, the same for everyone,
 * with nothing secret inside. Each asks for the person's key when it runs (made on the home page and pasted in) and
 * checks it with Dispatch before going on. Until DSP-78 the file held a key made at download (DSP-56); it no longer
 * does, so no key sits in a Downloads folder.
 *
 * The files are templates in dispatch/installers/, one per platform. Each is a .php file whose first line is
 * GUARD, so a request for the file itself runs it as PHP, which stops at once and sends nothing: the templates are
 * never served. Dispatch reads the file, drops that line, and fills in the values, each written as a literal in the
 * template's own language:
 *
 *   {{SITE}}      the site's address, with no slash at the end
 *   {{MCP_URL}}   the address of Dispatch's MCP server
 *
 *   {{FILE:<name>}}  the file installers/.payload/<name>, as base64 (DSP-57): the skill and the token hook, so the
 *                    installer is one file that works offline. Each payload file is a link to the repo's own copy
 *                    (skills/, hooks/, bin/), which bin/deploy and bin/test copy as files, so there is one copy of
 *                    each. The folder starts with a dot and has a deny-all .htaccess, so the web server never serves
 *                    it (bin/check-site checks).
 *
 * Windows (DSP-80) has two downloads that run the same PowerShell steps (installers/windows-steps.ps1.php):
 *
 *   windows         the installer, dispatch-setup.exe: an NSIS setup wizard (clients/claude-code/windows/dispatch-setup.nsi) that asks its
 *                   questions on its own pages and runs the steps hidden. It is built on the Mac by
 *                   bin/build-installer windows <site> (bin/deploy does it before copying), from steps() filled for
 *                   the site, into installers/.build/: the program (windows-installer) and its manifest
 *                   (windows-installer.manifest: the site, the MCP address, the program's and the steps' SHA-256,
 *                   the NSIS version, the commit). Neither name ends in an extension nginx serves by itself, and the
 *                   folder starts with a dot, so neither is served (bin/check-site checks). download() sends it only
 *                   when the manifest says it was built for this site from the steps this server would fill in now,
 *                   so a stale build is refused rather than sent.
 *   windows-script  the plain script, dispatch-setup.cmd (installers/windows.cmd.php, then the steps): a command
 *                   prompt that starts PowerShell on its second part. Offered under "by hand" on the home page.
 *
 * The Mac and Linux (DSP-81, DSP-58) run one POSIX shell script, installers/setup.sh.php, whose differences between
 * the two are in one place inside it:
 *
 *   linux           the script itself, dispatch-setup.sh, asking in the terminal (and fetched by the line on the home
 *                   page, Admin\Home).
 *   mac             the Dispatch Setup app, zipped (dispatch-setup.zip): a small launcher (clients/claude-code/mac/launcher.c) that runs
 *                   the same script, filled for the site, with --dialog, so it asks in macOS dialogs and opens no
 *                   Terminal window. bin/build-installer mac <site> builds it, signs it with the Developer ID
 *                   Application identity, notarizes and staples it, into installers/.build/mac-installer and its
 *                   manifest, checked by built() like the Windows one.
 *
 * In the Windows template the values go in the PowerShell part (below ##POWERSHELL##) as single-quoted strings; in
 * the Mac and Linux ones, as single-quoted POSIX shell words. Write the placeholder where the whole literal goes,
 * quotes included: `$DispatchSite = {{SITE}}`, `DISPATCH_SITE={{SITE}}`. Values are filled in one pass over the
 * template, so a value that looks like a placeholder stays as written. Replacing a template is all the installer
 * stories (DSP-58, DSP-80, DSP-81) need to do.
 */
final class Installer {

	/**
	 * Each download: its name for people, its template (one file, or several joined in order) or the built program it
	 * is, the downloaded file's extension and the template's language. 'plain' ones aren't offered as a system's
	 * download (the home page links the Windows script under "by hand").
	 */
	const PLATFORMS = array(
		'windows'        => array( 'label' => 'Windows', 'built' => 'windows-installer', 'steps' => self::STEPS, 'ext' => 'exe', 'lang' => 'powershell' ),
		'mac'            => array( 'label' => 'Mac', 'built' => 'mac-installer', 'steps' => self::SH, 'ext' => 'zip', 'lang' => 'sh' ),
		'linux'          => array( 'label' => 'Linux', 'template' => self::SH, 'ext' => 'sh', 'lang' => 'sh' ),
		'windows-script' => array( 'label' => 'Windows (the plain script)', 'template' => array( 'windows.cmd.php', 'windows-steps.ps1.php' ), 'ext' => 'cmd', 'lang' => 'powershell', 'plain' => true ),
	);

	/** The Windows steps, which both Windows downloads run. */
	const STEPS = 'windows-steps.ps1.php';

	/** The Mac and Linux script, which the Linux download is and the Mac app runs. */
	const SH = 'setup.sh.php';

	/** The first line of every template. Run directly, the file stops here. */
	const GUARD = "<?php defined( 'ABSPATH' ) || exit; ?>\n";

	/** The values filled in at download: the site's, the same for everyone. */
	const FIELDS = array( 'SITE', 'MCP_URL' );

	/** Every character PowerShell reads as a single quote: the ASCII one and four typographic ones. */
	const PS_QUOTES = "'\u{2018}\u{2019}\u{201A}\u{201B}";

	/**
	 * The installer for a platform: ['filename', 'headers', 'body']. The same file for everyone; it holds the site's
	 * address and the files it installs, and no key.
	 */
	public static function download( string $platform ): array {
		$body     = isset( self::PLATFORMS[ $platform ]['built'] ) ? self::built( $platform ) : self::fill( self::template( $platform ), $platform, self::values() );
		$filename = self::filename( $platform );
		return array(
			'filename' => $filename,
			'headers'  => array(
				'Content-Type'           => 'application/octet-stream',
				'Content-Disposition'    => 'attachment; filename="' . $filename . '"',
				'Content-Length'         => (string) strlen( $body ),
				'Cache-Control'          => 'private, no-cache, max-age=0',
				'X-Content-Type-Options' => 'nosniff',
			),
			'body'     => $body,
		);
	}

	/** The values filled in for this site. */
	public static function values(): array {
		return array(
			'SITE'    => untrailingslashit( home_url() ),
			'MCP_URL' => rest_url( 'mcp/dispatch' ),
		);
	}

	/**
	 * What a built installer runs, filled in with $values: for Windows the steps, with Windows line endings (also the
	 * plain script's second part); for the Mac the shell script (the Linux download, byte for byte). bin/build-installer
	 * builds it in.
	 */
	public static function steps( array $values, string $platform = 'windows' ): string {
		$p = self::PLATFORMS[ $platform ] ?? array();
		if ( ! isset( $p['steps'] ) ) {
			throw new Error( 'invalid', 'Only a built installer has steps.', 400 );
		}
		return self::fill( self::read( $p['steps'], $p['label'] ), $platform, $values );
	}

	/** Where the built installers are: installers/.build (a filter moves it, for the tests). */
	public static function build_dir(): string {
		return (string) apply_filters( 'dispatch_installer_build_dir', DIR . '/installers/.build' );
	}

	/**
	 * A built installer, checked against its manifest: the program's SHA-256, built for this site, and from the steps
	 * this server fills in now (so it does what the plain script does). Anything else is refused, never sent.
	 */
	public static function built( string $platform ): string {
		$label    = self::PLATFORMS[ $platform ]['label'];
		$file     = self::build_dir() . '/' . self::PLATFORMS[ $platform ]['built'];
		$manifest = is_readable( "$file.manifest" ) ? json_decode( (string) file_get_contents( "$file.manifest" ), true ) : null;
		$body     = is_readable( $file ) ? (string) file_get_contents( $file ) : '';
		if ( '' === $body || ! is_array( $manifest ) ) {
			throw new Error( 'database', "The $label installer hasn't been built on the server. Tell the owner.", 500 );
		}
		$values = self::values();
		$checks = array(
			'sha256'       => hash( 'sha256', $body ),
			'site'         => $values['SITE'],
			'mcp_url'      => $values['MCP_URL'],
			'steps_sha256' => hash( 'sha256', self::steps( $values, $platform ) ),
		);
		foreach ( $checks as $field => $want ) {
			if ( ! isset( $manifest[ $field ] ) || ! hash_equals( $want, (string) $manifest[ $field ] ) ) {
				throw new Error( 'database', "The $label installer on the server is out of date ($field). Tell the owner.", 500 );
			}
		}
		// The Mac app is sent only signed and notarized: a test build (signed ad hoc) never is.
		if ( 'mac' === $platform && true !== ( $manifest['notarized'] ?? null ) ) {
			throw new Error( 'database', "The $label installer on the server isn't notarized. Tell the owner.", 500 );
		}
		return $body;
	}

	/**
	 * What a platform's people are offered (DSP-214): its built installer when the server has one it would send, else
	 * what works without one: the plain script on Windows, the shell script (the Linux download) on a Mac. A site
	 * installed from the release zip has no build.
	 */
	public static function offered( string $platform ): string {
		$instead = array( 'windows' => 'windows-script', 'mac' => 'linux' );
		if ( ! isset( $instead[ $platform ] ) ) {
			return $platform;
		}
		try {
			self::built( $platform );
			return $platform;
		} catch ( Error $e ) {
			return $instead[ $platform ];
		}
	}

	/** The platform a browser runs on, from its user agent: windows, mac, linux, or '' (a phone, or unknown). */
	public static function platform_from_agent( string $ua ): string {
		if ( preg_match( '/iPhone|iPad|iPod|Android|Mobile/i', $ua ) ) {
			return '';
		}
		if ( preg_match( '/Windows/i', $ua ) ) {
			return 'windows';
		}
		if ( preg_match( '/Macintosh|Mac OS X/i', $ua ) ) {
			return 'mac';
		}
		if ( preg_match( '/Linux|X11|CrOS/i', $ua ) ) {
			return 'linux';
		}
		return '';
	}

	/** The template for a platform, without its guard line (its files joined, when there are several). */
	public static function template( string $platform ): string {
		if ( ! isset( self::PLATFORMS[ $platform ] ) ) {
			throw new Error( 'invalid', 'Pick the computer\'s system: Windows, Mac or Linux.', 400 );
		}
		if ( ! isset( self::PLATFORMS[ $platform ]['template'] ) ) {
			throw new Error( 'invalid', 'The ' . self::PLATFORMS[ $platform ]['label'] . ' installer is a program, not a template.', 400 );
		}
		$text = '';
		foreach ( (array) self::PLATFORMS[ $platform ]['template'] as $name ) {
			$text .= self::read( $name, self::PLATFORMS[ $platform ]['label'] );
		}
		return $text;
	}

	/** One template file, without its guard line. */
	private static function read( string $name, string $label ): string {
		$file = DIR . '/installers/' . $name;
		$text = is_readable( $file ) ? (string) file_get_contents( $file ) : '';
		if ( ! str_starts_with( $text, self::GUARD ) ) {
			throw new Error( 'database', "The $label installer is missing on the server. Tell the owner.", 500 );
		}
		return substr( $text, strlen( self::GUARD ) );
	}

	/**
	 * Fills in the values, each as a literal in the template's language, in one pass: what goes in is never read again
	 * for placeholders. Windows files get Windows line endings.
	 */
	public static function fill( string $template, string $platform, array $values ): string {
		$lang  = self::PLATFORMS[ $platform ]['lang'];
		$quote = fn( string $v ) => 'powershell' === $lang ? self::ps_quote( $v ) : self::sh_quote( $v );
		$out   = preg_replace_callback(
			'/\{\{([A-Z_]+)(?::([^{}\s]*))?\}\}/',
			function ( $m ) use ( $values, $quote ) {
				if ( 'FILE' === $m[1] && isset( $m[2] ) ) {
					return $quote( base64_encode( self::payload( $m[2] ) ) );
				}
				if ( isset( $m[2] ) || ! in_array( $m[1], self::FIELDS, true ) ) {
					throw new Error( 'database', "The installer has a value Dispatch doesn't fill in ({$m[0]}). Tell the owner.", 500 );
				}
				return $quote( self::plain( (string) ( $values[ $m[1] ] ?? '' ) ) );
			},
			$template
		);
		$out = str_replace( "\r\n", "\n", $out );
		return 'powershell' === $lang ? str_replace( "\n", "\r\n", $out ) : $out;
	}

	/** A file the installer carries (installers/.payload/<name>), exactly as it is. */
	public static function payload( string $name ): string {
		$file = DIR . '/installers/.payload/' . $name;
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $name ) || ! is_file( $file ) || ! is_readable( $file ) ) {
			throw new Error( 'database', "The installer is missing a file ($name) on the server. Tell the owner.", 500 );
		}
		return (string) file_get_contents( $file );
	}

	/** A POSIX shell word for $value: single quotes, inside which nothing is special, and each ' written as '\''. */
	public static function sh_quote( string $value ): string {
		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}

	/**
	 * A PowerShell single-quoted string for $value: nothing inside is special ($, `, ") except a single quote, written
	 * twice. PowerShell takes the typographic quotes (‘ ’ ‚ ‛) as single quotes too, so they're doubled as well.
	 */
	public static function ps_quote( string $value ): string {
		return "'" . preg_replace( '/([' . self::PS_QUOTES . '])/u', '$1$1', $value ) . "'";
	}

	/** The file's name: dispatch-setup.exe, dispatch-setup.cmd, dispatch-setup.zip, dispatch-setup.sh. */
	public static function filename( string $platform ): string {
		return 'dispatch-setup.' . self::PLATFORMS[ $platform ]['ext'];
	}

	/** Control characters (line breaks, NUL) have no place in a value; they're dropped. */
	private static function plain( string $value ): string {
		return (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $value );
	}
}
