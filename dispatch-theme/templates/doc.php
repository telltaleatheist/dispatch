<?php namespace DispatchTheme; $doc = $d['doc']; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a> › <a href="<?php echo esc_url( url( 'docs', $key ) ); ?>">Docs</a></p>
<h1 class="display"><?php echo esc_html( $doc['title'] ); ?></h1>
<p class="muted small">Version <?php echo (int) $doc['version']; ?>, saved by <?php echo esc_html( $doc['updated_by']['agent'] ); ?>, <?php echo esc_html( when( $doc['updated_at'] ) ); ?></p>
<article class="panel prose"><?php echo markdown( $doc['body'] ); ?></article>
<details class="panel adder">
	<summary class="display">Edit</summary>
	<form data-tool="update_doc" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'slug' => $doc['slug'] ) ) ); ?>">
		<label>Title <input name="title" maxlength="200" value="<?php echo esc_attr( $doc['title'] ); ?>"></label>
		<label>Text (Markdown) <textarea name="body" rows="20" required><?php echo esc_textarea( $doc['body'] ); ?></textarea></label>
		<label>What changed <input name="note" required placeholder="Every version is kept; say what this one changes"></label>
		<p class="error bad" hidden></p>
		<button type="submit" class="button">Save a new version</button>
	</form>
</details>
