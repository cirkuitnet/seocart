<?php
/**
 * ReferenceSeed: a reference dataset of products and their stock, the same rows for the same seed
 *
 * @package SEOCart
 * @since   0.1.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Support\Seed;

use SEOCart\Cart\Domain\LineIdentity;
use SEOCart\Cart\Infrastructure\CartTables;
use SEOCart\Catalog\Application\Projection\StockSummary;
use SEOCart\Catalog\Application\Search\ProductIndexDocument;
use SEOCart\Catalog\Domain\GenerationState;
use SEOCart\Catalog\Domain\Variant;
use SEOCart\Catalog\Domain\VariantSelection;
use SEOCart\Catalog\Infrastructure\CatalogTables;
use SEOCart\Checkout\Infrastructure\CheckoutTables;
use SEOCart\Customer\Infrastructure\CustomerTables;
use SEOCart\Inventory\Domain\LedgerReason;
use SEOCart\Inventory\Infrastructure\InventoryTables;
use SEOCart\Inventory\Infrastructure\MysqlLocationRepository;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Payment\Infrastructure\PaymentTables;
use SEOCart\Payment\Infrastructure\RefundClaimTables;
use SEOCart\Payment\Infrastructure\RefundTables;
use SEOCart\Payment\Infrastructure\WebhookReceiptTables;
use SEOCart\Platform\Authorization\ProductCapabilities;
use SEOCart\Platform\Database\Database;
use SEOCart\Platform\Database\Schema\PlatformTables;
use SEOCart\Platform\Events\OutboxTable;
use SEOCart\Platform\Logging\LogsTable;
use SEOCart\Platform\RateLimiter\RateCountersTable;
use SEOCart\Platform\Secrets\SecretKeysTable;
use SEOCart\Pricing\Infrastructure\PricingTables;
use SEOCart\Promotion\Infrastructure\PromotionTables;
use SEOCart\Support\Locale;

/**
 * Generates a reference dataset and writes it with multi-row INSERTs.
 *
 * Owns one fact: what a seeded store holds. For each product of the Dataset:
 *
 * - its source post, published, and for every second product a second post in another of the
 *   store's locales, never the site's own;
 * - the product, complete, bound to its posts, its stock summarized as the rule sums it up:
 *   in stock when its item has a unit on hand that no hold takes, out of stock otherwise;
 * - its default variant, enabled, in the generation the product publishes, with a price in the
 *   base currency;
 * - its stock policy, tracked, and its stock item at the store's default location, with a ledger
 *   of one to five merchant movements whose sum is the item's on_hand, and one hold row, or two
 *   for about one item in five, each of one unit: half of them live, half expired within the
 *   period the sweep is allowed. An item with fewer than two units on hand holds none, so no item
 *   holds more than it has. The default location is the one the schema's install creates.
 *
 * Then the Dataset's carts, drawn after every product, so the product rows do not depend on
 * them: each in the base currency and the site's locale, with one to five lines of distinct
 * seeded variants and one to five units each, its counts matching its lines. Four in five are
 * live, written within the last six days; the others expired up to three days ago, as the sweep
 * finds them.
 *
 * Then the Dataset's promotions, drawn after the carts: single-use codes (promotionCode()), each
 * active, with a usage limit of one and no use yet, so doctor finds every count right. Most take a
 * percentage off; one in five takes a fixed amount off in the base currency, and one in ten gives
 * free shipping. A quarter ended within the last thirty days; the others end within ninety.
 *
 * The rows are deterministic: they come from one fixed RNG seed and one anchor instant, so the
 * same seed and anchor give the same bytes on every machine. write() anchors on the database's
 * clock, because a hold is live or expired relative to it.
 *
 * It writes the tables directly rather than through the repositories and the stock service,
 * because a seed is only useful while it is fast: `medium` is about 90,000 rows and has three
 * minutes on a CI runner, where the services would spend a transaction, events and outbox rows on
 * every product. Bypassing them makes this class answerable for every invariant they keep, so
 * each row is written as they write it, and a seeded store is then checked by what checks a real
 * one, doctor and the sellability query (SeedVerifier), rather than trusted.
 *
 * It refuses a store that already has products, stock or posts in its id range, or no default
 * location. It is test
 * infrastructure and never ships: the release zip leaves tests/ out.
 *
 * @since 0.1.0
 */
final class ReferenceSeed {

	/**
	 * The RNG seed of the reference datasets.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const RNG_SEED = 20260924;

	/**
	 * The id of the first seeded post. A dataset's posts take consecutive ids from here.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const FIRST_POST_ID = 1000001;

	/**
	 * Every table a dataset writes, by the key rows() yields: `posts` is WordPress's, the others the plugin's.
	 *
	 * @since 0.1.0
	 *
	 * @var list<string>
	 */
	public const TABLES = array(
		'posts',
		CatalogTables::PRODUCTS,
		CatalogTables::PRODUCT_POSTS,
		CatalogTables::VARIANTS,
		CatalogTables::VARIANT_PRICES,
		CatalogTables::OPTION_AXES,
		CatalogTables::OPTION_VALUES,
		CatalogTables::VARIANT_OPTION_VALUES,
		CatalogTables::PRICE_PROJECTIONS,
		CatalogTables::SEARCH_INDEX,
		InventoryTables::POLICIES,
		InventoryTables::ITEMS,
		InventoryTables::LEDGER,
		InventoryTables::HOLDS,
		CartTables::CARTS,
		CartTables::LINES,
		PromotionTables::PROMOTIONS,
	);

	/**
	 * Every how many products one has options: a size of two values by a grind of three, six variants, each with an item at both locations.
	 *
	 * @since 0.2.0
	 *
	 * @var int
	 */
	private const OPTIONED_EVERY = 10;

