<?php
/**
 * An epic row opened in place (DSP-194): its stories not done yet in four lanes, LANE_CARDS each, and a link to the
 * epic's own board. $d is epic_lanes(); the board's script fetches this into the row's drawer.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$labels = array(
	'active'  => __( 'Being worked on', 'dispatch-theme' ),
	'review'  => __( 'To check', 'dispatch-theme' ),
	'blocked' => __( 'Blocked', 'dispatch-theme' ),
	'ready'   => __( 'Next up', 'dispatch-theme' ),
);
?>
<div class="lanes">
	<?php foreach ( $d['lanes'] as $lane => $l ) : ?>
		<div class="lane">
			<h4><?php echo esc_html( $labels[ $lane ] . ' · ' . number_format_i18n( $l['total'] ) ); ?></h4>
			<?php foreach ( $l['cards'] as $s ) : ?>
				<a class="lcard" href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><span class="key"><?php echo esc_html( $s['key'] ); ?></span><?php echo esc_html( $s['title'] ); ?></a>
			<?php endforeach; ?>
			<?php if ( ! $l['total'] ) : ?>
				<p class="muted small"><?php esc_html_e( 'None', 'dispatch-theme' ); ?></p>
			<?php elseif ( $l['total'] > count( $l['cards'] ) ) : ?>
				<p class="muted small"><?php
					/* translators: %s: how many more stories are in this lane */
					echo esc_html( sprintf( __( 'and %s more', 'dispatch-theme' ), number_format_i18n( $l['total'] - count( $l['cards'] ) ) ) );
				?></p>
			<?php endif; ?>
		</div>
	<?php endforeach; ?>
</div>
<div class="more"><a class="button small" href="<?php echo esc_url( $d['href'] ); ?>"><?php esc_html_e( 'Open this version\'s board', 'dispatch-theme' ); ?></a></div>
