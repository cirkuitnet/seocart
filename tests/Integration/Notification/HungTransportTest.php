<?php
/**
 * Tests the mailer against a mail server that takes the connection and never answers
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\Mail;
use SEOCart\Notification\Application\MailOutcome;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Domain\Footer;
use SEOCart\Notification\Domain\Message;
use SEOCart\Notification\Infrastructure\Mail\WpMailer;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Tests\Support\DatabaseTestCase;
use SEOCart\Tests\Support\Notification\LocalSmtpMailer;

// phpcs:disable WordPress.WP.AlternativeFunctions -- The test listens on a socket of its own, and prints how long the send took.

/**
 * A send through a real PHPMailer, over SMTP, to a server that takes the connection and never says a word, gives up as refused within the cap, not after PHPMailer's own five minutes.
 *
 * The server is a socket of the test's own, on 127.0.0.1, that never accepts: the system completes
 * the connection, and PHPMailer waits for a greeting that never comes. PHPMailer is set up as a
 * site's SMTP plugin sets it, with its own waits of 300 seconds, and the copy used here
 * (LocalSmtpMailer) speaks to 127.0.0.1 only and never hands a message to mail() or sendmail, so
 * nothing leaves the machine. The send takes about the cap, 30 seconds.
 *
 * Planted violation, shown red and removed: leave the SMTP session's Timelimit uncapped: the send
 * waits the full 300 seconds.
 *
 * @since 0.2.0
 *
 * @group concurrency
 */
final class HungTransportTest extends DatabaseTestCase {

	/**
	 * The longest the send may take, in seconds: the cap with a margin, and well under two capped waits.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const BOUND_SECONDS = 45;

	/**
	 * Deletes every notification setting, so the mail has WordPress's own sender.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		parent::set_up();

		foreach ( NotificationSettings::settings() as $setting ) {
			delete_option( $setting->optionName() );
		}
	}

	/**
	 * Puts WordPress's mock mailer back.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		reset_phpmailer_instance();

		parent::tear_down();
	}

	/**
	 * Tests that a mail server that takes the connection and never answers is given up, as a refusal, within the cap.
	 *
	 * @since 0.2.0
	 */
	public function test_a_mail_server_that_never_answers_is_given_up_within_the_cap(): void {
		$listener = stream_socket_server( 'tcp://' . LocalSmtpMailer::HOST . ':0', $errno, $error );

		$this->assertIsResource( $listener, 'A listener on ' . LocalSmtpMailer::HOST . ': ' . $error );

		$address   = (string) stream_socket_get_name( $listener, false );
		$port      = (int) substr( $address, (int) strrpos( $address, ':' ) + 1 );
		$configure = static function ( $phpmailer ) use ( $port ): void {
			$phpmailer->isSMTP();
			$phpmailer->Host        = LocalSmtpMailer::HOST;
			$phpmailer->Port        = $port;
			$phpmailer->SMTPAuth    = false;
			$phpmailer->SMTPAutoTLS = false;
			$phpmailer->Timeout     = 300;

			$phpmailer->getSMTPInstance()->Timelimit = 300;
		};

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- wp_mail() sends through the global PHPMailer; tear_down() puts the mock back.
		$GLOBALS['phpmailer'] = new LocalSmtpMailer( true );

		add_action( 'phpmailer_init', $configure );

		try {
			$started = hrtime( true );
			$outcome = $this->mailer()->send( self::mail() );
			$seconds = ( hrtime( true ) - $started ) / 1e9;
		} finally {
			remove_action( 'phpmailer_init', $configure );
		}

		// The connection PHPMailer made waits in the listener's queue.
		$connection = stream_socket_accept( $listener, 1 );

		fwrite( STDOUT, sprintf( "\nA mail server that takes the connection and never answers, PHPMailer's waits set to 300 s: %s after %.1f s (the cap is %d s): %s\n", $outcome->state, $seconds, WpMailer::TIMEOUT_CAP_SECONDS, (string) $outcome->detail ) );

		$this->assertIsResource( $connection, 'PHPMailer connected to the listener.' );

		fclose( $connection );
		fclose( $listener );

		$this->assertSame( MailOutcome::REFUSED, $outcome->state );
		$this->assertGreaterThanOrEqual( WpMailer::TIMEOUT_CAP_SECONDS - 5, $seconds, 'The send waited for the server\'s greeting.' );
		$this->assertLessThan( self::BOUND_SECONDS, $seconds, 'The send gave up within the cap.' );
	}

	/**
	 * Builds the mailer as the kernel does, over the test's connection, outside Safe Mode.
	 *
	 * @since 0.2.0
	 *
	 * @return WpMailer The mailer.
	 */
	private function mailer(): WpMailer {
		return new WpMailer( $this->db, static fn(): bool => false, new NotificationSettings( new SettingsStore( Settings::registry(), $this->db ), MessageCatalogue::all() ), static fn(): string => 'Example Store' );
	}

	/**
	 * Returns a mail of a short message.
	 *
	 * @since 0.2.0
	 *
	 * @return Mail The mail.
	 */
	private static function mail(): Mail {
		return new Mail(
			array( 'hung-transport@example.test' ),
			new Message( 'Order 1042 received', 'We have received your order 1042.', 'Thanks for your order', array( 'We have received your order 1042.' ), null, array(), new Footer( 'Example Store', 'https://shop.example.test/' ) ),
			Mail::messageId( '018f4e2a-7b3c-7d1e-9a2b-0000000000d2', 'shop.example.test' ),
			'en_US'
		);
	}
}