	/**
	 * The options of a product that has them: each axis's key and label, and each value's key and label.
	 *
	 * @since 0.2.0
	 *
	 * @var array<string, array{0: string, 1: array<string, string>}>
	 */
	private const OPTIONS = array(
		'size'  => array(
			'Size',
			array(
				'250g' => '250 g',
				'1kg'  => '1 kg',
			),
		),
		'grind' => array(
			'Grind',
			array(
				'whole'    => 'Whole bean',
				'filter'   => 'Filter',
				'espresso' => 'Espresso',
			),
		),
	);

	/**
	 * The second currency half the products with options are priced in.
	 *
	 * @since 0.2.0
	 *
	 * @var string
	 */
	private const SECOND_CURRENCY = 'EUR';

	/**
	 * The most rows one INSERT writes.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const CHUNK = 1000;

	/**
	 * The store's locales: a second post takes, in turn, each of them that is not the site's.
	 *
	 * @since 0.1.0
	 *
	 * @var list<string>
	 */
	private const LOCALES = array( 'en_US', 'en_GB', 'de_DE' );

	/**
	 * How long a seeded hold lasts from when it was taken, in seconds.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const HOLD_SECONDS = 900;

	/**
	 * How long a seeded cart lives after its last write: the guest period of the carts policy.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const CART_SECONDS = 7 * 86400;

	/**
	 * The user who wrote the seeded posts and moved the seeded stock: the site's first user.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const AUTHOR_ID = 1;

	/**
	 * The dataset.
	 *
	 * @since 0.1.0
	 *
	 * @var Dataset
	 */
	private Dataset $dataset;

	/**
	 * The store's base currency, the currency of every seeded price.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private string $baseCurrency;

	/**
	 * The locale of the source posts: the site's.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private string $sourceLocale;

	/**
	 * The RNG seed.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private int $rngSeed;

	/**
	 * Describes a dataset. Writes nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param Dataset $dataset      The dataset.
	 * @param string  $baseCurrency The store's base currency, such as `USD`.
	 * @param string  $sourceLocale The site's locale, such as `en_US`.
	 * @param int     $rngSeed      Optional. The RNG seed. Default RNG_SEED.
	 */
	public function __construct( Dataset $dataset, string $baseCurrency, string $sourceLocale, int $rngSeed = self::RNG_SEED ) {
		$this->dataset      = $dataset;
		$this->baseCurrency = $baseCurrency;
		$this->sourceLocale = $sourceLocale;
		$this->rngSeed      = $rngSeed;
	}

	/**
	 * Writes the dataset into the current site's tables in one transaction, then refreshes their statistics.
	 *
	 * The statistics are refreshed so that a query plan read afterwards does not depend on when
	 * InnoDB would have sampled the new rows by itself.
	 *
	 * @since 0.1.0
	 *
	 * @throws \RuntimeException When the store already holds rows the dataset would collide with, or has no default location.
	 *
	 * @param Database $db The connection, on the site to seed, with the plugin's schema installed.
	 * @return array{rows: array<string, int>, seconds: float} The rows written per table, and how long writing took.
	 */
	public function write( Database $db ): array {
		$started = hrtime( true );

		$this->refuseAnOccupiedStore( $db );

		$location = ( new MysqlLocationRepository( $db ) )->defaultId() ?? throw new \RuntimeException( 'The store has no default location: install the plugin\'s schema before seeding it.' );
		$now      = new \DateTimeImmutable( (string) $db->fetchValue( 'SELECT UTC_TIMESTAMP()' ), new \DateTimeZone( 'UTC' ) );
		$counts   = array_fill_keys( self::TABLES, 0 );

		$db->transaction(
			function () use ( $db, $now, $location, &$counts ): void {
				// The second location, where the variants of a product with options have an item too.
				$db->execute(
					"INSERT INTO %i ( uuid, name, active, fulfils_online, offers_pickup, priority, created_at, updated_at ) VALUES ( %s, 'Seeded second location', 1, 1, 0, 2, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) )",
					self::tableName( $db, InventoryTables::LOCATIONS ),
					'00000000-0000-4000-8000-00000000a002'
				);

				foreach ( $this->rows( $now, $location, $db->lastInsertId() ) as list( $table, $rows ) ) {
					self::insert( $db, self::tableName( $db, $table ), $rows );

					$counts[ $table ] += count( $rows );
				}
			}
		);

		foreach ( self::TABLES as $table ) {
			$db->execute( 'ANALYZE TABLE %i', self::tableName( $db, $table ) );
		}

		return array(
			'rows'    => $counts,
			'seconds' => ( hrtime( true ) - $started ) / 1e9,
		);
	}

	/**
	 * Deletes the posts write() added. The plugin's tables are the caller's to drop.
	 *
	 * @since 0.1.0
	 *
	 * @param Database $db The connection, on the seeded site.
	 */
	public function removePosts( Database $db ): void {
		$posts = $db->prefix() . 'posts';

		$db->execute( 'DELETE FROM %i WHERE ID BETWEEN %d AND %d', $posts, self::FIRST_POST_ID, self::FIRST_POST_ID + $this->postCount() - 1 );
		$db->execute( 'ALTER TABLE %i AUTO_INCREMENT = 1', $posts );
	}

