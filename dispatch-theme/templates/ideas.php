<?php
/**
 * A project's Ideas page (DSP-155): one idea at a time, Yes, Later or No with a note, on a phone or a computer. The
 * place is the server's (Ideas::page), so it is where it was left on any device; the last choice can be undone. With
 * ?list, every idea as a list to read instead, filtered by group and state (DSP-161); the ideas an agent removed are
 * a state of their own there, each with why and, for the owner or lead, Restore (DSP-185).
 */
namespace DispatchTheme;

$key     = $d['project']['key'];
$i       = $d['ideas'];
$idea    = $i['idea'];
$done    = isset( $_GET['idea_done'] ) ? sanitize_text_field( wp_unslash( $_GET['idea_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$problem = isset( $_GET['idea_error'] ) ? sanitize_text_field( wp_unslash( $_GET['idea_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$nonce   = "dispatch_ideas_$key";
$said    = array( 'yes' => 'Yes', 'later' => 'Later', 'no' => 'No', 'new' => 'not sorted', 'removed' => 'removed' );
$list    = $d['list'] ?? null;
$empty   = 'No ideas yet. Ideas get here when an agent adds them with add_ideas: ask one to put in a list of ideas, and they show up here to sort one at a time or read as a list.';
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<?php if ( $list ) : ?>
<div class="ideas idealist">
	<h1 class="display">Ideas <small><?php echo esc_html( number_format( count( $list['list'] ) ) . ' shown · ' . number_format( $list['ideas'] ) . ' in all' ); ?></small></h1>
	<p class="small"><a href="<?php echo esc_url( url( 'ideas', $key ) ); ?>">Sort one at a time</a> · <b>All as a list</b></p>
	<?php if ( $list['ideas'] ) : ?>
		<form method="get" class="ideafilter">
			<input type="hidden" name="list" value="1">
			<label>Group
				<select name="group" data-submit>
					<option value="">All groups</option>
					<?php foreach ( $list['groups'] as $g ) : ?>
						<?php $v = '' === $g['name'] ? \Dispatch\Service\Ideas::NO_GROUP : $g['name']; ?>
						<option value="<?php echo esc_attr( $v ); ?>"<?php selected( $v, $list['group'] ); ?>><?php echo esc_html( ( '' === $g['name'] ? 'No group' : $g['name'] ) . ' (' . number_format( $g['total'] ) . ')' ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<label>State
				<select name="state" data-submit>
					<option value="">Any state</option>
					<?php foreach ( array( 'new', 'later', 'yes', 'no' ) as $st ) : ?>
						<option value="<?php echo esc_attr( $st ); ?>"<?php selected( $st, $list['state'] ); ?>><?php echo esc_html( ucfirst( $said[ $st ] ) . ' (' . number_format( $list['by_state'][ $st ] ) . ')' ); ?></option>
					<?php endforeach; ?>
					<?php if ( ! empty( $list['removed_count'] ) ) : ?>
						<option value="removed"<?php selected( 'removed', $list['state'] ); ?>><?php echo esc_html( 'Removed (' . number_format( $list['removed_count'] ) . ')' ); ?></option>
					<?php endif; ?>
				</select>
			</label>
			<noscript><button type="submit" class="button small">Show</button></noscript>
		</form>
		<?php if ( ! $list['list'] ) : ?><p class="muted">No ideas match.</p><?php endif; ?>
		<?php foreach ( $list['list'] as $it ) : ?>
			<article class="panel ideaitem">
				<div class="ideameta">
					<span class="muted small">Idea <?php echo (int) $it['number']; ?></span>
					<?php if ( '' !== $it['group'] ) : ?><span class="tag"><?php echo esc_html( $it['group'] ); ?></span><?php endif; ?>
					<span class="tag state <?php echo esc_attr( $it['state'] ); ?>"><?php echo esc_html( $said[ $it['state'] ] ); ?></span>
					<?php if ( $it['story'] ) : ?><a class="small" href="<?php echo esc_url( url( 'story', $it['story'] ) ); ?>"><?php echo esc_html( $it['story'] ); ?></a><?php endif; ?>
				</div>
				<h2><?php echo esc_html( $it['title'] ); ?></h2>
				<?php if ( '' !== $it['body'] ) : ?><div class="text"><?php echo esc_html( $it['body'] ); ?></div><?php endif; ?>
				<?php if ( '' !== $it['source'] ) : ?><p class="muted small">From: <?php echo esc_html( $it['source'] ); ?></p><?php endif; ?>
				<?php if ( 'removed' === $it['state'] ) : ?>
					<p class="small">Removed by <?php echo esc_html( $it['decided_by']['agent'] ?? '' ); ?>: <?php echo esc_html( (string) $it['note'] ); ?></p>
					<?php if ( $i['can_sort'] ) : ?>
						<form method="post" class="restore">
							<?php wp_nonce_field( $nonce ); ?>
							<input type="hidden" name="dispatch_form" value="idea_restore">
							<input type="hidden" name="number" value="<?php echo (int) $it['number']; ?>">
							<button type="submit" class="button small">Restore</button>
						</form>
					<?php endif; ?>
				<?php elseif ( $it['note'] ) : ?><p class="small">Note: <?php echo esc_html( $it['note'] ); ?></p><?php endif; ?>
			</article>
		<?php endforeach; ?>
	<?php else : ?>
		<p class="muted"><?php echo esc_html( $empty ); ?></p>
	<?php endif; ?>
</div>
<?php return; endif; ?>
<div class="ideas">
	<h1 class="display">Ideas <small><?php echo esc_html( number_format( $i['left'] ) . ' left' . ( '' !== $i['group'] ? ' in ' . $i['group'] : '' ) . ' · ' . number_format( $i['ideas'] ) . ' in all' ); ?></small></h1>
	<p class="small"><b>Sort one at a time</b> · <a href="<?php echo esc_url( add_query_arg( 'list', 1, url( 'ideas', $key ) ) ); ?>">All as a list</a></p>
	<?php if ( '' !== $done ) : ?><p class="ok" role="status"><?php echo esc_html( $done ); ?></p><?php endif; ?>
	<?php if ( '' !== $problem ) : ?><p class="bad" role="alert"><?php echo esc_html( $problem ); ?></p><?php endif; ?>

	<?php if ( count( $i['groups'] ) > 1 ) : ?>
		<form method="post" class="ideagroup">
			<?php wp_nonce_field( $nonce ); ?>
			<input type="hidden" name="dispatch_form" value="idea_group">
			<label>Group
				<select name="group" data-submit>
					<option value="">All groups (<?php echo esc_html( number_format( array_sum( array_column( $i['groups'], 'left' ) ) ) ); ?> left)</option>
					<?php foreach ( $i['groups'] as $g ) : ?>
						<option value="<?php echo esc_attr( $g['name'] ); ?>"<?php selected( $g['name'], $i['group'] ); ?>><?php echo esc_html( ( '' === $g['name'] ? 'No group' : $g['name'] ) . ' (' . number_format( $g['left'] ) . ' left)' ); ?></option>
					<?php endforeach; ?>
				</select>
			</label>
			<noscript><button type="submit" class="button small">Show</button></noscript>
		</form>
	<?php endif; ?>

	<?php if ( $idea ) : ?>
		<article class="panel idea">
			<div class="ideameta">
				<span class="muted small">Idea <?php echo (int) $idea['number']; ?></span>
				<?php if ( '' !== $idea['group'] ) : ?><span class="tag"><?php echo esc_html( $idea['group'] ); ?></span><?php endif; ?>
				<?php if ( 'later' === $idea['state'] ) : ?><span class="tag later">put off before</span><?php endif; ?>
			</div>
			<h2><?php echo esc_html( $idea['title'] ); ?></h2>
			<?php if ( '' !== $idea['body'] ) : ?><div class="text"><?php echo esc_html( $idea['body'] ); ?></div><?php endif; ?>
			<?php if ( '' !== $idea['source'] ) : ?><p class="muted small">From: <?php echo esc_html( $idea['source'] ); ?></p><?php endif; ?>
			<?php if ( $idea['note'] ) : ?><p class="muted small">Note from before: <?php echo esc_html( $idea['note'] ); ?></p><?php endif; ?>
			<?php if ( $i['can_sort'] ) : ?>
				<form method="post" class="choose">
					<?php wp_nonce_field( $nonce ); ?>
					<input type="hidden" name="dispatch_form" value="idea">
					<input type="hidden" name="number" value="<?php echo (int) $idea['number']; ?>">
					<label>Note <span class="muted">(optional; a Yes keeps it word for word)</span>
						<textarea name="note" rows="3"><?php echo esc_textarea( (string) $idea['note'] ); ?></textarea>
					</label>
					<div class="choices">
						<button type="submit" name="choice" value="yes" class="button yes">Yes</button>
						<button type="submit" name="choice" value="later" class="button later">Later</button>
						<button type="submit" name="choice" value="no" class="button no">No</button>
					</div>
				</form>
			<?php else : ?>
				<p class="muted small">Only the person who made <?php echo esc_html( $key ); ?> (or the owner) sorts its ideas.</p>
			<?php endif; ?>
		</article>
	<?php elseif ( $i['ideas'] ) : ?>
		<div class="panel idea">
			<h2>All sorted<?php echo '' !== $i['group'] ? esc_html( ' in ' . $i['group'] ) : ''; ?></h2>
			<p class="muted"><?php echo esc_html( sprintf( '%s yes, %s no.', number_format( $i['by_state']['yes'] ), number_format( $i['by_state']['no'] ) ) ); ?></p>
		</div>
	<?php else : ?>
		<p class="muted"><?php echo esc_html( $empty ); ?></p>
	<?php endif; ?>

	<?php if ( $i['last'] && $i['can_sort'] ) : ?>
		<form method="post" class="undo">
			<?php wp_nonce_field( $nonce ); ?>
			<input type="hidden" name="dispatch_form" value="idea_undo">
			<button type="submit" class="button small">Undo</button>
			<span class="muted small"><?php echo esc_html( $said[ $i['last']['state'] ] . ' on "' . $i['last']['title'] . '"' ); ?></span>
		</form>
	<?php endif; ?>
	<p class="muted small ideacounts"><?php echo esc_html( sprintf( 'New %s · Later %s · Yes %s · No %s', number_format( $i['by_state']['new'] ), number_format( $i['by_state']['later'] ), number_format( $i['by_state']['yes'] ), number_format( $i['by_state']['no'] ) ) ); ?></p>
</div>
