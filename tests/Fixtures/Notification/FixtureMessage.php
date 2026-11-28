<?php
/**
 * FixtureMessage: a third message a test adds to the catalogue
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Fixtures\Notification;

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\MessageDefinition;
use SEOCart\Notification\Domain\Audience;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Order\Domain\Event\OrderPlaced;
use SEOCart\Support\Events\DomainEvent;

/**
 * One more message, declared the way the catalogue declares its own, with a composer of its own.
 *
 * Owns one fact: what the one-declaration tests add. A catalogue with this entry beside the
 * production ones must decide, switch, compose, send and document it with no other change.
 *
 * @since 0.2.0
 */
final class FixtureMessage {

	/**
	 * The fixture message's key.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const KEY = 'fixture_packing_slip';

	/**
	 * The reference id the fixture's decision answers beside the order.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	public const REFERENCE_ID = 7;

	/**
	 * Returns the fixture message.
	 *
	 * @since 0.2.0
	 *
	 * @return MessageDefinition The message.
	 */
	public static function definition(): MessageDefinition {
		return new MessageDefinition(
			key: self::KEY,
			audience: Audience::Staff,
			event: OrderPlaced::class,
			decides: static fn( DomainEvent $event ): ?MessageSubject => $event instanceof OrderPlaced ? new MessageSubject( $event->orderId, self::REFERENCE_ID ) : null,
			label: static fn(): string => 'Packing slip',
			description: static fn(): string => 'A third message a test adds, to prove that a message is one catalogue entry and one composer.',
			composer: FixtureComposer::class
		);
	}

	/**
	 * Returns the production catalogue with the fixture message after its entries.
	 *
	 * @since 0.2.0
	 *
	 * @return list<MessageDefinition> The catalogue.
	 */
	public static function catalogue(): array {
		return array_merge( MessageCatalogue::all(), array( self::definition() ) );
	}
}
