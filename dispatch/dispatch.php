<?php
/**
 * Plugin Name: Dispatch
 * Description: A project tracker for a person and AI agents: stories in points, triage, claims, review, the project's
 * vision and notes, and a one-call briefing. Agents reach it through MCP.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 8.3
 * Requires Plugins: mcp-adapter
 * Author: The Dispatch contributors
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dispatch
 * Domain Path: /languages
 */

namespace Dispatch;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSION = '0.1.0';
const DIR     = __DIR__;

// Classes live in src/, one per file, named after the class: Dispatch\Service\Stories is src/Service/Stories.php.
spl_autoload_register( function ( string $class ) {
	if ( 0 !== strpos( $class, __NAMESPACE__ . '\\' ) ) {
		return;
	}
	$file = DIR . '/src/' . str_replace( '\\', '/', substr( $class, strlen( __NAMESPACE__ ) + 1 ) ) . '.php';
	if ( is_readable( $file ) ) {
		require $file;
	}
} );

Plugin::boot();
