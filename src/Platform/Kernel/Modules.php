<?php
/**
 * Modules: every module's bindings and hook subscriptions, in one file
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Platform\Kernel;

// Before the imports: Plugin Check looks for this guard only in the first 50 lines of a namespaced file.
defined( 'ABSPATH' ) || exit;

use SEOCart\Application\Operations\OperationRegistry;
use SEOCart\Application\Operations\Operations;
use SEOCart\Cart\Application\CartError;
use SEOCart\Cart\Application\CartService;
use SEOCart\Cart\Application\CartTokens;
use SEOCart\Cart\Application\StoreApiError;
use SEOCart\Cart\Domain\CartRepository;
use SEOCart\Cart\Infrastructure\Jobs\SweepExpiredCarts;
use SEOCart\Cart\Infrastructure\MysqlCartRepository;
use SEOCart\Cart\Interfaces\StoreApi\CartTokenTransport;
use SEOCart\Cart\Interfaces\StoreApi\StoreSession;
use SEOCart\Cart\Interfaces\StoreApi\StoreWrites;
use SEOCart\Catalog\Application\Doctor\ProductSettler;
use SEOCart\Catalog\Application\Lifecycle\DeleteProduct;
use SEOCart\Catalog\Application\Lifecycle\DuplicateProduct;
use SEOCart\Catalog\Application\Lifecycle\PostLifecycle;
use SEOCart\Catalog\Application\Lifecycle\Reconciler;
use SEOCart\Catalog\Application\Lifecycle\TranslationBindings;
use SEOCart\Catalog\Application\Lifecycle\TranslationGroups;
use SEOCart\Catalog\Application\PostGateway;
use SEOCart\Catalog\Application\ProductRepository;
use SEOCart\Catalog\Application\ProductWrite\SaveProduct;
use SEOCart\Catalog\Application\Projection\CompleteProductPager;
use SEOCart\Catalog\Application\Projection\CurrencyTerms;
use SEOCart\Catalog\Application\Projection\PriceProjections;
use SEOCart\Catalog\Application\Projection\PriceProjector;
use SEOCart\Catalog\Application\Projection\SearchDocumentProjector;
use SEOCart\Catalog\Application\Projection\StockSummaries;
use SEOCart\Catalog\Application\Projection\StockSummaryProjector;
use SEOCart\Catalog\Application\Query\ProductPage;
use SEOCart\Catalog\Application\Query\Sellability;
use SEOCart\Catalog\Application\Search\CatalogSearch;
use SEOCart\Catalog\Application\Search\ListingFacts;
use SEOCart\Catalog\Application\Search\ProductListing;
use SEOCart\Catalog\Application\Search\SearchDocuments;
use SEOCart\Catalog\Domain\CatalogError;
use SEOCart\Catalog\Domain\Event\ProductBindingPromoted;
use SEOCart\Catalog\Domain\Event\ProductDeleted;
use SEOCart\Catalog\Domain\Event\ProductSaved;
use SEOCart\Catalog\Infrastructure\Doctor\CatalogChecks;
use SEOCart\Catalog\Infrastructure\Jobs\RepriceProjections;
use SEOCart\Catalog\Infrastructure\MysqlCatalogSearch;
use SEOCart\Catalog\Infrastructure\MysqlPriceProjections;
use SEOCart\Catalog\Infrastructure\MysqlProductRepository;
use SEOCart\Catalog\Infrastructure\MysqlStockSummaryProjection;
use SEOCart\Catalog\Infrastructure\ProductPostType;
use SEOCart\Catalog\Infrastructure\ProductTaxonomies;
use SEOCart\Catalog\Infrastructure\WordPressPostGateway;
use SEOCart\Catalog\Interfaces\Admin\ProductEditorPanel;
use SEOCart\Catalog\Interfaces\Cli\CatalogCommand;
use SEOCart\Catalog\Interfaces\Rest\ProductPostsController;
use SEOCart\Catalog\Interfaces\Storefront\AddToCartBlock;
use SEOCart\Catalog\Interfaces\Storefront\ProductBlocks;
use SEOCart\Catalog\Interfaces\Storefront\ProductPriceBlock;
use SEOCart\Catalog\Interfaces\Storefront\VariantPickerBlock;
use SEOCart\Checkout\Application\ChangeCartCurrency;
use SEOCart\Checkout\Application\CheckoutForm;
use SEOCart\Checkout\Application\CheckoutRules;
use SEOCart\Checkout\Application\CheckoutSessions;
use SEOCart\Checkout\Application\CheckoutSettingsService;
use SEOCart\Checkout\Application\ExtensionFields;
use SEOCart\Checkout\Application\IdempotencyKeys;
use SEOCart\Checkout\Application\PlaceOrder;
use SEOCart\Checkout\Application\PlannedPricing;
use SEOCart\Checkout\Application\ReceiveWebhook;
use SEOCart\Checkout\Application\ResumePayment;
use SEOCart\Checkout\Application\SettlePlacement;
use SEOCart\Checkout\Application\UpdateCheckoutSession;
use SEOCart\Checkout\Domain\AddressDocument;
use SEOCart\Checkout\Domain\CheckoutError;
use SEOCart\Checkout\Domain\CheckoutSession;
use SEOCart\Checkout\Domain\Fields\BuiltInFields;
use SEOCart\Checkout\Infrastructure\Doctor\CheckoutChecks;
use SEOCart\Checkout\Infrastructure\Jobs\IdempotencyKeyRetention;
use SEOCart\Checkout\Infrastructure\Jobs\ReconcileStalePlacements;
use SEOCart\Checkout\Infrastructure\MysqlCheckoutSessions;
use SEOCart\Checkout\Infrastructure\MysqlIdempotencyKeys;
use SEOCart\Checkout\Interfaces\Rest\WebhookRoute;
use SEOCart\Checkout\Interfaces\StoreApi\CheckoutOperations;
use SEOCart\Contracts\HttpClient;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Customer\Application\Customers;
use SEOCart\Customer\Domain\CustomerRepository;
use SEOCart\Customer\Infrastructure\Doctor\StaleLinksCheck;
use SEOCart\Customer\Infrastructure\MysqlCustomerRepository;
use SEOCart\Interfaces\Operations\AbilitiesAdapter;
use SEOCart\Interfaces\Operations\CliAdapter;
use SEOCart\Interfaces\Operations\ErrorTranslator;
use SEOCart\Interfaces\Operations\OperationInvoker;
use SEOCart\Interfaces\Operations\PublicWrites;
use SEOCart\Interfaces\Operations\RestAdapter;
use SEOCart\Inventory\Application\Availability;
use SEOCart\Inventory\Application\FulfilmentRouting;
use SEOCart\Inventory\Application\InventoryError;
use SEOCart\Inventory\Application\InventorySettings;
use SEOCart\Inventory\Application\LocationDirectory;
use SEOCart\Inventory\Application\Locations;
use SEOCart\Inventory\Application\SetStockLevels;
use SEOCart\Inventory\Application\StockService;
use SEOCart\Inventory\Application\Transfers;
use SEOCart\Inventory\Domain\Event\StockAdjusted;
use SEOCart\Inventory\Domain\Event\StockAllocated;
use SEOCart\Inventory\Domain\Event\StockHoldExpired;
use SEOCart\Inventory\Domain\Event\StockReservationReleased;
use SEOCart\Inventory\Domain\Event\StockReserved;
use SEOCart\Inventory\Domain\Event\StockTransferred;
use SEOCart\Inventory\Domain\Event\StockTransferRequested;
use SEOCart\Inventory\Domain\Event\StockTransferShort;
use SEOCart\Inventory\Domain\Routing\FulfilmentMode;
use SEOCart\Inventory\Domain\StockRepository;
use SEOCart\Inventory\Domain\TransferRepository;
use SEOCart\Inventory\Infrastructure\Doctor\StockProjectionCheck;
use SEOCart\Inventory\Infrastructure\Jobs\MoveLocationStock;
use SEOCart\Inventory\Infrastructure\Jobs\SweepHolds;
use SEOCart\Inventory\Infrastructure\MysqlLocationRepository;
use SEOCart\Inventory\Infrastructure\MysqlStockRepository;
use SEOCart\Inventory\Infrastructure\MysqlTransferRepository;
use SEOCart\Notification\Application\Composer;
use SEOCart\Notification\Application\Composers\OrderReceived;
use SEOCart\Notification\Application\Composers\StaffNewOrder;
use SEOCart\Notification\Application\Mailer;
use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\MessageDecider;
use SEOCart\Notification\Application\NotificationError;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Application\OrderSummaries;
use SEOCart\Notification\Application\ReportCode as NotificationReport;
use SEOCart\Notification\Domain\Footer;
use SEOCart\Notification\Infrastructure\Doctor\MessagesCheck;
use SEOCart\Notification\Infrastructure\Jobs\MessageRetention;
use SEOCart\Notification\Infrastructure\Jobs\RecoverMessages;
use SEOCart\Notification\Infrastructure\Jobs\SendMessage;
use SEOCart\Notification\Infrastructure\Mail\WpMailer;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Order\Application\ActorCustomers;
use SEOCart\Order\Application\OrderAccessPolicy;
use SEOCart\Order\Application\OrderError;
use SEOCart\Order\Application\OrderFieldValues;
use SEOCart\Order\Application\Orders;
use SEOCart\Order\Application\UnreconciledMoney;
use SEOCart\Order\Domain\AccessKeys;
use SEOCart\Order\Domain\ConversionContexts;
use SEOCart\Order\Domain\Event\OrderCreated;
use SEOCart\Order\Domain\Event\OrderPlaced;
use SEOCart\Order\Domain\Event\OrderStatusChanged;
use SEOCart\Order\Domain\OrderNumberGenerator;
use SEOCart\Order\Domain\OrderRepository;
use SEOCart\Order\Domain\OrderStatus;
use SEOCart\Order\Domain\OrderStatusRegistry;
use SEOCart\Order\Infrastructure\MysqlConversionContexts;
use SEOCart\Order\Infrastructure\MysqlOrderRepository;
use SEOCart\Order\Infrastructure\OrderStatements;
use SEOCart\Order\Infrastructure\SequenceOrderNumberGenerator;
use SEOCart\Order\Infrastructure\WordPressAccessKeys;
use SEOCart\Order\Interfaces\StoreApi\AccountOrderClaim;
use SEOCart\Order\Interfaces\StoreApi\AccountOrderRead;
use SEOCart\Order\Interfaces\StoreApi\OrderStatusRead;
use SEOCart\Order\Interfaces\StoreApi\OwnOrdersRead;
use SEOCart\Payment\Application\GatewayConfiguration;
use SEOCart\Payment\Application\GatewayContext;
use SEOCart\Payment\Application\Gateways;
use SEOCart\Payment\Application\GatewayStatuses;
use SEOCart\Payment\Application\MethodPresentation;
use SEOCart\Payment\Application\PaymentMethodPresentations;
use SEOCart\Payment\Application\GatewaySwitches;
use SEOCart\Payment\Application\PaymentError;
use SEOCart\Payment\Application\PaymentService;
use SEOCart\Payment\Application\RefundCapPolicy;
use SEOCart\Payment\Application\RefundService;
use SEOCart\Payment\Domain\Event\PaymentAuthorized;
use SEOCart\Payment\Domain\Event\PaymentCaptured;
use SEOCart\Payment\Domain\Event\PaymentFailed;
use SEOCart\Payment\Domain\Event\PaymentIntentCreated;
use SEOCart\Payment\Domain\Event\PaymentStatusChanged;
use SEOCart\Payment\Domain\Event\PaymentVoided;
use SEOCart\Payment\Domain\Event\RefundRecorded;
use SEOCart\Payment\Domain\PaymentRepository;
use SEOCart\Payment\Domain\Refund\RefundRepository;
use SEOCart\Payment\Domain\Webhook\WebhookReceipts;
use SEOCart\Payment\Infrastructure\Cli\GatewayCommand;
use SEOCart\Payment\Infrastructure\Doctor\GatewaysCheck;
use SEOCart\Payment\Infrastructure\Doctor\PaymentLedgerCheck;
use SEOCart\Payment\Infrastructure\Gateway\StubGateway;
use SEOCart\Payment\Infrastructure\Jobs\WebhookReceiptRetention;
use SEOCart\Payment\Infrastructure\MysqlPaymentRepository;
use SEOCart\Payment\Infrastructure\MysqlRefundRepository;
use SEOCart\Payment\Infrastructure\MysqlWebhookReceipts;
use SEOCart\Platform\Authorization\Actor;
use SEOCart\Platform\Authorization\AuthorizationError;
use SEOCart\Platform\Authorization\Authorizer;
use SEOCart\Platform\Authorization\CapabilityDeclaration;
use SEOCart\Platform\Authorization\CapabilityInstaller;
use SEOCart\Platform\Authorization\CapabilityMapper;
use SEOCart\Platform\Authorization\GrantLedger;
use SEOCart\Platform\Authorization\OptionGrantLedger;
use SEOCart\Platform\Authorization\ProductCapabilities;
use SEOCart\Platform\Authorization\RoleNames;
use SEOCart\Platform\Cli\Doctor\Doctor;
use SEOCart\Platform\Cli\Doctor\SecretsCheck;
use SEOCart\Platform\Cli\DoctorCommand;
use SEOCart\Platform\Database\Cli\MigrateCommand;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\DatabaseError;
use SEOCart\Platform\Database\DatabaseState;
use SEOCart\Platform\Database\LockService;
use SEOCart\Platform\Database\MigrationsTableState;
use SEOCart\Platform\Database\Migrator;
use SEOCart\Platform\Database\TransactionManager;
use SEOCart\Platform\DataRegistry\DataRegistry;
use SEOCart\Platform\DataRegistry\OwnedData;
use SEOCart\Platform\Events\Cli\OutboxCommand;
use SEOCart\Platform\Events\EventCatalog;
use SEOCart\Platform\Events\EventPublisher;
use SEOCart\Platform\Events\HookBridge;
use SEOCart\Platform\Events\Outbox;
use SEOCart\Platform\Events\OutboxDrainer;
use SEOCart\Platform\Events\PluginListeners;
use SEOCart\Platform\Events\Publisher;
use SEOCart\Platform\Http\OutboundClient;
use SEOCart\Platform\Http\WordPressTransport;
use SEOCart\Platform\Jobs\ActionSchedulerQueue;
use SEOCart\Platform\Jobs\Cli\JobsCommand;
use SEOCart\Platform\Jobs\EventWake;
use SEOCart\Platform\Jobs\Handlers\JobHistoryCleanup;
use SEOCart\Platform\Jobs\Handlers\MigrationAttempt;
use SEOCart\Platform\Jobs\Handlers\OutboxCatchUp;
use SEOCart\Platform\Jobs\Handlers\OutboxRetention;
use SEOCart\Platform\Jobs\JobHandlers;
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Platform\Jobs\JobRunner;
use SEOCart\Platform\Jobs\RunnerTriggers;
use SEOCart\Platform\Kernel\Cli\SafeModeCommand;
use SEOCart\Platform\Localization\Polylang\PolylangLocales;
use SEOCart\Platform\Localization\PostLocales;
use SEOCart\Platform\Localization\RequestLanguage;
use SEOCart\Platform\Localization\SiteLocale;
use SEOCart\Platform\Logging\CorrelationId;
use SEOCart\Platform\Logging\FallbackLog;
use SEOCart\Platform\Logging\Level;
use SEOCart\Platform\Logging\Logger;
use SEOCart\Platform\Logging\LogRetention;
use SEOCart\Platform\Logging\LogRetentionJob;
use SEOCart\Platform\Logging\Redactor;
use SEOCart\Platform\Logging\Reporter;
use SEOCart\Platform\RateLimiter\ClientIdentities;
use SEOCart\Platform\RateLimiter\ObjectCacheRateLimiter;
use SEOCart\Platform\RateLimiter\RateLimiter;
use SEOCart\Platform\RateLimiter\SweepRateCounters;
use SEOCart\Platform\RateLimiter\TableRateLimiter;
use SEOCart\Platform\Rest\RestErrorTranslator;
use SEOCart\Platform\Secrets\Cli\SecretsCommand;
use SEOCart\Platform\Secrets\EncryptionKey;
use SEOCart\Platform\Secrets\SecretKeys;
use SEOCart\Platform\Secrets\SecretsCanary;
use SEOCart\Platform\Secrets\SecretsError;
use SEOCart\Platform\Secrets\SecretsStatus;
use SEOCart\Platform\Secrets\SecretVault;
use SEOCart\Platform\Settings\InternationalSettings;
use SEOCart\Platform\Settings\SecretSealer;
use SEOCart\Platform\Settings\Setting;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingsError;
use SEOCart\Platform\Settings\SettingsService;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Platform\Storefront\Blocks;
use SEOCart\Platform\Storefront\StoreConfig;
use SEOCart\Platform\Storefront\StorefrontAssets;
use SEOCart\Pricing\Application\Calculator;
use SEOCart\Pricing\Application\ExchangeRates;
use SEOCart\Pricing\Application\FulfilmentRouter;
use SEOCart\Pricing\Application\PresentmentCurrencies;
use SEOCart\Pricing\Application\PriceResolver;
use SEOCart\Pricing\Application\PromotionCodes;
use SEOCart\Pricing\Application\ShippingRateQuoter;
use SEOCart\Pricing\Application\TaxQuoter;
use SEOCart\Pricing\Domain\AmountBasis;
use SEOCart\Pricing\Domain\Event\ExchangeRateVersionChanged;
use SEOCart\Pricing\Domain\PricingError;
use SEOCart\Pricing\Domain\PromotionEvaluator;
use SEOCart\Pricing\Infrastructure\Doctor\RateVersionCheck;
use SEOCart\Pricing\Infrastructure\MysqlExchangeRates;
use SEOCart\Pricing\Infrastructure\MysqlPresentmentCurrencies;
use SEOCart\Pricing\Infrastructure\PricingCurrencyTerms;
use SEOCart\Pricing\Infrastructure\Quotes\FixedRateTaxQuoter;
use SEOCart\Pricing\Infrastructure\Quotes\FlatRateShippingQuoter;
use SEOCart\Pricing\Infrastructure\Routing\InventoryFulfilmentRouter;
use SEOCart\Promotion\Application\PromotionError;
use SEOCart\Promotion\Application\PromotionRepository;
use SEOCart\Promotion\Application\PromotionResolver;
use SEOCart\Promotion\Application\PromotionUsage;
use SEOCart\Promotion\Domain\Evaluator;
use SEOCart\Promotion\Infrastructure\Doctor\PromotionUsageCheck;
use SEOCart\Promotion\Infrastructure\MysqlPromotionRepository;
use SEOCart\Support\Clock;
use SEOCart\Support\Currency;
use SEOCart\Support\Decimal;
use SEOCart\Support\Error\CodedException;
use SEOCart\Support\Error\ErrorTable;
use SEOCart\Support\IdGenerator;
use SEOCart\Support\Locale;
use SEOCart\Support\Percentage;
use SEOCart\Support\Schema\FieldSpec;
use SEOCart\Support\SupportError;
use SEOCart\Support\SystemClock;
use SEOCart\Support\SystemIdGenerator;
use SEOCart\Tax\Domain\CrossZonePolicy;
use SEOCart\Tax\Domain\TaxRoundingMode;

/**
 * Binds every module's services into the container, and hooks every module into WordPress.
 *
 * Owns one fact: how the modules are wired. Each module has one pair of private methods here,
 * `{module}Register()` and `{module}Subscribe()` (a module that adds no hook has only the first),
 * so a module's wiring is in one place and a change to it is one hunk. One file rather than a
 * provider class per module, because every file the plugin loads on an idle request counts
 * against its budget.
 *
 * The rule that keeps an idle request cheap: register() only binds factories, and subscribe() only
 * adds hooks whose callbacks resolve a service when the hook fires. Neither builds a service,
 * reads an option, translates or computes an address. Hooks that only matter in the admin, on the
 * command line, in a cron run or on a network are added only there. An idle front-end request
 * gets these hooks, and loads no file but the main file, the kernel, the container and this one,
 * the ones the product post type's registration loads on `init`, and the storefront blocks'
 * registrar:
 *
 * - `plugins_loaded` and the activation and deactivation hooks, from the main file;
 * - `map_meta_cap`, the one capability mapper, which returns before it resolves anything for a
 *   capability that is not the plugin's;
 * - `rest_api_init`, which installs the product controller and registers the operations'
 *   routes when a REST server is built;
 * - `wp_abilities_api_categories_init` and `wp_abilities_api_init`, which register the
 *   operations' abilities when the Abilities API initialises;
 * - JOB_HOOK, which Action Scheduler fires to run one of the plugin's jobs, wherever its queue
 *   runs — another plugin's runner included;
 * - `init`, which registers the product post type;
 * - `init` again, which registers the storefront blocks from their block.json files and builds
 *   none of their renderers, each resolved when its block renders;
 * - `wp_after_insert_post`, `transition_post_status` and `pre_delete_post`, which keep a product
 *   consistent with its post whichever path writes, trashes or deletes it: a cron run empties
 *   the trash, and any plugin may delete a post anywhere. Each returns at once for a post of
 *   another type.
 *
 * Every service that reports what it does not throw is given the one Reporter, which resolves
 * the logger on its first report; the operation invoker and the error translator get its
 * `unexpected` and `internal` shapes.
 *
 * It also keeps the lists the kernel cannot derive at run time without loading every class: the
 * error catalogs, the domain events, the plugin's own event listeners, the maintenance commands
 * and the storefront blocks. Each has a test that holds it to
 * what exists. The migration chain is not one of them: the migrator runs the data registry's
 * migrations, the one production list of what the plugin owns in a site.
 *
 * @since 0.1.0
 */
