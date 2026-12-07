<?php
namespace Dispatch\Admin;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\AgentKeys;
use Dispatch\Client;
use Dispatch\Error;
use Dispatch\Installer;
use Dispatch\Roles;
use Dispatch\Time;

/**
 * Your Dispatch home: the page in the back end everyone lands on after logging in (DSP-77), the top of wp-admin's
 * Dispatch menu. For a Dispatch user it is most of the back end (Access keeps them to Dispatch's pages and their
 * profile). It has (DSP-78):
 *
 * - Download the installer, for Windows, Mac or Linux: the same file for everyone, holding no key, served behind the
 *   login through admin-post.php (action dispatch_installer). The installer asks for the key when it runs. On
 *   Windows it is a setup wizard, dispatch-setup.exe (DSP-80); the plain script it replaced, dispatch-setup.cmd, is
 *   still offered under "by hand".
 * - On Linux, one line to paste into a terminal (DSP-81): curl fetches the installer through a link that works for
 *   LINK_MINUTES without a login (admin-post.php, action dispatch_setup_script, signed with the site's auth salt),
 *   saves it as ~/.config/dispatch/setup.sh and runs it. A terminal has no login, so the link carries its own
 *   permission; it can only fetch the Linux installer, which holds no key, and it runs out, so a copied line doesn't
 *   leave the site's installer open to anyone for good.
 * - Your computers: make a key named after a computer, shown once, in the response to the POST that made it, with a
 *   Copy button; the keys with when each was last used, Rename (DSP-73) and Revoke. (This was the Agent keys page, folded in here;
 *   its old address, admin.php?page=dispatch-keys, leads here.)
 * - Links to the board, the guide and changing your password.
 *
 * It wears the site's look (DSP-79): its sections are the site's panels, and the theme's admin.css styles them.
 */
final class Home {

	const SLUG = 'dispatch';

	/** The old Agent keys page's slug, kept as an address that leads here. */
	const OLD_KEYS_SLUG = 'dispatch-keys';

	/** The admin-post.php action that sends an installer. */
	const DOWNLOAD_ACTION = 'dispatch_installer';

	/** The admin-post.php action that sends an installer through a short-lived link, with no login (DSP-81). */
	const LINK_ACTION = 'dispatch_setup_script';

	/** How long a setup link works. */
	const LINK_MINUTES = 30;

	/** The installers a setup link can fetch: the ones run from a pasted line. */
	const LINKED = array( 'linux' );

	/** The tags a translated sentence may carry, for wp_kses: bold, code and links. */
	const INLINE = array( 'a' => array( 'href' => true ), 'b' => array(), 'strong' => array(), 'code' => array() );

