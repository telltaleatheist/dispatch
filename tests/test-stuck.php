<?php
use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Service\Briefing;
use Dispatch\Service\Entries;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;

/** Stories waiting with no one asked are listed for the lead, so it never reports "done" past them (DSP-142). */
class Test_Stuck extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'app lead' );
		Projects::create( $this->omar, 'MC', 'Mail campaigns' );
		Projects::update( $this->omar, 'MC', array( 'lead' => 'app lead' ) );
		$this->dev = $this->member( 'app dev 1' );
	}

	/** A story the dev worked on, left $how (paused, review or blocked), quiet for $hours. */
	private function left( string $title, string $how, float $hours ): string {
		$key = Stories::add( $this->omar, 'MC', $title )['key'];
		Estimates::triage( $this->omar, $key, 'task', 'Done when it runs.', '3', 'high', 'Small.', 'MC-0' );
		Workflow::check_out( $this->dev, $key );
		Entries::log_work( $this->dev, $key, 'Built.' );
		if ( 'blocked' === $how ) {
			$installer = Stories::add( $this->omar, 'MC', 'The installer' )['key'];
			Workflow::move( $this->dev, $key, 'blocked', 'Waits on the installer.', false, array( $installer ) );
		} else {
			Workflow::check_in( $this->dev, $key, 'review' === $how ? 'done' : 'pause', 'Built.' );
		}
		$this->quiet( $key, $hours );
		return $key;
	}

	private function quiet( string $key, float $hours ): void {
		Db::update( 'stories', array( 'updated_at' => gmdate( 'Y-m-d H:i:s', (int) ( time() - $hours * 3600 ) ) ), array( 'id' => (int) Stories::row( $this->omar, $key )['id'] ) );
	}

	public function test_the_lead_hears_of_stories_quiet_over_twelve_hours_with_no_one_asked_the_oldest_three() {
		$a = $this->left( 'Run the installer on Windows', 'paused', 40 );
		$b = $this->left( 'Check the signed build', 'review', 30 );
		$c = $this->left( 'Upload the kit', 'blocked', 20 );
		$this->left( 'Test the launcher', 'paused', 13 ); // the fourth: past the limit
		$this->left( 'A fresh one', 'paused', 11 );
		$working = Stories::add( $this->omar, 'MC', 'Port the lab' )['key'];
		Estimates::triage( $this->omar, $working, 'task', 'b', '3', 'high', 'Small.', 'MC-0' );
		Workflow::check_out( $this->member( 'app dev 2' ), $working );
		$this->quiet( $working, 60 ); // checked out: its clock pauses it when quiet, not this list
		$asked = $this->left( 'Omar tests the repair', 'review', 50 );
		Questions::ask( $this->omar, $asked, 'Run the repair on your PC and say if it worked.', 'Run it.' );
		$this->quiet( $asked, 50 );

		$b_lead = Briefing::get( $this->omar, 'MC' );
		$this->assertSame( array( array( $a, 'paused', 40 ), array( $b, 'review', 30 ), array( $c, 'blocked', 20 ) ), array_map( fn( $s ) => array( $s['key'], $s['status'], $s['quiet_hours'] ), $b_lead['stuck'] ), 'Oldest first, at most 3; not under 12 h, not with a question open.' );
		$line = "Stuck, waiting on nobody: $a Run the installer on Windows (paused, quiet 40h); $b Check the signed build (in Review, quiet 30h); $c Upload the kit (Blocked, quiet 20h). If one waits on the owner (a test only they can run, a decision, access), ask_owner saying exactly what to do; otherwise move it on.";
		$this->assertStringEndsWith( $line, $b_lead['next_step'], 'In the lead\'s next step, whatever it does next.' );
		$this->assertStringContainsString( "\n$line", Briefing::session( $this->omar, 'MC' ), 'And in its session briefing.' );

		$dev = Briefing::get( $this->dev, 'MC' );
		$this->assertCount( 3, $dev['stuck'], 'Listed for anyone who asks.' );
		$this->assertStringNotContainsString( 'Stuck, waiting on nobody', $dev['next_step'] . Briefing::session( $this->dev, 'MC' ), 'A dev isn\'t told: it\'s the lead\'s to chase.' );

		Entries::comment( $this->omar, $a, 'Asked Omar in the chat.' );
		$this->assertNotContains( $a, array_column( Briefing::get( $this->omar, 'MC' )['stuck'], 'key' ), 'Activity on it: not stuck.' );
	}

	public function test_with_no_lead_named_anyone_is_told_and_with_nothing_stuck_nothing_is_said() {
		$this->left( 'A fresh one', 'paused', 11 );
		$this->assertSame( array(), Briefing::get( $this->omar, 'MC' )['stuck'], 'Quiet under 12 h.' );
		$this->assertStringNotContainsString( 'Stuck', Briefing::get( $this->omar, 'MC' )['next_step'] );
		Projects::update( $this->omar, 'MC', array( 'lead' => '' ) );
		$this->left( 'Run the installer on Windows', 'paused', 40 );
		$this->assertStringContainsString( 'Stuck, waiting on nobody', Briefing::get( $this->dev, 'MC' )['next_step'] );
		Workflow::check_out( $this->dev, 'MC-2' );
		$this->assertStringNotContainsString( 'Stuck', Briefing::get( $this->dev, 'MC' )['next_step'], 'Working on a story: that comes first.' );
	}
}
