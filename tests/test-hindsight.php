<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\History;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/** Hindsight: the size the agent that did a story would have given, knowing what the work turned out to be (DSP-138). */
class Test_Hindsight extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'app lead' );
		Projects::create( $this->omar, 'MC', 'Mail campaigns' );
		$this->dev = $this->member( 'app dev 1' );
	}

	public function tear_down() {
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		parent::tear_down();
	}

	private function call( string $tool, array $in, Actor $as ) {
		wp_set_current_user( $as->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $as->agent;
		return wp_get_ability( Abilities::ability_name( $tool ) )->execute( $in );
	}

	/** A story estimated at 8, checked out by the dev with its work logged. */
	private function started( string $title ): string {
		$key = Stories::add( $this->omar, 'MC', $title )['key'];
		Estimates::triage( $this->omar, $key, 'task', 'Done when it runs.', '8', 'medium', 'Like the map port.', 'MC-0' );
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Ported.' );
		return $key;
	}

	public function test_check_in_done_takes_hindsight_beside_the_estimate_and_then_doesn_t_ask() {
		$key = $this->started( 'Port the radar' );
		$out = $this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Ported.', 'hindsight' => 13 ), $this->dev );
		$this->assertSame( 'review', $out['status'] );
		$this->assertArrayNotHasKey( 'hindsight', $out, 'Given: nothing to ask.' );
		$s = Stories::get( $this->omar, $key );
		$this->assertSame( array( 8, 13, null ), array( $s['points'], $s['hindsight'], $s['rescoped'] ), 'The first estimate stays.' );
		$id = (int) Stories::row( $this->omar, $key )['id'];
		$this->assertContains( 'In hindsight: 13 points, knowing what the work turned out to be (estimated 8).', array_column( Db::rows( 'SELECT body FROM {entries} WHERE story_id = %d', $id ), 'body' ) );
		$h = array_values( array_filter( History::for_object( 'story', $id ), fn( $h ) => 'hindsight_points' === $h['field'] ) );
		$this->assertSame( array( array( '', '13', 'app dev 1' ) ), array_map( fn( $h ) => array( (string) $h['old_value'], $h['new_value'], $h['agent'] ), $h ) );

		wp_set_current_user( $this->omar->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$this->go_to( home_url( "/s/$key/" ) );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$this->assertStringContainsString( '<th>Hindsight</th><td>Estimated 8; in hindsight 13</td>', ob_get_clean() );
	}

	public function test_left_out_the_check_in_still_works_and_its_answer_asks_and_it_can_be_given_or_corrected_later() {
		$key = $this->started( 'Port the hangar' );
		$out = $this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Ported.' ), $this->dev );
		$this->assertSame( 'review', $out['status'], 'Never required.' );
		$this->assertSame( "Size in hindsight? edit_story($key, hindsight: N)", $out['hindsight'] );
		$this->assertArrayNotHasKey( 'hindsight', $this->call( 'check_in', array( 'key' => $this->started( 'Port the shop' ), 'how' => 'pause', 'note' => 'Lunch.' ), $this->dev ), 'Only done asks.' );

		$this->call( 'edit_story', array( 'key' => $key, 'hindsight' => '5' ), $this->dev );
		$this->assertSame( 5, Stories::get( $this->omar, $key )['hindsight'], 'The agent that did it.' );
		Workflow::move( $this->omar, $key, 'done', 'Fine.' );
		$this->call( 'edit_story', array( 'key' => $key, 'hindsight' => 13 ), $this->omar );
		$this->assertSame( 13, Stories::get( $this->omar, $key )['hindsight'], 'The owner or lead corrects it, after Done too (a backfill).' );
		$this->refused( 'forbidden', fn() => Estimates::hindsight( $this->member( 'app dev 2' ), $key, '3' ) );
		$this->call( 'edit_story', array( 'key' => $key, 'hindsight' => '' ), $this->omar );
		$this->assertNull( Stories::get( $this->omar, $key )['hindsight'], '"" takes it off.' );
	}

	public function test_a_hindsight_that_can_t_be_kept_is_refused_before_the_story_moves() {
		$key = $this->started( 'Port the lab' );
		$e   = $this->call( 'check_in', array( 'key' => $key, 'how' => 'done', 'note' => 'Ported.', 'hindsight' => '12' ), $this->dev );
		$this->assertWPError( $e );
		$this->assertStringContainsString( "isn't on the points scale", $e->get_error_message() );
		$this->assertWPError( $this->call( 'check_in', array( 'key' => $key, 'how' => 'pause', 'note' => 'Lunch.', 'hindsight' => '13' ), $this->dev ), 'It goes with done.' );
		$this->assertSame( array( 'active', null ), array( Stories::get( $this->omar, $key )['status'], Stories::get( $this->omar, $key )['hindsight'] ) );
		$this->refused( 'invalid', fn() => Estimates::hindsight( $this->omar, 'MC-0', '13' ) );
		$waiting = Stories::add( $this->omar, 'MC', 'Not started' )['key'];
		Estimates::triage( $this->omar, $waiting, 'task', 'b', '3', 'high', 'Small.', 'MC-0' );
		$this->refused( 'not_started', fn() => Estimates::hindsight( $this->omar, $waiting, '5' ) );
	}
}
