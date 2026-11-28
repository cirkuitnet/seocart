<?php
/**
 * Tests the two display modes and the words they are recorded as
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use SEOCart\Support\TaxDisplay;

/**
 * The modes are `incl` and `excl`, the words an order records in `tax_display_mode_snapshot`, which reading them back gives the same modes.
 *
 * @since 0.2.0
 */
final class TaxDisplayTest extends TestCase {

	/**
	 * Tests that the two words are `incl` and `excl`, and that a recorded word reads back as its mode.
	 *
	 * @since 0.2.0
	 */
	public function test_the_modes_are_recorded_as_two_words(): void {
		$this->assertSame( array( 'incl', 'excl' ), array_column( TaxDisplay::cases(), 'value' ) );
		$this->assertSame( TaxDisplay::Incl, TaxDisplay::tryFrom( 'incl' ) );
		$this->assertSame( TaxDisplay::Excl, TaxDisplay::tryFrom( 'excl' ) );
	}
}
