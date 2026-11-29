<?php
/**
 * WpMailer: sends a composed message through wp_mail()
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Mail;

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use SEOCart\Notification\Application\Mail;
use SEOCart\Notification\Application\Mailer;
use SEOCart\Notification\Application\MailOutcome;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Platform\Database\TransactionManager;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a caller's programming error to the developer; they are never HTML.

/**
 * The one adapter of the Mailer port: one wp_mail() call per mail, so every mail passes WordPress's own filters and whatever transport the site set up.
 *
 * Owns one fact: how a mail reaches the transport. Before anything: a send while a transaction is
 * open is refused, whatever mode the transaction guards are in, and a send while Safe Mode is on
 * answers `paused` without calling wp_mail(). Safe Mode is asked at each send, and the kernel's
 * switch reads it afresh, so a run under way when it begins sends nothing after it. Every
 * recipient must pass is_email(). The HTML body is the message, with `Content-Type: text/html;
 * charset=UTF-8`; for this one call, on `phpmailer_init`, PHPMailer is given the plain-text body
 * as its AltBody, the message's Message-ID, and waits no longer than TIMEOUT_CAP_SECONDS, never
 * raised; a failure is read from `wp_mail_failed`. Both hooks are removed, and everything they
 * changed put back, whatever happened, since WordPress keeps one PHPMailer for the whole request
 * and does not reset its Message-ID.
 *
 * PHPMailer waits in two places, each 300 seconds by default: its Timeout bounds the connection
 * and each read, and the Timelimit of its SMTP session bounds the wait for each reply, so both are
 * capped, on the SMTP session PHPMailer is about to connect through (the one a plugin set, or the
 * one PHPMailer would create, created now). WordPress loads PHPMailer's SMTP class with PHPMailer
 * itself; where it is not loaded, PHPMailer cannot speak SMTP, and only the Timeout is capped. A
 * wait of zero or less is capped as well, so no setting takes a send past the cap; PHPMailer
 * itself doubles the reply wait at the end of a message's data. The callback is added at the last
 * priority just before wp_mail() is called, so it runs after every other `phpmailer_init`
 * callback, whatever its priority: what it caps is the mailer as every plugin left it. A plugin
 * that answers `pre_wp_mail` itself, sending through its own service, never reaches PHPMailer, and
 * its own timeout applies.
 *
 * `From` is written only when the store set an address, with its name or the site's title, and
 * `Reply-To` only when the store set one; otherwise WordPress's own sender and its `wp_mail_from`
 * filters stand, as they do for every other mail of the site, an SMTP plugin's included. A value
 * that holds a line break or a control character is never written into a header: the settings
 * refuse it when it is saved, and this adapter leaves out a header whose value still holds one.
 *
 * A refusal, `false` from wp_mail() or anything it throws, answers `refused` with the transport's
 * words for the log line, and sets this process's flag: the sends after it in the same process
 * put their messages off rather than wait on a transport that is down.
 *
 * @since 0.2.0
 */
final class WpMailer implements Mailer {

	/**
	 * The longest PHPMailer may wait on each step of an SMTP conversation, in seconds: to connect, for each read and for each reply. Its own default is 300 for each.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const TIMEOUT_CAP_SECONDS = 30;

	/**
	 * Says whether a transaction is open.
	 *
	 * @since 0.2.0
	 *
	 * @var TransactionManager
	 */
	private TransactionManager $tx;

	/**
	 * Tells whether the store is in Safe Mode.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $paused;

	/**
	 * The sender and the reply-to address.
	 *
	 * @since 0.2.0
	 *
	 * @var NotificationSettings
	 */
	private NotificationSettings $settings;

	/**
	 * Returns the site's title, the sender's name when the store set an address and no name.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(): string
	 */
	private \Closure $siteTitle;

	/**
	 * Whether a send of this process was refused.
	 *
	 * @since 0.2.0
	 *
	 * @var bool
	 */
	private bool $refused = false;

	/**
	 * Creates the mailer. Sends nothing and adds no hook.
	 *
	 * @since 0.2.0
	 *
	 * @param TransactionManager   $tx        Says whether a transaction is open.
	 * @param \Closure             $paused    Tells whether the store is in Safe Mode, asked at each send.
	 * @param NotificationSettings $settings  The sender and the reply-to address.
	 * @param \Closure             $siteTitle Returns the site's title.
	 *
	 * @phpstan-param \Closure(): bool   $paused
	 * @phpstan-param \Closure(): string $siteTitle
	 */
	public function __construct( TransactionManager $tx, \Closure $paused, NotificationSettings $settings, \Closure $siteTitle ) {
		$this->tx        = $tx;
		$this->paused    = $paused;
		$this->settings  = $settings;
		$this->siteTitle = $siteTitle;
	}

