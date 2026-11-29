<?php
/**
 * PlacementTestCase: the base of the order placement tests, with every table a placement writes and the production wiring
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Support\Checkout;

use SEOCart\Cart\Application\CartService;
use SEOCart\Cart\Domain\Cart;
use SEOCart\Cart\Domain\CartLine;
use SEOCart\Cart\Domain\CartToken;
use SEOCart\Catalog\Infrastructure\CatalogTables;
use SEOCart\Checkout\Application\CheckoutSettings;
use SEOCart\Checkout\Application\PlaceOrder;
use SEOCart\Checkout\Application\UpdateCheckoutSession;
use SEOCart\Checkout\Domain\AccountsAtCheckout;
use SEOCart\Checkout\Domain\Fields\Carrier;
use SEOCart\Contracts\Payment\PaymentGateway;
use SEOCart\Customer\Infrastructure\Migrations\CreateCustomers;
use SEOCart\Inventory\Application\InventorySettings;
use SEOCart\Inventory\Infrastructure\InventoryTables;
use SEOCart\Inventory\Infrastructure\Migrations\CreateStockTablesMigration;
use SEOCart\Notification\Infrastructure\Migrations\CreateNotificationLog;
use SEOCart\Order\Infrastructure\Migrations\CreateOrderTables;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Payment\Infrastructure\Gateway\StubGateway;
use SEOCart\Payment\Infrastructure\Migrations\CreatePaymentTables;
use SEOCart\Payment\Infrastructure\Migrations\CreateRefundClaimTable;
use SEOCart\Payment\Infrastructure\Migrations\CreateRefundTables;
use SEOCart\Payment\Infrastructure\Migrations\CreateWebhookReceipts;
use SEOCart\Platform\Authorization\Actor;
use SEOCart\Platform\Authorization\ProductCapabilities;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\Schema\DdlGenerator;
use SEOCart\Platform\Database\Schema\SchemaVerifier;
use SEOCart\Platform\Database\SchemaOperations;
use SEOCart\Platform\Events\Migrations\CreateOutboxMigration;
use SEOCart\Platform\Events\OutboxTable;
use SEOCart\Platform\Kernel\Container;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Pricing\Infrastructure\Migrations\CreateRateTables;
use SEOCart\Tests\Support\ChildProcessProbe;
use SEOCart\Tests\Support\Doubles\FakeCartTokens;
use SEOCart\Tests\Support\Doubles\RecordingGateway;
use SEOCart\Tests\Support\Doubles\RecordingWake;
use SEOCart\Tests\Support\Inventory\StockTables;
use SEOCart\Tests\Support\Performance\ReferenceCarts;
use SEOCart\Tests\Support\Pricing\Inputs;
use SEOCart\Tests\Support\RunningProbe;
use SEOCart\Tests\Support\SecondConnection;
use SEOCart\Tests\Support\SecondDatabase;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- The base plants catalog, stock and post rows directly and reads them back through a second connection.

/**
 * A CheckoutTestCase with every table an order placement writes, and the placement wired as the kernel wires it.
 *
 * Owns one fact: how a placement test gets a sellable product, a cart ready to be placed, and the
 * production services over a connection of its choosing, from PlacementKernel, whose publisher
 * wakes a RecordingWake that never drains. A product is planted row by row, its post included,
 * sellable, priced in the carts' currency and stocked; every row goes with the tables, and the
 * posts are deleted in tear_down().
 *
 * @since 0.1.0
 */
abstract class PlacementTestCase extends CheckoutTestCase {

	/**
	 * The payment token that approves.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	protected const APPROVE = StubGateway::APPROVE;

	/**
	 * How long a probe may take to boot and reach the statement it waits on, in milliseconds.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const PROBE_WAIT_MS = 30000;

	/**
	 * The container over `$this->db`.
	 *
	 * @since 0.1.0
	 *
	 * @var Container
	 */
	protected Container $kernel;

	/**
	 * The placement over `$this->db`.
	 *
	 * @since 0.1.0
	 *
	 * @var PlaceOrder
	 */
	protected PlaceOrder $placement;

