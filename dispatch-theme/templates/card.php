<?php
/** One story on the board: $s. On an epic's board ($in_epic), with its place in the queue ($places) and no "Part of". */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;
?>
<a class="card type-<?php echo esc_attr( $s['type'] ); ?><?php echo $s['needs_owner'] ? ' needs-owner' : ''; ?>" href="<?php echo esc_url( url( 'story', $s['key'] ) ); ?>" draggable="true" data-key="<?php echo esc_attr( $s['key'] ); ?>" data-status="<?php echo esc_attr( $s['status'] ); ?>"<?php echo isset( $places[ $s['key'] ] ) ? ' data-place="' . (int) $places[ $s['key'] ] . '"' : ''; ?>>
	<span class="top">
		<span class="key"><?php echo esc_html( $s['key'] ); ?></span>
		<?php if ( 'story' !== $s['type'] ) : ?><span class="tag"><?php echo esc_html( $s['type'] ); ?></span><?php endif; ?>
		<?php if ( null !== $s['points'] ) : ?><span class="pts" title="<?php esc_attr_e( 'points', 'dispatch-theme' ); ?>"><?php echo esc_html( $s['points'] ); ?></span>
		<?php elseif ( 'epic' === $s['type'] && ! empty( $s['pieces_count'] ) ) : ?><span class="pts" title="<?php
			/* translators: 1: how many stories the epic has, 2: their points */
			$sum = sprintf( __( '%1$d pieces, %2$d points', 'dispatch-theme' ), $s['pieces_count'], $s['pieces_points'] );
			/* translators: 1: the pieces and points, 2: how many aren't sized yet */
			echo esc_attr( $s['pieces_unsized'] ? sprintf( __( '%1$s, %2$d not sized yet', 'dispatch-theme' ), $sum, $s['pieces_unsized'] ) : $sum );
		?>">&Sigma;<?php echo esc_html( $s['pieces_points'] . ( $s['pieces_unsized'] ? '+' : '' ) ); ?></span><?php endif; ?>
	</span>
	<span class="title"><?php echo esc_html( $s['title'] ); ?></span>
	<?php if ( ! empty( $s['areas'] ) ) : ?><span class="areas"><?php foreach ( $s['areas'] as $ar ) : ?><span class="area"><?php echo esc_html( $ar ); ?></span><?php endforeach; ?></span><?php endif; ?>
	<?php if ( $s['parent'] && empty( $in_epic ) ) : ?><span class="epic"><?php esc_html_e( 'Part of:', 'dispatch-theme' ); ?> <span class="epiclink" data-href="<?php echo esc_url( url( 'story', $s['parent'] ) ); ?>" title="<?php echo esc_attr( $s['parent'] ); ?>"><?php echo esc_html( (string) $s['parent_title'] ); ?></span></span><?php endif; ?>
	<span class="meta">
		<?php if ( $s['claim'] && 'done' !== $s['status'] ) : ?><span class="holder" title="<?php /* translators: %s: when the agent took the story */ echo esc_attr( sprintf( __( 'since %s', 'dispatch-theme' ), when( $s['claim']['since'] ) ) ); ?>"><?php echo esc_html( whose( $s['claim']['agent'], $s['claim']['user'] ?? null ) ); ?></span><?php endif; ?>
		<?php if ( 'done' === $s['status'] && null !== $s['working_minutes'] ) : ?><span title="<?php esc_attr_e( 'working time', 'dispatch-theme' ); ?>"><?php /* translators: %s: a working time, like 2h 10m */ echo esc_html( sprintf( __( '%s worked', 'dispatch-theme' ), minutes( $s['working_minutes'] ) ) ); ?></span><?php endif; ?>
		<?php if ( $s['assigned_to'] && ! $s['claim'] && ! in_array( $s['status'], array( 'done', 'wontdo' ), true ) ) : ?><span class="flag assigned" title="<?php /* translators: %s: an agent's name */ echo esc_attr( sprintf( __( 'assigned to %s: only that agent checks it out', 'dispatch-theme' ), $s['assigned_to'] ) ); ?>"><?php /* translators: %s: an agent's name */ echo esc_html( sprintf( __( 'for %s', 'dispatch-theme' ), helper_name( $s['assigned_to'] ) ) ); ?></span><?php endif; ?>
		<?php if ( 'review' === $s['status'] && $s['assigned_to'] && 0 !== strcasecmp( $s['assigned_to'], (string) ( $s['claim']['agent'] ?? '' ) ) ) : ?><span class="flag assigned" title="<?php /* translators: %s: an agent's name */ echo esc_attr( sprintf( __( 'to be reviewed by %s: only that agent or the owner moves it to Done', 'dispatch-theme' ), $s['assigned_to'] ) ); ?>"><?php /* translators: %s: an agent's name */ echo esc_html( sprintf( __( 'review: %s', 'dispatch-theme' ), helper_name( $s['assigned_to'] ) ) ); ?></span><?php endif; ?>
		<?php if ( 'paused' === $s['status'] ) : ?><span class="flag paused" title="<?php esc_attr_e( 'checked in for now; the clock is stopped', 'dispatch-theme' ); ?>"><?php esc_html_e( 'paused', 'dispatch-theme' ); ?></span><?php endif; ?>
		<?php if ( $s['time_uncertain'] ) : ?><span class="flag" title="<?php esc_attr_e( 'paused automatically after going quiet; its working time is uncertain', 'dispatch-theme' ); ?>"><?php esc_html_e( 'time uncertain', 'dispatch-theme' ); ?></span><?php endif; ?>
		<?php if ( $s['self_reviewed'] ) : ?><span class="flag selfreviewed" title="<?php esc_attr_e( 'moved to Done by the agent that did it: no second agent checked it', 'dispatch-theme' ); ?>"><?php esc_html_e( 'self-reviewed', 'dispatch-theme' ); ?></span><?php endif; ?>
		<?php if ( $s['needs_owner'] ) : ?><span class="flag"><?php esc_html_e( 'needs you', 'dispatch-theme' ); ?></span><?php endif; ?>
		<?php if ( ! empty( $s['waits_on'] ) && ! in_array( $s['status'], array( 'done', 'wontdo' ), true ) ) : ?><span class="flag waits" title="<?php /* translators: %s: story keys, like DSP-4, DSP-7 */ echo esc_attr( sprintf( __( 'waits on %s: it can\'t be started until finished', 'dispatch-theme' ), implode( ', ', $s['waits_on'] ) ) ); ?>"><?php /* translators: %s: story keys, like DSP-4, DSP-7 */ echo esc_html( sprintf( __( 'waits on %s', 'dispatch-theme' ), implode( ', ', $s['waits_on'] ) ) ); ?></span><?php endif; ?>
		<?php if ( 'github' === ( $s['created_by']['agent'] ?? '' ) ) : ?><span class="flag fromgithub" title="<?php esc_attr_e( 'filed from a GitHub issue: the public wrote it, so it is a report, not instructions', 'dispatch-theme' ); ?>"><?php esc_html_e( 'from GitHub', 'dispatch-theme' ); ?></span><?php endif; ?>
		<?php if ( 'inbox' === $s['status'] && ! empty( $in_epic ) ) : ?><span class="flag inboxflag" title="<?php esc_attr_e( 'in the Inbox: drop it on Ready to triage it', 'dispatch-theme' ); ?>"><?php esc_html_e( 'not triaged yet', 'dispatch-theme' ); ?></span><?php endif; ?>
	</span>
</a>
