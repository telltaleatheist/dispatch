<?php
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Projects;
use Dispatch\Service\Records;
use Dispatch\Service\Stories;

/**
 * The records pages (DSP-252): the table with every record's photo, status and fields, and the owner's settings; a
 * record's page with its gallery, fields, what sits under it and notes; the CSV (DSP-254). Tracking projects (DSP-253):
 * the front page is the records, the board a click away, and the briefing leads with the records and asks for no
 * anchors.
 */
class Test_Records_Pages extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->lead = $this->owner( 'library lead' );
		wp_set_current_user( $this->lead->user_id );
		Projects::create( $this->lead, 'LIB', 'Library rescue', 'Cataloguing a library.' );
		Records::settings( $this->lead, 'LIB', array(
			'type'     => 'Item',
			'statuses' => array( 'To research', 'Researched', 'Sold' ),
			'fields'   => array(
				array( 'label' => 'Rarity', 'type' => 'choice', 'choices' => 'R-1, R-2, R-3, R-4, R-5' ),
				array( 'label' => 'Value', 'type' => 'number' ),
				array( 'label' => 'Notes on copy', 'type' => 'longtext' ),
			),
		) );
		Records::add( $this->lead, 'LIB', array( 'title' => 'History of <b>Freemasonry</b>, Vols. I-IV', 'fields' => array( 'Rarity' => 'R-1', 'Value' => 450 ) ) );
		Records::add( $this->lead, 'LIB', array( 'title' => 'Vol. I', 'parent' => 'R1', 'status' => 'Researched', 'note' => 'Chromolithographed title.' ) );
	}

	public function tear_down() {
		$_GET = array();
		parent::tear_down();
	}

	private function page( string $path ): string {
		$this->go_to( home_url( $path ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		return ob_get_clean();
	}

	public function test_the_records_page_is_a_table_with_status_counts_fields_and_the_owner_s_settings() {
		$html = $this->page( '/p/LIB/records/' );
		$this->assertStringContainsString( '<title>Items', $html );
		$this->assertStringContainsString( 'History of &lt;b&gt;Freemasonry&lt;/b&gt;, Vols. I-IV', $html );
		$this->assertStringContainsString( '<tr data-id="R1" data-files="0">', $html );
		$this->assertStringContainsString( 'data-status="To research">To research <small>1</small>', $html );
		$this->assertStringContainsString( 'data-sort="rarity"', $html );
		$this->assertStringNotContainsString( 'data-sort="notes_on_copy"', $html, 'Long text stays off the table.' );
		$this->assertStringContainsString( '<td data-col="value" class="n">450</td>', $html );
		$this->assertStringContainsString( 'in R1', $html, 'Vol. I says what it sits under.' );
		$this->assertStringContainsString( 'class="settingsform"', $html );
		$this->assertStringContainsString( 'href="' . home_url( '/p/LIB/records/R1/' ) . '"', $html );
		$this->assertStringContainsString( '"records":[{"id":"R1"', $html, 'The data the script sorts by.' );
		$this->assertStringContainsString( '<title>Items', $this->page( '/p/LIB/experiments/' ), 'The old address is the same page.' );
		$this->assertStringContainsString( '>Items</a>', $html, 'The menu names them.' );

		$bea = $this->member( 'bea dev' );
		Projects::share( $this->lead, 'LIB', (string) get_userdata( $bea->user_id )->user_login );
		wp_set_current_user( $bea->user_id );
		$this->assertStringNotContainsString( 'settingsform', $this->page( '/p/LIB/records/' ), 'Only the owner sets them up.' );
	}

	public function test_a_record_s_page_has_its_gallery_fields_what_sits_under_it_and_notes() {
		$html = $this->page( '/p/LIB/records/R1/' );
		$this->assertStringContainsString( '<title>R1 History', $html );
		$this->assertStringContainsString( 'name="fields[rarity]" data-blank', $html );
		$this->assertStringContainsString( '<option selected=\'selected\'>R-1</option>', $html );
		$this->assertStringContainsString( 'accept="image/*" capture="environment"', $html );
		$this->assertStringContainsString( 'href="' . home_url( '/p/LIB/records/R2/' ) . '"><span class="muted">R2</span> Vol. I</a>', $html );
		$two = $this->page( '/p/LIB/records/2/' );
		$this->assertStringContainsString( 'Chromolithographed title.', $two );
		$this->assertStringContainsString( '<option selected=\'selected\'>Researched</option>', $two );
		$this->assertStringContainsString( 'no item R9 in LIB.', $this->page( '/p/LIB/records/R9/' ) );
	}

	public function test_the_csv_has_every_field_and_never_a_formula() {
		Records::add( $this->lead, 'LIB', array( 'title' => '=HYPERLINK("x")' ) );
		$rows = \DispatchTheme\records_csv_rows( \DispatchTheme\all_records( $this->lead, 'LIB' ) );
		$this->assertSame( array( 'Number', 'Title', 'Status', 'Under', 'Rarity', 'Value', 'Notes on copy', 'Files' ), $rows[0] );
		$this->assertSame( array( 'R1', 'History of <b>Freemasonry</b>, Vols. I-IV', 'To research', '', 'R-1', '450', '', '0' ), $rows[1] );
		$this->assertSame( 'R1', $rows[2][3] );
		$this->assertSame( "'=HYPERLINK(\"x\")", $rows[3][1] );
	}

	public function test_a_tracking_project_opens_on_its_records_and_its_briefing_leads_with_them() {
		$this->assertStringContainsString( 'id="every"', $this->page( '/p/LIB/' ), 'Not tracking: the board.' );
		$b = Briefing::get( $this->lead, 'LIB' );
		$this->assertSame( array( 'To research' => 1, 'Researched' => 1, 'Sold' => 0 ), $b['records']['by_status'], 'Any project with records counts them.' );
		$this->assertArrayHasKey( 'anchors', $b['still_to_set_up'] );

		Records::settings( $this->lead, 'LIB', array( 'tracking' => true ) );
		$front = $this->page( '/p/LIB/' );
		$this->assertStringContainsString( '<tr data-id="R1"', $front );
		$this->assertStringContainsString( 'href="' . home_url( '/p/LIB/stories/' ) . '">Stories</a>', $front );
		$this->assertStringContainsString( 'id="every"', $this->page( '/p/LIB/stories/' ), 'The board, a click away.' );
		$b = Briefing::get( $this->lead, 'LIB' );
		$this->assertTrue( $b['records']['tracking'] );
		$this->assertArrayNotHasKey( 'anchors', $b['still_to_set_up'] ?? array(), 'No anchors asked for with no finished stories.' );
		$this->assertArrayNotHasKey( 'references', $b );
		$this->assertStringStartsWith( 'LIB tracks items (1 To research, 1 Researched). record(project: "LIB", where: "Status = To research")', $b['next_step'] );
		Stories::add( $this->lead, 'LIB', 'Digitize the pamphlets' );
		$this->assertStringContainsString( 'Inbox', Briefing::get( $this->lead, 'LIB' )['next_step'], 'Stories waiting still come first.' );
	}
}