	/**
	 * Returns a digest of every row, for a given anchor: equal digests mean byte-identical datasets.
	 *
	 * The stock is at location 1, the id the default location of a fresh install has.
	 *
	 * @since 0.1.0
	 *
	 * @param \DateTimeImmutable $now The anchor instant, UTC.
	 * @return string SHA-256, in hexadecimal.
	 */
	public function digest( \DateTimeImmutable $now ): string {
		$hash = hash_init( 'sha256' );

		foreach ( $this->rows( $now, 1, 2 ) as list( $table, $rows ) ) {
			hash_update( $hash, $table . "\n" . (string) wp_json_encode( $rows ) . "\n" );
		}

		return hash_final( $hash );
	}

	/**
	 * Returns the plugin's tables a dataset leaves empty, each with the reason.
	 *
	 * With TABLES, this names every table the plugin registers, which a test holds to the data
	 * registry: a module that adds a table either seeds it here or says here why it does not.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> The reason, keyed by the table's unprefixed name.
	 */
	public static function notSeeded(): array {
		return array(
			PlatformTables::migrations()->name() => 'The migrator writes it when the schema is installed.',
			PlatformTables::locks()->name()      => 'It holds leases while work runs; a store at rest holds none.',
			OutboxTable::NAME                    => 'It holds events in flight; a store at rest has delivered them.',
			SecretKeysTable::NAME                => 'A secret is never seeded.',
			LogsTable::NAME                      => 'It holds diagnostics, not store data.',
			InventoryTables::ALLOCATIONS         => 'Only an order allocates stock, and there are no orders yet.',
			InventoryTables::LOCATIONS           => 'The schema\'s install creates the store\'s one location, its default, where the seeded stock is.',
			InventoryTables::LOCATION_MARKETS    => 'The store\'s one location serves every market, which takes no row.',
			InventoryTables::PICKUP_HOURS        => 'The store\'s one location offers no pickup, so it has no pickup hours.',
			InventoryTables::TRANSFERS           => 'A store with one location moves no stock between locations.',
			InventoryTables::TRANSFER_LINES      => 'A store with one location moves no stock between locations.',
			RateCountersTable::NAME              => 'It counts the requests of clients in their current windows; a store at rest has none, and a counter is read by its primary key only.',
			CheckoutTables::SESSIONS             => 'A session exists only for a cart a shopper is checking out, and it is read by its cart, through its unique key.',
			CheckoutTables::IDEMPOTENCY_KEYS     => 'Only an order placement claims a key, and there are no orders yet. A claim finds a key by its unique key, but doctor\'s search for stranded keys reads the whole table, so the query-plan run writes keys of its own to judge it.',
			PromotionTables::CONDITIONS          => 'No condition is evaluated yet, so none is seeded.',
			PromotionTables::USAGE               => 'Only an order uses a promotion, and there are no orders yet.',
			CustomerTables::CUSTOMERS            => 'A customer record is created at a user\'s first order placed while logged in, and the dataset has no orders yet; its link is read by its unique key, and doctor\'s pages of linked records by the primary key.',
			NotificationTables::LOG              => 'A message is decided for an accepted order, and the dataset has no orders yet; the sweep and doctor read the record by its status and age.',
		) + array_fill_keys( OrderTables::names(), 'The dataset has no orders yet: placing orders is a workload of its own.' )
			+ array_fill_keys( PaymentTables::names(), 'A payment is made for an order, and the dataset has no orders yet.' )
			+ array( PaymentTables::OFFLINE_PAYMENTS => 'A payment received offline is recorded for a paid order, and the dataset has no orders yet; its one statement writes it beside its ledger row, found by the row\'s id.' )
			+ array_fill_keys( RefundTables::names(), 'A refund gives back part of a paid order, and the dataset has no orders yet.' )
			+ array_fill_keys( RefundClaimTables::names(), 'A refund is claimed before the gateway is asked for it, and the dataset has no orders yet; doctor\'s search for claims never settled reads it by its state and age.' )
			+ array_fill_keys( WebhookReceiptTables::names(), 'A receipt records an event a payment provider delivered, and the dataset has no payments yet. Every statement reads it by a key; the query-plan run records receipts of its own to judge them.' )
			+ array_fill_keys( PricingTables::names(), 'The dataset sells in its base currency only; a store has a few dozen currencies and rates at most, read by their keys.' );
	}

	/**
	 * Returns the id of the source post of a seeded product.
	 *
	 * @since 0.1.0
	 *
	 * @param int $product The product's id, 1 or more.
	 * @return int The post's id.
	 */
	public static function sourcePostId( int $product ): int {
		return self::FIRST_POST_ID + $product - 1;
	}

	/**
	 * Returns the id of the second post of a seeded product, which every second product has.
	 *
	 * @since 0.1.0
	 *
	 * @param int $product The product's id, an even number.
	 * @return int The post's id.
	 */
	public function secondPostId( int $product ): int {
		return self::FIRST_POST_ID + $this->dataset->products() + intdiv( $product, 2 ) - 1;
	}

