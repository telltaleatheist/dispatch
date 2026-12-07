<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Docs;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;

/**
 * A write tool answers without the text it was just given (DSP-176): update_doc, add_note and record_decision send
 * back what was saved, not the body, so a big doc doesn't cost its size again in the agent's context on every save.
 */
class Test_Write_Answers extends Dispatch_TestCase {

	private Actor $lead;

	public function set_up() {
		parent::set_up();
		$this->lead = $this->owner( 'app lead' );
		Projects::create( $this->lead, 'SHOP', 'Web Shop' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function call( string $tool, array $in ) {
		wp_set_current_user( $this->lead->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->lead->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
		$this->assertNotWPError( $out, "$tool failed" );
		return $out;
	}

	public function test_update_doc_answers_without_the_body_and_small_whatever_its_size() {
		$small = $this->call( 'update_doc', array( 'project' => 'SHOP', 'slug' => 'rules', 'body' => '# Rules' ) );
		$big   = str_repeat( "A rule worth keeping, written out at length.\n", 250 ); // about 11 KB, like WIKI's rules doc
		$out   = $this->call( 'update_doc', array( 'project' => 'SHOP', 'slug' => 'rules', 'body' => $big, 'note' => 'Wrote them all out.' ) );
		$this->assertArrayNotHasKey( 'body', $out );
		$this->assertSame( array( 'SHOP', 'rules', 'Rules', 2, 'Wrote them all out.' ), array( $out['project'], $out['slug'], $out['title'], $out['version'], $out['note'] ) );
		$this->assertArrayHasKey( 'updated_at', $out );
		$this->assertLessThan( 400, strlen( wp_json_encode( $out ) ), 'Small, whatever the doc\'s size.' );
		$this->assertSame( strlen( wp_json_encode( $small ) ) + strlen( '"Wrote them all out."' ) - 2, strlen( wp_json_encode( $out ) ), 'The same size as a one-line doc\'s answer, but for the note and version.' );
		$this->assertSame( trim( $big ), Docs::get( $this->lead, 'SHOP', 'rules' )['body'], 'Saved whole: one get_doc away.' );
	}

	public function test_add_note_and_record_decision_answer_without_the_body() {
		$body = str_repeat( 'How to reach the build box, at length. ', 100 );
		foreach ( array( 'add_note', 'record_decision' ) as $tool ) {
			$out = $this->call( $tool, array( 'project' => 'SHOP', 'title' => "A $tool", 'body' => $body ) );
			$this->assertArrayNotHasKey( 'body', $out, $tool );
			$this->assertSame( "A $tool", $out['title'] );
			$this->assertArrayHasKey( 'closest', $out, 'The closest notes still come, to check for a clash.' );
			$this->assertSame( trim( $body ), Notes::get( $this->lead, $out['id'] )['body'], 'Saved whole.' );
		}
	}
}
