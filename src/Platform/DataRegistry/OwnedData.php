<?php
/**
 * OwnedData: the production list of what each module owns in a site
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Platform\DataRegistry;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Cart\Infrastructure\CartTables;
use SEOCart\Cart\Infrastructure\Migrations\CreateCartTables;
use SEOCart\Catalog\Infrastructure\CatalogTables;
use SEOCart\Catalog\Infrastructure\Migrations\AddProductOptions;
use SEOCart\Catalog\Infrastructure\Migrations\CreateCatalogTables;
use SEOCart\Catalog\Infrastructure\Migrations\CreatePriceProjections;
use SEOCart\Catalog\Infrastructure\Migrations\CreateSearchIndex;
use SEOCart\Checkout\Infrastructure\CheckoutTables;
use SEOCart\Checkout\Infrastructure\Migrations\AddSessionFieldValues;
use SEOCart\Checkout\Infrastructure\Migrations\CreateCheckoutTables;
use SEOCart\Customer\Infrastructure\CustomerTables;
use SEOCart\Customer\Infrastructure\Migrations\CreateCustomers;
use SEOCart\Inventory\Infrastructure\InventoryTables;
use SEOCart\Inventory\Infrastructure\Migrations\AddLocations;
use SEOCart\Inventory\Infrastructure\Migrations\CreateStockTablesMigration;
use SEOCart\Inventory\Infrastructure\Migrations\RekeyStockByLocation;
use SEOCart\Inventory\Infrastructure\Migrations\SeedDefaultLocation;
use SEOCart\Notification\Infrastructure\Migrations\CreateNotificationLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Order\Infrastructure\Migrations\AddFulfilmentLocation;
use SEOCart\Order\Infrastructure\Migrations\AddMoneyReconciliation;
use SEOCart\Order\Infrastructure\Migrations\AddOrderCustomerIndex;
use SEOCart\Order\Infrastructure\Migrations\AddOrderDisplayTotals;
use SEOCart\Order\Infrastructure\Migrations\AddOrderEventReference;
use SEOCart\Order\Infrastructure\Migrations\AddOrderRoutingSnapshot;
use SEOCart\Order\Infrastructure\Migrations\AddOrderStatusIndex;
use SEOCart\Order\Infrastructure\Migrations\CreateOrderFieldValues;
use SEOCart\Order\Infrastructure\Migrations\CreateOrderTables;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Payment\Application\GatewaySettingsDeclaration;
use SEOCart\Payment\Infrastructure\Migrations\AddIntentMode;
use SEOCart\Payment\Infrastructure\Migrations\AddRefundClaimRequest;
use SEOCart\Payment\Infrastructure\Migrations\AddRefundClaimSettlement;
use SEOCart\Payment\Infrastructure\Migrations\CreateOfflinePayments;
use SEOCart\Payment\Infrastructure\Migrations\CreatePaymentTables;
use SEOCart\Payment\Infrastructure\Migrations\CreateRefundClaimTable;
use SEOCart\Payment\Infrastructure\Migrations\CreateRefundTables;
use SEOCart\Payment\Infrastructure\Migrations\CanonicalizeProviderReferences;
use SEOCart\Payment\Infrastructure\Migrations\CreateWebhookReceipts;
use SEOCart\Payment\Infrastructure\Migrations\KeyLedgerByOutcome;
use SEOCart\Payment\Infrastructure\PaymentTables;
use SEOCart\Payment\Infrastructure\RefundClaimTables;
use SEOCart\Payment\Infrastructure\RefundTables;
use SEOCart\Payment\Infrastructure\WebhookReceiptTables;
use SEOCart\Platform\Authorization\CapabilityDeclaration;
use SEOCart\Platform\Database\Migrations\PlatformBootstrapMigration;
use SEOCart\Platform\Database\Schema\Classification;
use SEOCart\Platform\Database\Schema\PlatformTables;
use SEOCart\Platform\Events\Migrations\CreateOutboxMigration;
use SEOCart\Platform\Events\OutboxTable;
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Platform\Kernel\BootOption;
use SEOCart\Platform\Logging\LogsTable;
use SEOCart\Platform\Logging\Migrations\CreateLogsMigration;
use SEOCart\Platform\RateLimiter\Migrations\CreateRateCountersMigration;
use SEOCart\Platform\RateLimiter\RateCountersTable;
use SEOCart\Platform\Secrets\Migrations\CreateSecretKeysMigration;
use SEOCart\Platform\Secrets\SecretKeysTable;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Pricing\Infrastructure\Migrations\CreateRateTables;
use SEOCart\Pricing\Infrastructure\PricingTables;
use SEOCart\Promotion\Infrastructure\Migrations\CreatePromotionTables;
use SEOCart\Promotion\Infrastructure\PromotionTables;

/**
 * Builds the data registry the plugin runs with.
 *
 * Owns one fact: which modules contribute what to the site. The kernel reads this registry to
 * install each site and to know what exists at uninstall, `doctor --residue` reads it, and the
 * coverage tests apply its migrations to an empty database and compare the result with its
 * tables, so all of them see the same list. There is no second one.
 *
 * A module adds one line: a Contribution naming its tables beside the migrations that create
 * them, and its options and job groups, for example
 *
 *     new Contribution( tables: array( ExampleTable::definition() ), migrations: array( new CreateExampleTable() ) ),
 *
 * Capabilities and roles are not contributed: the registry takes the capability declaration
 * whole.
 *
 * @since 0.1.0
 */
