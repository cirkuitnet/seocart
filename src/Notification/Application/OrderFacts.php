<?php
/**
 * OrderFacts: what an order's messages are written from, as read when they are sent
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Order\Domain\OrderView;
use SEOCart\Payment\Application\MethodPresentation;

defined( 'ABSPATH' ) || exit;

/**
 * The order as it keeps itself, its field values, how it is paid and where it ships from.
 *
 * Owns one fact: what one read of an order gives its messages. Everything is the order's own
 * snapshot: no product, customer or method is read as it is today, but the method's name and
 * instructions, which the store keeps for each method.
 *
 * @since 0.2.0
 */
final readonly class OrderFacts {

	/**
	 * Records the facts.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderView                $order    The order.
	 * @param array<int, array<mixed>> $fields   Its field values, as the order keeps them.
	 * @param MethodPresentation|null  $method   How it is paid, or null for an order with nothing due or a method no longer registered.
	 * @param string|null              $location The name of the location it ships from, or null when none is recorded or it was not read.
	 *
	 * @phpstan-param list<array{key: string, source: string, section: string, type: string, label: string, field_value: string|null, value_label: string|null, locale: string}> $fields
	 */
	public function __construct(
		public OrderView $order,
		public array $fields,
		public ?MethodPresentation $method,
		public ?string $location
	) {
	}
}
