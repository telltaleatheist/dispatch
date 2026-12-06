<?php
namespace DispatchTheme;

$s     = $d['story'];
$facts = array_filter( array(
	'Type'           => $s['type'],
	'Points'         => null === $s['points'] ? null : $s['points'] . ( $s['confidence'] ? " ({$s['confidence']} confidence)" : '' ),
	'Why that size'  => $s['estimate_reason'],
	'Working time'   => minutes( $s['working_minutes'] ) . ( $s['low_bound'] ? ' (a low bound: the clock missed some work)' : '' ),
	'Busy'           => null === ( $s['busy_minutes'] ?? null ) ? null : minutes( $s['busy_minutes'] ) . ( $s['tokens']['busy_stretches'] < $s['tokens']['stretches'] ? ' (some stretches not measured)' : '' ),
	'Start to finish'=> wall_line( $s['wall_clock'] ?? null ),
	'Assigned to'    => $s['assigned_to'],
	// DSP-160: a subagent's work, and the session it worked for.
	'Helper'         => $s['helper'] ?? null ? ( in_array( $s['status'], array( 'review', 'done' ), true ) ? 'Done' : 'Worked on' ) . ' by helper ' . $s['helper']['name'] . ', for ' . $s['helper']['for'] : null,
	'Held by'        => $s['claim'] ? whose( $s['claim']['agent'], $s['claim']['user'] ) . ', since ' . when( $s['claim']['since'] ) : null,
	'Queue place'    => in_array( $s['status'], array( 'done', 'wontdo' ), true ) ? null : $s['order'],
	'Tokens'         => tokens( $s ),
	// DSP-119: the reviewers' stretches, beside the dev's, and both together.
	'Reviews'        => $s['review']['count'] ? $s['review']['count'] . ( 1 === $s['review']['count'] ? ' review, ' : ' reviews, ' ) . minutes( $s['review']['minutes'] )
		. ( $s['review']['open'] ? ' (' . $s['review']['open'] . ' still open)' : '' ) . '; tokens: ' . ( $s['review']['tokens'] ? token_line( $s['review']['tokens'] ) : 'not measured' ) : null,
	'Dev and review' => $s['review']['count'] ? minutes( $s['total']['minutes'] ) . ( null !== $s['total']['tokens'] ? ', ' . number_format( $s['total']['tokens'] ) . ' tokens in all' : '' ) : null,
	// DSP-120: the test runs the hook timed, and the last whole suite that passed, so a reviewer needn't run it again.
	'Tests'          => test_line( $s['tests'] ?? null ),
	// DSP-133: the work grew or shrank after it started; points above stay the first estimate.
	'Re-scoped'      => $s['rescoped'] ?? null ? 're-scoped ' . $s['rescoped']['from'] . ' to ' . $s['rescoped']['to'] . ': ' . $s['rescoped']['reason'] : null,
	// DSP-138: the size the agent that did it would have given, knowing what the work turned out to be.
	'Hindsight'      => null === ( $s['hindsight'] ?? null ) ? null : 'Estimated ' . $s['points'] . '; in hindsight ' . $s['hindsight'],
	// DSP-131: how much work it really was, in the project's unit.
	'Measured size'  => null === ( $s['measured_size'] ?? null ) || ! ( $d['project']['measured_size'] ?? null ) ? null : size_text( $s['measured_size'], $d['project']['measured_size']['unit'] ),
	"Dispatch's share" => dispatch_share( $s ),
	'Added by'       => whose( $s['created_by']['agent'], $s['created_by']['user'] ?? null ) . ', ' . when( $s['created_at'] ),
	'Closed'         => when( $s['closed_at'] ),
	'Reviewed'       => $s['self_reviewed'] ? 'Self-reviewed: closed by the agent that did it, not a second agent' : null,
), fn( $v ) => null !== $v && '' !== $v );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $s['project'] ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><span class="key"><?php echo esc_html( $s['key'] ); ?></span> <?php echo esc_html( $s['title'] ); ?></h1>
<?php if ( $s['parent'] ) : ?><p class="partof">Part of: <a href="<?php echo esc_url( url( 'story', $s['parent'] ) ); ?>"><?php echo esc_html( (string) $s['parent_title'] ); ?></a> <span class="muted small"><?php echo esc_html( $s['parent'] ); ?></span></p><?php endif; ?>
<p><span class="status s-<?php echo esc_attr( $s['status'] ); ?>"><?php echo esc_html( STATUS_LABELS[ $s['status'] ] ); ?></span>
	<?php if ( $s['self_reviewed'] ) : ?><span class="flag selfreviewed" title="Moved to Done by the agent that did it: no second agent checked it.">self-reviewed</span><?php endif; ?>
	<?php if ( $s['needs_owner'] ) : ?><a class="flag" href="<?php echo esc_url( url( 'questions', $s['project'] ) ); ?>">needs you</a><?php endif; ?></p>

