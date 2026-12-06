<?php
use Dispatch\Mail;

/** Dispatch's mail comes from the address set on the site (DSP-35), so it passes SPF, DKIM and DMARC. */
class Test_Mail extends Dispatch_TestCase {

	/** The From, From name and envelope sender of the next mail WordPress sends. */
	private function sent(): array {
		reset_phpmailer_instance();
		$this->assertTrue( wp_mail( 'someone@example.org', 'Hello', 'Body' ) );
		$m = tests_retrieve_phpmailer_instance();
		return array( $m->From, $m->FromName, $m->Sender );
	}

	public function test_the_set_address_is_the_from_and_the_envelope_sender() {
		update_option( Mail::OPTION, ' Dispatch@Example.org ' );
		$this->assertSame( array( 'dispatch@example.org', 'Dispatch', 'dispatch@example.org' ), $this->sent() );
	}

	public function test_with_no_address_set_wordpress_keeps_its_own() {
		delete_option( Mail::OPTION );
		[ $from, $name, $sender ] = $this->sent();
		$this->assertStringStartsWith( 'wordpress@', $from );
		$this->assertSame( array( 'WordPress', '' ), array( $name, $sender ) );
		update_option( Mail::OPTION, 'not an address' );
		$this->assertStringStartsWith( 'wordpress@', $this->sent()[0], 'A wrong setting is ignored, not sent.' );
	}

	public function test_the_message_id_ends_in_the_addresss_domain() {
		update_option( Mail::OPTION, 'dispatch@mail.example.org' );
		$this->sent();
		$m = tests_retrieve_phpmailer_instance();
		$this->assertSame( 'mail.example.org', $m->Hostname );
		$this->assertMatchesRegularExpression( '/@mail\.example\.org>$/', $m->getLastMessageID() );
	}
}
