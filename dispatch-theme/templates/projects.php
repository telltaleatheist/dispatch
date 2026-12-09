<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; ?>
<?php if ( ! $d['has_keys'] ) : ?>
	<section class="panel setupfirst">
		<h2 class="display"><?php esc_html_e( 'Set up this computer first', 'dispatch-theme' ); ?></h2>
		<p><?php esc_html_e( 'You haven\'t set up a computer yet. Your Dispatch home has the installer, which connects a computer to Dispatch so your agents can work on your projects, and the key it asks for.', 'dispatch-theme' ); ?></p>
		<a class="button big" href="<?php echo esc_url( url( 'setup' ) ); ?>"><?php esc_html_e( 'Set up this computer', 'dispatch-theme' ); ?></a>
	</section>
<?php endif; ?>
<h1 class="display"><?php esc_html_e( 'Projects', 'dispatch-theme' ); ?></h1>
<?php if ( $d['has_keys'] ) : ?>
	<p class="muted small"><a href="<?php echo esc_url( url( 'setup' ) ); ?>"><?php esc_html_e( 'Set up another computer', 'dispatch-theme' ); ?></a></p>
<?php endif; ?>
<?php if ( current_user_can( \Dispatch\Roles::WRITE ) ) : ?>
	<?php
	// New project (DSP-85): a plain form, posted back and made with Projects::create, as update_project with create does. After a
	// refusal it comes back open, with the refusal and what was typed.
	$typed   = fn( string $f ) => isset( $_GET[ "np_$f" ] ) ? sanitize_text_field( wp_unslash( $_GET[ "np_$f" ] ) ) : '';
	$problem = $typed( 'error' );
	$who     = $typed( 'who' ) ?: ( current_user_can( \Dispatch\Roles::MANAGE ) ? 'shared' : 'private' );
	?>
	<details class="panel adder" id="new-project"<?php echo $problem ? ' open' : ''; ?>>
		<summary class="display"><?php esc_html_e( 'New project', 'dispatch-theme' ); ?></summary>
		<form class="newproject" method="post" action="<?php echo esc_url( url( 'projects' ) ); ?>">
			<?php wp_nonce_field( 'dispatch_new_project' ); ?>
			<input type="hidden" name="dispatch_form" value="new_project">
			<div class="row">
				<label class="grow"><?php esc_html_e( 'Name', 'dispatch-theme' ); ?> <input name="name" required maxlength="200" placeholder="<?php esc_attr_e( 'Sarah\'s garden', 'dispatch-theme' ); ?>" value="<?php echo esc_attr( $typed( 'name' ) ); ?>"></label>
				<label><?php esc_html_e( 'Key', 'dispatch-theme' ); ?> <input name="key" required maxlength="10" placeholder="SG" class="keyfield" value="<?php echo esc_attr( $typed( 'key' ) ); ?>"></label>
			</div>
			<p class="muted small hintline"><?php esc_html_e( 'The key starts each story\'s number, like SG-12: 2 to 10 letters and digits, starting with a letter.', 'dispatch-theme' ); ?></p>
			<label><?php esc_html_e( 'What it is', 'dispatch-theme' ); ?> <input name="description" maxlength="1000" placeholder="<?php esc_attr_e( 'A line or two', 'dispatch-theme' ); ?>" value="<?php echo esc_attr( $typed( 'description' ) ); ?>"></label>
			<fieldset class="platforms">
				<legend><?php esc_html_e( 'Who can see it', 'dispatch-theme' ); ?></legend>
				<label class="choice"><input type="radio" name="who" value="private"<?php checked( 'private', $who ); ?>> <?php esc_html_e( 'Private: you and the people you add', 'dispatch-theme' ); ?></label>
				<label class="choice"><input type="radio" name="who" value="shared"<?php checked( 'shared', $who ); ?>> <?php echo esc_html( \Dispatch\Service\Projects::shared_with_everyone() ? __( 'Shared: everyone with a Dispatch account', 'dispatch-theme' ) : __( 'Shared: also your friends, read only', 'dispatch-theme' ) ); ?></label>
			</fieldset>
			<?php if ( $problem ) : ?><p class="error bad" role="alert"><?php echo esc_html( $problem ); ?></p><?php endif; ?>
			<button type="submit" class="button"><?php esc_html_e( 'Create', 'dispatch-theme' ); ?></button>
			<span class="muted small"><?php esc_html_e( 'The owner sees every project. You can change who sees it later, on its board.', 'dispatch-theme' ); ?></span>
		</form>
	</details>
