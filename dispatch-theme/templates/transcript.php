<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; $key = $d['project']['key']; $t = $d['transcript']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a> · <a href="<?php echo esc_url( url( 'transcripts', $key ) ); ?>"><?php esc_html_e( 'Transcripts', 'dispatch-theme' ); ?></a></p>
<h1 class="display"><?php echo esc_html( when( $t['ended_at'] ) ); ?> · <?php echo esc_html( $t['agent'] ); ?></h1>
<p class="muted small"><?php
	/* translators: %s: the session's id */
	printf( esc_html__( 'Session %s', 'dispatch-theme' ), esc_html( $t['session'] ) );
	?> · <?php echo esc_html( $t['person'] ); ?> · <?php
	/* translators: %s: a size, like 3 MB */
	echo esc_html( sprintf( $t['cut'] ? __( '%s of text, cut to fit', 'dispatch-theme' ) : __( '%s of text', 'dispatch-theme' ), size_format( $t['bytes'], 1 ) ) );
	?>
	<?php foreach ( $t['stories'] as $s ) : ?> · <a href="<?php echo esc_url( url( 'story', $s ) ); ?>"><?php echo esc_html( $s ); ?></a><?php endforeach; ?></p>
<pre class="panel transcript"><?php echo esc_html( $t['text'] ); ?></pre>
