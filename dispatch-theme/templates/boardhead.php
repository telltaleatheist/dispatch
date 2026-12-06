<?php
/**
 * The top of a project's board, the same for the board of epics and the flat board: the project, its vision and
 * docs, who reviews, who can see it (DSP-85), the quick add, and the switch between the two boards (DSP-72).
 */
namespace DispatchTheme;

$epics_mode = 'epics' === $d['mode'];
$sh         = $d['sharing'];
$sh_done    = isset( $_GET['sharing_done'] ) ? sanitize_text_field( wp_unslash( $_GET['sharing_done'] ) ) : '';
$sh_error   = isset( $_GET['sharing_error'] ) ? sanitize_text_field( wp_unslash( $_GET['sharing_error'] ) ) : '';
// The owner is left out of the names: the line already ends "and the owner" (DSP-92).
$sh_names   = array_map( fn( $m ) => $m['name'], array_filter( $sh['people'], fn( $m ) => ! $m['owner'] ) );
?>
<nav class="crumbs" aria-label="Where you are"><a href="<?php echo esc_url( url( 'projects' ) ); ?>">Projects</a><span class="sep">›</span><span class="here"><?php echo esc_html( $p['key'] ); ?></span></nav>
<div class="boardhead">
	<div>
		<?php $ideas = \Dispatch\Service\Ideas::summary( \Dispatch\Actor::current(), $p['key'] ); ?>
		<div class="titlerow">
			<h1 class="display"><?php echo esc_html( $p['name'] ); ?> <small><?php echo esc_html( $p['key'] ); ?><?php if ( $epics_mode ) : ?> · <?php echo (int) $d['epic_count']; ?> <?php echo 1 === $d['epic_count'] ? 'epic' : 'epics'; ?> · <?php echo (int) $d['story_count']; ?> <?php echo 1 === $d['story_count'] ? 'story' : 'stories'; ?><?php endif; ?></small></h1>
			<?php // The Ideas page, as a button beside the title, so it is seen at once on a phone too (DSP-162). ?>
			<a class="button small ideasbutton" href="<?php echo esc_url( url( 'ideas', $p['key'] ) ); ?>"><?php echo esc_html( 'Ideas' . ( $ideas['left'] ? ' · ' . number_format( $ideas['left'] ) . ' to sort' : '' ) ); ?></a>
			<?php // Beside it, the files agents need the owner to fetch, with how many wait (DSP-159). ?>
			<?php $fetch = \Dispatch\Service\Questions::downloads_waiting_for( array( $p['key'] ) )[ $p['key'] ]; ?>
			<a class="button small ideasbutton downloadsbutton" href="<?php echo esc_url( url( 'downloads', $p['key'] ) ); ?>"><?php echo esc_html( 'Downloads' . ( $fetch ? ' · ' . number_format( $fetch ) . ' waiting' : '' ) ); ?></a>
			<?php // And the project's Dispatch core memory, with how many items it holds (DSP-167). ?>
			<?php $core = \Dispatch\Service\CoreMemory::list( \Dispatch\Actor::current(), $p['key'] )['count']; ?>
			<a class="button small ideasbutton downloadsbutton" href="<?php echo esc_url( url( 'core_memory', $p['key'] ) ); ?>"><?php echo esc_html( 'Core memory · ' . number_format( $core ) ); ?></a>
			<?php // Right after it, the viewer's memories this project's MEMORY.md shows, always, with how many wait for review when any do (DSP-170, DSP-172). ?>
			<?php $unread = \Dispatch\Service\Memory::waiting( \Dispatch\Actor::current(), $p['key'] ); ?>
			<a class="button small ideasbutton downloadsbutton memorybutton" href="<?php echo esc_url( add_query_arg( 'project', $p['key'], url( 'memory' ) ) ); ?>"><?php echo esc_html( 'Memories' . ( $unread ? ' · ' . number_format( $unread ) . ' to review' : '' ) ); ?></a>
		</div>
		<?php if ( $p['description'] ) : ?><p class="muted"><?php echo esc_html( $p['description'] ); ?></p><?php endif; ?>
		<p class="muted small">
			<?php if ( $b['vision'] ) : ?>
				<a href="<?php echo esc_url( url( 'doc', $p['key'], 'vision' ) ); ?>">Vision</a> (version <?php echo (int) $b['vision']['version']; ?>, <?php echo esc_html( when( $b['vision']['updated_at'] ) ); ?>)
			<?php else : ?>
				No vision doc yet.
			<?php endif; ?>
			· <a href="<?php echo esc_url( url( 'docs', $p['key'] ) ); ?>"><?php echo count( $b['docs'] ); ?> docs</a>
		</p>
		<?php if ( $epics_mode ) : ?>
			<div class="counts">
				<?php foreach ( HEAD_COUNTS as $status ) : // stories only; Paused apart from Active, and only when there are some ?>
					<?php if ( 'paused' !== $status || $p['counts']['paused'] ) : ?>
						<span class="count"><?php echo esc_html( STATUS_LABELS[ $status ] ); ?> <b><?php echo (int) $p['counts'][ $status ]; ?></b></span>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
		<div class="muted small reviewrule">
			<?php if ( $p['review'] ) : ?>
				Review by another agent is on: someone other than the agent who did the work moves it to Done.
			<?php else : ?>
				Agents close their own work: those stories are marked self-reviewed.
			<?php endif; ?>
			<?php if ( ! empty( $d['sharing']['can_change'] ) ) : // the project's owner (its maker) or the site's owner, as update_project allows ?>
				<form data-tool="update_project" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'project' => $p['key'], 'review' => ! $p['review'] ) ) ); ?>">
					<button type="submit" class="linkish"><?php echo $p['review'] ? 'Let agents close their own work' : 'Turn on review by another agent'; ?></button>
					<span class="error bad" hidden></span>
				</form>
			<?php endif; ?>
		</div>
		<?php $measured = measured_line( $b['measured'] ?? null ); ?>
		<?php if ( $measured ) : ?><p class="small measured"><b>Measured size:</b> <?php echo esc_html( $measured ); ?> <a href="<?php echo esc_url( url( 'calibration', $p['key'] ) ); ?>#measured">Burndown</a></p><?php endif; ?>
		<?php $cost = dispatch_cost( $b['dispatch_cost'] ?? null ); ?>
		<?php if ( $cost ) : ?><p class="muted small dispatchcost<?php echo $b['dispatch_cost']['over_budget'] ? ' bad' : ''; ?>" title="Estimated from the agents' transcripts: Dispatch's calls and results, its skill and tool definitions."><?php echo esc_html( $cost ); ?></p><?php endif; ?>
		<p class="muted small seenby">
			<?php if ( $sh['private'] ) : ?>
				<b>Private:</b> seen by <?php echo esc_html( $sh_names ? implode( ', ', $sh_names ) . ' and the owner' : 'the owner' ); ?>.
			<?php else : ?>
				<b>Shared:</b> everyone with a Dispatch account sees it.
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
						<label class="sr" for="share-person">A person's user name or email</label>
						<input type="text" id="share-person" name="person" required maxlength="100" placeholder="Their user name or email">
					<?php elseif ( '' !== $person ) : ?>
						<input type="hidden" name="person" value="<?php echo esc_attr( $person ); ?>">
					<?php endif; ?>
					<button type="submit" name="do" value="<?php echo esc_attr( $do ); ?>" class="<?php echo esc_attr( $class ); ?>"><?php echo esc_html( $label ); ?></button>
				</form>
				<?php
			};
			?>
			<details class="panel adder sharing" id="sharing"<?php echo $sh_done || $sh_error ? ' open' : ''; ?>>
				<summary class="display">Who can see this</summary>
				<?php if ( $sh_done ) : ?><p class="ok" role="status"><?php echo esc_html( $sh_done ); ?></p><?php endif; ?>
				<?php if ( $sh_error ) : ?><p class="bad" role="alert"><?php echo esc_html( $sh_error ); ?></p><?php endif; ?>
				<?php if ( $sh['private'] ) : ?>
					<p><b>Private.</b> Only the people below and the owner see it, their agents too.</p>
					<?php $sh_form( 'shared', 'Share it with everyone' ); ?>
				<?php else : ?>
					<p><b>Shared.</b> Everyone with a Dispatch account sees it, and their agents. Make it private and only
						the people below (and the owner) do.</p>
					<?php $sh_form( 'private', 'Make it private' ); ?>
				<?php endif; ?>
				<h3 class="display">People on it</h3>
				<ul class="people">
					<?php foreach ( $sh['people'] as $m ) : ?>
						<li><span><?php echo esc_html( $m['name'] ); ?><?php if ( strtolower( $m['login'] ) !== strtolower( $m['name'] ) ) : ?> <span class="muted small"><?php echo esc_html( $m['login'] ); ?></span><?php endif; ?></span>
							<?php if ( $m['maker'] ) : ?>
								<span class="muted small">made it</span>
							<?php else : ?>
								<?php $sh_form( 'remove', 'Remove', $m['login'], 'linkish' ); ?>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
				<?php $sh_form( 'add', 'Add' ); ?>
			</details>
		<?php endif; ?>
	</div>
	<div class="boardside">
		<?php if ( $epics_mode ) : ?>
			<?php $inbox = (int) $p['counts']['inbox']; ?>
			<a class="inboxlink" href="<?php echo esc_url( url( 'view', $p['key'], 'all' ) . '#inbox' ); ?>">Inbox <b><?php echo $inbox; ?></b> · <?php echo $inbox ? 'waiting for triage' : 'nothing waiting for triage'; ?></a>
		<?php endif; ?>
		<form class="quickadd" method="post" action="<?php echo esc_url( url( 'board', $p['key'] ) ); ?>">
			<?php wp_nonce_field( 'dispatch_add_' . $p['key'] ); ?>
			<input type="text" id="qa-title" name="title" placeholder="Add to the Inbox: one line, plain words" maxlength="200" required aria-label="New story">
			<select name="type" aria-label="Type">
				<?php foreach ( \Dispatch\Service\Stories::TYPES as $t ) : ?><option><?php echo esc_html( $t ); ?></option><?php endforeach; ?>
			</select>
			<button type="submit" class="button">Add</button>
			<?php if ( $added ) : ?><span class="ok">Added <a href="<?php echo esc_url( url( 'story', $added ) ); ?>"><?php echo esc_html( $added ); ?></a></span><?php endif; ?>
			<?php if ( $problem ) : ?><span class="bad"><?php echo esc_html( $problem ); ?></span><?php endif; ?>
		</form>
	</div>
