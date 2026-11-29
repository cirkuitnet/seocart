<?php
/**
 * Composer: what writes one message of the catalogue
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what one message needs and drafts it: to whom, in which locale, and how it is written.
 *
 * Owns one fact: that a message is written when it is sent, from the rows it is about, never
 * from a snapshot taken when it was decided. A draft reads; the words are written by the draft's
 * writer, which the send job calls under the draft's locale, so every sentence is in the reader's
 * language. A message with nobody or nothing to write to is a skipped draft with its code.
 *
 * @since 0.2.0
 */
interface Composer {

	/**
	 * Drafts the message about an order.
	 *
	 * @since 0.2.0
	 *
	 * @param int      $orderId     The order's internal id.
	 * @param int|null $referenceId The one record the message needs beside the order, or null.
	 * @return Draft The draft, or a skipped one with its code.
	 */
	public function draft( int $orderId, ?int $referenceId ): Draft;
}
