<?php
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$b       = $d['brief'];
$p       = $b['project'];
$added   = isset( $_GET['added'] ) ? sanitize_text_field( wp_unslash( $_GET['added'] ) ) : '';
$problem = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
?>
<?php require __DIR__ . '/boardhead.php'; ?>

<?php if ( 'list' === $d['mode'] ) : ?>
	<?php require __DIR__ . '/versions.php'; // DSP-194 ?>
<?php elseif ( 'epics' === $d['mode'] ) : ?>
	<?php require __DIR__ . '/epics.php'; ?>
<?php else : ?>
<p class="boardmsg bad" hidden></p>
<p class="hint"><span class="desk"><?php esc_html_e( 'Drag a card to another column to move it, or within Ready to change what comes next. Click a card for the whole story.', 'dispatch-theme' ); ?></span><span class="phone"><?php esc_html_e( 'Tap a card for the whole story and its moves.', 'dispatch-theme' ); ?></span></p>
<?php require __DIR__ . '/areas.php'; ?>
<?php if ( '' !== $d['release'] ) : // DSP-41 ?>
	<p class="areafilter"><span class="muted small"><?php esc_html_e( 'Release:', 'dispatch-theme' ); ?></span> <a href="<?php echo esc_url( url( 'releases', $p['key'] ) . '#release-' . md5( $d['release'] ) ); ?>" aria-current="true"><?php echo esc_html( $d['release'] ); ?></a>
		<a href="<?php echo esc_url( remove_query_arg( 'release' ) ); ?>"><?php esc_html_e( 'every story', 'dispatch-theme' ); ?></a></p>
<?php endif; ?>
<?php $shown = fn( $status ) => column_count( $d['columns'][ $status ] ); ?>
<nav class="statustabs" aria-label="<?php esc_attr_e( 'Show one column', 'dispatch-theme' ); ?>">
	<?php foreach ( array_keys( $d['columns'] ) as $status ) : ?>
		<button type="button" data-status="<?php echo esc_attr( $status ); ?>"><?php echo esc_html( status_label( $status ) ); ?> <b><?php echo esc_html( $shown( $status ) ); ?></b></button>
	<?php endforeach; ?>
</nav>
<div class="columns" data-project="<?php echo esc_attr( $p['key'] ); ?>">
	<?php foreach ( $d['columns'] as $status => $stories ) : ?>
		<section class="column s-<?php echo esc_attr( $status ); ?>" data-status="<?php echo esc_attr( $status ); ?>"<?php echo 'inbox' === $status ? ' id="inbox"' : ''; ?>>
			<h2 class="display"><?php echo esc_html( status_label( $status ) ); ?> <small><?php echo esc_html( $shown( $status ) ); ?></small></h2>
			<?php if ( 'ready' === $status && $stories ) : ?><p class="hint"><?php esc_html_e( 'In the order they come next', 'dispatch-theme' ); ?></p><?php endif; ?>
			<?php $closed = in_array( $status, array( 'done', 'wontdo' ), true ); ?>
			<?php foreach ( $closed ? array_slice( $stories, 0, CLOSED_PAGE ) : $stories as $s ) : ?>
				<?php require __DIR__ . '/card.php'; ?>
			<?php endforeach; ?>
			<?php if ( $closed ) : ?>
				<?php $more = array( 'status' => $status, 'from' => CLOSED_PAGE, 'left' => count( $stories ) - CLOSED_PAGE ); ?>
				<?php require __DIR__ . '/more-button.php'; ?>
			<?php endif; ?>
		</section>
	<?php endforeach; ?>
</div>

<?php endif; ?>

<?php if ( '' === ( $d['release'] ?? '' ) ) : // DSP-195; a board of one release shows only that release ?>
	<?php $e = $d['every']; require __DIR__ . '/every.php'; ?>
<?php endif; ?>

<?php if ( $b['recent_notes'] ) : ?>
	<h2 class="display"><?php esc_html_e( 'Latest notes', 'dispatch-theme' ); ?></h2>
	<ul class="notelist">
		<?php foreach ( array_slice( $b['recent_notes'], 0, 5 ) as $n ) : ?>
			<li><a href="<?php echo esc_url( url( 'notes', $p['key'] ) . '#note-' . $n['id'] ); ?>"><?php echo esc_html( $n['title'] ); ?></a>
				<span class="muted small"><?php echo esc_html( $n['by'] . ', ' . when( $n['at'] ) ); ?></span></li>
		<?php endforeach; ?>
	</ul>
<?php endif; ?>
<a class="fab button" href="#qa-title" aria-label="<?php esc_attr_e( 'Add a story to the Inbox', 'dispatch-theme' ); ?>"><?php esc_html_e( '+ Add', 'dispatch-theme' ); ?></a>
<?php if ( 'all' === $d['mode'] ) : ?><?php require __DIR__ . '/move-dialog.php'; ?><?php endif; ?>
