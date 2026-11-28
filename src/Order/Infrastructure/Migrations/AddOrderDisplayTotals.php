<?php
/**
 * AddOrderDisplayTotals: the figures with tax an order keeps of its totals' rows and of each line before its discounts
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Order\Infrastructure\Migrations;

use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Platform\Database\SchemaMigration;
use SEOCart\Platform\Database\SchemaOperations;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the totals' rows with tax to `orders` and `order_totals`, with their base twins, and each line before its discounts without tax and with it to `order_lines`, on a site whose order tables were created before them.
 *
 * Owns one fact: when an order gets the columns that keep the figures it is shown with, on either
 * basis. Each is nullable: an order placed before them keeps none, and is shown without tax from
 * the net figures every order keeps. There is no backfill, since adding the figures up again
 * outside the calculation would be a second account of them. A site installed since has the
 * columns from the order tables' own migration, and this one then sends no DDL.
 *
 * The store may not trade while it is outstanding: placing an order writes the columns, so a
 * placement against a table without them would fail.
 *
 * @since 0.2.0
 */
final class AddOrderDisplayTotals implements SchemaMigration {

	/**
	 * The id.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const ID = '20261128_0001_order_display_totals';

	/**
	 * Returns the id.
	 *
	 * @since 0.2.0
	 *
	 * @return string The id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Tells whether the store may trade while the columns are being added. It may not: an order's placement names them.
	 *
	 * @since 0.2.0
	 *
	 * @return bool False.
	 */
	public function canOperateHalfApplied(): bool {
		return false;
	}

	/**
	 * Returns the declarations of the tables it changes, in their end state.
	 *
	 * @since 0.2.0
	 *
	 * @return list<\SEOCart\Platform\Database\Schema\TableDefinition> `orders`, `order_lines` and `order_totals`.
	 */
	public function tables(): array {
		return array( OrderTables::orders(), OrderTables::lines(), OrderTables::totals() );
	}

	/**
	 * Adds the columns, through the tables' declarations: what a table lacks is added, and nothing else changes.
	 *
	 * @since 0.2.0
	 *
	 * @param SchemaOperations $operations The DDL operations.
	 */
	public function up( SchemaOperations $operations ): void {
		$operations->createTables( $this->tables() );
	}
}
