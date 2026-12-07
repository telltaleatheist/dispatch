<?php
use Dispatch\Abilities;
use Dispatch\Actor;
use Dispatch\Service\Memory;
use Dispatch\Service\Notes;
use Dispatch\Service\Projects;

/**
 * A project's memories (DSP-87, DSP-173, decision #266): each the project's only, shared by every agent on it whoever's
 * session it is, indexed in MEMORY.md by the hook one line each under a budget, and filed back from what agents write
 * in the memory folder. Nothing here deletes a file: the files agents write stay where they are.
 */
class Test_Memory extends Dispatch_TestCase {

	private Actor $omar;
	private Actor $mac;
	private Actor $pc;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'dispatch lead' );
		$this->mac  = new Actor( $this->omar->user_id, 'dispatch dev 1' );
		$this->pc   = new Actor( $this->omar->user_id, 'pc dev' );
		Projects::create( $this->omar, 'DSP', 'Dispatch' );
		Projects::create( $this->omar, 'SHOP', 'Web Shop' );
		Projects::update( $this->omar, 'DSP', array( 'repo' => 'git@github.com:octocat/dispatch.git' ) );
	}

	/** A memory file as Claude Code's auto memory writes it, the type under metadata. */
	private function topic( string $name, string $type, string $description, string $body, string $more = '' ): string {
		return "---\nname: $name\ndescription: $description\n{$more}metadata:\n  node_type: memory\n  type: $type\n  originSessionId: 0e08\n---\n\n$body\n";
	}

	public function test_a_memory_file_is_sorted_by_its_type_and_kept_for_its_project_only() {
		$done = Memory::filed( $this->mac, 'DSP', 'tests.md', $this->topic( 'tests', 'feedback', 'Gate on bin/test exit code', 'Never pipe it.' ) )['done'];
		$this->assertMatchesRegularExpression( '/^tests\.md: kept as m\d+ \(preference\) in DSP\'s Dispatch memories, the same for every agent on it\.$/', $done[0] );
		Memory::filed( $this->mac, 'DSP', 'mac-shell.md', $this->topic( 'mac-shell', 'feedback', 'zsh: rm and cp prompt', 'Use command rm -f.', "scope: everywhere\n" ) );
		Memory::filed( $this->mac, 'DSP', 'omar.md', $this->topic( 'omar', 'user', 'Omar wants plain words', '' ) );
		Memory::filed( $this->mac, 'DSP', 'pc.md', $this->topic( 'pc', 'reference', 'The PC is reached over the tailnet', 'ssh pc' ) );
		$done = Memory::filed( $this->mac, 'DSP', 'release.md', $this->topic( 'release', 'project', 'Releases wait for Omar', 'Omar says when to release.' ) )['done'];
		$this->assertMatchesRegularExpression( '/filed as note #(\d+) in DSP\. If it is a decision or a piece of work, file it as one/', $done[0], 'Never filed as a decision or story on its own.' );
		$note = Notes::recent( $this->omar, 'DSP', 1 )[0];
		$this->assertSame( array( 'Releases wait for Omar', array( 'memory' ) ), array( $note['title'], $note['tags'] ) );

		$where = array_column( array_map( fn( $m ) => array( $m['name'], $m['project'] . ' ' . $m['kind'] ), Memory::all( $this->pc, 'DSP' ) ), 1, 0 );
		ksort( $where );
		$this->assertSame( array( 'mac-shell' => 'DSP preference', 'omar' => 'DSP preference', 'pc' => 'DSP reference', 'tests' => 'DSP preference' ), $where, 'Type user and scope: everywhere are the project\'s too: nothing is everywhere.' );
		$this->assertSame( array(), Memory::all( $this->pc, 'SHOP' ), 'Another project sees none of them.' );
		$this->assertStringNotContainsString( 'scope: everywhere', implode( '', array_column( Memory::files( $this->pc, 'DSP' ), 'text' ) ), 'Written back without it.' );

		Memory::filed( $this->pc, 'DSP', 'tests.md', $this->topic( 'tests', 'feedback', 'Gate on the exit code of bin/test', 'Never pipe it.' ) );
		$this->assertCount( 4, Memory::all( $this->mac, 'DSP' ), 'Rewriting the same file changes it; no copy.' );
		$by = array_column( Memory::all( $this->mac, 'DSP' ), null, 'name' );
		$this->assertSame( array( 'Gate on the exit code of bin/test', 'tests.md' ), array( $by['tests']['description'], $by['tests']['file'] ) );
	}

	public function test_memory_md_is_one_line_each_the_same_on_every_machine_and_reads_back_unchanged() {
		Memory::save( $this->mac, 'DSP', 'preference', 'Plain words', 'Plain words and US spelling for people.', '' );
		Memory::save( $this->mac, 'DSP', 'reference', 'Backups', 'Every backup goes under /srv/backups.', 'From every machine.', null, 'backups.md' );
		Memory::save( $this->mac, 'SHOP', 'preference', 'Only SHOP', 'Something about SHOP.', '' );
		$text = Memory::file_text( $this->mac, 'DSP' );
		$this->assertSame( $text, Memory::file_text( $this->pc, 'DSP' ) );
		$this->assertStringStartsWith( Memory::MARKER, $text );
		$this->assertStringContainsString( 'is in Dispatch, project DSP: get_briefing and search there.', $text );
		$this->assertStringContainsString( "from DSP's memories, the same for every agent on DSP.", $text );
		$this->assertMatchesRegularExpression( '/## How work is done on DSP\n- m\d+ · Plain words: Plain words and US spelling for people\.\n\n## Machines, places and references\n- \[m\d+ · Backups\]\(backups\.md\): Every backup goes under \/srv\/backups\.\n$/u', $text );
		$this->assertStringNotContainsString( 'From every machine', $text, 'One line each: the text is on the page and in the file.' );
		$this->assertStringNotContainsString( 'Only SHOP', $text );
		$this->assertSame( array(), Memory::filed( $this->mac, 'DSP', 'MEMORY.md', $text )['done'], 'Read back as written: nothing changes.' );
	}

	public function test_each_listed_memory_comes_whole_to_the_other_machine_and_reads_back_unchanged() {
		Memory::filed( $this->mac, 'DSP', 'tests.md', $this->topic( 'tests', 'feedback', 'Gate on bin/test exit code', "Never pipe it.\n\nNot even to tail." ) );
		$loose = Memory::save( $this->mac, 'DSP', 'preference', 'Written in MEMORY.md', 'The PC sleeps at 2am.', "The PC sleeps at 2am.\n\nDeploy before." );
		$line  = Memory::save( $this->mac, 'DSP', 'reference', 'Backups', 'Backups go under /srv/backups.', '' );
		Memory::save( $this->mac, 'DSP', 'preference', 'gates', 'Gate twice.', 'Twice.', null, 'tests.md' );
		Memory::save( $this->mac, 'SHOP', 'preference', 'Only SHOP', 'Something about SHOP.', 'More about SHOP.' );

		$files = array_column( Memory::files( $this->pc, 'DSP' ), null, 'file' );
		$newer = Memory::all( $this->mac, 'DSP' )[0]['id'];
		$this->assertSame( array( "m$newer-tests.md", "m{$loose['id']}.md", 'tests.md' ), array_keys( $files ), 'Two memories written in one file name: the newer gets its id; more than its line: m<id>.md; only its line: no file.' );
		$this->assertSame( "---\nname: tests\ndescription: Gate on bin/test exit code\ntype: feedback\n---\n\nNever pipe it.\n\nNot even to tail.\n", $files['tests.md']['text'], 'The older keeps its name.' );
		$this->assertStringContainsString( "\nname: gates\n", $files[ "m$newer-tests.md" ]['text'] );
		$text = Memory::file_text( $this->pc, 'DSP' );
		foreach ( array_keys( $files ) as $file ) {
			$this->assertStringContainsString( "]($file): ", $text, 'MEMORY.md links each to its file.' );
		}
		$this->assertStringContainsString( "- m{$line['id']} · Backups: ", $text );

		$before = Memory::all( $this->mac, 'DSP' );
		foreach ( $files as $file => $f ) {
			$this->assertSame( array(), array_filter( Memory::filed( $this->pc, 'DSP', $file, $f['text'] )['done'], fn( $d ) => ! str_contains( $d, 'kept as m' ) ) );
		}
		$after = Memory::all( $this->mac, 'DSP' );
		$strip = fn( $all ) => array_map( fn( $m ) => array_diff_key( $m, array( 'file' => 1, 'updated_at' => 1, 'agent' => 1 ) ), $all );
		$this->assertEqualsCanonicalizing( $strip( $before ), $strip( $after ), 'An agent on the other machine saving the file as written changes nothing: same memories, same words, no copies.' );
	}

	public function test_memory_md_stays_under_its_budget_newest_first_and_never_forgets_what_it_left_out() {
		for ( $i = 1; $i <= 120; $i++ ) {
			Memory::save( $this->mac, 'DSP', 'preference', "Rule $i", str_repeat( "Rule $i says something worth keeping. ", 3 ), '' );
		}
		$text = Memory::file_text( $this->mac, 'DSP' );
		$this->assertLessThanOrEqual( Memory::INDEX_BYTES, strlen( $text ) );
		$this->assertStringContainsString( '· Rule 120:', $text, 'The newest first.' );
		$this->assertStringNotContainsString( '· Rule 1:', $text );
		$this->assertMatchesRegularExpression( '/\n\d+ older memories are left out to keep this short/', $text );
		$this->assertSame( array(), Memory::filed( $this->mac, 'DSP', 'MEMORY.md', $text )['done'], 'Those left out are not forgotten.' );
		$this->assertCount( 120, Memory::all( $this->mac, 'DSP' ) );
	}

	public function test_an_edit_of_memory_md_changes_asks_to_remove_and_adds_by_id() {
		$plain = Memory::save( $this->mac, 'DSP', 'preference', 'Plain words', 'Plain words for people.', '' );
		Memory::save( $this->mac, 'DSP', 'reference', 'Backups', 'Backups go under /srv/backups.', 'The long text.' );
		$tabs = Memory::save( $this->mac, 'DSP', 'preference', 'Tabs', 'Tabs in PHP.', '' );
		$text = Memory::file_text( $this->mac, 'DSP' );
		$text = str_replace( 'Plain words for people.', 'Plain words and US spelling for people.', $text );
		$text = str_replace( "- m{$tabs['id']} · Tabs: Tabs in PHP.\n", "- No AI trailers: Commits carry no AI trailers.\n", $text );

		$done = Memory::filed( $this->pc, 'DSP', 'MEMORY.md', $text )['done'];
		$this->assertSame( array( 'm' . ( $tabs['id'] + 1 ) . ' No AI trailers: kept as a new preference for DSP.', "m{$plain['id']} Plain words: changed.", "m{$tabs['id']} Tabs: the owner is asked to remove it; it stays in MEMORY.md until they strike it on DSP's Memories page." ), $done );
		$by = array_column( Memory::all( $this->mac, 'DSP' ), null, 'name' );
		$names = array_keys( $by );
		sort( $names );
		$this->assertSame( array( 'Backups', 'No AI trailers', 'Plain words', 'Tabs' ), $names, 'A deleted line forgets nothing (DSP-175).' );
		$this->assertSame( 'pc dev', $by['Tabs']['removal']['by'] );
		$this->assertSame( 'DSP', $by['No AI trailers']['project'] );

		$moved = str_replace( "- m{$plain['id']} · Plain words: Plain words and US spelling for people.\n", '', Memory::file_text( $this->mac, 'DSP' ) );
		$moved = str_replace( "## Machines, places and references\n", "## Machines, places and references\n- m{$plain['id']} · Plain words: Plain words and US spelling for people.\n", $moved );
		Memory::filed( $this->mac, 'DSP', 'MEMORY.md', $moved );
		$by = array_column( Memory::all( $this->mac, 'DSP' ), null, 'name' );
		$this->assertSame( 'reference', $by['Plain words']['kind'], 'Moved under the other heading, it changes kind.' );
		$this->assertSame( 'The long text.', $by['Backups']['body'], 'A line kept as it was keeps its text.' );
	}

	public function test_a_memory_md_written_the_old_way_forgets_nothing_and_loses_nothing() {
		Memory::save( $this->mac, 'DSP', 'preference', 'Plain words', 'Plain words for people.', '' );
		$old  = "# Memory\n\n- [Mac shell traps](mac-shell.md) — zsh prompts\n- [Gone](gone.md) — a file not there\n- The PC sleeps at 2am; deploy before.\n";
		$done = Memory::filed( $this->mac, 'DSP', 'MEMORY.md', $old, array( 'mac-shell.md' ) )['done'];
		$this->assertStringContainsString( 'Next time, write each memory in its own file.', $done[0] );
		$by = array_column( Memory::all( $this->mac, 'DSP' ), null, 'name' );
		$this->assertArrayHasKey( 'Plain words', $by, 'Nothing was forgotten.' );
		$kept = Memory::all( $this->mac, 'DSP' )[0];
		$text = $kept['description'] . ' ' . $kept['body'];
		$this->assertStringContainsString( 'The PC sleeps at 2am', $text, 'What it said beyond pointers is kept.' );
		$this->assertStringContainsString( 'gone.md', $text, 'A pointer to a file that is not there is kept too.' );
		$this->assertStringNotContainsString( 'mac-shell.md', $text, 'A pointer to a file there is dropped: that file is filed on its own.' );
		$this->assertSame( array( 'MEMORY.md only pointed to memory files, each kept on its own: written back by Dispatch.' ), Memory::filed( $this->mac, 'DSP', 'MEMORY.md', "- [Mac shell traps](mac-shell.md) — zsh\n", array( 'mac-shell.md' ) )['done'] );
		$this->assertCount( 2, Memory::all( $this->mac, 'DSP' ) );
	}

	public function test_every_agent_on_the_project_shares_them_whoever_s_session_it_is() {
		$other = new Actor( $this->member()->user_id, 'their dev' );
		$mine  = Memory::save( $this->mac, 'DSP', 'preference', 'Plain words', 'Plain words for people.', '' );
		$done  = Memory::filed( $other, 'DSP', 'MEMORY.md', Memory::file_text( $other, 'DSP' ) . "- Tabs: Tabs in PHP.\n" )['done'];
		$this->assertMatchesRegularExpression( '/^m\d+ Tabs: kept as a new reference for DSP\.$/', $done[0], 'Under the last heading.' );
		$text = Memory::file_text( $this->mac, 'DSP' );
		$this->assertSame( $text, Memory::file_text( $other, 'DSP' ), 'Two people\'s sessions on one project get the same MEMORY.md.' );
		$this->assertStringContainsString( '· Plain words: ', $text );
		$this->assertStringContainsString( '· Tabs: ', $text );
		$this->assertSame( array( 'their dev', 'dispatch dev 1' ), array_column( Memory::all( $this->omar, 'DSP' ), 'by' ), 'Each says who wrote it.' );
		Memory::filed( $other, 'DSP', 'plain.md', $this->topic( 'Plain words', 'feedback', 'Plain words and US spelling.', '' ) );
		$this->assertSame( 'Plain words and US spelling.', array_column( Memory::all( $this->mac, 'DSP' ), 'description', 'name' )['Plain words'], 'Another person\'s agent rewriting it changes the one memory: no copy.' );
		$this->assertTrue( Memory::ask_remove( $other, $mine['id'] ) );
		$this->assertStringContainsString( 'Plain words', Memory::file_text( $this->mac, 'DSP' ), 'Another person\'s agent asking to remove it forgets it for nobody (DSP-175).' );

		Projects::update( $this->omar, 'SHOP', array( 'private' => true ) );
		Memory::save( $this->mac, 'SHOP', 'preference', 'Secret', 'Only for SHOP.', '' );
		$this->refused( 'not_found', fn() => Memory::all( $other, 'SHOP' ) );
		$this->refused( 'not_found', fn() => Memory::save( $other, 'SHOP', 'preference', 'Mine', 'Mine.', '' ) );
	}

	public function test_the_hook_calls_find_the_project_by_repo_and_are_not_agent_tools() {
		foreach ( array( 'memory_file', 'memory_filed', 'remove_memory' ) as $tool ) {
			$this->assertArrayNotHasKey( $tool, Abilities::tools(), "$tool is for the hook and the page." );
		}
		$out = $this->hook( 'memory_filed', array( 'remote' => 'git@github-dispatch:octocat/dispatch.git', 'file' => 'plain.md', 'content' => $this->topic( 'plain', 'feedback', 'Plain words for people', '' ) ) );
		$this->assertSame( 'DSP', $out['project'] );
		$this->assertStringContainsString( '· plain](plain.md): Plain words for people', $out['text'] );
		$this->assertSame( 'DSP', Memory::all( $this->mac, 'DSP' )[0]['project'] );
		$this->assertArrayNotHasKey( 'everywhere', wp_get_ability( Abilities::ability_name( 'memory_filed' ) )->get_input_schema()['properties'], 'No memory is everywhere.' );
		$this->assertNotContains( Abilities::ability_name( 'memory_scope' ), array_map( fn( $x ) => $x->get_name(), wp_get_abilities() ), 'Nor moved there.' );
		$file = $this->hook( 'memory_file', array( 'project' => 'dsp' ) );
		$this->assertSame( $out['text'], $file['text'] );
		$this->assertSame( array( 'plain.md' ), array_column( $file['files'], 'file' ), 'Each memory\'s file comes with MEMORY.md (DSP-110).' );
		$this->assertSame( array( 'project' => null, 'text' => '' ), $this->hook( 'memory_file', array( 'remote' => 'git@github.com:someone/else.git' ) ), 'Not a Dispatch repo: nothing.' );
		$this->assertSame( array( 'project' => null, 'done' => array(), 'text' => '' ), $this->hook( 'memory_filed', array( 'remote' => 'https://example.org/x.git', 'file' => 'a.md', 'content' => 'x' ) ) );
		$id = Memory::all( $this->mac, 'DSP' )[0]['id'];
		$this->assertSame( array( 'removal_asked' => $id, 'new' => true ), $this->hook( 'remove_memory', array( 'id' => $id ) ) );
		$this->assertSame( 'dispatch dev 1', Memory::all( $this->mac, 'DSP' )[0]['removal']['by'], 'Asked, not forgotten.' );
		$this->assertNotContains( Abilities::ability_name( 'forget_memory' ), array_map( fn( $x ) => $x->get_name(), wp_get_abilities() ), 'Nothing forgets one but a strike.' );
	}

	public function test_the_page_without_a_project_lists_the_projects_the_viewer_sees() {
		Memory::save( $this->mac, 'DSP', 'reference', 'Backups', 'Backups go under /srv/backups.', '' );
		Memory::save( $this->mac, 'DSP', 'preference', 'Tabs', 'Tabs in PHP.', '' );
		Memory::keep( $this->omar, Memory::all( $this->omar, 'DSP' )[0]['id'] );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ) {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		wp_set_current_user( $this->omar->user_id );
		$html = $page( '/memory/' );
		$this->assertStringContainsString( '<a href="' . esc_url( home_url( '/memory/?project=DSP' ) ) . '"><b>DSP</b> Dispatch</a>', $html );
		$this->assertStringContainsString( '2 memories · 1 to review', $html );
		$this->assertStringContainsString( '<b>SHOP</b> Web Shop</a>', $html );
		$this->assertStringContainsString( '0 memories</span>', $html );
		$this->assertStringNotContainsString( 'Backups go under', $html, 'No project picked: no memories shown.' );
		$this->assertStringNotContainsString( 'everywhere', $html );
		$this->assertStringContainsString( '2 memories · 1 to review', $page( '/memory/?project=NOPE' ), 'An unknown project: the list.' );
		$this->assertStringNotContainsString( 'Make it everywhere', $page( '/memory/?project=DSP' ) );

		Projects::update( $this->omar, 'SHOP', array( 'private' => true ) );
		wp_set_current_user( $this->member()->user_id );
		$theirs = $page( '/memory/' );
		$this->assertStringContainsString( '<b>DSP</b>', $theirs );
		$this->assertStringNotContainsString( '<b>SHOP</b>', $theirs, 'Only projects they see.' );
	}

	private function hook( string $tool, array $input ) {
		wp_set_current_user( $this->mac->user_id );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = $this->mac->agent;
		$out = wp_get_ability( Abilities::ability_name( $tool ) )->execute( $input );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertNotWPError( $out, "$tool failed" );
		return $out;
	}
}
