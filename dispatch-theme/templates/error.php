<?php namespace DispatchTheme; defined( 'ABSPATH' ) || exit; ?>
<section class="panel">
	<h1 class="display"><?php esc_html_e( 'Not here', 'dispatch-theme' ); ?></h1>
	<p><?php echo esc_html( $d['message'] ); ?></p>
	<p><a href="<?php echo esc_url( url( 'projects' ) ); ?>"><?php esc_html_e( 'All projects', 'dispatch-theme' ); ?></a></p>
</section>
