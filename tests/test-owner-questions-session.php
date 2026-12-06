<?php
use Dispatch\Actor;
use Dispatch\Service\Briefing;
use Dispatch\Service\Estimates;
use Dispatch\Service\Projects;
use Dispatch\Service\Questions;
use Dispatch\Service\Stories;

/** The session briefing counts the questions waiting on the owner and says to put them to the owner in chat (DSP-143). */
class Test_Owner_Questions_Session extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $dev;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'mc1 lead' );
		Projects::create( $this->omar, 'MC', 'Mech campaigns' );
		$this->dev = $this->member( 'mc1 dev 1' );
	}

	private function story( string $title ): string {
		$key = Stories::add( $this->omar, 'MC', $title )['key'];
		Estimates::triage( $this->omar, $key, 'task', 'Done when it runs.', '3', 'high', 'Small.', 'MC-0' );
		return $key;
	}

	public function test_the_session_briefing_counts_open_questions_naming_the_oldest_and_says_to_ask_in_chat() {
		$this->assertStringNotContainsString( 'Questions waiting on the owner', Briefing::session( $this->dev, 'MC' ), 'None open: nothing said.' );
		$a  = $this->story( 'Run the installer' );
		$b  = $this->story( 'Pick the icon' );
		$q1 = Questions::ask( $this->dev, $a, 'Run the installer on your PC and say if it worked.', 'Run it.' );
		Questions::ask( $this->dev, $b, 'Blue or red icon?', 'Blue.' );
		$line = "Questions waiting on the owner: 2 (oldest Q{$q1['id']} on $a). When the owner is here, put them to the owner in chat, the oldest first (the question prompt where there is one), and record each answer with answer_question, saying it was given in chat; never answer one yourself.";
		$this->assertStringContainsString( "\n$line", Briefing::session( $this->dev, 'MC' ), 'For every agent, its own and others\'.' );

		Questions::answer( $this->omar, (int) $q1['id'], 'It worked (given in chat).' );
		$this->assertStringContainsString( 'Questions waiting on the owner: 1 (oldest Q' . ( $q1['id'] + 1 ) . " on $b)", Briefing::session( $this->omar, 'MC' ), 'Answered: off the count.' );
	}
}
