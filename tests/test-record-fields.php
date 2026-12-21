<?php
use Dispatch\Actor;
use Dispatch\Service\Projects;
use Dispatch\Service\RecordFields;
use Dispatch\Service\Records;
use Dispatch\Service\Search;

/**
 * Record fields (DSP-250): typed per project, each value checked, kept so records sort and filter by any field.
 */
class Test_Record_Fields extends Dispatch_TestCase {

	private Actor $keeper;

	public function set_up() {
		parent::set_up();
		$this->keeper = $this->owner( 'library lead' );
		Projects::create( $this->keeper, 'LIB', 'Library' );
		Records::settings( $this->keeper, 'LIB', array(
			'type'   => 'Item',
			'fields' => array(
				array( 'label' => 'Rarity', 'type' => 'choice', 'choices' => 'R-1, R-2, R-3, R-4, R-5, R-6, R-7, R-8' ),
				array( 'label' => 'Value high', 'type' => 'number' ),
				array( 'label' => 'Scan status', 'type' => 'choice', 'choices' => array( 'To scan', 'Scanned', 'Uploaded', 'Not needed' ) ),
				array( 'label' => 'Digitized links', 'type' => 'link' ),
				array( 'label' => 'Public domain', 'type' => 'yes/no' ),
				array( 'label' => 'Acquired', 'type' => 'date' ),
				array( 'label' => 'Card text', 'type' => 'text' ),
			),
		) );
	}

	private function item( string $title, array $fields ): string {
		return Records::add( $this->keeper, 'LIB', array( 'title' => $title, 'fields' => $fields ) )['id'];
	}

	private function titles( array $in ): array {
		return array_column( Records::list( $this->keeper, 'LIB', $in )['records'], 'title' );
	}

	public function test_each_type_keeps_a_clean_value_and_refuses_a_wrong_one_saying_what_it_takes() {
		$r = Records::add( $this->keeper, 'LIB', array( 'title' => 'Gould', 'fields' => array(
			'rarity'          => 'r-1',
			'Value High'      => '$1,450.50',
			'scan_status'     => 'not needed',
			'Digitized links' => "https://catalog.hathitrust.org/Record/008375184\n https://onlinebooks.library.upenn.edu/x ",
			'Public domain'   => 'yes',
			'Acquired'        => '2026-12-20',
			'Card text'       => "Gould, History of Freemasonry\nYorston, common",
		) ) );
		$this->assertEquals( (object) array(
			'rarity'          => 'R-1',
			'value_high'      => '1450.5',
			'scan_status'     => 'Not needed',
			'digitized_links' => "https://catalog.hathitrust.org/Record/008375184\nhttps://onlinebooks.library.upenn.edu/x",
			'public_domain'   => 'Yes',
			'acquired'        => '2026-12-20',
			'card_text'       => "Gould, History of Freemasonry\nYorston, common",
		), $r['fields'] );
		$bad = array(
			array( 'Rarity' => 'R-9' ),
			array( 'Value high' => 'about 40' ),
			array( 'Digitized links' => 'hathitrust.org/x' ),
			array( 'Public domain' => 'maybe' ),
			array( 'Acquired' => 'c.1885' ),
			array( 'Shelf' => 'A3' ),
		);
		$said = array_map( fn( $f ) => $this->refused( 'invalid', fn() => Records::change( $this->keeper, 'LIB', 1, array( 'fields' => $f ) ) )->getMessage(), $bad );
		$this->assertStringContainsString( 'Rarity is one of R-1, R-2', $said[0] );
		$this->assertStringContainsString( 'takes a number', $said[1] );
		$this->assertStringContainsString( 'web addresses', $said[2] );
		$this->assertStringContainsString( 'yes or no', $said[3] );
		$this->assertStringContainsString( 'A rough one (c.1885) goes in a text field', $said[4] );
		$this->assertStringContainsString( 'no field Shelf. Fields: Rarity, Value high', $said[5] );
		$this->assertSame( 'R-1', Records::get( $this->keeper, 'LIB', 1 )['fields']->rarity, 'A refusal keeps nothing.' );
		$r = Records::change( $this->keeper, 'LIB', 1, array( 'fields' => array( 'Rarity' => '', 'Value high' => 300 ) ) );
		$this->assertFalse( isset( $r['fields']->rarity ), '"" clears.' );
		$this->assertSame( '300', $r['fields']->value_high );
		$this->assertSame( 'Gould', Search::run( $this->keeper, 'LIB', 'Yorston', array( 'record' ) )[0]['title'], 'Fields are searched.' );
	}