	/**
	 * The gateway of the placement over `$this->db`, which records the depth of each call.
	 *
	 * @since 0.1.0
	 *
	 * @var RecordingGateway
	 */
	protected RecordingGateway $gateway;

	/**
	 * The wake of every publisher of the test.
	 *
	 * @since 0.1.0
	 *
	 * @var RecordingWake
	 */
	protected RecordingWake $wake;

	/**
	 * The posts this test planted.
	 *
	 * @since 0.1.0
	 *
	 * @var list<int>
	 */
	private array $posts = array();

	/**
	 * The second databases this test opened for its second runners.
	 *
	 * @since 0.1.0
	 *
	 * @var list<SecondDatabase>
	 */
	private array $runners = array();

	/**
	 * Creates the tables and the placement.
	 *
	 * @since 0.1.0
	 */
	public function set_up(): void {
		parent::set_up();

		$operations = new SchemaOperations( $this->db, new DdlGenerator(), new SchemaVerifier( $this->db ) );

		( new CreateOutboxMigration() )->up( $operations );
		( new CreateStockTablesMigration() )->up( $operations );
		( new CreateOrderTables() )->up( $operations );
		( new CreatePaymentTables() )->up( $operations );
		( new CreateRefundTables() )->up( $operations );
		( new CreateRefundClaimTable() )->up( $operations );
		( new CreateWebhookReceipts() )->up( $operations );
		( new CreateRateTables() )->up( $operations );
		( new CreateCustomers() )->up( $operations );
		( new CreateNotificationLog() )->up( $operations );

		$this->posts     = array();
		$this->wake      = new RecordingWake();
		$this->kernel    = $this->kernelOver( $this->db, $this->tokens );
		$this->placement = $this->kernel->get( PlaceOrder::class );
		$gateway         = $this->kernel->get( PaymentGateway::class );

		$this->assertInstanceOf( RecordingGateway::class, $gateway );

		$this->gateway = $gateway;
	}

	/**
	 * Closes the second runners and deletes the posts this test planted.
	 *
	 * @since 0.1.0
	 */
	public function tear_down(): void {
		global $wpdb;

		foreach ( $this->runners as $runner ) {
			$runner->close();
		}

		$this->runners = array();

		foreach ( $this->posts as $postId ) {
			$wpdb->delete( $wpdb->posts, array( 'ID' => $postId ) );
		}

		// A test that routed in another mode, or required an account, leaves the next one the store's defaults.
		foreach ( array_merge( InventorySettings::settings(), CheckoutSettings::settings() ) as $setting ) {
			delete_option( $setting->optionName() );
		}

		parent::tear_down();
	}

	/**
	 * Builds the kernel's container over a connection, with the test's replacements.
	 *
	 * @since 0.1.0
	 *
	 * @param Database       $db     The connection.
	 * @param FakeCartTokens $tokens The cart token the request presents.
	 * @return Container The container.
	 */
	protected function kernelOver( Database $db, FakeCartTokens $tokens ): Container {
		return PlacementKernel::over( $db, $tokens, $this->identities, $this->wake, $this->reporter() );
	}

	/**
	 * Starts a placement in a process of its own, as another request of the client presenting the token.
	 *
	 * @since 0.1.0
	 *
	 * @param CartToken            $token          The cart token the request presents.
	 * @param array<string, mixed> $input          The placement's input.
	 * @param int                  $dieAfterCommit Optional. A count of COMMITs after which the
	 *                                             process is killed, right after the commit;
	 *                                             0 for none. Default 0.
	 * @param int                  $userId         Optional. The logged-in user who places; 0 for a
	 *                                             visitor. Default 0.
	 * @return RunningProbe The running placement; its report names its answer or its refusal.
	 */
	protected function startPlacement( CartToken $token, array $input, int $dieAfterCommit = 0, int $userId = 0 ): RunningProbe {
		$request = array(
			'token'            => $token->value(),
			'input'            => $input,
			'die_after_commit' => $dieAfterCommit,
			'user_id'          => $userId,
		);

		return ChildProcessProbe::start( __DIR__ . '/placement-probe.php', array( 'place', base64_encode( (string) wp_json_encode( $request ) ) ) );
	}

