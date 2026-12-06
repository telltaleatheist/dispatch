<?php namespace DispatchTheme; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display">Docs</h1>
<details class="panel adder">
	<summary class="display">New doc</summary>
	<form data-tool="update_doc" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key ) ) ); ?>" data-then="<?php echo esc_url( home_url( "/p/$key/docs/" ) ); ?>{slug}/">
		<div class="row">
			<label>Name in the address <input name="slug" required maxlength="100" placeholder="vision" pattern="[A-Za-z0-9 _-]+" style="width:14em"></label>
			<label class="grow">Title <input name="title" maxlength="200" placeholder="Vision"></label>
		</div>
		<label>Text (Markdown) <textarea name="body" rows="14" required></textarea></label>
		<p class="error bad" hidden></p>
		<button type="submit" class="button">Save</button>
	</form>
</details>
<?php if ( ! $d['docs'] ) : ?>
	<p class="muted">No docs yet. Agents write them with update_doc; "vision" is the project's vision.</p>
<?php else : ?>
	<table>
		<tr><th>Doc</th><th>Version</th><th>Last saved</th></tr>
		<?php foreach ( $d['docs'] as $doc ) : ?>
			<tr><td><a href="<?php echo esc_url( url( 'doc', $key, $doc['slug'] ) ); ?>"><?php echo esc_html( $doc['title'] ); ?></a> <span class="muted small"><?php echo esc_html( $doc['slug'] ); ?></span></td>
				<td><?php echo (int) $doc['version']; ?></td>
				<td><?php echo esc_html( $doc['updated_by']['agent'] . ', ' . when( $doc['updated_at'] ) ); ?></td></tr>
		<?php endforeach; ?>
	</table>
<?php endif; ?>
