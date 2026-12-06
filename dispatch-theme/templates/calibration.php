<?php
/** How long each size of story really takes (DSP-42): the figures per size once there are enough, and the list. */
namespace DispatchTheme;

$key = $d['project']['key'];
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display">Calibration</h1>
<p class="muted"><?php echo esc_html( $d['note'] ); ?></p>
<?php if ( $d['rescoped'] || null !== $d['misestimated'] ) : ?>
	<p class="muted"><?php echo esc_html( rescope_line( $d['rescoped'], $d['misestimated'] ) ); ?></p>
<?php endif; ?>
<?php if ( $d['sizes'] ) : ?>
	<table class="panel calibration">
		<tr><th>Points</th><th>Timed</th><th>Left out</th><th>Median</th><th>85% within</th></tr>
		<?php foreach ( $d['sizes'] as $z ) : ?>
			<tr><td><?php echo (int) $z['points']; ?></td><td><?php echo (int) $z['timed']; ?></td><td><?php echo (int) $z['left_out']; ?></td>
				<?php foreach ( array( 'median_minutes', 'p85_minutes' ) as $f ) : ?>
					<td><?php
					if ( null !== $z[ $f ] ) {
						echo esc_html( minutes( $z[ $f ] ) );
					} elseif ( $z['fitted'] ) {
						echo esc_html( minutes( $z['fitted'][ $f ] ) ) . ' <span class="muted small">from the curve</span>';
					} else {
						echo '<span class="muted">too few</span>';
					}
					?></td>
				<?php endforeach; ?></tr>
		<?php endforeach; ?>
	</table>
	<?php if ( $d['curve'] ) : ?>
		<p class="muted small">The curve, fitted across every size on the logarithms from <?php echo (int) $d['curve']['from']; ?> timed stories:
			about <?php echo esc_html( (string) $d['curve']['minutes_at_1_point'] ); ?> minutes at 1 point, times points to the power <?php echo esc_html( (string) $d['curve']['exponent'] ); ?>.
			A size uses it until it has <?php echo (int) \Dispatch\Service\Calibration::MIN_PER_SIZE; ?> timed stories of its own.</p>
	<?php endif; ?>
	<p class="forecast muted small"><?php echo esc_html( $d['forecast']['note'] ); ?></p>
	<?php endif; ?>
	<?php if ( $d['bias']['lines'] ) : ?>
		<h2 id="bias">How estimates miss</h2>
		<p class="muted small">Hindsight over the first estimate (the re-scoped size where the work grew), as a geometric mean, for finished stories with hindsight; a group shows from <?php echo (int) \Dispatch\Service\Calibration::BIAS_MIN; ?> stories.</p>
		<ul class="bias"><?php foreach ( $d['bias']['lines'] as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
	<?php endif; ?>
	<?php if ( $d['by_hindsight']['sizes'] ) : ?>
		<h2 id="hindsight">By hindsight size</h2>
		<p class="muted small">The same timed stories at the size their agent would have given knowing the work (<?php echo (int) $d['by_hindsight']['stories']; ?> have it).</p>
		<table class="panel hindsight">
			<tr><th>Points in hindsight</th><th>Timed</th><th>Median</th><th>85% within</th></tr>
			<?php foreach ( $d['by_hindsight']['sizes'] as $z ) : ?>
				<tr><td><?php echo (int) $z['points']; ?></td><td><?php echo (int) $z['timed']; ?></td>
					<?php foreach ( array( 'median_minutes', 'p85_minutes' ) as $f ) : ?>
						<td><?php
						if ( null !== $z[ $f ] ) {
							echo esc_html( minutes( $z[ $f ] ) );
						} elseif ( $z['fitted'] ) {
							echo esc_html( minutes( $z['fitted'][ $f ] ) ) . ' <span class="muted small">from the curve</span>';
						} else {
							echo '<span class="muted">too few</span>';
						}
						?></td>
					<?php endforeach; ?></tr>
			<?php endforeach; ?>
		</table>
	<?php endif; ?>
	<?php if ( $d['sizes'] ) : ?>
	<?php if ( $d['measured'] ) : $m = $d['measured']; ?>
		<h2 id="measured">Measured size</h2>
		<p class="muted small">In <?php echo esc_html( $m['unit'] ); ?><?php echo '' !== $m['how'] ? ', counted as: ' . esc_html( $m['how'] ) : ''; ?>. The rate is per hour of the project's wall clock; the finish date is the size left at the pace so far, with the range from the slower and faster weeks.</p>
		<p class="measured"><?php echo esc_html( measured_line( $m ) ); ?></p>
		<?php echo burndown_svg( $m ); // built from numbers and escaped text ?>
	<?php endif; ?>
	<h2>Wall clock per size</h2>
	<p class="muted small">From first claim to close, the time waiting for review and Blocked left out, and the time it waited on its own tests counted in: how long a story of each size takes on the calendar.</p>
	<p class="projectwall">The project's wall clock so far: <?php echo esc_html( minutes( $d['wall_clock']['minutes'] ) ); ?>, every agent's work, reviews and waits on tests, with time spent at once counted once.</p>
	<table class="panel wallclock">
		<tr><th>Points</th><th>Stories</th><th>Median</th><th>Average</th></tr>
		<?php foreach ( $d['sizes'] as $z ) : ?>
			<?php if ( $z['wall'] ) : ?>
				<tr><td><?php echo (int) $z['points']; ?></td><td><?php echo (int) $z['wall']['stories']; ?></td>
					<td><?php echo esc_html( minutes( $z['wall']['median_minutes'] ) ); ?></td><td><?php echo esc_html( minutes( $z['wall']['average_minutes'] ) ); ?></td></tr>
			<?php endif; ?>
		<?php endforeach; ?>
	</table>
	<h2>Waiting, apart from working time</h2>
	<?php $rw = $d['waiting']['review']; ?>
	<?php if ( null !== $rw['average_minutes'] ) : ?>
		<p class="reviewwait">Reviews wait <?php echo esc_html( minutes( $rw['average_minutes'] ) ); ?> on average before someone moves the story on (<?php echo (int) $rw['finished']; ?> finished waits).</p>
	<?php endif; ?>
	<table class="panel">
		<tr><th>Waiting on</th><th>Finished waits</th><th>Average</th><th>Median</th><th>85% within</th><th>Still waiting</th></tr>
		<?php foreach ( array( 'review' => 'Review (until someone moved it on)', 'owner' => 'The owner (questions answered)' ) as $k => $label ) : ?>
			<?php $w = $d['waiting'][ $k ]; ?>
			<tr><td><?php echo esc_html( $label ); ?></td><td><?php echo (int) $w['finished']; ?></td>
				<td><?php echo null === $w['average_minutes'] ? '<span class="muted">none yet</span>' : esc_html( minutes( $w['average_minutes'] ) ); ?></td>
				<td><?php echo null === $w['median_minutes'] ? '<span class="muted">none yet</span>' : esc_html( minutes( $w['median_minutes'] ) ); ?></td>
				<td><?php echo null === $w['p85_minutes'] ? '<span class="muted">none yet</span>' : esc_html( minutes( $w['p85_minutes'] ) ); ?></td>
				<td><?php echo (int) $w['still_waiting']; ?></td></tr>
		<?php endforeach; ?>
	</table>
	<h2>Tokens per point</h2>
	<p class="muted small">Weighed by price, in <?php echo esc_html( $d['tokens']['unit'] ); ?>. Never the raw total: cached reads would swamp it.
		<?php if ( $d['tokens']['priced_as_5_minute'] ) : ?>
			<?php echo (int) $d['tokens']['priced_as_5_minute']; ?> older stretches didn't say which cache they wrote to, so their cache writes are priced at the 5-minute rate and may be undercounted.
		<?php endif; ?></p>
	<?php if ( $d['tokens']['by_type'] ) : ?>
		<table class="panel">
			<tr><th>By type</th><th>Stories</th><th>Per point</th></tr>
			<?php foreach ( $d['tokens']['by_type'] as $t ) : ?>
				<tr><td><?php echo esc_html( $t['type'] ); ?></td><td><?php echo (int) $t['stories']; ?></td><td><?php echo esc_html( number_format( (int) $t['per_point'] ) ); ?></td></tr>
			<?php endforeach; ?>
			<tr><th>By agent</th><th>Stories</th><th>Per point</th></tr>
			<?php foreach ( $d['tokens']['by_agent'] as $t ) : ?>
				<tr><td><?php echo esc_html( $t['agent'] ); ?></td><td><?php echo (int) $t['stories']; ?></td><td><?php echo esc_html( number_format( (int) $t['per_point'] ) ); ?></td></tr>
			<?php endforeach; ?>
		</table>
	<?php else : ?>
		<p class="muted">No finished story has measured tokens yet.</p>
	<?php endif; ?>
	<?php if ( ! empty( $d['overhead'] ) ) : // DSP-184: the lead's coordinating, apart from the stories' figures ?>
		<p class="small overhead"><b>Overhead</b>, apart from every figure here and the forecast: <?php echo esc_html( sprintf( '%s on %d overhead %s, %s tokens.', minutes( $d['overhead']['minutes'] ), $d['overhead']['cards'], 1 === $d['overhead']['cards'] ? 'card' : 'cards', number_format( $d['overhead']['tokens'] ) ) ); ?></p>
	<?php endif; ?>
	<h2>Reviews beside the work</h2>
	<p class="muted small">Review stretches (check_out with review: true), by story type, beside the dev's working time and tokens. Reviews are never required.</p>
	<?php if ( $d['reviews'] ) : ?>
		<table class="panel">
			<tr><th>Type</th><th>Reviewed</th><th>Reviews</th><th>Minutes a point: dev / review</th><th>Tokens a point: dev / review</th><th>Review's share of tokens</th></tr>
			<?php foreach ( $d['reviews'] as $r ) : ?>
				<tr><td><?php echo esc_html( $r['type'] ); ?></td>
					<td><?php echo (int) $r['reviewed'] . ' of ' . (int) $r['stories']; ?></td>
					<td><?php echo (int) $r['reviews']; ?></td>
					<td><?php echo esc_html( number_format( (int) $r['dev_minutes_per_point'] ) . ' / ' . number_format( (int) $r['review_minutes_per_point'] ) ); ?></td>
					<td><?php echo esc_html( number_format( (int) $r['dev_tokens_per_point'] ) . ' / ' . number_format( (int) $r['review_tokens_per_point'] ) ); ?></td>
					<td><?php echo null === $r['review_share'] ? '<span class="muted">none measured</span>' : esc_html( round( 100 * $r['review_share'] ) . '%' ); ?></td></tr>
			<?php endforeach; ?>
		</table>
	<?php else : ?>
		<p class="muted">No finished story with points yet.</p>
	<?php endif; ?>
	<h2>Test time</h2>
	<p class="muted small">The test runs the hook found in each stretch's transcript, timed from the call to its result, by story type: minutes a point running tests, in dev and in review, beside the working minutes a point.</p>
	<?php if ( $d['tests'] ) : ?>
		<table class="panel">
			<tr><th>Type</th><th>Tested</th><th>Runs a story</th><th>Whole-suite runs</th><th>Test minutes a point: dev / review</th><th>Working minutes a point</th></tr>
			<?php foreach ( $d['tests'] as $r ) : ?>
				<tr><td><?php echo esc_html( $r['type'] ); ?></td>
					<td><?php echo (int) $r['tested'] . ' of ' . (int) $r['stories']; ?></td>
					<td><?php echo esc_html( (string) $r['runs_per_story'] ); ?></td>
					<td><?php echo (int) $r['whole_runs']; ?></td>
					<td><?php echo esc_html( $r['test_minutes_per_point'] . ' / ' . $r['review_test_minutes_per_point'] ); ?></td>
					<td><?php echo esc_html( (string) $r['working_minutes_per_point'] ); ?></td></tr>
			<?php endforeach; ?>
		</table>
	<?php else : ?>
		<p class="muted">No finished story has measured test runs yet.</p>
	<?php endif; ?>
	<h2>The finished stories</h2>
	<table class="panel">
		<tr><th>Story</th><th>Points</th><th>Time</th><th></th></tr>
		<?php foreach ( $d['stories'] as $s ) : ?>
			<tr><td><a href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['key'] ); ?></a> <?php echo esc_html( $s['title'] ); ?></td>
				<td><?php echo (int) $s['points']; ?><?php if ( $s['rescoped'] ) : ?> <span class="muted small">re-scoped from <?php echo (int) $s['estimated']; ?></span><?php endif; ?></td>
				<td><?php echo esc_html( minutes( $s['minutes'] ) ); ?> <span class="muted small"><?php echo esc_html( $s['measure'] ); ?></span></td>
				<td><?php if ( $s['left_out'] ) : ?><span class="flag"><?php echo esc_html( $s['left_out'] ); ?>, left out</span><?php endif; ?></td></tr>
		<?php endforeach; ?>
	</table>
