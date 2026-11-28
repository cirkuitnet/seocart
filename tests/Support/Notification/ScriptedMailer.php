<?php
/**
 * ScriptedMailer: a mailer that keeps every mail it is given and answers as the test scripted it
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Support\Notification;

use SEOCart\Notification\Application\Mail;
use SEOCart\Notification\Application\Mailer;
use SEOCart\Notification\Application\MailOutcome;

/**
 * The Mailer of a send test: it keeps each mail and the locale in force when it was handed over, and answers sent, refused or paused, or runs a callback first.
 *
 * Owns one fact: what a send handed the transport. A refusal sets its flag, as WpMailer's does.
 *
 * @since 0.2.0
 */
final class ScriptedMailer implements Mailer {

	/**
	 * Every mail it was given, with the locale in force then.
	 *
	 * @since 0.2.0
	 *
	 * @var list<array{mail: Mail, locale: string}>
	 */
	public array $sent = array();

	/**
	 * Whether a send was refused.
	 *
	 * @since 0.2.0
	 *
	 * @var bool
	 */
	private bool $refused = false;

	/**
	 * Keeps what it answers and what it runs first.
	 *
	 * @since 0.2.0
	 *
	 * @param string        $answer MailOutcome::SENT, REFUSED or PAUSED.
	 * @param \Closure|null $before Optional. Runs before it answers, with the mail. Default none.
	 */
	public function __construct( private string $answer = MailOutcome::SENT, private ?\Closure $before = null ) {
	}

	/**
	 * Keeps the mail and answers.
	 *
	 * @since 0.2.0
	 *
	 * @param Mail $mail The mail.
	 * @return MailOutcome The scripted answer.
	 */
	public function send( Mail $mail ): MailOutcome {
		$this->sent[] = array(
			'mail'   => $mail,
			'locale' => determine_locale(),
		);

		if ( null !== $this->before ) {
			( $this->before )( $mail );
		}

		if ( MailOutcome::REFUSED === $this->answer ) {
			$this->refused = true;

			return MailOutcome::refused( MailOutcome::TRANSPORT_REFUSED, 'The transport said no to ada@example.com.' );
		}

		return MailOutcome::PAUSED === $this->answer ? MailOutcome::paused() : MailOutcome::sent();
	}

	/**
	 * Tells whether a send was refused.
	 *
	 * @since 0.2.0
	 *
	 * @return bool True once one was.
	 */
	public function hasRefused(): bool {
		return $this->refused;
	}
}
