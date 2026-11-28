<?php
/**
 * Tests how an accepted order's messages are decided: after the commit, once, and never for an order that was rolled back
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Application\MessageDecider;
use SEOCart\Notification\Application\Notifications;
use SEOCart\Notification\Application\NotificationSettings;
use SEOCart\Notification\Application\ReportCode;
use SEOCart\Notification\Domain\MessageLog;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Order\Domain\Event\OrderPlaced;
use SEOCart\Platform\Events\EventCatalog;
use SEOCart\Platform\Events\EventEnvelope;
use SEOCart\Platform\Events\EventPublisher;
use SEOCart\Platform\Events\HookBridge;
use SEOCart\Platform\Events\Outbox;
use SEOCart\Platform\Events\OutboxTable;
use SEOCart\Platform\Events\Publisher;
use SEOCart\Platform\Jobs\Job;
use SEOCart\Platform\Jobs\JobQueue;
use SEOCart\Platform\Jobs\JobsReport;
use SEOCart\Platform\Kernel\Container;
use SEOCart\Platform\Kernel\Modules;
use SEOCart\Platform\Logging\CorrelationId;
use SEOCart\Platform\Settings\Settings;
use SEOCart\Platform\Settings\SettingsStore;
use SEOCart\Support\Events\DomainEvent;
use SEOCart\Support\SystemClock;
use SEOCart\Support\SystemIdGenerator;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

/**
 * An accepted order decides its two messages when its event is delivered, after the commit: two rows, two waiting jobs.
 *
 * Planted violations, each shown red and removed:
 *
 * - in the test's publisher, call MessageDecider::on() for the stored event from inside the
 *   acceptance's transaction: the rolled-back acceptance reports a decision, refused by the
 *   depth check;
 * - remove the depth check from Notifications::queue(): the refusal inside a transaction fails;
 * - queue the send job without its unique key: the second delivery leaves two waiting jobs per message.
 *
 * @since 0.2.0
 */
final class DecisionTest extends NotificationTestCase {

	/**
	 * Tests that an order placed through the Store API's placement decides nothing until its event is delivered, and then its two messages, each with one waiting job.
	 *
	 * @since 0.2.0
	 */
	public function test_an_accepted_order_decides_its_two_messages_once_its_event_is_delivered(): void {
		$order = $this->placeCartA();

		$this->assertSame( array(), $this->messageRows(), 'Nothing is decided before the event is delivered.' );

		$stored = $this->storedPlacement( $order['uuid'] );

		$this->assertNotNull( $stored, 'The acceptance stored its event.' );

		$this->drain();

		$rows = $this->messageRows();

		$this->assertSame( array( MessageCatalogue::ORDER_RECEIVED, MessageCatalogue::STAFF_NEW_ORDER ), array_column( $rows, 'message_key' ) );

		foreach ( $rows as $row ) {
			$this->assertSame( $order['id'], (int) $row['order_id'] );
			$this->assertNull( $row['reference_id'] );
			$this->assertSame( 'queued', $row['status'] );
			$this->assertSame( 0, (int) $row['attempts'] );
			$this->assertNull( $row['claimed_at'] );
			$this->assertSame( 'outbox:' . $stored['envelope']->outboxId, $row['source_key'] );
			$this->assertSame( $stored['envelope']->correlationId, $row['correlation_id'], 'The row keeps the event\'s correlation id.' );
			$this->assertSame( $stored['at']->add( new \DateInterval( 'PT72H' ) )->format( 'Y-m-d H:i:s.u' ), $row['expires_at'], 'A message expires 72 hours after its event.' );
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $row['uuid'] );
		}

