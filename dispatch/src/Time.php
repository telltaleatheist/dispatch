<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * Times for people: the site's time zone (Eastern on the live site), 12-hour clock.
 */
final class Time {

	/** "2:02 PM" today, "Nov 29, 2:02 PM" otherwise. $utc is "Y-m-d H:i:s" in UTC. */
	public static function short( ?string $utc ): string {
		if ( ! $utc ) {
			return 'an unknown time';
		}
		$ts = strtotime( $utc . ' UTC' );
		return wp_date( 'Y-m-d', $ts ) === wp_date( 'Y-m-d' ) ? wp_date( 'g:i A', $ts ) : wp_date( 'M j, g:i A', $ts );
	}
}
