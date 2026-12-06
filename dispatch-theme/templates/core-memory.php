<?php
/**
 * A project's Dispatch core memory (DSP-167): the few rules every agent must keep, numbered, item 1 fixed first. The
 * owner adds, rewords, removes and reorders them here; each change goes through the core_memory tool, as an agent's
 * does, with "<their name>, on the website" as its permission. Everyone else reads it.
 */
namespace DispatchTheme;

use Dispatch\Service\CoreMemory;

$key   = $d['project']['key'];
$m     = $d['memory'];
$count = $m['count'];
$can   = $m['can_change'];
// Every form makes one change through the core_memory tool: {project, do, ...}; the fields fill in the rest.
$fixed = fn( array $change ) => esc_attr( wp_json_encode( array( 'project' => $key ) + $change ) );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<div class="corememory">
	<h1 class="display">Core memory <small><?php echo esc_html( $count . ' ' . ( 1 === $count ? 'item' : 'items' ) . ' · aim ' . CoreMemory::AIM . ' or fewer' ); ?></small></h1>
	<p class="muted small">The few rules every agent on <?php echo esc_html( $key ); ?> must never forget, shown when it starts or comes back from a compact. It is Dispatch's, not Claude Code's own memory files. Agents change it only when you ask, saying your words; item 1 keeps it that way and is always first.</p>
	<?php if ( $count > CoreMemory::AIM ) : ?>
		<p class="cm-over"><?php echo esc_html( $count . ' items: the aim is ' . CoreMemory::AIM . ' or fewer, so each one is read. Merge or remove some when you can.' ); ?></p>
	<?php endif; ?>
	<ol class="cm-list">
		<?php foreach ( $m['core_memory'] as $item ) : ?>
			<?php $n = $item['n']; ?>
			<li class="panel cm-item<?php echo ! empty( $item['fixed'] ) ? ' cm-fixed' : ''; ?>" id="cm-<?php echo (int) $n; ?>">
				<div class="cm-row">
					<span class="cm-n"><?php echo (int) $n; ?></span>
					<p class="cm-text"><?php echo esc_html( $item['text'] ); ?></p>
				</div>
				<p class="muted small cm-meta">
					<?php if ( ! empty( $item['fixed'] ) ) : ?>
						<span class="tag">fixed</span> On every project, always first.
					<?php else : ?>
						<?php echo esc_html( ( isset( $item['from'] ) ? 'From the ' . $item['from'] . ' preset · ' : '' ) . trim( ( $item['by']['user'] ?? '' ) . ' · ' . $item['by']['agent'], ' ·' ) . ' · ' . when( $item['at'] ) ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $can && empty( $item['fixed'] ) ) : ?>
					<div class="cm-actions">
						<?php if ( $n > 2 ) : ?>
							<form data-tool="core_memory" data-fixed="<?php echo $fixed( array( 'do' => 'move', 'n' => $n, 'to' => $n - 1 ) ); ?>"><button type="submit" class="button small quiet" aria-label="Move item <?php echo (int) $n; ?> up">↑</button></form>
						<?php endif; ?>
						<?php if ( $n < $count ) : ?>
							<form data-tool="core_memory" data-fixed="<?php echo $fixed( array( 'do' => 'move', 'n' => $n, 'to' => $n + 1 ) ); ?>"><button type="submit" class="button small quiet" aria-label="Move item <?php echo (int) $n; ?> down">↓</button></form>
						<?php endif; ?>
						<details class="cm-edit">
							<summary class="button small quiet">Edit</summary>
							<form data-tool="core_memory" data-fixed="<?php echo $fixed( array( 'do' => 'edit', 'n' => $n ) ); ?>">
								<label>Item <?php echo (int) $n; ?> <input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>" value="<?php echo esc_attr( $item['text'] ); ?>"></label>
								<p class="error bad" hidden></p>
								<button type="submit" class="button">Save</button>
							</form>
						</details>
						<form data-tool="core_memory" data-fixed="<?php echo $fixed( array( 'do' => 'remove', 'n' => $n ) ); ?>">
							<button type="submit" class="button small quiet">Remove</button>
							<p class="error bad" hidden></p>
						</form>
					</div>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
	<?php if ( $can && $count < CoreMemory::MAX_ITEMS ) : ?>
		<form class="panel cm-add" data-tool="core_memory" data-fixed="<?php echo $fixed( array( 'do' => 'add' ) ); ?>">
			<label>Add an item <span class="muted small">(one line, <?php echo (int) CoreMemory::MAX_CHARS; ?> characters or less)</span>
				<input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>" placeholder="Like: tests run during streaming hours are headless"></label>
			<p class="error bad" hidden></p>
			<button type="submit" class="button">Add</button>
		</form>
	<?php endif; ?>
	<?php if ( $can ) : // DSP-169: copy one of the owner's presets onto the end, and the page where they are kept ?>
		<div class="panel cm-presets">
			<?php if ( $m['presets'] ) : ?>
				<form class="cm-addpreset" data-tool="core_memory" data-fixed="<?php echo $fixed( array( 'do' => 'add_preset' ) ); ?>">
					<label>Add a preset <span class="muted small">(its items are copied onto the end; any already here are skipped)</span>
						<select name="preset" required>
							<?php foreach ( $m['presets'] as $choice ) : ?>
								<option value="<?php echo esc_attr( $choice['name'] ); ?>"><?php echo esc_html( $choice['name'] . ' · ' . $choice['items'] . ' ' . ( 1 === $choice['items'] ? 'item' : 'items' ) ); ?></option>
							<?php endforeach; ?>
						</select></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button">Add the preset</button>
				</form>
			<?php endif; ?>
			<p class="small"><a href="<?php echo esc_url( url( 'presets', $key ) ); ?>">Your presets</a> <span class="muted">· named lists, like Testing, kept once and added to any of your projects</span></p>
		</div>
	<?php endif; ?>
	<?php if ( ! $can ) : ?>
		<p class="muted small">Only the project's owner and its lead change it.</p>
	<?php endif; ?>
	<?php if ( $m['history'] ) : ?>
		<details class="cm-history">
			<summary>Changes, newest first</summary>
			<ul>
				<?php foreach ( $m['history'] as $h ) : ?>
					<li class="small"><?php echo esc_html( $h['what'] ); ?> <span class="muted">· <?php echo esc_html( trim( ( $h['by']['user'] ?? '' ) . ' · ' . $h['by']['agent'], ' ·' ) . ' · ' . when( $h['at'] ) ); ?></span>
						<?php if ( '' !== $h['permission'] ) : ?><br><span class="muted">Permission: <?php echo esc_html( $h['permission'] ); ?></span><?php endif; ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
	<?php endif; ?>
</div>
