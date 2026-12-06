<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; $key = $d['project']['key']; $open = array_filter( $d['questions'], fn( $q ) => 'open' === $q['status'] ); ?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<h1 class="display"><?php esc_html_e( 'Questions', 'dispatch-theme' ); ?></h1>
<p class="muted"><?php
	/* translators: %d: how many questions are open */
	echo esc_html( count( $open ) ? sprintf( _n( '%d open, the longest waiting first.', '%d open, the longest waiting first.', count( $open ), 'dispatch-theme' ), count( $open ) ) : __( 'Nothing waits on the owner.', 'dispatch-theme' ) );
	echo ' ';
	esc_html_e( 'Agents ask with ask_owner; get_briefing with only: questions lists them.', 'dispatch-theme' );
?></p>
<?php if ( ! $d['questions'] ) : ?>
	<p class="muted"><?php esc_html_e( 'No questions yet.', 'dispatch-theme' ); ?></p>
<?php endif; ?>
<?php foreach ( $d['questions'] as $q ) : ?>
	<article class="panel question q-<?php echo esc_attr( $q['status'] ); ?>" id="q-<?php echo (int) $q['id']; ?>">
		<p class="muted small">Q<?php echo (int) $q['id']; ?> · <a href="<?php echo esc_url( url( 'story', $q['story'] ) ); ?>"><?php echo esc_html( $q['story'] . ' ' . $q['story_title'] ); ?></a>
			· <?php echo esc_html( $q['asked_by']['agent'] ); ?> · <?php echo esc_html( when( $q['asked_at'] ) ); ?>
			<?php if ( 'open' !== $q['status'] ) : ?><span class="tag"><?php echo esc_html( $q['status'] ); ?></span><?php endif; ?></p>
		<div class="text"><?php echo wp_kses_post( text( $q['question'] ) ); ?></div>
		<?php if ( $q['recommendation'] ) : ?>
			<p class="small"><strong><?php esc_html_e( 'Recommends:', 'dispatch-theme' ); ?></strong> <?php echo esc_html( $q['recommendation'] ); ?></p>
		<?php endif; ?>
		<?php if ( 'open' === $q['status'] && $d['can_answer'] ) : ?>
			<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'] ) ) ); ?>">
				<label><?php esc_html_e( 'Answer', 'dispatch-theme' ); ?> <textarea name="answer" rows="4" required placeholder="<?php esc_attr_e( 'Your answer, in your words', 'dispatch-theme' ); ?>"></textarea></label>
				<p class="error bad" hidden></p>
				<button type="submit" class="button"><?php esc_html_e( 'Answer', 'dispatch-theme' ); ?></button>
			</form>
		<?php elseif ( 'open' !== $q['status'] ) : ?>
			<p class="answer"><strong><?php echo 'answered' === $q['status'] ? 'Answer' : 'Withdrawn'; ?>:</strong> <?php echo esc_html( $q['answer'] ); ?>
				<span class="muted small">· <?php echo esc_html( $q['answered_by']['agent'] ?? '' ); ?> · <?php echo esc_html( when( $q['answered_at'] ) ); ?></span></p>
		<?php endif; ?>
	</article>
<?php endforeach; ?>
