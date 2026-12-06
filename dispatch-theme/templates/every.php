<?php
/**
 * The list of every story under the board (DSP-195), $e from every_story(): a tab for each status with its count, a
 * search over titles and bodies, and full rows, newest change first, with "Load more". With $e['part'] 'rows', only
 * the page of rows and the next "Load more", fetched into the list; with 'section', the whole section.
 */
namespace DispatchTheme;

$every_more = function ( array $e ): void {
	$left = $e['total'] - $e['next'];
	?>
	<div class="more" data-every-more>
		<span class="muted"><?php echo esc_html( sprintf( 'Showing %s of %s', number_format( $e['next'] ), number_format( $e['total'] ) ) ); ?></span>
		<?php if ( $left > 0 ) : ?>
			<a class="button quiet" href="<?php echo esc_url( every_url( $e, array( 'from' => $e['next'] ) ) ); ?>">Load <?php echo (int) min( EVERY_PAGE, $left ); ?> more</a>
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
	<div class="sh"><h2 class="display" id="every-h">Every story</h2><p class="muted small">Full rows, newest change first. Search looks in titles and bodies.</p></div>
	<form class="filters" method="get" action="<?php echo esc_url( url( 'board', $e['project'] ) . '#every' ); ?>" role="search">
		<div class="tabs" role="tablist" aria-label="Stories by status">
			<?php foreach ( $e['counts'] as $status => $n ) : ?>
				<a class="tab" role="tab" aria-selected="<?php echo $status === $e['status'] ? 'true' : 'false'; ?>" href="<?php echo esc_url( every_url( $e, array( 'every' => $status ) ) ); ?>"><?php echo esc_html( STATUS_LABELS[ $status ] ); ?><b><?php echo esc_html( number_format( $n ) ); ?></b></a>
			<?php endforeach; ?>
		</div>
		<?php if ( '' !== $e['board'] ) : ?><input type="hidden" name="view" value="<?php echo esc_attr( $e['board'] ); ?>"><?php endif; ?>
		<input type="hidden" name="every" value="<?php echo esc_attr( $e['status'] ); ?>">
		<input class="search" type="search" name="q" value="<?php echo esc_attr( $e['q'] ); ?>" placeholder="<?php echo esc_attr( 'Search ' . $e['project'] ); ?>" aria-label="Search stories">
	</form>
	<div class="box"><div class="list" role="tabpanel">
		<?php if ( ! $e['rows'] ) : ?>
			<p class="muted empty"><?php echo esc_html( '' !== $e['q'] ? 'No ' . STATUS_LABELS[ $e['status'] ] . ' story matches.' : 'None.' ); ?></p>
		<?php endif; ?>
		<?php $every_rows( $e ); ?>
	</div></div>
</section>