	/**
	 * Yields the dataset's rows, in chunks of at most CHUNK rows of one table.
	 *
	 * The draws are made product by product in a fixed order, so the rows do not depend on where
	 * the chunks end.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The location of the stock.
	 *
	 * @param \DateTimeImmutable $now              The anchor instant, UTC.
	 * @param int                $locationId       The store's default location, where the stock is.
	 * @param int                $secondLocationId Another location, where the variants of a product with options have an item too.
	 * @return \Generator<int, array{0: string, 1: list<array<string, int|string|null>>}> Each chunk: the table's key in TABLES, and its rows.
	 */
	public function rows( \DateTimeImmutable $now, int $locationId, int $secondLocationId ): \Generator {
		$random   = new \Random\Randomizer( new \Random\Engine\Mt19937( $this->rngSeed ) );
		$products = $this->dataset->products();
		$ids      = array(
			'variant' => $products,
			'price'   => $products,
			'axis'    => 0,
			'value'   => 0,
		);
		$anchor   = $now->getTimestamp();
		$hash     = Variant::defaultCombinationHash();
		$reasons  = LedgerReason::merchant();
		$buffers  = array_fill_keys( self::TABLES, array() );
		$ledgerId = 0;
		$holdId   = 0;
		$second   = array_values( array_diff( self::LOCALES, array( $this->sourceLocale ) ) );

		for ( $product = 1; $product <= $products; $product++ ) {
			$createdAt = $anchor - ( $products - $product + 1 ) * 60;
			$created   = gmdate( 'Y-m-d H:i:s', $createdAt );
			$sourceId  = self::sourcePostId( $product );

			$buffers['posts'][] = self::post( $sourceId, $product, null, $created );

			$buffers[ CatalogTables::PRODUCTS ][] = array(
				'id'                        => $product,
				'uuid'                      => self::uuid( $random ),
				'source_post_id'            => $sourceId,
				'generation_state'          => GenerationState::Complete->value,
				'active_variant_generation' => Variant::FIRST_GENERATION,
				'variant_count'             => 1,
				'enabled_variant_count'     => 1,
				'created_at'                => $created,
				'updated_at'                => $created . '.000000',
			);

			$productRow = array_key_last( $buffers[ CatalogTables::PRODUCTS ] );

			$buffers[ CatalogTables::PRODUCT_POSTS ][] = $this->binding( $sourceId, $product, $this->sourceLocale, $created );
			$buffers[ CatalogTables::SEARCH_INDEX ][]  = self::document( $product, $this->sourceLocale, null, $created );

			if ( 0 === $product % 2 ) {
				$locale   = $second[ intdiv( $product, 2 ) % count( $second ) ];
				$secondId = $this->secondPostId( $product );

				$buffers['posts'][]                        = self::post( $secondId, $product, $locale, $created );
				$buffers[ CatalogTables::PRODUCT_POSTS ][] = $this->binding( $secondId, $product, $locale, $created );
				$buffers[ CatalogTables::SEARCH_INDEX ][]  = self::document( $product, $locale, $locale, $created );
			}

			$buffers[ CatalogTables::VARIANTS ][] = array(
				'id'               => $product,
				'uuid'             => self::uuid( $random ),
				'product_id'       => $product,
				'sku'              => self::sku( $product ),
				'combination_hash' => $hash,
				'generation'       => Variant::FIRST_GENERATION,
				'is_enabled'       => 1,
				'weight_grams'     => 0 === $random->getInt( 0, 9 ) ? null : $random->getInt( 50, 5000 ),
				'position'         => 0,
				'created_at'       => $created,
				'updated_at'       => $created,
				'label'            => null,
			);

			$price = $random->getInt( 99, 99999 );

			$buffers[ CatalogTables::VARIANT_PRICES ][] = array(
				'id'               => $product,
				'variant_id'       => $product,
				'currency'         => $this->baseCurrency,
				'amount_basis'     => 'net',
				'price_minor'      => $price,
				'compare_at_minor' => 0 === $random->getInt( 0, 4 ) ? $price + $random->getInt( 100, 5000 ) : null,
				'created_at'       => $created,
				'updated_at'       => $created,
			);

			// The listed variant's base price, as the price projection writes it: authored, so no rate version.
			$buffers[ CatalogTables::PRICE_PROJECTIONS ][] = array(
				'id'                 => $product,
				'product_id'         => $product,
				'currency'           => $this->baseCurrency,
				'sort_price_minor'   => $price,
				'amount_basis'       => 'net',
				'has_explicit_price' => 1,
				'rate_version'       => null,
				'created_at'         => $created,
				'updated_at'         => $created . '.000000',
			);

			$onHand = 0;

			for ( $entry = 0, $entries = $random->getInt( 1, 5 ); $entry < $entries; $entry++ ) {
				list( $reason, $delta ) = self::movement( $random, $reasons, $entry, $onHand );

				$onHand += $delta;

				$buffers[ InventoryTables::LEDGER ][] = array(
					'id'             => ++$ledgerId,
					'variant_id'     => $product,
					'location_id'    => $locationId,
					'delta'          => $delta,
					'on_hand_after'  => $onHand,
					'reason'         => $reason->value,
					'actor_type'     => 'user',
					'actor_id'       => self::AUTHOR_ID,
					'correlation_id' => self::uuid( $random ),
					'created_at'     => gmdate( 'Y-m-d H:i:s', $createdAt + $entry ) . '.000000',
				);
			}

			$held = $onHand < 2 ? 0 : ( 0 === $random->getInt( 0, 4 ) ? 2 : 1 );

			// The one item, at the one location that ships online orders: for sale is what no hold takes.
			$forSale = array( $product => max( 0, $onHand - $held ) );

			if ( 0 === $product % self::OPTIONED_EVERY ) {
				$forSale += $this->options( $buffers, $product, $productRow, $price, $created, array( $locationId, $secondLocationId ), $ids );
			}

			$buffers[ CatalogTables::PRODUCTS ][ $productRow ]['stock_summary'] = StockSummary::of( $forSale );

			for ( $hold = 0; $hold < $held; $hold++ ) {
				// Half the holds are live; the others expired within the period the sweep is allowed.
				$expires = 0 === $random->getInt( 0, 1 ) ? $anchor + self::HOLD_SECONDS - $random->getInt( 0, self::HOLD_SECONDS - 60 ) : $anchor - $random->getInt( 60, 3600 );

				$buffers[ InventoryTables::HOLDS ][] = array(
					'id'            => ++$holdId,
					'variant_id'    => $product,
					'location_id'   => $locationId,
					'cart_id'       => $random->getInt( 1, 1000000 ),
					'order_id'      => null,
					'hold_group'    => self::uuid( $random ),
					'quantity'      => 1,
					'expires_at'    => gmdate( 'Y-m-d H:i:s', $expires ),
					'reclaim_token' => null,
					'created_at'    => gmdate( 'Y-m-d H:i:s', $expires - self::HOLD_SECONDS ) . '.000000',
				);
			}

			$buffers[ InventoryTables::POLICIES ][] = array(
				'variant_id'          => $product,
				'track'               => 1,
				'backorder_policy'    => 'no',
				'low_stock_threshold' => 0 === $random->getInt( 0, 2 ) ? $random->getInt( 1, 10 ) : null,
				'updated_at'          => $created . '.000000',
			);

			$buffers[ InventoryTables::ITEMS ][] = array(
				'variant_id'  => $product,
				'location_id' => $locationId,
				'on_hand'     => $onHand,
				'allocated'   => 0,
				'held'        => $held,
				'updated_at'  => $created . '.000000',
			);

			foreach ( $buffers as $table => $rows ) {
				if ( count( $rows ) >= self::CHUNK ) {
					yield array( $table, $rows );

					$buffers[ $table ] = array();
				}
			}
		}

		$lineId = 0;

		for ( $cart = 1, $carts = $this->dataset->carts(); $cart <= $carts; $cart++ ) {
			$lines = $this->cartLines( $random, $cart, $lineId, $anchor );

			$buffers[ CartTables::CARTS ][] = $this->cart( $random, $cart, $lines, $anchor );

			foreach ( $lines as $line ) {
				$buffers[ CartTables::LINES ][] = $line;
			}

			foreach ( array( CartTables::CARTS, CartTables::LINES ) as $table ) {
				if ( count( $buffers[ $table ] ) >= self::CHUNK ) {
					yield array( $table, $buffers[ $table ] );

					$buffers[ $table ] = array();
				}
			}
		}

		for ( $promotion = 1, $promotions = $this->dataset->promotions(); $promotion <= $promotions; $promotion++ ) {
			$buffers[ PromotionTables::PROMOTIONS ][] = $this->promotion( $random, $promotion, $anchor );

			if ( count( $buffers[ PromotionTables::PROMOTIONS ] ) >= self::CHUNK ) {
				yield array( PromotionTables::PROMOTIONS, $buffers[ PromotionTables::PROMOTIONS ] );

				$buffers[ PromotionTables::PROMOTIONS ] = array();
			}
		}

		foreach ( $buffers as $table => $rows ) {
			if ( array() !== $rows ) {
				yield array( $table, $rows );
			}
		}
	}

