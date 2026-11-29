<?php
/**
 * Tests that a message's summary prints the rows and line figures its order is shown with, and that they add up
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\Composers\OrderReceived;
use SEOCart\Notification\Application\Composers\StaffNewOrder;
use SEOCart\Notification\Domain\Summary;
use SEOCart\Notification\Domain\SummaryLine;
use SEOCart\Notification\Domain\SummaryRow;
use SEOCart\Order\Application\Orders;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Platform\Localization\MoneyFormat;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- The summaries are printed for the report.

/**
 * Two placed orders of the same cart, its prices entered once without tax and once with it, each with 10 % off, and the summary both messages print of each.
 *
 * The cart is 19.99 x 2 and 7.35 x 3, placed through the checkout with a code worth 10 % off and
 * the stub's flat shipping, at the fixed rate of the test's tax quoter. The net-priced order is
 * shown without tax: its lines, the subtotal, the discount, the shipping, a tax row and the total.
 * The gross-priced one is shown with tax: the same rows with their tax, the total, and the tax it
 * includes in a sentence under it. The test reads each printed figure back as minor units and adds
 * them up; the summary adds and decides nothing, and prints the order's own display.
 *
 * Planted violations, each shown red and removed:
 *
 * - in OrderSummaries::summary(), print each line's `lineTotal` rather than its display: the lines
 *   no longer add up to the subtotal;
 * - in OrderSummaries::summary(), print the order's kept `subtotal` rather than its display's: the
 *   gross-priced order's rows no longer add up to its total;
 * - in OrderSummaries::summary(), choose the layout by the lines' entry rather than the display's
 *   mode: the gross-priced order recorded without tax is printed with it.
 *
 * @since 0.2.0
 */
final class SummaryFiguresTest extends NotificationTestCase {

	/**
	 * Tests that each order's lines add up to its printed subtotal and its rows to its printed total, both messages alike, without tax for the net-priced order and with it for the gross-priced one.
	 *
	 * @since 0.2.0
	 */
	public function test_the_printed_lines_and_rows_add_up_on_either_basis(): void {
		$report = array();

		foreach ( array(
			'net'   => false,
			'gross' => true,
		) as $basis => $gross ) {
			$order   = $this->placeDiscounted( $gross, 'TEN' . strtoupper( $basis ) );
			$display = $this->kernel->get( Orders::class )->findByUuid( $order['uuid'] )->display;

			$this->assertSame( $gross ? 'incl' : 'excl', $display->mode->value, 'The order is shown as its prices were entered.' );
			$this->assertLessThan( 0, $display->discount->minorUnits(), 'The order has its discount.' );

			$customer = $this->kernel->get( OrderReceived::class )->draft( $order['id'], null )->write( 'en_US' )->summary;
			$staff    = $this->kernel->get( StaffNewOrder::class )->draft( $order['id'], null )->write( 'en_US' )->summary;

			$this->assertNotNull( $customer );
			$this->assertNotNull( $staff );

			foreach ( array(
				'customer' => $customer,
				'staff'    => $staff,
			) as $reader => $summary ) {
				$rows  = self::rows( $summary );
				$lines = array_map( static fn( SummaryLine $line ): int => self::minor( $line->total ), $summary->lines );

				$this->assertSame( $gross ? array( 'Subtotal', 'Discount', 'Shipping', 'Total' ) : array( 'Subtotal', 'Discount', 'Shipping', 'Tax', 'Total' ), array_keys( $rows ), "The {$basis}-priced order's {$reader} summary prints the rows of its mode." );
				$this->assertSame( $rows['Subtotal'], array_sum( $lines ), "The {$basis}-priced order's printed lines add up to its printed subtotal." );
				$this->assertSame( $rows['Total'], $rows['Subtotal'] + $rows['Discount'] + $rows['Shipping'] + ( $rows['Tax'] ?? 0 ), "The {$basis}-priced order's printed rows add up to its printed total." );
				$this->assertSame( $gross ? sprintf( 'Includes %s tax', MoneyFormat::text( $display->tax, 'en_US' ) ) : null, $summary->taxNote, 'The tax is a sentence under the total with tax, and a row without it.' );
				$this->assertSame( MoneyFormat::text( $display->total, 'en_US' ), self::printed( $summary, 'Total' ), 'The total printed is the display\'s.' );
			}

			$report[] = sprintf(
				'%s-priced, shown %s: lines %s; %s%s',
				$basis,
				$display->mode->value,
				implode( ' + ', array_map( static fn( SummaryLine $line ): string => $line->total, $customer->lines ) ),
				implode( ', ', array_map( static fn( SummaryRow $row ): string => $row->label . ' ' . $row->value, $customer->totals ) ),
				null === $customer->taxNote ? '' : '; ' . $customer->taxNote
			);
		}

		fwrite( STDOUT, "\nThe summaries of a discounted order, priced net and priced gross:\n  " . implode( "\n  ", $report ) . "\n" );
	}

