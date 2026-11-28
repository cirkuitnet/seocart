<?php
/**
 * Tests that the order's read answers the rows the one function built, declared once with the totals'
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Order;

use PHPUnit\Framework\TestCase;
use SEOCart\Order\Domain\AmountBasis;
use SEOCart\Order\Domain\FulfillmentStatus;
use SEOCart\Order\Domain\OrderChannel;
use SEOCart\Order\Domain\OrderDisplay;
use SEOCart\Order\Domain\OrderLineView;
use SEOCart\Order\Domain\OrderStatus;
use SEOCart\Order\Domain\OrderView;
use SEOCart\Order\Domain\PaymentStatus;
use SEOCart\Order\Interfaces\StoreApi\OrderStatusRead;
use SEOCart\Order\Interfaces\StoreApi\OrderStoreOperations;
use SEOCart\Pricing\Interfaces\TotalsFields;
use SEOCart\Support\Address;
use SEOCart\Support\Currency;
use SEOCart\Support\Locale;
use SEOCart\Support\Money;
use SEOCart\Support\Schema\FieldSpec;
use SEOCart\Support\TaxedMoney;
use SEOCart\Tests\Unit\Support\PhpSource;

/**
 * The read's `display` is the order's rows as OrderDisplay::of() built them, and each line's `line_display_minor` its figure among them; the read declares both through the totals' one declaration.
 *
 * The order is the gross-priced one of a cart in euros at 20 % tax with 10 % off: recorded with
 * tax, it is printed 62.03, -6.21, 5.99 and 61.81; with no mode recorded, as an order placed
 * before the figures with tax were kept, 51.69, -5.18, 4.99, 10.31 and 61.81.
 *
 * Planted violation, shown red and removed: in OrderStoreOperations::status(), declare the
 * `display` object's members a second time instead of calling TotalsFields::display(). The
 * declaration is then not the totals' one.
 *
 * @since 0.2.0
 */
final class OrderReadDisplayTest extends TestCase {

	/**
	 * Tests that the read's display is the function's rows, and its lines' figures the function's, with a mode recorded and without one.
	 *
	 * @since 0.2.0
	 */
	public function test_the_reads_display_is_the_one_functions_result(): void {
		foreach ( array( 'incl', null ) as $recorded ) {
			$built = self::built( $recorded );
			$read  = OrderStatusRead::statusOf( self::view( $built ) );

			$this->assertSame( $built['totals']->toArray(), $read['display'] );
			$this->assertSame( array_map( static fn( Money $figure ): int => $figure->minorUnits(), $built['lines'] ), array_column( $read['lines'], 'line_display_minor' ) );
		}

		$this->assertSame( array( 'incl', 6203, -621, 599, 0, 1031, 6181 ), array_values( self::built( 'incl' )['totals']->toArray() ) );
		$this->assertSame( array( 'excl', 5169, -518, 499, 0, 1031, 6181 ), array_values( self::built( null )['totals']->toArray() ) );
	}

	/**
	 * Tests that the read declares `display` and `line_display_minor` through the totals' declaration, and declares neither's members itself.
	 *
	 * @since 0.2.0
	 */
	public function test_the_read_declares_the_rows_once_with_the_totals(): void {
		$fields = self::byName( OrderStoreOperations::getStatus()->output()->fields() );
		$lines  = self::byName( $fields['lines']->fields() );
		$source = PhpSource::files( 'src/Order/Interfaces' )['src/Order/Interfaces/StoreApi/OrderStoreOperations.php'] ?? '';

		$this->assertSame( self::shape( TotalsFields::display( 'display', 'The rows.', static fn(): string => 'Display' )->fields() ), self::shape( $fields['display']->fields() ) );
		$this->assertSame( self::shape( array( TotalsFields::lineDisplay() ) ), self::shape( array( $lines['line_display_minor'] ) ) );
		$this->assertStringContainsString( 'TotalsFields::display(', $source );
		$this->assertStringNotContainsString( "'tax_display'", $source, 'The order\'s read declares the rows\' members a second time.' );
		$this->assertStringNotContainsString( "'line_display_minor'", $source, 'The order\'s read declares the line\'s figure a second time.' );
	}