final class Modules {

	/**
	 * Every error catalog, from which the one error table is composed.
	 *
	 * @since 0.1.0
	 *
	 * @var list<class-string<\SEOCart\Support\Error\ErrorCode>>
	 */
	public const ERROR_CATALOGS = array(
		AuthorizationError::class,
		CartError::class,
		CatalogError::class,
		CheckoutError::class,
		DatabaseError::class,
		InventoryError::class,
		KernelError::class,
		NotificationError::class,
		OrderError::class,
		PaymentError::class,
		PricingError::class,
		PromotionError::class,
		SecretsError::class,
		SettingsError::class,
		StoreApiError::class,
		SupportError::class,
	);

	/**
	 * Every domain event class, from which the event catalog is built.
	 *
	 * @since 0.1.0
	 *
	 * @var list<class-string>
	 */
	public const EVENT_CLASSES = array(
		ProductBindingPromoted::class,
		ProductDeleted::class,
		ProductSaved::class,
		OrderCreated::class,
		OrderPlaced::class,
		OrderStatusChanged::class,
		PaymentAuthorized::class,
		PaymentCaptured::class,
		PaymentFailed::class,
		PaymentIntentCreated::class,
		PaymentStatusChanged::class,
		PaymentVoided::class,
		RefundRecorded::class,
		StockAdjusted::class,
		StockAllocated::class,
		StockHoldExpired::class,
		StockReserved::class,
		StockReservationReleased::class,
		StockTransferred::class,
		StockTransferRequested::class,
		StockTransferShort::class,
		ExchangeRateVersionChanged::class,
	);

	/**
	 * The plugin's own event listeners, each with the event classes it hears.
	 *
	 * The hook bridge puts them on their actions before it dispatches its first event in a process
	 * (PluginListeners), never at boot, so an idle request adds no hook and loads no file for them.
	 * Each is resolved from the container and has `on( DomainEvent $event, EventEnvelope $envelope ): void`;
	 * a test holds every listener to that, and every event it hears to EVENT_CLASSES and to the outbox.
	 *
	 * Every event a listener hears is stored in the outbox in its transaction and delivered after the
	 * commit, after the response or by a later background run, never inside the request that stored
	 * it, so no listener slows a shopper's checkout. The stock summary projector hears every stock
	 * movement that changes what is for sale, a checkout's hold and the hold given back included, and
	 * every product save. The price projector hears every product save and every new exchange-rate
	 * version; the search document projector every product save. The message decider hears every
	 * event a message of the notification catalogue is decided by, so a message exists only for a
	 * change that committed.
	 *
	 * @since 0.2.0
	 *
	 * @var array<class-string, list<class-string>>
	 */
	public const EVENT_LISTENERS = array(
		StockSummaryProjector::class   => array(
			StockAdjusted::class,
			StockReserved::class,
			StockAllocated::class,
			StockReservationReleased::class,
			StockHoldExpired::class,
			StockTransferred::class,
			ProductSaved::class,
		),
		PriceProjector::class          => array(
			ProductSaved::class,
			ExchangeRateVersionChanged::class,
		),
		SearchDocumentProjector::class => array(
			ProductSaved::class,
		),
		MessageDecider::class          => array(
			OrderPlaced::class,
		),
	);

	/**
	 * What every plugin capability contains, which the capability mapper's filter checks first.
	 *
	 * It is CapabilityDeclaration::PREFIX, spelled out: naming the declaration's constant would load
	 * the declaration on every request that checks any capability, idle ones included. A test holds
	 * the two equal.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CAPABILITY_PREFIX = 'seocart_';

	/**
	 * The hook Action Scheduler fires to run one of the plugin's jobs.
	 *
	 * It is JobRunner::HOOK, spelled out for the same reason as CAPABILITY_PREFIX: the hook is added
	 * on every request, and naming the runner's constant would load the runner. A test holds the two
	 * equal.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const JOB_HOOK = 'seocart_job';

	/**
	 * The action an order left short by a transfer fires: the event StockTransferShort's.
	 *
	 * It is the event's action, `seocart_` followed by its name, spelled out for the same reason as
	 * JOB_HOOK: the listener is added on every request, and naming the event's class would load it.
	 * A test holds the two equal.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	public const TRANSFER_SHORT_HOOK = 'seocart_stock_transfer_fell_short';

	/**
	 * The maintenance commands: operational tooling that has no REST route or ability, so no
	 * operation definition, each with the class that implements it.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, class-string>
	 */
	public const MAINTENANCE_COMMANDS = array(
		'seocart migrate'   => MigrateCommand::class,
		'seocart safe-mode' => SafeModeCommand::class,
		'seocart outbox'    => OutboxCommand::class,
		'seocart jobs'      => JobsCommand::class,
		'seocart doctor'    => DoctorCommand::class,
		'seocart catalog'   => CatalogCommand::class,
		'seocart secrets'   => SecretsCommand::class,
		'seocart gateway'   => GatewayCommand::class,
	);

	/**
	 * The storefront blocks: each block's name, with the class that renders it.
	 *
	 * Blocks::register() registers each on `init` from the block.json file in the folder named after
	 * it, and resolves its renderer from the container only when the block renders. A test holds
	 * this list and those files equal.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, class-string<\SEOCart\Platform\Storefront\BlockRenderer>>
	 */
	public const STOREFRONT_BLOCKS = array(
		'seocart/product-price'  => ProductPriceBlock::class,
		'seocart/variant-picker' => VariantPickerBlock::class,
		'seocart/add-to-cart'    => AddToCartBlock::class,
	);

	/**
	 * Binds every module's factories. Builds nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	public static function register( Container $container ): void {
		self::databaseRegister( $container );
		self::registryRegister( $container );
		self::loggingRegister( $container );
		self::authorizationRegister( $container );
		self::operationsRegister( $container );
		self::settingsRegister( $container );
		self::secretsRegister( $container );
		self::eventsRegister( $container );
		self::jobsRegister( $container );
		self::catalogRegister( $container );
		self::storefrontRegister( $container );
		self::inventoryRegister( $container );
		self::rateLimiterRegister( $container );
		self::cartRegister( $container );
		self::checkoutRegister( $container );
		self::pricingRegister( $container );
		self::orderRegister( $container );
		self::customerRegister( $container );
		self::paymentRegister( $container );
		self::promotionRegister( $container );
		self::notificationRegister( $container );
		self::kernelRegister( $container );
	}

	/**
	 * Adds every module's hooks for the kind of request being served. Builds nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container the callbacks resolve from.
	 */
	public static function subscribe( Container $container ): void {
		$admin = is_admin();
		$cli   = defined( 'WP_CLI' ) && WP_CLI; // @phpstan-ignore booleanAnd.rightAlwaysTrue (PHPStan takes the value from the test probe that plays a WP-CLI run; a site may define it false.)
		$cron  = wp_doing_cron();
		$ajax  = wp_doing_ajax();

		self::authorizationSubscribe( $container, $admin || $cli );
		self::operationsSubscribe( $container );
		self::jobsSubscribe( $container, $cron || $ajax || $cli );
		self::catalogSubscribe( $container, $admin );
		self::storefrontSubscribe( $container );
		self::inventorySubscribe( $container );
		self::kernelSubscribe( $container, $admin, $ajax, $cli, $cron, is_multisite() );
	}

