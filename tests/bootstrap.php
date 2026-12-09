<?php
/**
 * PHPUnit bootstrap: WordPress's own test suite, with the Dispatch plugin and Dispatch Meaning Search loaded.
 * bin/test-here sets it up and runs it, in bin/test's container or on GitHub; against a test database only.
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $_tests_dir || ! getenv( 'MCP_ADAPTER_DIR' ) ) {
	fwrite( STDERR, "Set WP_TESTS_DIR to the WordPress test library and MCP_ADAPTER_DIR to the MCP Adapter plugin (bin/test-here does both).\n" );
	exit( 1 );
}

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__ ) . '/vendor/yoast/phpunit-polyfills' );

require_once $_tests_dir . '/includes/functions.php';

tests_add_filter( 'muplugins_loaded', function () {
	// Every run starts with no Dispatch tables, so the plugin builds them from the current schema and a broken
	// schema can't hide behind tables left over from an earlier run.
	global $wpdb;
	foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'dispatch_' ) . '%' ) ) as $table ) {
		$wpdb->query( "DROP TABLE `$table`" );
	}
	delete_option( 'dispatch_schema_version' );

	// The MCP Adapter plugin, which Dispatch requires (bin/test-here points at the release it fetched).
	require rtrim( getenv( 'MCP_ADAPTER_DIR' ) ?: '', '/' ) . '/mcp-adapter.php';
	require dirname( __DIR__ ) . '/dispatch/dispatch.php';
	require dirname( __DIR__ ) . '/dispatch-meaning/dispatch-meaning.php';

	// The Dispatch theme, from this checkout (dispatch-theme/), is the active theme.
	register_theme_directory( dirname( __DIR__ ) );
} );
tests_add_filter( 'pre_option_template', fn() => 'dispatch-theme' );
tests_add_filter( 'pre_option_stylesheet', fn() => 'dispatch-theme' );

// Most tests have a second person work on the owner's shared project, as every Dispatch user could before DSP-230; a
// site can still choose that, and the tests run that way. test-friends.php turns the default (friends only) back on.
tests_add_filter( 'pre_option_dispatch_shared_with', fn() => 'everyone' );

// A new Dispatch user gets a starting project (DSP-59); the factory makes many users, so it is off except in the
// tests for it (test-private-projects.php turns it back on).
tests_add_filter( 'dispatch_starting_projects', '__return_false' );

// Each test runs inside the test suite's own transaction; Dispatch must use savepoints within it.
tests_add_filter( 'dispatch_inside_transaction', '__return_true' );

require $_tests_dir . '/includes/bootstrap.php';
require __DIR__ . '/class-dispatch-testcase.php';
