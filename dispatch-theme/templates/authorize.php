<?php
/** The Claude app asks to connect (DSP-84): name the connection, then Allow or Deny. */
namespace DispatchTheme;
defined( 'ABSPATH' ) || exit;

$c = $d['client'];
?>
<section class="panel consent">
	<h1 class="display"><?php
		/* translators: %s: the name of the app asking to connect */
		printf( esc_html__( '%s wants to use Dispatch as you', 'dispatch-theme' ), esc_html( $c['name'] ) );
	?></h1>
	<p><?php
		/* translators: %s: the web address it returns to */
		echo wp_kses( sprintf( __( 'It will see and change what you can in Dispatch, and its work will be recorded under the name below. Afterwards it sends you back to <b>%s</b>.', 'dispatch-theme' ), esc_html( $c['host'] ) ), INLINE );
	?></p>
	<p class="muted small"><?php
		/* translators: %s: the link to the person's Dispatch home */
		echo wp_kses( sprintf( __( 'You can revoke it any time on <a href="%s">your Dispatch home</a>, like a computer\'s key.', 'dispatch-theme' ), esc_url( url( 'setup' ) ) ), INLINE );
	?></p>
	<?php if ( '' !== $d['error'] ) : ?>
		<p class="bad"><?php echo esc_html( $d['error'] ); ?></p>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( home_url( '/oauth/authorize/' ) ); ?>">
		<?php wp_nonce_field( 'dispatch_oauth' ); ?>
		<?php foreach ( $d['params'] as $k => $v ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
		<?php endforeach; ?>
		<p><label for="connection-name"><?php esc_html_e( 'Name this connection', 'dispatch-theme' ); ?></label><br>
			<input id="connection-name" name="name" maxlength="100" required value="<?php echo esc_attr( $d['name'] ); ?>"></p>
		<p><button type="submit" name="choice" value="allow" class="button big"><?php esc_html_e( 'Allow', 'dispatch-theme' ); ?></button>
			<button type="submit" name="choice" value="deny" class="button"><?php esc_html_e( 'Deny', 'dispatch-theme' ); ?></button></p>
	</form>
</section>
