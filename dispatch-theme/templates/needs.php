<?php
/**
 * The board's "Needs you" row (DSP-192), $n from needs_you(): five tiles, each with its count, a plain sentence and
 * what to do, and under them the one open: the questions to answer, or a list of stories that pages with Load more.
 * A tile is a link to the board with its list open (?need), and the script opens it in place. With $n['need'] (a
 * part fetched by Load more), only the next rows of that list and the next button.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$needs_more = function ( string $project, string $need, int $next, int $total ): void {
	?>
	<div class="more" data-needs-more>
		<span class="muted"><?php
			/* translators: 1: how many are shown, 2: how many there are */
			echo esc_html( sprintf( __( 'Showing %1$s of %2$s', 'dispatch-theme' ), number_format_i18n( $next ), number_format_i18n( $total ) ) );
		?></span>
		<?php if ( $total > $next ) : ?>
			<a class="button quiet" href="<?php echo esc_url( needs_url( $project, $need, $next ) ); ?>"><?php
				/* translators: %d: how many more it loads */
				printf( esc_html__( 'Load %d more', 'dispatch-theme' ), (int) min( NEEDS_PAGE, $total - $next ) );
			?></a>
		<?php endif; ?>
	</div>
	<?php
};
$needs_rows = function ( array $list, string $project, int $total ) use ( $needs_more ): void {
	foreach ( $list['rows'] as $s ) :
		$sub = array();
		if ( 'review' === $list['need'] && ! empty( $s['claim']['agent'] ) ) {
			/* translators: %s: the agent that did the work */
			$sub[] = array( '', sprintf( __( 'finished by %s', 'dispatch-theme' ), $s['claim']['agent'] ) );
		}
		if ( 'blocked' === $list['need'] ) {
			/* translators: %s: what the story waits on, like ABC-12, question Q7 */
			$sub[] = $s['waits_on'] ? array( 'ok', sprintf( __( 'Waits on %s', 'dispatch-theme' ), implode( ', ', $s['waits_on'] ) ) ) : array( 'why', __( 'Says nothing.', 'dispatch-theme' ) );
		}
		?>
		<div class="li">
			<a class="key" href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['key'] ); ?></a>
			<span class="type t-<?php echo esc_attr( $s['type'] ); ?>"><?php echo esc_html( $s['type'] ); ?></span>
			<a class="title" href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>"><?php echo esc_html( $s['title'] ); ?></a>
			<span class="side"><?php echo null !== $s['points'] ? esc_html( $s['points'] . ' pt' ) : ''; ?></span>
			<?php if ( $s['parent'] || $sub ) : ?>
				<span class="sub"><?php if ( $s['parent'] ) : ?><a href="<?php echo esc_url( url( 'story', $s['parent'] ) ); ?>"><?php echo esc_html( (string) $s['parent_title'] ); ?></a><?php endif; ?><?php foreach ( $sub as $i => [ $class, $text ] ) : ?><?php echo $s['parent'] || $i ? ' · ' : ''; ?><span class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $text ); ?></span><?php endforeach; ?></span>
			<?php endif; ?>
		</div>
		<?php
	endforeach;
	$needs_more( $project, $list['need'], $list['next'], $total );
};

// A list's rows, or, while closed, where the script fetches them from when it opens.
$needs_list = function ( array $list ) use ( $needs_rows, $n ): void {
	if ( null === $list['rows'] ) {
		?>
		<div class="list" data-needs-load="<?php echo esc_url( add_query_arg( 'needs_part', $list['need'], needs_url( $n['project'], $list['need'] ) ) ); ?>"></div>
		<?php
		return;
	}
	echo '<div class="list">';
	$needs_rows( $list, $n['project'], $list['total'] );
	echo '</div>';
};

if ( isset( $n['need'] ) ) {
	$needs_rows( $n, $n['project'], $n['total'] );
	return;
}

