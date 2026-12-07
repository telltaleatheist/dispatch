<?php
use Dispatch\Actor;
use Dispatch\Admin\Home;
use Dispatch\Db;
use Dispatch\Roles;
use Dispatch\Service\Entries;
use Dispatch\Service\Invites;
use Dispatch\Service\Projects;
use Dispatch\Service\Stories;
use Dispatch\Service\Workflow;
use Dispatch\Service\Estimates;

/**
 * More people (DSP-34): the owner invites someone, which makes a Dispatch user account and a link to set its password,
 * shown once for the owner to send; and the screens show another person's agents with that person's name.
 */
class Test_Invites extends Dispatch_TestCase {

	private Actor $omar;

	public function set_up() {
		parent::set_up();
		$this->omar = $this->owner( 'dispatch lead' );
		wp_update_user( array( 'ID' => $this->omar->user_id, 'display_name' => 'Omar' ) );
	}

	/** The key and login in an invite link. */
	private function key_of( string $link ): array {
		parse_str( (string) wp_parse_url( $link, PHP_URL_QUERY ), $q );
		return array( $q['key'], $q['login'], $q['action'] );
	}

	public function test_an_invite_makes_a_dispatch_user_account_and_a_link_to_set_its_password() {
		$inv  = Invites::invite( $this->omar, ' Sarah@Example.com ', 'Sarah Lee' );
		$user = get_user_by( 'email', 'sarah@example.com' );
		$this->assertSame( array( 'sarah', 'Sarah Lee', 'sarah@example.com', false ), array( $inv['user'], $inv['name'], $inv['email'], $inv['again'] ) );
		$this->assertSame( array( Roles::MEMBER ), $user->roles );
		$this->assertSame( 'Sarah Lee', $user->display_name );
		[ $key, $login, $action ] = $this->key_of( $inv['link'] );
		$this->assertSame( array( 'sarah', 'rp' ), array( $login, $action ) );
		$this->assertInstanceOf( WP_User::class, check_password_reset_key( $key, 'sarah' ), 'The link sets the password.' );
		$this->assertSame( 'sarah@example.com', Db::value( "SELECT new_value FROM {history} WHERE object_type = 'user' AND field = 'invited' AND object_id = %d", $user->ID ) );
		$this->assertSame( 'sarah2', Invites::invite( $this->omar, 'sarah@other.example.org', 'Sarah Two' )['user'], 'A user name nobody has.' );
	}

	public function test_inviting_again_makes_a_new_link_until_they_have_set_their_password() {
		$first = Invites::invite( $this->omar, 'sam@example.com', 'Sam' );
		$again = Invites::invite( $this->omar, 'sam@example.com', 'Sam' );
		$this->assertTrue( $again['again'] );
		$this->assertWPError( check_password_reset_key( $this->key_of( $first['link'] )[0], 'sam' ), 'The earlier link no longer works.' );
		$user = check_password_reset_key( $this->key_of( $again['link'] )[0], 'sam' );
		$this->assertInstanceOf( WP_User::class, $user );
		reset_password( $user, 'a-new-password-for-sam' );
		$e = $this->refused( 'exists', fn() => Invites::invite( $this->omar, 'sam@example.com', 'Sam' ) );
		$this->assertSame( 'sam@example.com has an account already (Sam).', $e->getMessage() );
		$this->refused( 'exists', fn() => Invites::invite( $this->omar, get_userdata( $this->omar->user_id )->user_email, 'Omar again' ) );
	}

	public function test_only_the_owner_invites_with_an_email_and_a_name() {
		$this->refused( 'forbidden', fn() => Invites::invite( $this->member(), 'x@example.com', 'X' ) );
		$this->refused( 'invalid', fn() => Invites::invite( $this->omar, 'not an email', 'X' ) );
		$this->refused( 'invalid', fn() => Invites::invite( $this->omar, 'x@example.com', "\x01 " ) );
		$this->refused( 'invalid', fn() => Invites::invite( $this->omar, 'x@example.com', str_repeat( 'x', 101 ) ) );
		$this->assertFalse( get_user_by( 'email', 'x@example.com' ), 'Nothing made.' );
	}

