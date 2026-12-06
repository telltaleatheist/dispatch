<?php
/**
 * An epic's progress bar: $t, a tally. Each part's width is its points (done, review, active, blocked, ready), or its
 * cards when the tally's bar goes by cards (epic_tally).
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;
?>
<span class="progress" role="img" aria-label="<?php echo esc_attr( sprintf( '%s of %s %s done', number_format( $t['done'] ), number_format( $t['n'] ), 1 === $t['n'] ? 'card' : 'cards' ) ); ?>"><?php foreach ( $t['bar'] as $part => $width ) : ?><?php if ( $width ) : ?><i class="<?php echo esc_attr( $part ); ?>" style="flex:<?php echo (int) $width; ?>"></i><?php endif; ?><?php endforeach; ?></span>
