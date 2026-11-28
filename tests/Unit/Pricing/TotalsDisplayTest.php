<?php
/**
 * Tests the display mode a calculation takes from how its prices were entered, and the rows it shows
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Pricing;

use PHPUnit\Framework\TestCase;
use SEOCart\Pricing\Domain\AmountBasis;
use SEOCart\Pricing\Domain\InputLine;
use SEOCart\Pricing\Domain\Totals\Totals;
use SEOCart\Support\TaxDisplay;
use SEOCart\Tests\Support\Pricing\Inputs;

/**
 * A calculation is shown with tax when it has a line and every line's price was entered with tax, and without tax otherwise; its rows are the summary's on that basis.
 *
 * Planted violations, each shown red and removed:
 * - in Totals::__construct(), show `mixed` with tax (`AmountBasis::Net->value !== $this->priceEntryMode()`):
 *   the mixed case reads `incl`;
 * - in Totals::priceEntryMode(), answer `gross` when there is no line: the empty case reads `incl`.
 *
 * @since 0.2.0
 */
final class TotalsDisplayTest extends TestCase {

	/**
	 * Tests the entry and the mode of each shape of calculation.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider data_entries
	 *
	 * @param AmountBasis[] $bases The bases the lines' prices were entered in.
	 * @param string        $entry The entry the calculation derives.
	 * @param TaxDisplay    $mode  The mode it shows its rows in.
	 *
	 * @phpstan-param list<AmountBasis> $bases
	 */
	public function test_the_mode_follows_how_every_price_was_entered( array $bases, string $entry, TaxDisplay $mode ): void {
		$totals = self::totals( $bases );

		$this->assertSame( $entry, $totals->priceEntryMode() );
		$this->assertSame( $mode, $totals->taxDisplay );
		$this->assertSame( $mode, $totals->display->mode );
	}

	/**
	 * Provides the shapes: all gross, all net, mixed, no line.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{list<AmountBasis>, string, TaxDisplay}> The bases, the entry and the mode.
	 */
	public static function data_entries(): array {
		return array(
			'all gross' => array( array( AmountBasis::Gross, AmountBasis::Gross ), 'gross', TaxDisplay::Incl ),
			'all net'   => array( array( AmountBasis::Net, AmountBasis::Net ), 'net', TaxDisplay::Excl ),
			'mixed'     => array( array( AmountBasis::Net, AmountBasis::Gross ), Totals::MIXED_ENTRY, TaxDisplay::Excl ),
			'no line'   => array( array(), Totals::MIXED_ENTRY, TaxDisplay::Excl ),
		);
	}

	/**
	 * Tests that the rows are the summary's figures on the mode's basis: its gross rows with tax, its net rows and a row of tax without.
	 *
	 * @since 0.2.0
	 */
	public function test_the_rows_are_the_summarys_on_the_modes_basis(): void {
		$gross   = self::totals( array( AmountBasis::Gross, AmountBasis::Gross ) );
		$net     = self::totals( array( AmountBasis::Net, AmountBasis::Net ) );
		$summary = $gross->summary;

		$this->assertSame(
			array( 'incl', $summary->subtotalGross->minorUnits(), $summary->discountTotalGross->minorUnits(), $summary->shippingTotalGross->minorUnits(), $summary->feeTotalGross->minorUnits(), $summary->tax->minorUnits(), $summary->grand->minorUnits() ),
			array_values( $gross->display->toArray() )
		);
		$this->assertNotSame( $summary->shippingTotal->minorUnits(), $gross->display->shipping->minorUnits(), 'The shipping shown with tax is its gross.' );

		$summary = $net->summary;

		$this->assertSame(
			array( 'excl', $summary->subtotal->minorUnits(), $summary->discountTotal->minorUnits(), $summary->shippingTotal->minorUnits(), $summary->feeTotal->minorUnits(), $summary->tax->minorUnits(), $summary->grand->minorUnits() ),
			array_values( $net->display->toArray() )
		);
	}

	/**
	 * Calculates a line at 10.00 for each basis given, two units each, shipped at a flat 5.00 net and taxed at 8.25 %.
	 *
	 * @since 0.2.0
	 *
	 * @param AmountBasis[] $bases The lines' bases, in order.
	 * @return Totals The totals.
	 *
	 * @phpstan-param list<AmountBasis> $bases
	 */
	private static function totals( array $bases ): Totals {
		$lines = array_map( static fn( int $index, AmountBasis $basis ): InputLine => Inputs::line( 'line-' . $index, '10.00', 2, $basis, variantId: $index + 1 ), array_keys( $bases ), $bases );

		return Inputs::calculate( Inputs::input( $lines, shippingMethodKey: 'flat' ), array( Inputs::shippingRate( 'flat', '5.00' ) ) );
	}
}
