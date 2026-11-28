<?php
/**
 * Tests that the notification module computes no amount: a message prints the figures its order keeps
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Notification;

use PHPUnit\Framework\TestCase;
use SEOCart\Tests\Unit\Support\MoneyArithmeticScan;
use SEOCart\Tests\Unit\Support\PhpSource;

/**
 * The money-arithmetic scan over src/Notification, with nothing allowed.
 *
 * Planted violation: in OrderSummaries::summary(), write the subtotal as
 * `$money( $order->subtotal->add( $order->shippingTotal ) )`: an arithmetic call.
 *
 * @since 0.2.0
 */
final class NoMoneyArithmeticTest extends TestCase {

	/**
	 * Tests that no file of the module computes an amount.
	 *
	 * @since 0.2.0
	 */
	public function test_the_module_computes_no_amount(): void {
		$found = array();
		$files = PhpSource::files( 'src/Notification' );

		$this->assertContains( 'add', MoneyArithmeticScan::arithmeticMethods(), 'The sniff\'s list was not read, so the scan would prove nothing.' );
		$this->assertArrayHasKey( 'src/Notification/Application/OrderSummaries.php', $files, 'The scan did not read the summary builder, so it would prove nothing.' );

		foreach ( $files as $file => $source ) {
			foreach ( MoneyArithmeticScan::violations( $source ) as $violation ) {
				$found[] = "{$file}:{$violation}";
			}
		}

		$this->assertSame( array(), $found, 'A message prints the figures its order keeps; it computes none.' );
	}
}
