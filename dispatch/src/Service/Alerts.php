<?php
namespace Dispatch\Service;
defined( 'ABSPATH' ) || exit;
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- an Error's message goes out as JSON (a WP_Error), never as HTML; the theme escapes it where it shows one.

use Dispatch\Actor;
use Dispatch\Db;
use Dispatch\Error;

/**
 * Email alerts (DSP-36), for the people who turn them on. Off by default: a person turns them on and gives an address
 * on their alerts page (Admin\Alerts). Turned off, or with no address, nothing is emailed.
 *
 * Every 5 minutes (WordPress's scheduled event, which the server's cron runs) the job reads the events feed from
 * where it last stopped and keeps, for each person with alerts on, the events that need them:
 *
 *   a question waiting on them    a question asked on a project they made (they answer its questions)
 *   a review waiting on them      a story ready for review whose named reviewer is theirs (the person that agent
 *                                 last acted for); with no reviewer named, the project's maker. A reviewer named
 *                                 later, while it is in Review, is the same alert for that reviewer's person.
 *   a story they added closing    done or won't do, on a story they added
 *
 * An event a person caused themselves on the website isn't sent to them. Each person's alerts wait and go as one
 * email once nothing new has come for QUIET seconds, so a busy stretch is one email; one that keeps going still sends
 * after LONGEST. Each email names the story and what happened in its subject, links to each story, has a plain-text
 * part beside the HTML, comes from "Dispatch" at the site's mail address (Mail::sender), and carries a
 * List-Unsubscribe header pointing at the alerts page (its short address, see send()). A send that fails is tried
 * again on the next run.
 *
 * The first run starts from now: nothing that happened before alerts existed is mailed.
 */
final class Alerts {

	const HOOK     = 'dispatch_alerts';
	const INTERVAL = 'dispatch_five_minutes';
	const CURSOR   = 'dispatch_alerts_cursor';

	/** User meta: alerts on ('1'), the address, and the alerts waiting to go. */
	const ON      = 'dispatch_alerts';
	const EMAIL   = 'dispatch_alert_email';
	const PENDING = 'dispatch_alerts_pending';

	/** Sent once nothing new has come for this long. */
	const QUIET = 300;

	/** ...or once the oldest waiting alert is this old. */
	const LONGEST = 1800;

	/** At most this many alerts wait for one person; older ones go first when there are more. */
	const MAX_PENDING = 100;

	/** PHPMailer's longest header value sent through mail() unencoded: 63, less the 16 an encoded word adds in us-ascii. */
	const UNSUBSCRIBE_MAX = 47;

	/** The events that make alerts, and what each says. */
	const KINDS = array(
		'question_asked'   => 'has a question for you',
		'ready_for_review' => 'is ready for your review',
		'assigned'         => 'is ready for your review', // a reviewer named while it is in Review
		'done'             => 'is done',
		'wont_do'          => "was closed as won't do",
	);

	public static function hook(): void {
		add_filter( 'cron_schedules', static function ( $s ) {
			$s[ self::INTERVAL ] = array( 'interval' => 5 * MINUTE_IN_SECONDS, 'display' => 'Every 5 minutes' );
			return $s;
		} );
		add_action( self::HOOK, array( self::class, 'run' ) );
		add_action( 'init', static function () {
			if ( ! wp_next_scheduled( self::HOOK ) ) {
				wp_schedule_event( time() + 60, self::INTERVAL, self::HOOK );
			}
		} );
	}

	/** A person's alert settings. */
	public static function settings( int $user_id ): array {
		return array(
			'on'    => '1' === get_user_meta( $user_id, self::ON, true ),
			'email' => (string) get_user_meta( $user_id, self::EMAIL, true ),
		);
	}

	/** Saves a person's settings. Turning alerts on needs an address. */
	public static function save( int $user_id, bool $on, string $email ): array {
		$email = strtolower( trim( $email ) );
		if ( '' !== $email && ! is_email( $email ) ) {
			/* translators: %s: what was typed */
			throw new Error( 'invalid', sprintf( __( '"%s" isn\'t an email address.', 'dispatch' ), $email ), 400 );
		}
		if ( $on && '' === $email ) {
			throw new Error( 'invalid', __( 'Give the address to send alerts to, then turn them on.', 'dispatch' ), 400 );
		}
		update_user_meta( $user_id, self::EMAIL, $email );
		if ( $on ) {
			update_user_meta( $user_id, self::ON, '1' );
		} else {
			delete_user_meta( $user_id, self::ON );
			delete_user_meta( $user_id, self::PENDING ); // turned off: nothing more goes, not even what was waiting
		}
		return self::settings( $user_id );
	}

