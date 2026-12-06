<?php
namespace Dispatch;
defined( 'ABSPATH' ) || exit;

/**
 * The address Dispatch's mail comes from (DSP-35). WordPress's own default, wordpress@ the site's host, is a name with
 * no mailbox, SPF or DKIM, so Gmail can't tell the mail is genuine. When the dispatch_mail_from option holds an
 * address on a domain the server signs for, every mail the site sends uses it as From and as the envelope sender,
 * so SPF, DKIM and DMARC pass and bounces reach a real mailbox. The address is set on the site, never in the code:
 *   wp option update dispatch_mail_from dispatch@example.org
 */
final class Mail {

	const OPTION = 'dispatch_mail_from';
	const NAME   = 'Dispatch';

	public static function hook(): void {
		add_action( 'phpmailer_init', array( self::class, 'sender' ) );
	}

	/** The address set on the site, or '' when none (or not an email address) is set. */
	public static function from(): string {
		$a = strtolower( trim( (string) get_option( self::OPTION, '' ) ) );
		return is_email( $a ) ? $a : '';
	}

	/**
	 * Sets From and the envelope sender when the address is set; otherwise leaves WordPress's own. The Message-ID ends
	 * in the address's domain too: PHPMailer's own falls back to the server's bare host name, which spam filters count
	 * against a sender.
	 */
	public static function sender( $mailer ): void {
		$from = self::from();
		if ( '' === $from ) {
			return;
		}
		$mailer->From     = $from;
		$mailer->FromName = self::NAME;
		$mailer->Sender   = $from;
		$mailer->Hostname = substr( $from, strrpos( $from, '@' ) + 1 );
	}
}
