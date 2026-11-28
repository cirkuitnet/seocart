<?php
/**
 * TotalsSummary: the order-level figures of a calculation, and their base-currency twins
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Pricing\Domain\Totals;

use SEOCart\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * The summary figures an order stores on its row: subtotal, discounts, shipping, fees, net, tax and grand total.
 *
 * Owns one fact: what the summary holds. Every figure is summed from the taxed figures, never
 * from the authored ones: a net amount and a gross one have no common sum, and a calculation
 * that mixes them is common, such as gross prices with a net shipping rate. The subtotal is the
 * lines' net before their discounts; the discounts (signed, zero or less), the shipping and the
 * fees are the nets of the adjustments of each type. So, in every calculation:
 *
 *     subtotal + discountTotal + shippingTotal + feeTotal = net
 *     net + tax = grand
 *
 * Net, tax and grand are the sums of the taxed lines and of the adjustments outside a line.
 * Each of the four rows also has its figure with tax, the same members' gross figures added up
 * the same way, so the rows with tax are the grand total on their own:
 *
 *     subtotalGross + discountTotalGross + shippingTotalGross + feeTotalGross = grand
 *
 * Every figure has its base-currency twin, the same sum of the same members' base figures, so
 * the three identities hold in the base currency too. The figures with tax are read in PHP, as
 * a surface's rows (Totals::$display); toArray() writes the net figures only. The authored
 * amounts stay on each line and adjustment. Totals computes the figures; this class only holds
 * them.
 *
 * @since 0.1.0
 * @since 0.2.0 The four rows' figures with tax, and their base twins.
 */
final readonly class TotalsSummary {

	/**
	 * Holds the figures.
	 *
	 * @since 0.1.0
	 *
	 * @param Money  $subtotal               The lines' net before their discounts.
	 * @param string $subtotalBasis          Always `net`: every summary figure is a net amount, whatever the lines were authored in.
	 * @param Money  $discountTotal          The discounts' net, signed: zero or negative.
	 * @param Money  $shippingTotal          The shipping charge's net.
	 * @param Money  $feeTotal               The fees' net.
	 * @param Money  $net                    The total before tax.
	 * @param Money  $tax                    The tax.
	 * @param Money  $grand                  The total including tax.
	 * @param Money  $baseSubtotal           The subtotal in the base currency.
	 * @param Money  $baseDiscountTotal      The discounts in the base currency.
	 * @param Money  $baseShippingTotal      The shipping in the base currency.
	 * @param Money  $baseFeeTotal           The fees in the base currency.
	 * @param Money  $baseNet                The total before tax in the base currency.
	 * @param Money  $baseTax                The tax in the base currency.
	 * @param Money  $baseGrand              The grand total in the base currency.
	 * @param Money  $subtotalGross          The lines' gross before their discounts.
	 * @param Money  $discountTotalGross     The discounts' gross, signed: zero or negative.
	 * @param Money  $shippingTotalGross     The shipping charge's gross.
	 * @param Money  $feeTotalGross          The fees' gross.
	 * @param Money  $baseSubtotalGross      The subtotal's gross in the base currency.
	 * @param Money  $baseDiscountTotalGross The discounts' gross in the base currency.
	 * @param Money  $baseShippingTotalGross The shipping's gross in the base currency.
	 * @param Money  $baseFeeTotalGross      The fees' gross in the base currency.
	 */
	public function __construct(
		public Money $subtotal,
		public string $subtotalBasis,
		public Money $discountTotal,
		public Money $shippingTotal,
		public Money $feeTotal,
		public Money $net,
		public Money $tax,
		public Money $grand,
		public Money $baseSubtotal,
		public Money $baseDiscountTotal,
		public Money $baseShippingTotal,
		public Money $baseFeeTotal,
		public Money $baseNet,
		public Money $baseTax,
		public Money $baseGrand,
		public Money $subtotalGross,
		public Money $discountTotalGross,
		public Money $shippingTotalGross,
		public Money $feeTotalGross,
		public Money $baseSubtotalGross,
		public Money $baseDiscountTotalGross,
		public Money $baseShippingTotalGross,
		public Money $baseFeeTotalGross
	) {
	}

	/**
	 * Returns the net figures, the tax and the grand total in minor units, with their base twins: the summary the wire carries.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, int|string> The figures.
	 */
	public function toArray(): array {
		return array(
			'subtotal_minor'            => $this->subtotal->minorUnits(),
			'subtotal_basis'            => $this->subtotalBasis,
			'discount_total_minor'      => $this->discountTotal->minorUnits(),
			'shipping_total_minor'      => $this->shippingTotal->minorUnits(),
			'fee_total_minor'           => $this->feeTotal->minorUnits(),
			'net_minor'                 => $this->net->minorUnits(),
			'tax_minor'                 => $this->tax->minorUnits(),
			'grand_minor'               => $this->grand->minorUnits(),
			'base_subtotal_minor'       => $this->baseSubtotal->minorUnits(),
			'base_discount_total_minor' => $this->baseDiscountTotal->minorUnits(),
			'base_shipping_total_minor' => $this->baseShippingTotal->minorUnits(),
			'base_fee_total_minor'      => $this->baseFeeTotal->minorUnits(),
			'base_net_minor'            => $this->baseNet->minorUnits(),
			'base_tax_minor'            => $this->baseTax->minorUnits(),
			'base_grand_minor'          => $this->baseGrand->minorUnits(),
		);
	}
}
