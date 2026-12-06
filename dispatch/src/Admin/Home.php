<?php
namespace Dispatch\Admin;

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
			throw new Error( 'invalid', 'Only the Linux installer has a line to paste.', 400 );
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
		$again = 'Copy the line again from your Dispatch home: ' . self::url();
		if ( ! in_array( $platform, self::LINKED, true ) || ! ctype_digit( $until ) || ! hash_equals( self::link_signature( $platform, (int) $until ), $sig ) ) {
			throw new Error( 'forbidden', "That isn't a setup link Dispatch made. $again", 403 );
		}
		if ( (int) $until < ( $now ?? time() ) ) {
			throw new Error( 'forbidden', 'That setup link has run out (each works for ' . self::LINK_MINUTES . " minutes). $again", 403 );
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
		add_menu_page( 'Your Dispatch home', 'Dispatch', 'read', self::SLUG, array( self::class, 'render' ), 'dashicons-clipboard', 2 );
		add_submenu_page( self::SLUG, 'Your Dispatch home', 'Home', 'read', self::SLUG, array( self::class, 'render' ) );
		// The old Agent keys page: still an address (old links, the first Windows installer), leading here. A page with
		// no parent: registered, so WordPress opens it, but in no menu.
		$old = add_submenu_page( '', 'Your Dispatch home', 'Agent keys', 'read', self::OLD_KEYS_SLUG, '__return_null' );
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
			throw new Error( 'unauthorized', 'Log in to Dispatch first.', 401 );
		}
		if ( ! current_user_can( Roles::READ ) ) {
			throw new Error( 'forbidden', "Your account doesn't have a Dispatch role yet. Ask the person who runs your Dispatch to make you a Dispatch user.", 403 );
		}
		return Installer::download( $platform );
	}

	/** admin-post.php?action=dispatch_installer&platform=windows: sends the file. */
	public static function send_installer(): void {
		$platform = isset( $_GET['platform'] ) ? sanitize_key( wp_unslash( (string) $_GET['platform'] ) ) : '';
		try {
			$file = self::installer( $platform );
		} catch ( Error $e ) {
			wp_die( esc_html( $e->getMessage() ), 'Dispatch', array( 'response' => $e->status, 'back_link' => true ) );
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
			return array( array( 'error', "Your account can't make keys. Ask the person who runs your Dispatch to make you a Dispatch user." ), null );
		}
		if ( ! wp_verify_nonce( $post['_wpnonce'] ?? '', 'dispatch_keys' ) ) {
			return array( array( 'error', 'This page was open too long; reload it and try again.' ), null );
		}
		try {
			if ( 'generate' === $action ) {
				$made = AgentKeys::generate( get_current_user_id(), wp_unslash( (string) ( $post['name'] ?? '' ) ) );
				return array( array( 'success', "Made the key for \"{$made['name']}\". Copy it now: it won't be shown again." ), $made );
			}
			if ( 'rename' === $action ) {
				$name = AgentKeys::rename( get_current_user_id(), (string) ( $post['uuid'] ?? '' ), wp_unslash( (string) ( $post['name'] ?? '' ) ) );
				return array( array( 'success', "Renamed the key to \"$name\". Its agents go by that name from their next call." ), null );
			}
			if ( 'invite' === $action ) { // DSP-34
				$inv = \Dispatch\Service\Invites::invite( \Dispatch\Actor::current(), wp_unslash( (string) ( $post['email'] ?? '' ) ), wp_unslash( (string) ( $post['person'] ?? '' ) ) );
				return array( array( 'success', $inv['again'] ? "A new link for {$inv['name']}: the earlier one no longer works." : "{$inv['name']} has a Dispatch user account now. Send them the link below." ), array( 'invite' => $inv ) );
			}
			if ( 'revoke' === $action ) {
				AgentKeys::revoke( get_current_user_id(), (string) ( $post['uuid'] ?? '' ) );
				return array( array( 'success', 'Revoked. Agents using that key are refused from their next call.' ), null );
			}
		} catch ( Error $e ) {
			return array( array( 'error', $e->getMessage() ), null );
		}
		return array( array( 'error', 'Unknown action.' ), null );
	}

	public static function render(): void {
		if ( ! current_user_can( Roles::READ ) ) {
			?>
			<div class="wrap dispatch-home">
				<h1>Your Dispatch home</h1>
				<p>Your account doesn't have a Dispatch role yet. Ask the person who runs your Dispatch to make you a
					Dispatch user.</p>
				<p><a href="<?php echo esc_url( admin_url( 'profile.php' ) ); ?>">Change your password</a></p>
			</div>
			<?php
			return;
		}
		[ $notice, $made ] = 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ? self::handle( $_POST ) : array( null, null );
		$user = wp_get_current_user();
		?>
		<div class="wrap dispatch-home">
			<h1>Your Dispatch home</h1>
			<p class="dispatch-lead">Hello, <?php echo esc_html( $user->display_name ); ?>. Set up each computer your AI
				agents work on: download the installer, make a key for the computer, and paste the key in when the
				installer asks.</p>
			<p class="dispatch-links">
				<a class="button button-primary" href="<?php echo esc_url( home_url( '/' ) ); ?>">Your projects</a>
				<a class="button" href="<?php echo esc_url( home_url( '/guide/' ) ); ?>">The guide</a>
				<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=' . Alerts::SLUG ) ); ?>">Email alerts</a>
				<a class="button" href="<?php echo esc_url( admin_url( 'profile.php' ) ); ?>">Change your password</a>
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
		$list = $names ? implode( ', ', $names ) . ' and ' . $last : $last;
		?>
		<div class="notice notice-warning dispatch-behind">
			<p><strong>A new version is ready.</strong> <?php echo esc_html( $list ); ?>
				<?php echo esc_html( $names ? 'run an older Dispatch that can\'t update itself' : 'runs an older Dispatch that can\'t update itself' ); ?>:
				<a href="#download">download the installer</a> and run it there once. After that it keeps itself up to date.</p>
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
			<h2>Invite someone</h2>
			<?php if ( $made ) : ?>
				<p><strong>Send <?php echo esc_html( $made['name'] ); ?> this link</strong> (<?php echo esc_html( $made['email'] ); ?>, user name <?php echo esc_html( $made['user'] ); ?>).
					It lets them set their password and works for a day. It is shown only now: inviting them again makes a new one.
					Dispatch doesn't email it yet.</p>
				<p class="dispatch-keybox">
					<input type="text" readonly id="dispatch-invite-link" value="<?php echo esc_attr( $made['link'] ); ?>" onclick="this.select()" aria-label="Their link">
				</p>
			<?php endif; ?>
			<p>They get a Dispatch user account: they see the shared projects and the ones they are added to, and make
				their own.</p>
			<form method="post">
				<?php wp_nonce_field( 'dispatch_keys' ); ?>
				<input type="hidden" name="dispatch_action" value="invite">
				<label>Their email <input type="email" name="email" required></label>
				<label>Their name <input type="text" name="person" required maxlength="100" placeholder="As others will see it"></label>
				<button type="submit" class="button">Invite</button>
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
			<h2>The key for "<?php echo esc_html( $made['name'] ); ?>"</h2>
			<p><strong>Paste this into the installer when it asks.</strong> It is shown only now: once you leave this page
				it can't be shown again (you can always make another).</p>
			<p class="dispatch-keybox">
				<input type="text" readonly id="dispatch-new-key" value="<?php echo esc_attr( $made['key'] ); ?>" onclick="this.select()" aria-label="Your new key">
				<button type="button" class="button button-primary" id="dispatch-copy" onclick="dispatchCopyKey(this)">Copy</button>
			</p>
			<p class="description" id="dispatch-copy-help">Copy puts the key on your clipboard; then go to the installer's
				window and paste it (Ctrl+V on Windows, Command+V on a Mac).</p>
			<script>
			function dispatchCopyKey(button) {
				var field = document.getElementById('dispatch-new-key');
				var done = function () { button.textContent = 'Copied'; };
				var byHand = function () {
					field.focus();
					field.select();
					try {
						if (document.execCommand('copy')) { done(); return; }
					} catch (e) {}
					button.textContent = 'Selected: press Ctrl+C (Command+C on a Mac)';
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
		?>
		<section class="panel" id="download">
			<h2>1. Download the installer</h2>
			<p>One file connects Claude Code on a computer to Dispatch. It's the same file for everyone and holds no key:
				it asks for the computer's key (step 2) when it runs.</p>
			<?php if ( $on_phone ) : ?>
				<p><em>You seem to be on a phone or tablet. Open this page on the computer you want to set up: the
					installer runs there, not here.</em></p>
			<?php endif; ?>
			<p>
				<?php if ( $mine ) : ?>
					<a class="button button-primary button-hero" href="<?php echo esc_url( self::download_url( $mine ) ); ?>">Download for <?php echo esc_html( Installer::PLATFORMS[ $mine ]['label'] ); ?></a>
				<?php endif; ?>
				<span class="<?php echo $mine ? 'dispatch-other' : ''; ?>">
					<?php echo $mine ? 'For another system:' : 'Download for:'; ?>
					<?php
					$others = array();
					foreach ( Installer::PLATFORMS as $slug => $p ) {
						if ( $slug !== $mine && empty( $p['plain'] ) ) {
							$others[] = '<a href="' . esc_url( self::download_url( $slug ) ) . '">' . esc_html( $p['label'] ) . '</a>';
						}
					}
					echo implode( ' · ', $others ); // phpcs:ignore WordPress.Security.EscapeOutput -- escaped above
					?>
				</span>
			</p>
			<details<?php echo 'windows' === $mine ? ' open' : ''; ?>>
				<summary>Running it on Windows</summary>
				<ol>
					<li>Open your Downloads folder and double-click <b>dispatch-setup.exe</b>.</li>
					<li>If a blue box says "Windows protected your PC", click <b>More info</b>, then <b>Run anyway</b>.
						It doesn't ask for an administrator.</li>
					<li>When it asks for your key, make one below (step 2), press <b>Copy</b>, and paste it into the box
						(Ctrl+V). It checks the key with Dispatch before going on.</li>
					<li>If Python is missing, it asks whether to install it. Then it shows each step as it goes, and
						ends with <b>Ready</b> or what's wrong.</li>
					<li>Quit Claude Code or the Claude app if it's open, and open it again. Then say hello, in Claude
						Code or the Claude app's Code tab.</li>
					<li>To repair the setup later, open the Start menu and choose <b>Repair Dispatch setup</b>. To take
						it off, use Settings &gt; Apps &gt; <b>Dispatch for Claude Code</b> &gt; Uninstall.</li>
				</ol>
			</details>
			<details<?php echo 'mac' === $mine ? ' open' : ''; ?>>
				<summary>Running it on a Mac</summary>
				<ol>
					<li>Open your Downloads folder. Double-click <b>dispatch-setup.zip</b> if it's still zipped, then
						double-click <b>Dispatch Setup</b>. If your Mac asks whether to open an app downloaded from the
						internet, click <b>Open</b>: it's signed and checked by Apple.</li>
					<li>When it asks for your key, make one below (step 2), press <b>Copy</b>, and paste it into the box
						(Command+V). It stays hidden, and it's checked with Dispatch before going on.</li>
					<li>If Python 3 is missing, it offers Apple's developer tools, which include it. It ends with
						<b>Ready</b> or what's wrong.</li>
					<li>Quit Claude Code or the Claude app if it's open, and open it again. Then say hello, in Claude
						Code or the Claude app's Code tab.</li>
					<li>To repair the setup later or take it off, open <b>Dispatch Setup</b> again.</li>
				</ol>
			</details>
			<details<?php echo 'linux' === $mine ? ' open' : ''; ?> id="linux">
				<summary>Running it on Linux</summary>
				<p>Paste this line into a terminal and press Enter (it works for <?php echo (int) self::LINK_MINUTES; ?>
					minutes; reload this page for a new one):</p>
				<p class="dispatch-keybox">
					<input type="text" readonly id="dispatch-setup-line" value="<?php echo esc_attr( self::setup_line( 'linux' ) ); ?>" onclick="this.select()" aria-label="The line to paste into a terminal">
					<button type="button" class="button button-primary" onclick="dispatchCopyLine(this)">Copy</button>
				</p>
				<script>
				function dispatchCopyLine(button) {
					var field = document.getElementById('dispatch-setup-line');
					var done = function () { button.textContent = 'Copied'; };
					var byHand = function () {
						field.focus();
						field.select();
						try {
							if (document.execCommand('copy')) { done(); return; }
						} catch (e) {}
						button.textContent = 'Selected: press Ctrl+C';
					};
					if (navigator.clipboard && window.isSecureContext) {
						navigator.clipboard.writeText(field.value).then(done, byHand);
					} else {
						byHand();
					}
				}
				</script>
				<ol>
					<li>In most terminals, Ctrl+Shift+V pastes.</li>
					<li>When it asks for your key, make one below (step 2), press <b>Copy</b>, and paste it in. It stays
						hidden.</li>
					<li>To repair the setup later, run <code>sh ~/.config/dispatch/setup.sh</code>; to take it off,
						<code>sh ~/.config/dispatch/setup.sh --remove</code>.</li>
					<li>Or download the file with the Linux link above and run <code>sh ~/Downloads/dispatch-setup.sh</code>.</li>
				</ol>
			</details>
			<?php $lines = \Dispatch\Client::setup_lines(); ?>
			<details id="terminal">
				<summary>From a terminal, asking nothing (for an agent)</summary>
				<p>An agent with your key in <code>DISPATCH_KEY</code> can install or repair everything with one line,
					with no window to click through. It keeps the key the computer already has while Dispatch takes it,
					else uses <code>DISPATCH_KEY</code>, checked first; with neither it stops and changes nothing. The key is
					never printed or put on a command line. The skill and the token tracker then keep themselves up to date.</p>
				<p>Mac or Linux:</p>
				<pre class="dispatch-line"><?php echo esc_html( $lines['sh'] ); ?></pre>
				<p>Windows, in PowerShell:</p>
				<pre class="dispatch-line"><?php echo esc_html( $lines['powershell'] ); ?></pre>
				<p>The Windows installer asks nothing with <code>/S</code>: <code>dispatch-setup.exe /S /LOG=%TEMP%\dispatch-setup.log</code>.
					Each ends with exit code 0 when Dispatch is set up; then restart Claude Code.</p>
			</details>
			<p class="description">The installer does the whole setup: it saves your key, connects Claude Code to
				Dispatch, and installs the Dispatch skill and the token tracker.</p>
		</section>
		<?php
	}

	/** Make a key for a computer, and the keys made so far. */
	private static function render_computers( ?array $made = null ): void {
		$keys = AgentKeys::list( get_current_user_id() );
		?>
		<section class="panel" id="computers">
			<h2>2. Make a key for the computer</h2>
			<?php if ( ! current_user_can( Roles::WRITE ) ) : ?>
				<p>Your account can't make keys. Ask the person who runs your Dispatch to make you a Dispatch user.</p>
			<?php else : ?>
				<p>Each computer gets its own key, named after it ("Sarah's laptop"), so you can revoke one without the
					others. Your agents on that computer go by its name in Dispatch.</p>
				<form method="post" action="<?php echo esc_url( self::url() ); ?>#new-key">
					<?php wp_nonce_field( 'dispatch_keys' ); ?>
					<input type="hidden" name="dispatch_action" value="generate">
					<label for="dispatch-key-name">Name this computer</label><br>
					<input type="text" name="name" id="dispatch-key-name" class="regular-text" placeholder="Sarah's laptop" required maxlength="100">
					<?php submit_button( 'Create key', 'primary', 'submit', false ); ?>
				</form>
				<?php self::render_new_key( $made ); ?>
			<?php endif; ?>

			<h2>Your computers</h2>
			<?php if ( ! $keys ) : ?>
				<p>None yet.</p>
			<?php else : ?>
				<p>Renaming a computer's key changes the name its agents go by from then on (those that don't give their own).
					The stories' history keeps the name they had then.</p>
				<table class="widefat striped dispatch-keys">
					<thead><tr><th>Computer</th><th>Made</th><th>Last used</th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $keys as $k ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $k['name'] ); ?></strong></td>
							<td><?php echo esc_html( Time::short( gmdate( 'Y-m-d H:i:s', $k['created'] ) ) ); ?></td>
							<td><?php echo esc_html( $k['last_used'] ? 'Last used ' . Time::short( gmdate( 'Y-m-d H:i:s', $k['last_used'] ) ) : 'Never used' ); ?></td>
							<td>
								<form method="post" action="<?php echo esc_url( self::url() ); ?>#computers" class="dispatch-rename">
									<?php wp_nonce_field( 'dispatch_keys' ); ?>
									<input type="hidden" name="dispatch_action" value="rename">
									<input type="hidden" name="uuid" value="<?php echo esc_attr( $k['uuid'] ); ?>">
									<label class="screen-reader-text" for="dispatch-rename-<?php echo esc_attr( $k['uuid'] ); ?>">New name for <?php echo esc_html( $k['name'] ); ?></label>
									<input type="text" name="name" id="dispatch-rename-<?php echo esc_attr( $k['uuid'] ); ?>" value="<?php echo esc_attr( $k['name'] ); ?>" required maxlength="100">
									<?php submit_button( 'Rename', 'small', 'submit', false ); ?>
								</form>
								<form method="post" action="<?php echo esc_url( self::url() ); ?>#computers" onsubmit="return confirm(<?php echo esc_attr( wp_json_encode( "Revoke the key for {$k['name']}? Every agent using it is cut off." ) ); ?>)">
									<?php wp_nonce_field( 'dispatch_keys' ); ?>
									<input type="hidden" name="dispatch_action" value="revoke">
									<input type="hidden" name="uuid" value="<?php echo esc_attr( $k['uuid'] ); ?>">
									<?php submit_button( 'Revoke', 'delete small', 'submit', false ); ?>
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
			<summary>Setting a computer up by hand, without the installer</summary>
			<p>Make a key above, then save it on the computer in a private file outside every repo:</p>
			<pre>Mac or Linux (Terminal, with the key copied; on Linux, paste it with: cat &gt; ~/.config/dispatch/key):
  (umask 077; mkdir -p ~/.config/dispatch &amp;&amp; pbpaste &gt; ~/.config/dispatch/key) &amp;&amp; printf '' | pbcopy
  and in ~/.zshrc or ~/.profile:  export DISPATCH_KEY="$(cat ~/.config/dispatch/key 2&gt;/dev/null)"

Windows (PowerShell, with the key copied):
  [Environment]::SetEnvironmentVariable('DISPATCH_KEY', (Get-Clipboard), 'User'); Set-Clipboard -Value ' '</pre>
			<p>Then add the server to Claude Code once per user (user scope), not in a repo. It holds no key: the key and
				the agent name come from the environment. It is named dsp, because the Claude app reserves "dispatch".</p>
			<pre><?php echo esc_html( "claude mcp add --scope user --transport http dsp '" . rest_url( 'mcp/dispatch' ) . "' \\\n  --header 'Authorization: Basic \${DISPATCH_KEY}' --header 'X-Dispatch-Agent: \${DISPATCH_AGENT:-}'" ); ?></pre>
			<p id="plain-script"><b>Windows, the plain script:</b> <a href="<?php echo esc_url( self::download_url( 'windows-script' ) ); ?>">dispatch-setup.cmd</a>
				does what the installer does, in a PowerShell window that asks its questions there. Double-click it;
				run it again to repair or remove the setup. From a command prompt, <code>dispatch-setup.cmd check</code>
				says what it would do and changes nothing, and <code>dispatch-setup.cmd remove</code> takes it off.</p>
			<p>A session started with plain <code>claude</code> goes by the key's name. To run several agents at once on
				one computer, start each with its own name: <code>DISPATCH_AGENT="bt dev 1" claude</code>.</p>
		</details>
		<?php
	}
}