	public static function hook(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 9 );
		// Logged in only: there is no admin_post_nopriv_ handler, so a visitor gets nothing.
		add_action( 'admin_post_' . self::DOWNLOAD_ACTION, array( self::class, 'send_installer' ) );
		// A setup link works without a login (a terminal has none): its signature and time are the permission.
		add_action( 'admin_post_nopriv_' . self::LINK_ACTION, array( self::class, 'send_linked' ) );
		add_action( 'admin_post_' . self::LINK_ACTION, array( self::class, 'send_linked' ) );
	}

	/** The home's address. */
	public static function url(): string {
		return admin_url( 'admin.php?page=' . self::SLUG );
	}

	/** Where a platform's installer is downloaded from. */
	public static function download_url( string $platform ): string {
		return admin_url( 'admin-post.php?action=' . self::DOWNLOAD_ACTION . '&platform=' . rawurlencode( $platform ) );
	}

	/**
	 * A link that fetches $platform's installer without a login, for LINK_MINUTES from $now: what the pasted line
	 * runs. Only for someone logged in with a Dispatch role (the home page shows it to them).
	 */
	public static function setup_link( string $platform, ?int $now = null ): string {
		if ( ! in_array( $platform, self::LINKED, true ) ) {
			throw new Error( 'invalid', __( 'Only the Linux installer has a line to paste.', 'dispatch' ), 400 );
		}
		$until = ( $now ?? time() ) + self::LINK_MINUTES * 60;
		return admin_url( 'admin-post.php?action=' . self::LINK_ACTION . '&platform=' . $platform . '&until=' . $until . '&sig=' . self::link_signature( $platform, $until ) );
	}

	/** The line to paste into a terminal: fetch the installer through a setup link into ~/.config/dispatch, run it. */
	public static function setup_line( string $platform, ?int $now = null ): string {
		return "curl -fsSL --create-dirs -o ~/.config/dispatch/setup.sh '" . self::setup_link( $platform, $now ) . "' && sh ~/.config/dispatch/setup.sh";
	}

	private static function link_signature( string $platform, int $until ): string {
		return hash_hmac( 'sha256', self::LINK_ACTION . "|$platform|$until", wp_salt( 'auth' ) );
	}

	/**
	 * The installer a setup link fetches: ['filename', 'headers', 'body']. Refused unless Dispatch made the link and
	 * it hasn't run out.
	 */
	public static function linked_installer( string $platform, string $until, string $sig, ?int $now = null ): array {
		/* translators: %s: the address of the person's Dispatch home */
		$again = sprintf( __( 'Copy the line again from your Dispatch home: %s', 'dispatch' ), self::url() );
		if ( ! in_array( $platform, self::LINKED, true ) || ! ctype_digit( $until ) || ! hash_equals( self::link_signature( $platform, (int) $until ), $sig ) ) {
			throw new Error( 'forbidden', __( "That isn't a setup link Dispatch made.", 'dispatch' ) . ' ' . $again, 403 );
		}
		if ( (int) $until < ( $now ?? time() ) ) {
			/* translators: %d: how many minutes a setup link works for */
			throw new Error( 'forbidden', sprintf( __( 'That setup link has run out (each works for %d minutes).', 'dispatch' ), self::LINK_MINUTES ) . ' ' . $again, 403 );
		}
		return Installer::download( $platform );
	}

	/** admin-post.php?action=dispatch_setup_script&platform=linux&until=…&sig=…: sends the file, or why not as text. */
	public static function send_linked(): void {
		$get = fn( string $k ) => isset( $_GET[ $k ] ) ? (string) wp_unslash( $_GET[ $k ] ) : ''; // phpcs:ignore WordPress.Security
		try {
			$file = self::linked_installer( sanitize_key( $get( 'platform' ) ), $get( 'until' ), $get( 'sig' ) );
		} catch ( Error $e ) {
			status_header( $e->status );
			nocache_headers();
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo $e->getMessage() . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- plain text
			exit;
		}
		foreach ( $file['headers'] as $name => $value ) {
			header( "$name: $value" );
		}
		echo $file['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- a file, not a page
		exit;
	}

	public static function menu(): void {
		// 'read': everyone who can log in has a home, even before they have a Dispatch role (it says so).
		add_menu_page( __( 'Your Dispatch home', 'dispatch' ), 'Dispatch', 'read', self::SLUG, array( self::class, 'render' ), 'dashicons-clipboard', 2 );
		add_submenu_page( self::SLUG, __( 'Your Dispatch home', 'dispatch' ), __( 'Home', 'dispatch' ), 'read', self::SLUG, array( self::class, 'render' ) );
		// The old Agent keys page: still an address (old links, the first Windows installer), leading here. A page with
		// no parent: registered, so WordPress opens it, but in no menu.
		$old = add_submenu_page( '', __( 'Your Dispatch home', 'dispatch' ), __( 'Agent keys', 'dispatch' ), 'read', self::OLD_KEYS_SLUG, '__return_null' );
		if ( $old ) {
			add_action( "load-$old", array( self::class, 'to_home' ) );
		}
	}

	public static function to_home(): void {
		wp_safe_redirect( self::url() . '#computers' );
		exit;
	}

	/**
	 * The installer for $platform, for the person logged in: ['filename', 'headers', 'body']. Refused without a
	 * Dispatch role. Separate from send_installer() so the tests can call it.
	 */
	public static function installer( string $platform ): array {
		if ( ! is_user_logged_in() ) {
			throw new Error( 'unauthorized', __( 'Log in to Dispatch first.', 'dispatch' ), 401 );
		}
		if ( ! current_user_can( Roles::READ ) ) {
			throw new Error( 'forbidden', __( "Your account doesn't have a Dispatch role yet. Ask the person who runs your Dispatch to make you a Dispatch user.", 'dispatch' ), 403 );
		}
		return Installer::download( $platform );
	}

	/** admin-post.php?action=dispatch_installer&platform=windows: sends the file. */
	public static function send_installer(): void {
		$platform = isset( $_GET['platform'] ) ? sanitize_key( wp_unslash( (string) $_GET['platform'] ) ) : '';
		try {
			$file = self::installer( $platform );
		} catch ( Error $e ) {
			wp_die( esc_html( $e->getMessage() ), 'Dispatch', array( 'response' => (int) $e->status, 'back_link' => true ) );
		}
		foreach ( $file['headers'] as $name => $value ) {
			header( "$name: $value" );
		}
		echo $file['body']; // phpcs:ignore WordPress.Security.EscapeOutput -- a file, not a page
		exit;
	}

	/**
	 * Handles a Create key, a Rename or a Revoke, if one was posted. Returns [notice, new key or null]. The new key exists only
	 * in what this returns, so it is shown on the page that answers the POST and nowhere else.
	 */
	public static function handle( array $post ): array {
		$action = $post['dispatch_action'] ?? '';
		if ( '' === $action ) {
			return array( null, null );
		}
		if ( ! current_user_can( Roles::WRITE ) ) {
			return array( array( 'error', __( "Your account can't make keys. Ask the person who runs your Dispatch to make you a Dispatch user.", 'dispatch' ) ), null );
		}
		if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', 'dispatch_keys' ) ) {
			return array( array( 'error', __( 'This page was open too long; reload it and try again.', 'dispatch' ) ), null );
		}
		try {
			if ( 'generate' === $action ) {
				$made = AgentKeys::generate( get_current_user_id(), wp_unslash( (string) ( $post['name'] ?? '' ) ) );
				/* translators: %s: the key's name */
				return array( array( 'success', sprintf( __( 'Made the key for "%s". Copy it now: it won\'t be shown again.', 'dispatch' ), $made['name'] ) ), $made );
			}
			if ( 'rename' === $action ) {
				$name = AgentKeys::rename( get_current_user_id(), (string) ( $post['uuid'] ?? '' ), wp_unslash( (string) ( $post['name'] ?? '' ) ) );
				/* translators: %s: the key's new name */
				return array( array( 'success', sprintf( __( 'Renamed the key to "%s". Its agents go by that name from their next call.', 'dispatch' ), $name ) ), null );
			}
			if ( 'invite' === $action ) { // DSP-34
				$inv = \Dispatch\Service\Invites::invite( \Dispatch\Actor::current(), wp_unslash( (string) ( $post['email'] ?? '' ) ), wp_unslash( (string) ( $post['person'] ?? '' ) ) );
				return array( array( 'success', $inv['again']
					/* translators: %s: the person's name */
					? sprintf( __( 'A new link for %s: the earlier one no longer works.', 'dispatch' ), $inv['name'] )
					/* translators: %s: the person's name */
					: sprintf( __( '%s has a Dispatch user account now. Send them the link below.', 'dispatch' ), $inv['name'] ) ), array( 'invite' => $inv ) );
			}
			if ( 'revoke' === $action ) {
				AgentKeys::revoke( get_current_user_id(), (string) ( $post['uuid'] ?? '' ) );
				return array( array( 'success', __( 'Revoked. Agents using that key are refused from their next call.', 'dispatch' ) ), null );
			}
		} catch ( Error $e ) {
			return array( array( 'error', $e->getMessage() ), null );
		}
		return array( array( 'error', __( 'Unknown action.', 'dispatch' ) ), null );
	}

	public static function render(): void {
		if ( ! current_user_can( Roles::READ ) ) {
			?>
			<div class="wrap dispatch-home">
				<h1><?php esc_html_e( 'Your Dispatch home', 'dispatch' ); ?></h1>
				<p><?php esc_html_e( 'Your account doesn\'t have a Dispatch role yet. Ask the person who runs your Dispatch to make you a Dispatch user.', 'dispatch' ); ?></p>
				<p><a href="<?php echo esc_url( admin_url( 'profile.php' ) ); ?>"><?php esc_html_e( 'Change your password', 'dispatch' ); ?></a></p>
			</div>
			<?php
			return;
		}
		[ $notice, $made ] = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? self::handle( $_POST ) : array( null, null );
		$user = wp_get_current_user();
		?>
		<div class="wrap dispatch-home">
			<h1><?php esc_html_e( 'Your Dispatch home', 'dispatch' ); ?></h1>
			<p class="dispatch-lead"><?php /* translators: %s: the person's name */ echo esc_html( sprintf( __( 'Hello, %s. Set up each computer your AI agents work on: download the installer, make a key for the computer, and paste the key in when the installer asks.', 'dispatch' ), $user->display_name ) ); ?></p>
			<p class="dispatch-links">
				<a class="button button-primary" href="<?php echo esc_url( home_url( '/' ) ); ?>"><?php esc_html_e( 'Your projects', 'dispatch' ); ?></a>
				<a class="button" href="<?php echo esc_url( home_url( '/guide/' ) ); ?>"><?php esc_html_e( 'The guide', 'dispatch' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Alerts::SLUG ) ); ?>"><?php esc_html_e( 'Email alerts', 'dispatch' ); ?></a>
				<a class="button" href="<?php echo esc_url( admin_url( 'profile.php' ) ); ?>"><?php esc_html_e( 'Change your password', 'dispatch' ); ?></a>
			</p>
			<?php self::render_behind(); ?>
			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?>"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>
			<?php self::render_invite( $made['invite'] ?? null ); ?>
			<?php self::render_download(); ?>
			<?php self::render_computers( $made ); ?>
			<?php self::render_by_hand(); ?>
		</div>
		<?php
	}

	/**
	 * A new version is ready (DSP-122): only when one of the person's computers is behind and can't update itself (a
	 * hook from before self-updating, or an update that failed), naming each by its key. Up-to-date hooks update
	 * themselves and never bring it up.
	 */
	private static function render_behind(): void {
		$names = Client::behind( get_current_user_id() );
		if ( ! $names ) {
			return;
		}
		$last = array_pop( $names );
		/* translators: 1: names or keys, 2: the last one */
		$list = $names ? sprintf( __( '%1$s and %2$s', 'dispatch' ), implode( ', ', $names ), $last ) : $last;
		?>
		<div class="notice notice-warning dispatch-behind">
			<p><strong><?php esc_html_e( 'A new version is ready.', 'dispatch' ); ?></strong> <?php
				echo wp_kses( sprintf( $names
					/* translators: %s: the computers' names */
					? __( '%s run an older Dispatch that can\'t update itself: <a href="#download">download the installer</a> and run it there once. After that it keeps itself up to date.', 'dispatch' )
					/* translators: %s: the computer's name */
					: __( '%s runs an older Dispatch that can\'t update itself: <a href="#download">download the installer</a> and run it there once. After that it keeps itself up to date.', 'dispatch' ), esc_html( $list ) ), self::INLINE );
			?></p>
		</div>
		<?php
	}

	/**
	 * Invite someone (DSP-34), for the owner: their email and name make them a Dispatch user account. The link to set
	 * their password is shown once, here, for the owner to send them, while the server's mail doesn't reach people
	 * (DSP-35).
	 */
	private static function render_invite( ?array $made ): void {
		if ( ! current_user_can( Roles::MANAGE ) ) {
			return;
		}
		?>
		<section class="panel dispatch-invite" id="invite">
			<h2><?php esc_html_e( 'Invite someone', 'dispatch' ); ?></h2>
			<?php if ( $made ) : ?>
				<p><?php
					/* translators: 1: the person's name, 2: their email, 3: their user name */
					echo wp_kses( sprintf( __( '<strong>Send %1$s this link</strong> (%2$s, user name %3$s). It lets them set their password and works for a day. It is shown only now: inviting them again makes a new one. Dispatch doesn\'t email it yet.', 'dispatch' ), esc_html( $made['name'] ), esc_html( $made['email'] ), esc_html( $made['user'] ) ), self::INLINE );
				?></p>
				<p class="dispatch-keybox">
					<input type="text" readonly id="dispatch-invite-link" value="<?php echo esc_attr( $made['link'] ); ?>" onclick="this.select()" aria-label="<?php esc_attr_e( 'Their link', 'dispatch' ); ?>">
				</p>
			<?php endif; ?>
			<p><?php esc_html_e( 'They get a Dispatch user account: they see the shared projects and the ones they are added to, and make their own.', 'dispatch' ); ?></p>
			<form method="post">
				<?php wp_nonce_field( 'dispatch_keys' ); ?>
				<input type="hidden" name="dispatch_action" value="invite">
				<label><?php esc_html_e( 'Their email', 'dispatch' ); ?> <input type="email" name="email" required></label>
				<label><?php esc_html_e( 'Their name', 'dispatch' ); ?> <input type="text" name="person" required maxlength="100" placeholder="<?php esc_attr_e( 'As others will see it', 'dispatch' ); ?>"></label>
				<button type="submit" class="button"><?php esc_html_e( 'Invite', 'dispatch' ); ?></button>
			</form>
		</section>
		<?php
	}

	/**
	 * The key just made, shown this once, with Copy: right under the form that made it, scrolled into view with Copy
	 * focused, so no one scrolls looking for it.
	 */
	private static function render_new_key( ?array $made ): void {
		if ( ! $made || ! isset( $made['key'] ) ) {
			return;
		}
		?>
		<section class="panel dispatch-newkey" id="new-key">
			<h2><?php /* translators: %s: the key's name */ echo esc_html( sprintf( __( 'The key for "%s"', 'dispatch' ), $made['name'] ) ); ?></h2>
			<p><strong><?php esc_html_e( 'Paste this into the installer when it asks.', 'dispatch' ); ?></strong> <?php esc_html_e( 'It is shown only now: once you leave this page it can\'t be shown again (you can always make another).', 'dispatch' ); ?></p>
			<p class="dispatch-keybox">
				<input type="text" readonly id="dispatch-new-key" value="<?php echo esc_attr( $made['key'] ); ?>" onclick="this.select()" aria-label="<?php esc_attr_e( 'Your new key', 'dispatch' ); ?>">
				<button type="button" class="button button-primary" id="dispatch-copy" onclick="dispatchCopyKey(this)"><?php esc_html_e( 'Copy', 'dispatch' ); ?></button>
			</p>
			<p class="description" id="dispatch-copy-help"><?php esc_html_e( 'Copy puts the key on your clipboard; then go to the installer\'s window and paste it (Ctrl+V on Windows, Command+V on a Mac).', 'dispatch' ); ?></p>
			<script>
			function dispatchCopyKey(button) {
				var field = document.getElementById('dispatch-new-key');
				var done = function () { button.textContent = <?php echo wp_json_encode( __( 'Copied', 'dispatch' ) ); ?>; };
				var byHand = function () {
					field.focus();
					field.select();
					try {
						if (document.execCommand('copy')) { done(); return; }
					} catch (e) {}
					button.textContent = <?php echo wp_json_encode( __( 'Selected: press Ctrl+C (Command+C on a Mac)', 'dispatch' ) ); ?>;
				};
				if (navigator.clipboard && window.isSecureContext) {
					navigator.clipboard.writeText(field.value).then(done, byHand);
				} else {
					byHand();
				}
			}
			(function () {
				var copy = document.getElementById('dispatch-copy');
				document.getElementById('new-key').scrollIntoView({ block: 'center' });
				copy.focus({ preventScroll: true });
			})();
			</script>
		</section>
		<?php
	}

	/** Download the installer: this computer's system first, the others beside it, and how to run each. */
	private static function render_download(): void {
		$ua       = (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' );
		$mine     = Installer::platform_from_agent( $ua );
		$on_phone = (bool) preg_match( '/iPhone|iPad|iPod|Android|Mobile/i', $ua );
		// Each system's download: the built installer, or what works without one on this server (DSP-214).
		$offer = array();
		foreach ( array( 'windows', 'mac', 'linux' ) as $system ) {
			$offer[ $system ] = Installer::offered( $system );
		}
		?>
		<section class="panel" id="download">
			<h2><?php esc_html_e( '1. Download the installer', 'dispatch' ); ?></h2>
			<p><?php esc_html_e( 'One file connects Claude Code on a computer to Dispatch. It\'s the same file for everyone and holds no key: it asks for the computer\'s key (step 2) when it runs.', 'dispatch' ); ?></p>
			<?php if ( $on_phone ) : ?>
				<p><em><?php esc_html_e( 'You seem to be on a phone or tablet. Open this page on the computer you want to set up: the installer runs there, not here.', 'dispatch' ); ?></em></p>
			<?php endif; ?>
			<p>
				<?php if ( $mine ) : ?>
					<a class="button button-primary button-hero" href="<?php echo esc_url( self::download_url( $offer[ $mine ] ) ); ?>"><?php /* translators: %s: a system, like Windows */ echo esc_html( sprintf( __( 'Download for %s', 'dispatch' ), Installer::PLATFORMS[ $mine ]['label'] ) ); ?></a>
				<?php endif; ?>
				<span class="<?php echo $mine ? 'dispatch-other' : ''; ?>">
					<?php echo esc_html( $mine ? __( 'For another system:', 'dispatch' ) : __( 'Download for:', 'dispatch' ) ); ?>
					<?php
					$others = array();
					foreach ( $offer as $slug => $file ) {
						if ( $slug !== $mine ) {
							$others[] = '<a href="' . esc_url( self::download_url( $file ) ) . '">' . esc_html( Installer::PLATFORMS[ $slug ]['label'] ) . '</a>';
						}
					}
					echo implode( ' · ', $others ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
					?>
				</span>
			</p>
			<details<?php echo 'windows' === $mine ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Running it on Windows', 'dispatch' ); ?></summary>
				<ol>
					<?php
					// Each step is one sentence to translate; names on the screen and file names go in as they are.
					$step = fn( string $html ) => '<li>' . wp_kses( $html, self::INLINE ) . '</li>';
					/* translators: %s: the keys that paste, like Ctrl+V */
					$copy = __( 'When it asks for your key, make one below (step 2), press <b>Copy</b>, and paste it into the box (%s).', 'dispatch' );
					$again = __( 'Quit Claude Code or the Claude app if it\'s open, and open it again. Then say hello, in Claude Code or the Claude app\'s Code tab.', 'dispatch' );
					$wizard = 'windows' === $offer['windows']; // else the plain script, which runs the same steps in a PowerShell window
					/* translators: %s: the installer's file name */
					echo $step( sprintf( __( 'Open your Downloads folder and double-click <b>%s</b>.', 'dispatch' ), Installer::filename( $offer['windows'] ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					echo $step( __( 'If a blue box says "Windows protected your PC", click <b>More info</b>, then <b>Run anyway</b>. It doesn\'t ask for an administrator.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					echo $step( sprintf( $copy, 'Ctrl+V' ) . ' ' . __( 'It checks the key with Dispatch before going on.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					echo $step( __( 'If Python is missing, it asks whether to install it. Then it shows each step as it goes, and ends with <b>Ready</b> or what\'s wrong.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					echo $step( esc_html( $again ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					if ( $wizard ) {
						echo $step( __( 'To repair the setup later, open the Start menu and choose <b>Repair Dispatch setup</b>. To take it off, use Settings &gt; Apps &gt; <b>Dispatch for Claude Code</b> &gt; Uninstall.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					} else {
						/* translators: 1: the script's file name, 2: the command that takes the setup off */
						echo $step( sprintf( __( 'To repair the setup later, double-click <b>%1$s</b> again. To take it off, run %2$s from a command prompt.', 'dispatch' ), 'dispatch-setup.cmd', '<code>dispatch-setup.cmd remove</code>' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					}
					?>
				</ol>
			</details>
			<details<?php echo 'mac' === $mine ? ' open' : ''; ?>>
				<summary><?php esc_html_e( 'Running it on a Mac', 'dispatch' ); ?></summary>
				<ol>
					<?php
					if ( 'mac' === $offer['mac'] ) {
						/* translators: 1: the zipped file's name, 2: the app's name */
						echo $step( sprintf( __( 'Open your Downloads folder. Double-click <b>%1$s</b> if it\'s still zipped, then double-click <b>%2$s</b>. If your Mac asks whether to open an app downloaded from the internet, click <b>Open</b>: it\'s signed and checked by Apple.', 'dispatch' ), 'dispatch-setup.zip', 'Dispatch Setup' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						echo $step( sprintf( $copy, 'Command+V' ) . ' ' . __( 'It stays hidden, and it\'s checked with Dispatch before going on.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						echo $step( __( 'If Python 3 is missing, it offers Apple\'s developer tools, which include it. It ends with <b>Ready</b> or what\'s wrong.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						echo $step( esc_html( $again ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						/* translators: %s: the app's name */
						echo $step( sprintf( __( 'To repair the setup later or take it off, open <b>%s</b> again.', 'dispatch' ), 'Dispatch Setup' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					} else { // no signed app on this server: the shell script, run in Terminal
						$run = 'sh ~/Downloads/' . Installer::filename( 'linux' );
						echo $step( __( 'Open <b>Terminal</b>: press Command+Space, type Terminal, and press Return.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						/* translators: %s: the command that runs the downloaded script */
						echo $step( sprintf( __( 'Type %s and press Return.', 'dispatch' ), '<code>' . esc_html( $run ) . '</code>' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						echo $step( sprintf( $copy, 'Command+V' ) . ' ' . __( 'It stays hidden, and it\'s checked with Dispatch before going on.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						echo $step( __( 'If Python 3 is missing, it says how to get Apple\'s developer tools, which include it. It ends with <b>Ready</b> or what\'s wrong.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						echo $step( esc_html( $again ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
						/* translators: %s: the command that runs the script again */
						echo $step( sprintf( __( 'To repair the setup later, run %s again.', 'dispatch' ), '<code>sh ~/.config/dispatch/setup.sh</code>' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					}
					?>
				</ol>
			</details>
			<details<?php echo 'linux' === $mine ? ' open' : ''; ?> id="linux">
				<summary><?php esc_html_e( 'Running it on Linux', 'dispatch' ); ?></summary>
				<p><?php /* translators: %d: how many minutes the line works for */ echo esc_html( sprintf( __( 'Paste this line into a terminal and press Enter (it works for %d minutes; reload this page for a new one):', 'dispatch' ), self::LINK_MINUTES ) ); ?></p>
				<p class="dispatch-keybox">
					<input type="text" readonly id="dispatch-setup-line" value="<?php echo esc_attr( self::setup_line( 'linux' ) ); ?>" onclick="this.select()" aria-label="<?php esc_attr_e( 'The line to paste into a terminal', 'dispatch' ); ?>">
					<button type="button" class="button button-primary" onclick="dispatchCopyLine(this)"><?php esc_html_e( 'Copy', 'dispatch' ); ?></button>
				</p>
				<script>
				function dispatchCopyLine(button) {
					var field = document.getElementById('dispatch-setup-line');
					var done = function () { button.textContent = <?php echo wp_json_encode( __( 'Copied', 'dispatch' ) ); ?>; };
					var byHand = function () {
						field.focus();
						field.select();
						try {
							if (document.execCommand('copy')) { done(); return; }
						} catch (e) {}
						button.textContent = <?php echo wp_json_encode( __( 'Selected: press Ctrl+C', 'dispatch' ) ); ?>;
					};
					if (navigator.clipboard && window.isSecureContext) {
						navigator.clipboard.writeText(field.value).then(done, byHand);
					} else {
						byHand();
					}
				}
				</script>
				<ol>
					<li><?php esc_html_e( 'In most terminals, Ctrl+Shift+V pastes.', 'dispatch' ); ?></li>
					<?php
					echo $step( __( 'When it asks for your key, make one below (step 2), press <b>Copy</b>, and paste it in. It stays hidden.', 'dispatch' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					/* translators: 1: the command that repairs it, 2: the command that takes it off */
					echo $step( sprintf( __( 'To repair the setup later, run %1$s; to take it off, %2$s.', 'dispatch' ), '<code>sh ~/.config/dispatch/setup.sh</code>', '<code>sh ~/.config/dispatch/setup.sh --remove</code>' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					/* translators: %s: the command */
					echo $step( sprintf( __( 'Or download the file with the Linux link above and run %s.', 'dispatch' ), '<code>sh ~/Downloads/dispatch-setup.sh</code>' ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- wp_kses in $step
					?>
				</ol>
			</details>
			<?php $lines = \Dispatch\Client::setup_lines(); ?>
			<details id="terminal">
				<summary><?php esc_html_e( 'From a terminal, asking nothing (for an agent)', 'dispatch' ); ?></summary>
				<p><?php
					/* translators: %s: the environment variable's name */
					echo wp_kses( sprintf( __( 'An agent with your key in %1$s can install or repair everything with one line, with no window to click through. It keeps the key the computer already has while Dispatch takes it, else uses %1$s, checked first; with neither it stops and changes nothing. The key is never printed or put on a command line. The skill and the token tracker then keep themselves up to date.', 'dispatch' ), '<code>DISPATCH_KEY</code>' ), self::INLINE );
				?></p>
				<p><?php esc_html_e( 'Mac or Linux:', 'dispatch' ); ?></p>
				<pre class="dispatch-line"><?php echo esc_html( $lines['sh'] ); ?></pre>
				<p><?php esc_html_e( 'Windows, in PowerShell:', 'dispatch' ); ?></p>
				<pre class="dispatch-line"><?php echo esc_html( $lines['powershell'] ); ?></pre>
				<?php if ( 'windows' === $offer['windows'] ) : // only when this server has the installer to send ?>
				<p><?php
					/* translators: 1: the switch, 2: the whole command */
					echo wp_kses( sprintf( __( 'The Windows installer asks nothing with %1$s: %2$s. Each ends with exit code 0 when Dispatch is set up; then restart Claude Code.', 'dispatch' ), '<code>/S</code>', '<code>dispatch-setup.exe /S /LOG=%TEMP%\\dispatch-setup.log</code>' ), self::INLINE );
				?></p>
				<?php endif; ?>
			</details>
			<p class="description"><?php esc_html_e( 'The installer does the whole setup: it saves your key, connects Claude Code to Dispatch, and installs the Dispatch skill and the token tracker.', 'dispatch' ); ?></p>
		</section>
		<?php
	}

	/** Make a key for a computer, and the keys made so far. */
	private static function render_computers( ?array $made = null ): void {
		$keys = AgentKeys::list( get_current_user_id() );
		?>
		<section class="panel" id="computers">
			<h2><?php esc_html_e( '2. Make a key for the computer', 'dispatch' ); ?></h2>
			<?php if ( ! current_user_can( Roles::WRITE ) ) : ?>
				<p><?php esc_html_e( 'Your account can\'t make keys. Ask the person who runs your Dispatch to make you a Dispatch user.', 'dispatch' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Each computer gets its own key, named after it ("Sarah\'s laptop"), so you can revoke one without the others. Your agents on that computer go by its name in Dispatch.', 'dispatch' ); ?></p>
				<form method="post" action="<?php echo esc_url( self::url() ); ?>#new-key">
					<?php wp_nonce_field( 'dispatch_keys' ); ?>
					<input type="hidden" name="dispatch_action" value="generate">
					<label for="dispatch-key-name"><?php esc_html_e( 'Name this computer', 'dispatch' ); ?></label><br>
					<input type="text" name="name" id="dispatch-key-name" class="regular-text" placeholder="<?php esc_attr_e( 'Sarah\'s laptop', 'dispatch' ); ?>" required maxlength="100">
					<?php submit_button( __( 'Create key', 'dispatch' ), 'primary', 'submit', false ); ?>
				</form>
				<?php self::render_new_key( $made ); ?>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Your computers', 'dispatch' ); ?></h2>
			<?php if ( ! $keys ) : ?>
				<p><?php esc_html_e( 'None yet.', 'dispatch' ); ?></p>
			<?php else : ?>
				<p><?php esc_html_e( 'Renaming a computer\'s key changes the name its agents go by from then on (those that don\'t give their own). The stories\' history keeps the name they had then.', 'dispatch' ); ?></p>
				<table class="widefat striped dispatch-keys">
					<thead><tr><th><?php esc_html_e( 'Computer', 'dispatch' ); ?></th><th><?php esc_html_e( 'Made', 'dispatch' ); ?></th><th><?php esc_html_e( 'Last used', 'dispatch' ); ?></th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $keys as $k ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $k['name'] ); ?></strong></td>
							<td><?php echo esc_html( Time::short( gmdate( 'Y-m-d H:i:s', $k['created'] ) ) ); ?></td>
							<td><?php /* translators: %s: when */ echo esc_html( $k['last_used'] ? sprintf( __( 'Last used %s', 'dispatch' ), Time::short( gmdate( 'Y-m-d H:i:s', $k['last_used'] ) ) ) : __( 'Never used', 'dispatch' ) ); ?></td>
							<td>
								<form method="post" action="<?php echo esc_url( self::url() ); ?>#computers" class="dispatch-rename">
									<?php wp_nonce_field( 'dispatch_keys' ); ?>
									<input type="hidden" name="dispatch_action" value="rename">
									<input type="hidden" name="uuid" value="<?php echo esc_attr( $k['uuid'] ); ?>">
									<label class="screen-reader-text" for="dispatch-rename-<?php echo esc_attr( $k['uuid'] ); ?>"><?php /* translators: %s: the key's name */ echo esc_html( sprintf( __( 'New name for %s', 'dispatch' ), $k['name'] ) ); ?></label>
									<input type="text" name="name" id="dispatch-rename-<?php echo esc_attr( $k['uuid'] ); ?>" value="<?php echo esc_attr( $k['name'] ); ?>" required maxlength="100">
									<?php submit_button( __( 'Rename', 'dispatch' ), 'small', 'submit', false ); ?>
								</form>
								<form method="post" action="<?php echo esc_url( self::url() ); ?>#computers" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( sprintf( /* translators: %s: the key's name */ __( 'Revoke the key for %s? Every agent using it is cut off.', 'dispatch' ), $k['name'] ) ) ); ?>)">
									<?php wp_nonce_field( 'dispatch_keys' ); ?>
									<input type="hidden" name="dispatch_action" value="revoke">
									<input type="hidden" name="uuid" value="<?php echo esc_attr( $k['uuid'] ); ?>">
									<?php submit_button( __( 'Revoke', 'dispatch' ), 'delete small', 'submit', false ); ?>
								</form>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}

	/** For someone setting a computer up without the installer: where the key goes and the server's settings. */
	private static function render_by_hand(): void {
		?>
		<details class="dispatch-byhand">
			<summary><?php esc_html_e( 'Setting a computer up by hand, without the installer', 'dispatch' ); ?></summary>
			<p><?php esc_html_e( 'Make a key above, then save it on the computer in a private file outside every repo:', 'dispatch' ); ?></p>
			<pre><?php
				/* translators: %s: the command that pastes on Linux */
				echo esc_html( sprintf( __( 'Mac or Linux (Terminal, with the key copied; on Linux, paste it with: %s):', 'dispatch' ), 'cat > ~/.config/dispatch/key' ) ) . "\n";
				echo esc_html( "  (umask 077; mkdir -p ~/.config/dispatch && pbpaste > ~/.config/dispatch/key) && printf '' | pbcopy\n" );
				echo '  ' . esc_html__( 'and in ~/.zshrc or ~/.profile:', 'dispatch' ) . esc_html( '  export DISPATCH_KEY="$(cat ~/.config/dispatch/key 2>/dev/null)"' ) . "\n\n";
				echo esc_html__( 'Windows (PowerShell, with the key copied):', 'dispatch' ) . "\n";
				echo esc_html( "  [Environment]::SetEnvironmentVariable('DISPATCH_KEY', (Get-Clipboard), 'User'); Set-Clipboard -Value ' '" );
			?></pre>
			<p><?php esc_html_e( 'Then add the server to Claude Code once per user (user scope), not in a repo. It holds no key: the key and the agent name come from the environment. It is named dsp, because the Claude app reserves "dispatch".', 'dispatch' ); ?></p>
			<pre><?php echo esc_html( "claude mcp add --scope user --transport http dsp '" . rest_url( 'mcp/dispatch' ) . "' \\\n  --header 'Authorization: Basic \${DISPATCH_KEY}' --header 'X-Dispatch-Agent: \${DISPATCH_AGENT:-}'" ); ?></pre>
			<p id="plain-script"><?php
				// The translation is checked first, then the escaped link goes in, so wp_kses leaves its address as esc_url made it.
				/* translators: 1: the script's link, 2: the command that checks, 3: the command that removes */
				echo sprintf( wp_kses( __( '<b>Windows, the plain script:</b> %1$s does what the installer does, in a PowerShell window that asks its questions there. Double-click it; run it again to repair or remove the setup. From a command prompt, %2$s says what it would do and changes nothing, and %3$s takes it off.', 'dispatch' ), self::INLINE ),
					'<a href="' . esc_url( self::download_url( 'windows-script' ) ) . '">dispatch-setup.cmd</a>', '<code>dispatch-setup.cmd check</code>', '<code>dispatch-setup.cmd remove</code>' ); // phpcs:ignore WordPress.Security.EscapeOutput -- the translation through wp_kses, the rest escaped here
			?></p>
			<p><?php
				/* translators: 1: the plain command, 2: the command with a name */
				echo wp_kses( sprintf( __( 'A session started with plain %1$s goes by the key\'s name. To run several agents at once on one computer, start each with its own name: %2$s.', 'dispatch' ), '<code>claude</code>', '<code>DISPATCH_AGENT="app dev 1" claude</code>' ), self::INLINE );
			?></p>
		</details>
		<?php
	}
}
