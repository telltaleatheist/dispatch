<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Docs;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Finished work goes to a named reviewer, with the project's checklist (DSP-33). A story checked in done goes to
 * whoever assigned it (the lead), or to the reviewer assign names while it is in Review; only that agent, or the owner
 * on the website, moves it to Done. The check-in brings the Review section of the rules doc, and the reviewer finds
 * the story in its briefing.
 */
class Test_Review extends Dispatch_TestCase {

	const RULES = "# Rules\nCommit small.\n\n## Review\n- Tests pass, with exit codes.\n- Every new test caught its break.\n\n### Notes\nPlain words.\n\n## Deploys\nThe lead deploys.\n";

	private Actor $lead;
	private Actor $dev;
	private Actor $dev2;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'dispatch lead' );
		$this->dev  = new Actor( $this->lead->user_id, 'dispatch dev 1' );
		$this->dev2 = new Actor( $this->lead->user_id, 'dispatch dev 2' );
		Projects::create( $this->lead, 'DSP', 'Dispatch', '', null, true ); // review by another agent on
		Docs::update( $this->lead, 'DSP', 'rules', self::RULES );
		foreach ( array( 'Assigned work', 'Picked work' ) as $i => $t ) {
			Stories::add( $this->lead, 'DSP', $t );
			Estimates::triage( $this->lead, 'DSP-' . ( $i + 1 ), 'story', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
		}
		Workflow::assign( $this->lead, 'DSP-1', 'dispatch dev 1', 'Knows it.' );
	}

	/** Checks a story in done as $who through the tool, as an agent does: its answer. */
	private function done( Actor $who, string $key ): array {
		Workflow::check_out( $who, $key );
		Entries::log_work( $who, $key, 'Did it.' );
		wp_set_current_user( $who->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $who->agent;
		$out = wp_get_ability( Abilities::ability_name( 'check_in' ) )->execute( array( 'key' => $key, 'how' => 'done', 'note' => 'Finished.' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		return $out;
	}

	public function test_done_goes_to_whoever_assigned_it_with_the_checklist() {
		$out = $this->done( $this->dev, 'DSP-1' );
		$this->assertSame( 'dispatch lead', $out['reviewer'] );
		$this->assertSame( "- Tests pass, with exit codes.\n- Every new test caught its break.\n\n### Notes\nPlain words.", $out['review_checklist'], 'Its section, down to the next heading as high.' );

		$brief = Briefing::get( $this->lead, 'DSP' );
		$this->assertSame( array( 'DSP-1' ), array_column( $brief['to_review'], 'key' ) );
		$this->assertStringStartsWith( 'DSP-1 (Assigned work) waits for your review', $brief['next_step'] );
		$this->assertSame( array(), Briefing::get( $this->dev2, 'DSP' )['to_review'], 'Not in another agent\'s list.' );
		$this->assertStringNotContainsString( 'DSP-1', Briefing::get( $this->dev2, 'DSP' )['next_step'], 'Nor offered to another agent to review.' );

		$e = $this->refused( 'reviewer', fn() => Workflow::move( $this->dev2, 'DSP-1', 'done', 'Looks fine.' ) );
		$this->assertSame( 'DSP-1 is for dispatch lead to review: only that agent or the owner moves it to Done. The owner or lead names another reviewer with assign. (The owner can override this, with a reason.)', $e->getMessage() );
		$this->assertSame( 'done', Workflow::move( $this->lead, 'DSP-1', 'done', 'Checked against the list.' )['status'] );
	}

	public function test_assign_names_another_reviewer_and_it_stays_for_the_next_round() {
		$this->done( $this->dev, 'DSP-1' );
		$this->refused( 'self_review', fn() => Workflow::assign( $this->lead, 'DSP-1', 'Dispatch Dev 1', 'Its author.' ) );
		Workflow::assign( $this->lead, 'DSP-1', 'dispatch dev 2', 'Knows the theme.' );
		$this->assertSame( array( 'DSP-1' ), array_column( Briefing::get( $this->dev2, 'DSP' )['to_review'], 'key' ) );
		$this->assertSame( array(), Briefing::get( $this->lead, 'DSP' )['to_review'] );
		$this->refused( 'reviewer', fn() => Workflow::move( $this->lead, 'DSP-1', 'done', 'Fine.' ) );

		Workflow::move( $this->dev2, 'DSP-1', 'paused', 'The card text is wrong.' );
		$this->assertSame( 'dispatch dev 2', $this->done( $this->dev, 'DSP-1' )['reviewer'], 'Sent back and done again: the same reviewer.' );
		$this->assertSame( 'done', Workflow::move( new Actor( $this->lead->user_id, 'web', Actor::FROM_BROWSER ), 'DSP-1', 'done', 'I checked it myself.' )['status'], 'The owner on the website may.' );
	}

	public function test_with_no_one_named_anyone_but_the_author_reviews() {
		$out = $this->done( $this->dev, 'DSP-2' );
		$this->assertSame( 'anyone but you: the owner or lead names one with assign', $out['reviewer'] );
		$this->assertStringStartsWith( 'DSP-2 waits for review by someone other than its author', Briefing::get( $this->dev2, 'DSP' )['next_step'] );
		$this->assertSame( 'done', Workflow::move( $this->dev2, 'DSP-2', 'done', 'Fine.' )['status'] );
		Docs::update( $this->lead, 'DSP', 'rules', "# Rules\nNo review section.\n", 'Shorter.' );
		$this->assertArrayNotHasKey( 'review_checklist', $this->done( $this->dev, 'DSP-1' ), 'No Review section: no checklist.' );
	}

	public function test_the_checklist_comes_once_an_mcp_session_and_only_where_another_agent_reviews() { // DSP-183
		$_SERVER['HTTP_MCP_SESSION_ID'] = 'session-one-12345678';
		try {
			$first = $this->done( $this->dev, 'DSP-1' );
			$this->assertStringStartsWith( '- Tests pass', $first['review_checklist'], 'The first done in a session: the whole list.' );
			$again = $this->done( $this->dev, 'DSP-2' );
			$this->assertSame( Abilities::CHECKLIST_SEEN, $again['review_checklist'], 'Again in the same session: a line.' );
			$this->assertLessThan( strlen( $first['review_checklist'] ), strlen( $again['review_checklist'] ), 'Shorter than the list.' );
			Stories::add( $this->lead, 'DSP', 'Third' );
			Estimates::triage( $this->lead, 'DSP-3', 'story', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
			$this->assertStringStartsWith( '- Tests pass', $this->done( $this->dev2, 'DSP-3' )['review_checklist'], 'Another agent in the session: its own first.' );

			$_SERVER['HTTP_MCP_SESSION_ID'] = 'session-two-12345678';
			Stories::add( $this->lead, 'DSP', 'Fourth' );
			Estimates::triage( $this->lead, 'DSP-4', 'story', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
			$this->assertStringStartsWith( '- Tests pass', $this->done( $this->dev, 'DSP-4' )['review_checklist'], 'A new session: the whole list again.' );

			Projects::update( $this->lead, 'DSP', array( 'one_agent' => true ) );
			Stories::add( $this->lead, 'DSP', 'Fifth' );
			Estimates::triage( $this->lead, 'DSP-5', 'story', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
			$_SERVER['HTTP_MCP_SESSION_ID'] = 'session-three-1234567';
			$this->assertSame( Abilities::CHECKLIST_SEEN, $this->done( $this->dev2, 'DSP-5' )['review_checklist'], 'No second agent reviews: a line.' );
		} finally {
			unset( $_SERVER['HTTP_MCP_SESSION_ID'] );
		}
	}

	public function test_with_no_session_id_the_checklist_comes_once_a_stretch() { // DSP-212
		unset( $_SERVER['HTTP_MCP_SESSION_ID'] );
		$this->assertStringStartsWith( '- Tests pass', $this->done( $this->dev, 'DSP-1' )['review_checklist'], 'The first done: the whole list.' );
		$this->assertSame( Abilities::CHECKLIST_SEEN, $this->done( $this->dev, 'DSP-2' )['review_checklist'], 'Again in the stretch: a line.' );
		$key = 'dispatch_checklist_' . md5( $this->dev->user_id . "\n" . $this->dev->agent . "\n\n" . Projects::row( $this->lead, 'DSP' )['id'] );
		$this->assertEqualsWithDelta( time() + Abilities::CHECKLIST_STRETCH, (int) get_option( "_transient_timeout_$key" ), 5, 'Kept for a stretch, not a day.' );
		Stories::add( $this->lead, 'DSP', 'Third' );
		Estimates::triage( $this->lead, 'DSP-3', 'story', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
		$this->assertStringStartsWith( '- Tests pass', $this->done( $this->dev2, 'DSP-3' )['review_checklist'], 'Another agent: its own first.' );
		update_option( "_transient_timeout_$key", time() - 1 ); // the stretch is over
		Stories::add( $this->lead, 'DSP', 'Fourth' );
		Estimates::triage( $this->lead, 'DSP-4', 'story', 'Done when done.', '2', 'high', 'Small.', 'DSP-0' );
		$this->assertStringStartsWith( '- Tests pass', $this->done( $this->dev, 'DSP-4' )['review_checklist'], 'After the stretch: the whole list again.' );
	}

	public function test_the_story_page_and_card_show_the_reviewer_and_checklist() {
		$this->done( $this->dev, 'DSP-1' );
		wp_set_current_user( $this->lead->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$story = $page( '/s/DSP-1/' );
		$this->assertStringContainsString( 'To be reviewed by <b>dispatch lead</b>', $story );
		$this->assertStringContainsString( '- Every new test caught its break.', $story );
		$this->assertStringContainsString( '>review: dispatch lead</span>', $page( '/p/DSP/?view=all' ) );
	}
}
