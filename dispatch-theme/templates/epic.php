<?php
/**
 * One epic's own board (DSP-72): breadcrumbs back to the project, a violet frame so it's clearly not the main board,
 * what the epic is for, its progress, and its stories in five columns that drag as on the flat board. Sub-epics are
 * epic cards in the column their stories give them.
 */
namespace DispatchTheme;

$p          = $d['project'];
$epic       = $d['epic'];
$t          = $epic['tally'];
$places     = $d['places'];
$in_epic    = true;
$labels     = array( 'next' => 'Up next', 'progress' => 'In progress', 'done' => 'Done' );
$parent     = $d['crumbs'] ? end( $d['crumbs'] ) : null;
?>
<nav class="crumbs" aria-label="Where you are">
	<a href="<?php echo esc_url( url( 'projects' ) ); ?>">Projects</a><span class="sep">›</span>
	<a href="<?php echo esc_url( url( 'board', $p['key'] ) ); ?>"><?php echo esc_html( $p['key'] . ' ' . $p['name'] ); ?></a><span class="sep">›</span>
	<?php foreach ( $d['crumbs'] as $up ) : ?>
		<a href="<?php echo esc_url( $up['href'] ); ?>"><?php echo esc_html( $up['title'] ); ?></a><span class="sep">›</span>
	<?php endforeach; ?>
	<span class="here"><?php echo esc_html( $epic['title'] ); ?></span>
</nav>
<div class="epicframe">
	<div class="eyebrow display">Epic board
		<?php if ( $epic['key'] ) : ?><a class="tag" href="<?php echo esc_url( url( 'story', $epic['key'] ) ); ?>" title="The epic's own page and timeline"><?php echo esc_html( $epic['key'] ); ?></a><?php else : ?><span class="tag">no epic</span><?php endif; ?>
		<?php if ( $epic['standing'] ?? false ) : ?><span class="tag">ongoing</span><?php endif; ?>
		<span class="where"><?php echo $parent ? esc_html( 'in ' . $parent['key'] . ': ' . $labels[ $epic['column'] ] ) : esc_html( 'on the main board: ' . $labels[ $epic['column'] ] ); ?></span>
	</div>
	<h1 class="display"><?php echo esc_html( $epic['title'] ); ?></h1>
	<?php if ( $d['about'] ) : ?><p class="about"><?php echo esc_html( $d['about'] ); ?></p><?php endif; ?>
	<div class="meter">
		<?php if ( $t['n'] ) : ?>
			<?php require __DIR__ . '/progress.php'; ?>
			<span><?php echo esc_html( number_format( $t['done'] ) . ' of ' . number_format( $t['n'] ) . ( 1 === $t['n'] ? ' card' : ' cards' ) . ' done · ' . number_format( $t['points_done'] ) . ' of ' . number_format( $t['points'] ) . ' points' . ( unsized_note( $t ) ? ' · ' . unsized_note( $t ) : '' ) ); ?></span>
		<?php else : ?>
			<span>No stories yet</span>
		<?php endif; ?>
	</div>
	<p class="backrow"><a class="back" href="<?php echo esc_url( $parent ? $parent['href'] : url( 'board', $p['key'] ) ); ?>">&larr; <?php echo $parent ? esc_html( $parent['key'] . ' board' ) : 'Main board'; ?></a></p>
	<p class="boardmsg bad" hidden></p>
	<p class="hint"><span class="desk">Drag a card to another column to move it, or within Ready to change what comes next. Click a card for the whole story.</span><span class="phone">Tap a card for the whole story and its moves.</span></p>
	<?php require __DIR__ . '/areas.php'; ?>
	<div class="columns sboard" data-project="<?php echo esc_attr( $p['key'] ); ?>">
		<?php foreach ( $d['columns'] as $status => $stories ) : ?>
			<?php $subs = $d['subs'][ $status ]; ?>
			<section class="column s-<?php echo esc_attr( $status ); ?>" data-status="<?php echo esc_attr( $status ); ?>">
				<h2 class="display"><?php echo esc_html( STATUS_LABELS[ $status ] ); ?> <small><?php echo count( $stories ) + count( $subs ); ?></small></h2>
				<?php if ( 'ready' === $status && $stories ) : ?><p class="hint">In the order they come next</p><?php endif; ?>
				<?php foreach ( $subs as $e ) : ?>
					<?php require __DIR__ . '/ecard.php'; ?>
				<?php endforeach; ?>
				<?php foreach ( 'done' === $status ? array_slice( $stories, 0, CLOSED_PAGE ) : $stories as $s ) : ?>
					<?php require __DIR__ . '/card.php'; ?>
				<?php endforeach; ?>
				<?php if ( 'done' === $status ) : ?>
					<?php $more = array( 'status' => $status, 'from' => CLOSED_PAGE, 'left' => count( $stories ) - CLOSED_PAGE ); ?>
					<?php require __DIR__ . '/more-button.php'; ?>
				<?php endif; ?>
				<?php if ( ! $stories && ! $subs ) : ?><p class="empty">Nothing here</p><?php endif; ?>
			</section>
		<?php endforeach; ?>
	</div>
</div>
<?php require __DIR__ . '/move-dialog.php'; ?>