	/**
	 * Registers every command: each operation's, through the command adapter, and every maintenance command.
	 *
	 * Runs on `cli_init` with WP-CLI's functions, and in the tests with recorders, so the command
	 * walk sees exactly what WP-CLI is given. Each maintenance command is built here, with what it
	 * holds; on an installed site that sends no query.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container the commands are built from.
	 * @param callable  $add       Registers a command: WP_CLI::add_command().
	 * @param callable  $display   Prints an operation's result in the format asked for.
	 * @param callable  $fail      Reports a failure and ends the command with a non-zero exit status: WP_CLI::error().
	 *
	 * @phpstan-param callable(string, callable, array<string, mixed>=): mixed $add
	 * @phpstan-param callable(array<string, mixed>, string): void            $display
	 * @phpstan-param callable(string): void                                  $fail
	 */
	public static function registerCommands( Container $container, callable $add, callable $display, callable $fail ): void {
		$container->get( CliAdapter::class )->register( $add, $display, $fail );

		foreach ( self::MAINTENANCE_COMMANDS as $name => $class ) {
			$add( $name, $container->get( $class ) );
		}
	}

	/**
	 * Returns every field the plugin declares outside the data registry: each operation's input and
	 * output fields, and each setting's field. The logger's redactor is built from them.
	 *
	 * @since 0.1.0
	 *
	 * @param OperationRegistry $operations The operations.
	 * @return list<FieldSpec> The fields, the operations' first, in declaration order.
	 */
	public static function declaredFields( OperationRegistry $operations ): array {
		$fields = array();

		foreach ( $operations->all() as $definition ) {
			$fields = array_merge( $fields, $definition->input(), $definition->output()->fields() );
		}

		return array_merge( $fields, array_map( static fn( Setting $setting ): FieldSpec => $setting->field(), Settings::registry()->all() ), \SEOCart\Contracts\Payment\BillingContact::personalData() );
	}

	/**
	 * The database module: the connection, the lock service, the migrator and the gated transaction manager.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function databaseRegister( Container $container ): void {
		$container->bind(
			Database::class,
			static function ( Container $c ): Database {
				global $wpdb;

				// The transaction guards throw where a developer will see it, and report everywhere else.
				return new Database( $wpdb, in_array( wp_get_environment_type(), array( 'local', 'development' ), true ), $c->get( Reporter::class ) );
			}
		);
		$container->bind( MigrationsTableState::class, static fn( Container $c ): MigrationsTableState => new MigrationsTableState( $c->get( Database::class ) ) );
		$container->bind( BootOptionState::class, static fn( Container $c ): BootOptionState => new BootOptionState( $c->get( BootOption::class ), $c->get( MigrationsTableState::class ) ) );
		$container->bind( DatabaseState::class, static fn( Container $c ): DatabaseState => $c->get( BootOptionState::class ) );
		$container->bind( LockService::class, static fn( Container $c ): LockService => new LockService( $c->get( Database::class ), $c->get( BootOptionState::class )->lockMode() ) );
		$container->bind( Clock::class, static fn(): Clock => new SystemClock() );
		$container->bind( IdGenerator::class, static fn( Container $c ): IdGenerator => new SystemIdGenerator( $c->get( Clock::class ) ) );
		$container->bind(
			Migrator::class,
			static fn( Container $c ): Migrator => new Migrator( $c->get( Database::class ), $c->get( LockService::class ), $c->get( DatabaseState::class ), $c->get( DataRegistry::class )->migrations(), $c->get( Clock::class ), $c->get( Reporter::class ) )
		);
		$container->bind( TransactionManager::class, static fn( Container $c ): TransactionManager => new GatedTransactionManager( $c->get( Database::class ), $c->get( SchemaGate::class ) ) );
		$container->bind( MigrateCommand::class, static fn( Container $c ): MigrateCommand => new MigrateCommand( $c->get( Migrator::class ), self::commandOutput() ) );
	}

	/**
	 * The data registry: what the plugin owns in a site, whose migrations the migrator runs and whose tables a deleted site drops.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function registryRegister( Container $container ): void {
		$container->bind( DataRegistry::class, static fn(): DataRegistry => OwnedData::registry() );
	}

	/**
	 * The logging module: the correlation id, the logger, the reporter every module reports through, the retention sweep and the doctor.
	 *
	 * The correlation id accepts the client's X-Request-Id when it is a UUID, so a REST client can
	 * name the id its errors and log lines carry. The logger writes from Info up, or from Debug up
	 * where WP_DEBUG is on; the logger and the reporter share one FallbackLog, so a process that
	 * loses lines through both writes one count.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function loggingRegister( Container $container ): void {
		$container->bind(
			CorrelationId::class,
			static function ( Container $c ): CorrelationId {
				$correlation = new CorrelationId( $c->get( IdGenerator::class ) );

				$correlation->accept( isset( $_SERVER['HTTP_X_REQUEST_ID'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUEST_ID'] ) ) : null );

				return $correlation;
			}
		);
		$container->bind( FallbackLog::class, static fn(): FallbackLog => new FallbackLog() );
		$container->bind( Redactor::class, static fn( Container $c ): Redactor => Redactor::fromDeclarations( $c->get( DataRegistry::class ), ...self::declaredFields( $c->get( OperationRegistry::class ) ) ) );
		$container->bind(
			Logger::class,
			static fn( Container $c ): Logger => new Logger(
				$c->get( Database::class ),
				$c->get( CorrelationId::class ),
				$c->get( Redactor::class ),
				defined( 'WP_DEBUG' ) && WP_DEBUG ? Level::Debug : Level::Info,
				null,
				$c->get( FallbackLog::class )
			)
		);
		$container->bind( Reporter::class, static fn( Container $c ): Reporter => new Reporter( static fn(): Logger => $c->get( Logger::class ), $c->get( CorrelationId::class ), $c->get( FallbackLog::class ) ) );
		$container->bind( LogRetention::class, static fn( Container $c ): LogRetention => new LogRetention( $c->get( Database::class ) ) );
		$container->bind(
			Doctor::class,
			static fn( Container $c ): Doctor => new Doctor(
				$c->get( Database::class ),
				$c->get( DataRegistry::class ),
				$c->get( Migrator::class ),
				$c->get( Outbox::class ),
				$c->get( JobQueue::class ),
				$c->get( CheckoutChecks::class ),
				$c->get( StockProjectionCheck::class ),
				$c->get( PaymentLedgerCheck::class ),
				$c->get( GatewaysCheck::class ),
				$c->get( RateVersionCheck::class ),
				$c->get( PromotionUsageCheck::class ),
				$c->get( StaleLinksCheck::class ),
				$c->get( MessagesCheck::class ),
				$c->get( SecretsCheck::class ),
				...$c->get( CatalogChecks::class )->checks()
			)
		);
		$container->bind( DoctorCommand::class, static fn( Container $c ): DoctorCommand => new DoctorCommand( $c->get( Doctor::class ), self::commandOutput() ) );
	}

	/**
	 * The authorization module: the capability declaration, its mapper and installer, and the authorizer.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function authorizationRegister( Container $container ): void {
		$container->bind( CapabilityDeclaration::class, static fn(): CapabilityDeclaration => new CapabilityDeclaration() );
		$container->bind( CapabilityMapper::class, static fn( Container $c ): CapabilityMapper => new CapabilityMapper( $c->get( CapabilityDeclaration::class ) ) );
		// The installer's record, in a settings document of the site. The ledger refuses to record inside a transaction.
		$container->bind( GrantLedger::class, static fn( Container $c ): GrantLedger => new OptionGrantLedger( $c->get( SettingsStore::class ), $c->get( Database::class ) ) );
		$container->bind( CapabilityInstaller::class, static fn( Container $c ): CapabilityInstaller => new CapabilityInstaller( $c->get( CapabilityDeclaration::class ), $c->get( GrantLedger::class ) ) );
		$container->bind( Authorizer::class, static fn( Container $c ): Authorizer => new Authorizer( $c->get( CapabilityDeclaration::class ) ) );
	}

	/**
	 * The authorization module's hooks: the one capability mapper, and the role names where roles are listed.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container   The container.
	 * @param bool      $rolesRender Whether this request can list roles: the admin or the command line.
	 */
	private static function authorizationSubscribe( Container $container, bool $rolesRender ): void {
		// A check on anything but a plugin capability returns before the mapper, or its declaration, is loaded.
		add_filter(
			'map_meta_cap',
			static function ( $caps, $cap, $userId, $args ) use ( $container ) {
				if ( ! is_string( $cap ) || ! str_contains( $cap, self::CAPABILITY_PREFIX ) ) {
					return $caps;
				}

				return $container->get( CapabilityMapper::class )->map( $caps, $cap, $userId, $args );
			},
			10,
			4
		);

		if ( $rolesRender ) {
			add_filter( 'gettext_with_context_default', array( RoleNames::class, 'translate' ), 10, 3 );
		}
	}

	/**
	 * The operations and their surfaces: the registry, the invoker, the error translator and the REST, ability and command adapters.
	 *
	 * The invoker resolves an operation's service from this container when the operation runs, so
	 * every service an operation names must be bound; a test holds that. The REST adapter guards and
	 * counts each public write through the Store API's StoreWrites, built only when a public write
	 * is registered.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function operationsRegister( Container $container ): void {
		$container->bind( OperationRegistry::class, static fn(): OperationRegistry => Operations::registry() );
		$container->bind( ErrorTable::class, static fn(): ErrorTable => ErrorTable::compose( ...self::ERROR_CATALOGS ) );
		$container->bind(
			ErrorTranslator::class,
			static fn( Container $c ): ErrorTranslator => new RestErrorTranslator(
				$c->get( ErrorTable::class ),
				static fn(): string => $c->get( CorrelationId::class )->current(),
				array( $c->get( Reporter::class ), 'internal' )
			)
		);
		$container->bind(
			OperationInvoker::class,
			static fn( Container $c ): OperationInvoker => new OperationInvoker(
				static fn( string $service ): object => $c->get( $service ),
				$c->get( ErrorTranslator::class ),
				array( $c->get( Reporter::class ), 'unexpected' )
			)
		);
		$container->bind( RestAdapter::class, static fn( Container $c ): RestAdapter => new RestAdapter( $c->get( OperationRegistry::class ), $c->get( OperationInvoker::class ), $c->get( ErrorTranslator::class ), static fn(): PublicWrites => $c->get( StoreWrites::class ) ) );
		$container->bind( AbilitiesAdapter::class, static fn( Container $c ): AbilitiesAdapter => new AbilitiesAdapter( $c->get( OperationRegistry::class ), $c->get( OperationInvoker::class ) ) );
		$container->bind( CliAdapter::class, static fn( Container $c ): CliAdapter => new CliAdapter( $c->get( OperationRegistry::class ), $c->get( OperationInvoker::class ) ) );
	}

	/**
	 * The operations' hooks: the abilities, which WordPress asks for when the Abilities API initialises.
	 *
	 * The routes are registered on `rest_api_init` by the kernel's hook, which also reconciles a
	 * REST request's site.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function operationsSubscribe( Container $container ): void {
		add_action(
			'wp_abilities_api_categories_init',
			static function () use ( $container ): void {
				$container->get( AbilitiesAdapter::class )->registerCategory();
			}
		);
		add_action(
			'wp_abilities_api_init',
			static function () use ( $container ): void {
				$container->get( AbilitiesAdapter::class )->registerAbilities();
			}
		);
	}

	/**
	 * The settings module: the store that reads and writes every setting, and the service behind the settings operations.
	 *
	 * The store and the service are built over Settings::registry(), the production list and the
	 * only settings registry the plugin builds, so the registry itself is not a service here. The
	 * store's registry takes the payment gateways' settings documents as late declarations
	 * (gatewaySettings()): they join it only when the store is asked for a gateway's setting, so
	 * reading the store's other settings never registers the gateways.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function settingsRegister( Container $container ): void {
		$container->bind( SettingsStore::class, static fn( Container $c ): SettingsStore => new SettingsStore( Settings::registry( self::gatewaySettings( $c ) ), $c->get( Database::class ) ) );
		$container->bind(
			SettingsService::class,
			static fn( Container $c ): SettingsService => new SettingsService(
				Settings::registry(),
				$c->get( SettingsStore::class ),
				$c->get( Authorizer::class ),
				$c->get( SecretSealer::class ),
				$c->get( TransactionManager::class )
			)
		);
	}

	/**
	 * Returns the late declarations of the settings registry: the payment gateways' settings documents, asked of the gateway registry when a read needs them.
	 *
	 * @since 0.2.0
	 *
	 * @param Container $container The container the registry is resolved from.
	 * @return \Closure(): array{settings: list<Setting>, documents: array<string, string>} The declarations.
	 */
	private static function gatewaySettings( Container $container ): \Closure {
		return static fn(): array => $container->get( Gateways::class )->settings();
	}