	/**
	 * Starts, in a process of its own, a signed-in user's claim of an order with its key, as another request does.
	 *
	 * @since 0.2.0
	 *
	 * @param string $orderUuid      The order.
	 * @param string $key            The key the claim presents.
	 * @param int    $userId         The signed-in user who claims.
	 * @param string $dieAtStatement Optional. How a statement begins at which the process is killed,
	 *                               before it is sent; empty for none. Default empty.
	 * @return RunningProbe The running claim; its report names its answer or its refusal.
	 */
	protected function startClaim( string $orderUuid, string $key, int $userId, string $dieAtStatement = '' ): RunningProbe {
		$request = array(
			'uuid'             => $orderUuid,
			'order_key'        => $key,
			'user_id'          => $userId,
			'die_at_statement' => $dieAtStatement,
		);

		return ChildProcessProbe::start( __DIR__ . '/placement-probe.php', array( 'claim', base64_encode( (string) wp_json_encode( $request ) ) ) );
	}

	/**
	 * Starts, in a process of its own, the settlement of an order with the stub gateway's answer for its intent, as a webhook delivers it.
	 *
	 * @since 0.1.0
	 *
	 * @param string $orderUuid The order.
	 * @return RunningProbe The running settlement; its report names its outcome.
	 */
	protected function startSettlement( string $orderUuid ): RunningProbe {
		return ChildProcessProbe::start( __DIR__ . '/placement-probe.php', array( 'settle', $orderUuid ) );
	}

	/**
	 * Starts, in a process of its own, the end of a shopper's time to act, a capture, a void, or a capture killed once the provider made it, as the placement probe runs each.
	 *
	 * @since 0.2.0
	 *
	 * @param string               $mode    `window-end`, `capture`, `void` or `capture-and-die`.
	 * @param array<string, mixed> $request What the mode reads: `order_uuid`; `intent_uuid`, `user_id` and a void's
	 *                                      `reason`; and optionally `provider_file`, the memory of a FileProviderGateway.
	 * @return RunningProbe The running probe; its report names its answer or its refusal.
	 */
	protected function startPaymentProbe( string $mode, array $request ): RunningProbe {
		return ChildProcessProbe::start( __DIR__ . '/placement-probe.php', array( $mode, base64_encode( (string) wp_json_encode( $request ) ) ) );
	}

	/**
	 * Returns once the server shows a probe's statement waiting, and fails the test otherwise.
	 *
	 * Like awaitProbeWaiting(), but the statement is known by how it begins: a placement's
	 * statements carry values the test does not know, such as the time a hold expires. Between two
	 * looks it waits on the probe's output, never on a pause; a probe that ends first was never
	 * blocked, and fails the test with what it printed.
	 *
	 * @since 0.1.0
	 *
	 * @param RunningProbe $probe  The probe.
	 * @param string       $prefix How the statement begins, as the server shows it.
	 * @param string       $state  The process-list state of the wait: `updating` for an UPDATE
	 *                             waiting for a row lock.
	 */
	protected function awaitProbeSending( RunningProbe $probe, string $prefix, string $state ): void {
		if ( ! $this->awaitProbeSendingOrEnd( $probe, $prefix, $state ) ) {
			$this->fail( sprintf( "The probe ended before the server showed it waiting (%s) on: %s\nIts report: %s\nIts output:\n%s", $state, $prefix, $probe->reportSoFar(), $probe->output() ) );
		}
	}

