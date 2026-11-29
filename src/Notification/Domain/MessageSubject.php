<?php
/**
 * MessageSubject: what a message is about, as an event decides it
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The order a message is about and, for a message that needs one, one more record beside it.
 *
 * Owns one fact: the ids a message is written from. Ids only: the words and figures of a message
 * are read from the order's own rows when the mail is written.
 *
 * @since 0.2.0
 */
final readonly class MessageSubject {

	/**
	 * Records the subject.
	 *
	 * @since 0.2.0
	 *
	 * @param int      $orderId     The order's internal id.
	 * @param int|null $referenceId Optional. The one record the message needs beside its order, such as a refund. Default null.
	 */
	public function __construct(
		public int $orderId,
		public ?int $referenceId = null
	) {
	}
}
