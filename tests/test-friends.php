<?php
use Dispatch\Actor;
use Dispatch\Service\Estimates;
use Dispatch\Service\Friends;
use Dispatch\Service\Projects;
use Dispatch\Service\Reviews;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * Friends (DSP-230, decision 611): one asks by email, the other accepts or rejects; friends see each other's shared
 * projects, read only, and their agents do too. A shared project is seen by no one else but the people on it.
 */
class Test_Friends extends Dispatch_TestCase {

	private Actor $ann;
	private Actor $bea;
	private Actor $cal;

	public function set_up() {
		parent::set_up();
		add_filter( 'pre_option_dispatch_shared_with', fn() => 'friends', 20 ); // the default, which the bootstrap changes for the other tests
		$this->ann = $this->member( 'ann dev' );
		$this->bea = $this->member( 'bea dev' );
		$this->cal = $this->member( 'cal dev' );
		wp_update_user( array( 'ID' => $this->bea->user_id, 'user_email' => 'bea@example.com', 'display_name' => 'Bea' ) );
		wp_update_user( array( 'ID' => $this->ann->user_id, 'display_name' => 'Ann' ) );
		Projects::create( $this->ann, 'SHOP', 'Web Shop', '', false ); // shared
		Projects::create( $this->ann, 'WIKI', 'Team Wiki', '', true ); // private
		Stories::add( $this->ann, 'SHOP', 'Fix the cart' );
		Estimates::triage( $this->ann, 'SHOP-1', 'bug', 'Done when it adds up.', '2', 'high', 'Small.', 'SHOP-0' );
	}

	private function keys( Actor $actor ): array {
		return array_column( Projects::list( $actor ), 'key' );
	}

	private function befriend(): void {
		Friends::ask( $this->ann, 'bea@example.com' );
		Friends::answer( $this->bea, Friends::asked( $this->bea )[0]['id'], true );
	}

	public function test_an_unknown_address_and_a_known_one_get_the_same_answer() {
		$known   = Friends::ask( $this->ann, 'bea@example.com' );
		$unknown = Friends::ask( $this->ann, 'nobody@example.com' );
		$this->assertSame( $known, $unknown, 'No one learns who has an account.' );
		$this->assertSame( array( 'Ann' ), array_column( Friends::asked( $this->bea ), 'from' ) );
		$this->assertSame( get_userdata( $this->ann->user_id )->user_email, Friends::asked( $this->bea )[0]['email'], 'The request says who it is by email, not only a display name.' );
		$this->assertSame( array(), Friends::asked( $this->ann ), 'A request shows only to the one asked.' );
		$this->refused( 'invalid', fn() => Friends::ask( $this->ann, 'not an address' ) );
		Friends::ask( $this->ann, 'bea@example.com' );
		$this->assertCount( 1, Friends::asked( $this->bea ), 'Asking twice asks once.' );
	}

	public function test_a_stranger_sees_none_of_another_person_s_projects() {
		$this->assertSame( array(), array_values( array_intersect( array( 'SHOP', 'WIKI' ), $this->keys( $this->bea ) ) ) );
		$this->refused( 'not_found', fn() => Stories::get( $this->bea, 'SHOP-1' ) );
		$this->assertSame( array( 'SHOP', 'WIKI' ), array_values( array_intersect( array( 'SHOP', 'WIKI' ), $this->keys( $this->ann ) ) ) );
	}

	public function test_accepting_shows_the_shared_projects_read_only_both_ways_and_never_the_private_ones() {
		$this->befriend();
		$this->assertSame( array( 'Ann' ), array_column( Friends::of( $this->bea ), 'name' ) );
		$this->assertSame( array( 'Bea' ), array_column( Friends::of( $this->ann ), 'name' ) );
		$shop = array_values( array_filter( Projects::list( $this->bea ), fn( $p ) => 'SHOP' === $p['key'] ) );
		$this->assertSame( array( 'Ann', true ), array( $shop[0]['friend'], $shop[0]['read_only'] ), 'Marked whose it is, read only.' );
		$this->assertNotContains( 'WIKI', $this->keys( $this->bea ), 'Private stays private.' );
		$this->assertSame( 'Fix the cart', Stories::get( $this->bea, 'SHOP-1' )['title'], 'Read, as the person or their agents.' );
		$this->assertArrayNotHasKey( 'friend', array_values( array_filter( Projects::list( $this->ann ), fn( $p ) => 'SHOP' === $p['key'] ) )[0], 'Her own say nothing.' );

		$this->refused( 'read_only', fn() => Stories::add( $this->bea, 'SHOP', 'Sneak in' ) );
		$this->refused( 'read_only', fn() => Workflow::check_out( $this->bea, 'SHOP-1' ) );
		$this->refused( 'read_only', fn() => Reviews::open( $this->bea, 'SHOP-1' ) );
		$this->assertNotContains( 'SHOP', $this->keys( $this->cal ) );
	}

	public function test_reading_a_friend_s_story_in_review_opens_no_review() {
		Workflow::check_out( $this->ann, 'SHOP-1' );
		Workflow::check_in( $this->ann, 'SHOP-1', 'done', 'Fixed.' );
		$this->befriend();
		$this->assertArrayNotHasKey( 'reviewing', Stories::get( $this->bea, 'SHOP-1' ) + Reviews::on_read( $this->bea, Stories::get( $this->bea, 'SHOP-1' ) ) );
	}

	public function test_rejecting_or_ending_it_shows_nothing() {
		Friends::ask( $this->ann, 'bea@example.com' );
		Friends::answer( $this->bea, Friends::asked( $this->bea )[0]['id'], false );
		$this->assertSame( array(), Friends::asked( $this->bea ) );
		$this->assertNotContains( 'SHOP', $this->keys( $this->bea ) );
		$this->refused( 'not_found', fn() => Friends::answer( $this->ann, 1, true ) );

		$this->befriend();
		$this->assertContains( 'SHOP', $this->keys( $this->bea ) );
		Friends::end( $this->bea, $this->ann->user_id );
		$this->assertNotContains( 'SHOP', $this->keys( $this->bea ), 'Ended by either one: gone for both.' );
		$this->assertSame( array(), Friends::of( $this->ann ) );
	}

	public function test_asking_back_someone_who_asked_you_makes_you_friends() {
		wp_update_user( array( 'ID' => $this->ann->user_id, 'user_email' => 'ann@example.com' ) );
		Friends::ask( $this->bea, 'ann@example.com' );
		Friends::ask( $this->ann, 'bea@example.com' );
		$this->assertSame( array( 'Bea' ), array_column( Friends::of( $this->ann ), 'name' ) );
	}

	public function test_a_site_that_shares_with_everyone_works_as_before() {
		add_filter( 'pre_option_dispatch_shared_with', fn() => 'everyone', 30 );
		$this->assertContains( 'SHOP', $this->keys( $this->cal ) );
		$this->assertNotContains( 'WIKI', $this->keys( $this->cal ) );
		$this->assertSame( 'SHOP-2', Stories::add( $this->cal, 'SHOP', 'Help out' )['key'], 'Everyone works on shared projects there.' );
	}
}
