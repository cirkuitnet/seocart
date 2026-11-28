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
 * This enum owns one fact: the two modes, and the word each is recorded and carried as. The
 * value is what an order keeps in its `tax_display_mode_snapshot` column and the wire carries as
 * `tax_display`. Which figure of a row or a line a mode shows is decided in one place,
 * DisplayTotals, which builds the rows.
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
}
