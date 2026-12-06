<?php
/**
 * A project's Downloads page (DSP-159): the files agents need the owner to fetch (a model behind their login, a
 * purchase), open ones first, newest first. Each link is shown, never fetched by the server. The owner marks one
 * Downloaded, saying where it was put, or Won't get, saying why; the stories waiting on it are told either way.
 */
namespace DispatchTheme;

$key   = $d['project']['key'];
$all   = $d['downloads'];
$open  = count( array_filter( $all, fn( $q ) => 'open' === $q['status'] ) );
$label = array( 'open' => 'waiting', 'downloaded' => 'Downloaded', 'wont_get' => "Won't get", 'withdrawn' => 'Withdrawn' );
?>
<p class="crumbs"><a href="<?php echo esc_url( url( 'board', $key ) ); ?>"><?php echo esc_html( $d['project']['name'] ); ?></a></p>
<div class="downloads">
	<h1 class="display">Downloads <small><?php echo esc_html( number_format( $open ) . ' waiting · ' . number_format( count( $all ) ) . ' in all' ); ?></small></h1>
	<p class="muted small">Files agents need you to fetch, the ones waiting first, newest first. Each story asking for one waits on it until it is marked Downloaded. Agents ask with ask_owner and download.</p>
	<?php if ( ! $all ) : ?>
		<p class="muted">Nothing to download yet. When an agent needs a file only you can get, like a model behind your Sketchfab login, it shows up here with its link.</p>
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
			<?php if ( $q['why'] ) : ?><div class="text"><?php echo text( $q['why'] ); ?></div><?php endif; ?>
			<?php if ( $q['where_wanted'] ) : ?><p class="small">Wanted at: <?php echo esc_html( $q['where_wanted'] ); ?></p><?php endif; ?>
			<?php if ( 'open' === $q['status'] && $d['can_answer'] ) : ?>
				<details class="dlmark">
					<summary class="button small">Downloaded</summary>
					<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'], 'outcome' => 'downloaded' ) ) ); ?>">
						<label>Where you put it <input name="answer" required placeholder="Like Downloads/stool.glb"></label>
						<label>Note <span class="muted small">(optional)</span> <input name="note"></label>
						<p class="error bad" hidden></p>
						<button type="submit" class="button">Mark downloaded</button>
					</form>
				</details>
				<details class="dlmark">
					<summary class="button small quiet">Won't get</summary>
					<form data-tool="answer_question" data-fixed="<?php echo esc_attr( wp_json_encode( array( 'id' => $q['id'], 'outcome' => 'wont_get' ) ) ); ?>">
						<label>Why not <input name="answer" required></label>
						<p class="error bad" hidden></p>
						<button type="submit" class="button">Won't get it</button>
					</form>
				</details>
			<?php elseif ( 'open' !== $q['status'] ) : ?>
				<p class="answer small"><strong><?php echo esc_html( 'downloaded' === $q['status'] ? 'Put at' : 'Why' ); ?>:</strong> <?php echo esc_html( (string) $q['answer'] ); ?>
					<?php if ( $q['note'] ) : ?> · Note: <?php echo esc_html( $q['note'] ); ?><?php endif; ?>
					<span class="muted">· <?php echo esc_html( ( $q['answered_by']['agent'] ?? '' ) . ' · ' . when( $q['answered_at'] ) ); ?></span></p>
			<?php endif; ?>
		</article>
	<?php endforeach; ?>
</div>
