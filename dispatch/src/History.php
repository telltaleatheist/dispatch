<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * The record of every change: who (user and agent), what (object, field, old and new value), when, and whether the
 * owner overrode a rule to make it. Rows are only ever added.
 */
final class History {

	/**
	 * One row per changed field. $changes is [field => [old, new]]; unchanged fields are skipped. Arrays and objects
	 * are stored as JSON, null as NULL, everything else as text.
	 */
	public static function record( Actor $actor, int $project_id, string $object_type, int $object_id, array $changes, bool $override = false, ?string $note = null ): void {
		$now = Db::now();
		foreach ( $changes as $field => [ $old, $new ] ) {
			if ( $old === $new ) {
				continue;
			}
			Db::insert( 'history', array(
				'project_id'  => $project_id,
				'object_type' => $object_type,
				'object_id'   => $object_id,
				'field'       => $field,
				'old_value'   => self::text( $old ),
				'new_value'   => self::text( $new ),
				'user_id'     => $actor->user_id,
				'agent'       => $actor->agent,
				'override'    => $override ? 1 : 0,
				'note'        => $note,
				'created_at'  => $now,
			) );
		}
	}

	/** The history of one object, oldest first. */
	public static function for_object( string $object_type, int $object_id ): array {
		return Db::rows( 'SELECT * FROM {history} WHERE object_type = %s AND object_id = %d ORDER BY id', $object_type, $object_id );
	}

	private static function text( mixed $v ): ?string {
		if ( null === $v ) {
			return null;
		}
		if ( is_bool( $v ) ) {
			return $v ? '1' : '0';
		}
		return is_scalar( $v ) ? (string) $v : wp_json_encode( $v );
	}
}
