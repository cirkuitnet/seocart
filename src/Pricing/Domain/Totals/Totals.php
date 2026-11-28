<?php
/**
 * Totals: the immutable result of a calculation, which an order snapshots
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Pricing\Domain\Totals;

use SEOCart\Pricing\Domain\AmountBasis;
use SEOCart\Pricing\Domain\InstantFormat;
use SEOCart\Pricing\Domain\Source;
use SEOCart\Support\ConversionContext;
use SEOCart\Support\Currency;
use SEOCart\Support\DisplayTotals;
use SEOCart\Support\Money;
use SEOCart\Support\TaxDisplay;
use SEOCart\Support\TaxedMoney;
use SEOCart\Tax\Domain\CrossZonePolicy;
use SEOCart\Tax\Domain\TaxRoundingMode;

defined( 'ABSPATH' ) || exit;

/**
 * Every figure of one calculation: its lines, its adjustments, their tax components, the summary and the trace.
 *
 * Owns one fact: the totals of a cart or an order, and it is the only place their summary, and
 * the discount of each source, is added up. Anything that shows or stores a total reads it from
 * here and computes nothing: the Store API maps toArray(), and an order copies the lines,
 * adjustments, components, summary and trace into its rows as they are.
 *
 * The grand total is the lines, which already include their discounts, plus the adjustments
 * outside a line: shipping, its discount, and fees. It is never negative: discounts are capped
 * where they are made. In this version nothing is tendered, so the amount due is the grand total.
 * The summary's figures are sums of taxed amounts, never of authored ones, so the summary adds up
 * whatever basis each amount was authored in: each of its four rows is kept without tax and with
 * it, and the authored amounts stay on the lines and adjustments. Which of the two a surface
 * shows is the calculation's display mode, and the rows it shows are the display, built here
 * from the summary: no surface adds a figure up or picks a basis.
 *
 * @since 0.1.0
 * @since 0.2.0 The display mode and the rows it shows.
 */
