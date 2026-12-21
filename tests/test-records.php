<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Schema;
use Dispatch\Service\Friends;
use Dispatch\Service\Projects;
use Dispatch\Service\Records;
use Dispatch\Service\Search;
use Dispatch\Service\Stories;

/**
 * Records (DSP-249, replacing Experiments, DSP-233): a project's type and statuses; a title, status and running notes,
 * numbered per project, never clocked; one may sit under another, be linked to others, and be under an epic.
 */
class Test_Records extends Dispatch_TestCase {

	private Actor $ann;

	public function set_up() {
		parent::set_up();
		$this->ann = $this->owner( 'ann lead' );
		Projects::create( $this->ann, 'SHOP', 'Web Shop' );
		Stories::add( $this->ann, 'SHOP', 'Checkout tuning', '', 'epic' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function tool( string $name, array $in ) {
		wp_set_current_user( $this->ann->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'ann lead';
		return wp_get_ability( Abilities::ability_name( $name ) )->execute( $in );
	}

	public function test_a_record_is_added_with_the_first_status_and_its_notes_only_grow() {
		$r = Records::add( $this->ann, 'SHOP', array( 'title' => 'One-page checkout', 'note' => 'Baseline: 3 steps.', 'epic' => 'SHOP-1' ) );
		$this->assertSame( array( 'R1', 'Open', 'SHOP-1', 1, 'Record' ), array( $r['id'], $r['status'], $r['epic'], $r['entries'], $r['type'] ) );
		$this->assertMatchesRegularExpression( '/^\*\*.+, ann lead:\*\* Baseline: 3 steps\.$/', $r['notes'], 'Dated and signed.' );
		$r = Records::change( $this->ann, 'SHOP', 1, array( 'note' => 'Fewer drop-offs, but slower.', 'status' => 'done' ) );
		$this->assertSame( array( 2, 'Done' ), array( $r['entries'], $r['status'] ) );
		$this->assertStringContainsString( 'Baseline: 3 steps.', $r['notes'], 'Nothing written over.' );
		$this->assertSame( 'R2', Records::add( $this->ann, 'SHOP', array( 'title' => 'Guest checkout' ) )['id'], 'Numbered in the project; an epic is not needed.' );
		$this->assertNull( Records::get( $this->ann, 'SHOP', 2 )['epic'] );
		$this->assertStringContainsString( 'Open, Done', $this->refused( 'invalid', fn() => Records::change( $this->ann, 'SHOP', 2, array( 'status' => 'Sold' ) ) )->getMessage() );
		$this->refused( 'invalid', fn() => Records::add( $this->ann, 'SHOP', array( 'title' => ' ' ) ) );
		$this->assertStringContainsString( 'no record R9 in SHOP', $this->refused( 'not_found', fn() => Records::get( $this->ann, 'SHOP', 9 ) )->getMessage() );
		$this->assertSame( '0', Db::value( "SELECT COUNT(*) FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE p.pkey = 'SHOP' AND s.type <> 'epic'" ), 'No story made.' );
	}

	public function test_the_project_names_its_type_and_sets_its_statuses_and_one_in_use_stays() {
		$set = Records::settings( $this->ann, 'SHOP', array( 'type' => 'Item', 'statuses' => 'To research, Researched, Scanned, Uploaded, Sold', 'tracking' => true ) );
		$this->assertSame( array( 'Item', array( 'To research', 'Researched', 'Scanned', 'Uploaded', 'Sold' ), true ), array( $set['type'], $set['statuses'], $set['tracking'] ) );
		Records::add( $this->ann, 'SHOP', array( 'title' => 'Gould, History of Freemasonry' ) );
		Records::add( $this->ann, 'SHOP', array( 'title' => 'Paine, Age of Reason', 'status' => 'scanned' ) );
		$this->assertSame( array( 'To research' => 1, 'Researched' => 0, 'Scanned' => 1, 'Uploaded' => 0, 'Sold' => 0 ), Records::counts( Projects::row( $this->ann, 'SHOP' ) ) );
		$this->assertStringContainsString( '1 record is Scanned', $this->refused( 'in_use', fn() => Records::settings( $this->ann, 'SHOP', array( 'statuses' => array( 'To research', 'Sold' ) ) ) )->getMessage() );
		Records::settings( $this->ann, 'SHOP', array( 'statuses' => array( 'To research', 'SCANNED', 'Sold' ) ) );
		$this->assertSame( 'SCANNED', Records::get( $this->ann, 'SHOP', 2 )['status'], 'The same status in another case: the records follow.' );
		$this->assertStringContainsString( "no item R9", $this->refused( 'not_found', fn() => Records::get( $this->ann, 'SHOP', 9 ) )->getMessage() );

		$bea = $this->member( 'bea dev' );
		Projects::share( $this->ann, 'SHOP', (string) get_userdata( $bea->user_id )->user_login );
		$this->refused( 'forbidden', fn() => Records::settings( $bea, 'SHOP', array( 'type' => 'Thing' ) ) );
		$out = $this->tool( 'update_project', array( 'project' => 'SHOP', 'records' => array( 'type' => 'Record' ) ) );
		$this->assertSame( 'Record', $out['records']['type'], 'update_project sets them; Record is the default again.' );
	}

	public function test_one_sits_under_another_and_links_go_both_ways() {
		Records::add( $this->ann, 'SHOP', array( 'title' => 'History of Freemasonry, Vols. I-IV', 'epic' => 'SHOP-1' ) );
		Records::add( $this->ann, 'SHOP', array( 'title' => 'Vol. I', 'parent' => 'R1' ) ); // its parent's epic
		Records::add( $this->ann, 'SHOP', array( 'title' => 'Vol. II', 'parent' => 1, 'link' => array( 'R2' ) ) );
		$top = Records::get( $this->ann, 'SHOP', 1 );
		$this->assertSame( array( array( 'R2', 'R3' ), 'SHOP-1' ), array( array_column( $top['under_it'], 'id' ), Records::get( $this->ann, 'SHOP', 2 )['epic'] ) );
		$this->assertSame( array( 'R3' ), Records::get( $this->ann, 'SHOP', 2 )['links'], 'Linked either way round.' );
		$this->refused( 'invalid', fn() => Records::change( $this->ann, 'SHOP', 1, array( 'parent' => 'R2' ) ) );
		Records::tool( $this->ann, array( 'project' => 'SHOP', 'id' => 'R3', 'parent' => '0', 'link' => '-R2', 'epic' => '0' ) );
		$r3 = Records::get( $this->ann, 'SHOP', 3 );
		$this->assertSame( array( null, array(), null ), array( $r3['parent'], $r3['links'], $r3['epic'] ) );
		$this->assertSame( array( 'R2' ), array_column( Records::list( $this->ann, 'SHOP', array( 'parent' => 'R1' ) )['records'], 'id' ), 'Listed by parent.' );
		$this->assertSame( 1, Records::list( $this->ann, 'SHOP' )['records'][0]['under_it'], 'A list row counts what sits under it.' );
	}

	public function test_the_tool_adds_changes_reads_and_lists_and_the_old_experiment_tool_points_to_it() {
		$this->assertSame( 'R1', $this->tool( 'record', array( 'project' => 'SHOP', 'title' => 'Bigger buttons', 'epic' => 'SHOP-1' ) )['id'] );
		$this->assertSame( 1, $this->tool( 'record', array( 'project' => 'SHOP', 'id' => 'E1', 'note' => 'Clicks up 4%.' ) )['entries'], 'E1, an experiment\'s number, finds R1.' );
		$this->assertStringContainsString( 'Clicks up 4%.', $this->tool( 'record', array( 'project' => 'SHOP', 'id' => 'R1' ) )['notes'] );
		$list = $this->tool( 'record', array( 'project' => 'SHOP' ) );
		$this->assertSame( array( 1, 'R1', 'Record', array( 'Open', 'Done' ) ), array( $list['total'], $list['records'][0]['id'], $list['type'], $list['statuses'] ) );
		$this->assertStringContainsString( 'Clicks up 4%.', $list['records'][0]['last'], 'The list has each one\'s last entry.' );
		$this->assertArrayNotHasKey( 'experiment', Abilities::tools() );
		$this->assertSame( 3, Abilities::TOOLS_VERSION );
		$e = $this->tool( 'experiment', array( 'project' => 'SHOP' ) );
		$this->assertInstanceOf( WP_Error::class, $e );
		$this->assertStringContainsString( 'use record(', $e->get_error_message() );
	}

	public function test_a_list_pages_and_sorts_by_status_title_and_number() {
		Records::settings( $this->ann, 'SHOP', array( 'statuses' => array( 'Planned', 'Running', 'Done' ) ) );
		foreach ( array( 'Charlie' => 'Done', 'Alpha' => 'Running', 'Bravo' => 'Planned' ) as $t => $st ) {
			Records::add( $this->ann, 'SHOP', array( 'title' => $t, 'status' => $st ) );
		}
		$ids = fn( array $in ) => array_column( Records::list( $this->ann, 'SHOP', $in )['records'], 'title' );
		$this->assertSame( array( 'Charlie', 'Alpha', 'Bravo' ), $ids( array() ), 'By number.' );
		$this->assertSame( array( 'Alpha', 'Bravo', 'Charlie' ), $ids( array( 'sort' => 'title' ) ) );
		$this->assertSame( array( 'Charlie', 'Alpha', 'Bravo' ), $ids( array( 'sort' => '-status' ) ), 'By the statuses\' order.' );
		$this->assertSame( array( 'Charlie', 'Alpha' ), $ids( array( 'where' => 'status >= Running', 'sort' => 'status desc' ) ) );
		$this->assertSame( array( 'Bravo' ), $ids( array( 'where' => 'title ~ rav' ) ) );
		$page = Records::list( $this->ann, 'SHOP', array( 'limit' => 2 ) );
		$this->assertSame( array( 3, 2 ), array( $page['total'], $page['next_offset'] ) );
		$this->assertSame( array( 'Bravo' ), array_column( Records::list( $this->ann, 'SHOP', array( 'limit' => 2, 'offset' => 2 ) )['records'], 'title' ) );
	}

	public function test_search_finds_a_record_by_title_notes_or_fields() {
		Records::add( $this->ann, 'SHOP', array( 'title' => 'Brotli compression on the theme', 'note' => 'Pages came back a third smaller.', 'epic' => 'SHOP-1' ) );
		$hit = Search::run( $this->ann, 'SHOP', 'brotli', array( 'experiment' ) )[0];
		$this->assertSame( array( 'record', 'R1', 'SHOP-1', 'Open' ), array( $hit['kind'], $hit['ref'], $hit['epic'], $hit['status'] ) );
		$this->assertSame( 'Brotli compression on the theme', Search::run( $this->ann, 'SHOP', 'smaller pages', array( 'record' ) )[0]['title'], 'Its notes are searched too.' );
		$this->assertSame( array(), Search::run( $this->ann, 'SHOP', 'brotli', array( 'note' ) ), 'kinds leaves records out.' );
	}

	public function test_a_project_you_can_t_see_has_none_and_a_friend_only_reads() {
		add_filter( 'pre_option_dispatch_shared_with', fn() => 'friends', 20 );
		$bea = $this->member( 'bea dev' );
		$cal = $this->member( 'cal dev' );
		wp_update_user( array( 'ID' => $bea->user_id, 'user_email' => 'bea@example.com' ) );
		Projects::create( $cal, 'WIKI', 'Team Wiki', '', false );
		Records::add( $cal, 'WIKI', array( 'title' => 'Stemming on' ) );
		$this->refused( 'not_found', fn() => Records::list( $bea, 'WIKI' ) );
		Friends::ask( $cal, 'bea@example.com' );
		Friends::answer( $bea, Friends::asked( $bea )[0]['id'], true );
		$this->assertSame( 'Stemming on', Records::list( $bea, 'WIKI' )['records'][0]['title'] );
		$this->refused( 'read_only', fn() => Records::change( $bea, 'WIKI', 1, array( 'note' => 'Mine now.' ) ) );
	}

	public function test_experiments_become_records_once_with_their_numbers_parents_epics_notes_and_links() {
		global $wpdb;
		$exp   = Schema::table( 'experiments' );
		$links = Schema::table( 'experiment_links' );
		$wpdb->query( "CREATE TABLE $exp (id bigint(20) unsigned NOT NULL AUTO_INCREMENT, project_id bigint(20) unsigned NOT NULL, number int(10) unsigned NOT NULL, epic_id bigint(20) unsigned NOT NULL, parent_id bigint(20) unsigned NOT NULL DEFAULT 0, title varchar(200) NOT NULL, notes longtext NOT NULL, created_by_user bigint(20) unsigned NOT NULL, created_by_agent varchar(100) NOT NULL DEFAULT '', created_at datetime NOT NULL, updated_at datetime NOT NULL, PRIMARY KEY (id))" ); // phpcs:ignore
		$wpdb->query( "CREATE TABLE $links (a_id bigint(20) unsigned NOT NULL, b_id bigint(20) unsigned NOT NULL, PRIMARY KEY (a_id,b_id))" ); // phpcs:ignore
		$pid  = (int) Projects::row( $this->ann, 'SHOP' )['id'];
		$epic = (int) Stories::row( $this->ann, 'SHOP-1' )['id'];
		Records::settings( $this->ann, 'SHOP', array( 'statuses' => array( 'Tried', 'Kept' ) ) );
		$now = Db::now();
		foreach ( array( array( 900, 4, 0, 'Payment step', '**Dec 1, ann lead:** Baseline.' ), array( 901, 7, 900, 'Apple Pay first', '' ) ) as [ $id, $n, $parent, $title, $notes ] ) {
			$wpdb->insert( $exp, array( 'id' => $id, 'project_id' => $pid, 'number' => $n, 'epic_id' => $epic, 'parent_id' => $parent, 'title' => $title, 'notes' => $notes, 'created_by_user' => $this->ann->user_id, 'created_by_agent' => 'ann lead', 'created_at' => $now, 'updated_at' => $now ) );
		}
		$wpdb->insert( $links, array( 'a_id' => 900, 'b_id' => 901 ) );

		Records::carry_over_experiments();
		Records::carry_over_experiments(); // runs once: the tables are gone
		$r = Records::get( $this->ann, 'SHOP', 4 );
		$this->assertSame( array( 'R4', 'Payment step', 'Tried', 'SHOP-1', '**Dec 1, ann lead:** Baseline.', array( 'R7' ) ), array( $r['id'], $r['title'], $r['status'], $r['epic'], $r['notes'], $r['links'] ) );
		$this->assertSame( 'R4', Records::get( $this->ann, 'SHOP', 7 )['parent'] );
		$this->assertSame( 'R8', Records::add( $this->ann, 'SHOP', array( 'title' => 'Next' ) )['id'], 'Numbering goes on from them.' );
		$wpdb->suppress_errors( true );
		$this->assertNull( $wpdb->get_var( "SELECT COUNT(*) FROM $exp" ), 'The experiments tables are gone.' ); // phpcs:ignore
		$this->assertNull( $wpdb->get_var( "SELECT COUNT(*) FROM $links" ) ); // phpcs:ignore
		$wpdb->suppress_errors( false );
	}
}
