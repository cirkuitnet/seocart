<?php
/**
 * OrderReceived: writes the customer's confirmation of an accepted order
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application\Composers;

use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\Draft;
use SEOCart\Notification\Application\OrderFacts;
use SEOCart\Notification\Application\OrderSummaries;
use SEOCart\Notification\Domain\Footer;
use SEOCart\Notification\Domain\Message;
use SEOCart\Notification\Domain\Note;

defined( 'ABSPATH' ) || exit;

/**
 * Drafts "order received": to the address given at checkout, in the order's locale.
 *
 * Owns one fact: what a customer is told when their order is accepted. The subject and the intro
 * name the order's number; the summary is the order's; the notes are an offline method's
 * instructions, and the delivery note when the order waits for a transfer, in the locale's plural.
 * The footer is the store's name and address. No link to the order, no key and no token: the
 * message is the shopper's record. An order gone, cancelled or failed by the time the message is
 * sent, or one whose address is not valid, an erased order's among them, is skipped.
 *
 * @since 0.2.0
 */
final class OrderReceived implements Composer {

	/**
	 * Reads the order and writes its summary.
	 *
	 * @since 0.2.0
	 *
	 * @var OrderSummaries
	 */
	private OrderSummaries $summaries;

	/**
	 * Answers the store's name and address.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(): Footer
	 */
	private \Closure $footer;

	/**
	 * Creates the composer. Reads nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderSummaries $summaries Reads the order and writes its summary.
	 * @param \Closure       $footer    Answers the store's name and address (a Footer), when a message is written.
	 *
	 * @phpstan-param \Closure(): Footer $footer
	 */
	public function __construct( OrderSummaries $summaries, \Closure $footer ) {
		$this->summaries = $summaries;
		$this->footer    = $footer;
	}

	/**
	 * Drafts the message about an order.
	 *
	 * @since 0.2.0
	 *
	 * @param int      $orderId     The order's internal id.
	 * @param int|null $referenceId Unused: the message needs nothing beside the order.
	 * @return Draft The draft, or a skipped one.
	 */
	public function draft( int $orderId, ?int $referenceId ): Draft {
		unset( $referenceId );

		$facts = $this->summaries->read( $orderId, false );

		if ( is_string( $facts ) ) {
			return Draft::skipped( $facts );
		}

		$email = trim( $facts->order->email );

		if ( '' === $email || false === is_email( $email ) ) {
			return Draft::skipped( Draft::NO_RECIPIENT );
		}

		return Draft::to( array( $email ), $facts->order->locale->toString(), fn( string $locale ): Message => $this->write( $facts, $locale ) );
	}

	/**
	 * Writes the message.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderFacts $facts  The order.
	 * @param string     $locale The locale it is written in.
	 * @return Message The message.
	 */
	private function write( OrderFacts $facts, string $locale ): Message {
		$number = $facts->order->orderNumber;
		$intro  = sprintf(
			/* translators: %s: The order's number. */
			__( 'We have received your order %s.', 'seocart' ),
			$number
		);

		return new Message(
			sprintf(
				/* translators: %s: The order's number. */
				__( 'Order %s received', 'seocart' ),
				$number
			),
			$intro,
			__( 'Thanks for your order', 'seocart' ),
			array( $intro ),
			$this->summaries->summary( $facts, $locale, false ),
			self::notes( $facts ),
			( $this->footer )()
		);
	}

	/**
	 * Writes the notes: how to pay an offline method, then the delivery note of an order that waits for a transfer.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderFacts $facts The order.
	 * @return list<Note> The notes.
	 */
	private static function notes( OrderFacts $facts ): array {
		$notes        = array();
		$instructions = null === $facts->method ? '' : trim( $facts->method->instructions );

		if ( '' !== $instructions ) {
			$lines   = preg_split( '/\R/u', $instructions );
			$notes[] = new Note( __( 'How to pay', 'seocart' ), array_values( array_filter( array_map( 'trim', false === $lines ? array( $instructions ) : $lines ), static fn( string $line ): bool => '' !== $line ) ) );
		}

		$days = $facts->order->transferLeadDays;

		if ( null !== $days && 0 < $days ) {
			$notes[] = new Note(
				null,
				array(
					sprintf(
						/* translators: %s: How many extra days the order needs, such as 3. */
						_n( 'We\'re bringing your items together before they ship. Allow %s extra day.', 'We\'re bringing your items together before they ship. Allow %s extra days.', $days, 'seocart' ),
						number_format_i18n( $days )
					),
				)
			);
		}

		return $notes;
	}
}
