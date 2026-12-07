<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Attachments;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;

/**
 * Screenshots and logs on a story (DSP-43): kept outside the web root under a random name, sent only to people who
 * can see the story, typed by their bytes (never run as a page), 10 MB at most, listed on the story by name.
 */
class Test_Attachments extends Dispatch_TestCase {

	const PNG = "\x89PNG\r\n\x1a\n\0\0\0\rIHDR";

	private Actor $lead;
	private string $dir;

	public function set_up() {
		parent::set_up();
		$this->dir = sys_get_temp_dir() . '/dispatch-attachments-test-' . getmypid();
		add_filter( 'dispatch_attachments_dir', fn() => $this->dir );
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'APP', 'Example App' );
		Stories::add( $this->lead, 'APP', 'Launcher crashes on start', '', 'bug' );
	}

	public function tear_down() {
		foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
			unlink( $f );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
		parent::tear_down();
	}

	private function tool( string $name, array $in ) {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app lead';
		$out = wp_get_ability( Abilities::ability_name( $name ) )->execute( $in );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		return $out;
	}

	public function test_an_agent_attaches_a_file_with_a_comment_and_the_story_lists_it() {
		$out = $this->tool( 'comment', array( 'key' => 'APP-1', 'body' => 'The crash dialog.', 'file' => "shot.png\n" . chunk_split( base64_encode( self::PNG ), 8 ) ) );
		$this->assertNotWPError( $out, is_wp_error( $out ) ? $out->get_error_message() : '' );
		$s = Stories::get( $this->lead, 'APP-1' );
		$this->assertCount( 1, $s['attachments'] );
		$a = $s['attachments'][0];
		$this->assertSame( array( 'shot.png', '16 bytes', 'image/png', 'app lead' ), array( $a['name'], $a['size'], $a['type'], $a['by'] ) );
		$this->assertSame( home_url( "/a/{$a['id']}/" ), $a['url'] );
		$this->assertSame( "The crash dialog.\n\nAttached: shot.png (16 bytes)", end( $s['timeline'] )['body'] );

		$stored = Db::value( 'SELECT stored FROM {attachments} WHERE id = %d', $a['id'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $stored, 'Kept under a random name, never the one given.' );
		$this->assertSame( self::PNG, file_get_contents( realpath( $this->dir ) . "/$stored" ) );
		[ , $path, $type, $inline ] = Attachments::open( $this->lead, $a['id'] );
		$this->assertSame( array( realpath( $this->dir ) . "/$stored", 'image/png', true ), array( $path, $type, $inline ) );

		$this->assertArrayNotHasKey( 'attachments', Stories::get( $this->lead, Stories::add( $this->lead, 'APP', 'Plain' )['key'] ), 'Only a story with files lists them.' );
		$bad = $this->tool( 'comment', array( 'key' => 'APP-1', 'body' => 'Broken.', 'file' => "shot.png\nnot base64!" ) );
		$this->assertWPError( $bad );
		$this->assertCount( 1, Stories::get( $this->lead, 'APP-1' )['attachments'] );
	}

	public function test_files_are_capped_named_safely_and_need_a_comment() {
		$e = $this->refused( 'too_big', fn() => Attachments::add( $this->lead, 'APP-1', 'huge.log', str_repeat( 'x', Attachments::MAX_BYTES + 1 ), 'Too much.' ) );
		$this->assertSame( 'huge.log is 10 MB: a file is 10 MB at most. Cut a log to the part that matters.', $e->getMessage() );
		Attachments::add( $this->lead, 'APP-1', 'max.log', str_repeat( 'x', Attachments::MAX_BYTES ), 'Just fits.' );
		$this->refused( 'invalid', fn() => Attachments::add( $this->lead, 'APP-1', 'empty.log', '', 'Nothing.' ) );
		$this->refused( 'invalid', fn() => Attachments::add( $this->lead, 'APP-1', 'a.log', 'x', ' ' ) );
		$this->refused( 'invalid', fn() => Attachments::add( $this->lead, 'APP-1', '../', 'x', 'No name.' ) );
		$this->assertSame( 'passwd', Attachments::add( $this->lead, 'APP-1', '../../etc/passwd', 'x', 'Path.' )['name'] );
		$this->assertSame( 'ab.log', Attachments::add( $this->lead, 'APP-1', "a\x00b.log", 'x', 'Control.' )['name'] );
		$this->refused( 'forbidden', fn() => Attachments::add( new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' ), 'APP-1', 'a.log', 'x', 'No role.' ) );
		$this->assertSame( 3, (int) Db::value( 'SELECT COUNT(*) FROM {attachments}' ) );
		$this->assertCount( 3, glob( $this->dir . '/*' ), 'A refused file leaves nothing behind.' );
	}

	public function test_a_file_whose_record_fails_is_not_left_behind() {
		$break = fn( $q ) => preg_match( '/^\s*INSERT INTO `?\w*attachments`?/i', $q ) ? 'INSERT INTO no_such_table VALUES (1)' : $q;
		add_filter( 'query', $break );
		try {
			$this->refused( 'database', fn() => Attachments::add( $this->lead, 'APP-1', 'a.log', 'x', 'Fails.' ) );
		} finally {
			remove_filter( 'query', $break );
		}
		$this->assertSame( array(), glob( $this->dir . '/*' ) );
	}

	public function test_a_story_keeps_fifty_files_at_most() {
		for ( $i = 0; $i < Attachments::MAX_PER_STORY; $i++ ) {
			Attachments::add( $this->lead, 'APP-1', "$i.log", 'x', 'One.' );
		}
		$this->refused( 'invalid', fn() => Attachments::add( $this->lead, 'APP-1', 'more.log', 'x', 'One too many.' ) );
		$this->assertCount( Attachments::MAX_PER_STORY, glob( $this->dir . '/*' ) );
	}

	public function test_a_file_is_typed_by_its_bytes_and_never_run_as_a_page() {
		$this->assertSame( 'image/png', Attachments::mime( self::PNG ) );
		$this->assertSame( 'image/jpeg', Attachments::mime( "\xff\xd8\xff\xe0rest" ) );
		$this->assertSame( 'image/gif', Attachments::mime( 'GIF89a...' ) );
		$this->assertSame( 'image/webp', Attachments::mime( 'RIFF0000WEBPVP8 ' ) );
		$this->assertSame( 'text/plain', Attachments::mime( "<html><script>alert(1)</script></html>\nlog line é" ) );
		$this->assertSame( 'text/plain', Attachments::mime( '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>' ) );
		$this->assertSame( 'application/octet-stream', Attachments::mime( "MZ\x90\x00\x03" ) );
		$html = Attachments::add( $this->lead, 'APP-1', 'page.html', '<script>alert(1)</script>', 'A page.' );
		$this->assertSame( array( 'text/plain; charset=utf-8', true ), array_slice( Attachments::open( $this->lead, $html['id'] ), 2 ), 'Shown as text, never as a page.' );
		$exe = Attachments::add( $this->lead, 'APP-1', 'tool.exe', "MZ\x90\x00\x03", 'A program.' );
		$this->assertSame( array( 'application/octet-stream', false ), array_slice( Attachments::open( $this->lead, $exe['id'] ), 2 ), 'Downloaded, never shown.' );
	}

	public function test_only_people_who_can_see_the_story_get_its_files() {
		Projects::create( $this->lead, 'SEC', 'Secret', '', true );
		Stories::add( $this->lead, 'SEC', 'Hidden' );
		$a = Attachments::add( $this->lead, 'SEC-1', 'secret.log', 'token lives in the vault', 'The log.' );
		$this->refused( 'not_found', fn() => Attachments::open( $this->member(), $a['id'] ) );
		$this->assertSame( 'secret.log', Attachments::open( $this->lead, $a['id'] )[0]['name'] );
		$this->refused( 'not_found', fn() => Attachments::open( $this->lead, 999999 ) );
		$this->refused( 'forbidden', fn() => Attachments::open( new Actor( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'x' ), $a['id'] ) );

		wp_set_current_user( 0 );
		$out = rest_do_request( new WP_REST_Request( 'GET', "/dispatch/v1/attachments/{$a['id']}" ) );
		$this->assertSame( array( 401, 'rest_forbidden' ), array( $out->get_status(), $out->get_data()['code'] ), 'Refused by the route itself, before anything is looked up.' );
		$post = new WP_REST_Request( 'POST', '/dispatch/v1/attachments' );
		$post->set_param( 'key', 'APP-1' );
		$post->set_param( 'body', 'x' );
		$this->assertSame( 401, rest_do_request( $post )->get_status() );
		wp_set_current_user( $this->member()->user_id );
		$this->assertSame( 404, rest_do_request( new WP_REST_Request( 'GET', "/dispatch/v1/attachments/{$a['id']}" ) )->get_status(), 'Not on the private project\'s list.' );
	}

	public function test_files_are_never_kept_inside_the_web_root() {
		remove_all_filters( 'dispatch_attachments_dir' );
		add_filter( 'dispatch_attachments_dir', fn() => ABSPATH . 'wp-content/uploads/dispatch-test' );
		try {
			$e = $this->refused( 'storage', fn() => Attachments::add( $this->lead, 'APP-1', 'a.log', 'x', 'Public?' ) );
			$this->assertSame( 'Attachments are never kept inside the web root, where the web server would hand them out.', $e->getMessage() );
		} finally {
			array_map( 'unlink', (array) glob( ABSPATH . 'wp-content/uploads/dispatch-test/*' ) );
			rmdir( ABSPATH . 'wp-content/uploads/dispatch-test' );
		}
	}

	public function test_upload_over_rest_and_from_the_story_page() {
		$tmp = tempnam( sys_get_temp_dir(), 'dsp' );
		file_put_contents( $tmp, "line 1\nline <b>2</b>\n" );
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		$r = new WP_REST_Request( 'POST', '/dispatch/v1/attachments' );
		$r->set_param( 'key', 'app-1' );
		$r->set_param( 'body', 'The log from the crash.' );
		$r->set_file_params( array( 'file' => array( 'name' => 'crash.log', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => 20 ) ) );
		$out = rest_do_request( $r );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertSame( 200, $out->get_status(), wp_json_encode( $out->get_data() ) );
		$this->assertSame( array( 'APP-1', 'crash.log', 'text/plain', 'app dev 1' ), array( $out->get_data()['key'], $out->get_data()['attachment']['name'], $out->get_data()['attachment']['type'], $out->get_data()['attachment']['by'] ) );
		$none = new WP_REST_Request( 'POST', '/dispatch/v1/attachments' );
		$none->set_param( 'key', 'APP-1' );
		$none->set_param( 'body', 'x' );
		$this->assertSame( 400, rest_do_request( $none )->get_status() );
		$big = new WP_REST_Request( 'POST', '/dispatch/v1/attachments' );
		$big->set_param( 'key', 'APP-1' );
		$big->set_param( 'body', 'x' );
		$big->set_file_params( array( 'file' => array( 'name' => 'big', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE ) ) );
		$this->assertSame( 413, rest_do_request( $big )->get_status() );

		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( '/s/APP-1/' ) );
		$to = DispatchTheme\post_redirect( 'story', '', array( '_wpnonce' => wp_create_nonce( 'dispatch_attach_APP-1' ), 'dispatch_form' => 'attach', 'body' => 'Again.' ) );
		$this->assertStringContainsString( 'attach_error=' . rawurlencode( 'Choose a file to attach.' ), $to );
		$this->assertSame( array( 'attach_done' => 'Attached crash.log (21 bytes).' ), DispatchTheme\attach( 'APP-1', array( '_wpnonce' => wp_create_nonce( 'dispatch_attach_APP-1' ), 'body' => 'Again.' ), array( 'name' => 'crash.log', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK ) ) );
		$this->assertArrayHasKey( 'attach_error', DispatchTheme\attach( 'APP-1', array( '_wpnonce' => 'stale', 'body' => 'x' ), array( 'name' => 'crash.log', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK ) ) );
		unlink( $tmp );

		$this->go_to( home_url( '/s/APP-1/' ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( '>crash.log</a>', $html );
		$this->assertStringContainsString( '/a/', $html );
		$this->assertStringNotContainsString( '<img', $html, 'Nothing previewed: a file is fetched only when clicked.' );
		$this->assertStringNotContainsString( 'line <b>2</b>', $html, 'A log\'s text is never put in the page.' );
		$this->assertStringContainsString( 'enctype="multipart/form-data"', $html );
	}
}
