<?php
/**
 * MysqlMessageLog: the statements of the record of messages
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Infrastructure;

use SEOCart\Notification\Domain\MessageLimits;
use SEOCart\Notification\Domain\MessageLog;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\ModuleStatements;

defined( 'ABSPATH' ) || exit;

/**
 * Sends every statement of `notification_log`, each written as a constant.
 *
 * Owns one fact: how a message's row is written, claimed, closed and read. Every time is the
 * database's, UTC. A row changes state only by a conditional update whose `WHERE` carries the
 * state it leaves: a send claims attempt n of a message by one statement, and closes it by a
 * statement that names `status = 'sending' AND attempts = n`, so a run whose lease another claim
 * took changes nothing. The limits are MessageLimits', given to each statement as a value.
 *
 * @since 0.2.0
 */
final class MysqlMessageLog implements MessageLog {

	/**
	 * Records a message, or answers the row of the same source and key: one statement that loses on the `source_message` key and then sets the connection's last insert id to the existing row's. Its expiry is the deciding fact's instant plus the lifetime of a message.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const INSERT = 'INSERT INTO {notification_log} ( uuid, message_key, source_key, order_id, reference_id, correlation_id, created_at, expires_at ) VALUES ( %s, %s, %s, %d, NULLIF( %d, 0 ), NULLIF( %s, \'\' ), UTC_TIMESTAMP(6), %s + INTERVAL %d HOUR ) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID( id )';

	/**
	 * Claims the next attempt of a message: a waiting message, or one whose lease lapsed, with attempts left and not past its expiry.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLAIM = "UPDATE {notification_log} SET status = 'sending', attempts = attempts + 1, claimed_at = UTC_TIMESTAMP(6) WHERE id = %d AND attempts < %d AND expires_at > UTC_TIMESTAMP(6) AND ( status = 'queued' OR ( status = 'sending' AND claimed_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND ) )";

	/**
	 * Reads a message's row, with whether it is past its expiry and whether its lease lapsed, by the database clock: by the primary key.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ROW = 'SELECT id, uuid, message_key, order_id, reference_id, status, attempts, expires_at <= UTC_TIMESTAMP(6) AS past_expiry, ( claimed_at IS NOT NULL AND claimed_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND ) AS lease_lapsed FROM {notification_log} WHERE id = %d';

	/**
	 * Puts a waiting message off: stamps when a run last touched it, and changes nothing else.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const PUT_OFF = "UPDATE {notification_log} SET claimed_at = UTC_TIMESTAMP(6) WHERE id = %d AND status = 'queued'";

	/**
	 * Closes attempt n as sent.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLOSE_SENT = "UPDATE {notification_log} SET status = 'sent', sent_at = UTC_TIMESTAMP(6), error_code = NULL WHERE id = %d AND status = 'sending' AND attempts = %d";

	/**
	 * Closes attempt n as refused, with attempts left: the message waits for its next attempt, with the refusal's code.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLOSE_REFUSED = "UPDATE {notification_log} SET status = 'queued', error_code = %s WHERE id = %d AND status = 'sending' AND attempts = %d";

	/**
	 * Closes attempt n as the message's end: `failed` or `skipped`, with its code.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const CLOSE_ENDED = "UPDATE {notification_log} SET status = %s, error_code = %s WHERE id = %d AND status = 'sending' AND attempts = %d";

	/**
	 * Gives attempt n back: the store was in Safe Mode, so nothing was handed to the transport.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const GIVE_BACK = "UPDATE {notification_log} SET status = 'queued', attempts = attempts - 1 WHERE id = %d AND status = 'sending' AND attempts = %d";

	/**
	 * Ends a message past its expiry that no run holds: a waiting one, or one whose lease lapsed.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const EXPIRE = "UPDATE {notification_log} SET status = 'expired' WHERE id = %d AND expires_at <= UTC_TIMESTAMP(6) AND ( status = 'queued' OR ( status = 'sending' AND claimed_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND ) )";

	/**
	 * Ends a message whose attempts were all spent by sends that never closed: its lease lapsed on its last attempt.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const SPEND = "UPDATE {notification_log} SET status = 'failed', error_code = %s WHERE id = %d AND status = 'sending' AND attempts >= %d AND claimed_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND";

	/**
	 * The messages waiting that no run ever took, decided a while ago: their send job was never queued. On `status_created`, oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const NEVER_TAKEN = "SELECT id, created_at FROM {notification_log} WHERE status = 'queued' AND claimed_at IS NULL AND created_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND ORDER BY created_at LIMIT %d";

	/**
	 * The messages being sent whose lease lapsed: the process that claimed them died. On `status_created`, oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const LEASE_LAPSED = "SELECT id, created_at FROM {notification_log} WHERE status = 'sending' AND claimed_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND ORDER BY created_at LIMIT %d";

	/**
	 * The messages waiting that no run touched for longer than any wait: their next run was lost. On `status_created`, oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const UNTOUCHED = "SELECT id, created_at FROM {notification_log} WHERE status = 'queued' AND claimed_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND ORDER BY created_at LIMIT %d";

	/**
	 * Counts the messages that ended failed lately, with the age of the oldest: on `status_created`.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const FAILED_LATELY = "SELECT COUNT(*) AS n, TIMESTAMPDIFF( SECOND, MIN( created_at ), UTC_TIMESTAMP(6) ) AS oldest FROM {notification_log} WHERE status = 'failed' AND created_at >= UTC_TIMESTAMP(6) - INTERVAL %d DAY";

	/**
	 * Reads a page of the messages waiting, decided a while ago, with how long since a run last touched each: on `status_created`, oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const WAITING = "SELECT id, attempts, claimed_at IS NOT NULL AS touched, TIMESTAMPDIFF( SECOND, COALESCE( claimed_at, created_at ), UTC_TIMESTAMP(6) ) AS idle FROM {notification_log} WHERE status = 'queued' AND created_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND ORDER BY created_at LIMIT %d";

	/**
	 * Counts the messages being sent whose lease lapsed, with how long ago the oldest was claimed: on `status_created`.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const LAPSED_COUNT = "SELECT COUNT(*) AS n, TIMESTAMPDIFF( SECOND, MIN( claimed_at ), UTC_TIMESTAMP(6) ) AS oldest FROM {notification_log} WHERE status = 'sending' AND claimed_at < UTC_TIMESTAMP(6) - INTERVAL %d SECOND";

	/**
	 * Counts every message waiting: on `status_created`.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const WAITING_COUNT = "SELECT COUNT(*) AS n FROM {notification_log} WHERE status = 'queued'";

	/**
	 * Deletes a batch of the records decided more than a number of days ago, oldest first, on `created_at`.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const DELETE_EXPIRED = 'DELETE FROM {notification_log} WHERE created_at < UTC_TIMESTAMP(6) - INTERVAL %d DAY ORDER BY created_at LIMIT %d';

	/**
	 * The format of a time written to a `datetime(6)` column.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const TIME_FORMAT = 'Y-m-d H:i:s.u';

	/**
	 * The module's statements.
	 *
	 * @since 0.2.0
	 *
	 * @var ModuleStatements
	 */
	private ModuleStatements $statements;

