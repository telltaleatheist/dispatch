<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Attachments;
use Dispatch\Service\Projects;
use Dispatch\Service\Records;

/**
 * Photos and files on records (DSP-251): a photo made at most 3000 px on its long edge with a 400 px thumbnail, private
 * like a story's files, sent by the tool or several at once over REST, 300 to a record.
 */
class Test_Record_Photos extends Dispatch_TestCase {

	private Actor $lead;
	private string $dir;

	public function set_up() {
		parent::set_up();
		$this->dir = sys_get_temp_dir() . '/dispatch-record-photos-test-' . getmypid();
		add_filter( 'dispatch_attachments_dir', fn() => $this->dir );
		$this->lead = $this->owner( 'library lead' );
		Projects::create( $this->lead, 'LIB', 'Library', '', true );
		Records::add( $this->lead, 'LIB', array( 'title' => 'History of Freemasonry, Vols. I-IV' ) );
		Records::add( $this->lead, 'LIB', array( 'title' => 'Vol. I', 'parent' => 'R1' ) );
	}

	public function tear_down() {
		foreach ( (array) glob( $this->dir . '/*' ) as $f ) {
			unlink( $f );
		}
		if ( is_dir( $this->dir ) ) {
			rmdir( $this->dir );
		}
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	/** A JPEG $w by $h, as bytes. */
	private function jpeg( int $w, int $h ): string {
		$im = imagecreatetruecolor( $w, $h );
		imagefilledrectangle( $im, 0, 0, $w / 2, $h, imagecolorallocate( $im, 200, 30, 30 ) );
		ob_start();
		imagejpeg( $im, null, 90 );
		imagedestroy( $im );
		return ob_get_clean();
	}

	private function size_of( string $bytes ): array {
		$s = getimagesizefromstring( $bytes );
		return array( $s[0], $s[1] );
	}

	public function test_a_big_photo_is_made_3000_on_its_long_edge_with_a_thumbnail_and_a_small_one_is_kept_as_it_came() {
		$big = Attachments::add_to_record( $this->lead, Records::row( Projects::row( $this->lead, 'LIB' ), 2 ), 'IMG_0001.JPG', $this->jpeg( 4000, 3000 ) );
		[ , $path ] = Attachments::open( $this->lead, $big['id'] );
		$this->assertSame( array( 3000, 2250 ), $this->size_of( file_get_contents( $path ) ) );
		[ $thumb_row, $thumb ] = Attachments::open( $this->lead, $big['id'], true );
		$this->assertSame( array( 400, 300 ), $this->size_of( file_get_contents( $thumb ) ) );
		$this->assertSame( 'image/jpeg', $thumb_row['mime'] );
		$this->assertSame( home_url( "/a/{$big['id']}/?thumb=1" ), $big['thumb'] );

		$small = $this->jpeg( 800, 600 );
		$kept  = Attachments::add_to_record( $this->lead, Records::row( Projects::row( $this->lead, 'LIB' ), 2 ), 'spine.jpg', $small );
		[ , $path ] = Attachments::open( $this->lead, $kept['id'] );
		$this->assertSame( $small, file_get_contents( $path ), 'Small and upright: kept byte for byte.' );

		$r = Records::get( $this->lead, 'LIB', 2 );
		$this->assertSame( array( 'IMG_0001.JPG', 'spine.jpg' ), array_column( $r['files'], 'name' ) );
		$this->assertSame( 2, Records::list( $this->lead, 'LIB', array( 'where' => 'parent = R1' ) )['records'][0]['files'] );
		$this->assertSame( array( 'IMG_0001.JPG', 'spine.jpg' ), array_column( Records::get( $this->lead, 'LIB', 1 )['under_it'][0]['photos'], 'name' ), 'The set shows its volumes\' photos.' );
	}

	public function test_files_come_by_the_tool_and_several_at_once_over_rest() {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'library lead';
		$out = wp_get_ability( Abilities::ability_name( 'record' ) )->execute( array( 'project' => 'LIB', 'id' => 'R2', 'file' => "notes.txt\n" . base64_encode( 'Plate list checked.' ) ) );
		$this->assertSame( array( 'notes.txt' ), array_column( $out['files'], 'name' ) );
		$this->assertArrayNotHasKey( 'thumb', $out['files'][0], 'Not a photo: no thumbnail.' );

		$tmp = array();
		foreach ( array( 'a.jpg', 'b.jpg' ) as $n ) {
			$tmp[ $n ] = wp_tempnam( $n );
			file_put_contents( $tmp[ $n ], $this->jpeg( 600, 900 ) );
		}
		$req = new WP_REST_Request( 'POST', '/dispatch/v1/attachments' );
		$req->set_param( 'project', 'LIB' );
		$req->set_param( 'record', 'R2' );
		$req->set_file_params( array( 'files' => array( 'name' => array( 'a.jpg', 'b.jpg' ), 'tmp_name' => array_values( $tmp ), 'error' => array( 0, 0 ), 'size' => array( 1, 1 ), 'type' => array( '', '' ) ) ) );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status(), wp_json_encode( $res->get_data() ) );
		$this->assertSame( 'Kept 2 files on R2.', $res->get_data()['happened'] );
		$this->assertSame( array( 'notes.txt', 'a.jpg', 'b.jpg' ), array_column( Records::get( $this->lead, 'LIB', 2 )['files'], 'name' ) );
		foreach ( $tmp as $t ) {
			wp_delete_file( $t );
		}
	}

	public function test_a_record_s_files_are_as_private_as_its_project_and_limited() {
		$a     = Attachments::add_to_record( $this->lead, Records::row( Projects::row( $this->lead, 'LIB' ), 2 ), 'p.jpg', $this->jpeg( 100, 100 ) );
		$other = $this->member( 'other dev' );
		$this->refused( 'not_found', fn() => Attachments::open( $other, $a['id'] ) );
		$this->refused( 'not_found', fn() => Attachments::open( $other, $a['id'], true ) );
		$this->assertStringContainsString( 'at most', $this->refused( 'too_big', fn() => Attachments::add_to_record( $this->lead, Records::row( Projects::row( $this->lead, 'LIB' ), 2 ), 'huge.bin', str_repeat( 'x', Attachments::MAX_RECORD_BYTES + 1 ) ) )->getMessage() );
	}
}
