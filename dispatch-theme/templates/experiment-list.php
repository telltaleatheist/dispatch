<?php
/**
 * A list of experiments (DSP-233), each indented under the one it sits under, with its notes, its links and, unless the
 * project is a friend's (read only), a form to add a result or move and link it. Takes $x_list, $x_project and
 * $x_read_only.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$x_ref = fn( string $id ) => '<a href="#exp-' . esc_attr( $id ) . '">' . esc_html( $id ) . '</a>';
?>
<?php foreach ( $x_list as $x ) : ?>
	<article class="panel experiment" id="exp-<?php echo esc_attr( $x['id'] ); ?>" style="--depth:<?php echo (int) min( $x['depth'] ?? 0, 6 ); ?>">
		<h3><span class="muted"><?php echo esc_html( $x['id'] ); ?></span> <?php echo esc_html( $x['title'] ); ?></h3>
		<p class="muted small">
			<?php if ( $x['parent'] ) : ?><?php /* translators: %s: an experiment, like E3 */ echo wp_kses( sprintf( __( 'Under %s', 'dispatch-theme' ), $x_ref( $x['parent'] ) ), INLINE ); ?> · <?php endif; ?>
			<?php if ( $x['under_it'] ) : ?><?php /* translators: %s: experiments, like E4, E5 */ echo wp_kses( sprintf( __( 'Holds %s', 'dispatch-theme' ), implode( ', ', array_map( $x_ref, $x['under_it'] ) ) ), INLINE ); ?> · <?php endif; ?>
			<?php if ( $x['links'] ) : ?><?php /* translators: %s: experiments, like E4, E5 */ echo wp_kses( sprintf( __( 'Linked to %s', 'dispatch-theme' ), implode( ', ', array_map( $x_ref, $x['links'] ) ) ), INLINE ); ?> · <?php endif; ?>
			<?php /* translators: %d: how many entries its notes have */ echo esc_html( sprintf( _n( '%d entry', '%d entries', $x['entries'], 'dispatch-theme' ), $x['entries'] ) ); ?> · <?php echo esc_html( when( $x['updated_at'] ) ); ?>
		</p>
		<?php if ( '' !== $x['notes'] ) : ?>
			<div class="text"><?php echo wp_kses_post( text( $x['notes'] ) ); ?></div>
		<?php endif; ?>
		<?php if ( ! $x_read_only ) : ?>
			<details class="adder">
				<summary class="small"><?php esc_html_e( 'Add a result', 'dispatch-theme' ); ?></summary>
				<form data-tool="experiment" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $x_project, 'id' => $x['id'] ) ) ); ?>">
					<label><?php esc_html_e( 'What happened', 'dispatch-theme' ); ?> <textarea name="note" rows="4" placeholder="<?php esc_attr_e( 'What worked, what didn\'t; it is added, dated, below the rest', 'dispatch-theme' ); ?>"></textarea></label>
					<div class="row">
						<label><?php esc_html_e( 'Move under', 'dispatch-theme' ); ?> <input name="parent" placeholder="<?php esc_attr_e( 'E3, or 0 for the top', 'dispatch-theme' ); ?>" style="width:12em"></label>
						<label class="grow"><?php esc_html_e( 'Link to', 'dispatch-theme' ); ?> <input name="link" data-list placeholder="<?php esc_attr_e( 'E4, E7', 'dispatch-theme' ); ?>"></label>
					</div>
					<p class="error bad" hidden></p>
					<button type="submit" class="button small"><?php esc_html_e( 'Save', 'dispatch-theme' ); ?></button>
				</form>
			</details>
		<?php endif; ?>
	</article>
<?php endforeach; ?>
