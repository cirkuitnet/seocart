<?php
/**
 * Tests the rows an order is read back with: on the basis it recorded, adding up, and without tax for an order that kept no figure with tax
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Order;

use SEOCart\Order\Domain\OrderView;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Tests\Support\Order\NewOrders;
use SEOCart\Tests\Support\Order\OrderTestCase;

/**
 * Two orders of the same cart, its prices entered once without tax and once with it, priced by the calculation and placed, read back with rows that add up on the basis each recorded.
 *
 * The cart is a shopper's in Germany, in euros: 19.99 x 2 and 7.35 x 3 at 20 % tax, 10 % off,
 * shipping 4.99 without tax. The net-priced order is shown without tax and the gross-priced one
 * with it, its shipping row 5.99; the same documents recorded the other way are shown the other
 * way, from the same kept figures. An order with no recorded mode, or with no figure with tax,
 * is shown without tax from its net totals, each line at its net after discounts. The test adds
 * the figures up to check the sums; nothing under src/ does.
 *
 * Planted violations, each shown red and removed:
 * - in OrderDocument::snapshot(), copy `shippingTotal` into the shipping row with tax: the
 *   gross-priced order's rows with tax no longer add up, and its read is refused;
 * - in OrderDocument::snapshot(), record `taxDisplayMode: null`: the gross-priced order reads
 *   without tax;
 * - in MysqlOrderRepository::display(), take the mode from the lines' entry rather than the
 *   record: the orders recorded the other way read as their prices were entered;
 * - in OrderDisplay::of(), drop the fallback: the two orders without figures with tax cannot be
 *   read.
 *
 * @since 0.2.0
 */
final class OrderDisplayTotalsTest extends OrderTestCase {

	/**
	 * Tests that each order is read with the rows of its recorded mode, its lines adding up to its subtotal row and its rows to its total, and keeps both figures of every row and line.
	 *
	 * @since 0.2.0
	 */
	public function test_each_order_reads_back_on_the_basis_it_recorded(): void {
		$net   = $this->place( NewOrders::pricedTenPercentOff( false ) );
		$gross = $this->place( NewOrders::pricedTenPercentOff( true ) );

		$this->assertShown( $net->uuid, 'excl', array( 3998, 2205 ), array( 6203, -621, 499, 0, 1217, 7298 ) );
		$this->assertShown( $gross->uuid, 'incl', array( 3998, 2205 ), array( 6203, -621, 599, 0, 1031, 6181 ) );

		$this->assertSame( array( 'excl', '7444', '-745', '599', '0' ), $this->kept( $net->id ), 'The net-priced order keeps its rows with tax.' );
		$this->assertSame( array( 'incl', '6203', '-621', '599', '0' ), $this->kept( $gross->id ), 'The gross-priced order keeps its rows with tax.' );
		$this->assertSame( array( array( '3998', '4798' ), array( '2205', '2646' ) ), $this->keptLines( $net->id ), 'Each net-priced line keeps itself before its discounts, without tax and with it.' );
		$this->assertSame( array( array( '3332', '3998' ), array( '1837', '2205' ) ), $this->keptLines( $gross->id ), 'Each gross-priced line keeps itself before its discounts, without tax and with it.' );
	}

	/**
	 * Tests that the mode an order recorded decides its rows, whatever basis its prices were entered in.
	 *
	 * The mode is set on each document, as a market's or a customer group's choice would set it.
	 *
	 * @since 0.2.0
	 */
	public function test_an_order_recorded_the_other_way_reads_the_other_way(): void {
		$gross = $this->place( NewOrders::withTaxDisplay( NewOrders::pricedTenPercentOff( true ), 'excl' ) );
		$net   = $this->place( NewOrders::withTaxDisplay( NewOrders::pricedTenPercentOff( false ), 'incl' ) );

		$this->assertShown( $gross->uuid, 'excl', array( 3332, 1837 ), array( 5169, -518, 499, 0, 1031, 6181 ) );
		$this->assertShown( $net->uuid, 'incl', array( 4798, 2646 ), array( 7444, -745, 599, 0, 1217, 7298 ) );
	}

	/**
	 * Tests that an order that recorded no mode and kept no figure with tax, as one placed before they were kept, reads without tax from its net totals, each line at its net after discounts.
	 *
	 * @since 0.2.0
	 */
	public function test_an_order_without_a_mode_or_figures_with_tax_reads_without_tax(): void {
		$order = $this->place( NewOrders::pricedTenPercentOff( true ) );

		$this->forgetFiguresWithTax( $order->id, true );

		$this->assertShown( $order->uuid, 'excl', array( 2998, 1653 ), array( 5169, -518, 499, 0, 1031, 6181 ), false );
	}

	/**
	 * Tests that an order that recorded its mode but kept no figure with tax reads without tax too: no row is read as zero.
	 *
	 * @since 0.2.0
	 */
	public function test_an_order_with_its_mode_and_no_figures_with_tax_reads_without_tax(): void {
		$order = $this->place( NewOrders::pricedTenPercentOff( true ) );

		$this->forgetFiguresWithTax( $order->id, false );

		$this->assertShown( $order->uuid, 'excl', array( 2998, 1653 ), array( 5169, -518, 499, 0, 1031, 6181 ), false );
	}

