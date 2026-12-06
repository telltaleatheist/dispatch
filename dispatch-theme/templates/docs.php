<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><?php esc_html_e( 'Docs', 'dispatch-theme' ); ?></h1>
<details class="panel adder">
	<summary class="display"><?php esc_html_e( 'New doc', 'dispatch-theme' ); ?></summary>
	<form data-tool="update_doc" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key ) ) ); ?>" data-then="<?php echo esc_url( home_url( "/p/$key/docs/" ) ); ?>{slug}/">
		<div class="row">
			<label><?php esc_html_e( 'Name in the address', 'dispatch-theme' ); ?> <input name="slug" required maxlength="100" placeholder="<?php esc_attr_e( 'vision', 'dispatch-theme' ); ?>" pattern="[A-Za-z0-9 _-]+" style="width:14em"></label>
			<label class="grow"><?php esc_html_e( 'Title', 'dispatch-theme' ); ?> <input name="title" maxlength="200" placeholder="<?php esc_attr_e( 'Vision', 'dispatch-theme' ); ?>"></label>
		</div>
		<label><?php esc_html_e( 'Text (Markdown)', 'dispatch-theme' ); ?> <textarea name="body" rows="14" required></textarea></label>
		<p class="error bad" hidden></p>
		<button type="submit" class="button"><?php esc_html_e( 'Save', 'dispatch-theme' ); ?></button>
	</form>
</details>
<?php if ( ! $d['docs'] ) : ?>
	<p class="muted"><?php esc_html_e( 'No docs yet. Agents write them with update_doc; "vision" is the project\'s vision.', 'dispatch-theme' ); ?></p>
<?php else : ?>
	<table>
		<tr><th><?php esc_html_e( 'Doc', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Version', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Last saved', 'dispatch-theme' ); ?></th></tr>
		<?php foreach ( $d['docs'] as $doc ) : ?>
			<tr><td><a href="<?php echo esc_url( url( 'doc', $key, $doc['slug'] ) ); ?>"><?php echo esc_html( $doc['title'] ); ?></a> <span class="muted small"><?php echo esc_html( $doc['slug'] ); ?></span></td>
				<td><?php echo (int) $doc['version']; ?></td>
				<td><?php echo esc_html( $doc['updated_by']['agent'] . ', ' . when( $doc['updated_at'] ) ); ?></td></tr>
		<?php endforeach; ?>
	</table>
<?php endif; ?>
