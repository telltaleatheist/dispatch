<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Questions for the owner (owner, 2026-11-30): saved as their own records, tied to a story, listed and answered.
 */
class Test_Questions extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'web' );
		$this->lead = $this->member( 'example app lead' );
		Projects::create( $this->omar, 'APP', 'Example App Rebuilds' );
		Projects::create( $this->omar, 'PM', "Price Monitor" );
		Stories::add( $this->lead, 'APP', 'Which game ships first?' );   // APP-1
		Stories::add( $this->lead, 'APP', 'The save format' );           // APP-2
		Stories::add( $this->lead, 'PM', 'Elsewhere' );                 // PM-1
	}

	private function backdate( int $id, int $seconds ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . \Dispatch\Schema::table( 'questions' ) . ' SET asked_at = asked_at - INTERVAL %d SECOND WHERE id = %d', $seconds, $id ) );
	}

	public function test_asking_saves_a_question_and_marks_the_story() {
		$q = Questions::ask( $this->lead, 'APP-1', "SHOP or Price Monitor first?", 'SHOP: its campaign is further along.' );
		$this->assertSame( array( 'APP-1', 'open', "SHOP or Price Monitor first?", 'SHOP: its campaign is further along.', 'example app lead', null ),
			array( $q['story'], $q['status'], $q['question'], $q['recommendation'], $q['asked_by']['agent'], $q['answer'] ) );
		$s = Stories::get( $this->lead, 'APP-1' );
		$this->assertTrue( $s['needs_owner'] );
		$this->assertSame( "Question for the owner (Q{$q['id']}): SHOP or Price Monitor first?\nRecommendation: SHOP: its campaign is further along.", end( $s['timeline'] )['body'] );
		$this->refused( 'invalid', fn() => Questions::ask( $this->lead, 'APP-1', '  ' ) );
		$this->refused( 'not_found', fn() => Questions::ask( $this->lead, 'APP-99', 'Hm?' ) );
	}

	public function test_listing_puts_open_first_longest_waiting_on_top_and_filters() {
		$a = Questions::ask( $this->lead, 'APP-1', 'First?' );
		$b = Questions::ask( $this->lead, 'APP-2', 'Second?' );
		$c = Questions::ask( $this->lead, 'APP-2', 'Third?' );
		Questions::ask( $this->lead, 'PM-1', 'Other project?' );
		$this->backdate( $a['id'], 60 );
		$this->backdate( $b['id'], 120 );
		Questions::answer( $this->omar, $a['id'], 'Yes.' );
		$this->assertSame( array( $b['id'], $c['id'], $a['id'] ), array_column( Questions::list( $this->lead, 'APP' ), 'id' ) );
		$this->assertSame( array( $b['id'], $c['id'] ), array_column( Questions::list( $this->lead, 'APP', 'open' ), 'id' ) );
		$this->assertSame( array( $a['id'] ), array_column( Questions::list( $this->lead, 'APP', 'answered' ), 'id' ) );
		$this->assertSame( array( $b['id'], $c['id'] ), array_column( Questions::list( $this->lead, 'APP', 'all', 'app-2' ), 'id' ) );
		$this->refused( 'invalid', fn() => Questions::list( $this->lead, 'APP', 'pending' ) );
		$this->assertSame( array( $b['id'], $c['id'] ), array_column( Briefing::get( $this->lead, 'APP' )['open_questions'], 'id' ) );
	}

	public function test_only_the_owner_answers_and_the_mark_clears_when_none_is_open() {
		$a = Questions::ask( $this->lead, 'APP-2', 'JSON or binary?' );
		$b = Questions::ask( $this->lead, 'APP-2', 'Keep old saves?' );
		$this->refused( 'forbidden', fn() => Questions::answer( $this->lead, $a['id'], 'JSON.' ) );
		$this->refused( 'invalid', fn() => Questions::answer( $this->omar, $a['id'], ' ' ) );

		$done = Questions::answer( $this->omar, $a['id'], 'JSON.' );
		$this->assertSame( array( 'answered', 'JSON.', 'web' ), array( $done['status'], $done['answer'], $done['answered_by']['agent'] ) );
		$this->assertTrue( Stories::get( $this->lead, 'APP-2' )['needs_owner'], 'One question is still open.' );
		$this->refused( 'wrong_status', fn() => Questions::answer( $this->omar, $a['id'], 'Again.' ) );

		Questions::answer( $this->omar, $b['id'], 'Yes, read both.' );
		$s = Stories::get( $this->lead, 'APP-2' );
		$this->assertFalse( $s['needs_owner'] );
		$this->assertSame( "The owner answered Q{$b['id']}: Yes, read both.", end( $s['timeline'] )['body'] );
		$this->refused( 'not_found', fn() => Questions::answer( $this->omar, 999, 'x' ) );
	}

	public function test_a_comment_is_not_an_answer() {
		Questions::ask( $this->lead, 'APP-1', 'Still wanted?' );
		$this->assertTrue( Entries::comment( $this->omar, 'APP-1', 'Thinking about it.' )['needs_owner'] );
	}

	public function test_closing_the_story_withdraws_its_open_questions() {
		$q = Questions::ask( $this->lead, 'APP-1', 'Still wanted?' );
		$this->assertFalse( Workflow::move( $this->lead, 'APP-1', 'wontdo', 'Dropped.' )['needs_owner'] );
		$this->assertSame( array( 'withdrawn', 'The story closed before an answer.' ), array( Questions::get( $this->lead, $q['id'] )['status'], Questions::get( $this->lead, $q['id'] )['answer'] ) );
	}

	public function test_old_flags_carry_over_as_questions() {
		global $wpdb;
		$row = Stories::row( self::sees_all(), 'APP-2' );
		Entries::write( $this->lead, (int) $row['id'], 'comment', 'Question for the owner: Ship the kit first?' );
		$wpdb->update( \Dispatch\Schema::table( 'stories' ), array( 'needs_owner' => 1 ), array( 'id' => $row['id'] ) );
		$wpdb->update( \Dispatch\Schema::table( 'stories' ), array( 'needs_owner' => 1 ), array( 'id' => Stories::row( self::sees_all(), 'APP-1' )['id'] ) );

		$this->assertSame( 2, Questions::carry_over_flags() );
		$this->assertSame( 0, Questions::carry_over_flags(), 'Running it again adds nothing.' );
		$by = array_column( Questions::list( $this->lead, 'APP', 'open' ), null, 'story' );
		$this->assertSame( array( 'Ship the kit first?', 'example app lead' ), array( $by['APP-2']['question'], $by['APP-2']['asked_by']['agent'] ) );
		$this->assertStringContainsString( 'carried over', $by['APP-1']['question'] );
	}

	public function test_the_tools() {
		foreach ( array( 'ask_owner', 'get_briefing', 'answer_question' ) as $n ) {
			$this->assertArrayHasKey( $n, Abilities::tools() );
		}
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'example app lead';
		wp_set_current_user( $this->lead->user_id );
		$q   = wp_get_ability( Abilities::ability_name( 'ask_owner' ) )->execute( array( 'key' => 'APP-1', 'question' => 'Go?', 'recommendation' => 'Yes.' ) );
		$out = wp_get_ability( Abilities::ability_name( 'get_briefing' ) )->execute( array( 'project' => 'APP', 'only' => 'questions' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( array( $q['id'] ), array_column( $out['questions'], 'id' ) );
	}
}
