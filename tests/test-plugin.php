<?php
/**
 * The plugin loads, and its classes load from src/.
 */
class Test_Plugin extends WP_UnitTestCase {

	public function test_the_plugin_is_loaded_with_a_version() {
		$this->assertTrue( defined( 'Dispatch\VERSION' ), 'Dispatch\VERSION is not defined: the plugin did not load.' );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', \Dispatch\VERSION );
	}

	public function test_the_plugin_has_booted() {
		$this->assertTrue( \Dispatch\Plugin::booted() );
	}
}
