<?php
/**
 * NotificationTestCase: the base of the notification tests, over real orders placed through the production wiring
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Support\Notification;

use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Infrastructure\Migrations\CreateNotificationLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Order\Domain\Event\OrderPlaced;
use SEOCart\Order\Infrastructure\OrderTables;
use SEOCart\Platform\Database\Schema\DdlGenerator;
use SEOCart\Platform\Database\Schema\SchemaVerifier;
use SEOCart\Platform\Database\SchemaOperations;
use SEOCart\Platform\Events\DrainOptions;
use SEOCart\Platform\Events\EventEnvelope;
use SEOCart\Platform\Events\Outbox;
use SEOCart\Platform\Events\OutboxDrainer;
use SEOCart\Platform\Events\OutboxTable;
use SEOCart\Platform\Jobs\JobEnvelope;
use SEOCart\Platform\Logging\LogsTable;
use SEOCart\Platform\Logging\Migrations\CreateLogsMigration;
use SEOCart\Tests\Support\Checkout\PlacementTestCase;
use SEOCart\Tests\Support\Jobs\PluginActions;
use SEOCart\Tests\Support\Performance\ReferenceCarts;
use SEOCart\Tests\Support\Pricing\Inputs;

/**
 * A PlacementTestCase with the record of messages, the log, and the plugin's jobs emptied before and after each test.
 *
 * Owns one fact: how a notification test gets a real accepted order and reads what the module
 * did with it: its rows, its waiting send jobs, its event as the outbox stored it, and the log
 * lines of a code. An order is placed through PlaceOrder with the stand-in gateway, as Cart A,
 * and its events wait in the outbox until the test drains them.
 *
 * @since 0.2.0
 */
abstract class NotificationTestCase extends PlacementTestCase {

	/**
	 * Creates the record of messages and the log, and empties the plugin's jobs.
	 *
	 * @since 0.2.0
	 */
	public function set_up(): void {
		parent::set_up();

		$operations = new SchemaOperations( $this->db, new DdlGenerator(), new SchemaVerifier( $this->db ) );

		( new CreateNotificationLog() )->up( $operations );
		( new CreateLogsMigration() )->up( $operations );

		PluginActions::purge();
	}

	/**
	 * Empties the plugin's jobs, and deletes the notification settings a test wrote.
	 *
	 * @since 0.2.0
	 */
	public function tear_down(): void {
		PluginActions::purge();

		foreach ( NotificationSettings::settings() as $setting ) {
			delete_option( $setting->optionName() );
		}

		parent::tear_down();
	}

	/**
	 * Places Cart A, one unit of a product at Cart A's price, through the production wiring, approved by the stand-in gateway.
	 *
	 * @since 0.2.0
	 *
	 * @param string $key Optional. The placement's idempotency key. Default `attempt-1`.
	 * @return array{id: int, uuid: string, number: string} The order.
	 */
	protected function placeCartA( string $key = 'attempt-1' ): array {
		$variant = $this->sellable( 5, Inputs::money( ReferenceCarts::CART_A_PRICE, self::CURRENCY )->minorUnits() );

		$this->readyCart( self::quantities( ReferenceCarts::cartA( $variant ) ) );

		$answer = $this->freshPlacement()->place( $this->placeInput( $key ), self::guest() );

		$this->assertSame( 'approved', $answer['outcome'] ?? null, 'The order was placed: ' . (string) wp_json_encode( $answer ) );

		return $this->order( (string) $answer['order_uuid'] );
	}

	/**
	 * Reads an order's id and number by its uuid.
	 *
	 * @since 0.2.0
	 *
	 * @param string $uuid The order's uuid.
	 * @return array{id: int, uuid: string, number: string} The order.
	 */
	protected function order( string $uuid ): array {
		$row = $this->db->fetchRow( 'SELECT id, order_number FROM %i WHERE uuid = %s', $this->db->table( OrderTables::ORDERS ), $uuid );

		$this->assertNotNull( $row, 'The order exists.' );

		return array(
			'id'     => (int) $row['id'],
			'uuid'   => $uuid,
			'number' => (string) $row['order_number'],
		);
	}

