<?php
/**
 * OrderSummaries: reads an order for its messages and writes the summary they share
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Inventory\Application\LocationDirectory;
use SEOCart\Notification\Domain\Summary;
use SEOCart\Notification\Domain\SummaryBlock;
use SEOCart\Notification\Domain\SummaryLine;
use SEOCart\Notification\Domain\SummaryRow;
use SEOCart\Order\Application\Orders;
use SEOCart\Order\Domain\AmountBasis;
use SEOCart\Order\Domain\OrderLineView;
use SEOCart\Order\Domain\OrderRepository;
use SEOCart\Order\Domain\OrderStatus;
use SEOCart\Platform\Localization\MoneyFormat;
use SEOCart\Support\Address;
use SEOCart\Support\Error\CodedException;
use SEOCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * The one summary builder of the order messages: one read of the order, then its summary in the reader's locale.
 *
 * Owns one fact: what a message says about its order. read() reads the order's status first, so
 * an order cancelled or failed before its message was sent is not mailed, then the order as it
 * keeps itself, its field values, how it is paid and, for staff, where it ships from. summary()
 * writes it: the number and the date, each line's title, variant label, quantity and total, the
 * totals the order keeps (discount and fees only when not zero), the tax as a row above the
 * total, or under it as the tax a total includes when every line's price was entered with tax,
 * the payment method's name, the addresses, and each field value as the order kept its label and
 * value. Every figure is one the order keeps, written by MoneyFormat: no figure is computed here.
 * For staff the summary adds each line's SKU, the location the order ships from and the
 * customer's email address and phone number.
 *
 * @since 0.2.0
 */
final class OrderSummaries {

	/**
	 * The order service: the status, the order and its location.
	 *
	 * @since 0.2.0
	 *
	 * @var Orders
	 */
	private Orders $orders;

	/**
	 * The order repository: the field values.
	 *
	 * @since 0.2.0
	 *
	 * @var OrderRepository
	 */
	private OrderRepository $repository;

	/**
	 * The store's locations.
	 *
	 * @since 0.2.0
	 *
	 * @var LocationDirectory
	 */
	private LocationDirectory $locations;

	/**
	 * Answers how an order is paid, or null.
	 *
	 * @since 0.2.0
	 *
	 * @var \Closure(int): (\SEOCart\Payment\Application\MethodPresentation|null)
	 */
	private \Closure $method;

	/**
	 * Creates the builder. Reads nothing.
	 *
	 * @since 0.2.0
	 *
	 * @param Orders            $orders     The order service.
	 * @param OrderRepository   $repository The order repository.
	 * @param LocationDirectory $locations  The store's locations.
	 * @param \Closure          $method     Answers how an order is paid, by its id: a MethodPresentation, or null when it has
	 *                                      nothing due or its gateway is no longer registered.
	 *
	 * @phpstan-param \Closure(int): (\SEOCart\Payment\Application\MethodPresentation|null) $method
	 */
	public function __construct( Orders $orders, OrderRepository $repository, LocationDirectory $locations, \Closure $method ) {
		$this->orders     = $orders;
		$this->repository = $repository;
		$this->locations  = $locations;
		$this->method     = $method;
	}

	/**
	 * Reads what an order's message is written from, or says why it has none.
	 *
	 * @since 0.2.0
	 *
	 * @param int  $orderId  The order's internal id.
	 * @param bool $forStaff Whether the message is staff's, which also names the location the order ships from.
	 * @return OrderFacts|string The facts, or Draft::ORDER_MISSING or Draft::ORDER_ENDED.
	 */
	public function read( int $orderId, bool $forStaff ): OrderFacts|string {
		$status = $this->orders->statusOf( $orderId );

		if ( null === $status ) {
			return Draft::ORDER_MISSING;
		}

		if ( in_array( $status['status'], array( OrderStatus::Cancelled, OrderStatus::Failed ), true ) ) {
			return Draft::ORDER_ENDED;
		}

		try {
			$order = $this->orders->findByUuid( $status['uuid'] );
		} catch ( CodedException $gone ) {
			unset( $gone );

			return Draft::ORDER_MISSING;
		}

		$location = null;

		if ( $forStaff ) {
			$locationId = $this->orders->fulfilmentLocationsOf( array( $orderId ) )[ $orderId ] ?? null;
			$location   = null === $locationId ? null : $this->locations->find( $locationId )?->name;
		}

		return new OrderFacts( $order, $this->repository->fieldValuesOf( array( $orderId ) )[ $orderId ] ?? array(), ( $this->method )( $orderId ), $location );
	}

