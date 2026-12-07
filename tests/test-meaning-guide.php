<?php
/**
 * Dispatch Meaning Search adds "Search by meaning" to Dispatch's guide (DSP-222), only while it is active: the test
 * bootstrap loads it, as WordPress does an active plugin, and taking its filter off is the guide of a site without it.
 */

use Dispatch\Guide;

class Test_Meaning_Guide extends WP_UnitTestCase {

	public function test_the_section_is_in_the_guide_while_the_plugin_is_active() {
		$this->assertNotFalse( has_filter( Guide::SECTIONS, array( DispatchMeaning\Guide::class, 'add' ) ) );
		$this->assertStringContainsString( "\n- Search by meaning (", Guide::part()['guide'] );
		$part = Guide::part( 'search by meaning' );
		$this->assertSame( 'Search by meaning', $part['section'] );
		$this->assertStringStartsWith( '## Search by meaning', $part['guide'] );
		$this->assertStringContainsString( \Dispatch\Service\Meaning::WORDS_ONLY, $part['guide'], 'It quotes what an answer by words alone says.' );
		$this->assertStringContainsString( 'Never call the model yourself', $part['guide'] );
		$this->assertDoesNotMatchRegularExpression( '/127\.0\.0\.1|localhost|\b80\d\d\b|\/(?:home|var|srv|opt)\//', $part['guide'], 'Nothing about one install: no address, port or path.' );
	}

	public function test_the_section_is_gone_without_the_plugin() {
		remove_filter( Guide::SECTIONS, array( DispatchMeaning\Guide::class, 'add' ) );
		$this->assertStringNotContainsString( 'Search by meaning', Guide::part()['guide'] );
		$this->assertStringNotContainsString( '## Search by meaning', Guide::markdown() );
		$this->expectException( \Dispatch\Error::class );
		Guide::part( 'search by meaning' );
	}
}
