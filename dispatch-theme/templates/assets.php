<?php
/**
 * A project's Assets page (DSP-159, DSP-243): the files agents need the owner to fetch (a model behind their login, a
 * purchase), in folders the owner makes, Unfiled first, each waiting one first, newest first. Each link is shown,
 * never fetched by the server. Each asset is one compact card that opens for the rest; the owner drags cards onto a
 * folder (or presses and holds one on a phone, or uses its move button), selects several to move or mark at once,
 * and marks one Downloaded, saying where it was put, or Won't get, saying why; the stories waiting on it are told.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key     = $d['project']['key'];
$all     = $d['assets'];
$owner   = $d['can_answer'];
$open    = count( array_filter( $all, fn( $q ) => 'open' === $q['status'] ) );
$label   = array( 'open' => 'waiting', 'downloaded' => 'Downloaded', 'wont_get' => "Won't get", 'withdrawn' => 'Withdrawn' );
$groups  = array( 0 => array( 'id' => 0, 'name' => __( 'Unfiled', 'dispatch-theme' ) ) );
foreach ( $d['folders'] as $f ) {
	$groups[ $f['id'] ] = $f;
}
$in = array_fill_keys( array_keys( $groups ), array() );
foreach ( $all as $i => $q ) {
	$in[ $q['folder'] ][] = $q + array( 'place' => $i );
}
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<div class="downloads assets" data-project="<?php echo esc_attr( $key ); ?>" data-show="<?php echo $open ? 'waiting' : 'all'; ?>"<?php echo $owner ? ' data-owner' : ''; ?>>
	<h1 class="display"><?php esc_html_e( 'Assets', 'dispatch-theme' ); ?> <small><?php
		/* translators: 1: how many assets wait to be downloaded, 2: how many there are in all */
		echo esc_html( sprintf( __( '%1$s waiting · %2$s in all', 'dispatch-theme' ), number_format_i18n( $open ), number_format_i18n( count( $all ) ) ) );
	?></small></h1>
	<p class="muted small"><?php
		echo esc_html( $owner
			? __( 'Files agents need you to fetch. Each story asking for one waits on it until it is marked Downloaded. Drag a card onto a folder, or press and hold it on a phone; tick several to move or mark them together.', 'dispatch-theme' )
			: __( 'Files agents need the owner to fetch. Each story asking for one waits on it until it is marked Downloaded.', 'dispatch-theme' ) );
	?> <?php esc_html_e( 'Agents ask with ask_owner and download.', 'dispatch-theme' ); ?></p>
	<?php if ( ! $all ) : ?>
		<p class="muted"><?php esc_html_e( 'Nothing to download yet. When an agent needs a file only you can get, like a model behind your Sketchfab login, it shows up here with its link.', 'dispatch-theme' ); ?></p>
	<?php else : ?>
		<div class="assettools">
			<div class="assetshow" role="group" aria-label="<?php esc_attr_e( 'Show', 'dispatch-theme' ); ?>">
				<?php foreach ( array( 'waiting' => __( 'Waiting', 'dispatch-theme' ), 'done' => __( 'Done', 'dispatch-theme' ), 'all' => __( 'All', 'dispatch-theme' ) ) as $show => $words ) : ?>
					<button type="button" class="button small" data-show="<?php echo esc_attr( $show ); ?>"><?php echo esc_html( $words ); ?></button>
				<?php endforeach; ?>
			</div>
			<?php if ( $owner ) : ?>
				<form class="newfolder" data-tool="asset_folder" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key ) ) ); ?>">
					<input name="name" required maxlength="60" placeholder="<?php esc_attr_e( 'New folder, like Game models', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'New folder', 'dispatch-theme' ); ?>">
					<button type="submit" class="button small"><?php esc_html_e( 'Make folder', 'dispatch-theme' ); ?></button>
					<p class="error bad" hidden></p>
				</form>
			<?php endif; ?>
		</div>
		<p class="error bad assetserror" hidden></p>
	<?php endif; ?>
	<?php foreach ( $groups as $fid => $g ) :
		$items = $in[ $fid ];
		if ( ! $fid && ! $items && ! $owner ) {
			continue; // Unfiled, empty, shown only as somewhere to drop
		}
		if ( ! $all ) {
			break;
		}
		$waiting = count( array_filter( $items, fn( $q ) => 'open' === $q['status'] ) );
		?>
		<section class="assetfolder" data-folder="<?php echo (int) $fid; ?>">
			<h2 class="folderhead">
				<button type="button" class="fold" aria-expanded="true"><span class="fname"><?php echo esc_html( $g['name'] ); ?></span>
					<small class="fcount" data-waiting="<?php echo (int) $waiting; ?>" data-all="<?php echo (int) count( $items ); ?>"><?php
						/* translators: 1: how many in the folder wait, 2: how many it holds */
						echo esc_html( sprintf( __( '%1$s waiting · %2$s', 'dispatch-theme' ), number_format_i18n( $waiting ), number_format_i18n( count( $items ) ) ) );
					?></small></button>
				<?php if ( $owner ) : ?>
					<button type="button" class="button small quiet fpick"><?php esc_html_e( 'Select all', 'dispatch-theme' ); ?></button>
					<?php if ( $fid ) : ?>
						<details class="fmenu">
							<summary class="button small quiet" aria-label="<?php esc_attr_e( 'Rename or delete', 'dispatch-theme' ); ?>">⋯</summary>
							<div class="panel fmenubody">
								<form data-tool="asset_folder" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'folder' => $fid ) ) ); ?>">
									<label><?php esc_html_e( 'Rename', 'dispatch-theme' ); ?> <input name="name" required maxlength="60" value="<?php echo esc_attr( $g['name'] ); ?>"></label>
									<button type="submit" class="button small"><?php esc_html_e( 'Rename', 'dispatch-theme' ); ?></button>
									<p class="error bad" hidden></p>
								</form>
								<form data-tool="asset_folder" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'folder' => $fid, 'delete' => true ) ) ); ?>">
									<button type="submit" class="button small quiet"><?php esc_html_e( 'Delete folder', 'dispatch-theme' ); ?></button>
									<span class="muted small"><?php esc_html_e( 'What it holds goes back to Unfiled.', 'dispatch-theme' ); ?></span>
									<p class="error bad" hidden></p>
								</form>
							</div>
						</details>
					<?php endif; ?>
				<?php endif; ?>
			</h2>
			<div class="assetlist">
				<?php foreach ( $items as $q ) : ?>
					<article class="panel asset downloaditem dl-<?php echo esc_attr( $q['status'] ); ?>" id="q-<?php echo (int) $q['id']; ?>" data-id="<?php echo (int) $q['id']; ?>" data-place="<?php echo (int) $q['place']; ?>"<?php echo $owner ? ' draggable="true"' : ''; ?>>
						<div class="assetrow">
							<?php if ( $owner ) : ?><input type="checkbox" class="pick" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: the asset's number */ __( 'Select Q%d', 'dispatch-theme' ), $q['id'] ) ); ?>"><?php endif; ?>
							<button type="button" class="assetopen" aria-expanded="false" aria-controls="qb-<?php echo (int) $q['id']; ?>"><?php echo esc_html( $q['what'] ); ?></button>
							<span class="tag state <?php echo esc_attr( $q['status'] ); ?>"><?php echo esc_html( $label[ $q['status'] ] ?? $q['status'] ); ?></span>
							<a class="dlgo small" href="<?php echo esc_url( $q['url'], array( 'http', 'https' ) ); ?>" target="_blank" rel="noopener noreferrer nofollow" title="<?php echo esc_attr( $q['url'] ); ?>"><?php esc_html_e( 'Link ↗', 'dispatch-theme' ); ?></a>
							<?php if ( $owner ) : ?><button type="button" class="amove" title="<?php esc_attr_e( 'Move to a folder', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'Move to a folder', 'dispatch-theme' ); ?>">⇢</button><?php endif; ?>
						</div>
						<div class="ideameta">
							<span class="muted small">Q<?php echo (int) $q['id']; ?></span>
							<?php foreach ( $q['for'] as $story ) : ?>
								<a class="small" href="<?php echo esc_url( url( 'story', $story ) ); ?>"><?php echo esc_html( $story ); ?></a>
							<?php endforeach; ?>
							<span class="muted small"><?php echo esc_html( $q['asked_by']['agent'] . ' · ' . when( $q['asked_at'] ) ); ?></span>
						</div>
						<div class="assetbody" id="qb-<?php echo (int) $q['id']; ?>" hidden>
							<p class="dllink"><a href="<?php echo esc_url( $q['url'], array( 'http', 'https' ) ); ?>" target="_blank" rel="noopener noreferrer nofollow"><?php echo esc_html( $q['url'] ); ?></a></p>
							<?php if ( $q['why'] ) : ?><div class="text"><?php echo wp_kses_post( text( $q['why'] ) ); ?></div><?php endif; ?>
							<?php if ( $q['where_wanted'] ) : ?><p class="small"><?php /* translators: %s: where the file should go */ echo esc_html( sprintf( __( 'Wanted at: %s', 'dispatch-theme' ), $q['where_wanted'] ) ); ?></p><?php endif; ?>
							<?php if ( 'open' === $q['status'] && $owner ) : ?>
								<details class="dlmark">
									<summary class="button small"><?php esc_html_e( 'Downloaded', 'dispatch-theme' ); ?></summary>
									<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'], 'outcome' => 'downloaded' ) ) ); ?>">
										<label><?php esc_html_e( 'Where you put it', 'dispatch-theme' ); ?> <input name="answer" required placeholder="<?php esc_attr_e( 'Like Downloads/stool.glb', 'dispatch-theme' ); ?>"></label>
										<label><?php esc_html_e( 'Note', 'dispatch-theme' ); ?> <span class="muted small"><?php esc_html_e( '(optional)', 'dispatch-theme' ); ?></span> <input name="note"></label>
										<p class="error bad" hidden></p>
										<button type="submit" class="button"><?php esc_html_e( 'Mark downloaded', 'dispatch-theme' ); ?></button>
									</form>
								</details>
								<details class="dlmark">
									<summary class="button small quiet"><?php esc_html_e( 'Won\'t get', 'dispatch-theme' ); ?></summary>
									<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'], 'outcome' => 'wont_get' ) ) ); ?>">
										<label><?php esc_html_e( 'Why not', 'dispatch-theme' ); ?> <input name="answer" required></label>
										<p class="error bad" hidden></p>
										<button type="submit" class="button"><?php esc_html_e( 'Won\'t get it', 'dispatch-theme' ); ?></button>
									</form>
								</details>
							<?php elseif ( 'open' !== $q['status'] ) : ?>
								<p class="answer small"><strong><?php echo esc_html( 'downloaded' === $q['status'] ? __( 'Put at:', 'dispatch-theme' ) : __( 'Why:', 'dispatch-theme' ) ); ?></strong> <?php echo esc_html( (string) $q['answer'] ); ?>
									<?php if ( $q['note'] ) : ?> · <?php /* translators: %s: the note */ echo esc_html( sprintf( __( 'Note: %s', 'dispatch-theme' ), $q['note'] ) ); ?><?php endif; ?>
									<span class="muted">· <?php echo esc_html( ( $q['answered_by']['agent'] ?? '' ) . ' · ' . when( $q['answered_at'] ) ); ?></span></p>
							<?php endif; ?>
						</div>
					</article>
				<?php endforeach; ?>
			</div>
			<p class="muted small fempty"><?php echo esc_html( $owner ? __( 'Nothing here to show. Drag cards here to file them.', 'dispatch-theme' ) : __( 'Nothing here to show.', 'dispatch-theme' ) ); ?></p>
		</section>
	<?php endforeach; ?>
	<?php if ( $owner && $all ) : ?>
		<div class="panel assetbar" hidden>
			<div class="assetbarrow">
				<strong class="picked"></strong>
				<button type="button" class="button small barmove"><?php esc_html_e( 'Move to…', 'dispatch-theme' ); ?></button>
				<button type="button" class="button small quiet barclear"><?php esc_html_e( 'Clear', 'dispatch-theme' ); ?></button>
			</div>
			<details class="dlmark">
				<summary class="button small"><?php esc_html_e( 'Mark downloaded', 'dispatch-theme' ); ?></summary>
				<form data-tool="answer_assets" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'outcome' => 'downloaded' ) ) ); ?>">
					<label><?php esc_html_e( 'Where you put them', 'dispatch-theme' ); ?> <input name="answer" required placeholder="<?php esc_attr_e( 'Like Downloads/models/', 'dispatch-theme' ); ?>"></label>
					<label><?php esc_html_e( 'Note', 'dispatch-theme' ); ?> <span class="muted small"><?php esc_html_e( '(optional)', 'dispatch-theme' ); ?></span> <input name="note"></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button"><?php esc_html_e( 'Mark them downloaded', 'dispatch-theme' ); ?></button>
				</form>
			</details>
			<details class="dlmark">
				<summary class="button small quiet"><?php esc_html_e( 'Won\'t get', 'dispatch-theme' ); ?></summary>
				<form data-tool="answer_assets" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'outcome' => 'wont_get' ) ) ); ?>">
					<label><?php esc_html_e( 'Why not', 'dispatch-theme' ); ?> <input name="answer" required></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button"><?php esc_html_e( 'Won\'t get them', 'dispatch-theme' ); ?></button>
				</form>
			</details>
		</div>
		<dialog class="panel movesheet" aria-label="<?php esc_attr_e( 'Move to a folder', 'dispatch-theme' ); ?>">
			<h2 class="display movetitle"></h2>
			<div class="movechoices">
				<?php foreach ( $groups as $fid => $g ) : ?>
					<button type="button" class="button quiet" data-to="<?php echo (int) $fid; ?>"><?php echo esc_html( $g['name'] ); ?></button>
				<?php endforeach; ?>
			</div>
			<form class="movenew">
				<input name="name" maxlength="60" placeholder="<?php esc_attr_e( 'Or a new folder', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'New folder', 'dispatch-theme' ); ?>">
				<button type="submit" class="button small"><?php esc_html_e( 'Make and move', 'dispatch-theme' ); ?></button>
			</form>
			<p class="error bad" hidden></p>
			<button type="button" class="button small quiet moveclose"><?php esc_html_e( 'Cancel', 'dispatch-theme' ); ?></button>
		</dialog>
	<?php endif; ?>
</div>
