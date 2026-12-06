<?php
/** The dialog a drop on a board opens: a note for a move, or the estimate for triage. Shared by the flat board and an epic's board. */
namespace DispatchTheme;
?>
<dialog id="move-dialog">
	<form method="dialog">
		<h2 class="display what"></h2>
		<p class="error bad" hidden></p>
		<div class="triage" hidden>
			<p class="muted small">Triage: say what done means and size it, so it can be worked. Size it against the <a href="<?php echo esc_url( url( 'guide' ) . '#points' ); ?>" target="_blank">points scale</a>, not by feel.</p>
			<label>Type <select name="type"><?php foreach ( \Dispatch\Service\Stories::TYPES as $t ) : ?><option><?php echo esc_html( $t ); ?></option><?php endforeach; ?></select></label>
			<label>What it is, and what done means <textarea name="body" rows="5" required></textarea></label>
			<div class="row">
				<label>Points <select name="points"><option value="">none (an epic)</option><?php foreach ( \Dispatch\Service\Estimates::POINTS as $pt ) : ?><option<?php selected( '3', $pt ); ?>><?php echo esc_html( $pt ); ?></option><?php endforeach; ?></select></label>
				<label>Confidence <select name="confidence"><option>low</option><option selected>medium</option><option>high</option></select></label>
			</div>
			<label>Why that size <input name="reason" required></label>
		</div>
		<div class="note"><label>Note <textarea name="note" rows="3" placeholder="Why, in a sentence"></textarea></label></div>
		<label class="override" hidden><input type="checkbox" name="override"> Override the rule (owner; the note says why, and the history marks it)</label>
		<p class="actions"><button type="submit" class="button">Save</button> <button type="button" class="cancel linkish">Cancel</button></p>
	</form>
</dialog>