	/** One run: gather the new events into each person's waiting alerts, then send those that are due. */
	public static function run( ?int $now = null ): array {
		$now = $now ?? time();
		return array( 'gathered' => self::gather( $now ), 'sent' => self::send_due( $now ) );
	}

	/** Reads the events since the last run and adds each to the waiting alerts of the people it is for. */
	public static function gather( int $now ): int {
		$cursor = get_option( self::CURSOR, null );
		if ( null === $cursor ) {
			update_option( self::CURSOR, (int) Db::value( 'SELECT COALESCE(MAX(id), 0) FROM {history}' ), false );
			return 0;
		}
		$feed  = Updates::all_after( (int) $cursor );
		$added = 0;
		$users = self::listening();
		if ( $users ) {
			foreach ( $feed['events'] as $e ) {
				if ( ! isset( self::KINDS[ $e['kind'] ] ) || ! $e['story_id'] ) {
					continue;
				}
				foreach ( self::recipients( $e ) as $uid ) {
					if ( ! isset( $users[ $uid ] ) || ( $e['user_id'] === $uid && Actor::FROM_BROWSER === self::from_browser( $e ) ) ) {
						continue;
					}
					$added += self::keep( $uid, $e, $now );
				}
			}
		}
		update_option( self::CURSOR, (int) $feed['cursor'], false );
		return $added;
	}

	/** The people with alerts on and an address: user id => true. */
	private static function listening(): array {
		$ids = get_users( array( 'meta_key' => self::ON, 'meta_value' => '1', 'fields' => 'ID' ) );
		$out = array();
		foreach ( $ids as $id ) {
			if ( '' !== self::settings( (int) $id )['email'] ) {
				$out[ (int) $id ] = true;
			}
		}
		return $out;
	}

	/** Who an event is for, by user id; only people who can see the project. */
	public static function recipients( array $e ): array {
		$s = Db::row( 'SELECT s.project_id, s.status, s.created_by_user, s.assigned_agent, p.created_by_user AS owner FROM {stories} s JOIN {projects} p ON p.id = s.project_id WHERE s.id = %d', $e['story_id'] );
		if ( ! $s ) {
			return array();
		}
		switch ( $e['kind'] ) {
			case 'question_asked':
				$who = array( (int) $s['owner'] );
				break;
			case 'ready_for_review':
				$who = array( self::person_of( (string) $s['assigned_agent'], (int) $s['project_id'], (int) $e['story_id'] ) ?? (int) $s['owner'] );
				break;
			case 'assigned':
				$who = 'review' === $s['status'] ? array( (int) self::person_of( (string) $e['to'], (int) $s['project_id'], (int) $e['story_id'] ) ) : array();
				break;
			default: // done, wont_do
				$who = array( (int) $s['created_by_user'] );
		}
		$project = Db::row( 'SELECT * FROM {projects} WHERE id = %d', $s['project_id'] );
		return array_values( array_filter( array_unique( $who ), fn( $uid ) => $uid > 0 && Projects::can_see( new Actor( $uid, 'alerts' ), $project ) ) );
	}

	/**
	 * The person an agent works for: the user it last acted as on the story, else on the project. Null for no agent,
	 * or one never seen there.
	 */
	private static function person_of( string $agent, int $project_id, int $story_id ): ?int {
		if ( '' === $agent ) {
			return null;
		}
		$uid = Db::value( "SELECT user_id FROM {history} WHERE project_id = %d AND object_type = 'story' AND object_id = %d AND agent = %s AND user_id > 0 ORDER BY id DESC LIMIT 1", $project_id, $story_id, $agent )
			?? Db::value( 'SELECT user_id FROM {history} WHERE project_id = %d AND agent = %s AND user_id > 0 ORDER BY id DESC LIMIT 1', $project_id, $agent );
		return null === $uid ? null : (int) $uid;
	}

	private static function from_browser( array $e ): string {
		return 'web' === ( $e['by']['agent'] ?? '' ) ? Actor::FROM_BROWSER : '';
	}

