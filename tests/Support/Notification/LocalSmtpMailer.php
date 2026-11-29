<?php
/**
 * LocalSmtpMailer: WordPress's PHPMailer, for a test that talks SMTP to a listener on this host and to nothing else
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Support\Notification;

// WordPress's own PHPMailer, loaded as wp_mail() loads it: the test suite's mock leaves the SMTP session out.
require_once ABSPATH . 'wp-includes/PHPMailer/PHPMailer.php';
require_once ABSPATH . 'wp-includes/PHPMailer/SMTP.php';
require_once ABSPATH . 'wp-includes/PHPMailer/Exception.php';
require_once ABSPATH . 'wp-includes/class-wp-phpmailer.php';

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid -- The methods override PHPMailer's own, which name them in camelCase.

/**
 * A real PHPMailer that refuses, before it is reached, every host but HOST and every transport but SMTP.
 *
 * Owns one fact: that a test's mail never leaves the machine. A test that needs PHPMailer to speak
 * SMTP for real, to a listener of its own, puts this in WordPress's place for the one send.
 *
 * @since 0.2.0
 */
final class LocalSmtpMailer extends \WP_PHPMailer {

	/**
	 * The one host a test's mail may be sent to.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const HOST = '127.0.0.1';

	/**
	 * Connects to the SMTP server, when it is on this host.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException When the mailer was pointed at another host.
	 *
	 * @param array<string, mixed>|null $options Optional. The stream context options. Default null, the mailer's own.
	 * @return bool True when connected.
	 */
	public function smtpConnect( $options = null ) {
		if ( self::HOST !== $this->Host ) {
			throw new \LogicException( 'A test mail goes to a listener on ' . self::HOST . ' only.' );
		}

		return parent::smtpConnect( $options );
	}

	/**
	 * Refuses to hand a mail to PHP's mail().
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException Always.
	 *
	 * @param string $header The headers.
	 * @param string $body   The body.
	 */
	protected function mailSend( $header, $body ): never {
		throw new \LogicException( 'A test mail is never handed to mail().' );
	}

	/**
	 * Refuses to hand a mail to sendmail.
	 *
	 * @since 0.2.0
	 *
	 * @throws \LogicException Always.
	 *
	 * @param string $header The headers.
	 * @param string $body   The body.
	 */
	protected function sendmailSend( $header, $body ): never {
		throw new \LogicException( 'A test mail is never handed to sendmail.' );
	}
}