	/**
	 * The secrets module: the encryption key, the data keys, the vault that seals the secret settings, the canary, the status and its command.
	 *
	 * SEOCART_ENCRYPTION_KEY is read here, once, when the data keys are first needed.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function secretsRegister( Container $container ): void {
		$container->bind( EncryptionKey::class, static fn(): EncryptionKey => EncryptionKey::fromEnvironment() );
		$container->bind( SecretKeys::class, static fn( Container $c ): SecretKeys => new SecretKeys( Settings::registry(), $c->get( SettingsStore::class ), $c->get( Database::class ), $c->get( EncryptionKey::class ) ) );
		$container->bind( SecretVault::class, static fn( Container $c ): SecretVault => new SecretVault( Settings::registry( self::gatewaySettings( $c ) ), $c->get( SettingsStore::class ), $c->get( SecretKeys::class ) ) );
		$container->bind( SecretSealer::class, static fn( Container $c ): SecretSealer => $c->get( SecretVault::class ) );
		$container->bind( SecretsCanary::class, static fn( Container $c ): SecretsCanary => new SecretsCanary( $c->get( SecretKeys::class ) ) );
		$container->bind( SecretsStatus::class, static fn( Container $c ): SecretsStatus => new SecretsStatus( $c->get( SecretKeys::class ), $c->get( SecretVault::class ), $c->get( SecretsCanary::class ) ) );
		$container->bind( SecretsCheck::class, static fn( Container $c ): SecretsCheck => new SecretsCheck( $c->get( SecretsStatus::class ) ) );
		$container->bind( SecretsCommand::class, static fn( Container $c ): SecretsCommand => new SecretsCommand( $c->get( SecretKeys::class ), $c->get( SecretVault::class ), $c->get( SecretsStatus::class ), self::commandOutput() ) );
	}

	/**
	 * The events module: the catalog, the outbox, the hook bridge, the drainer, the publisher and the outbox command.
	 *
	 * The publisher's wake is the jobs module's EventWake, which delivers what a request stored
	 * after its response has been sent. The drainer pauses while Safe Mode is on. The bridge puts
	 * the plugin's own listeners, EVENT_LISTENERS, on their actions before its first dispatch.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function eventsRegister( Container $container ): void {
		$container->bind( EventCatalog::class, static fn(): EventCatalog => new EventCatalog( self::EVENT_CLASSES ) );
		$container->bind( Outbox::class, static fn( Container $c ): Outbox => new Outbox( $c->get( Database::class ) ) );
		$container->bind( PluginListeners::class, static fn( Container $c ): PluginListeners => new PluginListeners( self::EVENT_LISTENERS, static fn( string $listener ): object => $c->get( $listener ) ) );
		$container->bind( HookBridge::class, static fn( Container $c ): HookBridge => new HookBridge( $c->get( Reporter::class ), attach: static fn() => $c->get( PluginListeners::class )->attach() ) );
		$container->bind(
			OutboxDrainer::class,
			static fn( Container $c ): OutboxDrainer => new OutboxDrainer(
				$c->get( Database::class ),
				$c->get( Outbox::class ),
				$c->get( HookBridge::class ),
				$c->get( EventCatalog::class ),
				$c->get( LockService::class ),
				$c->get( CorrelationId::class ),
				$c->get( Reporter::class ),
				self::paused( $c )
			)
		);
		$container->bind(
			EventPublisher::class,
			static fn( Container $c ): EventPublisher => new Publisher(
				$c->get( TransactionManager::class ),
				$c->get( Outbox::class ),
				$c->get( HookBridge::class ),
				$c->get( EventCatalog::class ),
				$c->get( CorrelationId::class ),
				$c->get( EventWake::class )
			)
		);
		$container->bind( OutboxCommand::class, static fn( Container $c ): OutboxCommand => new OutboxCommand( $c->get( OutboxDrainer::class ), $c->get( Outbox::class ), self::commandOutput() ) );
	}

	/**
	 * The jobs module: the queue on Action Scheduler, the handlers, the runner, the triggers, the events' wake and the jobs command.
	 *
	 * Each handler in JobHandlers::PRODUCTION is resolved from this container when one of its
	 * jobs runs, so each is bound here; a test holds the two lists equal. The runner and the
	 * triggers pause while Safe Mode is on.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function jobsRegister( Container $container ): void {
		$container->bind( JobHandlers::class, static fn( Container $c ): JobHandlers => new JobHandlers( JobHandlers::PRODUCTION, static fn( string $handler ): object => $c->get( $handler ) ) );
		$container->bind( ActionSchedulerQueue::class, static fn( Container $c ): ActionSchedulerQueue => new ActionSchedulerQueue( $c->get( Database::class ), $c->get( LockService::class ), $c->get( JobHandlers::class ), $c->get( CorrelationId::class ), $c->get( Reporter::class ) ) );
		$container->bind( JobQueue::class, static fn( Container $c ): JobQueue => $c->get( ActionSchedulerQueue::class ) );
		$container->bind(
			JobRunner::class,
			static fn( Container $c ): JobRunner => new JobRunner(
				$c->get( JobHandlers::class ),
				$c->get( ActionSchedulerQueue::class ),
				$c->get( CorrelationId::class ),
				$c->get( IdGenerator::class ),
				$c->get( Reporter::class ),
				self::paused( $c )
			)
		);
		$container->bind( EventWake::class, static fn( Container $c ): EventWake => new EventWake( $c->get( OutboxDrainer::class ), $c->get( JobQueue::class ), $c->get( IdGenerator::class ), $c->get( Reporter::class ) ) );
		$container->bind(
			RunnerTriggers::class,
			static fn( Container $c ): RunnerTriggers => new RunnerTriggers(
				$c->get( JobRunner::class ),
				$c->get( ActionSchedulerQueue::class ),
				$c->get( OutboxDrainer::class ),
				$c->get( LockService::class ),
				$c->get( Reporter::class ),
				self::paused( $c ),
				array( $c->get( EventWake::class ), 'handedOff' )
			)
		);
		$container->bind( JobsCommand::class, static fn( Container $c ): JobsCommand => new JobsCommand( $c->get( RunnerTriggers::class ), $c->get( JobQueue::class ), self::commandOutput() ) );
		$container->bind( OutboxCatchUp::class, static fn( Container $c ): OutboxCatchUp => new OutboxCatchUp( $c->get( OutboxDrainer::class ) ) );
		$container->bind( OutboxRetention::class, static fn( Container $c ): OutboxRetention => new OutboxRetention( $c->get( Outbox::class ) ) );
		$container->bind( MigrationAttempt::class, static fn( Container $c ): MigrationAttempt => new MigrationAttempt( $c->get( Migrator::class ) ) );
		$container->bind( JobHistoryCleanup::class, static fn( Container $c ): JobHistoryCleanup => new JobHistoryCleanup( $c->get( JobQueue::class ) ) );
		$container->bind( LogRetentionJob::class, static fn( Container $c ): LogRetentionJob => new LogRetentionJob( $c->get( LogRetention::class ) ) );
	}

	/**
	 * The jobs module's hooks: the job hook, on every request, and the repair of lost recurring runs where the library runs its queue.
	 *
	 * The job hook is added on every request, idle ones included, because whichever copy of Action
	 * Scheduler is in control may run the plugin's jobs in any request its runner starts, and a job
	 * whose hook has no callback is recorded as failed.
	 *
	 * The repair (RunnerTriggers::CRON_REPAIR_HOOKS) is added only where the library runs its
	 * queue and so can fire those hooks: a WP-Cron run, an AJAX request (the library's asynchronous
	 * runner is one) and a WP-CLI run (its own `action-scheduler run` command). Added on every
	 * request it would cost two idle hooks that almost never fire. A site whose WP-Cron runs inside
	 * a front-end request (ALTERNATE_WP_CRON) misses the repair there; the admin tick and
	 * `wp seocart jobs run` repair the same loss.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 * @param bool      $runsQueue Whether this request can run the library's queue.
	 */
	private static function jobsSubscribe( Container $container, bool $runsQueue ): void {
		add_action(
			self::JOB_HOOK,
			static function ( $stored ) use ( $container ): void {
				$container->get( JobRunner::class )->run( $stored );
			}
		);

		if ( ! $runsQueue ) {
			return;
		}

		foreach ( RunnerTriggers::CRON_REPAIR_HOOKS as $hook => $priority ) {
			add_action(
				$hook,
				static function () use ( $container ): void {
					$container->get( RunnerTriggers::class )->repairRecurring();
				},
				$priority
			);
		}
	}

	/**
	 * The catalog module: the product repository, the sellability query, the product post gateway, the locale of a post, the product write, the product's REST controller, the editor's panel, and the product's lifecycle: the reconciler, the delete, the copy and the post lifecycle; and the product listing with its search, and the stock summaries with their listener and command.
	 *
	 * The repository, the write and the panel read the store's base currency from the settings
	 * when they need it, never when they are built. Without a multilingual plugin every post has
	 * the site's locale. The gateway reports other plugins' save listeners under WP_DEBUG, and the
	 * post lifecycle other paths' writes to bound product posts.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function catalogRegister( Container $container ): void {
		$container->bind(
			ProductRepository::class,
			static fn( Container $c ): ProductRepository => new MysqlProductRepository( $c->get( Database::class ), self::baseCurrency( $c ) )
		);
		$container->bind( Sellability::class, static fn( Container $c ): Sellability => new Sellability( $c->get( ProductRepository::class ) ) );
		$container->bind( PostGateway::class, static fn( Container $c ): PostGateway => new WordPressPostGateway( $c->get( TransactionManager::class ), $c->get( Reporter::class ), defined( 'WP_DEBUG' ) && WP_DEBUG ) );
		$container->bind( PostLocales::class, static fn(): PostLocales => self::postLocales() );
		$container->bind( RequestLanguage::class, static fn(): RequestLanguage => new RequestLanguage() );
		$container->bind(
			SaveProduct::class,
			static fn( Container $c ): SaveProduct => new SaveProduct(
				$c->get( ProductRepository::class ),
				$c->get( PostGateway::class ),
				$c->get( StockService::class ),
				$c->get( TransactionManager::class ),
				array( $c->get( LockService::class ), 'withLock' ),
				$c->get( EventPublisher::class ),
				$c->get( Sellability::class ),
				$c->get( PostLocales::class ),
				$c->get( Clock::class ),
				$c->get( IdGenerator::class ),
				self::baseCurrency( $c ),
				$c->get( Reporter::class ),
				$c->get( Authorizer::class ),
				static fn(): array => $c->get( CurrencyTerms::class )->offered()
			)
		);
		$container->bind(
			ProductPostsController::class,
			static fn( Container $c ): ProductPostsController => new ProductPostsController(
				ProductCapabilities::POST_TYPE,
				static fn(): SaveProduct => $c->get( SaveProduct::class ),
				$c->get( ProductRepository::class ),
				$c->get( Sellability::class ),
				$c->get( PostGateway::class ),
				$c->get( ErrorTranslator::class ),
				array( $c->get( Reporter::class ), 'unexpected' ),
				static fn(): SetStockLevels => $c->get( SetStockLevels::class ),
				static fn(): StockService => $c->get( StockService::class ),
				static fn(): LocationDirectory => $c->get( LocationDirectory::class )
			)
		);
		$container->bind( ProductEditorPanel::class, static fn( Container $c ): ProductEditorPanel => new ProductEditorPanel( SEOCART_PLUGIN_FILE, self::baseCurrency( $c ), $c->get( PostLocales::class ), static fn(): array => $c->get( CurrencyTerms::class )->offered() ) );
		$container->bind(
			Reconciler::class,
			static fn( Container $c ): Reconciler => new Reconciler( $c->get( ProductRepository::class ), $c->get( TransactionManager::class ), $c->get( PostLocales::class ), $c->get( Clock::class ), $c->get( IdGenerator::class ) )
		);
		$container->bind(
			ProductSettler::class,
			static fn( Container $c ): ProductSettler => new ProductSettler( $c->get( ProductRepository::class ), $c->get( StockService::class ), $c->get( TransactionManager::class ), array( $c->get( LockService::class ), 'withLock' ), $c->get( EventPublisher::class ), $c->get( Clock::class ) )
		);
		$container->bind(
			CatalogChecks::class,
			static fn( Container $c ): CatalogChecks => new CatalogChecks(
				$c->get( ProductRepository::class ),
				$c->get( StockService::class ),
				$c->get( TranslationGroups::class ),
				$c->get( ProductSettler::class ),
				$c->get( Clock::class ),
				$c->get( TransactionManager::class ),
				self::baseCurrency( $c ),
				array( $c->get( LockService::class ), 'withLock' ),
				$c->get( StockSummaries::class ),
				$c->get( PriceProjections::class ),
				$c->get( CurrencyTerms::class ),
				$c->get( CatalogSearch::class ),
				$c->get( SearchDocuments::class )
			)
		);
		$container->bind( MysqlCatalogSearch::class, static fn( Container $c ): MysqlCatalogSearch => new MysqlCatalogSearch( $c->get( Database::class ) ) );
		$container->bind( CatalogSearch::class, static fn( Container $c ): CatalogSearch => $c->get( MysqlCatalogSearch::class ) );
		$container->bind( ListingFacts::class, static fn( Container $c ): ListingFacts => $c->get( MysqlCatalogSearch::class ) );
		$container->bind( SearchDocuments::class, static fn( Container $c ): SearchDocuments => $c->get( MysqlCatalogSearch::class ) );
		$container->bind( SearchDocumentProjector::class, static fn( Container $c ): SearchDocumentProjector => new SearchDocumentProjector( $c->get( SearchDocuments::class ), $c->get( CatalogSearch::class ) ) );
		$container->bind(
			ProductListing::class,
			static fn( Container $c ): ProductListing => new ProductListing(
				$c->get( CatalogSearch::class ),
				$c->get( ListingFacts::class ),
				$c->get( PostLocales::class ),
				array(
					CatalogSearch::FACET_CATEGORY => ProductTaxonomies::CATEGORY,
					CatalogSearch::FACET_BRAND    => ProductTaxonomies::BRAND,
					CatalogSearch::FACET_TAG      => ProductTaxonomies::TAG,
				),
				$c->get( CurrencyTerms::class ),
				self::baseCurrency( $c )
			)
		);
		$container->bind( StockSummaries::class, static fn( Container $c ): StockSummaries => new MysqlStockSummaryProjection( $c->get( Database::class ) ) );
		$container->bind( StockSummaryProjector::class, static fn( Container $c ): StockSummaryProjector => new StockSummaryProjector( $c->get( StockSummaries::class ), $c->get( Availability::class ) ) );
		$container->bind( PriceProjections::class, static fn( Container $c ): PriceProjections => new MysqlPriceProjections( $c->get( Database::class ) ) );
		$container->bind( PriceProjector::class, static fn( Container $c ): PriceProjector => new PriceProjector( $c->get( PriceProjections::class ), $c->get( CurrencyTerms::class ), static fn(): JobQueue => $c->get( JobQueue::class ) ) );
		$container->bind( RepriceProjections::class, static fn( Container $c ): RepriceProjections => new RepriceProjections( $c->get( PriceProjections::class ), $c->get( PriceProjector::class ), $c->get( CurrencyTerms::class ), array( $c->get( LockService::class ), 'withLock' ) ) );
		$container->bind( CompleteProductPager::class, static fn( Container $c ): CompleteProductPager => new CompleteProductPager( $c->get( StockSummaries::class ), array( $c->get( LockService::class ), 'withLock' ) ) );
		$container->bind( CatalogCommand::class, static fn( Container $c ): CatalogCommand => new CatalogCommand( $c->get( CompleteProductPager::class ), $c->get( StockSummaryProjector::class ), $c->get( PriceProjector::class ), $c->get( SearchDocumentProjector::class ), self::commandOutput() ) );
		$container->bind(
			DeleteProduct::class,
			static fn( Container $c ): DeleteProduct => new DeleteProduct( $c->get( ProductRepository::class ), $c->get( StockService::class ), $c->get( TransactionManager::class ), $c->get( EventPublisher::class ), $c->get( Clock::class ), $c->get( PriceProjections::class ), $c->get( CatalogSearch::class ) )
		);
		$container->bind(
			DuplicateProduct::class,
			static fn( Container $c ): DuplicateProduct => new DuplicateProduct( $c->get( ProductRepository::class ), $c->get( SaveProduct::class ), $c->get( PostGateway::class ), $c->get( PostLocales::class ) )
		);
		$container->bind(
			TranslationBindings::class,
			static fn( Container $c ): TranslationBindings => new TranslationBindings( $c->get( ProductRepository::class ), $c->get( TransactionManager::class ), $c->get( EventPublisher::class ), $c->get( Clock::class ), $c->get( DeleteProduct::class ), $c->get( Authorizer::class ) )
		);
		$container->bind(
			TranslationGroups::class,
			static fn( Container $c ): TranslationGroups => new TranslationGroups( $c->get( ProductRepository::class ), $c->get( PostLocales::class ), $c->get( TranslationBindings::class ), $c->get( Reconciler::class ), $c->get( Reporter::class ) )
		);
		$container->bind(
			PostLifecycle::class,
			static fn( Container $c ): PostLifecycle => new PostLifecycle(
				$c->get( ProductRepository::class ),
				$c->get( TranslationGroups::class ),
				$c->get( TranslationBindings::class ),
				$c->get( DeleteProduct::class ),
				$c->get( StockService::class ),
				$c->get( TransactionManager::class ),
				$c->get( PostGateway::class ),
				$c->get( PostLocales::class ),
				static fn(): EventPublisher => $c->get( EventPublisher::class ),
				$c->get( Clock::class ),
				$c->get( Reporter::class ),
				defined( 'WP_DEBUG' ) && WP_DEBUG,
				array( $c->get( Reporter::class ), 'error' )
			)
		);
		$container->bind(
			ProductPage::class,
			static fn( Container $c ): ProductPage => new ProductPage(
				$c->get( ProductRepository::class ),
				$c->get( Sellability::class ),
				static fn( array $variantIds ): array => $c->get( Availability::class )->forSale( $variantIds, null ),
				self::baseCurrency( $c ),
				self::rateVersion( $c )
			)
		);
		$container->bind( ProductBlocks::class, static fn( Container $c ): ProductBlocks => new ProductBlocks( $c->get( ProductPage::class ), $c->get( StorefrontAssets::class ), $c->get( StoreConfig::class ), $c->get( RequestLanguage::class ) ) );
		$container->bind( ProductPriceBlock::class, static fn( Container $c ): ProductPriceBlock => new ProductPriceBlock( $c->get( ProductBlocks::class ) ) );
		$container->bind( VariantPickerBlock::class, static fn( Container $c ): VariantPickerBlock => new VariantPickerBlock( $c->get( ProductBlocks::class ) ) );
		$container->bind( AddToCartBlock::class, static fn( Container $c ): AddToCartBlock => new AddToCartBlock( $c->get( ProductBlocks::class ) ) );
	}

	/**
	 * Returns the locale port for the site: Polylang's languages when Polylang is active, the site's one locale otherwise.
	 *
	 * Decided when a service first needs the port, never on an idle request: by then every plugin
	 * is loaded, and Polylang's public functions exist exactly when it is active. Nothing is hooked
	 * here; the Polylang adapter adds its one listener only once a product post changes.
	 *
	 * @since 0.1.0
	 *
	 * @return PostLocales The port.
	 */
	private static function postLocales(): PostLocales {
		return function_exists( 'pll_get_post_language' ) ? new PolylangLocales() : new SiteLocale();
	}

