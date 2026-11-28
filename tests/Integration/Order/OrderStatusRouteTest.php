<?php
/**
 * Tests the order-status read through the production wiring: who may read an order, and what everyone else gets
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Order;

use SEOCart\Application\Operations\RestBinding;
use SEOCart\Cart\Interfaces\StoreApi\CartTokenTransport;
use SEOCart\Order\Domain\InsertedOrder;
use SEOCart\Order\Domain\OrderStatus;
use SEOCart\Order\Domain\PaymentStatus;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Order\Interfaces\StoreApi\OrderStoreOperations;
use SEOCart\Platform\Database\Schema\DdlGenerator;
use SEOCart\Platform\Database\Schema\SchemaVerifier;
use SEOCart\Platform\Database\SchemaOperations;
use SEOCart\Platform\Kernel\Container;
use SEOCart\Platform\Kernel\Modules;
use SEOCart\Platform\RateLimiter\Migrations\CreateRateCountersMigration;
use SEOCart\Support\Clock;
use SEOCart\Tests\Support\CreatesUsers;
use SEOCart\Tests\Support\Customer\CustomerRecords;
use SEOCart\Tests\Support\Doubles\SequentialIdGenerator;
use SEOCart\Tests\Support\KernelContainer;
use SEOCart\Tests\Support\KernelHooks;
use SEOCart\Tests\Support\OperationSurfaces;
use SEOCart\Tests\Support\Order\ClaimsOrders;
use SEOCart\Tests\Support\Order\NewOrders;
use SEOCart\Tests\Support\Order\OrderTestCase;
use SEOCart\Tests\Support\Order\StoreOrderSurfaces;
use SEOCart\Tests\Support\Pricing\PricesInCurrencies;
use SEOCart\Tests\Support\ServesRequests;
use Spy_REST_Server;

/**
 * The storefront's order surfaces through their real routes, `order.get_status`, `order.list_own`, `order.get_own` and `order.claim_order`: the five cases of who may see an order on each, and one answer for every refusal.
 *
 * The five cases run on every surface StoreOrderSurfaces lists, which a unit test holds to the
 * operation registry: (1) a guest with the order's key; (2) a guest without one; (3) a logged-in
 * user who does not own it, another customer and an administrator, without a key and with
 * another order's key; (4) its customer, logged in, without a key; (5) its expired key, and its
 * customer once the key has expired. The status read opens the order to 1 and 4 and to its
 * customer in 5; the list lists it for its customer alone: a key opens one order, never a list;
 * the owner's read, which answers the order's addresses, opens it to its customer alone: a key
 * opens no address; and the claim (`order.claim_order`), run on the order its owner has already,
 * answers the owner's repeat as done and refuses everyone else, a visitor with the key included.
 *
 * The real Modules::register() and subscribe() serve the production operations on a spy server,
 * over the test's connection and real order tables, the way WordPress serves a request from the
 * web. The customers are real: real WordPress users, each with the customer record a first order
 * gives them, linked at their own registration time, and the orders placed for those records. A
 * logged-in user signs in as a browser does, with the login cookie and a REST nonce.
 *
 * Every refusal is `order.not_found`: no such order, an order that is not the caller's, a wrong
 * key and an expired key give the same status, the same headers and the same bytes.
 *
 * No answer sets a cookie. A cookie can leave in three ways, and each is watched: as a header the
 * REST server sends, which the spy server records; through the plugin's one cookie sender, the
 * cart token's transport, whose sender records here instead of calling setcookie(), as the cart's
 * tests do; and by a setcookie() of its own. The suite has printed before any test runs, so PHP
 * refuses that call with a "headers already sent" warning, which PHPUnit turns into an error:
 * the read then fails instead of answering. The source scan of cookie senders refuses the call
 * anywhere in the plugin as well.
 *
 * Planted violations, each named on its test.
 *
 * @since 0.1.0
 */
final class OrderStatusRouteTest extends OrderTestCase {

	use ClaimsOrders;
	use CreatesUsers;
	use CustomerRecords;
	use PricesInCurrencies;
	use ServesRequests;

	/**
	 * The server.
	 *
	 * @since 0.1.0
	 *
	 * @var Spy_REST_Server
	 */
	private Spy_REST_Server $server;

	/**
	 * The name of every cookie the cart token's transport sent.
	 *
	 * @since 0.1.0
	 *
	 * @var list<string>
	 */
	private array $cookies = array();

	/**
	 * Wires the kernel over the test's connection, with a recording cookie sender, creates the customer records' table, and boots a spy server.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The real customer records, in place of a double.
	 */
	public function set_up(): void {
		parent::set_up();

		$this->saveRequestGlobals();
		$this->createCustomerTable();

		// A claim is a Store API write, counted in its rate limit, and asks the schema gate: the store is installed, its schema current.
		( new CreateRateCountersMigration() )->up( new SchemaOperations( $this->db, new DdlGenerator(), new SchemaVerifier( $this->db ) ) );
		$this->plantBootRecord();

		$container = KernelContainer::build(
			$this->db,
			$this->reporter(),
			array(
				CartTokenTransport::class => fn( Container $c ): CartTokenTransport => new CartTokenTransport(
					$c->get( Clock::class ),
					function ( string $name ): void {
						$this->cookies[] = $name;
					}
				),
			)
		);

		add_filter( 'wp_rest_server_class', static fn(): string => Spy_REST_Server::class );
		KernelHooks::detach( 'rest_api_init', 'wp_abilities_api_categories_init', 'wp_abilities_api_init' );
		OperationSurfaces::discard();
		Modules::subscribe( $container );

		$server = rest_get_server();

		$this->assertInstanceOf( Spy_REST_Server::class, $server );

		$this->server = $server;
	}