		$this->assertSame( array_map( static fn( array $row ): string => 'notification:' . $row['id'], $rows ), $this->waitingSends(), 'One waiting send per message, keyed by its row.' );
		$this->assertSame( array(), $this->logLines( ReportCode::DecisionFailed->value ) );
	}

	/**
	 * Tests that an acceptance whose transaction rolls back stores no event, decides nothing, and leaves no job to send.
	 *
	 * The acceptance publishes its event through a publisher that fails just after the event is
	 * stored in the acceptance's transaction, so the transaction rolls back with the event in it.
	 *
	 * @since 0.2.0
	 */
	public function test_an_acceptance_rolled_back_decides_nothing(): void {
		$this->kernel = $this->kernelWithPublisher(
			static function ( DomainEvent $event ): void {
				if ( $event instanceof OrderPlaced ) {
					throw new \RuntimeException( 'The acceptance fails after its event was stored.' );
				}
			}
		);

		$variant = $this->sellable();

		$this->readyCart( array( $variant => 1 ) );

		try {
			$answer = $this->kernel->get( \SEOCart\Checkout\Application\PlaceOrder::class )->place( $this->placeInput(), self::guest() );
		} catch ( \Throwable $failed ) {
			$answer = array( 'failure' => get_class( $failed ) );
		}

		$this->assertNotSame( 'approved', $answer['outcome'] ?? null, 'The acceptance did not commit.' );
		$this->assertSame( 0, (int) $this->db->fetchValue( 'SELECT COUNT(*) FROM %i WHERE event_name = %s', $this->db->table( OutboxTable::NAME ), OrderPlaced::eventName() ), 'No order-placed event outlives the rollback.' );

		$this->drain();

		$this->assertSame( array(), $this->messageRows(), 'A rolled-back acceptance has no message.' );
		$this->assertSame( array(), $this->waitingSends(), 'A rolled-back acceptance has no job to send.' );
		$this->assertSame( array(), $this->logLines( ReportCode::DecisionFailed->value ), 'Nothing tried to decide a message inside the acceptance.' );
	}

	/**
	 * Tests that a message switched off is not decided, while the other message of the event is.
	 *
	 * @since 0.2.0
	 */
	public function test_a_message_switched_off_is_not_decided(): void {
		( new SettingsStore( Settings::registry(), $this->db ) )->writeScalars( array( NotificationSettings::switchOf( MessageCatalogue::STAFF_NEW_ORDER ) => 0 ) );

		$this->placeCartA();
		$this->drain();

		$this->assertSame( array( MessageCatalogue::ORDER_RECEIVED ), array_column( $this->messageRows(), 'message_key' ) );
		$this->assertCount( 1, $this->waitingSends() );
	}

	/**
	 * Tests that the same event delivered again finds its rows and jobs: still two rows and two waiting jobs.
	 *
	 * @since 0.2.0
	 */
	public function test_an_event_delivered_twice_is_decided_once(): void {
		$order = $this->placeCartA();

		$this->drain();

		$before = $this->messageRows();
		$jobs   = $this->waitingSends();
		$stored = $this->storedPlacement( $order['uuid'] );

		$this->assertNotNull( $stored );

		$this->kernel->get( MessageDecider::class )->on( $stored['event'], $stored['envelope'] );

		$this->assertSame( array_column( $before, 'id' ), array_column( $this->messageRows(), 'id' ), 'A second delivery writes no row.' );
		$this->assertSame( $jobs, $this->waitingSends(), 'A second delivery queues no second job.' );
		$this->assertCount( 2, $jobs );
		$this->assertSame( array(), $this->logLines( ReportCode::DecisionFailed->value ), 'A second delivery is no failure: it finds the rows the first wrote.' );
	}

	/**
	 * Tests that an event that was never stored, and so has no outbox id, decides nothing.
	 *
	 * @since 0.2.0
	 */
	public function test_an_event_that_was_not_stored_decides_nothing(): void {
		$event = new OrderPlaced( 42, '018f4e2a-7b3c-7d1e-9a2b-000000000042', '1042', 'storefront', 'USD', 1999, 'USD', 1999, null, 'user', null, $this->databaseNow() );

		$this->kernel->get( MessageDecider::class )->on( $event, EventEnvelope::inMemory( $event, '018f4e2a-7b3c-7d1e-9a2b-0000000000c1' ) );

		$this->assertSame( array(), $this->messageRows() );
		$this->assertSame( array(), $this->waitingSends() );
	}

	/**
	 * Tests that queueing a message inside a transaction is refused before any statement is sent.
	 *
	 * @since 0.2.0
	 */
	public function test_a_message_is_never_queued_inside_a_transaction(): void {
		$notifications = $this->kernel->get( Notifications::class );
		$definition    = MessageCatalogue::all()[0];
		$now           = $this->databaseNow();
		$sent          = -1;

		try {
			$this->db->transaction(
				static function () use ( $notifications, $definition, $now, &$sent ): void {
					$count  = 0;
					$listen = static function ( string $query ) use ( &$count ): string {
						++$count;

						return $query;
					};

					add_filter( 'query', $listen );

					try {
						$notifications->queue( $definition, new MessageSubject( 42 ), 'outbox:42', $now, null );
					} finally {
						remove_filter( 'query', $listen );

						$sent = $count;
					}
				}
			);
			$this->fail( 'A message was queued inside a transaction.' );
		} catch ( \LogicException $refused ) {
			$this->assertStringContainsString( 'never inside one', $refused->getMessage() );
		}

		$this->assertSame( 0, $sent, 'The refusal came before any statement.' );
		$this->assertSame( array(), $this->messageRows() );
		$this->assertSame( array(), $this->waitingSends() );
	}

	/**
	 * Tests that a message that cannot be recorded is reported with the event's id and the message's key alone, and the event's other message is still decided.
	 *
	 * @since 0.2.0
	 */
	public function test_a_message_that_cannot_be_recorded_is_reported_and_the_other_decided(): void {
		$order   = $this->placeCartA();
		$stored  = $this->storedPlacement( $order['uuid'] );
		$reports = array();
		$failing = new class( new MysqlMessageLog( $this->db ) ) implements MessageLog {

			/**
			 * Wraps the real record.
			 *
			 * @param MessageLog $inner The real record.
			 */
			public function __construct( private MessageLog $inner ) {
			}

			/**
			 * Fails for the customer's message, and records the others.
			 *
			 * @throws \RuntimeException For the customer's message.
			 *
			 * @param string             $uuid          The uuid.
			 * @param string             $messageKey    The key.
			 * @param string             $sourceKey     The source.
			 * @param MessageSubject     $subject       The subject.
			 * @param string|null        $correlationId The correlation id.
			 * @param \DateTimeImmutable $expiresAt     The expiry.
			 * @return int The id.
			 */
			public function record( string $uuid, string $messageKey, string $sourceKey, MessageSubject $subject, ?string $correlationId, \DateTimeImmutable $expiresAt ): int {
				if ( MessageCatalogue::ORDER_RECEIVED === $messageKey ) {
					throw new \RuntimeException( 'The record refuses this message.' );
				}

				return $this->inner->record( $uuid, $messageKey, $sourceKey, $subject, $correlationId, $expiresAt );
			}
		};
		$record  = static function ( ReportCode $code, array $context ) use ( &$reports ): void {
			$reports[] = array( $code, $context );
		};

		$this->assertNotNull( $stored );

		( new MessageDecider( MessageCatalogue::all(), $this->kernel->get( NotificationSettings::class ), new Notifications( $this->db, $failing, $this->kernel->get( JobQueue::class ), new SystemIdGenerator( new SystemClock() ), $record ), $record ) )->on( $stored['event'], $stored['envelope'] );

		$this->assertSame(
			array(
				array(
					ReportCode::DecisionFailed,
					array(
						'outbox_id'   => $stored['envelope']->outboxId,
						'message_key' => MessageCatalogue::ORDER_RECEIVED,
					),
				),
			),
			$reports
		);
		$this->assertSame( array( MessageCatalogue::STAFF_NEW_ORDER ), array_column( $this->messageRows(), 'message_key' ) );
	}

	/**
	 * Tests that a queue that refuses the send job is reported once, as a warning, and the row is kept for the sweep.
	 *
	 * @since 0.2.0
	 */
	public function test_a_send_that_cannot_be_queued_is_reported_and_left_to_the_sweep(): void {
		$reports = array();
		$queue   = new class() implements JobQueue {

			/**
			 * Refuses every job.
			 *
			 * @param Job $job The job.
			 * @return bool Never.
			 */
			public function enqueue( Job $job ): bool {
				return $this->refuse();
			}

			/**
			 * Refuses every job.
			 *
			 * @param Job                $job   The job.
			 * @param \DateTimeImmutable $runAt When.
			 * @return bool Never.
			 */
			public function schedule( Job $job, \DateTimeImmutable $runAt ): bool {
				return $this->refuse();
			}

			/**
			 * Cancels nothing.
			 *
			 * @param string|null $handler   The handler.
			 * @param string|null $uniqueKey The key.
			 * @return int None.
			 */
			public function cancel( ?string $handler = null, ?string $uniqueKey = null ): int {
				return 0;
			}

			/**
			 * Cleans nothing.
			 *
			 * @param int $limit The limit.
			 * @return int None.
			 */
			public function cleanup( int $limit ): int {
				return 0;
			}

			/**
			 * Schedules nothing.
			 *
			 * @return list<string> None.
			 */
			public function ensureRecurring(): array {
				return array();
			}

			/**
			 * Is never asked.
			 *
			 * @return JobsReport Never.
			 */
			public function report(): JobsReport {
				return $this->refuse();
			}

			/**
			 * Refuses what is asked.
			 *
			 * @throws \RuntimeException Always.
			 *
			 * @return never
			 */
			private function refuse(): never {
				throw new \RuntimeException( 'The queue is unavailable.' );
			}
		};
		$service = new Notifications(
			$this->db,
			new MysqlMessageLog( $this->db ),
			$queue,
			new SystemIdGenerator( new SystemClock() ),
			static function ( ReportCode $code, array $context ) use ( &$reports ): void {
				$reports[] = array( $code, $context );
			}
		);

		$id = $service->queue( MessageCatalogue::all()[0], new MessageSubject( 42 ), 'outbox:77', $this->databaseNow(), null );

		$this->assertCount( 1, $reports, 'The failure is reported once.' );
		$this->assertSame( ReportCode::QueueFailed, $reports[0][0] );
		$this->assertSame(
			array(
				'message_id'  => $id,
				'message_key' => MessageCatalogue::ORDER_RECEIVED,
				'exception'   => \RuntimeException::class,
			),
			$reports[0][1]
		);
		$this->assertSame( array( 'queued' ), array_column( $this->messageRows(), 'status' ), 'The row is kept for the sweep.' );
	}

	/**
	 * Tests that the listener's entry in the kernel hears exactly the events the catalogue's messages are decided by, both ways.
	 *
	 * @since 0.2.0
	 */
	public function test_the_listener_hears_exactly_the_catalogues_events(): void {
		$heard = Modules::EVENT_LISTENERS[ MessageDecider::class ] ?? array();

		sort( $heard );

		$decided = MessageCatalogue::events( MessageCatalogue::all() );

		sort( $decided );

		$this->assertSame( $decided, $heard, 'The listener hears an event no message is decided by, or misses one a message is decided by.' );
	}

	/**
	 * Builds the test's kernel with a publisher that stores events as production does and then runs a callback inside the same transaction.
	 *
	 * @since 0.2.0
	 *
	 * @param \Closure $after Runs after each event is stored: the event (DomainEvent) and the container.
	 * @return Container The container.
	 */
	private function kernelWithPublisher( \Closure $after ): Container {
		return \SEOCart\Tests\Support\Checkout\PlacementKernel::over(
			$this->db,
			$this->tokens,
			$this->identities,
			$this->wake,
			$this->reporter(),
			array(
				EventPublisher::class => function ( Container $c ) use ( $after ): EventPublisher {
					$inner = new Publisher( $this->db, new Outbox( $this->db ), $c->get( HookBridge::class ), new EventCatalog( Modules::EVENT_CLASSES ), $c->get( CorrelationId::class ), $this->wake );

					return new class( $inner, $after, $c ) implements EventPublisher {

						/**
						 * Wraps the production publisher.
						 *
						 * @param EventPublisher $inner The production publisher.
						 * @param \Closure       $after What runs after each event is stored.
						 * @param Container      $c     The container.
						 */
						public function __construct( private EventPublisher $inner, private \Closure $after, private Container $c ) {
						}

						/**
						 * Stores the events, then runs the callback for each, inside the caller's transaction.
						 *
						 * @param DomainEvent ...$events The events.
						 */
						public function publish( DomainEvent ...$events ): void {
							$this->inner->publish( ...$events );

							foreach ( $events as $event ) {
								( $this->after )( $event, $this->c );
							}
						}
					};
				},
			)
		);
	}
}
