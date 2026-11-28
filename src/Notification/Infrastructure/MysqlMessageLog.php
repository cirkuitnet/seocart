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

use SEOCart\Notification\Domain\MessageLog;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\ModuleStatements;

defined( 'ABSPATH' ) || exit;

/**
 * Sends every statement of `notification_log`, each written as a constant.
 *
 * Owns one fact: how a message's row is written and read. Every time is the database's, UTC.
 *
 * @since 0.2.0
 */
final class MysqlMessageLog implements MessageLog {

	/**
	 * Records a message, or answers the row of the same source and key: one statement that loses on the `source_message` key and then sets the connection's last insert id to the existing row's.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const INSERT = 'INSERT INTO {notification_log} ( uuid, message_key, source_key, order_id, reference_id, correlation_id, created_at, expires_at ) VALUES ( %s, %s, %s, %d, NULLIF( %d, 0 ), NULLIF( %s, \'\' ), UTC_TIMESTAMP(6), %s ) ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID( id )';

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
	 * @param \DateTimeImmutable $expiresAt     After when it is no longer sent.
	 * @return int The row's id: the new one's, or the existing one's.
	 */
	public function record( string $uuid, string $messageKey, string $sourceKey, MessageSubject $subject, ?string $correlationId, \DateTimeImmutable $expiresAt ): int {
		$this->statements->execute(
			self::INSERT,
			$uuid,
			$messageKey,
			$sourceKey,
			$subject->orderId,
			$subject->referenceId ?? 0,
			$correlationId ?? '',
			$expiresAt->setTimezone( new \DateTimeZone( 'UTC' ) )->format( self::TIME_FORMAT )
		);

		return $this->statements->lastInsertId();
	}
}
