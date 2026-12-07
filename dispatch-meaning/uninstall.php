<?php
/**
 * Deleting the plugin removes what it installed: the folder with llama.cpp and the model, and its state.
 */

namespace DispatchMeaning;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/dispatch-meaning.php';

Installer::remove( Admin::dir() );
delete_option( Installer::STATE );
wp_clear_scheduled_hook( Installer::EVENT );
