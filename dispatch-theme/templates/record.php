<?php
/**
 * One record's page (DSP-252): its photos (thumbnails that open full size, swiped through on a phone) and other files,
 * photos added several at once from a phone's camera or files; its fields, edited in place; its status; what sits under
 * it, with their photos and fields; its links; and its notes, with a box to add one. A friend's is read only.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key    = $d['project']['key'];
$r      = $d['record'];
$vals   = (array) $r['fields'];
$photos = array_values( array_filter( $r['files'], fn( $f ) => isset( $f['thumb'] ) ) );
$others = array_values( array_filter( $r['files'], fn( $f ) => ! isset( $f['thumb'] ) ) );
$ro     = $d['read_only'];
$ref    = fn( string $id ) => '<a href="' . esc_url( url( 'record', $key, $id ) ) . '">' . esc_html( $id ) . '</a>';
$fixed  = array( 'project' => $key, 'id' => $r['id'] );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a> · <a href="<?php echo esc_url( url( 'records', $key ) ); ?>"><?php echo esc_html( $d['plural'] ); ?></a><?php if ( $r['parent'] ) : ?> · <?php echo wp_kses( $ref( $r['parent'] ), INLINE ); ?> <?php echo esc_html( (string) $d['parent'] ); ?><?php endif; ?></p>
<article class="record" data-project="<?php echo esc_attr( $key ); ?>" data-record="<?php echo esc_attr( $r['id'] ); ?>">
	<h1 class="display"><span class="muted"><?php echo esc_html( $r['id'] ); ?></span> <?php echo esc_html( $r['title'] ); ?></h1>
	<p class="muted small">
		<?php if ( $ro ) : ?><span class="pill"><?php echo esc_html( $r['status'] ); ?></span><?php else : ?>
			<label class="statuspick"><span class="screen-reader-text"><?php esc_html_e( 'Status', 'dispatch-theme' ); ?></span>
				<select data-autosave="status"><?php foreach ( $d['statuses'] as $st ) : ?><option<?php selected( $st, $r['status'] ); ?>><?php echo esc_html( $st ); ?></option><?php endforeach; ?></select>
			</label>
		<?php endif; ?>
		<?php if ( $r['epic'] ) : ?> · <a href="<?php echo esc_url( url( 'epic', $key, (string) (int) substr( (string) strrchr( $r['epic'], '-' ), 1 ) ) ); ?>"><?php echo esc_html( $r['epic'] . ' ' . $r['epic_title'] ); ?></a><?php endif; ?>
		<?php if ( $r['links'] ) : ?> · <?php /* translators: %s: records, like R4, R5 */ echo wp_kses( sprintf( __( 'Linked to %s', 'dispatch-theme' ), implode( ', ', array_map( $ref, $r['links'] ) ) ), INLINE ); ?><?php endif; ?>
		· <?php /* translators: 1: who added it, 2: when */ echo esc_html( sprintf( __( 'Added by %1$s, %2$s', 'dispatch-theme' ), $r['by'], when( $r['created_at'] ) ) ); ?>
	</p>
	<p class="error bad statuserror" hidden></p>

	<section class="gallery" aria-labelledby="ph-h">
		<h2 class="display" id="ph-h"><?php esc_html_e( 'Photos', 'dispatch-theme' ); ?> <small><?php echo (int) count( $photos ); ?></small></h2>
		<?php if ( $photos ) : ?>
			<ul class="thumbs">
				<?php foreach ( $photos as $i => $p ) : ?>
					<li><a href="<?php echo esc_url( $p['url'] ); ?>" data-full="<?php echo esc_url( $p['url'] ); ?>" data-i="<?php echo (int) $i; ?>" title="<?php echo esc_attr( $p['name'] ); ?>"><img src="<?php echo esc_url( $p['thumb'] ); ?>" alt="<?php echo esc_attr( $p['name'] ); ?>" loading="lazy"></a></li>
				<?php endforeach; ?>
			</ul>
		<?php elseif ( $ro ) : ?>
			<p class="muted"><?php esc_html_e( 'No photos.', 'dispatch-theme' ); ?></p>
		<?php endif; ?>
		<?php if ( ! $ro ) : ?>
			<div class="uploader" data-rest="<?php echo esc_url( rest_url( 'dispatch/v1/attachments' ) ); ?>">
				<label class="button"><?php esc_html_e( 'Add photos', 'dispatch-theme' ); ?> <input type="file" accept="image/*" multiple hidden></label>
				<label class="button ghost"><?php esc_html_e( 'Take a photo', 'dispatch-theme' ); ?> <input type="file" accept="image/*" capture="environment" hidden></label>
				<label class="button ghost"><?php esc_html_e( 'Add files', 'dispatch-theme' ); ?> <input type="file" multiple hidden></label>
				<span class="progress muted" aria-live="polite"></span>
				<p class="error bad" hidden></p>
			</div>
		<?php endif; ?>
		<?php if ( $others ) : ?>
			<ul class="files">
				<?php foreach ( $others as $f ) : ?>
					<li><a href="<?php echo esc_url( $f['url'] ); ?>"><?php echo esc_html( $f['name'] ); ?></a> <span class="muted small"><?php echo esc_html( $f['size'] . ' · ' . when( $f['at'] ) ); ?></span></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>
	</section>

	<section class="recordfields" aria-labelledby="f-h">
		<h2 class="display" id="f-h"><?php esc_html_e( 'Fields', 'dispatch-theme' ); ?></h2>
		<?php if ( ! $d['fields'] ) : ?>
			<p class="muted"><?php esc_html_e( 'This project has no fields yet: its owner sets them up on the list page.', 'dispatch-theme' ); ?></p>
		<?php elseif ( $ro ) : ?>
			<dl class="fieldlist">
				<?php foreach ( $d['fields'] as $f ) : ?>
					<?php if ( isset( $vals[ $f['slug'] ] ) ) : ?><dt><?php echo esc_html( $f['label'] ); ?></dt><dd><?php echo wp_kses_post( 'link' === $f['type'] ? implode( '<br>', array_map( fn( $l ) => '<a href="' . esc_url( $l ) . '" rel="noopener noreferrer">' . esc_html( $l ) . '</a>', explode( "\n", $vals[ $f['slug'] ] ) ) ) : nl2br( esc_html( $vals[ $f['slug'] ] ) ) ); ?></dd><?php endif; ?>
				<?php endforeach; ?>
			</dl>
		<?php else : ?>
			<form data-tool="record" data-fixed="<?php echo esc_attr( wp_json_encode( $fixed ) ); ?>" class="fieldform">
				<div class="fieldgrid">
					<?php foreach ( $d['fields'] as $f ) : ?>
						<?php $v = (string) ( $vals[ $f['slug'] ] ?? '' ); $n = 'fields[' . $f['slug'] . ']'; ?>
						<label class="<?php echo in_array( $f['type'], array( 'longtext', 'link' ), true ) ? 'span' : ''; ?>"><span><?php echo esc_html( $f['label'] ); ?></span>
							<?php if ( 'choice' === $f['type'] ) : ?>
								<select name="<?php echo esc_attr( $n ); ?>" data-blank><option value=""></option><?php foreach ( $f['choices'] as $c ) : ?><option<?php selected( $c, $v ); ?>><?php echo esc_html( $c ); ?></option><?php endforeach; ?></select>
							<?php elseif ( 'yesno' === $f['type'] ) : ?>
								<select name="<?php echo esc_attr( $n ); ?>" data-blank><option value=""></option><option<?php selected( 'Yes', $v ); ?>><?php esc_html_e( 'Yes', 'dispatch-theme' ); ?></option><option<?php selected( 'No', $v ); ?>><?php esc_html_e( 'No', 'dispatch-theme' ); ?></option></select>
							<?php elseif ( 'longtext' === $f['type'] || 'link' === $f['type'] ) : ?>
								<textarea name="<?php echo esc_attr( $n ); ?>" data-blank rows="<?php echo (int) max( 2, min( 8, substr_count( $v, "\n" ) + 2 ) ); ?>"<?php echo 'link' === $f['type'] ? ' placeholder="' . esc_attr__( 'https://..., one a line', 'dispatch-theme' ) . '"' : ''; ?>><?php echo esc_textarea( $v ); ?></textarea>
							<?php elseif ( 'text' === $f['type'] && str_contains( $v, "\n" ) ) : ?>
								<textarea name="<?php echo esc_attr( $n ); ?>" data-blank rows="<?php echo (int) min( 6, substr_count( $v, "\n" ) + 1 ); ?>"><?php echo esc_textarea( $v ); ?></textarea>
							<?php else : ?>
								<input name="<?php echo esc_attr( $n ); ?>" data-blank value="<?php echo esc_attr( $v ); ?>"<?php echo 'number' === $f['type'] ? ' inputmode="decimal"' : ( 'date' === $f['type'] ? ' placeholder="2026-12-21"' : '' ); ?>>
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
				</div>
				<p class="error bad" hidden></p>
				<button type="submit" class="button"><?php esc_html_e( 'Save fields', 'dispatch-theme' ); ?></button>
			</form>
		<?php endif; ?>
	</section>

	<?php if ( $r['under_it'] || ! $ro ) : ?>
		<section class="underit" aria-labelledby="u-h">
			<h2 class="display" id="u-h"><?php esc_html_e( 'Under it', 'dispatch-theme' ); ?> <small><?php echo (int) count( $r['under_it'] ); ?></small></h2>
			<?php if ( $r['under_it'] ) : ?>
				<ul class="kids">
					<?php foreach ( $r['under_it'] as $k ) : ?>
						<li class="panel">
							<?php if ( $k['photos'] ) : ?><span class="kidthumbs"><?php foreach ( $k['photos'] as $p ) : ?><img src="<?php echo esc_url( $p['thumb'] ); ?>" alt="" loading="lazy"><?php endforeach; ?></span><?php endif; ?>
							<a href="<?php echo esc_url( url( 'record', $key, $k['id'] ) ); ?>"><span class="muted"><?php echo esc_html( $k['id'] ); ?></span> <?php echo esc_html( $k['title'] ); ?></a> <span class="pill"><?php echo esc_html( $k['status'] ); ?></span>
							<?php $kf = array_slice( array_filter( array_map( fn( $f ) => isset( ( (array) $k['fields'] )[ $f['slug'] ] ) && 'longtext' !== $f['type'] ? $f['label'] . ': ' . ( (array) $k['fields'] )[ $f['slug'] ] : null, $d['fields'] ) ), 0, 4 ); ?>
							<?php if ( $kf ) : ?><p class="small muted"><?php echo esc_html( implode( ' · ', array_map( fn( $s ) => mb_strlen( $s ) > 60 ? mb_substr( $s, 0, 59 ) . '…' : $s, $kf ) ) ); ?></p><?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( ! $ro ) : ?>
				<details class="adder">
					<summary class="small"><?php esc_html_e( 'Add one under it', 'dispatch-theme' ); ?></summary>
					<form data-tool="record" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'parent' => $r['id'] ) ) ); ?>" data-then="<?php echo esc_attr( home_url( "/p/$key/records/{id}/" ) ); ?>">
						<label><?php esc_html_e( 'Title', 'dispatch-theme' ); ?> <input name="title" required maxlength="200" placeholder="<?php esc_attr_e( 'Vol. II', 'dispatch-theme' ); ?>"></label>
						<p class="error bad" hidden></p>
						<button type="submit" class="button small"><?php esc_html_e( 'Add', 'dispatch-theme' ); ?></button>
					</form>
				</details>
			<?php endif; ?>
		</section>
	<?php endif; ?>

	<section class="recordnotes" aria-labelledby="n-h">
		<h2 class="display" id="n-h"><?php esc_html_e( 'Notes', 'dispatch-theme' ); ?> <small><?php echo (int) $r['entries']; ?></small></h2>
		<?php if ( '' !== $r['notes'] ) : ?>
			<?php foreach ( preg_split( '/\n\n(?=\*\*)/', $r['notes'] ) as $entry ) : ?>
				<?php $head = preg_match( '/^\*\*(.+?):\*\*\s*(.*)$/s', $entry, $m ) ? $m : array( '', '', $entry ); ?>
				<div class="entry"><?php if ( '' !== $head[1] ) : ?><p class="who"><?php echo esc_html( $head[1] ); ?></p><?php endif; ?><div class="text"><?php echo wp_kses_post( text( $head[2] ) ); ?></div></div>
			<?php endforeach; ?>
		<?php endif; ?>
		<?php if ( ! $ro ) : ?>
			<form data-tool="record" data-fixed="<?php echo esc_attr( wp_json_encode( $fixed ) ); ?>">
				<label><?php esc_html_e( 'Add a note', 'dispatch-theme' ); ?> <textarea name="note" rows="3" placeholder="<?php esc_attr_e( 'What was found; it is added, dated, below the rest', 'dispatch-theme' ); ?>"></textarea></label>
				<details class="small"><summary><?php esc_html_e( 'Rename, move or link', 'dispatch-theme' ); ?></summary>
					<div class="row">
						<label class="grow"><?php esc_html_e( 'Title', 'dispatch-theme' ); ?> <input name="title" maxlength="200" placeholder="<?php echo esc_attr( $r['title'] ); ?>"></label>
						<label><?php esc_html_e( 'Move under', 'dispatch-theme' ); ?> <input name="parent" placeholder="<?php esc_attr_e( 'R3, or 0 for none', 'dispatch-theme' ); ?>" style="width:12em"></label>
						<label><?php esc_html_e( 'Link to', 'dispatch-theme' ); ?> <input name="link" data-list placeholder="<?php esc_attr_e( 'R4, R7; -R4 unlinks', 'dispatch-theme' ); ?>" style="width:12em"></label>
					</div>
				</details>
				<p class="error bad" hidden></p>
				<button type="submit" class="button small"><?php esc_html_e( 'Save', 'dispatch-theme' ); ?></button>
			</form>
		<?php endif; ?>
	</section>
</article>
<?php if ( $photos ) : ?>
	<dialog class="lightbox" aria-label="<?php esc_attr_e( 'Photo', 'dispatch-theme' ); ?>">
		<img alt="">
		<p class="lbname"></p>
		<button type="button" class="lbprev" aria-label="<?php esc_attr_e( 'Previous', 'dispatch-theme' ); ?>">‹</button>
		<button type="button" class="lbnext" aria-label="<?php esc_attr_e( 'Next', 'dispatch-theme' ); ?>">›</button>
		<button type="button" class="lbclose" aria-label="<?php esc_attr_e( 'Close', 'dispatch-theme' ); ?>">×</button>
	</dialog>
<?php endif; ?>
