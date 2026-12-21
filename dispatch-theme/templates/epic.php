<?php
/**
 * One epic's own board (DSP-72): breadcrumbs back to the project, a violet frame so it's clearly not the main board,
 * what the epic is for, its progress, and its stories in five columns that drag as on the flat board. Sub-epics are
 * epic cards in the column their stories give them.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$p          = $d['project'];
$epic       = $d['epic'];
$t          = $epic['tally'];
$places     = $d['places'];
$in_epic    = true;
$labels     = array_map( fn( $c ) => $c[0], epic_columns() );
$parent     = $d['crumbs'] ? end( $d['crumbs'] ) : null;
?>
<nav class="crumbs" aria-label="<?php esc_attr_e( 'Where you are', 'dispatch-theme' ); ?>">
	<a href="<?php echo esc_url( url( 'projects' ) ); ?>"><?php esc_html_e( 'Projects', 'dispatch-theme' ); ?></a><span class="sep">›</span>
	<a href="<?php echo esc_url( url( 'board', $p['key'] ) ); ?>"><?php echo esc_html( $p['key'] . ' ' . $p['name'] ); ?></a><span class="sep">›</span>
	<?php foreach ( $d['crumbs'] as $up ) : ?>
		<a href="<?php echo esc_url( $up['href'] ); ?>"><?php echo esc_html( $up['title'] ); ?></a><span class="sep">›</span>
	<?php endforeach; ?>
	<span class="here"><?php echo esc_html( $epic['title'] ); ?></span>
</nav>
<div class="epicframe">
	<div class="eyebrow display"><?php esc_html_e( 'Epic board', 'dispatch-theme' ); ?>
		<?php if ( $epic['key'] ) : ?><a class="tag" href="<?php echo esc_url( url( 'story', $epic['key'] ) ); ?>" title="<?php esc_attr_e( 'The epic\'s own page and timeline', 'dispatch-theme' ); ?>"><?php echo esc_html( $epic['key'] ); ?></a><?php else : ?><span class="tag"><?php esc_html_e( 'no epic', 'dispatch-theme' ); ?></span><?php endif; ?>
		<?php if ( $epic['standing'] ?? false ) : ?><span class="tag"><?php esc_html_e( 'ongoing', 'dispatch-theme' ); ?></span><?php endif; ?>
		<span class="where"><?php
			/* translators: 1: the parent epic's key, 2: the column, like In progress */
			echo esc_html( $parent ? sprintf( __( 'in %1$s: %2$s', 'dispatch-theme' ), $parent['key'], $labels[ $epic['column'] ] ) : sprintf( /* translators: %s: the column, like In progress */ __( 'on the main board: %s', 'dispatch-theme' ), $labels[ $epic['column'] ] ) );
		?></span>
	</div>
	<h1 class="display"><?php echo esc_html( $epic['title'] ); ?></h1>
	<?php if ( $d['about'] ) : ?><p class="about"><?php echo esc_html( $d['about'] ); ?></p><?php endif; ?>
	<div class="meter">
		<?php if ( $t['n'] ) : ?>
			<?php require __DIR__ . '/progress.php'; ?>
			<span><?php echo esc_html( number_format( $t['done'] ) . ' of ' . number_format( $t['n'] ) . ( 1 === $t['n'] ? ' card' : ' cards' ) . ' done · ' . number_format( $t['points_done'] ) . ' of ' . number_format( $t['points'] ) . ' points' . ( unsized_note( $t ) ? ' · ' . unsized_note( $t ) : '' ) ); ?></span>
		<?php else : ?>
			<span><?php esc_html_e( 'No stories yet', 'dispatch-theme' ); ?></span>
		<?php endif; ?>
	</div>
	<p class="backrow"><a class="back" href="<?php echo esc_url( $parent ? $parent['href'] : url( 'board', $p['key'] ) ); ?>">&larr; <?php
		/* translators: %s: a project's or epic's key */
		echo esc_html( $parent ? sprintf( __( '%s board', 'dispatch-theme' ), $parent['key'] ) : __( 'Main board', 'dispatch-theme' ) );
	?></a></p>
	<p class="boardmsg bad" hidden></p>
	<p class="hint"><span class="desk"><?php esc_html_e( 'Drag a card to another column to move it, or within Ready to change what comes next. Click a card for the whole story.', 'dispatch-theme' ); ?></span><span class="phone"><?php esc_html_e( 'Tap a card for the whole story and its moves.', 'dispatch-theme' ); ?></span></p>
	<?php require __DIR__ . '/areas.php'; ?>
	<div class="columns sboard" data-project="<?php echo esc_attr( $p['key'] ); ?>">
		<?php foreach ( $d['columns'] as $status => $stories ) : ?>
			<?php $subs = $d['subs'][ $status ]; ?>
			<section class="column s-<?php echo esc_attr( $status ); ?>" data-status="<?php echo esc_attr( $status ); ?>">
				<h2 class="display"><?php echo esc_html( status_label( $status ) ); ?> <small><?php echo count( $stories ) + count( $subs ); ?></small></h2>
				<?php if ( 'ready' === $status && $stories ) : ?><p class="hint"><?php esc_html_e( 'In the order they come next', 'dispatch-theme' ); ?></p><?php endif; ?>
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
				<?php if ( ! $stories && ! $subs ) : ?><p class="empty"><?php esc_html_e( 'Nothing here', 'dispatch-theme' ); ?></p><?php endif; ?>
			</section>
		<?php endforeach; ?>
	</div>
</div>
<?php if ( ! empty( $d['records']['records'] ) ) : ?>
	<section class="epicrecords" aria-labelledby="rec-h">
		<h2 class="display" id="rec-h"><a href="<?php echo esc_url( url( 'records', $p['key'] ) ); ?>"><?php echo esc_html( \Dispatch\Service\Records::plural( array( 'record_type' => $d['records']['type'] ) ) ); ?></a> <small><?php echo (int) $d['records']['total']; ?></small></h2>
		<ul class="kids">
			<?php foreach ( $d['records']['records'] as $x ) : ?>
				<li class="panel"><a href="<?php echo esc_url( url( 'record', $p['key'], $x['id'] ) ); ?>"><span class="muted"><?php echo esc_html( $x['id'] ); ?></span> <?php echo esc_html( $x['title'] ); ?></a> <span class="pill"><?php echo esc_html( $x['status'] ); ?></span><?php if ( $x['last'] ) : ?><div class="text small"><?php echo wp_kses_post( text( preg_replace( '/^\*\*(.+?):\*\*\s*/s', '$1: ', $x['last'] ) ) ); ?></div><?php endif; ?></li>
			<?php endforeach; ?>
		</ul>
	</section>
<?php endif; ?>
<?php require __DIR__ . '/move-dialog.php'; ?>
