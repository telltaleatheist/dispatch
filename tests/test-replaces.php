<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Schema;
use Dispatch\Service\Briefing;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Search;

/**
 * A new decision or note can replace an old one, and adding one lists the closest ones it might clash with (DSP-106).
 *
 * The closest list comes from the full-text search, which only sees committed rows: these tests commit their data and
 * delete it again afterwards, as Test_Search does.
 */
class Test_Replaces extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		Projects::create( $this->lead, 'SITE', 'The site' );
	}

	public function tear_down() {
		global $wpdb;
		foreach ( Schema::TABLES as $t ) {
			$wpdb->query( 'DELETE FROM ' . Schema::table( $t ) );
		}
		$wpdb->query( 'COMMIT' );
		parent::tear_down();
	}

	private function decide( string $title, string $body, ?int $replaces = null ): array {
		$out = Notes::add( $this->lead, 'SHOP', $title, $body, array( Notes::DECISION ), null, $replaces );
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		return $out;
	}

	public function test_a_replaced_decision_leaves_the_briefing_but_stays_found_and_linked() {
		$old = $this->decide( 'Deploys wait for a green suite', 'Every deploy runs the whole suite first.' );
		$new = $this->decide( 'Deploys wait for a green suite and a live check', 'Every deploy runs the whole suite, then checks the live site.', $old['id'] );

		$this->assertSame( $old['id'], $new['replaces'] );
		$again = Notes::get( $this->lead, $old['id'] );
		$this->assertSame( $new['id'], $again['replaced_by'], 'Linked both ways.' );
		$this->assertSame( 'Every deploy runs the whole suite first.', $again['body'], 'The old one is kept as written.' );

		$b = Briefing::get( $this->lead, 'SHOP', true );
		$this->assertSame( array( $new['id'] ), array_column( $b['decisions'], 'id' ), 'Only the current decision is in the briefing.' );
		$this->assertStringNotContainsString( "#{$old['id']} ", Briefing::session_text( $b ), 'Nor in the session briefing.' );

		$hits = Search::run( $this->lead, 'SHOP', 'whole suite deploy' );
		$by   = array_column( $hits, 'replaced_by', 'ref' );
		$this->assertArrayHasKey( $old['id'], $by, 'Search still finds the old one.' );
		$this->assertSame( $new['id'], $by[ $old['id'] ], 'and says what replaced it.' );
		$this->assertTrue( $hits[0]['decision'] );
	}

	public function test_a_replaced_one_can_t_be_replaced_again_nor_from_another_project() {
		$first  = $this->decide( 'Tabs for indents', 'Use tabs.' );
		$second = $this->decide( 'Spaces for indents', 'Use four spaces.', $first['id'] );
		try {
			$this->decide( 'Two spaces for indents', 'Use two.', $first['id'] );
			$this->fail( 'A replaced decision was replaced again.' );
		} catch ( \Dispatch\Error $e ) {
			$this->assertStringContainsString( "replaced by note {$second['id']}", $e->getMessage(), 'It points to the newest.' );
		}
		$this->assertNull( Notes::get( $this->lead, $second['id'] )['replaced_by'], 'Nothing was half saved.' );
		$this->expectException( \Dispatch\Error::class );
		Notes::add( $this->lead, 'SITE', 'Elsewhere', 'Not the same project.', '', null, $second['id'] );
	}

	public function test_adding_one_lists_the_closest_current_ones_to_check_for_a_clash() {
		$weekly = $this->decide( 'GitHub tokens are rotated every week', 'The ledger token is rotated weekly by the lead.' );
		$tokens = $this->decide( 'GitHub tokens are rotated every quarter', 'The ledger token is rotated each quarter by the lead.', $weekly['id'] );
		$this->decide( 'Deploys run from the Mac only', 'Only the Mac deploys to devbox.' );
		Notes::add( $this->lead, 'SHOP', 'Where the GitHub token lives', 'In wp-config as GITHUB_LEDGER_TOKEN.', 'github' );
		global $wpdb;
		$wpdb->query( 'COMMIT' );

		$out = $this->decide( 'GitHub tokens are rotated every month', 'The ledger token is rotated monthly now.' );
		$this->assertSame( $tokens['id'], $out['closest'][0]['id'] ?? null, 'The likely clash comes first.' );
		$this->assertSame( array( 'id', 'title', 'decision' ), array_keys( $out['closest'][0] ), 'Titles only: get_note reads one.' );
		$this->assertTrue( $out['closest'][0]['decision'] );

		// Once saved, the new one is searchable itself: read it back as the live site does, after the commit.
		$ids = array_column( Notes::closest( $this->lead, Notes::get( $this->lead, $out['id'] ) ), 'id' );
		$this->assertSame( $tokens['id'], $ids[0] );
		$this->assertNotContains( $out['id'], $ids, 'Not itself.' );
		$this->assertNotContains( $weekly['id'], $ids, 'Not one already replaced, however close.' );
		$this->assertLessThanOrEqual( Notes::CLOSEST, count( $ids ) );
	}

	public function test_the_tools_take_replaces() {
		$old = $this->decide( 'Old rule', 'The old rule.' );
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->lead->agent;
		$out = wp_get_ability( Abilities::ability_name( 'record_decision' ) )->execute( array( 'project' => 'SHOP', 'title' => 'New rule', 'body' => 'The new rule.', 'replaces' => $old['id'] ) );
		$note = wp_get_ability( Abilities::ability_name( 'add_note' ) )->execute( array( 'project' => 'SHOP', 'title' => 'A note', 'body' => 'Replacing the new rule with a note.', 'replaces' => $out['id'] ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( $old['id'], $out['replaces'] );
		$this->assertSame( $out['id'], $note['replaces'] );
		$this->assertArrayHasKey( 'closest', $note );
	}
}
