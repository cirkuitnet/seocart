<?php
/**
 * MessageRetention: the retention sweep of the record of messages
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Jobs;

use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Platform\DataRegistry\RetentionCatalog;
use SEOCart\Platform\Jobs\BoundedSweep;
use SEOCart\Platform\Jobs\JobHandler;

defined( 'ABSPATH' ) || exit;

/**
 * Once a day, deletes the records of messages decided longer ago than their retention period.
 *
 * Owns one fact: when a message's record leaves the table. It deletes a batch of BATCH at a time,
 * oldest first on the `created_at` key, until a batch comes back short or BUDGET_SECONDS is spent;
 * a backlog is the next run's. Age is judged by the database clock in the statement that
 * deletes, so a record inside the period is never touched. The period is the retention catalog's
 * default for the table's policy, ninety days, far past the lifetime of a message, so every row it
 * deletes has ended. A recurring job is never retried: the next run is the retry.
 *
 * @since 0.2.0
 */
final class MessageRetention implements JobHandler {

	/**
	 * How often the sweep runs, in seconds: once a day.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const EVERY_SECONDS = 86400;

	/**
	 * How many records one statement deletes at most.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const BATCH = 1000;

	/**
	 * How long one run may keep deleting, in seconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const BUDGET_SECONDS = 20;

	/**
	 * The statements of the record of messages.
	 *
	 * @since 0.2.0
	 *
	 * @var MysqlMessageLog
	 */
	private MysqlMessageLog $log;

	/**
	 * The loop that repeats the delete, in batches and within the budget.
	 *
	 * @since 0.2.0
	 *
	 * @var BoundedSweep
	 */
	private BoundedSweep $batches;

	/**
	 * How many days a record is kept.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private int $days;

	/**
	 * Creates the handler. Sends nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param MysqlMessageLog $log   The statements of the record of messages.
	 * @param int             $batch Optional. Records one statement deletes at most. Default BATCH.
	 * @param callable|null   $clock Optional. Returns a monotonic time in nanoseconds (int). Default null, which uses hrtime().
	 *
	 * @phpstan-param (callable(): int)|null $clock
	 */
	public function __construct( MysqlMessageLog $log, int $batch = self::BATCH, ?callable $clock = null ) {
		$this->log     = $log;
		$this->batches = new BoundedSweep( $batch, self::BUDGET_SECONDS, $clock );
		$this->days    = ( new \DateInterval( ( new RetentionCatalog() )->defaults( NotificationTables::RETENTION )['all'] ) )->d;
	}

	/**
	 * Returns the handler's name.
	 *
	 * @since 0.2.0
	 *
	 * @return string `notification.retention`.
	 */
	public static function name(): string {
		return 'notification.retention';
	}

	/**
	 * Returns how often the handler runs.
	 *
	 * @since 0.2.0
	 *
	 * @return int Every day.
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
	 * Deletes batches of records past their retention until a batch comes back short or the budget is spent.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, int|string|bool|null> $payload Unused.
	 * @return int|null Null: the next run follows on its schedule.
	 */
	public function handle( array $payload ): ?int {
		$this->batches->run( fn( int $limit ): int => $this->log->deleteOlderThan( $this->days, $limit ) );

		return null;
	}

	/**
	 * Returns how many days a record is kept.
	 *
	 * @since 0.2.0
	 *
	 * @return int The days.
	 */
	public function days(): int {
		return $this->days;
	}
}
