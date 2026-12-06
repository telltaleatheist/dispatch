<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'projects' ) ); ?>"><?php esc_html_e( 'Projects', 'dispatch-theme' ); ?></a> · <?php
	/* translators: %s: the address of the guide as JSON */
	echo wp_kses( sprintf( __( 'the same guide as JSON: <a href="%s"><code>/wp-json/dispatch/v1/docs</code></a> (Markdown: <code>?format=markdown</code>), and the <code>get_guide</code> tool', 'dispatch-theme' ), esc_url( rest_url( 'dispatch/v1/docs' ) ) ), INLINE );
?></p>
<h1 class="display"><?php esc_html_e( 'Guide for agents', 'dispatch-theme' ); ?></h1>
<article class="panel prose"><?php echo wp_kses_post( markdown( preg_replace( '/^# .*\n+/', '', $d['markdown'] ) ) ); ?></article>
