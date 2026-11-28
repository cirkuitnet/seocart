<?php
/**
 * SendMessage: the job that sends one message
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Jobs;

use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\Mail;
use SEOCart\Notification\Application\Mailer;
use SEOCart\Notification\Application\MailOutcome;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\MessageDefinition;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Notification\Domain\Audience;
use SEOCart\Notification\Domain\MessageLimits;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Platform\Events\Backoff;
use SEOCart\Platform\Jobs\JobHandler;
use SEOCart\Platform\Jobs\JobRunner;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- A failed send's message is its code, for the job runner's log; it is never HTML.

/**
 * Sends one message: claims its next attempt, writes it, hands it to the mailer, and closes the attempt as the mailer answered.
 *
 * Owns one fact: what one run of a message's job does. The row's `attempts` is the one count of a
 * message's attempts, so the job itself is attempted once (maxAttempts() 1) and a later attempt is
 * a continuation the run returns the delay of. One run:
 *
 * 1. When a send of this process was refused already, the transport is taken to be down: the
 *    message is put off, its `claimed_at` stamped and nothing else, and the run returns the
 *    runner's paused delay. One probe per process, not one timeout per message.
 * 2. It claims attempt n with one conditional update: a waiting message, or one whose lease
 *    lapsed, with attempts left and not past its expiry. When it cannot, it reads the row and does
 *    what it says: a row gone or ended is done; one another run holds is looked at again after a
 *    lease; one past its expiry ends `expired`; one whose attempts were spent by sends that never
 *    closed ends `failed`, and the run throws, so that the job is counted.
 * 3. It drafts the message from its catalogue entry's composer, which reads the order; a draft with
 *    nothing to write to ends the message `skipped`.
 * 4. It writes and sends the message in the reader's locale: the order's for a customer's message
 *    when it is installed, the site's otherwise and for staff; the locale in force before is put
 *    back whatever happened. Every attempt of one message carries the same Message-ID.
 * 5. It closes attempt n by a statement that names it, so a run whose lease was taken changes
 *    nothing: sent ends `sent`; refused with attempts left waits for `Backoff::seconds( n )`;
 *    refused on the last attempt ends `failed`, and the run throws with the row's code and nothing
 *    else, since the runner logs a failed job's message; paused gives the attempt back and returns
 *    the runner's paused delay.
 *
 * A run ends without a continuation only when its message has ended, or when another run holds it,
 * so the job's unique key never blocks a wake-up the message still needs. A process that dies
 * after the transport accepted a mail and before its close leaves the message `sending`; after the
 * lease it is sent again, with the same Message-ID.
 *
 * @since 0.2.0
 */
final class SendMessage implements JobHandler {

	/**
	 * The code of a message whose attempts were spent by sends that never closed.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ATTEMPTS_SPENT = 'attempts_spent';

	/**
	 * The code of a message whose key the catalogue no longer has.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const MESSAGE_RETIRED = 'message_retired';

	/**
	 * The statements of the record of messages.
	 *
	 * @since 0.2.0
	 *
	 * @var MysqlMessageLog
	 */
	private MysqlMessageLog $log;

	/**
	 * The messages, by which a row's key is read.
	 *
	 * @since 0.2.0
	 *
	 * @var list<MessageDefinition>
	 */
	private array $catalogue;

	/**
	 * Returns the composer of a class.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(class-string<Composer>): Composer
	 */
	private \Closure $composers;

	/**
	 * Hands a mail to the transport.
	 *
	 * @since 0.2.0
	 *
	 * @var Mailer
	 */
	private Mailer $mailer;

	/**
	 * Returns the store's host, the right part of every Message-ID.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(): string
	 */
	private \Closure $host;

	/**
	 * Receives a report code and its context.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(ReportCode, array<string, mixed>): void
	 */
	private \Closure $report;

