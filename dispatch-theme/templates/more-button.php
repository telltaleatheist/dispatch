<?php
/**
 * A closed column's "Show 50 more (N left)" button ($more: status, from, left). It fetches the next page of cards
 * (more.php) and puts them in its place; without the script it opens that page.
 */
namespace DispatchTheme;

if ( $more['left'] > 0 ) : ?>
	<a class="button more" data-more href="<?php echo esc_url( add_query_arg( array( 'more' => $more['status'], 'from' => $more['from'] ) ) ); ?>">Show <?php echo (int) min( CLOSED_PAGE, $more['left'] ); ?> more (<?php echo esc_html( number_format( $more['left'] ) ); ?> left)</a>
<?php endif; ?>
