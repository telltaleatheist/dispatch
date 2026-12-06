<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Roles;

/**
 * Agent names for sessions started with no name (DSP-101): the Dispatch hook asks for one at session start, and the
 * name is a starting point the person or the lead can change. "<KEY> dev N", the lowest N this person's agents aren't
 * using: no open claim under it, nothing written under it in the last IN_USE_HOURS, not handed out in that time.
 */
final class Names {

	const IN_USE_HOURS = 12;

	/** Where the names handed out are kept, per person: name => when (UTC). */
	const OPTION = 'dispatch_handed_names';

	public static function hand_out( Actor $actor, string $project_key ): string {
		$actor->must( Roles::WRITE, 'take an agent name' );
		$key    = Projects::get( $actor, $project_key )['key'];
		$prefix = "$key dev ";
		$since  = gmdate( 'Y-m-d H:i:s', time() - self::IN_USE_HOURS * 3600 );
		global $wpdb;
		$like   = $wpdb->esc_like( $prefix ) . '%';
		$used   = array_merge(
			array_column( Db::rows( 'SELECT DISTINCT claimed_by_agent AS a FROM {stories} WHERE claimed_by_user = %d AND claimed_by_agent LIKE %s', $actor->user_id, $like ), 'a' ),
			array_column( Db::rows( 'SELECT DISTINCT author_agent AS a FROM {entries} WHERE author_user = %d AND author_agent LIKE %s AND created_at >= %s', $actor->user_id, $like, $since ), 'a' )
		);
		$all    = (array) get_option( self::OPTION, array() );
		$mine   = array_filter( (array) ( $all[ $actor->user_id ] ?? array() ), fn( $at ) => $at >= $since );
		$taken  = array_flip( array_map( 'strtolower', array_merge( $used, array_keys( $mine ) ) ) );
		for ( $n = 1; isset( $taken[ strtolower( $prefix . $n ) ] ); $n++ ) {
		}
		$name                    = $prefix . $n;
		$mine[ $name ]           = Db::now();
		$all[ $actor->user_id ]  = $mine;
		update_option( self::OPTION, $all, false );
		return $name;
	}
}
