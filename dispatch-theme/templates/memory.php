<?php
/**
 * A project's memories (DSP-87, DSP-173), as a review page (DSP-170): each memory a big box, quick to read, those not
 * yet reviewed first (newest first), then the reviewed ones (reviewed longest ago first). They are the project's, shared
 * by every agent on it. Its owner (or lead) keeps one with one click (it leaves the top) or strikes it (it leaves the
 * project's MEMORY.md for every agent at the next session start and is never kept there again); a struck one stays in
 * its place for a few minutes with an Undo. Without ?project=KEY, the projects the viewer sees, to pick one.
 */
namespace DispatchTheme;

$rv   = $d['review'];
$id   = fn( array $m ) => esc_attr( wp_json_encode( array( 'id' => $m['id'] ) ) );
$here = home_url( '/memory/' );
?>
<div class="memreview">
<?php if ( null === $rv ) : ?>
	<h1 class="display">Memories</h1>
	<p class="muted small">Each project keeps Claude's memories of how work is done on it, shared by every agent on the project, whoever's session it is: every one gets the same MEMORY.md where the Dispatch hook is installed. The project's owner reviews them. Something about you or your machines rather than a project belongs in your own ~/.claude/CLAUDE.md.</p>
	<?php if ( ! $d['projects'] ) : ?>
		<p class="muted">No projects yet.</p>
	<?php else : ?>
		<ul class="mr-projects">
			<?php foreach ( $d['projects'] as $mp ) : ?>
				<li><a href="<?php echo esc_url( add_query_arg( 'project', $mp['project'], $here ) ); ?>"><b><?php echo esc_html( $mp['project'] ); ?></b> <?php echo esc_html( $mp['name'] ); ?></a>
					<span class="muted small"><?php echo esc_html( number_format( $mp['count'] ) . ( 1 === $mp['count'] ? ' memory' : ' memories' ) . ( $mp['waiting'] ? ' · ' . number_format( $mp['waiting'] ) . ' to review' : '' ) ); ?></span></li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
<?php else : ?>
	<nav class="crumbs" aria-label="Where you are"><a href="<?php echo esc_url( $here ); ?>">Memories</a><span class="sep">›</span><a href="<?php echo esc_url( url( 'board', $rv['project'] ) ); ?>"><?php echo esc_html( $rv['project'] ); ?></a></nav>
	<h1 class="display"><?php echo esc_html( $rv['name'] ); ?> memories <small><?php echo esc_html( $rv['count'] ? number_format( $rv['count'] ) . ' to review' : 'all reviewed' ); ?></small></h1>
	<p class="muted small">How work is done on <?php echo esc_html( $rv['project'] ); ?>, kept for every agent on it, whoever's session it is: each gets the same MEMORY.md. <?php echo $rv['can_review'] ? 'Keep what\'s right; strike the clutter, and it leaves MEMORY.md for every agent at the next session start and is never kept again.' : 'The project\'s owner reviews them.'; ?></p>

	<?php if ( ! $rv['waiting'] && ! $rv['reviewed'] ) : ?>
		<p class="muted">Nothing yet.</p>
	<?php endif; ?>

	<?php foreach ( array( 'waiting' => 'Not yet reviewed', 'reviewed' => 'Reviewed' ) as $part => $heading ) : ?>
		<?php if ( ! $rv[ $part ] ) { continue; } ?>
		<h2 class="display mr-part"><?php echo esc_html( $heading ); ?></h2>
		<?php foreach ( $rv[ $part ] as $m ) : ?>
			<?php if ( null !== $m['struck_at'] ) : ?>
				<article class="panel mr-box mr-struck" id="m<?php echo (int) $m['id']; ?>">
					<p class="mr-text"><s><?php echo esc_html( $m['description'] ); ?></s></p>
					<div class="mr-actions">
						<span class="muted small">Struck <?php echo esc_html( when( $m['struck_at'] ) ); ?>.</span>
						<?php if ( $rv['can_review'] ) : ?>
							<form data-tool="unstrike_memory" data-fixed="<?php echo $id( $m ); ?>"><button type="submit" class="button small quiet">Undo</button><span class="error bad" hidden></span></form>
						<?php endif; ?>
					</div>
				</article>
				<?php continue; ?>
			<?php endif; ?>
			<article class="panel mr-box<?php echo null !== $m['removal'] ? ' mr-asked' : ''; ?>" id="m<?php echo (int) $m['id']; ?>">
				<?php if ( null !== $m['removal'] ) : // an agent deleted its line: it stays until the owner strikes or keeps it (DSP-175) ?>
					<p class="mr-ask"><b><?php echo esc_html( $m['removal']['by'] ); ?> asked to remove this</b> <?php echo esc_html( when( $m['removal']['at'] ) ); ?>. <?php echo esc_html( $rv['can_review'] ? 'Strike it to remove it for every agent, or keep it.' : 'It stays until the owner strikes it.' ); ?></p>
				<?php endif; ?>
				<p class="mr-where"><span class="tag"><?php echo esc_html( 'reference' === $m['kind'] ? 'places and references' : 'how work is done' ); ?></span></p>
				<p class="mr-text"><?php echo esc_html( $m['description'] ); ?></p>
				<?php if ( '' !== $m['body'] && $m['body'] !== $m['description'] ) : ?>
					<details class="mr-more"><summary class="small">More</summary><div class="text"><?php echo text( $m['body'] ); ?></div></details>
				<?php endif; ?>
				<p class="muted small mr-meta">m<?php echo (int) $m['id']; ?> · <?php echo esc_html( $m['name'] ); ?> · written by <?php echo esc_html( $m['by'] ); ?>, <?php echo esc_html( when( $m['created_at'] ) ); ?><?php echo $m['updated_at'] !== $m['created_at'] ? ' · changed ' . esc_html( when( $m['updated_at'] ) ) : ''; ?><?php echo null !== $m['reviewed_at'] ? ' · kept ' . esc_html( when( $m['reviewed_at'] ) ) : ''; ?></p>
				<?php if ( $rv['can_review'] ) : ?>
					<div class="mr-actions">
						<?php if ( null === $m['reviewed_at'] ) : ?>
							<form data-tool="keep_memory" data-fixed="<?php echo $id( $m ); ?>"><button type="submit" class="button">Keep</button><span class="error bad" hidden></span></form>
						<?php endif; ?>
						<form data-tool="strike_memory" data-fixed="<?php echo $id( $m ); ?>"><button type="submit" class="button quiet">Strike</button><span class="error bad" hidden></span></form>
					</div>
				<?php endif; ?>
			</article>
		<?php endforeach; ?>
	<?php endforeach; ?>
<?php endif; ?>
</div>
