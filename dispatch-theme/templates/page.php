<?php
/** Every screen: the bar, then the view's own template. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

[ $view, $args ] = route();
$d               = screen( $view, $args );
if ( 'more' === $d['view'] ) { // a page of a closed column's cards, fetched into the board
	require __DIR__ . '/more.php';
	return;
}
if ( 'needs' === $d['view'] ) { // "Load more" under Needs you: the next rows, fetched into its list (DSP-192)
	$n = $d;
	require __DIR__ . '/needs.php';
	return;
}
if ( 'every' === $d['view'] ) { // a part of the list of every story, fetched into the board (DSP-195)
	$e = $d;
	require __DIR__ . '/every.php';
	return;
}
if ( 'epiclanes' === $d['view'] ) { // an epic row opening in place under Where each version stands (DSP-194)
	require __DIR__ . '/lanes.php';
	return;
}
if ( 'idearows' === $d['view'] ) { // the next page of the Ideas page's list, fetched into it (DSP-215)
	$idea_rows_only = true;
	require __DIR__ . '/ideas.php';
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
		<a class="brand display" href="<?php echo esc_url( url( 'projects' ) ); ?>"><?php esc_html_e( 'Dispatch', 'dispatch-theme' ); ?></a>
		<?php if ( $project_key ) : ?>
			<nav class="nav">
				<a class="display" href="<?php echo esc_url( url( 'board', $project_key ) ); ?>"><?php
					/* translators: %s: a project's or epic's key */
					printf( esc_html__( '%s board', 'dispatch-theme' ), esc_html( $project_key ) );
				?></a>
				<a class="display" href="<?php echo esc_url( url( 'docs', $project_key ) ); ?>"><?php esc_html_e( 'Docs', 'dispatch-theme' ); ?></a>
				<a class="display" href="<?php echo esc_url( url( 'notes', $project_key ) ); ?>"><?php esc_html_e( 'Notes', 'dispatch-theme' ); ?></a>
				<a class="display" href="<?php echo esc_url( url( 'transcripts', $project_key ) ); ?>"><?php esc_html_e( 'Transcripts', 'dispatch-theme' ); ?></a>
				<a class="display" href="<?php echo esc_url( url( 'releases', $project_key ) ); ?>"><?php esc_html_e( 'Releases', 'dispatch-theme' ); ?></a>
				<a class="display" href="<?php echo esc_url( url( 'calibration', $project_key ) ); ?>"><?php esc_html_e( 'Calibration', 'dispatch-theme' ); ?></a>
			</nav>
		<?php endif; ?>
		<span class="who"><a class="setuplink" href="<?php echo esc_url( url( 'setup' ) ); ?>"><?php esc_html_e( 'Your home', 'dispatch-theme' ); ?></a> · <a href="<?php echo esc_url( url( 'memory' ) ); ?>"><?php esc_html_e( 'Memories', 'dispatch-theme' ); ?></a> · <a href="<?php echo esc_url( home_url( '/guide/' ) ); ?>"><?php esc_html_e( 'Guide', 'dispatch-theme' ); ?></a> · <?php echo esc_html( wp_get_current_user()->display_name ); ?>
			· <a href="<?php echo esc_url( wp_logout_url( url( 'projects' ) ) ); ?>"><?php esc_html_e( 'Log out', 'dispatch-theme' ); ?></a></span>
	</div>
</header>
<main class="<?php echo in_array( $d['view'], array( 'board', 'epic' ), true ) ? 'wide' : 'wrap'; ?>">
<?php require __DIR__ . '/' . $d['view'] . '.php'; ?>
</main>
<?php wp_footer(); ?>
</body>
</html>