	public function test_the_dispatch_home_invites_and_shows_the_link_once() {
		wp_set_current_user( $this->omar->user_id );
		[ $notice, $made ] = Home::handle( array( 'dispatch_action' => 'invite', 'email' => 'kim@example.com', 'person' => 'Kim', '_wpnonce' => wp_create_nonce( 'dispatch_keys' ) ) );
		$this->assertSame( array( 'success', 'Kim has a Dispatch user account now. Send them the link below.' ), $notice );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = array( 'dispatch_action' => 'invite', 'email' => 'lee@example.com', 'person' => 'Lee', '_wpnonce' => wp_create_nonce( 'dispatch_keys' ) );
		ob_start();
		Home::render();
		$html = ob_get_clean();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_POST = array();
		$this->assertStringContainsString( 'Send Lee this link', $html );
		$this->assertStringContainsString( 'action=rp&amp;key=', $html );
		ob_start();
		Home::render();
		$this->assertStringNotContainsString( 'action=rp', ob_get_clean(), 'Shown only on the page that made it.' );

		wp_set_current_user( $this->member()->user_id );
		ob_start();
		Home::render();
		$this->assertStringNotContainsString( 'Invite someone', ob_get_clean(), 'Only the owner invites.' );
		[ $notice ] = Home::handle( array( 'dispatch_action' => 'invite', 'email' => 'm@example.com', 'person' => 'M', '_wpnonce' => wp_create_nonce( 'dispatch_keys' ) ) );
		$this->assertSame( 'error', $notice[0] );
	}

	public function test_the_screens_show_whose_agents_are_whose() {
		Projects::create( $this->omar, 'APP', 'Example App', '', false );
		$vic = $this->member( 'claude' );
		wp_update_user( array( 'ID' => $vic->user_id, 'display_name' => 'Veronica' ) );
		foreach ( array( 'Hers', 'His' ) as $i => $t ) {
			Stories::add( $this->omar, 'APP', $t );
			Estimates::triage( $this->omar, 'APP-' . ( $i + 1 ), 'story', 'Done when done.', '2', 'high', 'Small.', 'APP-0' );
		}
		Workflow::check_out( $vic, 'APP-1' );
		Entries::log_work( $vic, 'APP-1', 'Her step.' );
		Workflow::check_out( new Actor( $this->omar->user_id, 'app dev 1' ), 'APP-2' );

		wp_set_current_user( $this->omar->user_id );
		$this->set_permalink_structure( '/%postname%/' );
		$page = function ( string $path ): string {
			$this->go_to( home_url( $path ) );
			ob_start();
			require get_template_directory() . '/templates/page.php';
			return ob_get_clean();
		};
		$board = $page( '/p/APP/?view=all' );
		$this->assertStringContainsString( '>claude (Veronica)</span>', $board, 'Her agent, with her name.' );
		$this->assertStringContainsString( '>app dev 1</span>', $board, 'His own agent, by its name alone.' );
		$story = $page( '/s/APP-1/' );
		$this->assertStringContainsString( 'claude (Veronica), since', $story );
		$this->assertStringContainsString( '</b> · claude (Veronica) · ', $story, 'On the timeline too.' );
		$this->assertStringContainsString( 'app dev 1, since', $page( '/s/APP-2/' ) );
		$this->assertStringNotContainsString( 'app dev 1 (Omar)', $page( '/s/APP-2/' ) );

		wp_set_current_user( $vic->user_id );
		$this->assertStringContainsString( '>app dev 1 (Omar)</span>', $page( '/p/APP/?view=all' ), 'And his, to her.' );
	}
}