final class OwnedData {

	/**
	 * Returns a new registry of everything the plugin owns in a site. Calls no WordPress function.
	 *
	 * @since 0.1.0
	 *
	 * @return DataRegistry The registry.
	 */
	public static function registry(): DataRegistry {
		return new DataRegistry(
			new CapabilityDeclaration(),
			new Contribution( tables: array( PlatformTables::migrations(), PlatformTables::locks() ), migrations: array( new PlatformBootstrapMigration() ) ),
			new Contribution( tables: array( OutboxTable::definition() ), migrations: array( new CreateOutboxMigration() ) ),
			new Contribution( options: Settings::registry()->optionDefinitions() ),
			new Contribution( options: array( GatewaySettingsDeclaration::optionFamily() ) ),
			new Contribution( options: array( new OptionDefinition( BootOption::NAME, 'Kernel', 'The installation record: the plugin version and schema head the site was installed to, how locks are held, the install identity and address Safe Mode compares with, the recorded Safe Mode reason, and the current exchange-rate version.', true, Classification::Public ) ) ),
			new Contribution( tables: array( SecretKeysTable::definition() ), migrations: array( new CreateSecretKeysMigration() ) ),
			new Contribution( tables: array( LogsTable::definition() ), migrations: array( new CreateLogsMigration() ) ),
			new Contribution( tables: CatalogTables::all(), migrations: array( new CreateCatalogTables(), new CreatePriceProjections(), new CreateSearchIndex(), new AddProductOptions() ) ),
			new Contribution( jobGroups: array( JobQueue::GROUP => 'Jobs' ) ),
			new Contribution( tables: InventoryTables::all(), migrations: array( new CreateStockTablesMigration(), new AddLocations(), new SeedDefaultLocation(), new RekeyStockByLocation() ) ),
			new Contribution( tables: array( RateCountersTable::definition() ), migrations: array( new CreateRateCountersMigration() ) ),
			new Contribution( tables: OrderTables::all(), migrations: array( new CreateOrderTables(), new AddOrderStatusIndex(), new AddOrderEventReference(), new AddMoneyReconciliation(), new AddFulfilmentLocation(), new AddOrderRoutingSnapshot(), new AddOrderCustomerIndex(), new CreateOrderFieldValues(), new AddOrderDisplayTotals() ) ),
			new Contribution( tables: CartTables::all(), migrations: array( new CreateCartTables() ) ),
			new Contribution( tables: PaymentTables::all(), migrations: array( new CreatePaymentTables(), new AddIntentMode(), new KeyLedgerByOutcome() ) ),
			new Contribution( tables: WebhookReceiptTables::all(), migrations: array( new CreateWebhookReceipts(), new CanonicalizeProviderReferences() ) ),
			new Contribution( tables: CheckoutTables::all(), migrations: array( new CreateCheckoutTables(), new AddSessionFieldValues() ) ),
			new Contribution( tables: PricingTables::all(), migrations: array( new CreateRateTables() ) ),
			new Contribution( tables: PromotionTables::all(), migrations: array( new CreatePromotionTables() ) ),
			new Contribution( tables: RefundTables::all(), migrations: array( new CreateRefundTables() ) ),
			new Contribution( tables: RefundClaimTables::all(), migrations: array( new CreateRefundClaimTable(), new AddRefundClaimRequest(), new AddRefundClaimSettlement() ) ),
			new Contribution( tables: array( PaymentTables::offlinePayments() ), migrations: array( new CreateOfflinePayments() ) ),
			new Contribution( tables: CustomerTables::all(), migrations: array( new CreateCustomers() ) ),
			new Contribution( tables: NotificationTables::all(), migrations: array( new CreateNotificationLog() ) ),
		);
	}
}
