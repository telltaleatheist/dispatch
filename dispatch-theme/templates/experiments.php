<?php
/**
 * A project's Experiments page (DSP-233): every experiment, grouped by its epic, each category followed by what sits
 * under it, with every note, so they can be read together; and a form to add one.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key    = $d['project']['key'];
$by     = array();
foreach ( $d['experiments'] as $x ) {
	$by[ $x['epic'] ][] = $x;
}
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><?php esc_html_e( 'Experiments', 'dispatch-theme' ); ?> <small><?php echo (int) count( $d['experiments'] ); ?></small></h1>
<p class="muted"><?php esc_html_e( 'What was tried and what came of it, under the epic it belongs to. Nothing here is clocked: add a result to an experiment whenever there is one.', 'dispatch-theme' ); ?></p>
<?php if ( ! $d['read_only'] ) : ?>
	<details class="panel adder">
		<summary class="display"><?php esc_html_e( 'New experiment', 'dispatch-theme' ); ?></summary>
		<?php if ( ! $d['epics'] ) : ?>
			<p class="muted"><?php esc_html_e( 'An experiment goes under an epic, and this project has no open epic yet.', 'dispatch-theme' ); ?></p>
		<?php else : ?>
			<form data-tool="experiment" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key ) ) ); ?>">
				<label><?php esc_html_e( 'What was tried', 'dispatch-theme' ); ?> <input name="title" required maxlength="200" placeholder="<?php esc_attr_e( 'Learning rate halved after step 2000', 'dispatch-theme' ); ?>"></label>
				<div class="row">
					<label class="grow"><?php esc_html_e( 'Epic', 'dispatch-theme' ); ?>
						<select name="epic">
							<?php foreach ( $d['epics'] as $e ) : ?><option value="<?php echo esc_attr( $e['key'] ); ?>"><?php echo esc_html( $e['key'] . ' ' . $e['title'] ); ?></option><?php endforeach; ?>
						</select>
					</label>
					<label><?php esc_html_e( 'Under', 'dispatch-theme' ); ?> <input name="parent" placeholder="<?php esc_attr_e( 'E3 (optional)', 'dispatch-theme' ); ?>" style="width:10em"></label>
					<label><?php esc_html_e( 'Linked to', 'dispatch-theme' ); ?> <input name="link" data-list placeholder="<?php esc_attr_e( 'E4, E7', 'dispatch-theme' ); ?>" style="width:10em"></label>
				</div>
				<label><?php esc_html_e( 'First note', 'dispatch-theme' ); ?> <textarea name="note" rows="4" placeholder="<?php esc_attr_e( 'What changed, and what came of it (optional)', 'dispatch-theme' ); ?>"></textarea></label>
				<p class="error bad" hidden></p>
				<button type="submit" class="button"><?php esc_html_e( 'Add experiment', 'dispatch-theme' ); ?></button>
			</form>
		<?php endif; ?>
	</details>
<?php endif; ?>
<?php if ( ! $d['experiments'] ) : ?>
	<p class="muted"><?php esc_html_e( 'No experiments yet. Add one above, or an agent adds one with the experiment tool.', 'dispatch-theme' ); ?></p>
<?php endif; ?>
<?php foreach ( $by as $epic => $x_list ) : ?>
	<section class="experiments">
		<h2 class="display"><a href="<?php echo esc_url( url( 'epic', $key, (string) (int) substr( (string) strrchr( (string) $epic, '-' ), 1 ) ) ); ?>"><?php echo esc_html( $epic . ' ' . $x_list[0]['epic_title'] ); ?></a> <small><?php echo (int) count( $x_list ); ?></small></h2>
		<?php $x_project = $key; $x_read_only = $d['read_only']; require __DIR__ . '/experiment-list.php'; ?>
	</section>
<?php endforeach; ?>
