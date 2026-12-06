<?php
/**
 * A project's Dispatch core memory (DSP-167): the few rules every agent must keep, numbered, item 1 fixed first. The
 * owner adds, rewords, removes and reorders them here; each change goes through the core_memory tool, as an agent's
 * does, with "<their name>, on the website" as its permission. Everyone else reads it.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

use Dispatch\Service\CoreMemory;

$key   = $d['project']['key'];
$m     = $d['memory'];
$count = $m['count'];
$can   = $m['can_change'];
// Every form makes one change through the core_memory tool: {project, do, ...}; the fields fill in the rest.
$fixed = fn( array $change ) => wp_json_encode( array( 'project' => $key ) + $change ); // escaped where it is echoed
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<div class="corememory">
	<h1 class="display"><?php esc_html_e( 'Core memory', 'dispatch-theme' ); ?> <small><?php
		/* translators: 1: how many items, 2: the most it should have */
		echo esc_html( sprintf( _n( '%1$d item · aim %2$d or fewer', '%1$d items · aim %2$d or fewer', $count, 'dispatch-theme' ), $count, CoreMemory::AIM ) );
	?></small></h1>
	<p class="muted small"><?php
		/* translators: %s: the project's key */
		printf( esc_html__( 'The few rules every agent on %s must never forget, shown when it starts or comes back from a compact. It is Dispatch\'s, not Claude Code\'s own memory files. Agents change it only when you ask, saying your words; item 1 keeps it that way and is always first.', 'dispatch-theme' ), esc_html( $key ) );
	?></p>
	<?php if ( $count > CoreMemory::AIM ) : ?>
		<p class="cm-over"><?php /* translators: 1: how many items, 2: the most it should have */ echo esc_html( sprintf( __( '%1$d items: the aim is %2$d or fewer, so each one is read. Merge or remove some when you can.', 'dispatch-theme' ), $count, CoreMemory::AIM ) ); ?></p>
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
						<span class="tag"><?php esc_html_e( 'fixed', 'dispatch-theme' ); ?></span> <?php esc_html_e( 'On every project, always first.', 'dispatch-theme' ); ?>
					<?php else : ?>
						<?php /* translators: %s: a preset's name */ echo esc_html( ( isset( $item['from'] ) ? sprintf( __( 'From the %s preset', 'dispatch-theme' ), $item['from'] ) . ' · ' : '' ) . trim( ( $item['by']['user'] ?? '' ) . ' · ' . $item['by']['agent'], ' ·' ) . ' · ' . when( $item['at'] ) ); ?>
					<?php endif; ?>
				</p>
				<?php if ( $can && empty( $item['fixed'] ) ) : ?>
					<div class="cm-actions">
						<?php if ( $n > 2 ) : ?>
							<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $fixed( array( 'do' => 'move', 'n' => $n, 'to' => $n - 1 ) ) ); ?>"><button type="submit" class="button small quiet" aria-label="<?php /* translators: %d: the item's number */ echo esc_attr( sprintf( __( 'Move item %d up', 'dispatch-theme' ), $n ) ); ?>">↑</button></form>
						<?php endif; ?>
						<?php if ( $n < $count ) : ?>
							<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $fixed( array( 'do' => 'move', 'n' => $n, 'to' => $n + 1 ) ) ); ?>"><button type="submit" class="button small quiet" aria-label="<?php /* translators: %d: the item's number */ echo esc_attr( sprintf( __( 'Move item %d down', 'dispatch-theme' ), $n ) ); ?>">↓</button></form>
						<?php endif; ?>
						<details class="cm-edit">
							<summary class="button small quiet"><?php esc_html_e( 'Edit', 'dispatch-theme' ); ?></summary>
							<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $fixed( array( 'do' => 'edit', 'n' => $n ) ) ); ?>">
								<label><?php /* translators: %d: the item's number */ printf( esc_html__( 'Item %d', 'dispatch-theme' ), (int) $n ); ?> <input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>" value="<?php echo esc_attr( $item['text'] ); ?>"></label>
								<p class="error bad" hidden></p>
								<button type="submit" class="button"><?php esc_html_e( 'Save', 'dispatch-theme' ); ?></button>
							</form>
						</details>
						<form data-tool="core_memory" data-fixed="<?php echo esc_attr( $fixed( array( 'do' => 'remove', 'n' => $n ) ) ); ?>">
							<button type="submit" class="button small quiet"><?php esc_html_e( 'Remove', 'dispatch-theme' ); ?></button>
							<p class="error bad" hidden></p>
						</form>
					</div>
				<?php endif; ?>
			</li>
		<?php endforeach; ?>
	</ol>
	<?php if ( $can && $count < CoreMemory::MAX_ITEMS ) : ?>
		<form class="panel cm-add" data-tool="core_memory" data-fixed="<?php echo esc_attr( $fixed( array( 'do' => 'add' ) ) ); ?>">
			<label><?php esc_html_e( 'Add an item', 'dispatch-theme' ); ?> <span class="muted small"><?php /* translators: %d: the most characters an item can have */ printf( esc_html__( '(one line, %d characters or less)', 'dispatch-theme' ), (int) CoreMemory::MAX_CHARS ); ?></span>
				<input name="text" required maxlength="<?php echo (int) CoreMemory::MAX_CHARS; ?>" placeholder="<?php esc_attr_e( 'Like: tests run during streaming hours are headless', 'dispatch-theme' ); ?>"></label>
			<p class="error bad" hidden></p>
			<button type="submit" class="button"><?php esc_html_e( 'Add', 'dispatch-theme' ); ?></button>
		</form>
	<?php endif; ?>
	<?php if ( $can ) : // DSP-169: copy one of the owner's presets onto the end, and the page where they are kept ?>
		<div class="panel cm-presets">
			<?php if ( $m['presets'] ) : ?>
				<form class="cm-addpreset" data-tool="core_memory" data-fixed="<?php echo esc_attr( $fixed( array( 'do' => 'add_preset' ) ) ); ?>">
					<label><?php esc_html_e( 'Add a preset', 'dispatch-theme' ); ?> <span class="muted small"><?php esc_html_e( '(its items are copied onto the end; any already here are skipped)', 'dispatch-theme' ); ?></span>
						<select name="preset" required>
							<?php foreach ( $m['presets'] as $choice ) : ?>
								<option value="<?php echo esc_attr( $choice['name'] ); ?>"><?php echo esc_html( $choice['name'] . ' · ' . $choice['items'] . ' ' . ( 1 === $choice['items'] ? 'item' : 'items' ) ); ?></option>
							<?php endforeach; ?>
						</select></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button"><?php esc_html_e( 'Add the preset', 'dispatch-theme' ); ?></button>
				</form>
			<?php endif; ?>
			<p class="small"><a href="<?php echo esc_url( url( 'presets', $key ) ); ?>"><?php esc_html_e( 'Your presets', 'dispatch-theme' ); ?></a> <span class="muted"><?php esc_html_e( '· named lists, like Testing, kept once and added to any of your projects', 'dispatch-theme' ); ?></span></p>
		</div>
	<?php endif; ?>
	<?php if ( ! $can ) : ?>
		<p class="muted small"><?php esc_html_e( 'Only the project\'s owner and its lead change it.', 'dispatch-theme' ); ?></p>
	<?php endif; ?>
	<?php if ( $m['history'] ) : ?>
		<details class="cm-history">
			<summary><?php esc_html_e( 'Changes, newest first', 'dispatch-theme' ); ?></summary>
			<ul>
				<?php foreach ( $m['history'] as $h ) : ?>
					<li class="small"><?php echo esc_html( $h['what'] ); ?> <span class="muted">· <?php echo esc_html( trim( ( $h['by']['user'] ?? '' ) . ' · ' . $h['by']['agent'], ' ·' ) . ' · ' . when( $h['at'] ) ); ?></span>
						<?php if ( '' !== $h['permission'] ) : ?><br><span class="muted"><?php /* translators: %s: the owner's words that allowed the change */ echo esc_html( sprintf( __( 'Permission: %s', 'dispatch-theme' ), $h['permission'] ) ); ?></span><?php endif; ?></li>
				<?php endforeach; ?>
			</ul>
		</details>
	<?php endif; ?>
</div>
