<?php
/** The area filter above a board (DSP-26): every area of the project ($p), the one shown ($d['area']) marked. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

if ( empty( $p['areas'] ) ) {
	return;
}
$here = strtok( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), '?' );
$keep = isset( $_GET['view'] ) ? array( 'view' => sanitize_key( wp_unslash( $_GET['view'] ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification -- a filter
?>
<nav class="areafilter" aria-label="<?php esc_attr_e( 'Show one area', 'dispatch-theme' ); ?>">
	<span class="muted small"><?php esc_html_e( 'Area:', 'dispatch-theme' ); ?></span>
	<a href="<?php echo esc_url( add_query_arg( $keep, home_url( $here ) ) ); ?>"<?php echo '' === $d['area'] ? ' aria-current="true"' : ''; ?>><?php esc_html_e( 'all', 'dispatch-theme' ); ?></a>
	<?php foreach ( $p['areas'] as $ar ) : ?>
		<a href="<?php echo esc_url( add_query_arg( $keep + array( 'area' => $ar ), home_url( $here ) ) ); ?>"<?php echo $ar === $d['area'] ? ' aria-current="true"' : ''; ?>><?php echo esc_html( $ar ); ?></a>
	<?php endforeach; ?>
</nav>
