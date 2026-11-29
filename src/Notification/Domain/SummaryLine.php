<?php
/**
 * SummaryLine: one line of an order as a message shows it
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * What was sold, how many, and the line's total, each already text.
 *
 * @since 0.2.0
 */
final readonly class SummaryLine {

	/**
	 * Records the line.
	 *
	 * @since 0.2.0
	 *
	 * @param string $item     What was sold: the product's title and its variant's label, as the order keeps them.
	 * @param string $detail   A further line about it, such as its SKU for staff; empty for none.
	 * @param string $quantity How many, as text.
	 * @param string $total    The line's figure, as the order's display shows it, written for the reader.
	 */
	public function __construct(
		public string $item,
		public string $detail,
		public string $quantity,
		public string $total
	) {
	}
}
