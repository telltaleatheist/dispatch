<?php
/** How long each size of story really takes (DSP-42): the figures per size once there are enough, and the list. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key = $d['project']['key'];
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><?php esc_html_e( 'Calibration', 'dispatch-theme' ); ?></h1>
<p class="muted"><?php echo esc_html( $d['note'] ); ?></p>
<?php if ( $d['rescoped'] || null !== $d['misestimated'] ) : ?>
	<p class="muted"><?php echo esc_html( rescope_line( $d['rescoped'], $d['misestimated'] ) ); ?></p>
<?php endif; ?>
<?php if ( $d['sizes'] ) : ?>
	<table class="panel calibration">
		<tr><th><?php esc_html_e( 'Points', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Timed', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Left out', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Median', 'dispatch-theme' ); ?></th><th><?php esc_html_e( '85% within', 'dispatch-theme' ); ?></th></tr>
		<?php foreach ( $d['sizes'] as $z ) : ?>
			<tr><td><?php echo (int) $z['points']; ?></td><td><?php echo (int) $z['timed']; ?></td><td><?php echo (int) $z['left_out']; ?></td>
				<?php foreach ( array( 'median_minutes', 'p85_minutes' ) as $f ) : ?>
					<td><?php
					if ( null !== $z[ $f ] ) {
						echo esc_html( minutes( $z[ $f ] ) );
					} elseif ( $z['fitted'] ) {
						echo esc_html( minutes( $z['fitted'][ $f ] ) ) . ' <span class="muted small">' . esc_html__( 'from the curve', 'dispatch-theme' ) . '</span>';
					} else {
						echo '<span class="muted">' . esc_html__( 'too few', 'dispatch-theme' ) . '</span>';
					}
					?></td>
				<?php endforeach; ?></tr>
		<?php endforeach; ?>
	</table>
	<?php if ( $d['curve'] ) : ?>
		<p class="muted small"><?php
			/* translators: 1: how many timed stories, 2: minutes at 1 point, 3: the exponent, 4: how many a size needs of its own */
			echo esc_html( sprintf( __( 'The curve, fitted across every size on the logarithms from %1$d timed stories: about %2$s minutes at 1 point, times points to the power %3$s. A size uses it until it has %4$d timed stories of its own.', 'dispatch-theme' ), $d['curve']['from'], (string) $d['curve']['minutes_at_1_point'], (string) $d['curve']['exponent'], \Dispatch\Service\Calibration::MIN_PER_SIZE ) );
		?></p>
	<?php endif; ?>
	<p class="forecast muted small"><?php echo esc_html( $d['forecast']['note'] ); ?></p>
	<?php endif; ?>
	<?php if ( $d['bias']['lines'] ) : ?>
		<h2 id="bias"><?php esc_html_e( 'How estimates miss', 'dispatch-theme' ); ?></h2>
		<p class="muted small"><?php /* translators: %d: the fewest stories a group shows from */ echo esc_html( sprintf( __( 'Hindsight over the first estimate (the re-scoped size where the work grew), as a geometric mean, for finished stories with hindsight; a group shows from %d stories.', 'dispatch-theme' ), \Dispatch\Service\Calibration::BIAS_MIN ) ); ?></p>
		<ul class="bias"><?php foreach ( $d['bias']['lines'] as $line ) : ?><li><?php echo esc_html( $line ); ?></li><?php endforeach; ?></ul>
	<?php endif; ?>
	<?php if ( $d['by_hindsight']['sizes'] ) : ?>
		<h2 id="hindsight"><?php esc_html_e( 'By hindsight size', 'dispatch-theme' ); ?></h2>
		<p class="muted small"><?php /* translators: %d: how many stories have a hindsight size */ echo esc_html( sprintf( __( 'The same timed stories at the size their agent would have given knowing the work (%d have it).', 'dispatch-theme' ), $d['by_hindsight']['stories'] ) ); ?></p>
		<table class="panel hindsight">
			<tr><th><?php esc_html_e( 'Points in hindsight', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Timed', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Median', 'dispatch-theme' ); ?></th><th><?php esc_html_e( '85% within', 'dispatch-theme' ); ?></th></tr>
			<?php foreach ( $d['by_hindsight']['sizes'] as $z ) : ?>
				<tr><td><?php echo (int) $z['points']; ?></td><td><?php echo (int) $z['timed']; ?></td>
					<?php foreach ( array( 'median_minutes', 'p85_minutes' ) as $f ) : ?>
						<td><?php
						if ( null !== $z[ $f ] ) {
							echo esc_html( minutes( $z[ $f ] ) );
						} elseif ( $z['fitted'] ) {
							echo esc_html( minutes( $z['fitted'][ $f ] ) ) . ' <span class="muted small">' . esc_html__( 'from the curve', 'dispatch-theme' ) . '</span>';
						} else {
							echo '<span class="muted">' . esc_html__( 'too few', 'dispatch-theme' ) . '</span>';
						}
						?></td>
					<?php endforeach; ?></tr>
			<?php endforeach; ?>
		</table>
	<?php endif; ?>
	<?php if ( $d['sizes'] ) : ?>
	<?php if ( $d['measured'] ) : $m = $d['measured']; ?>
		<h2 id="measured"><?php esc_html_e( 'Measured size', 'dispatch-theme' ); ?></h2>
		<p class="muted small"><?php
			echo esc_html( '' !== $m['how']
				/* translators: 1: the unit, 2: how it is counted */
				? sprintf( __( 'In %1$s, counted as: %2$s.', 'dispatch-theme' ), $m['unit'], $m['how'] )
				/* translators: %s: the unit */
				: sprintf( __( 'In %s.', 'dispatch-theme' ), $m['unit'] ) );
		?> <?php esc_html_e( 'The rate is per hour of the project\'s wall clock; the finish date is the size left at the pace so far, with the range from the slower and faster weeks.', 'dispatch-theme' ); ?></p>
		<p class="measured"><?php echo esc_html( measured_line( $m ) ); ?></p>
		<?php echo burndown_svg( $m ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- an SVG built from numbers and escaped text; wp_kses would strip it ?>
	<?php endif; ?>
	<h2><?php esc_html_e( 'Wall clock per size', 'dispatch-theme' ); ?></h2>
	<p class="muted small"><?php esc_html_e( 'From first claim to close, the time waiting for review and Blocked left out, and the time it waited on its own tests counted in: how long a story of each size takes on the calendar.', 'dispatch-theme' ); ?></p>
	<p class="projectwall"><?php /* translators: %s: a time, like 41h */ echo esc_html( sprintf( __( 'The project\'s wall clock so far: %s, every agent\'s work, reviews and waits on tests, with time spent at once counted once.', 'dispatch-theme' ), minutes( $d['wall_clock']['minutes'] ) ) ); ?></p>
	<table class="panel wallclock">
		<tr><th><?php esc_html_e( 'Points', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Stories', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Median', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Average', 'dispatch-theme' ); ?></th></tr>
		<?php foreach ( $d['sizes'] as $z ) : ?>
			<?php if ( $z['wall'] ) : ?>
				<tr><td><?php echo (int) $z['points']; ?></td><td><?php echo (int) $z['wall']['stories']; ?></td>
					<td><?php echo esc_html( minutes( $z['wall']['median_minutes'] ) ); ?></td><td><?php echo esc_html( minutes( $z['wall']['average_minutes'] ) ); ?></td></tr>
			<?php endif; ?>
		<?php endforeach; ?>
	</table>
	<h2><?php esc_html_e( 'Waiting, apart from working time', 'dispatch-theme' ); ?></h2>
	<?php $rw = $d['waiting']['review']; ?>
	<?php if ( null !== $rw['average_minutes'] ) : ?>
		<p class="reviewwait"><?php /* translators: 1: a time, like 3h, 2: how many finished waits */ echo esc_html( sprintf( __( 'Reviews wait %1$s on average before someone moves the story on (%2$d finished waits).', 'dispatch-theme' ), minutes( $rw['average_minutes'] ), $rw['finished'] ) ); ?></p>
	<?php endif; ?>
	<table class="panel">
		<tr><th><?php esc_html_e( 'Waiting on', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Finished waits', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Average', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Median', 'dispatch-theme' ); ?></th><th><?php esc_html_e( '85% within', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Still waiting', 'dispatch-theme' ); ?></th></tr>
		<?php foreach ( array( 'review' => __( 'Review (until someone moved it on)', 'dispatch-theme' ), 'owner' => __( 'The owner (questions answered)', 'dispatch-theme' ) ) as $k => $label ) : ?>
			<?php $w = $d['waiting'][ $k ]; ?>
			<tr><td><?php echo esc_html( $label ); ?></td><td><?php echo (int) $w['finished']; ?></td>
				<td><?php echo null === $w['average_minutes'] ? '<span class="muted">' . esc_html__( 'none yet', 'dispatch-theme' ) . '</span>' : esc_html( minutes( $w['average_minutes'] ) ); ?></td>
				<td><?php echo null === $w['median_minutes'] ? '<span class="muted">' . esc_html__( 'none yet', 'dispatch-theme' ) . '</span>' : esc_html( minutes( $w['median_minutes'] ) ); ?></td>
				<td><?php echo null === $w['p85_minutes'] ? '<span class="muted">' . esc_html__( 'none yet', 'dispatch-theme' ) . '</span>' : esc_html( minutes( $w['p85_minutes'] ) ); ?></td>
				<td><?php echo (int) $w['still_waiting']; ?></td></tr>
		<?php endforeach; ?>
	</table>
	<h2><?php esc_html_e( 'Tokens per point', 'dispatch-theme' ); ?></h2>
	<p class="muted small"><?php /* translators: %s: the unit tokens are weighed in */ echo esc_html( sprintf( __( 'Weighed by price, in %s. Never the raw total: cached reads would swamp it.', 'dispatch-theme' ), $d['tokens']['unit'] ) ); ?>
		<?php if ( $d['tokens']['priced_as_5_minute'] ) : ?>
			<?php /* translators: %d: how many older stretches */ echo esc_html( sprintf( __( '%d older stretches didn\'t say which cache they wrote to, so their cache writes are priced at the 5-minute rate and may be undercounted.', 'dispatch-theme' ), $d['tokens']['priced_as_5_minute'] ) ); ?>
		<?php endif; ?></p>
	<?php if ( $d['tokens']['by_type'] ) : ?>
		<table class="panel">
			<tr><th><?php esc_html_e( 'By type', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Stories', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Per point', 'dispatch-theme' ); ?></th></tr>
			<?php foreach ( $d['tokens']['by_type'] as $t ) : ?>
				<tr><td><?php echo esc_html( $t['type'] ); ?></td><td><?php echo (int) $t['stories']; ?></td><td><?php echo esc_html( number_format( (int) $t['per_point'] ) ); ?></td></tr>
			<?php endforeach; ?>
			<tr><th><?php esc_html_e( 'By agent', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Stories', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Per point', 'dispatch-theme' ); ?></th></tr>
			<?php foreach ( $d['tokens']['by_agent'] as $t ) : ?>
				<tr><td><?php echo esc_html( $t['agent'] ); ?></td><td><?php echo (int) $t['stories']; ?></td><td><?php echo esc_html( number_format( (int) $t['per_point'] ) ); ?></td></tr>
			<?php endforeach; ?>
		</table>
	<?php else : ?>
		<p class="muted"><?php esc_html_e( 'No finished story has measured tokens yet.', 'dispatch-theme' ); ?></p>
	<?php endif; ?>
	<?php if ( ! empty( $d['overhead'] ) ) : // DSP-184: the lead's coordinating, apart from the stories' figures ?>
		<p class="small overhead"><?php
			/* translators: 1: a time, 2: how many overhead cards, 3: their tokens */
			echo wp_kses( sprintf( _n( '<b>Overhead</b>, apart from every figure here and the forecast: %1$s on %2$d overhead card, %3$s tokens.', '<b>Overhead</b>, apart from every figure here and the forecast: %1$s on %2$d overhead cards, %3$s tokens.', $d['overhead']['cards'], 'dispatch-theme' ), esc_html( minutes( $d['overhead']['minutes'] ) ), $d['overhead']['cards'], esc_html( number_format_i18n( $d['overhead']['tokens'] ) ) ), INLINE );
		?></p>
	<?php endif; ?>
	<h2><?php esc_html_e( 'Reviews beside the work', 'dispatch-theme' ); ?></h2>
	<p class="muted small"><?php esc_html_e( 'Review stretches (check_out with review: true), by story type, beside the dev\'s working time and tokens. Reviews are never required.', 'dispatch-theme' ); ?></p>
	<?php if ( $d['reviews'] ) : ?>
		<table class="panel">
			<tr><th><?php esc_html_e( 'Type', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Reviewed', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Reviews', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Minutes a point: dev / review', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Tokens a point: dev / review', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Review\'s share of tokens', 'dispatch-theme' ); ?></th></tr>
			<?php foreach ( $d['reviews'] as $r ) : ?>
				<tr><td><?php echo esc_html( $r['type'] ); ?></td>
					<td><?php /* translators: 1: how many, 2: of how many */ echo esc_html( sprintf( __( '%1$d of %2$d', 'dispatch-theme' ), $r['reviewed'], $r['stories'] ) ); ?></td>
					<td><?php echo (int) $r['reviews']; ?></td>
					<td><?php echo esc_html( number_format( (int) $r['dev_minutes_per_point'] ) . ' / ' . number_format( (int) $r['review_minutes_per_point'] ) ); ?></td>
					<td><?php echo esc_html( number_format( (int) $r['dev_tokens_per_point'] ) . ' / ' . number_format( (int) $r['review_tokens_per_point'] ) ); ?></td>
					<td><?php echo null === $r['review_share'] ? '<span class="muted">' . esc_html__( 'none measured', 'dispatch-theme' ) . '</span>' : esc_html( round( 100 * $r['review_share'] ) . '%' ); ?></td></tr>
			<?php endforeach; ?>
		</table>
	<?php else : ?>
		<p class="muted"><?php esc_html_e( 'No finished story with points yet.', 'dispatch-theme' ); ?></p>
	<?php endif; ?>
	<h2><?php esc_html_e( 'Test time', 'dispatch-theme' ); ?></h2>
	<p class="muted small"><?php esc_html_e( 'The test runs the hook found in each stretch\'s transcript, timed from the call to its result, by story type: minutes a point running tests, in dev and in review, beside the working minutes a point.', 'dispatch-theme' ); ?></p>
	<?php if ( $d['tests'] ) : ?>
		<table class="panel">
			<tr><th><?php esc_html_e( 'Type', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Tested', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Runs a story', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Whole-suite runs', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Test minutes a point: dev / review', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Working minutes a point', 'dispatch-theme' ); ?></th></tr>
			<?php foreach ( $d['tests'] as $r ) : ?>
				<tr><td><?php echo esc_html( $r['type'] ); ?></td>
					<td><?php /* translators: 1: how many, 2: of how many */ echo esc_html( sprintf( __( '%1$d of %2$d', 'dispatch-theme' ), $r['tested'], $r['stories'] ) ); ?></td>
					<td><?php echo esc_html( (string) $r['runs_per_story'] ); ?></td>
					<td><?php echo (int) $r['whole_runs']; ?></td>
					<td><?php echo esc_html( $r['test_minutes_per_point'] . ' / ' . $r['review_test_minutes_per_point'] ); ?></td>
					<td><?php echo esc_html( (string) $r['working_minutes_per_point'] ); ?></td></tr>
			<?php endforeach; ?>
		</table>
	<?php else : ?>
		<p class="muted"><?php esc_html_e( 'No finished story has measured test runs yet.', 'dispatch-theme' ); ?></p>
	<?php endif; ?>
	<h2><?php esc_html_e( 'The finished stories', 'dispatch-theme' ); ?></h2>
	<table class="panel">
		<tr><th><?php esc_html_e( 'Story', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Points', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Time', 'dispatch-theme' ); ?></th><th></th></tr>
		<?php foreach ( $d['stories'] as $s ) : ?>
			<tr><td><a href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['key'] ); ?></a> <?php echo esc_html( $s['title'] ); ?></td>
				<td><?php echo (int) $s['points']; ?><?php if ( $s['rescoped'] ) : ?> <span class="muted small"><?php /* translators: %d: the first estimate */ printf( esc_html__( 're-scoped from %d', 'dispatch-theme' ), (int) $s['estimated'] ); ?></span><?php endif; ?></td>
				<td><?php echo esc_html( minutes( $s['minutes'] ) ); ?> <span class="muted small"><?php echo esc_html( $s['measure'] ); ?></span></td>
				<td><?php if ( $s['left_out'] ) : ?><span class="flag"><?php /* translators: %s: why the story is left out */ echo esc_html( sprintf( __( '%s, left out', 'dispatch-theme' ), $s['left_out'] ) ); ?></span><?php endif; ?></td></tr>
		<?php endforeach; ?>
	</table>
<?php else : ?>
	<p class="muted"><?php esc_html_e( 'No finished story has a measured time yet.', 'dispatch-theme' ); ?></p>
<?php endif; ?>
<?php
// What the plan's week is worth in tokens (DSP-157): site-wide readings, shown on every project's calibration page.
$plan_done  = isset( $_GET['plan_done'] ) ? sanitize_text_field( wp_unslash( $_GET['plan_done'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$plan_error = isset( $_GET['plan_error'] ) ? sanitize_text_field( wp_unslash( $_GET['plan_error'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- a message
$readings   = $d['plan']['readings'];
?>
<h2 id="plan"><?php esc_html_e( 'The plan\'s week', 'dispatch-theme' ); ?></h2>
<p class="muted small"><?php esc_html_e( 'What 1% of the subscription\'s weekly usage bar is worth: each reading puts the bar beside the tokens every machine on the plan used since the weekly reset, weighed by API list prices (that the plan weighs them so is an assumption the readings test). Raw tokens are mostly cache reads, so the weighted figure is the one to plan by. The same on every project.', 'dispatch-theme' ); ?></p>
<?php if ( '' !== $plan_done ) : ?><p class="ok"><?php echo esc_html( $plan_done ); ?></p><?php endif; ?>
<?php if ( '' !== $plan_error ) : ?><p class="bad"><?php echo esc_html( $plan_error ); ?></p><?php endif; ?>
<?php if ( $readings ) : ?>
	<p class="planline"><?php echo esc_html( \Dispatch\Service\Plan::line( $readings[0] ) ); ?></p>
	<table class="panel plan">
		<tr><th><?php esc_html_e( 'Read', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Bar', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Weighted', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Raw tokens', 'dispatch-theme' ); ?></th><th><?php esc_html_e( '1% is', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'A week is', 'dispatch-theme' ); ?></th><th><?php esc_html_e( 'Machines', 'dispatch-theme' ); ?></th></tr>
		<?php foreach ( $readings as $r ) : ?>
			<tr><td><?php echo esc_html( str_replace( array( 'T', 'Z' ), array( ' ', ' UTC' ), substr( (string) $r['read_at'], 0, 16 ) . 'Z' ) ); ?><br><span class="muted small"><?php echo esc_html( $r['plan'] ); ?></span></td>
				<td><?php echo esc_html( rtrim( rtrim( number_format( $r['percent'], 2 ), '0' ), '.' ) . '%' ); ?></td>
				<td><?php echo esc_html( '$' . number_format( $r['usd'], 2 ) ); ?></td>
				<td><?php echo esc_html( \Dispatch\Service\Plan::tokens( $r['raw'] ) ); ?><?php if ( $r['unpriced_tokens'] ) : ?><br><span class="flag"><?php /* translators: %s: a number of tokens */ echo esc_html( sprintf( __( '%s with no price, left out of the weighted figure', 'dispatch-theme' ), \Dispatch\Service\Plan::tokens( $r['unpriced_tokens'] ) ) ); ?></span><?php endif; ?></td>
				<td><?php echo esc_html( '$' . number_format( $r['per_percent']['usd'], 2 ) . ' · ' . \Dispatch\Service\Plan::tokens( $r['per_percent']['raw'] ) ); ?></td>
				<td><?php echo esc_html( '$' . number_format( $r['week']['usd'] ) . ' · ' . \Dispatch\Service\Plan::tokens( $r['week']['raw'] ) ); ?></td>
				<td class="small"><?php foreach ( $r['machines'] as $m ) : ?><?php echo esc_html( $m['machine'] . ': $' . number_format( $m['usd'], 2 ) . ', ' . \Dispatch\Service\Plan::tokens( $m['raw'] ) ); ?><br><?php endforeach; ?></td></tr>
		<?php endforeach; ?>
	</table>
<?php else : ?>
	<p class="muted"><?php esc_html_e( 'No reading yet.', 'dispatch-theme' ); ?></p>
<?php endif; ?>
<?php if ( $d['plan']['can_record'] ) : ?>
	<details class="panel adder" id="plan-reading"<?php echo '' !== $plan_error ? ' open' : ''; ?>>
		<summary><?php esc_html_e( 'Add a reading', 'dispatch-theme' ); ?></summary>
		<p class="muted small"><?php
			/* translators: 1: the command to run, 2: the same over ssh */
			echo wp_kses( sprintf( __( 'Read the plan\'s usage bar, then on each machine on the plan run %1$s with the same two times (on another machine: %2$s) and paste each output below, one per line.', 'dispatch-theme' ), '<code>clients/claude-code/bin/plan-window --json RESET NOW</code>', '<code>' . esc_html( "ssh NAME 'python - --json RESET NOW' < bin/plan-window" ) . '</code>' ), INLINE );
		?></p>
		<form method="post" action="<?php echo esc_url( url( 'calibration', $key ) . '#plan' ); ?>">
			<?php wp_nonce_field( 'dispatch_plan_reading' ); ?>
			<input type="hidden" name="dispatch_form" value="plan_reading">
			<label><?php esc_html_e( 'Plan', 'dispatch-theme' ); ?> <input name="plan" value="<?php echo esc_attr( $d['plan']['next']['plan'] ); ?>" maxlength="100" required></label>
			<div class="row">
				<label class="grow"><?php esc_html_e( 'Weekly reset (UTC)', 'dispatch-theme' ); ?> <input name="reset_at" value="<?php echo esc_attr( $d['plan']['next']['reset_at'] ); ?>" placeholder="2026-12-04T09:00:00Z" required></label>
				<label class="grow"><?php esc_html_e( 'Read at (UTC)', 'dispatch-theme' ); ?> <input name="read_at" placeholder="2026-12-04T16:45:00Z" required></label>
				<label><?php esc_html_e( 'The bar, %', 'dispatch-theme' ); ?> <input name="percent" type="number" step="0.01" min="0.01" max="100" required></label>
			</div>
			<label><?php esc_html_e( 'Each machine\'s output', 'dispatch-theme' ); ?> <textarea name="machines" rows="6" required></textarea></label>
			<label><?php esc_html_e( 'How it was measured', 'dispatch-theme' ); ?> <input name="how" maxlength="2000"></label>
			<label><?php esc_html_e( 'Notes', 'dispatch-theme' ); ?> <input name="notes" maxlength="4000"></label>
			<p><button type="submit" class="button"><?php esc_html_e( 'Add the reading', 'dispatch-theme' ); ?></button></p>
		</form>
	</details>
<?php endif; ?>
