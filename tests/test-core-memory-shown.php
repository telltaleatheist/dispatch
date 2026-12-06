<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Guide;
use Dispatch\Mcp;
use Dispatch\Service\Briefing;
use Dispatch\Service\CoreMemory;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Agents see the project's Dispatch core memory when they get their bearings (DSP-168): whole and first, as numbered
 * lines, in the start line, in get_briefing short and full, and in check_out's answer; nowhere else.
 */
class Test_Core_Memory_Shown extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->lead = $this->owner( 'mw lead' );
		$this->dev  = new Actor( $this->member()->user_id, 'mw dev 1' );
		Projects::create( $this->lead, 'MW', 'Mechs', '', false );
		Projects::update( $this->lead, 'MW', array( 'lead' => 'mw lead' ) );
		foreach ( array( 'Tests run headless in streaming hours.', 'Docs go in docs/, never in comments.' ) as $text ) {
			CoreMemory::change( $this->lead, 'MW', array( 'do' => 'add', 'text' => $text, 'permission' => 'Omar, in chat: add it' ) );
		}
		for ( $i = 1; $i <= 3; $i++ ) {
			Stories::add( $this->lead, 'MW', "Story $i" );
			Estimates::triage( $this->lead, "MW-$i", 'task', 'Done when done.', '2', 'high', 'Small.', 'MW-0' );
		}
	}

	private function lines(): array {
		return array( '1. ' . CoreMemory::FIRST, '2. Tests run headless in streaming hours.', '3. Docs go in docs/, never in comments.' );
	}

	private function tool( Actor $who, string $tool, array $input ) {
		wp_set_current_user( $who->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $who->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertIsArray( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		return $out;
	}

	/** Many long items, so the core memory alone is past every budget. */
	private function long_core_memory(): array {
		$want = $this->lines();
		for ( $i = 4; $i <= 60; $i++ ) {
			$text = "Rule $i: " . str_repeat( 'keep this whole ', 11 );
			CoreMemory::change( $this->lead, 'MW', array( 'do' => 'add', 'text' => $text, 'permission' => 'Omar, in chat: add it' ) );
			$want[] = "$i. " . trim( preg_replace( '/\s+/', ' ', $text ) );
		}
		return $want;
	}

	/** Notes and decisions with long titles: the rest of a briefing or start line, long enough to need cutting. */
	private function long_rest(): void {
		for ( $i = 1; $i <= 8; $i++ ) {
			\Dispatch\Service\Notes::add( $this->lead, 'MW', str_repeat( "A note with a long title, number $i, ", 6 ), 'b' );
			\Dispatch\Service\Notes::add( $this->lead, 'MW', str_repeat( "A decision with a long title, number $i, ", 6 ), 'b', array( \Dispatch\Service\Notes::DECISION ) );
		}
	}

	public function test_get_briefing_short_and_full_lead_with_it_whole_as_numbered_lines() {
		foreach ( array( false, true ) as $full ) {
			$b = $this->tool( $this->dev, 'get_briefing', array( 'project' => 'MW', 'full' => $full ) );
			$this->assertSame( 'core_memory', array_key_first( $b ), 'First.' );
			$this->assertSame( $this->lines(), $b['core_memory'], 'Numbered lines: no who or when on the wire.' );
		}
		$this->long_rest();
		$before = array_diff_key( Briefing::get( $this->dev, 'MW' ), array( 'core_memory' => 1 ) );
		$this->assertArrayNotHasKey( 'left_out', $before, 'Within its budget before.' );
		$want   = $this->long_core_memory();
		$b      = Briefing::get( $this->dev, 'MW' );
		$this->assertEquals( $before, array_diff_key( $b, array( 'core_memory' => 1 ) ), 'A long core memory cuts nothing else.' );
		$this->assertSame( $want, $b['core_memory'], 'Never cut, however long.' );
		$this->assertGreaterThan( Briefing::MAX_BYTES, strlen( (string) wp_json_encode( $b['core_memory'] ) ) );
		$this->assertLessThanOrEqual( Briefing::MAX_BYTES + 200, strlen( (string) wp_json_encode( array_diff_key( $b, array( 'core_memory' => 1 ) ) ) ), 'The rest keeps its budget.' );
		$this->assertSame( 'MW-1', $b['next_up'][0]['key'], 'The rest is still there.' );
	}

	public function test_the_start_line_leads_with_it_whole_and_cuts_the_rest_never_it() {
		$text = Briefing::session( $this->dev, 'MW' );
		$this->assertStringStartsWith( sprintf( CoreMemory::HEADING, 'MW' ) . "\n" . implode( "\n", $this->lines() ) . "\nDispatch: MW (Mechs). You are mw dev 1.", $text );
		$this->assertStringContainsString( 'item 1 binds you; only the owner, or the lead at the owner\'s word, changes it with core_memory', $text );

		$this->long_rest();
		$this->assertGreaterThan( Briefing::REST_MIN + 500, strlen( Briefing::session( $this->dev, 'MW' ) ) - 300, 'The test needs a long rest.' );
		$want = $this->long_core_memory();
		$text = Briefing::session( $this->dev, 'MW' );
		$core = sprintf( CoreMemory::HEADING, 'MW' ) . "\n" . implode( "\n", $want ) . "\n";
		$this->assertStringStartsWith( $core . 'Dispatch: MW (Mechs). You are mw dev 1.', $text, 'Whole, past SESSION_BYTES, and the head of the rest after it.' );
		$this->assertLessThanOrEqual( Briefing::REST_MIN, strlen( $text ) - strlen( $core ), 'The rest is cut to what is left.' );
	}

	public function test_check_out_answers_lead_with_it_and_nothing_else_carries_it() {
		$out = $this->tool( $this->dev, 'check_out', array( 'key' => 'MW-1' ) );
		$this->assertSame( 'core_memory', array_key_first( $out ) );
		$this->assertSame( $this->lines(), $out['core_memory'] );
		$this->assertSame( 'MW-1', $out['key'] );
		$this->tool( $this->dev, 'log_work', array( 'key' => 'MW-1', 'body' => 'Did it.' ) );
		$this->tool( $this->dev, 'check_in', array( 'key' => 'MW-1', 'how' => 'pause', 'note' => 'Back soon.' ) );
		$this->tool( $this->dev, 'check_in', array( 'key' => 'MW-1', 'how' => 'hand_back', 'note' => 'Someone else.' ) );

		$next = $this->tool( $this->dev, 'check_out', array( 'next' => true, 'project' => 'MW' ) );
		$this->assertSame( array( 'core_memory', $this->lines() ), array( array_key_first( $next ), $next['core_memory'] ), 'check_out with next too.' );

		$others = array(
			'get_story' => array( 'key' => 'MW-2' ),
			'log_work'  => array( 'key' => $next['key'], 'body' => 'Did some.' ),
			'comment'   => array( 'key' => 'MW-3', 'body' => 'A note.' ),
			'list_stories' => array( 'project' => 'MW' ),
			'whoami'    => array(),
			'check_in'  => array( 'key' => $next['key'], 'how' => 'done', 'note' => 'Done.' ),
			'quick_job' => array( 'project' => 'MW', 'title' => 'A quick one' ),
		);
		foreach ( $others as $tool => $in ) {
			$this->assertArrayNotHasKey( 'core_memory', $this->tool( $this->dev, $tool, $in ), "$tool doesn't carry it." );
		}
		$review = $this->tool( $this->lead, 'check_out', array( 'key' => $next['key'], 'review' => true ) );
		$this->assertArrayNotHasKey( 'core_memory', $review, 'Opening a review is not starting work.' );
		$this->assertStringNotContainsString( CoreMemory::FIRST, (string) wp_json_encode( $this->tool( $this->dev, 'get_story', array( 'key' => 'MW-3' ) ) ) );
	}

	public function test_the_guide_the_server_instructions_and_the_skill_say_what_it_is() {
		$guide = Guide::part( 'core_memory' );
		$this->assertStringContainsString( 'first in the hook\'s start line (at startup, resume, clear and after a compact), first in get_briefing (short and full), and first in check_out\'s answer', $guide['text'] ?? (string) wp_json_encode( $guide ) );
		$this->assertStringContainsString( 'The owner can tell the lead to add, change or remove one directly', (string) wp_json_encode( $guide ) );
		$this->assertStringContainsString( 'Dispatch core memory (its few rules every agent keeps; item 1 binds you) comes first in the session start line, get_briefing and check_out', Mcp::INSTRUCTIONS );
		$skill = \Dispatch\Installer::payload( 'SKILL.md' );
		$this->assertStringContainsString( "## The project's core memory", $skill );
		$this->assertStringContainsString( 'item 1 binds', $skill );
	}
}
