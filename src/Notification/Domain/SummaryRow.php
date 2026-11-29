<?php
/**
 * SummaryRow: one label and its value in an order's summary
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A label and a value, both text: a fact, a total or a field value.
 *
 * @since 0.2.0
 */
final readonly class SummaryRow {

	/**
	 * Records the row.
	 *
	 * @since 0.2.0
	 *
	 * @param string $label The label, such as Subtotal.
	 * @param string $value The value, such as a figure already written for the reader.
	 */
	public function __construct(
		public string $label,
		public string $value
	) {
	}
}
