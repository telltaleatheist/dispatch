<?php
/**
 * The list of every story under the board (DSP-195), $e from every_story(): a tab for each status with its count, a
 * search over titles and bodies, and full rows, newest change first, with "Load more". With $e['part'] 'rows', only
 * the page of rows and the next "Load more", fetched into the list; with 'section', the whole section.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$every_more = function ( array $e ): void {
	$left = $e['total'] - $e['next'];
	?>
	<div class="more" data-every-more>
		<span class="muted"><?php
			/* translators: 1: how many stories are shown, 2: how many there are */
			echo esc_html( sprintf( __( 'Showing %1$s of %2$s', 'dispatch-theme' ), number_format_i18n( $e['next'] ), number_format_i18n( $e['total'] ) ) );
		?></span>
		<?php if ( $left > 0 ) : ?>
			<a class="button quiet" href="<?php echo esc_url( every_url( $e, array( 'from' => $e['next'] ) ) ); ?>"><?php
				/* translators: %d: how many more stories it loads */
				printf( esc_html__( 'Load %d more', 'dispatch-theme' ), (int) min( EVERY_PAGE, $left ) );
			?></a>
		<?php endif; ?>
	</div>
	<?php
};
$every_rows = function ( array $e ) use ( $every_more ): void {
	foreach ( $e['rows'] as $s ) :
		$side = array_filter( array( $s['claim'] && ! in_array( $s['status'], array( 'done', 'wontdo' ), true ) ? whose( $s['claim']['agent'], $s['claim']['user'] ?? null ) : '', null !== $s['points'] ? $s['points'] . ' pt' : '' ) );
		?>
		<div class="li">
			<a class="key" href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['key'] ); ?></a>
			<span class="type t-<?php echo esc_attr( $s['type'] ); ?>"><?php echo esc_html( $s['type'] ); ?></span>
			<a class="title" href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['title'] ); ?></a>
			<span class="side"><?php echo esc_html( implode( ' · ', $side ) ); ?></span>
			<?php if ( $s['parent'] ) : ?><span class="sub"><a href="<?php echo esc_url( url( 'story', $s['parent'] ) ); ?>"><?php echo esc_html( (string) $s['parent_title'] ); ?></a></span><?php endif; ?>
		</div>
		<?php
	endforeach;
	$every_more( $e );
};

if ( 'rows' === ( $e['part'] ?? '' ) ) {
	$every_rows( $e );
	return;
}
?>
<section class="every" id="every" aria-labelledby="every-h" data-every="<?php echo esc_url( every_url( $e, array() ) ); ?>">
	<div class="sh"><h2 class="display" id="every-h"><?php esc_html_e( 'Every story', 'dispatch-theme' ); ?></h2><p class="muted small"><?php esc_html_e( 'Full rows, newest change first. Search looks in titles and bodies.', 'dispatch-theme' ); ?></p></div>
	<form class="filters" method="get" action="<?php echo esc_url( url( 'board', $e['project'] ) . '#every' ); ?>" role="search">
		<div class="tabs" role="tablist" aria-label="<?php esc_attr_e( 'Stories by status', 'dispatch-theme' ); ?>">
			<?php foreach ( $e['counts'] as $status => $n ) : ?>
				<a class="tab" role="tab" aria-selected="<?php echo $status === $e['status'] ? 'true' : 'false'; ?>" href="<?php echo esc_url( every_url( $e, array( 'every' => $status ) ) ); ?>"><?php echo esc_html( status_label( $status ) ); ?><b><?php echo esc_html( number_format( $n ) ); ?></b></a>
			<?php endforeach; ?>
		</div>
		<?php if ( '' !== $e['board'] ) : ?><input type="hidden" name="view" value="<?php echo esc_attr( $e['board'] ); ?>"><?php endif; ?>
		<input type="hidden" name="every" value="<?php echo esc_attr( $e['status'] ); ?>">
		<input class="search" type="search" name="q" value="<?php echo esc_attr( $e['q'] ); ?>" placeholder="<?php echo esc_attr( 'Search ' . $e['project'] ); ?>" aria-label="<?php esc_attr_e( 'Search stories', 'dispatch-theme' ); ?>">
	</form>
	<div class="box"><div class="list" role="tabpanel">
		<?php if ( ! $e['rows'] ) : ?>
			<p class="muted empty"><?php /* translators: %s: a status, like Ready */ echo esc_html( '' !== $e['q'] ? sprintf( __( 'No %s story matches.', 'dispatch-theme' ), status_label( $e['status'] ) ) : __( 'None.', 'dispatch-theme' ) ); ?></p>
		<?php endif; ?>
		<?php $every_rows( $e ); ?>
	</div></div>
</section>
