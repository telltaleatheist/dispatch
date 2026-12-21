<?php
/**
 * A project's records page (DSP-252): every record in a table, with its first photo, number, title, status and fields,
 * sorted by clicking a column and filtered by words, status and any field, in the browser; the columns shown, the sort
 * and the filters are remembered. A form adds one; the owner sets the type, statuses, fields and tracking (DSP-253).
 * The table works without scripts too, in number order with every row.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key     = $d['project']['key'];
$fields  = $d['fields'];
$cols    = array_values( array_filter( $fields, fn( $f ) => 'longtext' !== $f['type'] ) );
$counts  = array_count_values( array_column( $d['records'], 'status' ) );
$type_lc = strtolower( $d['type'] );
$types   = array(
	'text'     => __( 'Text', 'dispatch-theme' ),
	'longtext' => __( 'Long text', 'dispatch-theme' ),
	'number'   => __( 'Number', 'dispatch-theme' ),
	'choice'   => __( 'Choice', 'dispatch-theme' ),
	'yesno'    => __( 'Yes or no', 'dispatch-theme' ),
	'link'     => __( 'Links', 'dispatch-theme' ),
	'date'     => __( 'Date', 'dispatch-theme' ),
);
// What the script sorts and filters by: each record's id, title, status and fields, and the fields' types and choices.
$data = array(
	'project'  => $key,
	'statuses' => $d['statuses'],
	'fields'   => $fields,
	'records'  => array_map( fn( $r ) => array( 'id' => $r['id'], 'title' => $r['title'], 'status' => $r['status'], 'parent' => $r['parent'], 'fields' => $r['fields'] ), $d['records'] ),
);
?>
<p class="crumbs"><a href="<?php echo esc_url( $d['tracking'] ? url( 'stories', $key ) : url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a><?php if ( $d['tracking'] ) : ?> · <a href="<?php echo esc_url( url( 'stories', $key ) ); ?>"><?php esc_html_e( 'Stories', 'dispatch-theme' ); ?></a><?php endif; ?></p>
<div class="records" data-project="<?php echo esc_attr( $key ); ?>">
	<h1 class="display"><?php echo esc_html( $d['plural'] ); ?> <small class="shown" data-total="<?php echo (int) count( $d['records'] ); ?>"><?php echo esc_html( number_format_i18n( count( $d['records'] ) ) ); ?></small></h1>
	<?php if ( $d['tracking'] ) : ?>
		<p class="muted"><?php echo esc_html( $d['project']['description'] ); ?></p>
	<?php endif; ?>

	<div class="recordtools">
		<input type="search" class="recordsearch" placeholder="<?php esc_attr_e( 'Find: words in a title or any field', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'Find', 'dispatch-theme' ); ?>">
		<div class="chips statuschips" role="group" aria-label="<?php esc_attr_e( 'Status', 'dispatch-theme' ); ?>">
			<button type="button" class="chip on" data-status=""><?php esc_html_e( 'All', 'dispatch-theme' ); ?> <small><?php echo (int) count( $d['records'] ); ?></small></button>
			<?php foreach ( $d['statuses'] as $st ) : ?>
				<button type="button" class="chip" data-status="<?php echo esc_attr( $st ); ?>"><?php echo esc_html( $st ); ?> <small><?php echo (int) ( $counts[ $st ] ?? 0 ); ?></small></button>
			<?php endforeach; ?>
		</div>
		<?php if ( $cols ) : ?>
			<details class="panel recordfilters">
				<summary><?php esc_html_e( 'Filter by field', 'dispatch-theme' ); ?> <small class="nfilters"></small></summary>
				<div class="filtergrid">
					<?php foreach ( $cols as $f ) : ?>
						<label data-field="<?php echo esc_attr( $f['slug'] ); ?>" data-type="<?php echo esc_attr( $f['type'] ); ?>"><span><?php echo esc_html( $f['label'] ); ?></span>
							<?php if ( 'choice' === $f['type'] ) : ?>
								<select class="ff">
									<option value=""><?php esc_html_e( 'Any', 'dispatch-theme' ); ?></option>
									<?php foreach ( $f['choices'] as $i => $c ) : ?><option value="=<?php echo (int) $i; ?>"><?php echo esc_html( $c ); ?></option><?php endforeach; ?>
									<?php foreach ( array_slice( $f['choices'], 1, -1, true ) as $i => $c ) : ?><option value="&gt;<?php echo (int) $i; ?>"><?php /* translators: %s: a choice, like R-5 */ echo esc_html( sprintf( __( '%s or after', 'dispatch-theme' ), $c ) ); ?></option><?php endforeach; ?>
									<option value="empty"><?php esc_html_e( 'Empty', 'dispatch-theme' ); ?></option>
									<option value="set"><?php esc_html_e( 'Not empty', 'dispatch-theme' ); ?></option>
								</select>
							<?php elseif ( 'yesno' === $f['type'] ) : ?>
								<select class="ff"><option value=""><?php esc_html_e( 'Any', 'dispatch-theme' ); ?></option><option value="=Yes"><?php esc_html_e( 'Yes', 'dispatch-theme' ); ?></option><option value="=No"><?php esc_html_e( 'No', 'dispatch-theme' ); ?></option><option value="empty"><?php esc_html_e( 'Empty', 'dispatch-theme' ); ?></option></select>
							<?php elseif ( in_array( $f['type'], array( 'number', 'date' ), true ) ) : ?>
								<span class="range"><input class="ff" data-bound="min" inputmode="<?php echo 'number' === $f['type'] ? 'decimal' : 'numeric'; ?>" placeholder="<?php esc_attr_e( 'from', 'dispatch-theme' ); ?>"><input class="ff" data-bound="max" inputmode="<?php echo 'number' === $f['type'] ? 'decimal' : 'numeric'; ?>" placeholder="<?php esc_attr_e( 'to', 'dispatch-theme' ); ?>"></span>
							<?php else : ?>
								<input class="ff" placeholder="<?php esc_attr_e( 'contains', 'dispatch-theme' ); ?>">
							<?php endif; ?>
						</label>
					<?php endforeach; ?>
				</div>
				<p><button type="button" class="button small clearfilters"><?php esc_html_e( 'Clear filters', 'dispatch-theme' ); ?></button></p>
			</details>
			<details class="panel recordcolumns">
				<summary><?php esc_html_e( 'Columns', 'dispatch-theme' ); ?></summary>
				<div class="filtergrid">
					<?php foreach ( $cols as $i => $f ) : ?>
						<label class="check"><input type="checkbox" value="<?php echo esc_attr( $f['slug'] ); ?>"<?php checked( $i < 6 ); ?>> <?php echo esc_html( $f['label'] ); ?></label>
					<?php endforeach; ?>
				</div>
			</details>
		<?php endif; ?>
		<a class="button small" href="<?php echo esc_url( add_query_arg( 'csv', '1', url( 'records', $key ) ) ); ?>"><?php esc_html_e( 'Download CSV', 'dispatch-theme' ); ?></a>
	</div>

	<?php if ( ! $d['records'] ) : ?>
		<p class="muted"><?php
			/* translators: %s: what the project calls a record, like item */
			echo esc_html( sprintf( __( 'No %s yet. Add one below, or an agent adds one with the record tool.', 'dispatch-theme' ), $type_lc ) );
		?></p>
	<?php else : ?>
		<div class="tablewrap">
			<table class="recordtable">
				<thead><tr>
					<th class="ph" aria-label="<?php esc_attr_e( 'Photo', 'dispatch-theme' ); ?>"></th>
					<th data-sort="number"><button type="button">#</button></th>
					<th data-sort="title"><button type="button"><?php esc_html_e( 'Title', 'dispatch-theme' ); ?></button></th>
					<th data-sort="status"><button type="button"><?php esc_html_e( 'Status', 'dispatch-theme' ); ?></button></th>
					<?php foreach ( $cols as $i => $f ) : ?>
						<th data-sort="<?php echo esc_attr( $f['slug'] ); ?>" data-col="<?php echo esc_attr( $f['slug'] ); ?>"<?php echo $i >= 6 ? ' hidden' : ''; ?>><button type="button"><?php echo esc_html( $f['label'] ); ?></button></th>
					<?php endforeach; ?>
					<th data-sort="files"><button type="button"><?php esc_html_e( 'Files', 'dispatch-theme' ); ?></button></th>
				</tr></thead>
				<tbody>
					<?php foreach ( $d['records'] as $r ) : ?>
						<?php $rf = (array) $r['fields']; ?>
						<tr data-id="<?php echo esc_attr( $r['id'] ); ?>" data-files="<?php echo (int) $r['files']; ?>">
							<td class="ph"><?php if ( ! empty( $r['thumb'] ) ) : ?><a href="<?php echo esc_url( url( 'record', $key, $r['id'] ) ); ?>" tabindex="-1"><img src="<?php echo esc_url( $r['thumb'] ); ?>" alt="" loading="lazy" width="48" height="48"></a><?php endif; ?></td>
							<td class="num muted"><?php echo esc_html( $r['id'] ); ?></td>
							<td class="title"><a href="<?php echo esc_url( url( 'record', $key, $r['id'] ) ); ?>"><?php echo esc_html( $r['title'] ); ?></a><?php if ( $r['parent'] ) : ?> <small class="muted"><?php /* translators: %s: the record it sits under, like R3 */ echo esc_html( sprintf( __( 'in %s', 'dispatch-theme' ), $r['parent'] ) ); ?></small><?php endif; ?><?php if ( ! empty( $r['under_it'] ) ) : ?> <small class="muted"><?php /* translators: %d: how many records sit under this one */ echo esc_html( sprintf( _n( '%d under it', '%d under it', $r['under_it'], 'dispatch-theme' ), $r['under_it'] ) ); ?></small><?php endif; ?></td>
							<td><span class="pill"><?php echo esc_html( $r['status'] ); ?></span></td>
							<?php foreach ( $cols as $i => $f ) : ?>
								<?php $v = (string) ( $rf[ $f['slug'] ] ?? '' ); ?>
								<td data-col="<?php echo esc_attr( $f['slug'] ); ?>"<?php echo $i >= 6 ? ' hidden' : ''; ?><?php echo 'number' === $f['type'] ? ' class="n"' : ''; ?>><?php
								if ( 'link' === $f['type'] && '' !== $v ) {
									foreach ( explode( "\n", $v ) as $j => $link ) {
										echo $j ? ' ' : '';
										echo '<a href="' . esc_url( $link ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( (string) wp_parse_url( $link, PHP_URL_HOST ) ) . '</a>';
									}
								} else {
									echo esc_html( mb_strlen( $v ) > 80 ? mb_substr( $v, 0, 79 ) . '…' : $v );
								}
								?></td>
							<?php endforeach; ?>
							<td class="n"><?php echo $r['files'] ? (int) $r['files'] : ''; ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<p class="muted nomatch" hidden><?php esc_html_e( 'Nothing matches. Clear a filter to see more.', 'dispatch-theme' ); ?></p>
	<?php endif; ?>

	<?php if ( ! $d['read_only'] ) : ?>
		<details class="panel adder"<?php echo $d['records'] ? '' : ' open'; ?>>
			<summary class="display"><?php /* translators: %s: what the project calls a record, like Item */ echo esc_html( sprintf( __( 'New %s', 'dispatch-theme' ), $type_lc ) ); ?></summary>
			<form data-tool="record" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key ) ) ); ?>" data-then="<?php echo esc_attr( home_url( "/p/$key/records/{id}/" ) ); ?>">
				<label><?php esc_html_e( 'Title', 'dispatch-theme' ); ?> <input name="title" required maxlength="200" placeholder="<?php esc_attr_e( 'What it is, in a line', 'dispatch-theme' ); ?>"></label>
				<div class="row">
					<label><?php esc_html_e( 'Status', 'dispatch-theme' ); ?>
						<select name="status"><?php foreach ( $d['statuses'] as $st ) : ?><option><?php echo esc_html( $st ); ?></option><?php endforeach; ?></select>
					</label>
					<label><?php esc_html_e( 'Under', 'dispatch-theme' ); ?> <input name="parent" placeholder="<?php esc_attr_e( 'R3 (optional)', 'dispatch-theme' ); ?>" style="width:10em"></label>
				</div>
				<label><?php esc_html_e( 'First note', 'dispatch-theme' ); ?> <textarea name="note" rows="3" placeholder="<?php esc_attr_e( 'Optional', 'dispatch-theme' ); ?>"></textarea></label>
				<p class="error bad" hidden></p>
				<button type="submit" class="button"><?php esc_html_e( 'Add', 'dispatch-theme' ); ?></button>
				<span class="muted small"><?php esc_html_e( 'Its page opens next, for photos and fields.', 'dispatch-theme' ); ?></span>
			</form>
		</details>
	<?php endif; ?>

	<?php if ( $d['can_set'] ) : ?>
		<details class="panel recordsettings">
			<summary class="display"><?php /* translators: %s: what the project calls its records, like Items */ echo esc_html( sprintf( __( 'Set up %s', 'dispatch-theme' ), $d['plural'] ) ); ?></summary>
			<form class="settingsform" data-project="<?php echo esc_attr( $key ); ?>">
				<div class="row">
					<label><?php esc_html_e( 'One is called', 'dispatch-theme' ); ?> <input name="type" value="<?php echo esc_attr( $d['type'] ); ?>" maxlength="40" style="width:10em"></label>
					<label class="check"><input type="checkbox" name="tracking"<?php checked( $d['tracking'] ); ?>> <?php echo esc_html( sprintf( /* translators: %s: what the project calls its records, like Items */ __( 'Open the project on its %s (its stories are a click away)', 'dispatch-theme' ), $d['plural'] ) ); ?></label>
				</div>
				<label><?php esc_html_e( 'Statuses, in order, one a line', 'dispatch-theme' ); ?> <textarea name="statuses" rows="<?php echo (int) max( 3, count( $d['statuses'] ) + 1 ); ?>"><?php echo esc_textarea( implode( "\n", $d['statuses'] ) ); ?></textarea></label>
				<p class="small muted"><?php esc_html_e( 'Fields: renaming one keeps its values; Remove takes it off with its values. A choice field\'s choices go in order, comma-separated: filters like "R-5 or after" go by that order.', 'dispatch-theme' ); ?></p>
				<table class="fieldtable">
					<thead><tr><th><?php esc_html_e( 'Field', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Type', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Choices', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Remove', 'dispatch-theme' ); ?></th></tr></thead>
					<tbody>
						<?php foreach ( array_merge( $fields, array_fill( 0, 3, null ) ) as $f ) : ?>
							<tr data-was="<?php echo esc_attr( $f['label'] ?? '' ); ?>">
								<td><input class="flabel" value="<?php echo esc_attr( $f['label'] ?? '' ); ?>" maxlength="80" placeholder="<?php echo $f ? '' : esc_attr__( 'New field', 'dispatch-theme' ); ?>"></td>
								<td><select class="ftype"><?php foreach ( $types as $t => $tl ) : ?><option value="<?php echo esc_attr( $t ); ?>"<?php selected( $t, $f['type'] ?? 'text' ); ?>><?php echo esc_html( $tl ); ?></option><?php endforeach; ?></select></td>
								<td><input class="fchoices" value="<?php echo esc_attr( implode( ', ', $f['choices'] ?? array() ) ); ?>" placeholder="<?php esc_attr_e( 'For a choice', 'dispatch-theme' ); ?>"></td>
								<td><?php if ( $f ) : ?><input type="checkbox" class="fremove" aria-label="<?php esc_attr_e( 'Remove', 'dispatch-theme' ); ?>"><?php endif; ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<p class="error bad" hidden></p>
				<button type="submit" class="button"><?php esc_html_e( 'Save', 'dispatch-theme' ); ?></button>
			</form>
		</details>
	<?php endif; ?>
	<script type="application/json" class="recorddata"><?php echo wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP ); ?></script>
</div>
