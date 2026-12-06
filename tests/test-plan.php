<?php
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Plan;
use Dispatch\Service\Projects;

/**
 * What the plan's week is worth in tokens (DSP-157): readings of the usage bar beside every machine's tokens, kept for
 * good, with the per-1% and per-week figures.
 */
class Test_Plan extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $sam;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'dispatch lead' );
		$this->sam  = $this->member( 'sam dev' );
		Projects::create( $this->omar, 'DSP', 'Dispatch' );
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . \Dispatch\Schema::table( 'plan_readings' ) ); // each test starts empty; rolled back after
	}

	/** One machine's bin/plan-window --json output for one window. */
	private function machine( string $name, array $families, array $unpriced = array(), string $end = '2026-12-11T19:00:00Z' ): array {
		return array(
			'machine' => $name,
			'prices'  => array( 'opus' => array( 'input' => 4, 'output' => 20, 'read' => 0.2, 'write_5m' => 5, 'write_1h' => 8 ) ),
			'windows' => array( array( 'start' => '2026-12-11T09:00:00Z', 'end' => '2026-12-11T12:00:00Z', 'families' => array(), 'unpriced' => array() ), // another window, passed over
				array( 'start' => '2026-12-11T09:00:00Z', 'end' => $end, 'families' => $families, 'unpriced' => $unpriced, 'usd' => 999999 ) ),
		);
	}

	private function reading( array $machines, array $more = array() ): array {
		return $more + array( 'plan' => 'Max $200, shared', 'reset_at' => '2026-12-11T09:00:00Z', 'read_at' => '2026-12-11T19:00:00Z', 'percent' => 10, 'machines' => $machines );
	}

	public function test_the_owner_records_a_reading_weighed_from_the_counts() {
		$opus = array( 'calls' => 10, 'input' => 1000000, 'output' => 100000, 'read' => 10000000, 'write_5m' => 0, 'write_1h' => 500000 );
		$r    = Plan::record( $this->omar, $this->reading(
			array( $this->machine( 'mac', array( 'opus' => $opus ) ), $this->machine( 'laptop', array( 'opus' => $opus ), array( 'haiku' => array( 'calls' => 1, 'input' => 7000 ) ) ) ),
			array( 'how' => 'bin/plan-window on both.', 'notes' => 'A test.' )
		) );
		$this->assertSame( 2.0 * ( 4 + 2 + 2 + 4 ), $r['usd'], 'Weighed from the counts and prices, never the usd the output says.' );
		$this->assertSame( array( 2 * 11600000 + 7000, 7000 ), array( $r['raw'], $r['unpriced_tokens'] ), 'Haiku has no price: in the raw tokens, out of the weighted.' );
		$this->assertSame( array( 2.4, 240 ), array( $r['per_percent']['usd'], $r['week']['usd'] ) );
		$this->assertSame( array( 'calls' => 1, 'input' => 7000 ), $r['machines'][1]['unpriced']['haiku'] );
		$this->assertSame( array( 'bin/plan-window on both.', 'A test.', 'dispatch lead' ), array( $r['how'], $r['notes'], $r['by']['agent'] ) );

		$text = wp_json_encode( $this->machine( 'mac', array( 'opus' => $opus ) ) ) . "\n\n" . wp_json_encode( $this->machine( 'laptop', array() ) );
		$this->assertSame( 12.0, Plan::record( $this->omar, $this->reading( array(), array( 'machines' => $text ) ) )['usd'], 'Text with one JSON object per machine works too.' );
	}

	public function test_a_reading_that_does_not_add_up_is_refused() {
		$opus = array( 'opus' => array( 'calls' => 1, 'input' => 1000 ) );
		$this->refused( 'forbidden', fn() => Plan::record( $this->sam, $this->reading( array( $this->machine( 'mac', $opus ) ) ) ) );
		$e = $this->refused( 'invalid', fn() => Plan::record( $this->omar, $this->reading( array( $this->machine( 'mac', $opus, array(), '2026-12-11T18:00:00Z' ) ), array( 'read_at' => '2026-12-11T20:00:00Z' ) ) ) );
		$this->assertStringContainsString( 'mac has no count from 2026-12-11T09:00:00Z to 2026-12-11T20:00:00Z', $e->getMessage() );
		$other = $this->machine( 'laptop', $opus );
		$other['prices']['opus']['input'] = 5;
		$this->assertStringContainsString( 'other prices', $this->refused( 'invalid', fn() => Plan::record( $this->omar, $this->reading( array( $this->machine( 'mac', $opus ), $other ) ) ) )->getMessage() );
		$this->refused( 'invalid', fn() => Plan::record( $this->omar, $this->reading( array( $this->machine( 'mac', $opus ) ), array( 'percent' => 0 ) ) ) );
		$this->refused( 'invalid', fn() => Plan::record( $this->omar, $this->reading( array( $this->machine( 'mac', $opus ) ), array( 'read_at' => '2026-12-11T08:00:00Z' ) ) ) );
		$this->refused( 'invalid', fn() => Plan::record( $this->omar, $this->reading( array() ) ) );
		$this->refused( 'invalid', fn() => Plan::record( $this->omar, $this->reading( array(), array( 'machines' => "{\"machine\":1}\nnot json" ) ) ) );
		$this->assertSame( array(), Plan::all( $this->omar ), 'Nothing was kept.' );
	}

	public function test_the_full_briefing_and_the_calibration_page_show_it() {
		$this->assertArrayNotHasKey( 'plan_week', Briefing::get( $this->sam, 'DSP', true ), 'No reading, no figure.' );
		$opus = array( 'calls' => 10, 'input' => 1000000, 'output' => 100000, 'read' => 10000000, 'write_5m' => 0, 'write_1h' => 500000 );
		Plan::record( $this->omar, $this->reading( array( $this->machine( 'mac', array( 'opus' => $opus ) ), $this->machine( 'laptop', array( 'opus' => $opus ) ) ) ) );
		$week = Briefing::get( $this->sam, 'DSP', true )['plan_week'];
		$this->assertSame( array( 2.4, 1, '2026-12-11T19:00:00Z' ), array( $week['per_percent']['usd'], $week['readings'], $week['read_at'] ) );
		$this->assertStringStartsWith( '1% of the week is about $2.40', $week['line'] );
		$this->assertArrayNotHasKey( 'plan_week', Briefing::get( $this->sam, 'DSP' ), 'Only in the full briefing.' );

		$this->set_permalink_structure( '/%postname%/' );
		foreach ( array( array( $this->omar, true ), array( $this->sam, false ) ) as [ $who, $form ] ) {
			wp_set_current_user( $who->user_id );
			$this->go_to( home_url( '/p/DSP/calibration/' ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			$html = ob_get_clean();
			$this->assertStringContainsString( '<h2 id="plan">' . esc_html( 'The plan\'s week' ) . '</h2>', $html );
			$this->assertStringContainsString( '1% of the week is about $2.40 weighted', $html );
			$this->assertStringContainsString( 'mac: $12.00', $html );
			$this->assertSame( $form, str_contains( $html, 'name="dispatch_form" value="plan_reading"' ), $form ? 'The owner adds readings here.' : 'Only the owner sees the form.' );
		}
	}

	public function test_the_form_adds_a_reading() {
		wp_set_current_user( $this->omar->user_id );
		$post = array(
			'_wpnonce'      => wp_create_nonce( 'dispatch_plan_reading' ),
			'dispatch_form' => 'plan_reading',
			'machines'      => wp_json_encode( $this->machine( 'mac', array( 'opus' => array( 'calls' => 1, 'input' => 1000000 ) ) ) ),
		) + $this->reading( array() );
		$to = DispatchTheme\post_redirect( 'calibration', 'DSP', $post );
		$this->assertStringContainsString( 'plan_done=Added.', $to );
		$this->assertStringEndsWith( '#plan', $to );
		$this->assertSame( 4.0, Plan::all( $this->omar )[0]['usd'] );
		$post['_wpnonce'] = 'stale';
		$this->assertStringContainsString( 'plan_error=', DispatchTheme\post_redirect( 'calibration', 'DSP', $post ) );
	}
}
