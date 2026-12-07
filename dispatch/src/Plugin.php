<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin into WordPress. Everything else hangs off boot().
 */
final class Plugin {

	private static bool $booted = false;

	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		self::$booted = true;

		// The words people see, in the site's language when the plugin's languages folder has it. WordPress.org loads a
		// listed plugin's translations by itself; a copy installed from elsewhere needs this.
		add_action( 'init', fn() => load_plugin_textdomain( 'dispatch', false, dirname( plugin_basename( DIR . '/dispatch.php' ) ) . '/languages' ) ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- not only installed from WordPress.org

		// Keep the tables current: creates them on first load, upgrades them when Schema::VERSION rises.
		add_action( 'plugins_loaded', array( Schema::class, 'maybe_upgrade' ), 5 );

		// Every operation as an ability, and the MCP server that offers them to agents.
		Abilities::hook();
		Mcp::hook();
		Guide::hook();

		// The live stream of the events feed, for watchers (DSP-24).
		Stream::hook();
		Files::hook();
		Client::hook();
		OAuth::hook();
		Mail::hook();
		Service\Invites::hook();

		// Hourly: a story checked out but quiet for hours is paused, so idle time never counts as work.
		add_action( 'dispatch_pause_stale', array( Service\Workflow::class, 'pause_stale' ) );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( 'dispatch_pause_stale' ) ) {
				wp_schedule_event( time() + 300, 'hourly', 'dispatch_pause_stale' );
			}
		} );

		// Every 15 minutes: the watched GitHub repos are read; a commit that names a story is linked to it (DSP-40).
		Service\GitHubPoll::hook();

		// Every 5 minutes: email alerts, for the people who turn them on (DSP-36).
		Service\Alerts::hook();

		// Every 5 minutes: what changed is embedded for search by meaning, when it is on (DSP-187).
		Service\Meaning::hook();

		// A new Dispatch user gets their own private project to start in, once (DSP-59). The role is set before
		// user_register fires, so set_user_role also covers a person whose role is changed to Dispatch user later.
		add_action( 'set_user_role', fn( $user_id, $role ) => Roles::MEMBER === $role ? Service\Projects::on_new_user( $user_id ) : null, 10, 2 );
		add_action( 'user_register', array( Service\Projects::class, 'on_new_user' ), 20 );

		// The back end: logging in lands on your Dispatch home (DSP-77), where you download the installer and make a
		// key for each computer (DSP-78); a Dispatch user sees only Dispatch's pages.
		// Private site (DSP-213): login for everything unless the setting is off, and the doors a tracker doesn't use shut.
		PrivateSite::hook();

		Admin\Home::hook();
		Admin\Alerts::hook();
		Admin\Access::hook();
	}

	public static function booted(): bool {
		return self::$booted;
	}
}
