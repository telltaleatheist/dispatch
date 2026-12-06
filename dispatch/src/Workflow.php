<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

/**
 * The statuses a story moves through, in board order. The rules for moving between them live in the Workflow
 * service (story 8).
 */
final class Workflow {

	const STATUSES = array( 'inbox', 'ready', 'active', 'paused', 'review', 'done', 'blocked', 'wontdo' );

	const LABELS = array(
		'inbox'   => 'Inbox',
		'ready'   => 'Ready',
		'active'  => 'Active',
		'paused'  => 'Paused',
		'review'  => 'Review',
		'done'    => 'Done',
		'blocked' => 'Blocked',
		'wontdo'  => "Won't do",
	);

	/** Accepts a status in any case, "won't do" or "wontdo"; refuses anything else with the list. */
	public static function clean_status( string $status ): string {
		$s = str_replace( array( "'", ' ', '_', '-' ), '', strtolower( trim( $status ) ) );
		if ( ! in_array( $s, self::STATUSES, true ) ) {
			throw new Error( 'invalid', "\"$status\" isn't a status. Use one of: " . implode( ', ', self::LABELS ) . '.', 400 );
		}
		return $s;
	}

	/** A count for every status, in board order, zeros included. */
	public static function zero_counts(): array {
		return array_fill_keys( self::STATUSES, 0 );
	}
}
