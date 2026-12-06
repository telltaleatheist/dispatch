<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><?php esc_html_e( 'Notes', 'dispatch-theme' ); ?></h1>
<details class="panel adder">
	<summary class="display"><?php esc_html_e( 'New note', 'dispatch-theme' ); ?></summary>
	<form data-tool="add_note" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key ) ) ); ?>">
		<label><?php esc_html_e( 'Title', 'dispatch-theme' ); ?> <input name="title" required maxlength="200" placeholder="<?php esc_attr_e( 'The way someone would search for it', 'dispatch-theme' ); ?>"></label>
		<label><?php esc_html_e( 'Note', 'dispatch-theme' ); ?> <textarea name="body" rows="6" required placeholder="<?php esc_attr_e( 'No passwords or keys: say where they live instead', 'dispatch-theme' ); ?>"></textarea></label>
		<div class="row">
			<label class="grow"><?php esc_html_e( 'Tags', 'dispatch-theme' ); ?> <input name="tags" data-list placeholder="<?php esc_attr_e( 'deploy, github', 'dispatch-theme' ); ?>"></label>
			<label><?php esc_html_e( 'Story', 'dispatch-theme' ); ?> <input name="key" placeholder="<?php echo esc_attr( $key ); ?>-12" style="width:8em"></label>
		</div>
		<p class="error bad" hidden></p>
		<button type="submit" class="button"><?php esc_html_e( 'Add note', 'dispatch-theme' ); ?></button>
	</form>
</details>
<?php if ( ! $d['notes'] ) : ?>
	<p class="muted"><?php esc_html_e( 'No notes yet. Agents keep what others will need with add_note.', 'dispatch-theme' ); ?></p>
<?php endif; ?>
<?php foreach ( $d['notes'] as $n ) : ?>
	<article class="panel note<?php echo $n['replaced_by'] ? ' replaced' : ''; ?>" id="note-<?php echo (int) $n['id']; ?>">
		<h2><?php echo esc_html( $n['title'] ); ?></h2>
		<?php if ( $n['replaced_by'] ) : ?><p class="flag"><?php
			/* translators: 1: the newer note's anchor, 2: its number */
			echo wp_kses( sprintf( __( 'Replaced by <a href="%1$s">#%2$d</a>', 'dispatch-theme' ), '#note-' . (int) $n['replaced_by'], (int) $n['replaced_by'] ), INLINE );
		?></p><?php endif; ?>
		<?php if ( $n['replaces'] ) : ?><p class="muted small"><?php
			/* translators: 1: the older note's anchor, 2: its number */
			echo wp_kses( sprintf( __( 'Replaces <a href="%1$s">#%2$d</a>', 'dispatch-theme' ), '#note-' . (int) $n['replaces'], (int) $n['replaces'] ), INLINE );
		?></p><?php endif; ?>
		<p class="muted small">#<?php echo (int) $n['id']; ?> · <?php echo esc_html( $n['agent'] ); ?> · <?php echo esc_html( when( $n['at'] ) ); ?>
			<?php if ( $n['story'] ) : ?> · <a href="<?php echo esc_url( url( 'story', $n['story'] ) ); ?>"><?php echo esc_html( $n['story'] ); ?></a><?php endif; ?>
			<?php foreach ( $n['tags'] as $t ) : ?><span class="tag"><?php echo esc_html( $t ); ?></span><?php endforeach; ?></p>
		<div class="text"><?php echo wp_kses_post( text( $n['body'] ) ); ?></div>
	</article>
<?php endforeach; ?>