	/**
	 * Sends one mail through wp_mail().
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException            When a transaction is open: nothing is sent.
	 * @throws \InvalidArgumentException When a recipient is not a valid address: nothing is sent.
	 *
	 * @param Mail $mail The mail.
	 * @return MailOutcome Sent, refused with the transport's words, or paused.
	 */
	public function send( Mail $mail ): MailOutcome {
		if ( 0 < $this->tx->depth() ) {
			throw new \LogicException( 'A mail is sent after the transaction that recorded its message has committed, never inside one.' );
		}

		if ( ( $this->paused )() ) {
			return MailOutcome::paused();
		}

		if ( array() === $mail->to ) {
			throw new \InvalidArgumentException( 'A mail has at least one recipient.' );
		}

		foreach ( $mail->to as $address ) {
			if ( NotificationSettings::holdsControl( $address ) || false === is_email( $address ) ) {
				throw new \InvalidArgumentException( 'A recipient of a mail is not a valid email address.' );
			}
		}

		$text     = TextBody::render( $mail->message, $mail->locale );
		$failure  = null;
		$mailer   = null;
		$smtp     = null;
		$previous = array();

		$initialise = static function ( $phpmailer ) use ( $text, $mail, &$mailer, &$smtp, &$previous ): void {
			if ( ! is_object( $phpmailer ) ) {
				return;
			}

			$mailer   = $phpmailer;
			$previous = array(
				'Timeout'   => $phpmailer->Timeout,
				'MessageID' => $phpmailer->MessageID,
				'AltBody'   => $phpmailer->AltBody,
			);

			$phpmailer->AltBody   = $text;
			$phpmailer->MessageID = $mail->messageId;
			$phpmailer->Timeout   = self::capped( $phpmailer->Timeout );

			if ( $phpmailer instanceof PHPMailer && class_exists( SMTP::class ) ) {
				$smtp                  = $phpmailer->getSMTPInstance();
				$previous['Timelimit'] = $smtp->Timelimit;
				$smtp->Timelimit       = self::capped( $smtp->Timelimit );
			}
		};
		$failed     = static function ( $error ) use ( &$failure ): void {
			$failure = $error instanceof \WP_Error ? $error->get_error_message() : 'wp_mail_failed';
		};

		add_action( 'phpmailer_init', $initialise, PHP_INT_MAX );
		add_action( 'wp_mail_failed', $failed );

		try {
			$sent = wp_mail( $mail->to, $mail->message->subject, HtmlBody::render( $mail->message, $mail->locale ), $this->headers() );
		} catch ( \Throwable $threw ) {
			$sent    = false;
			$failure = get_class( $threw ) . ': ' . $threw->getMessage();
		} finally {
			remove_action( 'phpmailer_init', $initialise, PHP_INT_MAX );
			remove_action( 'wp_mail_failed', $failed );

			if ( null !== $mailer ) {
				$mailer->Timeout   = $previous['Timeout'];
				$mailer->MessageID = $previous['MessageID'];
				$mailer->AltBody   = $previous['AltBody'];
			}

			if ( null !== $smtp ) {
				$smtp->Timelimit = $previous['Timelimit'];
			}
		}

		if ( true === $sent ) {
			return MailOutcome::sent();
		}

		$this->refused = true;

		return MailOutcome::refused( MailOutcome::TRANSPORT_REFUSED, (string) ( $failure ?? 'wp_mail() returned false.' ) );
	}

	/**
	 * Tells whether a send of this process was refused.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True once one was.
	 */
	public function hasRefused(): bool {
		return $this->refused;
	}

	/**
	 * Returns the headers of a mail: its content type, and the sender and the reply-to address the store set.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The headers.
	 */
	private function headers(): array {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$from    = $this->settings->text( NotificationSettings::FROM_ADDRESS );
		$replyTo = $this->settings->text( NotificationSettings::REPLY_TO );

		if ( self::writable( $from ) && false !== is_email( $from ) ) {
			$name = $this->settings->text( NotificationSettings::FROM_NAME );
			$name = str_replace( array( '<', '>', '"' ), '', '' === $name ? ( $this->siteTitle )() : $name );

			$headers[] = 'From: ' . ( self::writable( $name ) ? $name . ' ' : '' ) . '<' . $from . '>';
		}

		if ( self::writable( $replyTo ) && false !== is_email( $replyTo ) ) {
			$headers[] = 'Reply-To: ' . $replyTo;
		}

		return $headers;
	}

	/**
	 * Returns a wait no longer than TIMEOUT_CAP_SECONDS: the wait itself when it is shorter, the cap when it is longer or not above zero.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $seconds The wait PHPMailer was given, in seconds.
	 * @return int The wait it sends with.
	 */
	private static function capped( mixed $seconds ): int {
		$seconds = (int) $seconds;

		return 0 < $seconds ? min( $seconds, self::TIMEOUT_CAP_SECONDS ) : self::TIMEOUT_CAP_SECONDS;
	}

	/**
	 * Tells whether a value may be written into a header: set, and free of line breaks and control characters.
	 *
	 * @since 0.2.0
	 *
	 * @param string $value The value.
	 * @return bool True when it may.
	 */
	private static function writable( string $value ): bool {
		return '' !== trim( $value ) && ! NotificationSettings::holdsControl( $value );
	}
}