	/**
	 * Creates the statements' sender. Sends nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param Database $db The connection.
	 */
	public function __construct( Database $db ) {
		$this->statements = new ModuleStatements( $db, 'notification', NotificationTables::names() );
	}

	/**
	 * Records a message, or finds the one recorded for the same source and key: one statement.
	 *
	 * @since 0.2.0
	 *
	 * @param string             $uuid          The new row's public identifier; unused when the message exists.
	 * @param string             $messageKey    The message's key.
	 * @param string             $sourceKey     What decided it, such as `outbox:42`.
	 * @param MessageSubject     $subject       The order it is about, and the record beside it.
	 * @param string|null        $correlationId The deciding event's correlation id, or null.
	 * @param \DateTimeImmutable $occurredAt    When the deciding fact happened.
	 * @return int The row's id: the new one's, or the existing one's.
	 */
	public function record( string $uuid, string $messageKey, string $sourceKey, MessageSubject $subject, ?string $correlationId, \DateTimeImmutable $occurredAt ): int {
		$this->statements->execute(
			self::INSERT,
			$uuid,
			$messageKey,
			$sourceKey,
			$subject->orderId,
			$subject->referenceId ?? 0,
			$correlationId ?? '',
			$occurredAt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::TIME_FORMAT ),
			MessageLimits::LIFETIME_HOURS
		);

