<?php
use Dispatch\Actor;
use Dispatch\Admin\Alerts as Page;
use Dispatch\Mail;
use Dispatch\Service\Alerts;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;
use Dispatch\Service\Updates;
use Dispatch\Service\Workflow;

/** Email alerts (DSP-36): opt-in, batched, and only for what waits on a person. */
class Test_Alerts extends Dispatch_TestCase {

	private Actor $omar;  // the owner, on the website
	private Actor $lead;  // the owner's lead agent: same person, another agent
	private Actor $dev;   // the owner's dev agent
	private Actor $sam;   // another person

	public function set_up() {
		parent::set_up();
		add_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		$this->omar = $this->owner( 'web' );
		$this->lead = new Actor( $this->omar->user_id, 'dispatch lead' );
		$this->dev  = new Actor( $this->omar->user_id, 'dispatch dev 1' );
		$this->sam  = $this->member( 'sam laptop' );
		Projects::create( $this->omar, 'DSP', 'Dispatch' );
		Alerts::run( 1000 ); // the first run: starts from here
		reset_phpmailer_instance();
	}

	public function tear_down() {
		remove_filter( 'dispatch_updates_settle_seconds', '__return_zero' );
		delete_option( Alerts::CURSOR );
		delete_option( Mail::OPTION );
		parent::tear_down();
	}

	private function story( Actor $by, string $title ): string {
		$s = Stories::add( $by, 'DSP', $title );
		Estimates::triage( $this->lead, $s['key'], 'task', 'Done when it works.', '3', 'high', 'Small.', 'DSP-0' );
		return $s['key'];
	}

	/** Works a story to Review, as the owner's dev. */
	private function to_review( string $key ): void {
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Built it.' );
		Workflow::check_in( $this->dev, $key, 'done', 'Built and tested.' );
	}

	private function on( Actor $who, string $email ): void {
		Alerts::save( $who->user_id, true, $email );
	}

	/** The mails sent since the last reset. */
	private function sent(): array {
		return tests_retrieve_phpmailer_instance()->mock_sent;
	}

	private function pending( Actor $who ): array {
		$p = get_user_meta( $who->user_id, Alerts::PENDING, true );
		return is_array( $p ) ? array_map( fn( $a ) => $a['kind'] . ' ' . $a['story'], $p ) : array();
	}

	public function test_nothing_is_sent_when_alerts_are_off_or_have_no_address() {
		Alerts::save( $this->omar->user_id, false, 'omar@example.org' ); // an address, but off
		update_user_meta( $this->sam->user_id, Alerts::ON, '1' );         // on, but no address
		$key = $this->story( $this->sam, 'Fix the board' );
		Questions::ask( $this->dev, $key, 'Keep the old colors?' );
		$this->to_review( $key );
		Workflow::move( $this->lead, $key, 'done', 'Reviewed.' );
		$this->assertSame( array( 'gathered' => 0, 'sent' => 0 ), Alerts::run( 2000 ) );
		$this->assertSame( 0, Alerts::run( 9000 )['sent'] );
		$this->assertSame( array(), $this->sent() );
	}

	public function test_what_waited_isnt_sent_once_alerts_are_off() {
		$this->on( $this->omar, 'omar@example.org' );
		Questions::ask( $this->dev, $this->story( $this->lead, 'One' ), 'Yes?' );
		Alerts::run( 2000 );
		delete_user_meta( $this->omar->user_id, Alerts::ON ); // turned off some other way than the page
		$this->assertSame( 0, Alerts::run( 9000 )['sent'] );
		$this->assertSame( array(), $this->sent() );
		$this->assertSame( array(), $this->pending( $this->omar ) );
	}

	public function test_the_first_run_starts_from_now() {
		delete_option( Alerts::CURSOR );
		$this->on( $this->omar, 'omar@example.org' );
		Questions::ask( $this->dev, $this->story( $this->lead, 'Old work' ), 'Asked before alerts existed?' );
		$this->assertSame( 0, Alerts::run( 2000 )['gathered'], 'What happened before the first run is never mailed.' );
		Questions::ask( $this->dev, $this->story( $this->lead, 'New work' ), 'Asked after?' );
		$this->assertSame( 1, Alerts::run( 2100 )['gathered'] );
	}

