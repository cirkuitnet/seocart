<?php
/**
 * DisplayTotals: the rows a cart or an order is shown with, which cannot exist unless they add up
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
 * The rows of a total, on one basis: subtotal, discount, shipping, fees, tax and total.
 *
 * This class owns one fact: the rows a surface prints add up to the total it prints, to the
 * minor unit. Shown without tax, the subtotal, the discount (signed, zero or less), the
 * shipping, the fees and the tax are the total; shown with tax, the first four are the total,
 * which includes the tax. The constructor refuses rows that do not, and figures in more than
 * one currency, as TaxedMoney refuses a triple that does not add up; so rows that would not add
 * up never reach a surface.
 *
 * The rows are built in one place, of(), from both taxed figures of each row through
 * TaxDisplay::of(): which figure a mode shows is decided there and nowhere else. A surface
 * prints the members, or toArray() on the wire, and adds nothing up.
 *
 * @since 0.2.0
 */
final readonly class DisplayTotals {

	/**
	 * Holds the rows, refusing rows that do not add up to the total.
	 *
	 * Figures in more than one currency are refused with a CurrencyMismatchException.
	 *
	 * @since 0.2.0
	 *
	 * @throws \InvalidArgumentException When the rows do not add up to the total, to the minor unit.
	 *
	 * @param TaxDisplay $mode     Whether the rows include tax.
	 * @param Money      $subtotal The lines before discounts.
	 * @param Money      $discount The discounts, signed: zero or less.
	 * @param Money      $shipping The shipping.
	 * @param Money      $fees     The fees.
	 * @param Money      $tax      The tax; a row of its own without tax, the tax the total includes with it.
	 * @param Money      $total    The grand total.
	 */
	private function __construct(
		public TaxDisplay $mode,
		public Money $subtotal,
		public Money $discount,
		public Money $shipping,
		public Money $fees,
		public Money $tax,
		public Money $total
	) {
		foreach ( array( $discount, $shipping, $fees, $tax, $total ) as $figure ) {
			CurrencyMismatchException::assertSameCurrency( $subtotal->currency(), $figure->currency() );
		}

		$rows = $subtotal->add( $discount )->add( $shipping )->add( $fees );

		if ( TaxDisplay::Excl === $mode ) {
			$rows = $rows->add( $tax );
		}

		if ( ! $rows->equals( $total ) ) {
			throw new \InvalidArgumentException( sprintf( 'The rows shown %1$s tax come to %2$s, but the total is %3$s: they must add up to it, to the minor unit.', TaxDisplay::Excl === $mode ? 'without' : 'with', $rows->toDecimal()->toString(), $total->toDecimal()->toString() ) );
		}
	}

	/**
	 * Builds the rows a mode shows, from both taxed figures of each.
	 *
	 * Each pair is a row's figure without tax and with it, as the calculation produced them;
	 * TaxDisplay::of() picks the one the mode shows. The tax and the total have one figure each.
	 *
	 * @since 0.2.0
	 *
	 * @throws CurrencyMismatchException When the figures are not all in one currency.
	 * @throws \InvalidArgumentException When the rows the mode shows do not add up to the total.
	 *
	 * @param TaxDisplay $mode     Whether the rows include tax.
	 * @param Money[]    $subtotal The lines before discounts: net, then gross.
	 * @param Money[]    $discount The discounts, signed: net, then gross.
	 * @param Money[]    $shipping The shipping: net, then gross.
	 * @param Money[]    $fees     The fees: net, then gross.
	 * @param Money      $tax      The tax.
	 * @param Money      $total    The grand total.
	 * @return self The rows.
	 *
	 * @phpstan-param array{Money, Money} $subtotal
	 * @phpstan-param array{Money, Money} $discount
	 * @phpstan-param array{Money, Money} $shipping
	 * @phpstan-param array{Money, Money} $fees
	 */
	public static function of( TaxDisplay $mode, array $subtotal, array $discount, array $shipping, array $fees, Money $tax, Money $total ): self {
		return new self( $mode, $mode->of( ...$subtotal ), $mode->of( ...$discount ), $mode->of( ...$shipping ), $mode->of( ...$fees ), $tax, $total );
	}

	/**
	 * Returns the rows in minor units, keyed as the wire carries them.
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
}