	/**
	 * Returns once the server shows a probe's statement waiting, or the probe has ended, and tells which; fails the test when neither happens in time.
	 *
	 * For a test whose second side may run through without waiting when what it guards is broken:
	 * the test then asserts what came of it first, and that it waited after.
	 *
	 * @since 0.2.0
	 *
	 * @param RunningProbe $probe  The probe.
	 * @param string       $prefix How the statement begins, as the server shows it.
	 * @param string       $state  The process-list state of the wait.
	 * @return bool True when the server showed the statement waiting; false when the probe ended first.
	 */
	protected function awaitProbeSendingOrEnd( RunningProbe $probe, string $prefix, string $state ): bool {
		global $wpdb;

		$observer = $this->secondConnection();
		$query    = $wpdb->remove_placeholder_escape( (string) $wpdb->prepare( 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE COMMAND = %s AND STATE = %s AND INFO LIKE %s', 'Query', $state, $wpdb->esc_like( $prefix ) . '%' ) );
		$deadline = hrtime( true ) + self::PROBE_WAIT_MS * 1000000;

		while ( true ) {
			$waiting = '0' !== $observer->fetchValue( $query );

			if ( $probe->watch( 5 ) ) {
				return false;
			}

			if ( $waiting ) {
				return true;
			}

			if ( hrtime( true ) >= $deadline ) {
				$this->fail( sprintf( 'The server did not show the probe waiting (%1$s) on %2$s within %3$d ms.', $state, $prefix, self::PROBE_WAIT_MS ) );
			}
		}
	}

	/**
	 * Opens a second runner of the plugin's code: the container over a connection of its own, presenting a token of its own. It is closed in tear_down().
	 *
	 * @since 0.1.0
	 *
	 * @param FakeCartTokens $tokens The second runner's token seam.
	 * @return Container The container.
	 */
	protected function secondKernel( FakeCartTokens $tokens ): Container {
		$runner          = new SecondDatabase( $this->reporter() );
		$this->runners[] = $runner;

		return $this->kernelOver( $runner->db(), $tokens );
	}

	/**
	 * Plants a sellable variant, priced in the carts' currency and stocked; of a new product, published, unless it joins an existing one.
	 *
	 * A new product gets its post, published, the product, complete at generation 1, and its
	 * binding in the carts' locale; its id is the id of its first variant.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Its stock policy, and its item at the store's default location, which it creates when there is none.
	 *
	 * @param int    $onHand     Optional. The units on hand. Default 5.
	 * @param int    $priceMinor Optional. The net price, in minor units. Default 1000.
	 * @param string $title      Optional. The new product's post title. Default `Mug`.
	 * @param int    $product    Optional. The product the variant joins, the id its first variant
	 *                           returned; 0 for a new product. Default 0.
	 * @return int The variant's id.
	 */
	protected function sellable( int $onHand = 5, int $priceMinor = 1000, string $title = 'Mug', int $product = 0 ): int {
		$variant = self::variant();

		if ( 0 === $product ) {
			$product = $variant;

			$this->plantProduct( $product, $title );
		}

		$this->db->execute(
			'INSERT INTO %i ( id, uuid, product_id, sku, combination_hash, generation, is_enabled, created_at, updated_at ) VALUES ( %d, %s, %d, %s, %s, 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP() )',
			$this->table( CatalogTables::VARIANTS ),
			$variant,
			self::uuidOf( $variant, 'b' ),
			$product,
			'SKU-' . $variant,
			hash( 'sha256', 'variant ' . $variant )
		);
		$this->price( array( $variant => $priceMinor ) );
		$this->db->execute( 'INSERT INTO %i ( variant_id, updated_at ) VALUES ( %d, UTC_TIMESTAMP(6) )', $this->table( InventoryTables::POLICIES ), $variant );
		$this->db->execute(
			'INSERT INTO %i ( variant_id, location_id, on_hand, updated_at ) VALUES ( %d, %d, %d, UTC_TIMESTAMP(6) )',
			$this->table( InventoryTables::ITEMS ),
			$variant,
			StockTables::defaultLocation( $this->db ),
			$onHand
		);

		return $variant;
	}

	/**
	 * Plants a product and its post, published and bound in the carts' locale.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $productId The product's id.
	 * @param string $title     The post's title.
	 */
	private function plantProduct( int $productId, string $title ): void {
		global $wpdb;

		$wpdb->insert(
			$wpdb->posts,
			array(
				'post_title'            => $title,
				'post_name'             => 'placement-' . $productId,
				'post_status'           => 'publish',
				'post_type'             => ProductCapabilities::POST_TYPE,
				'post_date'             => '2026-09-01 00:00:00',
				'post_date_gmt'         => '2026-09-01 00:00:00',
				'post_modified'         => '2026-09-01 00:00:00',
				'post_modified_gmt'     => '2026-09-01 00:00:00',
				'post_content'          => '',
				'post_excerpt'          => '',
				'to_ping'               => '',
				'pinged'                => '',
				'post_content_filtered' => '',
			)
		);

		$postId        = (int) $wpdb->insert_id;
		$this->posts[] = $postId;

		$this->db->execute(
			"INSERT INTO %i ( id, uuid, source_post_id, generation_state, active_variant_generation, variant_count, enabled_variant_count, created_at, updated_at ) VALUES ( %d, %s, %d, 'complete', 1, 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(6) )",
			$this->table( CatalogTables::PRODUCTS ),
			$productId,
			self::uuidOf( $productId, 'a' ),
			$postId
		);
		$this->db->execute(
			'INSERT INTO %i ( post_id, product_id, locale, linked_at, created_at ) VALUES ( %d, %d, %s, UTC_TIMESTAMP(), UTC_TIMESTAMP() )',
			$this->table( CatalogTables::PRODUCT_POSTS ),
			$postId,
			$productId,
			self::LOCALE
		);
	}

	/**
	 * Plants Cart B's ten variants across eight products, each priced and stocked.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int> One variant per slot, in slot order.
	 */
	private function plantCartBVariants(): array {
		$variants = array();
		$products = array();

		for ( $slot = 0; $slot < ReferenceCarts::CART_B_VARIANTS; $slot++ ) {
			$product    = ReferenceCarts::productOfSlot( $slot );
			$variant    = $this->sellable( 10, Inputs::money( ReferenceCarts::unitPrice( $slot ), self::CURRENCY )->minorUnits(), 'Product ' . $product, $products[ $product ] ?? 0 );
			$variants[] = $variant;

			$products[ $product ] ??= $variant;
		}

		return $variants;
	}

	/**
	 * Plants Cart B's promotions, under codes no other cart of the test used, and returns the codes.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string> The codes, in the order they are applied.
	 */
	private function plantCartBCodes(): array {
		static $round = 0;

		++$round;

		$codes = array();

		foreach ( ReferenceCarts::CART_B_CODES as $code => $columns ) {
			$codes[] = $code . $round;

			$this->plantPromotion( $code . $round, $columns );
		}

		return $codes;
	}

	/**
	 * Starts a cart with lines of sellable variants and gives it a complete checkout: both addresses, an e-mail address and the stub payment method.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, int> $quantities Units by variant id.
	 * @param string[]        $codes      Optional. Promotion codes to apply first, each planted. Default none.
	 * @return Cart The cart, with its lines, at the version its checkout's write left.
	 *
	 * @phpstan-param list<string> $codes
	 */
	protected function readyCart( array $quantities, array $codes = array() ): Cart {
		$cart = $this->startCart( $quantities );

		foreach ( $codes as $code ) {
			$cart = $this->service->applyPromotionCode( $code, $cart->version, self::guest() );
		}

		$this->checkout->update(
			array(
				'cart_version'       => $cart->version,
				'billing_address'    => self::wireAddress( Carrier::BILLING, 'US', 'ada@example.com' ),
				'shipping_address'   => self::wireAddress( Carrier::SHIPPING, 'US' ),
				'payment_method_key' => StubGateway::ID,
			),
			self::guest()
		);

		$ready = $this->service->current();

		$this->assertNotNull( $ready );

		return $ready;
	}

	/**
	 * Plants Cart B's variants and promotions, and starts Cart B with its codes and a complete checkout.
	 *
	 * Each call plants new variants, and its codes under names no earlier call of the test used.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int> Cart B's variants, one per slot, in slot order.
	 */
	protected function readyCartB(): array {
		$variants = $this->plantCartBVariants();

		$this->readyCart( self::quantities( ReferenceCarts::cartB( $variants ) ), $this->plantCartBCodes() );

		return $variants;
	}

	/**
	 * Returns the units of lines, by variant.
	 *
	 * @since 0.1.0
	 *
	 * @param CartLine[] $lines The lines.
	 * @return array<int, int> Units by variant id.
	 *
	 * @phpstan-param list<CartLine> $lines
	 */
	protected static function quantities( array $lines ): array {
		$quantities = array();

		foreach ( $lines as $line ) {
			$quantities[ $line->variantId ] = $line->quantity;
		}

		return $quantities;
	}

	/**
	 * Returns a placement's input for the request's cart as it is now: its version, its grand total and currency, a key and a payment token.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key   Optional. The idempotency key. Default `attempt-1`.
	 * @param string $token Optional. The payment token. Default APPROVE.
	 * @return array<string, mixed> The input.
	 */
	protected function placeInput( string $key = 'attempt-1', string $token = self::APPROVE ): array {
		$carts = $this->kernel->get( CartService::class );
		$cart  = $carts->current();

		$this->assertNotNull( $cart );

		$grand = $carts->calculation( $cart )->totals->summary->grand;

		return array(
			'idempotency_key'   => $key,
			'cart_version'      => $cart->version,
			'grand_total_minor' => $grand->minorUnits(),
			'currency'          => $grand->currency()->code(),
			'payment_data'      => array( 'payment_token' => $token ),
		);
	}

	/**
	 * Writes the request's cart's checkout through the production wiring, with a payment method and, optionally, values of the custom fields.
	 *
	 * @since 0.2.0
	 *
	 * @param int                   $version The cart's version.
	 * @param string                $method  The payment method.
	 * @param array<string, string> $values  Optional. The custom fields' values, by field key. Default none.
	 */
	protected function writeCheckout( int $version, string $method, array $values = array() ): void {
		$custom = array();

		foreach ( $values as $key => $value ) {
			$custom[] = array(
				Carrier::KEY   => $key,
				Carrier::VALUE => $value,
			);
		}

		$this->kernel->get( UpdateCheckoutSession::class )->update(
			array(
				'cart_version'       => $version,
				'billing_address'    => self::wireAddress( Carrier::BILLING, 'US', 'ada@example.com' ),
				'shipping_address'   => self::wireAddress( Carrier::SHIPPING, 'US' ),
				'payment_method_key' => $method,
				'custom_fields'      => $custom,
			),
			self::guest()
		);
	}

	/**
	 * Stores the store's choice of accounts at checkout, as the settings operations keep it; a placement of a new request reads it.
	 *
	 * @since 0.2.0
	 *
	 * @param AccountsAtCheckout $choice The choice.
	 */
	protected function chooseAccounts( AccountsAtCheckout $choice ): void {
		( new SettingsStore( Settings::registry(), $this->db ) )->writeScalars( array( CheckoutSettings::ACCOUNTS => $choice->value ) );
	}

	/**
	 * Places an order of one unit from a cart of its own, its checkout written with an email address, approved, and returns its uuid and the key the placement answered.
	 *
	 * @since 0.2.0
	 *
	 * @param Actor  $actor Who places it.
	 * @param string $email The address typed at checkout.
	 * @param string $key   The placement's idempotency key.
	 * @return array{uuid: string, key: string} The order.
	 */
	protected function placeWithEmail( Actor $actor, string $email, string $key ): array {
		$cart = $this->startCart( array( $this->sellable() => 1 ) );

		$this->kernel->get( UpdateCheckoutSession::class )->update(
			array(
				'cart_version'       => $cart->version,
				'billing_address'    => self::wireAddress( Carrier::BILLING, 'US', $email ),
				'shipping_address'   => self::wireAddress( Carrier::SHIPPING, 'US' ),
				'payment_method_key' => StubGateway::ID,
			),
			self::guest()
		);

		$answer = $this->freshPlacement()->place( $this->placeInput( $key ), $actor );

		$this->assertSame( 'approved', $answer['outcome'] ?? null, 'The order was placed.' );

		return array(
			'uuid' => (string) $answer['order_uuid'],
			'key'  => (string) $answer['order_key'],
		);
	}

	/**
	 * Builds the placement of a new request, whose gateway registry registers the gateways as they are now.
	 *
	 * @since 0.2.0
	 *
	 * @return PlaceOrder The placement.
	 */
	protected function freshPlacement(): PlaceOrder {
		$this->kernel = $this->kernelOver( $this->db, $this->tokens );

		return $this->kernel->get( PlaceOrder::class );
	}

	/**
	 * Reads an order's committed status, payment status and hold, by uuid, as connection B sees them.
	 *
	 * @since 0.1.0
	 *
	 * @param SecondConnection $b    Connection B.
	 * @param string           $uuid The order's uuid.
	 * @return array{id: int, status: string, payment_status: string, hold_group: string|null, has_unreconciled_money: int}|null The order, or null.
	 *
	 * @phpstan-impure
	 */
	protected function committedOrder( SecondConnection $b, string $uuid ): ?array {
		$row = $b->fetchRow( sprintf( "SELECT id, status, payment_status, hold_group, has_unreconciled_money FROM `%s` WHERE uuid = '%s'", $this->table( OrderTables::ORDERS ), $uuid ) );

		return null === $row ? null : array(
			'id'                     => (int) $row['id'],
			'status'                 => (string) $row['status'],
			'payment_status'         => (string) $row['payment_status'],
			'hold_group'             => null === $row['hold_group'] ? null : (string) $row['hold_group'],
			'has_unreconciled_money' => (int) $row['has_unreconciled_money'],
		);
	}

	/**
	 * Reads an item's committed counters, as connection B sees them.
	 *
	 * @since 0.1.0
	 *
	 * @param SecondConnection $b         Connection B.
	 * @param int              $variantId The item.
	 * @return array{0: int, 1: int, 2: int} on_hand, allocated and held.
	 */
	protected function committedStock( SecondConnection $b, int $variantId ): array {
		$row = $b->fetchRow( sprintf( 'SELECT on_hand, allocated, held FROM `%s` WHERE variant_id = %d', $this->table( InventoryTables::ITEMS ), $variantId ) );

		return null === $row ? array( -1, -1, -1 ) : array( (int) $row['on_hand'], (int) $row['allocated'], (int) $row['held'] );
	}

	/**
	 * Counts committed rows of a table, as connection B sees them.
	 *
	 * @since 0.1.0
	 *
	 * @param SecondConnection $b     Connection B.
	 * @param string           $table The table's unprefixed name.
	 * @param string           $where Optional. A condition. Default every row.
	 * @return int The count.
	 */
	protected function committedCount( SecondConnection $b, string $table, string $where = '1 = 1' ): int {
		return (int) $b->fetchValue( sprintf( 'SELECT COUNT(*) FROM `%s` WHERE %s', $this->table( $table ), $where ) );
	}

	/**
	 * Counts committed outbox rows of an event, as connection B sees them.
	 *
	 * @since 0.1.0
	 *
	 * @param SecondConnection $b         Connection B.
	 * @param string           $eventName The event's name.
	 * @return int The count.
	 */
	protected function committedEventRows( SecondConnection $b, string $eventName ): int {
		return $this->committedCount( $b, OutboxTable::NAME, sprintf( "event_name = '%s'", $eventName ) );
	}

	/**
	 * Builds a uuid from a number, unique per test run and kind.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $number The number.
	 * @param string $kind   One hexadecimal letter that tells products from variants.
	 * @return string The uuid.
	 */
	private static function uuidOf( int $number, string $kind ): string {
		return sprintf( '0192a4b3-7c5d-7e8f-9a0b-%s%011d', $kind, $number );
	}
}
