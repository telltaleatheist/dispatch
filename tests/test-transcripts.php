<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Projects;
use Dispatch\Service\Transcripts;

/**
 * A project's session transcripts (DSP-107): kept only when the owner turns it on, sent by the hook at session end
 * condensed and scrubbed, refused when over the cap or when something in it still looks like a secret, kept for good,
 * listed and searched on the project's transcripts page.
 */
class Test_Transcripts extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'dispatch lead' );
		$this->dev  = $this->member( 'app dev 1' );
		Projects::create( $this->omar, 'DSP', 'Dispatch' );
		Projects::create( $this->omar, 'SHOP', 'Web Shop' );
		Projects::update( $this->omar, 'DSP', array( 'repo' => 'git@github.com:octocat/dispatch.git' ) );
		Projects::share( $this->omar, 'DSP', (string) get_userdata( $this->dev->user_id )->user_login );
	}

	private function said( string $text ): string {
		return gzencode( $text );
	}

	public function test_it_is_off_until_the_owner_turns_it_on() {
		$this->assertFalse( Projects::get( $this->dev, 'DSP' )['transcripts'] );
		$e = $this->refused( 'forbidden', fn() => Transcripts::store( $this->dev, 'DSP', 's1', $this->said( 'user: hello' ) ) );
		$this->assertStringContainsString( "DSP doesn't keep transcripts", $e->getMessage() );
		$this->refused( 'forbidden', fn() => Transcripts::keep( $this->dev, 'DSP', true ) );
		$this->assertTrue( Transcripts::keep( $this->omar, 'DSP', true )['transcripts'] );
		$this->assertSame( 0, Transcripts::list( $this->dev, 'DSP' )['count'] );
		Transcripts::store( $this->dev, 'DSP', 's1', $this->said( 'user: hello' ) );
		$this->assertFalse( Transcripts::keep( $this->omar, 'DSP', false )['transcripts'] );
		$this->refused( 'forbidden', fn() => Transcripts::store( $this->dev, 'DSP', 's2', $this->said( 'user: again' ) ) );
		$this->assertSame( 1, Transcripts::list( $this->dev, 'DSP' )['count'], 'Turned off, what was kept stays: kept for good.' );
	}

	public function test_a_session_is_kept_listed_read_and_replaced_when_it_ends_again() {
		Transcripts::keep( $this->omar, 'DSP', true );
		$text = "[2026-12-01T10:00:00] user: Take DSP-107.\n[2026-12-01T10:05:00] assistant: Measured the sizes first.";
		$t    = Transcripts::store( $this->dev, 'DSP', 'sess-1', $this->said( $text ), array( 'stories' => array( 'dsp-107', 'not a key', 'DSP-107' ), 'started_at' => '2026-12-01T10:00:00Z', 'ended_at' => '2026-12-01T10:05:00Z' ) );
		$this->assertSame( array( 'sess-1', 'app dev 1', array( 'DSP-107' ), '2026-12-01T10:00:00Z', '2026-12-01T10:05:00Z', strlen( $text ), false ), array( $t['session'], $t['agent'], $t['stories'], $t['started_at'], $t['ended_at'], $t['bytes'], $t['cut'] ) );
		$this->assertSame( $text, Transcripts::get( $this->omar, 'DSP', $t['id'] )['text'] );

		$again = Transcripts::store( $this->dev, 'DSP', 'sess-1', $this->said( $text . "\n[2026-12-01T11:00:00] user: Resumed." ), array( 'cut' => true ) );
		$this->assertSame( $t['id'], $again['id'], 'A resumed session that ends again replaces its transcript.' );
		$this->assertTrue( $again['cut'] );
		Transcripts::store( $this->omar, 'DSP', 'sess-2', $this->said( 'user: another' ) );
		$list = Transcripts::list( $this->dev, 'DSP' );
		$this->assertSame( array( 2, true ), array( $list['count'], $list['on'] ) );
		$this->assertSame( array_sum( array_column( $list['transcripts'], 'stored_bytes' ) ), $list['stored_bytes'], 'The page shows the total.' );
		$this->assertArrayNotHasKey( 'text', $list['transcripts'][0], 'Lists leave the text out.' );
		$this->refused( 'not_found', fn() => Transcripts::get( $this->omar, 'SHOP', $t['id'] ) );
	}

	public function test_it_is_refused_when_too_big_not_gzip_or_holding_a_secret() {
		Transcripts::keep( $this->omar, 'DSP', true );
		$big = gzencode( str_repeat( 'user: words ', (int) ( Transcripts::MAX_BYTES / 10 ) ), 0 ); // real gzip, over the cap
		$this->assertStringContainsString( 'at most 2000000 bytes gzipped', $this->refused( 'invalid', fn() => Transcripts::store( $this->dev, 'DSP', 's1', $big ) )->getMessage() );
		$this->refused( 'invalid', fn() => Transcripts::store( $this->dev, 'DSP', 's1', 'plain text' ) );
		$this->refused( 'invalid', fn() => Transcripts::store( $this->dev, 'DSP', '../etc', $this->said( 'x' ) ) );
		foreach ( array( 'gh' . 'p_' . str_repeat( 'a1B2', 6 ), 'sk-' . 'ant-' . str_repeat( 'x9', 10 ), 'AK' . 'IA' . 'ABCDEFGHIJKLMNOP', "-----BEGIN RSA PRIVATE KEY-----\n" . str_repeat( 'MIIEow', 6 ) ) as $secret ) {
			$e = $this->refused( 'invalid', fn() => Transcripts::store( $this->dev, 'DSP', 's1', $this->said( "user: here it is $secret" ) ) );
			$this->assertStringContainsString( 'looks like a secret. Nothing was kept.', $e->getMessage() );
		}
		$this->assertSame( 0, Transcripts::list( $this->dev, 'DSP' )['count'] );
		Transcripts::store( $this->dev, 'DSP', 's1', $this->said( 'user: the token is [secret], and github_pat_ is a prefix' ) );
		$this->assertSame( 1, Transcripts::list( $this->dev, 'DSP' )['count'], 'Scrubbed, or only a mention: kept.' );
	}

	public function test_search_finds_the_ones_that_say_all_the_words() {
		Transcripts::keep( $this->omar, 'DSP', true );
		Transcripts::store( $this->dev, 'DSP', 's1', $this->said( "user: the build broke\nassistant: The Build is fixed by pinning PHP" ) );
		Transcripts::store( $this->dev, 'DSP', 's2', $this->said( 'user: the deploy broke' ) );
		$hits = Transcripts::search( $this->dev, 'DSP', 'build PHP' );
		$this->assertSame( array( 's1' ), array_column( $hits, 'session' ) );
		$this->assertSame( array( 'user: the build broke', 'assistant: The Build is fixed by pinning PHP' ), $hits[0]['lines'] );
		$this->assertSame( array( 's2', 's1' ), array_column( Transcripts::search( $this->dev, 'DSP', 'BROKE' ), 'session' ) );
		$this->assertSame( array(), Transcripts::search( $this->dev, 'SHOP', 'broke' ) );
		$this->assertSame( array(), Transcripts::search( $this->dev, 'DSP', '  ' ) );
	}

	public function test_the_hook_learns_the_switch_at_session_start_and_uploads_by_repo() {
		foreach ( array( 'transcript_upload', 'keep_transcripts' ) as $tool ) {
			$this->assertArrayNotHasKey( $tool, Abilities::tools(), "$tool is for the hook and the page." );
		}
		$remote = array( 'remote' => 'git@github-dispatch:octocat/dispatch.git' );
		$this->assertFalse( $this->call( $this->dev, 'session_briefing', $remote )['transcripts'] );
		$this->assertTrue( $this->call( $this->omar, 'keep_transcripts', array( 'project' => 'dsp', 'on' => true ) )['transcripts'] );
		$this->assertTrue( $this->call( $this->dev, 'session_briefing', $remote )['transcripts'] );
		$t = $this->call( $this->dev, 'transcript_upload', $remote + array( 'session' => 'sess-9', 'gzip' => base64_encode( $this->said( 'user: hi' ) ), 'stories' => array( 'DSP-107' ) ) );
		$this->assertSame( 'user: hi', Transcripts::get( $this->omar, 'DSP', $t['id'] )['text'] );
		$this->assertSame( array( 'DSP-107' ), $t['stories'] );
	}

	public function test_the_page_lists_them_with_the_owner_s_switch_and_search() {
		Transcripts::keep( $this->omar, 'DSP', true );
		$t = Transcripts::store( $this->dev, 'DSP', 'sess-1', $this->said( "user: the build broke\nassistant: fixed <b>it</b>" ), array( 'stories' => array( 'DSP-107' ) ) );
		$this->set_permalink_structure( '/%postname%/' );
		$html = $this->page( $this->omar, '/p/DSP/transcripts/' );
		$this->assertStringContainsString( 'DSP keeps its session transcripts', $html );
		$this->assertStringContainsString( '1 kept, ', $html );
		$this->assertStringContainsString( 'Stop keeping transcripts', $html );
		$this->assertStringContainsString( '/p/DSP/transcripts/' . $t['id'] . '/', $html );
		$this->assertStringNotContainsString( 'Stop keeping transcripts', $this->page( $this->dev, '/p/DSP/transcripts/' ), 'Only the owner has the switch.' );
		$this->assertStringContainsString( 'user: the build broke', $this->page( $this->dev, '/p/DSP/transcripts/?q=build' ) );
		$this->assertStringContainsString( 'None mention that.', $this->page( $this->dev, '/p/DSP/transcripts/?q=nowhere' ) );
		$one = $this->page( $this->dev, '/p/DSP/transcripts/' . $t['id'] . '/' );
		$this->assertStringContainsString( 'assistant: fixed &lt;b&gt;it&lt;/b&gt;', $one );
	}

	private function page( Actor $who, string $path ): string {
		wp_set_current_user( $who->user_id );
		$query = (string) wp_parse_url( $path, PHP_URL_QUERY );
		parse_str( $query, $_GET );
		$this->go_to( home_url( $path ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$_GET = array();
		return ob_get_clean();
	}

	private function call( Actor $who, string $tool, array $input ) {
		wp_set_current_user( $who->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $who->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, "$tool failed" );
		return $out;
	}
}
