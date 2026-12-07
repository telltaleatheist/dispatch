<?php
use Dispatch\Actor;
use Dispatch\Service\Projects;

/**
 * Making and sharing a project from the website (DSP-85): New project on the projects page and Who can see this on a
 * board, plain forms posted back and done through Projects::create, update and share, as the agents' tools are, so
 * the rules and refusals are the same, shown in plain words.
 */
class Test_Project_Forms extends Dispatch_TestCase {

	private int $omar;
	private int $ann;
	private int $bea;

	public function set_up() {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		$this->omar = self::factory()->user->create( array( 'role' => 'dispatch_owner', 'user_login' => 'omar', 'display_name' => 'Omar' ) );
		$this->ann  = self::factory()->user->create( array( 'role' => 'dispatch_member', 'user_login' => 'ann', 'display_name' => 'Ann' ) );
		$this->bea  = self::factory()->user->create( array( 'role' => 'dispatch_member', 'user_login' => 'bea', 'display_name' => 'Bea' ) );
		Projects::create( new Actor( $this->omar, 'lead' ), 'SHOP', 'Web Shop' );
		wp_set_current_user( $this->ann );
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

	private function made( array $fields ): array {
		return DispatchTheme\new_project( array( '_wpnonce' => wp_create_nonce( 'dispatch_new_project' ) ) + $fields );
	}

	private function share( string $key, string $do, string $person = '' ): array {
		return DispatchTheme\sharing( $key, array( '_wpnonce' => wp_create_nonce( "dispatch_share_$key" ), 'do' => $do, 'person' => $person ) );
	}

	private function sees( int $user, string $key ): bool {
		return in_array( $key, array_column( Projects::list( new Actor( $user, 'x' ) ), 'key' ), true );
	}

	public function test_new_project_makes_the_project_its_maker_chose_and_goes_to_its_board() {
		$this->assertSame( array( 'made' => 'GARD' ), $this->made( array( 'name' => "Ann's garden", 'key' => 'gard', 'description' => ' Roses. ', 'who' => 'private' ) ) );
		$p = Projects::get( new Actor( $this->ann, 'x' ), 'GARD' );
		$this->assertSame( array( "Ann's garden", 'Roses.', true, array( 'Ann' ) ), array( $p['name'], $p['description'], $p['private'], $p['members'] ) );
		$this->assertFalse( $this->sees( $this->bea, 'GARD' ), 'A private project made on the page showed to someone else.' );

		$this->made( array( 'name' => 'Fence', 'key' => 'FEN', 'who' => 'shared' ) );
		$this->assertTrue( $this->sees( $this->bea, 'FEN' ), 'Shared was chosen, but the project was made private.' );

		$to = DispatchTheme\post_redirect( '', '', array( '_wpnonce' => wp_create_nonce( 'dispatch_new_project' ), 'dispatch_form' => 'new_project', 'name' => 'Path', 'key' => 'PATH', 'who' => 'private' ) );
		$this->assertSame( home_url( '/p/PATH/' ), $to );
		$this->assertTrue( $this->sees( $this->ann, 'PATH' ) );
	}

	public function test_a_refused_new_project_comes_back_in_plain_words_with_what_was_typed() {
		$forged = DispatchTheme\new_project( array( '_wpnonce' => 'forged', 'name' => 'Garden', 'key' => 'GARD' ) );
		$this->assertSame( array( 'error' => 'The page was open too long; make it again.', 'name' => 'Garden', 'key' => 'GARD' ), $forged );
		$this->assertStringContainsString( "can't be a project key", $this->made( array( 'name' => 'Garden', 'key' => '1X' ) )['error'] );
		$this->assertSame( "There's already a project SHOP. Pick another key.", $this->made( array( 'name' => 'Again', 'key' => 'shop' ) )['error'] );
		$this->assertSame( array( 'SHOP' ), array_column( Projects::list( new Actor( $this->omar, 'x' ) ), 'key' ), 'A refused project was made anyway.' );

		$to = DispatchTheme\post_redirect( '', '', array( '_wpnonce' => wp_create_nonce( 'dispatch_new_project' ), 'dispatch_form' => 'new_project', 'name' => 'A & B', 'key' => 'shop' ) );
		$this->assertStringEndsWith( '#new-project', $to );
		parse_str( (string) wp_parse_url( substr( $to, 0, -12 ), PHP_URL_QUERY ), $args );
		$this->assertSame( array( "There's already a project SHOP. Pick another key.", 'A & B', 'shop' ), array( $args['np_error'], $args['np_name'], $args['np_key'] ) );

		$html = $this->page( '/?np_error=' . rawurlencode( 'No <b>key</b>' ) . '&np_name=' . rawurlencode( 'A "B"' ) . '&np_who=shared' );
		$this->assertStringContainsString( 'id="new-project" open', $html );
		$this->assertStringContainsString( 'role="alert">No key</p>', $html, 'The refusal was not shown, or its tags were kept.' );
		$this->assertStringContainsString( 'value="A &quot;B&quot;"', $html );
		$this->assertStringContainsString( 'value="shared" checked', $html );
	}

	public function test_the_new_project_form_starts_on_the_makers_usual_choice() {
		$this->assertStringContainsString( 'value="private" checked', $this->page( '/' ), "A Dispatch user's project is private unless they say." );
		wp_set_current_user( $this->omar );
		$this->assertStringContainsString( 'value="shared" checked', $this->page( '/' ), "The owner's project is shared unless they say." );
	}

	public function test_the_maker_shares_and_unshares_from_the_board() {
		Projects::create( new Actor( $this->ann, 'x' ), 'ANN', "Ann's projects" );
		$this->assertSame( array( 'sharing_done' => "Bea is on ANN's list now. They can see it." ), $this->share( 'ANN', 'add', 'bea' ) );
		$this->assertTrue( $this->sees( $this->bea, 'ANN' ) );
		$this->assertSame( array( 'sharing_done' => "Bea is off ANN's list. They don't see it any more." ), $this->share( 'ANN', 'remove', 'bea' ) );
		$this->assertFalse( $this->sees( $this->bea, 'ANN' ) );

		$this->assertSame( array( 'sharing_done' => 'ANN is shared now: everyone with a Dispatch account sees it.' ), $this->share( 'ANN', 'shared' ) );
		$this->assertTrue( $this->sees( $this->bea, 'ANN' ) );
		$this->assertSame( array( 'sharing_done' => 'ANN is private now: only the people on its list and the owner see it.' ), $this->share( 'ANN', 'private' ) );
		$this->assertFalse( $this->sees( $this->bea, 'ANN' ) );

		$this->assertSame( array( 'sharing_done' => "Omar is on ANN's list now. As the owner, they see every project anyway." ), $this->share( 'ANN', 'add', 'omar' ) );
		$this->assertSame( array( 'sharing_done' => "Omar is off ANN's list. As the owner, they still see every project." ), $this->share( 'ANN', 'remove', 'omar' ) );
		$this->assertSame( array( 'sharing_error' => 'Ann made ANN, so they stay on it.' ), $this->share( 'ANN', 'remove', 'ann' ) );
		$this->assertSame( array( 'sharing_error' => 'There\'s no Dispatch user "nobody". Name them by their user name or email.' ), $this->share( 'ANN', 'add', 'nobody' ) );
		$forged = DispatchTheme\sharing( 'ANN', array( '_wpnonce' => 'forged', 'do' => 'add', 'person' => 'bea' ) );
		$this->assertSame( array( 'sharing_error' => 'The page was open too long; try again.' ), $forged );
		$this->assertFalse( $this->sees( $this->bea, 'ANN' ), 'A forged post shared the project.' );

		$to = DispatchTheme\post_redirect( 'board', 'ANN', array( '_wpnonce' => wp_create_nonce( 'dispatch_share_ANN' ), 'dispatch_form' => 'sharing', 'do' => 'add', 'person' => 'bea' ) );
		$this->assertSame( add_query_arg( 'sharing_done', rawurlencode( "Bea is on ANN's list now. They can see it." ), home_url( '/p/ANN/' ) ) . '#sharing', $to );
		$this->assertTrue( $this->sees( $this->bea, 'ANN' ) );
		$to = DispatchTheme\post_redirect( 'board', 'ANN', array( '_wpnonce' => wp_create_nonce( 'dispatch_add_ANN' ), 'title' => 'Plant roses' ) );
		$this->assertSame( add_query_arg( 'added', 'ANN-1', home_url( '/p/ANN/' ) ), $to, 'The quick add stopped working.' );
		$this->assertNull( DispatchTheme\post_redirect( 'story', '', array( 'title' => 'x' ) ) );
	}

	public function test_only_the_maker_and_the_owner_change_who_sees_a_project() {
		Projects::create( new Actor( $this->ann, 'x' ), 'ANS', 'Shared by Ann', '', false );
		wp_set_current_user( $this->bea );
		$this->assertSame( array( 'sharing_error' => 'Only the person who made ANS (or the owner) can say who sees it.' ), $this->share( 'ANS', 'private' ) );
		$this->assertTrue( $this->sees( $this->bea, 'ANS' ) );
		$html = $this->page( '/p/ANS/' );
		$this->assertStringContainsString( '<b>Shared:</b> everyone with a Dispatch account sees it.', $html );
		$this->assertStringNotContainsString( 'Who can see this', $html, 'Someone who did not make it was offered the panel.' );

		wp_set_current_user( $this->ann );
		$this->share( 'ANS', 'add', 'bea' );
		$html = $this->page( '/p/ANS/' );
		$this->assertStringContainsString( 'Who can see this', $html );
		$this->assertStringContainsString( 'name="do" value="private"', $html );
		$this->assertStringContainsString( 'name="person" value="bea"', $html, 'No way to take Bea off.' );
		$this->assertStringNotContainsString( 'name="person" value="ann"', $html, 'The maker was offered their own removal.' );
		$this->assertStringContainsString( 'made it', $html );

		$this->share( 'ANS', 'private' );
		$this->assertStringContainsString( '<b>Private:</b> seen by Ann, Bea and the owner.', $this->page( '/p/ANS/?view=all' ) );
		$this->share( 'ANS', 'add', 'omar' );
		$html = $this->page( '/p/ANS/?view=all' );
		$this->assertStringContainsString( '<b>Private:</b> seen by Ann, Bea and the owner.', $html, 'The owner on the list was named twice.' );
		$this->assertStringContainsString( 'name="person" value="omar"', $html, 'The owner on the list could not be taken off.' );

		wp_set_current_user( $this->omar );
		$this->assertStringContainsString( 'Who can see this', $this->page( '/p/ANS/' ), 'The owner manages every project.' );
		$this->assertSame( array( 'sharing_done' => 'ANS is shared now: everyone with a Dispatch account sees it.' ), $this->share( 'ANS', 'shared' ) );
	}

	public function test_what_happened_shows_on_the_board_escaped() {
		Projects::create( new Actor( $this->ann, 'x' ), 'ANN', "Ann's projects" );
		$html = $this->page( '/p/ANN/?sharing_error=' . rawurlencode( 'Tom & <script>x</script>Jerry' ) );
		$this->assertStringContainsString( 'id="sharing" open', $html );
		$this->assertStringContainsString( 'role="alert">Tom &amp; Jerry</p>', $html );
		$this->assertStringNotContainsString( 'id="sharing" open', $this->page( '/p/ANN/' ) );
	}
}
