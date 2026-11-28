<?php
/**
 * Tests that building the operation registry calls nothing, reads nothing and translates nothing (DRY rule 12)
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Unit\Application\Operations;

use PHPUnit\Framework\TestCase;
use SEOCart\Tests\Fixtures\Operations\FixtureStockOperation;

/**
 * Declarations are data: the whole registry builds, and compiles, with WordPress stubbed out.
 *
 * The registry is built in a fresh PHP process by tests/Support/declarations-probe.php, where every
 * global function of the WordPress stubs is a counter, `$wpdb` records any use, and every file the
 * process opens is recorded. Building the production registry and the fixture operation, and
 * compiling each into every dialect, must then:
 *
 * - call no WordPress function at all, gettext included (each one is counted by name);
 * - touch `$wpdb` in no way;
 * - open no file but the class files of the declaration mechanism, the capability declaration, the
 *   stock adjustment's declaration with the two enums it reads, the location operations'
 *   declarations with the backorder policies, the pickup keys and the days of pickup hours they
 *   state, the cart's declarations with the
 *   error catalogs, the two domain classes whose limits they state and the unavailable line whose
 *   reasons they list, the caps on refused promotion
 *   codes and on currency switches, and the declared shape of totals with the enums it lists, the
 *   checkout's declarations with their error catalog, the address document whose fields they state,
 *   the built-in checkout fields the address is compiled from, with the contract types they are
 *   declared with and the carriers they name, the staff's checkout operations with the checkout
 *   settings whose limits they state, the order limits whose verdicts and bases the session write
 *   lists, the details whose method key they bound and the payment gateway descriptor whose id length
 *   bounds the payment method, the next action whose types and bounds the placement states, the
 *   refund caps' settings with the payment error catalog their check names, the store's mail
 *   settings with their error catalog and the catalogue of messages whose switches they are built
 *   from, with the definition and the reader it states, the refund's
 *   declaration with the reasons it lists, the capture's and the void's
 *   with the void reasons, the payment states and the outcomes they list, the product listing's
 *   declaration with the catalog's error catalog, the post binding whose locale length it bounds,
 *   the search whose words and order it states and the stock summaries it lists, and the fixture —
 *   no service, no container, no kernel, no database layer.
 *
 * The probe can also add an operation whose factory translates a string, reads an option and reads
 * a file; the second test runs it that way and requires each of the three to be reported, so a
 * probe that counts nothing cannot pass for a clean registry.
 *
 * @group contract
 *
 * @since 0.1.0
 */
final class DeclarationsAreDataTest extends TestCase {

