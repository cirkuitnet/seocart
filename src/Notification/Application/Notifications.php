<?php
/**
 * Notifications: the one way a message comes to exist
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Notification\Domain\MessageLimits;
use SEOCart\Notification\Domain\MessageLog;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Platform\Database\RetryPolicy;
use SEOCart\Platform\Database\TransactionManager;
use SEOCart\Platform\Jobs\Job;
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Support\IdGenerator;

defined( 'ABSPATH' ) || exit;

/**
 * Records a decided message once and queues the one job that sends it.
 *
 * Owns one fact: how a message comes to exist. A message is decided only for a fact that has
 * committed, so nothing of it happens inside a transaction: queue() refuses while one is open,
 * before it sends anything. Then one keyed insert records the row, or finds the row an earlier
 * delivery of the same event wrote, retried on a deadlock; and one keyed job is queued to send
 * it, which a second delivery finds waiting and leaves alone. A failure to queue the job is
 * reported and left to the recovery sweep, which works from the row; a failure to record the row
 * is the caller's to report, since the message would otherwise be lost without a word.
 *
 * @since 0.2.0
 */
final class Notifications {

	/**
	 * The name of the job that sends one message.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SEND_JOB = 'notification.send';

	/**
	 * Opens the transaction of the insert, and says whether one is open.
	 *
	 * @since 0.2.0
	 *
	 * @var TransactionManager
	 */
	private TransactionManager $tx;

	/**
	 * Records the row.
	 *
	 * @since 0.2.0
	 *
	 * @var MessageLog
	 */
	private MessageLog $log;

	/**
	 * Queues the send.
	 *
	 * @since 0.2.0
	 *
	 * @var JobQueue
	 */
	private JobQueue $queue;

	/**
	 * Mints the row's public identifier.
	 *
	 * @since 0.2.0
	 *
	 * @var IdGenerator
	 */
	private IdGenerator $ids;

	/**
	 * Receives a report code and its context.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(ReportCode, array<string, mixed>): void
	 */
	private \Closure $report;

	/**
	 * Creates the service. Sends nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param TransactionManager $tx     Opens the transaction of the insert.
	 * @param MessageLog         $log    Records the row.
	 * @param JobQueue           $queue  Queues the send.
	 * @param IdGenerator        $ids    Mints the row's public identifier.
	 * @param \Closure           $report Receives a report code (ReportCode) and its context (array).
	 *
	 * @phpstan-param \Closure(ReportCode, array<string, mixed>): void $report
	 */
	public function __construct( TransactionManager $tx, MessageLog $log, JobQueue $queue, IdGenerator $ids, \Closure $report ) {
		$this->tx     = $tx;
		$this->log    = $log;
		$this->queue  = $queue;
		$this->ids    = $ids;
		$this->report = $report;
	}

	/**
	 * Records a message and queues its send; a second call for the same source and message finds the first's row and job.
	 *
	 * @since 0.2.0
	 *
	 * A failure to record the row is the database layer's typed exception, which reaches the caller.
	 *
	 * @throws \LogicException When a transaction is open: no statement is sent.
	 *
	 * @param MessageDefinition  $definition    The message.
	 * @param MessageSubject     $subject       What it is about.
	 * @param string             $sourceKey     What decided it, such as `outbox:42`.
	 * @param \DateTimeImmutable $occurredAt    When the deciding fact happened: the message expires the lifetime of a message after it.
	 * @param string|null        $correlationId The deciding event's correlation id, or null.
	 * @return int The row's id.
	 */
	public function queue( MessageDefinition $definition, MessageSubject $subject, string $sourceKey, \DateTimeImmutable $occurredAt, ?string $correlationId ): int {
		if ( 0 < $this->tx->depth() ) {
			throw new \LogicException( 'A message is queued after the transaction that decided it has committed, never inside one: a rollback would leave a message for a fact that never happened.' );
		}

		$expiresAt = $occurredAt->add( new \DateInterval( 'PT' . MessageLimits::LIFETIME_HOURS . 'H' ) );
		$uuid      = $this->ids->generate();
		$id        = (int) $this->tx->transaction(
			fn(): int => $this->log->record( $uuid, $definition->key, $sourceKey, $subject, $correlationId, $expiresAt ),
			RetryPolicy::deadlocks()
		);

		try {
			$this->queue->enqueue( self::sendJob( $id ) );
		} catch ( \Throwable $failed ) {
			( $this->report )(
				ReportCode::QueueFailed,
				array(
					'message_id'  => $id,
					'message_key' => $definition->key,
					'exception'   => get_class( $failed ),
				)
			);
		}

		return $id;
	}

	/**
	 * Returns the job that sends one message: the row's id, under the key no second job of the message may share while the first waits, runs or completed.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return Job The job.
	 */
	public static function sendJob( int $id ): Job {
		return new Job( self::SEND_JOB, array( 'id' => $id ), 'notification:' . $id );
	}
}