	/**
	 * Restores the request globals and the installation record, discards the server and deletes the users.
	 *
	 * @since 0.1.0
	 */
	public function tear_down(): void {
		$this->restoreRequestGlobals();

		OperationSurfaces::discard();

		$this->removeBootRecord();
		$this->deleteCreatedUsers();

		parent::tear_down();
	}

	/**
	 * Tests the five cases on every storefront surface that shows an order, case 3 first, as a table of what each surface answered.
	 *
	 * Each cell is the status and whether the answer showed the order: the status read's body is
	 * the order, the list's holds it among its rows. The table is printed.
	 *
	 * Planted violations, each shown red and removed: in OrderAccessPolicy::grants(), add
	 * `if ( is_user_logged_in() ) { return true; }` first: case 3 opens the order on the status
	 * read; in MysqlOrderRepository::OWN_ORDERS, drop `customer_id = %d AND` (and its value): case 3
	 * lists the order to another customer; in OwnOrdersRead::list(), when the request carries the
	 * key header, list the order the key opens: case 1 lists the order to a guest; in
	 * AccountOrderRead::read(), hand authorize() the key header's value: case 1 shows the order, with
	 * its addresses, on the owner's read.
	 *
	 * @since 0.2.0
	 */
	public function test_the_five_cases_on_every_storefront_order_surface(): void {
		$owner       = $this->createUser( 'subscriber' );
		$order       = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $owner, self::registeredAt( $owner ) ) ) );
		$someoneElse = $this->createUser( 'subscriber' );
		$theirs      = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $someoneElse, self::registeredAt( $someoneElse ) ) ) );
		$admin       = $this->createUser( 'administrator' );
		$key         = array( OrderStoreOperations::KEY_HEADER => $order->accessKey );
		$otherKey    = array( OrderStoreOperations::KEY_HEADER => $theirs->accessKey );
		$runners     = array(
			OrderStoreOperations::GET_STATUS => function ( array $headers ) use ( $order ): array {
				$read = $this->read( $order->uuid, $headers );
				$uuid = $read['body']['uuid'] ?? null;

				return array( $read['status'], 200 === $read['status'] && $uuid === $order->uuid );
			},
			OrderStoreOperations::LIST_OWN   => function ( array $headers ) use ( $order ): array {
				// The order is named in the query too: a list that let a key open a row would show it.
				$list = $this->listOwn( $headers, array( 'uuid' => $order->uuid ) );

				return array( $list['status'], in_array( $order->uuid, array_column( (array) ( $list['body']['orders'] ?? array() ), 'uuid' ), true ) );
			},
			OrderStoreOperations::GET_OWN    => function ( array $headers ) use ( $order ): array {
				$read = $this->readOwn( $order->uuid, $headers );
				$uuid = $read['body']['uuid'] ?? null;

				return array( $read['status'], 200 === $read['status'] && $uuid === $order->uuid );
			},
			// The order is its owner's already: only the owner's repeat is answered as done.
			OrderStoreOperations::CLAIM      => function ( array $headers ) use ( $order ): array {
				$claimed = $this->claim( $order->uuid, $headers );
				$uuid    = $claimed['body']['uuid'] ?? null;

				return array( $claimed['status'], 200 === $claimed['status'] && $uuid === $order->uuid );
			},
		);
		$cases    = array(
			'3. another customer, no key'               => fn(): array => $this->logIn( $someoneElse ),
			'3. another customer, another order\'s key' => fn(): array => $this->logIn( $someoneElse ) + $otherKey,
			'3. an administrator, no key'               => fn(): array => $this->logIn( $admin ),
			'3. an administrator, another order\'s key' => fn(): array => $this->logIn( $admin ) + $otherKey,
			'1. a guest with the order\'s key'          => fn(): array => $this->asGuest() + $key,
			'2. a guest without a key'                  => fn(): array => $this->asGuest(),
			'4. the customer, logged in, no key'        => fn(): array => $this->logIn( $owner ),
			'5. a guest with the expired key'           => fn(): array => $this->asGuest() + $key,
			'5. the customer, logged in, once the key expired' => fn(): array => $this->logIn( $owner ),
		);
		$expected = array(
			OrderStoreOperations::GET_STATUS => array( '404', '404', '404', '404', '200 shown', '404', '200 shown', '404', '200 shown' ),
			OrderStoreOperations::LIST_OWN   => array( '200', '200', '200', '200', '200', '200', '200 shown', '200', '200 shown' ),
			OrderStoreOperations::GET_OWN    => array( '404', '404', '404', '404', '404', '404', '200 shown', '404', '200 shown' ),
			OrderStoreOperations::CLAIM      => array( '404', '404', '404', '404', '404', '404', '200 shown', '404', '200 shown' ),
		);
		$table    = array();

		foreach ( StoreOrderSurfaces::FIVE_CASES as $surface ) {
			$this->assertArrayHasKey( $surface, $runners, "{$surface} is a storefront surface that shows an order, and no five cases run on it here." );

			$this->expireKey( $order, '+ INTERVAL 1 HOUR' );

			foreach ( $cases as $case => $headers ) {
				if ( str_starts_with( $case, '5.' ) ) {
					$this->expireKey( $order, '- INTERVAL 1 SECOND' );
				}

				list( $status, $shown ) = $runners[ $surface ]( $headers() );

				$table[ $surface ][ $case ] = $status . ( $shown ? ' shown' : '' );
			}
		}

		$lines = array( sprintf( '%-52s %-18s %-18s %-18s %s', 'case', OrderStoreOperations::GET_STATUS, OrderStoreOperations::LIST_OWN, OrderStoreOperations::GET_OWN, OrderStoreOperations::CLAIM ) );

		foreach ( array_keys( $cases ) as $case ) {
			$lines[] = sprintf( '%-52s %-18s %-18s %-18s %s', $case, $table[ OrderStoreOperations::GET_STATUS ][ $case ] ?? '-', $table[ OrderStoreOperations::LIST_OWN ][ $case ] ?? '-', $table[ OrderStoreOperations::GET_OWN ][ $case ] ?? '-', $table[ OrderStoreOperations::CLAIM ][ $case ] ?? '-' );
		}

		fwrite( STDOUT, "\nThe five cases on every storefront order surface:\n  " . implode( "\n  ", $lines ) . "\n" );

		foreach ( StoreOrderSurfaces::FIVE_CASES as $surface ) {
			$this->assertSame( array_combine( array_keys( $cases ), $expected[ $surface ] ), $table[ $surface ], "The five cases on {$surface}." );
		}
	}

	/**
	 * Tests that a logged-in customer's three refusals, an order that does not exist, a guest's order and another customer's order, are the same answer, at two reads each, on the status read and on the owner's read.
	 *
	 * The actor's customer is asked before the order is read, whatever the order turns out to be,
	 * so neither the answer nor the work tells an order that exists from one that does not, or a
	 * guest's from another customer's.
	 *
	 * Planted violation: in OrderAccessPolicy::authorize(), ask for the actor's customer only once
	 * the order is found to have one: the unknown uuid's and the guest order's refusals then cost
	 * one read, and the other customer's two.
	 *
	 * @since 0.2.0
	 */
	public function test_a_logged_in_customers_refusals_are_one_answer_at_two_reads_each(): void {
		global $wpdb;

		$plugin   = '/' . preg_quote( $wpdb->prefix . 'seocart_', '/' ) . '/';
		$actor    = $this->createUser( 'subscriber' );
		$other    = $this->createUser( 'subscriber' );
		$refusals = array(
			'an order that does not exist' => SequentialIdGenerator::nth( 999999 ),
			'a guest\'s order'             => $this->place()->uuid,
			'another customer\'s order'    => $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $other, self::registeredAt( $other ) ) ) )->uuid,
		);
		$readers  = array(
			'the status read'   => fn( string $uuid, array $headers ): array => $this->read( $uuid, $headers ),
			'the owner\'s read' => fn( string $uuid, array $headers ): array => $this->readOwn( $uuid, $headers ),
		);

		$this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $actor, self::registeredAt( $actor ) ) ) );

		foreach ( $readers as $surface => $reader ) {
			$answers = array();
			$reads   = array();

			foreach ( $refusals as $refusal => $uuid ) {
				$read = null;
				$log  = $this->captureQueries(
					function () use ( $reader, $uuid, $actor, &$read ): void {
						$read = $reader( $uuid, $this->logIn( $actor ) );
					}
				);

				$this->assertNotNull( $read );
				$this->assertNotFound( $read, ucfirst( $refusal ) . ", on {$surface}" );

				$answers[ $refusal ] = $this->comparable( $read );
				$reads[ $refusal ]   = $log->matching( $plugin )->count();
			}

			$this->assertCount( 1, array_unique( array_map( 'wp_json_encode', $answers ) ), "The refusals of {$surface} can be told apart:\n" . (string) wp_json_encode( $answers, JSON_PRETTY_PRINT ) );
			$this->assertSame( array_fill_keys( array_keys( $refusals ), 2 ), $reads, "Each refusal of {$surface} costs the actor's customer and the access check." );
		}
	}

	/**
	 * Tests that the list holds the customer's orders alone, newest first, without the declined attempts, a page at a time, and refuses a page larger than its most.
	 *
	 * @since 0.2.0
	 */
	public function test_the_list_holds_the_customers_orders_newest_first_without_declined_attempts(): void {
		$owner    = $this->createUser( 'subscriber' );
		$customer = $this->plantCustomer( $owner, self::registeredAt( $owner ) );
		$placed   = array();

		foreach ( range( 1, 4 ) as $nth ) {
			$placed[ $nth ] = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $customer ) );
		}

		$this->plantStatus( $placed[3]->id, OrderStatus::Failed, PaymentStatus::Failed );
		$this->place();

		$first  = $this->listOwn( $this->logIn( $owner ), array( 'per_page' => '2' ) );
		$second = $this->listOwn(
			$this->logIn( $owner ),
			array(
				'per_page' => '2',
				'page'     => '2',
			)
		);

		$this->assertSame( 200, $first['status'], (string) wp_json_encode( $first['body'] ) );
		$this->assertSame( array( $placed[4]->uuid, $placed[2]->uuid ), array_column( $first['body']['orders'], 'uuid' ), 'Newest first, the declined attempt left out.' );
		$this->assertTrue( $first['body']['has_more'] );
		$this->assertSame( array( $placed[1]->uuid ), array_column( $second['body']['orders'], 'uuid' ) );
		$this->assertFalse( $second['body']['has_more'] );
		$this->assertSame(
			array(
				'uuid'               => $placed[4]->uuid,
				'order_number'       => $placed[4]->orderNumber,
				'status'             => 'pending_payment',
				'payment_status'     => 'unpaid',
				'fulfillment_status' => 'unfulfilled',
				'currency'           => 'USD',
				'grand_total_minor'  => 3080,
			),
			array_diff_key( $first['body']['orders'][0], array( 'placed_at' => true ) ),
			'A row names the order, and carries no address and no email.'
		);
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) $first['body']['orders'][0]['placed_at'] );
		$this->assertNotStore( $first );

		$tooLarge = $this->listOwn( $this->logIn( $owner ), array( 'per_page' => (string) ( OrderStoreOperations::MOST_PER_PAGE + 1 ) ) );

		$this->assertSame( 400, $tooLarge['status'] );
		$this->assertErrorShape( $tooLarge['body'], 'rest_invalid_param', 400 );
	}

	/**
	 * Tests that a login cookie sent without its REST nonce is a visitor's request: the status read refuses the order to it, and the list lists nothing.
	 *
	 * @since 0.2.0
	 */
	public function test_a_login_cookie_without_its_nonce_is_a_visitor(): void {
		$owner = $this->createUser( 'subscriber' );
		$order = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $owner, self::registeredAt( $owner ) ) ) );

		$this->assertSame( 200, $this->listOwn( $this->logIn( $owner ) )['status'] );

		$this->logIn( $owner );
		$list = $this->listOwn();

		$this->logIn( $owner );
		$this->assertNotFound( $this->read( $order->uuid ), 'The customer\'s cookie without the nonce' );
		$this->assertSame( 200, $list['status'] );
		$this->assertSame( array(), $list['body']['orders'], 'The customer\'s cookie without the nonce lists nothing.' );
	}

	/**
	 * Tests that the list costs no read for a visitor and two for a customer: the customer, and the page, whatever its length.
	 *
	 * Planted violation: in OrderAccessPolicy::ownOrders(), read the page before asking whether the
	 * actor is a customer: the visitor's list costs a read.
	 *
	 * @since 0.2.0
	 */
	public function test_the_list_costs_nothing_for_a_visitor_and_two_reads_for_a_customer(): void {
		global $wpdb;

		$plugin   = '/' . preg_quote( $wpdb->prefix . 'seocart_', '/' ) . '/';
		$owner    = $this->createUser( 'subscriber' );
		$customer = $this->plantCustomer( $owner, self::registeredAt( $owner ) );

		foreach ( range( 1, 3 ) as $nth ) {
			$this->place( NewOrders::forTwoLines( 'USD', 'USD', $customer ) );
		}

		$visitor = $this->captureQueries(
			function (): void {
				$this->assertSame( array(), $this->listOwn( $this->asGuest() )['body']['orders'] ?? null );
			}
		);
		$listed  = $this->captureQueries(
			function () use ( $owner ): void {
				$this->assertCount( 3, $this->listOwn( $this->logIn( $owner ) )['body']['orders'] ?? array() );
			}
		);

		$this->assertQueryCount( 0, $visitor->matching( $plugin ), 'a visitor\'s list' );
		$this->assertQueryCount( 2, $listed->matching( $plugin ), 'a customer\'s list: their customer, then the page' );
	}

	/**
	 * Tests that a logged-in user who is not the order's customer is refused, without a key and with a valid key for another order: another customer, and an administrator who is no customer.
	 *
	 * Written first: an exemption for logged-in users is the shape of both documented
	 * vulnerabilities the policy exists to prevent. The key of the user's own order still opens
	 * that order: being logged in neither grants nor withholds anything. An administrator is
	 * refused like anyone: a capability grants nothing on a storefront route.
	 *
	 * Planted violation: in OrderAccessPolicy::grants(), add `if ( is_user_logged_in() ) { return true; }`
	 * first. The non-owner then reads the order.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Real customer records; an administrator in the same seat.
	 */
	public function test_a_logged_in_customer_who_does_not_own_the_order_is_refused_with_or_without_a_key(): void {
		$owner         = $this->createUser( 'subscriber' );
		$order         = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $owner, self::registeredAt( $owner ) ) ) );
		$someoneElse   = $this->createUser( 'subscriber' );
		$another       = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $someoneElse, self::registeredAt( $someoneElse ) ) ) );
		$administrator = $this->createUser( 'administrator' );
		$guestOrder    = $this->place();

		$attempts = array(
			'without a key'             => array(),
			'with another order\'s key' => array( OrderStoreOperations::KEY_HEADER => $another->accessKey ),
		);

		foreach ( array(
			'another customer'                    => $someoneElse,
			'an administrator who is no customer' => $administrator,
		) as $who => $user ) {
			foreach ( $attempts as $attempt => $headers ) {
				$this->assertNotFound( $this->read( $order->uuid, $this->logIn( $user ) + $headers ), "{$who}, logged in, {$attempt}" );
			}
		}

		$own = $this->read( $another->uuid, $this->logIn( $someoneElse ) + array( OrderStoreOperations::KEY_HEADER => $another->accessKey ) );

		$this->assertSame( 200, $own['status'], 'A key opens its order to a logged-in user as to a guest.' );
		$this->assertSame( $another->uuid, $own['body']['uuid'] ?? null );

		$keyed = $this->read( $guestOrder->uuid, $this->logIn( $administrator ) + array( OrderStoreOperations::KEY_HEADER => $guestOrder->accessKey ) );

		$this->assertSame( 200, $keyed['status'], 'A key opens its order to an administrator as to a guest.' );
	}

	/**
	 * Tests that a guest with the order's key in the header reads the order.
	 *
	 * The answer is exactly the declared figures and the lines as the order recorded them: no
	 * email, no address, never cached, no cookie.
	 *
	 * Planted violation: in OrderStatusRead::read(), call `setcookie( 'seocart_seen', '1' )`. PHP
	 * refuses it, and the read answers 500 instead of 200.
	 *
	 * @since 0.1.0
	 */
	public function test_a_guest_with_the_orders_key_reads_it(): void {
		$order    = $this->place( NewOrders::forTwoLines( 'EUR', 'USD' ) );
		$lines    = $this->orders->findByUuid( $order->uuid )->lines;
		$expected = array(
			'uuid'                 => $order->uuid,
			'order_number'         => $order->orderNumber,
			'status'               => 'pending_payment',
			'payment_status'       => 'unpaid',
			'currency'             => 'EUR',
			'subtotal_minor'       => 2500,
			'discount_total_minor' => 200,
			'shipping_total_minor' => 500,
			'fee_total_minor'      => 0,
			'tax_total_minor'      => 280,
			'grand_total_minor'    => 3080,
			'paid_minor'           => 0,
			'refunded_minor'       => 0,
			'due_minor'            => 3080,
			'transfer_days'        => null,
			'display'              => array(
				'tax_display'    => 'incl',
				'subtotal_minor' => 2730,
				'discount_minor' => -200,
				'shipping_minor' => 550,
				'fee_minor'      => 0,
				'tax_minor'      => 280,
				'total_minor'    => 3080,
			),
			'lines'                => array(
				array(
					'line_uuid'           => $lines[0]->lineUuid,
					'title'               => 'Tee',
					'variant_label'       => 'Medium',
					'sku'                 => 'TEE-M',
					'quantity'            => 2,
					'unit_price_minor'    => 1000,
					'unit_amount_basis'   => 'net',
					'line_subtotal_minor' => 2000,
					'line_discount_minor' => 200,
					'line_tax_minor'      => 180,
					'line_total_minor'    => 1980,
					'line_display_minor'  => 2180,
				),
				array(
					'line_uuid'           => $lines[1]->lineUuid,
					'title'               => 'Mug',
					'variant_label'       => '',
					'sku'                 => 'MUG-1',
					'quantity'            => 1,
					'unit_price_minor'    => 500,
					'unit_amount_basis'   => 'net',
					'line_subtotal_minor' => 500,
					'line_discount_minor' => 0,
					'line_tax_minor'      => 50,
					'line_total_minor'    => 550,
					'line_display_minor'  => 550,
				),
			),
		);

		$read = $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ) );

		$this->assertSame( 200, $read['status'], (string) wp_json_encode( $read['body'] ) );
		$this->assertSame( $expected, $read['body'], 'The answer is the order\'s figures, and nothing personal.' );
		$this->assertNotStore( $read );
	}

	/**
	 * Tests that the read answers the rows to print on the basis each order recorded, which add up to its total, and each line's figure among them.
	 *
	 * The same cart priced once without tax and once with it, at 20 % with 10 % off and shipping
	 * at 4.99 without tax: the first is shown without tax, the second with it, its shipping row
	 * 5.99. The test adds the figures up; a client never has to.
	 *
	 * @since 0.2.0
	 */
	public function test_the_read_answers_the_rows_to_print_on_the_orders_basis(): void {
		$expected = array(
			'excl' => array( array( 3998, 2205 ), array( 6203, -621, 499, 0, 1217, 7298 ) ),
			'incl' => array( array( 3998, 2205 ), array( 6203, -621, 599, 0, 1031, 6181 ) ),
		);

		foreach ( $expected as $mode => list( $lines, $rows ) ) {
			$order = $this->place( NewOrders::pricedTenPercentOff( 'incl' === $mode ) );
			$read  = $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ) );

			$this->assertSame( 200, $read['status'], (string) wp_json_encode( $read['body'] ) );

			$display = $read['body']['display'] ?? array();

			$this->assertSame( array_combine( array( 'tax_display', 'subtotal_minor', 'discount_minor', 'shipping_minor', 'fee_minor', 'tax_minor', 'total_minor' ), array_merge( array( $mode ), $rows ) ), $display );
			$this->assertSame( $lines, array_column( $read['body']['lines'], 'line_display_minor' ) );
			$this->assertSame( $display['subtotal_minor'], array_sum( $lines ), 'The lines add up to the subtotal row.' );
			$this->assertSame( $read['body']['grand_total_minor'], $display['subtotal_minor'] + $display['discount_minor'] + $display['shipping_minor'] + $display['fee_minor'] + ( 'excl' === $mode ? $display['tax_minor'] : 0 ), 'The rows add up to the total.' );
		}
	}

	/**
	 * Tests that a key in the query never opens an order, and its refusal does not tell a right key from a wrong one.
	 *
	 * A key in a URL lands in logs the plugin cannot redact. The key is a header input, so a
	 * request that sends it in the query is refused as a bad request (`rest_invalid_param`, 400)
	 * before the service runs: the order is never looked up, so the answer is the same whether the
	 * key is the order's, another order's or made up, whether the order exists or not, and it
	 * does not carry the key. The key in the header still opens the order.
	 *
	 * Planted violation: in OrderStoreOperations::getStatus(), drop the `headers:` argument of the
	 * RestBinding. `order_key` is then an ordinary query input, and the right key in the query
	 * opens the order with a 200.
	 *
	 * @since 0.1.0
	 */
	public function test_a_key_in_the_query_is_refused_whatever_it_is(): void {
		$order   = $this->place();
		$another = $this->place();

		$refusals = array(
			'the right key'        => $this->read( $order->uuid, $this->asGuest(), array( OrderStoreOperations::KEY => $order->accessKey ) ),
			'another order\'s key' => $this->read( $order->uuid, $this->asGuest(), array( OrderStoreOperations::KEY => $another->accessKey ) ),
			'a made-up key'        => $this->read( $order->uuid, $this->asGuest(), array( OrderStoreOperations::KEY => str_repeat( '0', 32 ) ) ),
			'no such order'        => $this->read( SequentialIdGenerator::nth( 999999 ), $this->asGuest(), array( OrderStoreOperations::KEY => $order->accessKey ) ),
		);
		$answers  = array();

		foreach ( $refusals as $refusal => $read ) {
			$this->assertSame( 400, $read['status'], "A request with {$refusal} in the query: " . (string) wp_json_encode( $read['body'] ) );
			$this->assertErrorShape( $read['body'], 'rest_invalid_param', 400 );
			$this->assertStringNotContainsString( $order->accessKey, $read['raw'], 'The refusal carries the key.' );

			$answers[ $refusal ] = $this->comparable( $read );
		}

		$this->assertCount( 1, array_unique( array_map( 'wp_json_encode', $answers ) ), "A key in the query is answered differently by what it is:\n" . (string) wp_json_encode( $answers, JSON_PRETTY_PRINT ) );
		$this->assertSame( 200, $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ) )['status'], 'The same key in the header opens the order.' );
		$this->assertSame( 400, $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ), array( OrderStoreOperations::KEY => $order->accessKey ) )['status'], 'The right key in the header does not excuse a copy in the query: the copy has already reached the URL.' );
	}

	/**
	 * Tests that a guest without a key is refused, as is one whose key is empty: an order without a customer belongs to no actor.
	 *
	 * Planted violation: in OrderAccessPolicy::isCustomer(), drop `null !== $access->customerId`.
	 * A guest, who is no customer, then owns every order placed without one.
	 *
	 * @since 0.1.0
	 */
	public function test_a_guest_without_a_key_is_refused(): void {
		$order = $this->place();

		$this->assertNotFound( $this->read( $order->uuid, $this->asGuest() ), 'A guest without a key' );
		$this->assertNotFound( $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => '' ) ), 'A guest with an empty key' );
		$this->assertNotFound( $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => ' ' ) ), 'A guest with a blank key' );
	}

	/**
	 * Tests that the order's customer, logged in, reads it without a key.
	 *
	 * @since 0.1.0
	 */
	public function test_the_logged_in_customer_reads_the_order_without_a_key(): void {
		$user  = $this->createUser( 'subscriber' );
		$order = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $user, self::registeredAt( $user ) ) ) );

		$read = $this->read( $order->uuid, $this->logIn( $user ) );

		$this->assertSame( 200, $read['status'], (string) wp_json_encode( $read['body'] ) );
		$this->assertSame( array( $order->uuid, $order->orderNumber ), array( $read['body']['uuid'] ?? null, $read['body']['order_number'] ?? null ) );
		$this->assertNotStore( $read );
	}

	/**
	 * Tests that a key is refused once the database clock reaches its expiry, and works until then; the order's customer still reads it.
	 *
	 * The expiry is planted with the database clock, never a PHP one.
	 *
	 * Planted violation: in OrderAccessPolicy::keyOpens(), drop `&& ! $access->keyExpired`. The
	 * expired key then reads the order.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The order's customer reads it once its key has expired.
	 */
	public function test_an_expired_key_is_refused(): void {
		$owner = $this->createUser( 'subscriber' );
		$order = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $owner, self::registeredAt( $owner ) ) ) );
		$key   = $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey );

		$this->expireKey( $order, '+ INTERVAL 1 HOUR' );
		$this->assertSame( 200, $this->read( $order->uuid, $key )['status'], 'A key an hour before its expiry opens the order.' );

		$this->expireKey( $order, '' );
		$this->assertNotFound( $this->read( $order->uuid, $key ), 'A key at the instant it expires' );

		$this->expireKey( $order, '- INTERVAL 1 SECOND' );
		$this->assertNotFound( $this->read( $order->uuid, $key ), 'A key a second after it expired' );

		$owned = $this->read( $order->uuid, $this->logIn( $owner ) + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ) );

		$this->assertSame( 200, $owned['status'], 'The order\'s customer reads it, with its expired key or without: ' . (string) wp_json_encode( $owned['body'] ) );
		$this->assertSame( 200, $this->read( $order->uuid, $this->logIn( $owner ) )['status'] );
	}

	/**
	 * Tests that no such order, an order that is not the caller's, a wrong key and an expired key are answered with the same status and the same bytes.
	 *
	 * Only the correlation id differs from one answer to the next, so it is set aside before the
	 * bytes and every header the answers were sent with are compared, and so are the cookies.
	 *
	 * Planted violations, each shown red and removed:
	 * - in OrderAccessPolicy::authorize(), refuse a presented key that does not open the order with
	 *   `AuthorizationError::Denied`: the wrong key's answer is then a 403;
	 * - in OrderAccessPolicy::authorize(), before refusing, add a `rest_post_dispatch` filter that
	 *   sends `X-SEOCart-Refusal: none` when no order has the uuid and `refused` otherwise: the
	 *   headers then differ.
	 *
	 * @since 0.1.0
	 */
	public function test_every_refusal_is_the_same_answer(): void {
		$order   = $this->place();
		$expired = $this->place();

		$this->expireKey( $expired, '- INTERVAL 1 SECOND' );

		$refusals = array(
			'no such order'  => $this->read( SequentialIdGenerator::nth( 999999 ), $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ) ),
			'not yours'      => $this->read( $order->uuid, $this->asGuest() ),
			'a wrong key'    => $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $expired->accessKey ) ),
			'an expired key' => $this->read( $expired->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $expired->accessKey ) ),
		);
		$answers  = array();

		foreach ( $refusals as $refusal => $read ) {
			$this->assertNotFound( $read, ucfirst( $refusal ) );

			$answers[ $refusal ] = $this->comparable( $read );
		}

		$this->assertCount( 1, array_unique( array_map( 'wp_json_encode', $answers ) ), "The refusals can be told apart:\n" . (string) wp_json_encode( $answers, JSON_PRETTY_PRINT ) );
	}

	/**
	 * Tests that a read costs the access check's one query and the order's four, whatever its number of lines, and a refusal the one; a logged-in actor's, one more each: their customer.
	 *
	 * Planted violation: in Actor::isPerson(), drop `$this->userId >= 1 &&`: a visitor's
	 * read then asks for the customer, at six reads and two.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 A logged-in actor's read and refusal.
	 */
	public function test_a_read_costs_five_queries_and_a_refusal_one(): void {
		global $wpdb;

		$plugin    = '/' . preg_quote( $wpdb->prefix . 'seocart_', '/' ) . '/';
		$documents = array(
			'two lines' => NewOrders::forTwoLines(),
			'six lines' => NewOrders::forLines( 6 ),
		);

		foreach ( $documents as $kind => $document ) {
			$order = $this->place( $document );
			$read  = null;
			$log   = $this->captureQueries(
				function () use ( $order, &$read ): void {
					$read = $this->read( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ) );
				}
			);

			$this->assertSame( 200, $read['status'] ?? null );
			$this->assertCount( count( $document->lines ), $read['body']['lines'] ?? array(), "The answer for an order of {$kind} carries each of its lines." );
			$this->assertQueryCount( 5, $log->matching( $plugin ), "reading an order of {$kind}: its access check, then its row, its lines, their options and its addresses" );

			$refused = $this->captureQueries(
				function () use ( $order ): void {
					$this->assertNotFound( $this->read( $order->uuid, $this->asGuest() ), 'A guest without a key' );
				}
			);

			$this->assertQueryCount( 1, $refused->matching( $plugin ), "refusing a read of an order of {$kind}: its access check" );
		}

		$owner   = $this->createUser( 'subscriber' );
		$order   = $this->place( NewOrders::forTwoLines( 'USD', 'USD', $this->plantCustomer( $owner, self::registeredAt( $owner ) ) ) );
		$other   = $this->createUser( 'subscriber' );
		$read    = $this->captureQueries(
			function () use ( $owner, $order ): void {
				$this->assertSame( 200, $this->read( $order->uuid, $this->logIn( $owner ) )['status'] );
			}
		);
		$refused = $this->captureQueries(
			function () use ( $other, $order ): void {
				$this->assertNotFound( $this->read( $order->uuid, $this->logIn( $other ) ), 'Another user, logged in' );
			}
		);

		$this->assertQueryCount( 6, $read->matching( $plugin ), 'the customer\'s read of their order: their customer, its access check, then the order\'s four' );
		$this->assertQueryCount( 2, $refused->matching( $plugin ), 'refusing a logged-in user: their customer, and the access check' );

		$own        = $this->captureQueries(
			function () use ( $owner, $order ): void {
				$this->assertSame( 200, $this->readOwn( $order->uuid, $this->logIn( $owner ) )['status'] );
			}
		);
		$ownRefused = $this->captureQueries(
			function () use ( $other, $order ): void {
				$this->assertNotFound( $this->readOwn( $order->uuid, $this->logIn( $other ) ), 'Another user, logged in, on the owner\'s read' );
			}
		);
		$visitor    = $this->captureQueries(
			function () use ( $order ): void {
				$this->assertNotFound( $this->readOwn( $order->uuid, $this->asGuest() + array( OrderStoreOperations::KEY_HEADER => $order->accessKey ) ), 'A visitor with the key, on the owner\'s read' );
			}
		);

		$this->assertQueryCount( 6, $own->matching( $plugin ), 'the owner\'s read with the addresses: their customer, its access check, then the order\'s four, which hold the addresses' );
		$this->assertQueryCount( 2, $ownRefused->matching( $plugin ), 'refusing a logged-in user the owner\'s read: their customer, and the access check' );
		$this->assertQueryCount( 1, $visitor->matching( $plugin ), 'refusing a visitor the owner\'s read: the access check' );
	}

	/**
	 * Tests that the owner reads their order with its addresses: the status read's answer, then each address member by member as the order's own rows hold it, the email among the billing address's.
	 *
	 * Planted violation: leave `owner_only` off OrderStoreOperations::getOwn(): the addresses
	 * arrive as `{}`, as personal data does to a user without the capability to see it.
	 *
	 * @since 0.2.0
	 */
	public function test_the_owner_reads_their_order_with_its_addresses(): void {
		$owner  = $this->createUser( 'subscriber' );
		$order  = $this->place( NewOrders::forTwoLines( 'EUR', 'USD', $this->plantCustomer( $owner, self::registeredAt( $owner ) ) ) );
		$own    = $this->readOwn( $order->uuid, $this->logIn( $owner ) );
		$status = $this->read( $order->uuid, $this->logIn( $owner ) );
		$rows   = array();

		foreach ( $this->db->fetchAll( 'SELECT * FROM %i WHERE order_id = %d', $this->table( OrderTables::ADDRESSES ), $order->id ) as $row ) {
			$rows[ (string) $row['role'] ] = $row;
		}

		$this->assertSame( 200, $own['status'], (string) wp_json_encode( $own['body'] ) );
		$this->assertSame( $status['body'], array_diff_key( $own['body'], array_flip( array( 'billing_address', 'shipping_address' ) ) ), 'The owner\'s read begins with what the status read answers.' );
		$this->assertSame( array( 'billing', 'shipping' ), array_keys( $rows ) );

		$printed   = array();
		$addresses = array(
			'billing'  => 'billing_address',
			'shipping' => 'shipping_address',
		);

		foreach ( $addresses as $role => $member ) {
			$answered = (array) ( $own['body'][ $member ] ?? array() );

			$this->assertNotSame( array(), $answered, "The owner's {$member} arrived empty." );

			foreach ( $answered as $name => $value ) {
				$this->assertSame( (string) $rows[ $role ][ $name ], $value, "{$member}.{$name} is the order's own row." );

				$printed[] = sprintf( '%-32s %-28s %s', "{$member}.{$name}", (string) wp_json_encode( $value ), (string) wp_json_encode( $rows[ $role ][ $name ] ) );
			}
		}

		$this->assertSame( $rows['billing']['email'], $own['body']['billing_address']['email'] ?? null, 'The email is the billing address\'s.' );
		$this->assertArrayNotHasKey( 'email', (array) $own['body']['shipping_address'], 'The shipping address carries no email.' );
		$this->assertNotStore( $own );

		fwrite( STDOUT, "\nThe owner's read, member by member, beside the order's address rows:\n  " . implode( "\n  ", $printed ) . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Printed for the report.
	}

	/**
	 * Tests that the order's internal id and its number never name it on the route: only its uuid does.
	 *
	 * @since 0.1.0
	 */
	public function test_only_the_uuid_names_the_order(): void {
		$order = $this->place();
		$key   = array( OrderStoreOperations::KEY_HEADER => $order->accessKey );
		$names = array(
			'its id'     => (string) $order->id,
			'its number' => $order->orderNumber,
		);

		foreach ( $names as $name => $value ) {
			$read = $this->read( $value, $this->asGuest() + $key );

			$this->assertSame( 400, $read['status'], "The order named by {$name}: " . (string) wp_json_encode( $read['body'] ) );
			$this->assertErrorShape( $read['body'], 'rest_invalid_param', 400 );
		}

		$this->assertSame( 200, $this->read( $order->uuid, $this->asGuest() + $key )['status'], 'Its uuid names it.' );
	}

	/**
	 * Serves one status read.
	 *
	 * @since 0.1.0
	 *
	 * @param string                $uuid    What the URL names the order by.
	 * @param array<string, string> $headers Optional. The request headers. Default none.
	 * @param array<string, string> $query   Optional. The query. Default none.
	 * @return array{status: int|null, headers: array<string, string>, body: array<string, mixed>, raw: string, cookies: list<string>} What was sent, the body's bytes, and every cookie the transport sent while answering.
	 */
	private function read( string $uuid, array $headers = array(), array $query = array() ): array {
		return $this->get( str_replace( '{uuid}', $uuid, OrderStoreOperations::STATUS_ROUTE ), $headers, $query );
	}

	/**
	 * Serves one owner's read of an order, with its addresses.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $uuid    What the URL names the order by.
	 * @param array<string, string> $headers Optional. The request headers. Default none.
	 * @return array{status: int|null, headers: array<string, string>, body: array<string, mixed>, raw: string, cookies: list<string>} What was sent, the body's bytes, and every cookie the transport sent while answering.
	 */
	private function readOwn( string $uuid, array $headers = array() ): array {
		return $this->get( str_replace( '{uuid}', $uuid, OrderStoreOperations::OWN_ROUTE ), $headers, array() );
	}

	/**
	 * Serves one read of the customer's own orders.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, string> $headers Optional. The request headers. Default none.
	 * @param array<string, string> $query   Optional. The query. Default none.
	 * @return array{status: int|null, headers: array<string, string>, body: array<string, mixed>, raw: string, cookies: list<string>} What was sent, the body's bytes, and every cookie the transport sent while answering.
	 */
	private function listOwn( array $headers = array(), array $query = array() ): array {
		return $this->get( OrderStoreOperations::LIST_ROUTE, $headers, $query );
	}

	/**
	 * Serves one GET of a Store API route.
	 *
	 * @since 0.2.0
	 *
	 * @param string                $route   The route, under the Store API's namespace.
	 * @param array<string, string> $headers The request headers.
	 * @param array<string, string> $query   The query.
	 * @return array{status: int|null, headers: array<string, string>, body: array<string, mixed>, raw: string, cookies: list<string>} What was sent, the body's bytes, and every cookie the transport sent while answering.
	 */
	private function get( string $route, array $headers, array $query ): array {
		$path   = '/' . RestBinding::STORE_NAMESPACE . $route;
		$sent   = count( $this->cookies );
		$answer = $this->serve( $this->server, 'GET', $path, $headers, array(), $query );

		return $answer + array(
			'raw'     => (string) $this->server->sent_body,
			'cookies' => array_slice( $this->cookies, $sent ),
		);
	}

	/**
	 * Returns what makes two refusals the same answer: the status, the bytes, the headers and the cookies, set apart from the correlation id.
	 *
	 * @since 0.1.0
	 *
	 * @param array{status: int|null, headers: array<string, string>, body: array<string, mixed>, raw: string, cookies: list<string>} $read The refusal.
	 * @return array{status: int|null, bytes: string, headers: array<string, string>, cookies: list<string>} What to compare.
	 */
	private function comparable( array $read ): array {
		$correlation = (string) $read['body']['data']['correlation_id'];

		return array(
			'status'  => $read['status'],
			'bytes'   => str_replace( $correlation, '', $read['raw'] ),
			'headers' => array_map( static fn( string $value ): string => str_replace( $correlation, '', $value ), $read['headers'] ),
			'cookies' => $read['cookies'],
		);
	}

	/**
	 * Moves an order's key expiry to the database clock's now, plus or minus an interval.
	 *
	 * @since 0.1.0
	 *
	 * @param InsertedOrder $order    The order.
	 * @param string        $interval An SQL interval term such as `- INTERVAL 1 SECOND`, or empty for now.
	 */
	private function expireKey( InsertedOrder $order, string $interval ): void {
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The interval is one of the test's own literals.
		$this->db->execute( "UPDATE %i SET access_key_expires_at = UTC_TIMESTAMP() {$interval} WHERE id = %d", $this->table( OrderTables::ORDERS ), $order->id );
	}

	/**
	 * Asserts that a read was refused as `order.not_found`, never cached.
	 *
	 * @since 0.1.0
	 *
	 * @param array{status: int|null, headers: array<string, string>, body: array<string, mixed>, raw: string, cookies: list<string>} $read    The read.
	 * @param string                                                                                                                  $refusal Who was refused, for the message.
	 */
	private function assertNotFound( array $read, string $refusal ): void {
		$this->assertSame( 404, $read['status'], "{$refusal} was not refused: " . (string) wp_json_encode( $read['body'] ) );
		$this->assertErrorShape( $read['body'], 'order.not_found', 404 );
		$this->assertNotStore( $read );
	}

	/**
	 * Asserts that an answer is never cached, varies by cookie and sets no cookie: none among the headers the server sent, none through the transport.
	 *
	 * @since 0.1.0
	 *
	 * @param array{status: int|null, headers: array<string, string>, body: array<string, mixed>, raw: string, cookies: list<string>} $read The read.
	 */
	private function assertNotStore( array $read ): void {
		$this->assertSame( 'no-store, private', $read['headers']['Cache-Control'] ?? null );
		$this->assertContains( 'Cookie', array_map( 'trim', explode( ',', $read['headers']['Vary'] ?? '' ) ) );
		$this->assertArrayNotHasKey( 'Set-Cookie', $read['headers'] );
		$this->assertSame( array(), $read['cookies'], 'The read sent a cookie.' );
	}
}
