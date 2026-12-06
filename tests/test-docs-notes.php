<?php
use Dispatch\Actor;
use Dispatch\Service\Docs;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Docs (versioned, the vision first) and notes (quick records, optionally about a story).
 */
class Test_Docs_Notes extends Dispatch_TestCase {

	private Actor $owner;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->owner = $this->owner();
		$this->dev   = $this->member( 'bt dev 2' );
		Projects::create( $this->owner, 'MW3', 'MechWarrior 3' );
		Projects::create( $this->owner, 'PM', "Pirate's Moon" );
	}

	public function test_a_doc_is_created_then_saved_as_new_versions_with_notes() {
		$d = Docs::update( $this->owner, 'MW3', 'vision', 'Play MW3 on modern machines.' );
		$this->assertSame( array( 'vision', 'Vision', 1, 'web' ), array( $d['slug'], $d['title'], $d['version'], $d['updated_by']['agent'] ) );

		$e = $this->refused( 'note_required', fn() => Docs::update( $this->dev, 'MW3', 'vision', 'Changed.' ) );
		$this->assertStringContainsString( 'Say what changed in MW3 vision', $e->getMessage() );

		$d = Docs::update( $this->dev, 'MW3', 'vision', 'Play MW3 and its expansion on modern machines.', "Added Pirate's Moon." );
		$this->assertSame( 2, $d['version'] );
		$this->assertSame( 'bt dev 2', $d['updated_by']['agent'] );

		$this->assertSame( 'Play MW3 on modern machines.', Docs::get( $this->dev, 'MW3', 'vision', 1 )['body'] );
		$v = Docs::versions( $this->dev, 'MW3', 'vision' );
		$this->assertSame( array( 2, 1 ), array_column( $v, 'version' ) );
		$this->assertSame( array( "Added Pirate's Moon.", 'Created.' ), array_column( $v, 'note' ) );
		$this->assertStringContainsString( 'versions 1 to 2', $this->refused( 'not_found', fn() => Docs::get( $this->dev, 'MW3', 'vision', 7 ) )->getMessage() );
	}

	public function test_saving_the_same_words_makes_no_new_version() {
		Docs::update( $this->owner, 'MW3', 'rules', 'Plain words.' );
		$this->assertSame( 1, Docs::update( $this->dev, 'MW3', 'rules', "  Plain words.\n" )['version'] );
	}

	public function test_slugs_are_tidied_and_a_missing_doc_lists_the_ones_there_are() {
		$d = Docs::update( $this->dev, 'MW3', 'Connect to the_site', 'ssh devbox', '', 'How to connect to the site' );
		$this->assertSame( array( 'connect-to-the-site', 'How to connect to the site' ), array( $d['slug'], $d['title'] ) );
		Docs::update( $this->dev, 'MW3', 'vision', 'V.' );
		$this->assertSame( array( 'vision', 'connect-to-the-site' ), array_column( Docs::list( $this->dev, 'MW3' ), 'slug' ), 'The vision should come first.' );
		$this->assertArrayNotHasKey( 'body', Docs::list( $this->dev, 'MW3' )[0] );

		$e = $this->refused( 'not_found', fn() => Docs::get( $this->dev, 'MW3', 'architecture' ) );
		$this->assertSame( 'There\'s no doc "architecture" in MW3. Docs in MW3: connect-to-the-site, vision. Write one with update_doc.', $e->getMessage() );
		$this->assertStringContainsString( 'PM has no docs yet', $this->refused( 'not_found', fn() => Docs::get( $this->dev, 'PM', 'vision' ) )->getMessage() );
		$this->refused( 'invalid', fn() => Docs::update( $this->dev, 'MW3', 'what?!', 'x' ) );
		$this->refused( 'invalid', fn() => Docs::update( $this->dev, 'MW3', 'empty', '   ' ) );
	}

	public function test_docs_are_per_project() {
		Docs::update( $this->dev, 'MW3', 'vision', 'MW3 vision.' );
		Docs::update( $this->dev, 'PM', 'vision', 'PM vision.' );
		$this->assertSame( 'MW3 vision.', Docs::get( $this->dev, 'MW3', 'vision' )['body'] );
		$this->assertSame( 'PM vision.', Docs::get( $this->dev, 'PM', 'vision' )['body'] );
	}

	public function test_a_note_is_kept_with_its_author_tags_and_story() {
		Stories::add( $this->owner, 'MW3', 'Release 1.6.1' );
		$n = Notes::add( $this->dev, 'mw3', 'GitHub token for releases', "Fine-grained token, contents:write on mw3-re only.\nLives in the release script's env, never in the repo.", 'GitHub Token, deploy,github token', 'MW3-1' );
		$this->assertSame( array( 'MW3', 'MW3-1', 'bt dev 2' ), array( $n['project'], $n['story'], $n['agent'] ) );
		$this->assertSame( array( 'github token', 'deploy' ), $n['tags'] );
		$this->assertSame( array( 'closest' ), array_keys( array_diff_key( $n, Notes::get( $this->owner, $n['id'] ) ) ), 'Adding answers with the closest notes too (DSP-106).' );
		unset( $n['closest'] );
		$this->assertSame( $n, Notes::get( $this->owner, $n['id'] ) );

		$this->assertStringContainsString( 'belongs to MW3, not PM', $this->refused( 'invalid', fn() => Notes::add( $this->dev, 'PM', 't', 'b', '', 'MW3-1' ) )->getMessage() );
		$this->refused( 'invalid', fn() => Notes::add( $this->dev, 'MW3', ' ', 'b' ) );
		$this->refused( 'invalid', fn() => Notes::add( $this->dev, 'MW3', 't', ' ' ) );
		$this->refused( 'not_found', fn() => Notes::get( $this->dev, 99999 ) );
	}

	public function test_recent_notes_come_newest_first() {
		foreach ( array( 'First', 'Second', 'Third' ) as $t ) {
			Notes::add( $this->dev, 'MW3', $t, 'body' );
		}
		Notes::add( $this->dev, 'PM', 'Other project', 'body' );
		$this->assertSame( array( 'Third', 'Second' ), array_column( Notes::recent( $this->dev, 'MW3', 2 ), 'title' ) );
	}
}
