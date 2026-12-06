<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; $key = $d['project']['key']; ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><?php esc_html_e( 'Transcripts', 'dispatch-theme' ); ?></h1>
<p class="muted">
	<?php if ( $d['on'] ) : ?>
		<?php
		/* translators: %s: the project's key */
		printf( esc_html__( '%s keeps its session transcripts. The Dispatch hook sends each session\'s at its end, kept to what was said, with secrets taken out on the machine first; each is at most 2 MB, cut with a note when longer. They are kept for good and never put into a session.', 'dispatch-theme' ), esc_html( $key ) );
		?>
	<?php else : ?>
		<?php
		/* translators: %s: the project's key */
		printf( esc_html__( '%s doesn\'t keep its session transcripts: nothing is sent.', 'dispatch-theme' ), esc_html( $key ) );
		?>
	<?php endif; ?>
	<?php
	/* translators: 1: how many transcripts are kept, 2: their size, like 3 MB */
	echo esc_html( sprintf( _n( '%1$d kept, %2$s in all.', '%1$d kept, %2$s in all.', $d['count'], 'dispatch-theme' ), $d['count'], size_format( $d['stored_bytes'], 1 ) ?: '0 B' ) );
	?>
</p>
<?php if ( $d['can_switch'] ) : ?>
	<form class="moveform" data-tool="keep_transcripts" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'on' => ! $d['on'] ) ) ); ?>">
		<button type="submit" class="button small"><?php echo esc_html( $d['on'] ? __( 'Stop keeping transcripts', 'dispatch-theme' ) : __( 'Keep transcripts', 'dispatch-theme' ) ); ?></button>
		<span class="error bad" hidden></span>
	</form>
<?php endif; ?>
<form method="get" class="row">
	<input name="q" value="<?php echo esc_attr( $d['q'] ); ?>" placeholder="<?php esc_attr_e( 'Words to find in them', 'dispatch-theme' ); ?>" class="grow">
	<button type="submit" class="button small"><?php esc_html_e( 'Search', 'dispatch-theme' ); ?></button>
</form>
<?php $list = null !== $d['hits'] ? $d['hits'] : $d['transcripts']; ?>
<?php if ( null !== $d['hits'] && ! $d['hits'] ) : ?>
	<p class="muted"><?php esc_html_e( 'None mention that.', 'dispatch-theme' ); ?></p>
<?php elseif ( ! $list ) : ?>
	<p class="muted"><?php esc_html_e( 'None yet.', 'dispatch-theme' ); ?></p>
<?php endif; ?>
<?php foreach ( $list as $t ) : ?>
	<article class="panel note" id="t<?php echo (int) $t['id']; ?>">
		<h2><a href="<?php echo esc_url( url( 'transcripts', $key, (string) $t['id'] ) ); ?>"><?php echo esc_html( when( $t['ended_at'] ) ); ?> · <?php echo esc_html( $t['agent'] ); ?></a></h2>
		<p class="muted small"><?php echo esc_html( size_format( $t['stored_bytes'], 1 ) ); ?><?php echo $t['cut'] ? ' · ' . esc_html__( 'cut to fit', 'dispatch-theme' ) : ''; ?>
			<?php foreach ( $t['stories'] as $s ) : ?> · <a href="<?php echo esc_url( url( 'story', $s ) ); ?>"><?php echo esc_html( $s ); ?></a><?php endforeach; ?></p>
		<?php foreach ( $t['lines'] ?? array() as $line ) : ?><p class="small"><?php echo esc_html( $line ); ?></p><?php endforeach; ?>
	</article>
<?php endforeach; ?>
