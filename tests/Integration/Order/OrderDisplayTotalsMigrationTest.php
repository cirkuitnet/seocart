<?php
/**
 * Tests the migration that adds the totals' rows with tax and each line before its discounts to the order tables
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Order;

use SEOCart\Order\Infrastructure\Migrations\AddOrderDisplayTotals;
use SEOCart\Order\Infrastructure\Migrations\CreateOrderFieldValues;
use SEOCart\Order\Infrastructure\Migrations\CreateOrderTables;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Platform\Database\LockMode;
use SEOCart\Platform\Database\LockService;
use SEOCart\Platform\Database\Migration;
use SEOCart\Platform\Database\MigrationRunOptions;
use SEOCart\Platform\Database\Migrations\PlatformBootstrapMigration;
use SEOCart\Platform\Database\MigrationsTableState;
use SEOCart\Platform\Database\Migrator;
use SEOCart\Platform\Database\Schema\Classification;
use SEOCart\Platform\Database\Schema\DdlGenerator;
use SEOCart\Platform\Database\Schema\SchemaVerifier;
use SEOCart\Platform\Database\SchemaOperations;
use SEOCart\Platform\DataRegistry\OwnedData;
use SEOCart\Platform\Events\Migrations\CreateOutboxMigration;
use SEOCart\Tests\Support\Doubles\FrozenClock;
use SEOCart\Tests\Support\Order\NewOrders;
use SEOCart\Tests\Support\Order\OrderTestCase;

/**
 * A site whose orders were placed before the figures with tax were kept gets the eighteen columns, each by the statement approved, with every order it has keeping NULL in them and still read, without tax; a site installed since sends no DDL for them.
 *
 * The ALTERs the step sends are compared byte for byte with the statements written out here,
 * the ones approved, as this server writes an integer type: MariaDB, and MySQL before 8.0.19,
 * report display widths, so there the type is `bigint(20)`. A change to a declaration, or to how
 * a missing column is added, fails here before it reaches a store.
 *
 * Planted violations, each shown red and removed:
 * - in OrderTables::totalColumns(), leave out `fee_total_gross_minor`: the step sends two
 *   statements fewer than approved;
 * - in AddOrderDisplayTotals::canOperateHalfApplied(), answer true: the store would place an
 *   order against tables without the columns.
 *
 * @since 0.2.0
 *
 * @group migration
 */
final class OrderDisplayTotalsMigrationTest extends OrderTestCase {

	/**
	 * The statements that add the columns, as approved and in the order sent: `{prefix}` is the site's table prefix, `{bigint}` the type as the server writes it.
	 *
	 * @since 0.2.0
	 *
	 * @var list<string>
	 */
	private const COLUMNS_DDL = array(
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `subtotal_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `discount_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `shipping_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `fee_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `base_subtotal_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `base_discount_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `base_shipping_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_orders ADD COLUMN `base_fee_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_lines ADD COLUMN `line_subtotal_net_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_lines ADD COLUMN `line_subtotal_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `subtotal_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `discount_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `shipping_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `fee_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `base_subtotal_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `base_discount_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `base_shipping_total_gross_minor` {bigint} NULL',
		'ALTER TABLE {prefix}seocart_order_totals ADD COLUMN `base_fee_total_gross_minor` {bigint} NULL',
	);

	/**
	 * The columns each table gains.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, list<string>>
	 */
	private const ADDED = array(
		OrderTables::ORDERS => array( 'subtotal_gross_minor', 'discount_total_gross_minor', 'shipping_total_gross_minor', 'fee_total_gross_minor', 'base_subtotal_gross_minor', 'base_discount_total_gross_minor', 'base_shipping_total_gross_minor', 'base_fee_total_gross_minor' ),
		OrderTables::LINES  => array( 'line_subtotal_net_minor', 'line_subtotal_gross_minor' ),
		OrderTables::TOTALS => array( 'subtotal_gross_minor', 'discount_total_gross_minor', 'shipping_total_gross_minor', 'fee_total_gross_minor', 'base_subtotal_gross_minor', 'base_discount_total_gross_minor', 'base_shipping_total_gross_minor', 'base_fee_total_gross_minor' ),
	);

