<?php
use Dispatch\Actor;
use Dispatch\Error;
use Dispatch\Roles;

/** Thrown in place of a redirect, so a test sees where a request was sent without the exit that follows. */
class Dispatch_Test_Redirected extends Exception {
	public string $to;
	public function __construct( string $to ) {
		parent::__construct( "Redirected to $to" );
		$this->to = $to;
	}
}

/**
 * Shared helpers: actors for each role, and a way to assert a plain refusal.
 */
abstract class Dispatch_TestCase extends WP_UnitTestCase {

	protected function owner( string $agent = 'web' ): Actor {
		return new Actor( self::factory()->user->create( array( 'role' => Roles::OWNER ) ), $agent );
	}

	protected function member( string $agent = 'app dev 1' ): Actor {
		return new Actor( self::factory()->user->create( array( 'role' => Roles::MEMBER ) ), $agent );
	}

	/**
	 * Someone who sees every project, for a test that looks a story's row up directly (Stories::row takes the actor
	 * whose sight it checks, DSP-59): the site's administrator, who has every Dispatch capability.
	 */
	protected static function sees_all(): Actor {
		return new Actor( 1, 'test' );
	}

	/** Runs $fn, expecting a Dispatch\Error with this slug; returns it for more checks. */
	protected function refused( string $slug, callable $fn ): Error {
		try {
			$fn();
		} catch ( Error $e ) {
			$this->assertSame( $slug, $e->slug, 'Refused, but for another reason: ' . $e->getMessage() );
			return $e;
		}
		$this->fail( "Expected a refusal ($slug), but it was allowed." );
	}
}
