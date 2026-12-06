<?php namespace DispatchTheme; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display">Notes</h1>
<details class="panel adder">
	<summary class="display">New note</summary>
	<form data-tool="add_note" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key ) ) ); ?>">
		<label>Title <input name="title" required maxlength="200" placeholder="The way someone would search for it"></label>
		<label>Note <textarea name="body" rows="6" required placeholder="No passwords or keys: say where they live instead"></textarea></label>
		<div class="row">
			<label class="grow">Tags <input name="tags" data-list placeholder="deploy, github"></label>
			<label>Story <input name="key" placeholder="<?php echo esc_attr( $key ); ?>-12" style="width:8em"></label>
		</div>
		<p class="error bad" hidden></p>
		<button type="submit" class="button">Add note</button>
	</form>
</details>
<?php if ( ! $d['notes'] ) : ?>
	<p class="muted">No notes yet. Agents keep what others will need with add_note.</p>
<?php endif; ?>
<?php foreach ( $d['notes'] as $n ) : ?>
	<article class="panel note<?php echo $n['replaced_by'] ? ' replaced' : ''; ?>" id="note-<?php echo (int) $n['id']; ?>">
		<h2><?php echo esc_html( $n['title'] ); ?></h2>
		<?php if ( $n['replaced_by'] ) : ?><p class="flag">Replaced by <a href="#note-<?php echo (int) $n['replaced_by']; ?>">#<?php echo (int) $n['replaced_by']; ?></a></p><?php endif; ?>
		<?php if ( $n['replaces'] ) : ?><p class="muted small">Replaces <a href="#note-<?php echo (int) $n['replaces']; ?>">#<?php echo (int) $n['replaces']; ?></a></p><?php endif; ?>
		<p class="muted small">#<?php echo (int) $n['id']; ?> · <?php echo esc_html( $n['agent'] ); ?> · <?php echo esc_html( when( $n['at'] ) ); ?>
			<?php if ( $n['story'] ) : ?> · <a href="<?php echo esc_url( url( 'story', $n['story'] ) ); ?>"><?php echo esc_html( $n['story'] ); ?></a><?php endif; ?>
			<?php foreach ( $n['tags'] as $t ) : ?><span class="tag"><?php echo esc_html( $t ); ?></span><?php endforeach; ?></p>
		<div class="text"><?php echo text( $n['body'] ); ?></div>
	</article>
<?php endforeach; ?>
