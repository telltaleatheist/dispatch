<?php
/**
 * A project's Downloads page (DSP-159): the files agents need the owner to fetch (a model behind their login, a
 * purchase), open ones first, newest first. Each link is shown, never fetched by the server. The owner marks one
 * Downloaded, saying where it was put, or Won't get, saying why; the stories waiting on it are told either way.
 */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$key   = $d['project']['key'];
$all   = $d['downloads'];
$open  = count( array_filter( $all, fn( $q ) => 'open' === $q['status'] ) );
$label = array( 'open' => 'waiting', 'downloaded' => 'Downloaded', 'wont_get' => "Won't get", 'withdrawn' => 'Withdrawn' );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<div class="downloads">
	<h1 class="display"><?php esc_html_e( 'Downloads', 'dispatch-theme' ); ?> <small><?php
		/* translators: 1: how many downloads wait, 2: how many there are in all */
		echo esc_html( sprintf( __( '%1$s waiting · %2$s in all', 'dispatch-theme' ), number_format_i18n( $open ), number_format_i18n( count( $all ) ) ) );
	?></small></h1>
	<p class="muted small"><?php esc_html_e( 'Files agents need you to fetch, the ones waiting first, newest first. Each story asking for one waits on it until it is marked Downloaded. Agents ask with ask_owner and download.', 'dispatch-theme' ); ?></p>
	<?php if ( ! $all ) : ?>
		<p class="muted"><?php esc_html_e( 'Nothing to download yet. When an agent needs a file only you can get, like a model behind your Sketchfab login, it shows up here with its link.', 'dispatch-theme' ); ?></p>
	<?php endif; ?>
	<?php foreach ( $all as $q ) : ?>
		<article class="panel downloaditem dl-<?php echo esc_attr( $q['status'] ); ?>" id="q-<?php echo (int) $q['id']; ?>">
			<div class="ideameta">
				<span class="muted small">Q<?php echo (int) $q['id']; ?></span>
				<span class="tag state <?php echo esc_attr( $q['status'] ); ?>"><?php echo esc_html( $label[ $q['status'] ] ?? $q['status'] ); ?></span>
				<?php foreach ( $q['for'] as $story ) : ?>
					<a class="small" href="<?php echo esc_url( url( 'story', $story ) ); ?>"><?php echo esc_html( $story ); ?></a>
				<?php endforeach; ?>
				<span class="muted small"><?php echo esc_html( $q['asked_by']['agent'] . ' · ' . when( $q['asked_at'] ) ); ?></span>
			</div>
			<h2><?php echo esc_html( $q['what'] ); ?></h2>
			<p class="dllink"><a href="<?php echo esc_url( $q['url'], array( 'http', 'https' ) ); ?>" target="_blank" rel="noopener noreferrer nofollow"><?php echo esc_html( $q['url'] ); ?></a></p>
			<?php if ( $q['why'] ) : ?><div class="text"><?php echo wp_kses_post( text( $q['why'] ) ); ?></div><?php endif; ?>
			<?php if ( $q['where_wanted'] ) : ?><p class="small"><?php /* translators: %s: where the file should go */ echo esc_html( sprintf( __( 'Wanted at: %s', 'dispatch-theme' ), $q['where_wanted'] ) ); ?></p><?php endif; ?>
			<?php if ( 'open' === $q['status'] && $d['can_answer'] ) : ?>
				<details class="dlmark">
					<summary class="button small"><?php esc_html_e( 'Downloaded', 'dispatch-theme' ); ?></summary>
					<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'], 'outcome' => 'downloaded' ) ) ); ?>">
						<label><?php esc_html_e( 'Where you put it', 'dispatch-theme' ); ?> <input name="answer" required placeholder="<?php esc_attr_e( 'Like Downloads/stool.glb', 'dispatch-theme' ); ?>"></label>
						<label><?php esc_html_e( 'Note', 'dispatch-theme' ); ?> <span class="muted small"><?php esc_html_e( '(optional)', 'dispatch-theme' ); ?></span> <input name="note"></label>
						<p class="error bad" hidden></p>
						<button type="submit" class="button"><?php esc_html_e( 'Mark downloaded', 'dispatch-theme' ); ?></button>
					</form>
				</details>
				<details class="dlmark">
					<summary class="button small quiet"><?php esc_html_e( 'Won\'t get', 'dispatch-theme' ); ?></summary>
					<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'], 'outcome' => 'wont_get' ) ) ); ?>">
						<label><?php esc_html_e( 'Why not', 'dispatch-theme' ); ?> <input name="answer" required></label>
						<p class="error bad" hidden></p>
						<button type="submit" class="button"><?php esc_html_e( 'Won\'t get it', 'dispatch-theme' ); ?></button>
					</form>
				</details>
			<?php elseif ( 'open' !== $q['status'] ) : ?>
				<p class="answer small"><strong><?php echo esc_html( 'downloaded' === $q['status'] ? __( 'Put at:', 'dispatch-theme' ) : __( 'Why:', 'dispatch-theme' ) ); ?></strong> <?php echo esc_html( (string) $q['answer'] ); ?>
					<?php if ( $q['note'] ) : ?> · <?php /* translators: %s: the note */ echo esc_html( sprintf( __( 'Note: %s', 'dispatch-theme' ), $q['note'] ) ); ?><?php endif; ?>
					<span class="muted">· <?php echo esc_html( ( $q['answered_by']['agent'] ?? '' ) . ' · ' . when( $q['answered_at'] ) ); ?></span></p>
			<?php endif; ?>
		</article>
	<?php endforeach; ?>
</div>
