<?php
/**
 * The project owner's core memory presets (DSP-169), reached through one of their projects: named lists like Testing,
 * each with its items, kept once and copied into any of their projects. The owner makes, renames and deletes them,
 * changes their items, marks the ones copied into every new project (in order), and adds one to this project. Each
 * change goes through the core_memory tool with preset, as an agent's does. Only the owner and their sessions see it.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

use Dispatch\Service\CoreMemory;

$key = $d['project']['key'];
$pg  = $d['page'];
// Every form makes one change through the core_memory tool: {project, preset, do, ...}; the fields fill in the rest.
$fixed = fn( array $change ) => wp_json_encode( array( 'project' => $key ) + $change ); // escaped where it is echoed
$fresh = array_filter( $pg['presets'], fn( $x ) => isset( $x['for_new'] ) );
usort( $fresh, fn( $a, $b ) => $a['for_new'] <=> $b['for_new'] );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a> › <a href="<?php echo esc_url( url( 'core_memory', $key ) ); ?>"><?php esc_html_e( 'Core memory', 'dispatch-theme' ); ?></a></p>
<div class="corememory presets">
	<h1 class="display"><?php esc_html_e( 'Presets', 'dispatch-theme' ); ?> <small><?php
		/* translators: %d: how many presets */
		echo esc_html( sprintf( _n( '%d preset', '%d presets', count( $pg['presets'] ), 'dispatch-theme' ), count( $pg['presets'] ) ) );
	?></small></h1>
	<p class="muted small"><?php esc_html_e( 'Named lists of core memory items, like Testing or Decompiling, kept once for all your projects. Adding one to a project copies its items onto the end of that project\'s core memory, skipping any it already has; after that they are the project\'s own, and changing the preset doesn\'t change them. Only you and your agents see your presets.', 'dispatch-theme' ); ?></p>
	<p class="small"><?php if ( $fresh ) : ?><?php /* translators: %s: the presets' names */ echo esc_html( sprintf( __( 'Copied into every new project, in this order: %s.', 'dispatch-theme' ), implode( ', ', array_column( $fresh, 'name' ) ) ) ); ?><?php else : ?><span class="muted"><?php esc_html_e( 'None is copied into new projects yet.', 'dispatch-theme' ); ?></span><?php endif; ?></p>

	<?php foreach ( $pg['presets'] as $preset ) : ?>
		<?php $name = $preset['name']; $count = $preset['count']; $on = fn( array $c ) => $fixed( array( 'preset' => $name ) + $c ); ?>
		<section class="panel cm-preset">
			<h2><?php echo esc_html( $name ); ?> <small class="muted"><?php
				/* translators: %d: how many items */
				echo esc_html( sprintf( _n( '%d item', '%d items', $count, 'dispatch-theme' ), $count ) );
				/* translators: %d: its place among the presets for new projects */
				echo isset( $preset['for_new'] ) ? ' · ' . esc_html( sprintf( __( 'for new projects, number %d', 'dispatch-theme' ), $preset['for_new'] ) ) : '';
			?></small></h2>
			<ol class="cm-list">
				<?php foreach ( $preset['items'] as $item ) : ?>
					<?php $n = $item['n']; ?>
					<li class="cm-item">
						<div class="cm-row"><span class="cm-n"><?php echo (int) $n; ?></span><p class="cm-text"><?php echo esc_html( $item['text'] ); ?></p></div>
						<div class="cm-actions">
							<?php if ( $n > 1 ) : ?>
								<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'move', 'n' => $n, 'to' => $n - 1 ) ) ); ?>"><button type="submit" class="button small quiet" aria-label="<?php /* translators: %d: the item's number */ echo esc_attr( sprintf( __( 'Move item %d up', 'dispatch-theme' ), $n ) ); ?>">↑</button></form>
							<?php endif; ?>
							<?php if ( $n < $count ) : ?>
								<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'move', 'n' => $n, 'to' => $n + 1 ) ) ); ?>"><button type="submit" class="button small quiet" aria-label="<?php /* translators: %d: the item's number */ echo esc_attr( sprintf( __( 'Move item %d down', 'dispatch-theme' ), $n ) ); ?>">↓</button></form>
							<?php endif; ?>
							<details class="cm-edit">
								<summary class="button small quiet"><?php esc_html_e( 'Edit', 'dispatch-theme' ); ?></summary>
								<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'edit', 'n' => $n ) ) ); ?>">
									<label><?php /* translators: %d: the item's number */ printf( esc_html__( 'Item %d', 'dispatch-theme' ), (int) $n ); ?> <input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>" value="<?php echo esc_attr( $item['text'] ); ?>"></label>
									<p class="error bad" hidden></p>
									<button type="submit" class="button"><?php esc_html_e( 'Save', 'dispatch-theme' ); ?></button>
								</form>
							</details>
							<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'remove', 'n' => $n ) ) ); ?>"><button type="submit" class="button small quiet"><?php esc_html_e( 'Remove', 'dispatch-theme' ); ?></button><p class="error bad" hidden></p></form>
						</div>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php if ( $count < CoreMemory::MAX_ITEMS ) : ?>
				<form class="cm-add" data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'add' ) ) ); ?>">
					<label><?php esc_html_e( 'Add an item', 'dispatch-theme' ); ?> <input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>"></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button small"><?php esc_html_e( 'Add', 'dispatch-theme' ); ?></button>
				</form>
			<?php endif; ?>
			<div class="cm-actions cm-presetactions">
				<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'add_preset' ) ) ); ?>" data-then="<?php echo esc_url( url( 'core_memory', $key ) ); ?>"><button type="submit" class="button small"><?php /* translators: %s: the project's key */ printf( esc_html__( 'Add to %s', 'dispatch-theme' ), esc_html( $key ) ); ?></button><p class="error bad" hidden></p></form>
				<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => isset( $preset['for_new'] ) ? 'not_for_new' : 'for_new' ) ) ); ?>"><button type="submit" class="button small quiet"><?php echo esc_html( isset( $preset['for_new'] ) ? __( 'Stop copying into new projects', 'dispatch-theme' ) : __( 'Copy into new projects', 'dispatch-theme' ) ); ?></button><p class="error bad" hidden></p></form>
				<details class="cm-edit">
					<summary class="button small quiet"><?php esc_html_e( 'Rename', 'dispatch-theme' ); ?></summary>
					<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'rename_preset' ) ) ); ?>">
						<label><?php esc_html_e( 'New name', 'dispatch-theme' ); ?> <input name="text" required maxlength="100" value="<?php echo esc_attr( $name ); ?>"></label>
						<p class="error bad" hidden></p>
						<button type="submit" class="button"><?php esc_html_e( 'Rename', 'dispatch-theme' ); ?></button>
					</form>
				</details>
				<details class="cm-edit">
					<summary class="button small quiet"><?php esc_html_e( 'Delete', 'dispatch-theme' ); ?></summary>
					<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $on( array( 'do' => 'delete_preset' ) ) ); ?>">
						<p class="small"><?php /* translators: %s: the preset's name */ printf( esc_html__( 'Delete %s? Projects it was added to keep their copies.', 'dispatch-theme' ), esc_html( $name ) ); ?></p>
						<p class="error bad" hidden></p>
						<button type="submit" class="button"><?php esc_html_e( 'Delete it', 'dispatch-theme' ); ?></button>
					</form>
				</details>
			</div>
		</section>
	<?php endforeach; ?>

	<form class="panel cm-add" data-tool="core_memory" data-fixed="<?php echo esc_attr( $fixed( array( 'do' => 'new_preset' ) ) ); ?>">
		<label><?php esc_html_e( 'Make a preset', 'dispatch-theme' ); ?> <input name="preset" required maxlength="100" placeholder="<?php esc_attr_e( 'Like Testing', 'dispatch-theme' ); ?>"></label>
		<p class="error bad" hidden></p>
		<button type="submit" class="button"><?php esc_html_e( 'Make it', 'dispatch-theme' ); ?></button>
	</form>

	<?php if ( $pg['history'] ) : ?>
		<details class="cm-history">
			<summary><?php esc_html_e( 'Changes, newest first', 'dispatch-theme' ); ?></summary>
			<ul>
				<?php foreach ( $pg['history'] as $h ) : ?>
					<li class="small"><?php echo esc_html( $h['what'] ); ?> <span class="muted">· <?php echo esc_html( trim( ( $h['by']['user'] ?? '' ) . ' · ' . $h['by']['agent'], ' ·' ) . ' · ' . when( $h['at'] ) ); ?></span>
						<?php if ( '' !== $h['permission'] ) : ?><br><span class="muted"><?php /* translators: %s: the owner's words that allowed the change */ echo esc_html( sprintf( __( 'Permission: %s', 'dispatch-theme' ), $h['permission'] ) ); ?></span><?php endif; ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
	<?php endif; ?>
</div>
