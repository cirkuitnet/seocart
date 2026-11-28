<?php
/**
 * TaxDisplay: whether a calculation's or an order's rows are shown with or without tax
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Support;

defined( 'ABSPATH' ) || exit;

/**
 * The two ways a total's rows are shown: with tax in each row, or without it and a row of tax.
 *
 * This enum owns one fact: which of an amount's two taxed figures a mode shows. of() is the only
 * place that says so; every figure shown is one of the two a calculation produced, so choosing
 * never computes anything. The value is the word the order records in its
 * `tax_display_mode_snapshot` column and the wire carries as `tax_display`.
 *
 * @since 0.2.0
 */
enum TaxDisplay: string {

	/**
	 * Rows with tax: each row is its gross, and the total includes the tax.
	 *
	 * @since 0.2.0
	 */
	case Incl = 'incl';

	/**
	 * Rows without tax: each row is its net, and the tax is a row of its own.
	 *
	 * @since 0.2.0
	 */
	case Excl = 'excl';

	/**
	 * Returns the figure the mode shows of an amount: its gross with tax, its net without.
	 *
	 * @since 0.2.0
	 *
	 * @param Money $net   The amount without tax.
	 * @param Money $gross The same amount with tax.
	 * @return Money The figure shown.
	 */
	public function of( Money $net, Money $gross ): Money {
		// phpcs:ignore PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext -- an enum's method has its case as $this; the sniff predates enums.
		return self::Incl === $this ? $gross : $net;
	}
}