	/**
	 * Writes an order's summary, in the locale the message is written in.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderFacts $facts    The order.
	 * @param string     $locale   The locale, for the money.
	 * @param bool       $forStaff Whether the reader is staff.
	 * @return Summary The summary.
	 */
	public function summary( OrderFacts $facts, string $locale, bool $forStaff ): Summary {
		$order = $facts->order;
		$money = static fn( Money $amount ): string => MoneyFormat::text( $amount, $locale );
		$rows  = array(
			new SummaryRow( __( 'Order number', 'seocart' ), $order->orderNumber ),
			new SummaryRow( __( 'Order date', 'seocart' ), (string) wp_date( (string) get_option( 'date_format' ), $order->placedAt->getTimestamp() ) ),
		);

		if ( null !== $facts->method ) {
			$rows[] = new SummaryRow( __( 'Payment method', 'seocart' ), $facts->method->label );
		}

		if ( $forStaff && null !== $facts->location ) {
			$rows[] = new SummaryRow( __( 'Ships from', 'seocart' ), $facts->location );
		}

		$gross  = self::enteredWithTax( $order->lines );
		$totals = array( new SummaryRow( __( 'Subtotal', 'seocart' ), $money( $order->subtotal ) ) );

		if ( ! $order->discountTotal->isZero() ) {
			$totals[] = new SummaryRow( __( 'Discount', 'seocart' ), $money( $order->discountTotal ) );
		}

		if ( ! $order->feeTotal->isZero() ) {
			$totals[] = new SummaryRow( __( 'Fees', 'seocart' ), $money( $order->feeTotal ) );
		}

		$totals[] = new SummaryRow( __( 'Shipping', 'seocart' ), $money( $order->shippingTotal ) );

		if ( ! $gross ) {
			$totals[] = new SummaryRow( __( 'Tax', 'seocart' ), $money( $order->taxTotal ) );
		}

		$totals[] = new SummaryRow( __( 'Total', 'seocart' ), $money( $order->grandTotal ) );

		return new Summary(
			$rows,
			array_map( static fn( OrderLineView $line ): SummaryLine => self::line( $line, $money( $line->lineTotal ), $forStaff ), $order->lines ),
			$totals,
			$gross ? sprintf(
				/* translators: %s: The tax an order's total includes, such as $1.67. */
				__( 'Includes %s tax', 'seocart' ),
				$money( $order->taxTotal )
			) : null,
			$this->addresses( $facts, $forStaff ),
			self::fields( $facts->fields )
		);
	}

	/**
	 * Tells whether every line's price was entered with tax, so the total is written as including it.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderLineView[] $lines The lines.
	 * @return bool True when there is a line and every one is gross.
	 */
	private static function enteredWithTax( array $lines ): bool {
		foreach ( $lines as $line ) {
			if ( AmountBasis::Gross !== $line->unitAmountBasis ) {
				return false;
			}
		}

		return array() !== $lines;
	}

	/**
	 * Writes one line: its title and variant, for staff its SKU, its quantity and its total.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderLineView $line     The line.
	 * @param string        $total    Its total, written.
	 * @param bool          $forStaff Whether the reader is staff.
	 * @return SummaryLine The line.
	 */
	private static function line( OrderLineView $line, string $total, bool $forStaff ): SummaryLine {
		$item = '' === $line->variantLabel ? $line->title : sprintf(
			/* translators: 1: A product's title. 2: The label of the variant sold, such as Blue / Large. */
			__( '%1$s — %2$s', 'seocart' ),
			$line->title,
			$line->variantLabel
		);

		return new SummaryLine(
			$item,
			$forStaff && '' !== $line->sku ? sprintf(
				/* translators: %s: A product variant's SKU. */
				__( 'SKU %s', 'seocart' ),
				$line->sku
			) : '',
			sprintf(
				/* translators: %s: How many units of a line were sold. */
				__( '× %s', 'seocart' ),
				number_format_i18n( $line->quantity )
			),
			$total
		);
	}

	/**
	 * Writes the order's addresses: the shipping address when it has one, the billing address, and for staff the customer's contact.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderFacts $facts    The order.
	 * @param bool       $forStaff Whether the reader is staff.
	 * @return list<SummaryBlock> The blocks.
	 */
	private function addresses( OrderFacts $facts, bool $forStaff ): array {
		$order  = $facts->order;
		$blocks = array();

		if ( null !== $order->shippingAddress ) {
			$blocks[] = new SummaryBlock( __( 'Shipping address', 'seocart' ), self::addressLines( $order->shippingAddress ) );
		}

		$blocks[] = new SummaryBlock( __( 'Billing address', 'seocart' ), self::addressLines( $order->billingAddress ) );

		if ( $forStaff ) {
			$blocks[] = new SummaryBlock( __( 'Customer', 'seocart' ), array_values( array_filter( array( $order->email, $order->billingAddress->phone() ), static fn( string $line ): bool => '' !== trim( $line ) ) ) );
		}

		return $blocks;
	}

	/**
	 * Writes an address as its lines: the name, the company, the street lines, the city with its region and postcode, the country.
	 *
	 * @since 0.2.0
	 *
	 * @param Address $address The address.
	 * @return list<string> The lines that are not empty.
	 */
	private static function addressLines( Address $address ): array {
		$lines = array(
			trim( $address->firstName() . ' ' . $address->lastName() ),
			$address->company(),
			$address->line1(),
			$address->line2(),
			implode( ' ', array_filter( array( $address->city(), $address->region(), $address->postcode() ), static fn( string $part ): bool => '' !== trim( $part ) ) ),
			$address->country(),
		);

		return array_values( array_filter( $lines, static fn( string $line ): bool => '' !== trim( $line ) ) );
	}

	/**
	 * Writes the field values as the order kept them: each field's label, and a select's option label or the value.
	 *
	 * @since 0.2.0
	 *
	 * @param array<int, array<mixed>> $fields The field values.
	 * @return list<SummaryRow> The rows; a value the order no longer keeps is left out.
	 */
	private static function fields( array $fields ): array {
		$rows = array();

		foreach ( $fields as $field ) {
			$value = $field['value_label'] ?? $field['field_value'] ?? null;

			if ( null !== $value && '' !== (string) $value ) {
				$rows[] = new SummaryRow( (string) $field['label'], (string) $value );
			}
		}

		return $rows;
	}
}
