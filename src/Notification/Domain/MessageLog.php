<?php
/**
 * MessageLog: where a decided message is recorded
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Records a message once, by what decided it.
 *
 * Owns one fact: that a message comes to exist by one keyed write. Recording the same message
 * again, from a second delivery of its event or from a second drainer at the same moment, writes
 * nothing and answers the row the first one wrote.
 *
 * @since 0.2.0
 */
interface MessageLog {

	/**
	 * Records a message, or finds the one recorded for the same source and key.
	 *
	 * @since 0.2.0
	 *
	 * @param string             $uuid          The new row's public identifier; unused when the message exists.
	 * @param string             $messageKey    The message's key.
	 * @param string             $sourceKey     What decided it, such as `outbox:42`.
	 * @param MessageSubject     $subject       The order it is about, and the record beside it.
	 * @param string|null        $correlationId The deciding event's correlation id, or null.
	 * @param \DateTimeImmutable $occurredAt    When the deciding fact happened: the message is not sent after the lifetime of a message has passed since.
	 * @return int The row's id: the new one's, or the existing one's.
	 */
	public function record( string $uuid, string $messageKey, string $sourceKey, MessageSubject $subject, ?string $correlationId, \DateTimeImmutable $occurredAt ): int;
}