	/**
	 * Asserts the rows and the lines' figures an order is read with, and that they add up.
	 *
	 * @since 0.2.0
	 *
	 * @param string $uuid            The order.
	 * @param string $mode            The mode it is shown in.
	 * @param int[]  $lines           Each line's figure, in order.
	 * @param int[]  $rows            The subtotal, discount, shipping, fee, tax and total rows.
	 * @param bool   $linesAreSubtotal Optional. Whether the lines add up to the subtotal row, as they do on an order that
	 *                                 keeps them before discounts. Default true.
	 *
	 * @phpstan-param list<int> $lines
	 * @phpstan-param list<int> $rows
	 */
	private function assertShown( string $uuid, string $mode, array $lines, array $rows, bool $linesAreSubtotal = true ): void {
		$view = $this->orders->findByUuid( $uuid );

		$this->assertInstanceOf( OrderView::class, $view );

		$shown = $view->display->toArray();

		$this->assertSame( array_combine( array( 'tax_display', 'subtotal_minor', 'discount_minor', 'shipping_minor', 'fee_minor', 'tax_minor', 'total_minor' ), array_merge( array( $mode ), $rows ) ), $shown );
		$this->assertSame( $lines, array_map( static fn( $line ): int => $line->display->minorUnits(), $view->lines ) );
		$this->assertSame( $view->grandTotal->minorUnits(), $shown['total_minor'] );

		$sum = $shown['subtotal_minor'] + $shown['discount_minor'] + $shown['shipping_minor'] + $shown['fee_minor'];

		$this->assertSame( $shown['total_minor'], 'excl' === $mode ? $sum + $shown['tax_minor'] : $sum, 'The rows add up to the total.' );
		$this->assertSame( $linesAreSubtotal ? $shown['subtotal_minor'] : $shown['subtotal_minor'] + $shown['discount_minor'], array_sum( $lines ), 'The lines add up to the subtotal row, or, kept after their discounts, to the subtotal less the discounts.' );
	}

	/**
	 * Empties an order's figures with tax, as an order placed before they were kept has none, and its mode too when asked.
	 *
	 * @since 0.2.0
	 *
	 * @param int  $orderId    The order.
	 * @param bool $forgetMode Whether the order recorded no mode either.
	 */
	private function forgetFiguresWithTax( int $orderId, bool $forgetMode ): void {
		$figures = 'subtotal_gross_minor = NULL, discount_total_gross_minor = NULL, shipping_total_gross_minor = NULL, fee_total_gross_minor = NULL, '
			. 'base_subtotal_gross_minor = NULL, base_discount_total_gross_minor = NULL, base_shipping_total_gross_minor = NULL, base_fee_total_gross_minor = NULL';

		$this->db->execute( 'UPDATE %i SET ' . $figures . ( $forgetMode ? ', tax_display_mode_snapshot = NULL' : '' ) . ' WHERE id = %d', $this->table( OrderTables::ORDERS ), $orderId );
		$this->db->execute( 'UPDATE %i SET ' . $figures . ( $forgetMode ? ', tax_display_mode = NULL' : '' ) . ' WHERE order_id = %d', $this->table( OrderTables::TOTALS ), $orderId );
		$this->db->execute( 'UPDATE %i SET line_subtotal_net_minor = NULL, line_subtotal_gross_minor = NULL WHERE order_id = %d', $this->table( OrderTables::LINES ), $orderId );
	}

	/**
	 * Returns what an order's row keeps of its mode and its rows with tax, and checks that its totals snapshot keeps the same.
	 *
	 * @since 0.2.0
	 *
	 * @param int $orderId The order.
	 * @return list<string|null> The mode, then the subtotal, discount, shipping and fee rows with tax.
	 */
	private function kept( int $orderId ): array {
		$columns = 'subtotal_gross_minor, discount_total_gross_minor, shipping_total_gross_minor, fee_total_gross_minor';
		$order   = $this->db->fetchRow( 'SELECT tax_display_mode_snapshot, ' . $columns . ' FROM %i WHERE id = %d', $this->table( OrderTables::ORDERS ), $orderId );
		$totals  = $this->db->fetchRow( 'SELECT tax_display_mode, ' . $columns . ' FROM %i WHERE order_id = %d', $this->table( OrderTables::TOTALS ), $orderId );

		$this->assertSame( array_values( (array) $order ), array_values( (array) $totals ), 'The order and its totals snapshot keep the same mode and rows.' );

		return array_values( (array) $order );
	}

	/**
	 * Returns what each of an order's lines keeps of itself before its discounts.
	 *
	 * @since 0.2.0
	 *
	 * @param int $orderId The order.
	 * @return list<list<string|null>> Each line's figures without tax and with it, in order.
	 */
	private function keptLines( int $orderId ): array {
		return array_map( 'array_values', $this->db->fetchAll( 'SELECT line_subtotal_net_minor, line_subtotal_gross_minor FROM %i WHERE order_id = %d ORDER BY sort_order', $this->table( OrderTables::LINES ), $orderId ) );
	}
}
