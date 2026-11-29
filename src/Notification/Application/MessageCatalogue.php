<?php
/**
 * MessageCatalogue: every message the store sends
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Application;

use SEOCart\Notification\Application\Composers\OrderReceived;
use SEOCart\Notification\Application\Composers\StaffNewOrder;
use SEOCart\Notification\Domain\Audience;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Order\Domain\Event\OrderPlaced;
use SEOCart\Support\Events\DomainEvent;

defined( 'ABSPATH' ) || exit;

/**
 * The one list of the store's messages.
 *
 * Owns one fact: which messages exist. Each is declared once, here, as a MessageDefinition, and
 * everything else is read from the list: the events the listener hears (a test holds the
 * listener's entry in the kernel equal to the events named here), each message's switch among the
 * notification settings, the composer a send runs, the reference page of the messages, and the
 * key each row records. A message more is one entry here and one composer, and nothing else.
 *
 * Building the list calls no WordPress function: each name and sentence is translated when it
 * is asked for.
 *
 * @since 0.2.0
 */
final class MessageCatalogue {

	/**
	 * The key of the customer's confirmation of an accepted order.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ORDER_RECEIVED = 'order_received';

	/**
	 * The key of the staff's copy of each new order.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const STAFF_NEW_ORDER = 'staff_new_order';

	/**
	 * Returns the store's messages.
	 *
	 * @since 0.2.0
	 *
	 * @return list<MessageDefinition> The messages, in the order the reference page lists them.
	 */
	public static function all(): array {
		return array(
			new MessageDefinition(
				key: self::ORDER_RECEIVED,
				audience: Audience::Customer,
				event: OrderPlaced::class,
				decides: static fn( DomainEvent $event ): ?MessageSubject => $event instanceof OrderPlaced ? new MessageSubject( $event->orderId ) : null,
				label: static fn(): string => __( 'Order received', 'seocart' ),
				description: static fn(): string => __( 'Sent when an order is placed and accepted.', 'seocart' ),
				composer: OrderReceived::class
			),
			new MessageDefinition(
				key: self::STAFF_NEW_ORDER,
				audience: Audience::Staff,
				event: OrderPlaced::class,
				decides: static fn( DomainEvent $event ): ?MessageSubject => $event instanceof OrderPlaced ? new MessageSubject( $event->orderId ) : null,
				label: static fn(): string => __( 'New order', 'seocart' ),
				description: static fn(): string => __( 'A copy of each new order with the items to pack and the ship-from location. Sent after the order is saved, never for an order that wasn\'t.', 'seocart' ),
				composer: StaffNewOrder::class
			),
		);
	}

	/**
	 * Returns the messages decided by one event class, from a catalogue.
	 *
	 * @since 0.2.0
	 *
	 * @param MessageDefinition[] $catalogue The catalogue.
	 * @param string              $event     The event class.
	 * @return list<MessageDefinition> The messages, in catalogue order.
	 *
	 * @phpstan-param list<MessageDefinition> $catalogue
	 */
	public static function decidedBy( array $catalogue, string $event ): array {
		return array_values( array_filter( $catalogue, static fn( MessageDefinition $definition ): bool => $definition->event === $event ) );
	}

	/**
	 * Returns one message of a catalogue by its key.
	 *
	 * @since 0.2.0
	 *
	 * @param MessageDefinition[] $catalogue The catalogue.
	 * @param string              $key       The message key.
	 * @return MessageDefinition|null The message, or null when the catalogue has none of that key.
	 *
	 * @phpstan-param list<MessageDefinition> $catalogue
	 */
	public static function find( array $catalogue, string $key ): ?MessageDefinition {
		foreach ( $catalogue as $definition ) {
			if ( $definition->key === $key ) {
				return $definition;
			}
		}

		return null;
	}

	/**
	 * Returns the event classes a catalogue's messages are decided by, each once.
	 *
	 * @since 0.2.0
	 *
	 * @param MessageDefinition[] $catalogue The catalogue.
	 * @return list<string> The event classes, in the order they first appear.
	 *
	 * @phpstan-param list<MessageDefinition> $catalogue
	 * @phpstan-return list<class-string<\SEOCart\Support\Events\DomainEvent>>
	 */
	public static function events( array $catalogue ): array {
		return array_values( array_unique( array_map( static fn( MessageDefinition $definition ): string => $definition->event, $catalogue ) ) );
	}
}