	public function test_each_alert_goes_to_the_person_it_waits_on() {
		$this->on( $this->omar, 'omar@example.org' );
		$this->on( $this->sam, 'sam@example.org' );
		$mine  = $this->story( $this->lead, 'The owner\'s own story' );
		$sams  = $this->story( $this->sam, 'Sam\'s story' );
		$asked = $this->story( $this->sam, 'Sam\'s question' );
		$later = $this->story( $this->sam, 'Sam reviews it' );
		Questions::ask( $this->dev, $mine, 'Which color?' );
		Questions::ask( $this->dev, $asked, 'Which font?' );
		Workflow::assign( $this->lead, $sams, 'dispatch dev 1', 'Yours.' );
		$this->to_review( $sams );
		Workflow::move( $this->lead, $sams, 'done', 'Reviewed.' );
		$this->to_review( $later );
		Workflow::assign( $this->lead, $later, 'sam laptop', 'Sam knows this part.' );
		Alerts::run( 2000 );
		$this->assertSame( array( "question_asked $mine", "question_asked $asked", "ready_for_review $sams" ), $this->pending( $this->omar ), 'The maker answers questions; the lead that assigned it reviews it.' );
		$this->assertSame( array( "done $sams", "ready_for_review $later" ), $this->pending( $this->sam ), 'Only the person who added it hears it closed; a reviewer named in Review hears it once.' );
	}

	public function test_a_reviewer_named_later_hears_it_then() {
		$this->on( $this->omar, 'omar@example.org' );
		$this->on( $this->sam, 'sam@example.org' );
		$key = $this->story( $this->sam, 'Sam reviews it' );
		$this->to_review( $key );
		Alerts::run( 2000 );
		$this->assertSame( array( "ready_for_review $key" ), $this->pending( $this->omar ), 'No reviewer named: the maker.' );
		Workflow::assign( $this->lead, $key, 'sam laptop', 'Sam knows this part.' );
		Alerts::run( 2100 );
		$this->assertSame( array( "ready_for_review $key" ), $this->pending( $this->sam ) );
	}

	public function test_handing_a_ready_story_to_an_agent_alerts_no_one() {
		$this->on( $this->omar, 'omar@example.org' );
		$this->on( $this->sam, 'sam@example.org' );
		Workflow::assign( $this->lead, $this->story( $this->sam, 'Sam\'s story' ), 'sam laptop', 'Yours.' );
		Alerts::run( 2000 );
		$this->assertSame( array(), array_merge( $this->pending( $this->omar ), $this->pending( $this->sam ) ) );
	}

	public function test_what_a_person_did_on_the_website_isnt_sent_to_them() {
		$this->on( $this->omar, 'omar@example.org' );
		$web  = $this->story( $this->omar, 'Added on the website' );
		$lead = $this->story( $this->lead, 'Added by the lead' );
		Workflow::move( $this->omar, $web, 'wontdo', 'Not needed.' );
		Workflow::move( $this->omar, $lead, 'wontdo', 'Not needed.' );
		Workflow::move( $this->lead, $web, 'ready', 'Needed after all.' );
		Workflow::move( $this->lead, $web, 'wontdo', 'Not needed.' );
		Alerts::run( 2000 );
		$this->assertSame( array( "wont_do $web" ), $this->pending( $this->omar ), 'Their own move on the website is left out; their agent\'s is sent.' );
	}

	public function test_no_alert_about_a_project_the_person_cant_see() {
		$this->on( $this->sam, 'sam@example.org' );
		$key = $this->story( $this->sam, 'Sam\'s story' );
		Projects::update( $this->omar, 'DSP', array( 'private' => true ) );
		Workflow::move( $this->lead, $key, 'wontdo', 'Not needed.' );
		Alerts::run( 2000 );
		$this->assertSame( array(), $this->pending( $this->sam ) );
	}