<?php else : ?>
	<p class="muted">No finished story has a measured time yet.</p>
<?php endif; ?>
<?php
// What the plan's week is worth in tokens (DSP-157): site-wide readings, shown on every project's calibration page.
$plan_done  = isset( $_GET['plan_done'] ) ? sanitize_text_field( wp_unslash( $_GET['plan_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$plan_error = isset( $_GET['plan_error'] ) ? sanitize_text_field( wp_unslash( $_GET['plan_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$readings   = $d['plan']['readings'];
?>
<h2 id="plan">The plan's week</h2>
<p class="muted small">What 1% of the subscription's weekly usage bar is worth: each reading puts the bar beside the tokens every machine on the plan used since the weekly reset, weighed by API list prices (that the plan weighs them so is an assumption the readings test). Raw tokens are mostly cache reads, so the weighted figure is the one to plan by. The same on every project.</p>
<?php if ( '' !== $plan_done ) : ?><p class="ok"><?php echo esc_html( $plan_done ); ?></p><?php endif; ?>
<?php if ( '' !== $plan_error ) : ?><p class="bad"><?php echo esc_html( $plan_error ); ?></p><?php endif; ?>
<?php if ( $readings ) : ?>
	<p class="planline"><?php echo esc_html( \Dispatch\Service\Plan::line( $readings[0] ) ); ?></p>
	<table class="panel plan">
		<tr><th>Read</th><th>Bar</th><th>Weighted</th><th>Raw tokens</th><th>1% is</th><th>A week is</th><th>Machines</th></tr>
		<?php foreach ( $readings as $r ) : ?>
			<tr><td><?php echo esc_html( str_replace( array( 'T', 'Z' ), array( ' ', ' UTC' ), substr( (string) $r['read_at'], 0, 16 ) . 'Z' ) ); ?><br><span class="muted small"><?php echo esc_html( $r['plan'] ); ?></span></td>
				<td><?php echo esc_html( rtrim( rtrim( number_format( $r['percent'], 2 ), '0' ), '.' ) . '%' ); ?></td>
				<td><?php echo esc_html( '$' . number_format( $r['usd'], 2 ) ); ?></td>
				<td><?php echo esc_html( \Dispatch\Service\Plan::tokens( $r['raw'] ) ); ?><?php if ( $r['unpriced_tokens'] ) : ?><br><span class="flag"><?php echo esc_html( \Dispatch\Service\Plan::tokens( $r['unpriced_tokens'] ) ); ?> with no price, left out of the weighted figure</span><?php endif; ?></td>
				<td><?php echo esc_html( '$' . number_format( $r['per_percent']['usd'], 2 ) . ' · ' . \Dispatch\Service\Plan::tokens( $r['per_percent']['raw'] ) ); ?></td>
				<td><?php echo esc_html( '$' . number_format( $r['week']['usd'] ) . ' · ' . \Dispatch\Service\Plan::tokens( $r['week']['raw'] ) ); ?></td>
				<td class="small"><?php foreach ( $r['machines'] as $m ) : ?><?php echo esc_html( $m['machine'] . ': $' . number_format( $m['usd'], 2 ) . ', ' . \Dispatch\Service\Plan::tokens( $m['raw'] ) ); ?><br><?php endforeach; ?></td></tr>
		<?php endforeach; ?>
	</table>
<?php else : ?>
	<p class="muted">No reading yet.</p>
<?php endif; ?>
<?php if ( $d['plan']['can_record'] ) : ?>
	<details class="panel adder" id="plan-reading"<?php echo '' !== $plan_error ? ' open' : ''; ?>>
		<summary>Add a reading</summary>
		<p class="muted small">Read the plan's usage bar, then on each machine on the plan run <code>clients/claude-code/bin/plan-window --json RESET NOW</code> with the same two times (on another machine: <code>ssh NAME 'python - --json RESET NOW' &lt; bin/plan-window</code>) and paste each output below, one per line.</p>
		<form method="post" action="<?php echo esc_url( url( 'calibration', $key ) . '#plan' ); ?>">
			<?php wp_nonce_field( 'dispatch_plan_reading' ); ?>
			<input type="hidden" name="dispatch_form" value="plan_reading">
			<label>Plan <input name="plan" value="<?php echo esc_attr( $d['plan']['next']['plan'] ); ?>" maxlength="100" required></label>
			<div class="row">
				<label class="grow">Weekly reset (UTC) <input name="reset_at" value="<?php echo esc_attr( $d['plan']['next']['reset_at'] ); ?>" placeholder="2026-12-04T09:00:00Z" required></label>
				<label class="grow">Read at (UTC) <input name="read_at" placeholder="2026-12-04T16:45:00Z" required></label>
				<label>The bar, % <input name="percent" type="number" step="0.01" min="0.01" max="100" required></label>
			</div>
			<label>Each machine's output <textarea name="machines" rows="6" required></textarea></label>
			<label>How it was measured <input name="how" maxlength="2000"></label>
			<label>Notes <input name="notes" maxlength="4000"></label>
			<p><button type="submit" class="button">Add the reading</button></p>
		</form>
	</details>
<?php endif; ?>
