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
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
		$this->asked   = array();
		Meaning::reset();
		remove_all_filters( Meaning::FILTER );
		add_filter( Meaning::FILTER, array( $this, 'filler' ), 10, 3 );
	}

	/** The fake filler in the dispatch_embed slot. */
	public function filler( $result, array $texts, string $purpose ) {
		if ( null !== $result ) {
			return $result;
		}
		if ( $texts && $this->down ) {
			throw new \RuntimeException( 'Connection refused' );
		}
		foreach ( $texts as $t ) {
			if ( str_contains( $t, 'POISON' ) ) {
				return new \WP_Error( 'refused', 'The embedder answered 500' );
			}
		}
		foreach ( $texts as $t ) {
			$this->asked[] = "$purpose: $t";
		}
		return array( 'model' => Meaning::MODEL, 'dims' => Meaning::DIMS, 'vectors' => array_map( array( self::class, 'vector' ), $texts ) );
	}

	public function tear_down() {
		remove_all_filters( Meaning::FILTER );
		Meaning::reset();
		delete_option( Meaning::OPTION );
		delete_option( Meaning::DOWNLOAD );
		parent::tear_down();
	}

	/** The stub's vector: each family's words point one way; any other word a little its own way. */
	public static function vector( string $text ): array {
		$v = array_fill( 0, Meaning::DIMS, 0.0 );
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
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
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
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls on the hill', 'Happens in mission 4.' );
		Stories::add( $this->lead, 'SHOP', 'Melody for the menu screen' );
		Stories::add( $this->lead, 'SHOP', 'Password reset email' );
		Notes::add( $this->lead, 'SHOP', 'The credits tune', 'Kept in assets/audio.' );
		$this->assertSame( array(), $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'car broken' ) )['results'], 'Not embedded yet: nothing shares a word.' );

		$this->assertGreaterThanOrEqual( 4, Meaning::work() );
		$out = $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'car broken' ) );
		$this->assertSame( array( 'SHOP-1' ), $this->refs( $out['results'] ), 'Found by meaning alone, and only what is close.' );
		$this->assertArrayNotHasKey( 'by', $out, 'By meaning: no note.' );
		$this->assertSame( array( 'note' ), array_column( $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'song', 'kinds' => array( 'note' ) ) )['results'], 'kind' ), 'Notes too.' );
		$this->assertSame( array( 'SHOP-2' ), $this->refs( $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'song', 'kinds' => array( 'story' ) ) )['results'] ) );
		$this->assertSame( 'query: song', end( $this->asked ), 'A query is embedded as one.' );
		$this->assertContains( "document: Automobile stalls on the hill\nHappens in mission 4.", $this->asked, 'A story as a document: its title, then the rest.' );
	}

	public function test_an_exact_word_or_key_still_comes_first() {
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls on the hill' );
		Stories::add( $this->lead, 'SHOP', 'Car door rattles' );
		Stories::add( $this->lead, 'SHOP', 'Menu screen' );
		Meaning::work();
		$this->assertSame( array( 'SHOP-2', 'SHOP-1' ), $this->refs( $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'car', 'kinds' => array( 'story' ) ) )['results'] ), 'The word\'s match, then the one by meaning.' );
		$this->assertSame( array( 'SHOP-3', 'SHOP-2', 'SHOP-1' ), $this->refs( $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'shop-3 car', 'kinds' => array( 'story' ) ) )['results'] ), 'A key named comes first.' );
	}

	public function test_writes_never_wait_on_it_and_the_job_embeds_only_what_changed() {
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls' );
		Stories::edit( $this->lead, 'SHOP-1', null, 'On the hill.', 'More.' );
		Notes::add( $this->lead, 'SHOP', 'The credits tune', 'Kept in assets/audio.' );
		Docs::update( $this->lead, 'SHOP', 'vision', 'A mech game.' );
		$this->assertSame( array(), $this->asked, 'No write called llama-server.' );

		$n = Meaning::work();
		$this->assertGreaterThanOrEqual( 4, $n, 'The story, the note and the doc at least.' );
		$this->assertCount( $n, $this->asked, 'The job did.' );
	}

	public function test_the_job_embeds_new_and_changed_text_once() {
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls' );
		$first = Meaning::work();
		$this->assertGreaterThanOrEqual( 1, $first );
		$this->assertSame( 0, Meaning::work(), 'Nothing changed: nothing embedded.' );

		// Written an hour ago and embedded a minute ago: only the edit (updated_at) says it changed.
		Db::update( 'stories', array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 3600 ) ), array( 'number' => 1 ) );
		$this->embedded_at( time() - 60 );
		Stories::edit( $this->lead, 'SHOP-1', null, 'On the hill.', 'More.' );
		$this->assertSame( 1, Meaning::work(), 'The body changed.' );
		Knowledge::update( $this->lead, 'SHOP-1', 'The gearbox model is wrong.' );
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
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls on the hill' );
		Stories::add( $this->lead, 'SHOP', 'Car door rattles' );
		Stories::add( $this->lead, 'SHOP', 'Menu screen' );
		Meaning::work();
		$out = $this->call( 'list_stories', array( 'project' => 'SHOP', 'query' => 'car' ) );
		$this->assertSame( array( 'SHOP-2', 'SHOP-1' ), array_column( $out['stories'], 'key' ) );
		$this->assertSame( 2, $out['total'] );
		$this->assertArrayNotHasKey( 'by', $out );
		$by_meaning = $this->call( 'list_stories', array( 'project' => 'SHOP', 'query' => 'vehicle', 'limit' => 1 ) );
		$this->assertSame( array( 1, 2, 1 ), array( count( $by_meaning['stories'] ), $by_meaning['total'], $by_meaning['next_offset'] ), 'No word in common: both by meaning, paged.' );
	}

	public function test_without_the_server_it_goes_by_words_and_says_so() {
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls on the hill' );
		Stories::add( $this->lead, 'SHOP', 'Car door rattles' );
		Meaning::work();
		$this->down = true;
		$out        = $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'car', 'kinds' => array( 'story' ) ) );
		$this->assertSame( array( 'SHOP-2' ), $this->refs( $out['results'] ), 'Its words still find it.' );
		$this->assertSame( Meaning::WORDS_ONLY, $out['by'] );
		$list = $this->call( 'list_stories', array( 'project' => 'SHOP', 'query' => 'car' ) );
		$this->assertSame( array( array( 'SHOP-2' ), Meaning::WORDS_ONLY ), array( array_column( $list['stories'], 'key' ), $list['by'] ) );
		$this->assertArrayNotHasKey( 'by', $this->call( 'list_stories', array( 'project' => 'SHOP' ) ), 'No query: nothing to say.' );
		Stories::add( $this->lead, 'SHOP', 'Song for the hangar' );
		$thrown = null;
		try {
			Meaning::work();
		} catch ( \RuntimeException $e ) {
			$thrown = $e->getMessage();
		}
		$this->assertSame( 'Connection refused', $thrown, 'The run stops.' );
		$this->assertSame( 0, Meaning::progress()['story']['refused'], 'Rather than marking what it couldn\'t reach as refused.' );

		remove_all_filters( Meaning::FILTER ); // off: nothing fills the slot
		$this->assertSame( Meaning::WORDS_ONLY, $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'car' ) )['by'] );
		$this->assertSame( 0, Meaning::work() );
	}

	public function test_a_text_the_server_refuses_is_kept_without_a_vector_until_it_changes() {
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls' );
		Stories::add( $this->lead, 'SHOP', 'POISON in the body' );
		Stories::add( $this->lead, 'SHOP', 'Car door rattles' );
		Meaning::work();
		$p = Meaning::progress( (int) Projects::row( $this->lead, 'SHOP' )['id'] )['story'];
		$this->assertSame( 1, $p['refused'] );
		$this->assertSame( $p['total'] - 1, $p['embedded'] );
		$asked = count( $this->asked );
		Meaning::work();
		$this->assertSame( $asked, count( $this->asked ), 'Not asked again while the text is the same.' );
		Stories::edit( $this->lead, 'SHOP-2', 'Fixed text', 'Now fine.', 'Reworded.' );
		$this->assertSame( 1, Meaning::work() );
	}

	public function test_thirty_thousand_rank_in_well_under_a_second() {
		global $wpdb;
		$pid   = (int) Projects::row( $this->lead, 'SHOP' )['id'];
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
		$real = Meaning::embed( array( 'Automobile stalls' ) )[0]; // one real one among them
		$wpdb->query( $wpdb->prepare( "INSERT INTO $table (kind, object_id, project_id, model, hash, bits, vec, embedded_at) VALUES ('story', 2000000, %d, %s, '', UNHEX(%s), UNHEX(%s), NOW())", $pid, Meaning::MODEL, bin2hex( Meaning::bits( $real ) ), bin2hex( pack( 'g*', ...$real ) ) ) );
		$t     = microtime( true );
		$found = Meaning::ranked( $pid, 'car broken', array( 'story' ), 20 );
		$took  = microtime( true ) - $t;
		$this->assertSame( array( 2000000 ), array_column( $found, 'id' ), 'The bit pass kept the close one among 30,000.' );
		$this->assertLessThan( 1.0, $took, 'The bit pass and the full pass over 30,000 vectors.' );
	}

	public function test_a_site_owners_own_server_fills_the_slot_and_a_sister_plugin_comes_first() {
		remove_all_filters( Meaning::FILTER );
		add_filter( Meaning::FILTER, array( Meaning::class, 'server' ), 20, 3 );
		$this->assertFalse( Meaning::on(), 'No address: nothing fills it.' );
		update_option( Meaning::OPTION, 'http://127.0.0.1:8095/' );
		$sent = array();
		add_filter( 'pre_http_request', function ( $pre, $args, $url ) use ( &$sent ) {
			$in     = json_decode( $args['body'], true )['input'];
			$sent[] = array( $url, $args['timeout'], $in );
			$data   = array();
			foreach ( array_reverse( $in, true ) as $i => $t ) { // out of order: put back in order by index
				$data[] = array( 'index' => $i, 'embedding' => self::vector( $t ) );
			}
			return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => wp_json_encode( array( 'data' => $data ) ), 'headers' => array(), 'cookies' => array() );
		}, 10, 3 );
		$this->assertSame( array( 'model' => Meaning::MODEL, 'dims' => Meaning::DIMS ), Meaning::filler() );
		$this->assertSame( array(), $sent, 'Asking what fills it sends nothing.' );
		$vecs = Meaning::embed( array( 'car', 'song' ) );
		$this->assertSame( array( 'http://127.0.0.1:8095/v1/embeddings', 60, array( 'search_document: car', 'search_document: song' ) ), $sent[0], 'nomic is told each is a document.' );
		$this->assertEqualsWithDelta( 1.0, array_sum( array_map( fn( $x ) => $x * $x, $vecs[0] ) ), 1e-9, 'Scaled to length 1.' );
		$this->assertGreaterThan( 0.9, array_sum( array_map( fn( $a, $b ) => $a * $b, $vecs[0], Meaning::embed( array( 'automobile' ) )[0] ) ), 'In the order sent.' );
		Meaning::embed( array( 'car' ), 'query' );
		$this->assertSame( array( 3, array( 'search_query: car' ) ), array_slice( end( $sent ), 1 ), 'A query waits 3 seconds at most.' );

		add_filter( Meaning::FILTER, fn( $r, $texts ) => $r ?? array( 'model' => 'sister', 'dims' => 8, 'vectors' => array_fill( 0, count( $texts ), array_fill( 0, 8, 1.0 ) ) ), 10, 2 );
		$asked = count( $sent );
		$this->assertSame( 'sister', Meaning::model(), 'A sister plugin comes first.' );
		$this->assertCount( 8, Meaning::embed( array( 'car' ) )[0] );
		$this->assertCount( $asked, $sent, 'The server is not asked as well.' );
	}

	public function test_a_filler_that_fails_or_answers_wrongly_leaves_search_by_words() {
		Stories::add( $this->lead, 'SHOP', 'Car door rattles' );
		remove_all_filters( Meaning::FILTER );
		foreach ( array(
			'wrong dims'  => fn( $r, $texts ) => array( 'model' => 'x', 'dims' => 100, 'vectors' => array() ),
			'no model'    => fn( $r, $texts ) => array( 'dims' => 8, 'vectors' => array() ),
			'over 768'    => fn( $r, $texts ) => array( 'model' => 'x', 'dims' => 1024, 'vectors' => array() ),
		) as $why => $bad ) {
			add_filter( Meaning::FILTER, $bad, 10, 2 );
			$this->assertNull( Meaning::filler(), $why );
			$this->assertSame( 0, Meaning::work(), $why );
			remove_all_filters( Meaning::FILTER );
		}
		add_filter( Meaning::FILTER, fn( $r, $texts ) => array( 'model' => 'x', 'dims' => 8, 'vectors' => $texts ? array( array_fill( 0, 7, 1.0 ) ) : array() ), 10, 2 );
		$this->assertTrue( Meaning::on() );
		$this->assertSame( Meaning::WORDS_ONLY, $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'auto' ) )['by'], 'A vector of the wrong length: by words.' );
		remove_all_filters( Meaning::FILTER );
		add_filter( Meaning::FILTER, fn() => array( 'model' => 'x', 'dims' => 8, 'vectors' => array() ) );
		$this->expectExceptionMessage( 'gave 0 vectors for 1 texts' );
		Meaning::embed( array( 'car' ) );
	}

	public function test_a_new_model_embeds_everything_again() {
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls on the hill' );
		Stories::add( $this->lead, 'SHOP', 'Melody for the menu screen' );
		Meaning::work();
		$stories = Meaning::progress()['story']['total'];
		$this->assertSame( $stories, Meaning::progress()['story']['embedded'] );
		$this->assertSame( 0, Meaning::work(), 'Nothing changed.' );
		add_filter( Meaning::FILTER, function ( $r, $texts ) {
			return array( 'model' => 'small-model', 'dims' => 256, 'vectors' => array_map( fn( $t ) => array_slice( self::vector( $t ), 0, 256 ), $texts ) );
		}, 5, 2 );
		$this->assertSame( 0, Meaning::progress()['story']['embedded'], 'What the old model embedded does not count for the new one.' );
		Meaning::work();
		$this->assertSame( $stories, Meaning::progress()['story']['embedded'], 'All again, with the new model.' );
		$this->assertSame( array( 'SHOP-1' ), $this->refs( $this->call( 'search', array( 'project' => 'SHOP', 'query' => 'car broken', 'kinds' => array( 'story' ) ) )['results'] ), 'Ranked with 256 numbers.' );
	}

	public function test_the_settings_page_says_whether_it_is_on_and_where_to_get_it() {
		Stories::add( $this->lead, 'SHOP', 'Automobile stalls' );
		Stories::add( $this->lead, 'SHOP', 'Car door rattles' );
		Meaning::work();
		$on = Meaning::status_line();
		$this->assertMatchesRegularExpression( '/On, with ' . preg_quote( Meaning::MODEL, '/' ) . ': (\d+) of \1 stories, docs, notes and ideas embedded/', $on );
		$this->assertStringNotContainsString( 'Download', $on );
		remove_all_filters( Meaning::FILTER );
		$off = Meaning::status_line();
		$this->assertStringContainsString( 'Off: search goes by words.', $off );
		$this->assertStringContainsString( 'Download Dispatch Meaning Search to search by meaning.', $off, 'No address for it set: the name alone.' );
		$this->assertStringNotContainsString( '<a ', $off );
		update_option( Meaning::DOWNLOAD, 'https://example.com/releases/latest' );
		$this->assertStringContainsString( '<a href="https://example.com/releases/latest">Download Dispatch Meaning Search to search by meaning</a>', Meaning::status_line() );
		$this->assertStringContainsString( Meaning::OPTION, $off );

		global $wp_settings_fields;
		Meaning::setting();
		$this->assertArrayHasKey( 'dispatch_meaning', $wp_settings_fields['general']['default'], 'Under Settings > General.' );
	}

	public function test_the_job_under_its_old_name_is_taken_off_the_schedule() {
		wp_clear_scheduled_hook( Meaning::HOOK );
		wp_schedule_event( time() + 60, 'hourly', Meaning::OLD_HOOK );
		Meaning::schedule();
		$this->assertFalse( wp_next_scheduled( Meaning::OLD_HOOK ), 'Its name is the slot\'s now.' );
		$this->assertNotFalse( wp_next_scheduled( Meaning::HOOK ) );
		wp_clear_scheduled_hook( Meaning::HOOK );
	}
}
