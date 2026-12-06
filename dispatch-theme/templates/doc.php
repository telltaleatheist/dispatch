<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; $doc = $d['doc']; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a> › <a href="<?php echo esc_url( url( 'docs', $key ) ); ?>"><?php esc_html_e( 'Docs', 'dispatch-theme' ); ?></a></p>
<h1 class="display"><?php echo esc_html( $doc['title'] ); ?></h1>
<p class="muted small"><?php
	/* translators: 1: the doc's version number, 2: the agent that saved it, 3: when */
	printf( esc_html__( 'Version %1$d, saved by %2$s, %3$s', 'dispatch-theme' ), (int) $doc['version'], esc_html( $doc['updated_by']['agent'] ), esc_html( when( $doc['updated_at'] ) ) );
?></p>
<article class="panel prose"><?php echo wp_kses_post( markdown( $doc['body'] ) ); ?></article>
<details class="panel adder">
	<summary class="display"><?php esc_html_e( 'Edit', 'dispatch-theme' ); ?></summary>
	<form data-tool="update_doc" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'slug' => $doc['slug'] ) ) ); ?>">
		<label><?php esc_html_e( 'Title', 'dispatch-theme' ); ?> <input name="title" maxlength="200" value="<?php echo esc_attr( $doc['title'] ); ?>"></label>
		<label><?php esc_html_e( 'Text (Markdown)', 'dispatch-theme' ); ?> <textarea name="body" rows="20" required><?php echo esc_textarea( $doc['body'] ); ?></textarea></label>
		<label><?php esc_html_e( 'What changed', 'dispatch-theme' ); ?> <input name="note" required placeholder="<?php esc_attr_e( 'Every version is kept; say what this one changes', 'dispatch-theme' ); ?>"></label>
		<p class="error bad" hidden></p>
		<button type="submit" class="button"><?php esc_html_e( 'Save a new version', 'dispatch-theme' ); ?></button>
	</form>
</details>
