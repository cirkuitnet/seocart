<?php
/**
 * StaffNewOrder: writes the staff's copy of each new order
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application\Composers;

use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\Draft;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Application\OrderFacts;
use SEOCart\Notification\Application\OrderSummaries;
use SEOCart\Notification\Domain\Footer;
use SEOCart\Notification\Domain\Message;

defined( 'ABSPATH' ) || exit;

/**
 * Drafts the staff "New order" message: one mail to the staff recipients, in the site's locale.
 *
 * Owns one fact: what staff are told of a new order. The summary is the order's, with each
 * line's SKU, the location the order ships from when one is recorded, and the customer's email
 * address and phone number beside the addresses: what packing it and answering the customer
 * need. No link. The recipients are the store's staff recipients, or the site's administration
 * email when it set none; an address that is not valid is left out, and a message with none left
 * is skipped.
 *
 * @since 0.2.0
 */
final class StaffNewOrder implements Composer {

	/**
	 * Reads the order and writes its summary.
	 *
	 * @since 0.2.0
	 *
	 * @var OrderSummaries
	 */
	private OrderSummaries $summaries;

	/**
	 * The staff recipients.
	 *
	 * @since 0.2.0
	 *
	 * @var NotificationSettings
	 */
	private NotificationSettings $settings;

	/**
	 * Answers the site's administration email.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(): string
	 */
	private \Closure $adminEmail;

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
	 * @param OrderSummaries       $summaries  Reads the order and writes its summary.
	 * @param NotificationSettings $settings   The staff recipients.
	 * @param \Closure             $adminEmail Answers the site's administration email, when a message is sent.
	 * @param \Closure             $footer     Answers the store's name and address (a Footer), when a message is written.
	 *
	 * @phpstan-param \Closure(): string $adminEmail
	 * @phpstan-param \Closure(): Footer $footer
	 */
	public function __construct( OrderSummaries $summaries, NotificationSettings $settings, \Closure $adminEmail, \Closure $footer ) {
		$this->summaries  = $summaries;
		$this->settings   = $settings;
		$this->adminEmail = $adminEmail;
		$this->footer     = $footer;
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

		$facts = $this->summaries->read( $orderId, true );

		if ( is_string( $facts ) ) {
			return Draft::skipped( $facts );
		}

		$set        = $this->settings->staffRecipients();
		$recipients = array_values( array_filter( array() === $set ? array( ( $this->adminEmail )() ) : $set, static fn( string $address ): bool => false !== is_email( $address ) ) );

		if ( array() === $recipients ) {
			return Draft::skipped( Draft::NO_RECIPIENT );
		}

		return Draft::to( $recipients, get_locale(), fn( string $locale ): Message => $this->write( $facts, $locale ) );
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
			__( 'Order %s was placed and accepted. Its items, where it ships from and the customer\'s details are below.', 'seocart' ),
			$number
		);

		return new Message(
			sprintf(
				/* translators: %s: The order's number. */
				__( 'New order %s', 'seocart' ),
				$number
			),
			$intro,
			sprintf(
				/* translators: %s: The order's number. */
				__( 'Order %s to pack', 'seocart' ),
				$number
			),
			array( $intro ),
			$this->summaries->summary( $facts, $locale, true ),
			array(),
			( $this->footer )()
		);
	}
}
