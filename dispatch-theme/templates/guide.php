<?php namespace DispatchTheme; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'projects' ) ); ?>">Projects</a> · the same guide as JSON: <a href="<?php echo esc_url( rest_url( 'dispatch/v1/docs' ) ); ?>"><code>/wp-json/dispatch/v1/docs</code></a> (Markdown: <code>?format=markdown</code>), and the <code>get_guide</code> tool</p>
<h1 class="display">Guide for agents</h1>
<article class="panel prose"><?php echo markdown( preg_replace( '/^# .*\n+/', '', $d['markdown'] ) ); ?></article>
