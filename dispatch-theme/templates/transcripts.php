<?php namespace DispatchTheme; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display">Transcripts</h1>
<p class="muted">
	<?php if ( $d['on'] ) : ?>
		<?php echo esc_html( $key ); ?> keeps its session transcripts. The Dispatch hook sends each session's at its end, kept to what was said, with secrets taken out on the machine first; each is at most 2 MB, cut with a note when longer. They are kept for good and never put into a session.
	<?php else : ?>
		<?php echo esc_html( $key ); ?> doesn't keep its session transcripts: nothing is sent.
	<?php endif; ?>
	<?php echo esc_html( sprintf( '%d kept, %s in all.', $d['count'], size_format( $d['stored_bytes'], 1 ) ?: '0 B' ) ); ?>
</p>
<?php if ( $d['can_switch'] ) : ?>
	<form class="moveform" data-tool="keep_transcripts" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'on' => ! $d['on'] ) ) ); ?>">
		<button type="submit" class="button small"><?php echo $d['on'] ? 'Stop keeping transcripts' : 'Keep transcripts'; ?></button>
		<span class="error bad" hidden></span>
	</form>
<?php endif; ?>
<form method="get" class="row">
	<input name="q" value="<?php echo esc_attr( $d['q'] ); ?>" placeholder="Words to find in them" class="grow">
	<button type="submit" class="button small">Search</button>
</form>
<?php $list = null !== $d['hits'] ? $d['hits'] : $d['transcripts']; ?>
<?php if ( null !== $d['hits'] && ! $d['hits'] ) : ?>
	<p class="muted">None mention that.</p>
<?php elseif ( ! $list ) : ?>
	<p class="muted">None yet.</p>
<?php endif; ?>
<?php foreach ( $list as $t ) : ?>
	<article class="panel note" id="t<?php echo (int) $t['id']; ?>">
		<h2><a href="<?php echo esc_url( url( 'transcripts', $key, (string) $t['id'] ) ); ?>"><?php echo esc_html( when( $t['ended_at'] ) ); ?> · <?php echo esc_html( $t['agent'] ); ?></a></h2>
		<p class="muted small"><?php echo esc_html( size_format( $t['stored_bytes'], 1 ) ); ?><?php echo $t['cut'] ? ' · cut to fit' : ''; ?>
			<?php foreach ( $t['stories'] as $s ) : ?> · <a href="<?php echo esc_url( url( 'story', $s ) ); ?>"><?php echo esc_html( $s ); ?></a><?php endforeach; ?></p>
		<?php foreach ( $t['lines'] ?? array() as $line ) : ?><p class="small"><?php echo esc_html( $line ); ?></p><?php endforeach; ?>
	</article>
<?php endforeach; ?>
