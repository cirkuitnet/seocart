<?php
/**
 * Tests the rows and lines a total is shown with: each mode's figures and sums, and figures that do not add up refused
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
 * DisplayTotals shows each row and each line on its mode's basis, and cannot be built from rows that do not add up to the total or lines that do not add up to the subtotal.
 *
 * The figures are an order of two lines at 20 % tax with 10 % off and shipping, as the
 * calculation keeps them in cents: lines 3998 and 2205 net, 4798 and 2646 gross; subtotal 6203
 * net and 7444 gross, discount -621 and -745, shipping 499 and 599, no fees, tax 1217, total
 * 7298. Without tax the four rows and the tax are the total; with tax the four rows are; the
 * lines are the subtotal either way.
 *
 * Planted violations, each shown red and removed:
 * - in DisplayTotals::__construct(), drop the check of the rows' sum: every row's refusal case
 *   then builds;
 * - in DisplayTotals::__construct(), drop the check of the lines' sum: every line's refusal case
 *   then builds.
 *
 * @since 0.2.0
 */
final class DisplayTotalsTest extends TestCase {

	/**
	 * Tests that each mode shows each row and each line on its basis, the tax and the total as they are.
	 *
	 * @since 0.2.0
	 */
	public function test_each_mode_shows_its_basis_and_its_figures_add_up(): void {
		$excl = self::rows( TaxDisplay::Excl );
		$incl = self::rows( TaxDisplay::Incl );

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
			$excl->toArray()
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
			$incl->toArray()
		);
		$this->assertSame( array( 3998, 2205 ), self::minor( $excl->lines ) );
		$this->assertSame( array( 4798, 2646 ), self::minor( $incl->lines ) );
		$this->assertSame( TaxDisplay::Incl, $incl->mode );
		$this->assertTrue( $incl->subtotal->add( $incl->discount )->add( $incl->shipping )->add( $incl->fees )->equals( $incl->total ), 'With tax, the four rows are the total.' );
	}

	/**
	 * Tests that one minor unit off on any figure a mode shows, the tax shown as a row and each line included, is refused, in each mode.
	 *
	 * @since 0.2.0
	 *
	 * @dataProvider data_figures_one_minor_unit_off
	 *
	 * @param TaxDisplay $mode   The mode.
	 * @param string     $figure The figure one minor unit off.
	 * @param string     $sum    What the refusal names: the rows or the lines.
	 */
	public function test_a_figure_one_minor_unit_off_is_refused( TaxDisplay $mode, string $figure, string $sum ): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessageMatches( '/^The ' . $sum . ' shown .* must add up to it/' );

		self::rows( $mode, array( $figure => 1 ) );
	}

	/**
	 * Provides each figure a mode reads, one minor unit off, and which sum refuses it.
	 *
	 * The subtotal is in both sums; it is refused as the rows' first.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array{TaxDisplay, string, string}> The mode, the figure and the sum.
	 */
	public static function data_figures_one_minor_unit_off(): array {
		$cases = array();

		foreach ( array( 'subtotal', 'discount', 'shipping', 'fees' ) as $row ) {
			$cases[ "excl {$row}" ] = array( TaxDisplay::Excl, "{$row}_net", 'rows' );
			$cases[ "incl {$row}" ] = array( TaxDisplay::Incl, "{$row}_gross", 'rows' );
		}

		$cases['excl tax']         = array( TaxDisplay::Excl, 'tax', 'rows' );
		$cases['excl total']       = array( TaxDisplay::Excl, 'total', 'rows' );
		$cases['incl total']       = array( TaxDisplay::Incl, 'total', 'rows' );
		$cases['excl first line']  = array( TaxDisplay::Excl, 'line_a_net', 'lines' );
		$cases['incl first line']  = array( TaxDisplay::Incl, 'line_a_gross', 'lines' );
		$cases['excl second line'] = array( TaxDisplay::Excl, 'line_b_net', 'lines' );
		$cases['incl second line'] = array( TaxDisplay::Incl, 'line_b_gross', 'lines' );

		return $cases;
	}

	/**
	 * Tests that the figure a mode does not show may be anything: only the figures shown must add up.
	 *
	 * @since 0.2.0
	 */
	public function test_the_figure_a_mode_does_not_show_is_not_read(): void {
		$this->assertSame( 6203, self::rows( TaxDisplay::Excl, array( 'subtotal_gross' => 1 ) )->subtotal->minorUnits() );
		$this->assertSame( 7444, self::rows( TaxDisplay::Incl, array( 'subtotal_net' => 1 ) )->subtotal->minorUnits() );
		$this->assertSame( array( 3998, 2205 ), self::minor( self::rows( TaxDisplay::Excl, array( 'line_a_gross' => 1 ) )->lines ) );
	}

	/**
	 * Tests that no line is checked when none is kept, as for an order placed before its lines' figures before discounts were kept, while an empty list of lines is held to a zero subtotal.
	 *
	 * @since 0.2.0
	 */
	public function test_lines_are_checked_whenever_given(): void {
		$this->assertSame( array(), self::rows( TaxDisplay::Excl, array(), null )->lines );

		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessageMatches( '/^The lines shown without tax come to 0(\.00)?, but the subtotal is 62\.03/' );

		self::rows( TaxDisplay::Excl, array(), array() );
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
			Money::of( 120, $eur ),
			array( array( Money::of( 100, $eur ), Money::of( 120, $eur ) ) )
		);
	}

	/**
	 * Builds the rows and lines of the probe's net-priced order, a figure changed by a number of minor units.
	 *
	 * @since 0.2.0
	 *
	 * @param TaxDisplay         $mode  The mode.
	 * @param array<string, int> $nudge The minor units added to a figure, by name such as `subtotal_net`, `line_a_gross`, `tax` or `total`.
	 * @param string[]|null      $lines Optional. The lines to hand over, by name; null for none kept. Default both.
	 * @return DisplayTotals The rows and lines.
	 *
	 * @phpstan-param list<string>|null $lines
	 */
	private static function rows( TaxDisplay $mode, array $nudge = array(), ?array $lines = array( 'line_a', 'line_b' ) ): DisplayTotals {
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
			'line_a_net'     => 3998,
			'line_a_gross'   => 4798,
			'line_b_net'     => 2205,
			'line_b_gross'   => 2646,
		);
		$money   = static fn( string $name ): Money => Money::of( $figures[ $name ] + ( $nudge[ $name ] ?? 0 ), $eur );

		return DisplayTotals::of(
			$mode,
			array( $money( 'subtotal_net' ), $money( 'subtotal_gross' ) ),
			array( $money( 'discount_net' ), $money( 'discount_gross' ) ),
			array( $money( 'shipping_net' ), $money( 'shipping_gross' ) ),
			array( $money( 'fees_net' ), $money( 'fees_gross' ) ),
			$money( 'tax' ),
			$money( 'total' ),
			null === $lines ? null : array_map( static fn( string $line ): array => array( $money( $line . '_net' ), $money( $line . '_gross' ) ), $lines )
		);
	}

	/**
	 * Returns amounts in minor units.
	 *
	 * @since 0.2.0
	 *
	 * @param Money[] $amounts The amounts.
	 * @return list<int> Their minor units.
	 *
	 * @phpstan-param list<Money> $amounts
	 */
	private static function minor( array $amounts ): array {
		return array_map( static fn( Money $amount ): int => $amount->minorUnits(), $amounts );
	}
}
