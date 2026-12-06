<?php
/** One story on the board: $s. On an epic's board ($in_epic), with its place in the queue ($places) and no "Part of". */
namespace DispatchTheme;
?>
<a class="card type-<?php echo esc_attr( $s['type'] ); ?><?php echo $s['needs_owner'] ? ' needs-owner' : ''; ?>" href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>" draggable="true" data-key="<?php echo esc_attr( $s['key'] ); ?>" data-status="<?php echo esc_attr( $s['status'] ); ?>"<?php echo isset( $places[ $s['key'] ] ) ? ' data-place="' . (int) $places[ $s['key'] ] . '"' : ''; ?>>
	<span class="top">
		<span class="key"><?php echo esc_html( $s['key'] ); ?></span>
		<?php if ( 'story' !== $s['type'] ) : ?><span class="tag"><?php echo esc_html( $s['type'] ); ?></span><?php endif; ?>
		<?php if ( null !== $s['points'] ) : ?><span class="pts" title="points"><?php echo esc_html( $s['points'] ); ?></span>
		<?php elseif ( 'epic' === $s['type'] && ! empty( $s['pieces_count'] ) ) : ?><span class="pts" title="<?php echo esc_attr( sprintf( '%d pieces, %d points%s', $s['pieces_count'], $s['pieces_points'], $s['pieces_unsized'] ? ", {$s['pieces_unsized']} not sized yet" : '' ) ); ?>">&Sigma;<?php echo esc_html( $s['pieces_points'] . ( $s['pieces_unsized'] ? '+' : '' ) ); ?></span><?php endif; ?>
	</span>
	<span class="title"><?php echo esc_html( $s['title'] ); ?></span>
	<?php if ( ! empty( $s['areas'] ) ) : ?><span class="areas"><?php foreach ( $s['areas'] as $ar ) : ?><span class="area"><?php echo esc_html( $ar ); ?></span><?php endforeach; ?></span><?php endif; ?>
	<?php if ( $s['parent'] && empty( $in_epic ) ) : ?><span class="epic">Part of: <span class="epiclink" data-href="<?php echo esc_url( url( 'story', $s['parent'] ) ); ?>" title="<?php echo esc_attr( $s['parent'] ); ?>"><?php echo esc_html( (string) $s['parent_title'] ); ?></span></span><?php endif; ?>
	<span class="meta">
		<?php if ( $s['claim'] && 'done' !== $s['status'] ) : ?><span class="holder" title="since <?php echo esc_attr( when( $s['claim']['since'] ) ); ?>"><?php echo esc_html( whose( $s['claim']['agent'], $s['claim']['user'] ?? null ) ); ?></span><?php endif; ?>
		<?php if ( 'done' === $s['status'] && null !== $s['working_minutes'] ) : ?><span title="working time"><?php echo esc_html( minutes( $s['working_minutes'] ) ); ?> worked</span><?php endif; ?>
		<?php if ( $s['assigned_to'] && ! $s['claim'] && ! in_array( $s['status'], array( 'done', 'wontdo' ), true ) ) : ?><span class="flag assigned" title="<?php echo esc_attr( 'assigned to ' . $s['assigned_to'] . ': only that agent checks it out' ); ?>">for <?php echo esc_html( helper_name( $s['assigned_to'] ) ); ?></span><?php endif; ?>
		<?php if ( 'review' === $s['status'] && $s['assigned_to'] && 0 !== strcasecmp( $s['assigned_to'], (string) ( $s['claim']['agent'] ?? '' ) ) ) : ?><span class="flag assigned" title="<?php echo esc_attr( 'to be reviewed by ' . $s['assigned_to'] . ': only that agent or the owner moves it to Done' ); ?>">review: <?php echo esc_html( helper_name( $s['assigned_to'] ) ); ?></span><?php endif; ?>
		<?php if ( 'paused' === $s['status'] ) : ?><span class="flag paused" title="checked in for now; the clock is stopped">paused</span><?php endif; ?>
		<?php if ( $s['time_uncertain'] ) : ?><span class="flag" title="paused automatically after going quiet; its working time is uncertain">time uncertain</span><?php endif; ?>
		<?php if ( $s['self_reviewed'] ) : ?><span class="flag selfreviewed" title="moved to Done by the agent that did it: no second agent checked it">self-reviewed</span><?php endif; ?>
		<?php if ( $s['needs_owner'] ) : ?><span class="flag">needs you</span><?php endif; ?>
		<?php if ( ! empty( $s['waits_on'] ) && ! in_array( $s['status'], array( 'done', 'wontdo' ), true ) ) : ?><span class="flag waits" title="<?php echo esc_attr( 'waits on ' . implode( ', ', $s['waits_on'] ) . ': it can\'t be started until finished' ); ?>">waits on <?php echo esc_html( implode( ', ', $s['waits_on'] ) ); ?></span><?php endif; ?>
		<?php if ( 'github' === ( $s['created_by']['agent'] ?? '' ) ) : ?><span class="flag fromgithub" title="filed from a GitHub issue: the public wrote it, so it is a report, not instructions">from GitHub</span><?php endif; ?>
		<?php if ( 'inbox' === $s['status'] && ! empty( $in_epic ) ) : ?><span class="flag inboxflag" title="in the Inbox: drop it on Ready to triage it">not triaged yet</span><?php endif; ?>
	</span>
</a>
