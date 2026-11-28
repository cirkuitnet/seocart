<?php
/**
 * OrderDisplay: the rows an order is shown with, read from what it keeps
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Order\Domain;

use SEOCart\Support\DisplayTotals;
use SEOCart\Support\Money;
use SEOCart\Support\TaxDisplay;

defined( 'ABSPATH' ) || exit;

/**
 * Builds an order's rows, and each of its lines' figure among them, from the figures the order keeps.
 *
 * Owns one fact: which of an order's kept figures it is shown with. Every surface that shows an
 * order, a mail as much as a page, prints what this answers (OrderView::$display and
 * OrderLineView::$display) and decides nothing. The calculation added every figure up before the
 * order kept it, and DisplayTotals says which of a figure's two a mode shows; nothing here adds a
 * figure or picks one.
 *
 * @since 0.2.0
 */
final class OrderDisplay {

	/**
	 * Cannot be called: the class is a static function.
	 *
	 * @since 0.2.0
	 */
	private function __construct() {}

	/**
	 * Returns an order's rows, and each of its lines' figure among them, on the basis the order recorded.
	 *
	 * An order placed since the figures with tax were kept recorded the mode it was shown in, and
	 * keeps each row and each line before its discounts both without tax and with it: it is shown
	 * in its mode, DisplayTotals keeping the figure the mode shows of each, so its lines add up to
	 * its subtotal row and its rows to its total.
	 *
	 * An order with no recorded mode, or with one of those figures missing, was placed before they
	 * were kept. It is shown without tax, from the net totals and the tax every order keeps, which
	 * add up to its total for every order ever written; and each of its lines at the net it keeps
	 * after its discounts, the one figure such a line keeps, so its lines add up to its subtotal
	 * less the lines' discounts and are not held to the subtotal. Every figure shown is one the
	 * order keeps: nothing is worked out again, and nothing reads zero.
	 *
	 * @since 0.2.0
	 *
	 * @throws \InvalidArgumentException When the kept rows do not add up to the total, or the kept lines to the subtotal, as DisplayTotals refuses them.
	 *
	 * @param string|null $recorded The mode the order recorded, `incl` or `excl`; null when it recorded none.
	 * @param array       $rows     The subtotal, discount, shipping and fee rows, by name, each as its figure without tax
	 *                              and its figure with tax, the latter null when the order keeps none.
	 * @param Money       $tax      The tax.
	 * @param Money       $total    The grand total.
	 * @param array       $lines    Each line, in order, as its figures before its discounts without tax and with tax,
	 *                              each null when the order keeps none, and its net after its discounts.
	 * @return array{totals: DisplayTotals, lines: list<Money>} The rows, and each line's figure among them, in order.
	 *
	 * @phpstan-param array{subtotal: array{Money, Money|null}, discount: array{Money, Money|null}, shipping: array{Money, Money|null}, fees: array{Money, Money|null}} $rows
	 * @phpstan-param list<array{Money|null, Money|null, Money}> $lines
	 */
	public static function of( ?string $recorded, array $rows, Money $tax, Money $total, array $lines ): array {
		$mode = TaxDisplay::tryFrom( (string) $recorded );

		if ( null === $mode || ! self::keepsEveryFigure( $rows, $lines ) ) {
			// Placed before the figures with tax were kept: without tax, each net standing for the figure with tax, which this mode never shows.
			$net = array_map( static fn( array $row ): array => array( $row[0], $row[0] ), $rows );

			return array(
				'totals' => DisplayTotals::of( TaxDisplay::Excl, $net['subtotal'], $net['discount'], $net['shipping'], $net['fees'], $tax, $total, null ),
				'lines'  => array_map( static fn( array $line ): Money => $line[2], $lines ),
			);
		}

		$display = DisplayTotals::of( $mode, $rows['subtotal'], $rows['discount'], $rows['shipping'], $rows['fees'], $tax, $total, array_map( static fn( array $line ): array => array( $line[0], $line[1] ), $lines ) );

		return array(
			'totals' => $display,
			'lines'  => $display->lines,
		);
	}

	/**
	 * Tells whether the order keeps every figure with tax of its rows, and both figures of every line before its discounts.
	 *
	 * @since 0.2.0
	 *
	 * @param array $rows  The rows, as of() takes them.
	 * @param array $lines The lines, as of() takes them.
	 * @return bool True when none is missing.
	 *
	 * @phpstan-param array<string, array{Money, Money|null}> $rows
	 * @phpstan-param list<array{Money|null, Money|null, Money}> $lines
	 */
	private static function keepsEveryFigure( array $rows, array $lines ): bool {
		foreach ( $rows as $row ) {
			if ( null === $row[1] ) {
				return false;
			}
		}

		foreach ( $lines as $line ) {
			if ( null === $line[0] || null === $line[1] ) {
				return false;
			}
		}

		return true;
	}
}
