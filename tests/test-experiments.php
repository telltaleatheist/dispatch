<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Experiments;
use Dispatch\Service\Friends;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Experiments (DSP-233): a title and running notes under an epic, numbered per project, never clocked; one may sit
 * under another and be linked to others.
 */
class Test_Experiments extends Dispatch_TestCase {

	private Actor $ann;

	public function set_up() {
		parent::set_up();
		$this->ann = $this->owner( 'ann lead' );
		Projects::create( $this->ann, 'SHOP', 'Web Shop' );
		Stories::add( $this->ann, 'SHOP', 'Checkout tuning', '', 'epic' );
	}

	private function tool( array $in ) {
		return wp_get_ability( Abilities::ability_name( 'experiment' ) )->execute( $in );
	}

	public function test_an_experiment_is_added_under_an_epic_and_its_notes_only_grow() {
		$e = Experiments::add( $this->ann, 'SHOP', 'SHOP-1', 'One-page checkout', 'Baseline: 3 steps.' );
		$this->assertSame( array( 'E1', 'SHOP-1', 1 ), array( $e['id'], $e['epic'], $e['entries'] ) );
		$this->assertMatchesRegularExpression( '/^\*\*.+, ann lead:\*\* Baseline: 3 steps\.$/', $e['notes'], 'Dated and signed.' );
		$e = Experiments::change( $this->ann, 'SHOP', 1, array( 'note' => 'Fewer drop-offs, but slower.' ) );
		$this->assertSame( 2, $e['entries'] );
		$this->assertStringContainsString( 'Baseline: 3 steps.', $e['notes'], 'Nothing written over.' );
		$this->assertSame( 'E2', Experiments::add( $this->ann, 'SHOP', 'SHOP-1', 'Guest checkout' )['id'], 'Numbered in the project.' );
		$this->refused( 'invalid', fn() => Experiments::add( $this->ann, 'SHOP', '', 'No epic' ) );
		$this->refused( 'invalid', fn() => Experiments::add( $this->ann, 'SHOP', 'SHOP-0', ' ' ) );
		$this->refused( 'not_found', fn() => Experiments::get( $this->ann, 'SHOP', 9 ) );
	}

	public function test_one_sits_under_another_and_links_go_both_ways() {
		Experiments::add( $this->ann, 'SHOP', 'SHOP-1', 'Payment step' );
		Experiments::add( $this->ann, 'SHOP', '', 'Apple Pay first', '', 1 ); // its parent's epic
		Experiments::add( $this->ann, 'SHOP', 'SHOP-1', 'Card form on one line', '', 1, array( 'E2' ) );
		$top = Experiments::get( $this->ann, 'SHOP', 1 );
		$this->assertSame( array( array( 'E2', 'E3' ), 'SHOP-1' ), array( $top['under_it'], Experiments::get( $this->ann, 'SHOP', 2 )['epic'] ) );
		$this->assertSame( array( 'E3' ), Experiments::get( $this->ann, 'SHOP', 2 )['links'], 'Linked either way round.' );
		$list = Experiments::list( $this->ann, 'SHOP' )['experiments'];
		$this->assertSame( array( array( 'E1', 0 ), array( 'E3', 1 ), array( 'E2', 1 ) ), array_map( fn( $x ) => array( $x['id'], $x['depth'] ), $list ), 'Each category, then what sits under it.' );
		$this->refused( 'invalid', fn() => Experiments::change( $this->ann, 'SHOP', 1, array( 'parent' => 'E2' ) ) );
		Experiments::tool( $this->ann, array( 'project' => 'SHOP', 'id' => 'E3', 'parent' => '0', 'link' => '-E2' ) );
		$this->assertSame( array( null, array() ), array( Experiments::get( $this->ann, 'SHOP', 3 )['parent'], Experiments::get( $this->ann, 'SHOP', 3 )['links'] ) );
	}

	public function test_the_tool_adds_changes_reads_and_lists_and_nothing_is_clocked() {
		wp_set_current_user( $this->ann->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'ann lead';
		$this->assertSame( 'E1', $this->tool( array( 'project' => 'SHOP', 'title' => 'Bigger buttons', 'epic' => 'SHOP-1' ) )['id'] );
		$this->assertSame( 1, $this->tool( array( 'project' => 'SHOP', 'id' => 'E1', 'note' => 'Clicks up 4%.' ) )['entries'] );
		$this->assertStringContainsString( 'Clicks up 4%.', $this->tool( array( 'project' => 'SHOP', 'id' => 'E1' ) )['notes'] );
		$list = $this->tool( array( 'project' => 'SHOP' ) );
		$this->assertSame( array( 1, 'E1' ), array( $list['total'], $list['experiments'][0]['id'] ) );
		$this->assertStringContainsString( 'Clicks up 4%.', $list['experiments'][0]['last'], 'The list has each one\'s last entry.' );
		$this->assertSame( '2', \Dispatch\Db::value( "SELECT COUNT(*) FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE p.pkey = 'SHOP'" ), 'No story made: the standing epic and this one.' );
	}

	public function test_a_project_you_can_t_see_has_none_and_a_friend_only_reads() {
		add_filter( 'pre_option_dispatch_shared_with', fn() => 'friends', 20 );
		$bea = $this->member( 'bea dev' );
		$cal = $this->member( 'cal dev' );
		wp_update_user( array( 'ID' => $bea->user_id, 'user_email' => 'bea@example.com' ) );
		Projects::create( $cal, 'WIKI', 'Team Wiki', '', false );
		Stories::add( $cal, 'WIKI', 'Search tuning', '', 'epic' );
		Experiments::add( $cal, 'WIKI', 'WIKI-1', 'Stemming on' );
		$this->refused( 'not_found', fn() => Experiments::list( $bea, 'WIKI' ) );
		Friends::ask( $cal, 'bea@example.com' );
		Friends::answer( $bea, Friends::asked( $bea )[0]['id'], true );
		$this->assertSame( 'Stemming on', Experiments::list( $bea, 'WIKI' )['experiments'][0]['title'] );
		$this->refused( 'read_only', fn() => Experiments::change( $bea, 'WIKI', 1, array( 'note' => 'Mine now.' ) ) );
	}
}
