<?php
/**
 * DisplayTotals: the rows and lines a cart or an order is shown with, which cannot exist unless they add up
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Support;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- These exceptions report a caller's programming error to the developer; they are never HTML.

/**
 * The rows of a total on one basis, subtotal, discount, shipping, fees, tax and total, and each line's figure among them.
 *
 * This class owns one fact: what a surface prints adds up, to the minor unit. Shown without tax,
 * the subtotal, the discount (signed, zero or less), the shipping, the fees and the tax are the
 * total; shown with tax, the first four are the total, which includes the tax. The lines, each
 * before its discounts, add up to the subtotal. The constructor refuses rows or lines that do not,
 * and figures in more than one currency, as TaxedMoney refuses a triple that does not add up; so
 * figures that would not add up never reach a surface.
 *
 * It is also the one place that says which of a row's or a line's two figures a mode shows
 * (shown()): of() is handed both, and keeps the one shown. A surface prints the members, or
 * toArray() on the wire, and neither picks nor adds.
 *
 * @since 0.2.0
 */
final readonly class DisplayTotals {

	/**
	 * Each line's figure before its discounts, on the mode's basis, in line order; none for an order that keeps no line's figure before its discounts.
	 *
	 * @since 0.2.0
	 *
	 * @var list<Money>
	 */
	public array $lines;

	/**
	 * Holds the rows and the lines, refusing rows that do not add up to the total and lines that do not add up to the subtotal.
	 *
	 * Figures in more than one currency are refused with a CurrencyMismatchException. Lines are
	 * checked whenever they are given, none included, when the subtotal must then be zero; only an
	 * order placed before its lines' figures before discounts were kept gives null, and then its
	 * lines are not this class's to show.
	 *
	 * @since 0.2.0
	 *
	 * @throws \InvalidArgumentException When the rows do not add up to the total, or the lines to the subtotal, to the minor unit.
	 *
	 * @param TaxDisplay $mode     Whether the rows include tax.
	 * @param Money      $subtotal The lines before discounts.
	 * @param Money      $discount The discounts, signed: zero or less.
	 * @param Money      $shipping The shipping.
	 * @param Money      $fees     The fees.
	 * @param Money      $tax      The tax; a row of its own without tax, the tax the total includes with it.
	 * @param Money      $total    The grand total.
	 * @param Money[]    $lines    Each line before its discounts, in line order; null when none is kept.
	 *
	 * @phpstan-param list<Money>|null $lines
	 */
	private function __construct(
		public TaxDisplay $mode,
		public Money $subtotal,
		public Money $discount,
		public Money $shipping,
		public Money $fees,
		public Money $tax,
		public Money $total,
		?array $lines
	) {
		foreach ( array_merge( array( $discount, $shipping, $fees, $tax, $total ), $lines ?? array() ) as $figure ) {
			CurrencyMismatchException::assertSameCurrency( $subtotal->currency(), $figure->currency() );
		}

		$rows = $subtotal->add( $discount )->add( $shipping )->add( $fees );

		if ( TaxDisplay::Excl === $mode ) {
			$rows = $rows->add( $tax );
		}

		if ( ! $rows->equals( $total ) ) {
			throw new \InvalidArgumentException( sprintf( 'The rows shown %1$s tax come to %2$s, but the total is %3$s: they must add up to it, to the minor unit.', TaxDisplay::Excl === $mode ? 'without' : 'with', $rows->toDecimal()->toString(), $total->toDecimal()->toString() ) );
		}

		if ( null !== $lines ) {
			$sum = Money::zero( $subtotal->currency() );

			foreach ( $lines as $line ) {
				$sum = $sum->add( $line );
			}

			if ( ! $sum->equals( $subtotal ) ) {
				throw new \InvalidArgumentException( sprintf( 'The lines shown %1$s tax come to %2$s, but the subtotal is %3$s: they must add up to it, to the minor unit.', TaxDisplay::Excl === $mode ? 'without' : 'with', $sum->toDecimal()->toString(), $subtotal->toDecimal()->toString() ) );
			}
		}

		$this->lines = $lines ?? array();
	}

	/**
	 * Builds the rows and the lines a mode shows, from both taxed figures of each.
	 *
	 * Each pair is a row's or a line's figure without tax and with it, as the calculation produced
	 * them; shown() keeps the one the mode shows. The tax and the total have one figure each.
	 *
	 * @since 0.2.0
	 *
	 * @throws \InvalidArgumentException When the rows the mode shows do not add up to the total, or the lines to the subtotal.
	 *
	 * @param TaxDisplay $mode     Whether the rows include tax.
	 * @param Money[]    $subtotal The lines before discounts: net, then gross.
	 * @param Money[]    $discount The discounts, signed: net, then gross.
	 * @param Money[]    $shipping The shipping: net, then gross.
	 * @param Money[]    $fees     The fees: net, then gross.
	 * @param Money      $tax      The tax.
	 * @param Money      $total    The grand total.
	 * @param array      $lines    Each line before its discounts, net then gross, in line order; null for an order that keeps
	 *                             no line's figure before its discounts.
	 * @return self The rows and the lines.
	 *
	 * @phpstan-param array{Money, Money} $subtotal
	 * @phpstan-param array{Money, Money} $discount
	 * @phpstan-param array{Money, Money} $shipping
	 * @phpstan-param array{Money, Money} $fees
	 * @phpstan-param list<array{Money, Money}>|null $lines
	 */
	public static function of( TaxDisplay $mode, array $subtotal, array $discount, array $shipping, array $fees, Money $tax, Money $total, ?array $lines ): self {
		return new self(
			$mode,
			self::shown( $mode, ...$subtotal ),
			self::shown( $mode, ...$discount ),
			self::shown( $mode, ...$shipping ),
			self::shown( $mode, ...$fees ),
			$tax,
			$total,
			null === $lines ? null : array_map( static fn( array $line ): Money => self::shown( $mode, ...$line ), $lines )
		);
	}

	/**
	 * Returns the rows in minor units, keyed as the wire carries them.
	 *
	 * Each line's figure travels on its line, not here.
	 *
	 * @since 0.2.0
	 *
	 * @return array{tax_display: string, subtotal_minor: int, discount_minor: int, shipping_minor: int, fee_minor: int, tax_minor: int, total_minor: int} The rows.
	 */
	public function toArray(): array {
		return array(
			'tax_display'    => $this->mode->value,
			'subtotal_minor' => $this->subtotal->minorUnits(),
			'discount_minor' => $this->discount->minorUnits(),
			'shipping_minor' => $this->shipping->minorUnits(),
			'fee_minor'      => $this->fees->minorUnits(),
			'tax_minor'      => $this->tax->minorUnits(),
			'total_minor'    => $this->total->minorUnits(),
		);
	}

	/**
	 * Returns the figure a mode shows of an amount: its gross with tax, its net without. The only place that says so.
	 *
	 * @since 0.2.0
	 *
	 * @param TaxDisplay $mode  The mode.
	 * @param Money      $net   The amount without tax.
	 * @param Money      $gross The same amount with tax.
	 * @return Money The figure shown.
	 */
	private static function shown( TaxDisplay $mode, Money $net, Money $gross ): Money {
		return TaxDisplay::Incl === $mode ? $gross : $net;
	}
}
