<?php
/** A project's releases (DSP-41): each with its stories and notes; the owner or lead edits the notes and ships it. */
namespace DispatchTheme;

$key     = $d['project']['key'];
$done    = isset( $_GET['release_done'] ) ? sanitize_text_field( wp_unslash( $_GET['release_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$problem = isset( $_GET['release_error'] ) ? sanitize_text_field( wp_unslash( $_GET['release_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display">Releases</h1>
<?php if ( '' !== $done ) : ?><p class="good"><?php echo esc_html( $done ); ?></p><?php endif; ?>
<?php if ( '' !== $problem ) : ?><p class="bad"><?php echo esc_html( $problem ); ?></p><?php endif; ?>
<?php if ( ! $d['releases'] ) : ?>
	<p class="muted">No releases yet. A finished story goes in one with link(key, release, its name), like 2026-12-02 or v1.4.</p>
<?php endif; ?>
<?php foreach ( $d['releases'] as $r ) : ?>
	<?php $open = array_filter( $r['stories'], fn( $s ) => 'done' !== $s['status'] ); ?>
	<article class="panel release" id="release-<?php echo esc_attr( md5( $r['name'] ) ); ?>">
		<h2><?php echo esc_html( $r['name'] ); ?>
			<?php if ( $r['shipped_at'] ) : ?><span class="tag">shipped <?php echo esc_html( when( $r['shipped_at'] ) ); ?></span><?php else : ?><span class="tag">open</span><?php endif; ?></h2>
		<p class="muted small"><?php echo count( $r['stories'] ); ?> <?php echo 1 === count( $r['stories'] ) ? 'story' : 'stories'; ?>
			· <a href="<?php echo esc_url( add_query_arg( 'release', rawurlencode( $r['name'] ), url( 'board', $key ) ) ); ?>">on the board</a>
			<?php if ( $r['shipped_by'] ) : ?> · shipped by <?php echo esc_html( $r['shipped_by'] ); ?><?php endif; ?></p>
		<ul>
			<?php foreach ( $r['stories'] as $s ) : ?>
				<li><a href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['key'] ); ?></a> <?php echo esc_html( $s['title'] ); ?>
					<?php if ( 'done' !== $s['status'] ) : ?><span class="flag"><?php echo esc_html( STATUS_LABELS[ $s['status'] ] ?? $s['status'] ); ?>, not Done</span><?php endif; ?></li>
			<?php endforeach; ?>
		</ul>
		<h3>Notes<?php echo $r['drafted'] ? ' <span class="muted small">(drafted from the stories)</span>' : ''; ?></h3>
		<?php if ( $d['can_ship'] ) : ?>
			<form method="post" class="releasenotes">
				<?php wp_nonce_field( "dispatch_release_$key" ); ?>
				<input type="hidden" name="dispatch_form" value="release">
				<input type="hidden" name="name" value="<?php echo esc_attr( $r['name'] ); ?>">
				<textarea name="notes" rows="10"><?php echo esc_textarea( $r['notes'] ); ?></textarea>
				<p class="row">
					<button type="submit" name="do" value="notes" class="button">Save the notes</button>
					<?php if ( ! $r['drafted'] ) : ?><span class="muted small">Empty them and save to draft them from the stories again.</span><?php endif; ?>
					<?php if ( ! $r['shipped_at'] ) : ?>
						<button type="submit" name="do" value="ship" class="button"<?php echo $open ? ' disabled title="Only Done stories ship"' : ''; ?>>Mark it shipped</button>
					<?php endif; ?>
				</p>
			</form>
		<?php else : ?>
			<div class="text"><?php echo markdown( $r['notes'] ); ?></div>
		<?php endif; ?>
	</article>
<?php endforeach; ?>