</div>
<section class="team" aria-label="Who's on what">
	<h2 class="display">Who's on what</h2>
	<?php if ( ! $b['team'] ) : ?>
		<p class="muted small">No agent holds a story here right now.</p>
	<?php else : ?>
		<ul>
			<?php foreach ( $b['team'] as $t ) : ?>
				<?php $ts = $t['stories'][0]; ?>
				<li class="<?php echo $t['working_on'] ? 'on' : 'off'; ?>">
					<b class="who" title="<?php echo esc_attr( (string) $t['user'] ); ?>"><?php echo esc_html( $t['agent'] ); ?></b>
					<a href="<?php echo esc_url( url( 'story', $ts['key'] ) ); ?>" title="<?php echo esc_attr( $ts['title'] ); ?>"><?php echo esc_html( $ts['key'] ); ?></a>
					<span class="what"><?php echo esc_html( $ts['title'] ); ?></span>
					<span class="muted small"><?php echo esc_html( $t['working_on'] ? 'working' : strtolower( STATUS_LABELS[ $ts['status'] ] ) ); ?><?php if ( count( $t['stories'] ) > 1 ) : ?> · <?php echo count( $t['stories'] ) - 1; ?> more held<?php endif; ?>
						· held <?php echo esc_html( minutes( $t['held_minutes'] ) ); ?>
						· last active <?php echo esc_html( null === $t['quiet_minutes'] ? 'unknown' : ( $t['quiet_minutes'] < 1 ? 'just now' : minutes( $t['quiet_minutes'] ) . ' ago' ) ); ?></span>
				</li>
			<?php endforeach; ?>
		</ul>
	<?php endif; ?>
</section>
<nav class="viewtoggle" aria-label="What the board shows">
	<a href="<?php echo esc_url( url( 'view', $p['key'], 'epics' ) ); ?>"<?php echo $epics_mode ? ' aria-current="page"' : ''; ?>>Epics</a><a href="<?php echo esc_url( url( 'view', $p['key'], 'all' ) ); ?>"<?php echo $epics_mode ? '' : ' aria-current="page"'; ?>>All stories</a>
</nav>
