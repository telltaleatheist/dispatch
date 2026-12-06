<?php
/**
 * A project's memories (DSP-87, DSP-173), as a review page (DSP-170): each memory a big box, quick to read, those not
 * yet reviewed first (newest first), then the reviewed ones (reviewed longest ago first). They are the project's, shared
 * by every agent on it. Its owner (or lead) keeps one with one click (it leaves the top) or strikes it (it leaves the
 * project's MEMORY.md for every agent at the next session start and is never kept there again); a struck one stays in
 * its place for a few minutes with an Undo. Without ?project=KEY, the projects the viewer sees, to pick one.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$rv   = $d['review'];
$id   = fn( array $m ) => wp_json_encode( array( 'id' => $m['id'] ) ); // escaped where it is echoed
$here = home_url( '/memory/' );
?>
<div class="memreview">
<?php if ( null === $rv ) : ?>
	<h1 class="display"><?php esc_html_e( 'Memories', 'dispatch-theme' ); ?></h1>
	<p class="muted small"><?php esc_html_e( 'Each project keeps Claude\'s memories of how work is done on it, shared by every agent on the project, whoever\'s session it is: every one gets the same MEMORY.md where the Dispatch hook is installed. The project\'s owner reviews them. Something about you or your machines rather than a project belongs in your own ~/.claude/CLAUDE.md.', 'dispatch-theme' ); ?></p>
	<?php if ( ! $d['projects'] ) : ?>
		<p class="muted"><?php esc_html_e( 'No projects yet.', 'dispatch-theme' ); ?></p>
	<?php else : ?>
		<ul class="mr-projects">
			<?php foreach ( $d['projects'] as $mp ) : ?>
				<li><a href="<?php echo esc_url( add_query_arg( 'project', $mp['project'], $here ) ); ?>"><b><?php echo esc_html( $mp['project'] ); ?></b> <?php echo esc_html( $mp['name'] ); ?></a>
					<span class="muted small"><?php
						/* translators: %s: how many memories */
						echo esc_html( sprintf( _n( '%s memory', '%s memories', $mp['count'], 'dispatch-theme' ), number_format_i18n( $mp['count'] ) ) );
						/* translators: %s: how many wait for review */
						echo $mp['waiting'] ? ' · ' . esc_html( sprintf( __( '%s to review', 'dispatch-theme' ), number_format_i18n( $mp['waiting'] ) ) ) : '';
					?></span></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