	/**
	 * The only files the build may open: the class files these directories hold, and these class files.
	 *
	 * The inventory module keeps its services beside its declarations, so its declaration files are
	 * listed one by one: a declaration that loads the stock service or the stock repository is
	 * reported, not allowed with its directory. So are the order module's: the status read's and
	 * the list's declaration, its error catalog and the enums they list, the declared members of an
	 * order's checkout field value and the value whose label length they bound, never a service or
	 * the policy.
	 *
	 * Planted violation: in InventoryOperations::adjustStock(), call class_exists( StockService::class ).
	 * The first test reports that the build opened src/Inventory/Application/StockService.php.
	 *
	 * @since 0.1.0
	 *
	 * @var list<string>
	 */
	private const CLASS_DIRECTORIES = array(
		'src/Support/',
		'src/Application/Operations/',
		'src/Platform/Authorization/',
		'src/Platform/Settings/',
		'src/Platform/Secrets/',
		'src/Inventory/Application/InventoryOperations.php',
		'src/Inventory/Application/InventoryError.php',
		'src/Inventory/Application/InventorySettings.php',
		'src/Inventory/Domain/Routing/FulfilmentMode.php',
		'src/Inventory/Domain/LedgerReason.php',
		'src/Inventory/Application/LocationOperations.php',
		'src/Inventory/Domain/BackorderPolicy.php',
		'src/Inventory/Domain/LocationDetails.php',
		'src/Inventory/Domain/PickupHours.php',
		'src/Inventory/Application/TransferOperations.php',
		'src/Inventory/Domain/TransferKind.php',
		'src/Inventory/Domain/TransferState.php',
		'src/Cart/Interfaces/StoreApi/StoreOperations.php',
		'src/Cart/Interfaces/StoreApi/StoreRequestPolicy.php',
		'src/Cart/Interfaces/StoreApi/CartOperations.php',
		'src/Cart/Application/CartError.php',
		'src/Cart/Application/StoreApiError.php',
		'src/Cart/Application/PromotionCodeLimits.php',
		'src/Cart/Application/CurrencyChangeLimit.php',
		'src/Promotion/Application/PromotionError.php',
		'src/Cart/Domain/Cart.php',
		'src/Cart/Domain/CartLine.php',
		'src/Cart/Domain/UnavailableLine.php',
		'src/Checkout/Interfaces/StoreApi/CheckoutOperations.php',
		'src/Checkout/Domain/CheckoutError.php',
		'src/Checkout/Domain/AccountsAtCheckout.php',
		'src/Checkout/Domain/AddressDocument.php',
		'src/Checkout/Domain/CheckoutDetails.php',
		'src/Checkout/Domain/IdempotencyClaim.php',
		'src/Checkout/Domain/PlacementOutcome.php',
		'src/Checkout/Domain/Fields/BuiltInFields.php',
		'src/Checkout/Domain/Fields/Carrier.php',
		'src/Checkout/Application/CheckoutSettings.php',
		'src/Checkout/Application/OrderLimits.php',
		'src/Checkout/Interfaces/Rest/CheckoutSettingsOperations.php',
		'src/Contracts/Checkout/',
		'src/Contracts/Payment/GatewayDescriptor.php',
		'src/Contracts/Payment/NextAction.php',
		'src/Payment/Application/RefundCapSettings.php',
		'src/Payment/Application/PaymentError.php',
		'src/Payment/Application/PaymentOperations.php',
		'src/Payment/Application/ClaimStatement.php',
		'src/Payment/Application/SettledClaim.php',
		'src/Payment/Domain/Refund/RefundReason.php',
		'src/Payment/Domain/VoidReason.php',
		'src/Payment/Domain/IntentStatus.php',
		'src/Payment/Domain/ApplicationKind.php',
		'src/Notification/Application/NotificationSettings.php',
		'src/Notification/Application/NotificationError.php',
		'src/Notification/Application/MessageCatalogue.php',
		'src/Notification/Application/MessageDefinition.php',
		'src/Notification/Domain/Audience.php',
		'src/Pricing/Interfaces/TotalsFields.php',
		'src/Pricing/Application/UnpricedLine.php',
		'src/Pricing/Domain/PricingError.php',
		'src/Pricing/Domain/AmountBasis.php',
		'src/Pricing/Domain/AdjustmentBase.php',
		'src/Pricing/Domain/PriceSource.php',
		'src/Pricing/Domain/Totals/AdjustmentScope.php',
		'src/Pricing/Domain/Totals/AdjustmentType.php',
		'src/Tax/Domain/CrossZonePolicy.php',
		'src/Tax/Domain/TaxRoundingMode.php',
		'src/Order/Interfaces/StoreApi/OrderStoreOperations.php',
		'src/Order/Application/OrderError.php',
		'src/Order/Application/OrderOperations.php',
		'src/Order/Application/OrderFieldValueFields.php',
		'src/Order/Domain/OrderFieldValue.php',
		'src/Order/Domain/OrderStatus.php',
		'src/Order/Domain/PaymentStatus.php',
		'src/Order/Domain/FulfillmentStatus.php',
		'src/Order/Domain/AmountBasis.php',
		'src/Platform/RateLimiter/RateLimit.php',
		'src/Catalog/Interfaces/StoreApi/CatalogOperations.php',
		'src/Catalog/Domain/CatalogError.php',
		'src/Catalog/Domain/ProductPostBinding.php',
		'src/Catalog/Application/Search/SearchQuery.php',
		'src/Catalog/Application/Projection/StockSummary.php',
		'tests/Fixtures/Operations/',
	);