final readonly class Totals {

	/**
	 * What priceEntryMode() answers when the lines' prices were entered in different bases, or there is no line.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const MIXED_ENTRY = 'mixed';

	/**
	 * The summary figures, added up from the lines and the adjustments.
	 *
	 * @since 0.1.0
	 *
	 * @var TotalsSummary
	 */
	public TotalsSummary $summary;

	/**
	 * The lines after their discounts, before any adjustment outside a line: every line's taxed amount, added up with the summary.
	 *
	 * The goods at the prices the shopper was shown, less what was taken off them, in net, tax and
	 * gross; shipping, its discount and fees are not in it. It is not part of toArray(): whatever
	 * measures the goods reads it here and adds nothing up itself.
	 *
	 * @since 0.2.0
	 *
	 * @var TaxedMoney
	 */
	public TaxedMoney $linesAfterDiscounts;

	/**
	 * The net discount of each source that took something off, keyed by the source, added up with the summary.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, SourceDiscount>
	 */
	private array $discounts;

	/**
	 * Whether the calculation's rows are shown with tax or without it.
	 *
	 * Until a policy sets it, it follows how the prices were entered: with tax when the calculation
	 * has a line and every line's price was entered with tax, and without it otherwise, when they
	 * were entered net, in both bases, or there is no line. An order records it.
	 *
	 * @since 0.2.0
	 *
	 * @var TaxDisplay
	 */
	public TaxDisplay $taxDisplay;

	/**
	 * The rows the calculation is shown with, on its display mode's basis, which add up to its total.
	 *
	 * Built from the summary's figures without tax and with it; a cart, a checkout and their
	 * answers print these and add nothing up.
	 *
	 * @since 0.2.0
	 *
	 * @var DisplayTotals
	 */
	public DisplayTotals $display;

	/**
	 * Holds the result and adds up its summary.
	 *
	 * @since 0.1.0
	 *
	 * @param Currency           $currency          The currency of the calculation.
	 * @param Currency           $baseCurrency      The store's base currency.
	 * @param ConversionContext  $conversionContext The frozen rate the base figures were converted at.
	 * @param CrossZonePolicy    $crossZonePolicy   The cross-zone policy the lines were taxed under.
	 * @param TaxRoundingMode    $taxRoundingMode   Where the tax was rounded.
	 * @param \DateTimeImmutable $calculatedAt      When the calculation was asked for.
	 * @param array              $lines             The lines, in cart order.
	 * @param array              $adjustments       The adjustments, in the order they were made.
	 * @param CalculationTrace   $trace             How the figures were reached.
	 *
	 * @phpstan-param list<TotalsLine>       $lines
	 * @phpstan-param list<TotalsAdjustment> $adjustments
	 */
	public function __construct(
		public Currency $currency,
		public Currency $baseCurrency,
		public ConversionContext $conversionContext,
		public CrossZonePolicy $crossZonePolicy,
		public TaxRoundingMode $taxRoundingMode,
		public \DateTimeImmutable $calculatedAt,
		public array $lines,
		public array $adjustments,
		public CalculationTrace $trace
	) {
		$sums = $this->summarise();

		$this->summary             = $sums['summary'];
		$this->linesAfterDiscounts = $sums['lines'];
		$this->discounts           = $sums['discounts'];
		$this->taxDisplay          = AmountBasis::Gross->value === $this->priceEntryMode() ? TaxDisplay::Incl : TaxDisplay::Excl;
		$this->display             = $this->displayed();
	}

	/**
	 * Returns how the prices of the lines were entered: the basis they share, or MIXED_ENTRY when they differ or there is no line.
	 *
	 * The one place it is derived: an order records it, the order limits measure the goods on it,
	 * and the display mode follows it.
	 *
	 * @since 0.2.0
	 *
	 * @return string `net`, `gross` or `mixed`.
	 */
	public function priceEntryMode(): string {
		$bases = array_unique( array_map( static fn( TotalsLine $line ): string => $line->line->unitPrice->basis->value, $this->lines ) );

		return 1 === count( $bases ) ? (string) reset( $bases ) : self::MIXED_ENTRY;
	}

	/**
	 * Returns the net amount one source took off, such as one promotion, and its base-currency twin; zero when it took nothing off.
	 *
	 * The figure is the sum of the taxed net figures of every discount the source made, the
	 * shares of an amount off the order and a free-shipping discount included, and the base
	 * figure the sum of their base nets: the same members the summary's discount total adds up,
	 * so the discounts of all sources add up to it, in both currencies. It is net because a
	 * source's shares may be authored in different bases: an amount off the order can come to
	 * 1.20 off a gross-priced line and 1.00 off a net-priced one, and only their nets add up to
	 * something. Both are signed as every discount is: zero or negative. An order records what
	 * each promotion gave from here, as its usage's net discount, never by adding adjustments up
	 * itself.
	 *
	 * @since 0.1.0
	 *
	 * @param Source $source The source, such as `promotion:<uuid>`.
	 * @return SourceDiscount The discount.
	 */
	public function discountOf( Source $source ): SourceDiscount {
		return $this->discounts[ $source->toString() ] ?? $this->noDiscount();
	}

	/**
	 * Returns every tax component: each line's, in line order, then each adjustment's.
	 *
	 * @since 0.1.0
	 *
	 * @return list<TaxComponent> The components.
	 */
	public function components(): array {
		$components = array();

		foreach ( $this->lines as $line ) {
			$components = array_merge( $components, $line->components );
		}

		foreach ( $this->adjustments as $adjustment ) {
			$components = array_merge( $components, $adjustment->components );
		}

		return $components;
	}

	/**
	 * Returns what the customer owes: the grand total, since nothing is tendered yet.
	 *
	 * @since 0.1.0
	 *
	 * @return Money The amount due.
	 */
	public function amountDue(): Money {
		return $this->summary->grand;
	}

	/**
	 * Returns the totals as an array of scalars and lists, the form the Store API answers with.
	 *
	 * The trace is not in it: an order stores it on its own, from the trace's toArray(). The rows a
	 * client prints are `display`, and each line's figure among them its `line_display_minor`, both
	 * on the display mode's basis; the summary's figures stay net.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The display rows, and each line's figure among them.
	 *
	 * @return array<string, mixed> The totals.
	 */
	public function toArray(): array {
		return array(
			'currency'           => $this->currency->code(),
			'base_currency'      => $this->baseCurrency->code(),
			'conversion_context' => $this->conversionContext->fingerprint(),
			'rate_version'       => $this->conversionContext->sourceVersion(),
			'cross_zone_policy'  => $this->crossZonePolicy->value,
			'tax_rounding_mode'  => $this->taxRoundingMode->value,
			'calculated_at'      => InstantFormat::of( $this->calculatedAt ),
			'lines'              => array_map( static fn( TotalsLine $line, Money $shown ): array => $line->toArray( $shown ), $this->lines, $this->display->lines ),
			'adjustments'        => array_map( static fn( TotalsAdjustment $adjustment ): array => $adjustment->toArray(), $this->adjustments ),
			'summary'            => $this->summary->toArray(),
			'display'            => $this->display->toArray(),
			'amount_due_minor'   => $this->amountDue()->minorUnits(),
		);
	}

	/**
	 * Returns a taxed amount's three figures in minor units, under a prefix.
	 *
	 * @since 0.1.0
	 *
	 * @param TaxedMoney $taxed  The taxed amount.
	 * @param string     $prefix Optional. What each key starts with, such as `base_`. Default empty.
	 * @return array<string, int> `{prefix}net_minor`, `{prefix}tax_minor` and `{prefix}gross_minor`.
	 */
	public static function figures( TaxedMoney $taxed, string $prefix = '' ): array {
		return array(
			$prefix . 'net_minor'   => $taxed->net()->minorUnits(),
			$prefix . 'tax_minor'   => $taxed->tax()->minorUnits(),
			$prefix . 'gross_minor' => $taxed->gross()->minorUnits(),
		);
	}

	/**
	 * Adds up the summary figures, in both currencies, and the discount of each source.
	 *
	 * Every figure is a sum of taxed amounts, never of authored ones: an amount authored net and
	 * one authored gross have no common sum, and a store with gross prices and a net shipping rate
	 * is an ordinary one. The discount, shipping and fee figures are the sums of the adjustments of
	 * each type, discounts below zero. The subtotal is the lines before their discounts: the lines
	 * less the discounts inside them, which a line's figures already include. Each sum is taken
	 * figure by figure, so each row has its net and its gross: the four nets add up to the net,
	 * the net and the tax to the grand total, and the four grosses to the grand total. The base
	 * figures are the same sums of the same members' base figures, so they add up the same way. A
	 * discount also counts toward its source's figure, with the same taxed net and base net it adds
	 * to the discount total. The lines' own sum, net, tax and gross, is kept too: the lines after
	 * their discounts.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Answers the lines after their discounts, and each row's gross.
	 *
	 * @return array{summary: TotalsSummary, lines: TaxedMoney, discounts: array<string, SourceDiscount>} The summary, the lines after their discounts, and the discounts by source.
	 */
	private function summarise(): array {
		$lines     = TaxedMoney::zero( $this->currency );
		$baseLines = TaxedMoney::zero( $this->baseCurrency );
		$inLines   = array( TaxedMoney::zero( $this->currency ), TaxedMoney::zero( $this->baseCurrency ) );
		$byType    = array();
		$bySource  = array();
		$none      = $this->noDiscount();

		foreach ( AdjustmentType::cases() as $type ) {
			$byType[ $type->value ] = array( TaxedMoney::zero( $this->currency ), TaxedMoney::zero( $this->baseCurrency ) );
		}

		foreach ( $this->lines as $line ) {
			$lines     = $lines->add( $line->amount );
			$baseLines = $baseLines->add( $line->base );
		}

		$taxed     = $lines;
		$baseTaxed = $baseLines;

		foreach ( $this->adjustments as $adjustment ) {
			$type = $adjustment->adjustment->type->value;

			$byType[ $type ] = array(
				$byType[ $type ][0]->add( $adjustment->amount ),
				$byType[ $type ][1]->add( $adjustment->base ),
			);

			if ( AdjustmentType::Discount === $adjustment->adjustment->type ) {
				$source = $adjustment->source()->toString();
				$soFar  = $bySource[ $source ] ?? $none;

				$bySource[ $source ] = new SourceDiscount( $soFar->amount->add( $adjustment->amount->net() ), $soFar->base->add( $adjustment->base->net() ) );
			}

			if ( AdjustmentScope::Line === $adjustment->adjustment->scope ) {
				$inLines = array( $inLines[0]->add( $adjustment->amount ), $inLines[1]->add( $adjustment->base ) );
			} else {
				$taxed     = $taxed->add( $adjustment->amount );
				$baseTaxed = $baseTaxed->add( $adjustment->base );
			}
		}

		$subtotal     = $lines->subtract( $inLines[0] );
		$baseSubtotal = $baseLines->subtract( $inLines[1] );
		$discounts    = $byType[ AdjustmentType::Discount->value ];
		$shipping     = $byType[ AdjustmentType::Shipping->value ];
		$fees         = $byType[ AdjustmentType::Fee->value ];

		$summary = new TotalsSummary(
			$subtotal->net(),
			AmountBasis::Net->value,
			$discounts[0]->net(),
			$shipping[0]->net(),
			$fees[0]->net(),
			$taxed->net(),
			$taxed->tax(),
			$taxed->gross(),
			$baseSubtotal->net(),
			$discounts[1]->net(),
			$shipping[1]->net(),
			$fees[1]->net(),
			$baseTaxed->net(),
			$baseTaxed->tax(),
			$baseTaxed->gross(),
			$subtotal->gross(),
			$discounts[0]->gross(),
			$shipping[0]->gross(),
			$fees[0]->gross(),
			$baseSubtotal->gross(),
			$discounts[1]->gross(),
			$shipping[1]->gross(),
			$fees[1]->gross()
		);

		return array(
			'summary'   => $summary,
			'lines'     => $lines,
			'discounts' => $bySource,
		);
	}

	/**
	 * Builds the rows the display mode shows, and each line's figure among them, from the summary's figures and each line's before its discounts, without tax and with it.
	 *
	 * @since 0.2.0
	 *
	 * @return DisplayTotals The rows.
	 */
	private function displayed(): DisplayTotals {
		$summary = $this->summary;

		return DisplayTotals::of(
			$this->taxDisplay,
			array( $summary->subtotal, $summary->subtotalGross ),
			array( $summary->discountTotal, $summary->discountTotalGross ),
			array( $summary->shippingTotal, $summary->shippingTotalGross ),
			array( $summary->feeTotal, $summary->feeTotalGross ),
			$summary->tax,
			$summary->grand,
			array_map( static fn( TotalsLine $line ): array => array( $line->beforeDiscounts->net(), $line->beforeDiscounts->gross() ), $this->lines )
		);
	}

	/**
	 * Returns a discount of zero, in both currencies.
	 *
	 * @since 0.1.0
	 *
	 * @return SourceDiscount Nothing taken off.
	 */
	private function noDiscount(): SourceDiscount {
		return new SourceDiscount( Money::zero( $this->currency ), Money::zero( $this->baseCurrency ) );
	}
}