<?php endif; ?>
<?php
// A card is a div, not a link: it holds the board's link (stretched over the whole card) and the Ideas link (DSP-162).
$cards = function ( array $projects ) use ( $d ) {
	?>
	<div class="projects">
		<?php foreach ( $projects as $p ) : ?>
			<div class="project panel">
				<a class="key display cover" href="<?php echo esc_url( url( 'board', $p['key'] ) ); ?>"><?php echo esc_html( $p['key'] ); ?></a>
				<b><?php echo esc_html( $p['name'] ); ?></b>
				<?php if ( $p['description'] ) : ?><span class="muted"><?php echo esc_html( $p['description'] ); ?></span><?php endif; ?>
				<span class="counts">
					<?php foreach ( STATUS_LABELS as $status => $label ) : ?>
						<?php if ( ! empty( $p['counts'][ $status ] ) ) : ?>
							<span class="count s-<?php echo esc_attr( $status ); ?>"><?php echo esc_html( status_label( $status ) ); ?> <b><?php echo (int) $p['counts'][ $status ]; ?></b></span>
						<?php endif; ?>
					<?php endforeach; ?>
				</span>
				<?php $left = $d['ideas_left'][ $p['key'] ] ?? 0; ?>
				<a class="ideaslink small" href="<?php echo esc_url( url( 'ideas', $p['key'] ) ); ?>"><?php esc_html_e( 'Ideas', 'dispatch-theme' ); ?><?php /* translators: %s: how many ideas wait to be sorted */ echo $left ? ' · ' . esc_html( sprintf( __( '%s to sort', 'dispatch-theme' ), number_format_i18n( $left ) ) ) : ''; ?></a>
			</div>
		<?php endforeach; ?>
	</div>
	<?php
};
?>
<?php if ( ! $d['projects'] ) : ?>
	<p class="muted"><?php esc_html_e( 'No projects yet. Make one above, or ask an agent to make one with update_project (create: true).', 'dispatch-theme' ); ?></p>
<?php else : ?>
	<?php $cards( $d['projects'] ); ?>
<?php endif; ?>
<?php foreach ( $d['by_friend'] as $friend => $theirs ) : // DSP-230: a friend's shared projects, read only ?>
	<h2 class="display friendhead">
		<?php /* translators: %s: a friend's name */ echo esc_html( sprintf( __( '%s\'s projects', 'dispatch-theme' ), $friend ) ); ?>
		<small class="muted"><?php esc_html_e( 'shared with you as a friend: read only', 'dispatch-theme' ); ?></small>
	</h2>
	<?php $cards( $theirs ); ?>
<?php endforeach; ?>
<?php
// Friends (DSP-230): ask by email, see who you're friends with, stop being friends. Requests to you show in the corner.
$f_done  = isset( $_GET['friend_done'] ) ? sanitize_text_field( wp_unslash( $_GET['friend_done'] ) ) : '';
$f_error = isset( $_GET['friend_error'] ) ? sanitize_text_field( wp_unslash( $_GET['friend_error'] ) ) : '';
?>
<details class="panel adder friends" id="friends"<?php echo $f_done || $f_error ? ' open' : ''; ?>>
	<summary class="display"><?php esc_html_e( 'Friends', 'dispatch-theme' ); ?> <small><?php echo (int) count( $d['friends'] ); ?></small></summary>
	<p class="muted small"><?php esc_html_e( 'Friends see each other\'s shared projects, read only, and so do their agents. Private projects stay private.', 'dispatch-theme' ); ?></p>
	<?php if ( $f_done ) : ?><p class="ok" role="status"><?php echo esc_html( $f_done ); ?></p><?php endif; ?>
	<?php if ( $f_error ) : ?><p class="bad" role="alert"><?php echo esc_html( $f_error ); ?></p><?php endif; ?>
	<form class="row" method="post" action="<?php echo esc_url( url( 'projects' ) ); ?>">
		<?php wp_nonce_field( 'dispatch_friends' ); ?>
		<input type="hidden" name="dispatch_form" value="friend_ask">
		<label class="grow"><?php esc_html_e( 'Their email', 'dispatch-theme' ); ?> <input type="email" name="email" required maxlength="200" placeholder="<?php esc_attr_e( 'friend@example.com', 'dispatch-theme' ); ?>"></label>
		<button type="submit" class="button"><?php esc_html_e( 'Send a friend request', 'dispatch-theme' ); ?></button>
	</form>
	<?php if ( $d['friends'] ) : ?>
		<ul class="people">
			<?php foreach ( $d['friends'] as $fr ) : ?>
				<li><span><?php echo esc_html( $fr['name'] ); ?></span>
					<form class="moveform" method="post" action="<?php echo esc_url( url( 'projects' ) ); ?>">
						<?php wp_nonce_field( 'dispatch_friends' ); ?>
						<input type="hidden" name="dispatch_form" value="friend_end">
						<input type="hidden" name="user" value="<?php echo (int) $fr['user_id']; ?>">
						<button type="submit" class="button small"><?php esc_html_e( 'Stop being friends', 'dispatch-theme' ); ?></button>
					</form>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</details>
<?php if ( $d['others'] ) : // DSP-116: the owner can open them, but they aren't theirs, so they're kept apart ?>
	<details class="others" id="others">
		<summary class="display"><?php esc_html_e( 'Other people\'s projects', 'dispatch-theme' ); ?> <small><?php echo (int) count( $d['others'] ); ?></small></summary>
		<p class="muted small"><?php esc_html_e( 'Private projects made by others. You see them as the owner; they aren\'t in your own list.', 'dispatch-theme' ); ?></p>
		<?php $cards( $d['others'] ); ?>
	</details>
<?php endif; ?>
