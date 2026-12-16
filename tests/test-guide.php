<?php
use Dispatch\Abilities;
use Dispatch\Guide;

/**
 * The guide for agents: GET /wp-json/dispatch/v1/docs, the get_guide tool and the /guide/ page.
 */
class Test_Guide extends Dispatch_TestCase {

	private function get( string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( $query );
		return rest_get_server()->dispatch( $request );
	}

	public function test_the_docs_route_describes_every_tool_and_the_workflow() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_member' ) ) );
		$r = $this->get( '/dispatch/v1/docs' );
		$this->assertSame( 200, $r->get_status() );
		$data = $r->get_data();
		$this->assertSame( array_keys( Abilities::tools() ), array_column( $data['tools'], 'name' ) );
		$this->assertSame( rest_url( 'mcp/dispatch' ), $data['mcp'] );
		$this->assertSame( array( 'blocked', 'wontdo' ), $data['workflow']['moves']['inbox'] );
		$triage = array_values( array_filter( $data['tools'], fn( $t ) => 'triage' === $t['name'] ) )[0];
		$this->assertSame( array( 'POST', false ), array( $triage['method'], $triage['readonly'] ) );
		$this->assertSame( array( 'key', 'type', 'body' ), $triage['required'], 'An epic is triaged without points, so points are checked by the service.' );
		$this->assertStringContainsString( '## The standard', $data['markdown'] );
	}

	public function test_the_docs_need_a_dispatch_login() {
		wp_set_current_user( 0 );
		$this->assertContains( $this->get( '/dispatch/v1/docs' )->get_status(), array( 401, 403 ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertContains( $this->get( '/dispatch/v1/docs' )->get_status(), array( 401, 403 ) );
	}

	public function test_the_markdown_covers_every_tool_and_every_input() {
		$md = Guide::markdown();
		foreach ( Abilities::tools() as $name => $t ) {
			$this->assertStringContainsString( "### `$name`", $md );
			foreach ( array_keys( $t['input'] ) as $field ) {
				// Up to the next heading (a description may hold a #, like link's #12).
				$this->assertMatchesRegularExpression( '/### `' . $name . '`(?:(?!\n#).)*- `' . $field . '` \(/s', $md, "$name's $field is missing." );
			}
		}
		$this->assertStringContainsString( '| Review | Done, Paused, Blocked, Won\'t do |', $md, 'The moves table should come from the workflow.' );
		$this->assertStringContainsString( 'Authorization: Basic', $md );
		$this->assertStringContainsString( '"Basic ${DISPATCH_KEY}"', $md );
		// The name, set the way each shell takes it (bash's form fails in PowerShell), with PowerShell's $env intact.
		$this->assertStringContainsString( '`DISPATCH_AGENT="<its name>" claude` (bash or zsh)', $md );
		$this->assertStringContainsString( '`$env:DISPATCH_AGENT = "<its name>"; claude` (PowerShell)', $md );
		$this->assertStringContainsString( '`set "DISPATCH_AGENT=<its name>" && claude` (cmd)', $md );
	}

	/**
	 * The skill opens with the tools that exist today, so no agent calls one that's only planned (DSP-88). The list
	 * is the installers' own copy of the skill, so it must name every tool and nothing else, and mark none "(coming)".
	 */
	/**
	 * The skill names only tools that exist (DSP-121): it points at get_guide for the list instead of keeping its own,
	 * so it can't go stale, and no retired name is left in it.
	 */
	public function test_the_skill_names_only_tools_that_exist() {
		$skill = '';
		foreach ( array_keys( \Dispatch\Client::FILES ) as $name ) {
			if ( str_ends_with( $name, '.md' ) ) {
				$skill .= \Dispatch\Installer::payload( $name );
			}
		}
		$this->assertStringContainsString( 'get_guide(section: "<tool>")', \Dispatch\Installer::payload( 'SKILL.md' ), 'The skill points at the guide for the tools.' );
		preg_match_all( '/`([a-z_]+)\(/', $skill, $called );
		$exist = array_keys( Abilities::tools() + Abilities::rest_only() );
		$this->assertSame( array(), array_values( array_unique( array_diff( $called[1], $exist ) ) ), 'The skill calls tools that don\'t exist.' );
		preg_match_all( '/`([a-z_]+)`/', $skill, $named );
		$this->assertSame( array(), array_values( array_unique( array_intersect( array_merge( $called[1], $named[1] ), array_keys( Abilities::RETIRED ) ) ) ), 'The skill names retired tools.' );
		$this->assertStringNotContainsString( '*(coming)*', $skill, 'A tool marked coming invites a call that fails; name only what exists, and the stand-in.' );
	}

	public function test_get_guide_is_a_tool_and_tools_without_inputs_take_no_input() {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_member' ) ) );
		$_SERVER['HTTP_X_DISPATCH_AGENT'] = 'app dev 1';
		$guide = wp_get_ability( 'dispatch/get-guide' )->execute( null );
		$this->assertIsArray( $guide, is_wp_error( $guide ) ? $guide->get_error_message() : '' );
		unset( $_SERVER['HTTP_X_DISPATCH_AGENT'] );
		$this->assertStringStartsWith( '# Dispatch: the guide for agents', $guide['guide'] );

		$r = $this->get( '/wp-abilities/v1/abilities/dispatch/list-projects/run' );
		$this->assertSame( 200, $r->get_status(), 'A call with no input at all should work: ' . wp_json_encode( $r->get_data() ) );
	}

	public function test_the_markdown_renderer_escapes_and_formats() {
		$html = DispatchTheme\markdown( "## Deploy\n\nRun `rm -rf <dir>` **carefully**, see [the docs](https://example.org/a?b=1&c=2).\n\n<script>alert(1)</script>\n\n- one\n- two *maybe*\n\n| A | B |\n|---|---|\n| x | `y` |\n\n```\n<b>not bold</b>\n```" );
		$this->assertStringContainsString( '<h2 id="deploy">Deploy</h2>', $html );
		$this->assertStringContainsString( '<code>rm -rf &lt;dir&gt;</code>', $html );
		$this->assertStringContainsString( '<strong>carefully</strong>', $html );
		$this->assertStringContainsString( '<a href="https://example.org/a?b=1&#038;c=2">the docs</a>', $html );
		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '<ul><li>one</li><li>two <em>maybe</em></li></ul>', $html );
		$this->assertStringContainsString( '<tr><th>A</th><th>B</th></tr><tr><td>x</td><td><code>y</code></td></tr>', $html );
		$this->assertStringContainsString( '<pre><code>&lt;b&gt;not bold&lt;/b&gt;</code></pre>', $html );
		$this->assertStringNotContainsString( 'href="javascript', DispatchTheme\markdown( '[x](javascript:alert(1))' ) );
	}

	public function test_the_guide_page_renders_it() {
		$this->set_permalink_structure( '/%postname%/' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'dispatch_member' ) ) );
		$this->go_to( home_url( '/guide/' ) );
		$this->assertSame( 'guide', DispatchTheme\route()[0] );
		ob_start();
		require get_template_directory() . '/templates/page.php';
		$html = ob_get_clean();
		$this->assertStringContainsString( '<h2 id="the-standard">The standard</h2>', $html );
		$this->assertStringContainsString( '<h3 id="check_out"><code>check_out</code></h3>', $html );
	}

	public function test_the_points_scale_is_in_the_guide_from_the_code() {
		$md = Guide::markdown();
		$this->assertStringContainsString( '## Points', $md );
		foreach ( \Dispatch\Service\Estimates::SCALE as $v => [ $like, $anchors, $real ] ) {
			$this->assertStringContainsString( "| **$v** | $like | " . implode( ' ', $anchors ) . ' | ' . implode( ' ', $real ) . ' |', $md );
			$this->assertNotEmpty( $real, "$v has real finished stories (DSP-245)." );
		}
		$this->assertSame( array( 1, 2, 3, 5, 8, 13, 21, 34 ), array_column( Guide::data()['scale'], 'points' ) );
		$this->assertSame( array_map( 'intval', \Dispatch\Service\Estimates::POINTS ), array_keys( \Dispatch\Service\Estimates::SCALE ), 'Every value on the scale has anchors.' );
		$this->assertStringContainsString( 'against the anchors', wp_get_ability( \Dispatch\Abilities::ability_name( 'triage' ) )->get_input_schema()['properties']['points']['description'] );
		$this->assertStringContainsString( '<h2 id="points">Points</h2>', \DispatchTheme\markdown( $md ) );
	}

	/**
	 * get_guide comes in sections (DSP-99): with none it gives the introduction and the contents, a few KB rather than
	 * the whole guide; a heading or a tool's name gives that section alone; full: true gives the whole guide.
	 */
	public function test_get_guide_gives_the_contents_a_section_or_all_of_it() {
		$md       = Guide::markdown();
		$contents = Guide::part()['guide'];
		$this->assertStringStartsWith( '# Dispatch: the guide for agents', $contents );
		$this->assertStringContainsString( '## Contents', $contents );
		$this->assertStringContainsString( '- Points (', $contents );
		$this->assertStringContainsString( 'check_out', $contents, 'The contents should name the tools.' );
		$this->assertLessThan( 6000, strlen( $contents ), 'The contents should be a few KB.' );
		$this->assertLessThan( strlen( $md ) / 5, strlen( $contents ) );

		$points = Guide::part( 'points' );
		$this->assertSame( 'Points', $points['section'] );
		$this->assertStringStartsWith( '## Points', $points['guide'] );
		$this->assertStringNotContainsString( '## Bringing a project in', $points['guide'], 'A section stops at the next one.' );
		$tool = Guide::part( '`check_out`' );
		$this->assertStringStartsWith( '### `check_out`', $tool['guide'] );
		$this->assertStringNotContainsString( '### `check_out_next`', $tool['guide'] );
		$this->assertStringContainsString( '- `next` (boolean, optional)', $tool['guide'] );
		$this->assertSame( 'The tools', Guide::part( 'the tools' )['section'] );

		$this->assertSame( $md, Guide::part( 'points', true )['guide'] );
		try {
			Guide::part( 'no such thing' );
			$this->fail( 'An unknown section should be refused.' );
		} catch ( \Dispatch\Error $e ) {
			$this->assertStringContainsString( 'no section', $e->getMessage() );
		}
	}

	/**
	 * "Beyond the tools" (DSP-222): the website's pages with their addresses, searching, files and REST, a section of
	 * its own that get_guide lists, with this site's addresses and the abilities kept out of the tool list.
	 */
	public function test_beyond_the_tools_is_a_section_with_the_sites_addresses() {
		$this->assertStringContainsString( "\n- Beyond the tools (", Guide::part()['guide'] );
		$part = Guide::part( 'beyond the tools' );
		$this->assertSame( 'Beyond the tools', $part['section'] );
		$this->assertStringStartsWith( '## Beyond the tools', $part['guide'] );
		$this->assertStringNotContainsString( '## Retired tool names', $part['guide'], 'A section stops at the next one.' );
		foreach ( array( '/p/APP/', '/s/APP-142/', '/p/APP/docs/vision/', '/p/APP/core-memory/', '/p/APP/assets/', '/p/APP/ideas/' ) as $path ) {
			$this->assertStringContainsString( '`' . untrailingslashit( home_url() ) . $path, $part['guide'], "$path is missing." );
		}
		$this->assertStringContainsString( rest_url( 'wp-abilities/v1/abilities/dispatch/' ) . 'get-story/run?input[key]=APP-142', $part['guide'] );
		foreach ( array_keys( Abilities::rest_only() ) as $name ) {
			$this->assertStringContainsString( "`$name`", $part['guide'] );
		}
		$this->assertNotContains( 'Beyond the tools', array_map( 'trim', explode( ',', explode( 'The tools, each its own section: ', Guide::part()['guide'] )[1] ) ), 'It is not a tool.' );
	}

	/**
	 * An add-on adds sections through Guide::SECTIONS (DSP-222): they end the guide, get_guide lists them and serves
	 * each (with a ### inside it), and one that doesn't start with its ## heading, or with a heading the guide already has, is left out.
	 */
	public function test_an_add_on_adds_its_own_sections() {
		$before = Guide::markdown();
		add_filter( Guide::SECTIONS, fn( $s ) => array_merge( $s, array(
			"## Widget hosting\n\nHow the widget runs.\n\n### Its settings\n\nWhere they are.",
			'Text with no heading.',
			"Text before its heading, which would join the section above.\n\n## Late heading\n\nAfter it.",
			"## Points\n\nA second Points section.",
			42,
		) ) );
		$md = Guide::markdown();
		$this->assertStringStartsWith( $before, $md, 'Added sections come after the guide\'s own.' );
		$this->assertStringEndsWith( "\n\n## Widget hosting\n\nHow the widget runs.\n\n### Its settings\n\nWhere they are.\n", $md );
		$this->assertStringNotContainsString( 'Text with no heading', $md );
		$this->assertStringNotContainsString( 'Late heading', $md );
		$this->assertStringNotContainsString( 'A second Points section', $md );

		$contents = Guide::part()['guide'];
		$this->assertStringContainsString( "\n- Widget hosting (", $contents );
		$this->assertStringContainsString( "\n  - Its settings (", $contents );
		$this->assertSame( "## Widget hosting\n\nHow the widget runs.\n\n### Its settings\n\nWhere they are.\n", Guide::part( 'widget hosting' )['guide'] );
		$this->assertSame( "### Its settings\n\nWhere they are.\n", Guide::part( 'its settings' )['guide'] );
		$this->assertStringContainsString( '| **1** |', Guide::part( 'points' )['guide'], 'The guide\'s own Points is the one served.' );
	}
}
