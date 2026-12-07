<?php
/**
 * A project's Ideas page (DSP-155): one idea at a time, Yes, Later or No with a note, on a phone or a computer. The
 * place is the server's (Ideas::page), so it is where it was left on any device; the last choice can be undone. With
 * ?list, every idea as a list to read instead, filtered by group and state (DSP-161); the ideas an agent removed are
 * a state of their own there, each with why and, for the owner or lead, Restore (DSP-185).
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key     = $d['project']['key'];
$i       = $d['ideas'];
$idea    = $i['idea'];
$done    = isset( $_GET['idea_done'] ) ? sanitize_text_field( wp_unslash( $_GET['idea_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$problem = isset( $_GET['idea_error'] ) ? sanitize_text_field( wp_unslash( $_GET['idea_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$nonce   = "dispatch_ideas_$key";
$said    = array( 'yes' => __( 'Yes', 'dispatch-theme' ), 'later' => __( 'Later', 'dispatch-theme' ), 'no' => __( 'No', 'dispatch-theme' ), 'new' => __( 'not sorted', 'dispatch-theme' ), 'removed' => __( 'removed', 'dispatch-theme' ) );
$list    = $d['list'] ?? null;
$empty   = __( 'No ideas yet. Ideas get here when an agent adds them with add_ideas: ask one to put in a list of ideas, and they show up here to sort one at a time or read as a list.', 'dispatch-theme' );
$idea_rows = function ( array $list ) use ( $key, $i, $said, $nonce ): void {
	foreach ( $list['list'] as $it ) :
		?>
			<article class="panel ideaitem">
				<div class="ideameta">
					<span class="muted small"><?php /* translators: %d: the idea's number */ printf( esc_html__( 'Idea %d', 'dispatch-theme' ), (int) $it['number'] ); ?></span>
					<?php if ( '' !== $it['group'] ) : ?><span class="tag"><?php echo esc_html( $it['group'] ); ?></span><?php endif; ?>
					<span class="tag state <?php echo esc_attr( $it['state'] ); ?>"><?php echo esc_html( $said[ $it['state'] ] ); ?></span>
					<?php if ( $it['story'] ) : ?><a class="small" href="<?php echo esc_url( url( 'story', $it['story'] ) ); ?>"><?php echo esc_html( $it['story'] ); ?></a><?php endif; ?>
				</div>
				<h2><?php echo esc_html( $it['title'] ); ?></h2>
				<?php if ( '' !== $it['body'] ) : ?><div class="text"><?php echo esc_html( $it['body'] ); ?></div><?php endif; ?>
				<?php if ( '' !== $it['source'] ) : ?><p class="muted small"><?php /* translators: %s: where the idea came from */ echo esc_html( sprintf( __( 'From: %s', 'dispatch-theme' ), $it['source'] ) ); ?></p><?php endif; ?>
				<?php if ( 'removed' === $it['state'] ) : ?>
					<p class="small"><?php /* translators: 1: the agent that removed it, 2: why */ echo esc_html( sprintf( __( 'Removed by %1$s: %2$s', 'dispatch-theme' ), $it['decided_by']['agent'] ?? '', (string) $it['note'] ) ); ?></p>
					<?php if ( $i['can_sort'] ) : ?>
						<form method="post" class="restore">
							<?php wp_nonce_field( $nonce ); ?>
							<input type="hidden" name="dispatch_form" value="idea_restore">
							<input type="hidden" name="number" value="<?php echo (int) $it['number']; ?>">
							<button type="submit" class="button small"><?php esc_html_e( 'Restore', 'dispatch-theme' ); ?></button>
						</form>
					<?php endif; ?>
				<?php elseif ( $it['note'] ) : ?><p class="small"><?php /* translators: %s: the note */ echo esc_html( sprintf( __( 'Note: %s', 'dispatch-theme' ), $it['note'] ) ); ?></p><?php endif; ?>
			</article>
		<?php
	endforeach;
	$next = $list['offset'] + count( $list['list'] );
	$left = $list['total'] - $next;
	if ( $list['total'] > 0 ) :
		?>
		<div class="more" data-ideas-more>
			<span class="muted"><?php
				/* translators: 1: how many are shown, 2: how many there are */
				echo esc_html( sprintf( __( 'Showing %1$s of %2$s', 'dispatch-theme' ), number_format_i18n( $next ), number_format_i18n( $list['total'] ) ) );
			?></span>
			<?php if ( $left > 0 ) : ?>
				<a class="button quiet" href="<?php echo esc_url( add_query_arg( array_filter( array( 'list' => 1, 'group' => $list['group'], 'state' => $list['state'], 'from' => $next ), fn( $v ) => '' !== $v ), url( 'ideas', $key ) ) ); ?>"><?php
					/* translators: %d: how many more it loads */
					printf( esc_html__( 'Load %d more', 'dispatch-theme' ), (int) min( IDEAS_PAGE, $left ) );
				?></a>
			<?php endif; ?>
		</div>
		<?php
	endif;
};
if ( ! empty( $idea_rows_only ) ) { // "Load more": only the next ideas and the next button
	$idea_rows( $list );
	return;
}
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<?php if ( $list ) : ?>
<div class="ideas idealist">
	<h1 class="display"><?php esc_html_e( 'Ideas', 'dispatch-theme' ); ?> <small><?php
		$filtered = '' !== $list['group'] || '' !== $list['state'];
		/* translators: 1: how many ideas match the group and state chosen, 2: how many there are */
		$count_line = $filtered ? sprintf( __( '%1$s match · %2$s in all', 'dispatch-theme' ), number_format_i18n( $list['total'] ), number_format_i18n( $list['ideas'] ) )
			/* translators: %s: how many ideas there are */
			: sprintf( __( '%s in all', 'dispatch-theme' ), number_format_i18n( $list['ideas'] ) );
		echo esc_html( $count_line );
	?></small></h1>
	<p class="small"><a href="<?php echo esc_url( url( 'ideas', $key ) ); ?>"><?php esc_html_e( 'Sort one at a time', 'dispatch-theme' ); ?></a> · <b><?php esc_html_e( 'All as a list', 'dispatch-theme' ); ?></b></p>
	<?php if ( $list['ideas'] ) : ?>
		<form method="get" class="ideafilter">
			<input type="hidden" name="list" value="1">
			<label><?php esc_html_e( 'Group', 'dispatch-theme' ); ?>
				<select name="group" data-submit>
					<option value=""><?php esc_html_e( 'All groups', 'dispatch-theme' ); ?></option>
					<?php foreach ( $list['groups'] as $g ) : ?>
						<?php $v = '' === $g['name'] ? \Dispatch\Service\Ideas::NO_GROUP : $g['name']; ?>
						<option value="<?php echo esc_attr( $v ); ?>"<?php selected( $v, $list['group'] ); ?>><?php echo esc_html( ( '' === $g['name'] ? __( 'No group', 'dispatch-theme' ) : $g['name'] ) . ' (' . number_format_i18n( $g['total'] ) . ')' ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label><?php esc_html_e( 'State', 'dispatch-theme' ); ?>
				<select name="state" data-submit>
					<option value=""><?php esc_html_e( 'Any state', 'dispatch-theme' ); ?></option>
					<?php foreach ( array( 'new', 'later', 'yes', 'no' ) as $st ) : ?>
						<option value="<?php echo esc_attr( $st ); ?>"<?php selected( $st, $list['state'] ); ?>><?php echo esc_html( ucfirst( $said[ $st ] ) . ' (' . number_format_i18n( $list['by_state'][ $st ] ) . ')' ); ?></option>
					<?php endforeach; ?>
					<?php if ( ! empty( $list['removed_count'] ) ) : ?>
						<option value="removed"<?php selected( 'removed', $list['state'] ); ?>><?php /* translators: %s: how many ideas were removed */ echo esc_html( sprintf( __( 'Removed (%s)', 'dispatch-theme' ), number_format_i18n( $list['removed_count'] ) ) ); ?></option>
					<?php endif; ?>
				</select>
			</label>
			<noscript><button type="submit" class="button small"><?php esc_html_e( 'Show', 'dispatch-theme' ); ?></button></noscript>
		</form>
		<?php if ( ! $list['list'] ) : ?><p class="muted"><?php esc_html_e( 'No ideas match.', 'dispatch-theme' ); ?></p><?php endif; ?>
		<div class="idearows"><?php $idea_rows( $list ); ?></div>
	<?php else : ?>
		<p class="muted"><?php echo esc_html( $empty ); ?></p>
	<?php endif; ?>
</div>
<?php return; endif; ?>
<div class="ideas">
	<h1 class="display"><?php esc_html_e( 'Ideas', 'dispatch-theme' ); ?> <small><?php
		/* translators: 1: how many ideas are left, 2: a group's name, 3: how many there are */
		$left_line = '' !== $i['group'] ? sprintf( __( '%1$s left in %2$s · %3$s in all', 'dispatch-theme' ), number_format_i18n( $i['left'] ), $i['group'], number_format_i18n( $i['ideas'] ) )
			/* translators: 1: how many ideas are left, 2: how many there are */
			: sprintf( __( '%1$s left · %2$s in all', 'dispatch-theme' ), number_format_i18n( $i['left'] ), number_format_i18n( $i['ideas'] ) );
		echo esc_html( $left_line );
	?></small></h1>
	<p class="small"><b><?php esc_html_e( 'Sort one at a time', 'dispatch-theme' ); ?></b> · <a href="<?php echo esc_url( add_query_arg( 'list', 1, url( 'ideas', $key ) ) ); ?>"><?php esc_html_e( 'All as a list', 'dispatch-theme' ); ?></a></p>
	<?php if ( '' !== $done ) : ?><p class="ok" role="status"><?php echo esc_html( $done ); ?></p><?php endif; ?>
	<?php if ( '' !== $problem ) : ?><p class="bad" role="alert"><?php echo esc_html( $problem ); ?></p><?php endif; ?>

	<?php if ( count( $i['groups'] ) > 1 ) : ?>
		<form method="post" class="ideagroup">
			<?php wp_nonce_field( $nonce ); ?>
			<input type="hidden" name="dispatch_form" value="idea_group">
			<label><?php esc_html_e( 'Group', 'dispatch-theme' ); ?>
				<select name="group" data-submit>
					<option value=""><?php /* translators: %s: how many ideas are left in all groups */ echo esc_html( sprintf( __( 'All groups (%s left)', 'dispatch-theme' ), number_format_i18n( array_sum( array_column( $i['groups'], 'left' ) ) ) ) ); ?></option>
					<?php foreach ( $i['groups'] as $g ) : ?>
						<option value="<?php echo esc_attr( $g['name'] ); ?>"<?php selected( $g['name'], $i['group'] ); ?>><?php /* translators: 1: a group's name, 2: how many are left in it */ echo esc_html( sprintf( __( '%1$s (%2$s left)', 'dispatch-theme' ), '' === $g['name'] ? __( 'No group', 'dispatch-theme' ) : $g['name'], number_format_i18n( $g['left'] ) ) ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<noscript><button type="submit" class="button small"><?php esc_html_e( 'Show', 'dispatch-theme' ); ?></button></noscript>
		</form>
	<?php endif; ?>

	<?php if ( $idea ) : ?>
		<article class="panel idea">
			<div class="ideameta">
				<span class="muted small"><?php /* translators: %d: the idea's number */ printf( esc_html__( 'Idea %d', 'dispatch-theme' ), (int) $idea['number'] ); ?></span>
				<?php if ( '' !== $idea['group'] ) : ?><span class="tag"><?php echo esc_html( $idea['group'] ); ?></span><?php endif; ?>
				<?php if ( 'later' === $idea['state'] ) : ?><span class="tag later"><?php esc_html_e( 'put off before', 'dispatch-theme' ); ?></span><?php endif; ?>
			</div>
			<h2><?php echo esc_html( $idea['title'] ); ?></h2>
			<?php if ( '' !== $idea['body'] ) : ?><div class="text"><?php echo esc_html( $idea['body'] ); ?></div><?php endif; ?>
			<?php if ( '' !== $idea['source'] ) : ?><p class="muted small"><?php /* translators: %s: where the idea came from */ echo esc_html( sprintf( __( 'From: %s', 'dispatch-theme' ), $idea['source'] ) ); ?></p><?php endif; ?>
			<?php if ( $idea['note'] ) : ?><p class="muted small"><?php /* translators: %s: the earlier note */ echo esc_html( sprintf( __( 'Note from before: %s', 'dispatch-theme' ), $idea['note'] ) ); ?></p><?php endif; ?>
			<?php if ( $i['can_sort'] ) : ?>
				<form method="post" class="choose">
					<?php wp_nonce_field( $nonce ); ?>
					<input type="hidden" name="dispatch_form" value="idea">
					<input type="hidden" name="number" value="<?php echo (int) $idea['number']; ?>">
					<label><?php esc_html_e( 'Note', 'dispatch-theme' ); ?> <span class="muted"><?php esc_html_e( '(optional; a Yes keeps it word for word)', 'dispatch-theme' ); ?></span>
						<textarea name="note" rows="3"><?php echo esc_textarea( (string) $idea['note'] ); ?></textarea>
					</label>
					<div class="choices">
						<button type="submit" name="choice" value="yes" class="button yes"><?php esc_html_e( 'Yes', 'dispatch-theme' ); ?></button>
						<button type="submit" name="choice" value="later" class="button later"><?php esc_html_e( 'Later', 'dispatch-theme' ); ?></button>
						<button type="submit" name="choice" value="no" class="button no"><?php esc_html_e( 'No', 'dispatch-theme' ); ?></button>
					</div>
				</form>
			<?php else : ?>
				<p class="muted small"><?php /* translators: %s: the project's key */ printf( esc_html__( 'Only the person who made %s (or the owner) sorts its ideas.', 'dispatch-theme' ), esc_html( $key ) ); ?></p>
			<?php endif; ?>
		</article>
	<?php elseif ( $i['ideas'] ) : ?>
		<div class="panel idea">
			<h2><?php /* translators: %s: a group's name */ echo esc_html( '' !== $i['group'] ? sprintf( __( 'All sorted in %s', 'dispatch-theme' ), $i['group'] ) : __( 'All sorted', 'dispatch-theme' ) ); ?></h2>
			<p class="muted"><?php /* translators: 1: how many got yes, 2: how many got no */ echo esc_html( sprintf( __( '%1$s yes, %2$s no.', 'dispatch-theme' ), number_format_i18n( $i['by_state']['yes'] ), number_format_i18n( $i['by_state']['no'] ) ) ); ?></p>
		</div>
	<?php else : ?>
		<p class="muted"><?php echo esc_html( $empty ); ?></p>
	<?php endif; ?>

	<?php if ( $i['last'] && $i['can_sort'] ) : ?>
		<form method="post" class="undo">
			<?php wp_nonce_field( $nonce ); ?>
			<input type="hidden" name="dispatch_form" value="idea_undo">
			<button type="submit" class="button small"><?php esc_html_e( 'Undo', 'dispatch-theme' ); ?></button>
			<span class="muted small"><?php /* translators: 1: the choice, like Yes, 2: the idea's title */ echo esc_html( sprintf( __( '%1$s on "%2$s"', 'dispatch-theme' ), $said[ $i['last']['state'] ], $i['last']['title'] ) ); ?></span>
		</form>
	<?php endif; ?>
	<p class="muted small ideacounts"><?php /* translators: 1: new ideas, 2: later, 3: yes, 4: no */ echo esc_html( sprintf( __( 'New %1$s · Later %2$s · Yes %3$s · No %4$s', 'dispatch-theme' ), number_format_i18n( $i['by_state']['new'] ), number_format_i18n( $i['by_state']['later'] ), number_format_i18n( $i['by_state']['yes'] ), number_format_i18n( $i['by_state']['no'] ) ) ); ?></p>
</div>