	/**
	 * Puts the container's product controller into the product post type's controller slot. Runs whenever a REST server is built.
	 *
	 * WordPress would build the controller itself, from the post type's `rest_controller_class`,
	 * with the post type's name only. The kernel's `rest_api_init` callback calls this first, before
	 * core registers its routes at priority 99, so get_rest_controller() returns the instance built
	 * here with its services, and core's autosave and revision controllers, which take that as their
	 * parent when their routes are registered, use it too. The container builds the controller only
	 * when the post type is registered with it as its class. It adds no hook of its own, so an idle
	 * request pays nothing for it.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function catalogRestInit( Container $container ): void {
		ProductPostsController::install( ProductCapabilities::POST_TYPE, static fn(): ProductPostsController => $container->get( ProductPostsController::class ) );
	}

	/**
	 * Returns the store's base currency, read from its setting when it is asked for.
	 *
	 * Owns one fact: where every catalog service gets the base currency. It is the setting, read
	 * when a service asks for it, never when the service is built, so building one sends no query.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container the settings store comes from.
	 * @return \Closure(): Currency The reader.
	 */
	private static function baseCurrency( Container $container ): \Closure {
		return static fn(): Currency => Currency::of( (string) $container->get( SettingsStore::class )->value( InternationalSettings::BASE_CURRENCY ) );
	}

	/**
	 * Returns the store's routing mode, read from its setting when it is asked for.
	 *
	 * Owns one fact: where every service that routes or settles an order gets the store's answer
	 * to an order no single location can ship. It is the setting, read when it is asked for,
	 * never when the service is built, so building one sends no query.
	 *
	 * @since 0.2.0
	 *
	 * @param Container $container The container the settings store comes from.
	 * @return \Closure(): FulfilmentMode The reader.
	 */
	private static function fulfilmentMode( Container $container ): \Closure {
		return static fn(): FulfilmentMode => FulfilmentMode::from( (string) $container->get( SettingsStore::class )->value( InventorySettings::MULTI_LOCATION_FULFILMENT ) );
	}

	/**
	 * The catalog module's hooks: the product post type, registered on every request's `init`; the product's lifecycle, on every request; and in the admin the product editor's script and stylesheet.
	 *
	 * The registration callback is the registration itself, which loads its own file and the
	 * capability map, builds nothing from the container and sends no query. The lifecycle's three
	 * callbacks are on every request, because a product post may be written, trashed or deleted
	 * by any request, a cron run that empties the trash included; each returns before it builds
	 * anything unless the post is a product post. `pre_delete_post` runs last, and leaves alone a
	 * delete an earlier callback has already decided. The editor's script is enqueued on
	 * `enqueue_block_editor_assets` and its stylesheet on `enqueue_block_assets`, hooked on admin requests
	 * only, and each only for the product editor.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 * @param bool      $admin     Whether this is an admin request.
	 */
	private static function catalogSubscribe( Container $container, bool $admin ): void {
		add_action( 'init', array( ProductPostType::class, 'register' ) );

		self::catalogLifecycleHooks( static fn(): PostLifecycle => $container->get( PostLifecycle::class ) );

		if ( $admin ) {
			add_action(
				'enqueue_block_editor_assets',
				static function () use ( $container ): void {
					$container->get( ProductEditorPanel::class )->enqueue();
				}
			);
			add_action(
				'enqueue_block_assets',
				static function () use ( $container ): void {
					$container->get( ProductEditorPanel::class )->enqueueStyles();
				}
			);
		}
	}

	/**
	 * Adds the product lifecycle's three callbacks: a product post written, changing status, and about to be deleted; and a fourth, once a delete is let go on.
	 *
	 * Each callback returns at once for a post of another type, before it asks for the lifecycle.
	 * `pre_delete_post` runs last, leaves alone a delete an earlier callback has already decided,
	 * and passes on the lifecycle's check: null lets WordPress delete the post, false refuses. The
	 * first time a check lets a delete go on, a `deleted_post` callback is added, once, which gives
	 * the lifecycle every post WordPress then deletes, of any type, since a callback can change a
	 * post's type after the check; the lifecycle acts only on a delete its check let go on. A
	 * callback that refuses the delete after the check keeps `deleted_post` from coming, and
	 * nothing is changed. An idle request hooks no `deleted_post` at all.
	 * The kernel's callbacks resolve the container's lifecycle; the integration tests add their
	 * own lifecycle through this same method.
	 *
	 * @since 0.1.0
	 *
	 * @param \Closure $lifecycle Returns the post lifecycle (a PostLifecycle), when a product post needs it.
	 *
	 * @phpstan-param \Closure(): PostLifecycle $lifecycle
	 */
	public static function catalogLifecycleHooks( \Closure $lifecycle ): void {
		add_action(
			'wp_after_insert_post',
			static function ( $postId, $post, $update, $before = null ) use ( $lifecycle ): void {
				if ( $post instanceof \WP_Post && ProductCapabilities::POST_TYPE === $post->post_type ) {
					$lifecycle()->postWritten( (int) $post->ID, (string) $post->post_status, (bool) $update, $before instanceof \WP_Post ? (string) $before->post_status : '' );
				}
			},
			10,
			4
		);
		add_action(
			'transition_post_status',
			static function ( $now, $was, $post ) use ( $lifecycle ): void {
				if ( $post instanceof \WP_Post && ProductCapabilities::POST_TYPE === $post->post_type ) {
					$lifecycle()->statusChanged( (int) $post->ID, (string) $now, (string) $was );
				}
			},
			10,
			3
		);
		$deleted = null;

		add_filter(
			'pre_delete_post',
			static function ( $check, $post ) use ( $lifecycle, &$deleted ) {
				if ( null !== $check || ! $post instanceof \WP_Post || ProductCapabilities::POST_TYPE !== $post->post_type ) {
					return $check;
				}

				$answer = $lifecycle()->deleting( (int) $post->ID, get_current_user_id() );

				if ( null !== $answer ) {
					return $answer;
				}

				// Hooked only once a check let a delete go on, never on an idle request; and again should it have been taken off.
				// Every deleted post is passed on, whatever its type reads now: a callback may have changed it since the check.
				$deleted ??= static function ( $postId ) use ( $lifecycle ): void {
					$lifecycle()->deleted( (int) $postId );
				};

				if ( false === has_action( 'deleted_post', $deleted ) ) {
					add_action( 'deleted_post', $deleted, 10, 1 );
				}

				return null;
			},
			PHP_INT_MAX,
			2
		);
	}

	/**
	 * The storefront: the loader of its script modules and its stylesheet, and its store module's configuration, each built the first time a block renders.
	 *
	 * @since 0.2.0
	 *
	 * @param Container $container The container.
	 */
	private static function storefrontRegister( Container $container ): void {
		$container->bind( StorefrontAssets::class, static fn( Container $c ): StorefrontAssets => new StorefrontAssets( SEOCART_PLUGIN_FILE, $c->get( Reporter::class ) ) );
		$container->bind( StoreConfig::class, static fn( Container $c ): StoreConfig => new StoreConfig( self::baseCurrency( $c ), self::rateVersion( $c ), $c->get( RequestLanguage::class ) ) );
	}

	/**
	 * The storefront's hook: `init`, on every kind of request, which registers the storefront blocks.
	 *
	 * The editor needs the blocks to offer and preview them, and a page to render them, so they are
	 * registered wherever the product post type is. The callback reads each block.json file and
	 * builds nothing: each block's renderer is resolved from the container when the block renders.
	 *
	 * @since 0.2.0
	 *
	 * @param Container $container The container the renderers are resolved from.
	 */
	private static function storefrontSubscribe( Container $container ): void {
		add_action(
			'init',
			static function () use ( $container ): void {
				Blocks::register( self::STOREFRONT_BLOCKS, $container );
			}
		);
	}

	/**
	 * The inventory module: the stock repository and service, the locations, the transfers, the sweep of expired holds and the stock check of doctor.
	 *
	 * It adds no hook: the sweep and a deactivation's move run through JOB_HOOK, and the check
	 * through doctor. The one listener of a transfer's shortage is inventorySubscribe()'s.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function inventoryRegister( Container $container ): void {
		$container->bind( MysqlStockRepository::class, static fn( Container $c ): MysqlStockRepository => new MysqlStockRepository( $c->get( Database::class ) ) );
		$container->bind( StockRepository::class, static fn( Container $c ): StockRepository => $c->get( MysqlStockRepository::class ) );
		$container->bind( MysqlLocationRepository::class, static fn( Container $c ): MysqlLocationRepository => new MysqlLocationRepository( $c->get( Database::class ) ) );
		$container->bind( LocationDirectory::class, static fn( Container $c ): LocationDirectory => new LocationDirectory( $c->get( MysqlLocationRepository::class ) ) );
		$container->bind( FulfilmentRouting::class, static fn( Container $c ): FulfilmentRouting => new FulfilmentRouting( $c->get( LocationDirectory::class ), $c->get( StockRepository::class ), self::fulfilmentMode( $c ) ) );
		$container->bind( Availability::class, static fn( Container $c ): Availability => new Availability( $c->get( LocationDirectory::class ), $c->get( StockRepository::class ), self::fulfilmentMode( $c ) ) );
		$container->bind(
			StockService::class,
			static fn( Container $c ): StockService => new StockService(
				$c->get( StockRepository::class ),
				$c->get( TransactionManager::class ),
				$c->get( EventPublisher::class ),
				$c->get( IdGenerator::class ),
				$c->get( Clock::class ),
				$c->get( CorrelationId::class ),
				$c->get( Authorizer::class ),
				$c->get( LocationDirectory::class ),
				$c->get( FulfilmentRouting::class ),
				$c->get( Availability::class ),
				$c->get( MysqlLocationRepository::class )
			)
		);
		$container->bind( SetStockLevels::class, static fn( Container $c ): SetStockLevels => new SetStockLevels( $c->get( StockRepository::class ), $c->get( TransactionManager::class ), $c->get( EventPublisher::class ), $c->get( Clock::class ), $c->get( CorrelationId::class ) ) );
		$container->bind(
			Locations::class,
			static fn( Container $c ): Locations => new Locations(
				$c->get( MysqlLocationRepository::class ),
				$c->get( StockRepository::class ),
				$c->get( TransactionManager::class ),
				$c->get( IdGenerator::class ),
				$c->get( Authorizer::class ),
				$c->get( Transfers::class ),
				static fn( int $locationId ): bool => $c->get( Orders::class )->anyFulfilledFrom( $locationId )
			)
		);
		$container->bind( MysqlTransferRepository::class, static fn( Container $c ): MysqlTransferRepository => new MysqlTransferRepository( $c->get( Database::class ) ) );
		$container->bind( TransferRepository::class, static fn( Container $c ): TransferRepository => $c->get( MysqlTransferRepository::class ) );
		$container->bind(
			Transfers::class,
			static fn( Container $c ): Transfers => new Transfers(
				$c->get( TransferRepository::class ),
				$c->get( StockRepository::class ),
				$c->get( MysqlLocationRepository::class ),
				$c->get( LocationDirectory::class ),
				$c->get( TransactionManager::class ),
				$c->get( EventPublisher::class ),
				$c->get( IdGenerator::class ),
				$c->get( Clock::class ),
				$c->get( CorrelationId::class ),
				$c->get( Authorizer::class ),
				$c->get( JobQueue::class )
			)
		);
		$container->bind( SweepHolds::class, static fn( Container $c ): SweepHolds => new SweepHolds( $c->get( StockService::class ) ) );
		$container->bind( MoveLocationStock::class, static fn( Container $c ): MoveLocationStock => new MoveLocationStock( $c->get( Transfers::class ) ) );
		$container->bind(
			StockProjectionCheck::class,
			static fn( Container $c ): StockProjectionCheck => new StockProjectionCheck(
				$c->get( MysqlStockRepository::class ),
				$c->get( MysqlLocationRepository::class ),
				$c->get( LocationDirectory::class ),
				$c->get( StockService::class ),
				$c->get( TransactionManager::class ),
				$c->get( MysqlTransferRepository::class ),
				static fn(): int => (int) $c->get( SettingsStore::class )->value( InventorySettings::TRANSFER_WARNING_DAYS ),
				static fn( int $orderId ): ?string => $c->get( Orders::class )->statusOf( $orderId )['status']->value ?? null,
				static fn( array $orderIds ): array => $c->get( Orders::class )->fulfilmentLocationsOf( $orderIds ),
				self::fulfilmentMode( $c )
			)
		);
	}

	/**
	 * The plugin's one listener of its own events: an order left short by a transfer is put on hold for a person.
	 *
	 * A receipt is an inventory operation and calls nothing of the order module, nor the order
	 * module anything of inventory's; the receipt publishes StockTransferShort through the outbox,
	 * and the listener, bound here because neither module may name the other, resolves the order
	 * service only when the event is delivered, so an idle request builds and loads nothing for it.
	 * An order on hold already, or ended, cannot go on hold, and the event is then done: a
	 * redelivery, or a second shortage of an order a person has not looked at yet, changes nothing.
	 * Any other failure is the event bridge's to report, and the event is not delivered again;
	 * doctor names a received transfer that lost an order's units while the order is not on hold.
	 *
	 * @since 0.2.0
	 *
	 * @param Container $container The container the listener resolves the order service from.
	 */
	private static function inventorySubscribe( Container $container ): void {
		add_action(
			self::TRANSFER_SHORT_HOOK,
			static function ( StockTransferShort $event ) use ( $container ): void {
				try {
					$container->get( Orders::class )->transition( $event->orderId, OrderStatus::OnHold, 'stock_unavailable', Actor::system( 'inventory', 0 ) );
				} catch ( CodedException $refused ) {
					if ( OrderError::TransitionIllegal !== $refused->errorCode() ) {
						throw $refused;
					}
				}
			}
		);
	}

