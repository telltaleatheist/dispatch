<?php
namespace Dispatch;

/**
 * Small wrappers over $wpdb that throw a Dispatch\Error instead of returning false, plus transactions.
 * Times are UTC, "Y-m-d H:i:s".
 */
final class Db {

	private static int $depth = 0;

	public static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Runs $fn in one transaction: everything it writes is saved together or not at all. Nested calls, and calls
	 * made inside a transaction someone else opened (the test suite's, which the 'dispatch_inside_transaction'
	 * filter reports), use savepoints, because a second START TRANSACTION would commit the outer one.
	 */
	public static function transaction( callable $fn ): mixed {
		global $wpdb;
		$outer = 0 === self::$depth && ! apply_filters( 'dispatch_inside_transaction', false );
		$point = 'dispatch_' . self::$depth;
		$wpdb->query( $outer ? 'START TRANSACTION' : "SAVEPOINT $point" );
		++self::$depth;
		try {
			$result = $fn();
			--self::$depth;
			$wpdb->query( $outer ? 'COMMIT' : "RELEASE SAVEPOINT $point" );
			return $result;
		} catch ( \Throwable $e ) {
			--self::$depth;
			$wpdb->query( $outer ? 'ROLLBACK' : "ROLLBACK TO SAVEPOINT $point" );
			throw $e;
		}
	}

	public static function insert( string $table, array $row ): int {
		global $wpdb;
		if ( false === $wpdb->insert( Schema::table( $table ), $row ) ) {
			throw self::failed( "add to $table" );
		}
		return (int) $wpdb->insert_id;
	}

	public static function update( string $table, array $set, array $where ): void {
		global $wpdb;
		if ( false === $wpdb->update( Schema::table( $table ), $set, $where ) ) {
			throw self::failed( "change $table" );
		}
	}

	public static function delete( string $table, array $where ): void {
		global $wpdb;
		if ( false === $wpdb->delete( Schema::table( $table ), $where ) ) {
			throw self::failed( "remove from $table" );
		}
	}

	/** One row as an associative array, or null. $sql uses {table} placeholders for Dispatch tables. */
	public static function row( string $sql, ...$args ): ?array {
		global $wpdb;
		return $wpdb->get_row( self::prepare( $sql, $args ), ARRAY_A ) ?: null;
	}

	public static function rows( string $sql, ...$args ): array {
		global $wpdb;
		return $wpdb->get_results( self::prepare( $sql, $args ), ARRAY_A ) ?: array();
	}

	public static function value( string $sql, ...$args ): ?string {
		global $wpdb;
		$v = $wpdb->get_var( self::prepare( $sql, $args ) );
		return null === $v ? null : (string) $v;
	}

	/** Replaces {projects}, {stories} ... with the real table names, then prepares. */
	private static function prepare( string $sql, array $args ): string {
		global $wpdb;
		$sql = preg_replace_callback( '/\{([a-z_]+)\}/', fn( $m ) => Schema::table( $m[1] ), $sql );
		return $args ? $wpdb->prepare( $sql, ...$args ) : $sql;
	}

	private static function failed( string $what ): Error {
		global $wpdb;
		return new Error( 'database', "Dispatch couldn't $what: " . ( $wpdb->last_error ?: 'the database refused it' ) . '. Nothing was saved.', 500 );
	}
}
