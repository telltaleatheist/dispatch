<?php namespace DispatchTheme; $key = $d['project']['key']; $t = $d['transcript']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a> · <a href="<?php echo esc_url( url( 'transcripts', $key ) ); ?>">Transcripts</a></p>
<h1 class="display"><?php echo esc_html( when( $t['ended_at'] ) ); ?> · <?php echo esc_html( $t['agent'] ); ?></h1>
<p class="muted small">Session <?php echo esc_html( $t['session'] ); ?> · <?php echo esc_html( $t['person'] ); ?> · <?php echo esc_html( size_format( $t['bytes'], 1 ) ); ?> of text<?php echo $t['cut'] ? ', cut to fit' : ''; ?>
	<?php foreach ( $t['stories'] as $s ) : ?> · <a href="<?php echo esc_url( url( 'story', $s ) ); ?>"><?php echo esc_html( $s ); ?></a><?php endforeach; ?></p>
<pre class="panel transcript"><?php echo esc_html( $t['text'] ); ?></pre>