	/** Adds an alert to a person's waiting ones. Returns 1, or 0 when it, or the same news of the same story, waits already. */
	private static function keep( int $uid, array $e, int $now ): int {
		$pending = get_user_meta( $uid, self::PENDING, true );
		$pending = is_array( $pending ) ? $pending : array();
		$kind    = 'assigned' === $e['kind'] ? 'ready_for_review' : $e['kind'];
		foreach ( $pending as $p ) {
			if ( $p['id'] === $e['id'] || ( $p['story'] === $e['story'] && $p['kind'] === $kind && 'question_asked' !== $kind ) ) {
				return 0;
			}
		}
		$pending[] = array(
			'id'    => $e['id'],
			'kind'  => $kind,
			'story' => $e['story'],
			'title' => (string) $e['title'],
			'text'  => 'question_asked' === $e['kind'] ? (string) $e['text'] : '',
			'by'    => (string) ( $e['by']['agent'] ?? '' ),
			'at'    => $now,
		);
		update_user_meta( $uid, self::PENDING, array_slice( $pending, -self::MAX_PENDING ) );
		return 1;
	}

	/** Sends each person's waiting alerts that are due, as one email. Returns how many emails went. */
	public static function send_due( int $now ): int {
		$sent = 0;
		foreach ( get_users( array( 'meta_key' => self::PENDING, 'fields' => 'ID' ) ) as $uid ) {
			$uid     = (int) $uid;
			$pending = get_user_meta( $uid, self::PENDING, true );
			$set     = self::settings( $uid );
			if ( ! is_array( $pending ) || ! $pending || ! $set['on'] || '' === $set['email'] ) {
				delete_user_meta( $uid, self::PENDING );
				continue;
			}
			$times = array_column( $pending, 'at' );
			if ( max( $times ) > $now - self::QUIET && min( $times ) > $now - self::LONGEST ) {
				continue; // still busy: wait for the stretch to end
			}
			if ( self::mail( $set['email'], $pending ) ) {
				delete_user_meta( $uid, self::PENDING );
				++$sent;
			}
		}
		return $sent;
	}

	/** Sends one email of alerts. True when the server took it. */
	public static function mail( string $to, array $alerts ): bool {
		$m = self::message( $alerts );
		return self::send( $to, $m['subject'], $m['html'], $m['text'] );
	}

	/** A test email, to see that alerts reach the address. True when the server took it. */
	public static function test_mail( string $to ): bool {
		$said = __( 'This is a test from Dispatch: alerts sent to this address arrive.', 'dispatch' );
		/* translators: %s: the address of the alerts page */
		$text = $said . "\n\n" . sprintf( __( 'To turn them off or change the address: %s', 'dispatch' ), self::settings_url() );
		/* translators: %s: the address of the alerts page */
		$html = '<p>' . esc_html( $said ) . '</p><p style="color:#666;font-size:12px">' . sprintf( __( '<a href="%s">Turn them off or change the address</a>.', 'dispatch' ), esc_url( self::settings_url() ) ) . '</p>';
		return self::send( $to, __( 'Dispatch: a test alert', 'dispatch' ), $html, $text );
	}

	/**
	 * Sends an HTML email with its plain-text part and the alert headers. List-Unsubscribe names the alerts page's short
	 * address, and only when it fits: sending through PHP's mail(), PHPMailer encodes a header value longer than
	 * UNSUBSCRIBE_MAX characters, which mail programs can't read as an address.
	 */
	private static function send( string $to, string $subject, string $html, string $text ): bool {
		$unsubscribe = '<' . \Dispatch\Admin\Alerts::short_url() . '>';
		$parts       = static function ( $mailer ) use ( $text, $unsubscribe ) {
			$mailer->AltBody = $text;
			if ( 'mail' !== $mailer->Mailer || strlen( $unsubscribe ) <= self::UNSUBSCRIBE_MAX ) {
				$mailer->addCustomHeader( 'List-Unsubscribe', $unsubscribe );
			}
		};
		// From is "Dispatch" at the site's mail address: Mail::sender sets it on every mail.
		$headers = array( 'Content-Type: text/html; charset=UTF-8', 'Auto-Submitted: auto-generated' );
		add_action( 'phpmailer_init', $parts );
		try {
			return (bool) wp_mail( $to, $subject, $html, $headers );
		} finally {
			remove_action( 'phpmailer_init', $parts );
		}
	}

	/** Where a person turns alerts on or off. */
	public static function settings_url(): string {
		return \Dispatch\Admin\Alerts::url();
	}