	/**
	 * Gives a product its options and six variants: the first combination takes the variant the product already has, the five others new rows; each variant an item at both locations, the others at zero.
	 *
	 * Half of them price each variant in a second currency too. The products row's counts and the
	 * first variant's combination and label are set here.
	 *
	 * @since 0.2.0
	 *
	 * @param array<string, array<array<string, mixed>>> $buffers    The rows being buffered, by table.
	 * @param int                                        $product    The product, whose variant has its id.
	 * @param int|string                                 $productRow The key of the product's row in its buffer.
	 * @param int                                        $price      The first variant's base price.
	 * @param string                                     $created    When the product was created.
	 * @param array{0: int, 1: int}                      $locations  The two locations.
	 * @param array<string, int>                         $ids        The last id given of each kind of row: variant, price, axis and value.
	 * @return array<int, int> The units for sale of each new variant, by id: none.
	 */
	private function options( array &$buffers, int $product, int|string $productRow, int $price, string $created, array $locations, array &$ids ): array {
		$values = array();

		foreach ( self::OPTIONS as $axisKey => list( $axisLabel, $labels ) ) {
			$axisId = ++$ids['axis'];

			$buffers[ CatalogTables::OPTION_AXES ][] = array(
				'id'         => $axisId,
				'product_id' => $product,
				'axis_key'   => $axisKey,
				'label'      => $axisLabel,
				'position'   => count( $values ),
				'created_at' => $created,
				'updated_at' => $created,
			);

			foreach ( array_keys( $labels ) as $position => $valueKey ) {
				$values[ $axisKey ][ $valueKey ] = array( $axisId, ++$ids['value'] );

				$buffers[ CatalogTables::OPTION_VALUES ][] = array(
					'id'                  => $ids['value'],
					'axis_id'             => $axisId,
					'value_key'           => $valueKey,
					'label'               => $labels[ $valueKey ],
					'position'            => $position,
					'image_attachment_id' => null,
					'swatch_hex'          => null,
					'created_at'          => $created,
					'updated_at'          => $created,
				);
			}
		}

		$first    = array_key_last( $buffers[ CatalogTables::VARIANTS ] );
		$template = $buffers[ CatalogTables::VARIANTS ][ $first ];
		$forSale  = array();
		$position = 0;

		foreach ( array_keys( self::OPTIONS['size'][1] ) as $size ) {
			foreach ( array_keys( self::OPTIONS['grind'][1] ) as $grind ) {
				$pairs   = array(
					'size'  => $size,
					'grind' => $grind,
				);
				$label   = self::OPTIONS['size'][1][ $size ] . ' / ' . self::OPTIONS['grind'][1][ $grind ];
				$variant = 0 === $position ? $product : ++$ids['variant'];

				if ( 0 === $position ) {
					$buffers[ CatalogTables::VARIANTS ][ $first ]['combination_hash'] = VariantSelection::of( $pairs )->hash();
					$buffers[ CatalogTables::VARIANTS ][ $first ]['label']            = $label;
				} else {
					$buffers[ CatalogTables::VARIANTS ][] = array(
						'id'               => $variant,
						'uuid'             => sprintf( '00000000-0000-4000-9000-%012d', $variant ),
						'sku'              => self::sku( $product ) . '-' . $position,
						'combination_hash' => VariantSelection::of( $pairs )->hash(),
						'position'         => $position,
						'label'            => $label,
					) + $template;

					$buffers[ CatalogTables::VARIANT_PRICES ][] = array(
						'id'               => ++$ids['price'],
						'variant_id'       => $variant,
						'currency'         => $this->baseCurrency,
						'amount_basis'     => 'net',
						'price_minor'      => $price + 100 * $position,
						'compare_at_minor' => null,
						'created_at'       => $created,
						'updated_at'       => $created,
					);

					$buffers[ InventoryTables::POLICIES ][] = array(
						'variant_id'          => $variant,
						'track'               => 1,
						'backorder_policy'    => 'no',
						'low_stock_threshold' => null,
						'updated_at'          => $created . '.000000',
					);

					$forSale[ $variant ] = 0;
				}

				if ( 0 === $product % ( 2 * self::OPTIONED_EVERY ) ) {
					$buffers[ CatalogTables::VARIANT_PRICES ][] = array(
						'id'               => ++$ids['price'],
						'variant_id'       => $variant,
						'currency'         => self::SECOND_CURRENCY,
						'amount_basis'     => 'gross',
						'price_minor'      => $price + 100 * $position + 50,
						'compare_at_minor' => null,
						'created_at'       => $created,
						'updated_at'       => $created,
					);
				}

				foreach ( $locations as $at => $location ) {
					if ( 0 === $position && 0 === $at ) {
						continue;
					}

					$buffers[ InventoryTables::ITEMS ][] = array(
						'variant_id'  => $variant,
						'location_id' => $location,
						'on_hand'     => 0,
						'allocated'   => 0,
						'held'        => 0,
						'updated_at'  => $created . '.000000',
					);
				}

				foreach ( $pairs as $axisKey => $valueKey ) {
					$buffers[ CatalogTables::VARIANT_OPTION_VALUES ][] = array(
						'variant_id'      => $variant,
						'option_value_id' => $values[ $axisKey ][ $valueKey ][1],
						'axis_id'         => $values[ $axisKey ][ $valueKey ][0],
					);
				}

				++$position;
			}
		}

		$buffers[ CatalogTables::PRODUCTS ][ $productRow ]['variant_count']         = $position;
		$buffers[ CatalogTables::PRODUCTS ][ $productRow ]['enabled_variant_count'] = $position;

		return $forSale;
	}

