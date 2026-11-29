<?php
/**
 * Tests the retention sweep of the record of messages
 *
 * @package SEOCart
 * @since   0.2.0
 * @license GPL-3.0-or-later
 */

declare( strict_types=1 );

namespace SEOCart\Tests\Integration\Notification;

use SEOCart\Notification\Application\MessageCatalogue;
use SEOCart\Notification\Domain\MessageSubject;
use SEOCart\Notification\Infrastructure\Jobs\MessageRetention;
use SEOCart\Notification\Infrastructure\MysqlMessageLog;
use SEOCart\Notification\Infrastructure\NotificationTables;
use SEOCart\Tests\Support\Notification\NotificationTestCase;

/**
 * A record a day past its retention period goes, one a day inside it stays, by the database's clock, in bounded batches.
 *
 * Planted violation: in MysqlMessageLog::DELETE_EXPIRED, compare `created_at <` with `INTERVAL %d DAY` read as
 * hours: the record a day inside the period goes too.
 *
 * @since 0.2.0
 */
final class MessageRetentionTest extends NotificationTestCase {

	/**
	 * Tests the sweep: ninety days, a day past and a day inside, in batches of one.
	 *
	 * @since 0.2.0
	 */
	public function test_a_record_past_its_period_goes_and_one_inside_it_stays(): void {
		$log    = new MysqlMessageLog( $this->db );
		$table  = $this->db->table( NotificationTables::LOG );
		$past   = array( $this->recorded( $log, 'retention:1' ), $this->recorded( $log, 'retention:2' ) );
		$inside = $this->recorded( $log, 'retention:3' );

		$this->db->execute( "UPDATE %i SET status = 'sent', created_at = UTC_TIMESTAMP(6) - INTERVAL 91 DAY, expires_at = UTC_TIMESTAMP(6) - INTERVAL 88 DAY WHERE id IN ( %d, %d )", $table, $past[0], $past[1] );
		$this->db->execute( "UPDATE %i SET status = 'sent', created_at = UTC_TIMESTAMP(6) - INTERVAL 89 DAY, expires_at = UTC_TIMESTAMP(6) - INTERVAL 86 DAY WHERE id = %d", $table, $inside );

		$job = new MessageRetention( $log, 1 );

		$this->assertSame( 90, $job->days(), 'The period is the retention catalog\'s.' );
		$this->assertSame( array( 'notification.retention', 86400, 1 ), array( MessageRetention::name(), MessageRetention::recurrence(), MessageRetention::maxAttempts() ) );
		$this->assertNull( $job->handle( array() ) );
		$this->assertSame( array( $inside ), array_map( 'intval', array_column( $this->messageRows(), 'id' ) ) );
	}

	/**
	 * Records a message of order 42.
	 *
	 * @since 0.2.0
	 *
	 * @param MysqlMessageLog $log       The statements.
	 * @param string          $sourceKey What decided it.
	 * @return int The row's id.
	 */
	private function recorded( MysqlMessageLog $log, string $sourceKey ): int {
		return $log->record( wp_generate_uuid4(), MessageCatalogue::ORDER_RECEIVED, $sourceKey, new MessageSubject( 42 ), null, new \DateTimeImmutable( '2026-01-01 00:00:00', new \DateTimeZone( 'UTC' ) ) );
	}
}
