<?php
/**
 * The project owner's core memory presets (DSP-169), reached through one of their projects: named lists like Testing,
 * each with its items, kept once and copied into any of their projects. The owner makes, renames and deletes them,
 * changes their items, marks the ones copied into every new project (in order), and adds one to this project. Each
 * change goes through the core_memory tool with preset, as an agent's does. Only the owner and their sessions see it.
 */
namespace DispatchTheme;

use Dispatch\Service\CoreMemory;

$key = $d['project']['key'];
$pg  = $d['page'];
// Every form makes one change through the core_memory tool: {project, preset, do, ...}; the fields fill in the rest.
$fixed = fn( array $change ) => esc_attr( wp_json_encode( array( 'project' => $key ) + $change ) );
$fresh = array_filter( $pg['presets'], fn( $x ) => isset( $x['for_new'] ) );
usort( $fresh, fn( $a, $b ) => $a['for_new'] <=> $b['for_new'] );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a> › <a href="<?php echo esc_url( url( 'core_memory', $key ) ); ?>">Core memory</a></p>
<div class="corememory presets">
	<h1 class="display">Presets <small><?php echo esc_html( count( $pg['presets'] ) . ' ' . ( 1 === count( $pg['presets'] ) ? 'preset' : 'presets' ) ); ?></small></h1>
	<p class="muted small">Named lists of core memory items, like Testing or Decompiling, kept once for all your projects. Adding one to a project copies its items onto the end of that project's core memory, skipping any it already has; after that they are the project's own, and changing the preset doesn't change them. Only you and your agents see your presets.</p>
	<p class="small"><?php echo $fresh ? esc_html( 'Copied into every new project, in this order: ' . implode( ', ', array_column( $fresh, 'name' ) ) . '.' ) : '<span class="muted">None is copied into new projects yet.</span>'; ?></p>

	<?php foreach ( $pg['presets'] as $preset ) : ?>
		<?php $name = $preset['name']; $count = $preset['count']; $on = fn( array $c ) => $fixed( array( 'preset' => $name ) + $c ); ?>
		<section class="panel cm-preset">
			<h2><?php echo esc_html( $name ); ?> <small class="muted"><?php echo esc_html( $count . ' ' . ( 1 === $count ? 'item' : 'items' ) . ( isset( $preset['for_new'] ) ? ' · for new projects, number ' . $preset['for_new'] : '' ) ); ?></small></h2>
			<ol class="cm-list">
				<?php foreach ( $preset['items'] as $item ) : ?>
					<?php $n = $item['n']; ?>
					<li class="cm-item">
						<div class="cm-row"><span class="cm-n"><?php echo (int) $n; ?></span><p class="cm-text"><?php echo esc_html( $item['text'] ); ?></p></div>
						<div class="cm-actions">
							<?php if ( $n > 1 ) : ?>
								<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'move', 'n' => $n, 'to' => $n - 1 ) ); ?>"><button type="submit" class="button small quiet" aria-label="Move item <?php echo (int) $n; ?> up">↑</button></form>
							<?php endif; ?>
							<?php if ( $n < $count ) : ?>
								<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'move', 'n' => $n, 'to' => $n + 1 ) ); ?>"><button type="submit" class="button small quiet" aria-label="Move item <?php echo (int) $n; ?> down">↓</button></form>
							<?php endif; ?>
							<details class="cm-edit">
								<summary class="button small quiet">Edit</summary>
								<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'edit', 'n' => $n ) ); ?>">
									<label>Item <?php echo (int) $n; ?> <input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>" value="<?php echo esc_attr( $item['text'] ); ?>"></label>
									<p class="error bad" hidden></p>
									<button type="submit" class="button">Save</button>
								</form>
							</details>
							<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'remove', 'n' => $n ) ); ?>"><button type="submit" class="button small quiet">Remove</button><p class="error bad" hidden></p></form>
						</div>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php if ( $count < CoreMemory::MAX_ITEMS ) : ?>
				<form class="cm-add" data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'add' ) ); ?>">
					<label>Add an item <input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>"></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button small">Add</button>
				</form>
			<?php endif; ?>
			<div class="cm-actions cm-presetactions">
				<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'add_preset' ) ); ?>" data-then="<?php echo esc_url( url( 'core_memory', $key ) ); ?>"><button type="submit" class="button small">Add to <?php echo esc_html( $key ); ?></button><p class="error bad" hidden></p></form>
				<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => isset( $preset['for_new'] ) ? 'not_for_new' : 'for_new' ) ); ?>"><button type="submit" class="button small quiet"><?php echo isset( $preset['for_new'] ) ? 'Stop copying into new projects' : 'Copy into new projects'; ?></button><p class="error bad" hidden></p></form>
				<details class="cm-edit">
					<summary class="button small quiet">Rename</summary>
					<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'rename_preset' ) ); ?>">
						<label>New name <input name="text" required maxlength="100" value="<?php echo esc_attr( $name ); ?>"></label>
						<p class="error bad" hidden></p>
						<button type="submit" class="button">Rename</button>
					</form>
				</details>
				<details class="cm-edit">
					<summary class="button small quiet">Delete</summary>
					<form data-tool="core_memory" data-fixed="<?php echo $on( array( 'do' => 'delete_preset' ) ); ?>">
						<p class="small">Delete <?php echo esc_html( $name ); ?>? Projects it was added to keep their copies.</p>
						<p class="error bad" hidden></p>
						<button type="submit" class="button">Delete it</button>
					</form>
				</details>
			</div>
		</section>
	<?php endforeach; ?>

	<form class="panel cm-add" data-tool="core_memory" data-fixed="<?php echo $fixed( array( 'do' => 'new_preset' ) ); ?>">
		<label>Make a preset <input name="preset" required maxlength="100" placeholder="Like Testing"></label>
		<p class="error bad" hidden></p>
		<button type="submit" class="button">Make it</button>
	</form>

	<?php if ( $pg['history'] ) : ?>
		<details class="cm-history">
			<summary>Changes, newest first</summary>
			<ul>
				<?php foreach ( $pg['history'] as $h ) : ?>
					<li class="small"><?php echo esc_html( $h['what'] ); ?> <span class="muted">· <?php echo esc_html( trim( ( $h['by']['user'] ?? '' ) . ' · ' . $h['by']['agent'], ' ·' ) . ' · ' . when( $h['at'] ) ); ?></span>
						<?php if ( '' !== $h['permission'] ) : ?><br><span class="muted">Permission: <?php echo esc_html( $h['permission'] ); ?></span><?php endif; ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
	<?php endif; ?>
</div>
