<?php
/**
 * Tests the payment module's read of the gateway an order is paid through, as an order's messages use it
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Payment;

use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Notification\Application\OrderFacts;
use SEOCart\Notification\Application\OrderSummaries;
use SEOCart\Payment\Domain\PaymentRepository;
use SEOCart\Payment\Infrastructure\PaymentTables;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

/**
 * PaymentRepository::gatewayOf() answers an order's first intent's gateway, and the kernel's closure turns it into what a shopper is shown of the method, or nothing.
 *
 * @since 0.2.0
 */
final class OrderGatewayReadTest extends NotificationTestCase {

	/**
	 * Tests that an order paid through a provider's gateway names it, and its method as shoppers are shown it, with no instructions.
	 *
	 * @since 0.2.0
	 */
	public function test_a_providers_method_is_named_by_its_label(): void {
		$order = $this->placeCartA();
		$facts = $this->kernel->get( OrderSummaries::class )->read( $order['id'], false );

		$this->assertSame( $this->kernel->get( PaymentGateway::class )->describe()->id, $this->kernel->get( PaymentRepository::class )->gatewayOf( $order['id'] ) );
		$this->assertInstanceOf( OrderFacts::class, $facts );
		$this->assertNotNull( $facts->method );
		$this->assertSame( $this->kernel->get( PaymentGateway::class )->describe()->label(), $facts->method->label );
		$this->assertSame( '', $facts->method->instructions );
	}

	/**
	 * Tests that an order with no intent, and an order whose gateway is no longer registered, have no method.
	 *
	 * @since 0.2.0
	 */
	public function test_no_intent_and_a_retired_gateway_answer_no_method(): void {
		$order   = $this->placeCartA();
		$intents = $this->db->table( PaymentTables::INTENTS );

		$this->db->execute( "UPDATE %i SET gateway_id = 'retired' WHERE order_id = %d", $intents, $order['id'] );

		$this->assertSame( 'retired', $this->kernel->get( PaymentRepository::class )->gatewayOf( $order['id'] ) );
		$this->assertNull( self::methodOf( $this->kernel->get( OrderSummaries::class )->read( $order['id'], false ) ), 'A gateway no longer registered names no method.' );

		$this->db->execute( 'DELETE FROM %i WHERE order_id = %d', $intents, $order['id'] );

		$this->assertNull( $this->kernel->get( PaymentRepository::class )->gatewayOf( $order['id'] ) );
		$this->assertNull( self::methodOf( $this->kernel->get( OrderSummaries::class )->read( $order['id'], false ) ), 'An order with no intent names no method.' );
	}

	/**
	 * Returns the method of what a read answered.
	 *
	 * @since 0.2.0
	 *
	 * @param OrderFacts|string $facts What the read answered.
	 * @return \SEOCart\Payment\Application\MethodPresentation|null The method.
	 */
	private static function methodOf( OrderFacts|string $facts ): ?\SEOCart\Payment\Application\MethodPresentation {
		return $facts instanceof OrderFacts ? $facts->method : null;
	}
}