	/**
	 * The rate limiter: the adapter the site counts with, the clients' identities and the sweep of the counter table.
	 *
	 * The adapter is chosen once per request, when it is first needed: the object cache when a
	 * persistent one is in use, the counter table otherwise, which the object cache also counts in
	 * when it fails. It adds no hook: the sweep runs through JOB_HOOK.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function rateLimiterRegister( Container $container ): void {
		$container->bind( TableRateLimiter::class, static fn( Container $c ): TableRateLimiter => new TableRateLimiter( $c->get( Database::class ) ) );
		$container->bind( ObjectCacheRateLimiter::class, static fn( Container $c ): ObjectCacheRateLimiter => new ObjectCacheRateLimiter( $c->get( Clock::class ), static fn(): RateLimiter => $c->get( TableRateLimiter::class ) ) );
		$container->bind( RateLimiter::class, static fn( Container $c ): RateLimiter => ObjectCacheRateLimiter::isAvailable() ? $c->get( ObjectCacheRateLimiter::class ) : $c->get( TableRateLimiter::class ) );
		$container->bind( ClientIdentities::class, static fn(): ClientIdentities => ClientIdentities::forRequest() );
		$container->bind( SweepRateCounters::class, static fn( Container $c ): SweepRateCounters => new SweepRateCounters( $c->get( Database::class ) ) );
	}

	/**
	 * The cart module: its service, its statements and their sweep; and its Store API: the cart-token transport, what guards and counts its writes, and the session read.
	 *
	 * It adds no hook: the routes are the operations', the sweep runs through JOB_HOOK, and the
	 * transport adds its one filter only when a response creates a cart. A new cart is in the
	 * store's base currency and the site's locale, each read when a cart is started, never when
	 * the service is built.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function cartRegister( Container $container ): void {
		$container->bind( MysqlCartRepository::class, static fn( Container $c ): MysqlCartRepository => new MysqlCartRepository( $c->get( Database::class ) ) );
		$container->bind( CartRepository::class, static fn( Container $c ): CartRepository => $c->get( MysqlCartRepository::class ) );
		$container->bind(
			CartService::class,
			static fn( Container $c ): CartService => new CartService(
				$c->get( CartRepository::class ),
				$c->get( TransactionManager::class ),
				$c->get( CartTokens::class ),
				$c->get( RateLimiter::class ),
				$c->get( ClientIdentities::class ),
				self::checkoutDelivery( $c ),
				static fn( array $variantIds ): array => $c->get( Availability::class )->forSale( $variantIds, null ),
				self::baseCurrency( $c ),
				static fn(): Locale => $c->get( PostLocales::class )->siteLocale(),
				$c->get( Calculator::class ),
				$c->get( PromotionResolver::class )
			)
		);
		$container->bind( SweepExpiredCarts::class, static fn( Container $c ): SweepExpiredCarts => new SweepExpiredCarts( $c->get( MysqlCartRepository::class ) ) );
		$container->bind( CartTokenTransport::class, static fn( Container $c ): CartTokenTransport => new CartTokenTransport( $c->get( Clock::class ) ) );
		$container->bind( CartTokens::class, static fn( Container $c ): CartTokens => $c->get( CartTokenTransport::class ) );
		$container->bind(
			StoreWrites::class,
			static fn( Container $c ): StoreWrites => new StoreWrites( $c->get( RateLimiter::class ), $c->get( ClientIdentities::class ), $c->get( CartTokenTransport::class ), $c->get( ErrorTranslator::class ) )
		);
		$container->bind( StoreSession::class, static fn(): StoreSession => new StoreSession() );
	}

	/**
	 * The checkout module: its sessions and idempotency keys, the session write, the currency switch, the order placement and its settlement, the resume of a placement's payment, the reconciliation and retention jobs, and doctor's check.
	 *
	 * It adds no hook: the session write, the currency switch, the placement and the resume are
	 * operations' routes, the jobs run through JOB_HOOK, and the check through doctor.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function checkoutRegister( Container $container ): void {
		$container->bind( MysqlCheckoutSessions::class, static fn( Container $c ): MysqlCheckoutSessions => new MysqlCheckoutSessions( $c->get( Database::class ) ) );
		$container->bind( CheckoutSessions::class, static fn( Container $c ): CheckoutSessions => $c->get( MysqlCheckoutSessions::class ) );
		$container->bind( MysqlIdempotencyKeys::class, static fn( Container $c ): MysqlIdempotencyKeys => new MysqlIdempotencyKeys( $c->get( Database::class ) ) );
		$container->bind( IdempotencyKeys::class, static fn( Container $c ): IdempotencyKeys => $c->get( MysqlIdempotencyKeys::class ) );
		$container->bind( PlannedPricing::class, static fn( Container $c ): PlannedPricing => new PlannedPricing( static fn( array $variantIds ): int => $c->get( StockService::class )->reclaimExpiredOf( $variantIds ) ) );
		// The rules read their group with the inventory group's settings, which the calculation reads next: one statement primes both.
		$container->bind(
			CheckoutRules::class,
			static fn( Container $c ): CheckoutRules => new CheckoutRules(
				$c->get( SettingsStore::class ),
				InventorySettings::settings(),
				BuiltInFields::all(),
				// No extension's field may take the name of a member of the session write.
				new ExtensionFields( array_map( static fn( FieldSpec $member ): string => $member->name(), CheckoutOperations::updateSession()->input() ), $c->get( Reporter::class ) ),
				$c->get( Reporter::class )
			)
		);
		$container->bind( CheckoutForm::class, static fn( Container $c ): CheckoutForm => new CheckoutForm( $c->get( CheckoutRules::class ) ) );
		$container->bind( CheckoutSettingsService::class, static fn( Container $c ): CheckoutSettingsService => new CheckoutSettingsService( $c->get( CheckoutRules::class ), $c->get( SettingsStore::class ) ) );
		$container->bind( UpdateCheckoutSession::class, static fn( Container $c ): UpdateCheckoutSession => new UpdateCheckoutSession( $c->get( CartService::class ), $c->get( CheckoutSessions::class ), $c->get( Gateways::class ), $c->get( PlannedPricing::class ), $c->get( CheckoutRules::class ) ) );
		$container->bind( ChangeCartCurrency::class, static fn( Container $c ): ChangeCartCurrency => new ChangeCartCurrency( $c->get( CartService::class ), $c->get( CheckoutSessions::class ), $c->get( PresentmentCurrencies::class ), $c->get( Orders::class ), self::baseCurrency( $c ), $c->get( ActorCustomers::class ) ) );
		$container->bind(
			SettlePlacement::class,
			static fn( Container $c ): SettlePlacement => new SettlePlacement(
				$c->get( TransactionManager::class ),
				$c->get( PaymentService::class ),
				$c->get( Orders::class ),
				$c->get( StockService::class ),
				$c->get( PromotionUsage::class ),
				$c->get( CartService::class ),
				$c->get( IdempotencyKeys::class ),
				$c->get( Transfers::class ),
				self::fulfilmentMode( $c )
			)
		);
		$container->bind(
			PlaceOrder::class,
			static fn( Container $c ): PlaceOrder => new PlaceOrder(
				$c->get( CartService::class ),
				$c->get( CartTokens::class ),
				$c->get( CheckoutSessions::class ),
				$c->get( IdempotencyKeys::class ),
				$c->get( Sellability::class ),
				$c->get( StockService::class ),
				$c->get( Orders::class ),
				$c->get( ActorCustomers::class ),
				$c->get( PromotionUsage::class ),
				$c->get( PaymentService::class ),
				$c->get( SettlePlacement::class ),
				$c->get( TransactionManager::class ),
				$c->get( RateLimiter::class ),
				$c->get( ClientIdentities::class ),
				$c->get( Gateways::class ),
				$c->get( PlannedPricing::class ),
				$c->get( CheckoutRules::class ),
				static fn(): Locale => $c->get( RequestLanguage::class )->locale()
			)
		);
		$container->bind( ResumePayment::class, static fn( Container $c ): ResumePayment => new ResumePayment( $c->get( TransactionManager::class ), $c->get( CartService::class ), $c->get( PaymentService::class ), $c->get( SettlePlacement::class ), $c->get( Orders::class ) ) );
		$container->bind( ReconcileStalePlacements::class, static fn( Container $c ): ReconcileStalePlacements => new ReconcileStalePlacements( $c->get( PaymentService::class ), $c->get( Orders::class ), $c->get( SettlePlacement::class ), $c->get( Reporter::class ) ) );
		$container->bind( IdempotencyKeyRetention::class, static fn( Container $c ): IdempotencyKeyRetention => new IdempotencyKeyRetention( $c->get( MysqlIdempotencyKeys::class ) ) );
		$container->bind( CheckoutChecks::class, static fn( Container $c ): CheckoutChecks => new CheckoutChecks( $c->get( MysqlIdempotencyKeys::class ), $c->get( Database::class ), $c->get( PaymentRepository::class ), $c->get( OrderRepository::class ), $c->get( Gateways::class ), $c->get( CheckoutRules::class ) ) );
		$container->bind(
			ReceiveWebhook::class,
			static fn( Container $c ): ReceiveWebhook => new ReceiveWebhook(
				$c->get( Gateways::class ),
				$c->get( WebhookReceipts::class ),
				$c->get( SettlePlacement::class ),
				$c->get( PaymentService::class ),
				$c->get( RefundService::class ),
				$c->get( Orders::class ),
				$c->get( TransactionManager::class ),
				$c->get( RateLimiter::class ),
				$c->get( ClientIdentities::class ),
				$c->get( Logger::class ),
				$c->get( Reporter::class ),
				$c->get( CorrelationId::class )
			)
		);
		$container->bind( WebhookRoute::class, static fn( Container $c ): WebhookRoute => new WebhookRoute( static fn(): ReceiveWebhook => $c->get( ReceiveWebhook::class ), $c->get( ErrorTranslator::class ), $c->get( Clock::class ), $c->get( Reporter::class ) ) );
	}

	/**
	 * Returns what the cart's calculation asks the checkout: where a cart's order ships, and the shipping method chosen.
	 *
	 * The cart depends on no other module, so the kernel hands it this reader. It reads the cart's
	 * session when a cart is priced, never when the cart service is built.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 * @return \Closure(int): array{destination: \SEOCart\Support\Address|null, shipping_method_key: string|null} The reader.
	 */
	private static function checkoutDelivery( Container $container ): \Closure {
		return static fn( int $cartId ): array => CheckoutSession::deliveryOf( $container->get( CheckoutSessions::class )->find( $cartId ) );
	}

