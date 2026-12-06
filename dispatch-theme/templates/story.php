<?php
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$s     = $d['story'];
$facts = array_filter( array(
	__( 'Type', 'dispatch-theme' )            => $s['type'],
	/* translators: 1: the points, 2: high, medium or low */
	__( 'Points', 'dispatch-theme' )          => null === $s['points'] ? null : ( $s['confidence'] ? sprintf( __( '%1$s (%2$s confidence)', 'dispatch-theme' ), $s['points'], $s['confidence'] ) : (string) $s['points'] ),
	__( 'Why that size', 'dispatch-theme' )   => $s['estimate_reason'],
	__( 'Working time', 'dispatch-theme' )    => minutes( $s['working_minutes'] ) . ( $s['low_bound'] ? ' ' . __( '(a low bound: the clock missed some work)', 'dispatch-theme' ) : '' ),
	__( 'Busy', 'dispatch-theme' )            => null === ( $s['busy_minutes'] ?? null ) ? null : minutes( $s['busy_minutes'] ) . ( $s['tokens']['busy_stretches'] < $s['tokens']['stretches'] ? ' ' . __( '(some stretches not measured)', 'dispatch-theme' ) : '' ),
	__( 'Start to finish', 'dispatch-theme' ) => wall_line( $s['wall_clock'] ?? null ),
	__( 'Assigned to', 'dispatch-theme' )     => $s['assigned_to'],
	// DSP-160: a subagent's work, and the session it worked for.
	__( 'Helper', 'dispatch-theme' )          => $s['helper'] ?? null ? sprintf(
		in_array( $s['status'], array( 'review', 'done' ), true )
			/* translators: 1: the helper's name, 2: the session it worked for */
			? __( 'Done by helper %1$s, for %2$s', 'dispatch-theme' )
			/* translators: 1: the helper's name, 2: the session it worked for */
			: __( 'Worked on by helper %1$s, for %2$s', 'dispatch-theme' ),
		$s['helper']['name'], $s['helper']['for'] ) : null,
	/* translators: 1: who holds it, 2: since when */
	__( 'Held by', 'dispatch-theme' )         => $s['claim'] ? sprintf( __( '%1$s, since %2$s', 'dispatch-theme' ), whose( $s['claim']['agent'], $s['claim']['user'] ), when( $s['claim']['since'] ) ) : null,
	__( 'Queue place', 'dispatch-theme' )     => in_array( $s['status'], array( 'done', 'wontdo' ), true ) ? null : $s['order'],
	__( 'Tokens', 'dispatch-theme' )          => tokens( $s ),
	// DSP-119: the reviewers' stretches, beside the dev's, and both together.
	__( 'Reviews', 'dispatch-theme' )         => $s['review']['count'] ? sprintf(
		/* translators: 1: how many reviews, 2: their time, 3: " (N still open)" or nothing, 4: their tokens */
		_n( '%1$d review, %2$s%3$s; tokens: %4$s', '%1$d reviews, %2$s%3$s; tokens: %4$s', $s['review']['count'], 'dispatch-theme' ),
		$s['review']['count'], minutes( $s['review']['minutes'] ),
		/* translators: %d: how many reviews are still open */
		$s['review']['open'] ? ' ' . sprintf( __( '(%d still open)', 'dispatch-theme' ), $s['review']['open'] ) : '',
		$s['review']['tokens'] ? token_line( $s['review']['tokens'] ) : __( 'not measured', 'dispatch-theme' ) ) : null,
	/* translators: %s: a number of tokens */
	__( 'Dev and review', 'dispatch-theme' )  => $s['review']['count'] ? minutes( $s['total']['minutes'] ) . ( null !== $s['total']['tokens'] ? ', ' . sprintf( __( '%s tokens in all', 'dispatch-theme' ), number_format_i18n( $s['total']['tokens'] ) ) : '' ) : null,
	// DSP-120: the test runs the hook timed, and the last whole suite that passed, so a reviewer needn't run it again.
	__( 'Tests', 'dispatch-theme' )           => test_line( $s['tests'] ?? null ),
	// DSP-133: the work grew or shrank after it started; points above stay the first estimate.
	/* translators: 1: the size before, 2: the size after, 3: why */
	__( 'Re-scoped', 'dispatch-theme' )       => $s['rescoped'] ?? null ? sprintf( __( 're-scoped %1$s to %2$s: %3$s', 'dispatch-theme' ), $s['rescoped']['from'], $s['rescoped']['to'], $s['rescoped']['reason'] ) : null,
	// DSP-138: the size the agent that did it would have given, knowing what the work turned out to be.
	/* translators: 1: the first estimate, 2: the size in hindsight */
	__( 'Hindsight', 'dispatch-theme' )       => null === ( $s['hindsight'] ?? null ) ? null : sprintf( __( 'Estimated %1$s; in hindsight %2$s', 'dispatch-theme' ), $s['points'], $s['hindsight'] ),
	// DSP-131: how much work it really was, in the project's unit.
	__( 'Measured size', 'dispatch-theme' )   => null === ( $s['measured_size'] ?? null ) || ! ( $d['project']['measured_size'] ?? null ) ? null : size_text( $s['measured_size'], $d['project']['measured_size']['unit'] ),
	__( 'Dispatch\'s share', 'dispatch-theme' ) => dispatch_share( $s ),
	__( 'Added by', 'dispatch-theme' )        => whose( $s['created_by']['agent'], $s['created_by']['user'] ?? null ) . ', ' . when( $s['created_at'] ),
	__( 'Closed', 'dispatch-theme' )          => when( $s['closed_at'] ),
	__( 'Reviewed', 'dispatch-theme' )        => $s['self_reviewed'] ? __( 'Self-reviewed: closed by the agent that did it, not a second agent', 'dispatch-theme' ) : null,
), fn( $v ) => null !== $v && '' !== $v );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $s['project'] ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><span class="key"><?php echo esc_html( $s['key'] ); ?></span> <?php echo esc_html( $s['title'] ); ?></h1>
<?php if ( $s['parent'] ) : ?><p class="partof"><?php esc_html_e( 'Part of:', 'dispatch-theme' ); ?> <a href="<?php echo esc_url( url( 'story', $s['parent'] ) ); ?>"><?php echo esc_html( (string) $s['parent_title'] ); ?></a> <span class="muted small"><?php echo esc_html( $s['parent'] ); ?></span></p><?php endif; ?>
<p><span class="status s-<?php echo esc_attr( $s['status'] ); ?>"><?php echo esc_html( status_label( $s['status'] ) ); ?></span>
	<?php if ( $s['self_reviewed'] ) : ?><span class="flag selfreviewed" title="<?php esc_attr_e( 'Moved to Done by the agent that did it: no second agent checked it.', 'dispatch-theme' ); ?>"><?php esc_html_e( 'self-reviewed', 'dispatch-theme' ); ?></span><?php endif; ?>
	<?php if ( $s['needs_owner'] ) : ?><a class="flag" href="<?php echo esc_url( url( 'questions', $s['project'] ) ); ?>"><?php esc_html_e( 'needs you', 'dispatch-theme' ); ?></a><?php endif; ?></p>

