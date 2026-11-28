<?php
/**
 * SummaryBlock: a titled block of lines in an order's summary, such as an address
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Notification\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * A title and the lines under it, each one line of text.
 *
 * @since 0.2.0
 */
final readonly class SummaryBlock {

	/**
	 * Records the block.
	 *
	 * @since 0.2.0
	 *
	 * @param string   $title The title, such as Billing address.
	 * @param string[] $lines The lines, in order.
	 *
	 * @phpstan-param list<string> $lines
	 */
	public function __construct(
		public string $title,
		public array $lines
	) {
	}
}
