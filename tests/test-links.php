<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Estimates;
use Dispatch\Service\Links;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/**
 * A story's links to its work (DSP-38): commits, branches, PRs, issues, releases, test results and pages, on the
 * story and in get_story; check_in done takes the commit or branch, and warns (never refuses) without one.
 */
class Test_Links extends Dispatch_TestCase {

	private Actor $lead;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'dispatch lead' );
		$this->dev  = new Actor( $this->lead->user_id, 'dispatch dev 1' );
		Projects::create( $this->lead, 'DSP', 'Dispatch' );
		Projects::update( $this->lead, 'DSP', array( 'github_repos' => 'octocat/dispatch, octocat/other' ) );
		Stories::add( $this->lead, 'DSP', 'Links' );
		Estimates::triage( $this->lead, 'DSP-1', 'story', 'Done when linked.', '3', 'high', 'Small.', 'DSP-0' );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function tool( Actor $as, string $tool, array $in ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
	}

	public function test_each_kind_is_kept_in_one_form_with_the_page_it_opens() {
		$gh    = 'https://github.com/octocat/dispatch';
		$cases = array(
			array( 'commit', 'ABC1234', 'abc1234', "$gh/commit/abc1234" ),
			array( 'commit', 'https://github.com/Octocat/Other/commit/0123456789abcdef0123456789abcdef01234567', 'octocat/other@0123456789abcdef0123456789abcdef01234567', 'https://github.com/octocat/other/commit/0123456789abcdef0123456789abcdef01234567' ),
			array( 'commit', 'o/n@deadbee', 'o/n@deadbee', 'https://github.com/o/n/commit/deadbee' ),
			array( 'branch', 'dev1', 'dev1', "$gh/tree/dev1" ),
			array( 'branch', 'feature/links', 'feature/links', "$gh/tree/feature/links" ),
			array( 'branch', 'o/n:fix', 'o/n:fix', 'https://github.com/o/n/tree/fix' ),
			array( 'branch', "$gh/tree/dev1", 'octocat/dispatch:dev1', "$gh/tree/dev1" ),
			array( 'pr', '#12', '#12', "$gh/pull/12" ),
			array( 'pr', 'o/n#3', 'o/n#3', 'https://github.com/o/n/pull/3' ),
			array( 'pr', "$gh/pull/7", 'octocat/dispatch#7', "$gh/pull/7" ),
			array( 'issue', '#5', '#5', "$gh/issues/5" ),
			array( 'release', 'v1.2.0', 'v1.2.0', "$gh/releases/tag/v1.2.0" ),
			array( 'release', "$gh/releases/tag/v2", 'octocat/dispatch@v2', "$gh/releases/tag/v2" ),
			array( 'test', 'bin/test exit 0 (384 tests)', 'bin/test exit 0 (384 tests)', '' ),
			array( 'test', 'https://ci.example.org/run/9', 'https://ci.example.org/run/9', 'https://ci.example.org/run/9' ),
			array( 'url', 'https://example.org/notes', 'https://example.org/notes', 'https://example.org/notes' ),
		);
		foreach ( $cases as $i => list( $kind, $given, $kept, $url ) ) {
			$links = Links::link( $this->dev, 'DSP-1', $kind, $given )['links'];
			$this->assertSame( array( $kind, $kept, $url ), array( $links[ $i ]['kind'], $links[ $i ]['target'], $links[ $i ]['url'] ), "$kind $given" );
		}
		$this->assertSame( 'dispatch dev 1', $links[0]['by'] );
	}

	public function test_what_a_kind_does_not_take_is_refused_saying_what_it_takes() {
		foreach ( array( array( 'commit', 'not-a-hash' ), array( 'commit', 'abc12' ), array( 'pr', '12' ), array( 'issue', 'https://gitlab.com/o/n/issues/1' ), array( 'branch', 'a..b' ), array( 'branch', 'has space' ), array( 'url', 'javascript:alert(1)' ), array( 'url', 'example.org' ), array( 'test', '' ), array( 'blocked_by', 'not a key' ), array( 'tweet', 'x' ) ) as list( $kind, $target ) ) {
			$e = $this->refused( 'invalid', fn() => Links::link( $this->dev, 'DSP-1', $kind, $target ) );
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->assertStringContainsString( 'its hash (7 to 40 hex)', $this->refused( 'invalid', fn() => Links::link( $this->dev, 'DSP-1', 'commit', 'nope' ) )->getMessage() );
	}

	public function test_a_link_is_kept_once_its_note_updated_and_can_be_taken_off() {
		Links::link( $this->dev, 'DSP-1', 'commit', 'abc1234', 'first' );
		$links = Links::link( $this->dev, 'DSP-1', 'commit', 'ABC1234', 'the fix' )['links'];
		$this->assertCount( 1, $links );
		$this->assertSame( 'the fix', $links[0]['note'] );
		$this->assertSame( array(), Links::link( $this->dev, 'DSP-1', 'commit', 'abc1234', '', true )['links'] );
		$this->refused( 'not_found', fn() => Links::link( $this->dev, 'DSP-1', 'commit', 'abc1234', '', true ) );
		$this->refused( 'forbidden', fn() => Links::link( new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' ), 'DSP-1', 'commit', 'abc1234' ) );
	}

	public function test_get_story_and_the_story_page_show_the_links() {
		$this->tool( $this->dev, 'link', array( 'key' => 'DSP-1', 'kind' => 'pr', 'target' => '#12', 'note' => 'the change' ) );
		$story = $this->tool( $this->dev, 'get_story', array( 'key' => 'DSP-1' ) );
		$this->assertSame( array( 'pr', '#12', 'https://github.com/octocat/dispatch/pull/12', 'the change' ), array( $story['links'][0]['kind'], $story['links'][0]['target'], $story['links'][0]['url'], $story['links'][0]['note'] ) );

		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( $this->lead->user_id );
		$this->go_to( home_url( '/s/DSP-1/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( '<a href="https://github.com/octocat/dispatch/pull/12" rel="noopener noreferrer" target="_blank">#12</a>', $html );
		$this->assertStringContainsString( 'the change', $html );
	}

	public function test_check_in_done_links_its_commit_or_warns_without_one() {
		$this->tool( $this->dev, 'check_out', array( 'key' => 'DSP-1' ) );
		$this->tool( $this->dev, 'log_work', array( 'key' => 'DSP-1', 'body' => 'Did it.' ) );
		$out = $this->tool( $this->dev, 'check_in', array( 'key' => 'DSP-1', 'how' => 'pause', 'note' => 'Lunch.' ) );
		$this->assertArrayNotHasKey( 'warning', $out, 'Only a check-in done is warned.' );

		$this->tool( $this->dev, 'check_out', array( 'key' => 'DSP-1' ) );
		$out = $this->tool( $this->dev, 'check_in', array( 'key' => 'DSP-1', 'how' => 'done', 'note' => 'Done.' ) );
		$this->assertSame( 'review', $out['status'], 'Warned, not refused.' );
		$this->assertSame( Abilities::NO_CHANGE, $out['warning'] );

		Workflow::move( $this->lead, 'DSP-1', 'active', 'One more thing.' );
		$this->tool( $this->dev, 'check_out', array( 'key' => 'DSP-1' ) );
		$out = $this->tool( $this->dev, 'check_in', array( 'key' => 'DSP-1', 'how' => 'done', 'note' => 'Done now.', 'commit' => '1878f9b' ) );
		$this->assertArrayNotHasKey( 'warning', $out );
		$this->assertSame( array( 'commit', '1878f9b' ), array( Stories::get( $this->lead, 'DSP-1' )['links'][0]['kind'], Stories::get( $this->lead, 'DSP-1' )['links'][0]['target'] ) );

		Workflow::move( $this->lead, 'DSP-1', 'active', 'And another.' );
		$this->tool( $this->dev, 'check_out', array( 'key' => 'DSP-1' ) );
		$this->tool( $this->dev, 'check_in', array( 'key' => 'DSP-1', 'how' => 'done', 'note' => 'Done again.', 'commit' => 'dev1' ) );
		$this->assertSame( array( 'branch', 'dev1' ), array( Stories::get( $this->lead, 'DSP-1' )['links'][1]['kind'], Stories::get( $this->lead, 'DSP-1' )['links'][1]['target'] ), 'A name that isn\'t a hash is a branch.' );
	}

	public function test_a_bad_commit_on_check_in_is_refused_before_anything_changes() {
		$this->tool( $this->dev, 'check_out', array( 'key' => 'DSP-1' ) );
		$this->tool( $this->dev, 'log_work', array( 'key' => 'DSP-1', 'body' => 'Did it.' ) );
		$out = $this->tool( $this->dev, 'check_in', array( 'key' => 'DSP-1', 'how' => 'done', 'note' => 'Done.', 'commit' => 'has space' ) );
		$this->assertWPError( $out );
		$this->assertStringContainsString( 'A branch link is', $out->get_error_message() );
		$this->assertSame( 'active', Stories::get( $this->lead, 'DSP-1' )['status'], 'Checked in although its commit was refused.' );
	}
}