<div class="storygrid">
	<div>
		<section class="panel known">
			<h2 class="display"><?php esc_html_e( 'What we know', 'dispatch-theme' ); ?><?php if ( $s['known'] ) : ?> <small><?php
				/* translators: 1: the version number, 2: who wrote it, 3: when, 4: what changed */
				echo esc_html( sprintf( __( 'version %1$d, %2$s, %3$s: %4$s', 'dispatch-theme' ), $s['known_version'], whose( (string) $d['known_versions'][0]['by']['agent'], $d['known_versions'][0]['by']['user'] ), when( $s['known_at'] ), $d['known_versions'][0]['note'] ) );
			?></small><?php endif; ?></h2>
			<div class="text"><?php if ( $s['known'] ) : ?><?php echo wp_kses_post( text( $s['known'] ) ); ?><?php else : ?><span class="muted"><?php esc_html_e( 'Nothing written yet. The agent working it keeps this current: the cause, the files and functions, what was tried, the traps.', 'dispatch-theme' ); ?></span><?php endif; ?></div>
			<?php $older = array_slice( $d['known_versions'], 1 ); ?>
			<?php if ( $older ) : ?>
				<details class="earlier">
					<summary><?php echo esc_html( count( $older ) . ' earlier ' . ( 1 === count( $older ) ? 'version' : 'versions' ) ); ?></summary>
					<ol class="timeline">
						<?php foreach ( $older as $v ) : ?>
							<li class="entry k-known">
								<p class="who"><b><?php /* translators: %d: the version number */ printf( esc_html__( 'version %d', 'dispatch-theme' ), (int) $v['version'] ); ?></b> · <?php echo esc_html( whose( (string) $v['by']['agent'], $v['by']['user'] ) ); ?> · <?php echo esc_html( when( $v['at'] ) ); ?> · <?php echo esc_html( (string) $v['note'] ); ?></p>
								<div class="text"><?php echo wp_kses_post( text( $v['body'] ) ); ?></div>
							</li>
						<?php endforeach; ?>
					</ol>
				</details>
			<?php endif; ?>
			<details class="adder">
				<summary class="small"><?php esc_html_e( 'Edit', 'dispatch-theme' ); ?></summary>
				<form data-tool="edit_story" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'key' => $s['key'] ) ) ); ?>">
					<label><?php esc_html_e( 'What we know', 'dispatch-theme' ); ?> <textarea name="known" rows="8" required><?php echo esc_textarea( (string) $s['known'] ); ?></textarea></label>
					<label><?php esc_html_e( 'What changed', 'dispatch-theme' ); ?> <input name="note"<?php echo $s['known'] ? ' required' : ''; ?> placeholder="<?php esc_attr_e( 'Every version is kept; say what this one changes', 'dispatch-theme' ); ?>"></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button"><?php esc_html_e( 'Save a new version', 'dispatch-theme' ); ?></button>
				</form>
			</details>
		</section>
		<section class="panel">
			<h2 class="display"><?php esc_html_e( 'What it is', 'dispatch-theme' ); ?></h2>
			<div class="text"><?php if ( $s['body'] ) : ?><?php echo wp_kses_post( text( $s['body'] ) ); ?><?php else : ?><span class="muted"><?php esc_html_e( 'No description yet; triage writes one.', 'dispatch-theme' ); ?></span><?php endif; ?></div>
		</section>
		<?php if ( 'review' === $s['status'] ) : ?>
			<section class="panel review">
				<h2 class="display"><?php esc_html_e( 'Review', 'dispatch-theme' ); ?></h2>
				<?php $reviewer = $s['assigned_to'] && 0 !== strcasecmp( $s['assigned_to'], (string) ( $s['claim']['agent'] ?? '' ) ) ? $s['assigned_to'] : ''; ?>
				<p class="small"><?php
					/* translators: %s: the reviewer's name */
					echo '' !== $reviewer ? wp_kses( sprintf( __( 'To be reviewed by <b>%s</b>: only that agent or the owner moves it to Done.', 'dispatch-theme' ), esc_html( $reviewer ) ), INLINE ) : esc_html__( 'Anyone but its author reviews it; the owner or lead can name a reviewer with assign.', 'dispatch-theme' );
				?></p>
				<?php if ( '' !== ( $d['checklist'] ?? '' ) ) : ?>
					<p class="muted small"><?php esc_html_e( 'The checklist, from the rules doc:', 'dispatch-theme' ); ?></p>
					<div class="checklist"><?php echo esc_html( $d['checklist'] ); ?></div>
				<?php endif; ?>
			</section>
		<?php endif; ?>
		<?php if ( ! empty( $s['blocked_by'] ) || ! empty( $s['blocks'] ) ) : ?>
			<section class="panel waits">
				<h2 class="display"><?php esc_html_e( 'Waits on', 'dispatch-theme' ); ?></h2>
				<?php if ( $s['blocked_by'] ) : ?>
					<ul>
						<?php foreach ( $s['blocked_by'] as $b ) : ?>
							<li class="<?php echo $b['open'] ? 'open' : 'finished'; ?>"><a href="<?php echo esc_url( url( 'story', $b['key'] ) ); ?>"><?php echo esc_html( $b['key'] ); ?></a> <?php echo esc_html( $b['title'] ); ?> <span class="status s-<?php echo esc_attr( $b['status'] ); ?>"><?php echo esc_html( status_label( $b['status'] ) ); ?></span></li>
						<?php endforeach; ?>
					</ul>
					<?php $open = array_filter( $s['blocked_by'], fn( $b ) => $b['open'] ); ?>
					<p class="muted small"><?php echo esc_html( $open ? _n( 'It can\'t be started until that one is finished.', 'It can\'t be started until those are finished.', count( $open ), 'dispatch-theme' ) : __( 'All finished: it can be started.', 'dispatch-theme' ) ); ?></p>
				<?php else : ?><p class="muted small"><?php esc_html_e( 'Nothing.', 'dispatch-theme' ); ?></p><?php endif; ?>
				<?php if ( $s['blocks'] ) : ?>
					<p class="small"><?php
						/* translators: %s: links to the stories that wait on this one */
						echo wp_kses( sprintf( __( 'Waiting on this: %s', 'dispatch-theme' ), implode( ', ', array_map( fn( $k ) => '<a href="' . esc_url( url( 'story', $k ) ) . '">' . esc_html( $k ) . '</a>', $s['blocks'] ) ) ), INLINE );
					?></p>
				<?php endif; ?>
			</section>
		<?php endif; ?>
		<?php if ( ! empty( $s['downloads'] ) ) : // the files it asked the owner for (DSP-159) ?>
			<?php $dl_said = array( 'open' => 'waiting', 'downloaded' => 'Downloaded', 'wont_get' => "Won't get", 'withdrawn' => 'Withdrawn' ); ?>
			<section class="panel waits downloadsof">
				<h2 class="display"><?php esc_html_e( 'Downloads', 'dispatch-theme' ); ?></h2>
				<ul>
					<?php foreach ( $s['downloads'] as $dl ) : ?>
						<li class="<?php echo 'open' === $dl['status'] ? 'open' : 'finished'; ?>"><a href="<?php echo esc_url( url( 'downloads', $s['project'] ) . '#q-' . $dl['id'] ); ?>">Q<?php echo (int) $dl['id']; ?></a> <?php echo esc_html( $dl['what'] ); ?>
							<span class="tag"><?php echo esc_html( $dl_said[ $dl['status'] ] ?? $dl['status'] ); ?></span>
							<?php if ( 'downloaded' === $dl['status'] ) : ?><span class="muted small"><?php /* translators: %s: where the owner put the file */ echo esc_html( sprintf( __( 'put at %s', 'dispatch-theme' ), (string) $dl['answer'] ) ); ?></span><?php endif; ?></li>
					<?php endforeach; ?>
				</ul>
				<?php if ( array_filter( $s['downloads'], fn( $dl ) => 'open' === $dl['status'] ) ) : ?><p class="muted small"><?php echo esc_html( _n( 'It waits until the owner downloads it.', 'It waits until the owner downloads them.', count( $s['downloads'] ), 'dispatch-theme' ) ); ?></p><?php endif; ?>
			</section>
		<?php endif; ?>
		<?php if ( ! empty( $s['links'] ) ) : ?>
			<section class="panel links">
				<h2 class="display"><?php esc_html_e( 'The work', 'dispatch-theme' ); ?></h2>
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
			<h2 class="display"><?php esc_html_e( 'Files', 'dispatch-theme' ); ?></h2>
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
				<summary class="small"><?php /* translators: %s: the largest size, like 10 MB */ echo esc_html( sprintf( __( 'Attach a screenshot or log (private, %s at most)', 'dispatch-theme' ), \Dispatch\Service\Attachments::size( \Dispatch\Service\Attachments::MAX_BYTES ) ) ); ?></summary>
				<form method="post" enctype="multipart/form-data">
					<?php wp_nonce_field( "dispatch_attach_{$s['key']}" ); ?>
					<input type="hidden" name="dispatch_form" value="attach">
					<input type="file" name="file" required>
					<label><?php esc_html_e( 'What it shows', 'dispatch-theme' ); ?> <input name="body" required placeholder="<?php esc_attr_e( 'The crash on start, after the update', 'dispatch-theme' ); ?>"></label>
					<button type="submit" class="button"><?php esc_html_e( 'Attach it', 'dispatch-theme' ); ?></button>
				</form>
			</details>
		</section>
		<?php if ( isset( $s['pieces'] ) ) : ?>
			<section class="panel">
				<h2 class="display"><?php esc_html_e( 'Pieces', 'dispatch-theme' ); ?> <small><?php
					/* translators: %d: the pieces' points */
					echo esc_html( sprintf( __( '%d points', 'dispatch-theme' ), $s['pieces_points'] ) );
					/* translators: %d: how many pieces aren't sized */
					echo $s['pieces_unsized'] ? esc_html( sprintf( __( ', %d not sized', 'dispatch-theme' ), $s['pieces_unsized'] ) ) : '';
				?></small></h2>
				<table>
					<?php foreach ( $s['pieces'] as $piece ) : ?>
						<tr><td><a href="<?php echo esc_url( url( 'story', $piece['key'] ) ); ?>"><?php echo esc_html( $piece['key'] ); ?></a></td>
							<td><?php echo esc_html( $piece['title'] ); ?></td>
							<td><?php echo esc_html( status_label( $piece['status'] ) ); ?></td>
							<td><?php echo esc_html( (string) $piece['points'] ); ?></td></tr>
					<?php endforeach; ?>
				</table>
			</section>
		<?php endif; ?>
		<?php if ( 'inbox' === $s['status'] ) : ?>
			<details class="panel adder" open>
				<summary class="display"><?php esc_html_e( 'Triage', 'dispatch-theme' ); ?></summary>
				<form data-tool="triage" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'key' => $s['key'] ) ) ); ?>">
					<p class="muted small"><?php
						/* translators: %s: the link to the guide's points scale */
						echo wp_kses( sprintf( __( 'Say what done means and size it, so it can be worked. Size it against the <a href="%s">points scale</a>, not by feel or hours. Bigger than 34: break it into pieces under an epic.', 'dispatch-theme' ), esc_url( url( 'guide' ) . '#points' ) ), INLINE );
					?></p>
					<label><?php esc_html_e( 'What it is, and what done means', 'dispatch-theme' ); ?> <textarea name="body" rows="5" required><?php echo esc_textarea( (string) $s['body'] ); ?></textarea></label>
					<div class="row">
						<label><?php esc_html_e( 'Type', 'dispatch-theme' ); ?> <select name="type"><?php foreach ( \Dispatch\Service\Stories::TYPES as $t ) : ?><option<?php selected( $t, $s['type'] ); ?>><?php echo esc_html( $t ); ?></option><?php endforeach; ?></select></label>
						<label><?php esc_html_e( 'Points', 'dispatch-theme' ); ?> <select name="points"><option value=""><?php esc_html_e( 'none (an epic)', 'dispatch-theme' ); ?></option><?php foreach ( \Dispatch\Service\Estimates::POINTS as $pt ) : ?><option<?php selected( '3', $pt ); ?>><?php echo esc_html( $pt ); ?></option><?php endforeach; ?></select></label>
						<label><?php esc_html_e( 'Confidence', 'dispatch-theme' ); ?> <select name="confidence"><option><?php esc_html_e( 'low', 'dispatch-theme' ); ?></option><option selected><?php esc_html_e( 'medium', 'dispatch-theme' ); ?></option><option><?php esc_html_e( 'high', 'dispatch-theme' ); ?></option></select></label>
					</div>
					<label><?php esc_html_e( 'Why that size', 'dispatch-theme' ); ?> <input name="reason" required></label>
					<p class="error bad" hidden></p>
					<button type="submit" class="button"><?php esc_html_e( 'Triage', 'dispatch-theme' ); ?></button>
				</form>
			</details>
		<?php endif; ?>
		<?php if ( $d['moves'] ) : ?>
			<details class="panel adder">
				<summary class="display"><?php esc_html_e( 'Work on it', 'dispatch-theme' ); ?></summary>
				<?php foreach ( $d['moves'] as [ $tool, $to, $label, $fixed ] ) : ?>
					<form class="moveform" data-tool="<?php echo esc_attr( $tool ); ?>" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'key' => $s['key'] ) + $fixed ) ); ?>">
						<input name="note" placeholder="<?php echo esc_attr( 'check_in' === $tool ? __( 'Where it stands (needed)', 'dispatch-theme' ) : __( 'Note (why)', 'dispatch-theme' ) ); ?>" class="grow">
						<?php if ( current_user_can( \Dispatch\Roles::MANAGE ) ) : ?><label class="small"><input type="checkbox" name="override"> <?php esc_html_e( 'override', 'dispatch-theme' ); ?></label><?php endif; ?>
						<button type="submit" class="button small"><?php echo esc_html( $label ); ?></button>
						<span class="error bad" hidden></span>
					</form>
				<?php endforeach; ?>
			</details>
		<?php endif; ?>
		<section>
			<h2 class="display"><?php esc_html_e( 'Timeline', 'dispatch-theme' ); ?></h2>
			<?php if ( ! $s['timeline'] ) : ?><p class="muted"><?php esc_html_e( 'Nothing yet.', 'dispatch-theme' ); ?></p><?php endif; ?>
			<?php
			$entry   = function ( array $e ): void { ?>
					<li class="entry k-<?php echo esc_attr( $e['kind'] ); ?>">
						<p class="who"><b><?php echo esc_html( str_replace( '_', ' ', $e['kind'] ) ); ?></b> · <?php echo esc_html( whose( (string) $e['agent'], $e['user'] ?? null ) ); ?> · <?php echo esc_html( when( $e['at'] ) ); ?></p>
						<div class="text"><?php echo wp_kses_post( text( $e['body'] ) ); ?></div>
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
				<label><?php esc_html_e( 'Comment', 'dispatch-theme' ); ?> <textarea name="body" rows="3" required placeholder="<?php esc_attr_e( 'A question, an answer, a review remark', 'dispatch-theme' ); ?>"></textarea></label>
				<p class="error bad" hidden></p>
				<button type="submit" class="button"><?php esc_html_e( 'Add comment', 'dispatch-theme' ); ?></button>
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
					<button type="submit" class="button"><?php esc_html_e( 'Not a low bound after all', 'dispatch-theme' ); ?></button>
				<?php else : ?>
					<input type="hidden" name="low" value="yes">
					<label class="small"><?php esc_html_e( 'The clock missed work?', 'dispatch-theme' ); ?> <input name="note" required placeholder="<?php esc_attr_e( 'Reading before the check-out', 'dispatch-theme' ); ?>"></label>
					<button type="submit" class="button"><?php esc_html_e( 'Mark its time a low bound', 'dispatch-theme' ); ?></button>
				<?php endif; ?>
			</form>
		<?php endif; ?>
	</aside>
</div>
