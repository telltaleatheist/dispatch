<?php
/**
 * Where each version stands (DSP-194): a row per top-level epic, grouped In progress, Up next and Done, each with one
 * bar for every state, how far it has got, who is on it and chips for the counts. A row opens in place to its lanes
 * (lanes.php, fetched); without the script it is a link to the epic's own board. EPIC_ROWS show at first, the rest
 * behind "Show the other N" (?epics=all without the script). $d is the epics board (epics_board()).
 *
 * An open epic's row can be moved within its group (DSP-226): dragged, moved with Alt+arrow keys (Alt+Shift for the
 * top or bottom), or with its buttons. It moves the epic in the project's queue, which sets the order here.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$groups = array(
	'progress' => array( __( 'In progress', 'dispatch-theme' ), '' ),
	'next'     => array( __( 'Up next', 'dispatch-theme' ), __( 'nothing started yet', 'dispatch-theme' ) ),
	'done'     => array( __( 'Done', 'dispatch-theme' ), '' ),
);
$every_row = isset( $_GET['epics'] ) && 'all' === $_GET['epics']; // phpcs:ignore WordPress.Security.NonceVerification -- "Show the other N" without the script
$rows      = array_sum( array_map( 'count', $d['epic_columns'] ) );
$i         = 0;
$later     = fn( int $i ) => ! $every_row && $i >= EPIC_ROWS ? ' hidden data-later' : ''; // the rows after the first EPIC_ROWS
$movable   = ! isset( $friend_of ) || null === $friend_of; // boardhead.php's: a friend's board is read only
?>
<section class="every versions" id="versions" aria-labelledby="versions-h">
	<div class="sh">
		<h2 class="display" id="versions-h"><?php esc_html_e( 'Where each version stands', 'dispatch-theme' ); ?></h2>
		<div class="legend muted small"><span><i class="done"></i><?php esc_html_e( 'Done', 'dispatch-theme' ); ?></span><span><i class="active"></i><?php esc_html_e( 'Being worked on', 'dispatch-theme' ); ?></span><span><i class="review"></i><?php esc_html_e( 'Waiting to be checked', 'dispatch-theme' ); ?></span><span><i class="blocked"></i><?php esc_html_e( 'Blocked', 'dispatch-theme' ); ?></span><span><i class="ready"></i><?php esc_html_e( 'Not started', 'dispatch-theme' ); ?></span></div>
	</div>
	<?php if ( ! $rows ) : ?>
		<p class="muted small"><?php esc_html_e( 'No epics yet. A lead groups the stories into epics, one for each version.', 'dispatch-theme' ); ?></p>
	<?php else : ?>
		<div class="epics">
			<?php foreach ( $groups as $group => [ $label, $note ] ) : ?>
				<?php
				$epics = $d['epic_columns'][ $group ];
				if ( ! $epics ) {
					continue;
				}
				?>
				<div class="group"<?php echo $later( $i ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes ?>><?php echo esc_html( $label . ' · ' . number_format_i18n( count( $epics ) ) . ( $note ? ' · ' . $note : '' ) ); ?></div>
				<?php foreach ( $epics as $e ) : ?>
					<?php
					$t    = $e['tally'];
					$slug = $e['key'] ? (string) substr( $e['key'], strrpos( $e['key'], '-' ) + 1 ) : 'none';
					$fig  = sprintf(
						/* translators: 1: the share of stories done, like 40%; 2: how many stories are done; 3: how many there are */
						_n( '<b>%1$s</b> · %2$s of %3$s story done', '<b>%1$s</b> · %2$s of %3$s stories done', $t['n'], 'dispatch-theme' ),
						( $t['n'] ? (int) round( 100 * $t['done'] / $t['n'] ) : 0 ) . '%',
						number_format_i18n( $t['done'] ),
						number_format_i18n( $t['n'] )
					);
					if ( $t['points'] ) {
						/* translators: 1: points done, 2: points in all */
						$fig .= ' · ' . sprintf( __( '%1$s of %2$s points', 'dispatch-theme' ), number_format_i18n( $t['points_done'] ), number_format_i18n( $t['points'] ) );
					}
					if ( $t['holders'] ) {
						$fig .= ' · ' . implode( ', ', $t['holders'] );
					}
					$chips = array();
					if ( $t['active'] ) {
						/* translators: %s: how many stories are being worked on */
						$chips['active'] = sprintf( __( '%s being worked on', 'dispatch-theme' ), number_format_i18n( $t['active'] ) );
					}
					if ( $t['review'] ) {
						/* translators: %s: how many stories wait to be checked */
						$chips['review'] = sprintf( __( '%s to check', 'dispatch-theme' ), number_format_i18n( $t['review'] ) );
					}
					if ( $t['blocked'] ) {
						/* translators: %s: how many stories are blocked */
						$chips['blocked'] = sprintf( _nx( '%s blocked', '%s blocked', $t['blocked'], 'how many stories', 'dispatch-theme' ), number_format_i18n( $t['blocked'] ) );
					}
					if ( ! $t['n'] ) {
						$chips['none'] = __( 'No stories yet', 'dispatch-theme' );
					}
					?>
					<?php $place = $movable && 'done' !== $group && $e['key'] && null !== ( $e['order'] ?? null ) ? (int) $e['order'] : 0; ?>
					<div class="eprow"<?php echo $later( $i ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed attributes ?>>
					<a class="ep<?php echo 'next' === $group ? ' dim' : ''; ?>" href="<?php echo esc_url( $e['href'] ); ?>" data-epx="<?php echo esc_attr( $slug ); ?>" aria-expanded="false" aria-controls="epx-<?php echo esc_attr( $slug ); ?>"<?php if ( $place ) : ?> draggable="true" data-key="<?php echo esc_attr( $e['key'] ); ?>" data-place="<?php echo (int) $place; ?>" data-group="<?php echo esc_attr( $group ); ?>" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"<?php endif; ?>>
						<span class="nm"><?php if ( $e['key'] ) : ?><span class="key"><?php echo esc_html( $e['key'] ); ?></span><?php endif; ?><?php if ( $e['standing'] ) : ?> <span class="tag"><?php esc_html_e( 'ongoing', 'dispatch-theme' ); ?></span><?php endif; ?><b><?php echo esc_html( $e['title'] ); ?></b></span>
						<span class="meter"><?php if ( $t['n'] ) : ?><?php require __DIR__ . '/progress.php'; ?><?php else : ?><span class="progress"></span><?php endif; ?>
							<span class="fig"><?php echo wp_kses( $fig, INLINE ); ?><?php if ( unsized_note( $t ) ) : ?> · <?php echo esc_html( unsized_note( $t ) ); ?><?php endif; ?></span></span>
						<span class="chips"><?php foreach ( $chips as $kind => $words ) : ?><span class="chip <?php echo esc_attr( $kind ); ?>"><?php echo esc_html( $words ); ?></span><?php endforeach; ?></span>
					</a>
					<?php if ( $place ) : ?>
						<?php /* translators: %s: an epic's key, like APP-12 */ $move_label = sprintf( __( 'Move %s', 'dispatch-theme' ), $e['key'] ); ?>
						<span class="emove" role="group" aria-label="<?php echo esc_attr( $move_label ); ?>">
							<button type="button" data-move="top" title="<?php esc_attr_e( 'Move to the top', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'Move to the top', 'dispatch-theme' ); ?>">⤒</button>
							<button type="button" data-move="up" title="<?php esc_attr_e( 'Move up (Alt+↑)', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'Move up', 'dispatch-theme' ); ?>">↑</button>
							<button type="button" data-move="down" title="<?php esc_attr_e( 'Move down (Alt+↓)', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'Move down', 'dispatch-theme' ); ?>">↓</button>
							<button type="button" data-move="bottom" title="<?php esc_attr_e( 'Move to the bottom', 'dispatch-theme' ); ?>" aria-label="<?php esc_attr_e( 'Move to the bottom', 'dispatch-theme' ); ?>">⤓</button>
						</span>
					<?php endif; ?>
					</div>
					<div class="epx" id="epx-<?php echo esc_attr( $slug ); ?>" data-epx-load="<?php echo esc_url( add_query_arg( 'epic_part', $slug ) ); ?>" hidden></div>
					<?php ++$i; ?>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</div>
		<?php if ( ! $every_row && $rows > EPIC_ROWS ) : ?>
			<div class="more" data-epics-more><span><?php
				/* translators: 1: how many versions are shown, 2: how many there are */
				echo esc_html( sprintf( __( '%1$s of %2$s versions', 'dispatch-theme' ), number_format_i18n( EPIC_ROWS ), number_format_i18n( $rows ) ) );
			?></span><a class="button small" href="<?php echo esc_url( add_query_arg( 'epics', 'all' ) . '#versions' ); ?>"><?php
				/* translators: %s: how many more versions there are */
				echo esc_html( sprintf( __( 'Show the other %s', 'dispatch-theme' ), number_format_i18n( $rows - EPIC_ROWS ) ) );
			?></a></div>
		<?php endif; ?>
	<?php endif; ?>
</section>
