<?php
/**
 * MessagesCheck: doctor's check of the store's messages
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure\Doctor;

use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Platform\Cli\Doctor\Check;
use SEOCart\Platform\Cli\Doctor\CheckResult;
use SEOCart\Platform\Events\Backoff;
use SEOCart\Platform\Jobs\JobRunner;

defined( 'ABSPATH' ) || exit;

/**
 * Fails on a message that failed lately, on a waiting message overdue, and on a send whose lease lapsed; in Safe Mode the messages waiting are a note.
 *
 * Owns one fact: when the store's mail needs a person. Three findings fail the check, each with a
 * count and the oldest age, never a recipient or a word of a message:
 *
 * - a message that ended `failed` among those decided in the last FAILED_WITHIN_DAYS days: its
 *   transport refused it on every attempt, or its sends never closed;
 * - a waiting message more than OVERDUE_SECONDS past the moment it was due, while Safe Mode is
 *   off: no runner is taking the store's jobs. A message is due when it was decided, or, once a
 *   run put it off or the transport refused it, the longest wait after that: the runner's paused
 *   delay, or the retry delay of its attempts when that is longer;
 * - a message being sent whose lease lapsed: the process that claimed it died, and the recovery
 *   sweep has not woken it yet. Its job stays running in Action Scheduler, holding the message's
 *   key, until Action Scheduler's own queue runner, which WP-Cron runs, marks it failed; the
 *   finding says so, since `wp seocart jobs run` and the admin tick never do.
 *
 * While Safe Mode is on, the store sends nothing, so the messages waiting are counted in a note:
 * they are sent when Safe Mode ends, unless they expire first. The waiting messages are read a page
 * at a time, at most PAGE, oldest first: the count of overdue messages is a lower bound when more
 * wait than that.
 *
 * @since 0.2.0
 */
final class MessagesCheck implements Check {

	/**
	 * The check's name.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const NAME = 'notifications';

	/**
	 * How many days back a failed message fails the check.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const FAILED_WITHIN_DAYS = 7;

	/**
	 * How long past its due moment a waiting message is overdue, in seconds.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const OVERDUE_SECONDS = 900;

	/**
	 * The most waiting messages one run reads.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const PAGE = 1000;

	/**
	 * The statements of the record of messages.
	 *
	 * @since 0.2.0
	 *
	 * @var MysqlMessageLog
	 */
	private MysqlMessageLog $log;

	/**
	 * Tells whether the store is in Safe Mode.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(): bool
	 */
	private \Closure $paused;

	/**
	 * Creates the check. Sends nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param MysqlMessageLog $log    The statements of the record of messages.
	 * @param \Closure        $paused Tells whether the store is in Safe Mode.
	 *
	 * @phpstan-param \Closure(): bool $paused
	 */
	public function __construct( MysqlMessageLog $log, \Closure $paused ) {
		$this->log    = $log;
		$this->paused = $paused;
	}

	/**
	 * Returns the check's name.
	 *
	 * @since 0.2.0
	 *
	 * @return string `notifications`.
	 */
	public function name(): string {
		return self::NAME;
	}

	/**
	 * Runs the check.
	 *
	 * @since 0.2.0
	 *
	 * @return CheckResult Passed, with a note in Safe Mode; or failed with what was found.
	 */
	public function run(): CheckResult {
		$problems = array();
		$failed   = $this->log->failedLately( self::FAILED_WITHIN_DAYS );
		$lapsed   = $this->log->lapsedLeases();

		if ( 0 < $failed['n'] ) {
			$problems[] = sprintf( '%d %s decided in the last %d days ended failed; the oldest was decided %d seconds ago.', $failed['n'], 1 === $failed['n'] ? 'message' : 'messages', self::FAILED_WITHIN_DAYS, (int) $failed['oldest'] );
		}

		if ( 0 < $lapsed['n'] ) {
			$problems[] = sprintf( '%d %s being sent past the lease; the oldest was claimed %d seconds ago. A send whose runner died is queued again only once Action Scheduler\'s queue runner, run by WP-Cron or `wp cron event run --due-now`, has marked its job failed.', $lapsed['n'], 1 === $lapsed['n'] ? 'message is' : 'messages are', (int) $lapsed['oldest'] );
		}

		if ( ( $this->paused )() ) {
			$waiting = $this->log->waitingCount();
			$note    = sprintf( 'Note: Safe Mode is on, so nothing is sent: %d %s, sent when Safe Mode ends unless %s first.', $waiting, 1 === $waiting ? 'message waits' : 'messages wait', 1 === $waiting ? 'it expires' : 'they expire' );

			return array() === $problems ? CheckResult::pass( self::NAME, 'No message failed lately and no send is past its lease.', array( $note ) ) : CheckResult::fail( self::NAME, implode( ' ', $problems ), array( $note ) );
		}

		$overdue = $this->overdue();

		if ( 0 < $overdue['n'] ) {
			$problems[] = sprintf( '%d waiting %s more than %d seconds past due; the oldest by %d seconds. No runner is taking the store\'s jobs, or a runner that died still holds them until Action Scheduler\'s queue runner frees them.', $overdue['n'], 1 === $overdue['n'] ? 'message is' : 'messages are', self::OVERDUE_SECONDS, $overdue['oldest'] );
		}

		if ( array() === $problems ) {
			return CheckResult::pass( self::NAME, 'No message failed lately, none waits past due and no send is past its lease.' );
		}

		return CheckResult::fail( self::NAME, implode( ' ', $problems ) );
	}

	/**
	 * Counts the waiting messages more than OVERDUE_SECONDS past due, with how far past due the oldest is.
	 *
	 * @since 0.2.0
	 *
	 * @return array{n: int, oldest: int} The count and the age, in seconds.
	 */
	private function overdue(): array {
		$n      = 0;
		$oldest = 0;

		foreach ( $this->log->waiting( self::OVERDUE_SECONDS, self::PAGE ) as $message ) {
			$wait = 0;

			if ( $message['touched'] ) {
				$wait = max( JobRunner::PAUSED_DELAY_SECONDS, 0 < $message['attempts'] ? Backoff::seconds( $message['attempts'] ) : 0 );
			}

			$late = $message['idle'] - $wait;

			if ( $late > self::OVERDUE_SECONDS ) {
				++$n;
				$oldest = max( $oldest, $late );
			}
		}

		return array(
			'n'      => $n,
			'oldest' => $oldest,
		);
	}
}
