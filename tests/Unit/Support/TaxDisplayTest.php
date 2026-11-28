<?php
/**
 * Tests which of an amount's two figures each display mode shows
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use SEOCart\Support\Currency;
use SEOCart\Support\Money;
use SEOCart\Support\TaxDisplay;

/**
 * With tax a mode shows the gross, without it the net; the words are the ones an order records.
 *
 * @since 0.2.0
 */
final class TaxDisplayTest extends TestCase {

	/**
	 * Tests that each mode shows its figure, the one handed in, and that the two words are `incl` and `excl`.
	 *
	 * @since 0.2.0
	 */
	public function test_each_mode_shows_its_figure(): void {
		$net   = Money::of( 1999, Currency::of( 'GBP' ) );
		$gross = Money::of( 2399, Currency::of( 'GBP' ) );

		$this->assertSame( $gross, TaxDisplay::Incl->of( $net, $gross ) );
		$this->assertSame( $net, TaxDisplay::Excl->of( $net, $gross ) );
		$this->assertSame( array( 'incl', 'excl' ), array_column( TaxDisplay::cases(), 'value' ) );
	}
}
