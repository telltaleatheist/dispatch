<?php
use Dispatch\Abilities;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Triage (Inbox to Ready) and estimates: the points scale, "split it", confidence and reason, history and timeline.
 */
class Test_Estimates extends Dispatch_TestCase {

	private $owner;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner();
		Projects::create( $this->owner, 'SHOP', 'Web Shop' );
		Stories::add( $this->owner, 'SHOP', 'lancemate stood still for a minute on c3m2' );
	}

	private function triage( $actor = null, string $points = '3', string $type = 'bug' ): array {
		return Estimates::triage( $actor ?? $this->member( 'app dev 1' ), 'SHOP-1', $type, "What happens: ...\nDone when: ...", $points, 'medium', 'One timer, known area.', 'bug' === $type ? null : 'SHOP-0' );
	}

	public function test_triage_moves_inbox_to_ready_with_the_estimate() {
		$s = $this->triage();
		$this->assertSame( 'ready', $s['status'] );
		$this->assertSame( 'bug', $s['type'] );
		$this->assertSame( 3, $s['points'] );
		$this->assertSame( 'medium', $s['confidence'] );
		$this->assertSame( 'One timer, known area.', $s['estimate_reason'] );
		$this->assertStringContainsString( 'Done when', $s['body'] );

		$this->assertSame( array( 'estimate', 'status' ), array_column( $s['timeline'], 'kind' ) );
		$this->assertSame( '3 points, medium confidence: One timer, known area.', $s['timeline'][0]['body'] );
		$this->assertSame( 'app dev 1', $s['timeline'][0]['agent'] );

		$id      = (int) Db::value( 'SELECT id FROM {stories} WHERE number = 1' );
		$changed = array_column( History::for_object( 'story', $id ), 'new_value', 'field' );
		$this->assertSame( 'ready', $changed['status'] );
		$this->assertSame( '3', $changed['points'] ); // the history keeps the stored text
	}

	public function test_triage_needs_a_body_points_confidence_and_a_reason() {
		$dev = $this->member();
		$this->assertStringContainsString( 'what "done" means', $this->refused( 'invalid', fn() => Estimates::triage( $dev, 'SHOP-1', 'bug', '  ', '3', 'high', 'r' ) )->getMessage() );
		$this->assertStringContainsString( '1, 2, 3, 5, 8, 13, 21 or 34', $this->refused( 'invalid', fn() => Estimates::triage( $dev, 'SHOP-1', 'bug', 'b', '4', 'high', 'r' ) )->getMessage() );
		$this->assertStringContainsString( 'low, medium or high', $this->refused( 'invalid', fn() => Estimates::triage( $dev, 'SHOP-1', 'bug', 'b', '3', 'sure', 'r' ) )->getMessage() );
		$this->assertStringContainsString( 'one-line reason', $this->refused( 'invalid', fn() => Estimates::triage( $dev, 'SHOP-1', 'bug', 'b', '3', 'high', ' ' ) )->getMessage() );
		$this->assertStringContainsString( 'Every story gets a number', $this->refused( 'invalid', fn() => Estimates::triage( $dev, 'SHOP-1', 'bug', 'b', '?', 'low', 'Unknown.' ) )->getMessage() );
		$this->assertStringContainsString( 'Every story gets a number', $this->refused( 'invalid', fn() => Estimates::triage( $dev, 'SHOP-1', 'bug', 'b', '?', 'low', 'Unknown.' ) )->getMessage(), 'A "?" without a time slipped past the number rule.' );
		$this->assertSame( 'inbox', Stories::get( $dev, 'SHOP-1' )['status'], 'A refused triage changed the story.' );
	}

	public function test_nothing_is_bigger_than_34_and_an_epic_takes_no_points() {
		foreach ( array( '55', '89', '40' ) as $big ) {
			$e = $this->refused( 'too_big', fn() => $this->triage( null, $big, 'story' ) );
			$this->assertStringContainsString( 'split it into stories of 34 or fewer, under an epic', $e->getMessage() );
		}
		$this->assertSame( 34, $this->triage( null, '34', 'story' )['points'] );

		Stories::add( $this->owner, 'SHOP', 'Campaign rebuild' );
		$e = $this->refused( 'invalid', fn() => Estimates::triage( $this->member(), 'SHOP-2', 'epic', 'All campaign work.', '34', 'low', 'Many unknowns.' ) );
		$this->assertStringContainsString( 'An epic carries no points of its own', $e->getMessage() );
		$epic = Estimates::triage( $this->member(), 'SHOP-2', 'epic', 'All campaign work.', '', '', '' );
		$this->assertNull( $epic['points'] );
		$this->assertStringContainsString( 'no points of its own', $this->refused( 'invalid', fn() => Estimates::estimate( $this->member(), 'SHOP-2', '13', 'low', 'r' ) )->getMessage() );
	}

	public function test_refusals_point_to_the_scale() {
		$dev = $this->member();
		foreach ( array( '4', '?', '' ) as $bad ) {
			$this->assertStringContainsString( 'anchors in the points scale', $this->refused( 'invalid', fn() => Estimates::triage( $dev, 'SHOP-1', 'bug', 'b', $bad, 'low', 'r' ) )->getMessage(), "\"$bad\"" );
		}
	}

	public function test_an_estimate_cannot_take_a_question_mark_either() {
		$this->triage();
		$this->refused( 'invalid', fn() => Estimates::estimate( $this->member(), 'SHOP-1', '?', 'low', 'Lost track.' ) );
		$this->assertSame( 3, Stories::get( $this->member(), 'SHOP-1' )['points'] );
	}

	public function test_triage_is_only_for_the_inbox() {
		$this->triage();
		$e = $this->refused( 'wrong_status', fn() => $this->triage() );
		$this->assertSame( 'SHOP-1 is in Ready, and triage is for Inbox. To change its points, use estimate.', $e->getMessage() );
	}

	public function test_estimate_changes_the_points_and_says_what_they_were() {
		$this->triage();
		$s = Estimates::estimate( $this->member( 'app dev 2' ), 'SHOP-1', '5', 'low', 'The timer is shared with lance orders.' );
		$this->assertSame( 5, $s['points'] );
		$this->assertSame( 'ready', $s['status'], 'An estimate must not move the story.' );
		$last = end( $s['timeline'] );
		$this->assertSame( '5 points, low confidence: The timer is shared with lance orders. (was 3 points)', $last['body'] );
		$this->assertSame( 'app dev 2', $last['agent'] );
	}

	public function test_measured_times_read_in_hours_and_minutes() {
		$this->assertSame( array( '45m', '2h', '1h 30m', '0m' ), array_map( array( Estimates::class, 'time_label' ), array( 45, 120, 90, 0 ) ) );
	}

	public function test_there_are_no_time_estimates() {
		$s = $this->triage();
		$this->assertArrayNotHasKey( 'time_estimate', $s );
		$this->assertArrayNotHasKey( 'time_estimate_minutes', $s );
		$this->assertNotContains( 'time', array_keys( wp_get_ability( Abilities::ability_name( 'triage' ) )->get_input_schema()['properties'] ) );
		$this->assertNotContains( 'time', array_keys( wp_get_ability( Abilities::ability_name( 'add_story' ) )->get_input_schema()['properties'] ) );
		$this->assertNotContains( 'time', array_keys( wp_get_ability( Abilities::ability_name( 'estimate' ) )->get_input_schema()['properties'] ) );
	}

	public function test_a_closed_story_keeps_its_estimate() {
		$this->triage();
		Db::update( 'stories', array( 'status' => 'done' ), array( 'number' => 1 ) );
		$this->assertStringContainsString( 'is closed', $this->refused( 'wrong_status', fn() => Estimates::estimate( $this->member(), 'SHOP-1', '8', 'high', 'r' ) )->getMessage() );
	}

	public function test_a_subscriber_cannot_triage() {
		$sub = new \Dispatch\Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' );
		$this->refused( 'forbidden', fn() => $this->triage( $sub ) );
	}
}