	/**
	 * Returns the code of a seeded promotion.
	 *
	 * @since 0.1.0
	 *
	 * @param int $promotion The promotion's id, from 1.
	 * @return string The code, such as `ONCE-000001`.
	 */
	public static function promotionCode( int $promotion ): string {
		return sprintf( 'ONCE-%06d', $promotion );
	}

	/**
	 * Draws one cart's lines: one to five distinct seeded variants, one to five units each.
	 *
	 * @since 0.1.0
	 *
	 * @param \Random\Randomizer $random The RNG.
	 * @param int                $cart   The cart's id.
	 * @param int                $lineId The last line id written; moved on by each line.
	 * @param int                $anchor The anchor instant, a Unix timestamp.
	 * @return list<array<string, int|string|null>> The lines, in the order they were added.
	 */
	private function cartLines( \Random\Randomizer $random, int $cart, int &$lineId, int $anchor ): array {
		$variants = array();
		$count    = $random->getInt( 1, 5 );

		for ( $drawn = 0; $drawn < $count; ) {
			$variant = $random->getInt( 1, $this->dataset->products() );

			if ( ! isset( $variants[ $variant ] ) ) {
				$variants[ $variant ] = true;
				++$drawn;
			}
		}

		$lines = array();
		$added = gmdate( 'Y-m-d H:i:s', $anchor - $cart ) . '.000000';

		foreach ( array_keys( $variants ) as $variant ) {
			$lines[] = array(
				'id'                     => ++$lineId,
				'cart_id'                => $cart,
				'line_identity'          => LineIdentity::of( $variant )->value(),
				'variant_id'             => $variant,
				'quantity'               => $random->getInt( 1, 5 ),
				'unavailable_reason'     => null,
				'priced_currency'        => null,
				'priced_at_rate_version' => null,
				'created_at'             => $added,
				'updated_at'             => $added,
			);
		}

		return $lines;
	}

	/**
	 * Draws one cart's row, its counts taken from its lines: live, or expired up to three days ago.
	 *
	 * @since 0.1.0
	 *
	 * @param \Random\Randomizer                   $random The RNG.
	 * @param int                                  $cart   The cart's id.
	 * @param list<array<string, int|string|null>> $lines  Its lines.
	 * @param int                                  $anchor The anchor instant, a Unix timestamp.
	 * @return array<string, int|string|null> The row.
	 */
	private function cart( \Random\Randomizer $random, int $cart, array $lines, int $anchor ): array {
		$written = 0 === $random->getInt( 0, 4 )
			? $anchor - self::CART_SECONDS - $random->getInt( 60, 3 * 86400 )
			: $anchor - $random->getInt( 0, 6 * 86400 );

		return array(
			'id'                  => $cart,
			'token_hash'          => hash( 'sha256', bin2hex( $random->getBytes( 32 ) ) ),
			'version'             => $random->getInt( 1, 6 ),
			'status'              => 'open',
			'order_id'            => null,
			'currency'            => $this->baseCurrency,
			'locale'              => $this->sourceLocale,
			'market_id'           => null,
			'channel'             => 'storefront',
			'customer_id'         => null,
			'user_id'             => null,
			'line_count'          => count( $lines ),
			'item_count'          => array_sum( array_column( $lines, 'quantity' ) ),
			'promotion_codes'     => '[]',
			'captured_email'      => null,
			'captured_consent_id' => null,
			'client_ip'           => null,
			'user_agent'          => null,
			'currency_changed_at' => null,
			'abandoned_at'        => null,
			'recovered_at'        => null,
			'expires_at'          => gmdate( 'Y-m-d H:i:s', $written + self::CART_SECONDS ),
			'created_at'          => gmdate( 'Y-m-d H:i:s', $written - 600 ) . '.000000',
			'updated_at'          => gmdate( 'Y-m-d H:i:s', $written ) . '.000000',
		);
	}