	/**
	 * Tests that, on a site with orders placed before the columns, the step adds them once with the approved statements, the orders keep NULL in them and read without tax, the head moves, and a second run sends no DDL.
	 *
	 * @since 0.2.0
	 */
	public function test_the_columns_are_added_once_to_a_site_with_older_orders(): void {
		$before = array( new PlatformBootstrapMigration(), new CreateOutboxMigration(), new CreateOrderTables(), new CreateOrderFieldValues() );

		$this->migrator( $before )->migrate( new MigrationRunOptions( 0 ) );

		$placed = $this->place( NewOrders::pricedTenPercentOff( true ) );

		// A site migrated before the columns were declared, its order placed then: no columns, no mode recorded.
		foreach ( self::ADDED as $table => $columns ) {
			$this->db->execute( 'ALTER TABLE %i ' . implode( ', ', array_map( static fn( string $column ): string => 'DROP COLUMN ' . $column, $columns ) ), $this->table( $table ) );
		}

		$this->db->execute( 'UPDATE %i SET tax_display_mode_snapshot = NULL', $this->table( OrderTables::ORDERS ) );
		$this->db->execute( 'UPDATE %i SET tax_display_mode = NULL', $this->table( OrderTables::TOTALS ) );

		$chain  = array_merge( $before, array( new AddOrderDisplayTotals() ) );
		$report = null;
		$log    = $this->captureQueries(
			function () use ( $chain, &$report ): void {
				$report = $this->migrator( $chain )->migrate( new MigrationRunOptions( 0 ) );
			}
		);

		fwrite( STDOUT, "\nThe display totals step sent:\n" . implode( "\n", $log->ofType( 'ALTER' )->sqls() ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The statements sent are printed for the report.

		$this->assertSame( array( AddOrderDisplayTotals::ID ), array_column( $report->applied(), 'id' ) );
		$this->assertSame( AddOrderDisplayTotals::ID, ( new MigrationsTableState( $this->db ) )->schemaHead() );
		$this->assertSame( $this->approved(), $log->ofType( 'ALTER' )->sqls(), 'Each column is added once, by the statement approved.' );
		$this->assertQueryCount( 0, $log->ofType( 'CREATE', 'DROP' ), 'CREATE and DROP statements of the step' );

		foreach ( array( OrderTables::orders(), OrderTables::lines(), OrderTables::totals() ) as $definition ) {
			$this->assertSame( array(), ( new SchemaVerifier( $this->db ) )->diff( $definition ), "{$definition->name()} matches its declaration exactly." );
		}

		foreach ( self::ADDED as $table => $columns ) {
			$this->assertSame( array( null ), array_values( array_unique( array_merge( ...array_map( 'array_values', $this->db->fetchAll( 'SELECT ' . implode( ', ', $columns ) . ' FROM %i', $this->table( $table ) ) ) ) ) ), "An order placed before keeps no figure in the new columns of {$table}." );
		}

		$view = $this->orders->findByUuid( $placed->uuid );

		$this->assertSame(
			array(
				'tax_display'    => 'excl',
				'subtotal_minor' => 5169,
				'discount_minor' => -518,
				'shipping_minor' => 499,
				'fee_minor'      => 0,
				'tax_minor'      => 1031,
				'total_minor'    => 6181,
			),
			$view->display->toArray(),
			'The order placed before reads without tax, from the net figures it keeps.'
		);
		$this->assertSame( array( 2998, 1653 ), array_map( static fn( $line ): int => $line->display->minorUnits(), $view->lines ), 'Each of its lines reads at the net it keeps after its discounts.' );

		$again = $this->captureQueries( fn() => $this->migrator( $chain )->migrate( new MigrationRunOptions( 0 ) ) );

		$this->assertQueryCount( 0, $again->ofType( 'CREATE', 'ALTER', 'DROP' ), 'DDL on a second run' );

		$rerun = $this->captureQueries( fn() => ( new AddOrderDisplayTotals() )->up( new SchemaOperations( $this->db, new DdlGenerator(), new SchemaVerifier( $this->db ) ) ) );

		$this->assertQueryCount( 0, $rerun->ofType( 'CREATE', 'ALTER', 'DROP' ), 'DDL when up() runs again on tables that have the columns' );
	}

	/**
	 * Tests that a site installed since has the columns from the order tables' own migration, and the step sends no DDL there.
	 *
	 * @since 0.2.0
	 */
	public function test_a_site_installed_since_sends_no_ddl(): void {
		$this->migrator( array( new PlatformBootstrapMigration(), new CreateOutboxMigration(), new CreateOrderTables() ) )->migrate( new MigrationRunOptions( 0 ) );

		$this->assertSame( array(), ( new SchemaVerifier( $this->db ) )->diff( OrderTables::lines() ), 'The order tables\' own migration creates the columns.' );

		$log = $this->captureQueries( fn() => ( new AddOrderDisplayTotals() )->up( new SchemaOperations( $this->db, new DdlGenerator(), new SchemaVerifier( $this->db ) ) ) );

		$this->assertQueryCount( 0, $log->ofType( 'CREATE', 'ALTER', 'DROP' ), 'DDL on a site that has the columns' );
	}

	/**
	 * Tests the step's place and what it declares: after the order field values' step, in the order module's contribution, the store not trading while it is outstanding; eighteen nullable financial columns, each saying what an older order holds.
	 *
	 * @since 0.2.0
	 */
	public function test_the_step_sorts_last_and_holds_the_store_until_done(): void {
		$migration = new AddOrderDisplayTotals();
		$ids       = array_map( static fn( Migration $registered ): string => $registered->id(), OwnedData::registry()->migrations() );
		$declared  = array();

		foreach ( $migration->tables() as $table ) {
			foreach ( $table->columns() as $column ) {
				if ( in_array( $column->name(), self::ADDED[ $table->name() ], true ) ) {
					$declared[ $table->name() . '.' . $column->name() ] = array( $column->type(), $column->nullable(), $column->classification(), str_ends_with( $column->note(), 'NULL for an order placed before it was kept.' ) );
				}
			}
		}

		$this->assertContains( AddOrderDisplayTotals::ID, $ids, 'The registry runs the step.' );
		$this->assertGreaterThan( CreateOrderFieldValues::ID, $migration->id(), 'The step sorts after every migration before it, so an earlier release\'s migrations stay a prefix.' );
		$this->assertGreaterThan( array_search( CreateOrderFieldValues::ID, $ids, true ), array_search( AddOrderDisplayTotals::ID, $ids, true ), 'The registry runs the step after the order field values\' step.' );
		$this->assertFalse( $migration->canOperateHalfApplied(), 'An order\'s placement names the columns, so the store waits for them.' );
		$this->assertEquals( array( OrderTables::orders(), OrderTables::lines(), OrderTables::totals() ), $migration->tables() );
		$this->assertCount( 18, $declared );
		$this->assertSame( array( array( 'bigint', true, Classification::Financial, true ) ), array_values( array_unique( $declared, SORT_REGULAR ) ) );
	}

	/**
	 * Returns the approved statements as this site sends them.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The statements.
	 */
	private function approved(): array {
		$bigint = $this->db->server()->reportsIntegerDisplayWidths() ? DdlGenerator::withDisplayWidth( 'bigint' ) : 'bigint';

		return array_map( fn( string $statement ): string => str_replace( array( '{prefix}', '{bigint}' ), array( $this->db->prefix(), $bigint ), $statement ), self::COLUMNS_DDL );
	}

	/**
	 * Builds a migrator in table lock mode that records its reports.
	 *
	 * @since 0.2.0
	 *
	 * @param Migration[] $migrations The chain.
	 * @return Migrator The migrator.
	 */
	private function migrator( array $migrations ): Migrator {
		return new Migrator( $this->db, new LockService( $this->db, LockMode::Table, $this->sleeper() ), new MigrationsTableState( $this->db ), $migrations, FrozenClock::at( '2026-11-28 12:00:00' ), $this->reporter() );
	}
}
