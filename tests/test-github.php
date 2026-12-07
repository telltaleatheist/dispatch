<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\GitHub;
use Dispatch\Service\Projects;

/**
 * Dispatch reads GitHub (DSP-37) with a key kept in an option that is never autoloaded and never printed back
 * (decision #280), and each project lists the GitHub repos it watches. The key here is made up, and every GitHub
 * answer is faked: nothing in bin/test reaches GitHub.
 */
class Test_GitHub extends Dispatch_TestCase {

	/** Made up, built from parts so nothing token-like sits in the repo. */
	private string $key;

	/** The requests Dispatch would have sent: url and headers. */
	private array $sent = array();

	/** The fake answers by path: array( code, body ). */
	private array $answers = array();

	private Actor $omar;

	public function set_up() {
		parent::set_up();
		$this->key  = 'github' . '_pat_' . 'FAKE' . str_repeat( 'x9', 20 );
		$this->omar = $this->owner( 'dispatch lead' );
		Projects::create( $this->omar, 'APP', 'Example App' );
		delete_option( GitHub::OPTION );
		add_filter( 'pre_http_request', array( $this, 'fake_github' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'fake_github' ), 10 );
		delete_option( GitHub::OPTION );
		parent::tear_down();
	}

	/** Stands in for GitHub: records the request and answers from $answers; any other host is refused. */
	public function fake_github( $pre, $args, $url ) {
		if ( false !== $pre ) {
			return $pre; // a test's own answer (a network error, say)
		}
		$this->assertStringStartsWith( 'https://api.github.com/', $url, 'Only GitHub\'s API is called.' );
		$this->sent[] = array( 'url' => $url, 'headers' => $args['headers'], 'method' => $args['method'] ?? 'GET' );
		$path         = substr( (string) wp_parse_url( $url, PHP_URL_PATH ), 1 );
		list( $code, $body ) = $this->answers[ $path ] ?? array( 404, array( 'message' => 'Not Found' ) );
		return array( 'headers' => array(), 'body' => wp_json_encode( $body ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}

	private function store_key(): void {
		add_option( GitHub::OPTION, $this->key, '', false );
	}

	/** The schema upgrade calls this too (Test_Schema checks it): a database change can't run inside this test's rollback. */
	public function test_the_key_is_kept_out_of_autoload_even_when_saved_with_it_on() {
		global $wpdb;
		update_option( GitHub::OPTION, $this->key, true ); // as `wp option add` without --autoload=no would
		GitHub::keep_out_of_autoload();
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM $wpdb->options WHERE option_name = %s", GitHub::OPTION ) );
		$this->assertContains( $autoload, array( 'no', 'off' ), 'The key loads on every page.' );
		$this->assertTrue( GitHub::has_key() );
	}

	public function test_a_read_sends_the_key_only_to_github_and_only_reads() {
		$this->store_key();
		$this->answers['rate_limit']                    = array( 200, array( 'resources' => array( 'core' => array( 'remaining' => 4999 ) ) ) );
		$this->answers['repos/octocat/mech3-re'] = array( 200, array( 'full_name' => 'octocat/mech3-re', 'private' => false ) );
		$this->answers['repos/octocat/secret']   = array( 404, array( 'message' => 'Not Found' ) );
		$check = GitHub::check( array( 'octocat/mech3-re', 'octocat/secret' ) );
		$this->assertSame( array( true, true, 4999 ), array( $check['key'], $check['works'], $check['remaining'] ) );
		$this->assertSame( array( 'readable' => true, 'private' => false ), $check['repos']['octocat/mech3-re'] );
		$this->assertFalse( $check['repos']['octocat/secret']['readable'] );
		$this->assertCount( 3, $this->sent );
		foreach ( $this->sent as $r ) {
			$this->assertSame( 'GET', $r['method'], 'Dispatch only reads GitHub.' );
			$this->assertSame( 'Bearer ' . $this->key, $r['headers']['Authorization'] );
			$this->assertStringNotContainsString( $this->key, $r['url'], 'The key went in a URL.' );
		}
		$this->assertStringNotContainsString( $this->key, wp_json_encode( $check ) );
	}

	public function test_with_no_key_nothing_is_sent() {
		$this->assertSame( array( 'key' => false, 'works' => false, 'remaining' => null, 'repos' => array() ), GitHub::check( array( 'o/r' ) ) );
		$this->refused( 'not_configured', fn() => GitHub::get( 'rate_limit' ) );
		$this->assertSame( array(), $this->sent );
	}

	public function test_the_key_never_appears_in_any_answer() {
		$this->store_key();
		// A refusal that echoes the key back, in plain and in base64, is cleaned before anyone sees it.
		$this->answers['rate_limit'] = array( 401, array( 'message' => 'Bad credentials: ' . $this->key . ' / ' . base64_encode( $this->key ) ) );
		$check = GitHub::check();
		$this->assertFalse( $check['works'] );
		$this->assertStringContainsString( 'GitHub answered 401: Bad credentials', $check['error'] );
		$this->assertStringNotContainsString( $this->key, wp_json_encode( $check ) );
		$this->assertStringNotContainsString( base64_encode( $this->key ), wp_json_encode( $check ) );
		$e = $this->refused( 'github', fn() => GitHub::get( 'rate_limit' ) );
		$this->assertStringNotContainsString( $this->key, $e->getMessage() );

		add_filter( 'pre_http_request', fn() => new WP_Error( 'http_request_failed', 'cURL error 28 for ' . $this->key ), 5 );
		$e = $this->refused( 'unreachable', fn() => GitHub::get( 'rate_limit' ) );
		$this->assertStringNotContainsString( $this->key, $e->getMessage() );

		// Everything an agent or a page reads about a project: none of it carries the key.
		wp_set_current_user( $this->omar->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch lead';
		Projects::update( $this->omar, 'APP', array( 'github_repos' => array( 'octocat/mech3-re' ) ) );
		$seen = '';
		foreach ( array( array( 'whoami', array() ), array( 'list_projects', array() ), array( 'get_briefing', array( 'project' => 'APP', 'full' => true ) ), array( 'get_guide', array() ), array( 'search', array( 'project' => 'APP', 'query' => 'github' ) ) ) as list( $tool, $in ) ) {
			$seen .= wp_json_encode( wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in ) );
		}
		$seen .= wp_json_encode( Abilities::tools() );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertStringContainsString( 'octocat\\/mech3-re', $seen, 'The answers were read.' );
		$this->assertStringNotContainsString( $this->key, $seen );
		$this->assertStringNotContainsString( 'x9x9x9x9', $seen );
	}

	public function test_a_project_lists_the_repos_it_watches_set_by_the_owner_or_lead() {
		$p = Projects::update( $this->omar, 'APP', array( 'github_repos' => array( 'octocat/mech3-re', 'git@github.com:OctoCat/SHOP-RE.git', 'https://github.com/octocat/mech3-re', ' ' ) ) );
		$this->assertSame( array( 'octocat/mech3-re', 'octocat/shop-re' ), $p['github_repos'], 'Each once, however written.' );
		$this->assertSame( array( 'a/b', 'c/d' ), Projects::update( $this->omar, 'APP', array( 'github_repos' => 'a/b, c/d' ) )['github_repos'] );
		$this->assertSame( array(), Projects::update( $this->omar, 'APP', array( 'github_repos' => array() ) )['github_repos'], 'An empty list watches none.' );

		$this->refused( 'invalid', fn() => Projects::update( $this->omar, 'APP', array( 'github_repos' => array( 'just-a-name' ) ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->omar, 'APP', array( 'github_repos' => array( 'https://gitlab.com/o/r' ) ) ) );
		$this->refused( 'invalid', fn() => Projects::update( $this->omar, 'APP', array( 'github_repos' => array_map( fn( $i ) => "o/r$i", range( 1, 21 ) ) ) ) );
		$this->refused( 'forbidden', fn() => Projects::update( $this->member(), 'APP', array( 'github_repos' => array( 'o/r' ) ) ) );
		$this->assertSame( array(), Projects::update( $this->omar, 'APP', array( 'name' => 'Example App' ) )['github_repos'] );

		wp_set_current_user( $this->omar->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'dispatch lead';
		$out = wp_get_ability( Abilities::ability_name( 'update_project' ) )->execute( array( 'project' => 'APP', 'github_repos' => 'octocat/mech3-re, octocat/shop-re' ) );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( array( 'octocat/mech3-re', 'octocat/shop-re' ), $out['github_repos'], 'The update_project tool sets it.' );
	}
}