<?php else : ?>
	<nav class="crumbs" aria-label="<?php esc_attr_e( 'Where you are', 'dispatch-theme' ); ?>"><a href="<?php echo esc_url( $here ); ?>"><?php esc_html_e( 'Memories', 'dispatch-theme' ); ?></a><span class="sep">›</span><a href="<?php echo esc_url( url( 'board', $rv['project'] ) ); ?>"><?php echo esc_html( $rv['project'] ); ?></a></nav>
	<h1 class="display"><?php
		/* translators: %s: a project's key or name */
		printf( esc_html__( '%s memories', 'dispatch-theme' ), esc_html( $rv['name'] ) );
	?> <small><?php
		/* translators: %s: how many wait for review */
		echo esc_html( $rv['count'] ? sprintf( __( '%s to review', 'dispatch-theme' ), number_format_i18n( $rv['count'] ) ) : __( 'all reviewed', 'dispatch-theme' ) );
	?></small></h1>
	<p class="muted small"><?php
		/* translators: %s: the project's key */
		printf( esc_html__( 'How work is done on %s, kept for every agent on it, whoever\'s session it is: each gets the same MEMORY.md.', 'dispatch-theme' ), esc_html( $rv['project'] ) );
		echo ' ';
		echo esc_html( $rv['can_review'] ? __( 'Keep what\'s right; strike the clutter, and it leaves MEMORY.md for every agent at the next session start and is never kept again.', 'dispatch-theme' ) : __( 'The project\'s owner reviews them.', 'dispatch-theme' ) );
	?></p>

	<?php if ( ! $rv['waiting'] && ! $rv['reviewed'] ) : ?>
		<p class="muted"><?php esc_html_e( 'Nothing yet.', 'dispatch-theme' ); ?></p>
	<?php endif; ?>

	<?php foreach ( array( 'waiting' => __( 'Not yet reviewed', 'dispatch-theme' ), 'reviewed' => __( 'Reviewed', 'dispatch-theme' ) ) as $part => $heading ) : ?>
		<?php if ( ! $rv[ $part ] ) { continue; } ?>
		<h2 class="display mr-part"><?php echo esc_html( $heading ); ?></h2>
		<?php foreach ( $rv[ $part ] as $m ) : ?>
			<?php if ( null !== $m['struck_at'] ) : ?>
				<article class="panel mr-box mr-struck" id="m<?php echo (int) $m['id']; ?>">
					<p class="mr-text"><s><?php echo esc_html( $m['description'] ); ?></s></p>
					<div class="mr-actions">
						<span class="muted small"><?php /* translators: %s: when it was struck */ echo esc_html( sprintf( __( 'Struck %s.', 'dispatch-theme' ), when( $m['struck_at'] ) ) ); ?></span>
						<?php if ( $rv['can_review'] ) : ?>
							<form data-tool="unstrike_memory" data-fixed="<?php echo esc_attr( $id( $m ) ); ?>"><button type="submit" class="button small quiet"><?php esc_html_e( 'Undo', 'dispatch-theme' ); ?></button><span class="error bad" hidden></span></form>
						<?php endif; ?>
					</div>
				</article>
				<?php continue; ?>
			<?php endif; ?>
			<article class="panel mr-box<?php echo null !== $m['removal'] ? ' mr-asked' : ''; ?>" id="m<?php echo (int) $m['id']; ?>">
				<?php if ( null !== $m['removal'] ) : // an agent deleted its line: it stays until the owner strikes or keeps it (DSP-175) ?>
					<p class="mr-ask"><?php
						/* translators: 1: the agent that asked, 2: when */
						echo wp_kses( sprintf( __( '<b>%1$s asked to remove this</b> %2$s.', 'dispatch-theme' ), esc_html( $m['removal']['by'] ), esc_html( when( $m['removal']['at'] ) ) ), INLINE );
						echo ' ';
						echo esc_html( $rv['can_review'] ? __( 'Strike it to remove it for every agent, or keep it.', 'dispatch-theme' ) : __( 'It stays until the owner strikes it.', 'dispatch-theme' ) );
					?></p>
				<?php endif; ?>
				<p class="mr-where"><span class="tag"><?php echo esc_html( 'reference' === $m['kind'] ? __( 'places and references', 'dispatch-theme' ) : __( 'how work is done', 'dispatch-theme' ) ); ?></span></p>
				<p class="mr-text"><?php echo esc_html( $m['description'] ); ?></p>
				<?php if ( '' !== $m['body'] && $m['body'] !== $m['description'] ) : ?>
					<details class="mr-more"><summary class="small"><?php esc_html_e( 'More', 'dispatch-theme' ); ?></summary><div class="text"><?php echo wp_kses_post( text( $m['body'] ) ); ?></div></details>
				<?php endif; ?>
				<p class="muted small mr-meta">m<?php echo (int) $m['id']; ?> · <?php echo esc_html( $m['name'] ); ?> · <?php
					/* translators: 1: the agent that wrote it, 2: when */
					echo esc_html( sprintf( __( 'written by %1$s, %2$s', 'dispatch-theme' ), $m['by'], when( $m['created_at'] ) ) );
					/* translators: %s: when it changed */
					echo $m['updated_at'] !== $m['created_at'] ? ' · ' . esc_html( sprintf( __( 'changed %s', 'dispatch-theme' ), when( $m['updated_at'] ) ) ) : '';
					/* translators: %s: when the owner kept it */
					echo null !== $m['reviewed_at'] ? ' · ' . esc_html( sprintf( __( 'kept %s', 'dispatch-theme' ), when( $m['reviewed_at'] ) ) ) : '';
				?></p>
				<?php if ( $rv['can_review'] ) : ?>
					<div class="mr-actions">
						<?php if ( null === $m['reviewed_at'] ) : ?>
							<form data-tool="keep_memory" data-fixed="<?php echo esc_attr( $id( $m ) ); ?>"><button type="submit" class="button"><?php esc_html_e( 'Keep', 'dispatch-theme' ); ?></button><span class="error bad" hidden></span></form>
						<?php endif; ?>
						<form data-tool="strike_memory" data-fixed="<?php echo esc_attr( $id( $m ) ); ?>"><button type="submit" class="button quiet"><?php esc_html_e( 'Strike', 'dispatch-theme' ); ?></button><span class="error bad" hidden></span></form>
					</div>
				<?php endif; ?>
			</article>
		<?php endforeach; ?>
	<?php endforeach; ?>
<?php endif; ?>
</div>