	public static function story_url( string $key ): string {
		return home_url( '/s/' . rawurlencode( $key ) . '/' );
	}

	/** One alert as a line: "DSP-12 is ready for your review: The title". Each kind is its own sentence to translate. */
	private static function line( array $a ): string {
		switch ( $a['kind'] ) {
			case 'question_asked':
				/* translators: 1: a story's key, 2: its title */
				$line = __( '%1$s has a question for you: %2$s', 'dispatch' );
				break;
			case 'ready_for_review':
			case 'assigned': // a reviewer named while it is in Review
				/* translators: 1: a story's key, 2: its title */
				$line = __( '%1$s is ready for your review: %2$s', 'dispatch' );
				break;
			case 'done':
				/* translators: 1: a story's key, 2: its title */
				$line = __( '%1$s, which you added, is done: %2$s', 'dispatch' );
				break;
			case 'wont_do':
				/* translators: 1: a story's key, 2: its title */
				$line = __( '%1$s, which you added, was closed as won\'t do: %2$s', 'dispatch' );
				break;
			default:
				/* translators: 1: a story's key, 2: its title */
				$line = __( '%1$s changed: %2$s', 'dispatch' );
		}
		return sprintf( $line, $a['story'], $a['title'] );
	}

	/** The email for a person's alerts: subject, HTML and plain text. */
	public static function message( array $alerts ): array {
		$one  = 1 === count( $alerts );
		$keys = array_values( array_unique( array_column( $alerts, 'story' ) ) );
		if ( $one ) {
			$subject = self::line( $alerts[0] );
		} else {
			$named   = count( $keys ) > 3
				/* translators: %s: the first three stories' keys */
				? sprintf( __( '%s and more', 'dispatch' ), implode( ', ', array_slice( $keys, 0, 3 ) ) )
				/* translators: 1: names or keys, 2: the last one */
				: ( count( $keys ) > 1 ? sprintf( __( '%1$s and %2$s', 'dispatch' ), implode( ', ', array_slice( $keys, 0, -1 ) ), end( $keys ) ) : $keys[0] );
			/* translators: 1: how many updates, 2: the stories they are on */
			$subject = sprintf( __( 'Dispatch: %1$d updates on %2$s', 'dispatch' ), count( $alerts ), $named );
		}
		$subject = mb_substr( preg_replace( '/\s+/', ' ', $subject ), 0, 150 );

		/* translators: %d: how many things */
		$text = array( $one ? __( 'Dispatch has something for you.', 'dispatch' ) : sprintf( __( 'Dispatch has %d things for you.', 'dispatch' ), count( $alerts ) ), '' );
		$html = '<p>' . esc_html( $text[0] ) . '</p><ul>';
		foreach ( $alerts as $a ) {
			$url    = self::story_url( $a['story'] );
			/* translators: %s: who did it */
			$by     = '' !== $a['by'] ? ' ' . sprintf( __( '(by %s)', 'dispatch' ), $a['by'] ) : '';
			$text[] = '- ' . self::line( $a ) . $by;
			$html  .= '<li><a href="' . esc_url( $url ) . '">' . esc_html( self::line( $a ) ) . '</a>' . esc_html( $by );
			if ( '' !== $a['text'] ) {
				/* translators: %s: the question */
				$asked  = __( 'The question: %s', 'dispatch' );
				$text[] = '  ' . sprintf( $asked, $a['text'] );
				$html  .= '<br>' . esc_html( sprintf( $asked, $a['text'] ) );
			}
			$text[] = "  $url";
			$html  .= '</li>';
		}
		$html  .= '</ul>';
		$why    = __( 'You get these because you turned on email alerts in Dispatch.', 'dispatch' );
		/* translators: %s: the address of the alerts page */
		$foot   = $why . ' ' . sprintf( __( 'To turn them off or change the address: %s', 'dispatch' ), self::settings_url() );
		$text[] = '';
		$text[] = $foot;
		/* translators: %s: the address of the alerts page */
		$html  .= '<p style="color:#666;font-size:12px">' . esc_html( $why ) . ' ' . sprintf( __( '<a href="%s">Turn them off or change the address</a>.', 'dispatch' ), esc_url( self::settings_url() ) ) . '</p>';
		return array( 'subject' => $subject, 'text' => implode( "\n", $text ), 'html' => $html );
	}
}