	/**
	 * Returns the database's clock now, UTC: the one clock these tests take a time from.
	 *
	 * @since 0.2.0
	 *
	 * @return \DateTimeImmutable The time.
	 */
	protected function databaseNow(): \DateTimeImmutable {
		return new \DateTimeImmutable( (string) $this->db->fetchValue( 'SELECT UTC_TIMESTAMP(6)' ), new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Delivers every stored event through the test's kernel, as a background drain does.
	 *
	 * @since 0.2.0
	 */
	protected function drain(): void {
		$this->kernel->get( OutboxDrainer::class )->drain( DrainOptions::command( 30 ) );
	}

	/**
	 * Returns the rows of the record of messages, in id order.
	 *
	 * @since 0.2.0
	 *
	 * @return list<array<string, mixed>> The rows.
	 *
	 * @phpstan-impure
	 */
	protected function messageRows(): array {
		return $this->db->fetchAll( 'SELECT * FROM %i ORDER BY id', $this->db->table( NotificationTables::LOG ) );
	}

	/**
	 * Returns the keys of the waiting send jobs, in the order they were queued.
	 *
	 * @since 0.2.0
	 *
	 * @return list<string> The keys, such as `notification:12`.
	 *
	 * @phpstan-impure
	 */
	protected function waitingSends(): array {
		$keys = array();

		foreach ( PluginActions::pending() as $arguments ) {
			// Action Scheduler keeps a job's arguments as a list of one: the stored job.
			$job = JobEnvelope::fromStored( ( (array) json_decode( $arguments, true ) )[0] ?? null )->job;

			if ( 'notification.send' === $job->handler ) {
				$keys[] = (string) $job->uniqueKey;
			}
		}

		return $keys;
	}

	/**
	 * Returns the order-placed event of an order as the outbox stored it, and its delivery.
	 *
	 * @since 0.2.0
	 *
	 * @param string $orderUuid The order's uuid.
	 * @return array{event: OrderPlaced, envelope: EventEnvelope, at: \DateTimeImmutable}|null The event, or null when none is stored.
	 */
	protected function storedPlacement( string $orderUuid ): ?array {
		foreach ( $this->db->fetchAll( 'SELECT * FROM %i WHERE event_name = %s ORDER BY id', $this->db->table( OutboxTable::NAME ), OrderPlaced::eventName() ) as $row ) {
			$stored = Outbox::decode( (string) $row['payload_json'] );
			$uuid   = $stored['p']['order_uuid'] ?? null;

			if ( $uuid !== $orderUuid ) {
				continue;
			}

			$event = OrderPlaced::fromPayload( $stored['p'], $stored['at'], $stored['v'] );

			return array(
				'event'    => $event,
				'envelope' => EventEnvelope::fromRow( $row, $event ),
				'at'       => $stored['at'],
			);
		}

		return null;
	}

	/**
	 * Returns the log lines written under a code, in order, each with its context decoded.
	 *
	 * @since 0.2.0
	 *
	 * @param string|null $code Optional. The machine code. Default null, every line.
	 * @return list<array{level: string, code: string, message: string, context: array<mixed>, raw: string}> The lines.
	 *
	 * @phpstan-impure
	 */
	protected function logLines( ?string $code = null ): array {
		$lines = array();

		foreach ( $this->db->fetchAll( 'SELECT level, machine_code, message, context_json FROM %i ORDER BY id', $this->db->table( LogsTable::NAME ) ) as $row ) {
			if ( null !== $code && $code !== $row['machine_code'] ) {
				continue;
			}

			$lines[] = array(
				'level'   => (string) $row['level'],
				'code'    => (string) $row['machine_code'],
				'message' => (string) $row['message'],
				'context' => (array) json_decode( (string) $row['context_json'], true ),
				'raw'     => (string) $row['message'] . ' ' . (string) $row['context_json'],
			);
		}

		return $lines;
	}
}
