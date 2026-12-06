<?php
/** One epic as a card (DSP-72): $e, from epic_summary() or loose_summary(). It opens the epic's own board. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$t     = $e['tally'];
$chips = array();
if ( $t['active'] ) {
	/* translators: %d: how many stories are being worked on */
	$chips[] = array( 'active', sprintf( __( '%d being worked on', 'dispatch-theme' ), $t['active'] ) . ( $t['holders'] ? ': ' . implode( ', ', $t['holders'] ) : '' ) );
}
if ( $t['review'] ) {
	/* translators: %d: how many stories wait for review */
	$chips[] = array( 'review', sprintf( __( '%d waiting for review', 'dispatch-theme' ), $t['review'] ) );
}
if ( $t['blocked'] ) {
	$chips[] = array( 'blocked', $t['blocked'] . ' blocked' );
}
?>
<a class="ecard<?php echo empty( $e['loose'] ) ? '' : ' loose'; ?>" href="<?php echo esc_url( $e['href'] ); ?>" draggable="false" data-epic="<?php echo esc_attr( $e['key'] ?: 'none' ); ?>" data-column="<?php echo esc_attr( $e['column'] ); ?>">
	<span class="top">
		<?php if ( $e['key'] ) : ?><span class="key"><?php echo esc_html( $e['key'] ); ?></span><span class="tag"><?php esc_html_e( 'epic', 'dispatch-theme' ); ?></span><?php else : ?><span class="tag"><?php esc_html_e( 'no epic', 'dispatch-theme' ); ?></span><?php endif; ?>
		<?php if ( $e['standing'] ) : ?><span class="tag" title="<?php esc_attr_e( 'It never closes for good: the home for small fixes', 'dispatch-theme' ); ?>"><?php esc_html_e( 'ongoing', 'dispatch-theme' ); ?></span><?php endif; ?>
		<span class="pts" title="<?php esc_attr_e( 'points', 'dispatch-theme' ); ?>"><?php echo (int) $t['points']; ?></span>
	</span>
	<span class="title"><?php echo esc_html( $e['title'] ); ?></span>
	<?php if ( $t['n'] ) : ?>
		<?php require __DIR__ . '/progress.php'; ?>
		<span class="sum"><span><?php
			/* translators: 1: how many cards are done, 2: how many cards there are */
			echo wp_kses( sprintf( _n( '<b>%1$s</b> of %2$s card done', '<b>%1$s</b> of %2$s cards done', $t['n'], 'dispatch-theme' ), number_format_i18n( $t['done'] ), number_format_i18n( $t['n'] ) ), INLINE );
		?></span><span><?php
			/* translators: 1: points done, 2: points in all */
			echo wp_kses( sprintf( __( '<b>%1$s</b> of %2$s points done', 'dispatch-theme' ), number_format_i18n( $t['points_done'] ), number_format_i18n( $t['points'] ) ), INLINE );
		?></span><?php if ( unsized_note( $t ) ) : ?><span class="unsized"><?php echo esc_html( unsized_note( $t ) ); ?></span><?php endif; ?></span>
	<?php else : ?>
		<span class="sum"><?php esc_html_e( 'No stories yet', 'dispatch-theme' ); ?></span>
	<?php endif; ?>
	<?php if ( $chips ) : ?>
		<span class="chips"><?php foreach ( $chips as [ $kind, $words ] ) : ?><span class="chip <?php echo esc_attr( $kind ); ?>"><?php echo esc_html( $words ); ?></span><?php endforeach; ?></span>
	<?php endif; ?>
	<span class="go"><?php esc_html_e( 'Open board →', 'dispatch-theme' ); ?></span>
</a>