	/**
	 * Tests that the layout follows the mode the order recorded, not the basis its prices were entered on.
	 *
	 * @since 0.2.0
	 */
	public function test_the_layout_follows_the_recorded_mode(): void {
		$order = $this->placeDiscounted( true, 'TENMODE' );

		$this->db->execute( "UPDATE %i SET tax_display_mode_snapshot = 'excl' WHERE id = %d", $this->db->table( OrderTables::ORDERS ), $order['id'] );
		$this->db->execute( "UPDATE %i SET tax_display_mode = 'excl' WHERE order_id = %d", $this->db->table( OrderTables::TOTALS ), $order['id'] );

		$summary = $this->kernel->get( OrderReceived::class )->draft( $order['id'], null )->write( 'en_US' )->summary;

		$this->assertNotNull( $summary );

		$rows  = self::rows( $summary );
		$lines = array_map( static fn( SummaryLine $line ): int => self::minor( $line->total ), $summary->lines );

		$this->assertSame( array( 'Subtotal', 'Discount', 'Shipping', 'Tax', 'Total' ), array_keys( $rows ), 'A gross-priced order recorded without tax is printed without tax.' );
		$this->assertNull( $summary->taxNote );
		$this->assertSame( $rows['Subtotal'], array_sum( $lines ) );
		$this->assertSame( $rows['Total'], $rows['Subtotal'] + $rows['Discount'] + $rows['Shipping'] + $rows['Tax'] );
	}

	/**
	 * Places 19.99 x 2 and 7.35 x 3 with a code worth 10 % off, its prices entered without tax or with it.
	 *
	 * @since 0.2.0
	 *
	 * @param bool   $gross Whether the prices are entered with tax.
	 * @param string $code  The code, planted here.
	 * @return array{id: int, uuid: string, number: string} The order.
	 */
	private function placeDiscounted( bool $gross, string $code ): array {
		$mug = $this->sellable( 5, 1999, 'Mug' );
		$tee = $this->sellable( 5, 735, 'Tee' );

		if ( $gross ) {
			$this->db->execute( "UPDATE %i SET amount_basis = 'gross' WHERE variant_id IN ( %d, %d )", $this->db->table( 'variant_prices' ), $mug, $tee );
		}

		$this->plantPromotion(
			$code,
			array(
				'effect_kind'                 => 'percent',
				'effect_percent_micropercent' => 10000000,
			)
		);
		$this->readyCart(
			array(
				$mug => 2,
				$tee => 3,
			),
			array( $code )
		);

		$answer = $this->freshPlacement()->place( $this->placeInput( 'attempt-' . $code ), self::guest() );

		$this->assertSame( 'approved', $answer['outcome'] ?? null, 'The order was placed: ' . (string) wp_json_encode( $answer ) );

		return $this->order( (string) $answer['order_uuid'] );
	}

	/**
	 * Returns the totals rows printed, as minor units by label.
	 *
	 * @since 0.2.0
	 *
	 * @param Summary $summary The summary.
	 * @return array<string, int> The rows.
	 */
	private static function rows( Summary $summary ): array {
		$rows = array();

		foreach ( $summary->totals as $row ) {
			$rows[ $row->label ] = self::minor( $row->value );
		}

		return $rows;
	}

	/**
	 * Returns a totals row as printed.
	 *
	 * @since 0.2.0
	 *
	 * @param Summary $summary The summary.
	 * @param string  $label   The row's label.
	 * @return string|null The row's value, or null for no such row.
	 */
	private static function printed( Summary $summary, string $label ): ?string {
		foreach ( $summary->totals as $row ) {
			if ( $label === $row->label ) {
				return $row->value;
			}
		}

		return null;
	}

	/**
	 * Reads a figure as en_US prints a dollar amount back as minor units: its digits, negative when it starts with a minus sign.
	 *
	 * @since 0.2.0
	 *
	 * @param string $printed The figure, such as -$6.21.
	 * @return int The minor units.
	 */
	private static function minor( string $printed ): int {
		$digits = (int) preg_replace( '/\D/', '', $printed );

		return 1 === preg_match( '/^\s*[-\x{2212}]/u', $printed ) ? -$digits : $digits;
	}
}