	/**
	 * The pricing module: the calculator, its price resolver, the providers its quotes come from, and the store's currencies and exchange rates.
	 *
	 * It adds no hook: a cart or an order asks the calculator for totals when it needs them. The
	 * shipping and tax providers are the two the plugin ships with, set up with their own
	 * constants. The calculator's two promotion ports, which resolve codes and evaluate
	 * promotions, are bound by the promotion module. The calculator reads the base currency, the
	 * cross-zone policy and the tax rounding mode from their settings when it calculates, never
	 * when it is built: one group, primed by the first read.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function pricingRegister( Container $container ): void {
		$container->bind( PriceResolver::class, static fn( Container $c ): PriceResolver => new PriceResolver( $c->get( ProductRepository::class ) ) );
		$container->bind(
			ShippingRateQuoter::class,
			static fn( Container $c ): ShippingRateQuoter => new FlatRateShippingQuoter( $c->get( IdGenerator::class ), Decimal::of( FlatRateShippingQuoter::RATE ), AmountBasis::Net, FlatRateShippingQuoter::TAX_CLASS )
		);
		$container->bind( TaxQuoter::class, static fn(): TaxQuoter => new FixedRateTaxQuoter( Percentage::fromString( FixedRateTaxQuoter::RATE ), FixedRateTaxQuoter::JURISDICTION ) );
		$container->bind(
			FulfilmentRouter::class,
			static fn( Container $c ): FulfilmentRouter => new InventoryFulfilmentRouter(
				$c->get( FulfilmentRouting::class ),
				$c->get( LocationDirectory::class ),
				static fn(): int => (int) $c->get( SettingsStore::class )->value( InventorySettings::TRANSFER_LEAD_DAYS )
			)
		);
		$container->bind(
			Calculator::class,
			static fn( Container $c ): Calculator => new Calculator(
				$c->get( PriceResolver::class ),
				$c->get( ShippingRateQuoter::class ),
				$c->get( TaxQuoter::class ),
				$c->get( PromotionEvaluator::class ),
				$c->get( TransactionManager::class ),
				$c->get( Clock::class ),
				self::baseCurrency( $c ),
				static fn(): CrossZonePolicy => CrossZonePolicy::from( (string) $c->get( SettingsStore::class )->value( InternationalSettings::CROSS_ZONE_POLICY ) ),
				static fn(): TaxRoundingMode => TaxRoundingMode::from( (string) $c->get( SettingsStore::class )->value( InternationalSettings::TAX_ROUNDING_MODE ) ),
				$c->get( PresentmentCurrencies::class ),
				$c->get( PromotionCodes::class ),
				$c->get( FulfilmentRouter::class )
			)
		);
		$container->bind( MysqlPresentmentCurrencies::class, static fn( Container $c ): MysqlPresentmentCurrencies => new MysqlPresentmentCurrencies( $c->get( Database::class ), self::rateVersion( $c ) ) );
		$container->bind( PresentmentCurrencies::class, static fn( Container $c ): PresentmentCurrencies => $c->get( MysqlPresentmentCurrencies::class ) );
		$container->bind( CurrencyTerms::class, static fn( Container $c ): CurrencyTerms => new PricingCurrencyTerms( $c->get( MysqlPresentmentCurrencies::class ), self::rateVersion( $c ), self::baseCurrency( $c ) ) );
		$container->bind(
			MysqlExchangeRates::class,
			static fn( Container $c ): MysqlExchangeRates => new MysqlExchangeRates(
				$c->get( Database::class ),
				$c->get( TransactionManager::class ),
				array( $c->get( LockService::class ), 'withLock' ),
				self::baseCurrency( $c ),
				static function ( int $version ) use ( $c ): void {
					self::recordRateVersion( $c, $version, false );
				},
				$c->get( EventPublisher::class ),
				$c->get( Clock::class )
			)
		);
		$container->bind( ExchangeRates::class, static fn( Container $c ): ExchangeRates => $c->get( MysqlExchangeRates::class ) );
		$container->bind(
			RateVersionCheck::class,
			static fn( Container $c ): RateVersionCheck => new RateVersionCheck(
				$c->get( MysqlExchangeRates::class ),
				self::rateVersion( $c ),
				static function ( ?int $version ) use ( $c ): void {
					self::recordRateVersion( $c, $version, true );
				}
			)
		);
	}

	/**
	 * Returns the current exchange-rate version, read from the boot record when it is asked for, at no cost.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container the boot record comes from.
	 * @return \Closure(): (int|null) The reader: the version, or null when none is current.
	 */
	private static function rateVersion( Container $container ): \Closure {
		return static fn(): ?int => $container->get( BootOption::class )->read()->rateVersion();
	}

	/**
	 * Records an exchange-rate version as current in the boot record: the kernel's one recording of it.
	 *
	 * Never on a site without a record. A save records forwards only, so a save that finished after
	 * a newer one cannot move the version back; doctor's repair, and only it, moves it back on
	 * purpose, to the newest version stored, or to none when no rate is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container    The container the boot record comes from.
	 * @param int|null  $version      The version, or null for none.
	 * @param bool      $evenBackward Whether an older version than the recorded one is recorded too: true for doctor's repair alone.
	 */
	private static function recordRateVersion( Container $container, ?int $version, bool $evenBackward ): void {
		$container->get( BootOption::class )->mutate(
			static fn( BootRecord $record ): BootRecord => $record->isAbsent() || ( ! $evenBackward && (int) $version <= (int) $record->rateVersion() ) ? $record : $record->withRateVersion( $version )
		);
	}

	/**
	 * The order module: the order repository and service, the order number counter, the access keys, the conversion contexts, and the storefront's access policy and status read.
	 *
	 * It adds no hook: an order is placed and changed by the services that call it, inside their
	 * own transactions.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function orderRegister( Container $container ): void {
		$container->bind( OrderStatements::class, static fn( Container $c ): OrderStatements => new OrderStatements( $c->get( Database::class ) ) );
		$container->bind( OrderRepository::class, static fn( Container $c ): OrderRepository => new MysqlOrderRepository( $c->get( OrderStatements::class ), $c->get( IdGenerator::class ) ) );
		$container->bind( OrderNumberGenerator::class, static fn( Container $c ): OrderNumberGenerator => new SequenceOrderNumberGenerator( $c->get( OrderStatements::class ) ) );
		$container->bind( AccessKeys::class, static fn(): AccessKeys => new WordPressAccessKeys() );
		$container->bind( ConversionContexts::class, static fn( Container $c ): ConversionContexts => new MysqlConversionContexts( $c->get( OrderStatements::class ), $c->get( IdGenerator::class ) ) );
		$container->bind( OrderStatusRegistry::class, static fn(): OrderStatusRegistry => new OrderStatusRegistry() );
		$container->bind(
			Orders::class,
			static fn( Container $c ): Orders => new Orders(
				$c->get( OrderRepository::class ),
				$c->get( OrderNumberGenerator::class ),
				$c->get( AccessKeys::class ),
				$c->get( ConversionContexts::class ),
				$c->get( OrderStatusRegistry::class ),
				$c->get( TransactionManager::class ),
				$c->get( EventPublisher::class ),
				$c->get( IdGenerator::class ),
				$c->get( Clock::class ),
				$c->get( CorrelationId::class ),
				$c->get( Authorizer::class ),
				$c->get( UnreconciledMoney::class )
			)
		);
		// An order's field values are read with the checkout's fields declared today, whose labels it answers beside the ones kept.
		$container->bind( OrderFieldValues::class, static fn( Container $c ): OrderFieldValues => new OrderFieldValues( $c->get( OrderRepository::class ), $c->get( Authorizer::class ), static fn(): array => $c->get( CheckoutRules::class )->declarations() ) );
		$container->bind( ActorCustomers::class, static fn( Container $c ): ActorCustomers => $c->get( Customers::class ) );
		// A claim compares the order's email address with the account's: the request's own user, from WordPress's cache.
		$container->bind(
			OrderAccessPolicy::class,
			static fn( Container $c ): OrderAccessPolicy => new OrderAccessPolicy(
				$c->get( OrderRepository::class ),
				$c->get( AccessKeys::class ),
				$c->get( ActorCustomers::class ),
				$c->get( TransactionManager::class ),
				$c->get( Orders::class ),
				static function ( int $userId ): ?string {
					$user = get_userdata( $userId );

					return $user instanceof \WP_User ? (string) $user->user_email : null;
				}
			)
		);
		$container->bind( OrderStatusRead::class, static fn( Container $c ): OrderStatusRead => new OrderStatusRead( $c->get( OrderAccessPolicy::class ) ) );
		$container->bind( OwnOrdersRead::class, static fn( Container $c ): OwnOrdersRead => new OwnOrdersRead( $c->get( OrderAccessPolicy::class ) ) );
		// The owner's read names an order's addresses as the checkout names an address's members.
		$container->bind( AccountOrderRead::class, static fn( Container $c ): AccountOrderRead => new AccountOrderRead( $c->get( OrderAccessPolicy::class ), AddressDocument::of( ... ) ) );
		$container->bind( AccountOrderClaim::class, static fn( Container $c ): AccountOrderClaim => new AccountOrderClaim( $c->get( OrderAccessPolicy::class ) ) );
	}

	/**
	 * The customer module: the customer records, the service that says which record an actor is, which the order module's ActorCustomers port resolves to, and doctor's check of the links that are no longer true.
	 *
	 * It adds no hook: a record is created by the placement that asks for it, inside its first unit
	 * of work, and a link to a user who is gone matches nobody without a hook following the user.
	 * The service reads a user's registration time through WordPress's user read, which answers the
	 * authenticated user from the request's cache; the check asks WordPress for a page of users at
	 * once, by their ids, on every site of a network.
	 *
	 * @since 0.2.0
	 *
	 * @param Container $container The container.
	 */
	private static function customerRegister( Container $container ): void {
		$container->bind( CustomerRepository::class, static fn( Container $c ): CustomerRepository => new MysqlCustomerRepository( $c->get( Database::class ) ) );
		$container->bind(
			Customers::class,
			static fn( Container $c ): Customers => new Customers(
				$c->get( CustomerRepository::class ),
				$c->get( IdGenerator::class ),
				static function ( int $userId ): ?string {
					$user = get_userdata( $userId );

					return $user instanceof \WP_User ? (string) $user->user_registered : null;
				}
			)
		);
		$container->bind(
			StaleLinksCheck::class,
			static fn( Container $c ): StaleLinksCheck => new StaleLinksCheck(
				$c->get( CustomerRepository::class ),
				$c->get( Customers::class ),
				static function ( array $userIds ): array {
					$registered = array();
					$users      = array() === $userIds ? array() : get_users(
						array(
							'blog_id'     => 0,
							'include'     => $userIds,
							'fields'      => array( 'ID', 'user_registered' ),
							'count_total' => false,
						)
					);

					foreach ( $users as $user ) {
						$registered[ (int) $user->ID ] = (string) $user->user_registered;
					}

					return $registered;
				}
			)
		);
	}

	/**
	 * The payment module: the payment repository and service, the gateway registry, the payment check of doctor, the refund service, and the ledger's answer to the order service of when an order's newest unreconciled money was recorded.
	 *
	 * It adds no hook: an intent is created and a gateway result applied by the services that call
	 * them, inside their own transactions, and the check runs through doctor. The registry fires
	 * the gateways' registration action the first time something asks it for a gateway, never
	 * here. PaymentGateway::class is the stand-in gateway the plugin ships, which the registry
	 * registers first where the site allows it; the tests replace it with their doubles.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The gateway registry; the order service's read of the ledger.
	 *
	 * @param Container $container The container.
	 */
	private static function paymentRegister( Container $container ): void {
		$container->bind( MysqlPaymentRepository::class, static fn( Container $c ): MysqlPaymentRepository => new MysqlPaymentRepository( $c->get( Database::class ), $c->get( IdGenerator::class ) ) );
		$container->bind( PaymentRepository::class, static fn( Container $c ): PaymentRepository => $c->get( MysqlPaymentRepository::class ) );
		$container->bind( UnreconciledMoney::class, static fn( Container $c ): UnreconciledMoney => $c->get( MysqlPaymentRepository::class ) );
		$container->bind( PaymentGateway::class, static fn(): PaymentGateway => new StubGateway() );
		$container->bind(
			GatewaySwitches::class,
			static fn( Container $c ): GatewaySwitches => new GatewaySwitches(
				static fn( string $name ): bool => $c->get( BootOption::class )->read()->isKilled( $name ),
				// One conditional write of the boot record; a site without one, or with a newer version's, keeps it as it is.
				static fn( string $name, bool $off ): bool => $c->get( BootOption::class )->mutate(
					static fn( BootRecord $record ): BootRecord => $record->isAbsent() ? $record : $record->withKillSwitch( $name, $off )
				)->isKilled( $name ) === $off,
				self::paused( $c )
			)
		);
		$container->bind(
			Gateways::class,
			static fn( Container $c ): Gateways => new Gateways(
				Gateways::stubAllowed( wp_get_environment_type(), defined( 'SEOCART_STUB_GATEWAY' ) ? constant( 'SEOCART_STUB_GATEWAY' ) : null ) ? $c->get( PaymentGateway::class ) : null,
				static fn( string $gatewayId ): GatewayContext => new GatewayContext(
					$gatewayId,
					$c->get( Gateways::class ),
					$c->get( Logger::class ),
					$c->get( Clock::class ),
					$c->get( SettingsStore::class ),
					$c->get( SecretVault::class ),
					// Each gateway's client knows that gateway's declared hosts and no other.
					static fn( array $hosts ): HttpClient => new OutboundClient( $hosts, new WordPressTransport(), array( $c->get( Logger::class ), 'log' ) )
				),
				$c->get( Reporter::class ),
				static function ( FieldSpec ...$fields ) use ( $c ): void {
					$c->get( Redactor::class )->declareFields( ...$fields );
				},
				$c->get( GatewaySwitches::class ),
				// The offline payment methods are the store's own, registered on every site.
				\SEOCart\Payment\Infrastructure\Gateway\OfflineGateway::all()
			)
		);
		$container->bind( GatewayStatuses::class, static fn( Container $c ): GatewayStatuses => new GatewayStatuses( $c->get( Gateways::class ), $c->get( PaymentRepository::class ) ) );
		$container->bind(
			GatewayConfiguration::class,
			static fn( Container $c ): GatewayConfiguration => new GatewayConfiguration(
				$c->get( Gateways::class ),
				$c->get( SettingsStore::class ),
				$c->get( SecretVault::class ),
				$c->get( TransactionManager::class ),
				$c->get( Authorizer::class ),
				// The installation's uuid, with the mode the owner tag of the site's webhook endpoints.
				static fn(): ?string => $c->get( BootOption::class )->read()->installUuid(),
				$c->get( Reporter::class )
			)
		);
		$container->bind( GatewayCommand::class, static fn( Container $c ): GatewayCommand => new GatewayCommand( $c->get( GatewayStatuses::class ), $c->get( GatewaySwitches::class ), $c->get( GatewayConfiguration::class ), self::commandOutput(), self::commandDisplay() ) );
		$container->bind(
			PaymentService::class,
			static fn( Container $c ): PaymentService => new PaymentService(
				$c->get( PaymentRepository::class ),
				$c->get( Gateways::class ),
				$c->get( Orders::class ),
				$c->get( TransactionManager::class ),
				$c->get( EventPublisher::class ),
				$c->get( Authorizer::class ),
				$c->get( IdGenerator::class ),
				$c->get( Clock::class ),
				// The store's calendar day is read in the time zone the site is set to.
				static fn(): \DateTimeZone => wp_timezone(),
				$c->get( CorrelationId::class ),
				$c->get( Reporter::class )
			)
		);
		$container->bind( PaymentLedgerCheck::class, static fn( Container $c ): PaymentLedgerCheck => new PaymentLedgerCheck( $c->get( MysqlPaymentRepository::class ), $c->get( OrderRepository::class ), receipts: $c->get( MysqlWebhookReceipts::class ) ) );
		$container->bind( GatewaysCheck::class, static fn( Container $c ): GatewaysCheck => new GatewaysCheck( $c->get( GatewayStatuses::class ), $c->get( Gateways::class ) ) );
		$container->bind( RefundRepository::class, static fn( Container $c ): RefundRepository => new MysqlRefundRepository( $c->get( Database::class ) ) );
		$container->bind( RefundCapPolicy::class, static fn( Container $c ): RefundCapPolicy => new RefundCapPolicy( $c->get( SettingsStore::class ) ) );
		$container->bind(
			RefundService::class,
			static fn( Container $c ): RefundService => new RefundService(
				$c->get( RefundRepository::class ),
				$c->get( OrderRepository::class ),
				$c->get( PaymentService::class ),
				$c->get( Gateways::class ),
				$c->get( TransactionManager::class ),
				$c->get( EventPublisher::class ),
				$c->get( Authorizer::class ),
				$c->get( Clock::class ),
				$c->get( RefundCapPolicy::class ),
				$c->get( Orders::class )
			)
		);
		$container->bind( MysqlWebhookReceipts::class, static fn( Container $c ): MysqlWebhookReceipts => new MysqlWebhookReceipts( $c->get( Database::class ) ) );
		$container->bind( WebhookReceipts::class, static fn( Container $c ): WebhookReceipts => $c->get( MysqlWebhookReceipts::class ) );
		$container->bind( WebhookReceiptRetention::class, static fn( Container $c ): WebhookReceiptRetention => new WebhookReceiptRetention( $c->get( MysqlWebhookReceipts::class ) ) );
	}

