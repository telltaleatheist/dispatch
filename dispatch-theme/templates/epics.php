<?php
/** The board of epics (DSP-72): a project's top-level epics in three columns that follow their stories. Nothing drags. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;
?>
<p class="howmove"><?php echo wp_kses( __( 'Epics move by themselves: <b>Up next</b> until one of their stories starts, <b>In progress</b> while work goes on, <b>Done</b> when every story is done. Click an epic to see its stories.', 'dispatch-theme' ), INLINE ); ?></p>
<div class="eboard">
	<?php foreach ( epic_columns() as $column => [ $label, $hint ] ) : ?>
		<section class="column c-<?php echo esc_attr( $column ); ?>" data-column="<?php echo esc_attr( $column ); ?>">
			<h2 class="display"><?php echo esc_html( $label ); ?> <small><?php echo count( $d['epic_columns'][ $column ] ); ?></small></h2>
			<p class="hint"><?php echo esc_html( $hint ); ?></p>
			<?php foreach ( $d['epic_columns'][ $column ] as $e ) : ?>
				<?php require __DIR__ . '/ecard.php'; ?>
			<?php endforeach; ?>
			<?php if ( ! $d['epic_columns'][ $column ] ) : ?><p class="empty"><?php esc_html_e( 'No epics', 'dispatch-theme' ); ?></p><?php endif; ?>
		</section>
	<?php endforeach; ?>
</div>
