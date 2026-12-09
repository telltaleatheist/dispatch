<?php
use Dispatch\Actor;
use Dispatch\Schema;
use Dispatch\Service\Docs;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Search;
use Dispatch\Service\Stories;

/**
 * One search across stories, docs and notes.
 *
 * MariaDB's full-text index only sees committed rows, and every test runs inside a transaction that is rolled back.
 * So these tests commit their data, and delete it again afterwards.
 */
class Test_Search extends Dispatch_TestCase {

	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$owner     = $this->owner();
		$this->dev = $this->member( 'app dev 1' );
		Projects::create( $owner, 'SHOP', 'Web Shop' );
		Projects::create( $owner, 'SITE', 'example.org' );

		Notes::add( $this->dev, 'SITE', 'GitHub token for the ledger', 'A fine-grained token with read access to the release repos. It lives in wp-config as GITHUB_LEDGER_TOKEN, never in the repo.', 'github, token' );
		Notes::add( $this->dev, 'SITE', 'Reloading nginx', 'After uploading theme files run systemctl reload nginx, or the open_file_cache serves stale copies.', 'deploy' );
		Docs::update( $this->dev, 'SITE', 'connect-to-the-site', 'Use ssh devbox for the siteuser user and ssh devbox-root for root work. The site root is under web/.', '', 'How to connect to the site' );
		Stories::add( $this->dev, 'SITE', 'Rotate the GitHub token before it expires', 'The ledger token expires in March.' );
		Stories::add( $this->dev, 'SHOP', 'Lancemate AI stalls', 'The ai timer stops for a minute on c3m2.' );
		Notes::add( $this->dev, 'SHOP', 'GitHub token in SHOP too', 'Another project: must not show up in SITE searches.' );

		global $wpdb;
		$wpdb->query( 'COMMIT' );
	}

	public function tear_down() {
		global $wpdb;
		foreach ( Schema::TABLES as $t ) {
			$wpdb->query( 'DELETE FROM ' . Schema::table( $t ) );
		}
		$wpdb->query( 'COMMIT' );
		parent::tear_down();
	}

	public function test_search_finds_a_story_by_what_we_know_about_it() {
		$key = Stories::add( $this->dev, 'SHOP', 'Mechs walk through walls' )['key'];
		\Dispatch\Service\Knowledge::update( $this->dev, $key, 'The collision grid is built before the terrain loads, in build_cgrid; the fix belongs in level_init.' );
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		foreach ( array( 'collision grid', 'cgrid' ) as $q ) { // full text, then the substring fallback
			$hits = Search::run( $this->dev, 'SHOP', $q );
			$this->assertSame( array( $key ), array_column( $hits, 'ref' ), $q );
			$this->assertStringContainsString( 'build_cgrid', $hits[0]['snippet'], 'The snippet comes from what we know.' );
		}
	}

	public function test_one_search_finds_notes_docs_and_stories_best_first() {
		$hits = Search::run( $this->dev, 'SITE', 'github token' );
		$kinds = array_column( $hits, 'kind' );
		sort( $kinds );
		$this->assertSame( array( 'note', 'story' ), array_values( array_unique( $kinds ) ) );
		$this->assertSame( array( 1.0, 1.0 ), array( (float) $hits[0]['score'], (float) $hits[1]['score'] ), 'The best of each kind should score 1.' );
		$notes = array_values( array_filter( $hits, fn( $h ) => 'note' === $h['kind'] ) );
		$this->assertSame( 'GitHub token for the ledger', $notes[0]['title'] );
		$this->assertContains( 'SITE-1', array_column( $hits, 'ref' ) );
		$this->assertNotContains( 'GitHub token in SHOP too', array_column( $hits, 'title' ), 'A search leaked into another project.' );
		$this->assertGreaterThan( 0, $hits[0]['score'] );

		$doc = Search::run( $this->dev, 'SITE', 'connect ssh root' );
		$this->assertSame( array( 'doc', 'connect-to-the-site' ), array( $doc[0]['kind'], $doc[0]['ref'] ) );
	}

	public function test_short_and_common_words_fall_back_to_a_substring_search() {
		// "ai" is too short for the full-text index.
		$hits = Search::run( $this->dev, 'SHOP', 'ai' );
		$this->assertSame( array( 'SHOP-1' ), array_column( $hits, 'ref' ) );
		$this->assertSame( 0.0, (float) $hits[0]['score'] );
		$this->assertSame( array(), Search::run( $this->dev, 'SHOP', 'zz nothing like this' ) );
	}

	public function test_kinds_narrow_the_search_and_tags_count() {
		$this->assertSame( array( 'note' ), array_values( array_unique( array_column( Search::run( $this->dev, 'SITE', 'github token', array( 'note' ) ), 'kind' ) ) ) );
		$this->assertSame( 'Reloading nginx', Search::run( $this->dev, 'SITE', 'deploy' )[0]['title'], 'A tag should be searchable.' );
		$this->refused( 'invalid', fn() => Search::run( $this->dev, 'SITE', 'x', array( 'emails' ) ) );
		$this->refused( 'invalid', fn() => Search::run( $this->dev, 'SITE', '   ' ) );
	}

	public function test_an_experiment_is_found_by_its_title_or_its_notes_with_its_epic() { // DSP-237
		Stories::add( $this->dev, 'SITE', 'Page speed', '', 'epic' ); // SITE-2
		\Dispatch\Service\Experiments::add( $this->dev, 'SITE', 'SITE-2', 'Brotli compression on the theme', 'Pages came back a third smaller.' );
		global $wpdb;
		$wpdb->query( 'COMMIT' );
		$hit = Search::run( $this->dev, 'SITE', 'brotli' )[0];
		$this->assertSame( array( 'experiment', 'E1', 'SITE-2' ), array( $hit['kind'], $hit['ref'], $hit['epic'] ) );
		$this->assertSame( 'Brotli compression on the theme', Search::run( $this->dev, 'SITE', 'smaller pages', array( 'experiment' ) )[0]['title'], 'Its notes are searched too.' );
		$this->assertSame( array(), Search::run( $this->dev, 'SITE', 'brotli', array( 'note' ) ), 'kinds leaves experiments out.' );
		$this->assertSame( array(), Search::run( $this->dev, 'SHOP', 'brotli' ), 'Only in its own project.' );
	}

	public function test_the_snippet_shows_the_words_in_context() {
		$s = Search::snippet( str_repeat( 'filler words here. ', 30 ) . 'The open_file_cache serves stale copies.' . str_repeat( ' more filler.', 30 ), 'stale' );
		$this->assertStringContainsString( 'serves stale copies', $s );
		$this->assertStringStartsWith( '...', $s );
		$this->assertStringEndsWith( '...', $s );
		$this->assertLessThanOrEqual( 206, mb_strlen( $s ) );
	}
}
