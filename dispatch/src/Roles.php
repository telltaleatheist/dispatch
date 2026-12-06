<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * Who may do what. Three capabilities, two roles; administrators get all three.
 *
 * - dispatch_read:   see projects, stories, docs and notes.
 * - dispatch_write:  add and triage stories, claim, move, log work, comment, write docs and notes.
 * - dispatch_manage: create projects and override the workflow rules (the owner).
 */
final class Roles {

	const READ   = 'dispatch_read';
	const WRITE  = 'dispatch_write';
	const MANAGE = 'dispatch_manage';

	const OWNER  = 'dispatch_owner';
	const MEMBER = 'dispatch_member';

	/** What wp-admin calls a member (DSP-78): "Dispatch user", the role a person added in wp-admin gets. */
	const MEMBER_LABEL = 'Dispatch user';

	public static function install(): void {
		$all    = array( 'read' => true, self::READ => true, self::WRITE => true, self::MANAGE => true );
		$member = array( 'read' => true, self::READ => true, self::WRITE => true );

		// Each install defines Dispatch's own roles exactly as written here, so a capability taken out of a role in a
		// later version really goes (adding to an existing role would keep it forever). Users keep their role: it is
		// stored by name on the user.
		foreach ( array( self::OWNER => array( 'Dispatch owner', $all ), self::MEMBER => array( self::MEMBER_LABEL, $member ) ) as $slug => [ $label, $caps ] ) {
			remove_role( $slug );
			add_role( $slug, $label, $caps );
		}
		// A person added in wp-admin is a Dispatch user unless the owner picks otherwise (DSP-78). Only WordPress's own
		// default is replaced, so a default the owner chose later stays.
		if ( in_array( (string) get_option( 'default_role' ), array( '', 'subscriber' ), true ) ) {
			update_option( 'default_role', self::MEMBER );
		}
		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array( self::READ, self::WRITE, self::MANAGE ) as $cap ) {
				$admin->add_cap( $cap );
			}
		}
	}
}