	public function test_records_filter_and_sort_by_any_field_numbers_as_numbers_choices_by_their_order() {
		$this->item( 'Common reprint', array( 'Rarity' => 'R-1', 'Value high' => 40, 'Scan status' => 'Not needed' ) );
		$this->item( 'Scarce pamphlet', array( 'Rarity' => 'R-6', 'Value high' => 900, 'Scan status' => 'To scan' ) );
		$this->item( 'Rare tract', array( 'Rarity' => 'R-7', 'Value high' => 1200, 'Scan status' => 'Scanned' ) );
		$this->item( 'Unknown', array( 'Scan status' => 'To scan' ) );
		$this->item( 'Odd volume', array( 'Rarity' => 'R-5', 'Value high' => 95, 'Scan status' => 'To scan' ) );
		$this->assertSame( array( 'Scarce pamphlet', 'Odd volume' ), $this->titles( array( 'where' => 'Rarity >= R-5; scan status = to scan' ) ), '"R-5 or rarer, not yet scanned".' );
		$this->assertSame( array( 'Rare tract', 'Scarce pamphlet', 'Odd volume', 'Common reprint', 'Unknown' ), $this->titles( array( 'sort' => 'value high desc' ) ), 'Numbers as numbers (900 above 95), empty last.' );
		$this->assertSame( array( 'Common reprint', 'Odd volume', 'Scarce pamphlet', 'Rare tract', 'Unknown' ), $this->titles( array( 'sort' => 'rarity' ) ), 'A choice by its place in the list.' );
		$this->assertSame( array( 'Unknown' ), $this->titles( array( 'where' => 'Rarity =' ) ), 'Nothing after = : empty.' );
		$this->assertCount( 4, $this->titles( array( 'where' => 'Rarity !=' ) ), 'Nothing after != : set.' );
		$this->assertSame( array( 'Common reprint', 'Scarce pamphlet', 'Unknown', 'Odd volume' ), $this->titles( array( 'where' => 'Rarity != R-7' ) ), '!= keeps the empty ones.' );
		$this->assertSame( array( 'Scarce pamphlet' ), $this->titles( array( 'where' => 'value high > 95; value high < 1000' ) ) );
		$this->assertStringContainsString( 'no field shelf', $this->refused( 'invalid', fn() => Records::list( $this->keeper, 'LIB', array( 'sort' => 'shelf' ) ) )->getMessage() );
		$this->refused( 'invalid', fn() => Records::list( $this->keeper, 'LIB', array( 'where' => 'Rarity is rare' ) ) );
	}

	public function test_fields_are_added_renamed_retyped_and_removed_and_a_change_a_value_can_t_take_is_refused() {
		$this->item( 'Gould', array( 'Value high' => 450, 'Scan status' => 'Scanned' ) );
		$defs = RecordFields::define( Projects::row( $this->keeper, 'LIB' ), array( array( 'label' => 'Value high', 'rename' => 'Value (high, USD)' ), array( 'label' => 'Shelf' ) ) );
		$this->assertSame( array( 'Rarity', 'Value (high, USD)', 'Scan status', 'Digitized links', 'Public domain', 'Acquired', 'Card text', 'Shelf' ), array_column( $defs, 'label' ), 'Renamed in place; a new one at the end, text by default.' );
		$this->assertSame( '450', Records::get( $this->keeper, 'LIB', 1 )['fields']->value_high_usd, 'The value went with it.' );
		$this->assertStringContainsString( 'R1 has Scan status "Scanned"', $this->refused( 'in_use', fn() => Records::settings( $this->keeper, 'LIB', array( 'fields' => array( array( 'label' => 'Scan status', 'choices' => 'To scan, Uploaded' ) ) ) ) )->getMessage() );
		Records::settings( $this->keeper, 'LIB', array( 'fields' => array( array( 'label' => 'Value (high, USD)', 'type' => 'text' ) ) ) );
		$this->assertSame( array( 'Gould' ), $this->titles( array( 'where' => 'value (high, usd) ~ 45' ) ), 'Retyped to text, the values kept.' );
		Records::settings( $this->keeper, 'LIB', array( 'fields' => array( array( 'label' => 'Scan status', 'remove' => true ) ) ) );
		$this->assertFalse( isset( Records::get( $this->keeper, 'LIB', 1 )['fields']->scan_status ), 'Removed with its values.' );
		$this->refused( 'duplicate', fn() => Records::settings( $this->keeper, 'LIB', array( 'fields' => array( array( 'label' => 'Shelf', 'rename' => 'rarity' ) ) ) ) );
		$this->refused( 'invalid', fn() => Records::settings( $this->keeper, 'LIB', array( 'fields' => array( array( 'label' => 'Status' ) ) ) ) );
		$this->refused( 'invalid', fn() => Records::settings( $this->keeper, 'LIB', array( 'fields' => array( array( 'label' => 'Grade', 'type' => 'choice' ) ) ) ) );
		$this->assertSame( array( 'label' => 'Rarity', 'slug' => 'rarity', 'type' => 'choice', 'choices' => array( 'R-1', 'R-2', 'R-3', 'R-4', 'R-5', 'R-6', 'R-7', 'R-8' ) ), Records::list( $this->keeper, 'LIB' )['fields'][0], 'A list says the fields.' );
	}
}
