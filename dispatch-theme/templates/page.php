<?php
/** Every screen: the bar, then the view's own template. */
namespace DispatchTheme;

[ $view, $args ] = route();
$d               = screen( $view, $args );
if ( 'more' === $d['view'] ) { // a page of a closed column's cards, fetched into the board
	require __DIR__ . '/more.php';
	return;
}
if ( 'every' === $d['view'] ) { // a part of the list of every story, fetched into the board (DSP-195)
	$e = $d;
	require __DIR__ . '/every.php';
	return;
}
if ( isset( $d['status'] ) ) {
	status_header( $d['status'] );
}
$project_key = $d['project']['key'] ?? ( $d['brief']['project']['key'] ?? null );
add_filter( 'document_title_parts', fn() => array( 'title' => $d['title'], 'site' => 'Dispatch' ) );
?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php wp_head(); ?>
</head>
<body class="view-<?php echo esc_attr( $d['view'] ); ?>">
<header class="sitebar">
	<div class="bar">
		<a class="brand display" href="<?php echo esc_url( url( 'projects' ) ); ?>">Dispatch</a>
		<?php if ( $project_key ) : ?>
			<nav class="nav">
				<a class="display" href="<?php echo esc_url( url( 'board', $project_key ) ); ?>"><?php echo esc_html( $project_key ); ?> board</a>
				<a class="display" href="<?php echo esc_url( url( 'docs', $project_key ) ); ?>">Docs</a>
				<a class="display" href="<?php echo esc_url( url( 'notes', $project_key ) ); ?>">Notes</a>
				<a class="display" href="<?php echo esc_url( url( 'transcripts', $project_key ) ); ?>">Transcripts</a>
				<a class="display" href="<?php echo esc_url( url( 'releases', $project_key ) ); ?>">Releases</a>
				<a class="display" href="<?php echo esc_url( url( 'calibration', $project_key ) ); ?>">Calibration</a>
				<?php
				try {
					$open_q = count( \Dispatch\Service\Questions::list( \Dispatch\Actor::current(), $project_key, 'open' ) );
				} catch ( \Throwable $e ) {
					$open_q = 0;
				}
				?>
				<a class="display" href="<?php echo esc_url( url( 'questions', $project_key ) ); ?>">Questions<?php if ( $open_q ) : ?> <span class="badge" title="open"><?php echo (int) $open_q; ?></span><?php endif; ?></a>
			</nav>
		<?php endif; ?>
		<span class="who"><a class="setuplink" href="<?php echo esc_url( url( 'setup' ) ); ?>">Your home</a> · <a href="<?php echo esc_url( url( 'memory' ) ); ?>">Memories</a> · <a href="<?php echo esc_url( home_url( '/guide/' ) ); ?>">Guide</a> · <?php echo esc_html( wp_get_current_user()->display_name ); ?>
			· <a href="<?php echo esc_url( wp_logout_url( url( 'projects' ) ) ); ?>">Log out</a></span>
	</div>
</header>
<main class="<?php echo in_array( $d['view'], array( 'board', 'epic' ), true ) ? 'wide' : 'wrap'; ?>">
<?php require __DIR__ . '/' . $d['view'] . '.php'; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
