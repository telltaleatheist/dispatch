<?php
/**
 * The top of a project's board, the same for the board of epics and the flat board: the project, its vision and
 * docs, who reviews, who can see it (DSP-85), the quick add, what needs the owner (DSP-192), and the switch between
 * the two boards (DSP-72).
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$epics_mode = 'all' !== $d['mode']; // the list and the board of epics: counted by epics
$sh         = $d['sharing'];
$sh_done    = isset( $_GET['sharing_done'] ) ? sanitize_text_field( wp_unslash( $_GET['sharing_done'] ) ) : '';
$sh_error   = isset( $_GET['sharing_error'] ) ? sanitize_text_field( wp_unslash( $_GET['sharing_error'] ) ) : '';
// The owner is left out of the names: the line already ends "and the owner" (DSP-92).
$sh_names   = array_map( fn( $m ) => $m['name'], array_filter( $sh['people'], fn( $m ) => ! $m['owner'] ) );
// A friend's shared project (DSP-230): read only, so it says whose it is and offers nothing to change.
$friend_of  = \Dispatch\Service\Projects::friend_only( \Dispatch\Actor::current(), \Dispatch\Service\Projects::row( \Dispatch\Actor::current(), $p['key'] ) );
?>
<nav class="crumbs" aria-label="<?php esc_attr_e( 'Where you are', 'dispatch-theme' ); ?>"><a href="<?php echo esc_url( url( 'projects' ) ); ?>"><?php esc_html_e( 'Projects', 'dispatch-theme' ); ?></a><span class="sep">›</span><span class="here"><?php echo esc_html( $p['key'] ); ?></span></nav>
<div class="boardhead">
	<div>
		<?php $ideas = \Dispatch\Service\Ideas::summary( \Dispatch\Actor::current(), $p['key'] ); ?>
		<div class="titlerow">
			<h1 class="display"><?php echo esc_html( $p['name'] ); ?> <small><?php echo esc_html( $p['key'] ); ?><?php if ( $epics_mode ) : ?> · <?php echo (int) $d['epic_count']; ?> <?php echo 1 === $d['epic_count'] ? 'epic' : 'epics'; ?> · <?php echo (int) $d['story_count']; ?> <?php echo 1 === $d['story_count'] ? 'story' : 'stories'; ?><?php endif; ?></small></h1>
			<?php // The Ideas page, as a button beside the title, so it is seen at once on a phone too (DSP-162). ?>
			<a class="button small ideasbutton" href="<?php echo esc_url( url( 'ideas', $p['key'] ) ); ?>"><?php esc_html_e( 'Ideas', 'dispatch-theme' ); ?><?php /* translators: %s: how many ideas wait to be sorted */ echo $ideas['left'] ? ' · ' . esc_html( sprintf( __( '%s to sort', 'dispatch-theme' ), number_format_i18n( $ideas['left'] ) ) ) : ''; ?></a>
			<?php // Beside it, the files agents need the owner to fetch, with how many wait (DSP-159; Assets since DSP-243). ?>
			<?php $fetch = \Dispatch\Service\Questions::downloads_waiting_for( array( $p['key'] ) )[ $p['key'] ]; ?>
			<a class="button small ideasbutton downloadsbutton" href="<?php echo esc_url( url( 'assets', $p['key'] ) ); ?>"><?php echo esc_html( 'Assets' . ( $fetch ? ' · ' . number_format( $fetch ) . ' waiting' : '' ) ); ?></a>
			<?php // And the project's Dispatch core memory, with how many items it holds (DSP-167). ?>
			<?php $core = \Dispatch\Service\CoreMemory::list( \Dispatch\Actor::current(), $p['key'] )['count']; ?>
			<a class="button small ideasbutton downloadsbutton" href="<?php echo esc_url( url( 'core_memory', $p['key'] ) ); ?>"><?php esc_html_e( 'Core memory', 'dispatch-theme' ); ?> · <?php echo esc_html( number_format_i18n( $core ) ); ?></a>
			<?php // Right after it, the viewer's memories this project's MEMORY.md shows, always, with how many wait for review when any do (DSP-170, DSP-172). ?>
			<?php $unread = \Dispatch\Service\Memory::waiting( \Dispatch\Actor::current(), $p['key'] ); ?>
			<a class="button small ideasbutton downloadsbutton memorybutton" href="<?php echo esc_url( add_query_arg( 'project', $p['key'], url( 'memory' ) ) ); ?>"><?php esc_html_e( 'Memories', 'dispatch-theme' ); ?><?php /* translators: %s: how many wait for review */ echo $unread ? ' · ' . esc_html( sprintf( __( '%s to review', 'dispatch-theme' ), number_format_i18n( $unread ) ) ) : ''; ?></a>
		</div>
		<?php if ( $p['description'] ) : ?><p class="muted"><?php echo esc_html( $p['description'] ); ?></p><?php endif; ?>
		<p class="muted small">
			<?php if ( $b['vision'] ) : ?>
				<a href="<?php echo esc_url( url( 'doc', $p['key'], 'vision' ) ); ?>"><?php esc_html_e( 'Vision', 'dispatch-theme' ); ?></a> <?php /* translators: 1: the doc's version, 2: when it was saved */ echo esc_html( sprintf( __( '(version %1$d, %2$s)', 'dispatch-theme' ), $b['vision']['version'], when( $b['vision']['updated_at'] ) ) ); ?>
			<?php else : ?>
				<?php esc_html_e( 'No vision doc yet.', 'dispatch-theme' ); ?>
			<?php endif; ?>
			· <a href="<?php echo esc_url( url( 'docs', $p['key'] ) ); ?>"><?php /* translators: %d: how many docs */ echo esc_html( sprintf( _n( '%d doc', '%d docs', count( $b['docs'] ), 'dispatch-theme' ), count( $b['docs'] ) ) ); ?></a>
		</p>
		<?php if ( $epics_mode ) : ?>
			<div class="counts">
				<?php foreach ( HEAD_COUNTS as $status ) : // stories only; Paused apart from Active, and only when there are some ?>
					<?php if ( 'paused' !== $status || $p['counts']['paused'] ) : ?>
						<span class="count"><?php echo esc_html( status_label( $status ) ); ?> <b><?php echo (int) $p['counts'][ $status ]; ?></b></span>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<div class="muted small reviewrule">
			<?php if ( $p['review'] ) : ?>
				<?php esc_html_e( 'Review by another agent is on: someone other than the agent who did the work should move it to Done. An agent may still close its own, marked self-reviewed.', 'dispatch-theme' ); ?>
			<?php else : ?>
				<?php esc_html_e( 'Agents close their own work: those stories are marked self-reviewed.', 'dispatch-theme' ); ?>
			<?php endif; ?>
			<?php if ( ! empty( $d['sharing']['can_change'] ) ) : // the project's owner (its maker) or the site's owner, as update_project allows ?>
				<form data-tool="update_project" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $p['key'], 'review' => ! $p['review'] ) ) ); ?>">
					<button type="submit" class="linkish"><?php echo esc_html( $p['review'] ? __( 'Let agents close their own work', 'dispatch-theme' ) : __( 'Turn on review by another agent', 'dispatch-theme' ) ); ?></button>
					<span class="error bad" hidden></span>
				</form>
			<?php endif; ?>
		</div>
		<?php $measured = measured_line( $b['measured'] ?? null ); ?>
		<?php if ( $measured ) : ?><p class="small measured"><b><?php esc_html_e( 'Measured size:', 'dispatch-theme' ); ?></b> <?php echo esc_html( $measured ); ?> <a href="<?php echo esc_url( url( 'calibration', $p['key'] ) ); ?>#measured"><?php esc_html_e( 'Burndown', 'dispatch-theme' ); ?></a></p><?php endif; ?>
		<?php $cost = dispatch_cost( $b['dispatch_cost'] ?? null ); ?>
		<?php if ( $cost ) : ?><p class="muted small dispatchcost<?php echo $b['dispatch_cost']['over_budget'] ? ' bad' : ''; ?>" title="<?php esc_attr_e( 'Estimated from the agents\' transcripts: Dispatch\'s calls and results, its skill and tool definitions.', 'dispatch-theme' ); ?>"><?php echo esc_html( $cost ); ?></p><?php endif; ?>
		<p class="muted small seenby">
			<?php if ( $sh['private'] ) : ?>
				<?php
				/* translators: %s: the people who see it */
				echo wp_kses( sprintf( __( '<b>Private:</b> seen by %s.', 'dispatch-theme' ), esc_html( $sh_names ? sprintf( /* translators: %s: people's names */ __( '%s and the owner', 'dispatch-theme' ), implode( ', ', $sh_names ) ) : __( 'the owner', 'dispatch-theme' ) ) ), INLINE );
				?>
			<?php else : ?>
				<?php echo wp_kses( \Dispatch\Service\Projects::shared_with_everyone() ? __( '<b>Shared:</b> everyone with a Dispatch account sees it.', 'dispatch-theme' ) : __( '<b>Shared:</b> the people on it and its maker\'s friends (read only) see it.', 'dispatch-theme' ), INLINE ); ?>
			<?php endif; ?>
		</p>
		<?php if ( $sh['can_change'] ) : ?>
			<?php
			// Who can see this (DSP-85): its maker and the owner only. Each button is a plain form posted back to the
			// board and done with Projects::update or Projects::share, as update_project does.
			$sh_form = function ( string $do, string $label, string $person = '', string $class = 'button small' ) use ( $p ) {
				?>
				<form class="moveform" method="post" action="<?php echo esc_url( url( 'board', $p['key'] ) . '#sharing' ); ?>">
					<?php wp_nonce_field( 'dispatch_share_' . $p['key'] ); ?>
					<input type="hidden" name="dispatch_form" value="sharing">
					<?php if ( 'add' === $do ) : ?>
						<label class="sr" for="share-person"><?php esc_html_e( 'A person\'s user name or email', 'dispatch-theme' ); ?></label>
						<input type="text" id="share-person" name="person" required maxlength="100" placeholder="<?php esc_attr_e( 'Their user name or email', 'dispatch-theme' ); ?>">
					<?php elseif ( '' !== $person ) : ?>
						<input type="hidden" name="person" value="<?php echo esc_attr( $person ); ?>">
					<?php endif; ?>
					<button type="submit" name="do" value="<?php echo esc_attr( $do ); ?>" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
				</form>
				<?php
			};
			?>
			<details class="panel adder sharing" id="sharing"<?php echo $sh_done || $sh_error ? ' open' : ''; ?>>
				<summary class="display"><?php esc_html_e( 'Who can see this', 'dispatch-theme' ); ?></summary>
				<?php if ( $sh_done ) : ?><p class="ok" role="status"><?php echo esc_html( $sh_done ); ?></p><?php endif; ?>
				<?php if ( $sh_error ) : ?><p class="bad" role="alert"><?php echo esc_html( $sh_error ); ?></p><?php endif; ?>
				<?php if ( $sh['private'] ) : ?>
					<p><?php echo wp_kses( __( '<b>Private.</b> Only the people below and the owner see it, their agents too.', 'dispatch-theme' ), INLINE ); ?></p>
					<?php $sh_form( 'shared', \Dispatch\Service\Projects::shared_with_everyone() ? __( 'Share it with everyone', 'dispatch-theme' ) : __( 'Share it with your friends', 'dispatch-theme' ) ); ?>
				<?php else : ?>
					<p><?php echo wp_kses( \Dispatch\Service\Projects::shared_with_everyone() ? __( '<b>Shared.</b> Everyone with a Dispatch account sees it, and their agents. Make it private and only the people below (and the owner) do.', 'dispatch-theme' ) : __( '<b>Shared.</b> The people below and your friends see it, and their agents; friends only read it. Make it private and only the people below (and the owner) do.', 'dispatch-theme' ), INLINE ); ?></p>
					<?php $sh_form( 'private', __( 'Make it private', 'dispatch-theme' ) ); ?>
				<?php endif; ?>
				<h3 class="display"><?php esc_html_e( 'People on it', 'dispatch-theme' ); ?></h3>
				<ul class="people">
					<?php foreach ( $sh['people'] as $m ) : ?>
						<li><span><?php echo esc_html( $m['name'] ); ?><?php if ( strtolower( $m['login'] ) !== strtolower( $m['name'] ) ) : ?> <span class="muted small"><?php echo esc_html( $m['login'] ); ?></span><?php endif; ?></span>
							<?php if ( $m['maker'] ) : ?>
								<span class="muted small"><?php esc_html_e( 'made it', 'dispatch-theme' ); ?></span>
							<?php else : ?>
								<?php $sh_form( 'remove', __( 'Remove', 'dispatch-theme' ), $m['login'], 'linkish' ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php $sh_form( 'add', __( 'Add', 'dispatch-theme' ) ); ?>
			</details>
		<?php endif; ?>
	</div>
	<div class="boardside">
		<?php if ( $epics_mode ) : ?>
			<?php $inbox = (int) $p['counts']['inbox']; ?>
			<a class="inboxlink" href="<?php echo esc_url( url( 'view', $p['key'], 'all' ) . '#inbox' ); ?>"><?php esc_html_e( 'Inbox', 'dispatch-theme' ); ?> <b><?php echo (int) $inbox; ?></b> · <?php echo esc_html( $inbox ? __( 'waiting for triage', 'dispatch-theme' ) : __( 'nothing waiting for triage', 'dispatch-theme' ) ); ?></a>
		<?php endif; ?>
		<?php if ( null !== $friend_of ) : ?>
			<p class="muted small readonly"><?php /* translators: %s: a friend's name */ echo esc_html( sprintf( __( '%s\'s board, shared with you as a friend: you can read it, not change it.', 'dispatch-theme' ), $friend_of ) ); ?></p>
		<?php else : ?>
		<form class="quickadd" method="post" action="<?php echo esc_url( url( 'board', $p['key'] ) ); ?>">
			<?php wp_nonce_field( 'dispatch_add_' . $p['key'] ); ?>
			<input type="text" id="qa-title" name="title" placeholder="<?php esc_attr_e( 'Add to the Inbox: one line, plain words', 'dispatch-theme' ); ?>" maxlength="200" required aria-label="<?php esc_attr_e( 'New story', 'dispatch-theme' ); ?>">
			<select name="type" aria-label="<?php esc_attr_e( 'Type', 'dispatch-theme' ); ?>">
				<?php foreach ( \Dispatch\Service\Stories::TYPES as $t ) : ?><option><?php echo esc_html( $t ); ?></option><?php endforeach; ?>
			</select>
			<button type="submit" class="button"><?php esc_html_e( 'Add', 'dispatch-theme' ); ?></button>
			<?php if ( $added ) : ?><span class="ok"><?php /* translators: 1: the new story's address, 2: its key */ echo wp_kses( sprintf( __( 'Added <a href="%1$s">%2$s</a>', 'dispatch-theme' ), esc_url( url( 'story', $added ) ), esc_html( $added ) ), INLINE ); ?></span><?php endif; ?>
			<?php if ( $problem ) : ?><span class="bad"><?php echo esc_html( $problem ); ?></span><?php endif; ?>
		</form>
		<?php endif; ?>
	</div>
</div>
<?php $n = $d['needs']; require __DIR__ . '/needs.php'; // DSP-192 ?>
<section class="every team" aria-labelledby="team-h">
	<div class="sh"><h2 class="display" id="team-h"><?php esc_html_e( 'Who\'s working', 'dispatch-theme' ); ?></h2><p class="muted small"><?php esc_html_e( 'Green is working now. A story held but paused still keeps other agents off it.', 'dispatch-theme' ); ?></p></div>
	<?php if ( ! $b['team'] ) : ?>
		<p class="muted small"><?php esc_html_e( 'No agent holds a story here right now.', 'dispatch-theme' ); ?></p>
	<?php else : ?>
		<div class="agents">
			<?php foreach ( $b['team'] as $t ) : ?>
				<?php
				$ts    = $t['stories'][0];
				$quiet = $t['quiet_minutes'];
				// Green while it works; amber when it stopped under AGENT_IDLE_MINUTES ago; grey after that, or never seen.
				$dot = $t['working_on'] ? 'live' : ( null !== $quiet && $quiet < AGENT_IDLE_MINUTES ? 'idle' : 'cold' );
				if ( $t['working_on'] ) {
					/* translators: %s: how long it has held the story, like 1h 5m */
					$state = sprintf( __( 'working, %s', 'dispatch-theme' ), minutes( $t['held_minutes'] ) );
				} elseif ( null === $quiet ) {
					$state = strtolower( status_label( $ts['status'] ) );
				} else {
					/* translators: 1: what the story is now, like paused or blocked; 2: how long ago, like 1h 46m */
					$state = sprintf( __( '%1$s %2$s ago', 'dispatch-theme' ), strtolower( status_label( $ts['status'] ) ), minutes( $quiet ) );
				}
				$more = count( $t['stories'] ) - 1;
				?>
				<div class="agent">
					<div class="top"><span class="dot <?php echo esc_attr( $dot ); ?>" aria-hidden="true"></span><b class="name display" title="<?php echo esc_attr( (string) $t['user'] ); ?>"><?php echo esc_html( $t['agent'] ); ?></b><span class="state"><?php echo esc_html( $state ); ?></span></div>
					<div class="on"><a class="key" href="<?php echo esc_url( url( 'story', $ts['key'] ) ); ?>"><?php echo esc_html( $ts['key'] ); ?></a> <?php echo esc_html( $ts['title'] ); ?></div>
					<div class="holds">
						<?php if ( ! $more ) : ?>
							<?php esc_html_e( 'Holds only this one', 'dispatch-theme' ); ?>
						<?php elseif ( $more > AGENT_HEAVY ) : ?>
							<?php
							/* translators: %s: how many more stories the agent holds */
							echo wp_kses( sprintf( __( 'Also holds <span class="heavy">%s more</span>, which keeps them from anyone else', 'dispatch-theme' ), number_format_i18n( $more ) ), INLINE );
							?>
						<?php else : ?>
							<?php
							/* translators: %s: how many more stories the agent holds */
							echo esc_html( sprintf( __( 'Also holds %s more', 'dispatch-theme' ), number_format_i18n( $more ) ) );
							?>
						<?php endif; ?>
					</div>
				</div>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>
</section>
<nav class="viewtoggle" aria-label="<?php esc_attr_e( 'What the board shows', 'dispatch-theme' ); ?>">
	<?php
	// The list, or the kanban board of epics or of every story (DSP-196); each is remembered for the person.
	$layouts = array(
		'list'  => __( 'List', 'dispatch-theme' ),
		'epics' => __( 'Epics board', 'dispatch-theme' ),
		'all'   => __( 'All stories', 'dispatch-theme' ),
	);
	foreach ( $layouts as $layout => $label ) :
		?><a href="<?php echo esc_url( url( 'view', $p['key'], $layout ) ); ?>"<?php echo $layout === $d['mode'] ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a><?php
	endforeach;
	?>
</nav>
