<?php
/**
 * OrderLineView: one line of an order, as the order recorded it
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Order\Domain;

use SEOCart\Support\Money;
use SEOCart\Support\TaxedMoney;

defined( 'ABSPATH' ) || exit;

/**
 * A line read back from its snapshots, for showing the order.
 *
 * Owns one fact: what showing an order says about one of its lines. Every word comes from the
 * line's snapshot columns and every amount from its own row, so the line reads the same however
 * the catalog changes after the sale. The figure it is printed with is its display, among the
 * order's rows (OrderDisplay::of()).
 *
 * @since 0.1.0
 * @since 0.2.0 The figure it is printed with.
 */
final readonly class OrderLineView {

	/**
	 * Records the line.
	 *
	 * @since 0.1.0
	 *
	 * @param string       $lineUuid        The line's public identifier.
	 * @param string       $sku             The SKU when it was sold.
	 * @param string       $title           The product title when it was sold.
	 * @param string       $variantLabel    The variant's label when it was sold.
	 * @param int          $quantity        Units sold.
	 * @param AmountBasis  $unitAmountBasis Whether the unit price was authored net or gross.
	 * @param Money        $unitPrice       The unit price as authored.
	 * @param Money        $lineSubtotal    The line before discounts.
	 * @param Money        $lineDiscount    The discounts applied to the line.
	 * @param TaxedMoney   $amount          The line after discounts: net, tax and gross.
	 * @param Money        $lineTotal       The line's gross after discounts.
	 * @param LineOption[] $options         The options it was sold with, in their order.
	 * @param Money        $display         The figure it is printed with: before its discounts on the order's basis, so the
	 *                                      lines add up to the order's subtotal row.
	 */
	public function __construct(
		public string $lineUuid,
		public string $sku,
		public string $title,
		public string $variantLabel,
		public int $quantity,
		public AmountBasis $unitAmountBasis,
		public Money $unitPrice,
		public Money $lineSubtotal,
		public Money $lineDiscount,
		public TaxedMoney $amount,
		public Money $lineTotal,
		public array $options,
		public Money $display
	) {
	}
}
