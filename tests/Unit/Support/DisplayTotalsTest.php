<?php
/**
 * Tests the rows a total is shown with: each mode's sum, and rows that do not add up refused
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;
use SEOCart\Support\CurrencyMismatchException;
use SEOCart\Support\Currency;
use SEOCart\Support\DisplayTotals;
use SEOCart\Support\Money;
use SEOCart\Support\TaxDisplay;

/**
 * DisplayTotals shows each row on its mode's basis, and cannot be built from rows that do not add up to the total.
 *
 * The figures are an order of two lines at 20 % tax with 10 % off and shipping, as the
 * calculation keeps them in cents: subtotal 6203 net and 7444 gross, discount -621 and -745,
 * shipping 499 and 599, no fees, tax 1217, total 7298. Without tax the four rows and the tax are
 * the total; with tax the four rows are.
 *
 * Planted violation, shown red and removed: in DisplayTotals::__construct(), drop the check of
 * the sum. Every refusal case then builds.
 *
 * @since 0.2.0
 */
final class DisplayTotalsTest extends TestCase {

	/**
	 * Tests that each mode shows each row on its basis, the tax and the total as they are.
	 *
	 * @since 0.2.0
	 */
	public function test_each_mode_shows_its_basis_and_its_rows_add_up(): void {
		$this->assertSame(
			array(
				'tax_display'    => 'excl',
				'subtotal_minor' => 6203,
				'discount_minor' => -621,
				'shipping_minor' => 499,
				'fee_minor'      => 0,
				'tax_minor'      => 1217,
				'total_minor'    => 7298,
			),
			self::rows( TaxDisplay::Excl )->toArray()
		);
		$this->assertSame(
			array(
				'tax_display'    => 'incl',
				'subtotal_minor' => 7444,
				'discount_minor' => -745,
				'shipping_minor' => 599,
				'fee_minor'      => 0,
				'tax_minor'      => 1217,
				'total_minor'    => 7298,
			),
			self::rows( TaxDisplay::Incl )->toArray()
		);

		$incl = self::rows( TaxDisplay::Incl );

		$this->assertSame( TaxDisplay::Incl, $incl->mode );
		$this->assertTrue( $incl->subtotal->add( $incl->discount )->add( $incl->shipping )->add( $incl->fees )->equals( $incl->total ), 'With tax, the four rows are the total.' );
	}

	/**
	 * Tests that one minor unit off on any row the mode shows, or on the tax shown as a row, is refused, in each mode.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider data_rows_one_minor_unit_off
	 *
	 * @param TaxDisplay $mode The mode.
	 * @param string     $row  The figure one minor unit off.
	 */
	public function test_a_row_one_minor_unit_off_is_refused( TaxDisplay $mode, string $row ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessageMatches( '/must add up to it/' );

		self::rows( $mode, array( $row => 1 ) );
	}

	/**
	 * Provides each figure a mode reads, one minor unit off.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{TaxDisplay, string}> The mode and the figure.
	 */
	public static function data_rows_one_minor_unit_off(): array {
		$cases = array();

		foreach ( array( 'subtotal', 'discount', 'shipping', 'fees' ) as $row ) {
			$cases[ "excl {$row}" ] = array( TaxDisplay::Excl, "{$row}_net" );
			$cases[ "incl {$row}" ] = array( TaxDisplay::Incl, "{$row}_gross" );
		}

		$cases['excl tax']   = array( TaxDisplay::Excl, 'tax' );
		$cases['excl total'] = array( TaxDisplay::Excl, 'total' );
		$cases['incl total'] = array( TaxDisplay::Incl, 'total' );

		return $cases;
	}

	/**
	 * Tests that the figure a mode does not show may be anything: only the rows shown must add up.
	 *
	 * @since 0.2.0
	 */
	public function test_the_figure_a_mode_does_not_show_is_not_read(): void {
		$this->assertSame( 6203, self::rows( TaxDisplay::Excl, array( 'subtotal_gross' => 1 ) )->subtotal->minorUnits() );
		$this->assertSame( 7444, self::rows( TaxDisplay::Incl, array( 'subtotal_net' => 1 ) )->subtotal->minorUnits() );
	}

	/**
	 * Tests that figures in two currencies are refused, though they would add up.
	 *
	 * @since 0.2.0
	 */
	public function test_figures_in_two_currencies_are_refused(): void {
		$eur = Currency::of( 'EUR' );
		$usd = Currency::of( 'USD' );

		$this->expectException( CurrencyMismatchException::class );

		DisplayTotals::of(
			TaxDisplay::Incl,
			array( Money::of( 100, $eur ), Money::of( 120, $eur ) ),
			array( Money::zero( $eur ), Money::zero( $eur ) ),
			array( Money::zero( $usd ), Money::zero( $usd ) ),
			array( Money::zero( $eur ), Money::zero( $eur ) ),
			Money::of( 20, $eur ),
			Money::of( 120, $eur )
		);
	}

	/**
	 * Builds the rows of the probe's net-priced order, a figure changed by a number of minor units.
	 *
	 * @since 0.2.0
	 *
	 * @param TaxDisplay         $mode  The mode.
	 * @param array<string, int> $nudge The minor units added to a figure, by name such as `subtotal_net`, `tax` or `total`.
	 * @return DisplayTotals The rows.
	 */
	private static function rows( TaxDisplay $mode, array $nudge = array() ): DisplayTotals {
		$eur     = Currency::of( 'EUR' );
		$figures = array(
			'subtotal_net'   => 6203,
			'subtotal_gross' => 7444,
			'discount_net'   => -621,
			'discount_gross' => -745,
			'shipping_net'   => 499,
			'shipping_gross' => 599,
			'fees_net'       => 0,
			'fees_gross'     => 0,
			'tax'            => 1217,
			'total'          => 7298,
		);
		$money   = static fn( string $name ): Money => Money::of( $figures[ $name ] + ( $nudge[ $name ] ?? 0 ), $eur );

		return DisplayTotals::of(
			$mode,
			array( $money( 'subtotal_net' ), $money( 'subtotal_gross' ) ),
			array( $money( 'discount_net' ), $money( 'discount_gross' ) ),
			array( $money( 'shipping_net' ), $money( 'shipping_gross' ) ),
			array( $money( 'fees_net' ), $money( 'fees_gross' ) ),
			$money( 'tax' ),
			$money( 'total' )
		);
	}
}
