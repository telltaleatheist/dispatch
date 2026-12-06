<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Schema;
use Dispatch\Service\Docs;
use Dispatch\Service\Knowledge;
use Dispatch\Service\Meaning;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Search;
use Dispatch\Service\Stories;

/**
 * Search by meaning (DSP-187), with a stub in place of llama-server: it gives words of one family (car, automobile,
 * vehicle) the same direction, so a query finds what shares no word with it. Writes never call it; the scheduled
 * job embeds what changed; a ranking blends words and meaning with the words' matches first; with the server off or
 * failing, search goes by words and says so.
 */
class Test_Meaning extends Dispatch_TestCase {

	/** Families of words that mean the same thing to the stub: each its own direction. */
	const FAMILIES = array(
		array( 'car', 'automobile', 'vehicle', 'truck' ),
		array( 'broken', 'stalls', 'fails', 'crash', 'dies' ),
		array( 'music', 'melody', 'song', 'tune' ),
		array( 'login', 'password', 'credentials', 'signin' ),
	);

	private Actor $lead;
	/** Texts the stub was asked to embed, in order. */
	private array $asked = array();
	private bool $down   = false;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'bt lead' );
		Projects::create( $this->lead, 'MW3', 'MechWarrior 3' );
		$this->asked   = array();
		Meaning::reset();
		Meaning::$stub = function ( array $texts ) {
			if ( $this->down ) {
				throw new \RuntimeException( 'Connection refused' );
			}
			foreach ( $texts as $t ) {
				if ( str_contains( $t, 'POISON' ) ) {
					throw new \RuntimeException( 'llama-server answered 500' );
				}
			}
			array_push( $this->asked, ...$texts );
			return array_map( array( self::class, 'vector' ), $texts );
		};
	}

	public function tear_down() {
		Meaning::$stub = null;
		Meaning::reset();
		delete_option( Meaning::OPTION );
		parent::tear_down();
	}

	/** The stub's vector: each family's words point one way; any other word a little its own way. */
	public static function vector( string $text ): array {
		$v = array_fill( 0, Meaning::DIMS, 0.0 );
		$text = preg_replace( '/^search_(query|document): /', '', $text );
		foreach ( preg_split( '/[^a-z0-9]+/', strtolower( $text ), -1, PREG_SPLIT_NO_EMPTY ) as $w ) {
			$family = null;
			foreach ( self::FAMILIES as $i => $words ) {
				if ( in_array( $w, $words, true ) ) {
					$family = $i;
				}
			}
			if ( null !== $family ) {
				for ( $d = 0; $d < 8; $d++ ) { // spread over several numbers, so the bit pass sees it too
					$v[ $family * 8 + $d ] += 1.0;
				}
			} else {
				$v[ 40 + crc32( $w ) % ( Meaning::DIMS - 40 ) ] += 0.3;
			}
		}
		$v[ Meaning::DIMS - 1 ] += 0.01; // never all zero
		return $v;
	}

	private function call( string $tool, array $in ): array {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'bt lead';
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		return $out;
	}

	/** Sets when everything was last embedded. */
	private function embedded_at( int $when ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . Schema::table( 'embeddings' ) . ' SET embedded_at = %s', gmdate( 'Y-m-d H:i:s', $when ) ) );
	}

	private function refs( array $results ): array {
		return array_column( $results, 'ref' );
	}

	public function test_search_finds_by_meaning_what_shares_no_word_with_the_query() {
		Stories::add( $this->lead, 'MW3', 'Automobile stalls on the hill', 'Happens in mission 4.' );
		Stories::add( $this->lead, 'MW3', 'Melody for the menu screen' );
		Stories::add( $this->lead, 'MW3', 'Password reset email' );
		Notes::add( $this->lead, 'MW3', 'The credits tune', 'Kept in assets/audio.' );
		$this->assertSame( array(), $this->call( 'search', array( 'project' => 'MW3', 'query' => 'car broken' ) )['results'], 'Not embedded yet: nothing shares a word.' );

		$this->assertGreaterThanOrEqual( 4, Meaning::work() );
		$out = $this->call( 'search', array( 'project' => 'MW3', 'query' => 'car broken' ) );
		$this->assertSame( array( 'MW3-1' ), $this->refs( $out['results'] ), 'Found by meaning alone, and only what is close.' );
		$this->assertArrayNotHasKey( 'by', $out, 'By meaning: no note.' );
		$this->assertSame( array( 'note' ), array_column( $this->call( 'search', array( 'project' => 'MW3', 'query' => 'song', 'kinds' => array( 'note' ) ) )['results'], 'kind' ), 'Notes too.' );
		$this->assertSame( array( 'MW3-2' ), $this->refs( $this->call( 'search', array( 'project' => 'MW3', 'query' => 'song', 'kinds' => array( 'story' ) ) )['results'] ) );
		$this->assertStringStartsWith( 'search_query: ', end( $this->asked ), 'A query is embedded as one.' );
		$this->assertContains( "search_document: Automobile stalls on the hill\nHappens in mission 4.", $this->asked, 'A story as a document: its title, then the rest.' );
	}

	public function test_an_exact_word_or_key_still_comes_first() {
		Stories::add( $this->lead, 'MW3', 'Automobile stalls on the hill' );
		Stories::add( $this->lead, 'MW3', 'Car door rattles' );
		Stories::add( $this->lead, 'MW3', 'Menu screen' );
		Meaning::work();
		$this->assertSame( array( 'MW3-2', 'MW3-1' ), $this->refs( $this->call( 'search', array( 'project' => 'MW3', 'query' => 'car', 'kinds' => array( 'story' ) ) )['results'] ), 'The word\'s match, then the one by meaning.' );
		$this->assertSame( array( 'MW3-3', 'MW3-2', 'MW3-1' ), $this->refs( $this->call( 'search', array( 'project' => 'MW3', 'query' => 'mw3-3 car', 'kinds' => array( 'story' ) ) )['results'] ), 'A key named comes first.' );
	}

	public function test_writes_never_wait_on_it_and_the_job_embeds_only_what_changed() {
		Stories::add( $this->lead, 'MW3', 'Automobile stalls' );
		Stories::edit( $this->lead, 'MW3-1', null, 'On the hill.', 'More.' );
		Notes::add( $this->lead, 'MW3', 'The credits tune', 'Kept in assets/audio.' );
		Docs::update( $this->lead, 'MW3', 'vision', 'A mech game.' );
		$this->assertSame( array(), $this->asked, 'No write called llama-server.' );

		$n = Meaning::work();
		$this->assertGreaterThanOrEqual( 4, $n, 'The story, the note and the doc at least.' );
		$this->assertCount( $n, $this->asked, 'The job did.' );
	}

	public function test_the_job_embeds_new_and_changed_text_once() {
		Stories::add( $this->lead, 'MW3', 'Automobile stalls' );
		$first = Meaning::work();
		$this->assertGreaterThanOrEqual( 1, $first );
		$this->assertSame( 0, Meaning::work(), 'Nothing changed: nothing embedded.' );

		// Written an hour ago and embedded a minute ago: only the edit (updated_at) says it changed.
		Db::update( 'stories', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ), array( 'number' => 1 ) );
		$this->embedded_at( time() - 60 );
		Stories::edit( $this->lead, 'MW3-1', null, 'On the hill.', 'More.' );
		$this->assertSame( 1, Meaning::work(), 'The body changed.' );
		Knowledge::update( $this->lead, 'MW3-1', 'The gearbox model is wrong.' );
		$this->assertSame( 1, Meaning::work(), 'What we know changed.' );
		$this->assertStringContainsString( 'The gearbox model is wrong.', end( $this->asked ) );
		Db::update( 'stories', array( 'updated_at' => Db::now() ), array( 'number' => 1 ) );
		$this->assertSame( 0, Meaning::work(), 'Touched but the same text: not again.' );

		global $wpdb;
		$wpdb->query( 'UPDATE ' . Schema::table( 'embeddings' ) . " SET model = 'older-model'" );
		$this->embedded_at( time() + 3600 ); // after every change: only the model says to embed again
		$this->assertSame( $first, Meaning::work(), 'A new model embeds everything again.' );
	}

	public function test_list_stories_query_finds_by_meaning_with_the_words_matches_first() {
		Stories::add( $this->lead, 'MW3', 'Automobile stalls on the hill' );
		Stories::add( $this->lead, 'MW3', 'Car door rattles' );
		Stories::add( $this->lead, 'MW3', 'Menu screen' );
		Meaning::work();
		$out = $this->call( 'list_stories', array( 'project' => 'MW3', 'query' => 'car' ) );
		$this->assertSame( array( 'MW3-2', 'MW3-1' ), array_column( $out['stories'], 'key' ) );
		$this->assertSame( 2, $out['total'] );
		$this->assertArrayNotHasKey( 'by', $out );
		$by_meaning = $this->call( 'list_stories', array( 'project' => 'MW3', 'query' => 'vehicle', 'limit' => 1 ) );
		$this->assertSame( array( 1, 2, 1 ), array( count( $by_meaning['stories'] ), $by_meaning['total'], $by_meaning['next_offset'] ), 'No word in common: both by meaning, paged.' );
	}

	public function test_without_the_server_it_goes_by_words_and_says_so() {
		Stories::add( $this->lead, 'MW3', 'Automobile stalls on the hill' );
		Stories::add( $this->lead, 'MW3', 'Car door rattles' );
		Meaning::work();
		$this->down = true;
		$out        = $this->call( 'search', array( 'project' => 'MW3', 'query' => 'car', 'kinds' => array( 'story' ) ) );
		$this->assertSame( array( 'MW3-2' ), $this->refs( $out['results'] ), 'Its words still find it.' );
		$this->assertSame( Meaning::WORDS_ONLY, $out['by'] );
		$list = $this->call( 'list_stories', array( 'project' => 'MW3', 'query' => 'car' ) );
		$this->assertSame( array( array( 'MW3-2' ), Meaning::WORDS_ONLY ), array( array_column( $list['stories'], 'key' ), $list['by'] ) );
		$this->assertArrayNotHasKey( 'by', $this->call( 'list_stories', array( 'project' => 'MW3' ) ), 'No query: nothing to say.' );
		Stories::add( $this->lead, 'MW3', 'Song for the hangar' );
		$thrown = null;
		try {
			Meaning::work();
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage();
		}
		$this->assertSame( 'Connection refused', $thrown, 'The run stops.' );
		$this->assertSame( 0, Meaning::progress()['story']['refused'], 'Rather than marking what it couldn\'t reach as refused.' );

		Meaning::$stub = null; // off: no address set
		$this->assertSame( Meaning::WORDS_ONLY, $this->call( 'search', array( 'project' => 'MW3', 'query' => 'car' ) )['by'] );
		$this->assertSame( 0, Meaning::work() );
	}

	public function test_a_text_the_server_refuses_is_kept_without_a_vector_until_it_changes() {
		Stories::add( $this->lead, 'MW3', 'Automobile stalls' );
		Stories::add( $this->lead, 'MW3', 'POISON in the body' );
		Stories::add( $this->lead, 'MW3', 'Car door rattles' );
		Meaning::work();
		$p = Meaning::progress( (int) Projects::row( $this->lead, 'MW3' )['id'] )['story'];
		$this->assertSame( 1, $p['refused'] );
		$this->assertSame( $p['total'] - 1, $p['embedded'] );
		$asked = count( $this->asked );
		Meaning::work();
		$this->assertSame( $asked, count( $this->asked ), 'Not asked again while the text is the same.' );
		Stories::edit( $this->lead, 'MW3-2', 'Fixed text', 'Now fine.', 'Reworded.' );
		$this->assertSame( 1, Meaning::work() );
	}

	public function test_thirty_thousand_rank_in_well_under_a_second() {
		global $wpdb;
		$pid   = (int) Projects::row( $this->lead, 'MW3' )['id'];
		$table = Schema::table( 'embeddings' );
		$vec   = bin2hex( pack( 'g*', ...array_fill( 0, Meaning::DIMS, 0.036 ) ) );
		for ( $chunk = 0; $chunk < 30; $chunk++ ) {
			$values = array();
			for ( $i = 1; $i <= 1000; $i++ ) {
				$id       = $chunk * 1000 + $i + 1000000;
				$values[] = "('story', $id, $pid, '" . Meaning::MODEL . "', '', UNHEX('" . bin2hex( random_bytes( 96 ) ) . "'), " . ( $i <= 10 ? "UNHEX('$vec')" : "UNHEX('3d000000')" ) . ', NOW())';
			}
			$wpdb->query( "INSERT INTO $table (kind, object_id, project_id, model, hash, bits, vec, embedded_at) VALUES " . implode( ',', $values ) );
		}
		$real = Meaning::embed( array( 'search_document: Automobile stalls' ) )[0]; // one real one among them
		$wpdb->query( $wpdb->prepare( "INSERT INTO $table (kind, object_id, project_id, model, hash, bits, vec, embedded_at) VALUES ('story', 2000000, %d, %s, '', UNHEX(%s), UNHEX(%s), NOW())", $pid, Meaning::MODEL, bin2hex( Meaning::bits( $real ) ), bin2hex( pack( 'g*', ...$real ) ) ) );
		$t     = microtime( true );
		$found = Meaning::ranked( $pid, 'car broken', array( 'story' ), 20 );
		$took  = microtime( true ) - $t;
		$this->assertSame( array( 2000000 ), array_column( $found, 'id' ), 'The bit pass kept the close one among 30,000.' );
		$this->assertLessThan( 1.0, $took, 'The bit pass and the full pass over 30,000 vectors.' );
	}
}