	/**
	 * Creates the handler. Sends nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param MysqlMessageLog     $log       The statements of the record of messages.
	 * @param MessageDefinition[] $catalogue The messages, MessageCatalogue::all() in production.
	 * @param \Closure            $composers Returns the composer of a class.
	 * @param Mailer              $mailer    Hands a mail to the transport.
	 * @param \Closure            $host      Returns the store's host.
	 * @param \Closure            $report    Receives a report code (ReportCode) and its context (array).
	 *
	 * @phpstan-param list<MessageDefinition>                        $catalogue
	 * @phpstan-param \Closure(class-string<Composer>): Composer      $composers
	 * @phpstan-param \Closure(): string                              $host
	 * @phpstan-param \Closure(ReportCode, array<string, mixed>): void $report
	 */
	public function __construct( MysqlMessageLog $log, array $catalogue, \Closure $composers, Mailer $mailer, \Closure $host, \Closure $report ) {
		$this->log       = $log;
		$this->catalogue = $catalogue;
		$this->composers = $composers;
		$this->mailer    = $mailer;
		$this->host      = $host;
		$this->report    = $report;
	}

	/**
	 * Returns the handler's name.
	 *
	 * @since 0.2.0
	 *
	 * @return string `notification.send`.
	 */
	public static function name(): string {
		return Notifications::SEND_JOB;
	}

	/**
	 * Returns how often the handler runs on its own: never; a message's job is queued when it is decided.
	 *
	 * @since 0.2.0
	 *
	 * @return null Null.
	 */
	public static function recurrence(): ?int {
		return null;
	}

	/**
	 * Returns the attempts of a job: one, since the row counts the message's attempts.
	 *
	 * @since 0.2.0
	 *
	 * @return int 1.
	 */
	public static function maxAttempts(): int {
		return 1;
	}