	/**
	 * Draws one promotion's row: a single-use code, unused, with its effect and its end.
	 *
	 * @since 0.1.0
	 *
	 * @param \Random\Randomizer $random    The RNG.
	 * @param int                $promotion The promotion's id.
	 * @param int                $anchor    The anchor instant, a Unix timestamp.
	 * @return array<string, int|string|null> The row.
	 */
	private function promotion( \Random\Randomizer $random, int $promotion, int $anchor ): array {
		$kind    = $random->getInt( 0, 9 );
		$fixed   = $kind < 2;
		$percent = $kind > 2;
		$ends    = 0 === $random->getInt( 0, 3 ) ? $anchor - $random->getInt( 1, 30 ) * 86400 : $anchor + $random->getInt( 1, 90 ) * 86400;
		$created = gmdate( 'Y-m-d H:i:s', $anchor - 120 * 86400 + $promotion ) . '.000000';

		return array(
			'id'                          => $promotion,
			'uuid'                        => self::uuid( $random ),
			'code'                        => self::promotionCode( $promotion ),
			'trigger_kind'                => 'code',
			'status'                      => 'active',
			'effect_kind'                 => $fixed ? 'fixed' : ( $percent ? 'percent' : 'free_shipping' ),
			'effect_percent_micropercent' => $percent ? 5000000 * $random->getInt( 1, 4 ) : null,
			'effect_amount_minor'         => $fixed ? 100 * $random->getInt( 5, 20 ) : null,
			'effect_currency'             => $fixed ? $this->baseCurrency : null,
			'effect_amount_basis'         => $fixed ? 'net' : null,
			'starts_at'                   => null,
			'ends_at'                     => gmdate( 'Y-m-d H:i:s', $ends ),
			'usage_limit'                 => 1,
			'used'                        => 0,
			'priority'                    => 10,
			'created_at'                  => $created,
			'updated_at'                  => $created,
		);
	}

	/**
	 * Draws one ledger movement: the first receives stock, the others move it without taking on_hand below zero.
	 *
	 * @since 0.1.0
	 *
	 * @param \Random\Randomizer $random  The RNG.
	 * @param LedgerReason[]     $reasons The merchant's reasons.
	 * @param int                $entry   The movement's position in the item's ledger, from 0.
	 * @param int                $onHand  The item's on_hand before it.
	 * @return array{0: LedgerReason, 1: int} The reason, and the change of on_hand, never 0.
	 *
	 * @phpstan-param list<LedgerReason> $reasons
	 */
	private static function movement( \Random\Randomizer $random, array $reasons, int $entry, int $onHand ): array {
		if ( 0 === $entry ) {
			return array( LedgerReason::Received, $random->getInt( 5, 200 ) );
		}

		$reason = $reasons[ $random->getInt( 0, count( $reasons ) - 1 ) ];

		if ( $onHand < 1 || in_array( $reason, array( LedgerReason::Received, LedgerReason::Returned ), true ) ) {
			return array( $onHand < 1 ? LedgerReason::Received : $reason, $random->getInt( 1, 50 ) );
		}

		$delta = -$random->getInt( 1, min( 20, $onHand ) );

		return array( $reason, LedgerReason::Damaged === $reason || 0 === $random->getInt( 0, 1 ) ? $delta : -$delta );
	}

	/**
	 * Returns the row of a seeded post.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $id      The post's id.
	 * @param int         $product The product it presents.
	 * @param string|null $locale  The locale of a second post, or null for the source post.
	 * @param string      $date    When it was written, UTC.
	 * @return array<string, int|string|null> The row.
	 */
	private static function post( int $id, int $product, ?string $locale, string $date ): array {
		return array(
			'ID'                    => $id,
			'post_author'           => self::AUTHOR_ID,
			'post_date'             => $date,
			'post_date_gmt'         => $date,
			'post_content'          => '',
			'post_title'            => sprintf( 'Seed product %d', $product ) . ( null === $locale ? '' : ' (' . $locale . ')' ),
			'post_excerpt'          => '',
			'post_status'           => 'publish',
			'comment_status'        => 'closed',
			'ping_status'           => 'closed',
			'post_password'         => '',
			'post_name'             => sprintf( 'seed-product-%d', $product ) . ( null === $locale ? '' : '-' . strtolower( str_replace( '_', '-', $locale ) ) ),
			'to_ping'               => '',
			'pinged'                => '',
			'post_modified'         => $date,
			'post_modified_gmt'     => $date,
			'post_content_filtered' => '',
			'post_parent'           => 0,
			'guid'                  => '',
			'menu_order'            => 0,
			'post_type'             => ProductCapabilities::POST_TYPE,
			'post_mime_type'        => '',
			'comment_count'         => 0,
		);
	}

