<?php
/**
 * Summary: an order as a message shows it
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * The order's facts, lines, totals, addresses and field values, each already written as text.
 *
 * Owns one fact: what a message says about the order it is about. Every figure is one the order
 * keeps, written by the money formatter; nothing here is computed. The renderings print the
 * parts in this order: the facts (its number, date, payment method, where it ships from), the
 * lines, the totals with the tax note under them, the addresses, and the field values.
 *
 * @since 0.2.0
 */
final readonly class Summary {

	/**
	 * Records the summary.
	 *
	 * @since 0.2.0
	 *
	 * @param SummaryRow[]   $facts     The order's facts: its number, its date, its payment method, where it ships from.
	 * @param SummaryLine[]  $lines     Its lines, in their order.
	 * @param SummaryRow[]   $totals    Its totals rows, the total last.
	 * @param string|null    $taxNote   The sentence under the total that says the tax a gross total includes; null when tax is a row of the totals.
	 * @param SummaryBlock[] $addresses Its addresses, and for staff the customer's contact.
	 * @param SummaryRow[]   $fields    Its field values: each field's label and value.
	 *
	 * @phpstan-param list<SummaryRow>   $facts
	 * @phpstan-param list<SummaryLine>  $lines
	 * @phpstan-param list<SummaryRow>   $totals
	 * @phpstan-param list<SummaryBlock> $addresses
	 * @phpstan-param list<SummaryRow>   $fields
	 */
	public function __construct(
		public array $facts,
		public array $lines,
		public array $totals,
		public ?string $taxNote,
		public array $addresses,
		public array $fields
	) {
	}
}
