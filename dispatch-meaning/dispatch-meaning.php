<?php
/**
 * Plugin Name: Dispatch Meaning Search
 * Description: Adds search by meaning to Dispatch: an embedding model run on the site's own server, by the site's own
 * user. It first checks that this host can run it, and says why not when it can't; until then Dispatch searches by
 * words.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Requires Plugins: dispatch
 * Author: The Dispatch contributors
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dispatch-meaning
 * Domain Path: /languages
 */

namespace DispatchMeaning;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.1.0';

// Classes live in src/, one per file, named after the class: DispatchMeaning\Host is src/Host.php.
spl_autoload_register( function ( string $class ) {
	if ( 0 !== strpos( $class, __NAMESPACE__ . '\\' ) ) {
		return;
	}
	$file = __DIR__ . '/src/' . str_replace( '\\', '/', substr( $class, strlen( __NAMESPACE__ ) + 1 ) ) . '.php';
	if ( is_readable( $file ) ) {
		require $file;
	}
} );

Admin::hook();
Guide::hook();
Installer::hook();
Server::hook( __FILE__ );