	/**
	 * Returns the search document of a seeded post, as the search document projector writes it: its title and its variant's SKU.
	 *
	 * @since 0.2.0
	 *
	 * @param int         $product The product.
	 * @param string      $locale  The post's locale.
	 * @param string|null $second  The locale of a second post, or null for the source post: it is in the post's title.
	 * @param string      $date    When it was written, UTC.
	 * @return array<string, int|string|null> The row.
	 */
	private static function document( int $product, string $locale, ?string $second, string $date ): array {
		$post = self::post( 0, $product, $second, $date );

		return array(
			'product_id'      => $product,
			'locale'          => $locale,
			'search_document' => ( new ProductIndexDocument( $product, Locale::of( $locale ), (string) $post['post_title'], (string) $post['post_excerpt'], self::skus( $product ) ) )->text(),
			'created_at'      => $date,
			'updated_at'      => $date . '.000000',
		);
	}

	/**
	 * Returns the SKU of a seeded product's one variant.
	 *
	 * @since 0.2.0
	 *
	 * @param int $product The product.
	 * @return string Such as `SEED-000001`.
	 */
	private static function sku( int $product ): string {
		return sprintf( 'SEED-%06d', $product );
	}

	/**
	 * Returns the SKUs of a seeded product's variants, in their order: its first variant's, then, for a product with options, its other variants'.
	 *
	 * @since 0.2.0
	 *
	 * @param int $product The product.
	 * @return list<string> Such as `SEED-000010`, `SEED-000010-1` to `SEED-000010-5`.
	 */
	private static function skus( int $product ): array {
		$skus = array( self::sku( $product ) );

		if ( 0 === $product % self::OPTIONED_EVERY ) {
			$variants = count( self::OPTIONS['size'][1] ) * count( self::OPTIONS['grind'][1] );

			for ( $position = 1; $position < $variants; ++$position ) {
				$skus[] = self::sku( $product ) . '-' . $position;
			}
		}

		return $skus;
	}

	/**
	 * Returns the row that binds a post to its product, as the repository writes it.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $postId  The post.
	 * @param int    $product The product.
	 * @param string $locale  The post's locale.
	 * @param string $date    When it was bound, UTC.
	 * @return array<string, int|string|null> The row.
	 */
	private function binding( int $postId, int $product, string $locale, string $date ): array {
		return array(
			'post_id'           => $postId,
			'product_id'        => $product,
			'locale'            => $locale,
			'linked_at'         => $date,
			'linked_by_adapter' => null,
			'created_at'        => $date,
		);
	}

	/**
	 * Draws a version 4 UUID, in lower case.
	 *
	 * @since 0.1.0
	 *
	 * @param \Random\Randomizer $random The RNG.
	 * @return string The UUID.
	 */
	private static function uuid( \Random\Randomizer $random ): string {
		$bytes    = $random->getBytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );

		return sprintf( '%s-%s-%s-%s-%s', substr( $hex, 0, 8 ), substr( $hex, 8, 4 ), substr( $hex, 12, 4 ), substr( $hex, 16, 4 ), substr( $hex, 20 ) );
	}

	/**
	 * Returns how many posts the dataset writes.
	 *
	 * @since 0.1.0
	 *
	 * @return int The posts.
	 */
	private function postCount(): int {
		return $this->dataset->products() + intdiv( $this->dataset->products(), 2 );
	}

	/**
	 * Refuses a store that already holds products, stock or a post in the seeded id range.
	 *
	 * @since 0.1.0
	 *
	 * @throws \RuntimeException When it does.
	 *
	 * @param Database $db The connection.
	 */
	private function refuseAnOccupiedStore( Database $db ): void {
		foreach ( self::TABLES as $table ) {
			$taken = 'posts' === $table
				? $db->fetchValue( 'SELECT ID FROM %i WHERE ID >= %d LIMIT 1', self::tableName( $db, $table ), self::FIRST_POST_ID )
				: $db->fetchValue( 'SELECT 1 FROM %i LIMIT 1', self::tableName( $db, $table ) );

			if ( null !== $taken ) {
				throw new \RuntimeException( sprintf( 'The table %s already holds rows the seed would collide with. Seed a store that has no products, no stock and no post with an id from %d.', self::tableName( $db, $table ), self::FIRST_POST_ID ) );
			}
		}
	}

	/**
	 * Writes rows of one table with one INSERT.
	 *
	 * @since 0.1.0
	 *
	 * @param Database                             $db    The connection.
	 * @param string                               $table The table's full name.
	 * @param list<array<string, int|string|null>> $rows  The rows, each with the same columns.
	 */
	private static function insert( Database $db, string $table, array $rows ): void {
		$columns   = array_keys( $rows[0] );
		$tuples    = array();
		$arguments = array( $table );

		foreach ( $rows as $row ) {
			$placeholders = array();

			foreach ( $columns as $column ) {
				$value = $row[ $column ];

				if ( null === $value ) {
					$placeholders[] = 'NULL';

					continue;
				}

				$placeholders[] = is_int( $value ) ? '%d' : '%s';
				$arguments[]    = $value;
			}

			$tuples[] = '( ' . implode( ', ', $placeholders ) . ' )';
		}

		$db->execute( 'INSERT INTO %i ( ' . implode( ', ', $columns ) . ' ) VALUES ' . implode( ', ', $tuples ), ...$arguments );
	}

	/**
	 * Returns the full name of a table rows() names.
	 *
	 * @since 0.1.0
	 *
	 * @param Database $db    The connection.
	 * @param string   $table A key of TABLES.
	 * @return string The prefixed name.
	 */
	private static function tableName( Database $db, string $table ): string {
		return 'posts' === $table ? $db->prefix() . 'posts' : $db->table( $table );
	}
}