<div class="storygrid">
	<div>
		<section class="panel known">
			<h2 class="display">What we know<?php if ( $s['known'] ) : ?> <small>version <?php echo (int) $s['known_version']; ?>, <?php echo esc_html( whose( (string) $d['known_versions'][0]['by']['agent'], $d['known_versions'][0]['by']['user'] ) . ', ' . when( $s['known_at'] ) . ': ' . $d['known_versions'][0]['note'] ); ?></small><?php endif; ?></h2>
			<div class="text"><?php echo $s['known'] ? text( $s['known'] ) : '<span class="muted">Nothing written yet. The agent working it keeps this current: the cause, the files and functions, what was tried, the traps.</span>'; ?></div>
			<?php $older = array_slice( $d['known_versions'], 1 ); ?>
			<?php if ( $older ) : ?>
				<details class="earlier">
					<summary><?php echo esc_html( count( $older ) . ' earlier ' . ( 1 === count( $older ) ? 'version' : 'versions' ) ); ?></summary>
					<ol class="timeline">
						<?php foreach ( $older as $v ) : ?>
							<li class="entry k-known">
								<p class="who"><b>version <?php echo (int) $v['version']; ?></b> · <?php echo esc_html( whose( (string) $v['by']['agent'], $v['by']['user'] ) ); ?> · <?php echo esc_html( when( $v['at'] ) ); ?> · <?php echo esc_html( (string) $v['note'] ); ?></p>
								<div class="text"><?php echo text( $v['body'] ); ?></div>
							</li>
						<?php endforeach; ?>
					</ol>
				</details>
			<?php endif; ?>
			<details class="adder">
				<summary class="small">Edit</summary>
				<form data-tool="edit_story" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'key' => $s['key'] ) ) ); ?>">
					<label>What we know <textarea name="known" rows="8" required><?php echo esc_textarea( (string) $s['known'] ); ?></textarea></label>
					<label>What changed <input name="note"<?php echo $s['known'] ? ' required' : ''; ?> placeholder="Every version is kept; say what this one changes"></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button">Save a new version</button>
				</form>
			</details>
		</section>
		<section class="panel">
			<h2 class="display">What it is</h2>
			<div class="text"><?php echo $s['body'] ? text( $s['body'] ) : '<span class="muted">No description yet; triage writes one.</span>'; ?></div>
		</section>
		<?php if ( 'review' === $s['status'] ) : ?>
			<section class="panel review">
				<h2 class="display">Review</h2>
				<?php $reviewer = $s['assigned_to'] && 0 !== strcasecmp( $s['assigned_to'], (string) ( $s['claim']['agent'] ?? '' ) ) ? $s['assigned_to'] : ''; ?>
				<p class="small"><?php echo '' !== $reviewer ? 'To be reviewed by <b>' . esc_html( $reviewer ) . '</b>: only that agent or the owner moves it to Done.' : 'Anyone but its author reviews it; the owner or lead can name a reviewer with assign.'; ?></p>
				<?php if ( '' !== ( $d['checklist'] ?? '' ) ) : ?>
					<p class="muted small">The checklist, from the rules doc:</p>
					<div class="checklist"><?php echo esc_html( $d['checklist'] ); ?></div>
				<?php endif; ?>
			</section>
		<?php endif; ?>
		<?php if ( ! empty( $s['blocked_by'] ) || ! empty( $s['blocks'] ) ) : ?>
			<section class="panel waits">
				<h2 class="display">Waits on</h2>
				<?php if ( $s['blocked_by'] ) : ?>
					<ul>
						<?php foreach ( $s['blocked_by'] as $b ) : ?>
							<li class="<?php echo $b['open'] ? 'open' : 'finished'; ?>"><a href="<?php echo esc_url( url( 'story', $b['key'] ) ); ?>"><?php echo esc_html( $b['key'] ); ?></a> <?php echo esc_html( $b['title'] ); ?> <span class="status s-<?php echo esc_attr( $b['status'] ); ?>"><?php echo esc_html( STATUS_LABELS[ $b['status'] ] ); ?></span></li>
						<?php endforeach; ?>
					</ul>
					<?php $open = array_filter( $s['blocked_by'], fn( $b ) => $b['open'] ); ?>
					<p class="muted small"><?php echo $open ? 'It can\'t be started until ' . ( 1 === count( $open ) ? 'that one is' : 'those are' ) . ' finished.' : 'All finished: it can be started.'; ?></p>
				<?php else : ?><p class="muted small">Nothing.</p><?php endif; ?>
				<?php if ( $s['blocks'] ) : ?>
					<p class="small">Waiting on this: <?php echo implode( ', ', array_map( fn( $k ) => '<a href="' . esc_url( url( 'story', $k ) ) . '">' . esc_html( $k ) . '</a>', $s['blocks'] ) ); ?></p>
				<?php endif; ?>
			</section>
		<?php endif; ?>
		<?php if ( ! empty( $s['downloads'] ) ) : // the files it asked the owner for (DSP-159) ?>
			<?php $dl_said = array( 'open' => 'waiting', 'downloaded' => 'Downloaded', 'wont_get' => "Won't get", 'withdrawn' => 'Withdrawn' ); ?>
			<section class="panel waits downloadsof">
				<h2 class="display">Downloads</h2>
				<ul>
					<?php foreach ( $s['downloads'] as $dl ) : ?>
						<li class="<?php echo 'open' === $dl['status'] ? 'open' : 'finished'; ?>"><a href="<?php echo esc_url( url( 'downloads', $s['project'] ) . '#q-' . $dl['id'] ); ?>">Q<?php echo (int) $dl['id']; ?></a> <?php echo esc_html( $dl['what'] ); ?>
							<span class="tag"><?php echo esc_html( $dl_said[ $dl['status'] ] ?? $dl['status'] ); ?></span>
							<?php if ( 'downloaded' === $dl['status'] ) : ?><span class="muted small">put at <?php echo esc_html( (string) $dl['answer'] ); ?></span><?php endif; ?></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( array_filter( $s['downloads'], fn( $dl ) => 'open' === $dl['status'] ) ) : ?><p class="muted small">It waits until the owner downloads <?php echo 1 === count( $s['downloads'] ) ? 'it' : 'them'; ?>.</p><?php endif; ?>
			</section>
		<?php endif; ?>
		<?php if ( ! empty( $s['links'] ) ) : ?>
			<section class="panel links">
				<h2 class="display">The work</h2>
				<ul>
					<?php foreach ( $s['links'] as $l ) : ?>
						<li><span class="tag"><?php echo esc_html( $l['kind'] ); ?></span>
							<?php if ( $l['url'] ) : ?><a href="<?php echo esc_url( $l['url'] ); ?>" rel="noopener noreferrer" target="_blank"><?php echo esc_html( $l['target'] ); ?></a><?php else : ?><?php echo esc_html( $l['target'] ); ?><?php endif; ?>
							<?php if ( '' !== $l['note'] ) : ?><span class="muted"> · <?php echo esc_html( $l['note'] ); ?></span><?php endif; ?>
							<span class="muted small"> · <?php echo esc_html( $l['by'] . ', ' . when( $l['at'] ) ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			</section>
		<?php endif; ?>
		<?php
		$at_done  = isset( $_GET['attach_done'] ) ? sanitize_text_field( wp_unslash( $_GET['attach_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
		$at_error = isset( $_GET['attach_error'] ) ? sanitize_text_field( wp_unslash( $_GET['attach_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
		?>
		<section class="panel files" id="files">
			<h2 class="display">Files</h2>
			<?php if ( '' !== $at_done ) : ?><p class="good small"><?php echo esc_html( $at_done ); ?></p><?php endif; ?>
			<?php if ( '' !== $at_error ) : ?><p class="bad small"><?php echo esc_html( $at_error ); ?></p><?php endif; ?>
			<?php if ( ! empty( $s['attachments'] ) ) : // listed by name only: nothing is fetched until it is clicked ?>
				<ul>
					<?php foreach ( $s['attachments'] as $f ) : ?>
						<li><a href="<?php echo esc_url( $f['url'] ); ?>" rel="noopener noreferrer" target="_blank"><?php echo esc_html( $f['name'] ); ?></a>
							<span class="muted small"> · <?php echo esc_html( $f['size'] . ' · ' . $f['by'] . ', ' . when( $f['at'] ) ); ?></span></li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<details>
				<summary class="small">Attach a screenshot or log (private, <?php echo esc_html( \Dispatch\Service\Attachments::size( \Dispatch\Service\Attachments::MAX_BYTES ) ); ?> at most)</summary>
				<form method="post" enctype="multipart/form-data">
					<?php wp_nonce_field( "dispatch_attach_{$s['key']}" ); ?>
					<input type="hidden" name="dispatch_form" value="attach">
					<input type="file" name="file" required>
					<label>What it shows <input name="body" required placeholder="The crash on start, after the update"></label>
					<button type="submit" class="button">Attach it</button>
				</form>
			</details>
		</section>
		<?php if ( isset( $s['pieces'] ) ) : ?>
			<section class="panel">
				<h2 class="display">Pieces <small><?php echo (int) $s['pieces_points']; ?> points<?php echo $s['pieces_unsized'] ? ', ' . (int) $s['pieces_unsized'] . ' not sized' : ''; ?></small></h2>
				<table>
					<?php foreach ( $s['pieces'] as $piece ) : ?>
						<tr><td><a href="<?php echo esc_url( url( 'story', $piece['key'] ) ); ?>"><?php echo esc_html( $piece['key'] ); ?></a></td>
							<td><?php echo esc_html( $piece['title'] ); ?></td>
							<td><?php echo esc_html( STATUS_LABELS[ $piece['status'] ] ); ?></td>
							<td><?php echo esc_html( (string) $piece['points'] ); ?></td></tr>
					<?php endforeach; ?>
				</table>
			</section>
		<?php endif; ?>
		<?php if ( 'inbox' === $s['status'] ) : ?>
			<details class="panel adder" open>
				<summary class="display">Triage</summary>
				<form data-tool="triage" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'key' => $s['key'] ) ) ); ?>">
					<p class="muted small">Say what done means and size it, so it can be worked. Size it against the <a href="<?php echo esc_url( url( 'guide' ) . '#points' ); ?>">points scale</a>, not by feel or hours. Bigger than 34: break it into pieces under an epic.</p>
					<label>What it is, and what done means <textarea name="body" rows="5" required><?php echo esc_textarea( (string) $s['body'] ); ?></textarea></label>
					<div class="row">
						<label>Type <select name="type"><?php foreach ( \Dispatch\Service\Stories::TYPES as $t ) : ?><option<?php selected( $t, $s['type'] ); ?>><?php echo esc_html( $t ); ?></option><?php endforeach; ?></select></label>
						<label>Points <select name="points"><option value="">none (an epic)</option><?php foreach ( \Dispatch\Service\Estimates::POINTS as $pt ) : ?><option<?php selected( '3', $pt ); ?>><?php echo esc_html( $pt ); ?></option><?php endforeach; ?></select></label>
						<label>Confidence <select name="confidence"><option>low</option><option selected>medium</option><option>high</option></select></label>
					</div>
					<label>Why that size <input name="reason" required></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button">Triage</button>
				</form>
			</details>
		<?php endif; ?>
		<?php if ( $d['moves'] ) : ?>
			<details class="panel adder">
				<summary class="display">Work on it</summary>
				<?php foreach ( $d['moves'] as [ $tool, $to, $label, $fixed ] ) : ?>
					<form class="moveform" data-tool="<?php echo esc_attr( $tool ); ?>" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'key' => $s['key'] ) + $fixed ) ); ?>">
						<input name="note" placeholder="<?php echo esc_attr( 'check_in' === $tool ? 'Where it stands (needed)' : 'Note (why)' ); ?>" class="grow">
						<?php if ( current_user_can( \Dispatch\Roles::MANAGE ) ) : ?><label class="small"><input type="checkbox" name="override"> override</label><?php endif; ?>
						<button type="submit" class="button small"><?php echo esc_html( $label ); ?></button>
						<span class="error bad" hidden></span>
					</form>
				<?php endforeach; ?>
			</details>
		<?php endif; ?>
		<section>
			<h2 class="display">Timeline</h2>
			<?php if ( ! $s['timeline'] ) : ?><p class="muted">Nothing yet.</p><?php endif; ?>
			<?php
			$entry   = function ( array $e ): void { ?>
					<li class="entry k-<?php echo esc_attr( $e['kind'] ); ?>">
						<p class="who"><b><?php echo esc_html( str_replace( '_', ' ', $e['kind'] ) ); ?></b> · <?php echo esc_html( whose( (string) $e['agent'], $e['user'] ?? null ) ); ?> · <?php echo esc_html( when( $e['at'] ) ); ?></p>
						<div class="text"><?php echo text( $e['body'] ); ?></div>
					</li>
			<?php };
			$latest  = 6; // the rest wait behind a tap, so a long story still opens on what's new
			$earlier = count( $s['timeline'] ) > $latest + 2 ? array_slice( $s['timeline'], 0, -$latest ) : array();
			$recent  = $earlier ? array_slice( $s['timeline'], -$latest ) : $s['timeline'];
			?>
			<?php if ( $earlier ) : ?>
				<details class="earlier">
					<summary><?php echo esc_html( count( $earlier ) . ' earlier ' . ( 1 === count( $earlier ) ? 'entry' : 'entries' ) ); ?></summary>
					<ol class="timeline"><?php array_map( $entry, $earlier ); ?></ol>
				</details>
			<?php endif; ?>
			<ol class="timeline"><?php array_map( $entry, $recent ); ?></ol>
			<form class="panel" data-tool="comment" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'key' => $s['key'] ) ) ); ?>">
				<label>Comment <textarea name="body" rows="3" required placeholder="A question, an answer, a review remark"></textarea></label>
				<p class="error bad" hidden></p>
				<button type="submit" class="button">Add comment</button>
			</form>
		</section>
	</div>
	<aside class="panel facts" id="facts">
		<table>
			<?php foreach ( $facts as $label => $value ) : ?>
				<tr><th><?php echo esc_html( $label ); ?></th><td><?php echo esc_html( (string) $value ); ?></td></tr>
			<?php endforeach; ?>
		</table>
		<?php
		$lb_done  = isset( $_GET['low_bound_done'] ) ? sanitize_text_field( wp_unslash( $_GET['low_bound_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
		$lb_error = isset( $_GET['low_bound_error'] ) ? sanitize_text_field( wp_unslash( $_GET['low_bound_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
		?>
		<?php if ( '' !== $lb_done ) : ?><p class="good small"><?php echo esc_html( $lb_done ); ?></p><?php endif; ?>
		<?php if ( '' !== $lb_error ) : ?><p class="bad small"><?php echo esc_html( $lb_error ); ?></p><?php endif; ?>
		<?php if ( $d['can_mark'] && 'done' === $s['status'] && null !== $s['working_minutes'] ) : // DSP-42 ?>
			<form method="post" class="lowbound">
				<?php wp_nonce_field( "dispatch_low_bound_{$s['key']}" ); ?>
				<input type="hidden" name="dispatch_form" value="low_bound">
				<?php if ( $s['low_bound'] ) : ?>
					<input type="hidden" name="low" value="no">
					<button type="submit" class="button">Not a low bound after all</button>
				<?php else : ?>
					<input type="hidden" name="low" value="yes">
					<label class="small">The clock missed work? <input name="note" required placeholder="Reading before the check-out"></label>
					<button type="submit" class="button">Mark its time a low bound</button>
				<?php endif; ?>
			</form>
		<?php endif; ?>
	</aside>
</div>