	/**
	 * The promotion module: its statements, the resolver of codes, the usage ledger and the check of doctor; and the
	 * calculator's two promotion ports, which it implements.
	 *
	 * It adds no hook: a calculation resolves codes and evaluates promotions through the ports,
	 * placing an order claims their uses through the ledger, and the check runs through doctor.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function promotionRegister( Container $container ): void {
		$container->bind( MysqlPromotionRepository::class, static fn( Container $c ): MysqlPromotionRepository => new MysqlPromotionRepository( $c->get( Database::class ) ) );
		$container->bind( PromotionRepository::class, static fn( Container $c ): PromotionRepository => $c->get( MysqlPromotionRepository::class ) );
		$container->bind( PromotionResolver::class, static fn( Container $c ): PromotionResolver => new PromotionResolver( $c->get( PromotionRepository::class ), $c->get( Clock::class ) ) );
		$container->bind( PromotionCodes::class, static fn( Container $c ): PromotionCodes => $c->get( PromotionResolver::class ) );
		$container->bind( PromotionEvaluator::class, static fn(): PromotionEvaluator => new Evaluator() );
		$container->bind( PromotionUsage::class, static fn( Container $c ): PromotionUsage => new PromotionUsage( $c->get( PromotionRepository::class ), $c->get( TransactionManager::class ) ) );
		$container->bind( PromotionUsageCheck::class, static fn( Container $c ): PromotionUsageCheck => new PromotionUsageCheck( $c->get( MysqlPromotionRepository::class ) ) );
	}

	/**
	 * The notification module: the settings of the store's mail, the record of messages, the service that queues a message, the listener that decides one, the mailer, the composers with the order summary they share, the jobs that send, wake and sweep messages, and doctor's check.
	 *
	 * It adds no hook: the hook bridge puts the listener on its events' actions before its first
	 * delivery in a process (EVENT_LISTENERS). Every report of the module becomes a log line at
	 * its code's level, with the code's sentence; one the logger cannot take goes to the reporter,
	 * which accounts for it. The store's name is the site's title, as WordPress stores it, and its
	 * address the site's home page, each read when a mail is written. How an order is paid is its
	 * first intent's gateway, as shoppers are shown it: none for an order with nothing due, or for a
	 * gateway no longer registered.
	 *
	 * @since 0.2.0
	 *
	 * @param Container $container The container.
	 */
	private static function notificationRegister( Container $container ): void {
		$report = static function ( NotificationReport $code, array $context ) use ( $container ): void {
			try {
				$container->get( Logger::class )->log( $code->level(), $code->value, $code->message(), $context );
			} catch ( \Throwable $unwritten ) {
				unset( $unwritten );
				$container->get( Reporter::class )->error( $code->value, $context );
			}
		};

		$siteTitle = static fn(): string => wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES );
		$footer    = static fn(): Footer => new Footer( $siteTitle(), home_url( '/' ) );

		$container->bind( NotificationSettings::class, static fn( Container $c ): NotificationSettings => new NotificationSettings( $c->get( SettingsStore::class ), MessageCatalogue::all() ) );
		$container->bind( MysqlMessageLog::class, static fn( Container $c ): MysqlMessageLog => new MysqlMessageLog( $c->get( Database::class ) ) );
		$container->bind( Notifications::class, static fn( Container $c ): Notifications => new Notifications( $c->get( TransactionManager::class ), $c->get( MysqlMessageLog::class ), $c->get( JobQueue::class ), $c->get( IdGenerator::class ), $report ) );
		$container->bind( MessageDecider::class, static fn( Container $c ): MessageDecider => new MessageDecider( MessageCatalogue::all(), $c->get( NotificationSettings::class ), $c->get( Notifications::class ), $report ) );
		// The mailer answers paused while Safe Mode is on, read afresh at each send, so a run under way when it begins sends nothing after it.
		$container->bind( WpMailer::class, static fn( Container $c ): WpMailer => new WpMailer( $c->get( TransactionManager::class ), static fn(): bool => $c->get( SafeMode::class )->isActiveNow(), $c->get( NotificationSettings::class ), $siteTitle ) );
		$container->bind( Mailer::class, static fn( Container $c ): Mailer => $c->get( WpMailer::class ) );
		$container->bind(
			OrderSummaries::class,
			static fn( Container $c ): OrderSummaries => new OrderSummaries(
				$c->get( Orders::class ),
				$c->get( OrderRepository::class ),
				$c->get( LocationDirectory::class ),
				static function ( int $orderId ) use ( $c ): ?MethodPresentation {
					$gateway = $c->get( PaymentRepository::class )->gatewayOf( $orderId );

					if ( null === $gateway ) {
						return null;
					}

					try {
						return ( new PaymentMethodPresentations( $c->get( Gateways::class ) ) )->of( $gateway );
					} catch ( CodedException $retired ) {
						unset( $retired );

						return null;
					}
				}
			)
		);
		$container->bind( OrderReceived::class, static fn( Container $c ): OrderReceived => new OrderReceived( $c->get( OrderSummaries::class ), $footer ) );
		$container->bind( StaffNewOrder::class, static fn( Container $c ): StaffNewOrder => new StaffNewOrder( $c->get( OrderSummaries::class ), $c->get( NotificationSettings::class ), static fn(): string => (string) get_option( 'admin_email' ), $footer ) );
		// A message's composer is its catalogue entry's class, resolved here when its first message is sent; the Message-ID's host is the site's.
		$container->bind( SendMessage::class, static fn( Container $c ): SendMessage => new SendMessage( $c->get( MysqlMessageLog::class ), MessageCatalogue::all(), static fn( string $composer ): Composer => $c->get( $composer ), $c->get( Mailer::class ), static fn(): string => (string) wp_parse_url( home_url(), PHP_URL_HOST ), $report ) );
		$container->bind( RecoverMessages::class, static fn( Container $c ): RecoverMessages => new RecoverMessages( $c->get( MysqlMessageLog::class ), $c->get( JobQueue::class ), $report ) );
		$container->bind( MessageRetention::class, static fn( Container $c ): MessageRetention => new MessageRetention( $c->get( MysqlMessageLog::class ) ) );
		$container->bind( MessagesCheck::class, static fn( Container $c ): MessagesCheck => new MessagesCheck( $c->get( MysqlMessageLog::class ), self::paused( $c ) ) );
	}

	/**
	 * The kernel: the boot record, the schema gate, Safe Mode, the lifecycle, the notices, Site Health and the Safe Mode command.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 */
	private static function kernelRegister( Container $container ): void {
		$container->bind( BootOption::class, static fn( Container $c ): BootOption => new BootOption( $c->get( Database::class ), $c->get( Reporter::class ) ) );
		$container->bind( SchemaGate::class, static fn( Container $c ): SchemaGate => new SchemaGate( $c->get( BootOption::class ), static fn(): Migrator => $c->get( Migrator::class ) ) );
		$container->bind( SafeMode::class, static fn( Container $c ): SafeMode => new SafeMode( $c->get( BootOption::class ), $c->get( Clock::class ), SafeMode::switchFromConstant() ) );
		$container->bind( Lifecycle::class, static fn( Container $c ): Lifecycle => new Lifecycle( $c, $c->get( Reporter::class ) ) );
		$container->bind(
			Notices::class,
			static fn( Container $c ): Notices => new Notices(
				$c->get( SchemaGate::class ),
				$c->get( SafeMode::class ),
				$c->get( BootOption::class ),
				static fn(): Migrator => $c->get( Migrator::class ),
				static fn(): Lifecycle => $c->get( Lifecycle::class ),
				static fn(): ?string => $c->get( SecretsCanary::class )->check()->cause()
			)
		);
		$container->bind(
			SiteHealth::class,
			static fn( Container $c ): SiteHealth => new SiteHealth(
				$c->get( SchemaGate::class ),
				static fn(): Notices => $c->get( Notices::class ),
				static fn(): SecretsStatus => $c->get( SecretsStatus::class ),
				static fn(): JobQueue => $c->get( JobQueue::class ),
				// The registry is built, and the gateways asked to register, only when Site Health runs the test.
				static fn(): array => $c->get( GatewaysCheck::class )->siteHealthTest()
			)
		);
		$container->bind( SafeModeCommand::class, static fn( Container $c ): SafeModeCommand => new SafeModeCommand( $c->get( SafeMode::class ), self::commandOutput() ) );
	}

	/**
	 * The kernel's hooks: the REST routes and a REST request's reconciliation, reconciliation and
	 * the admin's own work, the notices and their actions, Site Health, the commands, and a
	 * network's site lifecycle.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 * @param bool      $admin     Whether this is an admin request.
	 * @param bool      $ajax      Whether this is an AJAX request.
	 * @param bool      $cli       Whether this is a WP-CLI run.
	 * @param bool      $cron      Whether this is a cron run.
	 * @param bool      $multisite Whether the site belongs to a network.
	 */
	private static function kernelSubscribe( Container $container, bool $admin, bool $ajax, bool $cli, bool $cron, bool $multisite ): void {
		$reconcile = static function () use ( $container ): void {
			$container->get( Lifecycle::class )->reconcile();
		};

		/*
		 * The routes are registered whenever a REST server is built, after the catalog has put its
		 * product controller where core looks for it. The site is reconciled only
		 * when the request is served by the REST API: a REST server built inside another request,
		 * such as a front-end page that preloads a route, must not install the plugin there, and
		 * an admin, command-line or cron request reconciles on its own hook.
		 */
		add_action(
			'rest_api_init',
			static function () use ( $container ): void {
				self::catalogRestInit( $container );
				$container->get( RestAdapter::class )->register();
				$container->get( WebhookRoute::class )->register();

				if ( wp_is_serving_rest_request() ) {
					$container->get( Lifecycle::class )->reconcile();
				}
			}
		);

		if ( $admin ) {
			$notices = static function () use ( $container ): void {
				$container->get( Notices::class )->render();
			};

			add_action( 'admin_init', $reconcile );
			add_action( 'admin_notices', $notices );
			add_action( 'network_admin_notices', $notices );
			add_action(
				'admin_post_' . Notices::DISMISS_ACTION,
				static function () use ( $container ): void {
					$container->get( Notices::class )->handleDismiss();
				}
			);
			add_action(
				'admin_post_' . Notices::SAFE_MODE_ACTION,
				static function () use ( $container ): void {
					$container->get( Notices::class )->handleSafeModeChoice();
				}
			);
			add_action(
				'admin_post_' . Notices::RETRY_ACTION,
				static function () use ( $container ): void {
					$container->get( Notices::class )->handleRetry();
				}
			);
		}

		if ( $admin && ! $ajax ) {
			// After reconciliation: the secrets canary, whose failure enters Safe Mode, and the jobs tick at the end of the request.
			add_action(
				'admin_init',
				static function () use ( $container ): void {
					$container->get( SafeMode::class )->recordCanary( $container->get( SecretsCanary::class )->check()->ok() );
					$container->get( RunnerTriggers::class )->tickAtShutdown();
				}
			);
		}

		if ( $admin || $cron ) {
			// Site Health's screen, and the weekly check WordPress runs in a cron request.
			add_filter(
				'site_status_tests',
				static function ( $tests ) use ( $container ) {
					return $container->get( SiteHealth::class )->addTests( $tests );
				}
			);
		}

		if ( $cli ) {
			add_action( 'cli_init', $reconcile );
			add_action(
				'cli_init',
				static function () use ( $container ): void {
					self::registerCommands( $container, array( \WP_CLI::class, 'add_command' ), self::commandDisplay(), array( \WP_CLI::class, 'error' ) );
				}
			);
		}

		if ( $cron ) {
			add_action( 'init', $reconcile );
		}

		if ( $multisite ) {
			// After core's own initializer (priority 10), which creates the new site's tables and options.
			add_action(
				'wp_initialize_site',
				static function ( $site ) use ( $container ): void {
					$container->get( Lifecycle::class )->initializeSite( $site );
				},
				20
			);
			// Before core's own (priority 10), which drops the site's tables.
			add_action(
				'wp_uninitialize_site',
				static function ( $site ) use ( $container ): void {
					$container->get( Lifecycle::class )->uninitializeSite( $site );
				},
				5
			);
			add_filter(
				'wpmu_drop_tables',
				static function ( $tables, $siteId ) use ( $container ) {
					return $container->get( Lifecycle::class )->dropTables( $tables, $siteId );
				},
				10,
				2
			);
		}
	}

	/**
	 * Returns the pause switch of every service that reaches outside: whether Safe Mode is on, asked when the service asks.
	 *
	 * @since 0.1.0
	 *
	 * @param Container $container The container.
	 * @return \Closure(): bool The switch.
	 */
	private static function paused( Container $container ): \Closure {
		return static fn(): bool => $container->get( SafeMode::class )->isActive();
	}

	/**
	 * Returns what a maintenance command prints a line through: WP_CLI::log(), called only when the command runs.
	 *
	 * @since 0.1.0
	 *
	 * @return \Closure(string): void The output.
	 */
	private static function commandOutput(): \Closure {
		return static function ( string $line ): void {
			\WP_CLI::log( $line );
		};
	}

	/**
	 * Returns how an operation's command prints its result: WP-CLI's formatter, in the format the user asked for.
	 *
	 * @since 0.1.0
	 *
	 * @return \Closure(array<string, mixed>, string): void The display.
	 */
	private static function commandDisplay(): \Closure {
		return static function ( array $item, string $format ): void {
			$arguments = array( 'format' => $format );

			( new \WP_CLI\Formatter( $arguments, array_keys( $item ) ) )->display_item( $item );
		};
	}
}
