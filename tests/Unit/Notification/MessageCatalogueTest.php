<?php
/**
 * Tests the message catalogue: its two messages, how each is declared and what decides it
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Notification;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use SEOCart\Notification\Application\Composers\OrderReceived;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\MessageDefinition;
use SEOCart\Notification\Domain\Audience;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Order\Domain\Event\OrderPlaced;
use SEOCart\Platform\Kernel\Modules;
use SEOCart\Support\Events\DomainEvent;
use SEOCart\Tests\Fixtures\Notification\FixtureMessage;

/**
 * The catalogue is pure data: two messages of an accepted order, each complete, each decided by its event alone.
 *
 * @since 0.2.0
 */
final class MessageCatalogueTest extends TestCase {

	/**
	 * Sets up Brain Monkey.
	 *
	 * @since 0.2.0
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
	}

	/**
	 * Tears Brain Monkey down.
	 *
	 * @since 0.2.0
	 */
	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * Tests that building the catalogue calls no WordPress function: nothing is translated until a name is asked for.
	 *
	 * @since 0.2.0
	 */
	public function test_the_catalogue_is_built_without_wordpress(): void {
		Functions\expect( '__' )->never();

		$this->assertCount( 2, MessageCatalogue::all() );
		$this->assertCount( 3, FixtureMessage::catalogue() );
	}

	/**
	 * Tests the two messages of an accepted order: their keys, readers, event, names and sentences, as the design reference words them.
	 *
	 * @since 0.2.0
	 */
	public function test_the_catalogue_holds_the_two_messages_of_an_accepted_order(): void {
		Functions\when( '__' )->returnArg();

		$described = array();

		foreach ( MessageCatalogue::all() as $definition ) {
			$described[ $definition->key ] = array( $definition->audience, $definition->event, ( $definition->label )(), ( $definition->description )() );
		}

		$this->assertSame(
			array(
				MessageCatalogue::ORDER_RECEIVED  => array( Audience::Customer, OrderPlaced::class, 'Order received', 'Sent when an order is placed and accepted.' ),
				MessageCatalogue::STAFF_NEW_ORDER => array( Audience::Staff, OrderPlaced::class, 'New order', 'A copy of each new order with the items to pack and the ship-from location. Sent after the order is saved, never for an order that wasn\'t.' ),
			),
			$described
		);
	}

	/**
	 * Tests that every entry is complete: a unique key, a catalogued event, and a composer named in the module.
	 *
	 * @since 0.2.0
	 */
	public function test_every_entry_is_complete_and_its_key_unique(): void {
		$keys = array();

		foreach ( MessageCatalogue::all() as $definition ) {
			$keys[] = $definition->key;

			$this->assertMatchesRegularExpression( MessageDefinition::KEY_PATTERN, $definition->key );
			$this->assertContains( $definition->event, Modules::EVENT_CLASSES, 'A message is decided by a catalogued event.' );
			$this->assertTrue( is_subclass_of( $definition->event, DomainEvent::class ) );
			$this->assertStringStartsWith( 'SEOCart\\Notification\\Application\\Composers\\', $definition->composer );
		}

		$this->assertSame( array_values( array_unique( $keys ) ), $keys, 'Two messages share a key.' );
		$this->assertSame( array( OrderPlaced::class ), MessageCatalogue::events( MessageCatalogue::all() ) );
	}

	/**
	 * Tests that each message of an accepted order is about the order the event names, and needs nothing beside it.
	 *
	 * @since 0.2.0
	 */
	public function test_each_message_is_about_the_order_of_its_event(): void {
		$event = new OrderPlaced( 42, '018f4e2a-7b3c-7d1e-9a2b-000000000042', '1042', 'storefront', 'USD', 2500, 'USD', 2500, null, 'user', null, new \DateTimeImmutable( '2026-11-28 12:00:00', new \DateTimeZone( 'UTC' ) ) );

		foreach ( MessageCatalogue::decidedBy( MessageCatalogue::all(), OrderPlaced::class ) as $definition ) {
			$this->assertEquals( new MessageSubject( 42 ), ( $definition->decides )( $event ), $definition->key );
		}

		$this->assertSame( array( MessageCatalogue::ORDER_RECEIVED, MessageCatalogue::STAFF_NEW_ORDER ), array_map( static fn( MessageDefinition $definition ): string => $definition->key, MessageCatalogue::decidedBy( MessageCatalogue::all(), OrderPlaced::class ) ) );
		$this->assertSame( MessageCatalogue::STAFF_NEW_ORDER, MessageCatalogue::find( MessageCatalogue::all(), MessageCatalogue::STAFF_NEW_ORDER )?->key );
		$this->assertNull( MessageCatalogue::find( MessageCatalogue::all(), FixtureMessage::KEY ) );
	}

	/**
	 * Tests that a key that is not lowercase snake_case, or too long for its switch, is refused.
	 *
	 * @since 0.2.0
	 */
	public function test_a_key_out_of_shape_is_refused(): void {
		foreach ( array( 'Order', 'order-received', str_repeat( 'a', MessageDefinition::KEY_MAX_LENGTH + 1 ) ) as $key ) {
			try {
				new MessageDefinition( $key, Audience::Staff, OrderPlaced::class, static fn(): ?MessageSubject => null, static fn(): string => '', static fn(): string => '', OrderReceived::class );
				$this->fail( 'The key ' . $key . ' was accepted.' );
			} catch ( \InvalidArgumentException $refused ) {
				$this->assertStringContainsString( 'snake_case', $refused->getMessage() );
			}
		}
	}
}
