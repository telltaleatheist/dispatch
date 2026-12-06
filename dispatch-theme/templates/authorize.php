<?php
/** The Claude app asks to connect (DSP-84): name the connection, then Allow or Deny. */
namespace DispatchTheme;

$c = $d['client'];
?>
<section class="panel consent">
	<h1 class="display"><?php echo esc_html( $c['name'] ); ?> wants to use Dispatch as you</h1>
	<p>It will see and change what you can in Dispatch, and its work will be recorded under the name below.
		Afterwards it sends you back to <b><?php echo esc_html( $c['host'] ); ?></b>.</p>
	<p class="muted small">You can revoke it any time on <a href="<?php echo esc_url( url( 'setup' ) ); ?>">your Dispatch home</a>, like a computer's key.</p>
	<?php if ( '' !== $d['error'] ) : ?>
		<p class="bad"><?php echo esc_html( $d['error'] ); ?></p>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( home_url( '/oauth/authorize/' ) ); ?>">
		<?php wp_nonce_field( 'dispatch_oauth' ); ?>
		<?php foreach ( $d['params'] as $k => $v ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $k ); ?>" value="<?php echo esc_attr( $v ); ?>">
		<?php endforeach; ?>
		<p><label for="connection-name">Name this connection</label><br>
			<input id="connection-name" name="name" maxlength="100" required value="<?php echo esc_attr( $d['name'] ); ?>"></p>
		<p><button type="submit" name="choice" value="allow" class="button big">Allow</button>
			<button type="submit" name="choice" value="deny" class="button">Deny</button></p>
	</form>
</section>