		return $this->statements->lastInsertId();
	}

	/**
	 * Claims the next attempt of a message: one conditional update.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return bool True when this run owns the attempt.
	 */
	public function claim( int $id ): bool {
		return 1 === $this->statements->execute( self::CLAIM, $id, MessageLimits::ATTEMPTS, MessageLimits::LEASE_SECONDS );
	}

	/**
	 * Reads a message's row, with whether it is past its expiry and whether its lease lapsed.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return array{id: int, uuid: string, message_key: string, order_id: int, reference_id: int|null, status: string, attempts: int, past_expiry: bool, lease_lapsed: bool}|null The row, or null when there is none.
	 */
	public function row( int $id ): ?array {
		$row = $this->statements->rows( self::ROW, MessageLimits::LEASE_SECONDS, $id )[0] ?? null;

		if ( null === $row ) {
			return null;
		}

		return array(
			'id'           => (int) $row['id'],
			'uuid'         => (string) $row['uuid'],
			'message_key'  => (string) $row['message_key'],
			'order_id'     => (int) $row['order_id'],
			'reference_id' => null === $row['reference_id'] ? null : (int) $row['reference_id'],
			'status'       => (string) $row['status'],
			'attempts'     => (int) $row['attempts'],
			'past_expiry'  => 1 === (int) $row['past_expiry'],
			'lease_lapsed' => 1 === (int) $row['lease_lapsed'],
		);
	}

	/**
	 * Puts a waiting message off without an attempt: stamps when a run last touched it.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return bool True when a waiting row was stamped.
	 */
	public function putOff( int $id ): bool {
		return 1 === $this->statements->execute( self::PUT_OFF, $id );
	}

	/**
	 * Closes attempt n as sent.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id      The row's id.
	 * @param int $attempt The attempt this run claimed.
	 * @return bool True when this run still held the attempt.
	 */
	public function closeSent( int $id, int $attempt ): bool {
		return 1 === $this->statements->execute( self::CLOSE_SENT, $id, $attempt );
	}

	/**
	 * Closes attempt n as refused, for the message to wait for its next attempt.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $id      The row's id.
	 * @param int    $attempt The attempt this run claimed.
	 * @param string $code    The refusal's code.
	 * @return bool True when this run still held the attempt.
	 */
	public function closeRefused( int $id, int $attempt, string $code ): bool {
		return 1 === $this->statements->execute( self::CLOSE_REFUSED, $code, $id, $attempt );
	}

	/**
	 * Closes attempt n as the message's end.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $id      The row's id.
	 * @param int    $attempt The attempt this run claimed.
	 * @param string $status  `failed` or `skipped`.
	 * @param string $code    Why.
	 * @return bool True when this run still held the attempt.
	 */
	public function closeEnded( int $id, int $attempt, string $status, string $code ): bool {
		return 1 === $this->statements->execute( self::CLOSE_ENDED, $status, $code, $id, $attempt );
	}

	/**
	 * Gives attempt n back, for a send that handed nothing to the transport.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id      The row's id.
	 * @param int $attempt The attempt this run claimed.
	 * @return bool True when this run still held the attempt.
	 */
	public function giveBack( int $id, int $attempt ): bool {
		return 1 === $this->statements->execute( self::GIVE_BACK, $id, $attempt );
	}

	/**
	 * Ends a message past its expiry that no run holds.
	 *
	 * @since 0.2.0
	 *
	 * @param int $id The row's id.
	 * @return bool True when it ended now.
	 */
	public function expire( int $id ): bool {
		return 1 === $this->statements->execute( self::EXPIRE, $id, MessageLimits::LEASE_SECONDS );
	}

	/**
	 * Ends a message whose last attempt's lease lapsed: its attempts are spent.
	 *
	 * @since 0.2.0
	 *
	 * @param int    $id   The row's id.
	 * @param string $code The code it ends with.
	 * @return bool True when it ended now.
	 */
	public function spend( int $id, string $code ): bool {
		return 1 === $this->statements->execute( self::SPEND, $code, $id, MessageLimits::ATTEMPTS, MessageLimits::LEASE_SECONDS );
	}

	/**
	 * Returns the messages no job can be waking: waiting and never taken for a while, being sent with a lapsed lease, waiting and untouched for longer than any wait. Three reads; the oldest first.
	 *
	 * @since 0.2.0
	 *
	 * @param int $neverTakenSeconds How long a message waits untaken before it is woken.
	 * @param int $untouchedSeconds  How long a waiting message goes untouched before it is woken.
	 * @param int $limit             The most messages.
	 * @return list<int> The rows' ids, oldest decided first.
	 */
	public function toWake( int $neverTakenSeconds, int $untouchedSeconds, int $limit ): array {
		$rows = array_merge(
			$this->statements->rows( self::NEVER_TAKEN, $neverTakenSeconds, $limit ),
			$this->statements->rows( self::LEASE_LAPSED, MessageLimits::LEASE_SECONDS, $limit ),
			$this->statements->rows( self::UNTOUCHED, $untouchedSeconds, $limit )
		);

		usort( $rows, static fn( array $a, array $b ): int => array( (string) $a['created_at'], (int) $a['id'] ) <=> array( (string) $b['created_at'], (int) $b['id'] ) );

		return array_slice( array_values( array_unique( array_map( static fn( array $row ): int => (int) $row['id'], $rows ) ) ), 0, $limit );
	}

	/**
	 * Counts the messages that ended failed in the last days, with how long ago the oldest was decided.
	 *
	 * @since 0.2.0
	 *
	 * @param int $days How many days.
	 * @return array{n: int, oldest: int|null} The count and the oldest's age in seconds.
	 */
	public function failedLately( int $days ): array {
		return self::counted( $this->statements->rows( self::FAILED_LATELY, $days )[0] ?? array() );
	}

	/**
	 * Reads a page of the messages waiting that were decided more than a while ago, each with its attempts, whether a run touched it, and how long ago it was last touched.
	 *
	 * @since 0.2.0
	 *
	 * @param int $olderThanSeconds How long ago they were decided, at least.
	 * @param int $limit            The most messages.
	 * @return list<array{id: int, attempts: int, touched: bool, idle: int}> The messages, oldest first.
	 */
	public function waiting( int $olderThanSeconds, int $limit ): array {
		return array_map(
			static fn( array $row ): array => array(
				'id'       => (int) $row['id'],
				'attempts' => (int) $row['attempts'],
				'touched'  => 1 === (int) $row['touched'],
				'idle'     => (int) $row['idle'],
			),
			$this->statements->rows( self::WAITING, $olderThanSeconds, $limit )
		);
	}

	/**
	 * Counts the messages being sent whose lease lapsed, with how long ago the oldest was claimed.
	 *
	 * @since 0.2.0
	 *
	 * @return array{n: int, oldest: int|null} The count and the oldest's age in seconds.
	 */
	public function lapsedLeases(): array {
		return self::counted( $this->statements->rows( self::LAPSED_COUNT, MessageLimits::LEASE_SECONDS )[0] ?? array() );
	}

	/**
	 * Counts every message waiting.
	 *
	 * @since 0.2.0
	 *
	 * @return int The count.
	 */
	public function waitingCount(): int {
		return (int) ( $this->statements->rows( self::WAITING_COUNT )[0]['n'] ?? 0 );
	}

	/**
	 * Deletes a batch of the records decided more than a number of days ago.
	 *
	 * @since 0.2.0
	 *
	 * @param int $days  How many days a record is kept.
	 * @param int $limit The most records one statement deletes.
	 * @return int How many were deleted.
	 */
	public function deleteOlderThan( int $days, int $limit ): int {
		return $this->statements->execute( self::DELETE_EXPIRED, $days, $limit );
	}

	/**
	 * Reads a count and an age.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, mixed> $row The row.
	 * @return array{n: int, oldest: int|null} The count and the age.
	 */
	private static function counted( array $row ): array {
		$n = (int) ( $row['n'] ?? 0 );

		return array(
			'n'      => $n,
			'oldest' => 0 === $n || null === ( $row['oldest'] ?? null ) ? null : (int) $row['oldest'],
		);
	}
}