$key   = $n['project'];
// $ideas is boardhead.php's (Ideas::summary), read once for its Ideas button and this tile.
$lists = $n['lists'];
$asked = count( $n['questions'] );
$none  = $n['blocked']['none'];
$off   = ! $n['review_on'];
// Each tile: its count, name, sentence, what to do and how loud it is.
$tiles = array(
	'questions' => array( $asked, __( 'Questions', 'dispatch-theme' ), $asked ? __( 'Agents asked, and are waiting on your answer.', 'dispatch-theme' ) : __( 'No agent is waiting on an answer.', 'dispatch-theme' ), __( 'Answer', 'dispatch-theme' ), $asked ? 'hot' : 'calm' ),
	'ideas'     => array( $ideas['left'], __( 'Ideas to sort', 'dispatch-theme' ), __( 'Yes makes a story. No keeps it out.', 'dispatch-theme' ), __( 'Sort', 'dispatch-theme' ), $ideas['left'] ? 'hot' : 'calm' ),
	'inbox'     => array( $lists['inbox']['total'], __( 'Inbox', 'dispatch-theme' ), __( 'New and not sized yet. Agents usually handle these.', 'dispatch-theme' ), __( 'Look', 'dispatch-theme' ), 'calm' ),
	/* translators: %s: the project's key */
	'review'    => array( $lists['review']['total'], __( 'Waiting to be checked', 'dispatch-theme' ), $off ? sprintf( __( 'Review is off on %s, so no agent will check these.', 'dispatch-theme' ), $key ) : __( 'Review is on: another agent checks these.', 'dispatch-theme' ), $off ? __( 'Decide', 'dispatch-theme' ) : __( 'Look', 'dispatch-theme' ), $off && $lists['review']['total'] ? 'warn' : 'calm' ),
	'blocked'   => array( $none, __( 'Blocked, no reason', 'dispatch-theme' ), $none ? __( 'They don\'t say what they wait on, so they never come back on their own.', 'dispatch-theme' ) : __( 'Every blocked story says what it waits on.', 'dispatch-theme' ), __( 'See', 'dispatch-theme' ), $none ? 'warn' : 'calm' ),
);
?>
<section class="every needsyou" id="needs" aria-labelledby="needs-h" data-board="<?php echo esc_url( url( 'board', $key ) ); ?>">
	<div class="sh"><h2 class="display" id="needs-h"><?php esc_html_e( 'Needs you', 'dispatch-theme' ); ?></h2><p class="muted small"><?php esc_html_e( 'Only you can clear these. Open one to work through it here.', 'dispatch-theme' ); ?></p></div>
	<div class="needs">
		<?php foreach ( $tiles as $need => [ $count, $name, $says, $do, $tone ] ) : ?>
			<?php $here = $need === $n['open']; ?>
			<a class="need <?php echo esc_attr( $tone ); ?>" href="<?php echo esc_url( 'ideas' === $need ? url( 'ideas', $key ) : needs_url( $key, $need ) ); ?>"<?php if ( 'ideas' !== $need ) : ?> data-need="<?php echo esc_attr( $need ); ?>" aria-controls="need-<?php echo esc_attr( $need ); ?>" aria-expanded="<?php echo $here ? 'true' : 'false'; ?>"<?php endif; ?>>
				<span class="n"><?php echo esc_html( number_format_i18n( $count ) ); ?></span>
				<span class="t"><?php echo esc_html( $name ); ?></span>
				<span class="d"><?php echo esc_html( $says ); ?></span>
				<span class="go"><?php echo esc_html( $do ); ?> →</span>
			</a>
		<?php endforeach; ?>
	</div>

	<div class="drawer" id="need-questions"<?php echo 'questions' === $n['open'] ? '' : ' hidden'; ?>>
		<h3 class="display"><?php /* translators: %s: how many questions wait */ echo esc_html( sprintf( _n( '%s question waiting', '%s questions waiting', $asked, 'dispatch-theme' ), number_format_i18n( $asked ) ) ); ?></h3>
		<p class="lead muted"><?php echo esc_html( $n['can_answer'] ? __( 'Each shows the agent\'s recommendation. Take it with one click, or write your own answer.', 'dispatch-theme' ) : __( 'Only the project\'s owner answers these.', 'dispatch-theme' ) ); ?>
			<a href="<?php echo esc_url( url( 'questions', $key ) ); ?>"><?php esc_html_e( 'Every question, answered ones too', 'dispatch-theme' ); ?></a></p>
		<?php foreach ( $n['questions'] as $q ) : ?>
			<div class="q">
				<div class="meta muted small"><a class="key" href="<?php echo esc_url( url( 'story', $q['story'] ) ); ?>"><?php echo esc_html( $q['story'] ); ?></a> <?php echo esc_html( $q['story_title'] ); ?> · <?php /* translators: 1: the agent that asked, 2: when */ echo esc_html( sprintf( __( 'asked by %1$s, %2$s', 'dispatch-theme' ), $q['asked_by']['agent'], when( $q['asked_at'] ) ) ); ?></div>
				<div class="ask"><?php echo esc_html( $q['question'] ); ?></div>
				<?php if ( null !== $q['recommendation'] ) : ?><div class="rec"><?php /* translators: %s: the agent's recommendation */ echo wp_kses( sprintf( __( '<b>Recommended:</b> %s', 'dispatch-theme' ), esc_html( $q['recommendation'] ) ), INLINE ); ?></div><?php endif; ?>
				<?php if ( $n['can_answer'] ) : ?>
					<div class="row">
						<?php if ( null !== $q['recommendation'] ) : ?>
							<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'], 'answer' => $q['recommendation'] ) ) ); ?>">
								<button type="submit" class="button"><?php esc_html_e( 'Take the recommendation', 'dispatch-theme' ); ?></button>
								<span class="error bad" hidden></span>
							</form>
						<?php endif; ?>
						<form class="own" data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'] ) ) ); ?>">
							<input type="text" name="answer" required placeholder="<?php echo esc_attr( null !== $q['recommendation'] ? __( 'Or answer in your own words', 'dispatch-theme' ) : __( 'Your answer', 'dispatch-theme' ) ); ?>" aria-label="<?php esc_attr_e( 'Your answer', 'dispatch-theme' ); ?>">
							<button type="submit" class="button quiet"><?php esc_html_e( 'Answer', 'dispatch-theme' ); ?></button>
							<span class="error bad" hidden></span>
						</form>
					</div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
	</div>

	<div class="drawer" id="need-inbox"<?php echo 'inbox' === $n['open'] ? '' : ' hidden'; ?>>
		<h3 class="display"><?php /* translators: %s: how many stories are in the Inbox */ echo esc_html( sprintf( _n( '%s in the Inbox', '%s in the Inbox', $lists['inbox']['total'], 'dispatch-theme' ), number_format_i18n( $lists['inbox']['total'] ) ) ); ?></h3>
		<p class="lead muted"><?php esc_html_e( 'New stories that haven\'t been sized. The lead triages these, so they\'re here only so you can see what came in.', 'dispatch-theme' ); ?></p>
		<?php $needs_list( $lists['inbox'] ); ?>
	</div>

	<div class="drawer" id="need-review"<?php echo 'review' === $n['open'] ? '' : ' hidden'; ?>>
		<h3 class="display"><?php /* translators: %s: how many stories wait to be checked */ echo esc_html( sprintf( _n( '%s waiting to be checked', '%s waiting to be checked', $lists['review']['total'], 'dispatch-theme' ), number_format_i18n( $lists['review']['total'] ) ) ); ?></h3>
		<p class="lead muted"><?php /* translators: %s: the project's key */ echo esc_html( $off ? sprintf( __( '%s has review off, so agents close their own work and nobody is coming for these. Turn review on, or close the ones you\'ve seen.', 'dispatch-theme' ), $key ) : __( 'Review by another agent is on: someone other than the agent who did the work checks each one and moves it to Done.', 'dispatch-theme' ) ); ?></p>
		<?php if ( $off && ! empty( $d['sharing']['can_change'] ) ) : ?>
			<form class="turnon" data-tool="update_project" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $key, 'review' => true ) ) ); ?>">
				<button type="submit" class="button quiet"><?php esc_html_e( 'Turn review on', 'dispatch-theme' ); ?></button>
				<span class="error bad" hidden></span>
			</form>
		<?php endif; ?>
		<?php $needs_list( $lists['review'] ); ?>
	</div>

	<div class="drawer" id="need-blocked"<?php echo 'blocked' === $n['open'] ? '' : ' hidden'; ?>>
		<h3 class="display"><?php /* translators: %s: how many stories are blocked */ echo esc_html( sprintf( _nx( '%s blocked', '%s blocked', $lists['blocked']['total'], 'how many stories', 'dispatch-theme' ), number_format_i18n( $lists['blocked']['total'] ) ) ); ?></h3>
		<p class="lead muted"><?php esc_html_e( 'A blocked story should say what it waits on, so it moves back by itself when that\'s done.', 'dispatch-theme' ); ?></p>
		<div class="split">
			<div class="bucket"><b class="ok"><?php echo esc_html( number_format_i18n( $n['blocked']['story'] ) ); ?></b> <?php esc_html_e( 'Wait on another story. These come back on their own.', 'dispatch-theme' ); ?></div>
			<div class="bucket"><b><?php echo esc_html( number_format_i18n( $n['blocked']['owner'] ) ); ?></b> <?php esc_html_e( 'Wait on your answer or a download.', 'dispatch-theme' ); ?></div>
			<div class="bucket"><b class="why"><?php echo esc_html( number_format_i18n( $none ) ); ?></b> <?php esc_html_e( 'Say nothing, so they never come back by themselves.', 'dispatch-theme' ); ?></div>
		</div>
		<?php $needs_list( $lists['blocked'] ); ?>
	</div>
</section>