	/**
	 * Builds the gross-priced order's rows and lines' figures through the one function.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $recorded The mode the order recorded, or null for an order that kept no figure with tax.
	 * @return array{totals: \SEOCart\Support\DisplayTotals, lines: list<Money>} The rows, and each line's figure.
	 */
	private static function built( ?string $recorded ): array {
		$kept  = null !== $recorded;
		$money = static fn( int $minor ): Money => Money::of( $minor, Currency::of( 'EUR' ) );
		$gross = static fn( int $minor ): ?Money => $kept ? $money( $minor ) : null;

		return OrderDisplay::of(
			$recorded,
			array(
				'subtotal' => array( $money( 5169 ), $gross( 6203 ) ),
				'discount' => array( $money( -518 ), $gross( -621 ) ),
				'shipping' => array( $money( 499 ), $gross( 599 ) ),
				'fees'     => array( $money( 0 ), $gross( 0 ) ),
			),
			$money( 1031 ),
			$money( 6181 ),
			array(
				array( $gross( 3332 ), $gross( 3998 ), new TaxedMoney( $money( 2998 ), $money( 600 ), $money( 3598 ) ) ),
				array( $gross( 1837 ), $gross( 2205 ), new TaxedMoney( $money( 1653 ), $money( 331 ), $money( 1984 ) ) ),
			)
		);
	}

	/**
	 * Builds the order's view around rows and lines' figures.
	 *
	 * @since 0.2.0
	 *
	 * @param array $built The rows and each line's figure.
	 * @return OrderView The view.
	 *
	 * @phpstan-param array{totals: \SEOCart\Support\DisplayTotals, lines: list<Money>} $built
	 */
	private static function view( array $built ): OrderView {
		$eur   = Currency::of( 'EUR' );
		$zero  = Money::zero( $eur );
		$lines = array();

		foreach ( $built['lines'] as $index => $figure ) {
			$lines[] = new OrderLineView( '0192a4b3-7c5d-7e8f-9a0b-1c2d3e4f5a6' . $index, 'SKU-' . $index, 'Line ' . $index, '', 1, AmountBasis::Gross, $zero, $zero, $zero, TaxedMoney::zero( $eur ), $zero, array(), $figure );
		}

		return new OrderView( '0192a4b3-7c5d-7e8f-9a0b-1c2d3e4f5a6b', '000042', OrderStatus::PendingPayment, PaymentStatus::Unpaid, FulfillmentStatus::Unfulfilled, OrderChannel::Storefront, $eur, Locale::of( 'de_DE' ), 'jane.doe@example.com', null, $zero, $zero, $zero, $zero, $zero, $built['totals']->total, $zero, $zero, $zero, new \DateTimeImmutable( '2026-11-28 12:00:00', new \DateTimeZone( 'UTC' ) ), $lines, new Address( 'DE' ), null, $built['totals'] );
	}

	/**
	 * Returns the fields' names, types and descriptions, in order.
	 *
	 * @since 0.2.0
	 *
	 * @param FieldSpec[] $fields The fields.
	 * @return list<array{string, string, string}> Each field's shape.
	 *
	 * @phpstan-param list<FieldSpec> $fields
	 */
	private static function shape( array $fields ): array {
		return array_map( static fn( FieldSpec $field ): array => array( $field->name(), $field->type()->name, $field->description() ), $fields );
	}

	/**
	 * Indexes fields by name.
	 *
	 * @since 0.2.0
	 *
	 * @param FieldSpec[] $fields The fields.
	 * @return array<string, FieldSpec> The fields, by name.
	 *
	 * @phpstan-param list<FieldSpec> $fields
	 */
	private static function byName( array $fields ): array {
		$named = array();

		foreach ( $fields as $field ) {
			$named[ $field->name() ] = $field;
		}

		return $named;
	}
}
