<?php
/**
 * A closed column's "Show 50 more (N left)" button ($more: status, from, left). It fetches the next page of cards
 * (more.php) and puts them in its place; without the script it opens that page.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

if ( $more['left'] > 0 ) : ?>
	<a class="button more" data-more href="<?php echo esc_url( add_query_arg( array( 'more' => $more['status'], 'from' => $more['from'] ) ) ); ?>"><?php
		/* translators: 1: how many more cards this shows, 2: how many are left in all */
		printf( esc_html__( 'Show %1$d more (%2$s left)', 'dispatch-theme' ), (int) min( CLOSED_PAGE, $more['left'] ), esc_html( number_format_i18n( $more['left'] ) ) );
	?></a>
<?php endif; ?>
