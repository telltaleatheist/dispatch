<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * Every refusal in Dispatch: a short code for programs, a plain message an agent can act on, and an HTTP status for
 * the REST and MCP layers. Thrown by the service layer; turned into a WP_Error at the edges.
 */
final class Error extends \Exception {

	public function __construct( public readonly string $slug, string $message, public readonly int $status = 400 ) {
		parent::__construct( $message );
	}

	public function to_wp_error(): \WP_Error {
		return new \WP_Error( 'dispatch_' . $this->slug, $this->getMessage(), array( 'status' => $this->status ) );
	}
}
