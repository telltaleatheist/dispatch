<?php
/** One epic as a card (DSP-72): $e, from epic_summary() or loose_summary(). It opens the epic's own board. */
namespace DispatchTheme;

$t     = $e['tally'];
$chips = array();
if ( $t['active'] ) {
	$chips[] = array( 'active', $t['active'] . ' being worked on' . ( $t['holders'] ? ': ' . implode( ', ', $t['holders'] ) : '' ) );
}
if ( $t['review'] ) {
	$chips[] = array( 'review', $t['review'] . ' waiting for review' );
}
if ( $t['blocked'] ) {
	$chips[] = array( 'blocked', $t['blocked'] . ' blocked' );
}
?>
<a class="ecard<?php echo empty( $e['loose'] ) ? '' : ' loose'; ?>" href="<?php echo esc_url( $e['href'] ); ?>" draggable="false" data-epic="<?php echo esc_attr( $e['key'] ?: 'none' ); ?>" data-column="<?php echo esc_attr( $e['column'] ); ?>">
	<span class="top">
		<?php if ( $e['key'] ) : ?><span class="key"><?php echo esc_html( $e['key'] ); ?></span><span class="tag">epic</span><?php else : ?><span class="tag">no epic</span><?php endif; ?>
		<?php if ( $e['standing'] ) : ?><span class="tag" title="It never closes for good: the home for small fixes">ongoing</span><?php endif; ?>
		<span class="pts" title="points"><?php echo (int) $t['points']; ?></span>
	</span>
	<span class="title"><?php echo esc_html( $e['title'] ); ?></span>
	<?php if ( $t['n'] ) : ?>
		<?php require __DIR__ . '/progress.php'; ?>
		<span class="sum"><span><b><?php echo esc_html( number_format( $t['done'] ) ); ?></b> of <?php echo esc_html( number_format( $t['n'] ) . ( 1 === $t['n'] ? ' card' : ' cards' ) ); ?> done</span><span><b><?php echo esc_html( number_format( $t['points_done'] ) ); ?></b> of <?php echo esc_html( number_format( $t['points'] ) ); ?> points done</span><?php if ( unsized_note( $t ) ) : ?><span class="unsized"><?php echo esc_html( unsized_note( $t ) ); ?></span><?php endif; ?></span>
	<?php else : ?>
		<span class="sum">No stories yet</span>
	<?php endif; ?>
	<?php if ( $chips ) : ?>
		<span class="chips"><?php foreach ( $chips as [ $kind, $words ] ) : ?><span class="chip <?php echo esc_attr( $kind ); ?>"><?php echo esc_html( $words ); ?></span><?php endforeach; ?></span>
	<?php endif; ?>
	<span class="go">Open board &rarr;</span>
</a>
