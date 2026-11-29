<?php
/**
 * Tests the mailer that hands a composed message to wp_mail(), with WordPress's mock mailer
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
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Tests\Support\DatabaseTestCase;

/**
 * One wp_mail() call per mail, with the HTML body, the plain-text AltBody and the Message-ID, never inside a transaction or in Safe Mode, and nothing of it left on WordPress's PHPMailer afterwards.
 *
 * WordPress's test suite replaces PHPMailer with its mock, which records each message as PHPMailer
 * built it, headers and MIME body, instead of sending it.
 *
 * Planted violations, each shown red and removed:
 *
 * - remove the depth check from WpMailer::send(): both refusals inside a transaction fail;
 * - remove the Safe Mode check: the direct send in Safe Mode calls wp_mail();
 * - remove the Timeout cap: a mailer whose waits are 300 sends with a Timeout of 300;
 * - remove the cap of the SMTP session's Timelimit: it sends with a Timelimit of 300;
 * - cap a wait only when it is above the cap, as `min()` does: a wait of 0 or -1 sends as it is;
 * - do not put the timeout back in `finally`: the mailer's timeout after a send is 30;
 * - do not put the Timelimit back: the SMTP session's Timelimit after a send is 30;
 * - leave the Message-ID out of `phpmailer_init`: the mail carries PHPMailer's own id.
 *
 * @since 0.2.0
 */
final class WpMailerTest extends DatabaseTestCase {

	/**
	 * The uuid of the message the mails are about.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const UUID = '018f4e2a-7b3c-7d1e-9a2b-0000000000d1';

	/**
	 * The mailer built last.
	 *
	 * @since 0.2.0
	 *
	 * @var WpMailer|null
	 */
	private ?WpMailer $lastMailer = null;