	/**
	 * Runs one attempt of a message.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException With the row's code alone, when the message ended `failed`.
	 *
	 * @param array<string, int|string|bool|null> $payload The job's payload: the row's `id`.
	 * @return int|null Null when the message ended or another run holds it; otherwise the delay of its next attempt.
	 */
	public function handle( array $payload ): ?int {
		$id = (int) ( $payload['id'] ?? 0 );

		if ( $this->mailer->hasRefused() ) {
			$this->log->putOff( $id );

			return JobRunner::PAUSED_DELAY_SECONDS;
		}

		$claimed = $this->log->claim( $id );
		$row     = $this->log->row( $id );

		if ( null === $row ) {
			return null;
		}

		if ( ! $claimed ) {
			return $this->unclaimed( $row );
		}

		$attempt    = $row['attempts'];
		$definition = MessageCatalogue::find( $this->catalogue, $row['message_key'] );

		if ( null === $definition ) {
			$this->skip( $row, $attempt, self::MESSAGE_RETIRED );

			return null;
		}

		$draft = ( $this->composers )( $definition->composer )->draft( $row['order_id'], $row['reference_id'] );

		if ( null !== $draft->skipped ) {
			$this->skip( $row, $attempt, $draft->skipped );

			return null;
		}

		$locale   = Audience::Customer === $definition->audience && self::installed( $draft->locale ) ? $draft->locale : get_locale();
		$switched = switch_to_locale( $locale );

		try {
			$outcome = $this->mailer->send( new Mail( $draft->to, $draft->write( $locale ), Mail::messageId( $row['uuid'], ( $this->host )() ), $locale ) );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		return $this->close( $row, $attempt, $outcome );
	}

	/**
	 * Acts on a row this run could not claim.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException With `attempts_spent`, when the message's attempts were spent by sends that never closed.
	 *
	 * @param array{id: int, uuid: string, message_key: string, order_id: int, reference_id: int|null, status: string, attempts: int, past_expiry: bool, lease_lapsed: bool} $row The row.
	 * @return int|null Null when the message ended; otherwise the delay after which it is looked at again.
	 */
	private function unclaimed( array $row ): ?int {
		if ( ! in_array( $row['status'], array( 'queued', 'sending' ), true ) ) {
			return null;
		}

		if ( 'sending' === $row['status'] && ! $row['lease_lapsed'] ) {
			return MessageLimits::LEASE_SECONDS;
		}

		if ( $row['past_expiry'] ) {
			if ( $this->log->expire( $row['id'] ) ) {
				( $this->report )( ReportCode::Expired, self::context( $row, $row['attempts'] ) );

				return null;
			}

			return MessageLimits::LEASE_SECONDS;
		}

		if ( 'sending' === $row['status'] && $row['attempts'] >= MessageLimits::ATTEMPTS && $this->log->spend( $row['id'], self::ATTEMPTS_SPENT ) ) {
			( $this->report )( ReportCode::GaveUp, self::context( $row, $row['attempts'] ) + array( 'code' => self::ATTEMPTS_SPENT ) );

			throw new \RuntimeException( self::ATTEMPTS_SPENT );
		}

		return MessageLimits::LEASE_SECONDS;
	}

	/**
	 * Closes the attempt as the mailer answered.
	 *
	 * @since 0.2.0
	 *
	 * @throws \RuntimeException With the refusal's code alone, when the last attempt was refused.
	 *
	 * @param array{id: int, uuid: string, message_key: string, order_id: int, reference_id: int|null, status: string, attempts: int, past_expiry: bool, lease_lapsed: bool} $row     The row.
	 * @param int                                                                                                                                                            $attempt The attempt this run claimed.
	 * @param MailOutcome                                                                                                                                                    $outcome What the mailer answered.
	 * @return int|null Null when the message ended or another run took it; otherwise the delay of its next attempt.
	 */
	private function close( array $row, int $attempt, MailOutcome $outcome ): ?int {
		if ( MailOutcome::SENT === $outcome->state ) {
			$this->log->closeSent( $row['id'], $attempt );

			return null;
		}

		if ( MailOutcome::PAUSED === $outcome->state ) {
			return $this->log->giveBack( $row['id'], $attempt ) ? JobRunner::PAUSED_DELAY_SECONDS : null;
		}

		$code = (string) $outcome->code;

		if ( $attempt >= MessageLimits::ATTEMPTS ) {
			if ( ! $this->log->closeEnded( $row['id'], $attempt, 'failed', $code ) ) {
				return null;
			}

			( $this->report )( ReportCode::GaveUp, self::context( $row, $attempt ) + array( 'code' => $code ) );

			throw new \RuntimeException( $code );
		}

		( $this->report )(
			ReportCode::SendRefused,
			self::context( $row, $attempt ) + array(
				'code'   => $code,
				'detail' => $outcome->detail,
			)
		);

		return $this->log->closeRefused( $row['id'], $attempt, $code ) ? Backoff::seconds( $attempt ) : null;
	}

	/**
	 * Ends the attempt's message `skipped`, with its code.
	 *
	 * @since 0.2.0
	 *
	 * @param array{id: int, uuid: string, message_key: string, order_id: int, reference_id: int|null, status: string, attempts: int, past_expiry: bool, lease_lapsed: bool} $row     The row.
	 * @param int                                                                                                                                                            $attempt The attempt this run claimed.
	 * @param string                                                                                                                                                         $code    Why there is nothing to send.
	 */
	private function skip( array $row, int $attempt, string $code ): void {
		if ( $this->log->closeEnded( $row['id'], $attempt, 'skipped', $code ) ) {
			( $this->report )( ReportCode::Skipped, self::context( $row, $attempt ) + array( 'code' => $code ) );
		}
	}

	/**
	 * Returns what every line about a message carries: the row's uuid, its key and the attempt.
	 *
	 * @since 0.2.0
	 *
	 * @param array{id: int, uuid: string, message_key: string} $row     The row.
	 * @param int                                               $attempt The attempt.
	 * @return array{message_uuid: string, message_key: string, attempt: int} The context.
	 */
	private static function context( array $row, int $attempt ): array {
		return array(
			'message_uuid' => $row['uuid'],
			'message_key'  => $row['message_key'],
			'attempt'      => $attempt,
		);
	}

	/**
	 * Tells whether a locale is installed on the site, so a message can be written in it.
	 *
	 * @since 0.2.0
	 *
	 * @param string $locale The locale.
	 * @return bool True for en_US and every installed language.
	 */
	private static function installed( string $locale ): bool {
		return 'en_US' === $locale || in_array( $locale, get_available_languages(), true );
	}
}