	public function test_a_busy_stretch_is_one_email_after_five_quiet_minutes() {
		$this->on( $this->omar, 'omar@example.org' );
		$a = $this->story( $this->lead, 'First' );
		Questions::ask( $this->dev, $a, 'One?' );
		Alerts::run( 2000 );
		$b = $this->story( $this->lead, 'Second' );
		Questions::ask( $this->dev, $b, 'Two?' );
		Alerts::run( 2200 );
		$this->assertSame( 0, Alerts::run( 2400 )['sent'], 'Still within five minutes of the last one.' );
		$this->assertSame( 1, Alerts::run( 2501 )['sent'] );
		$this->assertCount( 1, $this->sent() );
		$this->assertSame( "Dispatch: 2 updates on $a and $b", $this->sent()[0]['subject'] );
		$this->assertSame( array(), $this->pending( $this->omar ), 'Sent once.' );
		$this->assertSame( 0, Alerts::run( 3000 )['sent'] );
	}

	public function test_a_stretch_that_keeps_going_still_sends_after_half_an_hour() {
		$this->on( $this->omar, 'omar@example.org' );
		for ( $t = 2000; $t < 3800; $t += 240 ) {
			Questions::ask( $this->dev, $this->story( $this->lead, "Story at $t" ), 'More?' );
			$this->assertSame( 0, Alerts::run( $t )['sent'] );
		}
		Questions::ask( $this->dev, $this->story( $this->lead, 'Last' ), 'More?' );
		$this->assertSame( 1, Alerts::run( 3801 )['sent'], 'The oldest has waited 30 minutes.' );
	}

	public function test_turning_alerts_off_drops_what_was_waiting() {
		$this->on( $this->omar, 'omar@example.org' );
		Questions::ask( $this->dev, $this->story( $this->lead, 'One' ), 'Yes?' );
		Alerts::run( 2000 );
		$this->assertCount( 1, $this->pending( $this->omar ) );
		Alerts::save( $this->omar->user_id, false, 'omar@example.org' );
		$this->assertSame( array(), $this->pending( $this->omar ) );
		$this->assertSame( 0, Alerts::run( 9000 )['sent'] );
		$this->assertSame( array( 'on' => false, 'email' => 'omar@example.org' ), Alerts::settings( $this->omar->user_id ), 'The address is kept.' );
	}

	public function test_saving_needs_a_real_address_to_turn_on() {
		$this->refused( 'invalid', fn() => Alerts::save( $this->sam->user_id, true, '' ) );
		$this->refused( 'invalid', fn() => Alerts::save( $this->sam->user_id, false, 'not an address' ) );
		$this->assertSame( array( 'on' => true, 'email' => 'sam@example.org' ), Alerts::save( $this->sam->user_id, true, ' Sam@Example.org ' ) );
	}

	public function test_the_email_reads_as_wanted_mail() {
		update_option( Mail::OPTION, 'dispatch@example.org' );
		$this->on( $this->omar, 'omar@example.org' );
		$key = $this->story( $this->lead, 'Fix <the> board' );
		Questions::ask( $this->dev, $key, 'Keep the old colors & fonts?' );
		Alerts::run( 2000 );
		Alerts::run( 2400 );
		[ $m ]  = $this->sent();
		$mailer = tests_retrieve_phpmailer_instance();
		$url    = home_url( "/s/$key/" );
		$this->assertSame( "$key has a question for you: Fix <the> board", $m['subject'] );
		$this->assertSame( 'omar@example.org', $m['to'][0][0] );
		$this->assertStringContainsString( "List-Unsubscribe: <http://example.org/alerts/>\r\n", $m['header'], 'The page\'s short address, as it is.' );
		$this->assertStringContainsString( 'From: Dispatch <dispatch@example.org>', $m['header'] );
		$this->assertStringContainsString( '<a href="' . esc_url( $url ) . '">', $m['body'] );
		$this->assertStringContainsString( 'Fix &lt;the&gt; board', $m['body'], 'The HTML is escaped.' );
		$this->assertStringContainsString( 'Keep the old colors &amp; fonts?', $m['body'] );
		$this->assertStringContainsString( "- $key has a question for you: Fix <the> board (by dispatch dev 1)\n  The question: Keep the old colors & fonts?\n  $url", $mailer->AltBody, 'A plain-text part, with the link.' );
		$this->assertStringContainsString( admin_url( 'admin.php?page=' . Page::SLUG ), $mailer->AltBody );
	}