	/**
	 * Tests that the production registry and the fixture build and compile without calling or reading anything.
	 *
	 * @since 0.1.0
	 */
	public function test_the_registry_builds_with_wordpress_stubbed_out_and_touches_nothing(): void {
		$probe = self::probe( false );

		$this->assertContains( FixtureStockOperation::ID, $probe['operations'], 'The probe did not build the fixture, so its clean result would prove nothing.' );
		$this->assertGreaterThan( 3000, $probe['wordpress_functions'], 'The probe counted too few WordPress functions: the stubs were not read.' );
		$this->assertNotSame( array(), $probe['files_opened'], 'The probe recorded no file at all, not even the class files it loaded: the recording is broken.' );
		$this->assertSame( array(), self::problems( $probe ), "Building the operation registry is not pure data:\n  " . implode( "\n  ", self::problems( $probe ) ) . "\n" );
	}

	/**
	 * Tests that the probe reports a factory that translates, reads an option and reads a file.
	 *
	 * @since 0.1.0
	 */
	public function test_the_probe_reports_a_factory_that_calls_wordpress_or_reads_a_file(): void {
		$problems = self::problems( self::probe( true ) );

		$this->assertContains( 'called the WordPress function __() 1 time(s)', $problems );
		$this->assertContains( 'called the WordPress function get_option() 1 time(s)', $problems );
		$this->assertContains( 'opened composer.json', $problems );
	}

	/**
	 * Runs the probe in a fresh PHP process.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $with_planted_factory Whether to add the planted operation.
	 * @return array{operations: list<string>, wordpress_functions: int, wordpress_calls: array<string, int>, wpdb: list<string>, files_opened: list<string>} What the probe recorded.
	 */
	private static function probe( bool $with_planted_factory ): array {
		$command = array( PHP_BINARY, dirname( __DIR__, 3 ) . '/Support/declarations-probe.php' );

		if ( $with_planted_factory ) {
			$command[] = '--with-planted-factory';
		}

		$process = proc_open(
			$command,
			array(
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);

		self::assertIsResource( $process, 'The probe could not be started.' );

		$output = (string) stream_get_contents( $pipes[1] );
		$errors = (string) stream_get_contents( $pipes[2] );

		fclose( $pipes[1] );
		fclose( $pipes[2] );

		$status = proc_close( $process );

		self::assertSame( 0, $status, "The probe failed:\n" . $errors . $output );

		$probe = json_decode( $output, true );

		self::assertIsArray( $probe, "The probe printed no JSON:\n" . $output . $errors );

		return $probe;
	}

	/**
	 * Lists everything a probe recorded that a pure build would not do.
	 *
	 * @since 0.1.0
	 *
	 * @param array{operations: list<string>, wordpress_functions: int, wordpress_calls: array<string, int>, wpdb: list<string>, files_opened: list<string>} $probe What the probe recorded.
	 * @return list<string> The problems, empty for a pure build.
	 */
	private static function problems( array $probe ): array {
		$problems = array();

		foreach ( $probe['wordpress_calls'] as $function => $count ) {
			$problems[] = 'called the WordPress function ' . $function . '() ' . $count . ' time(s)';
		}

		foreach ( $probe['wpdb'] as $use ) {
			$problems[] = 'used $wpdb' . $use;
		}

		foreach ( $probe['files_opened'] as $file ) {
			$allowed = str_ends_with( $file, '.php' ) && array() !== array_filter(
				self::CLASS_DIRECTORIES,
				static fn( string $directory ): bool => str_starts_with( $file, $directory )
			);

			if ( ! $allowed ) {
				$problems[] = 'opened ' . $file;
			}
		}

		return $problems;
	}
}
