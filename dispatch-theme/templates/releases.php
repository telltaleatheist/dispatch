<?php
/** A project's releases (DSP-41): each with its stories and notes; the owner or lead edits the notes and ships it. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key     = $d['project']['key'];
$done    = isset( $_GET['release_done'] ) ? sanitize_text_field( wp_unslash( $_GET['release_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$problem = isset( $_GET['release_error'] ) ? sanitize_text_field( wp_unslash( $_GET['release_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><?php esc_html_e( 'Releases', 'dispatch-theme' ); ?></h1>
<?php if ( '' !== $done ) : ?><p class="good"><?php echo esc_html( $done ); ?></p><?php endif; ?>
<?php if ( '' !== $problem ) : ?><p class="bad"><?php echo esc_html( $problem ); ?></p><?php endif; ?>
<?php if ( ! $d['releases'] ) : ?>
	<p class="muted"><?php esc_html_e( 'No releases yet. A finished story goes in one with link(key, release, its name), like 2026-12-02 or v1.4.', 'dispatch-theme' ); ?></p>
<?php endif; ?>
<?php foreach ( $d['releases'] as $r ) : ?>
	<?php $open = array_filter( $r['stories'], fn( $s ) => 'done' !== $s['status'] ); ?>
	<article class="panel release" id="release-<?php echo esc_attr( md5( $r['name'] ) ); ?>">
		<h2><?php echo esc_html( $r['name'] ); ?>
			<?php if ( $r['shipped_at'] ) : ?><span class="tag"><?php /* translators: %s: when it shipped */ echo esc_html( sprintf( __( 'shipped %s', 'dispatch-theme' ), when( $r['shipped_at'] ) ) ); ?></span><?php else : ?><span class="tag"><?php esc_html_e( 'open', 'dispatch-theme' ); ?></span><?php endif; ?></h2>
		<p class="muted small"><?php echo count( $r['stories'] ); ?> <?php echo 1 === count( $r['stories'] ) ? 'story' : 'stories'; ?>
			· <a href="<?php echo esc_url( add_query_arg( 'release', rawurlencode( $r['name'] ), url( 'board', $key ) ) ); ?>"><?php esc_html_e( 'on the board', 'dispatch-theme' ); ?></a>
			<?php if ( $r['shipped_by'] ) : ?> · <?php /* translators: %s: who shipped it */ echo esc_html( sprintf( __( 'shipped by %s', 'dispatch-theme' ), $r['shipped_by'] ) ); ?><?php endif; ?></p>
		<ul>
			<?php foreach ( $r['stories'] as $s ) : ?>
				<li><a href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['key'] ); ?></a> <?php echo esc_html( $s['title'] ); ?>
					<?php if ( 'done' !== $s['status'] ) : ?><span class="flag"><?php /* translators: %s: the story's status, like Active */ echo esc_html( sprintf( __( '%s, not Done', 'dispatch-theme' ), status_label( $s['status'] ) ) ); ?></span><?php endif; ?></li>
			<?php endforeach; ?>
		</ul>
		<h3><?php esc_html_e( 'Notes', 'dispatch-theme' ); ?><?php if ( $r['drafted'] ) : ?> <span class="muted small"><?php esc_html_e( '(drafted from the stories)', 'dispatch-theme' ); ?></span><?php endif; ?></h3>
		<?php if ( $d['can_ship'] ) : ?>
			<form method="post" class="releasenotes">
				<?php wp_nonce_field( "dispatch_release_$key" ); ?>
				<input type="hidden" name="dispatch_form" value="release">
				<input type="hidden" name="name" value="<?php echo esc_attr( $r['name'] ); ?>">
				<textarea name="notes" rows="10"><?php echo esc_textarea( $r['notes'] ); ?></textarea>
				<p class="row">
					<button type="submit" name="do" value="notes" class="button"><?php esc_html_e( 'Save the notes', 'dispatch-theme' ); ?></button>
					<?php if ( ! $r['drafted'] ) : ?><span class="muted small"><?php esc_html_e( 'Empty them and save to draft them from the stories again.', 'dispatch-theme' ); ?></span><?php endif; ?>
					<?php if ( ! $r['shipped_at'] ) : ?>
						<button type="submit" name="do" value="ship" class="button"<?php if ( $open ) : ?> disabled title="<?php esc_attr_e( 'Only Done stories ship', 'dispatch-theme' ); ?>"<?php endif; ?>><?php esc_html_e( 'Mark it shipped', 'dispatch-theme' ); ?></button>
					<?php endif; ?>
				</p>
			</form>
		<?php else : ?>
			<div class="text"><?php echo wp_kses_post( markdown( $r['notes'] ) ); ?></div>
		<?php endif; ?>
	</article>
<?php endforeach; ?>