	/**
	 * Resets the mock mailer and every notification setting.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		parent::set_up();

		reset_phpmailer_instance();

		foreach ( NotificationSettings::settings() as $setting ) {
			delete_option( $setting->optionName() );
		}
	}

	/**
	 * Resets the mock mailer and every notification setting.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		foreach ( NotificationSettings::settings() as $setting ) {
			delete_option( $setting->optionName() );
		}

		reset_phpmailer_instance();

		parent::tear_down();
	}

	/**
	 * Tests that a mail reaches the transport with its recipients, subject, both bodies and the message's Message-ID, and no sender of the plugin's when the store set none.
	 *
	 * @since 0.2.0
	 */
	public function test_a_mail_carries_both_bodies_and_its_message_id(): void {
		global $wp_version;

		$outcome = $this->mailer()->send( self::mail( array( 'ada@example.com', 'packing@example.com' ) ) );
		$sent    = tests_retrieve_phpmailer_instance()->get_sent( 0 );

		fwrite( STDOUT, sprintf( "\nWordPress %s, PHPMailer %s: the mail as the mock recorded it:\n%s\n", $wp_version, \PHPMailer\PHPMailer\PHPMailer::VERSION, $sent->header ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The headers are printed for the report.

		$this->assertSame( MailOutcome::SENT, $outcome->state );
		$this->assertSame( array( 'ada@example.com', 'packing@example.com' ), array_column( $sent->to, 0 ), 'One mail to both recipients.' );
		$this->assertSame( 'Order 1042 received', $sent->subject );
		$this->assertStringContainsString( 'Message-ID: <' . self::UUID . '@shop.example.com>', $sent->header );
		$this->assertStringContainsString( 'multipart/alternative', $sent->header, 'The mail carries a plain-text body beside the HTML one.' );
		$this->assertSame( array( 'multipart/alternative', 'UTF-8' ), array( tests_retrieve_phpmailer_instance()->ContentType, tests_retrieve_phpmailer_instance()->CharSet ), 'The mail is HTML with its plain-text alternative, in UTF-8.' );
		$this->assertStringContainsString( 'Content-Type: text/plain;', $sent->body, 'The plain-text part.' );
		$this->assertStringContainsString( 'Content-Type: text/html;', $sent->body, 'The HTML part.' );
		$this->assertStringContainsString( "Thanks for your order\n\nWe have received your order 1042.", str_replace( "\r\n", "\n", $sent->body ) );
		$this->assertStringContainsString( '<h1 ', $sent->body );
		$this->assertMatchesRegularExpression( '/^From: WordPress <wordpress@/m', $sent->header, 'WordPress\'s own sender stands.' );
		$this->assertStringNotContainsString( 'Reply-To:', $sent->header );
		$this->assertFalse( $this->mailerFlag() );
	}

	/**
	 * Tests that the sender and the reply-to address are written when the store set them, the sender with the site's title when it set no name.
	 *
	 * @since 0.2.0
	 */
	public function test_the_sender_and_the_reply_to_address_are_the_stores_when_set(): void {
		$this->store()->writeScalars(
			array(
				NotificationSettings::FROM_ADDRESS => 'orders@example.com',
				NotificationSettings::REPLY_TO     => 'help@example.com',
			)
		);

		$this->mailer()->send( self::mail( array( 'ada@example.com' ) ) );

		$header = tests_retrieve_phpmailer_instance()->get_sent( 0 )->header;

		$this->assertMatchesRegularExpression( '/^From: Example Store <orders@example\.com>/m', $header );
		$this->assertMatchesRegularExpression( '/^Reply-To: help@example\.com/m', $header );

		reset_phpmailer_instance();

		$this->store()->writeScalars( array( NotificationSettings::FROM_NAME => 'Packing desk' ) );
		$this->mailer()->send( self::mail( array( 'ada@example.com' ) ) );

		$this->assertMatchesRegularExpression( '/^From: Packing desk <orders@example\.com>/m', tests_retrieve_phpmailer_instance()->get_sent( 0 )->header );
	}

	/**
	 * Tests both of PHPMailer's waits, its Timeout and its SMTP session's Timelimit, as the mailer reads them while it sends: 300 sends at 30, 10 stays 10, 0 and -1 send at 30, and each is put back afterwards.
	 *
	 * @since 0.2.0
	 */
	public function test_both_waits_are_capped_while_sending_and_put_back(): void {
		foreach ( array(
			300 => 30,
			10  => 10,
			0   => 30,
			-1  => 30,
		) as $set => $expected ) {
			$seen   = null;
			$listen = static function () use ( &$seen ): void {
				$seen = self::waits();
			};

			reset_phpmailer_instance();
			self::setWaits( $set );

			add_action( 'wp_mail_succeeded', $listen );
			$this->mailer()->send( self::mail( array( 'ada@example.com' ) ) );
			remove_action( 'wp_mail_succeeded', $listen );

			$this->assertSame( array( $expected, $expected ), $seen, "A mailer whose waits are {$set} sends with {$expected}." );
			$this->assertSame( array( $set, $set ), self::waits(), 'Both waits are put back.' );
			$this->assertSame( '', tests_retrieve_phpmailer_instance()->MessageID, 'The Message-ID is put back.' );
		}
	}

	/**
	 * Tests that a send that threw after PHPMailer was set up leaves no hook of its own and puts the timeout and the Message-ID back.
	 *
	 * @since 0.2.0
	 */
	public function test_a_send_that_threw_leaves_the_mailer_as_it_was(): void {
		$before = array( has_action( 'phpmailer_init' ), has_action( 'wp_mail_failed' ) );
		$throw  = static function (): void {
			throw new \RuntimeException( 'The transport hung up.' );
		};

		self::setWaits( 300 );

		add_action( 'wp_mail_succeeded', $throw );

		$mailer  = $this->mailer();
		$outcome = $mailer->send( self::mail( array( 'ada@example.com' ) ) );

		remove_action( 'wp_mail_succeeded', $throw );

		$this->assertSame( MailOutcome::REFUSED, $outcome->state );
		$this->assertSame( MailOutcome::TRANSPORT_REFUSED, $outcome->code );
		$this->assertStringContainsString( 'The transport hung up.', $outcome->detail );
		$this->assertSame( $before, array( has_action( 'phpmailer_init' ), has_action( 'wp_mail_failed' ) ), 'Both hooks are removed.' );
		$this->assertSame( array( 300, 300 ), self::waits(), 'Both waits are put back.' );
		$this->assertSame( '', tests_retrieve_phpmailer_instance()->MessageID );
		$this->assertTrue( $mailer->hasRefused(), 'A refusal sets the process\'s flag.' );
	}

	/**
	 * Tests that a transport that answers false is a refusal, which sets the flag.
	 *
	 * @since 0.2.0
	 */
	public function test_a_transport_that_answers_false_is_a_refusal(): void {
		$refuse = static fn() => false;

		add_filter( 'pre_wp_mail', $refuse );

		$mailer  = $this->mailer();
		$outcome = $mailer->send( self::mail( array( 'ada@example.com' ) ) );

		remove_filter( 'pre_wp_mail', $refuse );

		$this->assertSame( MailOutcome::REFUSED, $outcome->state );
		$this->assertSame( MailOutcome::TRANSPORT_REFUSED, $outcome->code );
		$this->assertTrue( $mailer->hasRefused() );
	}

	/**
	 * Tests that a send while the store is in Safe Mode answers paused and never reaches wp_mail().
	 *
	 * @since 0.2.0
	 */
	public function test_a_send_in_safe_mode_never_reaches_wp_mail(): void {
		$calls  = 0;
		$listen = static function ( $atts ) use ( &$calls ) {
			++$calls;

			return $atts;
		};

		add_filter( 'wp_mail', $listen );

		$outcome = $this->mailer( paused: true )->send( self::mail( array( 'ada@example.com' ) ) );

		remove_filter( 'wp_mail', $listen );

		$this->assertSame( MailOutcome::PAUSED, $outcome->state );
		$this->assertSame( 0, $calls, 'wp_mail() was called in Safe Mode.' );
		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Tests that a send inside a transaction is refused before wp_mail(), whether the transaction guards throw or only report.
	 *
	 * @since 0.2.0
	 */
	public function test_a_send_inside_a_transaction_is_refused_in_either_mode(): void {
		foreach ( array( true, false ) as $strict ) {
			$db = $this->makeDatabase( $strict );

			try {
				$db->transaction( fn() => $this->mailer( db: $db )->send( self::mail( array( 'ada@example.com' ) ) ) );
				$this->fail( 'A mail was sent inside a transaction, with the guards ' . ( $strict ? 'strict' : 'reporting' ) . '.' );
			} catch ( \LogicException $refused ) {
				$this->assertStringContainsString( 'never inside one', $refused->getMessage() );
			}
		}

		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent, 'Nothing reached the transport.' );
	}

	/**
	 * Tests that a recipient that is not a valid address is refused before wp_mail().
	 *
	 * @since 0.2.0
	 */
	public function test_a_recipient_that_is_no_address_is_refused(): void {
		foreach ( array( 'not an address', "ada@example.com\nBcc: x@example.com" ) as $recipient ) {
			try {
				$this->mailer()->send( self::mail( array( $recipient ) ) );
				$this->fail( 'A mail was sent to ' . $recipient );
			} catch ( \InvalidArgumentException $refused ) {
				$this->assertStringContainsString( 'not a valid email address', $refused->getMessage() );
			}
		}

		$this->assertSame( array(), tests_retrieve_phpmailer_instance()->mock_sent );
	}

	/**
	 * Builds the mailer as the kernel does, over the test's connection.
	 *
	 * @since 0.2.0
	 *
	 * @param bool          $paused Optional. Whether the store is in Safe Mode. Default false.
	 * @param Database|null $db     Optional. The connection. Default the test's.
	 * @return WpMailer The mailer.
	 */
	private function mailer( bool $paused = false, ?Database $db = null ): WpMailer {
		$this->lastMailer = new WpMailer( $db ?? $this->db, static fn(): bool => $paused, new NotificationSettings( $this->store(), MessageCatalogue::all() ), static fn(): string => 'Example Store' );

		return $this->lastMailer;
	}

	/**
	 * Sets both of the mock mailer's waits, its Timeout and its SMTP session's Timelimit.
	 *
	 * @since 0.2.0
	 *
	 * @param int $seconds The wait, in seconds.
	 */
	private static function setWaits( int $seconds ): void {
		require_once ABSPATH . 'wp-includes/PHPMailer/SMTP.php';

		tests_retrieve_phpmailer_instance()->Timeout = $seconds;

		tests_retrieve_phpmailer_instance()->getSMTPInstance()->Timelimit = $seconds;
	}

	/**
	 * Reads both of the mock mailer's waits.
	 *
	 * @since 0.2.0
	 *
	 * @return array{0: int, 1: int} Its Timeout and its SMTP session's Timelimit.
	 */
	private static function waits(): array {
		return array( tests_retrieve_phpmailer_instance()->Timeout, tests_retrieve_phpmailer_instance()->getSMTPInstance()->Timelimit );
	}

	/**
	 * Tells whether the mailer built last has its refusal flag set.
	 *
	 * @since 0.2.0
	 *
	 * @return bool The flag.
	 */
	private function mailerFlag(): bool {
		return null !== $this->lastMailer && $this->lastMailer->hasRefused();
	}

	/**
	 * Returns the settings store over the test's connection.
	 *
	 * @since 0.2.0
	 *
	 * @return SettingsStore The store.
	 */
	private function store(): SettingsStore {
		return new SettingsStore( Settings::registry(), $this->db );
	}

	/**
	 * Returns a mail of a short message.
	 *
	 * @since 0.2.0
	 *
	 * @param string[] $to The recipients.
	 * @return Mail The mail.
	 *
	 * @phpstan-param list<string> $to
	 */
	private static function mail( array $to ): Mail {
		return new Mail(
			$to,
			new Message( 'Order 1042 received', 'We have received your order 1042.', 'Thanks for your order', array( 'We have received your order 1042.' ), null, array(), new Footer( 'Example Store', 'https://shop.example.com/' ) ),
			Mail::messageId( self::UUID, 'shop.example.com' ),
			'en_US'
		);
	}
}
