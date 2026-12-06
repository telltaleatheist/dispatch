<?php
/** The dialog a drop on a board opens: a note for a move, or the estimate for triage. Shared by the flat board and an epic's board. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;
?>
<dialog id="move-dialog">
	<form method="dialog">
		<h2 class="display what"></h2>
		<p class="error bad" hidden></p>
		<div class="triage" hidden>
			<p class="muted small"><?php
				/* translators: %s: the link to the guide's points scale */
				echo wp_kses( sprintf( __( 'Triage: say what done means and size it, so it can be worked. Size it against the <a href="%s" target="_blank">points scale</a>, not by feel.', 'dispatch-theme' ), esc_url( url( 'guide' ) . '#points' ) ), INLINE );
			?></p>
			<label><?php esc_html_e( 'Type', 'dispatch-theme' ); ?> <select name="type"><?php foreach ( \Dispatch\Service\Stories::TYPES as $t ) : ?><option><?php echo esc_html( $t ); ?></option><?php endforeach; ?></select></label>
			<label><?php esc_html_e( 'What it is, and what done means', 'dispatch-theme' ); ?> <textarea name="body" rows="5" required></textarea></label>
			<div class="row">
				<label><?php esc_html_e( 'Points', 'dispatch-theme' ); ?> <select name="points"><option value=""><?php esc_html_e( 'none (an epic)', 'dispatch-theme' ); ?></option><?php foreach ( \Dispatch\Service\Estimates::POINTS as $pt ) : ?><option<?php selected( '3', $pt ); ?>><?php echo esc_html( $pt ); ?></option><?php endforeach; ?></select></label>
				<label><?php esc_html_e( 'Confidence', 'dispatch-theme' ); ?> <select name="confidence"><option><?php esc_html_e( 'low', 'dispatch-theme' ); ?></option><option selected><?php esc_html_e( 'medium', 'dispatch-theme' ); ?></option><option><?php esc_html_e( 'high', 'dispatch-theme' ); ?></option></select></label>
			</div>
			<label><?php esc_html_e( 'Why that size', 'dispatch-theme' ); ?> <input name="reason" required></label>
		</div>
		<div class="note"><label><?php esc_html_e( 'Note', 'dispatch-theme' ); ?> <textarea name="note" rows="3" placeholder="<?php esc_attr_e( 'Why, in a sentence', 'dispatch-theme' ); ?>"></textarea></label></div>
		<label class="override" hidden><input type="checkbox" name="override"> <?php esc_html_e( 'Override the rule (owner; the note says why, and the history marks it)', 'dispatch-theme' ); ?></label>
		<p class="actions"><button type="submit" class="button"><?php esc_html_e( 'Save', 'dispatch-theme' ); ?></button> <button type="button" class="cancel linkish"><?php esc_html_e( 'Cancel', 'dispatch-theme' ); ?></button></p>
	</form>
</dialog>