	public function test_a_list_unsubscribe_too_long_to_send_as_it_is_is_left_out() {
		$long = fn() => 'https://a-site-with-a-rather-long-name.example.org';
		add_filter( 'home_url', $long );
		$this->assertTrue( Alerts::test_mail( 'omar@example.org' ) );
		remove_filter( 'home_url', $long );
		$this->assertStringNotContainsString( 'List-Unsubscribe', $this->sent()[0]['header'], 'Not sent encoded, which mail programs can\'t read.' );
		$this->assertStringContainsString( 'Auto-Submitted: auto-generated', $this->sent()[0]['header'] );
	}

	public function test_the_short_address_leads_to_the_settings_page() {
		$catch = fn( $to ) => throw new Dispatch_Test_Redirected( $to );
		add_filter( 'wp_redirect', $catch );
		try {
			$this->go_to( Page::short_url() );
			$this->fail( 'Not redirected.' );
		} catch ( Dispatch_Test_Redirected $r ) {
			$this->assertSame( admin_url( 'admin.php?page=' . Page::SLUG ), $r->to );
		} finally {
			remove_filter( 'wp_redirect', $catch );
		}
		$this->go_to( home_url( '/alerts-and-more/' ) ); // another address is left alone
		$this->assertTrue( true );
	}

	public function test_the_settings_page_saves_and_refuses_a_stale_form() {
		wp_set_current_user( $this->sam->user_id );
		$this->assertSame( 'error', Page::handle( array( 'dispatch_action' => 'save', 'on' => '1', 'email' => 'sam@example.org', '_wpnonce' => 'stale' ) )[0] );
		$this->assertFalse( Alerts::settings( $this->sam->user_id )['on'] );
		$nonce = wp_create_nonce( Page::NONCE );
		$this->assertSame( 'success', Page::handle( array( 'dispatch_action' => 'save', 'on' => '1', 'email' => 'sam@example.org', '_wpnonce' => $nonce ) )[0] );
		$this->assertTrue( Alerts::settings( $this->sam->user_id )['on'] );
		$this->assertSame( 'success', Page::handle( array( 'dispatch_action' => 'test', '_wpnonce' => $nonce ) )[0] );
		$this->assertSame( 'error', Page::handle( array( 'dispatch_action' => 'test', '_wpnonce' => $nonce ) )[0], 'One test a minute.' );
		$this->assertCount( 1, $this->sent() );
		$this->assertSame( 'Dispatch: a test alert', $this->sent()[0]['subject'] );
	}

	public function test_all_after_reads_every_project_from_the_cursor() {
		Projects::create( $this->omar, 'APP', 'Example App' );
		$start = (int) get_option( Alerts::CURSOR );
		$a     = $this->story( $this->lead, 'In Dispatch' );
		$b     = Stories::add( $this->lead, 'APP', 'In Example App' )['key'];
		$feed  = Updates::all_after( $start );
		$this->assertSame( array( 'added APP-0', 'handed_back APP-0', "added $a", "triaged $a", "added $b" ), array_map( fn( $e ) => $e['kind'] . ' ' . $e['story'], $feed['events'] ) );
		$this->assertSame( array(), Updates::all_after( $feed['cursor'] )['events'], 'Nothing twice.' );
		$this->assertArrayNotHasKey( 'user_id', Updates::get( $this->omar, 'DSP' )['events'][0], 'The callers\' feed stays as it was.' );
	}
}
