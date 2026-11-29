<?php
/**
 * RecoverMessages: the recurring sweep that wakes the messages no job is waking
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Jobs;

use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Platform\Events\Backoff;
use SEOCart\Platform\Jobs\JobHandler;
use SEOCart\Platform\Jobs\JobQueue;

defined( 'ABSPATH' ) || exit;

/**
 * Every five minutes, queues the send of each message whose own job cannot be waking it.
 *
 * Owns one fact: which messages are woken from their rows. Three kinds, each read by a complete
 * statement on the rows' state index: a message waiting that no run ever took, decided more than
 * GRACE_SECONDS ago (its job was never queued); a message being sent whose lease lapsed (the
 * process that claimed it died); a message waiting that no run touched for longer than the
 * longest wait plus GRACE_SECONDS (its next run was lost). On a waiting row `claimed_at` is when a
 * run last took or put off the message, which keeps a message that merely waits out of the sweep.
 * At most LIMIT a run, oldest first. Each is queued under the message's own key, so a message
 * whose job still waits gains no second one; the send owns every change of state, and the sweep
 * only wakes. It reports how many it woke, when any. A recurring job is never retried: the next
 * run is the retry.
 *
 * A message whose runner was killed in the middle of its send is woken only with Action
 * Scheduler's help. The killed runner leaves the send's job running under a claim nobody
 * releases, and a running job holds the message's key, so the sweep's queueing is refused until
 * Action Scheduler's own queue runner, which WP-Cron runs (`wp cron event run --due-now` under a
 * system cron), marks that job failed once it has run past the library's failure period, five
 * minutes by default. The same claim holds the other jobs the killed run had claimed until that
 * runner frees them. `wp seocart jobs run` and the admin tick do neither: on a store where nothing
 * runs WP-Cron's events, such a message stays `sending`, and doctor reports it.
 *
 * @since 0.2.0
 */
final class RecoverMessages implements JobHandler {

	/**
	 * How often the sweep runs, in seconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const EVERY_SECONDS = 300;

	/**
	 * How long a message may go without what should have woken it before the sweep wakes it, in seconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const GRACE_SECONDS = 300;

	/**
	 * The most messages one run wakes.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const LIMIT = 100;

	/**
	 * The statements of the record of messages.
	 *
	 * @since 0.2.0
	 *
	 * @var MysqlMessageLog
	 */
	private MysqlMessageLog $log;

	/**
	 * Queues the sends.
	 *
	 * @since 0.2.0
	 *
	 * @var JobQueue
	 */
	private JobQueue $queue;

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
	 * @param MysqlMessageLog $log    The statements of the record of messages.
	 * @param JobQueue        $queue  Queues the sends.
	 * @param \Closure        $report Receives a report code (ReportCode) and its context (array).
	 *
	 * @phpstan-param \Closure(ReportCode, array<string, mixed>): void $report
	 */
	public function __construct( MysqlMessageLog $log, JobQueue $queue, \Closure $report ) {
		$this->log    = $log;
		$this->queue  = $queue;
		$this->report = $report;
	}

	/**
	 * Returns the handler's name.
	 *
	 * @since 0.2.0
	 *
	 * @return string `notification.recover`.
	 */
	public static function name(): string {
		return 'notification.recover';
	}

	/**
	 * Returns how often the handler runs.
	 *
	 * @since 0.2.0
	 *
	 * @return int Every EVERY_SECONDS.
	 */
	public static function recurrence(): int {
		return self::EVERY_SECONDS;
	}

	/**
	 * Returns the attempts per run.
	 *
	 * @since 0.2.0
	 *
	 * @return int 1: the next run is the retry.
	 */
	public static function maxAttempts(): int {
		return 1;
	}

	/**
	 * Wakes the messages no job is waking.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, int|string|bool|null> $payload Unused.
	 * @return int|null Null: the next run follows on its schedule.
	 */
	public function handle( array $payload ): ?int {
		$woken = 0;

		foreach ( $this->log->toWake( self::GRACE_SECONDS, Backoff::MAX_DELAY_SECONDS + self::GRACE_SECONDS, self::LIMIT ) as $id ) {
			if ( $this->queue->enqueue( Notifications::sendJob( $id ) ) ) {
				++$woken;
			}
		}

		if ( 0 < $woken ) {
			( $this->report )( ReportCode::Recovered, array( 'count' => $woken ) );
		}

		return null;
	}
}
